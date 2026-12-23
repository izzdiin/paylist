<?php
// Harness Audit38 deV2 staging P0 D20. Fixture A38, pelanggan 999999890..881.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass=0;$fail=0;
function ck($l,$c){global $pass,$fail; if($c){$pass++;echo "PASS $l\n";}else{$fail++;echo "FAIL $l\n";}}
function q1($db,$s){$r=$db->query($s);return $r?$r->fetch_assoc():null;}
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function expNom($b,$k){$b=(int)ceil((float)$b);return $b+(int)ceil($b*0.007)+(int)$k;}
function hasil($m){global $pass,$fail;echo "HASIL $m: $pass PASS, $fail FAIL\n";exit($fail?1:0);}
$PELS=[999999890,999999889,999999888,999999887,999999886,999999885,999999884,999999883,999999882,999999881];
function cleanAll($db){global $PELS;
  $ids=[];$r=$db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A38-%'");
  if($r)while($row=$r->fetch_assoc())$ids[]=(int)$row['id'];
  // klaim manual-ledger fixture: proforma A38
  $db->query("DELETE c FROM qris_spent_claims c JOIN proforma p ON p.id=c.proforma_id WHERE p.idtrx LIKE 'PRO-A38-%'");
  if($ids){$il=implode(',',$ids);
    foreach(['qris_spent_claims','qris_effect_failed_log','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox'] as $t)$db->query("DELETE FROM $t WHERE log_id IN ($il)");
  }
  $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A38%' OR payload LIKE '%6280000000000%'");
  $db->query("DELETE FROM qris_mikrotik_provisioning WHERE router LIKE 'A38-%' OR id_pelanggan IN (".implode(',',$PELS).")");
  $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A38-%'");
  $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A38-%'");
  $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A38-%'");
  $db->query("DELETE FROM audit_log WHERE detail LIKE 'INV-A38-%'");
  $db->query("DELETE FROM report WHERE target='6280000000000'");
  $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (".implode(',',$PELS).")");
  $db->query("DELETE FROM router WHERE router LIKE 'A38-%'");
}
function mkPel($db,$pel){$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pel,'A38 Test','A38-Profile','','','a38-".substr((string)$pel,-3)."',100000,CURDATE(),'A38-fixture',0,'UNPAID',0,'A38-FAKE','0',NULL)");}
function mkProf($db,$pel,$suf,$base,$kode,$terbit='CURDATE()'){
  $kodeSql=$kode===null?'NULL':(int)$kode;
  $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A38-$suf','A38-FAKE',$pel,'A38 Test','A38-Profile',$base,$terbit,$base,'UNPAID',$kodeSql)");
  return (int)$db->insert_id;
}
function mkLog($db,$suf,$amount,$o=[]){
  $pkg=$db->real_escape_string($o['pkg']??'com.gojek.gopaymerchant');
  $title=$db->real_escape_string($o['title']??'Pembayaran QRIS statis diterima');
  $text=$db->real_escape_string($o['text']??('Rp '.number_format($amount,0,',','.').' di Intermedia Network Solution.'));
  $nt=$db->real_escape_string($o['notif_time']??'2026-12-12 10:00:00');
  $recv=$o['recv']??'DEFAULT'; $status=$o['status']??'logged';
  $mpel=isset($o['mpel'])?(int)$o['mpel']:'NULL'; $mprof=isset($o['mprof'])?(int)$o['mprof']:'NULL';
  if($status==='matched'&&!isset($o['mpel'])){$mpel='NULL';}
  $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,matched_id_pelanggan,matched_id_proforma,payload_json) VALUES ('A38','$pkg',$amount,'$title','$text','$nt',$recv,'A38-LOG$suf','$status',$mpel,$mprof,'{}')");
  $id=(int)$db->insert_id; echo "log $suf id=$id amount=$amount status=$status\n"; return $id;
}
function logRow($db,$id){return q1($db,"SELECT * FROM qris_notif_log WHERE id=".(int)$id);}
function profStatus($db,$id){$r=q1($db,"SELECT status FROM proforma WHERE id=".(int)$id);return $r?$r['status']:null;}
$mode=$argv[1]??'state';
if($mode==='state'){
  echo "P998=".json_encode(q1($db,"SELECT status_pembayaran,masa_aktif,poin,jatuhTempo FROM pelanggan WHERE id_pelanggan=999999998"))."\n";
  echo "918=".qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'")." outbox=".qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")." prov=".qn($db,"SELECT COUNT(*) n FROM qris_mikrotik_provisioning")."\n";
  echo "fixture prof=".qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A38-%'")." log=".qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A38-%'")." pemasukan=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A38-%'")." pelanggan=".qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (".implode(',',$PELS).")")."\n";
  echo "klaim total=".qn($db,"SELECT COUNT(*) n FROM qris_spent_claims")." backfill=".qn($db,"SELECT COUNT(*) n FROM qris_spent_claims WHERE claim_kind='backfill'")." manual-ledger=".qn($db,"SELECT COUNT(*) n FROM qris_spent_claims WHERE claim_kind='manual-ledger'")."\n";
  exit(0);
}
if($mode==='setup'){cleanAll($db);$db->query("INSERT INTO router (router,host,user,password,port) VALUES ('A38-FAKE','127.0.0.1','a38','a38',7128)");foreach($PELS as $p)mkPel($db,$p);
  ck('setup 918/919/920 logged 3',qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'")===3);
  ck('setup outbox 0',qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")===0);
  hasil('SETUP');}
if($mode==='inspect'){
  $applied=qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0");
  $distinct=qn($db,"SELECT COUNT(DISTINCT amount) n FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0");
  $claims=qn($db,"SELECT COUNT(*) n FROM qris_spent_claims WHERE claim_kind IN ('backfill','amount')");
  $uncovered=qn($db,"SELECT COUNT(DISTINCT l.amount) n FROM qris_notif_log l WHERE l.applied_at IS NOT NULL AND l.amount>0 AND NOT EXISTS (SELECT 1 FROM qris_spent_claims c WHERE c.account='qris-pool' AND c.amount=l.amount AND c.claim_kind IN ('backfill','amount','manual-ledger'))");
  $collAmt=qn($db,"SELECT COUNT(*) n FROM (SELECT amount FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0 GROUP BY amount HAVING COUNT(*)>1) t");
  $collLogs=qn($db,"SELECT COALESCE(SUM(c),0) n FROM (SELECT COUNT(*) c FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0 GROUP BY amount HAVING COUNT(*)>1) t");
  echo "applied=$applied distinct_amount=$distinct klaim_dasar=$claims uncovered=$uncovered collision_amounts=$collAmt collision_logs=$collLogs\n";
  ck('inspect backfill mencakup semua nominal ter-apply (uncovered=0)',$uncovered===0);
  ck('inspect klaim dasar == nominal berbeda ter-apply (di luar fixture A38 yang bersih)',$claims===$distinct);
  ck('inspect tabrakan historis ada dan terhitung',$collAmt>0&&$collLogs>$collAmt);
  $r=$db->query("SELECT c,COUNT(*) amounts FROM (SELECT COUNT(*) c FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0 GROUP BY amount) t GROUP BY c ORDER BY c");
  while($row=$r->fetch_assoc())echo "histogram logs_per_amount={$row['c']} amounts={$row['amounts']}\n";
  ck('inspect skema klaim PK account+claim_key',qn($db,"SELECT COUNT(*) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='qris_spent_claims' AND INDEX_NAME='PRIMARY'")===2);
  ck('inspect klaim tanpa kolom teks mentah/HP',qn($db,"SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='qris_spent_claims' AND COLUMN_NAME IN ('raw_title','raw_text','no_hp','payload_json')")===0);
  hasil('INSPECT');
}
if($mode==='rollback'){
  // apply gagal sesudah klaim resi+spent tertanam (pemasukan duplikat)
  $prof=mkProf($db,$PELS[0],'RB1',410000,211);$amt=expNom(410000,211);
  $log=mkLog($db,'RB1',$amt,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685501111','status'=>'matched','mpel'=>$PELS[0],'mprof'=>$prof]);
  $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A38-RB1',{$PELS[0]},'A38 Test','A38-Profile','410000',CURDATE(),'QRIS','admin')");
  $r=qris_apply_payment($db,$log);echo json_encode($r)."\n";
  ck('rollback apply gagal pemasukan duplikat',empty($r['applied']));
  ck('rollback klaim spent ikut rollback 0',qn($db,"SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amt")===0);
  ck('rollback klaim resi ikut rollback 0',qn($db,"SELECT COUNT(*) n FROM qris_receipt_claims WHERE log_id=$log")===0);
  ck('rollback proforma UNPAID pelanggan utuh',profStatus($db,$prof)==='UNPAID'&&q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan={$PELS[0]}")['masa_aktif']==='0');
  ck('rollback outbox 0 log belum applied',qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox WHERE log_id=$log")===0&&logRow($db,$log)['applied_at']===null);
  $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A38-RB1'");
  $r2=qris_apply_payment($db,$log);
  ck('rollback retry sesudah penghalang dihapus lunas + klaim 1',!empty($r2['applied'])&&qn($db,"SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amt")===1);
  hasil('ROLLBACK');
}
if($mode==='ref'){
  // winner noref -> ref muncul; winner ref -> ref hilang & ref berbeda
  $p1=mkProf($db,$PELS[1],'RF1',420000,212);$amt=expNom(420000,212);
  $l1=mkLog($db,'RF1',$amt,['status'=>'matched','mpel'=>$PELS[1],'mprof'=>$p1]);
  ck('ref settle noref applied',!empty(qris_apply_payment($db,$l1)['applied']));
  $p2=mkProf($db,$PELS[2],'RF2',420000,212);
  $l2=mkLog($db,'RF2',$amt,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685502222','notif_time'=>'2026-12-12 11:00:00']);
  $m=qris_match_notification($db,$l2);echo json_encode($m)."\n";
  ck('ref muncul sesudah noref tertahan spent-claim',($m['via']??'')==='spent-claim'&&profStatus($db,$p2)==='UNPAID');
  $f=qris_force_match($db,$l2,'a38-operator','1021571685502222',$p2,'shopeepay');echo json_encode($f)."\n";
  ck('ref muncul dilepas bukti ref itu sendiri lunas',!empty($f['applied'])&&profStatus($db,$p2)==='PAID');
  ck('ref klaim dasar+pelepasan=2',qn($db,"SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amt")===2);
  // winner ref
  $p3=mkProf($db,$PELS[3],'RF3',430000,213);$amt3=expNom(430000,213);
  $l3=mkLog($db,'RF3',$amt3,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685503333','status'=>'matched','mpel'=>$PELS[3],'mprof'=>$p3]);
  ck('ref settle bereferensi applied',!empty(qris_apply_payment($db,$l3)['applied']));
  $p4=mkProf($db,$PELS[4],'RF4',430000,213);
  $l4=mkLog($db,'RF4',$amt3,['notif_time'=>'2026-12-12 11:05:00']);
  $m4=qris_match_notification($db,$l4);
  ck('ref hilang tertahan spent-claim',($m4['via']??'')==='spent-claim'&&profStatus($db,$p4)==='UNPAID');
  $l5=mkLog($db,'RF5',$amt3,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685504444','notif_time'=>'2026-12-12 11:06:00']);
  $m5=qris_match_notification($db,$l5);
  ck('ref berbeda nominal sama deV2 tertahan (klaim nominal, beda wg)',($m5['via']??'')==='spent-claim');
  $f5=qris_force_match($db,$l5,'a38-operator','1021571685504444',$p4,'shopeepay');
  ck('ref berbeda dilepas bukti independen lunas',!empty($f5['applied'])&&profStatus($db,$p4)==='PAID');
  $p6=mkProf($db,$PELS[4],'RF6',440000,214);$amt6=expNom(440000,214);
  $l6=mkLog($db,'RF6',$amt6,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685503333','notif_time'=>'2026-12-12 11:07:00']);
  $m6=qris_match_notification($db,$l6);
  ck('ref sama nominal beda tertahan receipt_ref',($m6['via']??'')==='receipt_ref'&&profStatus($db,$p6)==='UNPAID');
  hasil('REF');
}
if($mode==='manual-prep'){
  // A manual (terbit lebih dulu), B kandidat auto nominal sama
  $pA=mkProf($db,$PELS[5],'MN1',450000,215,"DATE_SUB(CURDATE(),INTERVAL 2 DAY)");
  $pB=mkProf($db,$PELS[5],'MN2',450000,215,"DATE_SUB(CURDATE(),INTERVAL 1 DAY)");
  $amt=expNom(450000,215);
  echo "MN-PROF-A=$pA MN-PROF-B=$pB MN-AMOUNT=$amt MN-PEL={$PELS[5]}\n";
  hasil('MANUAL-PREP');
}
if($mode==='manual-check'){
  [$pA,$pB,$amt]=[(int)$argv[2],(int)$argv[3],(int)$argv[4]];
  ck('manual finance A PAID',profStatus($db,$pA)==='PAID');
  ck('manual pemasukan Manual tepat 1',qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A38-MN1' AND metode='Manual'")===1);
  $cl=qris_spent_claim_lookup($db,qris_spent_account(),$amt);
  ck('manual klaim manual-ledger tertanam log_id=0 proforma A',$cl&&$cl['claim_kind']==='manual-ledger'&&(int)$cl['log_id']===0&&(int)$cl['proforma_id']===$pA);
  $log=mkLog($db,'MN3',$amt,['notif_time'=>'2026-12-12 12:00:00']);
  $m=qris_match_notification($db,$log);echo json_encode($m)."\n";
  ck('manual event sesudah manual tertahan, B UNPAID',($m['via']??'')==='spent-claim'&&profStatus($db,$pB)==='UNPAID'&&logRow($db,$log)['applied_at']===null);
  ck('manual catatan menyebut settlement manual',stripos((string)logRow($db,$log)['apply_note'],'settlement manual')!==false);
  $f=qris_force_match($db,$log,'a38-operator','A38BUKTIMANUAL001',$pB,'lainnya');echo json_encode($f)."\n";
  ck('manual operator lepas berbukti lunas B',!empty($f['applied'])&&profStatus($db,$pB)==='PAID');
  ck('manual jejak lepas-tahan-manual-ledger',stripos((string)logRow($db,$log)['apply_note'],'lepas-tahan-manual-ledger')!==false);
  ck('manual pemasukan total tepat 2 (manual+QRIS)',qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A38-MN1','INV-A38-MN2')")===2);
  hasil('MANUAL-CHECK');
}
if($mode==='manual-ledger'){
  // retrospektif exact + identitas + lama + kode-null identity (tanpa finance)
  $p1=mkProf($db,$PELS[6],'ML1',460000,216);$amt=expNom(460000,216);
  $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A38-MLX',{$PELS[6]},'A38 Test','A38-Profile','$amt',CURDATE(),'Manual','a38-operator')");
  $l1=mkLog($db,'ML1',$amt);
  $m=qris_match_notification($db,$l1);echo json_encode($m)."\n";
  ck('ledger exact matcher tertahan manual-ledger',($m['via']??'')==='manual-ledger'&&profStatus($db,$p1)==='UNPAID');
  // apply langsung (matched paksa) juga tertahan
  $db->query("UPDATE qris_notif_log SET match_status='matched',matched_id_pelanggan={$PELS[6]},matched_id_proforma=$p1 WHERE id=$l1");
  $r=qris_apply_payment($db,$l1);echo json_encode($r)."\n";
  ck('ledger exact apply dikarantina tanpa settlement',empty($r['applied'])&&!empty($r['quarantined'])&&profStatus($db,$p1)==='UNPAID'&&qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A38-ML1'")===0);
  $f=qris_force_match($db,$l1,'a38-operator','A38BUKTILEDGER001',$p1,'lainnya');
  ck('ledger exact operator lepas berbukti lunas',!empty($f['applied'])&&profStatus($db,$p1)==='PAID');
  // identitas pelanggan+dasar
  $p2=mkProf($db,$PELS[7],'ML2',470000,217);$amt2=expNom(470000,217);
  $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A38-MLY',{$PELS[7]},'A38 Test','A38-Profile','470000',CURDATE(),'Manual','a38-operator')");
  $l2=mkLog($db,'ML2',$amt2,['notif_time'=>'2026-12-12 12:10:00']);
  $m2=qris_match_notification($db,$l2);echo json_encode($m2)."\n";
  ck('ledger identitas pelanggan+dasar tertahan',($m2['via']??'')==='manual-ledger'&&profStatus($db,$p2)==='UNPAID');
  $rm=qris_rematch_log($db,$l2,'a38-operator');
  ck('ledger rematch otomatis tetap tertahan',empty($rm['applied'])&&profStatus($db,$p2)==='UNPAID');
  $f2=qris_force_match($db,$l2,'a38-operator','A38BUKTILEDGER002',$p2,'lainnya');
  ck('ledger identitas operator lepas berbukti lunas',!empty($f2['applied'])&&profStatus($db,$p2)==='PAID');
  // manual lama >7 hari exact: tidak menahan
  $p3=mkProf($db,$PELS[8],'ML3',480000,218);$amt3=expNom(480000,218);
  $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A38-MLZ',{$PELS[8]},'A38 Test','A38-Profile','$amt3',DATE_SUB(CURDATE(),INTERVAL 8 DAY),'Manual','a38-operator')");
  $l3=mkLog($db,'ML3',$amt3,['notif_time'=>'2026-12-12 12:20:00']);
  $m3=qris_match_notification($db,$l3);
  ck('ledger manual 8 hari lalu tidak menahan (matched)',($m3['status']??'')==='matched');
  ck('ledger manual lama apply lunas',!empty(qris_apply_payment($db,$l3)['applied']));
  hasil('MANUAL-LEDGER');
}
if($mode==='manual-kodenull-prep'){
  $pA=mkProf($db,$PELS[9],'KN1',490000,null,"DATE_SUB(CURDATE(),INTERVAL 2 DAY)");
  $pB=mkProf($db,$PELS[9],'KN2',490000,219,"DATE_SUB(CURDATE(),INTERVAL 1 DAY)");
  echo "KN-PROF-A=$pA KN-PROF-B=$pB KN-AMOUNT=".expNom(490000,219)." KN-PEL={$PELS[9]}\n";
  hasil('KODENULL-PREP');
}
if($mode==='manual-kodenull-check'){
  [$pA,$pB,$amt]=[(int)$argv[2],(int)$argv[3],(int)$argv[4]];
  ck('kodenull finance A PAID pemasukan manual 1',profStatus($db,$pA)==='PAID'&&qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A38-KN1' AND metode='Manual'")===1);
  ck('kodenull tidak ada klaim nominal (kode tidak diketahui)',qris_spent_claim_lookup($db,qris_spent_account(),$amt)===null);
  $log=mkLog($db,'KN3',$amt,['notif_time'=>'2026-12-12 12:30:00']);
  $m=qris_match_notification($db,$log);echo json_encode($m)."\n";
  ck('kodenull event tertahan identitas ledger, B UNPAID',($m['via']??'')==='manual-ledger'&&profStatus($db,$pB)==='UNPAID');
  hasil('KODENULL-CHECK');
}
if($mode==='race-prep'){
  $pA=mkProf($db,$PELS[0],'RC1',510000,221,"DATE_SUB(CURDATE(),INTERVAL 2 DAY)");
  $pB=mkProf($db,$PELS[0],'RC2',510000,221,"DATE_SUB(CURDATE(),INTERVAL 1 DAY)");
  $amt=expNom(510000,221);
  $log=mkLog($db,'RC3',$amt,['status'=>'matched','mpel'=>$PELS[0],'mprof'=>$pB]);
  echo "RC-PROF-A=$pA RC-PROF-B=$pB RC-LOG=$log RC-AMOUNT=$amt RC-PEL={$PELS[0]}\n";
  hasil('RACE-PREP');
}
if($mode==='race-check'){
  [$pA,$pB,$log,$amt]=[(int)$argv[2],(int)$argv[3],(int)$argv[4],(int)$argv[5]];
  $paidA=profStatus($db,$pA)==='PAID';$paidB=profStatus($db,$pB)==='PAID';
  echo "race A=".($paidA?'PAID':'UNPAID')." B=".($paidB?'PAID':'UNPAID')." log=".json_encode(logRow($db,$log))."\n";
  ck('race manual vs auto tepat satu proforma PAID',$paidA xor $paidB);
  ck('race pemasukan tepat 1',qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A38-RC1','INV-A38-RC2')")===1);
  ck('race klaim nominal tepat 1',qn($db,"SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amt")===1);
  ck('race masa aktif 30 (rollback) +30 sekali lomba = 60',q1($db,"SELECT masa_aktif FROM pelanggan WHERE id_pelanggan={$PELS[0]}")['masa_aktif']==='60');
  hasil('RACE-CHECK');
}
if($mode==='cleanup'){cleanAll($db);
  ck('cleanup fixture proforma 0',qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A38-%'")===0);
  ck('cleanup fixture log 0',qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A38-%'")===0);
  ck('cleanup fixture pemasukan 0',qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A38-%'")===0);
  ck('cleanup klaim manual-ledger fixture 0',qn($db,"SELECT COUNT(*) n FROM qris_spent_claims WHERE claim_kind='manual-ledger'")===0);
  ck('cleanup outbox 0',qn($db,"SELECT COUNT(*) n FROM qris_effect_outbox")===0);
  ck('cleanup 918/919/920 logged 3',qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'")===3);
  hasil('CLEANUP');}
echo "mode tidak dikenal\n";exit(2);
