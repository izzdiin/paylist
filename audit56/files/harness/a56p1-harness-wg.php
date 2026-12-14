<?php
// Audit56 harness staging warganet — handler callback NYATA.
// Midtrans: berkas payment/status-handler.php asli dijalankan; hanya
// kelas Midtrans\Notification/Config di-stub (Notification asli
// memanggil API Midtrans). Stub memverifikasi signature_key sha512
// rumus Midtrans terhadap serverKey dari DB staging (nilai tidak
// dicetak). Tripay: HTTP asli ke payment/callback.php lewat php -S
// lokal container, signature HMAC-SHA256 privateKey DB staging
// (nilai tidak dicetak). WA stub 127.0.0.1:9, router staging
// 127.0.0.1:9. Fixture sintetis prefix A56, dibersihkan sesudahnya.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
$mode = $argv[1] ?? 'main';

if ($mode === 'worker-midtrans') {
    // argv: order_id gross status [delay_ms]
    $order = $argv[2]; $gross = $argv[3]; $tstatus = $argv[4] ?? 'settlement';
    $delay = (int)($argv[5] ?? 0);
    if ($delay > 0) usleep($delay * 1000);
    require '/var/www/html/db_config.php';
    $sk = $conn->query("SELECT serverKey FROM midtrans LIMIT 1")->fetch_assoc()['serverKey'];
    $sig = hash('sha512', $order . '200' . $gross . $sk);
    $payload = ['order_id'=>$order,'transaction_status'=>$tstatus,'payment_type'=>'bank_transfer',
        'gross_amount'=>$gross,'status_code'=>'200','signature_key'=>$sig,'fraud_status'=>'accept'];
    $pf = '/tmp/a56-payload-' . getmypid() . '.json';
    file_put_contents($pf, json_encode($payload));
    putenv('A56_PAYLOAD=' . $pf);
    putenv('A54_WA_GATEWAY_URL=http://127.0.0.1:9/send/message');
    chdir('/tmp/a56/payment');
    $t0 = microtime(true);
    include '/var/www/html/payment/status-handler.php';
    echo "\nWORKER-MIDTRANS-SELESAI ms=" . (int)((microtime(true)-$t0)*1000) . "\n";
    exit(0);
}
if ($mode === 'worker-apply') {
    $logId = (int)$argv[2]; $delay = (int)($argv[3] ?? 0);
    if ($delay > 0) usleep($delay * 1000);
    require '/var/www/html/db_config.php';
    require_once '/var/www/html/paylist/paylist_apply.php';
    $t0 = microtime(true);
    $r = paylist_apply_payment($conn, $logId);
    echo json_encode(['applied'=>!empty($r['applied']),'attempts'=>$r['attempts']??null,'held'=>!empty($r['held']),'note'=>mb_substr((string)($r['note']??''),0,160),
        'ms'=>(int)((microtime(true)-$t0)*1000)]) . "\n";
    exit(0);
}
if ($mode === 'worker-dup') {
    $dedupe = $argv[2]; $amount = (int)$argv[3]; $delay = (int)($argv[4] ?? 0);
    if ($delay > 0) usleep($delay * 1000);
    require '/var/www/html/db_config.php';
    require_once '/var/www/html/paylist/paylist_match.php';
    $t0 = microtime(true);
    $r = paylist_duplicate_notification($conn, $dedupe, $amount, 'payment');
    echo json_encode(['status'=>$r['status']??null,'rematch'=>!empty($r['rematch']),
        'ms'=>(int)((microtime(true)-$t0)*1000)]) . "\n";
    exit(0);
}

