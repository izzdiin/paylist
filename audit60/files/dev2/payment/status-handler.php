<?php
// Audit57/59/60 — handler notifikasi Midtrans deV2 staging.
// Signature sha512 diverifikasi eksplisit terhadap serverKey DB
// staging. Audit60: status otoritatif terautentikasi WAJIB untuk
// semua transisi finansial (settlement/capture/pending/expire/
// cancel/deny); env UNSET/API gagal = fail-closed antrean retry
// durable + karantina terlihat, nol transisi/kredit. Fetch
// otoritatif dilakukan TANPA lock DB/transaksi terbuka.
// Settlement/karantina lewat bayarQR/callback_alloc.php (binding
// checkout immutable invoice/account/amount, klaim spent, EXPIRED
// eligible D36 tepat sekali, ambigu karantina).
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
if (!qris_cb_midtrans_status_code_ok($transaction, $fraud, (string)$data->status_code)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'status_code bertanda tangan tidak cocok transaction_status yang diklaim']);
    exit;
}
$payloadSafe = [
    'order_id' => $orderId,
    'status_code' => (string)$data->status_code,
    'gross_amount' => (string)$data->gross_amount,
    'transaction_status' => $transaction,
    'fraud_status' => $fraud,
    'currency' => isset($data->currency) ? (string)$data->currency : null,
    'payment_type' => isset($data->payment_type) ? (string)$data->payment_type : '',
    'merchant_id' => isset($data->merchant_id) ? (string)$data->merchant_id : '',
    'transaction_id' => isset($data->transaction_id) ? (string)$data->transaction_id : '',
];
// Fetch otoritatif: tidak ada transaksi/lock DB terbuka di titik ini.
$auth = qris_cb_midtrans_authoritative($orderId, (string)$row['serverKey'], (string)($row['idMerchant'] ?? ''), $payloadSafe);
if ($auth['state'] !== 'ok') {
    $enqueued = !empty($auth['retryable'])
        ? qris_cb_retry_enqueue($conn, 'midtrans', $orderId, $payloadSafe, (string)$auth['reason'])
        : false;
    [$pidQ] = qris_cb_resolve($conn, $orderId);
    qris_cb_quarantine($conn, 'midtrans', $orderId, $pidQ, null, null, null,
        is_numeric($data->gross_amount) ? (float)$data->gross_amount : null,
        isset($data->currency) ? (string)$data->currency : 'IDR', (string)$auth['reason']);
    if (!empty($auth['retryable']) && !$enqueued) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'retry durable gagal dicatat']);
        exit;
    }
    echo json_encode(['success' => false, 'quarantined' => true, 'retry_queued' => $enqueued, 'reason' => (string)$auth['reason']]);
    exit;
}
[$txnSt, $txnWhy] = qris_cb_bind_txn($conn, 'midtrans', $orderId, (string)($auth['transaction_id'] ?? ''));
if ($txnSt === 'conflict' || $txnSt === 'error') {
    [$pidQ] = qris_cb_resolve($conn, $orderId);
    qris_cb_quarantine($conn, 'midtrans', $orderId, $pidQ, null, null, null,
        is_numeric($data->gross_amount) ? (float)$data->gross_amount : null,
        isset($data->currency) ? (string)$data->currency : 'IDR', (string)$txnWhy);
    echo json_encode(['success' => false, 'quarantined' => true, 'reason' => (string)$txnWhy]);
    exit;
}
$isPaid = !empty($auth['is_paid']);
if ($isPaid) {
    $merchantOk = !isset($data->merchant_id)
        || (!empty($row['idMerchant']) && (string)$data->merchant_id === (string)$row['idMerchant']);
    $res = qris_cb_settle($conn, 'midtrans', $orderId, is_numeric($data->gross_amount) ? (float)$data->gross_amount : null, [
        'currency' => isset($data->currency) ? (string)$data->currency : 'IDR',
        'currency_present' => isset($data->currency),
        'currency_required' => true,
        'merchant_ok' => $merchantOk,
        'merchant_account' => (string)($row['idMerchant'] ?? ''),
        'payment_type' => ($auth['payment_type'] ?? '') !== '' ? (string)$auth['payment_type']
            : (isset($data->payment_type) ? (string)$data->payment_type : ''),
        'authoritative_verified' => true,
        'authoritative_paid_at_ts' => $auth['paid_at_ts'],
        'metode' => isset($data->payment_type) && (string)$data->payment_type !== '' ? (string)$data->payment_type : 'Midtrans',
    ]);
    if ($res['outcome'] === 'settled') {
        qris_cb_retry_finish($conn, 'midtrans', $orderId, 'done', 'settled otoritatif');
        echo json_encode(['success' => true]);
    } elseif ($res['outcome'] === 'duplicate') {
        qris_cb_retry_finish($conn, 'midtrans', $orderId, 'done', 'duplikat tepat sekali');
        echo json_encode(['success' => true, 'duplicate' => true]);
    } elseif ($res['outcome'] === 'quarantined') {
        echo json_encode(['success' => false, 'quarantined' => true, 'reason' => $res['reason']]);
    } else { http_response_code(500); echo json_encode(['success' => false]); }
    exit;
}
if ($transaction === 'expire') {
    $ok = qris_cb_mark_nonpaid($conn, $orderId, 'EXPIRED');
    if ($ok) qris_cb_retry_finish($conn, 'midtrans', $orderId, 'done', 'expire otoritatif');
    else qris_cb_retry_finish($conn, 'midtrans', $orderId, 'quarantined', 'transisi EXPIRED gagal (snapshot/deadline D36 tidak terbukti) — karantina manual');
    echo json_encode(['success' => true, 'transitioned' => $ok]);
    exit;
}
if ($transaction === 'cancel' || $transaction === 'deny' || ($transaction === 'capture' && $fraud === 'deny')) {
    $ok = qris_cb_mark_nonpaid($conn, $orderId, 'CANCEL');
    if ($ok) qris_cb_retry_finish($conn, 'midtrans', $orderId, 'done', 'cancel/deny otoritatif');
    else qris_cb_retry_finish($conn, 'midtrans', $orderId, 'quarantined', 'transisi CANCEL gagal — karantina manual');
    echo json_encode(['success' => true, 'transitioned' => $ok]);
    exit;
}
if ($transaction === 'pending' || $transaction === 'capture') {
    // pending / capture-challenge terverifikasi otoritatif: tanpa
    // transisi kredit; state tagihan tidak diturunkan.
    qris_cb_retry_finish($conn, 'midtrans', $orderId, 'done', 'pending/challenge otoritatif');
    echo json_encode(['success' => true]);
    exit;
}
// refund/partial_refund/lainnya: finansial tetapi di luar kebijakan
// otomatis — karantina manual durable, tanpa transisi.
[$pidQ] = qris_cb_resolve($conn, $orderId);
qris_cb_quarantine($conn, 'midtrans', $orderId, $pidQ, null, null, null,
    is_numeric($data->gross_amount) ? (float)$data->gross_amount : null,
    isset($data->currency) ? (string)$data->currency : 'IDR',
    'transaction_status ' . $transaction . ' di luar kebijakan otomatis — karantina manual');
echo json_encode(['success' => false, 'quarantined' => true, 'reason' => 'di luar kebijakan otomatis']);
