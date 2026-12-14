#!/usr/bin/env python3
# Audit58 P0 callback: checkout binding immutable, exact amount/
# currency/account, 600s bukan bukti uang berbeda.
import pathlib, sys
W = pathlib.Path.home()/"workspace/pl28d-work/mvp-p1/audit58-work/patched"
def rep(path, old, new, n=1):
    s = path.read_text(); c = s.count(old)
    if c != n:
        print(f"FAIL {path} count={c} expect={n} :: {old[:100]!r}"); sys.exit(1)
    path.write_text(s.replace(old, new)); print(f"OK {path.name} :: {old[:60]!r}")

HELPERS = r'''
// ===== Audit58 P0 callback (PR #8 7716184073) =====
// 600 detik BUKAN bukti uang berbeda: pembayaran yang sama dapat
// tiba lintas kanal >600 detik kemudian dan referensi provider
// dapat berubah. Settlement callback otomatis sekarang wajib:
//  (1) binding alokasi immutable yang dibuat SAAT CHECKOUT
//      (origin='checkout'), bukan pada callback pertama;
//  (2) nominal terbayar PERSIS nominal checkout terikat
//      (amount_expected), atau persis gross-up fee QRIS 0,7%
//      ceil(expected/0,993) untuk kanal QRIS provider, atau
//      aritmetika provider persis yang diverifikasi handler
//      (Tripay total-fee_customer=dasar &
//      amount_received=total-total_fee). Rentang lebar
//      dasar..harapan+10000 audit57 DIHAPUS;
//  (3) mata uang IDR terikat di binding; field mata uang callback
//      bila dinyatakan wajib IDR, dan untuk Midtrans wajib
//      dinyatakan (payload Midtrans memuat currency);
//  (4) akun merchant terikat di binding (merchant_account =
//      idMerchant/merchantCode terkonfigurasi) dan sama dengan
//      akun kunci signature yang memverifikasi callback ini;
//      konfigurasi merchant kosong = karantina (field opsional
//      tanpa konteks akun tepercaya tidak cukup), field merchant
//      callback bila dinyatakan wajib sama persis;
//  (5) klaim spent nominal sama milik target lain, BERAPA PUN
//      umurnya, mengkarantina kecuali waktu bayar provider
//      tepercaya (paid_at/settlement_time dalam payload
//      bersignature) terbukti SESUDAH klaim itu dibuat — uang
//      yang bergerak sesudah settlement lain tercatat tidak
//      mungkin uang yang sama; tanpa paid_at tepercaya atau
//      paid_at sebelum klaim = dugaan uang sama, karantina.
//      paid_at di masa depan / sebelum binding checkout dibuat
//      juga karantina. EXPIRED: kebijakan tetap pending owner,
//      tidak diubah di sini (eligibility D36 audit57 dipertahankan
//      apa adanya sebagai keadaan staging, bukan keputusan baru).
function PREFIX_cb_checkout_bind(mysqli $db, $provider, $ref, $targetId, $idPelanggan, $base, $exactPaid, $currency, $merchantAccount) {
    $account = ACCOUNT_FN();
    $key = PREFIX_cb_alloc_key($account, $provider, $ref);
    $refStr = mb_substr((string)$ref, 0, 191);
    $targetI = (int)$targetId; $pelStr = (string)$idPelanggan;
    $baseI = (int)$base; $expI = (int)$exactPaid;
    $curStr = strtoupper((string)$currency);
    $merchStr = mb_substr((string)$merchantAccount, 0, 191);
    if ($targetI <= 0 || $baseI <= 0 || $expI <= 0 || $curStr !== 'IDR' || $merchStr === '') {
        return ['conflict', 'binding checkout tidak lengkap (target/dasar/nominal persis/IDR/akun merchant wajib)'];
    }
    $ins = $db->prepare("INSERT INTO TABLE_cb (account, provider, provider_ref, provider_ref_hash, target_id, id_pelanggan, amount_base, amount_expected, amount_paid, currency, merchant_account, origin, state, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, 'checkout', 'checkout', 'binding checkout immutable')");
    if ($ins === false) throw new RuntimeException('tabel alokasi callback tidak tersedia');
    $ins->bind_param('ssssisiiiss', $account, $provider, $refStr, $key, $targetI, $pelStr, $baseI, $expI, $curStr, $merchStr);
    $ok = false; $errno = 0;
    try { $ok = $ins->execute(); if (!$ok) $errno = (int)$ins->errno; }
    catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else { $ins->close(); throw $e; }
    }
    $ins->close();
    if ($ok) return ['bound', null];
    if ($errno !== 1062) throw new RuntimeException('ikat binding checkout gagal (errno ' . $errno . ')');
    $row = PREFIX_cb_alloc_lookup($db, $provider, $ref);
    if (!$row) throw new RuntimeException('binding checkout duplikat tetapi baris tidak terbaca');
    if ((string)($row['origin'] ?? '') !== 'checkout') return ['conflict', 'referensi provider sudah terikat bukan dari checkout — tidak dapat diangkat menjadi binding checkout'];
    if ((int)$row['target_id'] !== $targetI || (string)$row['id_pelanggan'] !== $pelStr
        || (int)$row['amount_base'] !== $baseI || (int)$row['amount_expected'] !== $expI
        || (string)$row['currency'] !== $curStr || (string)($row['merchant_account'] ?? '') !== $merchStr) {
        return ['conflict', 'binding checkout lama beda target/pelanggan/dasar/nominal/mata uang/akun — retarget ditolak'];
    }
    if ((string)$row['state'] === 'settled') return ['duplicate', 'binding checkout sudah settled'];
    return ['bound', null];
}
function PREFIX_cb_alloc_lookup(mysqli $db, $provider, $ref) {
    $account = ACCOUNT_FN();
    $key = PREFIX_cb_alloc_key($account, $provider, $ref);
    $sel = $db->prepare("SELECT target_id, id_pelanggan, amount_base, amount_expected, amount_paid, currency, merchant_account, origin, state, UNIX_TIMESTAMP(created_at) AS created_ts FROM TABLE_cb WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
    if ($sel === false) throw new RuntimeException('tabel alokasi callback tidak tersedia');
    $sel->bind_param('sss', $account, $provider, $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
// Verifikasi persis terhadap binding checkout. $opts:
// merchant_account (akun kunci signature), currency_present,
// merchant_field_ok (bool; handler), exact_arithmetic_ok (bool;
// aritmetika provider persis), payment_type, paid_at_ts.
// Kembali [true,null] atau [false,alasan karantina].
function PREFIX_cb_exact_check(array $row, $paid, $alloc, array $opts) {
    if (!$alloc) return [false, 'tidak ada binding alokasi checkout untuk referensi provider ini — callback pertama tidak menciptakan binding; karantina manual (referensi berubah/tidak dikenal)'];
    if ((string)($alloc['origin'] ?? '') !== 'checkout') return [false, 'binding alokasi bukan dari checkout (origin=' . (string)($alloc['origin'] ?? '?') . ') — karantina manual'];
    if ((int)$alloc['target_id'] !== (int)$row['id']) return [false, 'binding checkout terikat target lain — retarget ditolak, karantina manual'];
    $base = (int)ceil(BASE_FN($row));
    if ((int)$alloc['amount_base'] !== $base) return [false, 'dasar binding checkout beda dari tagihan terikat — karantina manual'];
    if ((string)$alloc['currency'] !== 'IDR') return [false, 'mata uang binding checkout bukan IDR — karantina manual'];
    $merchAcct = isset($opts['merchant_account']) ? (string)$opts['merchant_account'] : '';
    if ($merchAcct === '') return [false, 'akun merchant terkonfigurasi kosong: konteks akun tepercaya tidak terbukti — karantina manual'];
    if ((string)($alloc['merchant_account'] ?? '') !== $merchAcct) return [false, 'akun merchant binding checkout beda dari akun kunci signature callback — karantina manual'];
    if (isset($opts['merchant_field_ok']) && $opts['merchant_field_ok'] !== true) return [false, 'field merchant callback beda dari akun merchant terdaftar — karantina manual'];
    if (!empty($opts['currency_required']) && empty($opts['currency_present'])) return [false, 'field mata uang callback hilang — karantina manual'];
    if ($paid === null || !is_numeric($paid) || (float)$paid <= 0 || abs((float)$paid - round((float)$paid)) > 0.001) {
        return [false, 'nominal terbayar hilang/bukan bilangan bulat rupiah — karantina manual'];
    }
    $paidI = (int)round((float)$paid);
    $expected = (int)($alloc['amount_expected'] ?? 0);
    if ($expected <= 0) return [false, 'nominal persis binding checkout tidak terbukti — karantina manual'];
    $grossUp = (int)ceil($expected / 0.993);
    $type = strtolower((string)($opts['payment_type'] ?? ''));
    $exact = ($paidI === $expected)
        || (!empty($opts['exact_arithmetic_ok']) && $paidI <= $expected)
        || (in_array($type, ['qris', 'gopay', 'shopeepay'], true) && $paidI === $grossUp);
    if (!$exact) return [false, 'nominal terbayar Rp ' . $paidI . ' tidak persis nominal checkout terikat Rp ' . $expected . ' — karantina manual'];
    $paidAt = isset($opts['paid_at_ts']) && $opts['paid_at_ts'] !== null ? (int)$opts['paid_at_ts'] : null;
    if ($paidAt !== null) {
        if ($paidAt > time()) return [false, 'waktu bayar provider di masa depan — karantina manual'];
        if (isset($alloc['created_ts']) && $paidAt < (int)$alloc['created_ts']) return [false, 'waktu bayar provider sebelum binding checkout dibuat — karantina manual'];
    }
    return [true, null];
}
'''

