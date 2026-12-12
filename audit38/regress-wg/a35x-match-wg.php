<?php
// Runner matcher konkuren A35X warganet staging — proses terpisah:
// php /tmp/a35x-match-wg.php <logId>
// Mencetak JSON hasil paylist_match_notification.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo json_encode(['status' => 'db-gagal']) . "\n"; exit(1); }
$logId = (int)($argv[1] ?? 0);
$res = paylist_match_notification($db, $logId);
echo json_encode($res) . "\n";
