#!/usr/bin/env python3
import pathlib, sys
ROOT = pathlib.Path(__file__).parent / 'patched'
def patch(path, pairs):
    p = ROOT/path
    s = p.read_bytes().decode('utf-8','surrogateescape')
    for old,new in pairs:
        n=s.count(old)
        if n!=1:
            print(f'ANCHOR FAIL {path} count={n}: {old[:140]!r}'); sys.exit(1)
        s=s.replace(old,new)
    p.write_bytes(s.encode('utf-8','surrogateescape'))
    print('patched',path)

# ---- deV2 handler ----
patch('dev2/payment/status-handler.php', [
("""$orderId = (string)$data->order_id;
$transaction = (string)$data->transaction_status;
$fraud = isset($data->fraud_status) ? (string)$data->fraud_status : null;
$isPaid = ($transaction === 'settlement') || ($transaction === 'capture' && $fraud === 'accept');""",
"""$orderId = (string)$data->order_id;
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
$isPaid = ($transaction === 'settlement') || ($transaction === 'capture' && $fraud === 'accept');"""),
("""    $merchantOk = !isset($data->merchant_id)
        || (!empty($row['idMerchant']) && (string)$data->merchant_id === (string)$row['idMerchant']);
    $paidAtTs = null;
    foreach (['settlement_time', 'transaction_time'] as $tf) {
        if (isset($data->$tf) && preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', (string)$data->$tf)) {
            $paidAtTs = (new DateTimeImmutable((string)$data->$tf, new DateTimeZone('Asia/Jakarta')))->getTimestamp();
            break;
        }
    }""",
"""    $merchantOk = !isset($data->merchant_id)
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
    }"""),
("""        'payment_type' => isset($data->payment_type) ? (string)$data->payment_type : '',
        'paid_at_ts' => $paidAtTs,""",
"""        'payment_type' => $authVerified && ($auth['payment_type'] ?? '') !== '' ? (string)$auth['payment_type']
            : (isset($data->payment_type) ? (string)$data->payment_type : ''),
        'authoritative_verified' => $authVerified,
        'authoritative_paid_at_ts' => $authVerified ? $auth['paid_at_ts'] : null,
        'authoritative_reject_reason' => $authReject,"""),
])

