<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$logId = (int)($argv[1] ?? 0);
echo json_encode(qris_match_notification($conn, $logId)) . "\n";
