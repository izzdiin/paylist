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


if ($mode === 'worker-competitor') {
    // Injeksi deadlock: tahan kunci pertama, jeda, minta kunci kedua.
    // argv: first(payment|pelanggan) payId pelId delay_ms
    $first=$argv[2]; $payId=(int)$argv[3]; $pelId=(int)$argv[4]; $delay=(int)($argv[5]??500);
    require '/var/www/html/db_config.php';
    try {
        $conn->begin_transaction();
        $heavy = (int)(getenv('A56_HEAVY') ?: 0);
        if ($heavy) {
            $st=$conn->prepare("SELECT id_pelanggan FROM pelanggan WHERE nama_pelanggan LIKE 'A56HEAVY%' FOR UPDATE");
            $st->execute(); $st->get_result()->fetch_all(); $st->close();
            $st=$conn->prepare("UPDATE pelanggan SET poin=poin WHERE nama_pelanggan LIKE 'A56HEAVY%'");
            $st->execute(); $st->close();
        }
        if ($first==='payment') {
            $st=$conn->prepare("SELECT id FROM payment WHERE id=? FOR UPDATE"); $st->bind_param('i',$payId);
        } else {
            $st=$conn->prepare("SELECT id_pelanggan FROM pelanggan WHERE id_pelanggan=? FOR UPDATE"); $st->bind_param('i',$pelId);
        }
        $st->execute(); $st->get_result()->fetch_assoc(); $st->close();
        echo "COMPETITOR-HOLD $first\n"; flush();
        usleep($delay*1000);
        if ($first==='payment') {
            $st=$conn->prepare("SELECT id_pelanggan FROM pelanggan WHERE id_pelanggan=? FOR UPDATE"); $st->bind_param('i',$pelId);
        } else {
            $st=$conn->prepare("SELECT id FROM payment WHERE id=? FOR UPDATE"); $st->bind_param('i',$payId);
        }
        $st->execute(); $st->get_result()->fetch_assoc(); $st->close();
        $conn->commit();
        echo "COMPETITOR-COMMIT\n";
    } catch (Throwable $e) {
        try{$conn->rollback();}catch(Throwable $x){}
        echo "COMPETITOR-ERROR code=".$e->getCode()." ".mb_substr($e->getMessage(),0,120)."\n";
    }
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
// Sapuan jeda sistematis: apply mulai dulu, callback Midtrans menyusul
// 0..20 ms — memburu jendela urutan kunci berlawanan (apply
// pelanggan->payment vs callback payment->pelanggan).
$ok=0;$rounds=0;$dlRounds=[];
foreach([0,1,2,3,4,5,6,8,10,12,15,20] as $dCb){
 for($rep=1;$rep<=3;$rep++){
    $rounds++; $tagihan=500000+$rounds*1000; $amount=$tagihan+(int)ceil($tagihan*0.007)+9;
    [$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
    [$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'UNPAID',$tagihan,9,$payIds,$idtrxs,$seq);
    [$log,$dedupe]=buatLog($db,$RUN,$amount,$logIds,$seq);
    $m=paylist_match_notification($db,$log);
    $cmd='php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrx).' '.escapeshellarg(number_format($amount,2,'.','')).' settlement '.$dCb;
    $cmd2='php '.escapeshellarg($self).' worker-apply '.(int)$log.' 0';
    $out=shell_exec('('.$cmd.' 2>&1 & '.$cmd2.' 2>&1 & wait)');
    $dl=(stripos($out,'deadlock')!==false||strpos($out,'1213')!==false);
    if($dl){$deadlockHits++;$dlRounds[]="dCb={$dCb}ms rep=$rep";}
    if(strpos($out,'1205')!==false)$lockwaitHits++;
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    $before="status=$stt n=$n masa=$masa poin=$poin";
    if(!($stt==='PAID'&&$n===1)){
        midtrans($self,$idtrx,number_format($amount,2,'.',''));
        jalan('php '.escapeshellarg($self).' worker-dup '.escapeshellarg($dedupe).' '.$amount.' 0');
        [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
        echo "RACE dCb={$dCb}ms rep=$rep deadlock=".($dl?'ya':'tidak')." sebelum-pemulihan $before sesudah status=$stt n=$n masa=$masa\n";
    }
    if($stt==='PAID'&&$n===1&&$masa===30&&$poin===10)$ok++;
    else echo "RACE-GAGAL dCb={$dCb}ms rep=$rep status=$stt n=$n masa=$masa poin=$poin out=".mb_substr(preg_replace('/\s+/',' ',$out),0,300)."\n";
 }
}
cek("RACE sapuan jeda $rounds putaran tepat satu kredit (pemulihan retry bila perlu)", $ok===$rounds, "ok=$ok/$rounds deadlock_putaran=".count($dlRounds)." ".implode(',',$dlRounds));

// T7 injeksi deadlock: competitor tahan payment -> minta pelanggan,
// apply nyata (pelanggan->payment) bersamaan. Apply retry maks 3.
for($rep=1;$rep<=3;$rep++){
    $tagihan=250000+$rep*1000; $amount=$tagihan+(int)ceil($tagihan*0.007)+9;
    [$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
    [$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'UNPAID',$tagihan,9,$payIds,$idtrxs,$seq);
    [$log,$dedupe]=buatLog($db,$RUN,$amount,$logIds,$seq);
    $m=paylist_match_notification($db,$log);
    $cmdC='php '.escapeshellarg($self).' worker-competitor payment '.(int)$pay.' '.(int)$pel.' 600';
    $cmdA='php '.escapeshellarg($self).' worker-apply '.(int)$log.' 150';
    $out=shell_exec('('.$cmdC.' 2>&1 & '.$cmdA.' 2>&1 & wait)');
    $dl=(stripos($out,'deadlock')!==false||strpos($out,'1213')!==false);
    if($dl)$deadlockHits++;
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    echo "T7 rep=$rep deadlock=".($dl?'ya':'tidak')." status=$stt n=$n masa=$masa out=".mb_substr(preg_replace('/\s+/',' ',$out),0,260)."\n";
    if(!($stt==='PAID'&&$n===1)){
        jalan('php '.escapeshellarg($self).' worker-dup '.escapeshellarg($dedupe).' '.$amount.' 0');
        [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
        echo "T7 rep=$rep sesudah pemulihan duplikat status=$stt n=$n masa=$masa\n";
    }
    cek("T7 rep=$rep apply pulih sesudah injeksi deadlock tepat satu kredit", $stt==='PAID'&&$n===1&&$masa===30&&$poin===10, "deadlock=".($dl?'ya':'tidak'));
}
// T8 injeksi deadlock: competitor tahan pelanggan -> minta payment,
// handler Midtrans nyata (payment->pelanggan) bersamaan. Handler
// tanpa retry internal: pemulihan = retry provider (jalan ulang).
for($rep=1;$rep<=3;$rep++){
    $tagihan=260000+$rep*1000; $amount=$tagihan+(int)ceil($tagihan*0.007)+9;
    [$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
    [$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'UNPAID',$tagihan,9,$payIds,$idtrxs,$seq);
    $cmdC='php '.escapeshellarg($self).' worker-competitor pelanggan '.(int)$pay.' '.(int)$pel.' 600';
    $cmdM='php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrx).' '.escapeshellarg(number_format($amount,2,'.','')).' settlement 150';
    $out=shell_exec('('.$cmdC.' 2>&1 & '.$cmdM.' 2>&1 & wait)');
    $dl=(stripos($out,'deadlock')!==false||strpos($out,'1213')!==false);
    if($dl)$deadlockHits++;
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    echo "T8 rep=$rep deadlock=".($dl?'ya':'tidak')." status=$stt n=$n masa=$masa out=".mb_substr(preg_replace('/\s+/',' ',$out),0,260)."\n";
    if(!($stt==='PAID'&&$n===1)){
        midtrans($self,$idtrx,number_format($amount,2,'.',''));
        [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
        echo "T8 rep=$rep sesudah retry provider status=$stt n=$n masa=$masa\n";
    }
    // retry provider sekali lagi wajib idempoten
    midtrans($self,$idtrx,number_format($amount,2,'.',''));
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    cek("T8 rep=$rep handler pulih sesudah injeksi deadlock tepat satu kredit", $stt==='PAID'&&$n===1&&$masa===30&&$poin===10, "deadlock=".($dl?'ya':'tidak'));
}

// T9/T10 competitor BERAT (40 kunci dummy) agar sisi nyata jadi
// korban deadlock 1213: apply wajib retry internal; handler
// rollback + retry provider wajib tepat satu kredit.
$heavyIds=[];
for($i=1;$i<=40;$i++){ [$hid,$hn]=buatPelanggan($db,$RUN,$seq,$pelIds); $db->query("UPDATE pelanggan SET nama_pelanggan='A56HEAVY $i' WHERE id_pelanggan=".(int)$hid); }
for($rep=1;$rep<=2;$rep++){
    $tagihan=270000+$rep*1000; $amount=$tagihan+(int)ceil($tagihan*0.007)+9;
    [$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
    [$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'UNPAID',$tagihan,9,$payIds,$idtrxs,$seq);
    [$log,$dedupe]=buatLog($db,$RUN,$amount,$logIds,$seq);
    $m=paylist_match_notification($db,$log);
    $cmdC='A56_HEAVY=1 php '.escapeshellarg($self).' worker-competitor payment '.(int)$pay.' '.(int)$pel.' 600';
    $cmdA='php '.escapeshellarg($self).' worker-apply '.(int)$log.' 150';
    $out=shell_exec('('.$cmdC.' 2>&1 & '.$cmdA.' 2>&1 & wait)');
    $dl=(stripos($out,'deadlock')!==false||strpos($out,'1213')!==false);
    if($dl)$deadlockHits++;
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    echo "T9 rep=$rep deadlock=".($dl?'ya':'tidak')." status=$stt n=$n masa=$masa out=".mb_substr(preg_replace('/\s+/',' ',$out),0,300)."\n";
    if(!($stt==='PAID'&&$n===1)){
        jalan('php '.escapeshellarg($self).' worker-dup '.escapeshellarg($dedupe).' '.$amount.' 0');
        [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
        echo "T9 rep=$rep sesudah pemulihan duplikat status=$stt n=$n masa=$masa\n";
    }
    cek("T9 rep=$rep apply korban/pulih deadlock tepat satu kredit", $stt==='PAID'&&$n===1&&$masa===30&&$poin===10, "deadlock=".($dl?'ya':'tidak'));
}
for($rep=1;$rep<=2;$rep++){
    $tagihan=280000+$rep*1000; $amount=$tagihan+(int)ceil($tagihan*0.007)+9;
    [$pel,$nama]=buatPelanggan($db,$RUN,$seq,$pelIds);
    [$pay,$idtrx]=buatPayment($db,$RUN,$pel,$nama,'UNPAID',$tagihan,9,$payIds,$idtrxs,$seq);
    $cmdC='A56_HEAVY=1 php '.escapeshellarg($self).' worker-competitor pelanggan '.(int)$pay.' '.(int)$pel.' 600';
    $cmdM='php '.escapeshellarg($self).' worker-midtrans '.escapeshellarg($idtrx).' '.escapeshellarg(number_format($amount,2,'.','')).' settlement 150';
    $out=shell_exec('('.$cmdC.' 2>&1 & '.$cmdM.' 2>&1 & wait)');
    $dl=(stripos($out,'deadlock')!==false||strpos($out,'1213')!==false);
    if($dl)$deadlockHits++;
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    echo "T10 rep=$rep deadlock=".($dl?'ya':'tidak')." status=$stt n=$n masa=$masa out=".mb_substr(preg_replace('/\s+/',' ',$out),0,300)."\n";
    if(!($stt==='PAID'&&$n===1)){
        midtrans($self,$idtrx,number_format($amount,2,'.',''));
        [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
        echo "T10 rep=$rep sesudah retry provider status=$stt n=$n masa=$masa\n";
    }
    midtrans($self,$idtrx,number_format($amount,2,'.',''));
    [$stt,$masa,$poin,$n]=state($db,$pay,$pel,$idtrx);
    cek("T10 rep=$rep handler korban/pulih deadlock tepat satu kredit", $stt==='PAID'&&$n===1&&$masa===30&&$poin===10, "deadlock=".($dl?'ya':'tidak'));
}
$db->query("DELETE FROM pelanggan WHERE nama_pelanggan LIKE 'A56HEAVY%'");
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
