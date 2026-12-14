#!/usr/bin/env python3
"""Audit58 B: merchant opaque ID + snapshot immutable. Anchored patch."""
import pathlib, re, sys
base = pathlib.Path.home()/"workspace/pl28d-work/mvp-p1/audit58-b-work"

BLOCK = r'''
// =====================================================================
// Audit58 D36 merchant identity (staging): ID merchant opaque stabil
// di paylist_merchant_registry (mid_<32hex> acak, sekali dibuat tidak
// berubah; rename hanya display_name). Kunci identitas = SHA-256 nama
// persis sesudah trim (case dipertahankan, panjang penuh di-hash,
// tanpa truncasi 191 dan tanpa kolasi case-insensitive). Merchant
// kosong/null = sentinel eksplisit '__default__', terbedakan dari
// merchant yang benar-benar bernama 'default'. Snapshot
// merchant_id_snapshot pada baris invoice ditulis saat alokasi /
// transisi EXPIRED (pertama menang, trigger DB menolak perubahan),
// eligibilitas/held/retire membaca snapshot itu saja — rename
// __NAMECOL__ sesudahnya tidak menghidupkan/memensiunkan prematur.
// Baris berkode tanpa snapshot (insert langsung melewati alokator)
// fail-closed: EXPIRED tidak eligible, kode held, tidak di-retire,
// sampai snapshot operator __P___d36_snapshot_merchant().
// Konfigurasi retensi berkunci merchant_id biner; 'default' literal
// kini merchant biasa, konfigurasi default hanya lewat '__default__'.
// =====================================================================
function __P___d36_default_merchant_id() { return '__default__'; }
function __P___d36_merchant_name_hash($raw) {
    $m = trim((string)($raw ?? ''));
    if ($m === '') return hash('sha256', "paylist-default-sentinel-v1\0");
    return hash('sha256', "paylist-merchant-v1\0" . $m);
}
function __P___d36_merchant_key($row) {
    // Kompatibilitas lama: kembalikan snapshot opaque, bukan nama.
    $snap = $row['merchant_id_snapshot'] ?? null;
    return ($snap !== null && $snap !== '') ? (string)$snap : '__default__';
}
function __P___d36_resolve_merchant_id($db, $rawName, $provenance = 'resolve-a58') {
    $m = trim((string)($rawName ?? ''));
    if ($m === '') return '__default__';
    if (mb_strlen($m) > 512) return null;
    $hash = __P___d36_merchant_name_hash($m);
    try {
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_registry WHERE name_hash = ?");
        if ($st === false) return null;
        $st->bind_param('s', $hash); $st->execute();
        $row = $st->get_result()->fetch_assoc(); $st->close();
        if ($row) return (string)$row['merchant_id'];
        $id = 'mid_' . bin2hex(random_bytes(16));
        $prov = mb_substr((string)$provenance, 0, 64);
        try {
            $ins = $db->prepare("INSERT INTO paylist_merchant_registry (merchant_id, name_hash, display_name, is_default, created_at_utc, provenance) VALUES (?, ?, ?, 0, UTC_TIMESTAMP(), ?)");
            if ($ins === false) return null;
            $ins->bind_param('ssss', $id, $hash, $m, $prov);
            $ins->execute(); $ins->close();
            return $id;
        } catch (Throwable $dup) {
            // Lomba resolve nama sama: pemenang pertama yang dipakai.
            $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_registry WHERE name_hash = ?");
            $st->bind_param('s', $hash); $st->execute();
            $row = $st->get_result()->fetch_assoc(); $st->close();
            return $row ? (string)$row['merchant_id'] : null;
        }
    } catch (Throwable $e) {
        error_log('D36 resolve merchant GAGAL: ' . get_class($e));
        return null;
    }
}
function __P___d36_rename_merchant($db, $merchantId, $newDisplayName) {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$newDisplayName);
    if ($name === '' || mb_strlen($name) > 512) return false;
    if (!preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return false;
    try {
        $st = $db->prepare("UPDATE paylist_merchant_registry SET display_name = ? WHERE merchant_id = ? AND is_default = 0");
        if ($st === false) return false;
        $st->bind_param('ss', $name, $merchantId);
        $ok = $st->execute() && $st->affected_rows === 1;
        $st->close();
        return (bool)$ok;
    } catch (Throwable $e) { return false; }
}
function __P___d36_merchant_id_for_row($db, $row) {
    $snap = $row['merchant_id_snapshot'] ?? null;
    if ($snap !== null && $snap !== '') return (string)$snap;
    $id = isset($row['id']) ? (int)$row['id'] : 0;
    if ($id <= 0) return null;
    try {
        $st = $db->prepare("SELECT merchant_id_snapshot FROM __INV__ WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $id); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r || $r['merchant_id_snapshot'] === null || $r['merchant_id_snapshot'] === '') return null;
        return (string)$r['merchant_id_snapshot'];
    } catch (Throwable $e) { return null; }
}
// Snapshot pertama-menang dari nama merchant baris saat ini. Dipanggil
// alokator, transisi EXPIRED, atau operator untuk baris tanpa snapshot.
function __P___d36_snapshot_merchant($db, $invoiceId, $source = 'operator-a58') {
    $invoiceId = (int)$invoiceId;
    try {
        $st = $db->prepare("SELECT __NAMECOL__ AS nm, merchant_id_snapshot FROM __INV__ WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $invoiceId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return null;
        if ($r['merchant_id_snapshot'] !== null && $r['merchant_id_snapshot'] !== '') return (string)$r['merchant_id_snapshot'];
        $mid = __P___d36_resolve_merchant_id($db, $r['nm'], $source);
        if ($mid === null) return null;
        $src = mb_substr((string)$source, 0, 32);
        $upd = $db->prepare("UPDATE __INV__ SET merchant_id_snapshot = ?, merchant_snapshot_at_utc = UTC_TIMESTAMP(), merchant_snapshot_source = ? WHERE id = ? AND merchant_id_snapshot IS NULL");
        if ($upd === false) return null;
        $upd->bind_param('ssi', $mid, $src, $invoiceId);
        $upd->execute(); $n = $upd->affected_rows; $upd->close();
        if ($n === 1) return $mid;
        return __P___d36_merchant_id_for_row($db, ['id' => $invoiceId]);
    } catch (Throwable $e) {
        error_log('D36 snapshot merchant GAGAL: ' . get_class($e));
        return null;
    }
}
// Retensi hari per merchant_id opaque, atau null bila konfigurasi
// tidak terbaca/invalid (fail-closed). Tanpa baris merchant maupun
// sentinel = default owner 30 hari.
function __P___d36_retention_days($db, $merchantId) {
    if (!is_string($merchantId) || !preg_match('/^(__default__|mid_[0-9a-f]{32})$/', $merchantId)) return null;
    try {
        foreach (array_unique([$merchantId, '__default__']) as $key) {
            $st = $db->prepare("SELECT retention_days FROM paylist_retention_config WHERE merchant_id = ?");
            if ($st === false) return null;
            $st->bind_param('s', $key);
            if (!$st->execute()) { $st->close(); return null; }
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            if ($row) {
                $d = $row['retention_days'];
                if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                return (int)$d;
            }
        }
        return 30;
    } catch (Throwable $e) {
        error_log('D36 retensi tidak terbaca: ' . get_class($e));
        return null;
    }
}
// Ubah konfigurasi retensi (operator). $merchant: '__default__'
// (sentinel), merchant_id opaque terdaftar, atau nama merchant persis
// (di-resolve ke registry). Nama kosong ditolak — default wajib
// eksplisit. Tidak menyentuh baris retired/tombstone.
function __P___d36_set_retention($db, $merchant, $days, $oleh) {
    $db->query("SET @paylist_writer_version = 2");
    $merchant = trim((string)$merchant);
    if ($merchant === '' || mb_strlen($merchant) > 512) return ['ok' => false, 'note' => 'merchant tidak valid (default wajib __default__)'];
    if (!is_numeric($days) || (int)$days != $days || (int)$days < 1 || (int)$days > 3650) return ['ok' => false, 'note' => 'retention_days harus bilangan bulat 1..3650'];
    $days = (int)$days;
    if ($merchant === '__default__') {
        $mid = '__default__'; $display = '__default__';
    } elseif (preg_match('/^mid_[0-9a-f]{32}$/', $merchant)) {
        $mid = $merchant;
        try {
            $st = $db->prepare("SELECT display_name FROM paylist_merchant_registry WHERE merchant_id = ?");
            $st->bind_param('s', $mid); $st->execute();
            $r = $st->get_result()->fetch_assoc(); $st->close();
            if (!$r) return ['ok' => false, 'note' => 'merchant_id tidak terdaftar'];
            $display = (string)($r['display_name'] ?? $mid);
        } catch (Throwable $e) { return ['ok' => false, 'note' => 'registry tidak terbaca']; }
    } else {
        $mid = __P___d36_resolve_merchant_id($db, $merchant, 'config-a58');
        if ($mid === null) return ['ok' => false, 'note' => 'resolve merchant gagal'];
        $display = $merchant;
    }
    $nowUtc = gmdate('Y-m-d H:i:s', time());
    $oleh = mb_substr((string)$oleh, 0, 64);
    try {
        $st = $db->prepare("INSERT INTO paylist_retention_config (merchant_id, merchant_key, retention_days, updated_at_utc, updated_by) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE merchant_key = VALUES(merchant_key), retention_days = VALUES(retention_days), updated_at_utc = VALUES(updated_at_utc), updated_by = VALUES(updated_by)");
        if ($st === false) return ['ok' => false, 'note' => 'prepare gagal'];
        $st->bind_param('ssiss', $mid, $display, $days, $nowUtc, $oleh);
        $ok = $st->execute();
        $st->close();
        return ['ok' => (bool)$ok, 'merchant_id' => $mid, 'merchant_key' => $mid, 'retention_days' => $days];
    } catch (Throwable $e) {
        return ['ok' => false, 'note' => 'gagal: ' . get_class($e)];
    }
}
'''

