<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn ?? ($mysqli ?? null);
function snap($db) {
    $cfg = $db->query("SELECT id, enabled, LENGTH(wa_number) ln FROM qris_alert_config ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    $rows = $db->query("SELECT id, log_id, status, attempts FROM qris_alert_outbox ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    $log = $db->query("SELECT id, match_status, applied_at, amount FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    return ['cfg' => $cfg, 'n' => count($rows), 'hash' => hash('sha256', json_encode($rows)),
            'status' => array_count_values(array_column($rows, 'status')), 'log918' => $log];
}
$a = snap($db); echo "awal=" . json_encode($a) . "\n";
qris_ambiguous_alert($db, 999999060, [['id' => 999999060]]);
$b = snap($db);
echo ($a === $b ? "PASS enqueue deV2 NO-OP antrean utuh\n" : "FAIL enqueue mengubah antrean\n");
try {
    $st = qris_alert_flush($db);
    echo "flush=" . json_encode($st) . "\nFAIL flush langsung tidak ditolak fence\n";
} catch (Throwable $e) {
    echo "PASS flush langsung ditolak: " . $e->getMessage() . "\n";
}
$c = snap($db); echo "akhir=" . json_encode($c) . "\n";
echo ($a === $c ? "PASS antrean+config+918 utuh persis\n" : "FAIL keadaan akhir berubah\n");
