<?php
// Runner apply warganet TANPA memuat paylist_match.php — HANYA untuk uji
// x1d (fail-closed / auto-load lapisan klaim-resi). Pemanggil normal
// (notify.php, rematch) selalu memuat match.php dulu; runner ini membuktikan
// perilaku apply bila pemanggil TIDAK memuatnya.
// SEBELUM perbaikan: klaim dilewati diam-diam (fail-open) -> settlement ganda.
// SESUDAH perbaikan: apply memuat match.php sendiri -> klaim ditegakkan.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_apply.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo json_encode(['applied' => false, 'note' => 'DB-GAGAL']) . "\n"; exit(1); }
$logId = (int)($argv[1] ?? 0);
$res = paylist_apply_payment($db, $logId);
echo json_encode($res) . "\n";
