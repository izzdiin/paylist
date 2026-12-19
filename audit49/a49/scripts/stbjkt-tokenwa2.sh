#!/bin/bash
set -u
cat > /tmp/a49-tokenwa2.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
$r = $conn->query("SELECT TABLE_SCHEMA, TABLE_NAME FROM information_schema.TABLES WHERE TABLE_NAME LIKE '%token%' OR TABLE_NAME LIKE '%wa%' ORDER BY 1,2");
while ($x = $r->fetch_assoc()) echo "tabel {$x['TABLE_SCHEMA']}.{$x['TABLE_NAME']}\n";
foreach (['VIEWS','ROUTINES','TRIGGERS','EVENTS'] as $t) {
  $col = ['VIEWS'=>'VIEW_DEFINITION','ROUTINES'=>'ROUTINE_DEFINITION','TRIGGERS'=>'ACTION_STATEMENT','EVENTS'=>'EVENT_DEFINITION'][$t];
  $sch = ['VIEWS'=>'TABLE_SCHEMA','ROUTINES'=>'ROUTINE_SCHEMA','TRIGGERS'=>'TRIGGER_SCHEMA','EVENTS'=>'EVENT_SCHEMA'][$t];
  $r = $conn->query("SELECT COUNT(*) c FROM information_schema.$t WHERE $sch=DATABASE() AND $col LIKE '%tokenwa%'");
  echo "$t menyebut tokenwa=", $r->fetch_assoc()['c'], "\n";
}
$r = $conn->query("SELECT COUNT(*) c FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='tokenwa'");
echo "fk merujuk tokenwa=", $r->fetch_assoc()['c'], "\n";
PHP
docker cp /tmp/a49-tokenwa2.php v2New:/tmp/a49-tokenwa2.php
docker exec v2New php /tmp/a49-tokenwa2.php
docker exec v2New rm -f /tmp/a49-tokenwa2.php
echo "-- hit endpoint grup lama: tanggal+status saja"
docker logs v2New 2>&1 | grep -E 'regist/grup|send_grup|grup_list' | sed -E 's/.*\[([^]]+)\].*"(GET|POST) ([^ ]+) [^"]*" ([0-9]+).*/\1 \2 \3 \4/' | head -10
echo "-- deV2 status"
docker ps -a --format '{{.Names}} {{.Status}}' | grep -i dev2
