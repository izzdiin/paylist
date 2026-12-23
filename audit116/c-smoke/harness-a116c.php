<?php
// Audit116 leg C: bounded combined affected-path smoke.
// Satu build composed iso: (a) parser exact package kedua
// tree via notify HTTP, (b) provenance release manual
// 1 sah tepat1 + tanpa/salah evidence held nol kredit,
// (c) recorder strict INSERT sah tepat1 + duplikat
// idempoten + fault nonduplikat 500 + retry tepat1.
// Fixture sintetis, nol dispatch/live.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST='172.20.0.11'; $V2_HOST='172.20.0.12'; $NONEXEC='172.20.0.22';
$ROOT='/srv/a116';
$secret=(string)(getenv('A116C_NOTIFY_SECRET')?:'');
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
$wg=adminConn($WG_HOST,'a116_wg_iso',"$ROOT/authority/ca-wg.pem",'A116C_ROOT_WG_PW');
$v2=adminConn($V2_HOST,'deV2',"$ROOT/authority/ca-v2.pem",'A116C_ROOT_V2_PW');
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
function postNotify($dedupe,$amount,$title,$text,$pkg,$host,$port,$path){
  global $secret;
  $body=json_encode(['type'=>'payment','device'=>'A116C','pkg'=>$pkg,
    'dedupe_key'=>$dedupe,'title'=>$title,'text'=>$text,
    'amount'=>$amount,'notif_time'=>$GLOBALS['notifTime']]);
  return httpRaw($host,$port,$path,$body,
    ["Content-Type: application/json\r\n",
     "X-QRIS-Secret: ".$secret."\r\n"]);}
function postCatat($dedupe,$amount,$title,$text){
  global $secret;
  $body=json_encode(['type'=>'payment','device'=>'A116C',
    'pkg'=>'com.bca.mybca.omni.android','dedupe_key'=>$dedupe,
    'title'=>$title,'text'=>$text,'amount'=>$amount,
    'notif_time'=>'2026-12-23 12:15:00']);
  return httpRaw('127.0.0.1',18767,'/paylist/catat.php',$body,
    ["Content-Type: application/json\r\n",
     "X-QRIS-Secret: ".$secret."\r\n"]);}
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
function relArgs($logId,$pid,$target,$bukti,$provider,$merchantAccount=null,$evidenceRef=null){
  global $paidAt;
  return '--log='.(int)$logId.' --payment='.(int)$pid
    .' --actor=Izzudin --evidence='.escapeshellarg($bukti)
    .' --paid-at='.escapeshellarg($paidAt)
    .' --target='.escapeshellarg((string)$target)
    .' --provider='.$provider.($merchantAccount===null?'':' --merchant-account='.escapeshellarg($merchantAccount))
    .($evidenceRef===null?'':' --merchant-evidence-ref='.escapeshellarg($evidenceRef));}
function evRef($provider,$account,$amount,$order,$txn,$source='merchant-app'){
  return "v1:$source:$provider:$account:$amount:$order:$txn";}
function evKey($bukti){return preg_replace('/[^a-z0-9]+/','',strtolower($bukti));}
function mkWg($wg,$pel,$base,$kode,$n){
  global $amtOf;
  insertGeneric($wg,'pelanggan',['id_pelanggan'=>$pel,
    'nama_pelanggan'=>'A116C Test','layanan'=>'A116C-Profile',
    'email'=>"a116c-$pel@example.invalid",
    'no_hp'=>'62800000316'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'username'=>"a116c-$pel",'tagihan'=>$base,'password'=>'A116C-fixture',
    'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A116C-FAKE','masa_aktif'=>5]);
  $pid=insertGeneric($wg,'payment',['idtrx'=>"A116C-WG$pel",
    'id_pelanggan'=>(string)$pel,'nama_pelanggan'=>'A116C Test',
    'layanan'=>'A116C-Profile','tagihan'=>$base,'status'=>'UNPAID',
    'kode_unik'=>$kode,'waktu'=>'2026-11-01 00:00:00']);
  $amt=$amtOf($base,$kode);
  $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','2026-11-01 00:00:00')");
  return[$pid,$amt];}
