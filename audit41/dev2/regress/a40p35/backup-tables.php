<?php
// Backup skema+data tabel terkait audit40 ke /tmp di container.
// Pemakaian: php backup-tables.php <label> <tabel1,tabel2,...>
// Berkas hasil WAJIB dipindah host ke direktori backup luar webroot.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$label = preg_replace('/[^a-z0-9-]/', '', (string)($argv[1] ?? 'x'));
$tables = array_filter(array_map('trim', explode(',', (string)($argv[2] ?? ''))));
$out = "/tmp/a40-backup-$label.sql";
$fh = fopen($out, 'w');
$dbname = $db->query("SELECT DATABASE() d")->fetch_assoc()['d'];
fwrite($fh, "-- audit40 backup staging label=$label db=$dbname waktu=" . date('c') . "\nSET FOREIGN_KEY_CHECKS=0;\n");
foreach ($tables as $t) {
    if (!preg_match('/^[a-z_]+$/', $t)) { echo "tabel ditolak $t\n"; exit(1); }
    $create = $db->query("SHOW CREATE TABLE `$t`")->fetch_assoc()['Create Table'];
    fwrite($fh, "\n-- tabel $t\n$create;\n");
    $res = $db->query("SELECT * FROM `$t`");
    $n = 0;
    while ($row = $res->fetch_assoc()) {
        $vals = [];
        foreach ($row as $v) $vals[] = $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'";
        fwrite($fh, "INSERT INTO `$t` VALUES (" . implode(',', $vals) . ");\n");
        $n++;
    }
    echo "backup $t baris=$n\n";
}
fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
fclose($fh);
echo "backup berkas=$out bytes=" . filesize($out) . " sha256=" . hash_file('sha256', $out) . "\n";
