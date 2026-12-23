<?php
// Audit113-A: exact receipt-claim Shopee iso (re-audit
// 7955780911 poin2, gate #8/#10). Rute owner g57:
// (1) Netter shopeepay com.shopeepay.merchant.id,
//     com.shopeepay.id -> v2New bayarQR/notify receipt enabled
// (2) warganet com.gojek.gopaymerchant -> WG paylist/notify
// (3) v2New com.gojek.gopaymerchant -> v2New bayarQR/notify
//     (paket SAMA dengan rute 2: discriminator bukan package)
// (4) mybca com.bca.mybca.omni.android -> WG paylist/catat
//     recorder-only.
// Uji: receipt sah tepat satu kredit, duplikat dedupe,
// duplikat receipt beda dedupe/nominal, cross-billing WG,
// secret salah, event GoPay sama ke dua rute, recorder-only
// nol efek settlement. Iso saja, fixture sintetis, nol
// dispatch, tanpa capture/replay live.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST='172.20.0.11'; $V2_HOST='172.20.0.12';
$NONEXEC='172.20.0.22';
$ROOT='/srv/a113';
$secret=(string)(getenv('A113A_NOTIFY_SECRET')?:'');
if($secret===''){echo "ABORT env secret\n";exit(2);}
$pass=0;$fail=0;
function ck($l,$c,$extra=''){global $pass,$fail;
  if($c){$pass++;echo "PASS $l".($extra!==''?" [$extra]":'')."\n";}
  else{$fail++;echo "FAIL $l".($extra!==''?" [$extra]":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function sh($cmd){exec($cmd.' 2>&1',$o,$rc);return[$rc,implode("\n",$o)];}
function adminConn($host,$db,$ca,$pwEnv){
  mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
  $c=mysqli_init();$c->ssl_set(null,null,$ca,null,null);
  $c->real_connect($host,'root',(string)getenv($pwEnv),$db,3306,null,
    MYSQLI_CLIENT_SSL|MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
  return $c;}
$wg=adminConn($WG_HOST,'a113_wg_iso',"$ROOT/authority/ca-wg.pem",'A113A_ROOT_WG_PW');
$v2=adminConn($V2_HOST,'deV2',"$ROOT/authority/ca-v2.pem",'A113A_ROOT_V2_PW');
function cli($tree,$args){global $ROOT;
  [$rc,$out]=sh('cd '.escapeshellarg("$ROOT/html")
    .' && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php '
    .$tree.'/containment_release.php '.$args);
  $j=json_decode(trim($out),true);
  return is_array($j)?$j+['_rc'=>$rc,'_raw'=>$out]
    :['ok'=>false,'applied'=>false,'note'=>$out,'_rc'=>$rc,'_raw'=>$out];}
function httpRaw($host,$port,$path,$body,$headers){
  $req="POST $path HTTP/1.1\r\nHost: $host\r\n".implode('',$headers)
    ."Content-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body;
  $s=@fsockopen($host,$port,$e,$es,5);
  if(!$s)return[0,null,'connect gagal'];
  fwrite($s,$req);stream_set_timeout($s,25);$raw='';
  while(!feof($s)){$c=fread($s,8192);if($c===false||$c==='')break;$raw.=$c;}
  fclose($s);$code=0;
  if(preg_match('#^HTTP/1\.[01] (\d+)#',$raw,$m))$code=(int)$m[1];
  $pos=strpos($raw,"\r\n\r\n");$out=$pos===false?'':substr($raw,$pos+4);
  if(preg_match('/^[0-9a-fA-F]+\r\n/',$out)){
    $dec='';$rest=$out;
    while(preg_match('/^([0-9a-fA-F]+)\r\n/',$rest,$m)){
      $len=hexdec($m[1]);if($len===0)break;
      $dec.=substr($rest,strlen($m[0]),$len);
      $rest=substr($rest,strlen($m[0])+$len+2);}
    if($dec!=='')$out=$dec;}
  return[$code,json_decode($out,true),substr($out,0,800)];}
function postNotify($dedupe,$amount,$title,$text,$pkg,$host,$port,$path,$sec=null){
  global $secret;
  $body=json_encode(['type'=>'payment','device'=>'A113A','pkg'=>$pkg,
    'dedupe_key'=>$dedupe,'title'=>$title,'text'=>$text,
    'amount'=>$amount,'notif_time'=>$GLOBALS['notifTime']]);
  return httpRaw($host,$port,$path,$body,
    ["Content-Type: application/json\r\n",
     "X-QRIS-Secret: ".($sec??$secret)."\r\n"]);}
function insertGeneric($db,$table,$over){
  $cols=[];$rr=$db->query("SHOW COLUMNS FROM `$table`");
  while($rr&&($cc=$rr->fetch_assoc()))$cols[]=$cc;
  $names=[];$vals=[];
  foreach($cols as $cc){$f=$cc['Field'];
    if(stripos((string)$cc['Extra'],'auto_increment')!==false&&!array_key_exists($f,$over))continue;
    if(array_key_exists($f,$over))$v=$over[$f];
    elseif($cc['Default']!==null||$cc['Null']==='YES')continue;
    elseif(preg_match("/^enum\('([^']*)'/",(string)$cc['Type'],$em))$v=$em[1];
    elseif(preg_match('/int|decimal|float|double/',(string)$cc['Type']))$v=0;
    elseif(preg_match('/date|time/',(string)$cc['Type']))$v='2026-01-01 00:00:00';
    else $v='';
    $names[]="`$f`";
    $vals[]=$v===null?'NULL':(is_int($v)?(string)$v:"'".$db->real_escape_string((string)$v)."'");}
  if(!$db->query("INSERT INTO `$table` (".implode(',',$names).") VALUES (".implode(',',$vals).")"))
    echo "WARN insert $table: ".$db->error."\n";
  return (int)$db->insert_id;}
$amtOf=fn($base,$kode)=>$base+(int)ceil($base*0.007)+$kode;
$fmt=fn($a)=>number_format($a,0,',','.');
$paidAt=date('Y-m-d H:00:00',time()-3600);
$GLOBALS['notifTime']=date('Y-m-d H:i:s',time()-1800);
function relArgs($logId,$pid,$target,$bukti,$provider){
  global $paidAt;
  return '--log='.(int)$logId.' --payment='.(int)$pid
    .' --actor=Izzudin --evidence='.escapeshellarg($bukti)
    .' --paid-at='.escapeshellarg($paidAt)
    .' --target='.escapeshellarg((string)$target)
    .' --provider='.$provider;}
function mkV2($v2,$pel,$base,$kode,$n){
  global $amtOf;
  insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pel,
    'nama_pelanggan'=>'A113A Test','layanan'=>'A113A-Profile',
    'email'=>"a113a-$pel@example.invalid",'email2'=>"a113a2-$pel@example.invalid",
    'no_hp'=>'62800000113'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'no_hp2'=>'62800000213'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'username'=>"a113a-$pel",'tagihan'=>$base,'password'=>'A113A-fixture',
    'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A113A-FAKE','masa_aktif'=>5]);
  $pid=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A113A-$pel-$kode",
    'id_pelanggan'=>$pel,'nama_pelanggan'=>'A113A Test',
    'layanan'=>'A113A-Profile','tagihan'=>$base,'total_tagihan'=>$base,
    'status'=>'UNPAID','kode_unik'=>$kode,
    'tanggal_terbit'=>'2026-11-01 00:00:00']);
  $amt=$amtOf($base,$kode);
  $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','2026-11-01 00:00:00')");
  return[$pid,$amt];}
