<?php
// Audit40 poin 5 warganet staging: indeks ledger 7 hari analog rencana
// audit39 (wg memakai tipe_payment; belum ada pindai ledger manual di
// kode match wg — query analog diberi label analog, bukan query live).
// step1 pemasukan(tipe_payment,tanggal_pembayaran,id_pelanggan)
// step2 payment(idtrx)
// step3 pemasukan(idtrx)  (cek G4 apply: SELECT COUNT WHERE idtrx=?)
// Idempoten: cek information_schema dulu.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$mode = $argv[1] ?? 'explain';
$label = $argv[2] ?? $mode;
$ledgerSql = "SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.tagihan, m.tanggal_pembayaran, p.id AS payment_id, p.tagihan AS p_tagihan, p.kode_unik FROM pemasukan m LEFT JOIN payment p ON p.idtrx = m.idtrx WHERE m.tipe_payment = 'manual' AND m.tanggal_pembayaran BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND DATE_ADD(CURDATE(), INTERVAL 1 DAY) AND (CAST(m.tagihan AS DECIMAL(14,2)) = 614501 OR CAST(m.tagihan AS DECIMAL(14,2)) = 610000 OR m.id_pelanggan = 999999870 OR p.kode_unik IS NOT NULL) ORDER BY m.tanggal_pembayaran DESC, m.id_pembayaran DESC";
function explain($db, $label, $sql) {
    echo "EXPLAIN[$label] $sql\n";
    $r = $db->query("EXPLAIN $sql");
    if (!$r) { echo "EXPLAIN-GAGAL " . $db->error . "\n"; return; }
    while ($row = $r->fetch_assoc()) {
        echo "EXPLAIN[$label] table={$row['table']} type={$row['type']} possible_keys=" . ($row['possible_keys'] ?? 'NULL')
            . " key=" . ($row['key'] ?? 'NULL') . " key_len=" . ($row['key_len'] ?? 'NULL')
            . " rows={$row['rows']} Extra=" . ($row['Extra'] ?? '') . "\n";
    }
}
function idxExists($db, $table, $name) {
    $r = $db->query("SELECT COUNT(*) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND INDEX_NAME='$name'");
    return (int)$r->fetch_assoc()['n'] > 0;
}
function addIdx($db, $table, $name, $cols) {
    if (idxExists($db, $table, $name)) { echo "INDEKS $name SUDAH-ADA\n"; return; }
    $t0 = microtime(true);
    $ok = $db->query("ALTER TABLE `$table` ADD INDEX `$name` ($cols)");
    $ms = round((microtime(true) - $t0) * 1000, 1);
    echo $ok ? "INDEKS $name DIBUAT {$ms}ms DDL: ALTER TABLE $table ADD INDEX $name ($cols)\n"
             : "INDEKS $name GAGAL " . $db->error . "\n";
    if (!$ok) exit(1);
}
if ($mode === 'explain') {
    explain($db, $label, $ledgerSql);
    explain($db, $label . '-idtrx', "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = 'INV-A40-TIDAK-ADA'");
    $r = $db->query("SHOW INDEX FROM pemasukan");
    while ($row = $r->fetch_assoc()) echo "index pemasukan {$row['Key_name']}({$row['Column_name']})\n";
    $r = $db->query("SHOW INDEX FROM payment");
    while ($row = $r->fetch_assoc()) echo "index payment {$row['Key_name']}({$row['Column_name']})\n";
    exit(0);
}
if ($mode === 'timing') {
    $n = 200; $rows = 0;
    $t0 = microtime(true);
    for ($i = 0; $i < $n; $i++) { $r = $db->query($ledgerSql); $rows += $r ? $r->num_rows : 0; if ($r) $r->free(); }
    $ms = (microtime(true) - $t0) * 1000;
    echo "TIMING[$label] query-ledger-analog iterasi=$n total=" . round($ms, 1) . "ms per-query=" . round($ms / $n, 3) . "ms baris-per-query=" . ($rows / $n) . "\n";
    exit(0);
}
if ($mode === 'step1') { addIdx($db, 'pemasukan', 'idx_a40_ledger_manual', 'tipe_payment, tanggal_pembayaran, id_pelanggan'); exit(0); }
if ($mode === 'step2') { addIdx($db, 'payment', 'idx_a40_payment_idtrx', 'idtrx'); exit(0); }
if ($mode === 'step3') { addIdx($db, 'pemasukan', 'idx_a40_pemasukan_idtrx', 'idtrx'); exit(0); }
echo "mode tidak dikenal\n"; exit(2);
