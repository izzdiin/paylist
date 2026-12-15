#!/usr/bin/env python3
import pathlib, sys
ROOT = pathlib.Path(__file__).parent
def load(p): return (ROOT/p).read_text()
def save(p,s):
    q=ROOT/'patched'/p; q.parent.mkdir(parents=True,exist_ok=True); q.write_text(s)
def rep(s,old,new,label):
    if old not in s: sys.exit(f'PATCH GAGAL {label}')
    return s.replace(old,new,1)

# ---------- deV2 handler: tulis ulang dari bentuk audit59 ----------
dev2 = r'''<?php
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
'''
save('dev2/payment/status-handler.php', dev2)

# ---------- warganet handler: ganti kepala SDK + otoritatif wajib ----------
s = load('wg/payment/status-handler.php')
head_end = s.index('// Petakan status Midtrans ke status internal.')
head = r'''<?php
namespace Midtrans;

// Audit60: handler tidak lagi memakai SDK Notification (yang
// memanggil api.midtrans.com sendiri dengan isProduction
// hardcode). Payload mentah dibaca, signature diverifikasi
// eksplisit, lalu status otoritatif terautentikasi WAJIB untuk
// semua transisi finansial; env UNSET/API gagal = fail-closed
// antrean retry durable + karantina, nol transisi/kredit. Fetch
// otoritatif tanpa lock DB/transaksi terbuka.
require_once('../db_config.php');
if (isset($conn) && $conn instanceof \mysqli) { $conn->query("SET @paylist_writer_version = 2"); } // Audit57 fenced rollback
ini_set('display_errors','0'); ini_set('log_errors','1');
require_once('../paylist/callback_alloc.php'); // Audit57/60: binding + otoritatif + retry
require_once('midtrans-php-master/Midtrans.php'); // hanya Config; Notification tidak dipakai
require_once('../router/routeros_api.class.php');

Config::$isProduction = \paylist_cb_midtrans_is_production();

$result = $conn->query("SELECT serverKey, idMerchant FROM midtrans LIMIT 1");
$midtransMerchantId = null;
if ($result && $result->num_rows > 0) {
    $row = $result->fetch_assoc();
    Config::$serverKey = $row['serverKey'];
    $midtransMerchantId = $row['idMerchant'] ?? null;
} else {
    die("Server key tidak ditemukan dalam database.");
}

$rawInput = php_sapi_name() === 'cli' ? stream_get_contents(STDIN) : file_get_contents('php://input');
$notif = json_decode((string)$rawInput);
if (!is_object($notif) || !isset($notif->order_id, $notif->transaction_status, $notif->status_code, $notif->gross_amount, $notif->signature_key)) {
    http_response_code(400);
    error_log("Status handler: payload tidak lengkap");
    $conn->close();
    exit;
}
$transaction = $notif->transaction_status;
$order_id = $notif->order_id;
$type = $notif->payment_type ?? '';
$gross_amount = isset($notif->gross_amount) ? (float)$notif->gross_amount : 0.0;
$gross_present = isset($notif->gross_amount) && is_numeric($notif->gross_amount);
$currency = isset($notif->currency) ? strtoupper((string)$notif->currency) : 'IDR';
$currency_present = isset($notif->currency);
$merchant_id_cb = isset($notif->merchant_id) ? (string)$notif->merchant_id : null;
$fraud_status = isset($notif->fraud_status) ? $notif->fraud_status : null;
$paid_at_ts = null;
$sig_expected = hash('sha512', (string)$order_id . (string)($notif->status_code ?? '') . (string)($notif->gross_amount ?? '') . Config::$serverKey);
if (!isset($notif->signature_key) || !hash_equals($sig_expected, (string)$notif->signature_key)) {
    http_response_code(403);
    error_log("Status handler: signature tidak valid untuk order " . $order_id);
    $conn->close();
    exit;
}
if (!paylist_cb_midtrans_status_code_ok((string)$transaction, $fraud_status, (string)($notif->status_code ?? ''))) {
    http_response_code(403);
    error_log("Status handler: status_code bertanda tangan tidak cocok transaction_status untuk order " . $order_id);
    $conn->close();
    exit;
}
$payloadSafe = [
    'order_id' => (string)$order_id,
    'status_code' => (string)$notif->status_code,
    'gross_amount' => (string)$notif->gross_amount,
    'transaction_status' => (string)$transaction,
    'fraud_status' => $fraud_status !== null ? (string)$fraud_status : null,
    'currency' => $currency_present ? $currency : null,
    'payment_type' => (string)($type ?? ''),
    'merchant_id' => (string)($merchant_id_cb ?? ''),
    'transaction_id' => isset($notif->transaction_id) ? (string)$notif->transaction_id : '',
];
// Fetch otoritatif: tidak ada transaksi/lock DB terbuka di titik ini.
$auth = paylist_cb_midtrans_authoritative((string)$order_id, (string)Config::$serverKey, (string)($midtransMerchantId ?? ''), $payloadSafe);
if ($auth['state'] !== 'ok') {
    $enqueued = !empty($auth['retryable'])
        ? paylist_cb_retry_enqueue($conn, 'midtrans', (string)$order_id, $payloadSafe, (string)$auth['reason'])
        : false;
    try { [$payQ] = paylist_cb_resolve_payment($conn, 'midtrans', (string)$order_id); } catch (\Throwable $e) { $payQ = null; }
    paylist_cb_quarantine($conn, 'midtrans', (string)$order_id,
        $payQ ? (int)$payQ['id'] : null, $payQ ? $payQ['id_pelanggan'] : null,
        $payQ ? (int)ceil((float)$payQ['tagihan']) : null, $payQ ? (int)ceil((float)$payQ['tagihan']) : null,
        $gross_present ? $gross_amount : null, $currency, (string)$auth['reason']);
    if (!empty($auth['retryable']) && !$enqueued) http_response_code(500);
    error_log("Status handler: otoritatif " . $auth['state'] . " untuk order " . $order_id . " retry=" . ($enqueued ? 'queued' : 'no'));
    $conn->close();
    exit;
}
[$txnSt, $txnWhy] = paylist_cb_bind_txn($conn, 'midtrans', (string)$order_id, (string)($auth['transaction_id'] ?? ''));
if ($txnSt === 'conflict' || $txnSt === 'error') {
    try { [$payQ] = paylist_cb_resolve_payment($conn, 'midtrans', (string)$order_id); } catch (\Throwable $e) { $payQ = null; }
    paylist_cb_quarantine($conn, 'midtrans', (string)$order_id,
        $payQ ? (int)$payQ['id'] : null, $payQ ? $payQ['id_pelanggan'] : null,
        $payQ ? (int)ceil((float)$payQ['tagihan']) : null, $payQ ? (int)ceil((float)$payQ['tagihan']) : null,
        $gross_present ? $gross_amount : null, $currency, (string)$txnWhy);
    error_log("Status handler: transaction_id conflict untuk order " . $order_id);
    $conn->close();
    exit;
}

'''
s = head + s[head_end:]

