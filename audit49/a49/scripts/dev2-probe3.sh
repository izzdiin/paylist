#!/bin/bash
set -u
HTML=/usr/local/app/deV2/html
echo "-- audit_guard_session struktur"
grep -nE 'function audit_guard|SESSION|header|role|username|exit|redirect' "$HTML/functions/audit.php" | cut -c1-190 | head -40
echo "-- csrf.php struktur"
grep -nE 'function|SESSION|hash_equals' "$HTML/csrf.php" | cut -c1-190 | head -20
echo "-- router_scope rs_getUser/rs_require"
grep -nE 'function rs_|SESSION|role|router' "$HTML/functions/router_scope.php" | cut -c1-190 | head -40
echo "-- pppoe deV2 nama+comment+masa"
cat > /tmp/a49-pp2.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
$r = $conn->query("SELECT name, comment, masa_aktif FROM pppoe ORDER BY name");
while ($x = $r->fetch_assoc()) echo "{$x['name']} | {$x['comment']} | {$x['masa_aktif']}\n";
foreach (['pelanggan','proforma','pemasukan','task','users','qris_effect_outbox','qris_manual_operations','audit_log'] as $t) {
  $r = $conn->query("SELECT COUNT(*) c FROM `$t`");
  echo "$t rows=", $r->fetch_assoc()['c'], "\n";
}
$r = $conn->query("SELECT COUNT(*) c FROM pelanggan WHERE id_pelanggan=999999749");
echo "fixture pel 999999749 ada=", $r->fetch_assoc()['c'], "\n";
PHP
docker cp /tmp/a49-pp2.php deV2:/tmp/a49-pp2.php
docker exec deV2 php /tmp/a49-pp2.php
docker exec deV2 rm -f /tmp/a49-pp2.php
echo "-- outbox pending hitungan status saja"
cat > /tmp/a49-ob.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
$r = $conn->query("SELECT source,kind,status,COUNT(*) c FROM qris_effect_outbox GROUP BY source,kind,status");
while ($x = $r->fetch_assoc()) echo "{$x['source']} {$x['kind']} {$x['status']} {$x['c']}\n";
PHP
docker cp /tmp/a49-ob.php deV2:/tmp/a49-ob.php
docker exec deV2 php /tmp/a49-ob.php
docker exec deV2 rm -f /tmp/a49-ob.php
