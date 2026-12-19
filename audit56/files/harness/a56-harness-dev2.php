<?php
// Harness Audit56 P0 deV2 staging — rematch retargeting.
// Fixture sintetis A56, router A56-NONE tanpa baris router (apply tidak
// mengantre WA/email/MikroTik), antrean lama tidak di-flush, 918/919/920
// + fixture 999999998/999999997 tidak disentuh. Kanal callback =
// simulasi predikat klaim audit54/55 (deV2 tanpa handler callback hidup).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn ?? ($mysqli ?? null);
$pass=0;$fail=0;
function ck($label,$cond,$detail=''){global $pass,$fail;if($cond){$pass++;echo "PASS $label".($detail!==''?" — $detail":'')."\n";}else{$fail++;echo "FAIL $label".($detail!==''?" — $detail":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){$b=(int)ceil((float)$b);return $b+(int)ceil($b*0.007)+(int)$k;}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A56 Test','A56-Profile','','','a56-".substr((string)$id,-3)."',100000,CURDATE(),'a56-fixture',0,'UNPAID',0,'A56-NONE','0',NULL)");}
function mkProf($db,$pel,$suf,$base,$kode,$status='UNPAID',$waktuSql='NOW()'){
 $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A56-$suf','A56-NONE',$pel,'A56 Test','A56-Profile',$base,CURDATE(),$base,'$status',$kode)");
 $pid=(int)$db->insert_id;
 $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A56 Test','INV-A56-$suf','A56-REF-$suf','$status','$pel','A56-Profile',$base,$waktuSql,'Midtrans')");
 return $pid;}
function mkLog($db,$suf,$amt,$recvDaysAgo=0,$textExtra=null,$pkg='com.gojek.gopaymerchant',$nt=null){
 $text=$textExtra!==null?$textExtra:('Rp '.number_format($amt,0,',','.').' di Intermedia Network Solution. A56'.$suf);
 $text=$db->real_escape_string($text);
 $recv=$recvDaysAgo>0?"(NOW() - INTERVAL $recvDaysAgo DAY)":"NOW()";
 if($nt===null)$nt=date('Y-m-d H:i:s',time()-$recvDaysAgo*86400);
 $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,payload_json) VALUES ('A56','$pkg',$amt,'Pembayaran QRIS statis diterima','$text','$nt',$recv,'A56-LOG$suf','logged','{}')");
 return (int)$db->insert_id;}
function profSt($db,$id){$r=q1($db,"SELECT status FROM proforma WHERE id=$id");return $r['status']??'?';}
function logR($db,$id){return q1($db,"SELECT match_status,matched_id_proforma,applied_at,apply_note,rematch_count FROM qris_notif_log WHERE id=$id");}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A56-$suf'");}
function masa($db,$pel){$r=q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");return (int)($r['masa_aktif']??-1);}
function evClaims($db,$lid){return qn($db,"SELECT COUNT(*) n FROM qris_event_claims WHERE log_id=$lid");}
function callbackClaim($db,$pid,$pel,$suf,$base){
 $db->begin_transaction();
 $u=$db->prepare("UPDATE proforma SET status='PAID',tanggal_bayar=NOW() WHERE id=? AND status IN ('UNPAID','PENDING','EXPIRED')");
 $u->bind_param('i',$pid);$u->execute();$aff=$u->affected_rows;$u->close();
 if($aff!==1){$db->rollback();return false;}
 if(qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A56-$suf'")>0){$db->rollback();return false;}
 $tag=number_format((float)$base,2,'.','');
 $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user,biaya_instalasi,diskon) VALUES ('INV-A56-$suf',$pel,'A56 Test','A56-Profile','$tag',CURDATE(),'Midtrans','admin','0','0')");
 $db->query("UPDATE pelanggan SET status_pembayaran='PAID',masa_aktif=COALESCE(masa_aktif,0)+30 WHERE id_pelanggan=$pel");
 $db->commit();return true;}
function clean($db){
 $ids=[];$r=$db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A56-LOG%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 if($ids){$il=implode(',',$ids);foreach(['qris_spent_claims','qris_event_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox','qris_legacy_quarantine_claims'] as $t)$db->query("DELETE FROM $t WHERE log_id IN ($il)");}
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A56-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-A56-%'");
 $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A56-%'");
 $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A56-LOG%'");
 $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan BETWEEN 999999830 AND 999999859");
 $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 999999830 AND 999999859");
}
function precheck($db,$amt,$label){
 ck("$label prakondisi kandidat+klaim+ledger bebas",
   count(qris_find_candidates($db,$amt))===0
   && qris_spent_claim_lookup($db,qris_spent_account(),$amt)===null
   && qris_manual_ledger_hold($db,$amt)===null,
   "amt=$amt kandidat=".count(qris_find_candidates($db,$amt)));
}
$mode=$argv[1]??'main';
if($mode==='worker-rematch'){
 $lid=(int)$argv[2];
 for($i=0;$i<600 && !file_exists('/tmp/a56-go');$i++)usleep(50000);
 $rm=qris_rematch_log($db,$lid,'a56-worker');
 echo "WORKER ".json_encode(['after'=>$rm['after']??null,'applied'=>!empty($rm['applied'])])."\n";exit(0);
}
if($mode==='worker-apply'){
 $lid=(int)$argv[2];
 for($i=0;$i<600 && !file_exists('/tmp/a56-go');$i++)usleep(50000);
 try{$a=qris_apply_payment($db,$lid);echo "WORKER applied=".(!empty($a['applied'])?'1':'0')."\n";}
 catch(Throwable $e){echo "WORKER applied=0 err=".get_class($e)."\n";}
 exit(0);
}
if($mode==='worker-callback'){
 [$pid,$pel,$suf,$base]=[(int)$argv[2],(int)$argv[3],(string)$argv[4],(int)$argv[5]];
 for($i=0;$i<600 && !file_exists('/tmp/a56-go');$i++)usleep(50000);
 echo "WORKER callback=".(callbackClaim($db,$pid,$pel,$suf,$base)?'menang':'kalah')."\n";exit(0);
}

if($mode==='check'){
 $st=json_decode(file_get_contents('/tmp/a56-state.json'),true);
 $pass=(int)$st['pass'];$fail=(int)$st['fail'];$out0=(int)$st['out0'];
 [$lid6,$pid6,$pel6]=$st['s6'];[$lid7,$pid7,$pel7]=$st['s7'];[$lid8,$pid8,$pel8]=$st['s8'];
 ck('S6 konkuren rematch event lama x2 nol kredit, karantina terlihat',
   profSt($db,$pid6)==='UNPAID' && masuk($db,'S6A')===0 && masa($db,$pel6)===0
   && logR($db,$lid6)['match_status']==='logged' && (int)logR($db,$lid6)['rematch_count']>=2,
   'note='.logR($db,$lid6)['apply_note']);
 ck('S7 konkuren apply matched x2 tepat satu kredit',
   profSt($db,$pid7)==='PAID' && masuk($db,'S7A')===1 && masa($db,$pel7)===30 && evClaims($db,$lid7)===1);
 ck('S8 konkuren callback vs apply QRIS tepat satu kredit',
   profSt($db,$pid8)==='PAID' && masuk($db,'S8A')===1 && masa($db,$pel8)===30,
   'log='.json_encode(logR($db,$lid8)));
 $out1=qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")+qn($db,"SELECT COUNT(*) n FROM qris_alert_outbox");
 ck('antrean lama tidak berubah',$out1===$out0,"$out0->$out1");
 clean($db);
 ck('fixture bersih + 918/919/920 utuh',
   qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A56-%'")===0
   && qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A56-%'")===0
   && qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")===3);
 echo "HASIL: $pass PASS, $fail FAIL\n";exit($fail?1:0);
}
clean($db);
$out0=qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")+qn($db,"SELECT COUNT(*) n FROM qris_alert_outbox");
$snap918=qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL");
echo "STATE awal outbox+alert=$out0 918=$snap918 event_claims_total=".qn($db,"SELECT COUNT(*) n FROM qris_event_claims")."\n";
ck('awal 918/919/920 logged belum diterapkan',$snap918===3);
ck('helper klaim per-event tersedia',function_exists('qris_claim_event')&&function_exists('qris_candidate_eligibility'));

// S1 event logged lama 40 hari vs tagihan baru: karantina, lalu force berbukti
$pel=999999831;mkPel($db,$pel);$base=986100;$kode=271;$amt=expNom($base,$kode);precheck($db,$amt,'S1');
$lid=mkLog($db,'S1',$amt,40);
$m=qris_match_notification($db,$lid);
$pid=mkProf($db,$pel,'S1A',$base,$kode);
$rm=qris_rematch_log($db,$lid,'a56-harness');
$lg=logR($db,$lid);
ck('S1 event lama vs tagihan baru karantina tanpa kredit',
  ($m['status']??'')==='logged' && empty($rm['applied']) && ($rm['after']??'')==='logged'
  && profSt($db,$pid)==='UNPAID' && masuk($db,'S1A')===0 && masa($db,$pel)===0
  && strpos((string)$lg['apply_note'],'lahir sesudah event')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
$f=qris_force_match($db,$lid,'a56-harness','bukti a56 987654321271',$pid,'lainnya');
ck('S1 force-match berbukti settle tepat sekali (tidak hilang)',
  !empty($f['applied']) && profSt($db,$pid)==='PAID' && masuk($db,'S1A')===1 && masa($db,$pel)===30 && evClaims($db,$lid)>=1,
  json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
$dup=qris_duplicate_rematch($db,'A56-LOGS1');
ck('S1 duplikat matched-applied idempoten',
  ($dup['status']??'')==='matched' && masuk($db,'S1A')===1 && masa($db,$pel)===30,json_encode($dup));

// S2 callback A lunas, event logged, tagihan B baru: karantina lintas kanal
$pelA=999999832;$pelB=999999833;mkPel($db,$pelA);mkPel($db,$pelB);$base2=986200;$kode2=272;$amt2=expNom($base2,$kode2);precheck($db,$amt2,'S2');
$pidA=mkProf($db,$pelA,'S2A',$base2,$kode2);
$cb=callbackClaim($db,$pidA,$pelA,'S2A',$base2);
$lid2=mkLog($db,'S2',$amt2,0);
$m2=qris_match_notification($db,$lid2);
$pidB=mkProf($db,$pelB,'S2B',$base2,$kode2);
$rm2=qris_rematch_log($db,$lid2,'a56-harness');
ck('S2 event atas tagihan callback-lunas tidak retarget B',
  $cb && empty($rm2['applied']) && profSt($db,$pidB)==='UNPAID'
  && masuk($db,'S2A')===1 && masuk($db,'S2B')===0 && masa($db,$pelB)===0
  && logR($db,$lid2)['match_status']==='logged',
  json_encode($rm2)." note=".logR($db,$lid2)['apply_note']);
$f2=qris_force_match($db,$lid2,'a56-harness','bukti a56 987654321272',$pidB,'lainnya');
ck('S2 pelepasan operator berbukti settle B tepat sekali',
  !empty($f2['applied']) && masuk($db,'S2B')===1 && masa($db,$pelB)===30,
  json_encode(['applied'=>$f2['applied']??null,'note'=>$f2['note']??'']));

// S3 binding immutable: log matched A, A CANCEL, kandidat B predating event
$pel3=999999834;$pel3b=999999835;mkPel($db,$pel3);mkPel($db,$pel3b);$base3=986300;$kode3=273;$amt3=expNom($base3,$kode3);precheck($db,$amt3,'S3');
$pid3a=mkProf($db,$pel3,'S3A',$base3,$kode3,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$lid3=mkLog($db,'S3',$amt3,0);
$m3=qris_match_notification($db,$lid3);
$db->query("UPDATE proforma SET status='CANCEL' WHERE id=$pid3a");
$pid3b=mkProf($db,$pel3b,'S3B',$base3,$kode3,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$rm3=qris_rematch_log($db,$lid3,'a56-harness');
$lg3=logR($db,$lid3);
ck('S3 rebind otomatis ditolak, binding lama dipertahankan',
  ($m3['status']??'')==='matched' && empty($rm3['applied']) && profSt($db,$pid3b)==='UNPAID'
  && masuk($db,'S3B')===0 && (int)$lg3['matched_id_proforma']===$pid3a
  && strpos((string)$lg3['apply_note'],'tidak di-rebind')!==false,
  json_encode($rm3)." binding=".$lg3['matched_id_proforma']." note=".$lg3['apply_note']);

// S4 changed dedupe + mutasi log pemenang: klaim per-event durable menahan
$pel4=999999836;$pel4b=999999837;mkPel($db,$pel4);mkPel($db,$pel4b);$base4=986400;$kode4=274;$amt4=expNom($base4,$kode4);precheck($db,$amt4,'S4');
$pid4=mkProf($db,$pel4,'S4A',$base4,$kode4,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$refTxt='Pembayaran diterima pada transaksi 102157168550502774. Rp '.number_format($amt4,0,',','.');
$lid4=mkLog($db,'S4W',$amt4,0,$refTxt,'com.shopeepay.merchant','2026-12-14 09:00:00');
$m4=qris_match_notification($db,$lid4);$a4=qris_apply_payment($db,$lid4);
ck('S4 pemenang bereferensi settle + klaim per-event tertanam',
  !empty($a4['applied']) && masuk($db,'S4A')===1 && evClaims($db,$lid4)===1,json_encode($m4));
// mutasi bukti lain: hapus klaim spent+receipt fixture, null-kan receipt_ref pemenang
$db->query("DELETE FROM qris_spent_claims WHERE log_id=$lid4");
$db->query("DELETE FROM qris_receipt_claims WHERE log_id=$lid4");
$db->query("DELETE FROM qris_evidence_watch WHERE log_id=$lid4");
$db->query("UPDATE qris_notif_log SET receipt_ref=NULL WHERE id=$lid4");
$pid4b=mkProf($db,$pel4b,'S4B',$base4,$kode4,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$lid4b=mkLog($db,'S4L',$amt4,0,'Judul berubah. '.$refTxt,'com.shopeepay.merchant','2026-12-14 09:05:00');
$m4b=qris_match_notification($db,$lid4b);
ck('S4 dedupe berubah tetap tertahan klaim per-event',
  ($m4b['status']??'')==='logged' && ($m4b['via']??'')==='event-claim'
  && profSt($db,$pid4b)==='UNPAID' && masuk($db,'S4B')===0 && masa($db,$pel4b)===0,
  json_encode($m4b));

// S5 recurring sah nominal sama: karantina klaim, force berbukti settle sekali
$pel5=999999838;mkPel($db,$pel5);$base5=986500;$kode5=275;$amt5=expNom($base5,$kode5);precheck($db,$amt5,'S5');
$pid5a=mkProf($db,$pel5,'S5A',$base5,$kode5,'UNPAID',"(NOW() - INTERVAL 3 HOUR)");
$lid5a=mkLog($db,'S5A',$amt5,0,null,'com.gojek.gopaymerchant','2026-11-14 09:00:00');
qris_match_notification($db,$lid5a);$a5a=qris_apply_payment($db,$lid5a);
$pid5b=mkProf($db,$pel5,'S5B',$base5,$kode5,'UNPAID',"(NOW() - INTERVAL 1 HOUR)");
$lid5b=mkLog($db,'S5B',$amt5,0,'Rp '.number_format($amt5,0,',','.').' di Intermedia Network Solution. A56S5B-baru','com.gojek.gopaymerchant','2026-12-14 09:00:00');
$m5=qris_match_notification($db,$lid5b);
ck('S5 recurring sah tertahan karantina (bukan kredit ganda, bukan hilang)',
  !empty($a5a['applied']) && ($m5['status']??'')==='logged' && profSt($db,$pid5b)==='UNPAID'
  && masuk($db,'S5A')===1 && masuk($db,'S5B')===0 && masa($db,$pel5)===30,
  json_encode($m5)." note=".logR($db,$lid5b)['apply_note']);
$f5=qris_force_match($db,$lid5b,'a56-harness','bukti a56 987654321275',$pid5b,'lainnya');
$dup5=qris_duplicate_rematch($db,'A56-LOGS5B');
ck('S5 force berbukti settle recurring tepat sekali + duplikat idempoten',
  !empty($f5['applied']) && masuk($db,'S5B')===1 && masa($db,$pel5)===60
  && ($dup5['status']??'')==='matched' && masuk($db,'S5B')===1,
  json_encode(['applied'=>$f5['applied']??null,'note'=>$f5['note']??'','dup'=>$dup5]));

// S9 manual lintas kanal: A dicatat manual, event QRIS nominal sama, B baru
$pel9=999999842;$pel9b=999999843;mkPel($db,$pel9);mkPel($db,$pel9b);$base9=986900;$kode9=279;$amt9=expNom($base9,$kode9);precheck($db,$amt9,'S9');
$pid9a=mkProf($db,$pel9,'S9A',$base9,$kode9,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$db->query("UPDATE proforma SET status='PAID' WHERE id=$pid9a");
$tag9=number_format((float)$base9,2,'.','');
$db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user,biaya_instalasi,diskon) VALUES ('INV-A56-S9A',$pel9,'A56 Test','A56-Profile','$tag9',CURDATE(),'Manual','a56-harness','0','0')");
$lid9=mkLog($db,'S9',$amt9,0);
$pid9b=mkProf($db,$pel9b,'S9B',$base9,$kode9,'UNPAID',"(NOW() - INTERVAL 1 HOUR)");
$rm9=qris_rematch_log($db,$lid9,'a56-harness');
ck('S9 event atas tagihan manual-lunas tidak retarget B',
  empty($rm9['applied']) && profSt($db,$pid9b)==='UNPAID' && masuk($db,'S9A')===1 && masuk($db,'S9B')===0 && masa($db,$pel9b)===0,
  json_encode($rm9)." note=".logR($db,$lid9)['apply_note']);

// S6 konkuren: rematch event lama x2 + apply matched x2 (worker via shell di luar? mode worker)
$pel6=999999839;mkPel($db,$pel6);$base6=986600;$kode6=276;$amt6=expNom($base6,$kode6);precheck($db,$amt6,'S6');
$lid6=mkLog($db,'S6',$amt6,40);
$pid6=mkProf($db,$pel6,'S6A',$base6,$kode6);
echo "S6-WORKER log=$lid6 prof=$pid6 pel=$pel6 amt=$amt6\n";
$pel7=999999840;mkPel($db,$pel7);$base7=986700;$kode7=277;$amt7=expNom($base7,$kode7);precheck($db,$amt7,'S7');
$pid7=mkProf($db,$pel7,'S7A',$base7,$kode7,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$lid7=mkLog($db,'S7',$amt7,0);
$m7=qris_match_notification($db,$lid7);
echo "S7-WORKER log=$lid7 prof=$pid7 pel=$pel7 amt=$amt7 match=".($m7['status']??'?')."\n";
$pel8=999999841;mkPel($db,$pel8);$base8=986800;$kode8=278;$amt8=expNom($base8,$kode8);precheck($db,$amt8,'S8');
$pid8=mkProf($db,$pel8,'S8A',$base8,$kode8,'UNPAID',"(NOW() - INTERVAL 2 HOUR)");
$lid8=mkLog($db,'S8',$amt8,0);
$m8=qris_match_notification($db,$lid8);
echo "S8-WORKER log=$lid8 prof=$pid8 pel=$pel8 base=$base8 match=".($m8['status']??'?')."\n";
echo "HASIL-MAIN-SEBELUM-WORKER: $pass PASS, $fail FAIL\n";
file_put_contents('/tmp/a56-state.json',json_encode(['pass'=>$pass,'fail'=>$fail,'out0'=>$out0,
 's6'=>[$lid6,$pid6,$pel6],'s7'=>[$lid7,$pid7,$pel7],'s8'=>[$lid8,$pid8,$pel8]]));
exit($fail?1:0);
