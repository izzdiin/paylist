<?php
// Migrasi Audit41 deV2 staging: dua tabel BARU (tanpa ubah/drop
// tabel lama, tanpa swap unique outbox — outbox deV2 sudah
// uq_effect_source_log_kind_target, migrasi outbox NOT APPLICABLE).
// Idempoten CREATE TABLE IF NOT EXISTS + verifikasi kolom/indeks
// sesudah tiap langkah; crash di langkah mana pun aman diulang.
// Dijalankan di bawah singlewriter lock + intent (quiesce writer
// cron/deploy) oleh drive-deploy.sh. Mode: migrate|verify.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? null;
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$mode = $argv[1] ?? 'verify';
$ddl = [
 'qris_legacy_quarantine_claims' => "CREATE TABLE IF NOT EXISTS qris_legacy_quarantine_claims (
    account VARCHAR(64) NOT NULL,
    log_id INT NOT NULL,
    legacy_pemasukan_id INT NOT NULL,
    legacy_idtrx_hash CHAR(64) NOT NULL,
    id_pelanggan INT NOT NULL,
    base_amount INT NOT NULL,
    amount INT NOT NULL,
    ambiguity_class VARCHAR(64) NOT NULL,
    status ENUM('quarantined','released') NOT NULL DEFAULT 'quarantined',
    evidence_key_hash CHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    released_at TIMESTAMP NULL,
    PRIMARY KEY (account, log_id, legacy_pemasukan_id),
    KEY idx_legacy_log (log_id),
    KEY idx_legacy_pel_base (id_pelanggan, base_amount)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
 'qris_manual_operations' => "CREATE TABLE IF NOT EXISTS qris_manual_operations (
    operation_key_hash CHAR(64) NOT NULL,
    account VARCHAR(64) NOT NULL,
    proforma_id INT NOT NULL,
    id_pelanggan INT NOT NULL,
    username VARCHAR(128) NOT NULL,
    status ENUM('bound','settled','rejected') NOT NULL DEFAULT 'bound',
    http_code INT NULL,
    result_json TEXT NULL,
    idtrx VARCHAR(255) NULL,
    amount_base INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    settled_at TIMESTAMP NULL,
    PRIMARY KEY (operation_key_hash),
    KEY idx_manual_op_proforma (proforma_id),
    KEY idx_manual_op_pel (id_pelanggan)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];
function a41_verify($db, $table) {
    $r = $db->query("SHOW CREATE TABLE $table");
    if (!$r) { echo "VERIFY $table TIDAK-ADA\n"; return false; }
    $row = $r->fetch_assoc();
    $create = (string)($row['Create Table'] ?? '');
    $idx = [];
    $ri = $db->query("SHOW INDEX FROM $table");
    while ($ri && ($x = $ri->fetch_assoc())) $idx[$x['Key_name']][] = $x['Column_name'];
    echo "VERIFY $table indeks=" . json_encode($idx) . "\n";
    echo "CREATE-SHA256 $table " . hash('sha256', $create) . "\n";
    return true;
}
if ($mode === 'migrate') {
    foreach ($ddl as $table => $sql) {
        if (!$db->query($sql)) { echo "MIGRATE $table GAGAL: " . $db->error . "\n"; exit(1); }
        echo "MIGRATE $table OK (create-if-not-exists)\n";
        if (!a41_verify($db, $table)) exit(1);
    }
    // Outbox: bukti NOT APPLICABLE swap unique (sudah bentuk akhir).
    $ri = $db->query("SHOW INDEX FROM qris_effect_outbox WHERE Key_name='uq_effect_source_log_kind_target'");
    $cols = [];
    while ($ri && ($x = $ri->fetch_assoc())) $cols[(int)$x['Seq_in_index']] = $x['Column_name'];
    ksort($cols);
    echo "OUTBOX unique=" . implode(',', $cols) . "\n";
    if (implode(',', $cols) !== 'source,log_id,kind,target') { echo "OUTBOX unique TIDAK sesuai\n"; exit(1); }
    echo "MIGRATE-SELESAI\n"; exit(0);
}
if ($mode === 'verify') {
    $ok = true;
    foreach (array_keys($ddl) as $t) $ok = a41_verify($db, $t) && $ok;
    echo $ok ? "VERIFY-OK\n" : "VERIFY-GAGAL\n";
    exit($ok ? 0 : 1);
}
echo "mode tidak dikenal\n"; exit(2);
