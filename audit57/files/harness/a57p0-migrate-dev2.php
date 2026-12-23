<?php
// Migrasi Audit57 deV2 staging: ledger generasi alokasi + backfill
// first-observed kandidat berkode saat ini (BUKAN waktu lahir lampau).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn;
$db->query("CREATE TABLE IF NOT EXISTS qris_allocation_generations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  proforma_id INT NOT NULL,
  kode_unik INT NULL,
  expected_nominal INT NULL,
  kind VARCHAR(32) NOT NULL,
  allocated_at DATETIME NOT NULL,
  KEY idx_qris_allocgen_target (proforma_id, id)
) ENGINE=InnoDB");
$r = $db->query("SELECT id, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik
  FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
$ins = $db->prepare("INSERT INTO qris_allocation_generations (proforma_id, kode_unik, expected_nominal, kind, allocated_at)
  SELECT ?, ?, ?, 'backfill-observed', NOW() WHERE NOT EXISTS
  (SELECT 1 FROM qris_allocation_generations WHERE proforma_id = ?)");
$n = 0; $total = 0;
while ($row = $r->fetch_assoc()) {
    $total++;
    $base = (float)$row['total_tagihan'];
    if ($base <= 0) $base = (float)$row['tagihan'] + (float)$row['addon'] + (float)$row['biaya_instalasi'] + (float)$row['pajak'] - (float)$row['diskon'];
    $dasar = (int)ceil($base);
    $nominal = $dasar + (int)ceil($dasar * 0.007) + (int)$row['kode_unik'];
    $pid = (int)$row['id']; $kode = (int)$row['kode_unik'];
    $ins->bind_param('iiii', $pid, $kode, $nominal, $pid);
    $ins->execute();
    $n += $ins->affected_rows;
}
$ins->close();
$c = (int)$db->query("SELECT COUNT(*) c FROM qris_allocation_generations")->fetch_assoc()['c'];
echo "MIGRATE-A57-DEV2 kandidat_berkode=$total backfill_baru=$n ledger_total=$c\n";
