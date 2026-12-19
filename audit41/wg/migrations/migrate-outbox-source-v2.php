<?php
// Audit41 P1 migrasi outbox source v2 (pengganti audit40
// migrate-outbox-source.php yang DROP indeks lama sebelum ADD baru).
// Urutan aman crash:
//   1. validasi skema/kolom + hitung baris/checksum antrean;
//   2. tambah kolom source bila belum ada (default 'qris');
//   3. validasi tidak ada duplikat (source,log_id,kind);
//   4. ADD UNIQUE baru (source,log_id,kind) + verifikasi
//      information_schema (kolom berurutan, NON_UNIQUE=0);
//   5. baru DROP UNIQUE lama (log_id,kind) bila masih ada;
//   6. verifikasi akhir skema + antrean tak kosong terjaga
//      (count/checksum sama), kompatibilitas rollback: kode lama
//      INSERT tanpa source tetap jalan (default qris).
// Tiap langkah idempotent: crash di langkah mana pun, rerun
// konvergen tanpa jendela tanpa-keunikan (indeks baru terverifikasi
// sebelum lama dihapus; DDL MariaDB implicit-commit per pernyataan).
// Quiesce: tabel LIVE paylist_effect_outbox yang butuh DDL hanya
// boleh dimigrasi bila A41_QUIESCE=1 (operator membuktikan semua
// writer berhenti: singlewriter lock + intent + fence container +
// HTTP manual/notify tertahan fence; cron worker/watchdog dilewati
// lock). Tanpa itu skrip MENOLAK DDL live (verify-only tetap jalan).
// Tabel uji terisolasi: --table=a41_outbox_mig_test (pola whitelist).
// Injeksi crash uji: A41_CRASH_AT=after-col|after-add|after-drop
// (exit 99 sesudah langkah itu; rerun harus konvergen).
require '/var/www/html/db_config.php';
$db = $conn;
$table = 'paylist_effect_outbox';
foreach ($argv as $a) {
    if (strpos($a, '--table=') === 0) $table = substr($a, 8);
}
if (!preg_match('/^(paylist_effect_outbox|a41_outbox_mig_test)$/', $table)) {
    echo "DITOLAK: tabel tidak di whitelist: $table\n"; exit(2);
}
$crashAt = getenv('A41_CRASH_AT') ?: '';
function crash_point($name, $crashAt) {
    if ($crashAt === $name) { echo "CRASH-INJECT $name\n"; exit(99); }
}
function cols_of($db, $t) {
    $r = $db->query("SHOW COLUMNS FROM `$t`"); $c = [];
    while ($row = $r->fetch_assoc()) $c[$row['Field']] = $row;
    return $c;
}
function idx_of($db, $t) {
    $r = $db->query("SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t' ORDER BY INDEX_NAME, SEQ_IN_INDEX");
    $i = [];
    while ($row = $r->fetch_assoc()) {
        $i[$row['INDEX_NAME']]['non_unique'] = (int)$row['NON_UNIQUE'];
        $i[$row['INDEX_NAME']]['cols'][] = $row['COLUMN_NAME'];
    }
    return $i;
}
function queue_fingerprint($db, $t, $hasSource) {
    $src = $hasSource ? 'source' : "'qris'";
    $r = $db->query("SELECT COUNT(*) n, COALESCE(SUM(id),0) sid, COALESCE(SUM(CRC32(CONCAT($src,':',log_id,':',kind,':',status))),0) crc FROM `$t`");
    $row = $r->fetch_assoc();
    return [(int)$row['n'], (int)$row['sid'], (string)$row['crc']];
}
$cols = cols_of($db, $table);
foreach (['id','log_id','kind','payload','status'] as $need) {
    if (!isset($cols[$need])) { echo "GAGAL: kolom wajib $need hilang di $table\n"; exit(1); }
}
$hasSource = isset($cols['source']);
$idx = idx_of($db, $table);
$fp0 = queue_fingerprint($db, $table, $hasSource);
echo "sebelum table=$table cols=" . implode(',', array_keys($cols)) . " idx=" . json_encode($idx)
   . " antrean n={$fp0[0]} sum_id={$fp0[1]} crc={$fp0[2]}\n";
$needDdl = !$hasSource || !isset($idx['uq_effect_source_log_kind']) || isset($idx['uq_effect_log_kind']);
if ($needDdl && $table === 'paylist_effect_outbox' && getenv('A41_QUIESCE') !== '1') {
    echo "DITOLAK: DDL tabel live butuh quiesce semua writer (A41_QUIESCE=1 sesudah lock+intent+fence+HTTP tertahan)\n";
    exit(3);
}
if (!$hasSource) {
    if (!$db->query("ALTER TABLE `$table` ADD COLUMN source ENUM('qris','manual') NOT NULL DEFAULT 'qris' AFTER log_id")) {
        echo "GAGAL add kolom: " . $db->error . "\n"; exit(1);
    }
    echo "kolom source ditambah (default qris)\n";
    $hasSource = true;
    crash_point('after-col', $crashAt);
}
// Validasi duplikat sebelum unique baru.
$dup = $db->query("SELECT source, log_id, kind, COUNT(*) n FROM `$table` GROUP BY source, log_id, kind HAVING n > 1 LIMIT 5")->fetch_all(MYSQLI_ASSOC);
if ($dup) { echo "GAGAL: duplikat (source,log_id,kind) ada: " . json_encode($dup) . "\n"; exit(1); }
echo "validasi duplikat (source,log_id,kind): bersih\n";
$idx = idx_of($db, $table);
if (!isset($idx['uq_effect_source_log_kind'])) {
    if (!$db->query("ALTER TABLE `$table` ADD UNIQUE KEY uq_effect_source_log_kind (source, log_id, kind)")) {
        echo "GAGAL add unique baru: " . $db->error . "\n"; exit(1);
    }
    echo "unique baru uq_effect_source_log_kind ditambah\n";
    crash_point('after-add', $crashAt);
}
// Verifikasi unique baru SEBELUM drop lama.
$idx = idx_of($db, $table);
$u = $idx['uq_effect_source_log_kind'] ?? null;
if (!$u || $u['non_unique'] !== 0 || $u['cols'] !== ['source','log_id','kind']) {
    echo "GAGAL: unique baru tidak terverifikasi: " . json_encode($u) . "\n"; exit(1);
}
echo "unique baru terverifikasi (source,log_id,kind) NON_UNIQUE=0\n";
if (isset($idx['uq_effect_log_kind'])) {
    if (!$db->query("ALTER TABLE `$table` DROP INDEX uq_effect_log_kind")) {
        echo "GAGAL drop unique lama: " . $db->error . "\n"; exit(1);
    }
    echo "unique lama uq_effect_log_kind dihapus (sesudah baru terverifikasi)\n";
    crash_point('after-drop', $crashAt);
}
$cols = cols_of($db, $table);
$idx = idx_of($db, $table);
$fp1 = queue_fingerprint($db, $table, true);
echo "sesudah table=$table cols=" . implode(',', array_keys($cols)) . " idx=" . json_encode($idx)
   . " antrean n={$fp1[0]} sum_id={$fp1[1]} crc={$fp1[2]}\n";
if ($fp0 !== $fp1) { echo "GAGAL: antrean berubah selama migrasi\n"; exit(1); }
if (!isset($cols['source']) || isset($idx['uq_effect_log_kind'])) { echo "GAGAL: skema akhir tidak sesuai\n"; exit(1); }
echo "antrean terjaga persis (n/sum_id/crc sama)\n";
echo "MIGRATE-OUTBOX-V2-OK table=$table\n";
