<?php
// Harness Audit59 Pekerja A deV2 staging: Midtrans otoritatif +
// temporal. Fixture A59 sintetis, mock Status API loopback kunci
// sandbox fixture, tanpa kredensial produksi/kirim live,
// 918/919/920 lestari, antrean lama tidak di-flush.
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
$RUN=preg_replace('/[^A-Za-z0-9]/','',getenv('A59_RUN')?:'R1');
function tsDb($t){return gmdate('Y-m-d H:i:s',$t);}
function tsNt($t){return (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d H:i:s');}
function tryQ($db,$s){try{$db->query($s);}catch(Throwable $e){}}
function clean($db){
 $pids=[];$r=$db->query("SELECT id FROM proforma WHERE idtrx LIKE 'PRO-A59-%'");while($x=$r->fetch_assoc())$pids[]=(int)$x['id'];
 $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
 if($pids){
  tryQ($db,"DELETE FROM qris_allocation_generations WHERE proforma_id IN (".$in($pids).")");
  tryQ($db,"DELETE FROM qris_callback_allocations WHERE target_id IN (".$in($pids).")");
  tryQ($db,"DELETE FROM qris_spent_claims WHERE proforma_id IN (".$in($pids).")");
 }
 tryQ($db,"DELETE FROM qris_callback_allocations WHERE provider_ref LIKE 'A59-%' OR provider_ref LIKE 'INV-A59-%'");
 $ids=[];$r=$db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A59-LOG%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 if($ids){$il=$in($ids);foreach(['qris_spent_claims','qris_event_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox','qris_legacy_quarantine_claims'] as $t)tryQ($db,"DELETE FROM $t WHERE log_id IN ($il)");}
 tryQ($db,"DELETE FROM qris_spent_claims WHERE proforma_id=999999998 AND claim_kind='amount'");
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A59-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-A59-%'");
 $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A59-%'");
 $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A59-LOG%'");
 $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan BETWEEN 999999870 AND 999999899");
 $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 999999870 AND 999999899");
}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A59 Test','A59-Profile','','','a59-".substr((string)$id,-3)."',100000,CURDATE(),'a59-fixture',0,'UNPAID',0,'A59-NONE','0',NULL)");}
function mkCand($db,$T,$pel,$suf,$base,$kode,$birthOff,$genOff,$status='UNPAID'){
 $tgl=gmdate('Y-m-d',$T);
 $proIdtrx='PRO-A59-'.$GLOBALS['RUN'].'-'.$suf;
 $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('$proIdtrx','A59-NONE',$pel,'A59 Test','A59-Profile',$base,'$tgl',$base,'$status',$kode)");
 $pid=(int)$db->insert_id;
 if($birthOff!==null){
  $w=tsDb($T+$birthOff);
  $invIdtrx='INV-A59-'.$GLOBALS['RUN'].'-'.$suf; $midRef='A59-REF-'.$GLOBALS['RUN'].'-'.$suf;
  $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A59 Test','$invIdtrx','$midRef','$status','$pel','A59-Profile',$base,'$w','Midtrans')");
 }
 if($genOff!==null){
  $amt=expNom($base,$kode);$g=tsDb($T+$genOff);
  $db->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$g')");
 }
 return $pid;}
function mkLogRaw($db,$suf,$amt,$recvTs,$ntRaw,$receiptRef=null){
 $text=$db->real_escape_string('Rp '.number_format($amt,0,',','.').' di Intermedia Network Solution. A59'.$suf);
 $recv=tsDb($recvTs);
 $ntSql=$ntRaw===null?"''":"'".$db->real_escape_string($ntRaw)."'";
 $refSql=$receiptRef===null?'NULL':"'".$db->real_escape_string($receiptRef)."'";
 $dedupe='A59-LOG'.$GLOBALS['RUN'].$suf;
 $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,receipt_ref,dedupe_key,match_status,payload_json) VALUES ('A59','com.gojek.gopaymerchant',$amt,'Pembayaran QRIS statis diterima','$text',$ntSql,'$recv',$refSql,'$dedupe','logged','{}')");
 return (int)$db->insert_id;}
function profSt($db,$id){$r=q1($db,"SELECT status FROM proforma WHERE id=$id");return $r['status']??'?';}
function logR($db,$id){return q1($db,"SELECT match_status,matched_id_proforma,applied_at,apply_note FROM qris_notif_log WHERE id=$id");}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A59-".$GLOBALS['RUN']."-$suf'");}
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
$cb0=qn($db,"SELECT COUNT(*) n FROM qris_callback_allocations");
$gen0=qn($db,"SELECT COUNT(*) n FROM qris_allocation_generations");
echo "STATE awal outbox+alert=$out0 918=$snap918 cb_alloc=$cb0 ledger=$gen0\n";
ck('awal 918/919/920 utuh',$snap918===3);

// mock Status API + handler app server (env otoritatif) + tanpa env
$mockKey='A59-SANDBOX-FIXTURE-KEY';
$pidsSrv=[];
$pidsSrv[]=(int)shell_exec('A59_MOCK_KEY='.escapeshellarg($mockKey).' nohup php -S 127.0.0.1:18059 /tmp/a59-mock-router.php >/tmp/a59-mock.log 2>&1 & echo $!');
$pidsSrv[]=(int)shell_exec('PAYLIST_MIDTRANS_STATUS_API_BASE=http://127.0.0.1:18059 PAYLIST_MIDTRANS_STATUS_API_KEY='.escapeshellarg($mockKey).' nohup php -S 127.0.0.1:18060 -t /var/www/html >/tmp/a59-app.log 2>&1 & echo $!');
$pidsSrv[]=(int)shell_exec('PAYLIST_MIDTRANS_STATUS_API_BASE= PAYLIST_MIDTRANS_STATUS_API_KEY= nohup php -S 127.0.0.1:18061 -t /var/www/html >/tmp/a59-app2.log 2>&1 & echo $!');
register_shutdown_function(function()use($pidsSrv){foreach($pidsSrv as $p)if($p>0)shell_exec('kill '.(int)$p.' 2>/dev/null');});
usleep(900000);
$midRow=$db->query("SELECT serverKey,idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
function mockSet($order,array $cfg){file_put_contents('/tmp/a59-mock-scenario.json',json_encode([$order=>$cfg]));}
function httpPost($url,$json){
 $ch=curl_init($url);
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$json,
  CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>['Content-Type: application/json']]);
 $resp=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 return [$code,trim((string)$resp)];
}
function midCb($midRow,$order,$gross,$over=[],$port=18060){
 $grossStr=number_format((float)$gross,2,'.','');
 $payload=array_merge(['order_id'=>$order,'transaction_status'=>'settlement','payment_type'=>'bank_transfer',
  'gross_amount'=>$grossStr,'status_code'=>'200','fraud_status'=>'accept','currency'=>'IDR',
  'merchant_id'=>$midRow['idMerchant'],'settlement_time'=>date('Y-m-d H:i:s')],$over);
 if(!isset($over['signature_key']))
  $payload['signature_key']=hash('sha512',$order.(string)$payload['status_code'].$grossStr.$midRow['serverKey']);
 return httpPost("http://127.0.0.1:$port/payment/status-handler.php",json_encode($payload));
}
function mockCfg($midRow,$gross,$over=[]){
 return array_merge(['gross_amount'=>number_format((float)$gross,2,'.',''),
  'merchant_id'=>$midRow['idMerchant'],'settlement_time'=>date('Y-m-d H:i:s')],$over);
}
function plantClaim($db,$amount,$claimTs){
 $key=qris_spent_claim_key(qris_spent_account(),$amount);
 $fp=hash('sha256','a59-fixture-claim-'.$amount);
 $st=$db->prepare("INSERT INTO qris_spent_claims (account,claim_key,amount,log_id,proforma_id,fingerprint_hash,receipt_ref,claim_kind,evidence_key_hash,created_at) VALUES (?,?,?,0,999999998,?,NULL,'amount',NULL,?)");
 $acct=qris_spent_account();$created=tsDb($claimTs);
 $st->bind_param('ssiss',$acct,$key,$amount,$fp,$created);$st->execute();$st->close();
}

