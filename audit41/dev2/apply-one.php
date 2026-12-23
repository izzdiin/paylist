<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
echo json_encode(qris_apply_payment($conn, (int)($argv[1] ?? 0))) . "\n";
