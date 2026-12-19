<?php
// Harness Audit58 P0 temporal+callback warganet staging. Fixture
// A58 sintetis, antrean lama tidak di-flush, 918/919/920 utuh.
// Callback lewat HTTP asli php -S lokal container, WA gateway
// diarahkan stub 127.0.0.1:9 (tidak ada kirim live).
error_reporting(E_ALL & ~E_DEPRECATED);
if(($argv[1]??'')==='worker-midtrans'){
    // Handler Midtrans asli; SDK Notification distub membaca payload
    // fixture (SDK asli memanggil api.midtrans.com, DNS container mati).
    // Signature tetap diverifikasi handler terhadap serverKey DB.
    putenv('A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message');
    chdir('/tmp/a58stub/payment');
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
function tsDb($t){return date('Y-m-d H:i:s',$t);} // basis WIB
function clean($db){
 $pids=[];$r=$db->query("SELECT id FROM payment WHERE idtrx LIKE 'A58-TRX-%'");while($x=$r->fetch_assoc())$pids[]=(int)$x['id'];
 $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
 if($pids){
  $db->query("DELETE FROM paylist_allocation_generations WHERE payment_id IN (".$in($pids).")");
  $db->query("DELETE FROM paylist_callback_allocations WHERE target_id IN (".$in($pids).")");
 }
 $db->query("DELETE FROM paylist_callback_allocations WHERE provider_ref LIKE 'A58-%'");
 $ids=[];$r=$db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A58-%'");while($x=$r->fetch_assoc())$ids[]=(int)$x['id'];
 foreach(['paylist_effect_outbox','paylist_alert_outbox','paylist_mikrotik_provisioning','paylist_receipt_claims','paylist_legacy_quarantine_claims','paylist_manual_releases','paylist_evidence_bindings','paylist_evidence_watch','paylist_event_claims'] as $t)
   $db->query("DELETE FROM $t WHERE log_id IN (".$in($ids).")");
 $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN (".$in($ids).") OR payment_id IN (".$in($pids).")");
 $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A58-TRX-%'");
 $db->query("DELETE FROM pemasukan_hotspot WHERE idtrx LIKE 'A58-TRX-%'");
 $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A58-%'");
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'A58-TRX-%'");
 for($try=0;$try<5;$try++){try{$db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 955263201 AND 955263299");break;}catch(Throwable $e){usleep(200000);}}
}
function mkPel($db,$id){$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
 $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES ($id,'A58 Test','New Family 7Mbps','a58$id@example.invalid','','2026-01-01','x','UNPAID','',0,0)");}
function mkCand($db,$T,$pel,$suf,$base,$kode,$birthOff,$genOff,$status='UNPAID'){
 $w=tsDb($T+$birthOff);
 $kodeSql=$kode===null?'NULL':(int)$kode;
 $db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('A58 Test','A58-TRX-$suf','$status','$pel','New Family 7Mbps',$base,$kodeSql,'$w')");
 $pid=(int)$db->insert_id;
 if($genOff!==null && $kode!==null){
  $amt=expNom($base,$kode);$g=tsDb($T+$genOff);
  $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$g')");
 }
 return $pid;}
function mkLogRaw($db,$suf,$amt,$recvTs,$ntRaw,$receiptRef=null){
 $text=$db->real_escape_string('Pembayaran A58'.$suf.' Rp'.$amt);
 $recv=tsDb($recvTs);
 $ntSql=$ntRaw===null?"''":"'".$db->real_escape_string($ntRaw)."'";
 $refSql=$receiptRef===null?'NULL':"'".$db->real_escape_string($receiptRef)."'";
 $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,receipt_ref,dedupe_key,match_status) VALUES ('a58','com.gojek.gopaymerchant',$amt,'A58 notif $suf','$text',$ntSql,'$recv',$refSql,'A58-dedupe-$suf','logged')");
 return (int)$db->insert_id;}
function paySt($db,$id){$r=q1($db,"SELECT status FROM payment WHERE id=$id");return $r['status']??'?';}
function logR($db,$id){return q1($db,"SELECT match_status,matched_id_payment,applied_at,apply_note FROM paylist_log WHERE id=$id");}
function masuk($db,$suf){return qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A58-TRX-$suf'");}
function masaPoin($db,$pel){$r=q1($db,"SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=$pel");return [(int)($r['masa_aktif']??-1),(int)($r['poin']??-1)];}
function precheck($db,$amt,$label){
 ck("$label prakondisi kandidat+ledger bebas",
   count(paylist_find_candidates($db,$amt))===0 && paylist_manual_ledger_hold($db,$amt)===null,
   "amt=$amt kandidat=".count(paylist_find_candidates($db,$amt)));}
clean($db);
$out0=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
$alert0=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
$snap918=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
$gen0=qn($db,"SELECT COUNT(*) n FROM paylist_allocation_generations");
echo "STATE awal effect=$out0 alert=$alert0 918=$snap918 ledger=$gen0\n";
ck('awal 918/919/920 utuh',$snap918===3);

// stub SDK Midtrans untuk worker subprocess
shell_exec('mkdir -p /tmp/a58stub/payment/midtrans-php-master'
  .' && ln -sfn /var/www/html/db_config.php /tmp/a58stub/db_config.php'
  .' && ln -sfn /var/www/html/router /tmp/a58stub/router'
  .' && ln -sfn /var/www/html/paylist /tmp/a58stub/paylist');
file_put_contents('/tmp/a58stub/payment/midtrans-php-master/Midtrans.php', <<<'STUB'
<?php
namespace Midtrans;
class Config { public static $serverKey; public static $clientKey; public static $isProduction; public static $isSanitized; public static $is3ds; }
class Notification {
    public function getResponse() {
        $f = getenv('A58_PAYLOAD');
        return json_decode((string)file_get_contents($f));
    }
}
STUB);
// server HTTP lokal untuk handler Tripay asli, WA stub mati
$serverPid=(int)shell_exec('A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message nohup php -S 127.0.0.1:18058 -t /var/www/html >/tmp/a58-server.log 2>&1 & echo $!');
register_shutdown_function(function()use($serverPid){if($serverPid>0)shell_exec('kill '.(int)$serverPid.' 2>/dev/null');});
usleep(700000);
$midRow=$db->query("SELECT serverKey,idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
$tripRow=$db->query("SELECT privateKey,merchantCode FROM tripay LIMIT 1")->fetch_assoc();
function httpPost($url,$json,$headers=[]){
 $ch=curl_init($url);
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$json,
  CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30,
  CURLOPT_HTTPHEADER=>array_merge(['Content-Type: application/json'],$headers)]);
 $resp=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 return [$code,trim((string)$resp)];
}
function midtransCb($midRow,$order,$gross,$over=[]){
 $grossStr=number_format((float)$gross,2,'.','');
 $payload=array_merge(['order_id'=>$order,'transaction_status'=>'settlement','payment_type'=>'bank_transfer',
  'gross_amount'=>$grossStr,'status_code'=>'200','fraud_status'=>'accept',
  'currency'=>'IDR','merchant_id'=>$midRow['idMerchant'],
  'settlement_time'=>date('Y-m-d H:i:s')],$over);
 if(!isset($over['signature_key']))
  $payload['signature_key']=hash('sha512',$order.'200'.$grossStr.$midRow['serverKey']);
 if(isset($over['currency'])&&$over['currency']===null)unset($payload['currency']);
 $pf='/tmp/a58-payload-'.getmypid().'-'.mt_rand().'.json';
 file_put_contents($pf,json_encode($payload));
 $out=shell_exec('A58_PAYLOAD='.escapeshellarg($pf).' php '.escapeshellarg(__FILE__).' worker-midtrans 2>&1');
 @unlink($pf);
 return [200,trim((string)$out)];
}
function tripayCb($tripRow,$ref,$amt,$over=[]){
 $payload=array_merge(['merchant_ref'=>$ref,'status'=>'PAID','amount_received'=>$amt,'total_amount'=>$amt,
  'fee_customer'=>0,'total_fee'=>0,'payment_method'=>'QRIS','payment_method_code'=>'QRIS',
  'reference'=>'A58-REF','paid_at'=>time()],$over);
 $json=json_encode($payload);
 $sig=hash_hmac('sha256',$json,$tripRow['privateKey']);
 return httpPost('http://127.0.0.1:18058/payment/callback.php',$json,
  ['X-Callback-Signature: '.$sig,'X-Callback-Event: payment_status']);
}

// A1 absent
$pel=955263201;mkPel($db,$pel);$base=989401;$kode=151;$amt=expNom($base,$kode);precheck($db,$amt,'A1');
$pid=mkCand($db,$T,$pel,'A1',$base,$kode,-3600,-3600);
$lid=mkLogRaw($db,'A1',$amt,$T+7200,null);
$rm=paylist_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
ck('A1 notif_time kosong karantina (tanpa fallback received_at) nol kredit',
  empty($rm['applied']) && paySt($db,$pid)==='UNPAID' && masuk($db,'A1')===0
  && strpos((string)$lg['apply_note'],'notif_time kosong')!==false,
  json_encode($rm)." note=".$lg['apply_note']);
$f=paylist_force_match($db,$lid,'a58-harness','A58BUKTI989401151',$pid,'gopay');
ck('A1 force-match berbukti operator settle tepat sekali',
  !empty($f['applied']) && paySt($db,$pid)==='PAID' && masuk($db,'A1')===1 && masaPoin($db,$pel)===[30,10],
  json_encode(['applied'=>$f['applied']??null,'note'=>$f['note']??'']));
// A2 invalid A3 future
foreach([['A2','bukan-waktu','notif_time tidak valid',989402,152],
         ['A3',null,'masa depan',989403,153]] as $i=>[$suf,$nt,$frag,$base,$kode]){
 $pel=955263202+$i;mkPel($db,$pel);$amt=expNom($base,$kode);precheck($db,$amt,$suf);
 $pid=mkCand($db,$T,$pel,$suf,$base,$kode,-3600,-3600);
 $ntRaw=$suf==='A3'?tsDb($T+10800):$nt;
 $lid=mkLogRaw($db,$suf,$amt,$T+7200,$ntRaw);
 $rm=paylist_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
 ck("$suf notif_time ".($suf==='A3'?'masa depan':'invalid')." karantina nol kredit",
   empty($rm['applied']) && paySt($db,$pid)==='UNPAID' && masuk($db,$suf)===0
   && strpos((string)$lg['apply_note'],$frag)!==false,
   json_encode($rm)." note=".$lg['apply_note']);
}
// A4 offset +07 postdated; A4b Z settle
$pel=955263204;mkPel($db,$pel);$base=989404;$kode=154;$amt=expNom($base,$kode);precheck($db,$amt,'A4');
$pid=mkCand($db,$T,$pel,'A4',$base,$kode,30,30);
$ntIso=date('Y-m-d\TH:i:s+07:00',$T);
$lid=mkLogRaw($db,'A4',$amt,$T+7200,$ntIso);
$rm=paylist_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
ck('A4 notif_time offset +07:00 kandidat postdated karantina',
  empty($rm['applied']) && paySt($db,$pid)==='UNPAID' && masuk($db,'A4')===0,
  "nt=$ntIso ".json_encode($rm)." note=".$lg['apply_note']);
$pel=955263205;mkPel($db,$pel);$base=989405;$kode=155;$amt=expNom($base,$kode);precheck($db,$amt,'A4b');
$pid=mkCand($db,$T,$pel,'A4B',$base,$kode,-3600,-3600);
$ntZ=gmdate('Y-m-d\TH:i:s\Z',$T);
$lid=mkLogRaw($db,'A4B',$amt,$T+7200,$ntZ);
$rm=paylist_rematch_log($db,$lid,'a58-harness');
ck('A4b notif_time Z kandidat sebelum event settle sah',
  !empty($rm['applied']) && paySt($db,$pid)==='PAID' && masuk($db,'A4B')===1,
  "nt=$ntZ ".json_encode($rm));
// A5 binding exception; A6 target lain
$pel=955263206;mkPel($db,$pel);$base=989406;$kode=156;$amt=expNom($base,$kode);precheck($db,$amt,'A5');
$pid=mkCand($db,$T,$pel,'A5',$base,$kode,-3600,-3600);
[$bst]=paylist_cb_checkout_bind($db,'midtrans','A58-BIND-A5',$pid,$pel,$base,$amt,'IDR','A58-MERCH');
$lid=mkLogRaw($db,'A5',$amt,time(),null,'A58-BIND-A5');
$rm=paylist_rematch_log($db,$lid,'a58-harness');
ck('A5 notif kosong + binding checkout immutable persis settle sah',
  $bst==='bound' && !empty($rm['applied']) && paySt($db,$pid)==='PAID' && masuk($db,'A5')===1,
  "bind=$bst ".json_encode($rm));
$pel=955263207;mkPel($db,$pel);$base=989407;$kode=157;$amt=expNom($base,$kode);precheck($db,$amt,'A6');
$pid=mkCand($db,$T,$pel,'A6',$base,$kode,-3600,-3600);
$lid=mkLogRaw($db,'A6',$amt,time(),null,'A58-BIND-A5');
$rm=paylist_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
ck('A6 binding target lain: notif kosong tetap karantina nol kredit',
  empty($rm['applied']) && paySt($db,$pid)==='UNPAID' && masuk($db,'A6')===0,
  json_encode($rm)." note=".$lg['apply_note']);
// R1 alloc-lahir nyata
$pel=955263208;mkPel($db,$pel);$base=989408;
$pidR1=mkCand($db,time(),$pel,'R1',$base,null,-3600,null);
$meta=q1($db,"SELECT synced_at FROM paylist_legacy_deny_meta WHERE id=1");
$metaOrig=$meta['synced_at']??null;$kodeR1=null;$allocErr='';
try{
 $db->query("UPDATE paylist_legacy_deny_meta SET synced_at=NOW() WHERE id=1");
 $kodeR1=warganet_alokasi_kode_unik($db,$pidR1,$base);
}catch(Throwable $e){$allocErr=get_class($e).' '.$e->getMessage();}
finally{
 if($metaOrig!==null){$st=$db->prepare("UPDATE paylist_legacy_deny_meta SET synced_at=? WHERE id=1");$st->bind_param('s',$metaOrig);$st->execute();$st->close();}
}
$metaAfter=q1($db,"SELECT synced_at FROM paylist_legacy_deny_meta WHERE id=1");
$genR1=q1($db,"SELECT kind,kode_unik,expected_nominal,allocated_at FROM paylist_allocation_generations WHERE payment_id=$pidR1 ORDER BY id DESC LIMIT 1");
ck('R1 alloc-lahir nyata: alokator memberi kode + generasi alloc; deny meta dipulihkan persis',
  $kodeR1!==null && $genR1 && $genR1['kind']==='alloc' && (int)$genR1['kode_unik']===(int)$kodeR1
  && (int)$genR1['expected_nominal']===expNom($base,(int)$kodeR1)
  && ($metaAfter['synced_at']??null)===$metaOrig,
  "kode=".json_encode($kodeR1)." gen=".json_encode($genR1)." err=$allocErr metaOrig=$metaOrig metaAfter=".($metaAfter['synced_at']??'?'));
if($kodeR1!==null){
 $amtR1=expNom($base,(int)$kodeR1);$ev=time()+3;
 $lid=mkLogRaw($db,'R1',$amtR1,$ev,tsDb($ev));
 $rm=paylist_rematch_log($db,$lid,'a58-harness');
 ck('R1 event sesudah alloc-lahir settle sah tepat sekali',
   !empty($rm['applied']) && paySt($db,$pidR1)==='PAID' && masuk($db,'R1')===1,json_encode($rm));
}
// R2 release guard reaktivasi + reissue nominal sama
$pelA=955263209;$pelB=955263210;mkPel($db,$pelA);mkPel($db,$pelB);
$base=989409;$kode=159;$amt=expNom($base,$kode);precheck($db,$amt,'R2');
$pidA=mkCand($db,$T,$pelA,'R2A',$base,$kode,-7200,-7200,'PAID');
$metaG=q1($db,"SELECT synced_at FROM paylist_legacy_deny_meta WHERE id=1");
$metaGOrig=$metaG['synced_at']??null;
try{
 $db->query("UPDATE paylist_legacy_deny_meta SET synced_at=NOW() WHERE id=1");
 $guard=warganet_guard_reaktivasi($db,$pidA);
}finally{
 if($metaGOrig!==null){$st=$db->prepare("UPDATE paylist_legacy_deny_meta SET synced_at=? WHERE id=1");$st->bind_param('s',$metaGOrig);$st->execute();$st->close();}
}
$rowA=q1($db,"SELECT status,kode_unik FROM payment WHERE id=$pidA");
$genRel=q1($db,"SELECT kind FROM paylist_allocation_generations WHERE payment_id=$pidA ORDER BY id DESC LIMIT 1");
ck('R2 guard reaktivasi nyata melepas kode + baris generasi release',
  $rowA && $rowA['status']==='UNPAID' && $rowA['kode_unik']===null && ($genRel['kind']??'')==='release',
  "guard=".json_encode($guard)." row=".json_encode($rowA)." gen=".json_encode($genRel));
$pidB=mkCand($db,$T,$pelB,'R2B',$base,$kode,-60,-60);
$lid=mkLogRaw($db,'R2',$amt,$T+7200,tsDb($T-1800));
$rm=paylist_rematch_log($db,$lid,'a58-harness');$lg=logR($db,$lid);
ck('R2 event sebelum B hasil reissue lahir karantina, B nol kredit',
  empty($rm['applied']) && paySt($db,$pidB)==='UNPAID' && masuk($db,'R2B')===0,
  json_encode($rm)." note=".$lg['apply_note']);
$lid2=mkLogRaw($db,'R2X',$amt,$T+7200,null);
$rm2=paylist_rematch_log($db,$lid2,'a58-harness');$lg2=logR($db,$lid2);
$candB=paylist_find_candidates($db,$amt);
$clsB=null;
foreach($candB as $h){if((int)$h['id']===$pidB)$clsB=paylist_a57_temporal_classify($db,['received_at'=>tsDb($T+7200),'notif_time'=>'','receipt_ref'=>null],$h,$amt);}
ck('R2b delayed first delivery tanpa notif_time ke B tidak settle (tombstone guard menutup nominal reissue)',
  empty($rm2['applied']) && paySt($db,$pidB)==='UNPAID' && masuk($db,'R2B')===0
  && (strpos((string)$lg2['apply_note'],'notif_time kosong')!==false || count($candB)===0),
  json_encode($rm2)." note=".$lg2['apply_note']." kandidat=".count($candB)." cls=".json_encode($clsB));

// ===== Callback HTTP =====
// C1 tanpa binding
$pel=955263211;mkPel($db,$pel);$base=989410;$kode=160;
$pid=mkCand($db,$T,$pel,'C1',$base,$kode,-3600,-3600);
[$code,$resp]=midtransCb($midRow,'A58-TRX-C1',$base);
ck('C1 callback Midtrans tanpa binding checkout karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'C1')===0,"http=$code resp=".mb_substr($resp,0,160));
// C2 binding +10000 lalu persis + duplikat
$pel=955263212;mkPel($db,$pel);$base=989411;$kode=161;
$pid=mkCand($db,$T,$pel,'C2',$base,$kode,-3600,-3600);
[$bst]=paylist_cb_checkout_bind($db,'midtrans','A58-TRX-C2',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
[$code,$resp]=midtransCb($midRow,'A58-TRX-C2',$base+10000);
ck('C2 nominal +10000 karantina nol kredit',
  $bst==='bound' && paySt($db,$pid)==='UNPAID' && masuk($db,'C2')===0,"http=$code resp=".mb_substr($resp,0,160));
[$code,$resp]=midtransCb($midRow,'A58-TRX-C2',$base);
ck('C2 nominal persis binding settle tepat sekali',
  paySt($db,$pid)==='PAID' && masuk($db,'C2')===1 && masaPoin($db,$pel)===[30,10],
  "http=$code resp=".mb_substr($resp,0,160));
[$code,$resp]=midtransCb($midRow,'A58-TRX-C2',$base);
ck('C2 duplikat persis tanpa kredit kedua',
  masuk($db,'C2')===1 && masaPoin($db,$pel)===[30,10],"http=$code");
// C3 varian karantina HTTP + unit akun
$pel=955263213;mkPel($db,$pel);$base=989412;$kode=162;
$pid=mkCand($db,$T,$pel,'C3',$base,$kode,-3600,-3600);
paylist_cb_checkout_bind($db,'midtrans','A58-TRX-C3',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
midtransCb($midRow,'A58-TRX-C3',$base+1);
midtransCb($midRow,'A58-TRX-C3',$base,['currency'=>'USD']);
midtransCb($midRow,'A58-TRX-C3',$base,['currency'=>null]);
midtransCb($midRow,'A58-TRX-C3',$base,['merchant_id'=>'MERCHANT-SALAH']);
$rowC3=q1($db,"SELECT id,tagihan,kode_unik FROM payment WHERE id=$pid");
$allocC3=paylist_cb_alloc_lookup($db,'midtrans','A58-TRX-C3');
[$okU1]=paylist_cb_exact_check($rowC3,$base,$allocC3,['merchant_account'=>'','merchant_field_ok'=>true,'currency_present'=>true,'currency_required'=>true,'paid_at_ts'=>time()]);
[$okU2]=paylist_cb_exact_check($rowC3,$base,$allocC3,['merchant_account'=>'MERCH-LAIN','merchant_field_ok'=>true,'currency_present'=>true,'currency_required'=>true,'paid_at_ts'=>time()]);
ck('C3 +1/USD/currency hilang/merchant beda (HTTP) + akun kosong/beda (unit) karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'C3')===0 && $okU1===false && $okU2===false,
  "unitAkunKosong=".json_encode($okU1)." unitAkunBeda=".json_encode($okU2));
[$code,$resp]=midtransCb($midRow,'A58-TRX-C3',$base);
ck('C3 callback benar sesudah karantina settle tepat sekali',
  paySt($db,$pid)==='PAID' && masuk($db,'C3')===1,"http=$code resp=".mb_substr($resp,0,120));
// C4 referensi berubah
$pel=955263214;mkPel($db,$pel);$base=989413;$kode=163;
$pid=mkCand($db,$T,$pel,'C4',$base,$kode,-3600,-3600);
paylist_cb_checkout_bind($db,'midtrans','A58-REF-ASLI-C4',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
[$code,$resp]=midtransCb($midRow,'A58-TRX-C4',$base);
ck('C4 referensi berubah tanpa binding checkout karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'C4')===0,"http=$code resp=".mb_substr($resp,0,160));
// C5 uang sama >600
$pel=955263215;mkPel($db,$pel);$base=989414;$kode=164;
$pid=mkCand($db,$T,$pel,'C5',$base,$kode,-3600,-3600);
paylist_cb_checkout_bind($db,'midtrans','A58-TRX-C5',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
$db->query("UPDATE paylist_callback_allocations SET created_at='".tsDb(time()-10800)."' WHERE provider_ref='A58-TRX-C5'");
$claimTs=time()-7200;
$fp=hash('sha256','a58-fixture-claim-'.$base);
$st=$db->prepare("INSERT INTO paylist_spent_claims (account,amount,identity_key,receipt_ref,fingerprint_hash,log_id,payment_id,idtrx,claimed_at) VALUES ('warganet',?,'a58-fixture-other',NULL,?,0,999999998,'A58-OTHER',?)");
$claimed=tsDb($claimTs);$st->bind_param('iss',$base,$fp,$claimed);$st->execute();$st->close();
[$code,$resp]=midtransCb($midRow,'A58-TRX-C5',$base,['settlement_time'=>date('Y-m-d H:i:s',$claimTs-60)]);
ck('C5 uang sama tertunda >600dtk (paid_at sebelum klaim lama) karantina nol kredit',
  paySt($db,$pid)==='UNPAID' && masuk($db,'C5')===0,"http=$code resp=".mb_substr($resp,0,160));
[$code,$resp]=midtransCb($midRow,'A58-TRX-C5',$base);
ck('C5b uang berbeda paid_at sesudah klaim lama settle tepat sekali',
  paySt($db,$pid)==='PAID' && masuk($db,'C5')===1,"http=$code resp=".mb_substr($resp,0,120));
// C6 gross-up QRIS
$pel=955263216;mkPel($db,$pel);$base=989415;$kode=165;
$pid=mkCand($db,$T,$pel,'C6',$base,$kode,-3600,-3600);
paylist_cb_checkout_bind($db,'midtrans','A58-TRX-C6',$pid,$pel,$base,$base,'IDR',(string)$midRow['idMerchant']);
$gross=(int)ceil($base/0.993);
midtransCb($midRow,'A58-TRX-C6',$gross+1,['payment_type'=>'qris']);
$stMid=paySt($db,$pid);
midtransCb($midRow,'A58-TRX-C6',$gross,['payment_type'=>'qris']);
ck('C6 gross-up QRIS +1 karantina, persis settle',
  $stMid==='UNPAID' && paySt($db,$pid)==='PAID' && masuk($db,'C6')===1,"gross=$gross");
// C7 EXPIRED Tripay perilaku staging saat ini
$pel=955263217;mkPel($db,$pel);$base=989416;$kode=166;
$pid=mkCand($db,$T,$pel,'C7',$base,$kode,-3600,-3600,'EXPIRED');
$db->query("UPDATE payment SET expired_at='".gmdate('Y-m-d H:i:s',time()-3600)."' WHERE id=$pid");
$hasSnap=$db->query("SHOW COLUMNS FROM payment LIKE 'merchant_id_snapshot'")->num_rows>0;
if($hasSnap)$db->query("UPDATE payment SET merchant_id_snapshot='__default__' WHERE id=$pid");
paylist_cb_checkout_bind($db,'tripay','A58-TRX-C7',$pid,$pel,$base,$base,'IDR',(string)$tripRow['merchantCode']);
$rowC7=q1($db,"SELECT status,kode_unik,expired_at,code_retired_at,nama_mitra FROM payment WHERE id=$pid");
$eligC7=paylist_d36_row_eligible($db,$rowC7);
[$code,$resp]=tripayCb($tripRow,'A58-TRX-C7',$base);
ck('C7 EXPIRED eligible D36 Tripay perilaku staging saat ini settle (kebijakan pending owner)',
  paySt($db,$pid)==='PAID' && masuk($db,'C7')===1,"elig=".json_encode($eligC7)." row=".json_encode($rowC7)." http=$code resp=".mb_substr($resp,0,160));

$out1=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
$alert1=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
$snap918b=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
echo "STATE akhir effect=$out1 (awal $out0) alert=$alert1 (awal $alert0) 918=$snap918b\n";
ck('akhir 918/919/920 utuh',$snap918b===3);
clean($db);
$sisa=qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A58-TRX-%'")
     +qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A58-%'")
     +qn($db,"SELECT COUNT(*) n FROM paylist_callback_allocations WHERE provider_ref LIKE 'A58-%'")
     +qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan BETWEEN 955263201 AND 955263299");
$gen1=qn($db,"SELECT COUNT(*) n FROM paylist_allocation_generations");
ck('fixture bersih, ledger generasi kembali awal',$sisa===0 && $gen1===$gen0,"sisa=$sisa ledger $gen0->$gen1");
echo "HASIL wg $pass PASS $fail FAIL\n";
exit($fail?1:0);
