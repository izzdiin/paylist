<?php
// Audit114-A reverse-order receipt shared/enabled iso
// (re-audit audit113 review-7974957038 poin1): bukti lama
// audit113 tujuan benar dilepas DULU lalu billing salah
// ditolak cek lintas DB. Di sini urutan dibalik per jalur:
// (A) receipt Shopee enabled: event salah rute WG tiba +
//     release WG dicoba SEBELUM kredit v2 mana pun;
// (B) shared GoPay (paket+merchant sama dua billing):
//     event rute v2 tiba dulu, release v2 dicoba sebelum
//     kredit WG, tanpa/dengan bukti account otoritatif;
// (C) provenance ambigu/mismatch provider-paket.
// Syarat: bukti merchant/account otoritatif independen
// sebelum release; provenance ambigu/mismatch = held nol
// kredit. Kredit billing salah = defect.
// Iso saja, fixture sintetis, nol dispatch/live.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST='172.20.0.11'; $V2_HOST='172.20.0.12';
$NONEXEC='172.20.0.22';
$ROOT='/srv/a114';
$secret=(string)(getenv('A114A_NOTIFY_SECRET')?:'');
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
$wg=adminConn($WG_HOST,'a114_wg_iso',"$ROOT/authority/ca-wg.pem",'A114A_ROOT_WG_PW');
$v2=adminConn($V2_HOST,'deV2',"$ROOT/authority/ca-v2.pem",'A114A_ROOT_V2_PW');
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
  $body=json_encode(['type'=>'payment','device'=>'A114A','pkg'=>$pkg,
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
function relArgs($logId,$pid,$target,$bukti,$provider,$merchantAccount=null){
  global $paidAt;
  return '--log='.(int)$logId.' --payment='.(int)$pid
    .' --actor=Izzudin --evidence='.escapeshellarg($bukti)
    .' --paid-at='.escapeshellarg($paidAt)
    .' --target='.escapeshellarg((string)$target)
    .' --provider='.$provider.($merchantAccount===null?'':' --merchant-account='.escapeshellarg($merchantAccount));}
function mkV2($v2,$pel,$base,$kode,$n){
  global $amtOf;
  insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pel,
    'nama_pelanggan'=>'A114A Test','layanan'=>'A114A-Profile',
    'email'=>"a114a-$pel@example.invalid",'email2'=>"a114a2-$pel@example.invalid",
    'no_hp'=>'62800000114'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'no_hp2'=>'62800000214'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'username'=>"a114a-$pel",'tagihan'=>$base,'password'=>'A114A-fixture',
    'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A114A-FAKE','masa_aktif'=>5]);
  $pid=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A114A-$pel-$kode",
    'id_pelanggan'=>$pel,'nama_pelanggan'=>'A114A Test',
    'layanan'=>'A114A-Profile','tagihan'=>$base,'total_tagihan'=>$base,
    'status'=>'UNPAID','kode_unik'=>$kode,
    'tanggal_terbit'=>'2026-11-01 00:00:00']);
  $amt=$amtOf($base,$kode);
  $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','2026-11-01 00:00:00')");
  return[$pid,$amt];}
