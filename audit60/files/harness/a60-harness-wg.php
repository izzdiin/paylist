<?php
// Harness Audit60 Pekerja A warganet staging: cermin deV2.
// Handler asli via stdin CLI (SDK Notification tidak dipakai lagi),
// mock loopback mode uji, WA stub mati, 918/919/920 lestari.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn;
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';
require_once '/var/www/html/paylist/callback_alloc.php';
require_once '/var/www/html/payment/kode_unik_alloc.php';
$pass=0;$fail=0;
function ck($label,$cond,$detail=''){global $pass,$fail;if($cond){$pass++;echo "PASS $label".($detail!==''?" — $detail":'')."\n";}else{$fail++;echo "FAIL $label".($detail!==''?" — $detail":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){return $b+(int)ceil($b*0.007)+$k;}
$T=time()-7200;
$RUN=preg_replace('/[^A-Za-z0-9]/','',getenv('A60_RUN')?:'R1');
function tsDb($t){return date('Y-m-d H:i:s',$t);}
function tsNt($t){return (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d H:i:s');}
function tryQ($db,$s){try{$db->query($s);}catch(Throwable $e){}}
function clean($db){
 $pids=[];$r=$db->query("SELECT id FROM payment WHERE idtrx LIKE 'A60-TRX-%'");while($x=$r->fetch_assoc())$pids[]=(int)$x['id'];
 $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
 if($pids){
  tryQ($db,"DELETE FROM paylist_allocation_generations WHERE payment_id IN (".$in($pids).")");
  tryQ($db,"DELETE FROM paylist_callback_allocations WHERE target_id IN (".$in($pids).")");
 }
 tryQ($db,"DELETE FROM paylist_callback_allocations WHERE provider_ref LIKE 'A60-%'");
 tryQ($db,"DELETE FROM paylist_callback_retry_queue WHERE provider_ref LIKE 'A60-%'");
 $ids=[];$r=$db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A60-%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 foreach(['paylist_effect_outbox','paylist_alert_outbox','paylist_mikrotik_provisioning','paylist_receipt_claims','paylist_legacy_quarantine_claims','paylist_manual_releases','paylist_evidence_bindings','paylist_evidence_watch','paylist_event_claims'] as $t)
   tryQ($db,"DELETE FROM $t WHERE log_id IN (".$in($ids).")");
 tryQ($db,"DELETE FROM paylist_spent_claims WHERE log_id IN (".$in($ids).") OR payment_id IN (".$in($pids).") OR identity_key LIKE 'a60-fixture-%'");
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A60-TRX-%'");
 $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A60-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'A60-TRX-%'");
 for($try=0;$try<5;$try++){try{$db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 955263400 AND 955263449");break;}catch(Throwable $e){usleep(200000);}}
}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES ($id,'A60 Test','New Family 7Mbps','a60$id@example.invalid','','2026-01-01','x','UNPAID','',0,0)");}
function mkCand($db,$T,$pel,$suf,$base,$kode,$status='UNPAID'){
 $w=tsDb($T-3600);
 $idtrx='A60-TRX-'.$GLOBALS['RUN'].'-'.$suf;
 $db->query("INSERT INTO payment (idtrx,status,id_pelanggan,nama_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('$idtrx','$status','$pel','A60 Test','New Family 7Mbps',$base,$kode,'$w')");
 $pid=(int)$db->insert_id;
 $amt=expNom($base,$kode);$g=tsDb($T-3600);
 $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$g')");
 return $pid;}
function mkLog($db,$suf,$amt,$notifTs){
 $text=$db->real_escape_string('Pembayaran A60'.$suf.' Rp'.$amt);
 $recv=tsDb(time());$nt=tsNt($notifTs);
 $dedupe='A60-dedupe-'.$GLOBALS['RUN'].'-'.$suf;
 $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,receipt_ref,dedupe_key,match_status) VALUES ('a60','com.gojek.gopaymerchant',$amt,'A60 notif $suf','$text','$nt','$recv',NULL,'$dedupe','logged')");
 return (int)$db->insert_id;}
function paySt($db,$id){$r=q1($db,"SELECT status FROM payment WHERE id=$id");return $r['status']??'?';}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A60-TRX-".$GLOBALS['RUN']."-$suf'");}
function masa($db,$pel){$r=q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");return (int)($r['masa_aktif']??-1);}
function retryRow($db,$ref){return q1($db,"SELECT state,attempts,payload_json FROM paylist_callback_retry_queue WHERE provider_ref='".$db->real_escape_string($ref)."'");}
clean($db);
$snap918=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
$cb0=qn($db,"SELECT COUNT(*) n FROM paylist_callback_allocations");
$gen0=qn($db,"SELECT COUNT(*) n FROM paylist_allocation_generations");
echo "STATE awal 918=$snap918 cb_alloc=$cb0 ledger=$gen0\n";
ck('awal 918/919/920 utuh',$snap918===3);

$mockKey='A60-SANDBOX-FIXTURE-KEY';
$mockPid=(int)shell_exec('A60_MOCK_KEY='.escapeshellarg($mockKey).' PHP_CLI_SERVER_WORKERS=4 nohup php -S 127.0.0.1:18069 /tmp/a60-mock-router.php >/tmp/a60-mock.log 2>&1 & echo $!');
register_shutdown_function(function()use($mockPid){if($mockPid>0)shell_exec('kill '.(int)$mockPid.' 2>/dev/null');});
usleep(800000);
$midRow=$db->query("SELECT serverKey,idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
$envTest='PAYLIST_MIDTRANS_ENV=sandbox PAYLIST_MIDTRANS_TEST_MODE=1 PAYLIST_MIDTRANS_STATUS_API_BASE=http://127.0.0.1:18069 PAYLIST_MIDTRANS_SERVER_KEY='.escapeshellarg($mockKey).' PAYLIST_CB_RETRY_BACKOFF_BASE_SEC=0 A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message ';
$envNone='PAYLIST_MIDTRANS_ENV= PAYLIST_MIDTRANS_TEST_MODE= PAYLIST_MIDTRANS_STATUS_API_BASE= PAYLIST_MIDTRANS_SERVER_KEY= PAYLIST_CB_RETRY_BACKOFF_BASE_SEC=0 A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message ';
function mockSet($order,array $cfg){file_put_contents('/tmp/a60-mock-scenario.json',json_encode([$order=>$cfg]));}
function mockCfg($midRow,$gross,$over=[]){
 return array_merge(['gross_amount'=>number_format((float)$gross,2,'.',''),
  'merchant_id'=>$midRow['idMerchant'],'settlement_time'=>date('Y-m-d H:i:s'),
  'transaction_time'=>date('Y-m-d H:i:s')],$over);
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
function midCb($midRow,$order,$gross,$over=[],$auth=true){
 global $envTest,$envNone;
 $pf='/tmp/a60-payload-'.getmypid().'-'.mt_rand().'.json';
 file_put_contents($pf,json_encode(payloadCb($midRow,$order,$gross,$over)));
 $out=shell_exec('cd /var/www/html/payment && '.($auth?$envTest:$envNone).'php status-handler.php < '.escapeshellarg($pf).' 2>&1');
 @unlink($pf);
 return trim((string)$out);
}
function runWorker($ref){
 global $envTest;
 return trim((string)shell_exec($envTest.'php /var/www/html/paylist/cb_retry_worker.php 20 '.escapeshellarg($ref).' 2>&1'));
}
function bindMid($db,$midRow,$suf,$pid,$pel,$base){
 return paylist_cb_checkout_bind($db,'midtrans','A60-TRX-'.$GLOBALS['RUN'].'-'.$suf,$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
}
function orderId($suf){return 'A60-TRX-'.$GLOBALS['RUN'].'-'.$suf;}
function plantClaim($db,$amount,$claimTs){
 $acct=paylist_evidence_account();
 $identity='a60-fixture-'.$amount;
 $fp=hash('sha256','a60-fixture-claim-'.$amount);
 $st=$db->prepare("INSERT INTO paylist_spent_claims (account,amount,identity_key,receipt_ref,fingerprint_hash,log_id,payment_id,idtrx,claimed_at) VALUES (?,?,?,NULL,?,0,999999998,'A60-FIXTURE',?)");
 $created=tsDb($claimTs);
 $st->bind_param('sisss',$acct,$amount,$identity,$fp,$created);$st->execute();$st->close();
}
function setEnvA60($env,$test,$base,$key){
 putenv('PAYLIST_MIDTRANS_ENV='.$env);putenv('PAYLIST_MIDTRANS_TEST_MODE='.$test);
 putenv('PAYLIST_MIDTRANS_STATUS_API_BASE='.$base);putenv('PAYLIST_MIDTRANS_SERVER_KEY='.$key);
 putenv('PAYLIST_MIDTRANS_STATUS_API_KEY=');
}

// Unit konfigurasi
$cbUnit=['gross_amount'=>'1000.00','status_code'=>'200','transaction_status'=>'settlement','fraud_status'=>'accept','currency'=>'IDR','merchant_id'=>'M1','payment_type'=>'bank_transfer','transaction_id'=>''];
setEnvA60('','','','');
$a=paylist_cb_midtrans_authoritative('A60-U1','Mid-server-fixture','M1',$cbUnit);
ck('U1 env UNSET unconfigured retryable',$a['state']==='unconfigured'&&!empty($a['retryable']));
setEnvA60('production','','https://evil.example','Mid-server-fixture');
$a=paylist_cb_midtrans_authoritative('A60-U2','Mid-server-fixture','M1',$cbUnit);
ck('U2 basis luar allowlist ditolak',$a['state']==='unavailable'&&strpos($a['reason'],'allowlist')!==false,$a['reason']);
setEnvA60('sandbox','1','http://127.0.0.1:18069',$mockKey);
mockSet('A60/REF 1',mockCfg(['idMerchant'=>'M1'],1000));
$a=paylist_cb_midtrans_authoritative('A60/REF 1','whatever','M1',$cbUnit);
$uri=trim((string)@file_get_contents('/tmp/a60-mock-last-uri.txt'));
ck('U6 order_id URL-encode + mock mode uji ok',$a['state']==='ok'&&strpos($uri,'A60%2FREF%201')!==false,"uri=$uri");
setEnvA60('','','','');

// H1 env UNSET -> retry -> worker settle -> crash-after-commit
$pel=955263400;mkPel($db,$pel);$base=992501;$kode=151;
$pid=mkCand($db,$T,$pel,'H1',$base,$kode);bindMid($db,$midRow,'H1',$pid,$pel,$base);
$out=midCb($midRow,orderId('H1'),$base,[],false);
$rr=retryRow($db,orderId('H1'));
ck('H1 env UNSET settlement TIDAK settle: retry durable pending payload tanpa signature',
  paySt($db,$pid)==='UNPAID'&&masuk($db,'H1')===0&&$rr&&$rr['state']==='pending'&&strpos($rr['payload_json'],'signature')===false,"out=$out");
mockSet(orderId('H1'),mockCfg($midRow,$base));
$w=runWorker(orderId('H1'));
ck('H2 worker retry otoritatif settle tepat sekali retry done',
  paySt($db,$pid)==='PAID'&&masuk($db,'H1')===1&&retryRow($db,orderId('H1'))['state']==='done',$w);
$db->query("UPDATE paylist_callback_retry_queue SET state='pending',next_attempt_at=UTC_TIMESTAMP() WHERE provider_ref='".orderId('H1')."'");
$w=runWorker(orderId('H1'));
ck('H3 crash sesudah commit sebelum done: worker ulang tanpa kredit kedua',
  masuk($db,'H1')===1,$w);

// H4 expire env UNSET -> worker
$pel=955263401;mkPel($db,$pel);$base=992502;$kode=152;
$pid=mkCand($db,$T,$pel,'H4',$base,$kode);bindMid($db,$midRow,'H4',$pid,$pel,$base);
midCb($midRow,orderId('H4'),$base,['transaction_status'=>'expire','status_code'=>'202','fraud_status'=>null],false);
ck('H4 expire env UNSET transisi ditahan retry pending',
  paySt($db,$pid)==='UNPAID'&&retryRow($db,orderId('H4'))['state']==='pending');
mockSet(orderId('H4'),mockCfg($midRow,$base,['transaction_status'=>'expire','status_code'=>'202','fraud_status'=>null]));
$w=runWorker(orderId('H4'));
ck('H4b worker expire otoritatif transisi EXPIRED retry done',
  paySt($db,$pid)==='EXPIRED'&&retryRow($db,orderId('H4'))['state']==='done',$w);

// H5 429/5xx/ok, H6 timeout, H7 redirect
$pel=955263402;mkPel($db,$pel);$base=992503;$kode=153;
$pid=mkCand($db,$T,$pel,'H5',$base,$kode);bindMid($db,$midRow,'H5',$pid,$pel,$base);
mockSet(orderId('H5'),['_http'=>429]);midCb($midRow,orderId('H5'),$base);
ck('H5 API 429 retry pending nol kredit',paySt($db,$pid)==='UNPAID'&&masuk($db,'H5')===0&&retryRow($db,orderId('H5'))['state']==='pending');
mockSet(orderId('H5'),['_http'=>503]);$w=runWorker(orderId('H5'));
ck('H5b worker 5xx tetap pending nol kredit',paySt($db,$pid)==='UNPAID'&&retryRow($db,orderId('H5'))['state']==='pending',$w);
mockSet(orderId('H5'),mockCfg($midRow,$base));$w=runWorker(orderId('H5'));
ck('H5c worker pulih settle tepat sekali',paySt($db,$pid)==='PAID'&&masuk($db,'H5')===1,$w);
$pel=955263403;mkPel($db,$pel);$base=992504;$kode=154;
$pid=mkCand($db,$T,$pel,'H6',$base,$kode);bindMid($db,$midRow,'H6',$pid,$pel,$base);
mockSet(orderId('H6'),mockCfg($midRow,$base,['_delay_ms'=>9000]));
$t0=microtime(true);midCb($midRow,orderId('H6'),$base);$dur=microtime(true)-$t0;
ck('H6 timeout fail-closed retry nol kredit',paySt($db,$pid)==='UNPAID'&&masuk($db,'H6')===0&&retryRow($db,orderId('H6'))['state']==='pending'&&$dur<12,sprintf('dur=%.1f',$dur));
$pel=955263404;mkPel($db,$pel);$base=992505;$kode=155;
$pid=mkCand($db,$T,$pel,'H7',$base,$kode);bindMid($db,$midRow,'H7',$pid,$pel,$base);
mockSet(orderId('H7'),['_redirect'=>'https://evil.example/steal']);midCb($midRow,orderId('H7'),$base);
ck('H7 redirect tidak diikuti retry nol kredit',paySt($db,$pid)==='UNPAID'&&masuk($db,'H7')===0&&retryRow($db,orderId('H7'))['state']==='pending');

// H8 duplicate lambat + txn berubah, H9 tanpa binding, H10 gross beda
$pel=955263405;mkPel($db,$pel);$base=992506;$kode=156;
$pid=mkCand($db,$T,$pel,'H8',$base,$kode);bindMid($db,$midRow,'H8',$pid,$pel,$base);
mockSet(orderId('H8'),mockCfg($midRow,$base));midCb($midRow,orderId('H8'),$base);
mockSet(orderId('H8'),mockCfg($midRow,$base,['settlement_time'=>date('Y-m-d H:i:s',time()+86400)]));
midCb($midRow,orderId('H8'),$base,['settlement_time'=>date('Y-m-d H:i:s',time()+86400)]);
ck('H8 duplikat timestamp lambat tanpa kredit kedua',masuk($db,'H8')===1);
mockSet(orderId('H8'),mockCfg($midRow,$base,['transaction_id'=>'A60-TXN-BERUBAH']));
midCb($midRow,orderId('H8'),$base,['transaction_id'=>'A60-TXN-BERUBAH']);
ck('H8b transaction_id berubah karantina tanpa kredit kedua',masuk($db,'H8')===1);
$pel=955263406;mkPel($db,$pel);$base=992507;$kode=157;
$pid=mkCand($db,$T,$pel,'H9',$base,$kode);
mockSet(orderId('H9'),mockCfg($midRow,$base));midCb($midRow,orderId('H9'),$base);
ck('H9 referensi tanpa binding karantina nol kredit',paySt($db,$pid)==='UNPAID'&&masuk($db,'H9')===0);
$pel=955263407;mkPel($db,$pel);$base=992508;$kode=158;
$pid=mkCand($db,$T,$pel,'H10',$base,$kode);bindMid($db,$midRow,'H10',$pid,$pel,$base);
mockSet(orderId('H10'),mockCfg($midRow,$base+0.01));midCb($midRow,orderId('H10'),$base);
ck('H10 gross otoritatif beda 0,01 mismatch karantina',paySt($db,$pid)==='UNPAID'&&masuk($db,'H10')===0);

// H11/H12 klaim lintas kanal
$pel=955263408;mkPel($db,$pel);$base=992509;$kode=159;
$pid=mkCand($db,$T,$pel,'H11',$base,$kode);bindMid($db,$midRow,'H11',$pid,$pel,$base);
plantClaim($db,$base,time()+7200);
mockSet(orderId('H11'),mockCfg($midRow,$base,['settlement_time'=>date('Y-m-d H:i:s'),'transaction_time'=>date('Y-m-d H:i:s',time()+10800)]));
midCb($midRow,orderId('H11'),$base);
ck('H11 transaction_time lambat settlement sebelum klaim karantina',paySt($db,$pid)==='UNPAID'&&masuk($db,'H11')===0);
$pel=955263409;mkPel($db,$pel);$base=992510;$kode=160;
$pid=mkCand($db,$T,$pel,'H12',$base,$kode);bindMid($db,$midRow,'H12',$pid,$pel,$base);
plantClaim($db,$base,time()-7200);
mockSet(orderId('H12'),mockCfg($midRow,$base));midCb($midRow,orderId('H12'),$base);
ck('H12 settlement_time sesudah klaim lama settle sekali',paySt($db,$pid)==='PAID'&&masuk($db,'H12')===1);

// E EXPIRED + ambigu
$pel=955263410;mkPel($db,$pel);$base=992511;$kode=161;
$pid=mkCand($db,$T,$pel,'E1',$base,$kode);bindMid($db,$midRow,'E1',$pid,$pel,$base);
$midA60=paylist_d36_create_merchant($db,'A60-MERCH-'.$RUN,'a60-harness');
paylist_d36_snapshot_merchant_by_id($db,$pid,$midA60,'a60-harness');
$marked=paylist_d36_mark_expired($db,$pid);
mockSet(orderId('E1'),mockCfg($midRow,$base));midCb($midRow,orderId('E1'),$base);
ck('E1 EXPIRED eligible otoritatif binding immutable settle sekali',
  $marked&&paySt($db,$pid)==='PAID'&&masuk($db,'E1')===1,"marked=".json_encode($marked));
midCb($midRow,orderId('E1'),$base);
ck('E1b EXPIRED duplikat tanpa kredit kedua',masuk($db,'E1')===1);
$pel=955263411;mkPel($db,$pel);$base=992512;$kode=162;
$pid=mkCand($db,$T,$pel,'E2',$base,$kode,'EXPIRED');bindMid($db,$midRow,'E2',$pid,$pel,$base);
$db->query("UPDATE payment SET expired_at=UTC_TIMESTAMP() WHERE id=$pid");
mockSet(orderId('E2'),mockCfg($midRow,$base));midCb($midRow,orderId('E2'),$base);
ck('E2 EXPIRED tanpa snapshot/deadline karantina nol kredit',paySt($db,$pid)==='EXPIRED'&&masuk($db,'E2')===0);
$pel=955263412;mkPel($db,$pel);$base=992513;$kode=163;
$pid=mkCand($db,$T,$pel,'E3',$base,$kode);bindMid($db,$midRow,'E3',$pid,$pel,$base+1000);
paylist_d36_snapshot_merchant_by_id($db,$pid,$midA60,'a60-harness');
paylist_d36_mark_expired($db,$pid);
mockSet(orderId('E3'),mockCfg($midRow,$base));midCb($midRow,orderId('E3'),$base);
ck('E3 EXPIRED binding amount beda karantina',paySt($db,$pid)==='EXPIRED'&&masuk($db,'E3')===0);
// ambigu: dua payment idtrx sama beda pelanggan/tagihan, tanpa binding
$pelA=955263413;mkPel($db,$pelA);$pelB=955263414;mkPel($db,$pelB);
$pidA=mkCand($db,$T,$pelA,'AMB',992514,164);
$db->query("INSERT INTO payment (idtrx,status,id_pelanggan,nama_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('".orderId('AMB')."','UNPAID','$pelB','A60 Test','New Family 7Mbps',992999,165,'".tsDb($T-3500)."')");
mockSet(orderId('AMB'),mockCfg($midRow,992514));midCb($midRow,orderId('AMB'),992514);
ck('E4 referensi ambigu dua payment berbeda karantina nol kredit',
  paySt($db,$pidA)==='UNPAID'&&masuk($db,'AMB')===0);

// C containment B
$pel=955263415;mkPel($db,$pel);$base=992515;$kode=166;$amt=expNom($base,$kode);
$pid=mkCand($db,$T,$pel,'C1',$base,$kode);
$lid=mkLog($db,'C1',$amt,time()-60);
putenv('PAYLIST_CONTAINMENT_B=1');
$rm=paylist_rematch_log($db,$lid,'operator-a60');
$lg=q1($db,"SELECT match_status,applied_at,apply_note FROM paylist_log WHERE id=$lid");
ck('C1 containment B ON rematch karantina tercatat nol kredit',
  empty($rm['applied'])&&!empty($rm['containment_b'])&&$lg['match_status']==='logged'&&$lg['applied_at']===null
  &&strpos((string)$lg['apply_note'],'containment B')!==false&&paySt($db,$pid)==='UNPAID'&&masuk($db,'C1')===0,
  json_encode($rm));
$dup=paylist_duplicate_notification($db,'A60-dedupe-'.$RUN.'C1',$amt);
$kb=paylist_kode_birth_rematch($db,$pid,$kode);
ck('C1b containment B ON duplikat+kode-birth nol kredit',paySt($db,$pid)==='UNPAID'&&masuk($db,'C1')===0,json_encode([$dup,$kb]));
$f=paylist_force_match($db,$lid,'operator-a60','A60BUKTI'.$amt,$pid,'gopay');
putenv('PAYLIST_CONTAINMENT_B=');
ck('C2 containment B force-match berbukti settle sekali',
  !empty($f['applied'])&&paySt($db,$pid)==='PAID'&&masuk($db,'C1')===1,json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
$pel=955263416;mkPel($db,$pel);$base=992516;$kode=167;$amt=expNom($base,$kode);
$pid=mkCand($db,$T,$pel,'C3',$base,$kode);
$lid=mkLog($db,'C3',$amt,time()-60);
$rm=paylist_rematch_log($db,$lid,'operator-a60');
ck('C3 containment B OFF rematch normal settle',
  !empty($rm['applied'])&&paySt($db,$pid)==='PAID'&&masuk($db,'C3')===1,json_encode(['applied'=>$rm['applied']??null,'note'=>$rm['note']??'']));

// K konkurensi
$pel=955263417;mkPel($db,$pel);$base=992517;$kode=168;
$pid=mkCand($db,$T,$pel,'K1',$base,$kode);bindMid($db,$midRow,'K1',$pid,$pel,$base);
mockSet(orderId('K1'),mockCfg($midRow,$base,['_delay_ms'=>700]));
file_put_contents('/tmp/a60-k1-payload.json',json_encode(payloadCb($midRow,orderId('K1'),$base)));
shell_exec('cd /var/www/html/payment && '.$envTest.'php status-handler.php < /tmp/a60-k1-payload.json >/tmp/a60-k1a.out 2>&1 & cd /var/www/html/payment && '.$envTest.'php status-handler.php < /tmp/a60-k1-payload.json >/tmp/a60-k1b.out 2>&1 & wait');
ck('K1 callback duplikat konkuren tepat satu kredit',paySt($db,$pid)==='PAID'&&masuk($db,'K1')===1);
$pel=955263418;mkPel($db,$pel);$base=992518;$kode=169;$amt=expNom($base,$kode);
$pid=mkCand($db,$T,$pel,'K2',$base,$kode);bindMid($db,$midRow,'K2',$pid,$pel,$base);
$lid=mkLog($db,'K2',$amt,time()-60);
mockSet(orderId('K2'),mockCfg($midRow,$base,['_delay_ms'=>700]));
file_put_contents('/tmp/a60-k2-payload.json',json_encode(payloadCb($midRow,orderId('K2'),$base)));
file_put_contents('/tmp/a60-k2-force.php',"<?php require '/var/www/html/db_config.php'; require_once '/var/www/html/paylist/paylist_match.php'; \$f=paylist_force_match(\$conn,$lid,'a60-konkuren','A60BUKTI$amt',$pid,'gopay'); echo json_encode(['applied'=>\$f['applied']??null,'note'=>\$f['note']??'']);");
shell_exec('cd /var/www/html/payment && '.$envTest.'php status-handler.php < /tmp/a60-k2-payload.json >/tmp/a60-k2a.out 2>&1 & php /tmp/a60-k2-force.php >/tmp/a60-k2b.out 2>&1 & wait');
ck('K2 callback vs QRIS force-match konkuren tepat satu kredit',
  paySt($db,$pid)==='PAID'&&masuk($db,'K2')===1,
  trim((string)@file_get_contents('/tmp/a60-k2a.out')).' | '.trim((string)@file_get_contents('/tmp/a60-k2b.out')));
$pel=955263419;mkPel($db,$pel);$base=992519;$kode=170;
$pid=mkCand($db,$T,$pel,'K3',$base,$kode);bindMid($db,$midRow,'K3',$pid,$pel,$base);
mockSet(orderId('K3'),mockCfg($midRow,$base,['_delay_ms'=>3000]));
file_put_contents('/tmp/a60-k3-payload.json',json_encode(payloadCb($midRow,orderId('K3'),$base)));
shell_exec('cd /var/www/html/payment && nohup env '.$envTest.'php status-handler.php < /tmp/a60-k3-payload.json >/tmp/a60-k3.out 2>&1 & echo $!');
usleep(1200000);
$lockOk=false;$lockErr='';
try{
 $db->begin_transaction();
 $r=$db->query("SELECT id FROM payment WHERE id=$pid FOR UPDATE NOWAIT");
 $lockOk=(bool)$r;
 $db->rollback();
}catch(Throwable $e){$lockErr=$e->getMessage();try{$db->rollback();}catch(Throwable $i){}}
for($i=0;$i<20&&paySt($db,$pid)!=='PAID';$i++)usleep(500000);
ck('K3 tanpa lock DB lintas network fetch, lalu settle',
  $lockOk&&paySt($db,$pid)==='PAID'&&masuk($db,'K3')===1,"lockErr=$lockErr");

$snap918b=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
ck('akhir 918/919/920 utuh',$snap918b===3);
clean($db);
$sisa=qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A60-TRX-%'")
     +qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A60-%'")
     +qn($db,"SELECT COUNT(*) n FROM paylist_callback_retry_queue WHERE provider_ref LIKE 'A60-%'")
     +qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan BETWEEN 955263400 AND 955263449");
$cb1=qn($db,"SELECT COUNT(*) n FROM paylist_callback_allocations");
$gen1=qn($db,"SELECT COUNT(*) n FROM paylist_allocation_generations");
ck('fixture non-append-only bersih; residue append-only terhitung',
  $sisa===0,"sisa=$sisa cb_alloc $cb0->$cb1 ledger $gen0->$gen1");
echo "HASIL warganet $pass PASS $fail FAIL\n";
exit($fail?1:0);
