<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db = $conn ?? ($mysqli ?? null);
function qn($db,$s){$r=$db->query($s); if(!$r){echo "QERR ".$db->error."\n"; return -1;} return (int)$r->fetch_assoc()['n'];}
function show($db,$label,$s){echo "== $label ==\n"; $r=$db->query($s); if(!$r){echo "QERR ".$db->error."\n"; return;} while($row=$r->fetch_assoc()) echo json_encode($row)."\n";}
show($db,'tipe_payment counts',"SELECT tipe_payment, COUNT(*) n, MIN(tanggal_pembayaran) mn, MAX(tanggal_pembayaran) mx FROM pemasukan GROUP BY tipe_payment");
echo "pemasukan total=".qn($db,"SELECT COUNT(*) n FROM pemasukan")."\n";
echo "manual total=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE tipe_payment='manual'")."\n";
echo "manual >7d=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE tipe_payment='manual' AND tanggal_pembayaran < DATE_SUB(CURDATE(),INTERVAL 7 DAY)")."\n";
echo "manual dlm jendela=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE tipe_payment='manual' AND tanggal_pembayaran BETWEEN DATE_SUB(CURDATE(),INTERVAL 7 DAY) AND DATE_ADD(CURDATE(),INTERVAL 1 DAY)")."\n";
show($db,'manual idtrx prefix',"SELECT LEFT(idtrx,4) p, COUNT(*) n FROM pemasukan WHERE tipe_payment='manual' GROUP BY p");
show($db,'payment metode/status',"SELECT metode, status, COUNT(*) n FROM payment GROUP BY metode,status");
show($db,'payment kode',"SELECT CASE WHEN kode_unik IS NULL THEN 'kode-NULL' ELSE 'kode-ada' END k, COUNT(*) n FROM payment GROUP BY k");
echo "manual join payment idtrx persis=".qn($db,"SELECT COUNT(*) n FROM pemasukan m JOIN payment p ON p.idtrx=m.idtrx WHERE m.tipe_payment='manual'")."\n";
echo "manual>7d nominal tagihan unik=".qn($db,"SELECT COUNT(DISTINCT CAST(tagihan AS DECIMAL(14,2))) n FROM pemasukan WHERE tipe_payment='manual' AND tanggal_pembayaran < DATE_SUB(CURDATE(),INTERVAL 7 DAY)")."\n";
show($db,'manual tagihan format',"SELECT CASE WHEN tagihan REGEXP '^[0-9]+(\\.[0-9]{1,2})?$' THEN 'numerik' ELSE 'lain' END k, COUNT(*) n FROM pemasukan WHERE tipe_payment='manual' GROUP BY k");
echo "klaim total=".qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims")."\n";
show($db,'klaim identity',"SELECT CASE WHEN identity_key='noref' THEN 'noref' WHEN identity_key LIKE 'ref:%' THEN 'ref' WHEN identity_key LIKE 'manual:%' THEN 'manual' ELSE 'lain' END k, COUNT(*) n FROM paylist_spent_claims GROUP BY k");
echo "918logged=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")." outbox=".qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox")."\n";
// nominal turunan manual>7d tagihan persis, sudah terklaim?
$rows=$db->query("SELECT CAST(tagihan AS DECIMAL(14,2)) t, COUNT(*) n FROM pemasukan WHERE tipe_payment='manual' AND tanggal_pembayaran < DATE_SUB(CURDATE(),INTERVAL 7 DAY) GROUP BY t")->fetch_all(MYSQLI_ASSOC);
$cov=0;$unc=0;$uncRows=0;
foreach($rows as $r){ $a=(int)round((float)$r['t']); $c=qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE account='warganet' AND amount=$a"); if($c>0)$cov++; else {$unc++; $uncRows+=(int)$r['n'];} }
echo "manual>7d nominal unik=".count($rows)." sudahAdaKlaimNominal=$cov belum=$unc barisBelum=$uncRows\n";
echo "log applied=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE applied_at IS NOT NULL AND amount>0")."\n";
// fungsi expected wg?
echo "expected fn: ".(function_exists('paylist_expected_nominal')?'paylist_expected_nominal ':'').(function_exists('paylist_expected_amount')?'paylist_expected_amount':'')."\n";
show($db,'explain ledger manual 7d wg (analog)',"EXPLAIN SELECT m.id_pembayaran, m.idtrx FROM pemasukan m LEFT JOIN payment p ON p.idtrx = m.idtrx WHERE m.tipe_payment = 'manual' AND m.tanggal_pembayaran BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND DATE_ADD(CURDATE(), INTERVAL 1 DAY) AND (CAST(m.tagihan AS DECIMAL(14,2)) = 614501 OR m.id_pelanggan = 999999870 OR p.kode_unik IS NOT NULL)");
