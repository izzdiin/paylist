<?php
// Audit57 — callback Tripay deV2. Berkas warisan menulis tabel `trx`
// di database `bs` (tidak ada), signature longgar, tanpa kredit dan
// tanpa klaim spent. Sekarang: signature HMAC-SHA256 hash_equals,
// settlement/karantina lewat jalur bersama bayarQR/callback_alloc.php
// (binding alokasi durable, klaim spent nominal bersama, state
// eligible saja, retry deadlock). Kunci dibaca dari DB staging,
// tidak diteruskan sebagai argumen konstruktor.
require_once __DIR__ . '/../bayarQR/callback_alloc.php';
class Tripay {
    protected $api_PKey;
    protected $api_Key;
    protected $merchantCode;
    protected $dbH;
    public function __construct() {
        global $conn;
        if (!($conn instanceof mysqli)) { include __DIR__ . '/../db_config.php'; }
        $this->dbH = $conn;
        $result = $this->dbH->query("SELECT privateKey, apiKey, merchantCode FROM tripay LIMIT 1");
        if ($result && $result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $this->api_PKey = $row['privateKey'];
            $this->api_Key = $row['apiKey'];
            $this->merchantCode = $row['merchantCode'] ?? null;
        } else {
            exit('Kunci API tidak ditemukan dalam database.');
        }
    }
    public function callBack() {
        ini_set('display_errors', '0'); ini_set('log_errors', '1');
header('Content-Type: application/json');
        $json = file_get_contents("php://input");
        $callbackSignature = isset($_SERVER['HTTP_X_CALLBACK_SIGNATURE']) ? (string)$_SERVER['HTTP_X_CALLBACK_SIGNATURE'] : '';
        $signature = hash_hmac('sha256', (string)$json, (string)$this->api_PKey);
        if (!hash_equals($signature, $callbackSignature)) {
            http_response_code(403);
            exit('Signature tidak valid');
        }
        $data = json_decode((string)$json);
        $event = $_SERVER['HTTP_X_CALLBACK_EVENT'] ?? '';
        if ($event !== 'payment_status' || !is_object($data) || !isset($data->merchant_ref, $data->status)) {
            http_response_code(400);
            exit('Event tidak valid');
        }
        $merchantRef = (string)$data->merchant_ref;
        if ($data->status === 'PAID') {
            $amt = null;
            if (isset($data->amount_received) && is_numeric($data->amount_received)) $amt = (float)$data->amount_received;
            elseif (isset($data->total_amount) && is_numeric($data->total_amount)) $amt = (float)$data->total_amount;
            $merchantOk = !isset($data->merchant_code)
                || ($this->merchantCode !== null && (string)$this->merchantCode !== ''
                    && (string)$data->merchant_code === (string)$this->merchantCode);
            // Aritmetika provider persis: total - fee_customer =
            // nominal checkout, amount_received = total - total_fee.
            $arithOk = isset($data->total_amount, $data->fee_customer, $data->amount_received, $data->total_fee)
                && is_numeric($data->total_amount) && is_numeric($data->fee_customer)
                && is_numeric($data->amount_received) && is_numeric($data->total_fee)
                && (int)round((float)$data->amount_received) === (int)round((float)$data->total_amount - (float)$data->total_fee);
            $paidAtTs = isset($data->paid_at) && is_numeric($data->paid_at) && (int)$data->paid_at > 0
                ? (int)$data->paid_at : null;
            $res = qris_cb_settle($this->dbH, 'tripay', $merchantRef, $amt, [
                'currency' => isset($data->currency) ? (string)$data->currency : 'IDR',
                'currency_present' => isset($data->currency),
                'merchant_ok' => $merchantOk,
                'merchant_account' => (string)($this->merchantCode ?? ''),
                'exact_arithmetic_ok' => $arithOk,
                'exact_base_amount' => $arithOk ? (int)round((float)$data->total_amount - (float)$data->fee_customer) : null,
                'payment_type' => isset($data->payment_method_code) ? (string)$data->payment_method_code : '',
                'paid_at_ts' => $paidAtTs,
                'metode' => isset($data->payment_method) && (string)$data->payment_method !== '' ? (string)$data->payment_method : 'Tripay',
            ]);
            if ($res['outcome'] === 'settled') return json_encode(['success' => true]);
            if ($res['outcome'] === 'duplicate') return json_encode(['success' => true, 'duplicate' => true]);
            if ($res['outcome'] === 'quarantined') return json_encode(['success' => false, 'quarantined' => true, 'reason' => $res['reason']]);
            http_response_code(500);
            return json_encode(['success' => false]);
        }
        if ($data->status === 'EXPIRED' || $data->status === 'FAILED') {
            $ok = qris_cb_mark_nonpaid($this->dbH, $merchantRef, $data->status === 'EXPIRED' ? 'EXPIRED' : 'CANCEL');
            return json_encode(['success' => true, 'transitioned' => $ok]);
        }
        if ($data->status === 'UNPAID') {
            return json_encode(['success' => true]);
        }
        return json_encode(['success' => false]);
    }
}
