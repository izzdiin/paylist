<?php
// Migrasi Audit37 deV2 staging: tabel klaim spent durable + backfill
// dari log yang sudah diterapkan (klaim dasar per (account, amount),
// pemilik = log ter-apply paling awal untuk nominal itu).
// Idempoten: CREATE TABLE IF NOT EXISTS + INSERT IGNORE per klaim.
// Tidak mengubah baris log/proforma/pemasukan yang ada. Rollback =
// DROP TABLE qris_spent_claims (hanya sebelum kode A37 live).
// Dijalankan di container di bawah flock singlewriter host.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$ddlOnly = in_array('--ddl-only', $argv ?? [], true);
if (!$ddlOnly) {
    require_once '/var/www/html/bayarQR/qris_match.php';
    if (!function_exists('qris_claim_spent')) { echo "FUNGSI-KLAIM-HILANG (deploy qris_match.php A37 dulu)\n"; exit(1); }
}

$ddl = "CREATE TABLE IF NOT EXISTS `qris_spent_claims` (
  `account` varchar(64) NOT NULL,
  `claim_key` char(64) NOT NULL,
  `amount` bigint(20) unsigned NOT NULL,
  `log_id` bigint(20) unsigned NOT NULL,
  `proforma_id` int(11) DEFAULT NULL,
  `fingerprint_hash` char(64) DEFAULT NULL,
  `receipt_ref` varchar(64) DEFAULT NULL,
  `claim_kind` varchar(32) NOT NULL DEFAULT 'amount',
  `evidence_key_hash` char(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`account`,`claim_key`),
  KEY `idx_spent_amount` (`account`,`amount`),
  KEY `idx_spent_log` (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
if (!$db->query($ddl)) { echo "DDL-GAGAL: " . $db->error . "\n"; exit(1); }
echo "tabel qris_spent_claims siap\n";
if ($ddlOnly) { echo "DDL-A37-OK\n"; exit(0); }

$account = qris_spent_account();
// Backfill: satu klaim dasar per nominal dari log ter-apply.
// INSERT IGNORE lewat qris_claim_spent tidak bisa (duplikat = milik
// log lain, bukan error) — pakai INSERT IGNORE langsung agar
// idempoten dan pemilik paling awal yang menang.
$res = $db->query("SELECT id, amount, raw_title, raw_text, matched_id_proforma, receipt_ref, applied_at FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount IS NOT NULL AND amount > 0 ORDER BY applied_at ASC, id ASC");
$rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
$ins = $db->prepare("INSERT IGNORE INTO qris_spent_claims (account, claim_key, amount, log_id, proforma_id, fingerprint_hash, receipt_ref, claim_kind, evidence_key_hash, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'backfill', NULL, ?)");
$baru = 0; $lewat = 0;
foreach ($rows as $r) {
    $key = qris_spent_claim_key($account, (int)$r['amount']);
    $fp = qris_spent_fingerprint_hash((int)$r['amount'], (string)$r['raw_title'], (string)$r['raw_text']);
    $amt = (int)$r['amount']; $lid = (int)$r['id'];
    $prof = $r['matched_id_proforma'] !== null ? (int)$r['matched_id_proforma'] : null;
    $ref = $r['receipt_ref'] !== null && $r['receipt_ref'] !== '' ? (string)$r['receipt_ref'] : null;
    $cat = (string)$r['applied_at'];
    $ins->bind_param('ssiissss', $account, $key, $amt, $lid, $prof, $fp, $ref, $cat);
    $ins->execute();
    if ($ins->affected_rows === 1) $baru++; else $lewat++;
}
$ins->close();
$total = (int)$db->query("SELECT COUNT(*) n FROM qris_spent_claims")->fetch_assoc()['n'];
$byKind = [];
$r2 = $db->query("SELECT claim_kind, COUNT(*) n FROM qris_spent_claims GROUP BY claim_kind");
while ($row = $r2->fetch_assoc()) $byKind[$row['claim_kind']] = (int)$row['n'];
echo "backfill: log ter-apply=" . count($rows) . " klaim baru=$baru dilewati(duplikat nominal)=$lewat total klaim=$total per-kind=" . json_encode($byKind) . "\n";
echo "MIGRASI-A37-OK\n";
