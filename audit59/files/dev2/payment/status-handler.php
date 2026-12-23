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
// Audit59: transaction_status/fraud_status tak bertanda tangan.
// status_code yang bertanda tangan wajib cocok kelas status yang
// diklaim; klaim settlement dari payload pending (201) yang
// diubah field statusnya ditolak walau signature tetap valid.
if (!qris_cb_midtrans_status_code_ok($transaction, $fraud, (string)$data->status_code)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'status_code bertanda tangan tidak cocok transaction_status yang diklaim']);
    exit;
}
$isPaid = ($transaction === 'settlement') || ($transaction === 'capture' && $fraud === 'accept');
if ($isPaid) {
    // Audit58: akun tepercaya = idMerchant terkonfigurasi yang
    // serverKey-nya memverifikasi signature; kosong = karantina
    // di exact-check. Field merchant_id bila ada wajib sama.
    $merchantOk = !isset($data->merchant_id)
        || (!empty($row['idMerchant']) && (string)$data->merchant_id === (string)$row['idMerchant']);
    // Audit59: settlement_time/transaction_time payload TIDAK
    // dibaca sebagai bukti (tak bertanda tangan). paid_at hanya
    // dari Status API otoritatif; capture wajib otoritatif karena
    // fraud_status tak bertanda tangan; settlement dengan sumber
    // otoritatif terkonfigurasi wajib cocok, tanpa sumber hanya
    // inti bertanda tangan + binding persis (paid_at tak dipakai).
    $auth = qris_cb_midtrans_authoritative($orderId, (string)$row['serverKey'], (string)($row['idMerchant'] ?? ''), [
        'gross_amount' => $data->gross_amount,
        'transaction_status' => $transaction,
        'currency' => isset($data->currency) ? (string)$data->currency : null,
        'payment_type' => isset($data->payment_type) ? (string)$data->payment_type : '',
        'merchant_id' => isset($data->merchant_id) ? (string)$data->merchant_id : '',
    ]);
    $authVerified = ($auth['state'] === 'ok');
    $authReject = null;
    if ($transaction === 'capture' && !$authVerified) {
        $authReject = 'capture Midtrans tanpa verifikasi otoritatif (' . $auth['state'] . '): fraud_status tak bertanda tangan tidak mengotorisasi settlement — karantina manual';
    } elseif ($auth['state'] === 'mismatch' || $auth['state'] === 'unavailable') {
        $authReject = (string)$auth['reason'];
    }
    $res = qris_cb_settle($conn, 'midtrans', $orderId, is_numeric($data->gross_amount) ? (float)$data->gross_amount : null, [
        'currency' => isset($data->currency) ? (string)$data->currency : 'IDR',
        'currency_present' => isset($data->currency),
        'currency_required' => true,
        'merchant_ok' => $merchantOk,
        'merchant_account' => (string)($row['idMerchant'] ?? ''),
        'payment_type' => $authVerified && ($auth['payment_type'] ?? '') !== '' ? (string)$auth['payment_type']
            : (isset($data->payment_type) ? (string)$data->payment_type : ''),
        'authoritative_verified' => $authVerified,
        'authoritative_paid_at_ts' => $authVerified ? $auth['paid_at_ts'] : null,
        'authoritative_reject_reason' => $authReject,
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
