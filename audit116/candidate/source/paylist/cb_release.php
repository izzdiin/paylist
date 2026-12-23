<?php
// Audit61 B2 — pelepasan manual berbukti dana callback EXPIRED
// sesudah deadline/retensi D36 (warganet staging, CLI saja).
// Pakai: php cb_release.php <provider_ref> <aktor> <bukti...>
// Syarat: alokasi callback quarantined origin=checkout, bukti
// operator wajib. Handler asli di-replay (signature internal +
// verifikasi otoritatif ulang + binding/nominal/klaim/tepat-
// sekali); env pelepasan terikat ref persis ini hanya hidup di
// proses anak ini dan hanya melewati eligibilitas deadline.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
require_once __DIR__ . '/../db_config.php';
require_once __DIR__ . '/callback_alloc.php';
$db = $conn;
$ref = (string)($argv[1] ?? '');
$actor = trim((string)($argv[2] ?? ''));
$evidence = trim(implode(' ', array_slice($argv ?? [], 3)));
if ($ref === '' || $actor === '' || $evidence === '') {
    fwrite(STDERR, "pakai: php cb_release.php <provider_ref> <aktor> <bukti...>\n");
    exit(2);
}
$alloc = paylist_cb_alloc_lookup($db, 'midtrans', $ref);
if (!$alloc || (string)($alloc['state'] ?? '') !== 'quarantined'
    || (string)($alloc['origin'] ?? '') !== 'checkout'
    || (int)($alloc['amount_expected'] ?? 0) <= 0) {
    echo "release ditolak: alokasi bukan karantina checkout berbinding persis\n";
    exit(1);
}
$mid = $db->query("SELECT serverKey, idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
if (!$mid || empty($mid['serverKey'])) { echo "release ditolak: server key tidak ditemukan\n"; exit(1); }
$gross = number_format((float)$alloc['amount_expected'], 2, '.', '');
$payload = ['order_id' => $ref, 'transaction_status' => 'settlement',
    'payment_type' => '', 'gross_amount' => $gross,
    'status_code' => '200', 'fraud_status' => null, 'currency' => 'IDR',
    'merchant_id' => (string)($mid['idMerchant'] ?? ''), 'transaction_id' => ''];
$payload['signature_key'] = hash('sha512', $ref . '200' . $gross . (string)$mid['serverKey']);
putenv('PAYLIST_CB_MANUAL_RELEASE_REF=' . $ref);
putenv('PAYLIST_CB_MANUAL_RELEASE_EVIDENCE=' . $actor . ': ' . $evidence);
$handler = __DIR__ . '/../payment/status-handler.php';
$proc = proc_open([PHP_BINARY, $handler],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname($handler));
if (!is_resource($proc)) { echo "release gagal: handler tidak dapat dimulai\n"; exit(1); }
fwrite($pipes[0], json_encode($payload));
fclose($pipes[0]);
$out = stream_get_contents($pipes[1]); fclose($pipes[1]);
$err = stream_get_contents($pipes[2]); fclose($pipes[2]);
$code = proc_close($proc);
putenv('PAYLIST_CB_MANUAL_RELEASE_REF=');
putenv('PAYLIST_CB_MANUAL_RELEASE_EVIDENCE=');
$alloc2 = paylist_cb_alloc_lookup($db, 'midtrans', $ref);
[$pay] = paylist_cb_resolve_payment($db, 'midtrans', $ref);
$settled = $alloc2 && (string)$alloc2['state'] === 'settled';
if (!$settled && trim((string)$err) !== '') echo 'handler_stderr=' . mb_substr(trim((string)$err), 0, 300) . "\n";
echo 'release ' . ($settled ? 'settled' : 'tidak-settled')
    . ' payment_status=' . (string)($pay['status'] ?? '?')
    . ' alloc_state=' . (string)($alloc2['state'] ?? '?') . " handler_exit=$code\n";
exit($settled ? 0 : 1);
