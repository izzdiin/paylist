<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php'; $db=$conn??($mysqli??null);
if(!($db instanceof mysqli)){echo "DB TIDAK TERSEDIA\n";exit(1);}
function ex($db,$label,$sql){echo "EXPLAIN $label\n";$r=$db->query("EXPLAIN ".$sql);if(!$r){echo "gagal: ".$db->error."\n";return;}while($row=$r->fetch_assoc())echo json_encode($row)."\n";}
function cnt($db,$sql){return (int)$db->query($sql)->fetch_assoc()['n'];}
$logtbl='paylist_log';
echo "counts $logtbl=".cnt($db,"SELECT COUNT(*) n FROM $logtbl")." paylist_spent_claims=".cnt($db,"SELECT COUNT(*) n FROM paylist_spent_claims")." locks=".cnt($db,"SELECT COUNT(*) n FROM paylist_spent_amount_locks")." manual_releases=".cnt($db,"SELECT COUNT(*) n FROM paylist_manual_releases")."\n";
echo "log918_919_920=".json_encode($db->query("SELECT id,match_status FROM $logtbl WHERE id IN (918,919,920) ORDER BY id")->fetch_all(MYSQLI_ASSOC))."\n";
$sample=$db->query("SELECT account,amount FROM paylist_spent_claims ORDER BY claimed_at DESC LIMIT 1")->fetch_assoc();
$acct=$db->real_escape_string($sample['account']);$amt=(int)$sample['amount'];
echo "sampel klaim account=$acct amount=$amt\n";
ex($db,"klaim-konflik-ref","SELECT log_id FROM paylist_spent_claims WHERE account='$acct' AND amount=$amt AND log_id<>0 AND NOT (receipt_ref IS NOT NULL AND receipt_ref<>'' AND receipt_ref<>'x' AND identity_key LIKE 'ref:%') ORDER BY claimed_at ASC, log_id ASC LIMIT 1");
ex($db,"klaim-konflik-noref","SELECT log_id FROM paylist_spent_claims WHERE account='$acct' AND amount=$amt AND log_id<>0 ORDER BY claimed_at ASC, log_id ASC LIMIT 1");
ex($db,"klaim-identitas-PK","SELECT log_id FROM paylist_spent_claims WHERE account='$acct' AND amount=$amt AND identity_key='noref' LIMIT 1");
ex($db,"amount-lock-PK","SELECT account FROM paylist_spent_amount_locks WHERE account='$acct' AND amount=$amt");
ex($db,"matcher-log-amount-status","SELECT id FROM $logtbl WHERE amount=$amt AND match_status='matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 5");
foreach(['paylist_spent_claims','paylist_spent_amount_locks',$logtbl] as $t){echo "SHOW INDEX $t\n";$r=$db->query("SHOW INDEX FROM $t");while($row=$r->fetch_assoc())echo $row['Key_name']." seq=".$row['Seq_in_index']." col=".$row['Column_name']." card=".($row['Cardinality']??'')."\n";}
$t0=microtime(true);for($i=0;$i<200;$i++){$r=$db->query("SELECT log_id FROM paylist_spent_claims WHERE account='$acct' AND amount=$amt AND log_id<>0 ORDER BY claimed_at ASC, log_id ASC LIMIT 1");$res=$r->fetch_assoc();}printf("timing klaim_konflik iters=200 per_call_ms=%.3f hasil=%s\n",(microtime(true)-$t0)*1000/200,json_encode($res!==null));
