<?php
// Audit56 repro P0 deV2 staging — fixture sintetis A56R, dibersihkan.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn ?? ($mysqli ?? null);
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){$b=(int)ceil((float)$b);return $b+(int)ceil($b*0.007)+(int)$k;}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A56R Test','A56R-Profile','','','a56r-".substr((string)$id,-3)."',100000,CURDATE(),'a56r-fixture',0,'UNPAID',0,'A56R-NONE','0',NULL)");}
function mkProf($db,$pel,$suf,$base,$kode,$status='UNPAID'){
 $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A56R-$suf','A56R-NONE',$pel,'A56R Test','A56R-Profile',$base,CURDATE(),$base,'$status',$kode)");
 $pid=(int)$db->insert_id;
 $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A56R Test','INV-A56R-$suf','A56R-REF-$suf','$status','$pel','A56R-Profile',$base,NOW(),'Midtrans')");
 return $pid;}
function mkLog($db,$suf,$amt,$recvDaysAgo=0){
 $text=$db->real_escape_string('Rp '.number_format($amt,0,',','.').' di Intermedia Network Solution. A56R'.$suf);
 $recv=$recvDaysAgo>0?"(NOW() - INTERVAL $recvDaysAgo DAY)":"NOW()";
 $nt=date('Y-m-d H:i:s', time()-$recvDaysAgo*86400);
 $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,payload_json) VALUES ('A56R','com.gojek.gopaymerchant',$amt,'Pembayaran QRIS statis diterima','$text','$nt',$recv,'A56R-LOG$suf','logged','{}')");
 return (int)$db->insert_id;}
function profSt($db,$id){$r=q1($db,"SELECT status FROM proforma WHERE id=$id");return $r['status']??'?';}
function logSt($db,$id){$r=q1($db,"SELECT match_status,matched_id_proforma,applied_at,apply_note FROM qris_notif_log WHERE id=$id");return $r;}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A56R-$suf'");}
function masa($db,$pel){$r=q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");return (int)($r['masa_aktif']??-1);}
function callbackClaim($db,$pid,$pel,$suf,$base){ // simulasi predikat callback audit54/55
 $db->begin_transaction();
 $u=$db->prepare("UPDATE proforma SET status='PAID',tanggal_bayar=NOW() WHERE id=? AND status IN ('UNPAID','PENDING','EXPIRED')");
 $u->bind_param('i',$pid);$u->execute();$aff=$u->affected_rows;$u->close();
 if($aff!==1){$db->rollback();return false;}
 $tag=number_format((float)$base,2,'.','');
 $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user,biaya_instalasi,diskon) VALUES ('INV-A56R-$suf',$pel,'A56R Test','A56R-Profile','$tag',CURDATE(),'Midtrans','admin','0','0')");
 $db->query("UPDATE pelanggan SET status_pembayaran='PAID',masa_aktif=COALESCE(masa_aktif,0)+30 WHERE id_pelanggan=$pel");
 $db->commit();return true;}
function clean($db,$sufs,$pels){
 $ids=[];foreach($sufs as $s){$r=$db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A56R-LOG$s%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];}
 if($ids){$il=implode(',',$ids);foreach(['qris_spent_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox'] as $t)$db->query("DELETE FROM $t WHERE log_id IN ($il)");}
 foreach($sufs as $s){$db->query("DELETE FROM pemasukan WHERE idtrx='INV-A56R-$s'");$db->query("DELETE FROM payment WHERE idtrx='INV-A56R-$s'");$db->query("DELETE FROM proforma WHERE idtrx='PRO-A56R-$s'");}
 $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A56R-LOG%'");
 foreach($pels as $p){$db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan=$p");$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$p");}
}
$sufs=['R1A','R2A','R2B','R3A','R3C']; $pels=[999999861,999999862,999999863,999999864,999999865];
clean($db,$sufs,$pels);
echo "STATE 918=".qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")."\n";

