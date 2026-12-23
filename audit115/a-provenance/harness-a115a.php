<?php
// Audit115-A provenance evidence-reference + exact package
// classification iso (re-audit audit114 review-7977886126):
// --merchant-account atestasi saja bukan bukti; tiap
// release manual wajib merchant-evidence-ref terstruktur
// v1:source:provider:account:amount:order:txn cocok persis
// transaksi/akun/nominal/order, package exact terdaftar,
// unknown/conflicting held nol kredit. Reverse-order A/B/C
// audit114 diulang sebagai regresi; E unknown/spoof
// substring, F field evidence mismatch, G retry tuple
// pra-ada, H handoff route-hold + closure.
// Iso saja, fixture sintetis, nol dispatch/live.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST='172.20.0.11'; $V2_HOST='172.20.0.12';
$NONEXEC='172.20.0.22';
$ROOT='/srv/a115';
$secret=(string)(getenv('A115A_NOTIFY_SECRET')?:'');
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
$wg=adminConn($WG_HOST,'a115_wg_iso',"$ROOT/authority/ca-wg.pem",'A115A_ROOT_WG_PW');
$v2=adminConn($V2_HOST,'deV2',"$ROOT/authority/ca-v2.pem",'A115A_ROOT_V2_PW');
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
  $body=json_encode(['type'=>'payment','device'=>'A115A','pkg'=>$pkg,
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
function mkV2($v2,$pel,$base,$kode,$n){
  global $amtOf;
  insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pel,
    'nama_pelanggan'=>'A115A Test','layanan'=>'A115A-Profile',
    'email'=>"a115a-$pel@example.invalid",'email2'=>"a115a2-$pel@example.invalid",
    'no_hp'=>'62800000115'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'no_hp2'=>'62800000215'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'username'=>"a115a-$pel",'tagihan'=>$base,'password'=>'A115A-fixture',
    'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A115A-FAKE','masa_aktif'=>5]);
  $pid=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A115A-$pel-$kode",
    'id_pelanggan'=>$pel,'nama_pelanggan'=>'A115A Test',
    'layanan'=>'A115A-Profile','tagihan'=>$base,'total_tagihan'=>$base,
    'status'=>'UNPAID','kode_unik'=>$kode,
    'tanggal_terbit'=>'2026-11-01 00:00:00']);
  $amt=$amtOf($base,$kode);
  $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','2026-11-01 00:00:00')");
  return[$pid,$amt];}
