<?php
// Audit57 — handler notifikasi Midtrans deV2 (sebelumnya tidak ada;
// order_id Snap = payment.midtransReff yang dicatat bayar.php).
// Signature sha512 diverifikasi eksplisit terhadap serverKey DB
// staging; settlement/karantina lewat jalur bersama
// bayarQR/callback_alloc.php (binding alokasi durable, klaim spent
// nominal bersama, state eligible saja termasuk EXPIRED retensi
// D36, retry deadlock). Signature salah = 403 tanpa kredit.
require_once __DIR__ . '/../db_config.php';
require_once __DIR__ . '/../bayarQR/callback_alloc.php';
ini_set('display_errors', '0'); ini_set('log_errors', '1');
header('Content-Type: application/json');
$raw = file_get_contents('php://input');
$data = json_decode((string)$raw);
if (!is_object($data) || !isset($data->order_id, $data->transaction_status, $data->status_code, $data->gross_amount, $data->signature_key)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'payload tidak lengkap']);
    exit;
}
$row = $conn->query("SELECT serverKey, idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
if (!$row || empty($row['serverKey'])) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'server key tidak ditemukan']);
    exit;
}
$sigExpected = hash('sha512', (string)$data->order_id . (string)$data->status_code . (string)$data->gross_amount . (string)$row['serverKey']);
if (!hash_equals($sigExpected, (string)$data->signature_key)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'signature tidak valid']);
    exit;
}
$orderId = (string)$data->order_id;
$transaction = (string)$data->transaction_status;
$fraud = isset($data->fraud_status) ? (string)$data->fraud_status : null;
$isPaid = ($transaction === 'settlement') || ($transaction === 'capture' && $fraud === 'accept');
if ($isPaid) {
    // Audit58: akun tepercaya = idMerchant terkonfigurasi yang
    // serverKey-nya memverifikasi signature; kosong = karantina
    // di exact-check. Field merchant_id bila ada wajib sama.
    $merchantOk = !isset($data->merchant_id)
        || (!empty($row['idMerchant']) && (string)$data->merchant_id === (string)$row['idMerchant']);
    $paidAtTs = null;
    foreach (['settlement_time', 'transaction_time'] as $tf) {
        if (isset($data->$tf) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$data->$tf)) {
            $paidAtTs = (new DateTimeImmutable((string)$data->$tf, new DateTimeZone('Asia/Jakarta')))->getTimestamp();
            break;
        }
    }
    $res = qris_cb_settle($conn, 'midtrans', $orderId, is_numeric($data->gross_amount) ? (float)$data->gross_amount : null, [
        'currency' => isset($data->currency) ? (string)$data->currency : 'IDR',
        'currency_present' => isset($data->currency),
        'currency_required' => true,
        'merchant_ok' => $merchantOk,
        'merchant_account' => (string)($row['idMerchant'] ?? ''),
        'payment_type' => isset($data->payment_type) ? (string)$data->payment_type : '',
        'paid_at_ts' => $paidAtTs,
        'metode' => isset($data->payment_type) && (string)$data->payment_type !== '' ? (string)$data->payment_type : 'Midtrans',
    ]);
    if ($res['outcome'] === 'settled') echo json_encode(['success' => true]);
    elseif ($res['outcome'] === 'duplicate') echo json_encode(['success' => true, 'duplicate' => true]);
    elseif ($res['outcome'] === 'quarantined') echo json_encode(['success' => false, 'quarantined' => true, 'reason' => $res['reason']]);
    else { http_response_code(500); echo json_encode(['success' => false]); }
    exit;
}
if ($transaction === 'expire') {
    $ok = qris_cb_mark_nonpaid($conn, $orderId, 'EXPIRED');
    echo json_encode(['success' => true, 'transitioned' => $ok]);
    exit;
}
if ($transaction === 'cancel' || $transaction === 'deny') {
    $ok = qris_cb_mark_nonpaid($conn, $orderId, 'CANCEL');
    echo json_encode(['success' => true, 'transitioned' => $ok]);
    exit;
}
if ($transaction === 'pending' || $transaction === 'capture') {
    echo json_encode(['success' => true]);
    exit;
}
echo json_encode(['success' => false, 'error' => 'transaction_status tidak dikenal']);
