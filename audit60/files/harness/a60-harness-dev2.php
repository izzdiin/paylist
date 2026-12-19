<?php
// Harness Audit60 Pekerja A deV2 staging: Midtrans otoritatif wajib,
// retry durable, EXPIRED, containment B preflight. Fixture A60
// sintetis, mock loopback mode uji eksplisit, tanpa kredensial
// produksi/kirim live, 918/919/920 lestari.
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
$RUN=preg_replace('/[^A-Za-z0-9]/','',getenv('A60_RUN')?:'R1');
function tsDb($t){return gmdate('Y-m-d H:i:s',$t);}
function tsNt($t){return (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d H:i:s');}
function tryQ($db,$s){try{$db->query($s);}catch(Throwable $e){}}
function clean($db){
 $pids=[];$r=$db->query("SELECT id FROM proforma WHERE idtrx LIKE 'PRO-A60-%'");while($x=$r->fetch_assoc())$pids[]=(int)$x['id'];
 $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
 if($pids){
  tryQ($db,"DELETE FROM qris_allocation_generations WHERE proforma_id IN (".$in($pids).")");
  tryQ($db,"DELETE FROM qris_callback_allocations WHERE target_id IN (".$in($pids).")");
  tryQ($db,"DELETE FROM qris_spent_claims WHERE proforma_id IN (".$in($pids).")");
 }
 tryQ($db,"DELETE FROM qris_callback_allocations WHERE provider_ref LIKE 'A60-%' OR provider_ref LIKE 'INV-A60-%'");
 tryQ($db,"DELETE FROM qris_callback_retry_queue WHERE provider_ref LIKE 'A60-%' OR provider_ref LIKE 'INV-A60-%'");
 $ids=[];$r=$db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A60-LOG%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 if($ids){$il=$in($ids);foreach(['qris_spent_claims','qris_event_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox','qris_legacy_quarantine_claims'] as $t)tryQ($db,"DELETE FROM $t WHERE log_id IN ($il)");}
 tryQ($db,"DELETE FROM qris_spent_claims WHERE proforma_id=999999998 AND claim_kind='amount'");
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A60-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-A60-%'");
 $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A60-%'");
 $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A60-LOG%'");
 $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan BETWEEN 999999900 AND 999999949");
 $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 999999900 AND 999999949");
}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A60 Test','A60-Profile','','','a60-".substr((string)$id,-3)."',100000,CURDATE(),'a60-fixture',0,'UNPAID',0,'A60-NONE','0',NULL)");}
function mkCand($db,$T,$pel,$suf,$base,$kode,$status='UNPAID'){
 $tgl=gmdate('Y-m-d',$T);
 $proIdtrx='PRO-A60-'.$GLOBALS['RUN'].'-'.$suf;
 $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('$proIdtrx','A60-NONE',$pel,'A60 Test','A60-Profile',$base,'$tgl',$base,'$status',$kode)");
 $pid=(int)$db->insert_id;
 $w=tsDb($T-3600);
 $invIdtrx='INV-A60-'.$GLOBALS['RUN'].'-'.$suf;
 $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A60 Test','$invIdtrx','$invIdtrx','$status','$pel','A60-Profile',$base,'$w','Midtrans')");
 $amt=expNom($base,$kode);$g=tsDb($T-3600);
 $db->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$g')");
 return $pid;}
function mkLog($db,$suf,$amt,$notifTs){
 $text=$db->real_escape_string('Rp '.number_format($amt,0,',','.').' di Intermedia Network Solution. A60'.$suf);
 $recv=tsDb(time()); $nt=tsNt($notifTs);
 $dedupe='A60-LOG'.$GLOBALS['RUN'].$suf;
 $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,receipt_ref,dedupe_key,match_status,payload_json) VALUES ('A60','com.gojek.gopaymerchant',$amt,'Pembayaran QRIS statis diterima','$text','$nt','$recv',NULL,'$dedupe','logged','{}')");
 return (int)$db->insert_id;}
function profSt($db,$id){$r=q1($db,"SELECT status FROM proforma WHERE id=$id");return $r['status']??'?';}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A60-".$GLOBALS['RUN']."-$suf'");}
function masa($db,$pel){$r=q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");return (int)($r['masa_aktif']??-1);}
function retryRow($db,$ref){return q1($db,"SELECT state,attempts,payload_json,last_reason FROM qris_callback_retry_queue WHERE provider_ref='".$db->real_escape_string($ref)."'");}
function allocRow($db,$ref){return q1($db,"SELECT state,reason,authoritative_txn_id FROM qris_callback_allocations WHERE provider_ref='".$db->real_escape_string($ref)."' ORDER BY updated_at DESC LIMIT 1");}
clean($db);
$snap918=qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
$cb0=qn($db,"SELECT COUNT(*) n FROM qris_callback_allocations");
$gen0=qn($db,"SELECT COUNT(*) n FROM qris_allocation_generations");
echo "STATE awal 918=$snap918 cb_alloc=$cb0 ledger=$gen0\n";
ck('awal 918/919/920 utuh',$snap918===3);

$mockKey='A60-SANDBOX-FIXTURE-KEY';
$pidsSrv=[];
$pidsSrv[]=(int)shell_exec('A60_MOCK_KEY='.escapeshellarg($mockKey).' PHP_CLI_SERVER_WORKERS=4 nohup php -S 127.0.0.1:18069 /tmp/a60-mock-router.php >/tmp/a60-mock.log 2>&1 & echo $!');
$envTest='PAYLIST_MIDTRANS_ENV=sandbox PAYLIST_MIDTRANS_TEST_MODE=1 PAYLIST_MIDTRANS_STATUS_API_BASE=http://127.0.0.1:18069 PAYLIST_MIDTRANS_SERVER_KEY='.escapeshellarg($mockKey).' PAYLIST_CB_RETRY_BACKOFF_BASE_SEC=0 ';
$pidsSrv[]=(int)shell_exec($envTest.'PHP_CLI_SERVER_WORKERS=4 nohup php -S 127.0.0.1:18070 -t /var/www/html >/tmp/a60-app.log 2>&1 & echo $!');
$pidsSrv[]=(int)shell_exec('PAYLIST_MIDTRANS_ENV= PAYLIST_MIDTRANS_TEST_MODE= PAYLIST_MIDTRANS_STATUS_API_BASE= PAYLIST_MIDTRANS_SERVER_KEY= PAYLIST_CB_RETRY_BACKOFF_BASE_SEC=0 PHP_CLI_SERVER_WORKERS=4 nohup php -S 127.0.0.1:18071 -t /var/www/html >/tmp/a60-app2.log 2>&1 & echo $!');
register_shutdown_function(function()use($pidsSrv){foreach($pidsSrv as $p)if($p>0)shell_exec('kill '.(int)$p.' 2>/dev/null');});
usleep(900000);
$midRow=$db->query("SELECT serverKey,idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
function mockSet($order,array $cfg){file_put_contents('/tmp/a60-mock-scenario.json',json_encode([$order=>$cfg]));}
function mockCfg($midRow,$gross,$over=[]){
 return array_merge(['gross_amount'=>number_format((float)$gross,2,'.',''),
  'merchant_id'=>$midRow['idMerchant'],'settlement_time'=>date('Y-m-d H:i:s'),
  'transaction_time'=>date('Y-m-d H:i:s')],$over);
}
function httpPost($url,$json){
 $ch=curl_init($url);
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$json,
  CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>['Content-Type: application/json']]);
 $resp=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 return [$code,trim((string)$resp)];
}
function payloadCb($midRow,$order,$gross,$over=[]){
 $grossStr=number_format((float)$gross,2,'.','');
 $payload=array_merge(['order_id'=>$order,'transaction_status'=>'settlement','payment_type'=>'bank_transfer',
  'gross_amount'=>$grossStr,'status_code'=>'200','fraud_status'=>'accept','currency'=>'IDR',
  'merchant_id'=>$midRow['idMerchant'],'transaction_id'=>'A60-TXN-'.$order,
  'settlement_time'=>date('Y-m-d H:i:s')],$over);
 if(!isset($over['signature_key']))
  $payload['signature_key']=hash('sha512',$order.(string)$payload['status_code'].$grossStr.$midRow['serverKey']);
 return $payload;
}
function midCb($midRow,$order,$gross,$over=[],$port=18070){
 return httpPost("http://127.0.0.1:$port/payment/status-handler.php",json_encode(payloadCb($midRow,$order,$gross,$over)));
}
function runWorker($ref){
 global $envTest;
 return trim((string)shell_exec($envTest.'php /var/www/html/bayarQR/cb_retry_worker.php 20 '.escapeshellarg($ref).' 2>&1'));
}
function bindMid($db,$midRow,$suf,$pid,$pel,$base){
 return qris_cb_checkout_bind($db,'midtrans','INV-A60-'.$GLOBALS['RUN'].'-'.$suf,$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
}
function orderId($suf){return 'INV-A60-'.$GLOBALS['RUN'].'-'.$suf;}
function plantClaim($db,$amount,$claimTs){
 $key=qris_spent_claim_key(qris_spent_account(),$amount);
 $fp=hash('sha256','a60-fixture-claim-'.$amount);
 $st=$db->prepare("INSERT INTO qris_spent_claims (account,claim_key,amount,log_id,proforma_id,fingerprint_hash,receipt_ref,claim_kind,evidence_key_hash,created_at) VALUES (?,?,?,0,999999998,?,NULL,'amount',NULL,?)");
 $acct=qris_spent_account();$created=tsDb($claimTs);
 $st->bind_param('ssiss',$acct,$key,$amount,$fp,$created);$st->execute();$st->close();
}
function setEnvA60($env,$test,$base,$key){
 putenv('PAYLIST_MIDTRANS_ENV='.$env);putenv('PAYLIST_MIDTRANS_TEST_MODE='.$test);
 putenv('PAYLIST_MIDTRANS_STATUS_API_BASE='.$base);putenv('PAYLIST_MIDTRANS_SERVER_KEY='.$key);
 putenv('PAYLIST_MIDTRANS_STATUS_API_KEY=');
}

// ===== Unit konfigurasi otoritatif =====
$cbUnit=['gross_amount'=>'1000.00','status_code'=>'200','transaction_status'=>'settlement','fraud_status'=>'accept','currency'=>'IDR','merchant_id'=>'M1','payment_type'=>'bank_transfer','transaction_id'=>''];
setEnvA60('','','','');
$a=qris_cb_midtrans_authoritative('A60-U1','Mid-server-fixture','M1',$cbUnit);
ck('U1 env UNSET unconfigured retryable, tidak settle',$a['state']==='unconfigured'&&!empty($a['retryable']),json_encode($a['state']));
setEnvA60('production','','https://evil.example','Mid-server-fixture');
$a=qris_cb_midtrans_authoritative('A60-U2','Mid-server-fixture','M1',$cbUnit);
ck('U2 basis di luar allowlist host resmi ditolak tanpa fetch',$a['state']==='unavailable'&&strpos($a['reason'],'allowlist')!==false,$a['reason']);
setEnvA60('sandbox','','http://127.0.0.1:18069','SB-Mid-server-fixture');
$a=qris_cb_midtrans_authoritative('A60-U3','SB-Mid-server-fixture','M1',$cbUnit);
ck('U3 mock loopback tanpa mode uji eksplisit ditolak',$a['state']==='unavailable',$a['reason']);
setEnvA60('production','1','http://127.0.0.1:18069',$mockKey);
$a=qris_cb_midtrans_authoritative('A60-U4','Mid-server-fixture','M1',$cbUnit);
ck('U4 mode uji hanya env sandbox',$a['state']==='unavailable',$a['reason']);
setEnvA60('sandbox','','','Mid-server-fixture');
$a=qris_cb_midtrans_authoritative('A60-U5','Mid-server-fixture','M1',$cbUnit);
ck('U5 kunci production di env sandbox ditolak (environment tidak sama)',$a['state']==='unavailable'&&strpos($a['reason'],'kelas kunci')!==false,$a['reason']);
setEnvA60('sandbox','1','http://127.0.0.1:18069',$mockKey);
mockSet('A60/REF 1',mockCfg(['idMerchant'=>'M1'],1000));
$a=qris_cb_midtrans_authoritative('A60/REF 1','whatever','M1',$cbUnit);
$uri=trim((string)@file_get_contents('/tmp/a60-mock-last-uri.txt'));
ck('U6 order_id URL-encode + mock loopback mode uji ok',$a['state']==='ok'&&strpos($uri,'A60%2FREF%201')!==false,"uri=$uri state=".$a['state']);
setEnvA60('','','','');

// ===== H1 env UNSET settlement: karantina + retry, nol kredit =====
$pel=999999900;mkPel($db,$pel);$base=991501;$kode=501;
$pid=mkCand($db,$T,$pel,'H1',$base,$kode);bindMid($db,$midRow,'H1',$pid,$pel,$base);
[$code,$resp]=midCb($midRow,orderId('H1'),$base,[],18071);
$rr=retryRow($db,orderId('H1'));
ck('H1 env UNSET settlement TIDAK settle: karantina + retry durable pending, payload tanpa signature',
  profSt($db,$pid)==='UNPAID'&&masuk($db,'H1')===0&&strpos($resp,'quarantined')!==false
  &&$rr&&$rr['state']==='pending'&&strpos($rr['payload_json'],'signature')===false,
  "http=$code resp=$resp retry=".json_encode($rr['state']??null));
mockSet(orderId('H1'),mockCfg($midRow,$base));
$w=runWorker(orderId('H1'));$rr=retryRow($db,orderId('H1'));
ck('H2 worker retry otoritatif ok settle tepat sekali, retry done',
  profSt($db,$pid)==='PAID'&&masuk($db,'H1')===1&&masa($db,$pel)===30&&$rr['state']==='done',$w);
// crash sesudah commit settlement sebelum retry done
$db->query("UPDATE qris_callback_retry_queue SET state='pending',next_attempt_at=UTC_TIMESTAMP() WHERE provider_ref='".orderId('H1')."'");
$w=runWorker(orderId('H1'));
ck('H3 crash sesudah commit sebelum done: worker ulang duplicate, tanpa kredit kedua',
  masuk($db,'H1')===1&&masa($db,$pel)===30,$w);

// ===== H4 expire env UNSET lalu worker =====
$pel=999999901;mkPel($db,$pel);$base=991502;$kode=502;
$pid=mkCand($db,$T,$pel,'H4',$base,$kode);bindMid($db,$midRow,'H4',$pid,$pel,$base);
$midA60=qris_d36_create_merchant($db,'A60-MERCH-'.$RUN,'a60-harness');
qris_d36_snapshot_merchant_by_id($db,$pid,$midA60,'a60-harness');
[$code,$resp]=midCb($midRow,orderId('H4'),$base,['transaction_status'=>'expire','status_code'=>'202','fraud_status'=>null],18071);
ck('H4 expire env UNSET: transisi ditahan + retry, status tetap UNPAID',
  profSt($db,$pid)==='UNPAID'&&retryRow($db,orderId('H4'))['state']==='pending',"resp=$resp");
mockSet(orderId('H4'),mockCfg($midRow,$base,['transaction_status'=>'expire','status_code'=>'202','fraud_status'=>null]));
$w=runWorker(orderId('H4'));
ck('H4b worker expire otoritatif: transisi EXPIRED + retry done',
  profSt($db,$pid)==='EXPIRED'&&retryRow($db,orderId('H4'))['state']==='done',$w);

// ===== H5 429 -> 5xx worker -> ok =====
$pel=999999902;mkPel($db,$pel);$base=991503;$kode=503;
$pid=mkCand($db,$T,$pel,'H5',$base,$kode);bindMid($db,$midRow,'H5',$pid,$pel,$base);
mockSet(orderId('H5'),['_http'=>429]);
[$code,$resp]=midCb($midRow,orderId('H5'),$base);
ck('H5 API 429: karantina + retry pending, nol kredit',
  profSt($db,$pid)==='UNPAID'&&masuk($db,'H5')===0&&retryRow($db,orderId('H5'))['state']==='pending',"resp=$resp");
mockSet(orderId('H5'),['_http'=>503]);
$w=runWorker(orderId('H5'));
ck('H5b worker API 5xx: tetap pending attempts naik, nol kredit',
  profSt($db,$pid)==='UNPAID'&&masuk($db,'H5')===0&&retryRow($db,orderId('H5'))['state']==='pending'
  &&(int)retryRow($db,orderId('H5'))['attempts']>=1,$w);
mockSet(orderId('H5'),mockCfg($midRow,$base));
$w=runWorker(orderId('H5'));
ck('H5c worker API pulih: settle tepat sekali',
  profSt($db,$pid)==='PAID'&&masuk($db,'H5')===1,$w);

// ===== H6 timeout, H7 redirect =====
$pel=999999903;mkPel($db,$pel);$base=991504;$kode=504;
$pid=mkCand($db,$T,$pel,'H6',$base,$kode);bindMid($db,$midRow,'H6',$pid,$pel,$base);
mockSet(orderId('H6'),mockCfg($midRow,$base,['_delay_ms'=>9000]));
$t0=microtime(true);[$code,$resp]=midCb($midRow,orderId('H6'),$base);$dur=microtime(true)-$t0;
ck('H6 API timeout: fail-closed retry, nol kredit, timeout terbatas',
  profSt($db,$pid)==='UNPAID'&&masuk($db,'H6')===0&&retryRow($db,orderId('H6'))['state']==='pending'&&$dur<12,
  sprintf('dur=%.1fs resp=%s',$dur,$resp));
$pel=999999904;mkPel($db,$pel);$base=991505;$kode=505;
$pid=mkCand($db,$T,$pel,'H7',$base,$kode);bindMid($db,$midRow,'H7',$pid,$pel,$base);
mockSet(orderId('H7'),['_redirect'=>'https://evil.example/steal']);
[$code,$resp]=midCb($midRow,orderId('H7'),$base);
ck('H7 redirect API tidak diikuti: fail-closed retry, nol kredit',
  profSt($db,$pid)==='UNPAID'&&masuk($db,'H7')===0&&retryRow($db,orderId('H7'))['state']==='pending',"resp=$resp");

// ===== H8 duplicate lambat + transaction_id berubah =====
$pel=999999905;mkPel($db,$pel);$base=991506;$kode=506;
$pid=mkCand($db,$T,$pel,'H8',$base,$kode);bindMid($db,$midRow,'H8',$pid,$pel,$base);
mockSet(orderId('H8'),mockCfg($midRow,$base));
midCb($midRow,orderId('H8'),$base);
mockSet(orderId('H8'),mockCfg($midRow,$base,['settlement_time'=>date('Y-m-d H:i:s',time()+86400),'transaction_time'=>date('Y-m-d H:i:s',time()+86400)]));
[$code,$resp]=midCb($midRow,orderId('H8'),$base,['settlement_time'=>date('Y-m-d H:i:s',time()+86400)]);
ck('H8 duplikat timestamp lebih lambat bukan uang berbeda: tanpa kredit kedua',
  masuk($db,'H8')===1&&masa($db,$pel)===30,"resp=$resp");
mockSet(orderId('H8'),mockCfg($midRow,$base,['transaction_id'=>'A60-TXN-BERUBAH']));
[$code,$resp]=midCb($midRow,orderId('H8'),$base,['transaction_id'=>'A60-TXN-BERUBAH']);
ck('H8b transaction_id berubah referensi sama: karantina, tanpa kredit kedua',
  masuk($db,'H8')===1&&strpos($resp,'quarantined')!==false,"resp=$resp");

// ===== H9 referensi berubah tanpa binding, H10 gross beda =====
$pel=999999906;mkPel($db,$pel);$base=991507;$kode=507;
$pid=mkCand($db,$T,$pel,'H9',$base,$kode);
mockSet(orderId('H9'),mockCfg($midRow,$base));
[$code,$resp]=midCb($midRow,orderId('H9'),$base);
ck('H9 referensi tanpa binding checkout: karantina nol kredit',
  profSt($db,$pid)==='UNPAID'&&masuk($db,'H9')===0&&strpos($resp,'quarantined')!==false,"resp=$resp");
$pel=999999907;mkPel($db,$pel);$base=991508;$kode=508;
$pid=mkCand($db,$T,$pel,'H10',$base,$kode);bindMid($db,$midRow,'H10',$pid,$pel,$base);
mockSet(orderId('H10'),mockCfg($midRow,$base+0.01));
[$code,$resp]=midCb($midRow,orderId('H10'),$base);
ck('H10 gross otoritatif beda 0,01 persis desimal: mismatch karantina',
  profSt($db,$pid)==='UNPAID'&&masuk($db,'H10')===0&&strpos($resp,'quarantined')!==false,"resp=$resp");

// ===== H11 klaim lintas kanal: settlement_time vs transaction_time =====
$pel=999999908;mkPel($db,$pel);$base=991509;$kode=509;
$pid=mkCand($db,$T,$pel,'H11',$base,$kode);bindMid($db,$midRow,'H11',$pid,$pel,$base);
plantClaim($db,$base,time()+7200);
mockSet(orderId('H11'),mockCfg($midRow,$base,[
 'settlement_time'=>date('Y-m-d H:i:s'),'transaction_time'=>date('Y-m-d H:i:s',time()+10800)]));
[$code,$resp]=midCb($midRow,orderId('H11'),$base);
ck('H11 transaction_time lambat sesudah klaim, settlement_time sebelum: karantina (lambat bukan bukti beda)',
  profSt($db,$pid)==='UNPAID'&&masuk($db,'H11')===0&&strpos($resp,'quarantined')!==false,"resp=$resp");
$pel=999999909;mkPel($db,$pel);$base=991510;$kode=510;
$pid=mkCand($db,$T,$pel,'H12',$base,$kode);bindMid($db,$midRow,'H12',$pid,$pel,$base);
plantClaim($db,$base,time()-7200);
mockSet(orderId('H12'),mockCfg($midRow,$base));
[$code,$resp]=midCb($midRow,orderId('H12'),$base);
ck('H12 settlement_time otoritatif sesudah klaim lama: settle tepat sekali',
  profSt($db,$pid)==='PAID'&&masuk($db,'H12')===1,"resp=$resp");

// ===== E EXPIRED policy =====
$pel=999999910;mkPel($db,$pel);$base=991511;$kode=511;
$pid=mkCand($db,$T,$pel,'E1',$base,$kode);bindMid($db,$midRow,'E1',$pid,$pel,$base);
qris_d36_snapshot_merchant_by_id($db,$pid,$midA60,'a60-harness');
$marked=qris_d36_mark_expired($db,$pid);
mockSet(orderId('E1'),mockCfg($midRow,$base));
[$code,$resp]=midCb($midRow,orderId('E1'),$base);
ck('E1 EXPIRED eligible + dana otoritatif + binding immutable: settle tepat sekali',
  $marked&&profSt($db,$pid)==='PAID'&&masuk($db,'E1')===1,"marked=".json_encode($marked)." resp=$resp");
[$code,$resp]=midCb($midRow,orderId('E1'),$base);
ck('E1b EXPIRED settle duplikat: tanpa kredit kedua',masuk($db,'E1')===1&&masa($db,$pel)===30,"resp=$resp");
$pel=999999911;mkPel($db,$pel);$base=991512;$kode=512;
$pid=mkCand($db,$T,$pel,'E2',$base,$kode,'EXPIRED');bindMid($db,$midRow,'E2',$pid,$pel,$base);
$db->query("UPDATE proforma SET expired_at=UTC_TIMESTAMP() WHERE id=$pid");
mockSet(orderId('E2'),mockCfg($midRow,$base));
[$code,$resp]=midCb($midRow,orderId('E2'),$base);
ck('E2 EXPIRED tanpa snapshot/deadline retensi: ambigu karantina nol kredit',
  profSt($db,$pid)==='EXPIRED'&&masuk($db,'E2')===0&&strpos($resp,'quarantined')!==false,"resp=$resp");
$pel=999999912;mkPel($db,$pel);$base=991513;$kode=513;
$pid=mkCand($db,$T,$pel,'E3',$base,$kode);bindMid($db,$midRow,'E3',$pid,$pel,$base+1000);
qris_d36_snapshot_merchant_by_id($db,$pid,$midA60,'a60-harness');
qris_d36_mark_expired($db,$pid);
mockSet(orderId('E3'),mockCfg($midRow,$base));
[$code,$resp]=midCb($midRow,orderId('E3'),$base);
ck('E3 EXPIRED binding amount beda invoice: karantina nol kredit',
  profSt($db,$pid)==='EXPIRED'&&masuk($db,'E3')===0&&strpos($resp,'quarantined')!==false,"resp=$resp");

// ===== C containment B preflight =====
$pel=999999913;mkPel($db,$pel);$base=991514;$kode=514;$amt=expNom($base,$kode);
$pid=mkCand($db,$T,$pel,'C1',$base,$kode);
$lid=mkLog($db,'C1',$amt,time()-60);
putenv('PAYLIST_CONTAINMENT_B=1');
$rm=qris_rematch_log($db,$lid,'operator-a60');
$lg=q1($db,"SELECT match_status,applied_at,apply_note FROM qris_notif_log WHERE id=$lid");
ck('C1 containment B ON rematch operator: karantina tercatat, nol kredit, log tetap logged',
  empty($rm['applied'])&&!empty($rm['containment_b'])&&$lg['match_status']==='logged'&&$lg['applied_at']===null
  &&strpos((string)$lg['apply_note'],'containment B')!==false&&profSt($db,$pid)==='UNPAID'&&masuk($db,'C1')===0,
  json_encode($rm));
$dup=qris_duplicate_rematch($db,'A60-LOG'.$RUN.'C1');
$kb=qris_kode_birth_rematch($db,$pid,$kode);
ck('C1b containment B ON duplikat+kode-birth: nol kredit',
  profSt($db,$pid)==='UNPAID'&&masuk($db,'C1')===0,json_encode([$dup,$kb]));
$f=qris_force_match($db,$lid,'operator-a60','bukti a60 '.$amt,$pid,'lainnya');
putenv('PAYLIST_CONTAINMENT_B=');
ck('C2 containment B pelepasan force-match berbukti: settle tepat sekali',
  !empty($f['applied'])&&profSt($db,$pid)==='PAID'&&masuk($db,'C1')===1,json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
$pel=999999914;mkPel($db,$pel);$base=991515;$kode=515;$amt=expNom($base,$kode);
$pid=mkCand($db,$T,$pel,'C3',$base,$kode);
$lid=mkLog($db,'C3',$amt,time()-60);
$rm=qris_rematch_log($db,$lid,'operator-a60');
ck('C3 containment B OFF (default staging): rematch normal settle',
  !empty($rm['applied'])&&profSt($db,$pid)==='PAID'&&masuk($db,'C3')===1,json_encode(['applied'=>$rm['applied']??null,'note'=>$rm['note']??'']));

// ===== K konkurensi =====
$pel=999999915;mkPel($db,$pel);$base=991516;$kode=516;
$pid=mkCand($db,$T,$pel,'K1',$base,$kode);bindMid($db,$midRow,'K1',$pid,$pel,$base);
mockSet(orderId('K1'),mockCfg($midRow,$base,['_delay_ms'=>700]));
$payloadFile='/tmp/a60-k1-payload.json';
file_put_contents($payloadFile,json_encode(payloadCb($midRow,orderId('K1'),$base)));
shell_exec('curl -s -X POST -H "Content-Type: application/json" --data @'.$payloadFile.' http://127.0.0.1:18070/payment/status-handler.php >/tmp/a60-k1a.out 2>&1 & curl -s -X POST -H "Content-Type: application/json" --data @'.$payloadFile.' http://127.0.0.1:18070/payment/status-handler.php >/tmp/a60-k1b.out 2>&1 & wait');
ck('K1 callback duplikat konkuren: tepat satu kredit',
  profSt($db,$pid)==='PAID'&&masuk($db,'K1')===1&&masa($db,$pel)===30,
  trim((string)@file_get_contents('/tmp/a60-k1a.out')).' | '.trim((string)@file_get_contents('/tmp/a60-k1b.out')));
$pel=999999916;mkPel($db,$pel);$base=991517;$kode=517;$amt=expNom($base,$kode);
$pid=mkCand($db,$T,$pel,'K2',$base,$kode);bindMid($db,$midRow,'K2',$pid,$pel,$base);
$lid=mkLog($db,'K2',$amt,time()-60);
mockSet(orderId('K2'),mockCfg($midRow,$base,['_delay_ms'=>700]));
file_put_contents('/tmp/a60-k2-payload.json',json_encode(payloadCb($midRow,orderId('K2'),$base)));
file_put_contents('/tmp/a60-k2-force.php',"<?php require '/var/www/html/db_config.php'; require_once '/var/www/html/bayarQR/qris_match.php'; \$f=qris_force_match(\$conn,$lid,'a60-konkuren','bukti a60 $amt',$pid,'lainnya'); echo json_encode(['applied'=>\$f['applied']??null,'note'=>\$f['note']??'']);");
shell_exec('curl -s -X POST -H "Content-Type: application/json" --data @/tmp/a60-k2-payload.json http://127.0.0.1:18070/payment/status-handler.php >/tmp/a60-k2a.out 2>&1 & php /tmp/a60-k2-force.php >/tmp/a60-k2b.out 2>&1 & wait');
ck('K2 callback vs QRIS force-match konkuren invoice sama: tepat satu kredit masa +30 sekali',
  profSt($db,$pid)==='PAID'&&masuk($db,'K2')===1&&masa($db,$pel)===30,
  trim((string)@file_get_contents('/tmp/a60-k2a.out')).' | '.trim((string)@file_get_contents('/tmp/a60-k2b.out')));
$pel=999999917;mkPel($db,$pel);$base=991518;$kode=518;
$pid=mkCand($db,$T,$pel,'K3',$base,$kode);bindMid($db,$midRow,'K3',$pid,$pel,$base);
mockSet(orderId('K3'),mockCfg($midRow,$base,['_delay_ms'=>3000]));
file_put_contents('/tmp/a60-k3-payload.json',json_encode(payloadCb($midRow,orderId('K3'),$base)));
shell_exec('nohup curl -s -X POST -H "Content-Type: application/json" --data @/tmp/a60-k3-payload.json http://127.0.0.1:18070/payment/status-handler.php >/tmp/a60-k3.out 2>&1 & echo $!');
usleep(1200000);
$lockOk=false;$lockErr='';
try{
 $db->begin_transaction();
 $r=$db->query("SELECT id FROM proforma WHERE id=$pid FOR UPDATE NOWAIT");
 $lockOk=(bool)$r;
 $db->rollback();
}catch(Throwable $e){$lockErr=$e->getMessage();try{$db->rollback();}catch(Throwable $i){}}
for($i=0;$i<20&&profSt($db,$pid)!=='PAID';$i++)usleep(500000);
ck('K3 tanpa lock DB lintas network fetch otoritatif (NOWAIT lolos saat fetch), lalu settle',
  $lockOk&&profSt($db,$pid)==='PAID'&&masuk($db,'K3')===1,"lockErr=$lockErr");

$snap918b=qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
ck('akhir 918/919/920 utuh',$snap918b===3);
clean($db);
$sisa=qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A60-%'")
     +qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A60-LOG%'")
     +qn($db,"SELECT COUNT(*) n FROM qris_callback_retry_queue WHERE provider_ref LIKE 'INV-A60-%'")
     +qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan BETWEEN 999999900 AND 999999949");
$cb1=qn($db,"SELECT COUNT(*) n FROM qris_callback_allocations");
$gen1=qn($db,"SELECT COUNT(*) n FROM qris_allocation_generations");
ck('fixture non-append-only bersih; residue binding/generasi append-only terhitung',
  $sisa===0,"sisa=$sisa cb_alloc $cb0->$cb1 ledger $gen0->$gen1");
echo "HASIL deV2 $pass PASS $fail FAIL\n";
exit($fail?1:0);
