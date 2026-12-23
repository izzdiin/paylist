<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn ?? ($mysqli ?? null);
function qn($db,$s){$r=$db->query($s); if(!$r){echo "QERR ".$db->error."\n"; return -1;} return (int)$r->fetch_assoc()['n'];}
function show($db,$label,$s){echo "== $label ==\n"; $r=$db->query($s); if(!$r){echo "QERR ".$db->error."\n"; return;} while($row=$r->fetch_assoc()) echo json_encode($row)."\n";}
show($db,'manual idtrx prefix',"SELECT LEFT(idtrx,4) p, COUNT(*) n FROM pemasukan WHERE metode='Manual' GROUP BY p");
show($db,'manual joined proforma status',"SELECT COALESCE(p.status,'(tanpa)') s, COUNT(*) n FROM pemasukan m LEFT JOIN proforma p ON p.idtrx=REPLACE(m.idtrx,'INV-','PRO-') WHERE m.metode='Manual' GROUP BY s");
show($db,'manual tagihan vs proforma',"SELECT CASE WHEN p.id IS NULL THEN 'tanpa' WHEN CAST(m.tagihan AS DECIMAL(14,2))=p.total_tagihan THEN 'tagihan=total' WHEN CAST(m.tagihan AS DECIMAL(14,2))=p.tagihan THEN 'tagihan=dasar' ELSE 'lain' END k, COUNT(*) n FROM pemasukan m LEFT JOIN proforma p ON p.idtrx=REPLACE(m.idtrx,'INV-','PRO-') WHERE m.metode='Manual' GROUP BY k");
show($db,'QRIS tagihan vs proforma',"SELECT CASE WHEN p.id IS NULL THEN 'tanpa' WHEN CAST(m.tagihan AS DECIMAL(14,2))=p.total_tagihan THEN 'tagihan=total' WHEN CAST(m.tagihan AS DECIMAL(14,2))=p.tagihan THEN 'tagihan=dasar' ELSE 'lain' END k, COUNT(*) n FROM pemasukan m LEFT JOIN proforma p ON p.idtrx=REPLACE(m.idtrx,'INV-','PRO-') WHERE m.metode='QRIS' GROUP BY k");
echo "account=".qris_spent_account()."\n";
// nominal turunan manual>7d: tagihan persis + expected bila kode ada; berapa sudah terklaim
$rows=$db->query("SELECT m.id_pembayaran,m.idtrx,m.id_pelanggan,m.tagihan,m.tanggal_pembayaran,p.id pid,p.tagihan p_tagihan,p.addon,p.biaya_instalasi,p.pajak,p.diskon,p.total_tagihan,p.kode_unik FROM pemasukan m LEFT JOIN proforma p ON p.idtrx=REPLACE(m.idtrx,'INV-','PRO-') WHERE m.metode='Manual' AND m.tanggal_pembayaran < DATE_SUB(CURDATE(),INTERVAL 7 DAY) ORDER BY m.tanggal_pembayaran,m.id_pembayaran")->fetch_all(MYSQLI_ASSOC);
$amtSet=[]; $expSet=[]; $kodeAda=0;$kodeNull=0;$tanpa=0;
foreach($rows as $r){ $t=qris_manual_tagihan_nominal($r['tagihan']); if($t>0)$amtSet[$t]=true;
  if($r['pid']===null)$tanpa++; elseif($r['kode_unik']===null)$kodeNull++; else{$kodeAda++; $e=qris_expected_nominal(qris_base_from_proforma_row(['total_tagihan'=>$r['total_tagihan'],'tagihan'=>$r['p_tagihan'],'addon'=>$r['addon'],'biaya_instalasi'=>$r['biaya_instalasi'],'pajak'=>$r['pajak'],'diskon'=>$r['diskon']]),(int)$r['kode_unik']); $expSet[$e]=true;} }
echo "manual>7d baris=".count($rows)." kodeAda=$kodeAda kodeNull=$kodeNull tanpa=$tanpa nominalTagihanUnik=".count($amtSet)." nominalExpectedUnik=".count($expSet)."\n";
$all=array_unique(array_merge(array_keys($amtSet),array_keys($expSet)));
$covered=0;$uncovered=[];
foreach($all as $a){ $c=qris_spent_claim_lookup($db,qris_spent_account(),(int)$a); if($c)$covered++; else $uncovered[]=(int)$a; }
echo "nominal turunan unik=".count($all)." sudahTerklaim=$covered belum=".count($uncovered)."\n";
// berapa baris yang nominal turunannya belum terklaim (per baris)
$uncRows=0; foreach($rows as $r){ $t=qris_manual_tagihan_nominal($r['tagihan']); if(!qris_spent_claim_lookup($db,qris_spent_account(),$t)) $uncRows++; }
echo "baris manual>7d tagihan belum terklaim=$uncRows\n";
// applied log uncovered?
echo "log applied=".qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0")." nominal applied unik=".qn($db,"SELECT COUNT(DISTINCT amount) n FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0")."\n";
show($db,'explain ledger query persis harness a39',"EXPLAIN SELECT m.id_pembayaran, m.idtrx FROM pemasukan m LEFT JOIN proforma p ON p.idtrx = REPLACE(m.idtrx, 'INV-', 'PRO-') WHERE m.metode = 'Manual' AND m.tanggal_pembayaran BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND DATE_ADD(CURDATE(), INTERVAL 1 DAY) AND (CAST(m.tagihan AS DECIMAL(14,2)) = 614501 OR CAST(m.tagihan AS DECIMAL(14,2)) = 610000 OR m.id_pelanggan = 999999870 OR p.kode_unik IS NOT NULL)");
