<?php
// Migrasi Audit60 staging: tabel retry durable + kolom
// authoritative_txn_id. Idempoten, tanpa hapus data.
// Pakai: php migrate-a60.php <qris|paylist>
error_reporting(E_ALL & ~E_DEPRECATED);
$prefix = $argv[1] ?? '';
if (!in_array($prefix, ['qris', 'paylist'], true)) { fwrite(STDERR, "prefix wajib qris|paylist\n"); exit(2); }
require '/var/www/html/db_config.php';
$db = $conn;
$alloc = $prefix . '_callback_allocations';
$retry = $prefix . '_callback_retry_queue';
$r = $db->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$alloc' AND COLUMN_NAME='authoritative_txn_id'");
if ((int)$r->fetch_assoc()['n'] === 0) {
    $db->query("ALTER TABLE $alloc ADD COLUMN authoritative_txn_id varchar(191) DEFAULT NULL");
    echo "kolom authoritative_txn_id ditambah ke $alloc\n";
} else echo "kolom authoritative_txn_id sudah ada di $alloc\n";
$db->query("CREATE TABLE IF NOT EXISTS $retry (
  id bigint(20) NOT NULL AUTO_INCREMENT,
  account varchar(191) NOT NULL,
  provider varchar(32) NOT NULL,
  provider_ref varchar(191) NOT NULL,
  provider_ref_hash char(64) NOT NULL,
  payload_json text NOT NULL,
  signature_verified tinyint(1) NOT NULL DEFAULT 0,
  attempts int(11) NOT NULL DEFAULT 0,
  state varchar(16) NOT NULL DEFAULT 'pending',
  next_attempt_at datetime NOT NULL,
  last_reason varchar(255) DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (id),
  UNIQUE KEY uq_retry (account, provider, provider_ref_hash),
  KEY idx_due (state, next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
echo "tabel $retry siap\n";
$r = $db->query("SELECT COUNT(*) n FROM $retry");
echo "retry_rows=" . $r->fetch_assoc()['n'] . "\n";
