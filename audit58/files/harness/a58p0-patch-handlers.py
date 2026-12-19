#!/usr/bin/env python3
import pathlib, sys
W = pathlib.Path.home()/"workspace/pl28d-work/mvp-p1/audit58-work/patched"
def rep(path, old, new, n=1):
    s = path.read_text(); c = s.count(old)
    if c != n:
        print(f"FAIL {path} count={c} expect={n} :: {old[:110]!r}"); sys.exit(1)
    path.write_text(s.replace(old, new)); print(f"OK {path.name} :: {old[:60]!r}")

# ---------- deV2 Midtrans ----------
p = W/"dev2/payment/status-handler.php"
rep(p, """    $merchantOk = !isset($data->merchant_id) || empty($row['idMerchant'])
        || (string)$data->merchant_id === (string)$row['idMerchant'];
    $res = qris_cb_settle($conn, 'midtrans', $orderId, is_numeric($data->gross_amount) ? (float)$data->gross_amount : null, [
        'currency' => isset($data->currency) ? (string)$data->currency : 'IDR',
        'merchant_ok' => $merchantOk,""",
"""    // Audit58: akun tepercaya = idMerchant terkonfigurasi yang
    // serverKey-nya memverifikasi signature; kosong = karantina
    // di exact-check. Field merchant_id bila ada wajib sama.
    $merchantOk = !isset($data->merchant_id)
        || (!empty($row['idMerchant']) && (string)$data->merchant_id === (string)$row['idMerchant']);
    $paidAtTs = null;
    foreach (['settlement_time', 'transaction_time'] as $tf) {
        if (isset($data->$tf) && preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', (string)$data->$tf)) {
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
        'paid_at_ts' => $paidAtTs,""")

# ---------- deV2 Tripay ----------
p = W/"dev2/payment/Tripay.php"
rep(p, """            $merchantOk = !isset($data->merchant_code) || $this->merchantCode === null
                || (string)$this->merchantCode === '' || (string)$data->merchant_code === (string)$this->merchantCode;
            $res = qris_cb_settle($this->dbH, 'tripay', $merchantRef, $amt, [
                'currency' => isset($data->currency) ? (string)$data->currency : 'IDR',
                'merchant_ok' => $merchantOk,""",
"""            $merchantOk = !isset($data->merchant_code)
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
                'payment_type' => isset($data->payment_method_code) ? (string)$data->payment_method_code : '',
                'paid_at_ts' => $paidAtTs,""")
# arith perlu cek total-fee_customer == expected: dilakukan exact_check paid<=expected saja kurang.
# Tambahkan opts exact_base_amount dari handler.
s = p.read_text()
s = s.replace("'exact_arithmetic_ok' => $arithOk,",
              "'exact_arithmetic_ok' => $arithOk,\n                'exact_base_amount' => $arithOk ? (int)round((float)$data->total_amount - (float)$data->fee_customer) : null,")
p.write_text(s)

# exact_check: exact_base_amount wajib == expected bila arithmetic dipakai
for pth, pre in [(W/"dev2/bayarQR/callback_alloc.php","qris"), (W/"wg/paylist/callback_alloc.php","paylist")]:
    rep(pth, """    $exact = ($paidI === $expected)
        || (!empty($opts['exact_arithmetic_ok']) && $paidI <= $expected)""",
    """    $exact = ($paidI === $expected)
        || (!empty($opts['exact_arithmetic_ok']) && isset($opts['exact_base_amount'])
            && (int)$opts['exact_base_amount'] === $expected && $paidI <= $expected)""")

