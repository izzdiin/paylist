<?php
// D35 fixture sintetis: enqueue + flush harus NO-OP, antrean utuh, tanpa kirim.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
require_once '/var/www/html/paylist/paylist_match.php';
function snap($db, $label) {
    $counts = []; $total = 0;
    $res = $db->query("SELECT status, COUNT(*) n FROM paylist_alert_outbox GROUP BY status ORDER BY status");
    while ($r = $res->fetch_assoc()) { $counts[$r['status']] = (int)$r['n']; $total += (int)$r['n']; }
    $h = hash_init('sha256');
    $res = $db->query("SELECT * FROM paylist_alert_outbox ORDER BY id ASC");
    while ($r = $res->fetch_assoc()) hash_update($h, json_encode($r, JSON_UNESCAPED_SLASHES) . "\n");
    $syn = (int)$db->query("SELECT COUNT(*) n FROM paylist_alert_outbox WHERE log_id = 999999001")->fetch_assoc()['n'];
    $cfg = $db->query("SELECT enabled FROM paylist_alert_config ORDER BY id ASC LIMIT 1")->fetch_assoc();
    echo $label . " enabled=" . $cfg['enabled'] . " total=$total counts=" . json_encode($counts)
       . " digest=" . hash_final($h) . " synthetic_rows=$syn\n";
    return [$total, $counts];
}
echo "ts=" . date('c') . "\n";
snap($db, 'SEBELUM-FIXTURE');
// Enqueue sintetis 2x (log_id fiktif, kandidat fiktif): harus diam, nol baris baru.
paylist_ambiguous_alert($db, 999999001, [['id' => 999999], ['id' => 999998]]);
paylist_ambiguous_alert($db, 999999001, [['id' => 999999]]);
snap($db, 'SESUDAH-ENQUEUE-SINTETIS-2X');
// Flush langsung: harus disabled=1 sebelum reaper/klaim/kirim.
$stats = paylist_alert_flush($db);
echo "FLUSH-LANGSUNG stats=" . json_encode($stats) . "\n";
snap($db, 'SESUDAH-FLUSH-LANGSUNG');
