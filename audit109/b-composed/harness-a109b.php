<?php
// Audit109-B composed smoke: satu disposable exact
// schema/runtime (WG 11.8.9 + deV2 11.4.14, skema aktual
// 74 trigger tiap billing + DDL kandidat + marker),
// wrapper provision-a108 final, config final restricted
// (db_config notify saja; authority ro/writer restricted),
// CLI operator release aktual WG + deV2 (bukan writer SQL),
// duplikat pasca-release ACK 200, ledger/poin/masa persis,
// nol efek kedua, fixture pola A106. Merchant EXPIRED
// tanpa deadline: route-hold/manual terlihat + duplikat
// tepat 1; registry merchant TIDAK diklaim terlatih.
// Iso saja, fixture sintetis, nol dispatch.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST='172.43.0.11'; $V2_HOST='172.43.0.12';
$NONEXEC='172.43.0.22';
$ROOT='/srv/a109';
$secret=(string)(getenv('A109B_NOTIFY_SECRET')?:'');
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
function sslConn($host,$user,$pwEnv,$db,$ca){
  mysqli_report(MYSQLI_REPORT_OFF);
  $c=mysqli_init();$c->ssl_set(null,null,$ca,null,null);
  $ok=$c->real_connect($host,$user,(string)getenv($pwEnv),$db,3306,null,
    MYSQLI_CLIENT_SSL|MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
  return $ok?$c:null;}
$wg=adminConn($WG_HOST,'a109_wg_iso',"$ROOT/authority/ca-wg.pem",'A109B_ROOT_WG_PW');
$v2=adminConn($V2_HOST,'a109_v2_iso',"$ROOT/authority/ca-v2.pem",'A109B_ROOT_V2_PW');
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
  $body=json_encode(['type'=>'payment','device'=>'A109B','pkg'=>$pkg,
    'dedupe_key'=>$dedupe,'title'=>$title,'text'=>$text,
    'amount'=>$amount,'notif_time'=>$GLOBALS['notifTime']]);
  return httpRaw($host,$port,$path,$body,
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
$paidAt=date('Y-m-d H:00:00',time()-3600);
// Fixture A106: notif_time tetap per event; duplikat identik
// persis (berubah = payload tamper -> 500, terbukti run1).
$GLOBALS['notifTime']=date('Y-m-d H:i:s',time()-1800);
function relArgs($logId,$pid,$target,$bukti,$provider){
  global $paidAt;
  return '--log='.(int)$logId.' --payment='.(int)$pid
    .' --actor=Izzudin --evidence='.escapeshellarg($bukti)
    .' --paid-at='.escapeshellarg($paidAt)
    .' --target='.escapeshellarg((string)$target)
    .' --provider='.$provider;}

foreach([$wg,$v2] as $db){
  $db->query("DELETE FROM paylist_config");
  $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('".hash('sha256',$secret)."')");
  try{$db->query("INSERT INTO poin_status (status_pembayaran,poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1),('PAID',99) ON DUPLICATE KEY UPDATE poin=VALUES(poin)");}
  catch(Throwable $e){echo "WARN poin: ".$e->getMessage()."\n";}
}

// ===== WG pelanggan: hold -> CLI release -> duplikat ACK =====
$pelW=999910901;$baseW=100000;$kodeW=112;$amtW=$amtOf($baseW,$kodeW);
insertGeneric($wg,'pelanggan',['id_pelanggan'=>$pelW,
  'nama_pelanggan'=>'A109B Test','layanan'=>'A109B-Profile',
  'email'=>"a109b-$pelW@example.invalid",'no_hp'=>'6280000000901',
  'username'=>"a109b-$pelW",'tagihan'=>$baseW,'password'=>'A109B-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A109B-FAKE','masa_aktif'=>5]);
$pidW=insertGeneric($wg,'payment',['idtrx'=>'A109B-WG1',
  'id_pelanggan'=>(string)$pelW,'nama_pelanggan'=>'A109B Test',
  'layanan'=>'A109B-Profile','tagihan'=>$baseW,'status'=>'UNPAID',
  'kode_unik'=>$kodeW,'waktu'=>'2026-11-01 00:00:00']);
$wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidW,$kodeW,$amtW,'alloc','2026-11-01 00:00:00')");
$txtW='Rp'.$fmt($amtW).' di Intermedia Network Solution.';
$r=postNotify('A109B-WG-E1',$amtW,'GoPay Merchant',$txtW,
  'com.gojek.gopaymerchant','127.0.0.1',18757,'/paylist/notify.php');
$row=q1($wg,"SELECT id,match_status,matched_id_pelanggan,matched_id_payment,applied_at FROM paylist_log WHERE dedupe_key='A109B-WG-E1'");
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelW");
ck('W1 hold WG notify aktual: 200 ambiguous candidates=1 terikat persis, UNPAID poin7 masa5 ledger0',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&(int)($r[1]['match']['candidates']??-1)===1
  &&(string)($row['matched_id_pelanggan']??'')===(string)$pelW
  &&(int)($row['matched_id_payment']??0)===$pidW&&empty($row['applied_at'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW")['status']??'')==='UNPAID'
  &&(int)$pel['poin']===7&&(int)$pel['masa_aktif']===5
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row));
$logW=(int)($row['id']??0);
$r=postNotify('A109B-WG-E1',$amtW,'GoPay Merchant',$txtW,
  'com.gojek.gopaymerchant','127.0.0.1',18757,'/paylist/notify.php');
ck('W2 duplikat WG sebelum release: 200 ambiguous tepat 1 baris ledger0',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A109B-WG-E1'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$rel=cli('paylist',relArgs($logW,$pidW,(string)$pelW,'A109B-BUKTI-WG1-1101','gopay'));
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelW");
$row=q1($wg,"SELECT match_status,applied_at FROM paylist_log WHERE id=$logW");
ck('W3 CLI operator release WG aktual uid1000: ok applied PAID ledger tepat1 poin7->17 masa5->35 applied_at terisi',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW")['status']??'')==='PAID'
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35
  &&!empty($row['applied_at']),
  json_encode($rel).' pel='.json_encode($pel).' row='.json_encode($row));
$r=postNotify('A109B-WG-E1',$amtW,'GoPay Merchant',$txtW,
  'com.gojek.gopaymerchant','127.0.0.1',18757,'/paylist/notify.php');
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelW");
ck('W4 duplikat WG pasca-CLI-release: ACK 200 matched id string persis, tepat1 baris, ledger/poin/masa nol efek kedua',
  $r[0]===200&&($r[1]['match']['status']??'')==='matched'
  &&($r[1]['match']['id_pelanggan']??null)===(string)$pelW
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A109B-WG-E1'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  'http='.$r[0].' resp='.json_encode($r[1]));
$rel2=cli('paylist',relArgs($logW,$pidW,(string)$pelW,'A109B-BUKTI-WG1-1101','gopay'));
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelW");
ck('W5 retry CLI WG tuple identik idempoten: ledger1 poin17 masa35',
  qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  json_encode($rel2));

// ===== deV2 pelanggan: hold -> CLI release -> duplikat ACK =====
$pelV=999910902;$baseV=100000;$kodeV=211;$amtV=$amtOf($baseV,$kodeV);
insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pelV,
  'nama_pelanggan'=>'A109B Test','layanan'=>'A109B-Profile',
  'email'=>"a109b-$pelV@example.invalid",'email2'=>"a109b2-$pelV@example.invalid",
  'no_hp'=>'6280000000902','no_hp2'=>'6280000000903',
  'username'=>"a109b-$pelV",'tagihan'=>$baseV,'password'=>'A109B-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A109B-FAKE','masa_aktif'=>5]);
$pidV=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A109B-$pelV-$kodeV",
  'id_pelanggan'=>$pelV,'nama_pelanggan'=>'A109B Test',
  'layanan'=>'A109B-Profile','tagihan'=>$baseV,'total_tagihan'=>$baseV,
  'status'=>'UNPAID','kode_unik'=>$kodeV,
  'tanggal_terbit'=>'2026-11-01 00:00:00']);