function mkWg($wg,$pel,$base,$kode,$n){
  global $amtOf;
  insertGeneric($wg,'pelanggan',['id_pelanggan'=>$pel,
    'nama_pelanggan'=>'A115A Test','layanan'=>'A115A-Profile',
    'email'=>"a115a-$pel@example.invalid",
    'no_hp'=>'62800000315'.str_pad((string)$n,2,'0',STR_PAD_LEFT),
    'username'=>"a115a-$pel",'tagihan'=>$base,'password'=>'A115A-fixture',
    'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A115A-FAKE','masa_aktif'=>5]);
  $pid=insertGeneric($wg,'payment',['idtrx'=>"A115A-WG$pel",
    'id_pelanggan'=>(string)$pel,'nama_pelanggan'=>'A115A Test',
    'layanan'=>'A115A-Profile','tagihan'=>$base,'status'=>'UNPAID',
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
$digits='2026122300011501'; $ref='shopee:'.$digits;
$pelV1=999915001; [$pidV1,$amtV1]=mkV2($v2,$pelV1,100000,213,1);
$pelW1=999915101; [$pidW1,$amtW1]=mkWg($wg,$pelW1,100100,112,1);
ck('A0 fixture amount collision WG==v2 Shopee persis',
  $amtW1===$amtV1,'amtW='.$amtW1.' amtV='.$amtV1);
$txtS='Rp'.$fmt($amtV1).' telah diterima di Netter pada transaksi '.$digits.'.';
// A1: event Shopee merchant Netter tiba SALAH rute WG duluan,
// sebelum event/kredit v2 mana pun.
$r=postNotify('A115A-SHOPEE-1',$amtV1,'ShopeePay Merchant',$txtS,
  'com.shopeepay.merchant.id','127.0.0.1',18767,'/paylist/notify.php');
$rowX=q1($wg,"SELECT id,match_status,matched_id_pelanggan,matched_id_payment,applied_at,receipt_ref,source_pkg FROM paylist_log WHERE dedupe_key='A115A-SHOPEE-1'");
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
$rel=cli('paylist',relArgs($logX,$pidW1,(string)$pelW1,$digits,'shopeepay','netter-shopeepay',evRef('shopeepay','netter-shopeepay',$amtV1,"PRO-A115A-$pelV1-213",$digits)));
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
$rel=cli('paylist',relArgs($logX,$pidW1,(string)$pelW1,$digits,'shopeepay','warganet',evRef('shopeepay','warganet',$amtW1,"A115A-WG$pelW1",$digits)));
ck('A3 reverse release WG dulu klaim merchant-account=warganet atas provenance Shopee Netter: DITOLAK, nol kredit/klaim',
  empty($rel['applied'])
  &&pelState($wg,$pelW1)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($v2,$pelV1)['ledger']===0
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='$ref'")===0,
  json_encode($rel));
// A4: event sama tiba rute benar v2 sesudahnya, held.
$r=postNotify('A115A-SHOPEE-1',$amtV1,'ShopeePay Merchant',$txtS,
  'com.shopeepay.merchant.id',$NONEXEC,18768,'/bayarQR/notify.php');
$row=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,receipt_ref FROM qris_notif_log WHERE dedupe_key='A115A-SHOPEE-1'");
ck('A4 event Shopee rute benar v2 tiba sesudah salah rute: held ambiguous receipt_ref eksak nol kredit',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&(int)($row['matched_id_proforma']??0)===$pidV1
  &&($row['receipt_ref']??'')===$ref&&empty($row['applied_at'])
  &&pelState($v2,$pelV1)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row));
$logS=(int)($row['id']??0);
// A5: release benar v2 bukti account Netter: tepat satu.
$rel=cli('bayarQR',relArgs($logS,$pidV1,(string)$pelV1,$digits,'shopeepay','netter-shopeepay',evRef('shopeepay','netter-shopeepay',$amtV1,"PRO-A115A-$pelV1-213",$digits)));
$claim=q1($v2,"SELECT receipt_ref,log_id,account FROM qris_receipt_claims WHERE receipt_ref='$ref'");
ck('A5 release benar v2 bukti merchant-account=netter-shopeepay: applied PAID ledger tepat1 poin17 masa35 klaim tepat1 account netter-shopeepay',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV1")['status']??'')==='PAID'
  &&pelState($v2,$pelV1)==['poin'=>17,'masa'=>35,'ledger'=>1]
  &&$claim!==null&&(int)$claim['log_id']===$logS
  &&($claim['account']??'')==='netter-shopeepay',
  json_encode($rel).' claim='.json_encode($claim));
// A6: retry WG sesudah kredit benar: tetap nol kedua.
$rel=cli('paylist',relArgs($logX,$pidW1,(string)$pelW1,$digits,'shopeepay','warganet',evRef('shopeepay','warganet',$amtW1,"A115A-WG$pelW1",$digits)));
ck('A6 retry release WG sesudah kredit v2: ditolak, WG ledger0 kredit Shopee total tepat1 di v2',
  empty($rel['applied'])&&pelState($wg,$pelW1)['ledger']===0
  &&pelState($v2,$pelV1)['ledger']===1,
  json_encode($rel));

// ===== B: shared GoPay, REVERSE (rute salah tiba+release dulu) =====
$pelW2=999915102; [$pidW2,$amtW2]=mkWg($wg,$pelW2,90102,112,2);
$pelV3=999915003; [$pidV3,$amtV3]=mkV2($v2,$pelV3,90000,215,3);
ck('B0 fixture amount collision GoPay WG==v2 persis (paket+merchant sama)',
  $amtW2===$amtV3,'amtW='.$amtW2.' amtV='.$amtV3);
$txtG='Rp'.$fmt($amtW2).' di Intermedia Network Solution.';
$buktiG='A115A-GOPAY-BUKTI-1151';
// B1: event GoPay tiba rute v2 DULU (tujuan dimaksud WG).
$rV=postNotify('A115A-GOPAY-1',$amtV3,'GoPay Merchant',$txtG,
  'com.gojek.gopaymerchant',$NONEXEC,18768,'/bayarQR/notify.php');
$rowGV=q1($v2,"SELECT id,match_status,matched_id_proforma,applied_at,receipt_ref FROM qris_notif_log WHERE dedupe_key='A115A-GOPAY-1'");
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
// B2b: release v2 dulu hanya --merchant-account cocok
// tujuan tanpa evidence reference: string cocok bukan
// bukti, wajib held nol kredit.
$rel=cli('bayarQR',relArgs($logGV,$pidV3,(string)$pelV3,$buktiG,'gopay','netter-shopeepay'));
ck('B2b reverse release GoPay v2 dulu hanya merchant-account cocok tanpa evidence-ref: DITOLAK BLOCK_PROVENANCE_EVIDENCE nol kredit',
  empty($rel['applied'])&&($rel['authority_decision']??'')==='BLOCK_PROVENANCE_EVIDENCE'
  &&pelState($v2,$pelV3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($wg,$pelW2)['ledger']===0,
  json_encode($rel));
// B3: release v2 dulu bukti account otoritatif=warganet
// (account WG) tetapi tujuan v2: mismatch wajib held.
$rel=cli('bayarQR',relArgs($logGV,$pidV3,(string)$pelV3,$buktiG,'gopay','warganet',evRef('gopay','warganet',$amtV3,"PRO-A115A-$pelV3-215",evKey($buktiG))));
ck('B3 reverse release GoPay v2 dulu bukti merchant-account=warganet: DITOLAK mismatch tujuan, nol kredit',
  empty($rel['applied'])
  &&pelState($v2,$pelV3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($wg,$pelW2)['ledger']===0,
  json_encode($rel));
// B4: event sama rute WG, held.
$rW=postNotify('A115A-GOPAY-1',$amtW2,'GoPay Merchant',$txtG,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$rowGW=q1($wg,"SELECT id,match_status,matched_id_payment,applied_at,receipt_ref FROM paylist_log WHERE dedupe_key='A115A-GOPAY-1'");
ck('B4 event GoPay shared rute WG tiba sesudah v2: held ambiguous receipt_ref null nol kredit',
  $rW[0]===200&&($rW[1]['match']['status']??'')==='ambiguous'
  &&(int)($rowGW['matched_id_payment']??0)===$pidW2
  &&empty($rowGW['applied_at'])&&empty($rowGW['receipt_ref'])
  &&pelState($wg,$pelW2)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$rW[0].' resp='.json_encode($rW[1]).' row='.json_encode($rowGW));
$logGW=(int)($rowGW['id']??0);
// B5: release WG bukti account warganet: tepat satu.
$rel=cli('paylist',relArgs($logGW,$pidW2,(string)$pelW2,$buktiG,'gopay','warganet',evRef('gopay','warganet',$amtW2,"A115A-WG$pelW2",evKey($buktiG))));
ck('B5 release GoPay WG bukti merchant-account=warganet: applied PAID ledger tepat1 poin17 masa35',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW2")['status']??'')==='PAID'
  &&pelState($wg,$pelW2)==['poin'=>17,'masa'=>35,'ledger'=>1],
  json_encode($rel));
// B6: retry v2 bukti sama + klaim account v2: nol kedua.
$rel=cli('bayarQR',relArgs($logGV,$pidV3,(string)$pelV3,$buktiG,'gopay','netter-shopeepay',evRef('gopay','netter-shopeepay',$amtV3,"PRO-A115A-$pelV3-215",evKey($buktiG))));
ck('B6 retry release GoPay v2 bukti sama klaim account v2: ditolak, v2 ledger0 kredit GoPay total tepat1 di WG',
  empty($rel['applied'])&&pelState($v2,$pelV3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&pelState($wg,$pelW2)['ledger']===1,
  json_encode($rel));

// ===== C: provenance mismatch provider vs paket =====
$pelW3=999915103; [$pidW3,$amtW3]=mkWg($wg,$pelW3,80000,114,3);
$txtC='Rp'.$fmt($amtW3).' di Intermedia Network Solution.';
$r=postNotify('A115A-GOPAY-2',$amtW3,'GoPay Merchant',$txtC,
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$rowC=q1($wg,"SELECT id,applied_at,receipt_ref,source_pkg FROM paylist_log WHERE dedupe_key='A115A-GOPAY-2'");
ck('C1 event GoPay WG held untuk uji mismatch provider',
  $rowC!==null&&empty($rowC['applied_at'])
  &&pelState($wg,$pelW3)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($rowC));
$logC=(int)($rowC['id']??0);
$rel=cli('paylist',relArgs($logC,$pidW3,(string)$pelW3,'2026122300011502','shopeepay','warganet',evRef('shopeepay','warganet',$amtW3,"A115A-WG$pelW3",'2026122300011502')));
ck('C2 release provider=shopeepay atas provenance paket GoPay: DITOLAK mismatch, nol kredit/klaim',
  empty($rel['applied'])&&pelState($wg,$pelW3)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:2026122300011502'")===0,
  json_encode($rel));
$rel=cli('paylist',relArgs($logC,$pidW3,(string)$pelW3,'A115A-GOPAY-BUKTI-1152','gopay','warganet',evRef('gopay','warganet',$amtW3,"A115A-WG$pelW3",evKey('A115A-GOPAY-BUKTI-1152'))));
ck('C3 release GoPay WG bukti account warganet sesudah mismatch ditolak: applied tepat1 (held tidak teracuni percobaan salah)',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&pelState($wg,$pelW3)==['poin'=>17,'masa'=>35,'ledger'=>1],
  json_encode($rel));


// ===== E: unknown / spoof substring package held =====
$pelW5=999915105; [$pidW5,$amtW5]=mkWg($wg,$pelW5,60000,115,5);
$digitsE='2026122300011503';
$logE1=insertGeneric($wg,'paylist_log',['device'=>'A115A',
  'source_pkg'=>'com.evil.shopeepay.merchant.id','amount'=>$amtW5,
  'raw_title'=>'ShopeePay Merchant',
  'raw_text'=>'Rp'.$fmt($amtW5).' telah diterima di Netter pada transaksi '.$digitsE.'.',
  'notif_time'=>$GLOBALS['notifTime'],'dedupe_key'=>'A115A-SPOOF-1',
  'match_status'=>'ambiguous','matched_id_pelanggan'=>(string)$pelW5,
  'matched_id_payment'=>$pidW5,'receipt_ref'=>'shopee:'.$digitsE,
  'payload_json'=>'{}']);
$rel=cli('paylist',relArgs($logE1,$pidW5,(string)$pelW5,$digitsE,'shopeepay','warganet',
  evRef('shopeepay','warganet',$amtW5,"A115A-WG$pelW5",$digitsE)));
ck('E1 package spoof substring com.evil.shopeepay.merchant.id + receipt kanonis: DITOLAK unknown/conflict exact, nol kredit/klaim',
  empty($rel['applied'])
  &&in_array($rel['authority_decision']??'',['BLOCK_PROVENANCE_UNKNOWN','BLOCK_PROVENANCE_CONFLICT'],true)
  &&pelState($wg,$pelW5)==['poin'=>7,'masa'=>5,'ledger'=>0]
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:$digitsE'")===0,
  json_encode($rel));
$logE2=insertGeneric($wg,'paylist_log',['device'=>'A115A',
  'source_pkg'=>'com.unknown.wallet','amount'=>$amtW5,
  'raw_title'=>'Wallet','raw_text'=>'Rp'.$fmt($amtW5).' diterima.',
  'notif_time'=>$GLOBALS['notifTime'],'dedupe_key'=>'A115A-UNKNOWN-1',
  'match_status'=>'ambiguous','matched_id_pelanggan'=>(string)$pelW5,
  'matched_id_payment'=>$pidW5,'payload_json'=>'{}']);
$rel=cli('paylist',relArgs($logE2,$pidW5,(string)$pelW5,'A115A-LAINNYA-1153','lainnya','warganet',
  evRef('lainnya','warganet',$amtW5,"A115A-WG$pelW5",evKey('A115A-LAINNYA-1153'),'bank-statement')));
ck('E2 package unknown com.unknown.wallet provider lainnya evidence bank-statement: DITOLAK BLOCK_PROVENANCE_UNKNOWN nol kredit',
  empty($rel['applied'])&&($rel['authority_decision']??'')==='BLOCK_PROVENANCE_UNKNOWN'
  &&pelState($wg,$pelW5)==['poin'=>7,'masa'=>5,'ledger'=>0],
  json_encode($rel));

// ===== F: evidence-ref field binding =====
$pelW4=999915104; [$pidW4,$amtW4]=mkWg($wg,$pelW4,50000,116,4);
$buktiF='A115A-GOPAY-BUKTI-1154';
$r=postNotify('A115A-GOPAY-F',$amtW4,'GoPay Merchant',
  'Rp'.$fmt($amtW4).' di Intermedia Network Solution.',
  'com.gojek.gopaymerchant','127.0.0.1',18767,'/paylist/notify.php');
$rowF=q1($wg,"SELECT id,applied_at FROM paylist_log WHERE dedupe_key='A115A-GOPAY-F'");
$logF=(int)($rowF['id']??0);
ck('F0 event GoPay WG held untuk uji binding evidence-ref',
  $rowF!==null&&empty($rowF['applied_at'])
  &&pelState($wg,$pelW4)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($rowF));
$ordW4="A115A-WG$pelW4"; $txnF=evKey($buktiF);
foreach([
  ['F1 amount salah',evRef('gopay','warganet',$amtW4+1,$ordW4,$txnF)],
  ['F2 order salah',evRef('gopay','warganet',$amtW4,'A115A-WG999915999',$txnF)],
  ['F3 txn salah',evRef('gopay','warganet',$amtW4,$ordW4,evKey('A115A-GOPAY-BUKTI-9999'))],
  ['F4 source tidak sah',evRef('gopay','warganet',$amtW4,$ordW4,$txnF,'operator-note')],
  ['F5 account salah',evRef('gopay','netter-shopeepay',$amtW4,$ordW4,$txnF)],
] as [$labelF,$refF]){
  $rel=cli('paylist',relArgs($logF,$pidW4,(string)$pelW4,$buktiF,'gopay','warganet',$refF));
  ck("$labelF evidence-ref: DITOLAK BLOCK_PROVENANCE_EVIDENCE nol kredit",
    empty($rel['applied'])&&($rel['authority_decision']??'')==='BLOCK_PROVENANCE_EVIDENCE'
    &&pelState($wg,$pelW4)==['poin'=>7,'masa'=>5,'ledger'=>0],
    json_encode($rel));
}
$refFok=evRef('gopay','warganet',$amtW4,$ordW4,$txnF);
$rel=cli('paylist',relArgs($logF,$pidW4,(string)$pelW4,$buktiF,'gopay','warganet',$refFok));
ck('F6 evidence-ref persis source/provider/account/amount/order/txn: applied tepat1 ledger1',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&pelState($wg,$pelW4)==['poin'=>17,'masa'=>35,'ledger'=>1],
  json_encode($rel));

// ===== G: pre-existing tuple retry =====
$rel=cli('paylist',relArgs($logF,$pidW4,(string)$pelW4,$buktiF,'gopay','warganet',$refFok));
ck('G1 retry tuple pra-ada evidence-ref persis tercatat: idempoten ok ledger tetap1',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&pelState($wg,$pelW4)==['poin'=>17,'masa'=>35,'ledger'=>1],
  json_encode($rel));
$rel=cli('paylist',relArgs($logF,$pidW4,(string)$pelW4,$buktiF,'gopay','warganet',
  evRef('gopay','warganet',$amtW4,$ordW4,$txnF,'merchant-dashboard')));
ck('G2 retry tuple pra-ada evidence-ref berbeda dari reservasi: DITOLAK conflict ledger tetap1',
  empty($rel['applied'])
  &&($rel['authority_decision']??'')==='BLOCK_PROVENANCE_EVIDENCE_CONFLICT'
  &&pelState($wg,$pelW4)['ledger']===1,
  json_encode($rel));
$rel=cli('paylist',relArgs($logF,$pidW4,(string)$pelW4,$buktiF,'gopay','warganet'));
ck('G3 retry tuple pra-ada tanpa evidence-ref: DITOLAK evidence ledger tetap1',
  empty($rel['applied'])&&($rel['authority_decision']??'')==='BLOCK_PROVENANCE_EVIDENCE'
  &&pelState($wg,$pelW4)['ledger']===1,
  json_encode($rel));

// ===== H: handoff route-hold WG -> v2 + closure =====
$pelV4=999915004; [$pidV4,$amtV4]=mkV2($v2,$pelV4,70000,216,4);
$digitsH='2026122300011504'; $refH='shopee:'.$digitsH;
$r=postNotify('A115A-SHOPEE-HANDOFF',$amtV4,'ShopeePay Merchant',
  'Rp'.$fmt($amtV4).' telah diterima di Netter pada transaksi '.$digitsH.'.',
  'com.shopeepay.merchant.id','127.0.0.1',18767,'/paylist/notify.php');
$rowH=q1($wg,"SELECT id,match_status,matched_id_pelanggan,matched_id_payment,applied_at,receipt_ref,apply_note FROM paylist_log WHERE dedupe_key='A115A-SHOPEE-HANDOFF'");
ck('H1 Shopee salah rute WG tanpa kandidat WG: route-hold unbound/unapplied receipt eksak nol kredit',
  $rowH!==null&&empty($rowH['applied_at'])&&($rowH['receipt_ref']??'')===$refH
  &&empty($rowH['matched_id_payment'])&&empty($rowH['matched_id_pelanggan'])
  &&strpos((string)($rowH['apply_note']??''),'route-hold')!==false
  &&pelState($v2,$pelV4)==['poin'=>7,'masa'=>5,'ledger'=>0],
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($rowH));
$logH=(int)($rowH['id']??0);
$handArgs=function($evidenceRef) use ($pidV4,$pelV4,$digitsH,$paidAt){
  return '--handoff-hold-dedupe=A115A-SHOPEE-HANDOFF --payment='.(int)$pidV4
    .' --actor=Izzudin --evidence='.escapeshellarg($digitsH)
    .' --paid-at='.escapeshellarg($paidAt)
    .' --target='.escapeshellarg((string)$pelV4)
    .' --provider=shopeepay --merchant-account=netter-shopeepay'
    .' --destination-billing=v2new --origin-billing=warganet'
    .($evidenceRef===null?'':' --merchant-evidence-ref='.escapeshellarg($evidenceRef));};
$rel=cli('bayarQR',$handArgs(null));
ck('H2 handoff tanpa evidence-ref hanya merchant-account: DITOLAK evidence nol kredit v2',
  empty($rel['applied'])&&($rel['authority_decision']??'')==='BLOCK_PROVENANCE_EVIDENCE'
  &&pelState($v2,$pelV4)==['poin'=>7,'masa'=>5,'ledger'=>0],
  json_encode($rel));
$rel=cli('bayarQR',$handArgs(evRef('shopeepay','netter-shopeepay',$amtV4,"PRO-A115A-$pelV4-216",$digitsH)));
ck('H3 handoff evidence-ref persis: applied v2 tepat1 PAID ledger1 klaim receipt tepat1',
  !empty($rel['ok'])&&!empty($rel['applied'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV4")['status']??'')==='PAID'
  &&pelState($v2,$pelV4)==['poin'=>17,'masa'=>35,'ledger'=>1]
  &&qn($v2,"SELECT COUNT(*) n FROM qris_receipt_claims WHERE receipt_ref='$refH'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='$refH'")===0,
  json_encode($rel));
$rel=cli('bayarQR','--close-hold --log='.(int)$logH
  .' --actor=Izzudin --evidence='.escapeshellarg($digitsH)
  .' --paid-at='.escapeshellarg($paidAt)
  .' --provider=shopeepay --origin-billing=warganet');
ck('H4 closure hold origin sesudah handoff lunas: ok nol kredit baru v2 ledger tetap1',
  !empty($rel['ok'])&&pelState($v2,$pelV4)['ledger']===1,
  json_encode($rel));

// ===== D: total + nol dispatch =====
$v2Ledger=qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan IN ($pelV1,$pelV3,$pelV4)");
$wgLedger=qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan IN ($pelW1,$pelW2,$pelW3,$pelW4,$pelW5)");
$attV=qn($v2,"SELECT IFNULL(SUM(attempts),0) n FROM qris_effect_outbox")+qn($v2,"SELECT IFNULL(SUM(attempts),0) n FROM qris_alert_outbox");
$attW=qn($wg,"SELECT IFNULL(SUM(attempts),0) n FROM paylist_effect_outbox")+qn($wg,"SELECT IFNULL(SUM(attempts),0) n FROM paylist_alert_outbox");
ck('D1 total kredit fixture tepat5 (Shopee v2 1 + handoff v2 1 + GoPay WG 3), nol kredit billing salah/unknown, klaim receipt A v2 tepat1 WG nol, outbox attempts nol',
  $v2Ledger===2&&$wgLedger===3
  &&qn($v2,"SELECT COUNT(*) n FROM qris_receipt_claims WHERE receipt_ref='$ref'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='$ref'")===0
  &&$attV===0&&$attW===0,
  "v2Ledger=$v2Ledger wgLedger=$wgLedger attV=$attV attW=$attW");

echo "RESULT harness-a115a PASS=$pass FAIL=$fail\n";
exit($fail===0?0:1);
