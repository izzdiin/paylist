<?php
// Audit88 paritas bayarQR staging (port audit87 terintegrasi,
// dialek qris_notif_log/proforma). Produksi tidak disentuh;
// release tetap disabled tanpa config otoritas terprovisi.
// Audit81: satu-satunya rumah helper saringan pencairan dana
// audit80. Sebelumnya helper yang sama didefinisikan di
// qris_match.php (staging/freeze) DAN containment_b.php
// (produksi pasca-hotfix 09:05) — overlay port apa adanya akan
// fatal 'Cannot redeclare' pada proses yang memuat keduanya
// (mis. containment_release -> containment_b -> paylist_apply
// -> paylist_match), atau menghilangkan guard bila salah satu
// ditimpa. Semua pemakai require_once berkas ini; definisi
// tepat sekali di seluruh include graph web/CLI/cron.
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
if (!function_exists('qris_is_disbursement_notification')) {
function qris_is_disbursement_notification($title, $text) {
    // Per bidang, bukan gabungan: frasa yang terbelah judul/teks
    // bukan notifikasi pencairan.
    return preg_match('/pencairan\s+dana/i', (string)$title) === 1
        || preg_match('/pencairan\s+dana/i', (string)$text) === 1;
}
function qris_notif_log_is_disbursement(mysqli $db, $logId) {
    $sel = $db->prepare("SELECT raw_title, raw_text FROM qris_notif_log WHERE id = ?");
    if ($sel === false) { return true; } // fail-closed
    $logId = (int)$logId;
    $sel->bind_param('i', $logId);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ? qris_is_disbursement_notification($row['raw_title'] ?? '', $row['raw_text'] ?? '') : false;
}
}
