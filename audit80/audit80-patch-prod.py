#!/usr/bin/env python3
"""Audit80 port produksi minimal: saringan pencairan dana saja.

Menambal salinan lokal berkas produksi (audit80-work/prod-wg,
prod-dev2) menjadi .patched; anchor eksak, gagal keras bila anchor
tidak ketemu / tidak unik. Tidak menyentuh server. Helper tinggal
di containment_b.php tiap billing (satu rumah, tanpa redeclare);
containment B audit62 tidak diubah perilakunya.
"""
import pathlib, sys

BASE = pathlib.Path(__file__).parent / "audit80-work"

HELPER = '''
// Audit80 (insiden Dudin 89049 warganet, 16 Des 2026): notifikasi
// PENCAIRAN DANA merchant (GoPay Merchant: judul "Pencairan dana
// berhasil", teks "Proses pencairan dana sebesar Rp... telah
// selesai") BUKAN pembayaran pelanggan. Nominal pencairan bisa
// sama persis dengan nominal transaksi (satu-satunya transaksi
// hari itu) sehingga tanpa saringan ini ia cocok ke tagihan
// UNPAID berkode dan melunasi kedua kalinya. Frasa sempit
// "pencairan dana" (case-insensitive, spasi fleksibel, per
// bidang judul/teks); notifikasi pembayaran asli tidak memuat
// frasa ini. Baris pencairan tetap tercatat di log untuk audit,
// tetapi tidak pernah jadi kandidat match/apply dan tidak bisa
// dilepas lewat rematch/pelepasan manual.
function {p}_is_disbursement_notification($title, $text) {{
    return preg_match('/pencairan\\s+dana/i', (string)$title) === 1
        || preg_match('/pencairan\\s+dana/i', (string)$text) === 1;
}}
function {p}_log_is_disbursement(mysqli $db, $logId) {{
    $sel = $db->prepare("SELECT raw_title, raw_text FROM {table} WHERE id = ?");
    if ($sel === false) {{ return true; }} // fail-closed
    $logId = (int)$logId;
    $sel->bind_param('i', $logId);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ? {p}_is_disbursement_notification($row['raw_title'] ?? '', $row['raw_text'] ?? '') : false;
}}
'''

def load(path):
    return path.read_bytes().decode('utf-8', errors='surrogateescape')

def save(path, src, orig):
    out = path.with_suffix('.php.patched')
    out.write_bytes(src.encode('utf-8', errors='surrogateescape'))
    print(f"{path.parent.name}/{path.name}: {len(orig)} -> {len(src)} byte -> {out.name}")

def sub_once(src, anchor, repl, label):
    n = src.count(anchor)
    if n != 1:
        sys.exit(f"GAGAL {label}: anchor ketemu {n}x")
    return src.replace(anchor, repl, 1)

# --- 1. prod-wg/containment_b.php: helper + guard release ---
path = BASE / "prod-wg" / "containment_b.php"
src = orig = load(path)
anchor = "if (!defined('PAYLIST_CONTAINMENT_B_ACTIVE')) {\n    define('PAYLIST_CONTAINMENT_B_ACTIVE', true);\n}\n"
src = sub_once(src, anchor, anchor + HELPER.format(p='paylist', table='paylist_log'), 'wg containment helper')
anchor = '    $stmt = $db->prepare("SELECT amount, match_status, applied_at FROM paylist_log WHERE id = ?");'
src = sub_once(src, anchor,
    '    $stmt = $db->prepare("SELECT amount, match_status, applied_at, raw_title, raw_text FROM paylist_log WHERE id = ?");',
    'wg release select')
anchor = """    if (!empty($log['applied_at'])) {
        $out['ok'] = true;
        $out['note'] = 'sudah diterapkan — tidak ada kredit kedua';
        return $out;
    }
"""
guard = anchor + """    // Audit80: baris pencairan dana tidak pernah dilepas ke pelunasan.
    if (paylist_is_disbursement_notification($log['raw_title'] ?? '', $log['raw_text'] ?? '')) {
        $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — pelepasan ditolak (audit80)';
        return $out;
    }
"""
src = sub_once(src, anchor, guard, 'wg release guard')
save(path, src, orig)

