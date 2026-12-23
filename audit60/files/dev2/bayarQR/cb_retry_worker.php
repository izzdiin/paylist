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
$limit = isset($argv[1]) ? max(1, min(100, (int)$argv[1])) : 20;
$onlyRef = isset($argv[2]) ? (string)$argv[2] : '';
$mid = $db->query("SELECT serverKey, idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
if (!$mid || empty($mid['serverKey'])) { echo "worker: server key tidak ditemukan\n"; exit(1); }
$sql = "SELECT id, provider, provider_ref, payload_json, attempts FROM qris_callback_retry_queue WHERE state='pending' AND next_attempt_at <= UTC_TIMESTAMP()"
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
    // Klaim percobaan durable sebelum network call apa pun.
    $upd = $db->prepare("UPDATE qris_callback_retry_queue SET attempts = attempts + 1 WHERE id = ? AND state='pending'");
    $id = (int)$row['id'];
    $upd->bind_param('i', $id);
    $upd->execute();
    $claimed = $upd->affected_rows;
    $upd->close();
    if ($claimed !== 1) { echo "retry $ref skip (sudah diklaim)\n"; continue; }
    $attempts = (int)$row['attempts'] + 1;
    $auth = qris_cb_midtrans_authoritative($ref, (string)$mid['serverKey'], (string)($mid['idMerchant'] ?? ''), $payload);
    if ($auth['state'] !== 'ok') {
        if (!empty($auth['retryable']) && $attempts < 12) {
            qris_cb_retry_enqueue($db, 'midtrans', $ref, $payload, (string)$auth['reason']);
            echo "retry $ref pending attempts=$attempts state=" . $auth['state'] . "\n";
        } else {
            qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', (string)$auth['reason']);
            echo "retry $ref quarantined attempts=$attempts state=" . $auth['state'] . "\n";
        }
        continue;
    }
    [$txnSt, $txnWhy] = qris_cb_bind_txn($db, 'midtrans', $ref, (string)($auth['transaction_id'] ?? ''));
    if ($txnSt === 'conflict' || $txnSt === 'error') {
        qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', (string)$txnWhy);
        echo "retry $ref quarantined txn-conflict\n";
        continue;
    }
    $transaction = (string)($payload['transaction_status'] ?? '');
    $fraud = $payload['fraud_status'] ?? null;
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
            'metode' => !empty($payload['payment_type']) ? (string)$payload['payment_type'] : 'Midtrans',
        ]);
        if (in_array($res['outcome'], ['settled', 'duplicate'], true)) {
            qris_cb_retry_finish($db, 'midtrans', $ref, 'done', 'retry ' . $res['outcome']);
            echo "retry $ref done " . $res['outcome'] . "\n";
        } elseif ($res['outcome'] === 'quarantined') {
            qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', (string)$res['reason']);
            echo "retry $ref quarantined settle\n";
        } else {
            echo "retry $ref error settle (tetap pending)\n";
        }
    } elseif ($transaction === 'expire') {
        $ok = qris_cb_mark_nonpaid($db, $ref, 'EXPIRED');
        if ($ok) { qris_cb_retry_finish($db, 'midtrans', $ref, 'done', 'retry expire otoritatif'); echo "retry $ref done expire\n"; }
        else { qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', 'transisi EXPIRED gagal (snapshot/deadline D36 tidak terbukti) — karantina manual'); echo "retry $ref quarantined expire-gagal\n"; }
    } elseif (in_array($transaction, ['cancel', 'deny'], true) || ($transaction === 'capture' && $fraud === 'deny')) {
        $ok = qris_cb_mark_nonpaid($db, $ref, 'CANCEL');
        if ($ok) { qris_cb_retry_finish($db, 'midtrans', $ref, 'done', 'retry cancel/deny otoritatif'); echo "retry $ref done cancel\n"; }
        else { qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', 'transisi CANCEL gagal — karantina manual'); echo "retry $ref quarantined cancel-gagal\n"; }
    } elseif (in_array($transaction, ['pending', 'capture'], true)) {
        qris_cb_retry_finish($db, 'midtrans', $ref, 'done', 'retry pending/challenge otoritatif');
        echo "retry $ref done pending\n";
    } else {
        qris_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', 'transaction_status di luar kebijakan otomatis');
        echo "retry $ref quarantined unknown\n";
    }
}
echo "worker selesai\n";
