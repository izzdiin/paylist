<?php
// Harness Audit57 P0 temporal deV2 staging. Fixture A57 sintetis,
// router A57-NONE, antrean lama tidak di-flush, 918/919/920 +
// fixture 999999998 utuh. T = sekarang-7200 (basis UTC DB deV2);
// notif_time ditulis Asia/Jakarta.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn;
$pass=0;$fail=0;
function ck($label,$cond,$detail=''){global $pass,$fail;if($cond){$pass++;echo "PASS $label".($detail!==''?" — $detail":'')."\n";}else{$fail++;echo "FAIL $label".($detail!==''?" — $detail":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){return $b+(int)ceil($b*0.007)+$k;}
$T=time()-7200;
function tsDb($t){return gmdate('Y-m-d H:i:s',$t);} // basis UTC DB deV2 (apply mengubah tz PHP ke WIB)
function tsNt($t){return (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d H:i:s');}
function clean($db){
 $pids=[];$r=$db->query("SELECT id FROM proforma WHERE idtrx LIKE 'PRO-A57-%'");while($x=$r->fetch_assoc())$pids[]=(int)$x['id'];
 if($pids)$db->query("DELETE FROM qris_allocation_generations WHERE proforma_id IN (".implode(',',$pids).")");
 $ids=[];$r=$db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A57-LOG%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 if($ids){$il=implode(',',$ids);foreach(['qris_spent_claims','qris_event_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox','qris_legacy_quarantine_claims'] as $t)$db->query("DELETE FROM $t WHERE log_id IN ($il)");}
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A57-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-A57-%'");
 $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A57-%'");
 $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A57-LOG%'");
 $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan BETWEEN 999999870 AND 999999899");
 $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 999999870 AND 999999899");
}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A57 Test','A57-Profile','','','a57-".substr((string)$id,-3)."',100000,CURDATE(),'a57-fixture',0,'UNPAID',0,'A57-NONE','0',NULL)");}
// birthOff/genOff detik relatif T; null = tanpa payment row / tanpa generasi
function mkCand($db,$T,$pel,$suf,$base,$kode,$birthOff,$genOff,$tglOffDays=0){
 $tgl=gmdate('Y-m-d',$T+$tglOffDays*86400);
 $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A57-$suf','A57-NONE',$pel,'A57 Test','A57-Profile',$base,'$tgl',$base,'UNPAID',$kode)");
 $pid=(int)$db->insert_id;
 if($birthOff!==null){
  $w=tsDb($T+$birthOff);
  $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A57 Test','INV-A57-$suf','A57-REF-$suf','UNPAID','$pel','A57-Profile',$base,'$w','Midtrans')");
 }
 if($genOff!==null){
  $amt=expNom($base,$kode);$g=tsDb($T+$genOff);
  $db->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$g')");
 }
 return $pid;}
function mkLog($db,$T,$suf,$amt,$recvOff,$ntOff=null){
 if($ntOff===null)$ntOff=$recvOff;
 $text=$db->real_escape_string('Rp '.number_format($amt,0,',','.').' di Intermedia Network Solution. A57'.$suf);
 $recv=tsDb($T+$recvOff);$nt=tsNt($T+$ntOff);
 $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,payload_json) VALUES ('A57','com.gojek.gopaymerchant',$amt,'Pembayaran QRIS statis diterima','$text','$nt','$recv','A57-LOG$suf','logged','{}')");
 return (int)$db->insert_id;}
function profSt($db,$id){$r=q1($db,"SELECT status FROM proforma WHERE id=$id");return $r['status']??'?';}
function logR($db,$id){return q1($db,"SELECT match_status,matched_id_proforma,applied_at,apply_note FROM qris_notif_log WHERE id=$id");}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A57-$suf'");}
function masa($db,$pel){$r=q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");return (int)($r['masa_aktif']??-1);}
function precheck($db,$amt,$label){
 ck("$label prakondisi kandidat+klaim bebas",
   count(qris_find_candidates($db,$amt))===0
   && qris_spent_claim_lookup($db,qris_spent_account(),$amt)===null
   && qris_manual_ledger_hold($db,$amt)===null,
   "amt=$amt kandidat=".count(qris_find_candidates($db,$amt)));}
clean($db);
$out0=qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")+qn($db,"SELECT COUNT(*) n FROM qris_alert_outbox");
$snap918=qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
echo "STATE awal outbox+alert=$out0 918=$snap918 ledger=".qn($db,"SELECT COUNT(*) n FROM qris_allocation_generations")."\n";
ck('awal 918/919/920 logged amount NULL belum diterapkan',$snap918===3);
ck('helper temporal+generasi tersedia',function_exists('qris_a57_temporal_classify')&&function_exists('qris_a57_record_generation'));

// T1-T3 kandidat+generasi lahir 1/59/60 dtk sesudah event
foreach([[1,987401,284],[59,987402,285],[60,987403,286]] as $i=>[$delta,$base,$kode]){
 $pel=999999870+$i;mkPel($db,$pel);$amt=expNom($base,$kode);precheck($db,$amt,"T$delta");
 $pid=mkCand($db,$T,$pel,"T$delta",$base,$kode,$delta,$delta);
 $lid=mkLog($db,$T,"T$delta",$amt,0);
 $rm=qris_rematch_log($db,$lid,'a57-harness');
 $lg=logR($db,$lid);
 ck("T$delta kandidat lahir +{$delta}dtk sesudah event karantina nol kredit",
   empty($rm['applied']) && $lg['match_status']==='logged' && profSt($db,$pid)==='UNPAID'
   && masuk($db,"T$delta")===0 && masa($db,$pel)===0
   && strpos((string)$lg['apply_note'],'lahir sesudah event')!==false,
   json_encode($rm)." note=".$lg['apply_note']);
 if($delta===60){
  $f=qris_force_match($db,$lid,'a57-harness','bukti a57 987654321286',$pid,'lainnya');
  ck('T60 force-match berbukti (klaim historis) settle tepat sekali',
    !empty($f['applied']) && profSt($db,$pid)==='PAID' && masuk($db,'T60')===1 && masa($db,$pel)===30,
    json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
 }
}
// T4 same-day date-only tanpa generasi: tak pasti
$pel=999999873;mkPel($db,$pel);$base=987404;$kode=287;$amt=expNom($base,$kode);precheck($db,$amt,'T4');
$pid=mkCand($db,$T,$pel,'T4',$base,$kode,null,null,0);
$lid=mkLog($db,$T,'T4',$amt,0);
$rm=qris_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T4 same-day date-only tanpa bukti generasi karantina temporal-uncertain',
  empty($rm['applied']) && $lg['match_status']==='logged' && profSt($db,$pid)==='UNPAID' && masuk($db,'T4')===0
  && strpos((string)$lg['apply_note'],'date-only same-day')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
// T4b same-day date-only DENGAN generasi sebelum event: eligible
$pel=999999874;mkPel($db,$pel);$base=987405;$kode=288;$amt=expNom($base,$kode);precheck($db,$amt,'T4b');
$pid=mkCand($db,$T,$pel,'T4B',$base,$kode,null,-60,0);
$lid=mkLog($db,$T,'T4B',$amt,0);
$rm=qris_rematch_log($db,$lid,'a57-harness');
ck('T4b same-day date-only + generasi sebelum event settle sah',
  !empty($rm['applied']) && profSt($db,$pid)==='PAID' && masuk($db,'T4B')===1 && masa($db,$pel)===30,
  json_encode($rm));
// T5 delayed first delivery: notif T, received T+7200, kandidat T+3600
$pel=999999875;mkPel($db,$pel);$base=987406;$kode=289;$amt=expNom($base,$kode);precheck($db,$amt,'T5');
$pid=mkCand($db,$T,$pel,'T5',$base,$kode,3600,3600);
$lid=mkLog($db,$T,'T5',$amt,7200,0);
$rm=qris_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T5 delayed first delivery kandidat lahir sesudah notif karantina',
  empty($rm['applied']) && $lg['match_status']==='logged' && profSt($db,$pid)==='UNPAID' && masuk($db,'T5')===0
  && strpos((string)$lg['apply_note'],'lahir sesudah event')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
// T6 event lama 40 hari vs tagihan baru nominal sama
$pel=999999876;mkPel($db,$pel);$base=987407;$kode=290;$amt=expNom($base,$kode);precheck($db,$amt,'T6');
$pid=mkCand($db,$T,$pel,'T6',$base,$kode,7140,7140);
$lid=mkLog($db,$T,'T6',$amt,-40*86400);
$rm=qris_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T6 event lama vs tagihan baru karantina nol kredit',
  empty($rm['applied']) && $lg['match_status']==='logged' && profSt($db,$pid)==='UNPAID' && masuk($db,'T6')===0,
  json_encode($rm)." note=".$lg['apply_note']);
$f=qris_force_match($db,$lid,'a57-harness','bukti a57 987654321290',$pid,'lainnya');
ck('T6 force berbukti settle tepat sekali (tidak hilang)',
  !empty($f['applied']) && profSt($db,$pid)==='PAID' && masuk($db,'T6')===1 && masa($db,$pel)===30,
  json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
// T7 recurring sah nominal sama: settle, event kedua karantina spent, force settle
$pel=999999877;mkPel($db,$pel);$base=987408;$kode=291;$amt=expNom($base,$kode);precheck($db,$amt,'T7');
$pid1=mkCand($db,$T,$pel,'T7A',$base,$kode,-86400,-86400);
$lid1=mkLog($db,$T,'T7A',$amt,0);
$rm1=qris_rematch_log($db,$lid1,'a57-harness');
ck('T7 recurring pertama settle sah',!empty($rm1['applied'])&&profSt($db,$pid1)==='PAID'&&masuk($db,'T7A')===1&&masa($db,$pel)===30,json_encode($rm1));
$pid2=mkCand($db,$T,$pel,'T7B',$base,$kode,3600,3600);
$lid2=mkLog($db,$T,'T7B',$amt,7200);
$rm2=qris_rematch_log($db,$lid2,'a57-harness');
ck('T7 recurring kedua nominal sama karantina (bukan kredit ganda/hilang)',
  empty($rm2['applied']) && logR($db,$lid2)['match_status']==='logged' && profSt($db,$pid2)==='UNPAID' && masuk($db,'T7B')===0,
  json_encode($rm2)." note=".logR($db,$lid2)['apply_note']);
$f2=qris_force_match($db,$lid2,'a57-harness','bukti a57 987654321291',$pid2,'lainnya');
ck('T7 recurring kedua force berbukti settle, masa total 60',
  !empty($f2['applied']) && profSt($db,$pid2)==='PAID' && masuk($db,'T7B')===1 && masa($db,$pel)===60,
  json_encode(['applied'=>$f2['applied']??null,'note'=>$f2['note']??'']));
// T8 lahir sebelum event tetapi generasi alokasi sesudah event
$pel=999999878;mkPel($db,$pel);$base=987409;$kode=292;$amt=expNom($base,$kode);precheck($db,$amt,'T8');
$pid=mkCand($db,$T,$pel,'T8',$base,$kode,-3600,30);
$lid=mkLog($db,$T,'T8',$amt,0);
$rm=qris_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T8 generasi alokasi lahir sesudah event karantina',
  empty($rm['applied']) && $lg['match_status']==='logged' && profSt($db,$pid)==='UNPAID' && masuk($db,'T8')===0
  && strpos((string)$lg['apply_note'],'lahir sesudah event')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
// T9 lahir sebelum event, generasi tidak terbukti
$pel=999999879;mkPel($db,$pel);$base=987410;$kode=293;$amt=expNom($base,$kode);precheck($db,$amt,'T9');
$pid=mkCand($db,$T,$pel,'T9',$base,$kode,-3600,null);
$lid=mkLog($db,$T,'T9',$amt,0);
$rm=qris_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T9 generasi alokasi tidak terbukti karantina temporal-uncertain',
  empty($rm['applied']) && $lg['match_status']==='logged' && profSt($db,$pid)==='UNPAID' && masuk($db,'T9')===0
  && strpos((string)$lg['apply_note'],'generasi alokasi kandidat tidak terbukti')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
// T10 apply langsung atas binding matched postdated (warisan toleransi lama)
$pel=999999880;mkPel($db,$pel);$base=987411;$kode=294;$amt=expNom($base,$kode);precheck($db,$amt,'T10');
$pid=mkCand($db,$T,$pel,'T10',$base,$kode,30,30);
$lid=mkLog($db,$T,'T10',$amt,0);
$db->query("UPDATE qris_notif_log SET match_status='matched',matched_id_pelanggan=$pel,matched_id_proforma=$pid WHERE id=$lid");
$a=qris_apply_payment($db,$lid);$lg=logR($db,$lid);
ck('T10 apply revalidasi temporal binding postdated ditolak+logged',
  empty($a['applied']) && $lg['match_status']==='logged' && (int)$lg['matched_id_proforma']===$pid
  && profSt($db,$pid)==='UNPAID' && masuk($db,'T10')===0 && masa($db,$pel)===0,
  json_encode($a['steps']??[])." note=".$lg['apply_note']);
// T11 alokator mencatat generasi (jalur retained-kode/observed;
// jalur alloc-lahir deV2 NOT RUN: deny-list snapshot basi fail-closed)
$pel=999999881;mkPel($db,$pel);$base=987412;$kodeT11=296;precheck($db,expNom($base,$kodeT11),'T11');
$tgl=gmdate('Y-m-d',$T-86400);
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A57-T11','A57-NONE',$pel,'A57 Test','A57-Profile',$base,'$tgl',$base,'UNPAID',$kodeT11)");
$pid=(int)$db->insert_id;
$w=tsDb($T-3600);
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A57 Test','INV-A57-T11','A57-REF-T11','UNPAID','$pel','A57-Profile',$base,'$w','Midtrans')");
$alok=qris_alokasi_kode_unik($db,$pid);
$kodeAlok=(int)($alok['kode']??0);$amt=expNom($base,$kodeAlok);
$gen=q1($db,"SELECT kind,allocated_at FROM qris_allocation_generations WHERE proforma_id=$pid ORDER BY id DESC LIMIT 1");
$lid=mkLog($db,$T,'T11',$amt,7210);
$rm=qris_rematch_log($db,$lid,'a57-harness');
ck('T11 alokator catat generasi observed + event sesudahnya settle',
  $kodeAlok===$kodeT11 && ($gen['kind']??'')==='observed' && !empty($rm['applied'])
  && profSt($db,$pid)==='PAID' && masuk($db,'T11')===1,
  "kode=$kodeAlok amt=$amt gen=".json_encode($gen)." ".json_encode($rm));
// T12 eligible + uncertain nominal sama: karantina, bukan auto-match eligible
$pelA=999999882;$pelB=999999883;mkPel($db,$pelA);mkPel($db,$pelB);$base=987414;$kode=297;$amt=expNom($base,$kode);precheck($db,$amt,'T12');
$pidA=mkCand($db,$T,$pelA,'T12A',$base,$kode,-3600,-3600);
$pidB=mkCand($db,$T,$pelB,'T12B',$base,$kode,-3600,null);
$lid=mkLog($db,$T,'T12',$amt,0);
$rm=qris_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T12 eligible+uncertain nominal sama karantina temporal',
  empty($rm['applied']) && $lg['match_status']==='logged'
  && profSt($db,$pidA)==='UNPAID' && profSt($db,$pidB)==='UNPAID'
  && masuk($db,'T12A')===0 && masuk($db,'T12B')===0,
  json_encode($rm)." note=".$lg['apply_note']);

$out1=qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")+qn($db,"SELECT COUNT(*) n FROM qris_alert_outbox");
ck('antrean lama tidak berubah',$out1===$out0,"$out0->$out1");
clean($db);
ck('fixture bersih + 918/919/920 + 999999998 utuh',
  qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A57-%'")===0
  && qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A57-%'")===0
  && qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL")===3
  && qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=999999998")===1);
echo "HASIL: $pass PASS, $fail FAIL\n";exit($fail?1:0);
