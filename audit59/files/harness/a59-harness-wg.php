<?php
// Harness Audit59 Pekerja A warganet staging: Midtrans otoritatif
// + temporal. Fixture A59 sintetis, mock Status API loopback kunci
// sandbox fixture, SDK Notification distub (SDK asli memanggil
// api.midtrans.com), WA stub mati, tanpa kirim live, 918 lestari.
error_reporting(E_ALL & ~E_DEPRECATED);
if(($argv[1]??'')==='worker-midtrans'){
    putenv('A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message');
    chdir('/tmp/a59stub/payment');
    include '/var/www/html/payment/status-handler.php';
    echo "\nWORKER-SELESAI http=".http_response_code()."\n";
    exit(0);
}
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';
require_once '/var/www/html/paylist/callback_alloc.php';
$pass=0;$fail=0;
function ck($label,$cond,$detail=''){global $pass,$fail;if($cond){$pass++;echo "PASS $label".($detail!==''?" — $detail":'')."\n";}else{$fail++;echo "FAIL $label".($detail!==''?" — $detail":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){return $b+(int)ceil($b*0.007)+$k;}
$T=time()-7200;
$RUN=preg_replace('/[^A-Za-z0-9]/','',getenv('A59_RUN')?:'R1');
function tsDb($t){return date('Y-m-d H:i:s',$t);} // basis WIB
function tryQ($db,$s){try{$db->query($s);}catch(Throwable $e){}}
function clean($db){
 $pids=[];$r=$db->query("SELECT id FROM payment WHERE idtrx LIKE 'A59-TRX-%'");while($x=$r->fetch_assoc())$pids[]=(int)$x['id'];
 $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
 if($pids){
  tryQ($db,"DELETE FROM paylist_allocation_generations WHERE payment_id IN (".$in($pids).")");
  tryQ($db,"DELETE FROM paylist_callback_allocations WHERE target_id IN (".$in($pids).")");
 }
 tryQ($db,"DELETE FROM paylist_callback_allocations WHERE provider_ref LIKE 'A59-%'");
 $ids=[];$r=$db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A59-%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 foreach(['paylist_effect_outbox','paylist_alert_outbox','paylist_mikrotik_provisioning','paylist_receipt_claims','paylist_legacy_quarantine_claims','paylist_manual_releases','paylist_evidence_bindings','paylist_evidence_watch','paylist_event_claims'] as $t)
   tryQ($db,"DELETE FROM $t WHERE log_id IN (".$in($ids).")");
 tryQ($db,"DELETE FROM paylist_spent_claims WHERE log_id IN (".$in($ids).") OR payment_id IN (".$in($pids).") OR identity_key LIKE 'a59-fixture-%'");
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A59-TRX-%'");
 $db->query("DELETE FROM pemasukan_hotspot WHERE idtrx LIKE 'A59-TRX-%'");
 $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A59-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'A59-TRX-%'");
 for($try=0;$try<5;$try++){try{$db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 955263301 AND 955263399");break;}catch(Throwable $e){usleep(200000);}}
}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES ($id,'A59 Test','New Family 7Mbps','a59$id@example.invalid','','2026-01-01','x','UNPAID','',0,0)");}
function mkCand($db,$T,$pel,$suf,$base,$kode,$birthOff,$genOff,$status='UNPAID'){
 $w=tsDb($T+$birthOff);
 $kodeSql=$kode===null?'NULL':(int)$kode;
 $idtrx='A59-TRX-'.$GLOBALS['RUN'].'-'.$suf;
 $db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('A59 Test','$idtrx','$status','$pel','New Family 7Mbps',$base,$kodeSql,'$w')");
 $pid=(int)$db->insert_id;
 if($genOff!==null && $kode!==null){
  $amt=expNom($base,$kode);$g=tsDb($T+$genOff);
  $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$g')");
 }
 return $pid;}
function mkLogRaw($db,$suf,$amt,$recvTs,$ntRaw,$receiptRef=null){
 $text=$db->real_escape_string('Pembayaran A59'.$suf.' Rp'.$amt);
 $recv=tsDb($recvTs);
 $ntSql=$ntRaw===null?"''":"'".$db->real_escape_string($ntRaw)."'";
 $refSql=$receiptRef===null?'NULL':"'".$db->real_escape_string($receiptRef)."'";
 $dedupe='A59-dedupe-'.$GLOBALS['RUN'].'-'.$suf;
 $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,receipt_ref,dedupe_key,match_status) VALUES ('a59','com.gojek.gopaymerchant',$amt,'A59 notif $suf','$text',$ntSql,'$recv',$refSql,'$dedupe','logged')");
 return (int)$db->insert_id;}
function paySt($db,$id){$r=q1($db,"SELECT status FROM payment WHERE id=$id");return $r['status']??'?';}
function logR($db,$id){return q1($db,"SELECT match_status,matched_id_payment,applied_at,apply_note FROM paylist_log WHERE id=$id");}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A59-TRX-".$GLOBALS['RUN']."-$suf'");}
function masaPoin($db,$pel){$r=q1($db,"SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=$pel");return [(int)($r['masa_aktif']??-1),(int)($r['poin']??-1)];}
function precheck($db,$amt,$label){
 ck("$label prakondisi kandidat+ledger bebas",
   count(paylist_find_candidates($db,$amt))===0 && paylist_manual_ledger_hold($db,$amt)===null,
   "amt=$amt kandidat=".count(paylist_find_candidates($db,$amt)));}
clean($db);
$out0=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
$alert0=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
$snap918=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
$cb0=qn($db,"SELECT COUNT(*) n FROM paylist_callback_allocations");
$gen0=qn($db,"SELECT COUNT(*) n FROM paylist_allocation_generations");
echo "STATE awal effect=$out0 alert=$alert0 918=$snap918 cb_alloc=$cb0 ledger=$gen0\n";
ck('awal 918/919/920 utuh',$snap918===3);

shell_exec('mkdir -p /tmp/a59stub/payment/midtrans-php-master'
  .' && ln -sfn /var/www/html/db_config.php /tmp/a59stub/db_config.php'
  .' && ln -sfn /var/www/html/router /tmp/a59stub/router'
  .' && ln -sfn /var/www/html/paylist /tmp/a59stub/paylist');
file_put_contents('/tmp/a59stub/payment/midtrans-php-master/Midtrans.php', <<<'STUB'
<?php
namespace Midtrans;
class Config { public static $serverKey; public static $clientKey; public static $isProduction; public static $isSanitized; public static $is3ds; }
class Notification {
    public function getResponse() {
        $f = getenv('A59_PAYLOAD');
        return json_decode((string)file_get_contents($f));
    }
}
STUB);
$mockKey='A59-SANDBOX-FIXTURE-KEY';
$mockPid=(int)shell_exec('A59_MOCK_KEY='.escapeshellarg($mockKey).' nohup php -S 127.0.0.1:18059 /tmp/a59-mock-router.php >/tmp/a59-mock.log 2>&1 & echo $!');
register_shutdown_function(function()use($mockPid){if($mockPid>0)shell_exec('kill '.(int)$mockPid.' 2>/dev/null');});
usleep(800000);
$midRow=$db->query("SELECT serverKey,idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
function mockSet($order,array $cfg){file_put_contents('/tmp/a59-mock-scenario.json',json_encode([$order=>$cfg]));}
function mockCfg($midRow,$gross,$over=[]){
 return array_merge(['gross_amount'=>number_format((float)$gross,2,'.',''),
  'merchant_id'=>$midRow['idMerchant'],'settlement_time'=>date('Y-m-d H:i:s')],$over);
}
function midCb($midRow,$order,$gross,$over=[],$auth=true){
 global $mockKey;
 $grossStr=number_format((float)$gross,2,'.','');
 $payload=array_merge(['order_id'=>$order,'transaction_status'=>'settlement','payment_type'=>'bank_transfer',
  'gross_amount'=>$grossStr,'status_code'=>'200','fraud_status'=>'accept','currency'=>'IDR',
  'merchant_id'=>$midRow['idMerchant'],'settlement_time'=>date('Y-m-d H:i:s')],$over);
 if(!isset($over['signature_key']))
  $payload['signature_key']=hash('sha512',$order.(string)$payload['status_code'].$grossStr.$midRow['serverKey']);
 $pf='/tmp/a59-payload-'.getmypid().'-'.mt_rand().'.json';
 file_put_contents($pf,json_encode($payload));
 $env=$auth
   ? 'PAYLIST_MIDTRANS_STATUS_API_BASE=http://127.0.0.1:18059 PAYLIST_MIDTRANS_STATUS_API_KEY='.escapeshellarg($mockKey).' '
   : 'PAYLIST_MIDTRANS_STATUS_API_BASE= PAYLIST_MIDTRANS_STATUS_API_KEY= ';
 $out=shell_exec($env.'A59_PAYLOAD='.escapeshellarg($pf).' php '.escapeshellarg(__FILE__).' worker-midtrans 2>&1');
 @unlink($pf);
 return trim((string)$out);
}
function plantClaim($db,$amount,$claimTs){
 $acct=paylist_evidence_account();
 $identity='a59-fixture-'.$amount;
 $fp=hash('sha256','a59-fixture-claim-'.$amount);
 $st=$db->prepare("INSERT INTO paylist_spent_claims (account,amount,identity_key,receipt_ref,fingerprint_hash,log_id,payment_id,idtrx,claimed_at) VALUES (?,?,?,NULL,?,0,999999998,'A59-FIXTURE',?)");
 $created=tsDb($claimTs);
 $st->bind_param('sisss',$acct,$amount,$identity,$fp,$created);$st->execute();$st->close();
}
function bindMid($db,$midRow,$suf,$pid,$pel,$base){
 return paylist_cb_checkout_bind($db,'midtrans','A59-TRX-'.$GLOBALS['RUN'].'-'.$suf,$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
}
function orderId($suf){return 'A59-TRX-'.$GLOBALS['RUN'].'-'.$suf;}

// T1 receipt_ref teks = order binding, notif kosong
$pel=955263301;mkPel($db,$pel);$base=989501;$kode=151;$amt=expNom($base,$kode);precheck($db,$amt,'T1');
$pid=mkCand($db,$T,$pel,'T1',$base,$kode,-3600,-3600);
[$bst]=paylist_cb_checkout_bind($db,'midtrans','A59-BIND-'.$RUN.'-T1',$pid,$pel,$base,$amt,'IDR','A59-MERCH');
$lid=mkLogRaw($db,'T1',$amt,time(),null,'A59-BIND-'.$RUN.'-T1');
$rm=paylist_rematch_log($db,$lid,'a59-harness');$lg=logR($db,$lid);
ck('T1 receipt_ref teks notifikasi = order binding TIDAK mengotorisasi pengecualian checkout: karantina nol kredit',
  $bst==='bound' && empty($rm['applied']) && $lg['match_status']==='logged' && paySt($db,$pid)==='UNPAID' && masuk($db,'T1')===0
  && strpos((string)$lg['apply_note'],'notif_time kosong')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
$f=paylist_force_match($db,$lid,'a59-harness','A59BUKTI989501151',$pid,'gopay');
ck('T2 manual release force-match berbukti settle tepat sekali',
  !empty($f['applied']) && paySt($db,$pid)==='PAID' && masuk($db,'T1')===1,
  json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']).' masa='.json_encode(masaPoin($db,$pel)));
$f2=paylist_force_match($db,$lid,'a59-harness','A59BUKTI989501151',$pid,'gopay');
ck('T2b manual release ulang bukti sama: tanpa kredit kedua (exact-once)',
  masuk($db,'T1')===1,json_encode(['applied'=>$f2['applied']??null,'note'=>$f2['note']??'']));

// T3 SLA antrean karantina sintetis
$dur=[];$qIds=[];
for($i=0;$i<12;$i++){
 $pel=955263302+$i;mkPel($db,$pel);$base=989600+$i*10;$kode=160+$i;$amt=expNom($base,$kode);
 $pidQ=mkCand($db,$T,$pel,'Q'.$i,$base,$kode,-3600,-3600);
 $lidQ=mkLogRaw($db,'Q'.$i,$amt,time(),null);
 $t0=microtime(true);
 $rmQ=paylist_rematch_log($db,$lidQ,'a59-harness');
 $lgQ=logR($db,$lidQ);
 $dur[]=(microtime(true)-$t0)*1000;
 $qIds[]=$lidQ;
 if(!empty($rmQ['applied'])||$lgQ['match_status']!=='logged')echo "Q$i BUKAN karantina: ".json_encode($rmQ)."\n";
}
sort($dur);$p50=$dur[intdiv(count($dur),2)];$mx=max($dur);
$qVisible=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (".implode(',',$qIds).") AND match_status='logged' AND applied_at IS NULL AND apply_note LIKE '%notif_time kosong%'");
echo sprintf("SLA-SINTETIS wg n=12 p50=%.1fms max=%.1fms visible=%d/12\n",$p50,$mx,$qVisible);
ck('T3 antrean karantina temporal sintetis 12/12 terlihat durable (logged+alasan), SLA terukur',
  $qVisible===12 && $mx<5000,sprintf('p50=%.1fms max=%.1fms',$p50,$mx));
file_put_contents('/tmp/a59-queue-probe.php',"<?php require '/var/www/html/db_config.php'; \$r=\$conn->query(\"SELECT COUNT(*) n FROM paylist_log WHERE id IN (".implode(',',$qIds).") AND match_status='logged' AND applied_at IS NULL\"); echo \$r->fetch_assoc()['n'];");
$probeOut=trim((string)shell_exec('php /tmp/a59-queue-probe.php 2>&1'));
ck('T3b karantina terlihat dari proses/koneksi baru (durable)',$probeOut==='12',"probe=$probeOut");

// T4 provenance timestamp
$evT=time()-3600;
[$tsNaive]=paylist_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>tsDb($evT)]);
[$tsOff]=paylist_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>(new DateTimeImmutable('@'.$evT))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d\TH:i:s+07:00')]);
[$tsZ]=paylist_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>gmdate('Y-m-d\TH:i:s\Z',$evT)]);
[$tsEmpty]=paylist_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>'']);
[$tsFuture]=paylist_a58_event_ts(['received_at'=>tsDb(time()-7200),'notif_time'=>tsDb(time())]);
[$tsInvalid]=paylist_a58_event_ts(['received_at'=>tsDb(time()),'notif_time'=>'kemarin']);
ck('T4 provenance: naif WIB=+07:00=Z instant sama; kosong/masa depan/invalid tak tepercaya',
  $tsNaive===$evT && $tsOff===$evT && $tsZ===$evT && $tsEmpty===null && $tsFuture===null && $tsInvalid===null,
  "naive=$tsNaive off=$tsOff z=$tsZ ev=$evT");

// C1 gross-up qris karantina, persis settle, duplikat lambat
$pel=955263314;mkPel($db,$pel);$base=989502;$kode=152;
$pid=mkCand($db,$T,$pel,'C1',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'C1',$pid,$pel,$base);
$grossUp=(int)ceil($base/0.993);
mockSet(orderId('C1'),mockCfg($midRow,$grossUp,['payment_type'=>'qris']));
$out=midCb($midRow,orderId('C1'),$grossUp,['payment_type'=>'qris']);
ck('C1 gross-up fee via payment_type tak bertanda tangan karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'C1')===0,"grossUp=$grossUp out=$out");
mockSet(orderId('C1'),mockCfg($midRow,$base,['payment_type'=>'qris']));
$out=midCb($midRow,orderId('C1'),$base,['payment_type'=>'qris']);
ck('C1 nominal persis binding settle tepat sekali',
  paySt($db,$pid)==='PAID' && masuk($db,'C1')===1,"out=$out");
$out=midCb($midRow,orderId('C1'),$base,['payment_type'=>'qris','settlement_time'=>date('Y-m-d H:i:s',time()+86400)]);
ck('C1b pembayaran sama timestamp lebih lambat: tanpa kredit kedua',
  masuk($db,'C1')===1,"out=$out");
// C2 namespace provider/akun
$pel=955263315;mkPel($db,$pel);$base=989503;$kode=153;
$pid=mkCand($db,$T,$pel,'C2',$base,$kode,-3600,-3600);
paylist_cb_checkout_bind($db,'tripay',orderId('C2'),$pid,$pel,$base,$base,'IDR','A59-MERCH');
mockSet(orderId('C2'),mockCfg($midRow,$base));
$out=midCb($midRow,orderId('C2'),$base);
[$bst2,$bwhy2]=paylist_cb_checkout_bind($db,'tripay',orderId('C2'),$pid,$pel,$base,$base,'IDR','MERCH-LAIN');
ck('C2 tabrakan namespace: binding provider lain tidak mengotorisasi Midtrans; akun beda conflict',
  paySt($db,$pid)==='UNPAID' && masuk($db,'C2')===0 && $bst2==='conflict',
  "out=$out bind=$bst2 $bwhy2");
// C3 paid_at payload sesudah klaim, tanpa otoritatif
$pel=955263316;mkPel($db,$pel);$base=989504;$kode=154;
$pid=mkCand($db,$T,$pel,'C3',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'C3',$pid,$pel,$base);
plantClaim($db,$base,time()+7200);
$out=midCb($midRow,orderId('C3'),$base,['settlement_time'=>date('Y-m-d H:i:s',time()+10800)],false);
ck('C3 paid_at payload tak bertanda tangan sesudah klaim TIDAK melewati klaim lintas kanal',
  paySt($db,$pid)==='UNPAID' && masuk($db,'C3')===0,"out=$out");

// H1 tamper status 201
$pel=955263317;mkPel($db,$pel);$base=989507;$kode=157;
$pid=mkCand($db,$T,$pel,'H1',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'H1',$pid,$pel,$base);
mockSet(orderId('H1'),mockCfg($midRow,$base));
$out=midCb($midRow,orderId('H1'),$base,['status_code'=>'201']);
ck('H1 field status diubah (settlement, status_code 201) signature tetap valid: ditolak nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'H1')===0 && strpos($out,'status_code bertanda tangan tidak cocok')!==false,"out=$out");
// H2 currency otoritatif USD
$pel=955263318;mkPel($db,$pel);$base=989508;$kode=158;
$pid=mkCand($db,$T,$pel,'H2',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'H2',$pid,$pel,$base);
mockSet(orderId('H2'),mockCfg($midRow,$base,['currency'=>'USD']));
$out=midCb($midRow,orderId('H2'),$base);
ck('H2 currency callback IDR tetapi otoritatif USD: karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'H2')===0,"out=$out");
// H3 otoritatif pending
$pel=955263319;mkPel($db,$pel);$base=989509;$kode=159;
$pid=mkCand($db,$T,$pel,'H3',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'H3',$pid,$pel,$base);
mockSet(orderId('H3'),mockCfg($midRow,$base,['transaction_status'=>'pending','status_code'=>'201']));
$out=midCb($midRow,orderId('H3'),$base);
ck('H3 status callback settlement tetapi otoritatif pending: karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'H3')===0,"out=$out");
// H4 paid_at tamper lambat, otoritatif sebelum klaim
$pel=955263320;mkPel($db,$pel);$base=989510;$kode=160;
$pid=mkCand($db,$T,$pel,'H4',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'H4',$pid,$pel,$base);
plantClaim($db,$base,time()+7200);
mockSet(orderId('H4'),mockCfg($midRow,$base));
$out=midCb($midRow,orderId('H4'),$base,['settlement_time'=>date('Y-m-d H:i:s',time()+10800)]);
ck('H4 paid_at callback diubah lebih lambat signature valid, otoritatif sebelum klaim: karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'H4')===0,"out=$out");
// H5 otoritatif sesudah klaim lama + duplikat
$pel=955263321;mkPel($db,$pel);$base=989511;$kode=161;
$pid=mkCand($db,$T,$pel,'H5',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'H5',$pid,$pel,$base);
plantClaim($db,$base,time()-7200);
mockSet(orderId('H5'),mockCfg($midRow,$base));
$out=midCb($midRow,orderId('H5'),$base);
$authLog=trim((string)@file_get_contents('/tmp/a59-mock-last-auth.txt'));
ck('H5 Status API terautentikasi cocok + paid_at otoritatif sesudah klaim: settle tepat sekali',
  paySt($db,$pid)==='PAID' && masuk($db,'H5')===1 && $authLog==='AUTH-OK',
  "out=$out mockauth=$authLog");
$out=midCb($midRow,orderId('H5'),$base,['settlement_time'=>date('Y-m-d H:i:s',time()+86400)]);
ck('H5b callback sama paid_at lebih lambat: tanpa kredit kedua',masuk($db,'H5')===1,"out=$out");
// H6 capture challenge otoritatif + tanpa otoritatif
$pel=955263322;mkPel($db,$pel);$base=989512;$kode=162;
$pid=mkCand($db,$T,$pel,'H6',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'H6',$pid,$pel,$base);
mockSet(orderId('H6'),mockCfg($midRow,$base,['transaction_status'=>'capture','fraud_status'=>'challenge','payment_type'=>'credit_card']));
$out=midCb($midRow,orderId('H6'),$base,['transaction_status'=>'capture','fraud_status'=>'accept','payment_type'=>'credit_card']);
ck('H6 fraud_status diubah accept, otoritatif capture-challenge: karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'H6')===0,"out=$out");
$out=midCb($midRow,orderId('H6'),$base,['transaction_status'=>'capture','fraud_status'=>'accept','payment_type'=>'credit_card'],false);
ck('H6b capture tanpa verifikasi otoritatif terkonfigurasi: karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'H6')===0,"out=$out");
// H7 settlement tanpa otoritatif tanpa tabrakan
$pel=955263323;mkPel($db,$pel);$base=989513;$kode=163;
$pid=mkCand($db,$T,$pel,'H7',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'H7',$pid,$pel,$base);
$out=midCb($midRow,orderId('H7'),$base,[],false);
ck('H7 settlement tanpa sumber otoritatif + tanpa tabrakan: settle inti bertanda tangan+binding (residual tercatat)',
  paySt($db,$pid)==='PAID' && masuk($db,'H7')===1,"out=$out");
// H8 payment_type beda otoritatif
$pel=955263324;mkPel($db,$pel);$base=989514;$kode=164;
$pid=mkCand($db,$T,$pel,'H8',$base,$kode,-3600,-3600);
bindMid($db,$midRow,'H8',$pid,$pel,$base);
mockSet(orderId('H8'),mockCfg($midRow,$base,['payment_type'=>'qris']));
$out=midCb($midRow,orderId('H8'),$base,['payment_type'=>'bank_transfer']);
ck('H8 payment_type callback beda otoritatif: karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'H8')===0,"out=$out");

$out1=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
$alert1=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
$snap918b=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
echo "STATE akhir effect=$out1 (awal $out0) alert=$alert1 (awal $alert0) 918=$snap918b\n";
ck('akhir 918/919/920 utuh',$snap918b===3);
clean($db);
$sisa=qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A59-TRX-%'")
     +qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A59-%'")
     +qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan BETWEEN 955263301 AND 955263399");
$cb1=qn($db,"SELECT COUNT(*) n FROM paylist_callback_allocations");
$gen1=qn($db,"SELECT COUNT(*) n FROM paylist_allocation_generations");
ck('fixture non-append-only bersih; residue binding/generasi append-only terhitung',
  $sisa===0,"sisa=$sisa cb_alloc $cb0->$cb1 ledger $gen0->$gen1");
echo "HASIL wg $pass PASS $fail FAIL\n";
exit($fail?1:0);
