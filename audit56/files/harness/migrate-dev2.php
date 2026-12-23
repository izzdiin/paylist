<?php
// Audit56 migrasi staging deV2: tabel qris_event_claims + backfill
// klaim per-event dari log yang sudah diterapkan (pemenang historis).
// Idempoten (CREATE IF NOT EXISTS + INSERT IGNORE).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
$ddl = "CREATE TABLE IF NOT EXISTS qris_event_claims (
  account VARCHAR(64) NOT NULL,
  event_key CHAR(64) NOT NULL,
  amount BIGINT UNSIGNED NOT NULL,
  log_id BIGINT UNSIGNED NOT NULL,
  target_id INT NOT NULL,
  receipt_ref VARCHAR(64) NULL,
  fingerprint_hash CHAR(64) NOT NULL,
  claim_kind VARCHAR(32) NOT NULL DEFAULT 'event',
  evidence_key_hash CHAR(64) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (account, event_key),
  KEY idx_event_log (log_id),
  KEY idx_event_target (target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
if (!$db->query($ddl)) { echo "DDL GAGAL: ".$db->error."\n"; exit(1); }
echo "DDL qris_event_claims ok\n";
function fpHash($amount,$title,$text){
  $norm = mb_strtolower((string)$title.' '.(string)$text);
  $norm = preg_replace('/\d{12,}/','<ref>',$norm);
  $norm = preg_replace('/rp\s*[\d.]+/','rp<amount>',$norm);
  $norm = preg_replace('/[^a-z0-9<>]+/',' ',$norm);
  $norm = trim(preg_replace('/\s+/',' ',(string)$norm));
  return hash('sha256','a37-fp'."\0".(int)$amount."\0".$norm);
}
function receiptRef($pkg,$title,$text){
  if (stripos((string)$pkg,'shopeepay')!==false){
    if (preg_match_all('/transaksi\s+(\d{12,})/',(string)$title.' '.(string)$text,$all)){
      $uniq=array_values(array_unique($all[1]));
      if (count($uniq)===1) return 'shopee:'.$uniq[0];
    }
  }
  return null;
}
$account = defined('QRIS_SPENT_ACCOUNT') ? (string)QRIS_SPENT_ACCOUNT : 'qris-pool';
$res = $db->query("SELECT id, amount, raw_title, raw_text, notif_time, source_pkg, receipt_ref, matched_id_proforma FROM qris_notif_log WHERE match_status='matched' AND applied_at IS NOT NULL AND amount IS NOT NULL AND amount>0 AND matched_id_proforma IS NOT NULL ORDER BY applied_at ASC, id ASC");
$ins=0;$skip=0;$total=0;
$st=$db->prepare("INSERT IGNORE INTO qris_event_claims (account,event_key,amount,log_id,target_id,receipt_ref,fingerprint_hash,claim_kind,evidence_key_hash) VALUES (?,?,?,?,?,?,?,'event-backfill',NULL)");
while($r=$res->fetch_assoc()){
  $total++;
  $ref=!empty($r['receipt_ref'])?(string)$r['receipt_ref']:receiptRef($r['source_pkg'],$r['raw_title'],$r['raw_text']);
  $identity=$ref!==null?'ref:'.$ref:'fp:'.fpHash($r['amount'],$r['raw_title'],$r['raw_text']).':nt:'.(string)($r['notif_time']??'');
  $key=hash('sha256','a56-event'."\0".$account."\0".$identity);
  $fp=fpHash($r['amount'],$r['raw_title'],$r['raw_text']);
  $amt=(int)$r['amount'];$lid=(int)$r['id'];$tgt=(int)$r['matched_id_proforma'];
  $st->bind_param('ssiiiss',$account,$key,$amt,$lid,$tgt,$ref,$fp);
  $st->execute();
  if($st->affected_rows===1)$ins++;else $skip++;
}
$st->close();
$n=$db->query("SELECT COUNT(*) n FROM qris_event_claims")->fetch_assoc()['n'];
echo "BACKFILL total_applied=$total inserted=$ins skipped_duplicate_identity=$skip tabel_total=$n account=$account\n";
