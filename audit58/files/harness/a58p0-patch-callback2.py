#!/usr/bin/env python3
import pathlib, sys
W = pathlib.Path.home()/"workspace/pl28d-work/mvp-p1/audit58-work/patched"
def rep(path, old, new, n=1):
    s = path.read_text(); c = s.count(old)
    if c != n:
        print(f"FAIL {path} count={c} expect={n} :: {old[:100]!r}"); sys.exit(1)
    path.write_text(s.replace(old, new)); print(f"OK {path.name} :: {old[:60]!r}")

# deV2 amount_ok lama: tandai deprecated, jangan dipakai settlement
p = W/"dev2/bayarQR/callback_alloc.php"
rep(p, """function qris_cb_amount_ok(array $row, $paid) {
    if ($paid === null || !is_numeric($paid)) return false;
    $base = (int)ceil(qris_base_from_proforma_row($row));
    $expected = qris_cb_expected($row);
    $cap = ($expected !== null ? $expected : $base) + 10000;
    return (float)$paid >= $base - 0.01 && (float)$paid <= $cap;
}""",
"""// Audit58: rentang lebar dasar..harapan+10000 DIHAPUS dari jalur
// settlement. Fungsi ini hanya sisa kompatibilitas pemanggil lama
// dan sekarang berarti persis dasar tagihan; settlement wajib
// qris_cb_exact_check terhadap binding checkout.
function qris_cb_amount_ok(array $row, $paid) {
    if ($paid === null || !is_numeric($paid)) return false;
    return (int)round((float)$paid) === (int)ceil(qris_base_from_proforma_row($row))
        && abs((float)$paid - round((float)$paid)) <= 0.001;
}""")
rep(p, """    $merchantOk = !isset($opts['merchant_ok']) || $opts['merchant_ok'] === true;""",
"""    $merchantOk = !isset($opts['merchant_ok']) || $opts['merchant_ok'] === true;
    $exactOpts = [
        'merchant_account' => isset($opts['merchant_account']) ? (string)$opts['merchant_account'] : '',
        'merchant_field_ok' => $merchantOk,
        'currency_present' => !empty($opts['currency_present']),
        'currency_required' => !empty($opts['currency_required']),
        'exact_arithmetic_ok' => !empty($opts['exact_arithmetic_ok']),
        'payment_type' => isset($opts['payment_type']) ? (string)$opts['payment_type'] : '',
        'paid_at_ts' => isset($opts['paid_at_ts']) ? $opts['paid_at_ts'] : null,
    ];""")
rep(p, """    if (!$merchantOk) return $quarantine('merchant callback beda dari akun merchant terdaftar — karantina manual');
    if ($currency !== 'IDR') return $quarantine('mata uang callback bukan IDR — karantina manual');
    if (!qris_cb_amount_ok($prof0, $paid)) return $quarantine('nominal terbayar hilang/kurang/beda jauh dari tagihan terikat — karantina manual');""",
"""    if ($currency !== 'IDR') return $quarantine('mata uang callback bukan IDR — karantina manual');
    try { $alloc0 = qris_cb_alloc_lookup($db, $provider, $ref); }
    catch (Throwable $e) { return $quarantine('tabel alokasi callback tidak tersedia — karantina manual'); }
    [$exactOk, $exactWhy] = qris_cb_exact_check($prof0, $paid, $alloc0, $exactOpts);
    if (!$exactOk) return $quarantine((string)$exactWhy);""")
rep(p, """            if (!qris_cb_amount_ok($prof, $paid)) {
                $db->rollback();
                return $quarantine('nominal terbayar beda dari tagihan terikat terkunci — karantina manual');
            }""",
"""            [$exactOk2, $exactWhy2] = qris_cb_exact_check($prof, $paid, $alloc0, $exactOpts);
            if (!$exactOk2) {
                $db->rollback();
                return $quarantine((string)$exactWhy2);
            }""")
rep(p, "qris_cb_expected($prof), $paid, $currency, 'settled'",
       "(int)$alloc0['amount_expected'], $paid, $currency, 'settled'")
rep(p, "[$claimOk, $claimWhy] = qris_cb_plant_claims($db, $amounts, $provider, (int)$prof['id']);",
       "[$claimOk, $claimWhy] = qris_cb_plant_claims($db, $amounts, $provider, (int)$prof['id'], $exactOpts['paid_at_ts']);")
# quarantine expected: pakai dasar (bukan QRIS expected) agar tidak mengangkat binding
s = p.read_text()
s = s.replace("qris_cb_expected($prof0), $paid, $currency, $reason",
              "(int)ceil(qris_base_from_proforma_row($prof0)), $paid, $currency, $reason")
s = s.replace("qris_cb_expected($prof), $paid, $currency, 'tagihan sudah PAID",
              "(int)ceil(qris_base_from_proforma_row($prof)), $paid, $currency, 'tagihan sudah PAID")
s = s.replace("qris_cb_expected($prof), $paid, $currency, 'ledger pemasukan",
              "(int)ceil(qris_base_from_proforma_row($prof)), $paid, $currency, 'ledger pemasukan")
p.write_text(s); print("OK dev2 quarantine expected=dasar")

# wg amount_ok deprecated persis dasar
p = W/"wg/paylist/callback_alloc.php"
rep(p, """function paylist_cb_amount_ok(array $row, $paid) {
    if ($paid === null || !is_numeric($paid)) return false;
    $base = (int)ceil(paylist_base_from_payment_row($row));
    $expected = paylist_cb_expected($row);
    $cap = ($expected !== null ? $expected : $base) + 10000;
    return (float)$paid >= $base - 0.01 && (float)$paid <= $cap;
}""",
"""// Audit58: rentang lebar +10000 dihapus; settlement wajib
// paylist_cb_exact_check terhadap binding checkout. Fungsi sisa
// ini berarti persis dasar tagihan.
function paylist_cb_amount_ok(array $row, $paid) {
    if ($paid === null || !is_numeric($paid)) return false;
    return (int)round((float)$paid) === (int)ceil(paylist_base_from_payment_row($row))
        && abs((float)$paid - round((float)$paid)) <= 0.001;
}""")
print("CALLBACK2 OK")
