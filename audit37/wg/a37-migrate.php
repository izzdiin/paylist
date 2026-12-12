<?php
// Migrasi A37 warganet staging: tabel klaim spent durable + ikatan
// pelepasan manual + indeks sidik. Idempotent. Backfill klaim dari
// pembayaran ter-apply lama (satu klaim per nominal+identitas; yang
// pertama menang). Hanya CLI di container staging.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit(403); }
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$ddl = [
"CREATE TABLE IF NOT EXISTS paylist_spent_amount_locks (
  account VARCHAR(64) NOT NULL,
  amount BIGINT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (account, amount)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS paylist_spent_claims (
  account VARCHAR(64) NOT NULL,
  amount BIGINT NOT NULL,
  identity_key VARCHAR(191) NOT NULL,
  receipt_ref VARCHAR(64) NULL,
  fingerprint_hash CHAR(64) NOT NULL,
  log_id BIGINT NOT NULL,
  payment_id INT NULL,
  idtrx VARCHAR(255) NULL,
  claimed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (account, amount, identity_key),
  KEY idx_spent_claim_log (log_id),
  KEY idx_spent_claim_idtrx (idtrx)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS paylist_manual_releases (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account VARCHAR(64) NOT NULL,
  log_id BIGINT NOT NULL,
  payment_id INT NOT NULL,
  evidence_key VARCHAR(191) NOT NULL,
  bound_by VARCHAR(64) NOT NULL DEFAULT '',
  provider VARCHAR(16) NOT NULL DEFAULT '',
  amount BIGINT NOT NULL,
  action VARCHAR(24) NOT NULL DEFAULT 'manual-release',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  consumed_at TIMESTAMP NULL DEFAULT NULL,
  idtrx VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_manual_release_log (log_id),
  UNIQUE KEY uq_manual_release_evidence (evidence_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];
foreach ($ddl as $sql) {
    if (!$db->query($sql)) { echo "DDL-GAGAL: " . $db->error . "\n"; exit(1); }
}
echo "DDL-OK 3 tabel\n";
// Indeks sidik P2: lookup nominal+status+applied tanpa scan penuh.
$r = $db->query("SELECT COUNT(*) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_log' AND INDEX_NAME='idx_a37_amount_status_applied'");
$n = $r ? (int)$r->fetch_assoc()['n'] : 0;
if ($n === 0) {
    if (!$db->query("ALTER TABLE paylist_log ADD INDEX idx_a37_amount_status_applied (amount, match_status, applied_at)")) {
        echo "INDEX-GAGAL: " . $db->error . "\n"; exit(1);
    }
    echo "INDEX-DIBUAT idx_a37_amount_status_applied\n";
} else {
    echo "INDEX-SUDAH-ADA idx_a37_amount_status_applied\n";
}
// Backfill: pembayaran ter-apply lama -> klaim durable.
$before = (int)$db->query("SELECT COUNT(*) n FROM paylist_spent_claims")->fetch_assoc()['n'];
$res = $db->query("SELECT l.id, l.amount, l.receipt_ref, l.raw_title, l.raw_text, l.matched_id_payment, p.idtrx
  FROM paylist_log l LEFT JOIN payment p ON p.id = l.matched_id_payment
  WHERE l.match_status='matched' AND l.applied_at IS NOT NULL AND l.amount IS NOT NULL AND l.amount > 0
  ORDER BY l.applied_at ASC, l.id ASC");
$ins = $db->prepare("INSERT IGNORE INTO paylist_spent_claims (account, amount, identity_key, receipt_ref, fingerprint_hash, log_id, payment_id, idtrx) VALUES ('warganet', ?, ?, ?, ?, ?, ?, ?)");
$seen = 0;
while ($row = $res->fetch_assoc()) {
    $seen++;
    $ref = ($row['receipt_ref'] === null || $row['receipt_ref'] === '') ? null : (string)$row['receipt_ref'];
    $identity = $ref !== null ? 'ref:' . $ref : 'noref';
    $fp = hash('sha256', (string)$row['raw_title'] . "\0" . (string)$row['raw_text']);
    $amount = (int)$row['amount']; $logId = (int)$row['id'];
    $payId = $row['matched_id_payment'] === null ? null : (int)$row['matched_id_payment'];
    $idtrx = $row['idtrx'];
    $ins->bind_param('isssiis', $amount, $identity, $ref, $fp, $logId, $payId, $idtrx);
    $ins->execute();
}
$ins->close();
$after = (int)$db->query("SELECT COUNT(*) n FROM paylist_spent_claims")->fetch_assoc()['n'];
echo "BACKFILL ter-apply=$seen klaim_sebelum=$before klaim_sesudah=$after baru=" . ($after - $before) . "\n";
echo "MIGRASI-A37-OK\n";
