<?php
// Harness Audit57 callback warganet staging — handler nyata.
// Midtrans status-handler asli (stub Notification verifikasi signature),
// Tripay HTTP asli callback.php php -S lokal, QRIS matcher/apply asli.
// WA stub 127.0.0.1:9. Fixture A57 dibersihkan; 918/919/920 dilestarikan.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors','1');
$mode=$argv[1]??'main';
if($mode==='worker-midtrans'){
    // order gross [status] [delay_ms] [sig:ok|salah] [currency] [merchant:ok|salah]
    $order=$argv[2];$gross=$argv[3];$tstatus=$argv[4]??'settlement';$delay=(int)($argv[5]??0);
    $sigMode=$argv[6]??'ok';$currency=$argv[7]??'IDR';$merchMode=$argv[8]??'ok';
    if($delay>0)usleep($delay*1000);
    require '/var/www/html/db_config.php';
    $row=$conn->query("SELECT serverKey,idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
    $sig=hash('sha512',$order.'200'.$gross.$row['serverKey']);
    if($sigMode==='salah')$sig=str_repeat('0',128);
    $payload=['order_id'=>$order,'transaction_status'=>$tstatus,'payment_type'=>'bank_transfer',
      'gross_amount'=>$gross,'status_code'=>'200','signature_key'=>$sig,'fraud_status'=>'accept',
      'currency'=>$currency,'merchant_id'=>$merchMode==='salah'?'MERCHANT-SALAH':$row['idMerchant']];
    $pf='/tmp/a57-payload-'.getmypid().'.json';file_put_contents($pf,json_encode($payload));
    putenv('A57_PAYLOAD='.$pf);putenv('A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message');
    chdir('/tmp/a57/payment');
    $t0=microtime(true);
    include '/var/www/html/payment/status-handler.php';
    echo "\nWORKER-MIDTRANS-SELESAI ms=".(int)((microtime(true)-$t0)*1000)." http=".http_response_code()."\n";
    exit(0);
}
if($mode==='worker-apply'){
    $logId=(int)$argv[2];$delay=(int)($argv[3]??0);if($delay>0)usleep($delay*1000);
    require '/var/www/html/db_config.php';
    require_once '/var/www/html/paylist/paylist_apply.php';
    $r=paylist_apply_payment($conn,$logId);
    echo json_encode(['applied'=>!empty($r['applied']),'attempts'=>$r['attempts']??null,'note'=>mb_substr((string)($r['note']??''),0,200)])."\n";
    exit(0);
}
if($mode==='worker-manualclaim'){
    // Penulis manual nyata di level klaim: paylist_manual_claim_plant
    // dalam transaksi, tahan kunci nominal $holdMs.
    $amount=(int)$argv[2];$payId=(int)$argv[3];$idtrx=$argv[4];$holdMs=(int)($argv[5]??0);
    require '/var/www/html/db_config.php';
    require_once '/var/www/html/paylist/paylist_match.php';
    $conn->query("SET @paylist_writer_version = 2");
    $conn->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $conn->begin_transaction();
    [$st,$info]=paylist_manual_claim_plant($conn,$amount,$payId,$idtrx);
    echo "MANUALCLAIM $st\n";fflush(STDOUT);
    if($holdMs>0)usleep($holdMs*1000);
    $conn->commit();
    echo "MANUALCLAIM-COMMIT\n";exit(0);
}
if($mode==='worker-competitor'){
    // Pesaing deadlock: pegang pelanggan, lalu minta kunci nominal
    // yang dipegang callback (callback menunggu pelanggan).
    $pelId=$argv[2];$amount=(int)$argv[3];$signal=$argv[4];
    require '/var/www/html/db_config.php';
    require_once '/var/www/html/paylist/paylist_match.php';
    $conn->query("SET @paylist_writer_version = 2");
    $conn->begin_transaction();
    $st=$conn->prepare("SELECT id_pelanggan FROM pelanggan WHERE id_pelanggan=? FOR UPDATE");
    $st->bind_param('s',$pelId);$st->execute();$st->get_result()->fetch_assoc();$st->close();
    file_put_contents($signal,'1');
    usleep(700000);
    try{
        paylist_amount_lock_acquire($conn,$amount);
        $conn->commit();echo "COMPETITOR commit\n";
    }catch(Throwable $e){
        try{$conn->rollback();}catch(Throwable $i){}
        echo "COMPETITOR rollback errno=".(int)$e->getCode()."\n";
    }
    exit(0);
}
// main
require '/var/www/html/db_config.php';
$db=$conn;$db->query("SET @paylist_writer_version = 2");
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';
$RUN='A57'.date('His').random_int(100,999);
$pass=0;$fail=0;$deadlockHits=0;
function cek($label,$cond,$detail=''){global $pass,$fail;if($cond){$pass++;echo "PASS $label".($detail!==''?" — $detail":'')."\n";}else{$fail++;echo "FAIL $label".($detail!==''?" — $detail":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){$b=(int)ceil((float)$b);return $b+(int)ceil($b*0.007)+(int)$k;}
$pelIds=[];$payIds=[];$logIds=[];$idtrxs=[];$amounts=[];$mitraIds=[];$seq=0;
$effect0=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
$alert0=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
function snap918($db){$r=$db->query("SELECT id,match_status,applied_at,amount FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");$o=[];while($x=$r->fetch_assoc())$o[]=$x;return json_encode($o);}
$snap0=snap918($db);
echo "RUN $RUN effect0=$effect0 alert0=$alert0\n";
function buatPel($db,$RUN,&$seq,&$pelIds){
  $seq++;$id=957100000+(crc32($RUN)%800000)+$seq*11;
  while(qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=$id")>0)$id++;
  $nama=$RUN.' Pel '.$seq;$nohp='62857'.str_pad((string)(crc32($RUN)%1000000),6,'0',STR_PAD_LEFT).$seq;
  $st=$db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES (?,?, 'New Family 7Mbps','',?,'2026-01-01','x','UNPAID','',0,0)");
  $st->bind_param('iss',$id,$nama,$nohp);$st->execute();$st->close();$pelIds[]=$id;return [$id,$nama,$nohp];
}
function buatPay($db,$RUN,$pelId,$nama,$status,$base,$kode,&$payIds,&$idtrxs,&$seq,$layanan='New Family 7Mbps',$expiredSql=null,$retiredSql=null,$idtrxForce=null,$waktuSql='(NOW() - INTERVAL 2 HOUR)'){
  $seq++;$idtrx=$idtrxForce??($RUN.'-TRX-'.$seq);
  $st=$db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,expired_at,code_retired_at,waktu) VALUES (?,?,?,?,?,?,?,?,?,$waktuSql)");
  $pelStr=(string)$pelId;$st->bind_param('sssssiiss',$nama,$idtrx,$status,$pelStr,$layanan,$base,$kode,$expiredSql,$retiredSql);
  $st->execute();$id=(int)$st->insert_id;$st->close();$payIds[]=$id;if(!in_array($idtrx,$idtrxs,true))$idtrxs[]=$idtrx;
  // Bukti generasi alokasi temporal (pekerja audit57 temporal):
  // kandidat QRIS sah lahir+teralokasi sebelum event.
  if($kode!==null && $db->query("SHOW TABLES LIKE 'paylist_allocation_generations'")->num_rows>0){
    $amtGen=expNom($base,$kode);
    $g=$db->prepare("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES (?,?,?,'alloc',NOW()-INTERVAL 2 HOUR)");
    $g->bind_param('iii',$id,$kode,$amtGen);$g->execute();$g->close();
  }
  return [$id,$idtrx];
}
function buatLog($db,$RUN,$amount,&$logIds,&$seq){
  $seq++;$dedupe=$RUN.'-dedupe-'.$seq;$title=$RUN.' notif '.$seq;$text='Pembayaran '.$RUN.' seq '.$seq.' Rp'.$amount;
  $nt=date('Y-m-d H:i:s');
  $st=$db->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status) VALUES ('a57-harness','com.gojek.gopaymerchant',?,?,?,?,?,'logged')");
  $st->bind_param('issss',$amount,$title,$text,$nt,$dedupe);$st->execute();$id=(int)$st->insert_id;$st->close();$logIds[]=$id;return [$id,$dedupe];
}
function state($db,$payId,$pelId,$idtrx){
  $p=q1($db,"SELECT status FROM payment WHERE id=".(int)$payId);
  $pel=q1($db,"SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=".(int)$pelId);
  $n=qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='".$db->real_escape_string($idtrx)."'");
  return [$p['status']??'?',(int)($pel['masa_aktif']??-1),(int)($pel['poin']??-1),$n];
}
function alloc($db,$provider,$ref){
  $st=$db->prepare("SELECT state,target_id,reason FROM paylist_callback_allocations WHERE provider=? AND provider_ref=? ORDER BY id_pelanggan LIMIT 1");
  $st->bind_param('ss',$provider,$ref);$st->execute();$r=$st->get_result()->fetch_assoc();$st->close();return $r;
}
function precheck($db,$amount,$label){
  $cand=count(paylist_find_candidates($db,$amount));
  $claims=qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE account='warganet' AND amount=$amount");
  cek("$label prakondisi kandidat/klaim bebas",$cand===0&&$claims===0,"amt=$amount kandidat=$cand klaim=$claims");
}
$self=__FILE__;
function jalan($cmd){global $deadlockHits;$out=shell_exec($cmd.' 2>&1');if(stripos((string)$out,'deadlock')!==false||strpos((string)$out,'1213')!==false)$deadlockHits++;return (string)$out;}
function midtrans($self,$idtrx,$gross,$status='settlement',$delay=0,$sig='ok',$currency='IDR',$merch='ok'){
  return jalan('A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrx).' '.escapeshellarg($gross).' '.escapeshellarg($status).' '.(int)$delay.' '.escapeshellarg($sig).' '.escapeshellarg($currency).' '.escapeshellarg($merch));
}
$tripayKey=$db->query("SELECT privateKey FROM tripay LIMIT 1")->fetch_assoc()['privateKey'];
function tripay($key,$idtrx,$amount,$status='PAID',$sigOk=true,$extra=[]){
  $json=json_encode(array_merge(['merchant_ref'=>$idtrx,'status'=>$status,'amount_received'=>$amount,'total_amount'=>$amount,'payment_method'=>'QRIS','reference'=>'A57-REF'],$extra));
  $sig=$sigOk?hash_hmac('sha256',$json,$key):str_repeat('0',64);
  $ch=curl_init('http://127.0.0.1:18057/payment/callback.php');
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$json,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>60,
    CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Callback-Signature: '.$sig,'X-Callback-Event: payment_status']]);
  $resp=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
  return [$code,trim((string)$resp)];
}
$baseSeq=1200000+(crc32($RUN)%40000);
function nextBase(&$baseSeq){$baseSeq+=137;return $baseSeq;}
try{
// 1 EXPIRED eligible Midtrans settle tepat sekali + duplikat
$base=nextBase($baseSeq);$kode=571;$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;precheck($db,$amt,'S1');
[$pel,$nama]=buatPel($db,$RUN,$seq,$pelIds);
$expUtc=gmdate('Y-m-d H:i:s',time()-3600);
[$pay,$idtrx]=buatPay($db,$RUN,$pel,$nama,'EXPIRED',$base,$kode,$payIds,$idtrxs,$seq,'New Family 7Mbps',$expUtc);
$out=midtrans($self,$idtrx,number_format($amt,2,'.',''));
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);$al=alloc($db,'midtrans',$idtrx);
cek('S1 EXPIRED eligible Midtrans settle tepat sekali', $stt==='PAID'&&$n===1&&$masa===30&&$poin===10&&($al['state']??'')==='settled'&&(int)($al['target_id']??0)===$pay,
  "status=$stt n=$n masa=$masa poin=$poin alloc=".json_encode($al));
$out=midtrans($self,$idtrx,number_format($amt,2,'.',''));
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('S1b duplikat callback idempoten', $stt==='PAID'&&$n===1&&$masa===30,"n=$n masa=$masa");
$claimsCb=qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE payment_id=$pay AND identity_key LIKE 'callback-ledger:%'");
cek('S1c klaim spent callback tertanam (dasar+harapan)', $claimsCb>=2,"klaim=$claimsCb");

// 2 EXPIRED tidak eligible Tripay (expired_at hilang) karantina
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;precheck($db,$amt,'S2');
[$pel,$nama]=buatPel($db,$RUN,$seq,$pelIds);
[$pay,$idtrx]=buatPay($db,$RUN,$pel,$nama,'EXPIRED',$base,$kode,$payIds,$idtrxs,$seq);
[$code,$resp]=tripay($tripayKey,$idtrx,$amt);
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);$al=alloc($db,'tripay',$idtrx);
cek('S2 EXPIRED expired_at hilang Tripay karantina tanpa kredit', $stt==='EXPIRED'&&$n===0&&$masa===0&&($al['state']??'')==='quarantined',
  "http=$code resp=".mb_substr($resp,0,120)." alloc=".json_encode($al));
[$code,$resp]=tripay($tripayKey,$idtrx,$amt);
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('S2b ulangan karantina tetap nol kredit', $stt==='EXPIRED'&&$n===0&&$masa===0,"n=$n");

// 3 EXPIRED retired + CANCEL karantina
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;
[$pel,$nama]=buatPel($db,$RUN,$seq,$pelIds);
[$pay,$idtrx]=buatPay($db,$RUN,$pel,$nama,'EXPIRED',$base,$kode,$payIds,$idtrxs,$seq,'New Family 7Mbps',gmdate('Y-m-d H:i:s',time()-40*86400),gmdate('Y-m-d H:i:s',time()-10*86400));
midtrans($self,$idtrx,number_format($amt,2,'.',''));
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);$al=alloc($db,'midtrans',$idtrx);
cek('S3 EXPIRED retired karantina', $stt==='EXPIRED'&&$n===0&&$masa===0&&($al['state']??'')==='quarantined',"status=$stt n=$n");
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;
[$pel,$nama]=buatPel($db,$RUN,$seq,$pelIds);
[$pay,$idtrx]=buatPay($db,$RUN,$pel,$nama,'CANCEL',$base,$kode,$payIds,$idtrxs,$seq);
[$code,$resp]=tripay($tripayKey,$idtrx,$amt);
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('S3b CANCEL Tripay karantina (bukan status<>PAID luas)', $stt==='CANCEL'&&$n===0&&$masa===0,"status=$stt n=$n resp=".mb_substr($resp,0,100));

// 4 signature salah kedua handler
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;
[$pel,$nama]=buatPel($db,$RUN,$seq,$pelIds);
[$pay,$idtrx]=buatPay($db,$RUN,$pel,$nama,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
$out=midtrans($self,$idtrx,number_format($amt,2,'.',''),'settlement',0,'salah');
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('S4 signature Midtrans salah ditolak tanpa kredit/alokasi', $stt==='UNPAID'&&$n===0&&alloc($db,'midtrans',$idtrx)===null,"out=".mb_substr(preg_replace('/\s+/',' ',$out),0,140));
[$code,$resp]=tripay($tripayKey,$idtrx,$amt,'PAID',false);
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('S4b signature Tripay salah 403 tanpa kredit/alokasi', $code===403&&$stt==='UNPAID'&&$n===0&&alloc($db,'tripay',$idtrx)===null,"http=$code");

// 5 nominal beda + mata uang/merchant beda
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;
[$pel,$nama]=buatPel($db,$RUN,$seq,$pelIds);
[$pay,$idtrx]=buatPay($db,$RUN,$pel,$nama,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
midtrans($self,$idtrx,number_format($base-5000,2,'.',''));
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);$al=alloc($db,'midtrans',$idtrx);
cek('S5 nominal kurang Midtrans karantina', $stt==='UNPAID'&&$n===0&&($al['state']??'')==='quarantined',"status=$stt n=$n");
[$code,$resp]=tripay($tripayKey,$idtrx,$amt+50000);
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('S5b nominal lebih jauh Tripay karantina', $stt==='UNPAID'&&$n===0,"resp=".mb_substr($resp,0,100));
midtrans($self,$idtrx,number_format($amt,2,'.',''),'settlement',0,'ok','USD');
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('S5c mata uang bukan IDR karantina', $stt==='UNPAID'&&$n===0,"status=$stt");
midtrans($self,$idtrx,number_format($amt,2,'.',''),'settlement',0,'ok','IDR','salah');
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('S5d merchant beda karantina', $stt==='UNPAID'&&$n===0,"status=$stt");
// sesudah karantina, callback benar atas tagihan sama boleh settle sekali
midtrans($self,$idtrx,number_format($amt,2,'.',''));
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);$al=alloc($db,'midtrans',$idtrx);
cek('S5e callback benar sesudah karantina settle tepat sekali', $stt==='PAID'&&$n===1&&$masa===30&&($al['state']??'')==='settled',"status=$stt n=$n");

// 6 tagihan beda: referensi sama menunjuk baris idtrx ganda lebih baru
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;precheck($db,$amt,'S6');
[$pelA,$namaA]=buatPel($db,$RUN,$seq,$pelIds);
[$payA,$idtrx]=buatPay($db,$RUN,$pelA,$namaA,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
[$code,$resp]=tripay($tripayKey,$idtrx,$amt);
[$sttA,$masaA,$poinA,$nA]=state($db,$payA,$pelA,$idtrx);
[$pelB,$namaB]=buatPel($db,$RUN,$seq,$pelIds);
[$payB,$idtrxB]=buatPay($db,$RUN,$pelB,$namaB,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq,'New Family 7Mbps',null,null,$idtrx,'(NOW() - INTERVAL 1 HOUR)');
[$code,$resp]=tripay($tripayKey,$idtrx,$amt);
[$sttB,$masaB,$poinB,$nB]=state($db,$payB,$pelB,$idtrx);
cek('S6 referensi sama tagihan beda ditolak, B nol kredit', $sttA==='PAID'&&$nA===1&&$sttB==='UNPAID'&&$masaB===0,
  "A=$sttA/$nA B=$sttB masaB=$masaB resp=".mb_substr($resp,0,120));

// 6b idtrx ganda ambigu tanpa alokasi: karantina, tidak menebak terbaru
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;
[$pelA,$namaA]=buatPel($db,$RUN,$seq,$pelIds);
[$payA,$idtrx]=buatPay($db,$RUN,$pelA,$namaA,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
[$pelB,$namaB]=buatPel($db,$RUN,$seq,$pelIds);
[$payB,$idtrxB]=buatPay($db,$RUN,$pelB,$namaB,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq,'New Family 7Mbps',null,null,$idtrx,'(NOW() - INTERVAL 1 HOUR)');
[$code,$resp]=tripay($tripayKey,$idtrx,$amt);
[$sttA,$masaA,$poinA,$nA]=state($db,$payA,$pelA,$idtrx);
[$sttB,$masaB,$poinB,$nB]=state($db,$payB,$pelB,$idtrx);
$alloc6b=alloc($db,'tripay',$idtrx);
cek('S6b idtrx ganda ambigu karantina nol kredit keduanya',
  $sttA==='UNPAID'&&$sttB==='UNPAID'&&$masaA===0&&$masaB===0&&strpos($resp,'quarantined')!==false&&$alloc6b&&strpos((string)$alloc6b['reason'],'ambigu')!==false,
  "resp=".mb_substr(preg_replace('/\s+/',' ',$resp),0,80)." alloc=".json_encode($alloc6b));

// 7 callback commit sebelum cek QRIS: B tidak retarget
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;precheck($db,$amt,'S7');
[$pelA,$namaA]=buatPel($db,$RUN,$seq,$pelIds);
[$payA,$idtrxA]=buatPay($db,$RUN,$pelA,$namaA,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
midtrans($self,$idtrxA,number_format($amt,2,'.',''));
[$pelB,$namaB]=buatPel($db,$RUN,$seq,$pelIds);
[$payB,$idtrxB]=buatPay($db,$RUN,$pelB,$namaB,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
[$log,$dedupe]=buatLog($db,$RUN,$amt,$logIds,$seq);
$m=paylist_match_notification($db,$log);
$applied=false;
if(($m['status']??'')==='matched'){$r=paylist_apply_payment($db,$log);$applied=!empty($r['applied']);}
[$sttB,$masaB,$poinB,$nB]=state($db,$payB,$pelB,$idtrxB);
$lg=q1($db,"SELECT match_status,apply_note FROM paylist_log WHERE id=$log");
cek('S7 callback commit sebelum cek QRIS: B karantina nol kredit', !$applied&&$sttB==='UNPAID'&&$nB===0&&$masaB===0,
  "match=".json_encode($m)." log=".json_encode($lg));

// 8 callback commit sesudah cek QRIS (log matched B): apply B tertahan
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;precheck($db,$amt,'S8');
[$pelB,$namaB]=buatPel($db,$RUN,$seq,$pelIds);
[$payB,$idtrxB]=buatPay($db,$RUN,$pelB,$namaB,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
[$log,$dedupe]=buatLog($db,$RUN,$amt,$logIds,$seq);
$m=paylist_match_notification($db,$log);
[$pelA,$namaA]=buatPel($db,$RUN,$seq,$pelIds);
[$payA,$idtrxA]=buatPay($db,$RUN,$pelA,$namaA,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
midtrans($self,$idtrxA,number_format($amt,2,'.',''));
$r=paylist_apply_payment($db,$log);
[$sttA,$masaA,$poinA,$nA]=state($db,$payA,$pelA,$idtrxA);
[$sttB,$masaB,$poinB,$nB]=state($db,$payB,$pelB,$idtrxB);
cek('S8 callback sesudah match B: tepat satu kredit (A), apply B tertahan',
  ($m['status']??'')==='matched'&&empty($r['applied'])&&$sttA==='PAID'&&$nA===1&&$sttB==='UNPAID'&&$nB===0,
  "apply=".json_encode($r));

// 9 lomba lintas tagihan konkuren callback A vs apply B, 12 putaran
$rounds=12;$okR=0;$detailR=[];
for($i=1;$i<=$rounds;$i++){
  $base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;
  [$pelB,$namaB]=buatPel($db,$RUN,$seq,$pelIds);
  [$payB,$idtrxB]=buatPay($db,$RUN,$pelB,$namaB,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
  [$log,$dedupe]=buatLog($db,$RUN,$amt,$logIds,$seq);
  $m=paylist_match_notification($db,$log);
  [$pelA,$namaA]=buatPel($db,$RUN,$seq,$pelIds);
  [$payA,$idtrxA]=buatPay($db,$RUN,$pelA,$namaA,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
  $d1=random_int(0,3000);$d2=random_int(0,3000);
  $cmd1='A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrxA).' '.escapeshellarg(number_format($amt,2,'.','')).' settlement '.$d1;
  $cmd2='php '.escapeshellarg($self).' worker-apply '.(int)$log.' '.$d2;
  $out=jalan('('.$cmd1.' 2>&1 & '.$cmd2.' 2>&1 & wait)');
  [$sttA,$masaA,$poinA,$nA]=state($db,$payA,$pelA,$idtrxA);
  [$sttB,$masaB,$poinB,$nB]=state($db,$payB,$pelB,$idtrxB);
  $total=$nA+$nB;
  $ok=($m['status']??'')==='matched'&&$total===1&&(($sttA==='PAID')xor($sttB==='PAID'));
  if($ok)$okR++;else $detailR[]="r$i A=$sttA/$nA B=$sttB/$nB out=".mb_substr(preg_replace('/\s+/',' ',$out),0,160);
}
cek("S9 lomba callback A vs QRIS B $rounds putaran tepat satu kredit", $okR===$rounds, "ok=$okR/$rounds ".implode(' | ',$detailR));

// 10 topup konkuren: callback topup A vs QRIS topup B nominal sama
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;precheck($db,$amt,'S10');
$mitraNama=$RUN.' Mitra';$mitraHp='62857'.str_pad((string)(crc32($RUN)%1000000),6,'0',STR_PAD_LEFT).'99';
$st=$db->prepare("INSERT INTO mitra (nama_mitra,no_hp,email,alamat,bank,no_rek,saldo,refcode) VALUES (?,?,'','','','',1000,'')");$st->bind_param('ss',$mitraNama,$mitraHp);$st->execute();$mitraId=(int)$st->insert_id;$st->close();$mitraIds[]=$mitraId;
[$payB,$idtrxB]=buatPay($db,$RUN,$mitraHp,$mitraNama,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq,'TopUp-Saldo');
[$log,$dedupe]=buatLog($db,$RUN,$amt,$logIds,$seq);
$m=paylist_match_notification($db,$log);
[$payA,$idtrxA]=buatPay($db,$RUN,$mitraHp,$mitraNama,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq,'TopUp-Saldo');
$cmd1='A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrxA).' '.escapeshellarg(number_format($amt,2,'.','')).' settlement '.random_int(0,2000);
$cmd2='php '.escapeshellarg($self).' worker-apply '.(int)$log.' '.random_int(0,2000);
$out=jalan('('.$cmd1.' 2>&1 & '.$cmd2.' 2>&1 & wait)');
$saldo=(int)q1($db,"SELECT saldo FROM mitra WHERE id_mitra=$mitraId")['saldo'];
$nHot=qn($db,"SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx IN ('$idtrxA','$idtrxB')");
cek('S10 topup konkuren callback vs QRIS tepat satu kredit saldo',
  ($m['status']??'')==='matched'&&$saldo===1000+$base&&$nHot===1,
  "saldo=$saldo harap=".(1000+$base)." hotspot=$nHot out=".mb_substr(preg_replace('/\s+/',' ',$out),0,160));
// dua topup callback sah berbeda konkuren: keduanya kredit
$base2=nextBase($baseSeq);$amt2=expNom($base2,$kode);$amounts[]=$amt2;$amounts[]=$base2;
$base3=nextBase($baseSeq);$amt3=expNom($base3,$kode);$amounts[]=$amt3;$amounts[]=$base3;
[$payC,$idtrxC]=buatPay($db,$RUN,$mitraHp,$mitraNama,'UNPAID',$base2,$kode,$payIds,$idtrxs,$seq,'TopUp-Saldo');
[$payD,$idtrxD]=buatPay($db,$RUN,$mitraHp,$mitraNama,'UNPAID',$base3,$kode,$payIds,$idtrxs,$seq,'TopUp-Saldo');
$cmd1='A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrxC).' '.escapeshellarg(number_format($amt2,2,'.','')).' settlement 0';
$cmd2='php '.escapeshellarg($self).' worker-tripay-topup '.escapeshellarg($idtrxD).' '.$amt3;
$out=jalan('('.$cmd1.' 2>&1 & A49_WA_GATEWAY_URL=http://127.0.0.1:9/send/message php -r '.escapeshellarg('$j=json_encode(["merchant_ref"=>"'.$idtrxD.'","status"=>"PAID","amount_received"=>'.$amt3.',"total_amount"=>'.$amt3.',"payment_method"=>"QRIS"]);require "/var/www/html/db_config.php";$k=$conn->query("SELECT privateKey FROM tripay LIMIT 1")->fetch_assoc()["privateKey"];$ch=curl_init("http://127.0.0.1:18057/payment/callback.php");curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$j,CURLOPT_HTTPHEADER=>["Content-Type: application/json","X-Callback-Signature: ".hash_hmac("sha256",$j,$k),"X-Callback-Event: payment_status"]]);echo curl_exec($ch);').' 2>&1 & wait)');
$saldo2=(int)q1($db,"SELECT saldo FROM mitra WHERE id_mitra=$mitraId")['saldo'];
cek('S10b dua topup sah berbeda konkuren keduanya kredit',
  $saldo2===1000+$base+$base2+$base3,"saldo=$saldo2 harap=".(1000+$base+$base2+$base3));

// 11 manual-claim writer menahan kunci nominal: callback menunggu lalu karantina
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;precheck($db,$amt,'S11');
[$pelM,$namaM]=buatPel($db,$RUN,$seq,$pelIds);
[$payM,$idtrxM]=buatPay($db,$RUN,$pelM,$namaM,'PAID',$base,$kode,$payIds,$idtrxs,$seq);
[$pelA,$namaA]=buatPel($db,$RUN,$seq,$pelIds);
[$payA,$idtrxA]=buatPay($db,$RUN,$pelA,$namaA,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
$tmpOut='/tmp/a57-manual-'.getmypid().'.log';
shell_exec('nohup php '.escapeshellarg($self).' worker-manualclaim '.$amt.' '.(int)$payM.' '.escapeshellarg($idtrxM).' 1500 > '.escapeshellarg($tmpOut).' 2>&1 &');
usleep(400000);
$t0=microtime(true);
midtrans($self,$idtrxA,number_format($amt,2,'.',''));
$elapsed=(int)((microtime(true)-$t0)*1000);
for($w=0;$w<50;$w++){$mo=@file_get_contents($tmpOut);if($mo!==false&&strpos($mo,'COMMIT')!==false)break;usleep(200000);}
[$sttA,$masaA,$poinA,$nA]=state($db,$payA,$pelA,$idtrxA);$al=alloc($db,'midtrans',$idtrxA);
cek('S11 callback menunggu kunci manual lalu karantina klaim baru',
  $sttA==='UNPAID'&&$nA===0&&($al['state']??'')==='quarantined'&&$elapsed>=800,
  "elapsed={$elapsed}ms manual=".trim((string)@file_get_contents($tmpOut))." alloc=".json_encode($al));

// 12 injeksi deadlock pesaing: callback tepat satu kredit sesudah retry/korban pesaing
$roundsD=6;$okD=0;$detailD=[];
for($i=1;$i<=$roundsD;$i++){
  $base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;
  [$pel,$nama]=buatPel($db,$RUN,$seq,$pelIds);
  [$pay,$idtrx]=buatPay($db,$RUN,$pel,$nama,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
  $signal='/tmp/a57-comp-'.getmypid().'-'.$i;
  @unlink($signal);
  $tmpOut='/tmp/a57-comp-'.getmypid().'-'.$i.'.log';
  shell_exec('nohup php '.escapeshellarg($self).' worker-competitor '.escapeshellarg((string)$pel).' '.$amt.' '.escapeshellarg($signal).' > '.escapeshellarg($tmpOut).' 2>&1 &');
  for($w=0;$w<100&&!file_exists($signal);$w++)usleep(50000);
  $out=midtrans($self,$idtrx,number_format($amt,2,'.',''));
  for($w=0;$w<50;$w++){$co=@file_get_contents($tmpOut);if($co!==false&&trim($co)!=='')break;usleep(200000);}
  [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
  if($stt!=='PAID'||$n!==1){ // retry provider pemulihan
    midtrans($self,$idtrx,number_format($amt,2,'.',''));
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
  }
  $ok=$stt==='PAID'&&$n===1&&$masa===30;
  if($ok)$okD++;else $detailD[]="r$i status=$stt n=$n masa=$masa comp=".trim((string)@file_get_contents($tmpOut));
  echo "S12 r$i competitor=".trim((string)@file_get_contents($tmpOut))." status=$stt n=$n\n";
}
cek("S12 injeksi deadlock $roundsD putaran callback tepat satu kredit", $okD===$roundsD, "ok=$okD/$roundsD ".implode(' | ',$detailD));

// 13 pembayaran sah berbeda sesudah klaim lama: callback B settle
$base=nextBase($baseSeq);$amt=expNom($base,$kode);$amounts[]=$amt;$amounts[]=$base;precheck($db,$amt,'S13');
[$pelA,$namaA]=buatPel($db,$RUN,$seq,$pelIds);
[$payA,$idtrxA]=buatPay($db,$RUN,$pelA,$namaA,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
midtrans($self,$idtrxA,number_format($amt,2,'.',''));
$db->query("UPDATE paylist_spent_claims SET claimed_at=NOW()-INTERVAL 601 SECOND WHERE payment_id=$payA");
[$pelB,$namaB]=buatPel($db,$RUN,$seq,$pelIds);
[$payB,$idtrxB]=buatPay($db,$RUN,$pelB,$namaB,'UNPAID',$base,$kode,$payIds,$idtrxs,$seq);
[$code,$resp]=tripay($tripayKey,$idtrxB,$amt);
[$sttB,$masaB,$poinB,$nB]=state($db,$payB,$pelB,$idtrxB);
cek('S13 callback sah berbeda sesudah klaim lama settle (tidak dicampur)',
  $sttB==='PAID'&&$nB===1&&$masaB===30,"B=$sttB/$nB resp=".mb_substr($resp,0,100));

echo "deadlock_teramati=$deadlockHits\n";
} finally {
  $db->query("SET @paylist_writer_version = 2");
  $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
  $inS=function($a)use($db){return $a?implode(',',array_map(function($x)use($db){return "'".$db->real_escape_string($x)."'";},$a)):"''";};
  $db->query("DELETE FROM paylist_callback_allocations WHERE provider_ref LIKE '".$db->real_escape_string($RUN)."%'");
  $db->query("DELETE FROM paylist_effect_outbox WHERE log_id IN (".$in($logIds).")");
  $db->query("DELETE FROM paylist_alert_outbox WHERE log_id IN (".$in($logIds).")");
  $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE log_id IN (".$in($logIds).")");
  $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN (".$in($logIds).") OR payment_id IN (".$in($payIds).")");
  $db->query("DELETE FROM paylist_event_claims WHERE log_id IN (".$in($logIds).")");
  $db->query("DELETE FROM paylist_receipt_claims WHERE log_id IN (".$in($logIds).")");
  $db->query("DELETE FROM paylist_legacy_quarantine_claims WHERE log_id IN (".$in($logIds).")");
  $db->query("DELETE FROM paylist_manual_releases WHERE log_id IN (".$in($logIds).")");
  $db->query("DELETE FROM pemasukan WHERE idtrx IN (".$inS($idtrxs).")");
  $db->query("DELETE FROM pemasukan_hotspot WHERE idtrx IN (".$inS($idtrxs).")");
  $db->query("DELETE FROM saldo_history WHERE username LIKE '".$db->real_escape_string($RUN)."%'");
  $db->query("DELETE FROM report WHERE target LIKE '62857%' AND timestamp>=NOW()-INTERVAL 2 HOUR");
  if($db->query("SHOW TABLES LIKE 'paylist_allocation_generations'")->num_rows>0)$db->query("DELETE FROM paylist_allocation_generations WHERE payment_id IN (".$in($payIds).")");
  $db->query("DELETE FROM payment WHERE id IN (".$in($payIds).")");
  $db->query("DELETE FROM paylist_log WHERE id IN (".$in($logIds).")");
  $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (".$in($pelIds).")");
  $db->query("DELETE FROM mitra WHERE id_mitra IN (".$in($mitraIds).")");
  if($amounts)$db->query("DELETE FROM paylist_spent_amount_locks WHERE account='warganet' AND amount IN (".$in(array_unique($amounts)).")");
}
$effect1=qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox");
$alert1=qn($db,"SELECT COUNT(*) n FROM paylist_alert_outbox");
cek('antrean lama tidak berubah + 918/919/920 utuh', $effect1===$effect0&&$alert1===$alert0&&snap918($db)===$snap0,
  "effect $effect0->$effect1 alert $alert0->$alert1");
$sisa=qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE '".$db->real_escape_string($RUN)."%'")
 +qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE '".$db->real_escape_string($RUN)."%'")
 +qn($db,"SELECT COUNT(*) n FROM paylist_callback_allocations WHERE provider_ref LIKE '".$db->real_escape_string($RUN)."%'");
cek('fixture bersih 0 sisa',$sisa===0,"sisa=$sisa");
echo "HASIL: $pass PASS, $fail FAIL\n";
exit($fail?1:0);
