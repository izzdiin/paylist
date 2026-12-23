<?php
// Audit110-A integrated: satu disposable exact
// schema/runtime (WG 11.8.9 + deV2 11.4.14, skema aktual
// 74 trigger tiap billing + DDL kandidat + marker),
// wrapper provision-a108 final, kandidat config audit109-A
// phase2-final notify deV2 (pin proxy) + authority restricted,
// CLI operator release aktual WG + deV2 (bukan writer SQL),
// duplikat pasca-release ACK 200, ledger/poin/masa persis,
// nol efek kedua, fixture pola A106, privilege boundary
// principal final, injeksi kegagalan transaksi SIGNAL
// (notify WG + CLI apply WG/deV2) bukan ACK sukses.
// Merchant EXPIRED
// tanpa deadline: route-hold/manual terlihat + duplikat
// tepat 1; registry merchant TIDAK diklaim terlatih.
// Iso saja, fixture sintetis, nol dispatch.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST='172.20.0.11'; $V2_HOST='172.20.0.12';
$NONEXEC='172.20.0.22';
$ROOT='/srv/a110';
$secret=(string)(getenv('A110A_NOTIFY_SECRET')?:'');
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
$wg=adminConn($WG_HOST,'a110_wg_iso',"$ROOT/authority/ca-wg.pem",'A110A_ROOT_WG_PW');
$v2=adminConn($V2_HOST,'deV2',"$ROOT/authority/ca-v2.pem",'A110A_ROOT_V2_PW');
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
  $body=json_encode(['type'=>'payment','device'=>'A110A','pkg'=>$pkg,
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
$pelW=999911001;$baseW=100000;$kodeW=112;$amtW=$amtOf($baseW,$kodeW);
insertGeneric($wg,'pelanggan',['id_pelanggan'=>$pelW,
  'nama_pelanggan'=>'A110A Test','layanan'=>'A110A-Profile',
  'email'=>"a110a-$pelW@example.invalid",'no_hp'=>'6280000001001',
  'username'=>"a110a-$pelW",'tagihan'=>$baseW,'password'=>'A110A-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A110A-FAKE','masa_aktif'=>5]);
$pidW=insertGeneric($wg,'payment',['idtrx'=>'A110A-WG1',
  'id_pelanggan'=>(string)$pelW,'nama_pelanggan'=>'A110A Test',
  'layanan'=>'A110A-Profile','tagihan'=>$baseW,'status'=>'UNPAID',
  'kode_unik'=>$kodeW,'waktu'=>'2026-11-01 00:00:00']);
$wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidW,$kodeW,$amtW,'alloc','2026-11-01 00:00:00')");
$txtW='Rp'.$fmt($amtW).' di Intermedia Network Solution.';
$r=postNotify('A110A-WG-E1',$amtW,'GoPay Merchant',$txtW,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$row=q1($wg,"SELECT id,match_status,matched_id_pelanggan,matched_id_payment,applied_at FROM paylist_log WHERE dedupe_key='A110A-WG-E1'");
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
$r=postNotify('A110A-WG-E1',$amtW,'GoPay Merchant',$txtW,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
ck('W2 duplikat WG sebelum release: 200 ambiguous tepat 1 baris ledger0',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A110A-WG-E1'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$rel=cli('paylist',relArgs($logW,$pidW,(string)$pelW,'A110A-BUKTI-WG1-1101','gopay'));
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelW");
$row=q1($wg,"SELECT match_status,applied_at FROM paylist_log WHERE id=$logW");
ck('W3 CLI operator release WG aktual uid1000: ok applied PAID ledger tepat1 poin7->17 masa5->35 applied_at terisi',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW")['status']??'')==='PAID'
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35
  &&!empty($row['applied_at']),
  json_encode($rel).' pel='.json_encode($pel).' row='.json_encode($row));
$r=postNotify('A110A-WG-E1',$amtW,'GoPay Merchant',$txtW,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelW");
ck('W4 duplikat WG pasca-CLI-release: ACK 200 matched id string persis, tepat1 baris, ledger/poin/masa nol efek kedua',
  $r[0]===200&&($r[1]['match']['status']??'')==='matched'
  &&($r[1]['match']['id_pelanggan']??null)===(string)$pelW
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A110A-WG-E1'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  'http='.$r[0].' resp='.json_encode($r[1]));
$rel2=cli('paylist',relArgs($logW,$pidW,(string)$pelW,'A110A-BUKTI-WG1-1101','gopay'));
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelW");
ck('W5 retry CLI WG tuple identik idempoten: ledger1 poin17 masa35',
  qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  json_encode($rel2));

// ===== deV2 pelanggan: hold -> CLI release -> duplikat ACK =====
$pelV=999911002;$baseV=100000;$kodeV=211;$amtV=$amtOf($baseV,$kodeV);
insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pelV,
  'nama_pelanggan'=>'A110A Test','layanan'=>'A110A-Profile',
  'email'=>"a110a-$pelV@example.invalid",'email2'=>"a110a2-$pelV@example.invalid",
  'no_hp'=>'6280000001002','no_hp2'=>'6280000001003',
  'username'=>"a110a-$pelV",'tagihan'=>$baseV,'password'=>'A110A-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A110A-FAKE','masa_aktif'=>5]);
$pidV=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A110A-$pelV-$kodeV",
  'id_pelanggan'=>$pelV,'nama_pelanggan'=>'A110A Test',
  'layanan'=>'A110A-Profile','tagihan'=>$baseV,'total_tagihan'=>$baseV,
  'status'=>'UNPAID','kode_unik'=>$kodeV,
  'tanggal_terbit'=>'2026-11-01 00:00:00']);
$v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidV,$kodeV,$amtV,'alloc','2026-11-01 00:00:00')");
$txtV='Rp'.$fmt($amtV).' diterima di Netter.';
$r=postNotify('A110A-V2-E1',$amtV,'ShopeePay Merchant',$txtV,
  'id.co.shopee.pay',$NONEXEC,18768,'/bayarQR/notify.php');
$row=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at FROM qris_notif_log WHERE dedupe_key='A110A-V2-E1'");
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
$r=postNotify('A110A-V2-E1',$amtV,'ShopeePay Merchant',$txtV,
  'id.co.shopee.pay',$NONEXEC,18768,'/bayarQR/notify.php');
ck('V2 duplikat deV2 sebelum release: 200 ambiguous tepat1 baris ledger0',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A110A-V2-E1'")===1
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$rel=cli('bayarQR',relArgs($logV,$pidV,(string)$pelV,'A110A-BUKTI-V1-1101','shopeepay'));
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
$row=q1($v2,"SELECT match_status,applied_at FROM qris_notif_log WHERE id=$logV");
ck('V3 CLI operator release deV2 aktual uid1000: ok applied PAID ledger tepat1 poin7->17 masa5->35 applied_at terisi',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV")['status']??'')==='PAID'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35
  &&!empty($row['applied_at']),
  json_encode($rel).' pel='.json_encode($pel).' row='.json_encode($row));
$r=postNotify('A110A-V2-E1',$amtV,'ShopeePay Merchant',$txtV,
  'id.co.shopee.pay',$NONEXEC,18768,'/bayarQR/notify.php');
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
ck('V4 duplikat deV2 pasca-CLI-release: ACK 200 matched, tepat1 baris, ledger/poin/masa nol efek kedua',
  $r[0]===200&&($r[1]['match']['status']??'')==='matched'
  &&qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A110A-V2-E1'")===1
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  'http='.$r[0].' resp='.json_encode($r[1]));
$rel2=cli('bayarQR',relArgs($logV,$pidV,(string)$pelV,'A110A-BUKTI-V1-1101','shopeepay'));
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
ck('V5 retry CLI deV2 tuple identik idempoten: ledger1 poin17 masa35',
  qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  json_encode($rel2));

// ===== Merchant EXPIRED tanpa deadline: route-hold manual =====
$pelM=999911003;$baseM=80000;$kodeM=182;$amtM=$amtOf($baseM,$kodeM);
insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pelM,
  'nama_pelanggan'=>'A110A Test','layanan'=>'A110A-Profile',
  'email'=>"a110a-$pelM@example.invalid",'email2'=>"a110a2-$pelM@example.invalid",
  'no_hp'=>'6280000001004','no_hp2'=>'6280000001005',
  'username'=>"a110a-$pelM",'tagihan'=>$baseM,'password'=>'A110A-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A110A-FAKE','masa_aktif'=>5]);