// ---------- main ----------
require '/var/www/html/db_config.php';
$db = $conn;
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';
$RUN = 'A56' . date('His') . random_int(100, 999);
$pass = 0; $fail = 0; $deadlockHits = 0; $lockwaitHits = 0;
function cek($label, $cond, $detail = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
    else { $fail++; echo "FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}
$pelIds=[];$payIds=[];$logIds=[];$idtrxs=[];$seq=0;
$outbox0=(int)$db->query("SELECT COUNT(*) n FROM paylist_effect_outbox")->fetch_assoc()['n'];
$alert0=(int)$db->query("SELECT COUNT(*) n FROM paylist_alert_outbox")->fetch_assoc()['n'];
function snap918($db){$r=$db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");$o=[];while($x=$r->fetch_assoc())$o[]=$x;return json_encode($o);}
$snap0 = snap918($db);
echo "RUN $RUN mulai " . date('c') . " effect0=$outbox0 alert0=$alert0\n";

function buatPelanggan($db,$RUN,&$seq,&$pelIds){
    $seq++; $id = 956100000 + (crc32($RUN)%800000) + $seq*7;
    while(true){$st=$db->prepare("SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=?");$st->bind_param('i',$id);$st->execute();$n=(int)$st->get_result()->fetch_assoc()['n'];$st->close();if($n===0)break;$id++;}
    $nama=$RUN.' Pelanggan '.$seq; $lay='New Family 7Mbps'; $email=strtolower($RUN).$seq.'@example.invalid';
    $st=$db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES (?,?,?,?,?,'2026-01-01','x','UNPAID','',0,0)");
    $nohp=''; $st->bind_param('issss',$id,$nama,$lay,$email,$nohp); $st->execute(); $st->close();
    $pelIds[]=$id; return [$id,$nama];
}
function buatPayment($db,$RUN,$pelId,$nama,$status,$tagihan,$kode,&$payIds,&$idtrxs,&$seq){
    $seq++; $idtrx=$RUN.'-TRX-'.$seq.'-'.random_int(1000,9999); $lay='New Family 7Mbps';
    $st=$db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik) VALUES (?,?,?,?,?,?,?)");
    $st->bind_param('sssssii',$nama,$idtrx,$status,$pelId,$lay,$tagihan,$kode); $st->execute();
    $id=(int)$st->insert_id; $st->close(); $payIds[]=$id; $idtrxs[]=$idtrx; return [$id,$idtrx];
}
function buatLog($db,$RUN,$amount,&$logIds,&$seq){
    $seq++; $dedupe=$RUN.'-dedupe-'.$seq; $title=$RUN.' notif '.$seq;
    $text='Pembayaran '.$RUN.' seq '.$seq.' Rp'.$amount;
    $nt='2026-12-14 17:00:'.str_pad((string)($seq%60),2,'0',STR_PAD_LEFT);
    $st=$db->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status) VALUES ('a56-harness','com.gojek.gopaymerchant',?,?,?,?,?,'logged')");
    $st->bind_param('issss',$amount,$title,$text,$nt,$dedupe); $st->execute();
    $id=(int)$st->insert_id; $st->close(); $logIds[]=$id; return [$id,$dedupe];
}
function state($db,$payId,$pelId,$idtrx){
    $st=$db->prepare("SELECT status FROM payment WHERE id=?");$st->bind_param('i',$payId);$st->execute();$p=$st->get_result()->fetch_assoc();$st->close();
    $st=$db->prepare("SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=?");$st->bind_param('i',$pelId);$st->execute();$pel=$st->get_result()->fetch_assoc();$st->close();
    $st=$db->prepare("SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?");$st->bind_param('s',$idtrx);$st->execute();$m=$st->get_result()->fetch_assoc();$st->close();
    return [$p['status']??'?',(int)($pel['masa_aktif']??-1),(int)($pel['poin']??-1),(int)$m['n']];
}
$self = __FILE__;
function jalan($cmd){
    global $deadlockHits,$lockwaitHits;
    $out = shell_exec($cmd . ' 2>&1');
    if (stripos($out,'deadlock')!==false || strpos($out,'1213')!==false) $deadlockHits++;
    if (strpos($out,'1205')!==false || stripos($out,'lock wait timeout')!==false) $lockwaitHits++;
    return $out;
}
function midtrans($self,$idtrx,$gross,$tstatus='settlement',$delay=0){
    return jalan('php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrx).' '.escapeshellarg($gross).' '.escapeshellarg($tstatus).' '.(int)$delay);
}
$tripayKey = $db->query("SELECT privateKey FROM tripay LIMIT 1")->fetch_assoc()['privateKey'];
function tripay($key,$idtrx,$amount,$status='PAID'){
    global $deadlockHits,$lockwaitHits;
    $json = json_encode(['merchant_ref'=>$idtrx,'status'=>$status,'amount_received'=>$amount,
        'total_amount'=>$amount,'payment_method'=>'QRIS','reference'=>'A56-REF']);
    $sig = hash_hmac('sha256',$json,$key);
    $ch = curl_init('http://127.0.0.1:18056/payment/callback.php');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$json,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>60,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Callback-Signature: '.$sig,'X-Callback-Event: payment_status']]);
    $t0=microtime(true); $resp=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
    $ms=(int)((microtime(true)-$t0)*1000);
    if (stripos((string)$resp,'deadlock')!==false) $deadlockHits++;
    return [$code,trim((string)$resp),$ms];
}

try {
// T1 Midtrans settlement atas EXPIRED (handler asli)
[$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
[$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'EXPIRED',150000,9,$payIds,$idtrxs,$seq);
$out=midtrans($self,$idtrx,'151059.00');
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
echo "T1 hasil: status=$stt pemasukan=$n masa=$masa poin=$poin\n";
cek('T1 callback Midtrans EXPIRED ditolak fail-closed tanpa kredit', $stt==='EXPIRED' && $n===0 && $masa===0,
    "aktual status=$stt pemasukan=$n masa=$masa poin=$poin");
$out=midtrans($self,$idtrx,'151059.00');
[$stt2,$masa2,$poin2,$n2]=state($db,$pay,$pel,$idtrx);
cek('T1b callback Midtrans ulangan tepat satu kredit total', $n2===$n && $masa2===$masa && $n2<=1,
    "status=$stt2 pemasukan=$n2 masa=$masa2");

// T2 Tripay PAID atas EXPIRED (HTTP callback.php asli)
[$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
[$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'EXPIRED',150000,9,$payIds,$idtrxs,$seq);
[$code,$resp,$ms]=tripay($tripayKey,$idtrx,151059);
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
echo "T2 hasil: http=$code ms=$ms resp=".mb_substr(preg_replace('/\s+/',' ',$resp),0,120)." status=$stt pemasukan=$n masa=$masa poin=$poin\n";
cek('T2 callback Tripay EXPIRED ditolak fail-closed tanpa kredit', $stt==='EXPIRED' && $n===0 && $masa===0,
    "aktual status=$stt pemasukan=$n masa=$masa poin=$poin");
[$code,$resp,$ms]=tripay($tripayKey,$idtrx,151059);
[$stt2,$masa2,$poin2,$n2]=state($db,$pay,$pel,$idtrx);
cek('T2b callback Tripay ulangan tepat satu kredit total', $n2===$n && $masa2===$masa && $n2<=1,
    "status=$stt2 pemasukan=$n2 masa=$masa2");

// T3 callback non-lunas terlambat tidak menurunkan status final
[$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
[$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'EXPIRED',150000,9,$payIds,$idtrxs,$seq);
midtrans($self,$idtrx,'151059.00','pending');
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('T3 Midtrans pending terlambat atas EXPIRED tidak menghidupkan', $stt==='EXPIRED' && $n===0, "status=$stt pemasukan=$n");
[$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
[$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'PAID',150000,9,$payIds,$idtrxs,$seq);
[$code,$resp,$ms]=tripay($tripayKey,$idtrx,151059,'EXPIRED');
[$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
cek('T3b Tripay EXPIRED atas PAID tidak menurunkan', $stt==='PAID' && $n===0, "status=$stt pemasukan=$n");

// T4 lomba Midtrans settlement vs QRIS apply (urutan kunci berlawanan)
$roundsM=20; $okM=0; $detailM=[];
for($r=1;$r<=$roundsM;$r++){
    $tagihan=200000+$r*1000; $amount=$tagihan+(int)ceil($tagihan*0.007)+9;
    [$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
    [$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'UNPAID',$tagihan,9,$payIds,$idtrxs,$seq);
    [$log,$dedupe]=buatLog($db,$RUN,$amount,$logIds,$seq);
    $m=paylist_match_notification($db,$log);
    $d1=random_int(0,4000); $d2=random_int(0,4000);
    $cmd='php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrx).' '.escapeshellarg(number_format($amount,2,'.','')).' settlement '.$d1;
    $cmd2='php '.escapeshellarg($self).' worker-apply '.(int)$log.' '.$d2;
    $out=shell_exec('('.$cmd.' 2>&1 & '.$cmd2.' 2>&1 & wait)');
    if(stripos($out,'deadlock')!==false||strpos($out,'1213')!==false)$deadlockHits++;
    if(strpos($out,'1205')!==false)$lockwaitHits++;
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    $recovered=false;
    if(!($stt==='PAID'&&$n===1)){
        // pemulihan durable: retry provider + pindai ulang duplikat
        midtrans($self,$idtrx,number_format($amount,2,'.',''));
        jalan('php '.escapeshellarg($self).' worker-dup '.escapeshellarg($dedupe).' '.$amount.' 0');
        [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
        $recovered=true;
    }
    $ok=($stt==='PAID'&&$n===1&&$masa===30&&$poin===10);
    if($ok)$okM++; else $detailM[]="r$r status=$stt n=$n masa=$masa poin=$poin out=".mb_substr(preg_replace('/\s+/',' ',$out),0,200);
    if($recovered) echo "T4 r$r butuh pemulihan retry, hasil akhir status=$stt n=$n masa=$masa\n";
}
cek("T4 lomba Midtrans vs QRIS-apply $roundsM putaran tepat satu kredit", $okM===$roundsM, "ok=$okM/$roundsM ".implode(' | ',$detailM));

// T5 lomba Tripay PAID vs QRIS apply
$roundsT=6; $okT=0; $detailT=[];
for($r=1;$r<=$roundsT;$r++){
    $tagihan=300000+$r*1000; $amount=$tagihan+(int)ceil($tagihan*0.007)+9;
    [$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
    [$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'UNPAID',$tagihan,9,$payIds,$idtrxs,$seq);
    [$log,$dedupe]=buatLog($db,$RUN,$amount,$logIds,$seq);
    $m=paylist_match_notification($db,$log);
    $applyOut=''; $tripRes=null;
    // jalankan apply di latar, Tripay HTTP bersamaan
    $tmpOut='/tmp/a56-apply-'.getmypid().'-'.$r.'.log';
    shell_exec('nohup php '.escapeshellarg($self).' worker-apply '.(int)$log.' '.random_int(0,4000).' > '.escapeshellarg($tmpOut).' 2>&1 &');
    $tripRes=tripay($tripayKey,$idtrx,$amount);
    for($w=0;$w<100;$w++){ $applyOut=@file_get_contents($tmpOut); if($applyOut!==false && trim($applyOut)!=='')break; usleep(200000); }
    if(stripos((string)$applyOut,'deadlock')!==false)$deadlockHits++;
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    if(!($stt==='PAID'&&$n===1)){
        tripay($tripayKey,$idtrx,$amount);
        jalan('php '.escapeshellarg($self).' worker-dup '.escapeshellarg($dedupe).' '.$amount.' 0');
        [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
        echo "T5 r$r butuh pemulihan retry, hasil akhir status=$stt n=$n masa=$masa\n";
    }
    $ok=($stt==='PAID'&&$n===1&&$masa===30&&$poin===10);
    if($ok)$okT++; else $detailT[]="r$r status=$stt n=$n masa=$masa poin=$poin tripayHttp=".$tripRes[0];
}
cek("T5 lomba Tripay vs QRIS-apply $roundsT putaran tepat satu kredit", $okT===$roundsT, "ok=$okT/$roundsT ".implode(' | ',$detailT));

// T6 lomba Midtrans vs duplikat-rematch (log logged, kandidat UNPAID)
$roundsD=10; $okD=0; $detailD=[];
for($r=1;$r<=$roundsD;$r++){
    $tagihan=400000+$r*1000; $amount=$tagihan+(int)ceil($tagihan*0.007)+9;
    [$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
    [$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'UNPAID',$tagihan,9,$payIds,$idtrxs,$seq);
    [$log,$dedupe]=buatLog($db,$RUN,$amount,$logIds,$seq);
    $cmd='php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrx).' '.escapeshellarg(number_format($amount,2,'.','')).' settlement '.random_int(0,4000);
    $cmd2='php '.escapeshellarg($self).' worker-dup '.escapeshellarg($dedupe).' '.$amount.' '.random_int(0,4000);
    $out=shell_exec('('.$cmd.' 2>&1 & '.$cmd2.' 2>&1 & wait)');
    if(stripos($out,'deadlock')!==false||strpos($out,'1213')!==false)$deadlockHits++;
    if(strpos($out,'1205')!==false)$lockwaitHits++;
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    if(!($stt==='PAID'&&$n===1)){
        midtrans($self,$idtrx,number_format($amount,2,'.',''));
        jalan('php '.escapeshellarg($self).' worker-dup '.escapeshellarg($dedupe).' '.$amount.' 0');
        [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
        echo "T6 r$r butuh pemulihan retry, hasil akhir status=$stt n=$n masa=$masa\n";
    }
    $ok=($stt==='PAID'&&$n===1&&$masa===30&&$poin===10);
    if($ok)$okD++; else $detailD[]="r$r status=$stt n=$n masa=$masa poin=$poin";
}
cek("T6 lomba Midtrans vs duplikat-rematch $roundsD putaran tepat satu kredit", $okD===$roundsD, "ok=$okD/$roundsD ".implode(' | ',$detailD));

echo "deadlock_teramati=$deadlockHits lockwait_teramati=$lockwaitHits\n";
} finally {
    $in=function($a){return $a?implode(',',array_map('intval',$a)):'0';};
    $db->query("DELETE FROM paylist_effect_outbox WHERE log_id IN (".$in($logIds).")");
    $db->query("DELETE FROM paylist_alert_outbox WHERE log_id IN (".$in($logIds).")");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE log_id IN (".$in($logIds).")");
    $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN (".$in($logIds).") OR payment_id IN (".$in($payIds).")");
    $db->query("DELETE FROM paylist_receipt_claims WHERE log_id IN (".$in($logIds).")");
    $db->query("DELETE FROM paylist_legacy_quarantine_claims WHERE log_id IN (".$in($logIds).")");
    $db->query("DELETE FROM paylist_manual_releases WHERE log_id IN (".$in($logIds).")");
    $db->query("DELETE FROM paylist_evidence_bindings WHERE log_id IN (".$in($logIds).")");
    $db->query("DELETE FROM paylist_evidence_watch WHERE log_id IN (".$in($logIds).")");
    if($idtrxs){$ph=implode(',',array_fill(0,count($idtrxs),'?'));
        $st=$db->prepare("DELETE FROM pemasukan WHERE idtrx IN ($ph)");$st->bind_param(str_repeat('s',count($idtrxs)),...$idtrxs);$st->execute();$st->close();
        $st=$db->prepare("DELETE FROM pemasukan_hotspot WHERE idtrx IN ($ph)");$st->bind_param(str_repeat('s',count($idtrxs)),...$idtrxs);$st->execute();$st->close();}
    $like='%'.$RUN.'%';
    $st=$db->prepare("DELETE FROM report WHERE message LIKE ?");$st->bind_param('s',$like);$st->execute();$st->close();
    $st=$db->prepare("DELETE FROM saldo_history WHERE username LIKE ?");$st->bind_param('s',$like);$st->execute();$st->close();
    $db->query("DELETE FROM paylist_log WHERE id IN (".$in($logIds).")");
    $db->query("DELETE FROM payment WHERE id IN (".$in($payIds).")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (".$in($pelIds).")");
    $sisaPel=(int)$db->query("SELECT COUNT(*) n FROM pelanggan WHERE nama_pelanggan LIKE '".$RUN."%'")->fetch_assoc()['n'];
    $sisaPay=(int)$db->query("SELECT COUNT(*) n FROM payment WHERE idtrx LIKE '".$RUN."%'")->fetch_assoc()['n'];
    $sisaLog=(int)$db->query("SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE '".$RUN."%'")->fetch_assoc()['n'];
    $effect1=(int)$db->query("SELECT COUNT(*) n FROM paylist_effect_outbox")->fetch_assoc()['n'];
    $alert1=(int)$db->query("SELECT COUNT(*) n FROM paylist_alert_outbox")->fetch_assoc()['n'];
    cek('Z fixture bersih + antrean lama utuh + 918/919/920 utuh',
        $sisaPel===0&&$sisaPay===0&&$sisaLog===0&&$effect1===$outbox0&&$alert1===$alert0&&snap918($db)===$snap0,
        "sisa pel=$sisaPel pay=$sisaPay log=$sisaLog effect $outbox0->$effect1 alert $alert0->$alert1");
}
echo "HASIL $pass PASS $fail FAIL deadlock=$deadlockHits lockwait=$lockwaitHits RUN=$RUN selesai ".date('c')."\n";
