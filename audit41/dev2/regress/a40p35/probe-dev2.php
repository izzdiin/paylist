<?php
// Probe read-only audit40 deV2: skema + hitungan agregat saja (tanpa data pribadi mentah).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
function qn($db,$s){$r=$db->query($s); if(!$r){echo "QERR $s :: ".$db->error."\n"; return -1;} return (int)$r->fetch_assoc()['n'];}
function show($db,$label,$s){echo "== $label ==\n"; $r=$db->query($s); if(!$r){echo "QERR ".$db->error."\n"; return;} while($row=$r->fetch_assoc()) echo json_encode($row)."\n";}
echo "db=". $db->query("SELECT DATABASE() d")->fetch_assoc()['d'] . " now=". $db->query("SELECT NOW() n, CURDATE() c")->fetch_assoc()['n'] . "\n";
show($db,'SHOW CREATE pemasukan',"SHOW CREATE TABLE pemasukan");
show($db,'index pemasukan',"SHOW INDEX FROM pemasukan");
show($db,'index proforma',"SHOW INDEX FROM proforma");
show($db,'index qris_spent_claims',"SHOW INDEX FROM qris_spent_claims");
show($db,'kolom pemasukan',"SHOW COLUMNS FROM pemasukan");
show($db,'metode counts',"SELECT metode, COUNT(*) n, MIN(tanggal_pembayaran) mn, MAX(tanggal_pembayaran) mx FROM pemasukan GROUP BY metode");
echo "pemasukan total=".qn($db,"SELECT COUNT(*) n FROM pemasukan")."\n";
echo "manual total=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE metode='Manual'")."\n";
echo "manual >7d (tgl < CURDATE-7)=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE metode='Manual' AND tanggal_pembayaran < DATE_SUB(CURDATE(),INTERVAL 7 DAY)")."\n";
echo "manual dlm jendela=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE metode='Manual' AND tanggal_pembayaran BETWEEN DATE_SUB(CURDATE(),INTERVAL 7 DAY) AND DATE_ADD(CURDATE(),INTERVAL 1 DAY)")."\n";
echo "manual tgl NULL/kosong=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE metode='Manual' AND (tanggal_pembayaran IS NULL OR tanggal_pembayaran='0000-00-00')")."\n";
// join proforma INV->PRO
show($db,'manual>7d join/kode',"SELECT CASE WHEN p.id IS NULL THEN 'tanpa-proforma' WHEN p.kode_unik IS NULL THEN 'kode-NULL' ELSE 'kode-ada' END k, COUNT(*) n FROM pemasukan m LEFT JOIN proforma p ON p.idtrx=REPLACE(m.idtrx,'INV-','PRO-') WHERE m.metode='Manual' AND m.tanggal_pembayaran < DATE_SUB(CURDATE(),INTERVAL 7 DAY) GROUP BY k");
show($db,'manual semua join/kode',"SELECT CASE WHEN p.id IS NULL THEN 'tanpa-proforma' WHEN p.kode_unik IS NULL THEN 'kode-NULL' ELSE 'kode-ada' END k, COUNT(*) n FROM pemasukan m LEFT JOIN proforma p ON p.idtrx=REPLACE(m.idtrx,'INV-','PRO-') WHERE m.metode='Manual' GROUP BY k");
echo "klaim total=".qn($db,"SELECT COUNT(*) n FROM qris_spent_claims")."\n";
show($db,'klaim per kind',"SELECT claim_kind, COUNT(*) n FROM qris_spent_claims GROUP BY claim_kind");
echo "918logged=".qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'")." outbox=".qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")."\n";
// tagihan format agregat manual>7d: numerik murni?
show($db,'tagihan format manual>7d',"SELECT CASE WHEN m.tagihan REGEXP '^[0-9]+(\\.[0-9]{1,2})?$' THEN 'numerik' ELSE 'lain' END k, COUNT(*) n, SUM(CAST(m.tagihan AS DECIMAL(14,2))=0) nol FROM pemasukan m WHERE m.metode='Manual' AND m.tanggal_pembayaran < DATE_SUB(CURDATE(),INTERVAL 7 DAY) GROUP BY k");
// duplikat nominal tagihan manual>7d
echo "manual>7d nominal tagihan unik=".qn($db,"SELECT COUNT(DISTINCT CAST(tagihan AS DECIMAL(14,2))) n FROM pemasukan WHERE metode='Manual' AND tanggal_pembayaran < DATE_SUB(CURDATE(),INTERVAL 7 DAY)")."\n";
echo "proforma total=".qn($db,"SELECT COUNT(*) n FROM proforma")." kodeNULL=".qn($db,"SELECT COUNT(*) n FROM proforma WHERE kode_unik IS NULL")."\n";
show($db,'kolom proforma ringkas',"SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='proforma' ORDER BY ORDINAL_POSITION");
