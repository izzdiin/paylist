<?php
// Audit60 worker retry durable callback Midtrans warganet staging.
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
$sql = "SELECT id, provider, provider_ref, payload_json, attempts FROM paylist_callback_retry_queue WHERE state='pending' AND next_attempt_at <= UTC_TIMESTAMP()"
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
        paylist_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', 'payload retry rusak — karantina manual');
        echo "retry $ref quarantined payload-rusak\n";
        continue;
    }
    // Klaim percobaan durable sebelum network call apa pun.
    $upd = $db->prepare("UPDATE paylist_callback_retry_queue SET attempts = attempts + 1 WHERE id = ? AND state='pending'");
    $id = (int)$row['id'];
    $upd->bind_param('i', $id);
    $upd->execute();
    $claimed = $upd->affected_rows;
    $upd->close();
    if ($claimed !== 1) { echo "retry $ref skip (sudah diklaim)\n"; continue; }
    $attempts = (int)$row['attempts'] + 1;
    $auth = paylist_cb_midtrans_authoritative($ref, (string)$mid['serverKey'], (string)($mid['idMerchant'] ?? ''), $payload);
    if ($auth['state'] !== 'ok') {
        if (!empty($auth['retryable']) && $attempts < 12) {
            paylist_cb_retry_enqueue($db, 'midtrans', $ref, $payload, (string)$auth['reason']);
            echo "retry $ref pending attempts=$attempts state=" . $auth['state'] . "\n";
        } else {
            paylist_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', (string)$auth['reason']);
            echo "retry $ref quarantined attempts=$attempts state=" . $auth['state'] . "\n";
        }
        continue;
    }
    [$txnSt, $txnWhy] = paylist_cb_bind_txn($db, 'midtrans', $ref, (string)($auth['transaction_id'] ?? ''));
    if ($txnSt === 'conflict' || $txnSt === 'error') {
        paylist_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', (string)$txnWhy);
        echo "retry $ref quarantined txn-conflict\n";
        continue;
    }
    // Settlement warganet hidup di handler; replay payload
    // tersimpan (signature dihitung ulang internal dari kunci DB,
    // handler memverifikasi signature + otoritatif lagi) lewat
    // stdin CLI. Efek WA/MikroTik handler sesudah commit adalah
    // jalur receipt yang sama dengan callback asli.
    $payload['signature_key'] = hash('sha512', (string)$payload['order_id'] . (string)$payload['status_code'] . (string)$payload['gross_amount'] . (string)$mid['serverKey']);
    $handler = __DIR__ . '/../payment/status-handler.php';
    $proc = proc_open([PHP_BINARY, $handler],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes, dirname($handler));
    if (!is_resource($proc)) { echo "retry $ref error spawn handler (tetap pending)\n"; continue; }
    fwrite($pipes[0], json_encode($payload));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $code = proc_close($proc);
    $alloc = null;
    try { $alloc = paylist_cb_alloc_lookup($db, 'midtrans', $ref); } catch (Throwable $e) {}
    $transaction = (string)($payload['transaction_status'] ?? '');
    [$pay] = paylist_cb_resolve_payment($db, 'midtrans', $ref);
    $done = false; $quarantined = false;
    if (!empty($auth['is_paid'])) {
        $done = ($alloc && (string)$alloc['state'] === 'settled') || ($pay && (string)$pay['status'] === 'PAID');
        $quarantined = !$done && $alloc && (string)$alloc['state'] === 'quarantined';
    } elseif ($transaction === 'expire') {
        $done = $pay && in_array((string)$pay['status'], ['EXPIRED', 'PAID'], true);
    } elseif (in_array($transaction, ['cancel', 'deny'], true)) {
        $done = $pay && in_array((string)$pay['status'], ['CANCEL', 'DENY', 'PAID'], true);
    } elseif (in_array($transaction, ['pending', 'capture'], true)) {
        $done = true;
    } else {
        $quarantined = true;
    }
    if ($done) {
        paylist_cb_retry_finish($db, 'midtrans', $ref, 'done', 'retry handler selesai');
        echo "retry $ref done handler exit=$code\n";
    } elseif ($quarantined) {
        paylist_cb_retry_finish($db, 'midtrans', $ref, 'quarantined', 'retry handler karantina');
        echo "retry $ref quarantined handler exit=$code\n";
    } else {
        echo "retry $ref pending handler exit=$code (handler enqueue ulang/backoff)\n";
    }
}
echo "worker selesai\n";