// T1 receipt_ref teks = order binding, notif kosong: pengecualian mati
$pel=999999870;mkPel($db,$pel);$base=989501;$kode=401;$amt=expNom($base,$kode);precheck($db,$amt,'T1');
$pid=mkCand($db,$T,$pel,'T1',$base,$kode,-3600,-3600);
[$bst]=qris_cb_checkout_bind($db,'midtrans','A59-BIND-'.$RUN.'-T1',$pid,$pel,$base,$amt,'IDR','A59-MERCH');
$lid=mkLogRaw($db,'T1',$amt,time(),null,'A59-BIND-'.$RUN.'-T1');
$rm=qris_rematch_log($db,$lid,'a59-harness');$lg=logR($db,$lid);
ck('T1 receipt_ref teks notifikasi = order binding TIDAK mengotorisasi pengecualian checkout: karantina nol kredit',
  $bst==='bound' && empty($rm['applied']) && $lg['match_status']==='logged' && profSt($db,$pid)==='UNPAID' && masuk($db,'T1')===0
  && strpos((string)$lg['apply_note'],'notif_time kosong')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
$f=qris_force_match($db,$lid,'a59-harness','bukti a59 989501401',$pid,'lainnya');
ck('T2 manual release force-match berbukti settle tepat sekali',
  !empty($f['applied']) && profSt($db,$pid)==='PAID' && masuk($db,'T1')===1 && masa($db,$pel)===30,
  json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
$f2=qris_force_match($db,$lid,'a59-harness','bukti a59 989501401',$pid,'lainnya');
ck('T2b manual release ulang bukti sama: tanpa kredit kedua (exact-once)',
  masuk($db,'T1')===1 && masa($db,$pel)===30,
  json_encode(['applied'=>$f2['applied']??null,'note'=>$f2['note']??'']));

// T3 SLA antrean karantina sintetis + visibilitas durable
$dur=[];$qIds=[];
for($i=0;$i<12;$i++){
 $pel=999999871+$i;mkPel($db,$pel);$base=989600+$i*10;$kode=450+$i;$amt=expNom($base,$kode);
 $pidQ=mkCand($db,$T,$pel,'Q'.$i,$base,$kode,-3600,-3600);
 $lidQ=mkLogRaw($db,'Q'.$i,$amt,time(),null);
 $t0=microtime(true);
 $rmQ=qris_rematch_log($db,$lidQ,'a59-harness');
 $lgQ=logR($db,$lidQ);
 $dur[]=(microtime(true)-$t0)*1000;
 $qIds[]=$lidQ;
 if(!empty($rmQ['applied'])||$lgQ['match_status']!=='logged')echo "Q$i BUKAN karantina: ".json_encode($rmQ)."\n";
}
sort($dur);$p50=$dur[intdiv(count($dur),2)];$mx=max($dur);
$qVisible=qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (".implode(',',$qIds).") AND match_status='logged' AND applied_at IS NULL AND apply_note LIKE '%notif_time kosong%'");
echo sprintf("SLA-SINTETIS deV2 n=12 p50=%.1fms max=%.1fms visible=%d/12\n",$p50,$mx,$qVisible);
ck('T3 antrean karantina temporal sintetis 12/12 terlihat durable (logged+alasan), SLA terukur',
  $qVisible===12 && $mx<5000, sprintf('p50=%.1fms max=%.1fms',$p50,$mx));
// visibilitas dari koneksi/proses baru
file_put_contents('/tmp/a59-queue-probe.php',"<?php require '/var/www/html/db_config.php'; \$r=\$conn->query(\"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (".implode(',',$qIds).") AND match_status='logged' AND applied_at IS NULL\"); echo \$r->fetch_assoc()['n'];");
$probeOut=trim((string)shell_exec('php /tmp/a59-queue-probe.php 2>&1'));
ck('T3b karantina terlihat dari proses/koneksi baru (durable, bukan memori proses)',
  $probeOut==='12',"probe=$probeOut");

// T4 provenance timestamp tepercaya (unit parser)
$evT=time()-3600;
[$tsNaive]=qris_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>tsNt($evT)]);
[$tsOff]=qris_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>(new DateTimeImmutable('@'.$evT))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d\TH:i:s+07:00')]);
[$tsZ]=qris_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>gmdate('Y-m-d\TH:i:s\Z',$evT)]);
[$tsEmpty,$whyEmpty]=qris_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>'']);
[$tsFuture]=qris_a58_event_ts(['received_at'=>tsDb(time()-7200),'notif_time'=>tsNt(time())]);
[$tsInvalid]=qris_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>'kemarin']);
ck('T4 provenance: naif WIB=+07:00=Z instant sama; kosong/masa depan/invalid tak tepercaya',
  $tsNaive===$evT && $tsOff===$evT && $tsZ===$evT && $tsEmpty===null && $tsFuture===null && $tsInvalid===null,
  "naive=$tsNaive off=$tsOff z=$tsZ ev=$evT");