# ---------- wg Tripay ----------
p = W/"wg/payment/Tripay.php"
rep(p, """                    $cbQuarantine = function ($reason) use ($merchantRef, $pay0, $amtCallback, $currencyCb) {
                        paylist_cb_quarantine($this->dbH, 'tripay', $merchantRef, (int)$pay0['id'], $pay0['id_pelanggan'], (int)ceil((float)$pay0['tagihan']), paylist_cb_expected($pay0), $amtCallback, $currencyCb, $reason);
                        return json_encode(['success' => false, 'quarantined' => true, 'reason' => $reason], JSON_PRETTY_PRINT);
                    };
                    if ($merchantCodeCb !== null && $this->merchantCode !== null && (string)$this->merchantCode !== '' && $merchantCodeCb !== (string)$this->merchantCode) {
                        return $cbQuarantine('merchant_code callback beda dari akun merchant terdaftar — karantina manual');
                    }
                    if ($currencyCb !== 'IDR') {
                        return $cbQuarantine('mata uang callback bukan IDR — karantina manual');
                    }
                    if ($amtCallback === null || !paylist_cb_amount_ok($pay0, $amtCallback)) {
                        return $cbQuarantine('nominal terbayar hilang/kurang/beda jauh dari tagihan terikat — karantina manual');
                    }""",
"""                    $cbQuarantine = function ($reason) use ($merchantRef, $pay0, $amtCallback, $currencyCb) {
                        paylist_cb_quarantine($this->dbH, 'tripay', $merchantRef, (int)$pay0['id'], $pay0['id_pelanggan'], (int)ceil((float)$pay0['tagihan']), (int)ceil((float)$pay0['tagihan']), $amtCallback, $currencyCb, $reason);
                        return json_encode(['success' => false, 'quarantined' => true, 'reason' => $reason], JSON_PRETTY_PRINT);
                    };
                    if ($currencyCb !== 'IDR') {
                        return $cbQuarantine('mata uang callback bukan IDR — karantina manual');
                    }
                    // Audit58 exact: binding checkout + nominal persis
                    // + akun merchant; aritmetika Tripay persis bila
                    // field fee dinyatakan.
                    $arithOk = isset($data->total_amount, $data->fee_customer, $data->amount_received, $data->total_fee)
                        && is_numeric($data->total_amount) && is_numeric($data->fee_customer)
                        && is_numeric($data->amount_received) && is_numeric($data->total_fee)
                        && (int)round((float)$data->amount_received) === (int)round((float)$data->total_amount - (float)$data->total_fee);
                    $paidAtTs = isset($data->paid_at) && is_numeric($data->paid_at) && (int)$data->paid_at > 0
                        ? (int)$data->paid_at : null;
                    $exactOpts = [
                        'merchant_account' => (string)($this->merchantCode ?? ''),
                        'merchant_field_ok' => $merchantCodeCb === null
                            || ($this->merchantCode !== null && (string)$this->merchantCode !== '' && $merchantCodeCb === (string)$this->merchantCode),
                        'currency_present' => isset($data->currency),
                        'exact_arithmetic_ok' => $arithOk,
                        'exact_base_amount' => $arithOk ? (int)round((float)$data->total_amount - (float)$data->fee_customer) : null,
                        'payment_type' => isset($data->payment_method_code) ? (string)$data->payment_method_code : '',
                        'paid_at_ts' => $paidAtTs,
                    ];
                    try { $alloc0 = paylist_cb_alloc_lookup($this->dbH, 'tripay', $merchantRef); }
                    catch (Throwable $e) { $alloc0 = null; }
                    [$exactOk, $exactWhy] = paylist_cb_exact_check($pay0, $amtCallback, $alloc0, $exactOpts);
                    if (!$exactOk) return $cbQuarantine((string)$exactWhy);""")
rep(p, """                        if (!paylist_cb_amount_ok($rowPayment, $amtCallback)) {
                            $this->dbH->rollback();
                            return $cbQuarantine('nominal terbayar beda dari tagihan terikat terkunci — karantina manual');
                        }""",
"""                        [$exactOk2, $exactWhy2] = paylist_cb_exact_check($rowPayment, $amtCallback, $alloc0, $exactOpts);
                        if (!$exactOk2) {
                            $this->dbH->rollback();
                            return $cbQuarantine((string)$exactWhy2);
                        }""")
s = p.read_text()
s = s.replace("paylist_cb_expected($rowPayment), $amtCallback, $currencyCb, 'tagihan sudah PAID",
              "(int)ceil((float)$tagihan), $amtCallback, $currencyCb, 'tagihan sudah PAID")
s = s.replace("paylist_cb_expected($rowPayment), $amtCallback, $currencyCb, 'ledger pemasukan",
              "(int)ceil((float)$tagihan), $amtCallback, $currencyCb, 'ledger pemasukan")
s = s.replace("paylist_cb_alloc_bind($this->dbH, 'tripay', $merchantRef, (int)$rowPayment['id'], $idPelanggan, (int)ceil((float)$tagihan), paylist_cb_expected($rowPayment), $amtCallback, $currencyCb, 'settled'",
              "paylist_cb_alloc_bind($this->dbH, 'tripay', $merchantRef, (int)$rowPayment['id'], $idPelanggan, (int)ceil((float)$tagihan), (int)$alloc0['amount_expected'], $amtCallback, $currencyCb, 'settled'")
s = s.replace("paylist_cb_plant_claims($this->dbH, $cbAmounts, 'tripay', (int)$rowPayment['id'], $merchantRef)",
              "paylist_cb_plant_claims($this->dbH, $cbAmounts, 'tripay', (int)$rowPayment['id'], $merchantRef, $paidAtTs)")
p.write_text(s); print("OK wg tripay bind/plant")