def patch(path, out, P, inv, namecol, extra):
    s = path.read_text()
    orig = s
    block = BLOCK.replace('__P__', P).replace('__INV__', inv).replace('__NAMECOL__', namecol)
    # Replace merchant_key..set_retention (up to row_eligible comment)
    pat = re.compile(r"function "+P+r"_d36_merchant_key\(\$row\) \{.*?\n\}\n(?=// Eligible)", re.S)
    s2, n = pat.subn(block.strip()+"\n", s, count=1)
    assert n == 1, f"{path} merchant block n={n}"
    s = s2
    # eligible/held days line (2x)
    old = f"$days = {P}_d36_retention_days($db, {P}_d36_merchant_key($row));"
    assert s.count(old) == 2, (path, s.count(old))
    # eligible: null snapshot -> false ; held: null -> true. Replace sequentially with context
    s = s.replace(old, f"$mid = {P}_d36_merchant_id_for_row($db, $row);\n    if ($mid === null) return false;\n    $days = {P}_d36_retention_days($db, $mid);", 1)
    s = s.replace(old, f"$mid = {P}_d36_merchant_id_for_row($db, $row);\n    if ($mid === null) return true;\n    $days = {P}_d36_retention_days($db, $mid);", 1)
    # retire_one select add snapshot
    for a, b in extra:
        assert a in s, f"{path} anchor missing: {a[:90]}"
        s = s.replace(a, b, 1)
    assert s != orig
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(s)
    print("patched", out, len(s))