// ===== Callback langsung =====
function cbOpts($over=[]){return array_merge([
 'currency'=>'IDR','currency_present'=>true,'currency_required'=>true,
 'merchant_ok'=>true,'merchant_account'=>'A59-MERCH','payment_type'=>'bank_transfer',
 'metode'=>'Midtrans'],$over);}
// C1 gross-up payment_type qris ditolak, persis settle, duplikat paid_at lebih lambat
$pel=999999884;mkPel($db,$pel);$base=989502;$kode=402;
$pid=mkCand($db,$T,$pel,'C1',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-C1',$pid,$pel,$base,$base,'IDR','A59-MERCH');
$grossUp=(int)ceil($base/0.993);
$r1=qris_cb_settle($db,'midtrans','INV-A59-'.$RUN.'-C1',$grossUp,cbOpts(['payment_type'=>'qris','paid_at_ts'=>time()+86400]));
$res=qris_cb_settle($db,'midtrans','INV-A59-'.$RUN.'-C1',$base,cbOpts(['payment_type'=>'qris']));
ck('C1 gross-up fee via payment_type tak bertanda tangan karantina; nominal persis binding settle',
  $r1['outcome']==='quarantined' && $res['outcome']==='settled' && masuk($db,'C1')===1,
  "grossUp=$grossUp ".json_encode([$r1['reason'],$res['outcome']]));
$res=qris_cb_settle($db,'midtrans','INV-A59-'.$RUN.'-C1',$base,cbOpts(['paid_at_ts'=>time()+86400,'authoritative_verified'=>true,'authoritative_paid_at_ts'=>time()+86400]));
ck('C1b pembayaran sama timestamp lebih lambat: tanpa kredit kedua',
  in_array($res['outcome'],['duplicate','quarantined'],true) && masuk($db,'C1')===1 && masa($db,$pel)===30,
  json_encode($res));
// C2 namespace provider/akun
$pel=999999885;mkPel($db,$pel);$base=989503;$kode=403;
$pid=mkCand($db,$T,$pel,'C2',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'tripay','INV-A59-'.$RUN.'-C2',$pid,$pel,$base,$base,'IDR','A59-MERCH');
$res=qris_cb_settle($db,'midtrans','INV-A59-'.$RUN.'-C2',$base,cbOpts());
[$bst2,$bwhy2]=qris_cb_checkout_bind($db,'tripay','INV-A59-'.$RUN.'-C2',$pid,$pel,$base,$base,'IDR','MERCH-LAIN');
ck('C2 tabrakan namespace: binding provider lain tidak mengotorisasi Midtrans; akun beda conflict',
  $res['outcome']==='quarantined' && profSt($db,$pid)==='UNPAID' && masuk($db,'C2')===0 && $bst2==='conflict',
  json_encode([$res['reason'],$bst2,$bwhy2]));
// C3 klaim lintas kanal + paid_at payload sesudah klaim, tanpa otoritatif
$pel=999999886;mkPel($db,$pel);$base=989504;$kode=404;
$pid=mkCand($db,$T,$pel,'C3',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-C3',$pid,$pel,$base,$base,'IDR','A59-MERCH');
plantClaim($db,$base,time()+7200);
$res=qris_cb_settle($db,'midtrans','INV-A59-'.$RUN.'-C3',$base,cbOpts(['paid_at_ts'=>time()+10800]));
ck('C3 paid_at payload tak bertanda tangan sesudah klaim TIDAK melewati klaim lintas kanal',
  $res['outcome']==='quarantined' && profSt($db,$pid)==='UNPAID' && masuk($db,'C3')===0,
  json_encode($res));
// C4 klaim lama + paid_at otoritatif sesudah klaim
$pel=999999887;mkPel($db,$pel);$base=989505;$kode=405;
$pid=mkCand($db,$T,$pel,'C4',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-C4',$pid,$pel,$base,$base,'IDR','A59-MERCH');
plantClaim($db,$base,time()-7200);
$res=qris_cb_settle($db,'midtrans','INV-A59-'.$RUN.'-C4',$base,cbOpts(['authoritative_verified'=>true,'authoritative_paid_at_ts'=>time()]));
ck('C4 paid_at otoritatif sesudah klaim lama: uang berbeda settle tepat sekali',
  $res['outcome']==='settled' && masuk($db,'C4')===1,json_encode($res));
// C5 klaim sesudah pembayaran + paid_at otoritatif sebelum klaim
$pel=999999888;mkPel($db,$pel);$base=989506;$kode=406;
$pid=mkCand($db,$T,$pel,'C5',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-C5',$pid,$pel,$base,$base,'IDR','A59-MERCH');
plantClaim($db,$base,time()+7200);
$res=qris_cb_settle($db,'midtrans','INV-A59-'.$RUN.'-C5',$base,cbOpts(['authoritative_verified'=>true,'authoritative_paid_at_ts'=>time()]));
ck('C5 paid_at otoritatif sebelum klaim: dugaan uang sama karantina nol kredit',
  $res['outcome']==='quarantined' && profSt($db,$pid)==='UNPAID' && masuk($db,'C5')===0,
  json_encode($res));

// ===== Handler E2E + mock otoritatif =====
// H1 tamper status: settlement diklaim, status_code 201 bertanda tangan valid
$pel=999999889;mkPel($db,$pel);$base=989507;$kode=407;
$pid=mkCand($db,$T,$pel,'H1',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-H1',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
mockSet('INV-A59-'.$RUN.'-H1',mockCfg($midRow,$base));
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H1',$base,['status_code'=>'201']);
ck('H1 field status diubah (settlement, status_code 201) signature tetap valid: ditolak 403 nol kredit',
  $code===403 && profSt($db,$pid)==='UNPAID' && masuk($db,'H1')===0,"http=$code resp=$resp");
// H2 tamper currency: callback IDR, otoritatif USD
$pel=999999890;mkPel($db,$pel);$base=989508;$kode=408;
$pid=mkCand($db,$T,$pel,'H2',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-H2',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
mockSet('INV-A59-'.$RUN.'-H2',mockCfg($midRow,$base,['currency'=>'USD']));
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H2',$base);
ck('H2 currency callback IDR tetapi otoritatif USD: karantina nol kredit',
  profSt($db,$pid)==='UNPAID' && masuk($db,'H2')===0 && strpos($resp,'quarantined')!==false,
  "http=$code resp=$resp");
// H3 tamper status: callback settlement, otoritatif pending
$pel=999999891;mkPel($db,$pel);$base=989509;$kode=409;
$pid=mkCand($db,$T,$pel,'H3',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-H3',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
mockSet('INV-A59-'.$RUN.'-H3',mockCfg($midRow,$base,['transaction_status'=>'pending','status_code'=>'201']));
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H3',$base);
ck('H3 status callback settlement tetapi otoritatif pending: karantina nol kredit',
  profSt($db,$pid)==='UNPAID' && masuk($db,'H3')===0 && strpos($resp,'quarantined')!==false,
  "http=$code resp=$resp");
// H4 tamper paid_at lebih lambat, otoritatif sebelum klaim
$pel=999999892;mkPel($db,$pel);$base=989510;$kode=410;
$pid=mkCand($db,$T,$pel,'H4',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-H4',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
plantClaim($db,$base,time()+7200);
mockSet('INV-A59-'.$RUN.'-H4',mockCfg($midRow,$base));
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H4',$base,['settlement_time'=>date('Y-m-d H:i:s',time()+10800)]);
ck('H4 paid_at callback diubah lebih lambat signature valid, otoritatif sebelum klaim: karantina nol kredit',
  profSt($db,$pid)==='UNPAID' && masuk($db,'H4')===0 && strpos($resp,'quarantined')!==false,
  "http=$code resp=$resp");
// H5 otoritatif sesudah klaim lama settle + duplikat timestamp lambat
$pel=999999893;mkPel($db,$pel);$base=989511;$kode=411;
$pid=mkCand($db,$T,$pel,'H5',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-H5',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
plantClaim($db,$base,time()-7200);
mockSet('INV-A59-'.$RUN.'-H5',mockCfg($midRow,$base));
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H5',$base);
$authLog=trim((string)@file_get_contents('/tmp/a59-mock-last-auth.txt'));
ck('H5 Status API terautentikasi cocok + paid_at otoritatif sesudah klaim: settle tepat sekali',
  profSt($db,$pid)==='PAID' && masuk($db,'H5')===1 && $authLog==='AUTH-OK',
  "http=$code resp=$resp mockauth=$authLog");
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H5',$base,['settlement_time'=>date('Y-m-d H:i:s',time()+86400)]);
ck('H5b callback sama paid_at lebih lambat: tanpa kredit kedua',
  masuk($db,'H5')===1 && masa($db,$pel)===30,"http=$code resp=$resp");
// H6 capture fraud accept diklaim, otoritatif challenge
$pel=999999894;mkPel($db,$pel);$base=989512;$kode=412;
$pid=mkCand($db,$T,$pel,'H6',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-H6',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
mockSet('INV-A59-'.$RUN.'-H6',mockCfg($midRow,$base,['transaction_status'=>'capture','fraud_status'=>'challenge','payment_type'=>'credit_card']));
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H6',$base,['transaction_status'=>'capture','fraud_status'=>'accept','payment_type'=>'credit_card']);
ck('H6 fraud_status diubah accept, otoritatif capture-challenge: karantina nol kredit',
  profSt($db,$pid)==='UNPAID' && masuk($db,'H6')===0 && strpos($resp,'quarantined')!==false,
  "http=$code resp=$resp");
// H6b capture tanpa sumber otoritatif terkonfigurasi
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H6',$base,['transaction_status'=>'capture','fraud_status'=>'accept','payment_type'=>'credit_card'],18061);
ck('H6b capture tanpa verifikasi otoritatif terkonfigurasi: karantina nol kredit',
  profSt($db,$pid)==='UNPAID' && masuk($db,'H6')===0 && strpos($resp,'quarantined')!==false,
  "http=$code resp=$resp");
// H7 settlement tanpa sumber otoritatif, tanpa tabrakan klaim: inti bertanda tangan
$pel=999999895;mkPel($db,$pel);$base=989513;$kode=413;
$pid=mkCand($db,$T,$pel,'H7',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-H7',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H7',$base,[],18061);
ck('H7 settlement tanpa sumber otoritatif + tanpa tabrakan: settle inti bertanda tangan+binding (residual tercatat)',
  profSt($db,$pid)==='PAID' && masuk($db,'H7')===1,"http=$code resp=$resp");
// H8 payment_type callback beda otoritatif
$pel=999999896;mkPel($db,$pel);$base=989514;$kode=414;
$pid=mkCand($db,$T,$pel,'H8',$base,$kode,-3600,-3600);
qris_cb_checkout_bind($db,'midtrans','INV-A59-'.$RUN.'-H8',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
mockSet('INV-A59-'.$RUN.'-H8',mockCfg($midRow,$base,['payment_type'=>'qris']));
[$code,$resp]=midCb($midRow,'INV-A59-'.$RUN.'-H8',$base,['payment_type'=>'bank_transfer']);
ck('H8 payment_type callback beda otoritatif: karantina nol kredit',
  profSt($db,$pid)==='UNPAID' && masuk($db,'H8')===0 && strpos($resp,'quarantined')!==false,
  "http=$code resp=$resp");

$out1=qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")+qn($db,"SELECT COUNT(*) n FROM qris_alert_outbox");
$snap918b=qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
echo "STATE akhir outbox+alert=$out1 (awal $out0) 918=$snap918b\n";
ck('akhir 918/919/920 utuh',$snap918b===3);
clean($db);
$sisa=qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A59-%'")
     +qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A59-LOG%'")
     +qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan BETWEEN 999999870 AND 999999899");
$cb1=qn($db,"SELECT COUNT(*) n FROM qris_callback_allocations");
$gen1=qn($db,"SELECT COUNT(*) n FROM qris_allocation_generations");
ck('fixture non-append-only bersih; residue binding/generasi append-only terhitung',
  $sisa===0,"sisa=$sisa cb_alloc $cb0->$cb1 ledger $gen0->$gen1");
echo "HASIL deV2 $pass PASS $fail FAIL\n";
exit($fail?1:0);