# ---------- wg Midtrans ----------
p = W/"wg/payment/status-handler.php"
rep(p, """$currency = isset($notif->currency) ? strtoupper((string)$notif->currency) : 'IDR';""",
"""$currency = isset($notif->currency) ? strtoupper((string)$notif->currency) : 'IDR';
$currency_present = isset($notif->currency);
$paid_at_ts = null;
foreach (['settlement_time', 'transaction_time'] as $tf) {
    if (isset($notif->$tf) && preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', (string)$notif->$tf)) {
        $paid_at_ts = (new DateTimeImmutable((string)$notif->$tf, new DateTimeZone('Asia/Jakarta')))->getTimestamp();
        break;
    }
}""")
rep(p, """    if ($merchant_id_cb !== null && $midtransMerchantId !== null && (string)$midtransMerchantId !== '' && $merchant_id_cb !== (string)$midtransMerchantId) {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), paylist_cb_expected($pay), $gross_present ? $gross_amount : null, $currency, 'merchant_id callback beda dari akun merchant terdaftar — karantina manual');
        $conn->close(); exit;
    }
    if ($currency !== 'IDR') {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), paylist_cb_expected($pay), $gross_present ? $gross_amount : null, $currency, 'mata uang callback bukan IDR — karantina manual');
        $conn->close(); exit;
    }
    if (!$gross_present || !paylist_cb_amount_ok($pay, $gross_amount)) {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), paylist_cb_expected($pay), $gross_present ? $gross_amount : null, $currency, 'nominal terbayar hilang/kurang/beda jauh dari tagihan terikat — karantina manual');
        error_log("Status handler: nominal tidak cocok untuk order " . $order_id);
        $conn->close(); exit;
    }""",
"""    if ($currency !== 'IDR') {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), (int)ceil((float)$pay['tagihan']), $gross_present ? $gross_amount : null, $currency, 'mata uang callback bukan IDR — karantina manual');
        $conn->close(); exit;
    }
    // Audit58 exact: binding checkout + nominal persis + akun.
    $exactOpts = [
        'merchant_account' => (string)($midtransMerchantId ?? ''),
        'merchant_field_ok' => $merchant_id_cb === null
            || ($midtransMerchantId !== null && (string)$midtransMerchantId !== '' && $merchant_id_cb === (string)$midtransMerchantId),
        'currency_present' => $currency_present,
        'currency_required' => true,
        'payment_type' => (string)($type ?? ''),
        'paid_at_ts' => $paid_at_ts,
    ];
    try { $alloc0 = paylist_cb_alloc_lookup($conn, 'midtrans', $order_id); }
    catch (Throwable $e) { $alloc0 = null; }
    [$exactOk, $exactWhy] = paylist_cb_exact_check($pay, $gross_present ? $gross_amount : null, $alloc0, $exactOpts);
    if (!$exactOk) {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), (int)ceil((float)$pay['tagihan']), $gross_present ? $gross_amount : null, $currency, (string)$exactWhy);
        error_log("Status handler: exact-check gagal untuk order " . $order_id);
        $conn->close(); exit;
    }""")
s = p.read_text()
# sisa amount_ok terkunci + bind expected + plant paid_at + quarantine expected dasar
import re
s2 = re.sub(r"if \(!paylist_cb_amount_ok\(\$payLocked, \$gross_amount\)\) \{\n(.*?)\n\}",
"""[$exactOk2, $exactWhy2] = paylist_cb_exact_check($payLocked, $gross_amount, $alloc0, $exactOpts);
if (!$exactOk2) {\\1
}""", s, flags=re.S)
assert s2 != s, "wg midtrans locked amount_ok"
s = s2
s = s.replace("paylist_cb_expected($payLocked), $gross_amount, $currency, 'nominal terbayar beda dari tagihan terikat terkunci — karantina manual'",
              "(int)ceil((float)$payLocked['tagihan']), $gross_amount, $currency, (string)$exactWhy2")
s = s.replace("paylist_cb_expected($payLocked), $gross_amount, $currency, 'tagihan sudah PAID",
              "(int)ceil((float)$payLocked['tagihan']), $gross_amount, $currency, 'tagihan sudah PAID")
s = s.replace("paylist_cb_expected($payLocked), $gross_amount, $currency, 'state tagihan",
              "(int)ceil((float)$payLocked['tagihan']), $gross_amount, $currency, 'state tagihan")
s = s.replace("paylist_cb_expected($payLocked), $gross_amount, $currency, 'ledger pemasukan",
              "(int)ceil((float)$payLocked['tagihan']), $gross_amount, $currency, 'ledger pemasukan")
s = s.replace("paylist_cb_alloc_bind($conn, 'midtrans', $order_id, (int)$payLocked['id'], $payLocked['id_pelanggan'], (int)ceil((float)$payLocked['tagihan']), paylist_cb_expected($payLocked), $gross_amount, $currency, 'settled'",
              "paylist_cb_alloc_bind($conn, 'midtrans', $order_id, (int)$payLocked['id'], $payLocked['id_pelanggan'], (int)ceil((float)$payLocked['tagihan']), (int)$alloc0['amount_expected'], $gross_amount, $currency, 'settled'")
s = s.replace("paylist_cb_plant_claims($conn, $cbAmounts, 'midtrans', (int)$payLocked['id'], $order_id)",
              "paylist_cb_plant_claims($conn, $cbAmounts, 'midtrans', (int)$payLocked['id'], $order_id, $paid_at_ts)")
p.write_text(s); print("OK wg midtrans bind/plant")
print("HANDLERS OK")