for billing, prefix, table, acct, basefn in [
    ("dev2", "qris", "qris_callback_allocations", "qris_spent_account", "qris_base_from_proforma_row"),
    ("wg", "paylist", "paylist_callback_allocations", "paylist_evidence_account", "paylist_base_from_payment_row"),
]:
    if billing == "dev2":
        p = W/"dev2/bayarQR/callback_alloc.php"
    else:
        p = W/"wg/paylist/callback_alloc.php"
    s = p.read_text()
    helpers = (HELPERS.replace("PREFIX", prefix).replace("TABLE_cb", table)
               .replace("ACCOUNT_FN", acct).replace("BASE_FN", basefn))
    if billing == "wg":
        # wg sudah punya paylist_cb_alloc_lookup parsial: hapus versi lama
        import re
        s2 = re.sub(r"function paylist_cb_alloc_lookup\(mysqli \$db, \$provider, \$ref\) \{.*?\n\}\n", "", s, flags=re.S)
        assert s2 != s, "wg lookup lama tidak ditemukan"
        s = s2
    # sisipkan helper sebelum fungsi plant claims
    marker = f"function {prefix}_cb_plant_claims"
    assert marker in s
    # komentar plant claims mendahului fungsi; sisip sebelum komentar itu bila ada
    idx = s.index(marker)
    # mundur ke awal blok komentar terdekat
    cidx = s.rfind("\n// Tanam klaim", 0, idx)
    if cidx == -1: cidx = s.rfind("\n// Kunci semua nominal", 0, idx)
    insert_at = cidx + 1 if cidx != -1 else idx
    s = s[:insert_at] + helpers.strip() + "\n" + s[insert_at:]
    p.write_text(s)
    print("helpers", billing, "OK")

