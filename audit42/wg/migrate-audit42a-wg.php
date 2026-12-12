<?php
// Audit42-A warganet STAGING: migrasi karantina per-event +
// operation_key hash. Dijalankan operator staging di bawah
// singlewriter lock + intent + fence (deploy script), SEBELUM kode
// baru mendarat dalam jendela fence yang sama. Idempotent +
// verifikasi skema tiap langkah. Tanpa DDL produksi.
//  1) paylist_legacy_quarantine_claims BARU (PK account+log+ledger).
//     Tabel lama paylist_legacy_ambiguity tidak disentuh sama
//     sekali (klaim asli terjaga; kode baru tidak membacanya).
//  2) paylist_manual_operations: tambah operation_key_hash,
//     backfill SHA2(operation_key,256), cek duplikat hash lintas
//     akun (abort bila ada), PK menjadi operation_key_hash saja,
//     DROP kolom operation_key mentah. Rerun = no-op terverifikasi.
require '/var/www/html/db_config.php';
$db = $conn;
function a42_fail($msg) { echo "GAGAL $msg\n"; exit(1); }
function a42_cols($db, $t) {
    $cols = [];
    $r = $db->query("SHOW COLUMNS FROM `$t`");
    if (!$r) a42_fail("SHOW COLUMNS $t: " . $db->error);
    while ($row = $r->fetch_assoc()) $cols[] = $row['Field'];
    return $cols;
}
function a42_pk($db, $t) {
    $r = $db->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t' AND INDEX_NAME='PRIMARY'");
    return $r ? (string)($r->fetch_assoc()['c'] ?? '') : '';
}
function a42_engine($db, $t) {
    $r = $db->query("SELECT ENGINE e FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t'");
    return $r ? (string)($r->fetch_assoc()['e'] ?? '') : '';
}

// 1) Tabel karantina per-event+ledger.
$ddlQ = "CREATE TABLE IF NOT EXISTS paylist_legacy_quarantine_claims (
  account varchar(64) NOT NULL,
  log_id bigint NOT NULL,
  legacy_pemasukan_id int NOT NULL,
  legacy_idtrx_hash char(64) NOT NULL,
  id_pelanggan int NOT NULL,
  base_amount bigint NOT NULL,
  amount bigint NOT NULL,
  ambiguity_class varchar(64) NOT NULL,
  status enum('quarantined','released') NOT NULL DEFAULT 'quarantined',
  payment_id int DEFAULT NULL,
  evidence_key_hash char(64) DEFAULT NULL,
  created_at timestamp NOT NULL DEFAULT current_timestamp(),
  released_at timestamp NULL DEFAULT NULL,
  PRIMARY KEY (account, log_id, legacy_pemasukan_id),
  KEY idx_qc_pel_base_status (account, id_pelanggan, base_amount, status),
  KEY idx_qc_ledger (legacy_pemasukan_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
$beforeQ = $db->query("SHOW TABLES LIKE 'paylist_legacy_quarantine_claims'")->num_rows;
if (!$db->query($ddlQ)) a42_fail('create quarantine: ' . $db->error);
$pkQ = a42_pk($db, 'paylist_legacy_quarantine_claims');
$engQ = a42_engine($db, 'paylist_legacy_quarantine_claims');
$nQ = (int)$db->query("SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims")->fetch_assoc()['n'];
echo "paylist_legacy_quarantine_claims " . ($beforeQ ? 'sudah ada' : 'dibuat')
   . " engine=$engQ pk=$pkQ rows=$nQ cols=" . implode(',', a42_cols($db, 'paylist_legacy_quarantine_claims')) . "\n";
if ($pkQ !== 'account,log_id,legacy_pemasukan_id' || $engQ !== 'InnoDB') a42_fail('skema quarantine mismatch');

// Tabel lama utuh (hanya dibaca hitungannya untuk bukti).
$oldExists = $db->query("SHOW TABLES LIKE 'paylist_legacy_ambiguity'")->num_rows;
if ($oldExists) {
    $nOld = (int)$db->query("SELECT COUNT(*) n FROM paylist_legacy_ambiguity")->fetch_assoc()['n'];
    echo "paylist_legacy_ambiguity (lama, tidak disentuh) rows=$nOld pk=" . a42_pk($db, 'paylist_legacy_ambiguity') . "\n";
} else {
    echo "paylist_legacy_ambiguity (lama) tidak ada\n";
}

// 2) Operation key hash.
$t = 'paylist_manual_operations';
if (!$db->query("SHOW TABLES LIKE '$t'")->num_rows) a42_fail("$t tidak ada");
$cols = a42_cols($db, $t);
$rowsBefore = (int)$db->query("SELECT COUNT(*) n FROM $t")->fetch_assoc()['n'];
echo "$t awal rows=$rowsBefore pk=" . a42_pk($db, $t) . " cols=" . implode(',', $cols) . "\n";
if (!in_array('operation_key_hash', $cols, true)) {
    if (!$db->query("ALTER TABLE $t ADD COLUMN operation_key_hash char(64) DEFAULT NULL AFTER account")) {
        a42_fail('add hash col: ' . $db->error);
    }
    echo "$t kolom operation_key_hash ditambah\n";
    $cols = a42_cols($db, $t);
}
if (in_array('operation_key', $cols, true)) {
    if (!$db->query("UPDATE $t SET operation_key_hash = SHA2(operation_key, 256) WHERE operation_key_hash IS NULL")) {
        a42_fail('backfill hash: ' . $db->error);
    }
    $nullHash = (int)$db->query("SELECT COUNT(*) n FROM $t WHERE operation_key_hash IS NULL OR operation_key_hash = ''")->fetch_assoc()['n'];
    if ($nullHash !== 0) a42_fail("hash kosong sesudah backfill: $nullHash");
    $dup = (int)$db->query("SELECT COUNT(*) n FROM (SELECT operation_key_hash FROM $t GROUP BY operation_key_hash HAVING COUNT(*) > 1) d")->fetch_assoc()['n'];
    if ($dup !== 0) a42_fail("duplikat hash lintas akun: $dup grup — abort sebelum PK/drop");
    echo "$t backfill hash OK, duplikat hash 0\n";
    if (a42_pk($db, $t) !== 'operation_key_hash') {
        if (!$db->query("ALTER TABLE $t DROP PRIMARY KEY, ADD PRIMARY KEY (operation_key_hash)")) {
            a42_fail('ganti PK hash: ' . $db->error);
        }
        echo "$t PK menjadi operation_key_hash\n";
    }
    if (!$db->query("ALTER TABLE $t MODIFY operation_key_hash char(64) NOT NULL, DROP COLUMN operation_key")) {
        a42_fail('drop kolom mentah: ' . $db->error);
    }
    echo "$t kolom operation_key mentah di-drop\n";
}
$cols = a42_cols($db, $t);
$pk = a42_pk($db, $t);
$eng = a42_engine($db, $t);
$rowsAfter = (int)$db->query("SELECT COUNT(*) n FROM $t")->fetch_assoc()['n'];
echo "$t akhir rows=$rowsAfter engine=$eng pk=$pk cols=" . implode(',', $cols) . "\n";
if (in_array('operation_key', $cols, true)) a42_fail('kolom mentah masih ada');
if (!in_array('operation_key_hash', $cols, true)) a42_fail('kolom hash hilang');
if ($pk !== 'operation_key_hash' || $eng !== 'InnoDB') a42_fail('skema operations mismatch');
if ($rowsAfter !== $rowsBefore) a42_fail("jumlah baris berubah $rowsBefore -> $rowsAfter");
echo "MIGRATE-AUDIT42A-WG-OK\n";
