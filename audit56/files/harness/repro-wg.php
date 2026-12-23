<?php
// Audit56 repro P0 warganet staging — fixture sintetis A56R, dibersihkan.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){return paylist_expected_nominal($b,$k);}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES ($id,'A56R Test','New Family 7Mbps','a56r$id@example.invalid','','2026-01-01','x','UNPAID','',0,0)");}
function mkPay($db,$pel,$suf,$base,$kode,$status='UNPAID'){
 $db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik) VALUES ('A56R Test','A56R-TRX-$suf','$status','$pel','New Family 7Mbps',$base,$kode)");
 return (int)$db->insert_id;}
function mkLog($db,$suf,$amt,$recvDaysAgo=0){
 $text=$db->real_escape_string('Pembayaran A56R'.$suf.' Rp'.$amt);
 $recv=$recvDaysAgo>0?"(NOW() - INTERVAL $recvDaysAgo DAY)":"NOW()";
 $nt=date('Y-m-d H:i:s', time()-$recvDaysAgo*86400);
 $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status) VALUES ('a56r','com.gojek.gopaymerchant',$amt,'A56R notif $suf','$text','$nt',$recv,'A56R-dedupe-$suf','logged')");
 return (int)$db->insert_id;}
function paySt($db,$id){$r=q1($db,"SELECT status FROM payment WHERE id=$id");return $r['status']??'?';}
function logSt($db,$id){return q1($db,"SELECT match_status,matched_id_payment,applied_at,apply_note FROM paylist_log WHERE id=$id");}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A56R-TRX-$suf'");}
function masa($db,$pel){$r=q1($db,"SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=$pel");return [(int)($r['masa_aktif']??-1),(int)($r['poin']??-1)];}
function callbackClaim($db,$payId){ // simulasi predikat status-handler audit54/55
 $db->begin_transaction();
 $st=$db->prepare("SELECT id,idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status FROM payment WHERE id=? FOR UPDATE");
 $st->bind_param('i',$payId);$st->execute();$p=$st->get_result()->fetch_assoc();$st->close();
 if(!$p||$p['status']==='PAID'){$db->rollback();return false;}
 $st=$db->prepare("UPDATE payment SET status='PAID',metode='bank_transfer' WHERE id=? AND status<>'PAID'");
 $st->bind_param('i',$payId);$st->execute();$c=$st->affected_rows;$st->close();
 if($c!==1){$db->rollback();return false;}
 $db->query("UPDATE pelanggan SET status_pembayaran='PAID',masa_aktif=masa_aktif+30,poin=poin+10 WHERE id_pelanggan=".(int)$p['id_pelanggan']);
 $tgl=date('Y-m-d H:i:s');
 $st=$db->prepare("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES (?,?,?,?,?,?,'midtrans-sim')");
 $st->bind_param('ssssss',$p['idtrx'],$p['id_pelanggan'],$p['nama_pelanggan'],$p['layanan'],$p['tagihan'],$tgl);$st->execute();$st->close();
 $db->commit();return true;}
function clean($db,$sufs,$pels){
 $ids=[];$r=$db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A56R-%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 $payIds=[];foreach($sufs as $s){$r=$db->query("SELECT id FROM payment WHERE idtrx='A56R-TRX-$s'");while($x=$r->fetch_assoc())$payIds[]=(int)$x['id'];}
 $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
 foreach(['paylist_effect_outbox','paylist_alert_outbox','paylist_mikrotik_provisioning','paylist_receipt_claims','paylist_legacy_quarantine_claims','paylist_manual_releases','paylist_evidence_bindings','paylist_evidence_watch'] as $t)
   $db->query("DELETE FROM $t WHERE log_id IN (".$in($ids).")");
 $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN (".$in($ids).") OR payment_id IN (".$in($payIds).")");
 foreach($sufs as $s)$db->query("DELETE FROM pemasukan WHERE idtrx='A56R-TRX-$s'");
 $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A56R-%'");
 foreach($sufs as $s)$db->query("DELETE FROM payment WHERE idtrx='A56R-TRX-$s'");
 foreach($pels as $p)$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$p");
}
$sufs=['R1A','R2A','R2B','R3A','R3C'];$pels=[955261001,955261002,955261003,955261004,955261005];
clean($db,$sufs,$pels);
echo "STATE 918=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")."\n";