# --- 2. prod-wg/notify.php: guard first-delivery + duplikat ---
path = BASE / "prod-wg" / "notify.php"
src = orig = load(path)
anchor = "if ($inserted && $type === 'payment' && $amount !== null && $amount > 0) {\n    $candSql = "
repl = """require_once __DIR__ . '/containment_b.php'; // Audit80: helper saringan pencairan
if ($inserted && $type === 'payment' && $amount !== null && $amount > 0
    && paylist_is_disbursement_notification($title, $text)) {
    // Audit80: pencairan dana bukan pembayaran — tercatat untuk
    // audit, tidak pernah jadi kandidat match/apply.
    $noteDisb = 'notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan (audit80)';
    $upd = $db->prepare("UPDATE paylist_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_payment = NULL, apply_note = ? WHERE id = ? AND applied_at IS NULL");
    $upd->bind_param('si', $noteDisb, $logId);
    $upd->execute();
    $upd->close();
    $match = ['status' => 'logged', 'disbursement' => true];
} elseif ($inserted && $type === 'payment' && $amount !== null && $amount > 0) {
    $candSql = """
src = sub_once(src, anchor, repl, 'wg notify first-delivery')
anchor = '    $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at FROM paylist_log WHERE dedupe_key = ?");'
src = sub_once(src, anchor,
    '    $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, raw_title, raw_text FROM paylist_log WHERE dedupe_key = ?");',
    'wg notify dup select')
anchor = """            $perluRematch = $type === 'payment' && $amount !== null && $amount > 0
"""
repl = """            // Audit80: duplikat baris pencairan tidak pernah di-rematch.
            $perluRematch = $type === 'payment' && $amount !== null && $amount > 0
                && !paylist_is_disbursement_notification($rowM['raw_title'] ?? '', $rowM['raw_text'] ?? '')
"""
src = sub_once(src, anchor, repl, 'wg notify dup guard')
save(path, src, orig)

# --- 3. prod-dev2/containment_b.php: helper + guard release ---
path = BASE / "prod-dev2" / "containment_b.php"
src = orig = load(path)
anchor = "if (!defined('QRIS_CONTAINMENT_B_ACTIVE')) {\n    define('QRIS_CONTAINMENT_B_ACTIVE', true);\n}\n"
src = sub_once(src, anchor, anchor + HELPER.format(p='qris', table='qris_notif_log'), 'dev2 containment helper')
anchor = '    $stmt = $db->prepare("SELECT amount, match_status, applied_at FROM qris_notif_log WHERE id = ?");'
src = sub_once(src, anchor,
    '    $stmt = $db->prepare("SELECT amount, match_status, applied_at, raw_title, raw_text FROM qris_notif_log WHERE id = ?");',
    'dev2 release select')
anchor = """    if (!empty($log['applied_at'])) {
        $out['ok'] = true;
        $out['note'] = 'sudah diterapkan — tidak ada kredit kedua';
        return $out;
    }
"""
guard = anchor + """    // Audit80: baris pencairan dana tidak pernah dilepas ke pelunasan.
    if (qris_is_disbursement_notification($log['raw_title'] ?? '', $log['raw_text'] ?? '')) {
        $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — pelepasan ditolak (audit80)';
        return $out;
    }
"""
src = sub_once(src, anchor, guard, 'dev2 release guard')
save(path, src, orig)

# --- 4. prod-dev2/qris_match.php: guard matcher + rematch ---
path = BASE / "prod-dev2" / "qris_match.php"
src = orig = load(path)
anchor = '    $sel = $db->prepare("SELECT id, amount, match_status, applied_at FROM qris_notif_log WHERE id = ?");'
src = sub_once(src, anchor,
    '    $sel = $db->prepare("SELECT id, amount, match_status, applied_at, raw_title, raw_text FROM qris_notif_log WHERE id = ?");',
    'dev2 match select')
anchor = """    $amount = $log['amount'];
    if ($amount === null || (int)$amount <= 0) {
        return ['status' => 'logged', 'candidates' => 0, 'note' => 'tanpa nominal'];
    }
"""
guard = anchor + """    // Audit80: pencairan dana bukan pembayaran — tercatat untuk
    // audit, tidak pernah jadi kandidat match/apply.
    if (qris_is_disbursement_notification($log['raw_title'] ?? '', $log['raw_text'] ?? '')) {
        $note = 'notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan (audit80)';
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $upd->close();
        return ['status' => 'logged', 'candidates' => 0, 'disbursement' => true, 'note' => $note];
    }
"""
src = sub_once(src, anchor, guard, 'dev2 match guard')
anchor = """        if ($log['applied_at'] !== null) {
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'sudah diterapkan — tidak ada yang dicocokkan ulang';
            return $out;
        }
"""
guard = anchor + """        // Audit80: baris pencairan dana tidak pernah dilepas ke pelunasan.
        if (qris_log_is_disbursement($db, $logId)) {
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — re-match ditolak (audit80)';
            return $out;
        }
"""
src = sub_once(src, anchor, guard, 'dev2 rematch guard')
save(path, src, orig)
print("SELESAI patch produksi lokal")