$v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidV,$kodeV,$amtV,'alloc','2026-11-01 00:00:00')");
$txtV='Rp'.$fmt($amtV).' diterima di Netter.';
$r=postNotify('A109B-V2-E1',$amtV,'ShopeePay Merchant',$txtV,
  'id.co.shopee.pay',$NONEXEC,18758,'/bayarQR/notify.php');
$row=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at FROM qris_notif_log WHERE dedupe_key='A109B-V2-E1'");
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
ck('V1 hold deV2 notify aktual: 200 ambiguous terikat proforma persis, UNPAID poin7 masa5 ledger0',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&(int)($row['matched_id_proforma']??0)===$pidV
  &&(int)($row['matched_id_pelanggan']??0)===$pelV&&empty($row['applied_at'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV")['status']??'')==='UNPAID'
  &&(int)$pel['poin']===7&&(int)$pel['masa_aktif']===5
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row));
$logV=(int)($row['id']??0);
$r=postNotify('A109B-V2-E1',$amtV,'ShopeePay Merchant',$txtV,
  'id.co.shopee.pay',$NONEXEC,18758,'/bayarQR/notify.php');
ck('V2 duplikat deV2 sebelum release: 200 ambiguous tepat1 baris ledger0',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A109B-V2-E1'")===1
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$rel=cli('bayarQR',relArgs($logV,$pidV,(string)$pelV,'A109B-BUKTI-V1-1101','shopeepay'));
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
$row=q1($v2,"SELECT match_status,applied_at FROM qris_notif_log WHERE id=$logV");
ck('V3 CLI operator release deV2 aktual uid1000: ok applied PAID ledger tepat1 poin7->17 masa5->35 applied_at terisi',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV")['status']??'')==='PAID'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35
  &&!empty($row['applied_at']),
  json_encode($rel).' pel='.json_encode($pel).' row='.json_encode($row));
$r=postNotify('A109B-V2-E1',$amtV,'ShopeePay Merchant',$txtV,
  'id.co.shopee.pay',$NONEXEC,18758,'/bayarQR/notify.php');
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
ck('V4 duplikat deV2 pasca-CLI-release: ACK 200 matched, tepat1 baris, ledger/poin/masa nol efek kedua',
  $r[0]===200&&($r[1]['match']['status']??'')==='matched'
  &&qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A109B-V2-E1'")===1
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  'http='.$r[0].' resp='.json_encode($r[1]));
$rel2=cli('bayarQR',relArgs($logV,$pidV,(string)$pelV,'A109B-BUKTI-V1-1101','shopeepay'));
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
ck('V5 retry CLI deV2 tuple identik idempoten: ledger1 poin17 masa35',
  qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  json_encode($rel2));

// ===== Merchant EXPIRED tanpa deadline: route-hold manual =====
$pelM=999910903;$baseM=80000;$kodeM=182;$amtM=$amtOf($baseM,$kodeM);
insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pelM,
  'nama_pelanggan'=>'A109B Test','layanan'=>'A109B-Profile',
  'email'=>"a109b-$pelM@example.invalid",'email2'=>"a109b2-$pelM@example.invalid",
  'no_hp'=>'6280000000904','no_hp2'=>'6280000000905',
  'username'=>"a109b-$pelM",'tagihan'=>$baseM,'password'=>'A109B-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A109B-FAKE','masa_aktif'=>5]);
