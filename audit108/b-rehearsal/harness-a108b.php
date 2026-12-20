<?php
// Audit108-B harness sempit: hold+duplikat rematch WG,
// operator release writer-principal WG, merchant v2
// dikecualikan durabel-terlihat+duplikat. Iso saja,
// fixture sintetis, nol dispatch. Bukan rerun omnibus
// audit106 dan bukan bukti CLI release E2E (sudah scoped
// audit106); yang diuji di sini interaksi kode notify
// aktual + principal restricted + 74 trigger existing +
// DDL kandidat pada versi persis staging.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST='172.42.0.11'; $V2_HOST='172.42.0.12';
$WG_WEB='172.42.0.21'; $V2_WEB='172.42.0.22';
$secret=(string)(getenv('A108B_NOTIFY_SECRET')?:'');
if($secret===''){echo "ABORT env secret\n";exit(2);}
$pass=0;$fail=0;
function ck($l,$c,$extra=''){global $pass,$fail;
  if($c){$pass++;echo "PASS $l".($extra!==''?" [$extra]":'')."\n";}
  else{$fail++;echo "FAIL $l".($extra!==''?" [$extra]":'')."\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function adminConn($host,$db,$ca){
  mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
  $c=mysqli_init();$c->ssl_set(null,null,$ca,null,null);
  $c->real_connect($host,'root',(string)getenv($host==='172.42.0.11'?'A108B_ROOT_WG_PW':'A108B_ROOT_V2_PW'),$db,3306,null,MYSQLI_CLIENT_SSL|MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
  return $c;}
function sslConn($host,$user,$pwEnv,$db,$ca){
  mysqli_report(MYSQLI_REPORT_OFF);
  $c=mysqli_init();$c->ssl_set(null,null,$ca,null,null);
  $ok=$c->real_connect($host,$user,(string)getenv($pwEnv),$db,3306,null,MYSQLI_CLIENT_SSL|MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
  return $ok?$c:null;}
$wg=adminConn($WG_HOST,'a108_wg_iso','/srv/a108/ca-wg.pem');
$v2=adminConn($V2_HOST,'a108_v2_iso','/srv/a108/ca-v2.pem');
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
function postNotify($dedupe,$amount,$title,$text,$pkg,$host,$path){
  global $secret;
  $body=json_encode(['type'=>'payment','device'=>'A108B','pkg'=>$pkg,
    'dedupe_key'=>$dedupe,'title'=>$title,'text'=>$text,
    'amount'=>$amount,'notif_time'=>date('Y-m-d H:i:s')]);
  return httpRaw($host,18757,$path,$body,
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
  $db->query("INSERT INTO `$table` (".implode(',',$names).") VALUES (".implode(',',$vals).")");
  return (int)$db->insert_id;}
$amtOf=fn($base,$kode)=>$base+(int)ceil($base*0.007)+$kode;
$fmt=fn($a)=>number_format($a,0,',','.');

// Seed config secret hash + poin (admin iso, fixture saja)
foreach([$wg,$v2] as $db){
  $db->query("DELETE FROM paylist_config");
  $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('".hash('sha256',$secret)."')");
  try{$db->query("INSERT INTO poin_status (status_pembayaran,poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1),('PAID',99) ON DUPLICATE KEY UPDATE poin=VALUES(poin)");}catch(Throwable $e){echo "WARN poin: ".$e->getMessage()."\n";}
}

// ===== WG hold + duplikat rematch =====
$pelW=999910801;$baseW=70000;$kodeW=181;$amtW=$amtOf($baseW,$kodeW);
insertGeneric($wg,'pelanggan',['id_pelanggan'=>$pelW,
  'nama_pelanggan'=>'A108B Test','layanan'=>'A108B-Profile',
  'email'=>"a108b-$pelW@example.invalid",'no_hp'=>'6280000000801',
  'username'=>"a108b-$pelW",'tagihan'=>$baseW,'password'=>'A108B-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A108B-FAKE','masa_aktif'=>5]);
$pidW=insertGeneric($wg,'payment',['idtrx'=>'A108B-WG1',
  'id_pelanggan'=>(string)$pelW,'nama_pelanggan'=>'A108B Test',
  'layanan'=>'A108B-Profile','tagihan'=>$baseW,'status'=>'UNPAID',
  'kode_unik'=>$kodeW,'waktu'=>date('Y-m-d H:i:s',time()-3600)]);
$wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidW,$kodeW,$amtW,'alloc','2026-11-01 00:00:00')");
$r=postNotify('A108B-WG-E1',$amtW,'GoPay Merchant',
  'Rp'.$fmt($amtW).' di Intermedia Network Solution.',
  'com.gojek.gopaymerchant',$WG_WEB,'/paylist/notify.php');
$row=q1($wg,"SELECT id,match_status,matched_id_pelanggan,matched_id_payment,applied_at,apply_note,rematch_count FROM paylist_log WHERE dedupe_key='A108B-WG-E1'");
ck('WG1 hold notify aktual: 200 ambiguous terikat payment/pelanggan persis, nol kredit',
  $r[0]===200&&($r[1]['match']['status']??'')==='ambiguous'
  &&(int)($row['matched_id_payment']??0)===$pidW
  &&(string)($row['matched_id_pelanggan']??'')===(string)$pelW
  &&empty($row['applied_at'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW")['status']??'')==='UNPAID'
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row));
$logW=(int)($row['id']??0);
$r=postNotify('A108B-WG-E1',$amtW,'GoPay Merchant',
  'Rp'.$fmt($amtW).' di Intermedia Network Solution.',
  'com.gojek.gopaymerchant',$WG_WEB,'/paylist/notify.php');
$row2=q1($wg,"SELECT id,match_status,applied_at,apply_note,rematch_count,rematched_by FROM paylist_log WHERE dedupe_key='A108B-WG-E1'");
ck('WG2 duplikat rematch sebelum release: 1 baris durabel terlihat, nol kredit, bukan hilang',
  qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A108B-WG-E1'")===1
  &&empty($row2['applied_at'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW")['status']??'')==='UNPAID'
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===0,
  'http='.$r[0].' resp='.json_encode($r[1]).' row='.json_encode($row2));

// Notify principal tidak bisa mutasi identitas (marker guard)
$nc=sslConn($WG_HOST,'paylist_notify_wg','A108B_NOTIFY_WG_PW','a108_wg_iso','/srv/a108/ca-wg.pem');
$mutOk=false;$mutErr='';
if($nc){$mutOk=$nc->query("UPDATE paylist_log SET amount=amount+1 WHERE id=$logW")!==false;$mutErr=$nc->error;$nc->close();}
ck('WG3 notify mutasi amount ditolak marker guard/privilege',
  $nc!==null&&$mutOk===false,'err='.$mutErr);

// ===== Operator release writer-principal (SQL, bukan CLI) =====
$wr=sslConn($WG_HOST,'a106_writer_wg','A108B_WRITER_WG_PW','a108_wg_iso','/srv/a108/ca-wg.pem');
$relOk=false;$relErr='';
if($wr){
  mysqli_report(MYSQLI_REPORT_OFF);
  $a=$wr->query("INSERT INTO paylist_manual_releases (account,log_id,payment_id,evidence_key,bound_by,provider,amount,action) VALUES ('warganet',$logW,$pidW,'A108B-EV-WG1','operator-a108b','gopay',$amtW,'manual-release')");
  $relErr=$wr->error;
  $b=$a&&$wr->query("UPDATE paylist_log SET match_status='matched',applied_at=NOW(),apply_note='operator release a108b writer-principal' WHERE id=$logW");
  $relErr.=' '.$wr->error;
  $c=$b&&$wr->query("UPDATE payment SET status='PAID' WHERE id=$pidW");
  $relErr.=' '.$wr->error;
  $relOk=($a&&$b&&$c);$wr->close();}
$row3=q1($wg,"SELECT match_status,applied_at,apply_note FROM paylist_log WHERE id=$logW");
ck('WG4 operator release writer-principal di bawah 74+marker trigger: releases=1 log matched applied, payment PAID',
  $relOk&&qn($wg,"SELECT COUNT(*) n FROM paylist_manual_releases WHERE evidence_key='A108B-EV-WG1'")===1
  &&($row3['match_status']??'')==='matched'&&!empty($row3['applied_at'])
  &&(q1($wg,"SELECT status FROM payment WHERE id=$pidW")['status']??'')==='PAID',
  'err='.$relErr.' row='.json_encode($row3));
$r=postNotify('A108B-WG-E1',$amtW,'GoPay Merchant',
  'Rp'.$fmt($amtW).' di Intermedia Network Solution.',
  'com.gojek.gopaymerchant',$WG_WEB,'/paylist/notify.php');
ck('WG5 duplikat sesudah release: 1 baris, releases tetap 1, nol kredit kedua',
  qn($wg,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A108B-WG-E1'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM paylist_manual_releases WHERE evidence_key='A108B-EV-WG1'")===1
  &&qn($wg,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelW")===0,
  'http='.$r[0].' resp='.json_encode($r[1]));

// ===== Merchant v2 dikecualikan: EXPIRED snapshot merchant,
// tanpa retention deadline (cabang merchant/retention) =====
$pelV=999910802;$baseV=80000;$kodeV=182;$amtV=$amtOf($baseV,$kodeV);
insertGeneric($v2,'pelanggan',['id_pelanggan'=>$pelV,
  'nama_pelanggan'=>'A108B Test','layanan'=>'A108B-Profile',
  'email'=>"a108b-$pelV@example.invalid",'email2'=>"a108b2-$pelV@example.invalid",
  'no_hp'=>'6280000000802','no_hp2'=>'6280000000803',
  'username'=>"a108b-$pelV",'tagihan'=>$baseV,'password'=>'A108B-fixture',
  'status_pembayaran'=>'UNPAID','poin'=>7,'router'=>'A108B-FAKE','masa_aktif'=>5]);
$mid='mid_'.str_repeat('a108b',6).'ab'; // 32 hex-ish sintetis
$pidV=insertGeneric($v2,'proforma',['idtrx'=>"PRO-A108B-$pelV-$kodeV",
  'id_pelanggan'=>$pelV,'nama_pelanggan'=>'A108B Test',
  'layanan'=>'A108B-Profile','tagihan'=>$baseV,'total_tagihan'=>$baseV,
  'status'=>'EXPIRED','kode_unik'=>$kodeV,
  'tanggal_terbit'=>date('Y-m-d H:i:s',time()-86400*2),
  'expired_at'=>gmdate('Y-m-d H:i:s',time()-86400),
  'code_retired_at'=>null,'merchant_id_snapshot'=>$mid,
  'retention_deadline_utc'=>null]);
try{$v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidV,$kodeV,$amtV,'alloc','2026-11-01 00:00:00')");}catch(Throwable $e){echo "WARN gen v2: ".$e->getMessage()."\n";}
$r1=postNotify('A108B-V2-M1',$amtV,'ShopeePay Merchant',
  'Rp'.$fmt($amtV).' diterima di Netter.','id.co.shopee.pay',
  $V2_WEB,'/bayarQR/notify.php');
$rowV=q1($v2,"SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,apply_note,rematch_count FROM qris_notif_log WHERE dedupe_key='A108B-V2-M1'");
$queueV=qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A108B-V2-M1' AND applied_at IS NULL AND match_status IN ('logged','ambiguous')");
ck('V2M1 merchant dikecualikan: baris durabel antrean operator (applied kosong, status hold), nol kredit',
  $rowV!==null&&$queueV===1&&empty($rowV['applied_at'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV")['status']??'')==='EXPIRED'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===0,
  'http='.$r1[0].' resp='.json_encode($r1[1]).' row='.json_encode($rowV));
echo "INFO V2M1 http=".$r1[0]." apply_note=".json_encode($rowV['apply_note']??null)."\n";
$r2=postNotify('A108B-V2-M1',$amtV,'ShopeePay Merchant',
  'Rp'.$fmt($amtV).' diterima di Netter.','id.co.shopee.pay',
  $V2_WEB,'/bayarQR/notify.php');
$rowV2=q1($v2,"SELECT id,match_status,applied_at,apply_note,rematch_count,rematched_by FROM qris_notif_log WHERE dedupe_key='A108B-V2-M1'");
ck('V2M2 duplikat merchant: tepat 1 baris, nol kredit kedua, tidak hilang diam-diam',
  qn($v2,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A108B-V2-M1'")===1
  &&empty($rowV2['applied_at'])
  &&(q1($v2,"SELECT status FROM proforma WHERE id=$pidV")['status']??'')==='EXPIRED'
  &&qn($v2,"SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV")===0,
  'http='.$r2[0].' resp='.json_encode($r2[1]).' row='.json_encode($rowV2));
echo "INFO V2M2 http=".$r2[0]." apply_note=".json_encode($rowV2['apply_note']??null)."\n";
// Operator writer bisa menindaklanjuti baris parkir
$logV=(int)($rowV2['id']??0);
$wr2=sslConn($V2_HOST,'a106_writer_v2','A108B_WRITER_V2_PW','a108_v2_iso','/srv/a108/ca-v2.pem');
$opOk=false;$opErr='';
if($wr2&&$logV>0){
  $opOk=$wr2->query("UPDATE qris_notif_log SET apply_note='operator review a108b merchant-excluded' WHERE id=$logV")!==false;
  $opErr=$wr2->error;$wr2->close();}
ck('V2M3 operator writer menindaklanjuti baris merchant parkir (update note di bawah trigger)',
  $opOk===true,'err='.$opErr);
// Notify v2 tidak punya grant merchant/retention mentah
$nc2=sslConn($V2_HOST,'qris_notify_v2','A108B_NOTIFY_V2_PW','a108_v2_iso','/srv/a108/ca-v2.pem');
$neg=true;
if($nc2){foreach(["SELECT retention_days FROM paylist_retention_config LIMIT 1",
  "SELECT merchant_id FROM paylist_merchant_registry LIMIT 1",
  "INSERT INTO paylist_merchant_registry (merchant_id) VALUES ('x')"] as $sql){
  if($nc2->query($sql)!==false)$neg=false;}
  $nc2->close();}else $neg=false;
ck('V2M4 notify v2 tanpa grant merchant/retention mentah (excluded struktural)',$neg);

echo "RESULT harness-a108b PASS=$pass FAIL=$fail\n";
exit($fail===0?0:1);
