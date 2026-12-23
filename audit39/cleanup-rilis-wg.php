<?php
require '/var/www/html/db_config.php';
$db = $conn ?? $mysqli;
$db->query("DELETE FROM paylist_manual_releases WHERE id IN (21,22) AND bound_by='A36D20-uji'");
echo "deleted=" . $db->affected_rows . "\n";
$r = $db->query("SELECT COUNT(*) n FROM paylist_manual_releases");
echo "rilis_sesudah=" . $r->fetch_assoc()['n'] . "\n";
$r = $db->query("SELECT id,match_status FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");
while ($x = $r->fetch_assoc()) echo $x['id'] . "=" . $x['match_status'] . " ";
echo "\n";
