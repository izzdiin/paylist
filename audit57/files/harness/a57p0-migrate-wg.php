<?php
// Migrasi Audit57 warganet staging: ledger generasi alokasi +
// backfill first-observed kandidat berkode saat ini.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
$db->query("CREATE TABLE IF NOT EXISTS paylist_allocation_generations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payment_id INT NOT NULL,
  kode_unik INT NULL,
  expected_nominal INT NULL,
  kind VARCHAR(32) NOT NULL,
  allocated_at DATETIME NOT NULL,
  KEY idx_paylist_allocgen_target (payment_id, id)
) ENGINE=InnoDB");
$r = $db->query("SELECT id, tagihan, kode_unik FROM payment
  WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
$ins = $db->prepare("INSERT INTO paylist_allocation_generations (payment_id, kode_unik, expected_nominal, kind, allocated_at)
  SELECT ?, ?, ?, 'backfill-observed', NOW() WHERE NOT EXISTS
  (SELECT 1 FROM paylist_allocation_generations WHERE payment_id = ?)");
$n = 0; $total = 0;
while ($row = $r->fetch_assoc()) {
    $total++;
    $dasar = (int)ceil((float)$row['tagihan']);
    $nominal = $dasar + (int)ceil($dasar * 0.007) + (int)$row['kode_unik'];
    $pid = (int)$row['id']; $kode = (int)$row['kode_unik'];
    $ins->bind_param('iiii', $pid, $kode, $nominal, $pid);
    $ins->execute();
    $n += $ins->affected_rows;
}
$ins->close();
$c = (int)$db->query("SELECT COUNT(*) c FROM paylist_allocation_generations")->fetch_assoc()['c'];
echo "MIGRATE-A57-WG kandidat_berkode=$total backfill_baru=$n ledger_total=$c\n";