$mid='mid_'.str_repeat('a109b',6).'ab';
$pidM=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A109B-$pelM-$kodeM",
  'id_pelanggan'=>$pelM,'nama_pelanggan'=>'A109B Test',
  'layanan'=>'A109B-Profile','tagihan'=>$baseM,'total_tagihan'=>$baseM,
  'status'=>'EXPIRED','kode_unik'=>$kodeM,
  'tanggal_terbit'=>date('Y-m-d H:i:s',time()-86400*2),
  'expired_at'=>gmdate('Y-m-d H:i:s',time()-86400),
  'code_retired_at'=>null,'merchant_id_snapshot'=>$mid,
  'retention_deadline_utc'=>null]);
$v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidM,$kodeM,$amtM,'alloc','2026-11-01 00:00:00')");
$txtM='Rp'.$fmt($amtM).' diterima di Netter.';
$r=postNotify('A109B-V2-M1',$amtM,'ShopeePay Merchant',$txtM,
  'id.co.shopee.pay',$NONEXEC,18758,'/bayarQR/notify.php');
$row=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,apply_note FROM qris_notif_log WHERE dedupe_key='A109B-V2-M1'");
ck('M1 merchant EXPIRED deadline hilang: 200 route_hold eksplisit candidates=0, note route-hold+antrean operator+SLA, applied kosong, EXPIRED ledger0 (registry tidak diklaim)',
  $r[0]===200&&($r[1]['match']['route_hold']??null)===true
  &&(int)($r[1]['match']['candidates']??-1)===0
  &&$row!==null&&empty($row['applied_at'])
  &&strpos((string)$row['apply_note'],'route-hold')!==false
  &&strpos((string)$row['apply_note'],'antrean operator')!==false
  &&strpos((string)$row['apply_note'],'SLA')!==false
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidM")['status']??'')==='EXPIRED'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelM")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row));
$r=postNotify('A109B-V2-M1',$amtM,'ShopeePay Merchant',$txtM,
  'id.co.shopee.pay',$NONEXEC,18758,'/bayarQR/notify.php');
