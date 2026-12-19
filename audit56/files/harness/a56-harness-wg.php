<?php
// Harness Audit56 P0 warganet staging — rematch retargeting.
// Fixture sintetis A56, antrean lama tidak di-flush, 918/919/920 utuh.
// Callback = simulasi predikat status-handler audit54/55, bukan handler asli.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';
$pass=0;$fail=0;
function ck($label,$cond,$detail=''){global $pass,$fail;if($cond){$pass++;echo "PASS $label".($detail!==''?" — $detail":'')."\n";}else{$fail++;echo "FAIL $label".($detail!==''?" — $detail":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES ($id,'A56 Test','New Family 7Mbps','a56$id@example.invalid','','2026-01-01','x','UNPAID','',0,0)");}
function mkPay($db,$pel,$suf,$base,$kode,$status='UNPAID',$waktuSql='NOW()'){
 $db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('A56 Test','A56-TRX-$suf','$status','$pel','New Family 7Mbps',$base,$kode,$waktuSql)");
 return (int)$db->insert_id;}
function mkLog($db,$suf,$amt,$recvDaysAgo=0,$textExtra=null,$pkg='com.gojek.gopaymerchant',$nt=null){
 $text=$textExtra!==null?$textExtra:('Pembayaran A56'.$suf.' Rp'.$amt);
 $text=$db->real_escape_string($text);
 $recv=$recvDaysAgo>0?"(NOW() - INTERVAL $recvDaysAgo DAY)":"NOW()";
 if($nt===null)$nt=date('Y-m-d H:i:s',time()-$recvDaysAgo*86400);
 $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status) VALUES ('a56','$pkg',$amt,'A56 notif $suf','$text','$nt',$recv,'A56-dedupe-$suf','logged')");
 return (int)$db->insert_id;}
function paySt($db,$id){$r=q1($db,"SELECT status FROM payment WHERE id=$id");return $r['status']??'?';}
function logR($db,$id){return q1($db,"SELECT match_status,matched_id_payment,applied_at,apply_note,rematch_count FROM paylist_log WHERE id=$id");}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A56-TRX-$suf'");}
function masaPoin($db,$pel){$r=q1($db,"SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=$pel");return [(int)($r['masa_aktif']??-1),(int)($r['poin']??-1)];}
function evClaims($db,$lid){return qn($db,"SELECT COUNT(*) n FROM paylist_event_claims WHERE log_id=$lid");}
function callbackClaim($db,$payId){
 for($try=1;$try<=3;$try++){
  try{
   $db->begin_transaction();
   $st=$db->prepare("SELECT id,idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status FROM payment WHERE id=? FOR UPDATE");
   $st->bind_param('i',$payId);$st->execute();$p=$st->get_result()->fetch_assoc();$st->close();
   if(!$p||$p['status']==='PAID'){$db->rollback();return false;}
   if(qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='".$db->real_escape_string($p['idtrx'])."'")>0){$db->rollback();return false;}
   $st=$db->prepare("UPDATE payment SET status='PAID',metode='bank_transfer' WHERE id=? AND status<>'PAID'");
   $st->bind_param('i',$payId);$st->execute();$c=$st->affected_rows;$st->close();
   if($c!==1){$db->rollback();return false;}
   $db->query("UPDATE pelanggan SET status_pembayaran='PAID',masa_aktif=masa_aktif+30,poin=poin+10 WHERE id_pelanggan=".(int)$p['id_pelanggan']);
   $tgl=date('Y-m-d H:i:s');
   $st=$db->prepare("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES (?,?,?,?,?,?,'bank_transfer')");
   $st->bind_param('ssssss',$p['idtrx'],$p['id_pelanggan'],$p['nama_pelanggan'],$p['layanan'],$p['tagihan'],$tgl);$st->execute();$st->close();
   $db->commit();return true;
  }catch(Throwable $e){try{$db->rollback();}catch(Throwable $x){}
   if(in_array((int)$e->getCode(),[1213,1205],true)&&$try<3){usleep(80000*$try);continue;}throw $e;}
 }
 return false;
}
function clean($db){
 $ids=[];$r=$db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A56-%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 $payIds=[];$r=$db->query("SELECT id FROM payment WHERE idtrx LIKE 'A56-TRX-%'");while($x=$r->fetch_assoc())$payIds[]=(int)$x['id'];
 $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
 foreach(['paylist_effect_outbox','paylist_alert_outbox','paylist_mikrotik_provisioning','paylist_receipt_claims','paylist_legacy_quarantine_claims','paylist_manual_releases','paylist_evidence_bindings','paylist_evidence_watch','paylist_event_claims'] as $t)
   $db->query("DELETE FROM $t WHERE log_id IN (".$in($ids).")");
 $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN (".$in($ids).") OR payment_id IN (".$in($payIds).")");
 $db->query("DELETE FROM paylist_spent_claims WHERE amount BETWEEN 990000 AND 999999");
 $db->query("DELETE FROM paylist_event_claims WHERE amount BETWEEN 990000 AND 999999");
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A56-TRX-%'");
 $db->query("DELETE FROM pemasukan_hotspot WHERE idtrx LIKE 'A56-TRX-%'");
 $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A56-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'A56-TRX-%'");
 $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 955262001 AND 955262099");
}
function precheck($db,$amt,$label){
 ck("$label prakondisi kandidat+ledger bebas",
   count(paylist_find_candidates($db,$amt))===0 && paylist_manual_ledger_hold($db,$amt)===null,
   "amt=$amt kandidat=".count(paylist_find_candidates($db,$amt)));
}
$mode=$argv[1]??'main';
if($mode==='worker-rematch'){
 $lid=(int)$argv[2];
 for($i=0;$i<600 && !file_exists('/tmp/a56-go');$i++)usleep(50000);
 $rm=paylist_rematch_log($db,$lid,'a56-worker');
 echo "WORKER ".json_encode(['after'=>$rm['after']??null,'applied'=>!empty($rm['applied'])])."\n";exit(0);
}
if($mode==='worker-apply'){
 $lid=(int)$argv[2];
 for($i=0;$i<600 && !file_exists('/tmp/a56-go');$i++)usleep(50000);
 $a=paylist_apply_payment($db,$lid);
 echo "WORKER applied=".(!empty($a['applied'])?'1':'0')." note=".($a['note']??'')."\n";exit(0);
}
if($mode==='worker-callback'){
 $pid=(int)$argv[2];
 for($i=0;$i<600 && !file_exists('/tmp/a56-go');$i++)usleep(50000);
 echo "WORKER callback=".(callbackClaim($db,$pid)?'menang':'kalah')."\n";exit(0);
}
if($mode==='check'){
 $st=json_decode(file_get_contents('/tmp/a56-state.json'),true);
 $pass=(int)$st['pass'];$fail=(int)$st['fail'];$out0=(int)$st['out0'];$alert0=(int)$st['alert0'];
 [$lid6,$pid6,$pel6]=$st['s6'];[$lid7,$pid7,$pel7]=$st['s7'];[$lid8,$pid8,$pel8]=$st['s8'];
 ck('S6 konkuren rematch event lama x2 nol kredit, karantina terlihat',
   paySt($db,$pid6)==='UNPAID' && masuk($db,'S6A')===0 && masaPoin($db,$pel6)===[0,0]
   && logR($db,$lid6)['match_status']==='logged' && (int)logR($db,$lid6)['rematch_count']>=2,
   'note='.logR($db,$lid6)['apply_note']);
 ck('S7 konkuren apply matched x2 tepat satu kredit',
   paySt($db,$pid7)==='PAID' && masuk($db,'S7A')===1 && masaPoin($db,$pel7)===[30,10] && evClaims($db,$lid7)===1);
 ck('S8 konkuren callback vs apply QRIS tepat satu kredit',
   paySt($db,$pid8)==='PAID' && masuk($db,'S8A')===1 && masaPoin($db,$pel8)===[30,10],
   'log='.json_encode(logR($db,$lid8)));
 $out1=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
 $alert1=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
 ck('antrean lama tidak berubah',$out1===$out0 && $alert1===$alert0,"effect $out0->$out1 alert $alert0->$alert1");
 clean($db);
 ck('fixture bersih + 918/919/920 utuh',
   qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A56-%'")===0
   && qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A56-%'")===0
   && qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")===3);
 echo "HASIL: $pass PASS, $fail FAIL\n";exit($fail?1:0);
}

clean($db);
$out0=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
$alert0=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
$snap918=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL");
echo "STATE awal effect=$out0 alert=$alert0 918=$snap918 event_claims_total=".qn($db,"SELECT COUNT(*) n FROM paylist_event_claims")."\n";
ck('awal 918/919/920 logged belum diterapkan',$snap918===3);
ck('helper klaim per-event tersedia',function_exists('paylist_claim_event')&&function_exists('paylist_candidate_eligibility'));
$base=985000;

// S1 event lama vs payment baru
$pel=955262001;mkPel($db,$pel);$kode=271;$amt=paylist_expected_nominal($base,$kode);precheck($db,$amt,'S1');
$lid=mkLog($db,'S1',$amt,40);
$m=paylist_match_notification($db,$lid);
$pid=mkPay($db,$pel,'S1A',$base,$kode);
$rm=paylist_rematch_log($db,$lid,'a56-harness');
ck('S1 event lama vs tagihan baru karantina tanpa kredit',
  ($m['status']??'')==='logged' && empty($rm['applied']) && paySt($db,$pid)==='UNPAID'
  && masuk($db,'S1A')===0 && masaPoin($db,$pel)===[0,0]
  && strpos((string)logR($db,$lid)['apply_note'],'lahir sesudah event')!==false,
  json_encode($rm)." note=".logR($db,$lid)['apply_note']);
$f=paylist_force_match($db,$lid,'a56-harness','A56BUKTI98765443271',$pid,'gopay');
ck('S1 force-match berbukti settle tepat sekali (tidak hilang)',
  !empty($f['applied']) && paySt($db,$pid)==='PAID' && masuk($db,'S1A')===1 && masaPoin($db,$pel)===[30,10] && evClaims($db,$lid)>=1,
  json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
$dup=paylist_duplicate_notification($db,'A56-dedupe-S1',$amt,'payment');
ck('S1 duplikat matched-applied idempoten',
  ($dup['status']??'')==='matched' && masuk($db,'S1A')===1 && masaPoin($db,$pel)===[30,10],json_encode($dup));

// S2 callback A, event logged, B baru
$pelA=955262002;$pelB=955262003;mkPel($db,$pelA);mkPel($db,$pelB);$kode2=272;$amt2=paylist_expected_nominal($base,$kode2);precheck($db,$amt2,'S2');
$pidA=mkPay($db,$pelA,'S2A',$base,$kode2);
$cb=callbackClaim($db,$pidA);
$lid2=mkLog($db,'S2',$amt2,0);
$m2=paylist_match_notification($db,$lid2);
$pidB=mkPay($db,$pelB,'S2B',$base,$kode2);
$rm2=paylist_rematch_log($db,$lid2,'a56-harness');
ck('S2 event atas tagihan callback-lunas tidak retarget B',
  $cb && empty($rm2['applied']) && paySt($db,$pidB)==='UNPAID'
  && masuk($db,'S2A')===1 && masuk($db,'S2B')===0 && masaPoin($db,$pelB)===[0,0]
  && logR($db,$lid2)['match_status']==='logged',
  json_encode($rm2)." note=".logR($db,$lid2)['apply_note']);
$f2=paylist_force_match($db,$lid2,'a56-harness','A56BUKTI98765443272',$pidB,'gopay');
ck('S2 pelepasan operator berbukti settle B tepat sekali',
  !empty($f2['applied']) && masuk($db,'S2B')===1 && masaPoin($db,$pelB)===[30,10],
  json_encode(['applied'=>$f2['applied']??null,'note'=>$f2['note']??'']));

// S3 binding immutable
$pel3=955262004;$pel3b=955262005;mkPel($db,$pel3);mkPel($db,$pel3b);$kode3=273;$amt3=paylist_expected_nominal($base,$kode3);precheck($db,$amt3,'S3');
$pid3a=mkPay($db,$pel3,'S3A',$base,$kode3,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$lid3=mkLog($db,'S3',$amt3,0);
$m3=paylist_match_notification($db,$lid3);
$db->query("UPDATE payment SET status='CANCEL' WHERE id=$pid3a");
$pid3b=mkPay($db,$pel3b,'S3B',$base,$kode3,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$rm3=paylist_rematch_log($db,$lid3,'a56-harness');
$lg3=logR($db,$lid3);
ck('S3 rebind otomatis ditolak, binding lama dipertahankan',
  ($m3['status']??'')==='matched' && empty($rm3['applied']) && paySt($db,$pid3b)==='UNPAID'
  && masuk($db,'S3B')===0 && (int)$lg3['matched_id_payment']===$pid3a
  && strpos((string)$lg3['apply_note'],'tidak di-rebind')!==false,
  json_encode($rm3)." binding=".$lg3['matched_id_payment']." note=".$lg3['apply_note']);

// S4 changed dedupe + mutasi log pemenang
$pel4=955262006;$pel4b=955262007;mkPel($db,$pel4);mkPel($db,$pel4b);$kode4=274;$amt4=paylist_expected_nominal($base,$kode4);precheck($db,$amt4,'S4');
$pid4=mkPay($db,$pel4,'S4A',$base,$kode4,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$refTxt='Pembayaran diterima pada transaksi 102157168550502974. Rp '.$amt4;
$lid4=mkLog($db,'S4W',$amt4,0,$refTxt,'com.shopeepay.merchant','2026-12-14 09:00:00');
$m4=paylist_match_notification($db,$lid4);$a4=paylist_apply_payment($db,$lid4);
ck('S4 pemenang bereferensi settle + klaim per-event tertanam',
  !empty($a4['applied']) && masuk($db,'S4A')===1 && evClaims($db,$lid4)===1,json_encode($m4));
$db->query("DELETE FROM paylist_spent_claims WHERE log_id=$lid4");
$db->query("DELETE FROM paylist_receipt_claims WHERE log_id=$lid4");
$db->query("DELETE FROM paylist_evidence_watch WHERE log_id=$lid4");
$db->query("UPDATE paylist_log SET receipt_ref=NULL, match_status='logged', applied_at=NULL WHERE id=$lid4");
$pid4b=mkPay($db,$pel4b,'S4B',$base,$kode4,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$lid4b=mkLog($db,'S4L',$amt4,0,'Judul berubah. '.$refTxt,'com.shopeepay.merchant','2026-12-14 09:05:00');
$m4b=paylist_match_notification($db,$lid4b);
ck('S4 dedupe berubah tetap tertahan klaim per-event',
  ($m4b['status']??'')==='logged' && ($m4b['via']??'')==='event-claim'
  && paySt($db,$pid4b)==='UNPAID' && masuk($db,'S4B')===0 && masaPoin($db,$pel4b)===[0,0],
  json_encode($m4b));

// S5 recurring sah
$pel5=955262008;mkPel($db,$pel5);$kode5=275;$amt5=paylist_expected_nominal($base,$kode5);precheck($db,$amt5,'S5');
$pid5a=mkPay($db,$pel5,'S5A',$base,$kode5,'UNPAID',"(NOW() - INTERVAL 3 HOUR)");
$lid5a=mkLog($db,'S5A',$amt5,0,null,'com.gojek.gopaymerchant','2026-11-14 09:00:00');
paylist_match_notification($db,$lid5a);$a5a=paylist_apply_payment($db,$lid5a);
$pid5b=mkPay($db,$pel5,'S5B',$base,$kode5,'UNPAID',"(NOW() - INTERVAL 1 HOUR)");
$lid5b=mkLog($db,'S5B',$amt5,0,'Pembayaran A56S5B-baru Rp'.$amt5,'com.gojek.gopaymerchant','2026-12-14 09:00:00');
$m5=paylist_match_notification($db,$lid5b);
ck('S5 recurring sah tertahan karantina (bukan kredit ganda, bukan hilang)',
  !empty($a5a['applied']) && ($m5['status']??'')==='logged' && paySt($db,$pid5b)==='UNPAID'
  && masuk($db,'S5A')===1 && masuk($db,'S5B')===0 && masaPoin($db,$pel5)===[30,10],
  json_encode($m5)." note=".logR($db,$lid5b)['apply_note']);
$f5=paylist_manual_release($db,$lid5b,'a56-harness','A56BUKTI98765443275',$pid5b,'gopay');
$dup5=paylist_duplicate_notification($db,'A56-dedupe-S5B',$amt5,'payment');
ck('S5 lepas-manual berbukti settle recurring tepat sekali + duplikat idempoten',
  !empty($f5['applied']) && masuk($db,'S5B')===1 && masaPoin($db,$pel5)[0]===60
  && ($dup5['status']??'')==='matched' && masuk($db,'S5B')===1,
  json_encode(['applied'=>$f5['applied']??null,'note'=>$f5['note']??'','dup'=>$dup5]));

// S9 manual lintas kanal
$pel9=955262012;$pel9b=955262013;mkPel($db,$pel9);mkPel($db,$pel9b);$kode9=279;$amt9=paylist_expected_nominal($base,$kode9);precheck($db,$amt9,'S9');
$pid9a=mkPay($db,$pel9,'S9A',$base,$kode9,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$db->query("UPDATE payment SET status='PAID',metode='manual' WHERE id=$pid9a");
$tgl9=date('Y-m-d H:i:s');
$st9=$db->prepare("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('A56-TRX-S9A',?,'A56 Test','New Family 7Mbps',?,?,'manual')");
$st9->bind_param('iss',$pel9,$base,$tgl9);$st9->execute();$st9->close();
$lid9=mkLog($db,'S9',$amt9,0);
$pid9b=mkPay($db,$pel9b,'S9B',$base,$kode9,'UNPAID',"(NOW() - INTERVAL 1 HOUR)");
$rm9=paylist_rematch_log($db,$lid9,'a56-harness');
ck('S9 event atas tagihan manual-lunas tidak retarget B',
  empty($rm9['applied']) && paySt($db,$pid9b)==='UNPAID' && masuk($db,'S9A')===1 && masuk($db,'S9B')===0 && masaPoin($db,$pel9b)===[0,0],
  json_encode($rm9)." note=".logR($db,$lid9)['apply_note']);

// S6/S7/S8 worker konkuren disiapkan, dijalankan shell
$pel6=955262009;mkPel($db,$pel6);$kode6=276;$amt6=paylist_expected_nominal($base,$kode6);precheck($db,$amt6,'S6');
$lid6=mkLog($db,'S6',$amt6,40);
$pid6=mkPay($db,$pel6,'S6A',$base,$kode6);
echo "S6-WORKER log=$lid6 pay=$pid6 pel=$pel6 amt=$amt6\n";
$pel7=955262010;mkPel($db,$pel7);$kode7=277;$amt7=paylist_expected_nominal($base,$kode7);precheck($db,$amt7,'S7');
$pid7=mkPay($db,$pel7,'S7A',$base,$kode7,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$lid7=mkLog($db,'S7',$amt7,0);
$m7=paylist_match_notification($db,$lid7);
echo "S7-WORKER log=$lid7 pay=$pid7 pel=$pel7 amt=$amt7 match=".($m7['status']??'?')."\n";
$pel8=955262011;mkPel($db,$pel8);$kode8=278;$amt8=paylist_expected_nominal($base,$kode8);precheck($db,$amt8,'S8');
$pid8=mkPay($db,$pel8,'S8A',$base,$kode8,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$lid8=mkLog($db,'S8',$amt8,0);
$m8=paylist_match_notification($db,$lid8);
echo "S8-WORKER log=$lid8 pay=$pid8 pel=$pel8 match=".($m8['status']??'?')."\n";
echo "HASIL-MAIN-SEBELUM-WORKER: $pass PASS, $fail FAIL\n";
file_put_contents('/tmp/a56-state.json',json_encode(['pass'=>$pass,'fail'=>$fail,'out0'=>$out0,'alert0'=>$alert0,
 's6'=>[$lid6,$pid6,$pel6],'s7'=>[$lid7,$pid7,$pel7],'s8'=>[$lid8,$pid8,$pel8]]));
exit($fail?1:0);
