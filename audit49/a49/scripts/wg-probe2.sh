#!/bin/bash
set -u
HTML=/usr/local/app/app-warganet-staging/html
echo "-- host/container"
hostname; date '+%F %T %Z'
docker ps --format '{{.Names}} {{.Status}} {{.Ports}}' | grep -E 'warganet|wa-' || true
echo "-- berkas endpoint (ada/tidak + mode)"
for f in cron/wa_isolir.php cron/wa-paid.php cron/wa-unpaid.php cron/status-fonnte.php cust/save.php finance/bill_wa.php "finance/bill_addproforma+wa.php" hotspot-review.rsc task/servicechange.php member/login_otp.php payment/Tripay.php member/index.php member/index_promonotif.php member/index_trafik.php paylist/effect_outbox.php cust/in.php finance/in.php .htaccess; do
  if [ -e "$HTML/$f" ]; then stat -c '%a %s %n' "$HTML/$f"; else echo "ABSENT $f"; fi
done
echo "-- htaccess baris SetEnv (nama saja)"
grep -oE 'SetEnv [A-Z0-9_]+' "$HTML/.htaccess" 2>/dev/null || echo "(tidak ada SetEnv)"
echo "-- grep nama berkas saja di webroot (hitungan)"
grep -rliE 'fonnte|tokenwa' "$HTML" 2>/dev/null | sed "s#$HTML/##" | sort > /tmp/a49-grep-names.txt
echo "jumlah=$(wc -l < /tmp/a49-grep-names.txt)"; cat /tmp/a49-grep-names.txt
echo "-- backup audit49 luar webroot (nama+mode+ukuran)"
BK=/usr/local/app/app-warganet-staging/backup-audit49-20261213
stat -c '%a %n' "$BK" 2>/dev/null || echo "ABSENT $BK"
ls -la "$BK" 2>/dev/null | awk '{print $1, $5, $9}'
echo "-- php + session"
docker exec warganet-staging php -v | head -1
docker exec warganet-staging php -r 'echo "session.save_path=",ini_get("session.save_path"),"\n";'
echo "-- kolom tabel kunci (nama kolom saja) + 918-920 + hitungan fixture sisa"
cat > /tmp/a49-cols.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
foreach (['paymentGW','payment','pelanggan','task','report','otp','pemasukan','proforma','pppoe'] as $t) {
  $r = $conn->query("SHOW COLUMNS FROM `$t`");
  if (!$r) { echo "$t: ERR\n"; continue; }
  $c = []; while ($x = $r->fetch_assoc()) $c[] = $x['Field'];
  echo "$t cols: ", implode(',', $c), "\n";
  $r = $conn->query("SELECT COUNT(*) c FROM `$t`");
  echo "$t rows: ", $r->fetch_assoc()['c'], "\n";
}
$r = $conn->query("SELECT id,match_status,applied_at FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");
while ($x = $r->fetch_assoc()) echo "paylist {$x['id']} {$x['match_status']} applied_at=", var_export($x['applied_at'], true), "\n";
$r = $conn->query("SELECT COUNT(*) c FROM pelanggan WHERE no_hp IN ('6289900000491','6289900000492')");
echo "fixture pelanggan sisa: ", $r->fetch_assoc()['c'], "\n";
PHP
docker cp /tmp/a49-cols.php warganet-staging:/tmp/a49-cols.php
docker exec warganet-staging php /tmp/a49-cols.php
docker exec warganet-staging rm -f /tmp/a49-cols.php
echo "-- HTTP lokal staging endpoint terhapus (kode saja)"
for p in /cron/wa_isolir.php /cron/wa-paid.php /cron/wa-unpaid.php /cron/status-fonnte.php /cust/save.php /finance/bill_wa.php "/finance/bill_addproforma+wa.php" /hotspot-review.rsc /cust/in.php /finance/in.php /member/login_otp.php; do
  code=$(docker exec warganet-staging curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1$p")
  echo "$code $p"
done
