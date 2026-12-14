<?php
// Runner apply deV2 TANPA memuat qris_match.php — HANYA untuk uji lomba
// d20-race (fail-closed: qris_apply_payment wajib memuat sendiri lapisan
// klaim-resi; bila pemanggil tidak memuat match.php, klaim tetap
// ditegakkan — bukan dilewati diam-diam seperti fail-open lama).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo json_encode(['applied' => false, 'note' => 'DB-GAGAL']) . "\n"; exit(1); }
$logId = (int)($argv[1] ?? 0);
$res = qris_apply_payment($db, $logId);
echo json_encode($res) . "\n";