# WG
patch(base/"wg-orig/kode_unik_alloc.php", base/"wg-patched/kode_unik_alloc.php",
      "paylist", "payment", "nama_mitra", [
    ("SELECT id, idtrx, tagihan, kode_unik, status, expired_at, code_retired_at, nama_mitra FROM payment WHERE id = ? FOR UPDATE",
     "SELECT id, idtrx, tagihan, kode_unik, status, expired_at, code_retired_at, nama_mitra, merchant_id_snapshot FROM payment WHERE id = ? FOR UPDATE"),
    ("    $merchant = paylist_d36_merchant_key($row);\n    $days = paylist_d36_retention_days($db, $merchant);",
     "    $merchant = $row['merchant_id_snapshot'] ?? null;\n    if ($merchant === null || $merchant === '') return false; // tanpa snapshot: held, operator snapshot dulu\n    $days = paylist_d36_retention_days($db, $merchant);"),
    ("INSERT INTO paylist_code_tombstone (invoice_id, idtrx, merchant_key, kode_unik, expected_nominal, expired_at_utc, retired_at_utc, retention_days, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'd36-retention')",
     "INSERT INTO paylist_code_tombstone (invoice_id, idtrx, merchant_key, merchant_id, kode_unik, expected_nominal, expired_at_utc, retired_at_utc, retention_days, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'd36-retention')"),
    ("$ins->bind_param('issiissi', $paymentId, $row['idtrx'], $merchant, $kode, $nominal, $row['expired_at'], $retiredUtc, $days);",
     "$ins->bind_param('isssiissi', $paymentId, $row['idtrx'], $merchant, $merchant, $kode, $nominal, $row['expired_at'], $retiredUtc, $days);"),
    # mark_expired snapshot dulu
    ("""function paylist_d36_mark_expired($db, $paymentId) {
    $st = $db->prepare("UPDATE payment SET status = 'EXPIRED', expired_at = UTC_TIMESTAMP() WHERE id = ? AND status IN ('UNPAID','PENDING')");""",
     """function paylist_d36_mark_expired($db, $paymentId) {
    if (paylist_d36_snapshot_merchant($db, $paymentId, 'expired-transition') === null) return false;
    $st = $db->prepare("UPDATE payment SET status = 'EXPIRED', expired_at = UTC_TIMESTAMP() WHERE id = ? AND status IN ('UNPAID','PENDING')");"""),
    # allocator used select + snapshot
    ("SELECT tagihan, kode_unik, status, expired_at, code_retired_at, nama_mitra FROM payment WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL",
     "SELECT id, tagihan, kode_unik, status, expired_at, code_retired_at, nama_mitra, merchant_id_snapshot FROM payment WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL"),
    ("""        $upd = $conn->prepare("UPDATE payment SET kode_unik = ? WHERE id = ? AND kode_unik IS NULL");
        $upd->bind_param('ii', $candidate, $rowId);""",
     """        $midAlloc = paylist_d36_snapshot_merchant($conn, $rowId, 'allocation');
        if ($midAlloc === null) { break; }
        $upd = $conn->prepare("UPDATE payment SET kode_unik = ? WHERE id = ? AND kode_unik IS NULL");
        $upd->bind_param('ii', $candidate, $rowId);"""),
])