# ---- plant claims: hapus jendela 600 ----
p = W/"dev2/bayarQR/callback_alloc.php"
rep(p, "function qris_cb_plant_claims(mysqli $db, array $amounts, $provider, $proformaId) {",
       "function qris_cb_plant_claims(mysqli $db, array $amounts, $provider, $proformaId, $paidAtTs = null) {")
rep(p, """        $sel = $db->prepare("SELECT log_id, proforma_id, claim_kind, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds FROM qris_spent_claims WHERE account = ? AND claim_key = ? LIMIT 1");""",
       """        $sel = $db->prepare("SELECT log_id, proforma_id, claim_kind, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds, UNIX_TIMESTAMP(created_at) AS claim_ts FROM qris_spent_claims WHERE account = ? AND claim_key = ? LIMIT 1");""")
rep(p, """        if ((int)$row['age_seconds'] < 600) {
            return [false, 'klaim nominal Rp ' . $amount . ' baru dilunasi jalur lain ('
                . (string)$row['claim_kind'] . ', umur ' . (int)$row['age_seconds']
                . ' dtk) — dugaan uang yang sama lintas tagihan, dikarantina untuk tinjauan operator'];
        }""",
       """        // Audit58: umur klaim berapa pun (termasuk >600 dtk) bukan
        // bukti uang berbeda. Hanya paid_at provider tepercaya
        // sesudah klaim dibuat yang membuktikan uang berbeda.
        if ($paidAtTs === null || (int)$paidAtTs <= (int)$row['claim_ts']) {
            return [false, 'klaim nominal Rp ' . $amount . ' sudah dilunasi jalur lain ('
                . (string)$row['claim_kind'] . ', umur ' . (int)$row['age_seconds']
                . ' dtk) dan waktu bayar provider tidak terbukti sesudah klaim itu — dugaan uang yang sama lintas kanal, dikarantina untuk tinjauan operator'];
        }""")