function pelState($db,$pel){
  $p=q1($db,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
  return['poin'=>(int)($p['poin']??-1),'masa'=>(int)($p['masa_aktif']??-1),
    'ledger'=>qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel")];}
foreach([$wg,$v2] as $db){
  $db->query("DELETE FROM paylist_config");
  $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('".hash('sha256',$secret)."')");
  try{$db->query("INSERT INTO poin_status (status_pembayaran,poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1),('PAID',99) ON DUPLICATE KEY UPDATE poin=VALUES(poin)");}
  catch(Throwable $e){echo "WARN poin: ".$e->getMessage()."\n";}
}

// ===== (a) Parser exact package kedua tree via notify =====
// Nominal tanpa kandidat agar tidak auto-apply; digit unik per kasus.
$cases=[
  // label, pkg, expectRef(bool)
  ['exact-merchant','com.shopeepay.merchant.id',true],
  ['consumer','com.shopeepay.id',false],
  ['spoof-prefix','evil.shopeepay.merchant.id',false],
  ['spoof-suffix','com.shopeepay.merchant.id.evil',false],
  ['unknown','com.unknown.wallet',false],
  ['uppercase','COM.SHOPEEPAY.MERCHANT.ID',false],
];
$i=0;
foreach($cases as [$label,$pkg,$expect]){
  $i++;
  foreach([['wg',$wg,'paylist_log','127.0.0.1',18767,'/paylist/notify.php'],
           ['v2',$v2,'qris_notif_log',$NONEXEC,18768,'/bayarQR/notify.php']] as [$tree,$db,$table,$host,$port,$path]){
    $digits='20261223000116'.str_pad((string)($i*10+($tree==='v2'?1:0)),2,'0',STR_PAD_LEFT);
    $amt=910000+$i*137+($tree==='v2'?7:0);
    $dedupe='A116C-PARSER-'.strtoupper($label).'-'.strtoupper($tree);
    $r=postNotify($dedupe,$amt,'ShopeePay Merchant',
      'Rp'.$fmt($amt).' telah diterima di Netter pada transaksi '.$digits.'.',
      $pkg,$host,$port,$path);
    $row=q1($db,"SELECT id,receipt_ref,applied_at,source_pkg FROM $table WHERE dedupe_key='$dedupe'");
    $refOk=$expect
      ? (($row['receipt_ref']??'')==='shopee:'.$digits)
      : empty($row['receipt_ref']);
    ck("P-$label-$tree parser ".($expect?'exact merchant lahir shopee:<digit>':'nol receipt_ref'),
      $r[0]===200&&$row!==null&&$refOk&&empty($row['applied_at']),
      'http='.$r[0].' row='.json_encode($row).' resp='.json_encode($r[1]));
  }
}

// ===== (b) Provenance: held tanpa/salah, sah tepat1 =====
$pelW=999116101; [$pidW,$amtW]=mkWg($wg,$pelW,50000,116,1);
$bukti='A116C-GOPAY-BUKTI-1161';
$r=postNotify('A116C-GOPAY-1',$amtW,'GoPay Merchant',
  'Rp'.$fmt($amtW).' di Intermedia Network Solution.',
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$row=q1($wg,"SELECT id,applied_at,receipt_ref FROM paylist_log WHERE dedupe_key='A116C-GOPAY-1'");
$log=(int)($row['id']??0);
ck('B0 event GoPay WG held untuk smoke provenance',
  $row!==null&&empty($row['applied_at'])&&pelState($wg,$pelW)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' row='.json_encode($row).' resp='.json_encode($r[1]));
$rel=cli('paylist',relArgs($log,$pidW,(string)$pelW,$bukti,'gopay','warganet'));
ck('B1 release tanpa merchant-evidence-ref: held BLOCK_PROVENANCE_EVIDENCE nol kredit',
  empty($rel['applied'])&&($rel['authority_decision']??'')==='BLOCK_PROVENANCE_EVIDENCE'
  &&pelState($wg,$pelW)==['poin'=>7,'masa'=>5,'ledger'=>0],json_encode($rel));
$rel=cli('paylist',relArgs($log,$pidW,(string)$pelW,$bukti,'gopay','warganet',
  evRef('gopay','warganet',$amtW+1,"A116C-WG$pelW",evKey($bukti))));
ck('B2 release evidence-ref amount salah: held BLOCK_PROVENANCE_EVIDENCE nol kredit',
  empty($rel['applied'])&&($rel['authority_decision']??'')==='BLOCK_PROVENANCE_EVIDENCE'
  &&pelState($wg,$pelW)==['poin'=>7,'masa'=>5,'ledger'=>0],json_encode($rel));
$rel=cli('paylist',relArgs($log,$pidW,(string)$pelW,$bukti,'gopay','warganet',
  evRef('gopay','warganet',$amtW,"A116C-WG$pelW",evKey($bukti))));
ck('B3 release evidence-ref sah persis: applied PAID ledger tepat1 poin17 masa35',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW")['status']??'')==='PAID'
  &&pelState($wg,$pelW)==['poin'=>17,'masa'=>35,'ledger'=>1],json_encode($rel));

// ===== (c) Recorder strict INSERT satu build sama =====
$baseCatat=qn($wg,"SELECT COUNT(*) n FROM catat_uang");
$r=postCatat('A116C-CATAT-1',80674,'myBCA','Rp80.674 masuk ke rekening Anda.');
ck('R1 recorder sah: 200 recorded=true tepat1 baris baru, ledger fixture tetap1 (nol settlement tambahan)',
  $r[0]===200&&($r[1]['recorded']??null)===true
  &&qn($wg,"SELECT COUNT(*) n FROM catat_uang WHERE dedupe_key='A116C-CATAT-1'")===1
  &&pelState($wg,$pelW)['ledger']===1,
  'http='.$r[0].' resp='.json_encode($r[1]));
$r=postCatat('A116C-CATAT-1',80674,'myBCA','Rp80.674 masuk ke rekening Anda.');
ck('R2 recorder duplikat dedupe persis: 200 recorded=false idempoten tetap tepat1',
  $r[0]===200&&($r[1]['recorded']??null)===false
  &&qn($wg,"SELECT COUNT(*) n FROM catat_uang WHERE dedupe_key='A116C-CATAT-1'")===1,
  'http='.$r[0].' resp='.json_encode($r[1]));
// Fault nonduplikat: CHECK constraint sementara oleh root iso.
$wg->query("ALTER TABLE catat_uang ADD CONSTRAINT ck_a116_fault CHECK (amount <> 777001)");
$r=postCatat('A116C-CATAT-FAULT',777001,'myBCA','Rp777.001 masuk ke rekening Anda.');
ck('R3 recorder fault nonduplikat (CHECK): 500 insert_failed nol baris parsial',
  $r[0]===500&&($r[1]['error']??'')==='insert_failed'
  &&qn($wg,"SELECT COUNT(*) n FROM catat_uang WHERE dedupe_key='A116C-CATAT-FAULT'")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$wg->query("ALTER TABLE catat_uang DROP CONSTRAINT ck_a116_fault");
$r=postCatat('A116C-CATAT-FAULT',777001,'myBCA','Rp777.001 masuk ke rekening Anda.');
ck('R4 recorder retry payload persis sesudah fault dicabut: 200 recorded=true tepat1',
  $r[0]===200&&($r[1]['recorded']??null)===true
  &&qn($wg,"SELECT COUNT(*) n FROM catat_uang WHERE dedupe_key='A116C-CATAT-FAULT'")===1,
  'http='.$r[0].' resp='.json_encode($r[1]));
ck('R5 total catat_uang bertambah tepat2 dari awal smoke',
  qn($wg,"SELECT COUNT(*) n FROM catat_uang")===$baseCatat+2,
  'base='.$baseCatat);

// ===== Nol dispatch =====
$attW=qn($wg,"SELECT IFNULL(SUM(attempts),0) n FROM paylist_effect_outbox")+qn($wg,"SELECT IFNULL(SUM(attempts),0) n FROM paylist_alert_outbox");
$attV=qn($v2,"SELECT IFNULL(SUM(attempts),0) n FROM qris_effect_outbox")+qn($v2,"SELECT IFNULL(SUM(attempts),0) n FROM qris_alert_outbox");
ck('D1 outbox attempts kedua billing nol (nol dispatch)',$attW===0&&$attV===0,"attW=$attW attV=$attV");

echo "RESULT harness-a116c PASS=$pass FAIL=$fail\n";
exit($fail===0?0:1);
