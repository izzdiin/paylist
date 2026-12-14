<?php
// Migrasi Audit56 D36 staging saja, idempoten. Argumen: tabel invoice
// (payment warganet / proforma deV2). Dijalankan di dalam container
// staging; kredensial dari db_config aplikasi, tidak dicetak.
$table = $argv[1] ?? '';
if (!in_array($table, ['payment', 'proforma'], true)) { fwrite(STDERR, "tabel tidak valid\n"); exit(2); }
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { fwrite(STDERR, "db tidak tersedia\n"); exit(2); }
function colExists($db, $table, $col) {
    $st = $db->prepare("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $st->bind_param('ss', $table, $col); $st->execute();
    $n = (int)$st->get_result()->fetch_assoc()['n']; $st->close();
    return $n > 0;
}
foreach (['expired_at', 'code_retired_at'] as $col) {
    if (!colExists($db, $table, $col)) {
        if (!$db->query("ALTER TABLE `$table` ADD COLUMN `$col` DATETIME NULL DEFAULT NULL")) {
            fwrite(STDERR, "ALTER $table.$col gagal\n"); exit(1);
        }
        echo "ADD $table.$col\n";
    } else echo "EXISTS $table.$col\n";
}
$ddl = [
"CREATE TABLE IF NOT EXISTS paylist_retention_config (
  merchant_key VARCHAR(191) NOT NULL,
  retention_days INT NOT NULL,
  updated_at_utc DATETIME NULL DEFAULT NULL,
  updated_by VARCHAR(64) NULL DEFAULT NULL,
  PRIMARY KEY (merchant_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS paylist_code_tombstone (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  invoice_id INT NOT NULL,
  idtrx VARCHAR(255) NULL DEFAULT NULL,
  merchant_key VARCHAR(191) NOT NULL DEFAULT 'default',
  kode_unik INT NOT NULL,
  expected_nominal BIGINT NOT NULL,
  expired_at_utc DATETIME NOT NULL,
  retired_at_utc DATETIME NOT NULL,
  retention_days INT NOT NULL,
  reason VARCHAR(64) NOT NULL DEFAULT 'd36-retention',
  PRIMARY KEY (id),
  UNIQUE KEY uq_d36_invoice_kode_expired (invoice_id, kode_unik, expired_at_utc),
  KEY idx_d36_nominal (expected_nominal),
  KEY idx_d36_kode (kode_unik)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];
foreach ($ddl as $q) {
    if (!$db->query($q)) { fwrite(STDERR, "DDL gagal\n"); exit(1); }
}
echo "TABLES OK\n";
if (!$db->query("INSERT IGNORE INTO paylist_retention_config (merchant_key, retention_days, updated_at_utc, updated_by) VALUES ('default', 30, UTC_TIMESTAMP(), 'audit56-d36')")) {
    fwrite(STDERR, "seed config gagal\n"); exit(1);
}
$r = $db->query("SELECT merchant_key, retention_days FROM paylist_retention_config ORDER BY merchant_key");
while ($row = $r->fetch_assoc()) echo "CONFIG " . $row['merchant_key'] . "=" . $row['retention_days'] . "\n";
$r = $db->query("SELECT COUNT(*) n FROM paylist_code_tombstone");
echo "TOMBSTONE_ROWS " . $r->fetch_assoc()['n'] . "\n";
echo "MIGRATE-A56-OK $table\n";
