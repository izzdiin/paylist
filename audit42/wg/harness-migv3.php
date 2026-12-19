<?php
// Audit42-B harness migrasi v3 tabel uji terisolasi a42b_outbox_mig_test.
// Mode: setup|writer-blocked|writer-txn-hold|verify-final|cleanup
mysqli_report(MYSQLI_REPORT_OFF);
require '/var/www/html/db_config.php';
$db = $conn;
$mode = $argv[1] ?? 'setup';
$t = 'a42b_outbox_mig_test';
if ($mode === 'setup') {
    $db->query("DROP TABLE IF EXISTS `$t`");
    $ok = $db->query("CREATE TABLE `$t` (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        log_id BIGINT UNSIGNED NOT NULL,
        kind ENUM('mikrotik','wa','email') NOT NULL,
        payload LONGTEXT NOT NULL,
        status ENUM('pending','sending','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
        UNIQUE KEY uq_effect_log_kind (log_id, kind)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    echo "create=" . ($ok ? 'ok' : $db->error) . "\n";
    $db->query("INSERT INTO `$t` (log_id,kind,payload,status) VALUES (910001,'wa','{}','pending'),(910002,'wa','{}','pending'),(910003,'email','{}','sent')");
    echo "rows=" . $db->query("SELECT COUNT(*) n FROM `$t`")->fetch_assoc()['n'] . "\n";
} elseif ($mode === 'writer-blocked') {
    // Writer konkuren saat LOCK TABLES WRITE dipegang migrasi:
    // INSERT wajib gagal lock_wait_timeout, tidak menyelinap.
    $db->query("SET SESSION lock_wait_timeout = 2");
    $t0 = microtime(true);
    $ok = $db->query("INSERT INTO `$t` (log_id,kind,payload) VALUES (910099,'wa','{}')");
    $dur = round(microtime(true) - $t0, 1);
    echo "writer_insert_ok=" . ($ok ? '1' : '0') . " errno=" . $db->errno . " dur={$dur}dtk\n";
    echo (!$ok && in_array($db->errno, [1205, 1020], true)) ? "WRITER-BLOCKED-OK\n" : "WRITER-BLOCKED-FAIL\n";
} elseif ($mode === 'writer-txn-hold') {
    // Transaksi writer terbuka memegang MDL bersama; migrasi DDL
    // wajib gagal lock_wait_timeout, bukan memaksa. Tahan 12 dtk.
    $db->begin_transaction();
    $db->query("INSERT INTO `$t` (log_id,kind,payload) VALUES (910098,'wa','{}')");
    echo "writer-txn-open\n";
    // flush agar shell tahu
    sleep(12);
    $db->rollback();
    echo "writer-txn-rollback\n";
} elseif ($mode === 'verify-final') {
    $n = (int)$db->query("SELECT COUNT(*) n FROM `$t`")->fetch_assoc()['n'];
    echo "rows=$n\n";
    // namespace manual log_id sama hidup, duplikat namespace sama ditolak
    $ok1 = $db->query("INSERT INTO `$t` (log_id,source,kind,payload) VALUES (910001,'manual','wa','{}')");
    echo "manual_namespace_insert=" . ($ok1 ? 'ok' : 'gagal:' . $db->errno) . "\n";
    $ok2 = $db->query("INSERT INTO `$t` (log_id,source,kind,payload) VALUES (910001,'qris','wa','{}')");
    echo "dup_namespace_insert=" . ($ok2 ? 'LOLOS' : 'ditolak errno=' . $db->errno) . "\n";
    $ok3 = $db->query("INSERT INTO `$t` (log_id,kind,payload) VALUES (910010,'wa','{}')");
    echo "legacy_insert_tanpa_source=" . ($ok3 ? 'ok' : 'gagal:' . $db->errno) . "\n";
    $db->query("DELETE FROM `$t` WHERE log_id IN (910001) AND source='manual'");
    $db->query("DELETE FROM `$t` WHERE log_id=910010");
    echo "rows_akhir=" . $db->query("SELECT COUNT(*) n FROM `$t`")->fetch_assoc()['n'] . "\n";
} elseif ($mode === 'ddl-blocked') {
    // DDL langsung saat transaksi writer terbuka: MDL eksklusif
    // menunggu lalu gagal lock_wait_timeout (implicit-commit aman).
    $db->query("SET SESSION lock_wait_timeout = 2");
    $t0 = microtime(true);
    $ok = $db->query("ALTER TABLE `$t` ADD COLUMN a42b_probe INT NULL");
    $dur = round(microtime(true) - $t0, 1);
    echo "ddl_ok=" . ($ok ? '1' : '0') . " errno=" . $db->errno . " dur={$dur}dtk\n";
    echo (!$ok) ? "DDL-BLOCKED-OK\n" : "DDL-BLOCKED-FAIL\n";
    if ($ok) $db->query("ALTER TABLE `$t` DROP COLUMN a42b_probe");
} elseif ($mode === 'lock-hold') {
    $db->query("SELECT GET_LOCK('paylist_outbox_migration', 0)");
    echo "migration-lock-held\n";
    sleep(8);
    $db->query("SELECT RELEASE_LOCK('paylist_outbox_migration')");
} elseif ($mode === 'cleanup') {
    $db->query("DROP TABLE IF EXISTS `$t`");
    echo "cleanup dropped\n";
}