// R1 event logged lama (40 hari, tanpa kandidat) vs tagihan baru hari ini
$pel=999999861;mkPel($db,$pel);$base=987100;$kode=261;$amt=expNom($base,$kode);
echo "R1 prakondisi kandidat=".count(qris_find_candidates($db,$amt))." klaim=".(qris_spent_claim_lookup($db,qris_spent_account(),$amt)?'ada':'null')."\n";
$lid=mkLog($db,'R1',$amt,40);
$m=qris_match_notification($db,$lid);
echo "R1 match-awal=".json_encode($m)." log=".logSt($db,$lid)['match_status']."\n";
$pid=mkProf($db,$pel,'R1A',$base,$kode);
$rm=qris_rematch_log($db,$lid,'a56-repro');
echo "R1 rematch=".json_encode($rm)." proforma=".profSt($db,$pid)." pemasukan=".masuk($db,'R1A')." masa=".masa($db,$pel)." RETARGET=".(!empty($rm['applied'])?'YA':'TIDAK')."\n";

// R2 tagihan A dilunasi callback (tanpa klaim spent), event QRIS logged, tagihan B baru nominal sama
$pelA=999999862;$pelB=999999863;mkPel($db,$pelA);mkPel($db,$pelB);$base2=987200;$kode2=262;$amt2=expNom($base2,$kode2);
echo "R2 prakondisi kandidat=".count(qris_find_candidates($db,$amt2))." klaim=".(qris_spent_claim_lookup($db,qris_spent_account(),$amt2)?'ada':'null')."\n";
$pidA=mkProf($db,$pelA,'R2A',$base2,$kode2);
echo "R2 callback A=".(callbackClaim($db,$pidA,$pelA,'R2A',$base2)?'menang':'kalah')." klaimSpentSesudahCallback=".(qris_spent_claim_lookup($db,qris_spent_account(),$amt2)?'ada':'null')."\n";
$lid2=mkLog($db,'R2',$amt2,0);
$m2=qris_match_notification($db,$lid2);
echo "R2 match-awal=".json_encode($m2)." log=".logSt($db,$lid2)['match_status']."\n";
$pidB=mkProf($db,$pelB,'R2B',$base2,$kode2);
$rm2=qris_rematch_log($db,$lid2,'a56-repro');
echo "R2 rematch=".json_encode($rm2)." proformaB=".profSt($db,$pidB)." pemasukanA=".masuk($db,'R2A')." pemasukanB=".masuk($db,'R2B')." masaB=".masa($db,$pelB)." RETARGET=".(!empty($rm2['applied'])?'YA':'TIDAK')."\n";

// R3 loser: pemenang historis ada (klaim spent), rematch loser vs tagihan C baru
$pel3=999999864;$pelC=999999865;mkPel($db,$pel3);mkPel($db,$pelC);$base3=987300;$kode3=263;$amt3=expNom($base3,$kode3);
echo "R3 prakondisi kandidat=".count(qris_find_candidates($db,$amt3))." klaim=".(qris_spent_claim_lookup($db,qris_spent_account(),$amt3)?'ada':'null')."\n";
$pid3=mkProf($db,$pel3,'R3A',$base3,$kode3);
$l31=mkLog($db,'R3W',$amt3,0);$l32=mkLog($db,'R3L',$amt3,0);
$m31=qris_match_notification($db,$l31);$m32=qris_match_notification($db,$l32);
$a31=qris_apply_payment($db,$l31);
echo "R3 pemenang applied=".(!empty($a31['applied'])?'ya':'tidak')." loser=".json_encode(logSt($db,$l32))."\n";
$pidC=mkProf($db,$pelC,'R3C',$base3,$kode3);
$rm3=qris_rematch_log($db,$l32,'a56-repro');
echo "R3 rematch-loser=".json_encode($rm3)." proformaC=".profSt($db,$pidC)." pemasukanC=".masuk($db,'R3C')." masaC=".masa($db,$pelC)." RETARGET=".(!empty($rm3['applied'])?'YA':'TIDAK')."\n";

clean($db,$sufs,$pels);
echo "BERSIH proforma=".qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A56R-%'")." log=".qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A56R-%'")." 918=".qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")."\n";