// R1 event logged lama 40 hari vs payment baru hari ini
$pel=955261001;mkPel($db,$pel);$base=150000;$kode=261;$amt=expNom($base,$kode);
echo "R1 amt=$amt prakondisi kandidat=".count(paylist_find_candidates($db,$amt))."\n";
$lid=mkLog($db,'R1',$amt,40);
$m=paylist_match_notification($db,$lid);
echo "R1 match-awal=".json_encode($m)." log=".logSt($db,$lid)['match_status']."\n";
$pid=mkPay($db,$pel,'R1A',$base,$kode);
$rm=paylist_rematch_log($db,$lid,'a56-repro');
echo "R1 rematch=".json_encode($rm)." payment=".paySt($db,$pid)." pemasukan=".masuk($db,'R1A')." masa/poin=".json_encode(masa($db,$pel))." RETARGET=".(!empty($rm['applied'])?'YA':'TIDAK')."\n";

// R2 payment A callback PAID (tanpa klaim spent), event logged, payment B baru
$pelA=955261002;$pelB=955261003;mkPel($db,$pelA);mkPel($db,$pelB);$kode2=262;$amt2=expNom($base,$kode2);
echo "R2 amt=$amt2 prakondisi kandidat=".count(paylist_find_candidates($db,$amt2))."\n";
$pidA=mkPay($db,$pelA,'R2A',$base,$kode2);
echo "R2 callback A=".(callbackClaim($db,$pidA)?'menang':'kalah')." klaimSpent=".qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt2")."\n";
$lid2=mkLog($db,'R2',$amt2,0);
$m2=paylist_match_notification($db,$lid2);
echo "R2 match-awal=".json_encode($m2)." log=".logSt($db,$lid2)['match_status']."\n";
$pidB=mkPay($db,$pelB,'R2B',$base,$kode2);
$rm2=paylist_rematch_log($db,$lid2,'a56-repro');
echo "R2 rematch=".json_encode($rm2)." paymentB=".paySt($db,$pidB)." pemasukanA=".masuk($db,'R2A')." pemasukanB=".masuk($db,'R2B')." masaB=".json_encode(masa($db,$pelB))." RETARGET=".(!empty($rm2['applied'])?'YA':'TIDAK')."\n";

// R3 loser vs payment C baru, pemenang historis berklaim
$pel3=955261004;$pelC=955261005;mkPel($db,$pel3);mkPel($db,$pelC);$kode3=263;$amt3=expNom($base,$kode3);
echo "R3 amt=$amt3 prakondisi kandidat=".count(paylist_find_candidates($db,$amt3))."\n";
$pid3=mkPay($db,$pel3,'R3A',$base,$kode3);
$l31=mkLog($db,'R3W',$amt3,0);$l32=mkLog($db,'R3L',$amt3,0);
paylist_match_notification($db,$l31);paylist_match_notification($db,$l32);
$a31=paylist_apply_payment($db,$l31);
echo "R3 pemenang=".json_encode($a31)." loser=".json_encode(logSt($db,$l32))."\n";
$pidC=mkPay($db,$pelC,'R3C',$base,$kode3);
$rm3=paylist_rematch_log($db,$l32,'a56-repro');
echo "R3 rematch-loser=".json_encode($rm3)." paymentC=".paySt($db,$pidC)." pemasukanC=".masuk($db,'R3C')." masaC=".json_encode(masa($db,$pelC))." RETARGET=".(!empty($rm3['applied'])?'YA':'TIDAK')."\n";

clean($db,$sufs,$pels);
echo "BERSIH payment=".qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A56R-%'")." log=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A56R-%'")." 918=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")."\n";