# ---- wg handler ----
patch('wg/payment/status-handler.php', [
("""$merchant_id_cb = isset($notif->merchant_id) ? (string)$notif->merchant_id : null;
$fraud_status = isset($notif->fraud_status) ? $notif->fraud_status : null;""",
"""$merchant_id_cb = isset($notif->merchant_id) ? (string)$notif->merchant_id : null;
$fraud_status = isset($notif->fraud_status) ? $notif->fraud_status : null;
// Audit59: paid_at payload tak bertanda tangan tidak dipakai;
// variabel dipertahankan null agar jalur lama tidak mengklaimnya.
$paid_at_ts = null;"""),
("""if (!isset($notif->signature_key) || !hash_equals($sig_expected, (string)$notif->signature_key)) {
    http_response_code(403);
    error_log("Status handler: signature tidak valid untuk order " . $order_id);
    $conn->close();
    exit;
}""",
"""if (!isset($notif->signature_key) || !hash_equals($sig_expected, (string)$notif->signature_key)) {
    http_response_code(403);
    error_log("Status handler: signature tidak valid untuk order " . $order_id);
    $conn->close();
    exit;
}
// Audit59: transaction_status/fraud_status tak bertanda tangan;
// status_code bertanda tangan wajib cocok kelas status diklaim.
if (!paylist_cb_midtrans_status_code_ok((string)$transaction, $fraud_status, (string)($notif->status_code ?? ''))) {
    http_response_code(403);
    error_log("Status handler: status_code bertanda tangan tidak cocok transaction_status untuk order " . $order_id);
    $conn->close();
    exit;
}"""),
("""    // Audit58 exact: binding checkout + nominal persis + akun.
    $exactOpts = [
        'merchant_account' => (string)($midtransMerchantId ?? ''),
        'merchant_field_ok' => $merchant_id_cb === null
            || ($midtransMerchantId !== null && (string)$midtransMerchantId !== '' && $merchant_id_cb === (string)$midtransMerchantId),
        'currency_present' => $currency_present,
        'currency_required' => true,
        'payment_type' => (string)($type ?? ''),
        'paid_at_ts' => $paid_at_ts,
    ];""",
"""    // Audit59: verifikasi otoritatif Status API. Capture wajib
    // otoritatif (fraud_status tak bertanda tangan); settlement
    // dengan sumber terkonfigurasi wajib cocok; tanpa sumber
    // hanya inti bertanda tangan + binding persis dan paid_at
    // payload tidak pernah melewati klaim lintas kanal.
    $auth = paylist_cb_midtrans_authoritative((string)$order_id, (string)Config::$serverKey, (string)($midtransMerchantId ?? ''), [
        'gross_amount' => $notif->gross_amount ?? null,
        'transaction_status' => (string)$transaction,
        'currency' => $currency_present ? $currency : null,
        'payment_type' => (string)($type ?? ''),
        'merchant_id' => (string)($merchant_id_cb ?? ''),
    ]);
    $authVerified = ($auth['state'] === 'ok');
    $authReject = null;
    if ((string)$transaction === 'capture' && !$authVerified) {
        $authReject = 'capture Midtrans tanpa verifikasi otoritatif (' . $auth['state'] . '): fraud_status tak bertanda tangan tidak mengotorisasi settlement — karantina manual';
    } elseif ($auth['state'] === 'mismatch' || $auth['state'] === 'unavailable') {
        $authReject = (string)$auth['reason'];
    }
    if ($authReject !== null) {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), (int)ceil((float)$pay['tagihan']), $gross_present ? $gross_amount : null, $currency, $authReject);
        $conn->close(); exit;
    }
    $authPaidAtTs = $authVerified ? $auth['paid_at_ts'] : null;
    // Audit58 exact: binding checkout + nominal persis + akun.
    $exactOpts = [
        'provider' => 'midtrans',
        'merchant_account' => (string)($midtransMerchantId ?? ''),
        'merchant_field_ok' => $merchant_id_cb === null
            || ($midtransMerchantId !== null && (string)$midtransMerchantId !== '' && $merchant_id_cb === (string)$midtransMerchantId),
        'currency_present' => $currency_present,
        'currency_required' => true,
        'payment_type' => $authVerified && ($auth['payment_type'] ?? '') !== '' ? (string)$auth['payment_type'] : (string)($type ?? ''),
        'authoritative_verified' => $authVerified,
        'authoritative_paid_at_ts' => $authPaidAtTs,
    ];"""),
("""[$cbClaimOk, $cbClaimWhy] = paylist_cb_plant_claims($conn, $cbAmounts, 'midtrans', (int)$payLocked['id'], $order_id, $paid_at_ts);""",
"""[$cbClaimOk, $cbClaimWhy] = paylist_cb_plant_claims($conn, $cbAmounts, 'midtrans', (int)$payLocked['id'], $order_id, $authPaidAtTs ?? null);"""),
])
# wg: hapus parsing paid_at payload lama (blok foreach settlement_time)
p=ROOT/'wg/payment/status-handler.php'
s=p.read_bytes().decode('utf-8','surrogateescape')
old="""$paid_at_ts = null;
foreach (['settlement_time', 'transaction_time'] as $tf) {
    if (isset($notif->$tf) && preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', (string)$notif->$tf)) {
        $paid_at_ts = (new \\DateTimeImmutable((string)$notif->$tf, new \\DateTimeZone('Asia/Jakarta')))->getTimestamp();
        break;
    }
}
"""
assert s.count(old)==1, s.count(old)
s=s.replace(old,"")
p.write_bytes(s.encode('utf-8','surrogateescape'))
print('removed wg payload paid_at parsing')
print('OK')
