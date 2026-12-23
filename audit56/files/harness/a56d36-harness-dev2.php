<?php
// Harness Audit56 D36 staging deV2 — fixture sintetis saja, router
// A56-NONE tanpa kontak (tanpa kirim WA/email live, antrean tidak
// di-flush). Clock D36 dibekukan env QRIS_D36_NOW_UTC (harness saja).
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { fwrite(STDERR, "db unavailable\n"); exit(2); }
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$mode = $argv[1] ?? 'main';
$T0 = gmmktime(3, 0, 0, 12, 14, 2026);
if (in_array($mode, ['worker-sweep','worker-apply','worker-dup'], true)) {
    $now = (int)($argv[2] ?? $T0);
    putenv('QRIS_D36_NOW_UTC=' . $now);
    usleep(random_int(0, 40000));
    if ($mode === 'worker-sweep') echo json_encode(['worker'=>'sweep'] + qris_d36_retire_sweep($db, $now)) . "\n";
    elseif ($mode === 'worker-apply') { $r = qris_apply_payment($db, (int)$argv[3]); echo json_encode(['worker'=>'apply','applied'=>!empty($r['applied']),'steps'=>$r['steps'] ?? []]) . "\n"; }
    else { $r = qris_duplicate_rematch($db, (string)$argv[3]); echo json_encode(['worker'=>'dup'] + ($r ?? [])) . "\n"; }
    exit(0);
}
function q1($db, $sql, $types = '', ...$args) {
    $st = $db->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute(); $r = $st->get_result()->fetch_assoc(); $st->close(); return $r;
}
if ($mode === 'check-state') {
    $pid = (int)$argv[2]; $nominal = (int)$argv[3];
    $p = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at FROM proforma WHERE id=?", 'i', $pid);
    $t = (int)q1($db, "SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=? AND expected_nominal=?", 'ii', $pid, $nominal)['n'];
    $lt = (int)q1($db, "SELECT COUNT(*) n FROM paylist_legacy_tombstone_total WHERE total=?", 'i', $nominal)['n'];
    echo json_encode(['proforma'=>$p,'tombstone'=>$t,'legacy_tombstone'=>$lt]) . "\n";
    exit(0);
}
if ($mode === 'cleanup') {
    $in = function ($s) { $a = array_filter(array_map('intval', explode(',', (string)$s))); return $a ? implode(',', $a) : '0'; };
    $pel=$in($argv[2]??''); $prof=$in($argv[3]??''); $log=$in($argv[4]??''); $nom=$in($argv[6]??''); $merchant=(string)($argv[7]??'');
    foreach (['qris_spent_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox','qris_legacy_quarantine_claims','qris_manual_releases'] as $t) {
        try { $db->query("DELETE FROM $t WHERE log_id IN ($log)"); } catch (Throwable $e) {}
    }
    try { $db->query("DELETE FROM qris_spent_claims WHERE proforma_id IN ($prof)"); } catch (Throwable $e) {}
    $trxs = array_filter(explode(',', (string)($argv[5] ?? '')));
    foreach ($trxs as $trx) {
        $inv = str_replace('PRO-', 'INV-', $trx);
        $st=$db->prepare("DELETE FROM pemasukan WHERE idtrx=?"); $st->bind_param('s',$inv); $st->execute(); $st->close();
        $st=$db->prepare("DELETE FROM payment WHERE idtrx=?"); $st->bind_param('s',$inv); $st->execute(); $st->close();
    }
    $db->query("DELETE FROM pemasukan WHERE id_pelanggan IN ($pel)");
    $db->query("DELETE FROM paylist_code_tombstone WHERE invoice_id IN ($prof)");
    $db->query("DELETE FROM paylist_legacy_tombstone_total WHERE total IN ($nom)");
    $st=$db->prepare("DELETE FROM paylist_retention_config WHERE merchant_key=?"); $st->bind_param('s',$merchant); $st->execute(); $st->close();
    $db->query("DELETE FROM qris_notif_log WHERE id IN ($log)");
    $db->query("DELETE FROM proforma WHERE id IN ($prof)");
    try { $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan IN ($pel)"); } catch (Throwable $e) {}
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN ($pel)");
    $sisa = (int)$db->query("SELECT COUNT(*) n FROM proforma WHERE id IN ($prof)")->fetch_assoc()['n']
        + (int)$db->query("SELECT COUNT(*) n FROM qris_notif_log WHERE id IN ($log)")->fetch_assoc()['n']
        + (int)$db->query("SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN ($pel)")->fetch_assoc()['n']
        + (int)$db->query("SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id IN ($prof)")->fetch_assoc()['n'];
    $r=$db->query("SELECT id,match_status,applied_at,amount FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id");
    $o=[]; while($x=$r->fetch_assoc()) $o[]=$x;
    echo "CLEANUP sisa=$sisa log918=" . json_encode($o) . "\n";
    exit($sisa ? 1 : 0);
}
if ($mode === 'race-prep') {
    $round=(int)($argv[2]??1); $RUN='A56R'.$round.random_int(100,999);
    $pelId=999999700+$round*10+random_int(1,9);
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pelId");
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pelId,'A56 Race','A56-Profile','','','a56r$round',100000,CURDATE(),'x',0,'UNPAID',0,'A56-NONE','0',NULL)");
    $base=519000+$round*1000; $kode=284+$round; $amt=qris_expected_nominal($base,$kode);
    $idtrx='PRO-'.$RUN; $expAt=gmdate('Y-m-d H:i:s',$T0-30*86400);
    $st=$db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik,expired_at) VALUES (?,'A56-NONE',?,'A56 Race','A56-Profile',?,CURDATE(),?,'EXPIRED',?,?)");
    $st->bind_param('siiiis',$idtrx,$pelId,$base,$base,$kode,$expAt); $st->execute(); $pid=(int)$st->insert_id; $st->close();
    $inv=str_replace('PRO-','INV-',$idtrx);
    $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A56 Race','$inv','$RUN-REF','EXPIRED','$pelId','A56-Profile',$base,NOW(),'Midtrans')");
    $dedupe=$RUN.'-dedupe'; $text='Pembayaran '.$RUN.' Rp'.$amt;
    $st=$db->prepare("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('a56','com.gojek.gopaymerchant',?,'Pembayaran QRIS',?,'2026-12-14 08:00:00',?,'logged','{}')");
    $st->bind_param('iss',$amt,$text,$dedupe); $st->execute(); $logId=(int)$st->insert_id; $st->close();
    putenv('QRIS_D36_NOW_UTC=' . ($T0-1));
    $m=qris_match_notification($db,$logId);
    echo "RACEPREP prof=$pid log=$logId pel=$pelId trx=$idtrx amt=$amt match=".($m['status']??'?')."\n";
    exit(($m['status']??'')==='matched'?0:1);
}
if ($mode === 'race-check') {
    [$pid,$logId,$pelId,$idtrx,$amt]=[(int)$argv[2],(int)$argv[3],(int)$argv[4],(string)$argv[5],(int)$argv[6]];
    $p=q1($db,"SELECT status,code_retired_at FROM proforma WHERE id=?",'i',$pid);
    $inv=str_replace('PRO-','INV-',$idtrx);
    $masuk=(int)q1($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?",'s',$inv)['n'];
    $masa=(int)q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=?",'i',$pelId)['masa_aktif'];
    $tomb=(int)q1($db,"SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=?",'i',$pid)['n'];
    $settle=$p['status']==='PAID'&&$masuk===1&&$masa===30&&$tomb===0&&$p['code_retired_at']===null;
    $retire=$p['status']==='EXPIRED'&&$masuk===0&&$masa===0&&$tomb===1&&$p['code_retired_at']!==null;
    $ok=($settle xor $retire);
    echo ($ok?'PASS':'FAIL')." race tepat-satu status={$p['status']} pemasukan=$masuk masa=$masa tombstone=$tomb retired=".($p['code_retired_at']??'null')."\n";
    // cleanup fixture lomba lewat mode cleanup terpisah oleh driver
    exit($ok?0:1);
}

putenv('QRIS_D36_NOW_UTC=' . $T0);
$RUN='A56'.date('His').random_int(100,999);
$pass=0;$fail=0;
function cek($label,$cond,$detail=''){global $pass,$fail;if($cond){$pass++;echo "PASS $label".($detail!==''?" — $detail":'')."\n";}else{$fail++;echo "FAIL $label".($detail!==''?" — $detail":'')."\n";}}
$pelIds=[];$profIds=[];$logIds=[];$idtrxs=[];$nominals=[];$seq=0;
$merchantFix=$RUN.'-MERCHANT';
$out0=(int)$db->query("SELECT COUNT(*) n FROM qris_effect_outbox")->fetch_assoc()['n']+(int)$db->query("SELECT COUNT(*) n FROM qris_alert_outbox")->fetch_assoc()['n'];
function snap918($db){$r=$db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id");$o=[];while($x=$r->fetch_assoc())$o[]=$x;return json_encode($o);}
$snap0=snap918($db);
function buatPelanggan($db,&$seq,&$pelIds){
    $seq++; $id=999999600+$seq*3+random_int(0,2);
    while((int)q1($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=?",'i',$id)['n']>0) $id++;
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A56 Test','A56-Profile','','','a56-$id',100000,CURDATE(),'x',0,'UNPAID',0,'A56-NONE','0',NULL)");
    $pelIds[]=$id; return $id;
}
function buatProforma($db,$RUN,$pelId,$status,$base,$kode,$expiredAt,$router,&$profIds,&$idtrxs,&$seq){
    $seq++; $idtrx='PRO-'.$RUN.'-'.$seq;
    $st=$db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik,expired_at) VALUES (?,?,?,'A56 Test','A56-Profile',?,CURDATE(),?,?,?,?)");
    $st->bind_param('ssiiisis',$idtrx,$router,$pelId,$base,$base,$status,$kode,$expiredAt);
    $st->execute(); $id=(int)$st->insert_id; $st->close();
    $inv=str_replace('PRO-','INV-',$idtrx);
    $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A56 Test','$inv','$RUN-REF-$seq','$status','$pelId','A56-Profile',$base,NOW(),'Midtrans')");
    $profIds[]=$id; $idtrxs[]=$idtrx; return [$id,$idtrx];
}
function buatLog($db,$RUN,$amount,&$logIds,&$seq,$suffix=''){
    $seq++; $dedupe=$RUN.'-dedupe-'.$seq.$suffix; $text='Pembayaran '.$RUN.' seq '.$seq.' Rp'.$amount;
    $nt='2026-12-14 08:00:'.str_pad((string)($seq%60),2,'0',STR_PAD_LEFT);
    $st=$db->prepare("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('a56','com.gojek.gopaymerchant',?,'Pembayaran QRIS',?,?,?,'logged','{}')");
    $st->bind_param('isss',$amount,$text,$nt,$dedupe); $st->execute(); $id=(int)$st->insert_id; $st->close();
    $logIds[]=$id; return [$id,$dedupe];
}
function state($db,$pid,$pelId,$idtrx){
    $p=q1($db,"SELECT status,kode_unik,code_retired_at FROM proforma WHERE id=?",'i',$pid);
    $pel=q1($db,"SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=?",'i',$pelId);
    $inv=str_replace('PRO-','INV-',$idtrx);
    $m=q1($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?",'s',$inv);
    return [$p,(int)$pel['masa_aktif'],(int)$m['n']];
}
$utc=function($ts){return gmdate('Y-m-d H:i:s',$ts);};
try{
echo "RUN $RUN T0=".$utc($T0)." UTC outbox+alert=$out0\n";
cek('awal 918/919/920 utuh',snap918($db)===$snap0&&strpos($snap0,'"logged"')!==false);
$exp=$T0-30*86400;
$rowB=['status'=>'EXPIRED','kode_unik'=>277,'expired_at'=>$utc($exp),'code_retired_at'=>null,'router'=>null];
cek('A batas-1detik eligible',qris_d36_row_eligible($db,$rowB,$T0-1)===true);
cek('A batas persis retired',qris_d36_row_eligible($db,$rowB,$T0)===false);
cek('A batas+1detik tidak eligible',qris_d36_row_eligible($db,$rowB,$T0+1)===false);
cek('A batas-1detik held',qris_d36_row_held($db,$rowB,$T0-1)===true);
cek('A batas persis tidak held',qris_d36_row_held($db,$rowB,$T0)===false);
foreach([29=>true,30=>false,31=>false,60=>false,90=>false] as $hari=>$e){
    $r=$rowB;$r['expired_at']=$utc($T0-$hari*86400);
    cek("A hari $hari eligible=".($e?'ya':'tidak'),qris_d36_row_eligible($db,$r,$T0)===$e);
}
foreach([null,'','0000-00-00 00:00:00','bukan-tanggal','2026-02-30 00:00:00'] as $i=>$bad){
    $r=$rowB;$r['expired_at']=$bad;
    cek("A expired_at invalid#$i fail-closed",qris_d36_row_eligible($db,$r,$T0)===false&&qris_d36_row_held($db,$r,$T0)===true);
}
$r=$rowB;$r['expired_at']=$utc($T0+3600);
cek('A expired_at masa depan fail-closed',qris_d36_row_eligible($db,$r,$T0)===false&&qris_d36_row_held($db,$r,$T0)===true);
$r=$rowB;$r['code_retired_at']=$utc($T0-86400);$r['expired_at']=$utc($T0-86400);
cek('A retired tidak eligible',qris_d36_row_eligible($db,$r,$T0)===false&&qris_d36_row_held($db,$r,$T0)===false);
putenv('QRIS_D36_NOW_UTC=invalid');
cek('A clock env invalid fail-closed',qris_d36_now_ts()===null&&qris_d36_row_eligible($db,$rowB)===false);
putenv('QRIS_D36_NOW_UTC='.$T0);
cek('A retensi default 30',qris_d36_retention_days($db,'default')===30);
cek('A set retensi invalid ditolak',qris_d36_set_retention($db,$merchantFix,0,'a56')['ok']===false&&qris_d36_set_retention($db,$merchantFix,3651,'a56')['ok']===false);
cek('A set retensi merchant 7 hari',qris_d36_set_retention($db,$merchantFix,7,'a56')['ok']===true&&qris_d36_retention_days($db,$merchantFix)===7);
$r=$rowB;$r['router']=$merchantFix;$r['expired_at']=$utc($T0-8*86400);
cek('A merchant 7 hari umur 8 tidak eligible',qris_d36_row_eligible($db,$r,$T0)===false);
$r['router']=null;
cek('A default 30 hari umur 8 eligible',qris_d36_row_eligible($db,$r,$T0)===true);
$db->query("UPDATE paylist_retention_config SET retention_days=0 WHERE merchant_key='".$db->real_escape_string($merchantFix)."'");
$r['router']=$merchantFix;
cek('A konfigurasi invalid fail-closed held',qris_d36_retention_days($db,$merchantFix)===null&&qris_d36_row_eligible($db,$r,$T0)===false&&qris_d36_row_held($db,$r,$T0)===true);
qris_d36_set_retention($db,$merchantFix,30,'a56');

$pel1=buatPelanggan($db,$seq,$pelIds);
$base1=511000;$kode1=277;$amt1=qris_expected_nominal($base1,$kode1);$nominals[]=$amt1;
cek('B prakondisi nominal bebas',count(qris_find_candidates($db,$amt1))===0);
[$pid1,$trx1]=buatProforma($db,$RUN,$pel1,'EXPIRED',$base1,$kode1,$utc($T0-29*86400),'A56-NONE',$profIds,$idtrxs,$seq);
[$log1,$dup1]=buatLog($db,$RUN,$amt1,$logIds,$seq);
$m1=qris_match_notification($db,$log1);
$a1=($m1['status']??'')==='matched'?qris_apply_payment($db,$log1):['applied'=>false];
[$p1,$masa1,$masuk1]=state($db,$pid1,$pel1,$trx1);
cek('B EXPIRED 29 hari match+settle sekali',($m1['status']??'')==='matched'&&!empty($a1['applied'])&&$p1['status']==='PAID'&&$masuk1===1&&$masa1===30,json_encode([$m1,$a1['applied']??null,$p1['status'],$masuk1,$masa1]));
$d1=qris_duplicate_rematch($db,$dup1);
[,$masa1b,$masuk1b]=state($db,$pid1,$pel1,$trx1);
cek('B duplikat sesudah settle idempoten',($d1['status']??'')==='matched'&&$masuk1b===1&&$masa1b===30,json_encode($d1));

$pel2=buatPelanggan($db,$seq,$pelIds);
$base2=512000;$kode2=278;$amt2=qris_expected_nominal($base2,$kode2);$nominals[]=$amt2;
[$pid2,$trx2]=buatProforma($db,$RUN,$pel2,'EXPIRED',$base2,$kode2,$utc($T0-31*86400),'A56-NONE',$profIds,$idtrxs,$seq);
[$log2]=buatLog($db,$RUN,$amt2,$logIds,$seq);
$m2=qris_match_notification($db,$log2);
[$p2,$masa2,$masuk2]=state($db,$pid2,$pel2,$trx2);
$log2r=q1($db,"SELECT match_status,applied_at FROM qris_notif_log WHERE id=?",'i',$log2);
cek('C EXPIRED 31 hari 0 kandidat logged karantina',($m2['status']??'')==='logged'&&(int)($m2['candidates']??-1)===0&&$p2['status']==='EXPIRED'&&$masuk2===0&&$masa2===0&&$log2r['applied_at']===null);
$db->query("UPDATE qris_notif_log SET match_status='matched', matched_id_pelanggan=$pel2, matched_id_proforma=$pid2 WHERE id=$log2");
$a2=qris_apply_payment($db,$log2);
[$p2b,,$masuk2b]=state($db,$pid2,$pel2,$trx2);
cek('C apply otomatis binding manual ditolak D36',empty($a2['applied'])&&$p2b['status']==='EXPIRED'&&$masuk2b===0,json_encode($a2['steps']??[]));
$db->query("UPDATE qris_notif_log SET match_status='logged', matched_id_pelanggan=NULL, matched_id_proforma=NULL, spent_of_log_id=$log1 WHERE id=$log2");
$bukti2='A56 bukti '.(710000000000+(crc32($RUN)%89999999));
$f2=qris_resolve_spent($db,$log2,'a56-operator',$bukti2,$pid2,'gopay');
[$p2c,$masa2c,$masuk2c]=state($db,$pid2,$pel2,$trx2);
cek('C resolve operator berbukti settle tepat sekali',!empty($f2['applied'])&&$p2c['status']==='PAID'&&$masuk2c===1&&$masa2c===30,json_encode([$f2['note']??'',$p2c['status'],$masuk2c]));

$pel3=buatPelanggan($db,$seq,$pelIds);
$base3=513000;$kode3=279;$amt3=qris_expected_nominal($base3,$kode3);$nominals[]=$amt3;
[$pid3,$trx3]=buatProforma($db,$RUN,$pel3,'EXPIRED',$base3,$kode3,$utc($T0-60*86400),$merchantFix,$profIds,$idtrxs,$seq);
[$log3]=buatLog($db,$RUN,$amt3,$logIds,$seq);
$spent0=(int)$db->query("SELECT COUNT(*) n FROM qris_spent_claims")->fetch_assoc()['n'];
$sw1=qris_d36_retire_sweep($db,$T0);
$p3=q1($db,"SELECT status,kode_unik,code_retired_at FROM proforma WHERE id=?",'i',$pid3);
$t3=q1($db,"SELECT * FROM paylist_code_tombstone WHERE invoice_id=?",'i',$pid3);
$lt3=(int)q1($db,"SELECT COUNT(*) n FROM paylist_legacy_tombstone_total WHERE total=?",'i',$amt3)['n'];
$log3r=q1($db,"SELECT match_status,amount FROM qris_notif_log WHERE id=?",'i',$log3);
cek('D sweep retire EXPIRED 60 hari',$sw1['retired']>=1&&$p3['status']==='EXPIRED'&&(int)$p3['kode_unik']===$kode3&&$p3['code_retired_at']===$utc($T0),json_encode([$sw1,$p3]));
cek('D tombstone alokasi lengkap',$t3&&(int)$t3['expected_nominal']===$amt3&&(int)$t3['kode_unik']===$kode3&&$t3['expired_at_utc']===$utc($T0-60*86400)&&$t3['retired_at_utc']===$utc($T0)&&(int)$t3['retention_days']===30);
cek('D tombstone total legacy tertanam',$lt3===1);
cek('D bukti log + spent claim tidak dihapus',$log3r&&(int)$log3r['amount']===$amt3&&(int)$db->query("SELECT COUNT(*) n FROM qris_spent_claims")->fetch_assoc()['n']>=$spent0);
qris_d36_retire_sweep($db,$T0);
cek('D sweep idempoten',(int)q1($db,"SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=?",'i',$pid3)['n']===1&&qris_d36_retire_one($db,$pid3,$T0)===false);
qris_d36_set_retention($db,$merchantFix,90,'a56');
$p3r=q1($db,"SELECT status,kode_unik,expired_at,code_retired_at,router FROM proforma WHERE id=?",'i',$pid3);
cek('D config 90 tidak menghidupkan retired',qris_d36_row_eligible($db,$p3r,$T0)===false&&count(qris_find_candidates($db,$amt3))===0);
qris_d36_set_retention($db,$merchantFix,30,'a56');
$pel4=buatPelanggan($db,$seq,$pelIds);
$base4=514000;$kode4=280;$amt4=qris_expected_nominal($base4,$kode4);$nominals[]=$amt4;
[$pid4,$trx4]=buatProforma($db,$RUN,$pel4,'EXPIRED',$base4,$kode4,$utc($T0-10*86400),$merchantFix,$profIds,$idtrxs,$seq);
$p4r=q1($db,"SELECT status,kode_unik,expired_at,code_retired_at,router FROM proforma WHERE id=?",'i',$pid4);
$eS=qris_d36_row_eligible($db,$p4r,$T0);
qris_d36_set_retention($db,$merchantFix,7,'a56');
$eA=qris_d36_row_eligible($db,$p4r,$T0);
qris_d36_retire_sweep($db,$T0);
$p4=q1($db,"SELECT code_retired_at FROM proforma WHERE id=?",'i',$pid4);
cek('D config dipersingkat 30->7 eligible->retired',$eS===true&&$eA===false&&$p4['code_retired_at']===$utc($T0));
qris_d36_set_retention($db,$merchantFix,30,'a56');
$pel5=buatPelanggan($db,$seq,$pelIds);
$base5=515000;$kode5=281;$amt5=qris_expected_nominal($base5,$kode5);$nominals[]=$amt5;
[$pid5,$trx5]=buatProforma($db,$RUN,$pel5,'EXPIRED',$base5,$kode5,null,'A56-NONE',$profIds,$idtrxs,$seq);
qris_d36_retire_sweep($db,$T0+90*86400);
$p5=q1($db,"SELECT status,kode_unik,expired_at,code_retired_at,router FROM proforma WHERE id=?",'i',$pid5);
cek('D expired_at hilang held tidak retired 0 kandidat',$p5['code_retired_at']===null&&qris_d36_row_held($db,$p5,$T0+90*86400)===true&&count(qris_find_candidates($db,$amt5))===0);
// alokator pada proforma EXPIRED retired: tidak terbit kode aktif
$alRet=qris_alokasi_kode_unik($db,$pid3);
cek('D alokator proforma retired kode null',($alRet['kode']??null)===null,json_encode($alRet));

$pel6=buatPelanggan($db,$seq,$pelIds);
$base6=516000;$amt6=qris_expected_nominal($base6,$kode3);$nominals[]=$amt6;
[$pid6,$trx6]=buatProforma($db,$RUN,$pel6,'UNPAID',$base6,$kode3,null,'A56-NONE',$profIds,$idtrxs,$seq);
[$logOld]=buatLog($db,$RUN,$amt3,$logIds,$seq,'-changedkey');
$mOld=qris_match_notification($db,$logOld);
[$p6,,$masuk6]=state($db,$pid6,$pel6,$trx6);
cek('E notif lama changed-key tidak melunasi reuse',($mOld['status']??'')==='logged'&&$p6['status']==='UNPAID'&&$masuk6===0);
[$log6]=buatLog($db,$RUN,$amt6,$logIds,$seq);
$m6=qris_match_notification($db,$log6);
$a6=($m6['status']??'')==='matched'?qris_apply_payment($db,$log6):['applied'=>false];
[$p6b,$masa6,$masuk6b]=state($db,$pid6,$pel6,$trx6);
cek('E invoice reuse nominal beda settle sekali',!empty($a6['applied'])&&$p6b['status']==='PAID'&&$masuk6b===1&&$masa6===30);
$pel7=buatPelanggan($db,$seq,$pelIds);
[$pid7,$trx7]=buatProforma($db,$RUN,$pel7,'UNPAID',$base3,$kode3,null,'A56-NONE',$profIds,$idtrxs,$seq);
[$log7]=buatLog($db,$RUN,$amt3,$logIds,$seq,'-samonominal');
$m7=qris_match_notification($db,$log7);
[$p7,,$masuk7]=state($db,$pid7,$pel7,$trx7);
cek('E reuse nominal sama karantina',($m7['status']??'')==='logged'&&(int)($m7['candidates']??-1)===0&&$p7['status']==='UNPAID'&&$masuk7===0);

$pel8=buatPelanggan($db,$seq,$pelIds);
[$pid8,$trx8]=buatProforma($db,$RUN,$pel8,'PENDING',517000,282,null,'A56-NONE',$profIds,$idtrxs,$seq);
$nominals[]=qris_expected_nominal(517000,282);
$okMark=qris_d36_mark_expired($db,$pid8);
$p8=q1($db,"SELECT status,expired_at,UTC_TIMESTAMP() utc FROM proforma WHERE id=?",'i',$pid8);
cek('F mark_expired expired_at UTC',$okMark&&$p8['status']==='EXPIRED'&&abs(strtotime($p8['expired_at'].' UTC')-strtotime($p8['utc'].' UTC'))<=5,json_encode($p8));
cek('F mark_expired ulang menolak',qris_d36_mark_expired($db,$pid8)===false);

// G alokator nyata TEMPORARY TABLE
$db->query("CREATE TEMPORARY TABLE proforma (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(255), router VARCHAR(255), id_pelanggan INT, nama_pelanggan VARCHAR(255), layanan VARCHAR(255), tagihan DECIMAL(10,2), tanggal_terbit DATE, addon DECIMAL(10,2) NULL, biaya_instalasi DECIMAL(10,2) NULL, pajak DECIMAL(10,2) NULL, diskon DECIMAL(10,2) NULL, total_tagihan DECIMAL(10,2), status VARCHAR(50), kode_unik INT NULL, expired_at DATETIME NULL, code_retired_at DATETIME NULL)");
$db->query("CREATE TEMPORARY TABLE paylist_retention_config (merchant_key VARCHAR(191) PRIMARY KEY, retention_days INT, updated_at_utc DATETIME NULL, updated_by VARCHAR(64) NULL)");
$db->query("CREATE TEMPORARY TABLE paylist_code_tombstone (id BIGINT AUTO_INCREMENT PRIMARY KEY, invoice_id INT, idtrx VARCHAR(255) NULL, merchant_key VARCHAR(191), kode_unik INT, expected_nominal BIGINT, expired_at_utc DATETIME, retired_at_utc DATETIME, retention_days INT, reason VARCHAR(64), UNIQUE KEY uq (invoice_id,kode_unik,expired_at_utc))");
$db->query("CREATE TEMPORARY TABLE paylist_legacy_tombstone_total (total BIGINT PRIMARY KEY, `mod` INT, origin VARCHAR(64), retired_at DATETIME, note VARCHAR(255))");
$db->query("CREATE TEMPORARY TABLE paylist_legacy_deny_total (total BIGINT PRIMARY KEY, note VARCHAR(255) NULL)");
$db->query("CREATE TEMPORARY TABLE paylist_legacy_deny_meta (id INT PRIMARY KEY, version INT, generation INT, digest VARCHAR(64), total_count INT, synced_at DATETIME, source VARCHAR(128), note VARCHAR(255), source_epoch BIGINT)");
$db->query("CREATE TEMPORARY TABLE paylist_legacy_deny_sync_log (generation INT PRIMARY KEY, version INT, digest VARCHAR(64), total_count INT, synced_at DATETIME, source VARCHAR(128), note VARCHAR(255), source_epoch BIGINT)");
$dg=hash('sha256','');
$db->query("INSERT INTO paylist_legacy_deny_meta VALUES (1,1,1,'$dg',0,NOW(),'a56-temp','',1)");
$db->query("INSERT INTO paylist_legacy_deny_sync_log VALUES (1,1,'$dg',0,NOW(),'a56-temp','',1)");
$db->query("INSERT INTO paylist_retention_config VALUES ('default',30,UTC_TIMESTAMP(),'a56')");
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik,expired_at) VALUES ('PRO-A56T-OLD','A56-NONE',1,'T','P',200000,CURDATE(),200000,'EXPIRED',800,'".$utc($T0-31*86400)."')");
$oldTemp=(int)$db->insert_id;
$sumNew=210000+(int)ceil(210000*0.007);
for($c=1;$c<=999;$c++){ if((($sumNew+$c)%1000)>=200&&$c!==800) $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A56T-F$c','A56-NONE',1,'T','P',1000,CURDATE(),1000,'UNPAID',$c)"); }
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A56T-NEW','A56-NONE',1,'T','P',210000,CURDATE(),210000,'UNPAID',NULL)");
$newTemp=(int)$db->insert_id;
$al=qris_alokasi_kode_unik($db,$newTemp);
$oldRow=q1($db,"SELECT code_retired_at FROM proforma WHERE id=?",'i',$oldTemp);
cek('G alokator reuse kode retired 800 nominal beda',($al['kode']??null)===800&&$oldRow['code_retired_at']===$utc($T0),json_encode($al));
$db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A56T-F%'");
$sumSame=200000+(int)ceil(200000*0.007);
for($c=1;$c<=999;$c++){ if((($sumSame+$c)%1000)>=200&&$c!==800&&$c!==801) $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A56T-F$c','A56-NONE',1,'T','P',1000,CURDATE(),1000,'UNPAID',$c)"); }
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A56T-SAME','A56-NONE',1,'T','P',200000,CURDATE(),200000,'UNPAID',NULL)");
$sameTemp=(int)$db->insert_id;
$al2=qris_alokasi_kode_unik($db,$sameTemp);
cek('G alokator menolak nominal bertombstone pilih 801',($al2['kode']??null)===801,json_encode($al2));
foreach(['proforma','paylist_retention_config','paylist_code_tombstone','paylist_legacy_tombstone_total','paylist_legacy_deny_total','paylist_legacy_deny_meta','paylist_legacy_deny_sync_log'] as $t) $db->query("DROP TEMPORARY TABLE $t");
cek('G tabel asli kembali terlihat',(int)q1($db,"SELECT COUNT(*) n FROM proforma WHERE id=?",'i',$pid3)['n']===1);

echo "STATE-CHECK prof=$pid3 amt=$amt3\n";
echo "CLEANUP-IDS pel=".implode(',',$pelIds)." prof=".implode(',',$profIds)." log=".implode(',',$logIds)." trx=".implode(',',$idtrxs)." nominal=".implode(',',$nominals)." merchant=$merchantFix\n";
}catch(Throwable $e){
    $fail++; echo "FAIL exception ".get_class($e).': '.$e->getMessage()."\n";
    echo "CLEANUP-IDS pel=".implode(',',$pelIds)." prof=".implode(',',$profIds)." log=".implode(',',$logIds)." trx=".implode(',',$idtrxs)." nominal=".implode(',',$nominals)." merchant=$merchantFix\n";
}
$out1=(int)$db->query("SELECT COUNT(*) n FROM qris_effect_outbox")->fetch_assoc()['n']+(int)$db->query("SELECT COUNT(*) n FROM qris_alert_outbox")->fetch_assoc()['n'];
echo "OUTBOX+ALERT $out0->$out1 (tidak di-flush)\n";
cek('akhir 918/919/920 utuh',snap918($db)===$snap0);
echo "HASIL MAIN: $pass PASS, $fail FAIL\n";
exit($fail?1:0);