function mkWg($wg,$pel,$base,$kode,$n){
  global $amtOf;
  insertGeneric($wg,'pelanggan',['id_pelanggan'=>$pel,
    'nama_pelanggan'=>'A113A Test','layanan'=>'A113A-Profile',
    'email'=>"a113a-$pel@example.invalid",
    'no_hp'=>'62800000313'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'username'=>"a113a-$pel",'tagihan'=>$base,'password'=>'A113A-fixture',
    'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A113A-FAKE','masa_aktif'=>5]);
  $pid=insertGeneric($wg,'payment',['idtrx'=>"A113A-WG$pel",
    'id_pelanggan'=>(string)$pel,'nama_pelanggan'=>'A113A Test',
    'layanan'=>'A113A-Profile','tagihan'=>$base,'status'=>'UNPAID',
    'kode_unik'=>$kode,'waktu'=>'2026-11-01 00:00:00']);
  $amt=$amtOf($base,$kode);
  $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','2026-11-01 00:00:00')");
  return[$pid,$amt];}
function pelState($db,$pel,$ledgerTable='pemasukan'){
  $p=q1($db,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
  return['poin'=>(int)($p['poin']??-1),'masa'=>(int)($p['masa_aktif']??-1),
    'ledger'=>qn($db,"SELECT COUNT(*) n FROM $ledgerTable WHERE id_pelanggan=$pel")];}

foreach([$wg,$v2] as $db){
  $db->query("DELETE FROM paylist_config");
  $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('".hash('sha256',$secret)."')");
  try{$db->query("INSERT INTO poin_status (status_pembayaran,poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1),('PAID',99) ON DUPLICATE KEY UPDATE poin=VALUES(poin)");}
  catch(Throwable $e){echo "WARN poin: ".$e->getMessage()."\n";}
}
// Recorder config iso: secret sama harness (rute catat WG).
$catatTables=qn($wg,"SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA='a113_wg_iso' AND TABLE_NAME IN ('catat_config','catat_uang')");
if($catatTables===2){
  $wg->query("DELETE FROM catat_config");
  $wg->query("INSERT INTO catat_config (secret_hash) VALUES ('".hash('sha256',$secret)."')");
}
ck('C0 tabel recorder catat_config+catat_uang ada di skema WG aktual iso',
  $catatTables===2,'tables='.$catatTables);

// ===== S: receipt Shopee sah -> tepat satu kredit v2 =====
$digits='2026122200011301'; $ref='shopee:'.$digits;
$pelV1=999913001; [$pidV1,$amtV1]=mkV2($v2,$pelV1,100000,213,1);
$txtS='Rp'.$fmt($amtV1).' telah diterima di Netter pada transaksi '.$digits.'.';
$r=postNotify('A113A-SHOPEE-1',$amtV1,'ShopeePay Merchant',$txtS,
  'com.shopeepay.merchant.id',$NONEXEC,18768,'/bayarQR/notify.php');
$row=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,receipt_ref,source_pkg FROM qris_notif_log WHERE dedupe_key='A113A-SHOPEE-1'");
$st=pelState($v2,$pelV1);
ck('S1 receipt Shopee sah rute v2 (pkg com.shopeepay.merchant.id): 200 ambiguous terikat persis, receipt_ref eksak shopee:<digit>, applied kosong, UNPAID ledger0 poin7 masa5, klaim receipt belum ada sebelum apply',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&(int)($row['matched_id_proforma']??0)===$pidV1
  &&(int)($row['matched_id_pelanggan']??0)===$pelV1
  &&($row['receipt_ref']??'')===$ref&&empty($row['applied_at'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV1")['status']??'')==='UNPAID'
  &&$st===['poin'=>7,'masa'=>5,'ledger'=>0]
  &&qn($v2,"SELECT COUNT(*) n FROM qris_receipt_claims WHERE receipt_ref='$ref'")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row).' amt='.$amtV1);
$logS=(int)($row['id']??0);
$rel=cli('bayarQR',relArgs($logS,$pidV1,(string)$pelV1,$digits,'shopeepay'));
$st=pelState($v2,$pelV1);
$claim=q1($v2,"SELECT receipt_ref,log_id,account FROM qris_receipt_claims WHERE receipt_ref='$ref'");
ck('S2 CLI release receipt sah: ok applied PAID ledger tepat1 poin7->17 masa5->35, qris_receipt_claims tepat1 account=netter-shopeepay log persis',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV1")['status']??'')==='PAID'
  &&$st===['poin'=>17,'masa'=>35,'ledger'=>1]
  &&$claim!==null&&(int)$claim['log_id']===$logS
  &&($claim['account']??'')==='netter-shopeepay'
  &&qn($v2,"SELECT COUNT(*) n FROM qris_receipt_claims WHERE receipt_ref='$ref'")===1,
  json_encode($rel).' claim='.json_encode($claim).' st='.json_encode($st));
$r=postNotify('A113A-SHOPEE-1',$amtV1,'ShopeePay Merchant',$txtS,
  'com.shopeepay.merchant.id',$NONEXEC,18768,'/bayarQR/notify.php');
$st=pelState($v2,$pelV1);
ck('S3 duplikat dedupe identik pasca-kredit: ACK 200 matched, tepat1 baris log, ledger tetap1 nol efek kedua',
  $r[0]===200&&($r[1]['match']['status']??'')==='matched'
  &&qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A113A-SHOPEE-1'")===1
  &&$st===['poin'=>17,'masa'=>35,'ledger'=>1],
  'http='.$r[0].' resp='.json_encode($r[1]));

// ===== S4/S5: duplikat receipt, dedupe+nominal+pkg kedua =====
$pelV2=999913002; [$pidV2,$amtV2]=mkV2($v2,$pelV2,120000,214,2);
$txtS2='Rp'.$fmt($amtV2).' telah diterima di Netter pada transaksi '.$digits.'.';
$r=postNotify('A113A-SHOPEE-2',$amtV2,'ShopeePay Merchant',$txtS2,
  'com.shopeepay.id',$NONEXEC,18768,'/bayarQR/notify.php');
$row2=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,receipt_ref,spent_of_log_id FROM qris_notif_log WHERE dedupe_key='A113A-SHOPEE-2'");
$st2=pelState($v2,$pelV2);
ck('S4 duplikat receipt beda dedupe/nominal/pkg kedua com.shopeepay.id: TIDAK applied, receipt_ref sama persis, proforma2 UNPAID ledger0 poin7 masa5',
  $row2!==null&&empty($row2['applied_at'])
  &&($row2['receipt_ref']??'')===$ref
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV2")['status']??'')==='UNPAID'
  &&$st2===['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row2));
$logS2=(int)($row2['id']??0);
$rel=cli('bayarQR',relArgs($logS2,$pidV2,(string)$pelV2,$digits,'shopeepay'));
$st2=pelState($v2,$pelV2); $st1=pelState($v2,$pelV1);
ck('S5 CLI release duplikat receipt ditolak: bukan ok/applied, proforma2 UNPAID ledger0, kredit v2 total tetap tepat1, klaim receipt tetap1',
  empty($rel['applied'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV2")['status']??'')==='UNPAID'
  &&$st2===['poin'=>7,'masa'=>5,'ledger'=>0]
  &&$st1['ledger']===1
  &&qn($v2,"SELECT COUNT(*) n FROM qris_receipt_claims WHERE receipt_ref='$ref'")===1,
  json_encode($rel));

// ===== X: cross-billing WG (event Shopee sama, amount collision) =====
$pelW1=999913101; [$pidW1,$amtW1]=mkWg($wg,$pelW1,100100,112,1);
ck('X0 fixture amount collision WG==v2 Shopee persis (prasyarat uji cross-billing)',
  $amtW1===$amtV1,'amtW='.$amtW1.' amtV='.$amtV1);
$r=postNotify('A113A-SHOPEE-1',$amtV1,'ShopeePay Merchant',$txtS,
  'com.shopeepay.merchant.id','127.0.0.1',18767,'/paylist/notify.php');
$rowX=q1($wg,"SELECT id,match_status,matched_id_pelanggan,matched_id_payment,applied_at,receipt_ref FROM paylist_log WHERE dedupe_key='A113A-SHOPEE-1'");
$stW=pelState($wg,$pelW1);
ck('X1 event Shopee sama salah rute ke WG: TIDAK applied/credit, receipt_ref eksak tercatat, payment WG UNPAID ledger0 poin7 masa5, klaim receipt WG nol (containment held/logged, bukan kredit)',
  $rowX!==null&&empty($rowX['applied_at'])
  &&($rowX['receipt_ref']??'')===$ref
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW1")['status']??'')==='UNPAID'
  &&$stW===['poin'=>7,'masa'=>5,'ledger'=>0]
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='$ref'")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($rowX));
$logX=(int)($rowX['id']??0);
$rel=cli('paylist',relArgs($logX,$pidW1,(string)$pelW1,$digits,'shopeepay'));
$stW=pelState($wg,$pelW1); $st1=pelState($v2,$pelV1);
ck('X2 CLI release cross-billing WG receipt sama DITOLAK (cek lintas DB authority): bukan applied, WG UNPAID ledger0, kredit dimaksud v2 tetap tepat1',
  empty($rel['applied'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW1")['status']??'')==='UNPAID'
  &&$stW===['poin'=>7,'masa'=>5,'ledger'=>0]&&$st1['ledger']===1,
  json_encode($rel));
$before=qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A113A-SHOPEE-WRONGSECRET'");
$r=postNotify('A113A-SHOPEE-WRONGSECRET',$amtV1,'ShopeePay Merchant',$txtS,
  'com.shopeepay.merchant.id',$NONEXEC,18768,'/bayarQR/notify.php','salah-secret-a113');
ck('X3 secret rute salah ke v2: ditolak 401, nol baris log baru, nol kredit tambahan',
  $r[0]===401&&$before===0
  &&qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A113A-SHOPEE-WRONGSECRET'")===0
  &&pelState($v2,$pelV1)['ledger']===1,
  'http='.$r[0].' resp='.json_encode($r[1]));

// ===== G: shared source app GoPay, event sama dua rute =====
$pelW2=999913102; [$pidW2,$amtW2]=mkWg($wg,$pelW2,90102,112,2);
$pelV3=999913003; [$pidV3,$amtV3]=mkV2($v2,$pelV3,90000,215,3);
ck('G0 fixture amount collision GoPay WG==v2 persis (paket sama, nominal sama)',
  $amtW2===$amtV3,'amtW='.$amtW2.' amtV='.$amtV3);
$txtG='Rp'.$fmt($amtW2).' di Intermedia Network Solution.';
$rW=postNotify('A113A-GOPAY-1',$amtW2,'GoPay Merchant',$txtG,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$rowGW=q1($wg,"SELECT id,match_status,matched_id_pelanggan,matched_id_payment,applied_at,receipt_ref,source_pkg FROM paylist_log WHERE dedupe_key='A113A-GOPAY-1'");
ck('G1 event GoPay rute WG: 200 ambiguous terikat WG persis, receipt_ref null (GoPay tanpa referensi), applied kosong ledger0',
  $rW[0]===200&&($rW[1]['match']['status']??'')==='ambiguous'
  &&(int)($rowGW['matched_id_payment']??0)===$pidW2
  &&empty($rowGW['applied_at'])&&empty($rowGW['receipt_ref'])
  &&pelState($wg,$pelW2)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$rW[0].' resp='.json_encode($rW[1]).' row='.json_encode($rowGW));
$rV=postNotify('A113A-GOPAY-1',$amtV3,'GoPay Merchant',$txtG,
  'com.gojek.gopaymerchant',$NONEXEC,18768,'/bayarQR/notify.php');
$rowGV=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,receipt_ref,source_pkg FROM qris_notif_log WHERE dedupe_key='A113A-GOPAY-1'");
ck('G2 event GoPay SAMA rute v2 (paket identik): TIDAK applied, receipt_ref null, proforma v2 UNPAID ledger0 (package saja bukan discriminator; kedua rute held, nol kredit)',
  $rowGV!==null&&empty($rowGV['applied_at'])&&empty($rowGV['receipt_ref'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV3")['status']??'')==='UNPAID'
  &&pelState($v2,$pelV3)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$rV[0].' resp='.json_encode($rV[1]).' row='.json_encode($rowGV));
$logGW=(int)($rowGW['id']??0); $logGV=(int)($rowGV['id']??0);
$rel=cli('paylist',relArgs($logGW,$pidW2,(string)$pelW2,'A113A-GOPAY-BUKTI-1131','gopay'));
ck('G3 CLI release GoPay billing dimaksud WG: ok applied PAID ledger tepat1 poin17 masa35',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW2")['status']??'')==='PAID'
  &&pelState($wg,$pelW2)==['poin'=>17,'masa'=>35,'ledger'=>1],
  json_encode($rel));
$rel=cli('bayarQR',relArgs($logGV,$pidV3,(string)$pelV3,'A113A-GOPAY-BUKTI-1131','gopay'));
ck('G4 CLI release GoPay billing lain v2 bukti sama DITOLAK: bukan applied, v2 UNPAID ledger0, kredit GoPay total tepat1 di WG',
  empty($rel['applied'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV3")['status']??'')==='UNPAID'
  &&pelState($v2,$pelV3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($wg,$pelW2)['ledger']===1,
  json_encode($rel));
$rW=postNotify('A113A-GOPAY-1',$amtW2,'GoPay Merchant',$txtG,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$rV=postNotify('A113A-GOPAY-1',$amtV3,'GoPay Merchant',$txtG,
  'com.gojek.gopaymerchant',$NONEXEC,18768,'/bayarQR/notify.php');
ck('G5 duplikat GoPay kedua rute pasca-kredit WG: WG ACK matched ledger tetap1; v2 tetap tidak applied ledger0',
  $rW[0]===200&&($rW[1]['match']['status']??'')==='matched'
  &&pelState($wg,$pelW2)['ledger']===1
  &&empty(q1($v2,"SELECT applied_at FROM qris_notif_log WHERE id=$logGV")['applied_at'])
  &&pelState($v2,$pelV3)['ledger']===0,
  'wg http='.$rW[0].' '.json_encode($rW[1]).' v2 http='.$rV[0].' '.json_encode($rV[1]));

// ===== C: recorder-only myBCA catat.php =====
$pelW3=999913103; [$pidW3,$amtW3]=mkWg($wg,$pelW3,80000,114,3);
$txtC='Rp'.$fmt($amtW3).' masuk ke rekening Anda.';
// C1 apa adanya di bawah principal notify restricted kandidat:
// principal-delta TIDAK memberi SELECT catat_config/INSERT
// catat_uang -> catat.php fail-closed 401, nol catatan, nol
// settlement. Ini temuan grant-gap recorder (residual), bukan
// bukti fungsi pencatatan.
$r=postNotify('A113A-MYBCA-1',$amtW3,'myBCA',$txtC,
  'com.bca.mybca.omni.android','127.0.0.1',18767,'/paylist/catat.php');
$catatN=$catatTables===2?qn($wg,"SELECT COUNT(*) n FROM catat_uang WHERE dedupe_key='A113A-MYBCA-1'"):-1;
ck('C1 recorder apa-adanya principal notify restricted: fail-closed 401 (grant catat_config/catat_uang tidak ada di principal-delta), nol catatan, payment UNPAID ledger0 (nol efek settlement; fungsi catat belum terbukti)',
  $r[0]===401&&$catatN===0
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A113A-MYBCA-1'")===0
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW3")['status']??'')==='UNPAID'
  &&pelState($wg,$pelW3)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' resp='.json_encode($r[1]).' catat='.$catatN.' amt='.$amtW3);
// Grant recorder minimal KHUSUS iso (root) untuk membuktikan
// logika catat.php sendiri nol settlement; grant ini BUKAN
// bagian kandidat principal-delta (residual GO3: delta grant
// recorder wajib ditambah+diaudit sebelum apply).
$wg->query("GRANT SELECT ON a113_wg_iso.catat_config TO 'paylist_notify_wg'@'172.%'");
$wg->query("GRANT SELECT,INSERT,UPDATE ON a113_wg_iso.catat_uang TO 'paylist_notify_wg'@'172.%'");
$r=postNotify('A113A-MYBCA-1',$amtW3,'myBCA',$txtC,
  'com.bca.mybca.omni.android','127.0.0.1',18767,'/paylist/catat.php');
$catatN=$catatTables===2?qn($wg,"SELECT COUNT(*) n FROM catat_uang WHERE dedupe_key='A113A-MYBCA-1'"):-1;
ck('C2 recorder sesudah grant minimal iso eksplisit: 200 ok match=logged catat_uang tepat1, paylist_log nol, payment UNPAID ledger0 poin7 masa5 (nol efek settlement)',
  $r[0]===200&&($r[1]['ok']??null)===true
  &&($r[1]['match']['status']??'')==='logged'&&$catatN===1
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A113A-MYBCA-1'")===0
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW3")['status']??'')==='UNPAID'
  &&pelState($wg,$pelW3)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' resp='.json_encode($r[1]).' catat='.$catatN);
$r=postNotify('A113A-MYBCA-1',$amtW3,'myBCA',$txtC,
  'com.bca.mybca.omni.android','127.0.0.1',18767,'/paylist/catat.php');
$catatN=$catatTables===2?qn($wg,"SELECT COUNT(*) n FROM catat_uang WHERE dedupe_key='A113A-MYBCA-1'"):-1;
ck('C3 duplikat recorder-only: tetap catat_uang tepat1, nol settlement kedua',
  $catatN===1&&pelState($wg,$pelW3)['ledger']===0
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A113A-MYBCA-1'")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' catat='.$catatN);
$r=postNotify('A113A-MYBCA-2',$amtW3,'myBCA',$txtC,
  'com.bca.mybca.omni.android','127.0.0.1',18767,'/paylist/catat.php','salah-secret-a113');
ck('C4 recorder secret salah: 401, nol catatan baru, nol settlement',
  $r[0]===401
  &&($catatTables!==2||qn($wg,"SELECT COUNT(*) n FROM catat_uang WHERE dedupe_key='A113A-MYBCA-2'")===0)
  &&pelState($wg,$pelW3)['ledger']===0,
  'http='.$r[0].' resp='.json_encode($r[1]));

// ===== F: total akhir + nol dispatch =====
$v2Ledger=qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan IN ($pelV1,$pelV2,$pelV3)");
$wgLedger=qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan IN ($pelW1,$pelW2,$pelW3)");
$attV=qn($v2,"SELECT IFNULL(SUM(attempts),0) n FROM qris_effect_outbox")+qn($v2,"SELECT IFNULL(SUM(attempts),0) n FROM qris_alert_outbox");
$attW=qn($wg,"SELECT IFNULL(SUM(attempts),0) n FROM paylist_effect_outbox")+qn($wg,"SELECT IFNULL(SUM(attempts),0) n FROM paylist_alert_outbox");
ck('F1 total kredit fixture tepat2 (Shopee v2 1 + GoPay WG 1), klaim receipt v2 tepat1 WG nol, outbox attempts kedua billing nol (nol dispatch/efek eksternal)',
  $v2Ledger===1&&$wgLedger===1
  &&qn($v2,"SELECT COUNT(*) n FROM qris_receipt_claims WHERE receipt_ref='$ref'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='$ref'")===0
  &&$attV===0&&$attW===0,
  "v2Ledger=$v2Ledger wgLedger=$wgLedger attV=$attV attW=$attW");

echo "RESULT harness-a113a PASS=$pass FAIL=$fail\n";
exit($fail===0?0:1);
