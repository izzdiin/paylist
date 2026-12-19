#!/usr/bin/env python3
"""Audit80: saringan notifikasi pencairan dana di matcher staging kedua billing.

Menambal salinan lokal wg/paylist_match.php + dev2/qris_match.php
(audit80-work) menjadi berkas .patched; anchor eksak, gagal keras
bila anchor tidak ketemu / tidak unik. Tidak menyentuh server.
"""
import pathlib, sys

BASE = pathlib.Path(__file__).parent / "audit80-work"

HELPER = '''
// Audit80 (insiden Dudin 89049, 16 Des 2026): notifikasi PENCAIRAN
// DANA merchant (GoPay Merchant: judul "Pencairan dana berhasil",
// teks "Proses pencairan dana sebesar Rp... telah selesai") BUKAN
// pembayaran pelanggan. Nominal pencairan bisa sama persis dengan
// nominal transaksi (satu-satunya transaksi hari itu) sehingga
// tanpa saringan ini ia cocok ke tagihan UNPAID berkode dan
// melunasi kedua kalinya. Frasa sempit "pencairan dana"
// (case-insensitive, spasi fleksibel) pada judul/teks; notifikasi
// pembayaran asli tidak memuat frasa ini. Baris pencairan tetap
// tercatat di log untuk audit, tetapi tidak pernah jadi kandidat
// match/apply dan tidak bisa dilepas lewat rematch/force-match/
// resolve/pelepasan manual.
function {p}_is_disbursement_notification($title, $text) {{
    // Per bidang, bukan gabungan: frasa yang terbelah judul/teks
    // bukan notifikasi pencairan.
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

MATCH_GUARD = '''
    // Audit80: pencairan dana bukan pembayaran — tercatat untuk
    // audit, tidak pernah jadi kandidat match/apply.
    if ({p}_is_disbursement_notification($log['raw_title'] ?? '', $log['raw_text'] ?? '')) {{
        $note = 'notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan (audit80)';
        $upd = $db->prepare("UPDATE {table} SET match_status = 'logged', matched_id_pelanggan = NULL, {matched_col} = NULL, apply_note = ? WHERE id = ? AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $upd->close();
        return ['status' => 'logged', 'candidates' => 0, 'disbursement' => true, 'note' => $note];
    }}
'''

OP_GUARD = '''
        // Audit80: baris pencairan dana tidak pernah dilepas ke pelunasan.
        if ({p}_log_is_disbursement($db, $logId)) {{
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — {aksi} ditolak (audit80)';
            return $out;
        }}
'''

def patch(path, p, table, matched_col, op_anchors):
    src = path.read_bytes().decode('utf-8', errors='surrogateescape')
    orig = src
    def sub_once(anchor, repl, label):
        nonlocal src
        n = src.count(anchor)
        if n != 1:
            sys.exit(f"GAGAL {path.name} {label}: anchor ketemu {n}x")
        src = src.replace(anchor, repl, 1)
    # 1) helper sesudah expected_nominal
    anchor = (f"function {p}_expected_nominal($dasar, $kode) {{\n"
              "    $dasarInt = (int)ceil((float)$dasar);\n"
              "    return $dasarInt + (int)ceil($dasarInt * 0.007) + (int)$kode;\n"
              "}\n")
    sub_once(anchor, anchor + HELPER.format(p=p, table=table), "helper")
    # 2) guard pintu matcher sesudah cek nominal kosong
    anchor = ("    $amount = $log['amount'];\n"
              "    if ($amount === null || (int)$amount <= 0) {\n"
              "        return ['status' => 'logged', 'candidates' => 0, 'note' => 'tanpa nominal'];\n"
              "    }\n")
    sub_once(anchor, anchor + MATCH_GUARD.format(p=p, table=table, matched_col=matched_col), "match-guard")
    # 3) guard jalur operator sesudah cek applied_at tiap fungsi
    for aksi, anchor in op_anchors:
        sub_once(anchor, anchor + OP_GUARD.format(p=p, aksi=aksi), f"op-{aksi}")
    out = path.with_suffix('.php.patched')
    out.write_bytes(src.encode('utf-8', errors='surrogateescape'))
    print(f"{path.name}: {len(orig)} -> {len(src)} byte, guard operator={len(op_anchors)} -> {out.name}")

patch(BASE/"wg"/"paylist_match.php", "paylist", "paylist_log", "matched_id_payment", [
    ("re-match",
     "            $out['note'] = 'sudah diterapkan — tidak ada yang dicocokkan ulang';\n            return $out;\n        }\n"),
    ("resolve",
     "            $out['note'] = 'sudah diterapkan — resolve tidak berlaku';\n            return $out;\n        }\n"),
    ("force-match",
     "            $out['note'] = 'sudah diterapkan — force-match tidak berlaku';\n            return $out;\n        }\n"),
    ("pelepasan manual",
     "            $out['note'] = 'sudah diterapkan — pelepasan manual tidak berlaku lagi (rematch tercegah)';\n            return $out;\n        }\n"),
])

patch(BASE/"dev2"/"qris_match.php", "qris", "qris_notif_log", "matched_id_proforma", [
    ("re-match",
     "            $out['note'] = 'sudah diterapkan — tidak ada yang dicocokkan ulang';\n            return $out;\n        }\n"),
    ("resolve",
     "            $out['note'] = 'sudah diterapkan — resolve tidak berlaku';\n            return $out;\n        }\n"),
    ("force-match",
     "            $out['note'] = 'sudah diterapkan — force-match tidak berlaku';\n            return $out;\n        }\n"),
])
print("SELESAI patch lokal")
