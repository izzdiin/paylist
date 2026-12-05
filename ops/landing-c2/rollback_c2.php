<?php
/** Prosedur ROLLBACK C2 yang direvisi (audit CPA32 P1):
 *  write-fenced + menjaga bukti. TIDAK PERNAH men-drop
 *  objek yang sudah terisi tulisan produksi.
 *
 *  Langkah:
 *   1. FENCE — hentikan tulisan baru (operasional: berkas
 *      C2_FENCE membuat endpoint notify/rematch menjawab
 *      503; cron alert worker dihentikan). Fungsi ini
 *      mencatat penanda fence di tabel c2_fence.
 *   2. ARSIP — salin 5 tabel baru ke c2arch_* (di DB yang
 *      sama) + ekspor file SQL ke luar webroot; nilai
 *      5 kolom baru qris_notif_log ikut diekspor.
 *   3. RENAMA — tabel live diganti nama c2arch_live_*
 *      (disimpan, bukan di-drop). Kolom baru pada
 *      qris_notif_log DIBIARKAN (aditif, tidak dipakai
 *      kode lama, nilainya adalah bukti).
 *   4. Kode dikembalikan dari .bak (di luar skrip ini).
 *  RESTORE (replay): jalankan migrasi (membuat tabel
 *  kosong baru) -> verifikasi kosong -> drop yang kosong
 *  -> renama c2arch_live_* kembali -> verifikasi hitungan
 *  + checksum identik dengan snapshot pra-rollback. */
const C2_TABLES = ['qris_receipt_claims', 'qris_evidence_bindings', 'qris_evidence_watch', 'qris_alert_outbox', 'qris_alert_config'];
const C2_NEWCOLS = ['spent_of_log_id', 'rematch_count', 'last_rematch_at', 'rematched_by', 'receipt_ref'];

function c2_snapshot(mysqli $db): array
{
    $snap = [];
    foreach (C2_TABLES as $t) {
        $r = $db->query("SELECT COUNT(*) c FROM `$t`");
        $snap[$t] = $r ? (int)$r->fetch_assoc()['c'] : -1;
    }
    $cols = implode(',', C2_NEWCOLS);
    $r = $db->query("SELECT COUNT(*) c FROM qris_notif_log WHERE receipt_ref IS NOT NULL OR spent_of_log_id IS NOT NULL");
    $snap['qris_notif_log.baris_baru'] = (int)$r->fetch_assoc()['c'];
    $r = $db->query("SELECT MD5(GROUP_CONCAT(CONCAT(id, ':', COALESCE(receipt_ref,''), ':', COALESCE(spent_of_log_id,'')) ORDER BY id)) h FROM qris_notif_log");
    $snap['qris_notif_log.hash_kolom_baru'] = $r->fetch_assoc()['h'];
    foreach (C2_TABLES as $t) {
        $rows = $db->query("SELECT * FROM `$t`");
        $all = []; while ($row = $rows->fetch_assoc()) $all[] = $row;
        usort($all, fn($a, $b) => strcmp(json_encode($a), json_encode($b)));
        $snap[$t . '.hash'] = md5(json_encode($all));
    }
    return $snap;
}

function c2_rollback(mysqli $db, string $exportPath): array
{
    $log = [];
    $db->query("CREATE TABLE IF NOT EXISTS c2_fence (id int NOT NULL AUTO_INCREMENT, fenced_at timestamp NOT NULL DEFAULT current_timestamp(), reason varchar(255) DEFAULT NULL, PRIMARY KEY (id))");
    $db->query("INSERT INTO c2_fence (reason) VALUES ('rollback C2 — write fence aktif')");
    $log[] = 'FENCE dicatat (endpoint + worker dihentikan operasional)';
    // arsip: salinan tabel di DB yang sama
    foreach (C2_TABLES as $t) {
        $db->query("DROP TABLE IF EXISTS `c2arch_$t`");
        $db->query("CREATE TABLE `c2arch_$t` LIKE `$t`");
        $db->query("INSERT INTO `c2arch_$t` SELECT * FROM `$t`");
        $log[] = "ARSIP c2arch_$t terisi";
    }
    // ekspor file (di luar webroot — jalur diberikan pemanggil)
    $out = "-- arsip rollback C2 " . date('c') . "\n";
    foreach (C2_TABLES as $t) {
        $r = $db->query("SHOW CREATE TABLE `$t`")->fetch_row();
        $out .= $r[1] . ";\n";
        $rows = $db->query("SELECT * FROM `$t`");
        while ($row = $rows->fetch_assoc()) {
            $vals = array_map(fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string($v) . "'", array_values($row));
            $out .= "INSERT INTO `$t` VALUES (" . implode(',', $vals) . ");\n";
        }
    }
    $cols = 'id,' . implode(',', C2_NEWCOLS);
    $rows = $db->query("SELECT $cols FROM qris_notif_log WHERE receipt_ref IS NOT NULL OR spent_of_log_id IS NOT NULL");
    while ($row = $rows->fetch_assoc()) {
        $vals = array_map(fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'", array_values($row));
        $out .= "-- kolom-baru qris_notif_log: INSERT (" . implode(',', array_keys($row)) . ") VALUES (" . implode(',', $vals) . ")\n";
    }
    file_put_contents($exportPath, $out);
    $log[] = "EKSPOR file arsip: $exportPath (" . strlen($out) . " byte)";
    // renama tabel live -> arsip live (TIDAK di-drop)
    foreach (C2_TABLES as $t) {
        $db->query("DROP TABLE IF EXISTS `c2arch_live_$t`");
        $db->query("RENAME TABLE `$t` TO `c2arch_live_$t`");
        $log[] = "RENAMA $t -> c2arch_live_$t (disimpan)";
    }
    $log[] = 'Kolom baru qris_notif_log dibiarkan (bukti aditif)';
    return $log;
}

function c2_restore(mysqli $db): array
{
    $log = [];
    // prasyarat: migrasi sudah dijalankan ulang (tabel kosong baru ada).
    // Pengecualian qris_alert_config: migrasi menanam 1 baris benih
    // (enabled=0, updated_by='migrasi_c2') — baris benih itu setara
    // kosong dan digantikan oleh config arsip. Tabel lain wajib
    // benar-benar kosong; temuan b41 (5 Des 2026).
    foreach (C2_TABLES as $t) {
        $n = (int)$db->query("SELECT COUNT(*) c FROM `$t`")->fetch_assoc()['c'];
        if ($t === 'qris_alert_config' && $n === 1) {
            $seed = $db->query("SELECT COUNT(*) c FROM qris_alert_config WHERE enabled = 0 AND updated_by = 'migrasi_c2'")->fetch_assoc();
            if ((int)$seed['c'] === 1) continue;
        }
        if ($n !== 0) { $log[] = "BATAL: $t tidak kosong ($n baris) — restore ditolak"; return $log; }
    }
    foreach (C2_TABLES as $t) {
        $db->query("DROP TABLE `$t`");
        $db->query("RENAME TABLE `c2arch_live_$t` TO `$t`");
        $log[] = "RESTORE c2arch_live_$t -> $t";
    }
    return $log;
}
