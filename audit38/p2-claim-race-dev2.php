<?php
// satu proses lomba klaim sintetis: insert PK sama, laporkan menang/kalah
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php'; $db=$conn??($mysqli??null);
$epoch=(float)$argv[1]; while(microtime(true)<$epoch) usleep(1000);
$db->begin_transaction();
$key=hash('sha256',"a38final-p2\0race");
$stmt=$db->prepare("INSERT INTO qris_spent_claims (account,claim_key,amount,log_id,proforma_id,fingerprint_hash,receipt_ref,claim_kind,evidence_key_hash) VALUES ('a38final-p2',?,987654001,0,NULL,?,NULL,'amount',NULL)");
$fp=hash('sha256','a38final'); $stmt->bind_param('ss',$key,$fp);
try{$ok=$stmt->execute();$db->commit();echo $ok?"MENANG\n":"KALAH execute-false\n";}
catch(Throwable $e){$db->rollback();echo "KALAH ".$e->getCode()."\n";}