ck('M2 duplikat merchant route-hold: 200 duplicate route_hold tepat1 baris, EXPIRED ledger0 nol efek kedua',
  $r[0]===200&&($r[1]['duplicate']??null)===true
  &&($r[1]['match']['route_hold']??null)===true
  &&qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A109B-V2-M1'")===1
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidM")['status']??'')==='EXPIRED'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelM")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$queue=qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A109B-V2-M1' AND applied_at IS NULL AND match_status='ambiguous' AND apply_note LIKE '%route-hold%' AND apply_note LIKE '%antrean operator%'");
ck('M3 manual terlihat: antrean operator query tepat1 baris route-hold belum applied',
  $queue===1,'queue='.$queue);
$nc=sslConn($V2_HOST,'qris_notify_v2','A109B_NOTIFY_V2_PW','a109_v2_iso',"$ROOT/authority/ca-v2.pem");
$neg=$nc!==null;
if($nc){foreach(["SELECT retention_days FROM paylist_retention_config LIMIT 1",
  "SELECT merchant_id FROM paylist_merchant_registry LIMIT 1",
  "INSERT INTO paylist_merchant_registry (merchant_id) VALUES ('x')"] as $sql){
  if($nc->query($sql)!==false)$neg=false;}
  $nc->close();}
ck('M4 notify deV2 tanpa grant registry/retention mentah (struktural; fungsi registry operator tidak diuji)',$neg);

// ===== Config final restricted terlihat dari web =====
[$rcCfg,$outCfg]=sh('setpriv --reuid=1002 --regid=1006 --clear-groups --no-new-privs cat '
  .escapeshellarg("$ROOT/paylist-release-authority.json"));
$dbCfg=(string)@file_get_contents("$ROOT/html/db_config.php");
ck('X1 web uid1002 tidak bisa membaca config otoritas writer/ro; db_config exec hanya notify WG restricted',
  $rcCfg!==0&&strpos($dbCfg,'paylist_notify_wg')!==false
  &&strpos($dbCfg,'a106_writer')===false&&strpos($dbCfg,'a106_ro')===false
  &&strpos($dbCfg,'warganet_stg')===false,
  'rc='.$rcCfg);

echo "RESULT harness-a109b PASS=$pass FAIL=$fail\n";
exit($fail===0?0:1);