$mid='mid_'.str_repeat('a110a',6).'ab';
$pidM=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A110A-$pelM-$kodeM",
  'id_pelanggan'=>$pelM,'nama_pelanggan'=>'A110A Test',
  'layanan'=>'A110A-Profile','tagihan'=>$baseM,'total_tagihan'=>$baseM,
  'status'=>'EXPIRED','kode_unik'=>$kodeM,
  'tanggal_terbit'=>date('Y-m-d H:i:s',time()-86400*2),
  'expired_at'=>gmdate('Y-m-d H:i:s',time()-86400),
  'code_retired_at'=>null,'merchant_id_snapshot'=>$mid,
  'retention_deadline_utc'=>null]);
$v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidM,$kodeM,$amtM,'alloc','2026-11-01 00:00:00')");
$txtM='Rp'.$fmt($amtM).' diterima di Netter.';
$r=postNotify('A110A-V2-M1',$amtM,'ShopeePay Merchant',$txtM,
  'id.co.shopee.pay',$NONEXEC,18768,'/bayarQR/notify.php');
$row=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,apply_note FROM qris_notif_log WHERE dedupe_key='A110A-V2-M1'");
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
$r=postNotify('A110A-V2-M1',$amtM,'ShopeePay Merchant',$txtM,
  'id.co.shopee.pay',$NONEXEC,18768,'/bayarQR/notify.php');
