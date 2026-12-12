<?php
// Harness Audit38 warganet staging P0 D20. Fixture A38.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_apply.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db=$conn??($mysqli??null);
if(!($db instanceof mysqli)){echo "DB-GAGAL\n";exit(1);}
$pass=0;$fail=0;
function ck($l,$c){global $pass,$fail;if($c){$pass++;echo "PASS $l\n";}else{$fail++;echo "FAIL $l\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){$b=(int)ceil((float)$b);return $b+(int)ceil($b*0.007)+(int)$k;}
function hasil($m){global $pass,$fail;echo "HASIL $m: $pass PASS, $fail FAIL\n";exit($fail?1:0);}
$PELS=[999999890,999999889,999999888,999999887,999999886,999999885,999999884,999999883,999999882,999999881];
function cleanAll($db){global $PELS;
  $ids=[];$r=$db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A38-%'");
  if($r)while($row=$r->fetch_assoc())$ids[]=(int)$row['id'];
  $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A38-%'");
  foreach([[410000,211],[420000,212],[430000,213],[440000,214],[450000,215],[460000,216],[470000,217]] as $bk){$ba=expNom($bk[0],$bk[1]);$db->query("DELETE FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=$ba");}
  $db->query("DELETE FROM paylist_manual_releases WHERE evidence_key LIKE '%a38%' OR bound_by LIKE 'a38%'");
  if($ids){$il=implode(',',$ids);
    foreach(['paylist_effect_failed_log','paylist_effect_outbox','paylist_receipt_claims','paylist_evidence_watch','paylist_evidence_bindings','paylist_spent_claims','paylist_manual_releases'] as $t)$db->query("DELETE FROM $t WHERE log_id IN ($il)");
  }
  $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A38%' OR payload LIKE '%6280000000000%'");
  $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE router LIKE 'A38-%' OR id_pelanggan IN (".implode(',',$PELS).")");
  $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A38-%'");
  $db->query("DELETE FROM payment WHERE idtrx LIKE 'A38-%'");
  $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A38-%'");
  $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (".implode(',',$PELS).")");
  $db->query("DELETE FROM router WHERE router LIKE 'A38-%'");
  $db->query("DELETE FROM users WHERE username='a38-admin'");
}
function mkPel($db,$pel){$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A38 Test','A38-Profile','','','a38-".substr((string)$pel,-3)."',100000,CURDATE(),'A38-fixture',0,'UNPAID',0,'A38-FAKE','0')");}
function mkFix($db,$pel,$suf,$base,$kode,$o=[]){
  $amount=expNom($base,$kode);
  $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A38-$suf','$pel','A38 Test','A38-Profile',$base,'UNPAID',$kode,NOW())");
  $payId=(int)$db->insert_id;
  $pkg=$db->real_escape_string($o['pkg']??'com.gopay.merchant');
  $title=$db->real_escape_string($o['title']??'GoPay Merchant');
  $text=$db->real_escape_string($o['text']??('Rp'.number_format($amount,0,',','.').' di Intermedia Network Solution.'));
  $nt=$db->real_escape_string($o['notif_time']??'2026-12-12 10:00:00');
  $status=$o['status']??'logged';$mpel=$status==='matched'?(string)$pel:'NULL';$mpay=$status==='matched'?(string)$payId:'NULL';
  $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('A38','$pkg',$amount,'$title','$text','$nt',DEFAULT,'A38-LOG$suf','$status',$mpel,$mpay,'{}')");
  $logId=(int)$db->insert_id;echo "fixture $suf pel=$pel payment=$payId log=$logId amount=$amount\n";
  return [$payId,$logId,$amount];
}
function logRow($db,$id){return q1($db,"SELECT * FROM paylist_log WHERE id=".(int)$id);}
function payStatus($db,$id){$r=q1($db,"SELECT status FROM payment WHERE id=".(int)$id);return $r?$r['status']:null;}
$mode=$argv[1]??'state';
if($mode==='state'){
  echo "P997=".json_encode(q1($db,"SELECT status_pembayaran,masa_aktif,poin FROM pelanggan WHERE id_pelanggan=999999997"))."\n";
  echo "918=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")." outbox=".qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox")." prov=".qn($db,"SELECT COUNT(*) n FROM paylist_mikrotik_provisioning")."\n";
  echo "fixture payment=".qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A38-%'")." log=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A38-%'")." pemasukan=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A38-%'")."\n";
  echo "klaim=".qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims")." rilis=".qn($db,"SELECT COUNT(*) n FROM paylist_manual_releases")."\n";
  exit(0);}
if($mode==='setup'){cleanAll($db);$db->query("INSERT INTO router (router,host,user,password) VALUES ('A38-FAKE','127.0.0.1','a38','a38')");foreach($PELS as $p)mkPel($db,$p);
  ck('setup 918/919/920 logged 3',qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")===3);
  ck('setup outbox 0',qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox")===0);
  hasil('SETUP');}
if($mode==='inspect'){
  $applied=qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE match_status='matched' AND applied_at IS NOT NULL AND amount>0");
  $distinct=qn($db,"SELECT COUNT(DISTINCT amount) n FROM paylist_log WHERE match_status='matched' AND applied_at IS NOT NULL AND amount>0");
  $claims=qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE account='warganet'");
  // uncovered per identitas (collation disamakan eksplisit)
  $uncovered=qn($db,"SELECT COUNT(*) n FROM paylist_log l WHERE l.match_status='matched' AND l.applied_at IS NOT NULL AND l.amount>0 AND NOT EXISTS (SELECT 1 FROM paylist_spent_claims c WHERE c.account='warganet' AND c.amount=l.amount AND c.identity_key COLLATE utf8mb4_general_ci = (CASE WHEN l.receipt_ref IS NULL OR l.receipt_ref='' THEN 'noref' ELSE CONCAT('ref:',l.receipt_ref) END) COLLATE utf8mb4_general_ci)");
  $collAmt=qn($db,"SELECT COUNT(*) n FROM (SELECT amount FROM paylist_log WHERE match_status='matched' AND applied_at IS NOT NULL AND amount>0 GROUP BY amount HAVING COUNT(*)>1) t");
  $collLogs=qn($db,"SELECT COALESCE(SUM(c),0) n FROM (SELECT COUNT(*) c FROM paylist_log WHERE match_status='matched' AND applied_at IS NOT NULL AND amount>0 GROUP BY amount HAVING COUNT(*)>1) t");
  echo "applied=$applied distinct_amount=$distinct klaim=$claims uncovered_identitas=$uncovered collision_amounts=$collAmt collision_logs=$collLogs\n";
  ck('inspect backfill mencakup semua identitas ter-apply (uncovered=0)',$uncovered===0);
  ck('inspect tabrakan historis ada dan terhitung',$collAmt>0&&$collLogs>$collAmt);
  $r=$db->query("SELECT c,COUNT(*) amounts FROM (SELECT COUNT(*) c FROM paylist_log WHERE match_status='matched' AND applied_at IS NOT NULL AND amount>0 GROUP BY amount) t GROUP BY c ORDER BY c");
  while($row=$r->fetch_assoc())echo "histogram logs_per_amount={$row['c']} amounts={$row['amounts']}\n";
  ck('inspect skema klaim PK account+amount+identity',qn($db,"SELECT COUNT(*) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_spent_claims' AND INDEX_NAME='PRIMARY'")===3);
  ck('inspect rilis manual unique log+evidence',qn($db,"SELECT COUNT(DISTINCT INDEX_NAME) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_manual_releases' AND INDEX_NAME IN ('uq_manual_release_log','uq_manual_release_evidence')")===2);
  hasil('INSPECT');}
if($mode==='rollback'){
  [$pay,$log,$amt]=mkFix($db,$PELS[0],'RB1',410000,211,['status'=>'matched','pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685501111']);
  $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('A38-RB1','{$PELS[0]}','A38 Test','A38-Profile','410000',NOW(),'qris')");
  $r=paylist_apply_payment($db,$log);echo json_encode($r)."\n";
  ck('rollback apply gagal pemasukan duplikat',empty($r['applied']));
  ck('rollback klaim spent ikut rollback 0',qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt")===0);
  ck('rollback klaim resi ikut rollback 0',qn($db,"SELECT COUNT(*) n FROM paylist_receipt_claims WHERE log_id=$log")===0);
  ck('rollback kunci nominal yatim 0 (baris kunci ikut rollback)',qn($db,"SELECT COUNT(*) n FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=$amt")===0);
  ck('rollback payment UNPAID pelanggan utuh outbox 0',payStatus($db,$pay)==='UNPAID'&&q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan={$PELS[0]}")['masa_aktif']==='0'&&qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=$log")===0);
  $db->query("DELETE FROM pemasukan WHERE idtrx='A38-RB1'");
  ck('rollback retry lunas + klaim 1',!empty(paylist_apply_payment($db,$log)['applied'])&&qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt")===1);
  hasil('ROLLBACK');}
if($mode==='ref'){
  [$p1,$l1,$amt]=mkFix($db,$PELS[1],'RF1',420000,212,['status'=>'matched']);
  ck('ref settle noref applied',!empty(paylist_apply_payment($db,$l1)['applied']));
  [$p2,$l2]=mkFix($db,$PELS[2],'RF2',420000,212,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685502222','notif_time'=>'2026-12-12 11:00:00']);
  $m=paylist_match_notification($db,$l2);echo json_encode($m)."\n";
  ck('ref muncul sesudah noref tertahan',($m['via']??'')==='a37-spent-claim'&&payStatus($db,$p2)==='UNPAID');
  $rel=paylist_manual_release($db,$l2,'a38-operator','1021571685502222',$p2,'shopeepay');echo json_encode($rel)."\n";
  ck('ref muncul lepas manual berbukti lunas',!empty($rel['applied'])&&payStatus($db,$p2)==='PAID');
  [$p3,$l3,$amt3]=mkFix($db,$PELS[3],'RF3',430000,213,['status'=>'matched','pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685503333']);
  ck('ref settle bereferensi applied',!empty(paylist_apply_payment($db,$l3)['applied']));
  [$p4,$l4]=mkFix($db,$PELS[4],'RF4',430000,213,['notif_time'=>'2026-12-12 11:05:00']);
  $m4=paylist_match_notification($db,$l4);
  ck('ref hilang tertahan',($m4['via']??'')==='a37-spent-claim'&&payStatus($db,$p4)==='UNPAID');
  $db->query("UPDATE payment SET status='CANCELLED' WHERE id=$p4");
  [$p5,$l5]=mkFix($db,$PELS[4],'RF5',430000,213,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685504444','notif_time'=>'2026-12-12 11:06:00']);
  $m5=paylist_match_notification($db,$l5);
  ck('ref berbeda nominal sama wg matched (terbukti beda)',($m5['status']??'')==='matched');
  ck('ref berbeda apply lunas',!empty(paylist_apply_payment($db,$l5)['applied']));
  [$p6,$l6]=mkFix($db,$PELS[4],'RF6',440000,214,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685503333','notif_time'=>'2026-12-12 11:07:00']);
  $m6=paylist_match_notification($db,$l6);
  ck('ref sama nominal beda tertahan spent',($m6['status']??'')==='logged'&&!empty($m6['spent']));
  hasil('REF');}
if($mode==='history51'){
  // >50 klaim ref berbeda + 1 noref di urutan terakhir: replay noref
  // dan ref-baru harus tetap tertahan klaim noref (regresi LIMIT 50).
  $amt=expNom(450000,215);
  for($i=1;$i<=51;$i++){
    $ref='shopee:102157168551'.str_pad((string)$i,4,'0',STR_PAD_LEFT);
    $db->query("INSERT INTO paylist_spent_claims (account,amount,identity_key,receipt_ref,fingerprint_hash,log_id,payment_id,idtrx,claimed_at) VALUES ('warganet',$amt,'ref:$ref','$ref','".str_repeat('b',64)."',".(880000+$i).",NULL,'A38-HIST$i',NOW() - INTERVAL ".(100-$i)." SECOND)");
  }
  $db->query("INSERT INTO paylist_spent_claims (account,amount,identity_key,receipt_ref,fingerprint_hash,log_id,payment_id,idtrx,claimed_at) VALUES ('warganet',$amt,'noref',NULL,'".str_repeat('c',64)."',880999,NULL,'A38-HISTNOREF',NOW())");
  ck('history51 klaim fixture 52',qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt")===52);
  ck('history51 konflik replay noref terdeteksi (pemilik klaim pertama)',paylist_spent_claim_conflict($db,$amt,null,123456)===880001);
  ck('history51 konflik ref baru tetap kena klaim noref',paylist_spent_claim_conflict($db,$amt,'shopee:102157168559999',123456)===880999);
  [$pay,$log]=mkFix($db,$PELS[5],'H51',450000,215,['notif_time'=>'2026-12-12 12:00:00']);
  $m=paylist_match_notification($db,$log);echo json_encode($m)."\n";
  ck('history51 matcher replay tertahan a37',($m['via']??'')==='a37-spent-claim'&&payStatus($db,$pay)==='UNPAID');
  hasil('HISTORY51');}
if($mode==='race-prep'){
  // manual release vs auto apply atas log/payment yang sama
  [$p1,$l1,$amt]=mkFix($db,$PELS[6],'RC1',460000,216,['status'=>'matched']);
  $db->query("UPDATE paylist_log SET received_at=NOW() - INTERVAL 200 HOUR WHERE id=$l1");
  ck('race-prep settle pertama applied',!empty(paylist_apply_payment($db,$l1)['applied']));
  [$p2,$l2]=mkFix($db,$PELS[7],'RC2',460000,216,['notif_time'=>'2026-12-12 12:10:00']);
  $m=paylist_match_notification($db,$l2);
  ck('race-prep legit kedua tertahan dugaan',in_array($m['via']??'',['a37-spent-claim','d20-durable'],true));
  echo "RC-PAY=$p2 RC-LOG=$l2 RC-AMOUNT=$amt\n";
  hasil('RACE-PREP');}
if($mode==='race-check'){
  [$pay,$log,$amt]=[(int)$argv[2],(int)$argv[3],(int)$argv[4]];
  echo "race log=".json_encode(logRow($db,$log))."\n";
  ck('race manual vs auto payment PAID tepat sekali',payStatus($db,$pay)==='PAID');
  ck('race pemasukan RC2 tepat 1',qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A38-RC2'")===1);
  ck('race klaim manual tepat 1',qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt AND identity_key LIKE 'manual:%'")===1);
  ck('race rilis terkonsumsi tepat 1',qn($db,"SELECT COUNT(*) n FROM paylist_manual_releases WHERE log_id=$log AND consumed_at IS NOT NULL")===1);
  ck('race masa aktif pelanggan tepat 30',q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan={$PELS[7]}")['masa_aktif']==='30');
  hasil('RACE-CHECK');}
if($mode==='authz'){
  // otorisasi endpoint manual-release: tanpa sesi 401, sesi role operator 403,
  // admin tanpa CSRF 403 (HTTP nyata ke container localhost)
  [$pay,$log,$amt]=mkFix($db,$PELS[8],'AZ1',470000,217,['status'=>'matched']);
  ck('authz settle pertama applied',!empty(paylist_apply_payment($db,$log)['applied']));
  [$pay2,$log2]=mkFix($db,$PELS[9],'AZ2',470000,217,['notif_time'=>'2026-12-12 12:20:00']);
  paylist_match_notification($db,$log2);
  echo "AZ-PAY=$pay2 AZ-LOG=$log2\n";
  hasil('AUTHZ-PREP');}
if($mode==='cleanup'){cleanAll($db);
  ck('cleanup fixture payment 0',qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A38-%'")===0);
  ck('cleanup fixture log 0',qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A38-%'")===0);
  ck('cleanup fixture pemasukan 0',qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A38-%'")===0);
  ck('cleanup klaim fixture 0',qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE idtrx LIKE 'A38-%'")===0);
  ck('cleanup outbox 0',qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox")===0);
  ck('cleanup 918/919/920 logged 3',qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")===3);
  hasil('CLEANUP');}
echo "mode tidak dikenal\n";exit(2);