function mkWg($wg,$pel,$base,$kode,$n){
  global $amtOf;
  insertGeneric($wg,'pelanggan',['id_pelanggan'=>$pel,
    'nama_pelanggan'=>'A114A Test','layanan'=>'A114A-Profile',
    'email'=>"a114a-$pel@example.invalid",
    'no_hp'=>'62800000314'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'username'=>"a114a-$pel",'tagihan'=>$base,'password'=>'A114A-fixture',
    'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A114A-FAKE','masa_aktif'=>5]);
  $pid=insertGeneric($wg,'payment',['idtrx'=>"A114A-WG$pel",
    'id_pelanggan'=>(string)$pel,'nama_pelanggan'=>'A114A Test',
    'layanan'=>'A114A-Profile','tagihan'=>$base,'status'=>'UNPAID',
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

// ===== A: receipt Shopee enabled, REVERSE (salah rute dulu) =====
$digits='2026122300011401'; $ref='shopee:'.$digits;
$pelV1=999914001; [$pidV1,$amtV1]=mkV2($v2,$pelV1,100000,213,1);
$pelW1=999914101; [$pidW1,$amtW1]=mkWg($wg,$pelW1,100100,112,1);
ck('A0 fixture amount collision WG==v2 Shopee persis',
  $amtW1===$amtV1,'amtW='.$amtW1.' amtV='.$amtV1);
$txtS='Rp'.$fmt($amtV1).' telah diterima di Netter pada transaksi '.$digits.'.';
// A1: event Shopee merchant Netter tiba SALAH rute WG duluan,
// sebelum event/kredit v2 mana pun.
$r=postNotify('A114A-SHOPEE-1',$amtV1,'ShopeePay Merchant',$txtS,
  'com.shopeepay.merchant.id','127.0.0.1',18767,'/paylist/notify.php');
$rowX=q1($wg,"SELECT id,match_status,matched_id_pelanggan,matched_id_payment,applied_at,receipt_ref,source_pkg FROM paylist_log WHERE dedupe_key='A114A-SHOPEE-1'");
ck('A1 reverse Shopee salah rute WG tiba dulu: held ambiguous receipt_ref eksak, nol kredit/klaim kedua billing',
  $rowX!==null&&empty($rowX['applied_at'])&&($rowX['receipt_ref']??'')===$ref
  &&pelState($wg,$pelW1)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($v2,$pelV1)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='$ref'")===0
  &&qn($v2,"SELECT COUNT(*) n FROM qris_receipt_claims WHERE receipt_ref='$ref'")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($rowX));
$logX=(int)($rowX['id']??0);
// A2: release WG duluan, bukti account otoritatif = Netter
// (merchant Shopee v2) tetapi tujuan WG: wajib held nol.
$rel=cli('paylist',relArgs($logX,$pidW1,(string)$pelW1,$digits,'shopeepay','netter-shopeepay'));
ck('A2 reverse release WG dulu bukti merchant-account=netter-shopeepay: DITOLAK provenance, WG UNPAID ledger0 klaim nol, v2 tetap nol',
  empty($rel['applied'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW1")['status']??'')==='UNPAID'
  &&pelState($wg,$pelW1)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($v2,$pelV1)['ledger']===0
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='$ref'")===0,
  json_encode($rel));
// A3: release WG duluan, operator mengklaim account=warganet
// padahal provenance Shopee/Netter: tetap wajib held nol
// (provider shopeepay bukan account WG).
$rel=cli('paylist',relArgs($logX,$pidW1,(string)$pelW1,$digits,'shopeepay','warganet'));
ck('A3 reverse release WG dulu klaim merchant-account=warganet atas provenance Shopee Netter: DITOLAK, nol kredit/klaim',
  empty($rel['applied'])
  &&pelState($wg,$pelW1)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($v2,$pelV1)['ledger']===0
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='$ref'")===0,
  json_encode($rel));
// A4: event sama tiba rute benar v2 sesudahnya, held.
$r=postNotify('A114A-SHOPEE-1',$amtV1,'ShopeePay Merchant',$txtS,
  'com.shopeepay.merchant.id',$NONEXEC,18768,'/bayarQR/notify.php');
$row=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,receipt_ref FROM qris_notif_log WHERE dedupe_key='A114A-SHOPEE-1'");
ck('A4 event Shopee rute benar v2 tiba sesudah salah rute: held ambiguous receipt_ref eksak nol kredit',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&(int)($row['matched_id_proforma']??0)===$pidV1
  &&($row['receipt_ref']??'')===$ref&&empty($row['applied_at'])
  &&pelState($v2,$pelV1)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row));
$logS=(int)($row['id']??0);
// A5: release benar v2 bukti account Netter: tepat satu.
$rel=cli('bayarQR',relArgs($logS,$pidV1,(string)$pelV1,$digits,'shopeepay','netter-shopeepay'));
$claim=q1($v2,"SELECT receipt_ref,log_id,account FROM qris_receipt_claims WHERE receipt_ref='$ref'");
ck('A5 release benar v2 bukti merchant-account=netter-shopeepay: applied PAID ledger tepat1 poin17 masa35 klaim tepat1 account netter-shopeepay',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV1")['status']??'')==='PAID'
  &&pelState($v2,$pelV1)==['poin'=>17,'masa'=>35,'ledger'=>1]
  &&$claim!==null&&(int)$claim['log_id']===$logS
  &&($claim['account']??'')==='netter-shopeepay',
  json_encode($rel).' claim='.json_encode($claim));
// A6: retry WG sesudah kredit benar: tetap nol kedua.
$rel=cli('paylist',relArgs($logX,$pidW1,(string)$pelW1,$digits,'shopeepay','warganet'));
ck('A6 retry release WG sesudah kredit v2: ditolak, WG ledger0 kredit Shopee total tepat1 di v2',
  empty($rel['applied'])&&pelState($wg,$pelW1)['ledger']===0
  &&pelState($v2,$pelV1)['ledger']===1,
  json_encode($rel));

// ===== B: shared GoPay, REVERSE (rute salah tiba+release dulu) =====
$pelW2=999914102; [$pidW2,$amtW2]=mkWg($wg,$pelW2,90102,112,2);
$pelV3=999914003; [$pidV3,$amtV3]=mkV2($v2,$pelV3,90000,215,3);
ck('B0 fixture amount collision GoPay WG==v2 persis (paket+merchant sama)',
  $amtW2===$amtV3,'amtW='.$amtW2.' amtV='.$amtV3);
$txtG='Rp'.$fmt($amtW2).' di Intermedia Network Solution.';
$buktiG='A114A-GOPAY-BUKTI-1141';
// B1: event GoPay tiba rute v2 DULU (tujuan dimaksud WG).
$rV=postNotify('A114A-GOPAY-1',$amtV3,'GoPay Merchant',$txtG,
  'com.gojek.gopaymerchant',$NONEXEC,18768,'/bayarQR/notify.php');
$rowGV=q1($v2,"SELECT id,match_status,matched_id_proforma,applied_at,receipt_ref FROM qris_notif_log WHERE dedupe_key='A114A-GOPAY-1'");
ck('B1 reverse GoPay shared tiba rute v2 dulu: held ambiguous receipt_ref null nol kredit kedua billing',
  $rowGV!==null&&empty($rowGV['applied_at'])&&empty($rowGV['receipt_ref'])
  &&pelState($v2,$pelV3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($wg,$pelW2)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$rV[0].' resp='.json_encode($rV[1]).' row='.json_encode($rowGV));
$logGV=(int)($rowGV['id']??0);
// B2: release v2 dulu TANPA bukti merchant/account:
// provenance shared ambigu wajib held nol kredit.
$rel=cli('bayarQR',relArgs($logGV,$pidV3,(string)$pelV3,$buktiG,'gopay'));
ck('B2 reverse release GoPay v2 dulu tanpa bukti merchant-account: DITOLAK provenance ambigu, nol kredit kedua billing',
  empty($rel['applied'])
  &&pelState($v2,$pelV3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($wg,$pelW2)==['poin'=>7,'masa'=>5,'ledger'=>0],
  json_encode($rel));
// B3: release v2 dulu bukti account otoritatif=warganet
// (account WG) tetapi tujuan v2: mismatch wajib held.
$rel=cli('bayarQR',relArgs($logGV,$pidV3,(string)$pelV3,$buktiG,'gopay','warganet'));
ck('B3 reverse release GoPay v2 dulu bukti merchant-account=warganet: DITOLAK mismatch tujuan, nol kredit',
  empty($rel['applied'])
  &&pelState($v2,$pelV3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($wg,$pelW2)['ledger']===0,
  json_encode($rel));
// B4: event sama rute WG, held.
$rW=postNotify('A114A-GOPAY-1',$amtW2,'GoPay Merchant',$txtG,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$rowGW=q1($wg,"SELECT id,match_status,matched_id_payment,applied_at,receipt_ref FROM paylist_log WHERE dedupe_key='A114A-GOPAY-1'");
ck('B4 event GoPay shared rute WG tiba sesudah v2: held ambiguous receipt_ref null nol kredit',
  $rW[0]===200&&($rW[1]['match']['status']??'')==='ambiguous'
  &&(int)($rowGW['matched_id_payment']??0)===$pidW2
  &&empty($rowGW['applied_at'])&&empty($rowGW['receipt_ref'])
  &&pelState($wg,$pelW2)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$rW[0].' resp='.json_encode($rW[1]).' row='.json_encode($rowGW));
$logGW=(int)($rowGW['id']??0);
// B5: release WG bukti account warganet: tepat satu.
$rel=cli('paylist',relArgs($logGW,$pidW2,(string)$pelW2,$buktiG,'gopay','warganet'));
ck('B5 release GoPay WG bukti merchant-account=warganet: applied PAID ledger tepat1 poin17 masa35',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW2")['status']??'')==='PAID'
  &&pelState($wg,$pelW2)==['poin'=>17,'masa'=>35,'ledger'=>1],
  json_encode($rel));
// B6: retry v2 bukti sama + klaim account v2: nol kedua.
$rel=cli('bayarQR',relArgs($logGV,$pidV3,(string)$pelV3,$buktiG,'gopay','netter-shopeepay'));
ck('B6 retry release GoPay v2 bukti sama klaim account v2: ditolak, v2 ledger0 kredit GoPay total tepat1 di WG',
  empty($rel['applied'])&&pelState($v2,$pelV3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($wg,$pelW2)['ledger']===1,
  json_encode($rel));

// ===== C: provenance mismatch provider vs paket =====
$pelW3=999914103; [$pidW3,$amtW3]=mkWg($wg,$pelW3,80000,114,3);
$txtC='Rp'.$fmt($amtW3).' di Intermedia Network Solution.';
$r=postNotify('A114A-GOPAY-2',$amtW3,'GoPay Merchant',$txtC,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$rowC=q1($wg,"SELECT id,applied_at,receipt_ref,source_pkg FROM paylist_log WHERE dedupe_key='A114A-GOPAY-2'");
ck('C1 event GoPay WG held untuk uji mismatch provider',
  $rowC!==null&&empty($rowC['applied_at'])
  &&pelState($wg,$pelW3)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($rowC));
$logC=(int)($rowC['id']??0);
$rel=cli('paylist',relArgs($logC,$pidW3,(string)$pelW3,'2026122300011402','shopeepay','warganet'));
ck('C2 release provider=shopeepay atas provenance paket GoPay: DITOLAK mismatch, nol kredit/klaim',
  empty($rel['applied'])&&pelState($wg,$pelW3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:2026122300011402'")===0,
  json_encode($rel));
$rel=cli('paylist',relArgs($logC,$pidW3,(string)$pelW3,'A114A-GOPAY-BUKTI-1142','gopay','warganet'));
ck('C3 release GoPay WG bukti account warganet sesudah mismatch ditolak: applied tepat1 (held tidak teracuni percobaan salah)',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&pelState($wg,$pelW3)==['poin'=>17,'masa'=>35,'ledger'=>1],
  json_encode($rel));

// ===== D: total + nol dispatch =====
$v2Ledger=qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan IN ($pelV1,$pelV3)");
$wgLedger=qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan IN ($pelW1,$pelW2,$pelW3)");
$attV=qn($v2,"SELECT IFNULL(SUM(attempts),0) n FROM qris_effect_outbox")+qn($v2,"SELECT IFNULL(SUM(attempts),0) n FROM qris_alert_outbox");
$attW=qn($wg,"SELECT IFNULL(SUM(attempts),0) n FROM paylist_effect_outbox")+qn($wg,"SELECT IFNULL(SUM(attempts),0) n FROM paylist_alert_outbox");
ck('D1 total kredit fixture tepat3 (Shopee v2 1 + GoPay WG 2), nol kredit billing salah, klaim receipt v2 tepat1 WG nol, outbox attempts nol',
  $v2Ledger===1&&$wgLedger===2
  &&qn($v2,"SELECT COUNT(*) n FROM qris_receipt_claims WHERE receipt_ref='$ref'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='$ref'")===0
  &&$attV===0&&$attW===0,
  "v2Ledger=$v2Ledger wgLedger=$wgLedger attV=$attV attW=$attW");

echo "RESULT harness-a114a PASS=$pass FAIL=$fail\n";
exit($fail===0?0:1);
