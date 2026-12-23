<?php
// Audit111-A: analog T1 audit110 khusus deV2 saja.
// Kegagalan persistensi notifikasi (trigger SIGNAL BEFORE
// INSERT qris_notif_log, aktif saat operasi) tidak boleh
// pernah jadi ACK sukses: respons error existing (bukan
// 200 matched/ambiguous), nol baris log, nol efek ekonomis
// (UNPAID, poin/masa utuh, ledger 0, outbox 0). Sesudah
// trigger dilepas, redeliver identik -> tepat 1 event
// durable (ambiguous/held, applied kosong), duplikat
// berikutnya tetap tepat 1 baris, nol efek kedua.
// Notify deV2 lewat kandidat config fail-closed audit109-A
// phase2-final di non-executor (pin proxy). Iso saja,
// fixture sintetis, nol dispatch, tanpa CLI release
// (suite terkait tidak diulang).
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$V2_HOST='172.20.0.12';
$NONEXEC='172.20.0.22';
$ROOT='/srv/a111';
$secret=(string)(getenv('A111A_NOTIFY_SECRET')?:'');
if($secret===''){echo "ABORT env secret\n";exit(2);}
$pass=0;$fail=0;
function ck($l,$c,$extra=''){global $pass,$fail;
  if($c){$pass++;echo "PASS $l".($extra!==''?" [$extra]":'')."\n";}
  else{$fail++;echo "FAIL $l".($extra!==''?" [$extra]":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function adminConn($host,$db,$ca,$pwEnv){
  mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
  $c=mysqli_init();$c->ssl_set(null,null,$ca,null,null);
  $c->real_connect($host,'root',(string)getenv($pwEnv),$db,3306,null,
    MYSQLI_CLIENT_SSL|MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
  return $c;}
$v2=adminConn($V2_HOST,'deV2',"$ROOT/authority/ca-v2.pem",'A111A_ROOT_V2_PW');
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
$GLOBALS['notifTime']=date('Y-m-d H:i:s',time()-1800);
function postNotify($dedupe,$amount,$title,$text,$pkg){
  global $secret,$NONEXEC;
  $body=json_encode(['type'=>'payment','device'=>'A111A','pkg'=>$pkg,
    'dedupe_key'=>$dedupe,'title'=>$title,'text'=>$text,
    'amount'=>$amount,'notif_time'=>$GLOBALS['notifTime']]);
  return httpRaw($NONEXEC,18768,'/bayarQR/notify.php',$body,
    ["Content-Type: application/json\r\n","X-QRIS-Secret: $secret\r\n"]);}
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

$v2->query("DELETE FROM paylist_config");
$v2->query("INSERT INTO paylist_config (secret_hash) VALUES ('".hash('sha256',$secret)."')");
try{$v2->query("INSERT INTO poin_status (status_pembayaran,poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1),('PAID',99) ON DUPLICATE KEY UPDATE poin=VALUES(poin)");}
catch(Throwable $e){echo "WARN poin: ".$e->getMessage()."\n";}

// Fixture sintetis deV2 pola V1/T2 audit110 (kode 213 bebas).
$pel=999911021;$base=100000;$kode=213;$amt=$amtOf($base,$kode);
insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pel,
  'nama_pelanggan'=>'A111A Test','layanan'=>'A111A-Profile',
  'email'=>"a111a-$pel@example.invalid",'email2'=>"a111a2-$pel@example.invalid",
  'no_hp'=>'6280000001021','no_hp2'=>'6280000001022',
  'username'=>"a111a-$pel",'tagihan'=>$base,'password'=>'A111A-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A111A-FAKE','masa_aktif'=>5]);
$pid=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A111A-$pel-$kode",
  'id_pelanggan'=>$pel,'nama_pelanggan'=>'A111A Test',
  'layanan'=>'A111A-Profile','tagihan'=>$base,'total_tagihan'=>$base,
  'status'=>'UNPAID','kode_unik'=>$kode,
  'tanggal_terbit'=>'2026-11-01 00:00:00']);
$v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','2026-11-01 00:00:00')");
$txt='Rp'.$fmt($amt).' diterima di Netter.';
$dedupe='A111A-V2-T1';
function state($v2,$pel,$pid,$dedupe){
  $p=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
  return [
    'log'=>qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='$dedupe'"),
    'status'=>(q1($v2,"SELECT status FROM proforma WHERE id=$pid")['status']??''),
    'poin'=>(int)($p['poin']??-1),'masa'=>(int)($p['masa_aktif']??-1),
    'ledger'=>qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
    'effect'=>qn($v2,"SELECT COUNT(*) n FROM qris_effect_outbox"),
    'alert'=>qn($v2,"SELECT COUNT(*) n FROM qris_alert_outbox"),
  ];}
