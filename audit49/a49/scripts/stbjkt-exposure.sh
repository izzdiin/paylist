#!/bin/bash
set -u
echo "-- v2New webroot grep nama berkas saja"
grep -rliE 'fonnte|tokenwa' /usr/local/app/v2New/html 2>/dev/null | sed 's#/usr/local/app/v2New/html/##' | sort > /tmp/a49-v2-grep.txt
echo "jumlah=$(wc -l < /tmp/a49-v2-grep.txt)"; cat /tmp/a49-v2-grep.txt
echo "-- deV2 webroot grep nama berkas saja"
grep -rliE 'fonnte|tokenwa' /usr/local/app/deV2/html 2>/dev/null | wc -l
echo "-- direktori backup terkait (mode saja, tanpa isi)"
for d in /usr/local/app/v2New-backups/20261213-audit48-fonnte /usr/local/app/v2New/backup-cutover-20261024 /usr/local/app/deV2/backup-audit45-20261213; do
  if [ -e "$d" ]; then stat -c '%a %U:%G %n' "$d"; ls "$d" | wc -l; else echo "ABSENT $d"; fi
done
echo "-- berkas cocok pola di backup audit48 v2New + deV2 staging (nama+mode saja)"
grep -rliE 'fonnte|tokenwa' /usr/local/app/v2New-backups/20261213-audit48-fonnte 2>/dev/null | while read -r f; do stat -c '%a %n' "$f"; done
echo "deV2 backup dirs cocok pola (hitungan berkas):"
grep -rliE 'fonnte|tokenwa' /usr/local/app/deV2 --exclude-dir=html 2>/dev/null | wc -l
grep -rliE 'fonnte|tokenwa' /usr/local/app/deV2 --exclude-dir=html 2>/dev/null | while read -r f; do stat -c '%a %n' "$f"; done | head -30
echo "-- cron host stbjkt menyebut tokenwa/endpoint lama (hitungan saja)"
for src in /etc/crontab /etc/cron.d /var/spool/cron/crontabs; do
  if [ -e "$src" ]; then echo "$src tokenwa=$(grep -rci 'tokenwa' "$src" 2>/dev/null | awk -F: '{s+=$NF} END {print s+0}')"; fi
done
crontab -l 2>/dev/null | grep -ciE 'tokenwa' || echo "crontab root tokenwa=0/tidak ada"
echo "-- log container v2New/deV2 hitungan pola saja"
docker logs v2New 2>&1 | grep -ciE 'fonnte|tokenwa' || true
echo "-- DB v2New tokenwa: kolom+baris+dependensi skema (tanpa nilai)"
cat > /tmp/a49-tokenwa.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
$db = $conn->query("SELECT DATABASE() d")->fetch_assoc()['d'];
echo "db=$db\n";
$r = $conn->query("SHOW COLUMNS FROM tokenwa");
if (!$r) { echo "tokenwa: tidak ada/err\n"; }
else {
  $c = []; while ($x = $r->fetch_assoc()) $c[] = $x['Field'] . ':' . $x['Type'];
  echo "tokenwa cols: ", implode(',', $c), "\n";
  $r = $conn->query("SELECT COUNT(*) c FROM tokenwa");
  echo "tokenwa rows=", $r->fetch_assoc()['c'], "\n";
  $r = $conn->query("SELECT COUNT(*) c FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='tokenwa'");
  echo "fk_merujuk_tokenwa=", $r->fetch_assoc()['c'], "\n";
  $r = $conn->query("SELECT COUNT(*) c FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() AND VIEW_DEFINITION LIKE '%tokenwa%'");
  echo "views_menyebut_tokenwa=", $r->fetch_assoc()['c'], "\n";
  $r = $conn->query("SELECT COUNT(*) c FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_DEFINITION LIKE '%tokenwa%'");
  echo "routines_menyebut_tokenwa=", $r->fetch_assoc()['c'], "\n";
  $r = $conn->query("SELECT COUNT(*) c FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND ACTION_STATEMENT LIKE '%tokenwa%'");
  echo "triggers_menyebut_tokenwa=", $r->fetch_assoc()['c'], "\n";
  $r = $conn->query("SELECT COUNT(*) c FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE() AND EVENT_DEFINITION LIKE '%tokenwa%'");
  echo "events_menyebut_tokenwa=", $r->fetch_assoc()['c'], "\n";
}
PHP
docker cp /tmp/a49-tokenwa.php v2New:/tmp/a49-tokenwa.php
docker exec v2New php /tmp/a49-tokenwa.php
docker exec v2New rm -f /tmp/a49-tokenwa.php
echo "-- pemanggil eksternal: hit endpoint lama di log akses v2New (hitungan saja)"
docker logs v2New 2>&1 | grep -cE 'regist/grup|send_grup|grup_list' || true
