<?php
// Audit44 harness migrasi outbox v3 fail-closed. Tabel uji
// a44_outbox_mig_test saja; mode state membaca snapshot
// nonfixture (log 918/919/920, klaim spent nonfixture, outbox).
mysqli_report(MYSQLI_REPORT_OFF);
require '/var/www/html/db_config.php';
$db = $conn;
$mode = $argv[1] ?? 'state';
$t = 'a44_outbox_mig_test';
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
if ($mode === 'state') {
    $log = $db->query("SELECT id,match_status,applied_at,amount,spent_of_log_id FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");
    $spent = q1($db, "SELECT COUNT(*) n, COALESCE(SUM(CRC32(CONCAT(account,':',amount,':',identity_key,':',log_id))),0) crc FROM paylist_spent_claims WHERE (idtrx IS NULL OR idtrx NOT LIKE 'A44-%')");
    $out = q1($db, "SELECT COUNT(*) n FROM paylist_effect_outbox");
    $fix = q1($db, "SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='a44_outbox_mig_test'");
    echo json_encode([
        'log918_hash' => hash('sha256', json_encode($log ? $log->fetch_all(MYSQLI_ASSOC) : [])),
        'log918_logged' => (int)q1($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")['n'],
        'spent_nonfixture' => [(int)$spent['n'], (string)$spent['crc']],
        'outbox_rows' => (int)$out['n'],
        'fixture_table' => (int)$fix['n'],
    ]) . "\n";
} elseif (strpos($mode, 'setup:') === 0) {
    $variant = substr($mode, 6);
    $db->query("DROP TABLE IF EXISTS `$t`");
    $base = "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        log_id BIGINT UNSIGNED NOT NULL,
        %s
        kind ENUM('mikrotik','wa','email') NOT NULL,
        payload LONGTEXT NOT NULL,
        status ENUM('pending','sending','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
        attempts INT NOT NULL DEFAULT 0,
        last_error VARCHAR(255) DEFAULT NULL";
    $src = "source ENUM('qris','manual') NOT NULL DEFAULT 'qris',";
    $defs = [
        'old' => [sprintf($base, ''), 'UNIQUE KEY uq_effect_log_kind (log_id, kind)'],
        'malformed-new-order' => [sprintf($base, $src),
            'UNIQUE KEY uq_effect_log_kind (log_id, kind), UNIQUE KEY uq_effect_source_log_kind (log_id, source, kind)'],
        'malformed-new-nonunique' => [sprintf($base, $src),
            'UNIQUE KEY uq_effect_log_kind (log_id, kind), KEY uq_effect_source_log_kind (source, log_id, kind)'],
        'malformed-new-cols' => [sprintf($base, $src),
            'UNIQUE KEY uq_effect_log_kind (log_id, kind), UNIQUE KEY uq_effect_source_log_kind (source, kind)'],
        'malformed-new-prefix' => [sprintf($base, $src),
            'UNIQUE KEY uq_effect_log_kind (log_id, kind), UNIQUE KEY uq_effect_source_log_kind (source, log_id, kind(2))'],
        'malformed-old' => [sprintf($base, ''), 'UNIQUE KEY uq_effect_log_kind (kind, log_id)'],
        'malformed-source-enum' => [sprintf($base, "source ENUM('qris','manual','lain') NOT NULL DEFAULT 'qris',"),
            'UNIQUE KEY uq_effect_log_kind (log_id, kind)'],
        'dup' => [sprintf($base, $src), 'KEY idx_tmp (log_id)'],
        'unknown-unique' => [sprintf($base, $src),
            'UNIQUE KEY uq_effect_log_kind (log_id, kind), UNIQUE KEY uq_lain (log_id, status)'],
    ];
    if (!isset($defs[$variant])) { echo "variant tidak dikenal\n"; exit(2); }
    [$colsDef, $idxDef] = $defs[$variant];
    $ok = $db->query("CREATE TABLE `$t` ($colsDef, $idxDef) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$ok) { echo "create gagal: {$db->error}\n"; exit(1); }
    $hasSrc = strpos($colsDef, 'source') !== false;
    $rows = [
        [940001, 'wa', '{"teks":"halo A44","n":1}', 'pending', 0, null],
        [940002, 'email', '{"subjek":"A44","isi":"baris\\nkedua"}', 'sent', 2, null],
        [940003, 'mikrotik', '{"router":"A44-R","aksi":"isolir"}', 'failed', 5, 'timeout A44'],
    ];
    foreach ($rows as $r) {
        $stmt = $db->prepare("INSERT INTO `$t` (log_id," . ($hasSrc ? 'source,' : '') . "kind,payload,status,attempts,last_error) VALUES (?," . ($hasSrc ? "'qris'," : '') . "?,?,?,?,?)");
        $stmt->bind_param('isssis', $r[0], $r[1], $r[2], $r[3], $r[4], $r[5]);
        $stmt->execute();
    }
    if ($variant === 'dup') {
        $db->query("INSERT INTO `$t` (log_id,source,kind,payload) VALUES (940001,'qris','wa','{\"dup\":1}')");
    }
    echo "setup:$variant rows=" . q1($db, "SELECT COUNT(*) n FROM `$t`")['n'] . "\n";
} elseif ($mode === 'schema') {
    $r = $db->query("SHOW CREATE TABLE `$t`");
    echo $r ? $r->fetch_assoc()['Create Table'] . "\n" : "absen\n";
    $r = $db->query("SELECT id,log_id,kind,payload,status,attempts,last_error FROM `$t` ORDER BY id");
    if ($r) while ($row = $r->fetch_assoc()) echo json_encode($row) . "\n";
} elseif ($mode === 'verify-final') {
    $n = (int)q1($db, "SELECT COUNT(*) n FROM `$t`")['n'];
    $ok1 = $db->query("INSERT INTO `$t` (log_id,source,kind,payload) VALUES (940001,'manual','wa','{}')");
    $ok2 = $db->query("INSERT INTO `$t` (log_id,source,kind,payload) VALUES (940001,'qris','wa','{}')");
    echo "rows=$n manual_namespace=" . ($ok1 ? 'ok' : 'gagal') . " dup_ditolak=" . ($ok2 ? 'LOLOS' : 'ya errno=' . $db->errno) . "\n";
    $db->query("DELETE FROM `$t` WHERE log_id=940001 AND source='manual'");
} elseif ($mode === 'writer-loop') {
    // Writer DB konkuren: insert + update payload bergantian,
    // lock_wait_timeout kecil; catat tiap percobaan.
    $secs = (int)($argv[2] ?? 10);
    $db->query("SET SESSION lock_wait_timeout = 1");
    $end = microtime(true) + $secs; $i = 0; $okCount = 0;
    while (microtime(true) < $end) {
        $i++;
        if ($i % 2 === 1) {
            $ok = $db->query("INSERT INTO `$t` (log_id,kind,payload) VALUES (" . (941000 + $i) . ",'wa','{}')");
            $what = 'insert';
        } else {
            $ok = $db->query("UPDATE `$t` SET payload = CONCAT(payload,'x') WHERE log_id=940001");
            $what = 'update-payload';
        }
        if ($ok) $okCount++;
        printf("%s writer %s attempt=%d ok=%d errno=%d\n", date('H:i:s'), $what, $i, $ok ? 1 : 0, $db->errno);
        flush();
        usleep(400000);
    }
    echo "WRITER-LOOP attempts=$i ok=$okCount\n";
} elseif ($mode === 'writer-txn-hold') {
    $db->begin_transaction();
    $db->query("INSERT INTO `$t` (log_id,kind,payload) VALUES (942001,'wa','{}')");
    echo "writer-txn-open\n"; flush();
    sleep(10);
    $db->rollback();
    echo "writer-txn-rollback\n";
} elseif ($mode === 'lock-hold') {
    $db->query("SELECT GET_LOCK('paylist_outbox_migration', 0)");
    echo "migration-lock-held\n"; flush();
    sleep(6);
    $db->query("SELECT RELEASE_LOCK('paylist_outbox_migration')");
} elseif ($mode === 'restore-payload') {
    // Pulihkan payload baris pertama persis fixture awal.
    $stmt = $db->prepare("UPDATE `$t` SET payload=? WHERE log_id=940001 AND kind='wa'");
    $p = '{"teks":"halo A44","n":1}';
    $stmt->bind_param('s', $p);
    $stmt->execute();
    echo "payload dipulihkan affected=" . $stmt->affected_rows . "\n";
} elseif ($mode === 'cleanup') {
    $db->query("DROP TABLE IF EXISTS `$t`");
    echo "cleanup dropped\n";
} else {
    echo "mode tidak dikenal: $mode\n"; exit(2);
}
