<?php
// Audit59-C D35 negatif warganet: enqueue + flush fungsi asli saat
// alert nonaktif; antrean/config/918 harus utuh persis.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db = $conn ?? ($mysqli ?? null);
function snap($db) {
    $cfg = $db->query("SELECT id, enabled, LENGTH(wa_number) ln FROM paylist_alert_config ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    $rows = $db->query("SELECT id, log_id, status, attempts FROM paylist_alert_outbox ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    $log = $db->query("SELECT id, match_status, applied_at, amount FROM paylist_log WHERE id IN (918,919,920) ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    return ['cfg' => $cfg, 'n' => count($rows),
            'hash' => hash('sha256', json_encode($rows)),
            'status' => array_count_values(array_column($rows, 'status')),
            'log918' => $log, 'log918_hash' => hash('sha256', json_encode($log))];
}
$a = snap($db);
echo "awal=" . json_encode($a) . "\n";
// Enqueue negatif: log fixture tidak ada + kandidat fixture.
paylist_ambiguous_alert($db, 999999059, [['id' => 999999059]]);
$b = snap($db);
echo "sesudah_enqueue=" . json_encode($b) . "\n";
echo ($a === $b ? "PASS enqueue nonaktif tidak mengubah antrean\n" : "FAIL enqueue mengubah antrean\n");
$st = paylist_alert_flush($db);
echo "flush=" . json_encode($st) . "\n";
echo (($st['disabled'] ?? 0) === 1 && ($st['sent'] ?? -1) === 0 ? "PASS flush disabled=1 sent=0\n" : "FAIL flush bukan disabled\n");
$c = snap($db);
echo "akhir=" . json_encode($c) . "\n";
echo ($a === $c ? "PASS antrean+config+918 utuh persis\n" : "FAIL keadaan akhir berubah\n");
echo "D35-NEG-WG-SELESAI\n";
