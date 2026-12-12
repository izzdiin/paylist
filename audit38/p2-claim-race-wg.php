<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php'; $db=$conn??($mysqli??null);
$epoch=(float)$argv[1]; while(microtime(true)<$epoch) usleep(1000);
$db->begin_transaction();
try{
 $db->query("INSERT IGNORE INTO paylist_spent_amount_locks (account,amount) VALUES ('a38final-p2',987654001)");
 $r=$db->query("SELECT account FROM paylist_spent_amount_locks WHERE account='a38final-p2' AND amount=987654001 FOR UPDATE"); $r->fetch_assoc();
 $chk=$db->query("SELECT log_id FROM paylist_spent_claims WHERE account='a38final-p2' AND amount=987654001 AND log_id<>0 LIMIT 1");
 if($chk->fetch_assoc()){$db->rollback();echo "KALAH konflik-terlihat\n";exit;}
 $fp=hash('sha256','a38final');
 $stmt=$db->prepare("INSERT INTO paylist_spent_claims (account,amount,identity_key,log_id,fingerprint_hash) VALUES ('a38final-p2',987654001,'noref',987654001,?)");
 $stmt->bind_param('s',$fp); $ok=$stmt->execute(); $db->commit(); echo $ok?"MENANG\n":"KALAH execute-false\n";
}catch(Throwable $e){$db->rollback();echo "KALAH ".$e->getCode()." ".$e->getMessage()."\n";}
