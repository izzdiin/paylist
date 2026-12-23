<?php
// Migrasi audit57 callback: tabel binding alokasi durable.
// Idempoten CREATE TABLE IF NOT EXISTS; tidak mengubah data lama.
require '/var/www/html/db_config.php';
$db = $conn;
$db->query("SET @paylist_writer_version = 2");
$table = $argv[1] ?? '';
if (!in_array($table, ['paylist_callback_allocations','qris_callback_allocations'], true)) { fwrite(STDERR,"tabel tidak dikenal\n"); exit(2); }
$sql = "CREATE TABLE IF NOT EXISTS `$table` (
  account VARCHAR(191) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  provider_ref VARCHAR(191) NOT NULL,
  provider_ref_hash CHAR(64) NOT NULL,
  target_id BIGINT NULL,
  id_pelanggan VARCHAR(64) NULL,
  amount_base BIGINT NULL,
  amount_expected BIGINT NULL,
  amount_paid BIGINT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'IDR',
  state VARCHAR(16) NOT NULL,
  reason VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (account, provider, provider_ref_hash),
  KEY idx_target (target_id),
  KEY idx_state (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
if (!$db->query($sql)) { fwrite(STDERR, "migrasi gagal: ".$db->error."\n"); exit(1); }
$n = (int)$db->query("SELECT COUNT(*) n FROM `$table`")->fetch_assoc()['n'];
echo "migrasi $table ok rows=$n\n";
