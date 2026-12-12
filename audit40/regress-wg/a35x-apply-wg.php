<?php
// Runner apply konkuren A35X warganet staging — proses terpisah:
// php /tmp/a35x-apply-wg.php <logId>
// Mencetak JSON hasil paylist_apply_payment.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
// Urutan muat = jalur produksi notify.php: match dulu, baru apply,
// supaya fungsi klaim-resi tersedia saat apply berjalan.
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo json_encode(['applied' => false, 'note' => 'DB-GAGAL']) . "\n"; exit(1); }
$logId = (int)($argv[1] ?? 0);
$res = paylist_apply_payment($db, $logId);
echo json_encode($res) . "\n";