function noEcon($s,$log){return $s['log']===$log&&$s['status']==='UNPAID'
  &&$s['poin']===7&&$s['masa']===5&&$s['ledger']===0
  &&$s['effect']===0&&$s['alert']===0;}
function isAck($r){return $r[0]===200
  &&in_array(($r[1]['match']['status']??''),['matched','ambiguous'],true);}

// Injeksi kegagalan persistensi: trigger SIGNAL aktif.
$v2->query("DROP TRIGGER IF EXISTS a111_fail_log_ins");
$okTrg=$v2->query("CREATE TRIGGER a111_fail_log_ins BEFORE INSERT ON qris_notif_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a111 injected failure'");
$trg=q1($v2,"SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2' AND TRIGGER_NAME='a111_fail_log_ins'");
ck('D0 trigger injeksi kegagalan persistensi notify deV2 terpasang+terkonfirmasi information_schema (injeksi benar-benar aktif)',
  (bool)$okTrg&&$trg!==null&&$trg['EVENT_MANIPULATION']==='INSERT'
  &&$trg['ACTION_TIMING']==='BEFORE'&&$trg['EVENT_OBJECT_TABLE']==='qris_notif_log',
  json_encode($trg).' err='.$v2->error);

$r=postNotify($dedupe,$amt,'ShopeePay Merchant',$txt,'id.co.shopee.pay');
$s=state($v2,$pel,$pid,$dedupe);
ck('D1 notify deV2 saat persistensi gagal: BUKAN ACK (http!=200 matched/ambiguous, ok=false), nol baris log, nol efek ekonomis (UNPAID poin7 masa5 ledger0 outbox0)',
  !isAck($r)&&$r[0]!==200&&(($r[1]['ok']??null)===false)&&noEcon($s,0),
  'http='.$r[0].' resp='.json_encode($r[1]).' raw='.substr((string)$r[2],0,300).' state='.json_encode($s));

// Redeliver selagi masih gagal: tetap tidak boleh di-ACK.
$r=postNotify($dedupe,$amt,'ShopeePay Merchant',$txt,'id.co.shopee.pay');
$s=state($v2,$pel,$pid,$dedupe);
ck('D2 redeliver deV2 selagi persistensi masih gagal: tetap BUKAN ACK, nol baris log, nol efek ekonomis',
  !isAck($r)&&$r[0]!==200&&(($r[1]['ok']??null)===false)&&noEcon($s,0),
  'http='.$r[0].' resp='.json_encode($r[1]).' state='.json_encode($s));

// Pulih -> retry identik: tepat 1 event durable.
$v2->query("DROP TRIGGER IF EXISTS a111_fail_log_ins");
$trgLeft=qn($v2,"SELECT COUNT(*) n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2' AND TRIGGER_NAME='a111_fail_log_ins'");
$r=postNotify($dedupe,$amt,'ShopeePay Merchant',$txt,'id.co.shopee.pay');
$row=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at FROM qris_notif_log WHERE dedupe_key='$dedupe'");
$s=state($v2,$pel,$pid,$dedupe);
ck('D3 retry identik sesudah pulih: 200 ambiguous, tepat 1 event durable terikat proforma/pelanggan persis, applied kosong, nol efek ekonomis (UNPAID poin7 masa5 ledger0 outbox0)',
  $trgLeft===0&&$r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&$row!==null&&(int)($row['matched_id_proforma']??0)===$pid
  &&(int)($row['matched_id_pelanggan']??0)===$pel&&empty($row['applied_at'])
  &&noEcon($s,1),
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row).' state='.json_encode($s));

// Duplikat sesudah retry: tetap tepat 1 event durable.
$r=postNotify($dedupe,$amt,'ShopeePay Merchant',$txt,'id.co.shopee.pay');
$s=state($v2,$pel,$pid,$dedupe);
ck('D4 duplikat sesudah retry: 200 ambiguous/duplicate, tetap tepat 1 event durable, nol efek kedua (UNPAID poin7 masa5 ledger0 outbox0)',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'&&noEcon($s,1),
  'http='.$r[0].' resp='.json_encode($r[1]).' state='.json_encode($s));

echo "RESULT harness-a111a PASS=$pass FAIL=$fail\n";
exit($fail===0?0:1);
