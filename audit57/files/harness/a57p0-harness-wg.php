<?php
// Harness Audit57 P0 temporal warganet staging. Fixture A57 sintetis,
// antrean lama tidak di-flush, 918/919/920 + fixture
// 999999997/999999998 utuh. T = sekarang-7200 (basis WIB DB wg);
// notif_time Asia/Jakarta. Warganet tidak punya kolom date-only:
// padanan same-day = lahir detik sama dengan event.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';
$pass=0;$fail=0;
function ck($label,$cond,$detail=''){global $pass,$fail;if($cond){$pass++;echo "PASS $label".($detail!==''?" — $detail":'')."\n";}else{$fail++;echo "FAIL $label".($detail!==''?" — $detail":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){return $b+(int)ceil($b*0.007)+$k;}
$T=time()-7200;
function tsDb($t){return date('Y-m-d H:i:s',$t);} // PHP Asia/Jakarta = basis DB wg
function clean($db){
 $pids=[];$r=$db->query("SELECT id FROM payment WHERE idtrx LIKE 'A57-TRX-%'");while($x=$r->fetch_assoc())$pids[]=(int)$x['id'];
 if($pids)$db->query("DELETE FROM paylist_allocation_generations WHERE payment_id IN (".implode(',',$pids).")");
 $ids=[];$r=$db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A57-%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
 foreach(['paylist_effect_outbox','paylist_alert_outbox','paylist_mikrotik_provisioning','paylist_receipt_claims','paylist_legacy_quarantine_claims','paylist_manual_releases','paylist_evidence_bindings','paylist_evidence_watch','paylist_event_claims'] as $t)
   $db->query("DELETE FROM $t WHERE log_id IN (".$in($ids).")");
 $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN (".$in($ids).") OR payment_id IN (".$in($pids).")");
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A57-TRX-%'");
 $db->query("DELETE FROM pemasukan_hotspot WHERE idtrx LIKE 'A57-TRX-%'");
 $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A57-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'A57-TRX-%'");
 $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 955263101 AND 955263199");
}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES ($id,'A57 Test','New Family 7Mbps','a57$id@example.invalid','','2026-01-01','x','UNPAID','',0,0)");}
function mkCand($db,$T,$pel,$suf,$base,$kode,$birthOff,$genOff){
 $w=tsDb($T+$birthOff);
 $db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('A57 Test','A57-TRX-$suf','UNPAID','$pel','New Family 7Mbps',$base,$kode,'$w')");
 $pid=(int)$db->insert_id;
 if($genOff!==null){
  $amt=expNom($base,$kode);$g=tsDb($T+$genOff);
  $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$g')");
 }
 return $pid;}
function mkLog($db,$T,$suf,$amt,$recvOff,$ntOff=null){
 if($ntOff===null)$ntOff=$recvOff;
 $text=$db->real_escape_string('Pembayaran A57'.$suf.' Rp'.$amt);
 $recv=tsDb($T+$recvOff);$nt=tsDb($T+$ntOff);
 $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status) VALUES ('a57','com.gojek.gopaymerchant',$amt,'A57 notif $suf','$text','$nt','$recv','A57-dedupe-$suf','logged')");
 return (int)$db->insert_id;}
function paySt($db,$id){$r=q1($db,"SELECT status FROM payment WHERE id=$id");return $r['status']??'?';}
function logR($db,$id){return q1($db,"SELECT match_status,matched_id_payment,applied_at,apply_note FROM paylist_log WHERE id=$id");}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A57-TRX-$suf'");}
function masaPoin($db,$pel){$r=q1($db,"SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=$pel");return [(int)($r['masa_aktif']??-1),(int)($r['poin']??-1)];}
function precheck($db,$amt,$label){
 ck("$label prakondisi kandidat+ledger bebas",
   count(paylist_find_candidates($db,$amt))===0 && paylist_manual_ledger_hold($db,$amt)===null,
   "amt=$amt kandidat=".count(paylist_find_candidates($db,$amt)));}
clean($db);
$out0=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
$alert0=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
$snap918=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
echo "STATE awal effect=$out0 alert=$alert0 918=$snap918 ledger=".qn($db,"SELECT COUNT(*) n FROM paylist_allocation_generations")."\n";
ck('awal 918/919/920 logged amount NULL belum diterapkan',$snap918===3);
ck('helper temporal+generasi tersedia',function_exists('paylist_a57_temporal_classify')&&function_exists('paylist_a57_record_generation'));

foreach([[1,987401,84],[59,987402,85],[60,987403,86]] as $i=>[$delta,$base,$kode]){
 $pel=955263101+$i;mkPel($db,$pel);$amt=expNom($base,$kode);precheck($db,$amt,"T$delta");
 $pid=mkCand($db,$T,$pel,"T$delta",$base,$kode,$delta,$delta);
 $lid=mkLog($db,$T,"T$delta",$amt,0);
 $rm=paylist_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
 ck("T$delta kandidat lahir +{$delta}dtk sesudah event karantina nol kredit",
   empty($rm['applied']) && $lg['match_status']==='logged' && paySt($db,$pid)==='UNPAID'
   && masuk($db,"T$delta")===0 && masaPoin($db,$pel)===[0,0]
   && strpos((string)$lg['apply_note'],'lahir sesudah event')!==false,
   json_encode($rm)." note=".$lg['apply_note']);
 if($delta===60){
  $f=paylist_force_match($db,$lid,'a57-harness','A57BUKTI98765443286',$pid,'gopay');
  ck('T60 force-match berbukti (klaim historis) settle tepat sekali',
    !empty($f['applied']) && paySt($db,$pid)==='PAID' && masuk($db,'T60')===1 && masaPoin($db,$pel)===[30,10],
    json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
 }
}
// T4 lahir detik sama tanpa generasi sebelum event: tak pasti
$pel=955263104;mkPel($db,$pel);$base=987404;$kode=87;$amt=expNom($base,$kode);precheck($db,$amt,'T4');
$pid=mkCand($db,$T,$pel,'T4',$base,$kode,0,null);
$lid=mkLog($db,$T,'T4',$amt,0);
$rm=paylist_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T4 lahir detik sama tanpa bukti generasi karantina temporal-uncertain',
  empty($rm['applied']) && $lg['match_status']==='logged' && paySt($db,$pid)==='UNPAID' && masuk($db,'T4')===0
  && strpos((string)$lg['apply_note'],'detik yang sama')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
// T4b lahir detik sama DENGAN generasi sebelum event: eligible
$pel=955263105;mkPel($db,$pel);$base=987405;$kode=88;$amt=expNom($base,$kode);precheck($db,$amt,'T4b');
$pid=mkCand($db,$T,$pel,'T4B',$base,$kode,0,-60);
$lid=mkLog($db,$T,'T4B',$amt,0);
$rm=paylist_rematch_log($db,$lid,'a57-harness');
ck('T4b lahir detik sama + generasi sebelum event settle sah',
  !empty($rm['applied']) && paySt($db,$pid)==='PAID' && masuk($db,'T4B')===1 && masaPoin($db,$pel)===[30,10],
  json_encode($rm));
// T5 delayed first delivery
$pel=955263106;mkPel($db,$pel);$base=987406;$kode=89;$amt=expNom($base,$kode);precheck($db,$amt,'T5');
$pid=mkCand($db,$T,$pel,'T5',$base,$kode,3600,3600);
$lid=mkLog($db,$T,'T5',$amt,7200,0);
$rm=paylist_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T5 delayed first delivery kandidat lahir sesudah notif karantina',
  empty($rm['applied']) && $lg['match_status']==='logged' && paySt($db,$pid)==='UNPAID' && masuk($db,'T5')===0
  && strpos((string)$lg['apply_note'],'lahir sesudah event')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
// T6 event lama vs tagihan baru
$pel=955263107;mkPel($db,$pel);$base=987407;$kode=90;$amt=expNom($base,$kode);precheck($db,$amt,'T6');
$pid=mkCand($db,$T,$pel,'T6',$base,$kode,7140,7140);
$lid=mkLog($db,$T,'T6',$amt,-40*86400);
$rm=paylist_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T6 event lama vs tagihan baru karantina nol kredit',
  empty($rm['applied']) && $lg['match_status']==='logged' && paySt($db,$pid)==='UNPAID' && masuk($db,'T6')===0,
  json_encode($rm)." note=".$lg['apply_note']);
$f=paylist_force_match($db,$lid,'a57-harness','A57BUKTI98765443290',$pid,'gopay');
ck('T6 force berbukti settle tepat sekali (tidak hilang)',
  !empty($f['applied']) && paySt($db,$pid)==='PAID' && masuk($db,'T6')===1 && masaPoin($db,$pel)===[30,10],
  json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
// T7 recurring sah nominal sama
$pel=955263108;mkPel($db,$pel);$base=987408;$kode=91;$amt=expNom($base,$kode);precheck($db,$amt,'T7');
$pid1=mkCand($db,$T,$pel,'T7A',$base,$kode,-86400,-86400);
$lid1=mkLog($db,$T,'T7A',$amt,0);
$rm1=paylist_rematch_log($db,$lid1,'a57-harness');
ck('T7 recurring pertama settle sah',!empty($rm1['applied'])&&paySt($db,$pid1)==='PAID'&&masuk($db,'T7A')===1&&masaPoin($db,$pel)===[30,10],json_encode($rm1));
$pid2=mkCand($db,$T,$pel,'T7B',$base,$kode,3600,3600);
$lid2=mkLog($db,$T,'T7B',$amt,7200);
$rm2=paylist_rematch_log($db,$lid2,'a57-harness');
ck('T7 recurring kedua nominal sama karantina (bukan kredit ganda/hilang)',
  empty($rm2['applied']) && logR($db,$lid2)['match_status']==='logged' && paySt($db,$pid2)==='UNPAID' && masuk($db,'T7B')===0,
  json_encode($rm2)." note=".logR($db,$lid2)['apply_note']);
$f2=paylist_manual_release($db,$lid2,'a57-harness','A57BUKTI98765443291',$pid2,'gopay');
ck('T7 recurring kedua lepas-manual berbukti settle, masa total 60',
  !empty($f2['applied']) && paySt($db,$pid2)==='PAID' && masuk($db,'T7B')===1 && masaPoin($db,$pel)[0]===60,
  json_encode(['applied'=>$f2['applied']??null,'note'=>$f2['note']??'']));
// T8 generasi sesudah event
$pel=955263109;mkPel($db,$pel);$base=987409;$kode=92;$amt=expNom($base,$kode);precheck($db,$amt,'T8');
$pid=mkCand($db,$T,$pel,'T8',$base,$kode,-3600,30);
$lid=mkLog($db,$T,'T8',$amt,0);
$rm=paylist_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T8 generasi alokasi lahir sesudah event karantina',
  empty($rm['applied']) && $lg['match_status']==='logged' && paySt($db,$pid)==='UNPAID' && masuk($db,'T8')===0
  && strpos((string)$lg['apply_note'],'lahir sesudah event')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
// T9 generasi tidak terbukti
$pel=955263110;mkPel($db,$pel);$base=987410;$kode=93;$amt=expNom($base,$kode);precheck($db,$amt,'T9');
$pid=mkCand($db,$T,$pel,'T9',$base,$kode,-3600,null);
$lid=mkLog($db,$T,'T9',$amt,0);
$rm=paylist_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T9 generasi alokasi tidak terbukti karantina temporal-uncertain',
  empty($rm['applied']) && $lg['match_status']==='logged' && paySt($db,$pid)==='UNPAID' && masuk($db,'T9')===0
  && strpos((string)$lg['apply_note'],'generasi alokasi kandidat tidak terbukti')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
// T10 apply langsung binding postdated
$pel=955263111;mkPel($db,$pel);$base=987411;$kode=94;$amt=expNom($base,$kode);precheck($db,$amt,'T10');
$pid=mkCand($db,$T,$pel,'T10',$base,$kode,30,30);
$lid=mkLog($db,$T,'T10',$amt,0);
$db->query("UPDATE paylist_log SET match_status='matched',matched_id_pelanggan='$pel',matched_id_payment=$pid WHERE id=$lid");
$a=paylist_apply_payment($db,$lid);$lg=logR($db,$lid);
ck('T10 apply revalidasi temporal binding postdated ditolak+logged',
  empty($a['applied']) && $lg['match_status']==='logged' && (int)$lg['matched_id_payment']===$pid
  && paySt($db,$pid)==='UNPAID' && masuk($db,'T10')===0 && masaPoin($db,$pel)===[0,0],
  json_encode($a)." note=".$lg['apply_note']);
// T11 helper observe mencatat generasi (alokator wg NOT RUN:
// deny-list snapshot basi fail-closed sebelum alokasi/observe)
$pel=955263112;mkPel($db,$pel);$base=987412;$w=tsDb($T-3600);$kodeT11=97;precheck($db,expNom($base,$kodeT11),'T11');
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('A57 Test','A57-TRX-T11','UNPAID','$pel','New Family 7Mbps',$base,$kodeT11,'$w')");
$pid=(int)$db->insert_id;
paylist_a57_observe_generation($db,$pid,$kodeT11,expNom($base,$kodeT11));
$kodeAlok=$kodeT11;
$amt=expNom($base,$kodeAlok);
$gen=q1($db,"SELECT kind,allocated_at FROM paylist_allocation_generations WHERE payment_id=$pid ORDER BY id DESC LIMIT 1");
$lid=mkLog($db,$T,'T11',$amt,7210);
$rm=paylist_rematch_log($db,$lid,'a57-harness');
ck('T11 helper observe catat generasi + event sesudahnya settle',
  $kodeAlok===$kodeT11 && ($gen['kind']??'')==='observed' && !empty($rm['applied'])
  && paySt($db,$pid)==='PAID' && masuk($db,'T11')===1,
  "kode=$kodeAlok amt=$amt gen=".json_encode($gen)." ".json_encode($rm));
// T12 eligible+uncertain
$pelA=955263113;$pelB=955263114;mkPel($db,$pelA);mkPel($db,$pelB);$base=987413;$kode=95;$amt=expNom($base,$kode);precheck($db,$amt,'T12');
$pidA=mkCand($db,$T,$pelA,'T12A',$base,$kode,-3600,-3600);
$pidB=mkCand($db,$T,$pelB,'T12B',$base,$kode,-3600,null);
$lid=mkLog($db,$T,'T12',$amt,0);
$rm=paylist_rematch_log($db,$lid,'a57-harness');$lg=logR($db,$lid);
ck('T12 eligible+uncertain nominal sama karantina temporal',
  empty($rm['applied']) && $lg['match_status']==='logged'
  && paySt($db,$pidA)==='UNPAID' && paySt($db,$pidB)==='UNPAID'
  && masuk($db,'T12A')===0 && masuk($db,'T12B')===0,
  json_encode($rm)." note=".$lg['apply_note']);

$out1=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
$alert1=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
ck('antrean lama tidak berubah',$out1===$out0 && $alert1===$alert0,"effect $out0->$out1 alert $alert0->$alert1");
clean($db);
ck('fixture bersih + 918/919/920 + 999999997/999999998 utuh',
  qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A57-%'")===0
  && qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A57-%'")===0
  && qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL")===3
  && qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (999999997,999999998)")===2);
echo "HASIL: $pass PASS, $fail FAIL\n";exit($fail?1:0);