ck('M2 duplikat merchant route-hold: 200 duplicate route_hold tepat1 baris, EXPIRED ledger0 nol efek kedua',
  $r[0]===200&&($r[1]['duplicate']??null)===true
  &&($r[1]['match']['route_hold']??null)===true
  &&qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A110A-V2-M1'")===1
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidM")['status']??'')==='EXPIRED'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelM")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$queue=qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A110A-V2-M1' AND applied_at IS NULL AND match_status='ambiguous' AND apply_note LIKE '%route-hold%' AND apply_note LIKE '%antrean operator%'");
ck('M3 manual terlihat: antrean operator query tepat1 baris route-hold belum applied',
  $queue===1,'queue='.$queue);
$nc=sslConn($V2_HOST,'qris_notify_v2','A110A_NOTIFY_V2_PW','deV2',"$ROOT/authority/ca-v2.pem");
$neg=$nc!==null;
if($nc){foreach(["SELECT retention_days FROM paylist_retention_config LIMIT 1",
  "SELECT merchant_id FROM paylist_merchant_registry LIMIT 1",
  "INSERT INTO paylist_merchant_registry (merchant_id) VALUES ('x')"] as $sql){
  if($nc->query($sql)!==false)$neg=false;}
  $nc->close();}
ck('M4 notify deV2 tanpa grant registry/retention mentah (struktural; fungsi registry operator tidak diuji)',$neg);

// ===== Privilege boundary principal final (aktual, TLS) =====
// Denied wajib errno grant (1142/1143/1227), bukan error lain.
function denied($c,$sql){ if($c===null)return false;
  $r=@$c->query($sql); if($r!==false)return false;
  return in_array((int)$c->errno,[1142,1143,1227],true); }
function readOk($c,$sql){ if($c===null)return false;
  $r=@$c->query($sql); return $r!==false; }
$econW=["UPDATE payment SET status='PAID' WHERE id=$pidW",
  "UPDATE pelanggan SET poin=999,masa_aktif=999 WHERE id_pelanggan=$pelW",
  "INSERT INTO pemasukan (id_pelanggan) VALUES ($pelW)",
  "DELETE FROM payment WHERE id=$pidW"];
$econV=["UPDATE proforma SET status='PAID' WHERE id=$pidV",
  "UPDATE pelanggan SET poin=999,masa_aktif=999 WHERE id_pelanggan=$pelV",
  "INSERT INTO pemasukan (id_pelanggan) VALUES ($pelV)",
  "DELETE FROM proforma WHERE id=$pidV"];
