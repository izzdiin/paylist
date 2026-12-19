#!/usr/bin/env python3
# Audit58 P0 temporal: hapus fallback received_at.
import pathlib, sys
W = pathlib.Path.home()/"workspace/pl28d-work/mvp-p1/audit58-work/patched"

def rep(path, old, new, n=1):
    s = path.read_text()
    c = s.count(old)
    if c != n:
        print(f"FAIL {path} count={c} expect={n} :: {old[:90]!r}"); sys.exit(1)
    path.write_text(s.replace(old, new))
    print(f"OK {path.name} :: {old[:60]!r}")

# ---------- deV2 qris_match.php ----------
p = W/"dev2/bayarQR/qris_match.php"
rep(p, """// Waktu event = min(received_at, notif_time Asia/Jakarta bila
// terparse) agar delayed first delivery tidak menggeser event ke
// sesudah kandidat lahir; notif_time kosong/invalid tidak dipakai
// (received_at satu-satunya bukti, residual dinyatakan di bukti).""",
"""// Audit58 (PR #8 7716184073): fallback received_at DIHAPUS.
// received_at hanya membuktikan kapan notifikasi tiba di server,
// bukan kapan uang bergerak; delayed first delivery tanpa
// notif_time dapat menggeser event semu ke sesudah kandidat baru
// lahir (retarget). Waktu event tepercaya HANYA notif_time yang
// terparse ketat (naif = Asia/Jakarta, atau offset eksplisit/Z)
// dan tidak di masa depan terhadap received_at. notif_time
// kosong/invalid/masa depan = karantina temporal, kecuali ada
// binding invoice provider immutable saat checkout
// (qris_callback_allocations origin='checkout', referensi =
// receipt_ref log, target+nominal persis, lahir+generasi sebelum
// binding dibuat) — binding itu membuktikan tagihan tujuan tanpa
// bergantung jam perangkat. Lepas lain hanya operator berbukti.""")
rep(p, """function qris_a57_event_ts(array $log) {
    $recv = qris_a57_parse_ts((string)($log['received_at'] ?? ''), 'UTC');
    if ($recv === null) return null;
    $nt = qris_a57_parse_ts((string)($log['notif_time'] ?? ''), 'Asia/Jakarta');
    return ($nt !== null && $nt < $recv) ? $nt : $recv;
}""",
"""// Parse notif_time ketat: 'Y-m-d H:i:s' naif = Asia/Jakarta;
// bentuk ISO dengan offset eksplisit (+07:00/+0700) atau Z
// dikonversi dari offsetnya sendiri, bukan ditebak zona lokal.
function qris_a58_parse_notif_ts($s) {
    if (!is_string($s)) return null;
    $s = trim($s);
    if ($s === '') return null;
    if (preg_match('/^(\\d{4}-\\d{2}-\\d{2})[ T](\\d{2}:\\d{2}:\\d{2})(Z|[+-]\\d{2}:?\\d{2})$/', $s, $m)) {
        $off = $m[3] === 'Z' ? '+00:00' : (strlen($m[3]) === 5 ? substr($m[3],0,3).':'.substr($m[3],3) : $m[3]);
        $base = qris_a57_parse_ts($m[1].' '.$m[2], 'UTC');
        if ($base === null) return null;
        $sign = $off[0] === '-' ? -1 : 1;
        $oh = (int)substr($off,1,2); $om = (int)substr($off,4,2);
        if ($oh > 14 || $om > 59) return null;
        return $base - $sign * ($oh * 3600 + $om * 60);
    }
    return qris_a57_parse_ts($s, 'Asia/Jakarta');
}
// [eventTs|null, alasanBilaTakTepercaya]. received_at TIDAK pernah
// menjadi waktu event (Audit58); ia hanya batas atas kewarasan
// notif_time (masa depan = jam perangkat tak tepercaya).
function qris_a58_event_ts(array $log) {
    $recv = qris_a57_parse_ts((string)($log['received_at'] ?? ''), 'UTC');
    if ($recv === null) return [null, 'waktu terima (received_at) tidak terbukti'];
    $raw = trim((string)($log['notif_time'] ?? ''));
    if ($raw === '') return [null, 'notif_time kosong: waktu event tidak terbukti (received_at bukan bukti waktu uang bergerak; delayed first delivery tidak dapat dibedakan)'];
    $nt = qris_a58_parse_notif_ts($raw);
    if ($nt === null) return [null, 'notif_time tidak valid: waktu event tidak terbukti'];
    if ($nt > $recv) return [null, 'notif_time di masa depan terhadap received_at: jam perangkat tidak tepercaya'];
    return [$nt, null];
}
function qris_a57_event_ts(array $log) {
    [$ts] = qris_a58_event_ts($log);
    return $ts;
}
// Binding invoice provider immutable saat checkout sebagai bukti
// tujuan pengganti waktu event. Kembali epoch binding dibuat atau
// null. Syarat persis: origin checkout, referensi = receipt_ref
// log, target = kandidat, nominal harapan/terbayar = nominal
// event, mata uang IDR. Tabel/kolom belum migrasi = null
// (fail-closed karantina, bukan fallback).
function qris_a58_provider_binding_ts(mysqli $db, array $log, $targetId, $amount) {
    $ref = trim((string)($log['receipt_ref'] ?? ''));
    if ($ref === '') return null;
    try {
        $sel = $db->prepare("SELECT UNIX_TIMESTAMP(created_at) AS cts FROM qris_callback_allocations WHERE provider_ref = ? AND target_id = ? AND origin = 'checkout' AND currency = 'IDR' AND (amount_expected = ? OR amount_paid = ?) LIMIT 1");
        if ($sel === false) return null;
        $tid = (int)$targetId; $amt = (int)$amount;
        $sel->bind_param('siii', $ref, $tid, $amt, $amt);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        return $row ? (int)$row['cts'] : null;
    } catch (Throwable $e) { return null; }
}""")
rep(p, """function qris_a57_temporal_classify(mysqli $db, array $log, array $hit, $amount) {
    $eventTs = qris_a57_event_ts($log);
    if ($eventTs === null) return ['uncertain', 'urutan temporal tak pasti: waktu event (received_at) tidak terbukti'];""",
"""function qris_a57_temporal_classify(mysqli $db, array $log, array $hit, $amount) {
    [$eventTs, $eventWhy] = qris_a58_event_ts($log);
    $bindingTs = null;
    if ($eventTs === null) {
        // Satu-satunya pengecualian fallback: binding invoice
        // provider immutable saat checkout. Batas urutan memakai
        // waktu binding dibuat: lahir+generasi wajib sebelum
        // binding, karena uang event hanya dapat bergerak sesudah
        // checkout atas tagihan yang sudah ada itu.
        $bindingTs = qris_a58_provider_binding_ts($db, $log, (int)$hit['id'], $amount);
        if ($bindingTs === null) return ['uncertain', 'urutan temporal tak pasti: ' . $eventWhy];
        $eventTs = $bindingTs;
    }""")
