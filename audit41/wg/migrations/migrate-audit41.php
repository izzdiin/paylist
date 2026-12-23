<?php
// Audit41 warganet STAGING: tabel karantina legacy + operasi manual.
// Idempotent + verifikasi skema. Tanpa DDL produksi (skrip ini hanya
// dijalankan operator staging di bawah singlewriter lock + intent;
// kode baru fail-closed bila tabel belum ada).
require '/var/www/html/db_config.php';
$db = $conn;
$ddl = [
'paylist_legacy_ambiguity' => "CREATE TABLE IF NOT EXISTS paylist_legacy_ambiguity (
  account varchar(64) NOT NULL,
  ledger_key char(64) NOT NULL,
  id_pembayaran int NOT NULL,
  ledger_idtrx varchar(255) DEFAULT NULL,
  id_pelanggan int NOT NULL,
  base_amount bigint NOT NULL,
  state enum('quarantined','released') NOT NULL DEFAULT 'quarantined',
  first_log_id bigint DEFAULT NULL,
  evidence_key varchar(191) DEFAULT NULL,
  released_log_id bigint DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  released_at timestamp NULL DEFAULT NULL,
  PRIMARY KEY (account, ledger_key),
  KEY idx_amb_pel_base_state (account, id_pelanggan, base_amount, state),
  KEY idx_amb_ledger (id_pembayaran)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
'paylist_manual_operations' => "CREATE TABLE IF NOT EXISTS paylist_manual_operations (
  account varchar(64) NOT NULL,
  operation_key varchar(128) NOT NULL,
  actor varchar(64) NOT NULL,
  payment_id int NOT NULL,
  id_pelanggan int NOT NULL,
  state enum('bound','settled','rejected') NOT NULL DEFAULT 'bound',
  result_code int DEFAULT NULL,
  result_json text DEFAULT NULL,
  idtrx varchar(255) DEFAULT NULL,
  amount bigint DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (account, operation_key),
  KEY idx_manual_op_payment (payment_id),
  KEY idx_manual_op_state (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];
foreach ($ddl as $t => $sql) {
    $before = $db->query("SHOW TABLES LIKE '$t'")->num_rows;
    if (!$db->query($sql)) { echo "GAGAL $t: " . $db->error . "\n"; exit(1); }
    $cols = [];
    $r = $db->query("SHOW COLUMNS FROM `$t`");
    while ($row = $r->fetch_assoc()) $cols[] = $row['Field'];
    $n = $db->query("SELECT COUNT(*) n FROM `$t`")->fetch_assoc()['n'];
    echo "$t " . ($before ? 'sudah ada' : 'dibuat') . " cols=" . implode(',', $cols) . " rows=$n\n";
}
// Verifikasi PK persis.
foreach (['paylist_legacy_ambiguity' => 'account,ledger_key',
          'paylist_manual_operations' => 'account,operation_key'] as $t => $want) {
    $r = $db->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t' AND INDEX_NAME='PRIMARY'");
    $got = $r->fetch_assoc()['c'];
    echo "PK $t=$got harap=$want " . ($got === $want ? "OK" : "MISMATCH") . "\n";
    if ($got !== $want) exit(1);
}
echo "MIGRATE-AUDIT41-OK\n";
