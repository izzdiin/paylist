<?php
require '/var/www/html/db_config.php';
$q=function($sql)use($conn){$r=$conn->query($sql); if(!$r){echo "ERR $sql: ".$conn->error."\n";return;} while($row=$r->fetch_assoc()){echo json_encode($row)."\n";}};
echo "-- tables like\n"; $q("SHOW TABLES LIKE '%paylist%'"); $q("SHOW TABLES LIKE 'tokenwa'"); $q("SHOW TABLES LIKE 'otp'");
echo "-- tokenwa count only\n"; $q("SELECT COUNT(*) c FROM tokenwa");
echo "-- otp cols\n"; $q("SHOW COLUMNS FROM otp");
echo "-- report cols\n"; $q("SHOW COLUMNS FROM report");
echo "-- pelanggan cols\n"; $q("SHOW COLUMNS FROM pelanggan");
echo "-- task cols\n"; $q("SHOW COLUMNS FROM task");
echo "-- pppoe cols+sample names\n"; $q("SHOW COLUMNS FROM pppoe"); $q("SELECT name,comment,masa_aktif FROM pppoe LIMIT 5");
echo "-- payment tables\n"; $q("SHOW TABLES LIKE '%payment%'"); $q("SHOW TABLES LIKE 'pemasukan'");
echo "-- counts\n"; foreach(['pelanggan','proforma','task','pemasukan','report','otp'] as $t){$q("SELECT '$t' t, COUNT(*) c FROM $t");}
echo "-- 918\n"; $q("SELECT id,match_status,applied_at FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");
echo "-- users cols\n"; $q("SHOW TABLES LIKE '%user%'");