# matcher select: sertakan receipt_ref
rep(p, "SELECT id, amount, match_status, applied_at, raw_title, raw_text, notif_time, received_at, spent_of_log_id, matched_id_pelanggan, matched_id_proforma FROM qris_notif_log WHERE id = ?",
       "SELECT id, amount, match_status, applied_at, raw_title, raw_text, notif_time, received_at, receipt_ref, spent_of_log_id, matched_id_pelanggan, matched_id_proforma FROM qris_notif_log WHERE id = ?")

# ---------- wg kode_unik_alloc.php ----------
p = W/"wg/payment/kode_unik_alloc.php"
rep(p, """// Waktu event = min(received_at, notif_time Asia/Jakarta bila
// terparse) agar delayed first delivery tidak menggeser event ke
// sesudah kandidat lahir; notif_time kosong/invalid tidak dipakai
// (received_at satu-satunya bukti, residual dinyatakan di bukti).""",
"""// Audit58 (PR #8 7716184073): fallback received_at DIHAPUS.
// received_at hanya membuktikan kapan notifikasi tiba di server,
// bukan kapan uang bergerak; delayed first delivery tanpa
// notif_time dapat menggeser event semu ke sesudah kandidat baru
// lahir (retarget). Waktu event tepercaya HANYA notif_time yang
// terparse ketat (naif = Asia/Jakarta, atau offset eksplisit/Z)
// dan tidak di masa depan terhadap received_at. notif_time
// kosong/invalid/masa depan = karantina temporal, kecuali ada
// binding invoice provider immutable saat checkout
// (paylist_callback_allocations origin='checkout', referensi =
// receipt_ref log, target+nominal persis, lahir+generasi sebelum
// binding dibuat). Lepas lain hanya operator berbukti.""")
rep(p, """function paylist_a57_event_ts(array $log) {
    $recv = paylist_a57_parse_ts((string)($log['received_at'] ?? ''), 'Asia/Jakarta');
    if ($recv === null) return null;
    $nt = paylist_a57_parse_ts((string)($log['notif_time'] ?? ''), 'Asia/Jakarta');
    return ($nt !== null && $nt < $recv) ? $nt : $recv;
}""",
"""function paylist_a58_parse_notif_ts($s) {
    if (!is_string($s)) return null;
    $s = trim($s);
    if ($s === '') return null;
    if (preg_match('/^(\\d{4}-\\d{2}-\\d{2})[ T](\\d{2}:\\d{2}:\\d{2})(Z|[+-]\\d{2}:?\\d{2})$/', $s, $m)) {
        $off = $m[3] === 'Z' ? '+00:00' : (strlen($m[3]) === 5 ? substr($m[3],0,3).':'.substr($m[3],3) : $m[3]);
        $base = paylist_a57_parse_ts($m[1].' '.$m[2], 'UTC');
        if ($base === null) return null;
        $sign = $off[0] === '-' ? -1 : 1;
        $oh = (int)substr($off,1,2); $om = (int)substr($off,4,2);
        if ($oh > 14 || $om > 59) return null;
        return $base - $sign * ($oh * 3600 + $om * 60);
    }
    return paylist_a57_parse_ts($s, 'Asia/Jakarta');
}
// [eventTs|null, alasan]. received_at (basis WIB DB ini) hanya
// batas atas kewarasan notif_time, tidak pernah waktu event.
function paylist_a58_event_ts(array $log) {
    $recv = paylist_a57_parse_ts((string)($log['received_at'] ?? ''), 'Asia/Jakarta');
    if ($recv === null) return [null, 'waktu terima (received_at) tidak terbukti'];
    $raw = trim((string)($log['notif_time'] ?? ''));
    if ($raw === '') return [null, 'notif_time kosong: waktu event tidak terbukti (received_at bukan bukti waktu uang bergerak; delayed first delivery tidak dapat dibedakan)'];
    $nt = paylist_a58_parse_notif_ts($raw);
    if ($nt === null) return [null, 'notif_time tidak valid: waktu event tidak terbukti'];
    if ($nt > $recv) return [null, 'notif_time di masa depan terhadap received_at: jam perangkat tidak tepercaya'];
    return [$nt, null];
}
function paylist_a57_event_ts(array $log) {
    [$ts] = paylist_a58_event_ts($log);
    return $ts;
}
function paylist_a58_provider_binding_ts(mysqli $db, array $log, $targetId, $amount) {
    $ref = trim((string)($log['receipt_ref'] ?? ''));
    if ($ref === '') return null;
    try {
        $sel = $db->prepare("SELECT UNIX_TIMESTAMP(created_at) AS cts FROM paylist_callback_allocations WHERE provider_ref = ? AND target_id = ? AND origin = 'checkout' AND currency = 'IDR' AND (amount_expected = ? OR amount_paid = ?) LIMIT 1");
        if ($sel === false) return null;
        $tid = (int)$targetId; $amt = (int)$amount;
        $sel->bind_param('siii', $ref, $tid, $amt, $amt);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        return $row ? (int)$row['cts'] : null;
    } catch (Throwable $e) { return null; }
}""")
rep(p, """function paylist_a57_temporal_classify(mysqli $db, array $log, array $hit, $amount) {
    $eventTs = paylist_a57_event_ts($log);
    if ($eventTs === null) return ['uncertain', 'urutan temporal tak pasti: waktu event (received_at) tidak terbukti'];""",
"""function paylist_a57_temporal_classify(mysqli $db, array $log, array $hit, $amount) {
    [$eventTs, $eventWhy] = paylist_a58_event_ts($log);
    if ($eventTs === null) {
        $bindingTs = paylist_a58_provider_binding_ts($db, $log, (int)$hit['id'], $amount);
        if ($bindingTs === null) return ['uncertain', 'urutan temporal tak pasti: ' . $eventWhy];
        $eventTs = $bindingTs;
    }""")
print("TEMPORAL OK")
# wg matcher/apply: receipt_ref ikut terbaca untuk pengecualian binding
p = W/"wg/paylist/paylist_match.php"
rep(p, "SELECT id, amount, match_status, applied_at, raw_title, raw_text, received_at, notif_time, spent_of_log_id, matched_id_pelanggan, matched_id_payment FROM paylist_log WHERE id = ?",
       "SELECT id, amount, match_status, applied_at, raw_title, raw_text, received_at, notif_time, receipt_ref, spent_of_log_id, matched_id_pelanggan, matched_id_payment FROM paylist_log WHERE id = ?")
p = W/"wg/paylist/paylist_apply.php"
import re
s = p.read_text()
# topup: teruskan receipt_ref ke classify
old = "['received_at' => $receivedAtLog, 'notif_time' => $notifTimeLog]"
assert s.count(old) == 1, s.count(old)
s = s.replace(old, "['received_at' => $receivedAtLog, 'notif_time' => $notifTimeLog, 'receipt_ref' => $refKlaim ?? null]")
p.write_text(s)
print("OK topup receipt_ref (perlu $refKlaim tersedia di scope topup; cek manual)")
