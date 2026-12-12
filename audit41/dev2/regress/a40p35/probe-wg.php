<?php
// Probe read-only audit40 warganet staging: skema + hitungan agregat saja.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
function qn($db,$s){$r=$db->query($s); if(!$r){echo "QERR $s :: ".$db->error."\n"; return -1;} return (int)$r->fetch_assoc()['n'];}
function show($db,$label,$s){echo "== $label ==\n"; $r=$db->query($s); if(!$r){echo "QERR ".$db->error."\n"; return;} while($row=$r->fetch_assoc()) echo json_encode($row)."\n";}
echo "db=". $db->query("SELECT DATABASE() d")->fetch_assoc()['d'] . " now=". $db->query("SELECT NOW() n")->fetch_assoc()['n'] . "\n";
show($db,'SHOW CREATE pemasukan',"SHOW CREATE TABLE pemasukan");
show($db,'index pemasukan',"SHOW INDEX FROM pemasukan");
show($db,'index payment',"SHOW INDEX FROM payment");
show($db,'index paylist_spent_claims',"SHOW INDEX FROM paylist_spent_claims");
show($db,'kolom pemasukan',"SHOW COLUMNS FROM pemasukan");
show($db,'kolom payment',"SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment' ORDER BY ORDINAL_POSITION");
show($db,'metode counts (bila ada)',"SELECT metode, COUNT(*) n FROM pemasukan GROUP BY metode");
echo "pemasukan total=".qn($db,"SELECT COUNT(*) n FROM pemasukan")."\n";
echo "klaim total=".qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims")."\n";
show($db,'klaim identity prefix',"SELECT CASE WHEN identity_key='noref' THEN 'noref' WHEN identity_key LIKE 'ref:%' THEN 'ref' WHEN identity_key LIKE 'manual:%' THEN 'manual' ELSE 'lain' END k, COUNT(*) n FROM paylist_spent_claims GROUP BY k");
echo "918logged=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")." outbox=".qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox")."\n";
echo "payment total=".qn($db,"SELECT COUNT(*) n FROM payment")."\n";