$prins=[
 ['P1 notify WG paylist_notify_wg',sslConn($WG_HOST,'paylist_notify_wg','A110A_NOTIFY_WG_PW','a110_wg_iso',"$ROOT/authority/ca-wg.pem"),$econW,null],
 ['P2 notify deV2 qris_notify_v2',sslConn($V2_HOST,'qris_notify_v2','A110A_NOTIFY_V2_PW','deV2',"$ROOT/authority/ca-v2.pem"),$econV,null],
 ['P3 web WG a106_web_wg',sslConn($WG_HOST,'a106_web_wg','A110A_WEB_WG_PW','a110_wg_iso',"$ROOT/authority/ca-wg.pem"),$econW,"SELECT COUNT(*) n FROM pelanggan"],
 ['P4 web deV2 a106_web_v2',sslConn($V2_HOST,'a106_web_v2','A110A_WEB_V2_PW','deV2',"$ROOT/authority/ca-v2.pem"),$econV,"SELECT COUNT(*) n FROM pelanggan"],
 ['P5 worker WG a106_worker_wg',sslConn($WG_HOST,'a106_worker_wg','A110A_WORKER_WG_PW','a110_wg_iso',"$ROOT/authority/ca-wg.pem"),$econW,null],
 ['P6 worker deV2 a106_worker_v2',sslConn($V2_HOST,'a106_worker_v2','A110A_WORKER_V2_PW','deV2',"$ROOT/authority/ca-v2.pem"),$econV,null],
 ['P7 ro WG a106_ro_wg',sslConn($WG_HOST,'a106_ro_wg','A110A_RO_WG_PW','a110_wg_iso',"$ROOT/authority/ca-wg.pem"),$econW,"SELECT COUNT(*) n FROM pelanggan"],
 ['P8 ro deV2 a106_ro_v2',sslConn($V2_HOST,'a106_ro_v2','A110A_RO_V2_PW','deV2',"$ROOT/authority/ca-v2.pem"),$econV,"SELECT COUNT(*) n FROM pelanggan"],
];
foreach($prins as [$label,$c,$econs,$readSql]){
  $allDenied=$c!==null; $errs=[];
  foreach($econs as $sql){ if(!denied($c,$sql)){$allDenied=false;$errs[]=(int)($c->errno??-1);} }
  $readNote=''; $readPass=true;
  if($readSql!==null){ $readPass=readOk($c,$readSql); $readNote=' baca-pelanggan='.($readPass?'ok':'GAGAL'); }
  ck($label.': tulis ekonomi langsung ditolak grant (payment/proforma PAID, poin/masa, ledger, delete)'.$readNote,
    $allDenied&&$readPass,'errno-gagal='.json_encode($errs));
  if($c)$c->close();
}
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelW");
ck('P9 sesudah semua percobaan tulis: WG poin17 masa35 ledger1 utuh',
  (int)$pel['poin']===17&&(int)$pel['masa_aktif']===35
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===1);
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
ck('P10 sesudah semua percobaan tulis: deV2 poin17 masa35 ledger1 utuh',
  (int)$pel['poin']===17&&(int)$pel['masa_aktif']===35
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===1);
// Writer hanya CLI operator: web uid mencoba CLI release tuple WG.
[$rcWeb,$outWeb]=sh('cd '.escapeshellarg("$ROOT/html")
  .' && setpriv --reuid=1002 --regid=1006 --clear-groups --no-new-privs php paylist/containment_release.php '
  .relArgs($logW,$pidW,(string)$pelW,'A110A-BUKTI-WG1-1101','gopay'));
$jWeb=json_decode(trim($outWeb),true);
ck('P11 CLI release sebagai web uid1002 ditolak (bukan ok/applied), ledger tetap1',
  $rcWeb!==0||empty($jWeb['ok'])||empty($jWeb['applied']),
  'rc='.$rcWeb.' out='.substr($outWeb,0,300));
ck('P12 ledger WG tetap tepat1 sesudah percobaan CLI web',
  qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===1);

