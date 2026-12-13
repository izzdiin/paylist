<?php
$h=getenv('DB_HOST'); $u=getenv('DB_USERNAME'); $p=getenv('DB_PASSWORD'); $db=getenv('DB_NAME');
try{
 $pdo=new PDO("mysql:host=$h;dbname=$db",$u,$p,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $exists=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tokenwa'")->fetchColumn();
 echo "tokenwa_table_exists=$exists\n";
 if($exists){ echo "tokenwa_rows=".$pdo->query("SELECT COUNT(*) FROM tokenwa")->fetchColumn()."\n"; }
 echo "fonnte_named_tables=".$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '%fonnte%'")->fetchColumn()."\n";
 echo "fonnte_named_columns=".$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME LIKE '%fonnte%'")->fetchColumn()."\n";
}catch(Throwable $e){ echo "ERR ".get_class($e)."\n"; }
