<?php
chdir('/var/www/html');
require '/var/www/html/db_config.php';
if(!isset($conn)){ echo "NO_CONN\n"; exit; }
function q1($conn,$sql){ $r=$conn->query($sql); if(!$r) return 'ERR'; $row=$r->fetch_row(); return $row[0]; }
echo "tokenwa_table_exists=".q1($conn,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tokenwa'")."\n";
echo "tokenwa_rows=".q1($conn,"SELECT COUNT(*) FROM tokenwa")."\n";
echo "fonnte_named_tables=".q1($conn,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '%fonnte%'")."\n";
echo "fonnte_named_columns=".q1($conn,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME LIKE '%fonnte%'")."\n";