p = W/"wg/paylist/callback_alloc.php"
rep(p, "function paylist_cb_plant_claims(mysqli $db, array $amounts, $provider, $paymentId, $idtrx) {",
       "function paylist_cb_plant_claims(mysqli $db, array $amounts, $provider, $paymentId, $idtrx, $paidAtTs = null) {")
rep(p, """        $sel = $db->prepare("SELECT identity_key, log_id, payment_id, TIMESTAMPDIFF(SECOND, claimed_at, NOW()) AS age_seconds FROM paylist_spent_claims WHERE account = ? AND amount = ? ORDER BY claimed_at ASC");""",
       """        $sel = $db->prepare("SELECT identity_key, log_id, payment_id, TIMESTAMPDIFF(SECOND, claimed_at, NOW()) AS age_seconds, UNIX_TIMESTAMP(claimed_at) AS claim_ts FROM paylist_spent_claims WHERE account = ? AND amount = ? ORDER BY claimed_at ASC");""")
rep(p, """            if ((int)$r['age_seconds'] < 600) {
                return [false, 'klaim nominal Rp ' . $amount . ' baru dilunasi jalur lain ('
                    . (string)$r['identity_key'] . ', umur ' . (int)$r['age_seconds']
                    . ' dtk) — dugaan uang yang sama lintas tagihan, dikarantina untuk tinjauan operator'];
            }""",
       """            // Audit58: umur berapa pun bukan bukti uang berbeda;
            // hanya paid_at provider sesudah klaim yang membuktikan.
            if ($paidAtTs === null || (int)$paidAtTs <= (int)$r['claim_ts']) {
                return [false, 'klaim nominal Rp ' . $amount . ' sudah dilunasi jalur lain ('
                    . (string)$r['identity_key'] . ', umur ' . (int)$r['age_seconds']
                    . ' dtk) dan waktu bayar provider tidak terbukti sesudah klaim itu — dugaan uang yang sama lintas kanal, dikarantina untuk tinjauan operator'];
            }""")
print("CALLBACK HELPERS+600 OK")