# DEV2
patch(base/"dev2-orig/qris_match.php", base/"dev2-patched/qris_match.php",
      "qris", "proforma", "router", [
    ("SELECT id, idtrx, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, expired_at, code_retired_at, router FROM proforma WHERE id = ? FOR UPDATE",
     "SELECT id, idtrx, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, expired_at, code_retired_at, router, merchant_id_snapshot FROM proforma WHERE id = ? FOR UPDATE"),
    ("    $merchant = qris_d36_merchant_key($row);\n    $days = qris_d36_retention_days($db, $merchant);",
     "    $merchant = $row['merchant_id_snapshot'] ?? null;\n    if ($merchant === null || $merchant === '') return false; // tanpa snapshot: held, operator snapshot dulu\n    $days = qris_d36_retention_days($db, $merchant);"),
    ("INSERT INTO paylist_code_tombstone (invoice_id, idtrx, merchant_key, kode_unik, expected_nominal, expired_at_utc, retired_at_utc, retention_days, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'd36-retention')",
     "INSERT INTO paylist_code_tombstone (invoice_id, idtrx, merchant_key, merchant_id, kode_unik, expected_nominal, expired_at_utc, retired_at_utc, retention_days, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'd36-retention')"),
    ("$ins->bind_param('issiissi', $proformaId, $row['idtrx'], $merchant, $kode, $nominal, $row['expired_at'], $retiredUtc, $days);",
     "$ins->bind_param('isssiissi', $proformaId, $row['idtrx'], $merchant, $merchant, $kode, $nominal, $row['expired_at'], $retiredUtc, $days);"),
    ("""function qris_d36_mark_expired($db, $proformaId) {
    $st = $db->prepare("UPDATE proforma SET status = 'EXPIRED', expired_at = UTC_TIMESTAMP() WHERE id = ? AND status IN ('UNPAID','PENDING')");""",
     """function qris_d36_mark_expired($db, $proformaId) {
    if (qris_d36_snapshot_merchant($db, $proformaId, 'expired-transition') === null) return false;
    $st = $db->prepare("UPDATE proforma SET status = 'EXPIRED', expired_at = UTC_TIMESTAMP() WHERE id = ? AND status IN ('UNPAID','PENDING')");"""),
    # allocator selects + snapshot
    ("SELECT id, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit, expired_at, code_retired_at, router FROM proforma WHERE id = ?",
     "SELECT id, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit, expired_at, code_retired_at, router, merchant_id_snapshot FROM proforma WHERE id = ?"),
    ("SELECT id, status, kode_unik, expired_at, code_retired_at, router FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik = ?",
     "SELECT id, status, kode_unik, expired_at, code_retired_at, router, merchant_id_snapshot FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik = ?"),
    ("SELECT tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, expired_at, code_retired_at, router FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL",
     "SELECT id, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, expired_at, code_retired_at, router, merchant_id_snapshot FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL"),
    ("""        if (!$adaPemegangTua) {
            // Audit57: first-observed generasi alokasi tersimpan.""",
     """        if (!$adaPemegangTua) {
            qris_d36_snapshot_merchant($db, $proformaId, 'observed-allocation');
            // Audit57: first-observed generasi alokasi tersimpan."""),
    ("""        $updKode = $db->prepare("UPDATE proforma SET kode_unik = ? WHERE id = ? AND kode_unik IS NULL");""",
     """        if (qris_d36_snapshot_merchant($db, $proformaId, 'allocation') === null) { break; }
        $updKode = $db->prepare("UPDATE proforma SET kode_unik = ? WHERE id = ? AND kode_unik IS NULL");"""),
])
print("PATCH OK")
