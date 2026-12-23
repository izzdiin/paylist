<?php
// Audit53 schema/index probe read-only (staging). No customer data.
require "/var/www/html/db_config.php";
$db = $conn ?? ($mysqli ?? null);
if (!$db) { echo "schema_probe=NO_DB\n"; exit(1); }
$r = $db->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME LIKE 'paylist%' OR TABLE_NAME LIKE 'qris%' OR TABLE_NAME IN ('member_otp_challenge','otp')) ORDER BY TABLE_NAME");
$tables = [];
while ($x = $r->fetch_assoc()) { $tables[] = $x["TABLE_NAME"]; echo "table\t".$x["TABLE_NAME"]."\t".$x["ENGINE"]."\n"; }
foreach ($tables as $t) {
  $r = $db->query("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t' ORDER BY ORDINAL_POSITION");
  while ($x = $r->fetch_assoc()) echo "col\t$t\t".$x["COLUMN_NAME"]."\t".$x["COLUMN_TYPE"]."\t".$x["IS_NULLABLE"]."\t".$x["COLUMN_KEY"]."\n";
  $r = $db->query("SELECT INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t' ORDER BY INDEX_NAME,SEQ_IN_INDEX");
  while ($x = $r->fetch_assoc()) echo "idx\t$t\t".$x["INDEX_NAME"]."\tnonunique=".$x["NON_UNIQUE"]."\t".$x["SEQ_IN_INDEX"]."\t".$x["COLUMN_NAME"]."\n";
}
// alert config (enabled only, no number) if table exists
$r = $db->query("SHOW TABLES LIKE 'paylist_alert_config'");
if ($r && $r->num_rows) { $r=$db->query("SELECT id,enabled FROM paylist_alert_config ORDER BY id"); while($x=$r->fetch_assoc()) echo "alert_config\tid=".$x["id"]."\tenabled=".$x["enabled"]."\n"; }
else echo "alert_config\tabsen\n";
$r = $db->query("SHOW TABLES LIKE 'qris_alert_config'");
if ($r && $r->num_rows) { $r=$db->query("SELECT id,enabled FROM qris_alert_config ORDER BY id"); while($x=$r->fetch_assoc()) echo "qris_alert_config\tid=".$x["id"]."\tenabled=".$x["enabled"]."\n"; }
echo "schema_probe=OK tables=".count($tables)."\n";
