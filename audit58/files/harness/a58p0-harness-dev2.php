<?php
// Harness Audit58 P0 temporal+callback deV2 staging. Fixture A58
// sintetis, router A58-NONE, antrean lama tidak di-flush,
// 918/919/920 utuh. T = sekarang-7200 (basis UTC DB deV2);
// notif_time naif Asia/Jakarta.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
require_once '/var/www/html/bayarQR/callback_alloc.php';
$db = $conn;
$pass=0;$fail=0;
function ck($label,$cond,$detail=''){global $pass,$fail;if($cond){$pass++;echo "PASS $label".($detail!==''?" — $detail":'')."\n";}else{$fail++;echo "FAIL $label".($detail!==''?" — $detail":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){return $b+(int)ceil($b*0.007)+$k;}
$T=time()-7200;
function tsDb($t){return gmdate('Y-m-d H:i:s',$t);}
function tsNt($t){return (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d H:i:s');}
function clean($db){
 $pids=[];$r=$db->query("SELECT id FROM proforma WHERE idtrx LIKE 'PRO-A58-%'");while($x=$r->fetch_assoc())$pids[]=(int)$x['id'];
 $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
 if($pids){
  $db->query("DELETE FROM qris_allocation_generations WHERE proforma_id IN (".$in($pids).")");
  $db->query("DELETE FROM qris_callback_allocations WHERE target_id IN (".$in($pids).")");
  $db->query("DELETE FROM qris_spent_claims WHERE proforma_id IN (".$in($pids).")");
 }
 $db->query("DELETE FROM qris_callback_allocations WHERE provider_ref LIKE 'A58-%'");
 $ids=[];$r=$db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A58-LOG%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 if($ids){$il=$in($ids);foreach(['qris_spent_claims','qris_event_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox','qris_legacy_quarantine_claims'] as $t)$db->query("DELETE FROM $t WHERE log_id IN ($il)");}
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A58-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-A58-%'");
 $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A58-%'");
 $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A58-LOG%'");
 $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan BETWEEN 999999840 AND 999999869");
 $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 999999840 AND 999999869");
}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A58 Test','A58-Profile','','','a58-".substr((string)$id,-3)."',100000,CURDATE(),'a58-fixture',0,'UNPAID',0,'A58-NONE','0',NULL)");}
function mkCand($db,$T,$pel,$suf,$base,$kode,$birthOff,$genOff,$status='UNPAID'){
 $tgl=gmdate('Y-m-d',$T);
 $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A58-$suf','A58-NONE',$pel,'A58 Test','A58-Profile',$base,'$tgl',$base,'$status',$kode)");
 $pid=(int)$db->insert_id;
 if($birthOff!==null){
  $w=tsDb($T+$birthOff);
  $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A58 Test','INV-A58-$suf','A58-REF-$suf','$status','$pel','A58-Profile',$base,'$w','Midtrans')");
 }
 if($genOff!==null){
  $amt=expNom($base,$kode);$g=tsDb($T+$genOff);
  $db->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$g')");
 }
 return $pid;}
function mkLogRaw($db,$suf,$amt,$recvTs,$ntRaw,$receiptRef=null){
 $text=$db->real_escape_string('Rp '.number_format($amt,0,',','.').' di Intermedia Network Solution. A58'.$suf);
 $recv=tsDb($recvTs);
 $ntSql=$ntRaw===null?"''":"'".$db->real_escape_string($ntRaw)."'";
 $refSql=$receiptRef===null?'NULL':"'".$db->real_escape_string($receiptRef)."'";
 $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,receipt_ref,dedupe_key,match_status,payload_json) VALUES ('A58','com.gojek.gopaymerchant',$amt,'Pembayaran QRIS statis diterima','$text',$ntSql,'$recv',$refSql,'A58-LOG$suf','logged','{}')");
 return (int)$db->insert_id;}
function profSt($db,$id){$r=q1($db,"SELECT status FROM proforma WHERE id=$id");return $r['status']??'?';}
function logR($db,$id){return q1($db,"SELECT match_status,matched_id_proforma,applied_at,apply_note FROM qris_notif_log WHERE id=$id");}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A58-$suf'");}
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
$gen0=qn($db,"SELECT COUNT(*) n FROM qris_allocation_generations");
echo "STATE awal outbox+alert=$out0 918=$snap918 ledger=$gen0\n";
ck('awal 918/919/920 utuh',$snap918===3);

// A1 absent notif_time: kandidat+generasi sebelum received, tetap karantina
$pel=999999840;mkPel($db,$pel);$base=988401;$kode=301;$amt=expNom($base,$kode);precheck($db,$amt,'A1');
$pid=mkCand($db,$T,$pel,'A1',$base,$kode,-3600,-3600);
$lid=mkLogRaw($db,'A1',$amt,$T+7200,null);
$rm=qris_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
ck('A1 notif_time kosong karantina (tanpa fallback received_at) nol kredit',
  empty($rm['applied']) && $lg['match_status']==='logged' && profSt($db,$pid)==='UNPAID' && masuk($db,'A1')===0
  && strpos((string)$lg['apply_note'],'notif_time kosong')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
$f=qris_force_match($db,$lid,'a58-harness','bukti a58 988401301',$pid,'lainnya');
ck('A1 force-match berbukti operator settle tepat sekali',
  !empty($f['applied']) && profSt($db,$pid)==='PAID' && masuk($db,'A1')===1 && masa($db,$pel)===30,
  json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));

// A2 invalid, A3 future
foreach([['A2','bukan-waktu','notif_time tidak valid',988402,302],
         ['A3',null,'masa depan',988403,303]] as $i=>[$suf,$nt,$frag,$base,$kode]){
 $pel=999999841+$i;mkPel($db,$pel);$amt=expNom($base,$kode);precheck($db,$amt,$suf);
 $pid=mkCand($db,$T,$pel,$suf,$base,$kode,-3600,-3600);
 $ntRaw=$suf==='A3'?tsNt($T+10800):$nt;
 $lid=mkLogRaw($db,$suf,$amt,$T+7200,$ntRaw);
 $rm=qris_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
 ck("$suf notif_time ".($suf==='A3'?'masa depan':'invalid')." karantina nol kredit",
   empty($rm['applied']) && profSt($db,$pid)==='UNPAID' && masuk($db,$suf)===0
   && strpos((string)$lg['apply_note'],$frag)!==false,
   json_encode($rm)." note=".$lg['apply_note']);
}

// A4 timezone offset eksplisit: event T (+07:00), kandidat lahir T+30 -> postdated
$pel=999999843;mkPel($db,$pel);$base=988404;$kode=304;$amt=expNom($base,$kode);precheck($db,$amt,'A4');
$pid=mkCand($db,$T,$pel,'A4',$base,$kode,30,30);
$ntIso=(new DateTimeImmutable('@'.$T))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d\TH:i:s+07:00');
$lid=mkLogRaw($db,'A4',$amt,$T+7200,$ntIso);
$rm=qris_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
ck('A4 notif_time offset +07:00 dikonversi benar: kandidat postdated karantina',
  empty($rm['applied']) && profSt($db,$pid)==='UNPAID' && masuk($db,'A4')===0
  && strpos((string)$lg['apply_note'],'lahir sesudah event')!==false,
  "nt=$ntIso ".json_encode($rm)." note=".$lg['apply_note']);
// A4b bentuk Z, kandidat sebelum event -> settle sah
$pel=999999844;mkPel($db,$pel);$base=988405;$kode=305;$amt=expNom($base,$kode);precheck($db,$amt,'A4b');
$pid=mkCand($db,$T,$pel,'A4B',$base,$kode,-3600,-3600);
$ntZ=gmdate('Y-m-d\TH:i:s\Z',$T);
$lid=mkLogRaw($db,'A4B',$amt,$T+7200,$ntZ);
$rm=qris_rematch_log($db,$lid,'a58-harness');
ck('A4b notif_time Z kandidat sebelum event settle sah',
  !empty($rm['applied']) && profSt($db,$pid)==='PAID' && masuk($db,'A4B')===1,
  "nt=$ntZ ".json_encode($rm));

// A5 binding provider checkout menggantikan waktu event yang hilang
$pel=999999845;mkPel($db,$pel);$base=988406;$kode=306;$amt=expNom($base,$kode);precheck($db,$amt,'A5');
$pid=mkCand($db,$T,$pel,'A5',$base,$kode,-3600,-3600);
[$bst,$bwhy]=qris_cb_checkout_bind($db,'midtrans','A58-BIND-A5',$pid,$pel,$base,$amt,'IDR','A58-MERCH');
$lid=mkLogRaw($db,'A5',$amt,time(),null,'A58-BIND-A5');
$rm=qris_rematch_log($db,$lid,'a58-harness');
ck('A5 notif kosong + binding checkout immutable persis settle sah',
  $bst==='bound' && !empty($rm['applied']) && profSt($db,$pid)==='PAID' && masuk($db,'A5')===1,
  "bind=$bst ".json_encode($rm));
// A6 binding target lain tidak menyelamatkan
$pel=999999846;mkPel($db,$pel);$base=988407;$kode=307;$amt=expNom($base,$kode);precheck($db,$amt,'A6');
$pid=mkCand($db,$T,$pel,'A6',$base,$kode,-3600,-3600);
$lid=mkLogRaw($db,'A6',$amt,time(),null,'A58-BIND-A5');
$rm=qris_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
ck('A6 binding target lain: notif kosong tetap karantina nol kredit',
  empty($rm['applied']) && profSt($db,$pid)==='UNPAID' && masuk($db,'A6')===0,
  json_encode($rm)." note=".$lg['apply_note']);

// R1 alloc-lahir nyata lewat alokator (deny meta disegarkan sesaat, dipulihkan persis)
$pel=999999847;mkPel($db,$pel);$base=988408;
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A58-R1','A58-NONE',$pel,'A58 Test','A58-Profile',$base,CURDATE(),$base,'UNPAID',NULL)");
$pidR1=(int)$db->insert_id;
$w=tsDb(time()-3600);
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A58 Test','INV-A58-R1','A58-REF-R1','UNPAID','$pel','A58-Profile',$base,'$w','Midtrans')");
$meta=q1($db,"SELECT synced_at FROM paylist_legacy_deny_meta WHERE id=1");
$metaOrig=$meta['synced_at']??null;
$allocOut=null;$allocErr='';
try{
 $db->query("UPDATE paylist_legacy_deny_meta SET synced_at=NOW() WHERE id=1");
 $allocOut=qris_alokasi_kode_unik($db,$pidR1);
}catch(Throwable $e){$allocErr=get_class($e).' '.$e->getMessage();}
finally{
 if($metaOrig!==null){$st=$db->prepare("UPDATE paylist_legacy_deny_meta SET synced_at=? WHERE id=1");$st->bind_param('s',$metaOrig);$st->execute();$st->close();}
}
$metaAfter=q1($db,"SELECT synced_at FROM paylist_legacy_deny_meta WHERE id=1");
$kodeR1=$allocOut['kode']??null;
$genR1=q1($db,"SELECT kind,kode_unik,expected_nominal,allocated_at FROM qris_allocation_generations WHERE proforma_id=$pidR1 ORDER BY id DESC LIMIT 1");
ck('R1 alloc-lahir nyata: alokator memberi kode + baris generasi alloc; deny meta dipulihkan persis',
  $kodeR1!==null && $genR1 && $genR1['kind']==='alloc' && (int)$genR1['kode_unik']===(int)$kodeR1
  && (int)$genR1['expected_nominal']===expNom($base,(int)$kodeR1)
  && ($metaAfter['synced_at']??null)===$metaOrig,
  "kode=".json_encode($kodeR1)." gen=".json_encode($genR1)." err=$allocErr metaOrig=$metaOrig metaAfter=".($metaAfter['synced_at']??'?'));
if($kodeR1!==null){
 $amtR1=expNom($base,(int)$kodeR1);
 $ev=time()+3;
 $lid=mkLogRaw($db,'R1',$amtR1,$ev,tsNt($ev));
 $rm=qris_rematch_log($db,$lid,'a58-harness');
 ck('R1 event sesudah alloc-lahir settle sah tepat sekali',
   !empty($rm['applied']) && profSt($db,$pidR1)==='PAID' && masuk($db,'R1')===1,
   json_encode($rm));
}

// R2 release + reissue nominal sama: event lama tidak retarget ke B
$pelA=999999848;$pelB=999999849;mkPel($db,$pelA);mkPel($db,$pelB);
$base=988409;$kode=309;$amt=expNom($base,$kode);precheck($db,$amt,'R2');
$pidA=mkCand($db,$T,$pelA,'R2A',$base,$kode,-7200,-7200);
// release seperti alokator: baris release + kode dilepas
qris_a57_record_generation($db,$pidA,$kode,$amt,'release');
$db->query("UPDATE proforma SET kode_unik=NULL WHERE id=$pidA");
// catatan: record_generation memakai NOW(); backdate baris release fixture ke T-3600
$db->query("UPDATE qris_allocation_generations SET allocated_at='".tsDb($T-3600)."' WHERE proforma_id=$pidA AND kind='release'");
$pidB=mkCand($db,$T,$pelB,'R2B',$base,$kode,-60,-60);
$lid=mkLogRaw($db,'R2',$amt,$T+7200,tsNt($T-1800));
$rm=qris_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
ck('R2 release/reissue nominal sama: event sebelum B lahir karantina, B nol kredit',
  empty($rm['applied']) && profSt($db,$pidB)==='UNPAID' && masuk($db,'R2B')===0,
  json_encode($rm)." note=".$lg['apply_note']);
$lid2=mkLogRaw($db,'R2X',$amt,$T+7200,null);
$rm2=qris_rematch_log($db,$lid2,'a58-harness');$lg2=logR($db,$lid2);
ck('R2b delayed first delivery tanpa notif_time ke B hasil reissue karantina',
  empty($rm2['applied']) && profSt($db,$pidB)==='UNPAID' && masuk($db,'R2B')===0
  && strpos((string)$lg2['apply_note'],'notif_time kosong')!==false,
  json_encode($rm2)." note=".$lg2['apply_note']);

// ===== Callback =====
function cbOpts($over=[]){return array_merge([
 'currency'=>'IDR','currency_present'=>true,'currency_required'=>true,
 'merchant_ok'=>true,'merchant_account'=>'A58-MERCH','payment_type'=>'bank_transfer',
 'paid_at_ts'=>time(),'metode'=>'Midtrans'],$over);}
// C1 tanpa binding checkout
$pel=999999850;mkPel($db,$pel);$base=988410;$kode=310;
$pid=mkCand($db,$T,$pel,'C1',$base,$kode,-3600,-3600);
$res=qris_cb_settle($db,'midtrans','INV-A58-C1',$base,cbOpts());
ck('C1 callback tanpa binding checkout karantina nol kredit',
  $res['outcome']==='quarantined' && profSt($db,$pid)==='UNPAID' && masuk($db,'C1')===0,
  json_encode($res));
// C2 binding checkout, +10000 karantina lalu persis settle + duplikat
$pel=999999851;mkPel($db,$pel);$base=988411;$kode=311;
$pid=mkCand($db,$T,$pel,'C2',$base,$kode,-3600,-3600);
[$bst]=qris_cb_checkout_bind($db,'midtrans','INV-A58-C2',$pid,$pel,$base,$base,'IDR','A58-MERCH');
$res=qris_cb_settle($db,'midtrans','INV-A58-C2',$base+10000,cbOpts());
ck('C2 nominal +10000 dari binding karantina nol kredit',
  $bst==='bound' && $res['outcome']==='quarantined' && profSt($db,$pid)==='UNPAID' && masuk($db,'C2')===0,
  json_encode($res));
$res=qris_cb_settle($db,'midtrans','INV-A58-C2',$base,cbOpts());
ck('C2 nominal persis binding settle tepat sekali',
  $res['outcome']==='settled' && profSt($db,$pid)==='PAID' && masuk($db,'C2')===1 && masa($db,$pel)===30,
  json_encode($res));
$res=qris_cb_settle($db,'midtrans','INV-A58-C2',$base,cbOpts());
ck('C2 duplikat persis idempoten tanpa kredit kedua',
  in_array($res['outcome'],['duplicate','quarantined'],true) && masuk($db,'C2')===1 && masa($db,$pel)===30,
  json_encode($res));
// C3 +1, mata uang, merchant, akun kosong
$pel=999999852;mkPel($db,$pel);$base=988412;$kode=312;
$pid=mkCand($db,$T,$pel,'C3',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A58-C3',$pid,$pel,$base,$base,'IDR','A58-MERCH');
$r1=qris_cb_settle($db,'midtrans','INV-A58-C3',$base+1,cbOpts());
$r2=qris_cb_settle($db,'midtrans','INV-A58-C3',$base,cbOpts(['currency'=>'USD']));
$r3=qris_cb_settle($db,'midtrans','INV-A58-C3',$base,cbOpts(['currency_present'=>false]));
$r4=qris_cb_settle($db,'midtrans','INV-A58-C3',$base,cbOpts(['merchant_ok'=>false]));
$r5=qris_cb_settle($db,'midtrans','INV-A58-C3',$base,cbOpts(['merchant_account'=>'']));
$r6=qris_cb_settle($db,'midtrans','INV-A58-C3',$base,cbOpts(['merchant_account'=>'MERCH-LAIN']));
ck('C3 +1/USD/currency hilang/merchant beda/akun kosong/akun beda semua karantina nol kredit',
  $r1['outcome']==='quarantined'&&$r2['outcome']==='quarantined'&&$r3['outcome']==='quarantined'
  &&$r4['outcome']==='quarantined'&&$r5['outcome']==='quarantined'&&$r6['outcome']==='quarantined'
  && profSt($db,$pid)==='UNPAID' && masuk($db,'C3')===0,
  json_encode([$r1['reason'],$r2['reason'],$r3['reason'],$r4['reason'],$r5['reason'],$r6['reason']]));
$res=qris_cb_settle($db,'midtrans','INV-A58-C3',$base,cbOpts());
ck('C3 callback benar sesudah karantina settle tepat sekali',
  $res['outcome']==='settled' && masuk($db,'C3')===1, json_encode($res));
// C4 referensi berubah
$pel=999999853;mkPel($db,$pel);$base=988413;$kode=313;
$pid=mkCand($db,$T,$pel,'C4',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','A58-REF-ASLI-C4',$pid,$pel,$base,$base,'IDR','A58-MERCH');
// payment.midtransReff fixture = A58-REF-C4 (referensi berubah menunjuk tagihan sama)
$res=qris_cb_settle($db,'midtrans','A58-REF-C4',$base,cbOpts());
ck('C4 referensi provider berubah tanpa binding checkout karantina nol kredit',
  $res['outcome']==='quarantined' && profSt($db,$pid)==='UNPAID' && masuk($db,'C4')===0,
  json_encode($res));
// C5 uang sama tertunda >600 dtk lintas kanal
$pel=999999854;mkPel($db,$pel);$base=988414;$kode=314;
$pid=mkCand($db,$T,$pel,'C5',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A58-C5',$pid,$pel,$base,$base,'IDR','A58-MERCH');
$db->query("UPDATE qris_callback_allocations SET created_at='".tsDb(time()-10800)."' WHERE provider_ref='INV-A58-C5'");
// klaim jalur lain atas dasar, umur 7200 dtk, milik proforma lain (fixture 999999998 bukan target)
$claimTs=time()-7200;
$key=qris_spent_claim_key(qris_spent_account(),$base);
$fp=hash('sha256','a58-fixture-claim-'.$base);
$st=$db->prepare("INSERT INTO qris_spent_claims (account,claim_key,amount,log_id,proforma_id,fingerprint_hash,receipt_ref,claim_kind,evidence_key_hash,created_at) VALUES (?,?,?,0,999999998,?,NULL,'amount',NULL,?)");
$acct=qris_spent_account();$created=tsDb($claimTs);
$st->bind_param('ssiss',$acct,$key,$base,$fp,$created);$st->execute();$st->close();
$res=qris_cb_settle($db,'midtrans','INV-A58-C5',$base,cbOpts(['paid_at_ts'=>$claimTs-60]));
ck('C5 uang sama tertunda >600dtk (paid_at sebelum klaim lama) karantina nol kredit',
  $res['outcome']==='quarantined' && profSt($db,$pid)==='UNPAID' && masuk($db,'C5')===0,
  json_encode($res));
$res=qris_cb_settle($db,'midtrans','INV-A58-C5',$base,cbOpts(['paid_at_ts'=>time()]));
ck('C5b uang berbeda terbukti paid_at sesudah klaim lama settle tepat sekali',
  $res['outcome']==='settled' && profSt($db,$pid)==='PAID' && masuk($db,'C5')===1,
  json_encode($res));
// C6 gross-up QRIS persis
$pel=999999855;mkPel($db,$pel);$base=988415;$kode=315;
$pid=mkCand($db,$T,$pel,'C6',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A58-C6',$pid,$pel,$base,$base,'IDR','A58-MERCH');
$gross=(int)ceil($base/0.993);
$r1=qris_cb_settle($db,'midtrans','INV-A58-C6',$gross+1,cbOpts(['payment_type'=>'qris']));
$res=qris_cb_settle($db,'midtrans','INV-A58-C6',$gross,cbOpts(['payment_type'=>'qris']));
ck('C6 gross-up QRIS +1 karantina, persis ceil(dasar/0,993) settle',
  $r1['outcome']==='quarantined' && $res['outcome']==='settled' && masuk($db,'C6')===1,
  "gross=$gross ".json_encode($res));
// C7 EXPIRED: perilaku staging saat ini (kebijakan pending owner, bukan keputusan baru)
$pel=999999856;mkPel($db,$pel);$base=988416;$kode=316;
$pid=mkCand($db,$T,$pel,'C7',$base,$kode,-3600,-3600,'EXPIRED');
$db->query("UPDATE proforma SET expired_at='".gmdate('Y-m-d H:i:s',time()-3600)."' WHERE id=$pid");
qris_cb_checkout_bind($db,'midtrans','INV-A58-C7',$pid,$pel,$base,$base,'IDR','A58-MERCH');
$res=qris_cb_settle($db,'midtrans','INV-A58-C7',$base,cbOpts());
ck('C7 EXPIRED eligible D36 perilaku staging saat ini settle (kebijakan tetap pending owner)',
  $res['outcome']==='settled' && masuk($db,'C7')===1, json_encode($res));

$out1=qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")+qn($db,"SELECT COUNT(*) n FROM qris_alert_outbox");
$snap918b=qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
echo "STATE akhir outbox+alert=$out1 (awal $out0) 918=$snap918b\n";
ck('akhir 918/919/920 utuh',$snap918b===3);
clean($db);
$sisa=qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A58-%'")
     +qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A58-LOG%'")
     +qn($db,"SELECT COUNT(*) n FROM qris_callback_allocations WHERE provider_ref LIKE 'A58-%' OR provider_ref LIKE 'INV-A58-%'")
     +qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan BETWEEN 999999840 AND 999999869");
$gen1=qn($db,"SELECT COUNT(*) n FROM qris_allocation_generations");
ck('fixture bersih, ledger generasi kembali awal', $sisa===0 && $gen1===$gen0, "sisa=$sisa ledger $gen0->$gen1");
echo "HASIL deV2 $pass PASS $fail FAIL\n";
exit($fail?1:0);