# blok otoritatif lama di cabang PAID diganti pemakaian $auth kepala
old_auth_start = s.index("    // Audit59: verifikasi otoritatif Status API.")
old_auth_end = s.index("    $authPaidAtTs = $authVerified ? $auth['paid_at_ts'] : null;") + len("    $authPaidAtTs = $authVerified ? $auth['paid_at_ts'] : null;")
s = s[:old_auth_start] + """    // Audit60: otoritatif sudah wajib lolos di kepala handler
    // untuk semua transisi; di sini hanya hasilnya dipakai.
    $authVerified = true;
    $authPaidAtTs = $auth['paid_at_ts'];""" + s[old_auth_end:]

# status Unknown/refund: karantina, jangan UPDATE status='Unknown'
s = rep(s, """if ($status !== 'PAID') {""",
"""if ($status === 'Unknown') {
    paylist_cb_quarantine($conn, 'midtrans', (string)$order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), (int)ceil((float)$pay['tagihan']), $gross_present ? $gross_amount : null, $currency, 'transaction_status ' . (string)$transaction . ' di luar kebijakan otomatis — karantina manual');
    $conn->close();
    exit;
}
if ($status !== 'PAID') {""", 'wg unknown karantina')
# nonpaid selesai -> retry done
s = rep(s, """    $stmt->execute();
    $stmt->close();
    $conn->close();
    exit;
}

// --- Jalur lunas (PAID) ---""",
"""    $stmt->execute();
    $stmt->close();
    paylist_cb_retry_finish($conn, 'midtrans', (string)$order_id, 'done', 'transisi non-lunas otoritatif');
    $conn->close();
    exit;
}

// --- Jalur lunas (PAID) ---""", 'wg nonpaid retry done')
s = rep(s, "    $conn->commit();\n    break;",
    "    $conn->commit();\n    paylist_cb_retry_finish($conn, 'midtrans', (string)$order_id, 'done', 'settled otoritatif');\n    break;",
    'wg settled retry done')
save('wg/payment/status-handler.php', s)
print('patch handler OK')
