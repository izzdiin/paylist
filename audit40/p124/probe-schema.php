<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db=$conn??null; if(!($db instanceof mysqli)){echo "NO-DB\n";exit(1);}
echo "db=".$db->query("SELECT DATABASE() d")->fetch_assoc()['d']." tz_session=".$db->query("SELECT @@session.time_zone t")->fetch_assoc()['t']." now=".$db->query("SELECT NOW() n, CURDATE() c")->fetch_assoc()['n']."\n";
$tables=$argv[1]==='wg'?['users','pelanggan','payment','pemasukan','paylist_spent_claims','paylist_spent_amount_locks','paylist_effect_outbox','paylist_mikrotik_provisioning','paylist_log','poin_status','pppoe','router','paylist_manual_releases']:['users','pelanggan','proforma','pemasukan','qris_spent_claims','qris_effect_outbox','qris_notif_log'];
foreach($tables as $t){
 $r=$db->query("SHOW COLUMNS FROM `$t`");
 if(!$r){echo "TABLE $t MISSING ".$db->error."\n";continue;}
 $cols=[]; while($row=$r->fetch_assoc()) $cols[]=$row['Field'].':'.$row['Type'].($row['Null']==='NO'?'!':'').($row['Key']?'['.$row['Key'].']':'').($row['Default']!==null?'='.$row['Default']:'');
 echo "TABLE $t: ".implode(', ',$cols)."\n";
 $r=$db->query("SHOW INDEX FROM `$t`"); $idx=[];
 if($r) while($row=$r->fetch_assoc()) $idx[]=$row['Key_name'].'('.$row['Column_name'].')'.($row['Non_unique']?'':'U');
 echo "  INDEX ".implode(' ',$idx)."\n";
}
if($argv[1]==='wg'){
 echo "roles: "; $r=$db->query("SELECT role, router, COUNT(*) n FROM users GROUP BY role,router"); while($row=$r->fetch_assoc()) echo json_encode($row)." "; echo "\n";
 echo "pelanggan.router distinct: "; $r=$db->query("SELECT router, COUNT(*) n FROM pelanggan GROUP BY router"); while($row=$r->fetch_assoc()) echo json_encode($row)." "; echo "\n";
 echo "payment.status/methods: "; $r=$db->query("SELECT status, metode, COUNT(*) n FROM payment GROUP BY status,metode"); while($row=$r->fetch_assoc()) echo json_encode($row)." "; echo "\n";
 echo "pemasukan.tipe: "; $r=$db->query("SELECT tipe_payment, COUNT(*) n FROM pemasukan GROUP BY tipe_payment"); while($row=$r->fetch_assoc()) echo json_encode($row)." "; echo "\n";
 echo "poin_status: "; $r=$db->query("SELECT * FROM poin_status"); while($row=$r->fetch_assoc()) echo json_encode($row)." "; echo "\n";
 echo "918: "; $r=$db->query("SELECT id,match_status,applied_at FROM paylist_log WHERE id IN (918,919,920)"); while($row=$r->fetch_assoc()) echo json_encode($row)." "; echo "\n";
 echo "outbox n=".$db->query("SELECT COUNT(*) n FROM paylist_effect_outbox")->fetch_assoc()['n']." prov n=".$db->query("SELECT COUNT(*) n FROM paylist_mikrotik_provisioning")->fetch_assoc()['n']."\n";
 $r=$db->query("SELECT id_pelanggan,status_pembayaran,masa_aktif,poin,router FROM pelanggan WHERE id_pelanggan IN (999999997,999999998)"); while($row=$r->fetch_assoc()) echo "kontrol ".json_encode($row)."\n";
} else {
 echo "918: "; $r=$db->query("SELECT id,match_status,applied_at FROM qris_notif_log WHERE id IN (918,919,920)"); while($row=$r->fetch_assoc()) echo json_encode($row)." "; echo "\n";
 echo "outbox n=".$db->query("SELECT COUNT(*) n FROM qris_effect_outbox")->fetch_assoc()['n']."\n";
}
