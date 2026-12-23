<?php
// Audit60 worker retry durable callback Midtrans deV2 staging.
// CLI saja. Ambil baris pending jatuh tempo, naikkan attempts dan
// commit SEBELUM fetch otoritatif (crash sesudah fetch sebelum/
// sesudah commit settlement aman: baris tetap pending dan
// settlement tepat sekali lewat binding/PAID/ledger). Fetch
// otoritatif tanpa lock DB. Maks 12 percobaan lalu karantina.
// Jadwalkan cron staging terpisah; worker ini tidak mengaktifkan
// dirinya sendiri dan tidak mengirim live selain efek settlement
// yang memang jalur handler/outbox.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
require_once __DIR__ . '/../db_config.php';
require_once __DIR__ . '/callback_alloc.php';
$db = $conn;
// Audit61 B3: argumen posisi lama (limit ref) + --limit=N
// (supervisor) + --probe (probe konfigurasi kanonis + ringkasan
// antrean terminal, tanpa secret, tanpa memproses baris).
$limit = 20; $onlyRef = ''; $probeOnly = false;
foreach (array_slice($argv ?? [], 1) as $a) {
    if ($a === '--probe') $probeOnly = true;
    elseif (preg_match('/^--limit=(\d+)$/', (string)$a, $m)) $limit = max(1, min(100, (int)$m[1]));
    elseif (is_numeric($a)) $limit = max(1, min(100, (int)$a));
    elseif ((string)$a !== '') $onlyRef = (string)$a;
}
if ($probeOnly) {
    [$cfgOk, $cfgLines] = qris_cb_midtrans_config_probe();
    foreach ($cfgLines as $l) echo "config $l\n";
    echo 'queue ' . json_encode(qris_cb_retry_summary($db)) . "\n";
    exit($cfgOk ? 0 : 2);
}
$mid = $db->query("SELECT serverKey, idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
if (!$mid || empty($mid['serverKey'])) { echo "worker: server key tidak ditemukan\n"; exit(1); }
$sql = "SELECT id, provider, provider_ref, payload_json, attempts FROM qris_callback_retry_queue WHERE state='pending' AND next_attempt_at <= UTC_TIMESTAMP() AND (lease_until IS NULL OR lease_until < UTC_TIMESTAMP())"
     . ($onlyRef !== '' ? " AND provider_ref = ?" : "")
     . " ORDER BY next_attempt_at, id LIMIT " . $limit;
$sel = $db->prepare($sql);
if ($onlyRef !== '') $sel->bind_param('s', $onlyRef);
$sel->execute();
$rows = [];
$res = $sel->get_result();
while ($r = $res->fetch_assoc()) $rows[] = $r;
$sel->close();
echo "worker due=" . count($rows) . "\n";
foreach ($rows as $row) {
    $ref = (string)$row['provider_ref'];
    $payload = json_decode((string)$row['payload_json'], true);
    if (!is_array($payload) || empty($payload['order_id'])) {
        qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', 'payload retry rusak — karantina manual');
        echo "retry $ref quarantined payload-rusak\n";
        continue;
    }
    // Audit61 B3 klaim lease ATOMIK sebelum network call apa pun
    // (tanpa lock DB saat fetch): dua worker konkuren atas baris
    // sama tepat satu menang; worker mati di tengah lease ->
    // lease kedaluwarsa -> baris diklaim ulang dan selesai tepat
    // sekali (settlement idempoten binding/PAID/ledger).
    $leaseToken = bin2hex(random_bytes(16));
    if (!qris_cb_retry_claim($db, (int)$row['id'], $leaseToken, 180)) {
        echo "retry $ref skip (lease dipegang worker lain)\n"; continue;
    }
    $attempts = (int)$row['attempts'] + 1;
    $auth = qris_cb_midtrans_authoritative($ref, (string)$mid['serverKey'], (string)($mid['idMerchant'] ?? ''), $payload);
    if ($auth['state'] !== 'ok') {
        if (!empty($auth['retryable']) && $attempts < 12) {
            qris_cb_retry_enqueue($db, 'midtrans', $ref, $payload, (string)$auth['reason']);
            qris_cb_retry_release_lease($db, 'midtrans', $ref, $leaseToken); // backoff next_attempt_at yang mengatur, bukan lease
            echo "retry $ref pending attempts=$attempts state=" . $auth['state'] . "\n";
        } else {
            qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', (string)$auth['reason'], $leaseToken);
            echo "retry $ref quarantined attempts=$attempts state=" . $auth['state'] . "\n";
        }
        continue;
    }
    [$txnSt, $txnWhy] = qris_cb_bind_txn($db, 'midtrans', $ref, (string)($auth['transaction_id'] ?? ''));
    if ($txnSt === 'conflict' || $txnSt === 'error') {
        qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', (string)$txnWhy, $leaseToken);
        echo "retry $ref quarantined txn-conflict\n";
        continue;
    }
    // Audit61 B2: cabang memakai status EFEKTIF otoritatif monoton.
    $transaction = (string)$auth['transaction_status'];
    $fraud = $auth['fraud_status'] ?? null;
    if (!empty($auth['is_paid'])) {
        $res = qris_cb_settle($db, 'midtrans', $ref, is_numeric($payload['gross_amount'] ?? null) ? (float)$payload['gross_amount'] : null, [
            'currency' => $payload['currency'] ?? 'IDR',
            'currency_present' => isset($payload['currency']),
            'currency_required' => true,
            'merchant_ok' => empty($payload['merchant_id']) || (string)$payload['merchant_id'] === (string)($mid['idMerchant'] ?? ''),
            'merchant_account' => (string)($mid['idMerchant'] ?? ''),
            'payment_type' => ($auth['payment_type'] ?? '') !== '' ? (string)$auth['payment_type'] : (string)($payload['payment_type'] ?? ''),
            'authoritative_verified' => true,
            'authoritative_paid_at_ts' => $auth['paid_at_ts'],
            'authoritative_txn_id' => (string)($auth['transaction_id'] ?? ''),
            'metode' => !empty($payload['payment_type']) ? (string)$payload['payment_type'] : 'Midtrans',
        ]);
        if (in_array($res['outcome'], ['settled', 'duplicate'], true)) {
            qris_cb_retry_finish($db, 'midtrans', $ref, 'done', 'retry ' . $res['outcome'], $leaseToken);
            echo "retry $ref done " . $res['outcome'] . "\n";
        } elseif ($res['outcome'] === 'quarantined') {
            qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', (string)$res['reason'], $leaseToken);
            echo "retry $ref quarantined settle\n";
        } else {
            qris_cb_retry_release_lease($db, 'midtrans', $ref, $leaseToken);
            echo "retry $ref error settle (tetap pending)\n";
        }
    } elseif ($transaction === 'expire') {
        $ok = qris_cb_mark_nonpaid($db, $ref, 'EXPIRED');
        if ($ok) { qris_cb_retry_finish($db, 'midtrans', $ref, 'done', 'retry expire otoritatif', $leaseToken); echo "retry $ref done expire\n"; }
        else { qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', 'transisi EXPIRED gagal (snapshot/deadline D36 tidak terbukti) — karantina manual', $leaseToken); echo "retry $ref quarantined expire-gagal\n"; }
    } elseif (in_array($transaction, ['cancel', 'deny'], true) || ($transaction === 'capture' && $fraud === 'deny')) {
        $ok = qris_cb_mark_nonpaid($db, $ref, 'CANCEL');
        if ($ok) { qris_cb_retry_finish($db, 'midtrans', $ref, 'done', 'retry cancel/deny otoritatif', $leaseToken); echo "retry $ref done cancel\n"; }
        else { qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', 'transisi CANCEL gagal — karantina manual', $leaseToken); echo "retry $ref quarantined cancel-gagal\n"; }
    } elseif (in_array($transaction, ['pending', 'capture'], true)) {
        qris_cb_retry_finish($db, 'midtrans', $ref, 'done', 'retry pending/challenge otoritatif', $leaseToken);
        echo "retry $ref done pending\n";
    } else {
        qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', 'transaction_status di luar kebijakan otomatis', $leaseToken);
        echo "retry $ref quarantined unknown\n";
    }
}
echo 'queue ' . json_encode(qris_cb_retry_summary($db)) . "\n";
echo "worker selesai\n";