// ===== Kegagalan transaksi tidak pernah jadi ACK sukses =====
// T1: notify WG, trigger SIGNAL saat INSERT log (apply/hold gagal).
$pelT1=999911011;$baseT1=100000;$kodeT1=113;$amtT1=$amtOf($baseT1,$kodeT1);
insertGeneric($wg,'pelanggan',['id_pelanggan'=>$pelT1,
  'nama_pelanggan'=>'A110A Test','layanan'=>'A110A-Profile',
  'email'=>"a110a-$pelT1@example.invalid",'no_hp'=>'6280000001011',
  'username'=>"a110a-$pelT1",'tagihan'=>$baseT1,'password'=>'A110A-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A110A-FAKE','masa_aktif'=>5]);
$pidT1=insertGeneric($wg,'payment',['idtrx'=>'A110A-WG-T1',
  'id_pelanggan'=>(string)$pelT1,'nama_pelanggan'=>'A110A Test',
  'layanan'=>'A110A-Profile','tagihan'=>$baseT1,'status'=>'UNPAID',
  'kode_unik'=>$kodeT1,'waktu'=>'2026-11-01 00:00:00']);
$wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidT1,$kodeT1,$amtT1,'alloc','2026-11-01 00:00:00')");
$txtT1='Rp'.$fmt($amtT1).' di Intermedia Network Solution.';
$wg->query("DROP TRIGGER IF EXISTS a110_fail_log_ins");
$okTrg=$wg->query("CREATE TRIGGER a110_fail_log_ins BEFORE INSERT ON paylist_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a110 injected failure'");
ck('T1a trigger injeksi kegagalan notify WG terpasang (injeksi benar-benar aktif)',(bool)$okTrg,$wg->error);
$r=postNotify('A110A-WG-T1',$amtT1,'GoPay Merchant',$txtT1,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelT1");
ck('T1b notify saat transaksi gagal: BUKAN ACK sukses (http!=200 matched/ambiguous), nol baris log, UNPAID poin7 masa5 ledger0',
  $r[0]!==200
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A110A-WG-T1'")===0
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidT1")['status']??'')==='UNPAID'
  &&(int)$pel['poin']===7&&(int)$pel['masa_aktif']===5
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT1")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' raw='.substr((string)$r[2],0,300));
$wg->query("DROP TRIGGER IF EXISTS a110_fail_log_ins");
$r=postNotify('A110A-WG-T1',$amtT1,'GoPay Merchant',$txtT1,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$row=q1($wg,"SELECT id,applied_at FROM paylist_log WHERE dedupe_key='A110A-WG-T1'");
ck('T1c redeliver sesudah pulih: 200 ambiguous tepat1 baris ledger0',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A110A-WG-T1'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT1")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$logT1=(int)($row['id']??0);
$rel=cli('paylist',relArgs($logT1,$pidT1,(string)$pelT1,'A110A-BUKTI-T1-1101','gopay'));
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelT1");
ck('T1d CLI release sesudah kegagalan notify: tepat sekali PAID ledger1 poin17 masa35',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidT1")['status']??'')==='PAID'
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT1")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  json_encode($rel));
$r=postNotify('A110A-WG-T1',$amtT1,'GoPay Merchant',$txtT1,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
ck('T1e duplikat pasca-release: ACK 200 matched nol efek kedua ledger1',
  $r[0]===200&&($r[1]['match']['status']??'')==='matched'
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT1")===1,
  'http='.$r[0].' resp='.json_encode($r[1]));

// T2: CLI release deV2, trigger SIGNAL saat INSERT pemasukan (apply gagal).
$pelT2=999911012;$baseT2=100000;$kodeT2=212;$amtT2=$amtOf($baseT2,$kodeT2);
insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pelT2,
  'nama_pelanggan'=>'A110A Test','layanan'=>'A110A-Profile',
  'email'=>"a110a-$pelT2@example.invalid",'email2'=>"a110a2-$pelT2@example.invalid",
  'no_hp'=>'6280000001012','no_hp2'=>'6280000001013',
  'username'=>"a110a-$pelT2",'tagihan'=>$baseT2,'password'=>'A110A-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A110A-FAKE','masa_aktif'=>5]);
$pidT2=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A110A-$pelT2-$kodeT2",
  'id_pelanggan'=>$pelT2,'nama_pelanggan'=>'A110A Test',
  'layanan'=>'A110A-Profile','tagihan'=>$baseT2,'total_tagihan'=>$baseT2,
  'status'=>'UNPAID','kode_unik'=>$kodeT2,
  'tanggal_terbit'=>'2026-11-01 00:00:00']);
$v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidT2,$kodeT2,$amtT2,'alloc','2026-11-01 00:00:00')");
$txtT2='Rp'.$fmt($amtT2).' diterima di Netter.';
$r=postNotify('A110A-V2-T2',$amtT2,'ShopeePay Merchant',$txtT2,
  'id.co.shopee.pay',$NONEXEC,18768,'/bayarQR/notify.php');
$row=q1($v2,"SELECT id,applied_at FROM qris_notif_log WHERE dedupe_key='A110A-V2-T2'");
ck('T2a hold deV2 sebelum injeksi: 200 ambiguous ledger0',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT2")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$logT2=(int)($row['id']??0);
$v2->query("DROP TRIGGER IF EXISTS a110_fail_ledger_ins");
$okTrg=$v2->query("CREATE TRIGGER a110_fail_ledger_ins BEFORE INSERT ON pemasukan FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a110 injected failure'");
ck('T2b trigger injeksi kegagalan apply deV2 terpasang',(bool)$okTrg,$v2->error);
$rel=cli('bayarQR',relArgs($logT2,$pidT2,(string)$pelT2,'A110A-BUKTI-T2-1101','shopeepay'));
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelT2");
$row=q1($v2,"SELECT applied_at FROM qris_notif_log WHERE id=$logT2");
ck('T2c CLI release saat transaksi apply gagal: BUKAN ok/applied, nol kredit parsial (UNPAID poin7 masa5 ledger0 applied kosong)',
  (empty($rel['ok'])||empty($rel['applied']))
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidT2")['status']??'')==='UNPAID'
  &&(int)$pel['poin']===7&&(int)$pel['masa_aktif']===5
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT2")===0
  &&empty($row['applied_at']),
  json_encode($rel).' pel='.json_encode($pel));
$r=postNotify('A110A-V2-T2',$amtT2,'ShopeePay Merchant',$txtT2,
  'id.co.shopee.pay',$NONEXEC,18768,'/bayarQR/notify.php');
ck('T2d duplikat notify sesudah CLI gagal: BUKAN ACK matched (tetap held/park), ledger0',
  !(($r[0]===200)&&(($r[1]['match']['status']??'')==='matched'))
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT2")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$v2->query("DROP TRIGGER IF EXISTS a110_fail_ledger_ins");
$rel=cli('bayarQR',relArgs($logT2,$pidT2,(string)$pelT2,'A110A-BUKTI-T2-1101','shopeepay'));
$pel=q1($v2,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelT2");
ck('T2e retry CLI sesudah pulih: tepat sekali PAID ledger1 poin17 masa35',
  !empty($rel['ok'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidT2")['status']??'')==='PAID'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT2")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  json_encode($rel).' pel='.json_encode($pel));
$r=postNotify('A110A-V2-T2',$amtT2,'ShopeePay Merchant',$txtT2,
  'id.co.shopee.pay',$NONEXEC,18768,'/bayarQR/notify.php');
$rel2=cli('bayarQR',relArgs($logT2,$pidT2,(string)$pelT2,'A110A-BUKTI-T2-1101','shopeepay'));
ck('T2f duplikat ACK 200 matched + retry CLI idempoten: ledger tetap1 nol efek kedua',
  $r[0]===200&&($r[1]['match']['status']??'')==='matched'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT2")===1,
  'http='.$r[0].' resp='.json_encode($r[1]).' rel2='.json_encode($rel2));

// T3: CLI release WG, trigger SIGNAL saat INSERT pemasukan.
$pelT3=999911013;$baseT3=100000;$kodeT3=114;$amtT3=$amtOf($baseT3,$kodeT3);
insertGeneric($wg,'pelanggan',['id_pelanggan'=>$pelT3,
  'nama_pelanggan'=>'A110A Test','layanan'=>'A110A-Profile',
  'email'=>"a110a-$pelT3@example.invalid",'no_hp'=>'6280000001014',
  'username'=>"a110a-$pelT3",'tagihan'=>$baseT3,'password'=>'A110A-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A110A-FAKE','masa_aktif'=>5]);
$pidT3=insertGeneric($wg,'payment',['idtrx'=>'A110A-WG-T3',
  'id_pelanggan'=>(string)$pelT3,'nama_pelanggan'=>'A110A Test',
  'layanan'=>'A110A-Profile','tagihan'=>$baseT3,'status'=>'UNPAID',
  'kode_unik'=>$kodeT3,'waktu'=>'2026-11-01 00:00:00']);
$wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidT3,$kodeT3,$amtT3,'alloc','2026-11-01 00:00:00')");
$txtT3='Rp'.$fmt($amtT3).' di Intermedia Network Solution.';
$r=postNotify('A110A-WG-T3',$amtT3,'GoPay Merchant',$txtT3,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$row=q1($wg,"SELECT id FROM paylist_log WHERE dedupe_key='A110A-WG-T3'");
ck('T3a hold WG sebelum injeksi: 200 ambiguous ledger0',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT3")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));
$logT3=(int)($row['id']??0);
$wg->query("DROP TRIGGER IF EXISTS a110_fail_ledger_ins");
$okTrg=$wg->query("CREATE TRIGGER a110_fail_ledger_ins BEFORE INSERT ON pemasukan FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a110 injected failure'");
ck('T3b trigger injeksi kegagalan apply WG terpasang',(bool)$okTrg,$wg->error);
$rel=cli('paylist',relArgs($logT3,$pidT3,(string)$pelT3,'A110A-BUKTI-T3-1101','gopay'));
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelT3");
$row=q1($wg,"SELECT applied_at FROM paylist_log WHERE id=$logT3");
ck('T3c CLI release WG saat transaksi gagal: BUKAN ok/applied, nol kredit parsial (UNPAID poin7 masa5 ledger0 applied kosong)',
  (empty($rel['ok'])||empty($rel['applied']))
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidT3")['status']??'')==='UNPAID'
  &&(int)$pel['poin']===7&&(int)$pel['masa_aktif']===5
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT3")===0
  &&empty($row['applied_at']),
  json_encode($rel).' pel='.json_encode($pel));
$wg->query("DROP TRIGGER IF EXISTS a110_fail_ledger_ins");
$rel=cli('paylist',relArgs($logT3,$pidT3,(string)$pelT3,'A110A-BUKTI-T3-1101','gopay'));
$pel=q1($wg,"SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelT3");
ck('T3d retry CLI WG sesudah pulih: tepat sekali PAID ledger1 poin17 masa35',
  !empty($rel['ok'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidT3")['status']??'')==='PAID'
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT3")===1
  &&(int)$pel['poin']===17&&(int)$pel['masa_aktif']===35,
  json_encode($rel).' pel='.json_encode($pel));
$r=postNotify('A110A-WG-T3',$amtT3,'GoPay Merchant',$txtT3,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
ck('T3e duplikat pasca-retry: ACK 200 matched ledger tetap1 nol efek kedua',
  $r[0]===200&&($r[1]['match']['status']??'')==='matched'
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelT3")===1,
  'http='.$r[0].' resp='.json_encode($r[1]));

// ===== Config final restricted terlihat dari web =====
[$rcCfg,$outCfg]=sh('setpriv --reuid=1002 --regid=1006 --clear-groups --no-new-privs cat '
  .escapeshellarg("$ROOT/paylist-release-authority.json"));
$dbCfg=(string)@file_get_contents("$ROOT/html/db_config.php");
ck('X1 web uid1002 tidak bisa membaca config otoritas writer/ro; db_config exec hanya notify WG restricted',
  $rcCfg!==0&&strpos($dbCfg,'paylist_notify_wg')!==false
  &&strpos($dbCfg,'a106_writer')===false&&strpos($dbCfg,'a106_ro')===false
  &&strpos($dbCfg,'warganet_stg')===false,
  'rc='.$rcCfg);

echo "RESULT harness-a110a PASS=$pass FAIL=$fail\n";
exit($fail===0?0:1);
