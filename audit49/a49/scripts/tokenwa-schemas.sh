#!/bin/bash
set -u
cat > /tmp/a49-tw3.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
foreach (['v2','deV2','warganet','warganet2','demo2','hfnet'] as $sch) {
  $r = $conn->query("SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$sch' AND TABLE_NAME='tokenwa' ORDER BY ORDINAL_POSITION");
  $c = [];
  if ($r) while ($x = $r->fetch_assoc()) $c[] = $x['COLUMN_NAME'] . ':' . $x['COLUMN_TYPE'];
  if (!$c) { echo "$sch.tokenwa: tidak ada\n"; continue; }
  echo "$sch.tokenwa cols: ", implode(',', $c), "\n";
  try {
    $r = $conn->query("SELECT COUNT(*) c FROM `$sch`.tokenwa");
    echo "$sch.tokenwa rows=", $r->fetch_assoc()['c'], "\n";
  } catch (Throwable $e) { echo "$sch.tokenwa rows: tidak terbaca\n"; }
}
PHP
docker cp /tmp/a49-tw3.php v2New:/tmp/a49-tw3.php
docker exec v2New php /tmp/a49-tw3.php
docker exec v2New rm -f /tmp/a49-tw3.php
