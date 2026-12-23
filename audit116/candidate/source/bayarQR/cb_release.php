<?php
// Audit61 B2 — pelepasan manual berbukti dana callback EXPIRED
// sesudah deadline/retensi D36 (deV2 staging, CLI saja).
// Pakai: php cb_release.php <provider_ref> <aktor> <bukti...>
// Syarat: alokasi callback quarantined origin=checkout, bukti
// operator wajib, status otoritatif Midtrans PAID terverifikasi
// ulang di sini (tanpa lock DB saat fetch), binding immutable +
// nominal persis + klaim spent + tepat-sekali tetap ditegakkan
// qris_cb_settle. Hanya eligibilitas deadline yang dilewati.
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
$alloc = qris_cb_alloc_lookup($db, 'midtrans', $ref);
if (!$alloc || (string)($alloc['state'] ?? '') !== 'quarantined'
    || (string)($alloc['origin'] ?? '') !== 'checkout'
    || (int)($alloc['amount_expected'] ?? 0) <= 0) {
    echo "release ditolak: alokasi bukan karantina checkout berbinding persis\n";
    exit(1);
}
$mid = $db->query("SELECT serverKey, idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
if (!$mid || empty($mid['serverKey'])) { echo "release ditolak: server key tidak ditemukan\n"; exit(1); }
$gross = number_format((float)$alloc['amount_expected'], 2, '.', '');
$cb = ['order_id' => $ref, 'status_code' => '200', 'gross_amount' => $gross,
       'transaction_status' => 'settlement', 'fraud_status' => null,
       'currency' => 'IDR', 'payment_type' => '',
       'merchant_id' => (string)($mid['idMerchant'] ?? ''), 'transaction_id' => ''];
$auth = qris_cb_midtrans_authoritative($ref, (string)$mid['serverKey'], (string)($mid['idMerchant'] ?? ''), $cb);
if ($auth['state'] !== 'ok' || empty($auth['is_paid'])) {
    echo "release ditolak: status otoritatif bukan PAID terverifikasi (" . (string)$auth['state'] . ")\n";
    exit(1);
}
[$txnSt, $txnWhy] = qris_cb_bind_txn($db, 'midtrans', $ref, (string)($auth['transaction_id'] ?? ''));
if ($txnSt === 'conflict' || $txnSt === 'error') {
    echo "release ditolak: " . (string)$txnWhy . "\n";
    exit(1);
}
$res = qris_cb_settle($db, 'midtrans', $ref, (float)$alloc['amount_expected'], [
    'currency' => 'IDR', 'currency_present' => true, 'currency_required' => true,
    'merchant_ok' => true, 'merchant_account' => (string)($mid['idMerchant'] ?? ''),
    'payment_type' => (string)($auth['payment_type'] ?? ''),
    'authoritative_verified' => true,
    'authoritative_paid_at_ts' => $auth['paid_at_ts'],
    'authoritative_txn_id' => (string)($auth['transaction_id'] ?? ''),
    'manual_release_evidence' => $actor . ': ' . $evidence,
    'metode' => 'Midtrans',
]);
echo 'release ' . $res['outcome'] . ' ' . (string)($res['reason'] ?? '') . "\n";
exit($res['outcome'] === 'settled' || $res['outcome'] === 'duplicate' ? 0 : 1);
