<?php
// Runner lomba apply Audit36-D20 warganet: HANYA memuat paylist_apply.php
// (tanpa paylist_match.php) — membuktikan auto-load klaim-resi fail-closed
// (perbaikan A35 P1, SHA cbc37a78) di dalam paylist_apply_payment sendiri.
// Dipanggil drive 2x paralel per log. Argumen: <log_id>.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_apply.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$logId = (int)($argv[1] ?? 0);
if ($logId <= 0) { echo "log_id wajib\n"; exit(2); }
echo json_encode(paylist_apply_payment($db, $logId)) . "\n";
