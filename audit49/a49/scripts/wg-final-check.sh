#!/bin/bash
set -u
HTML=/usr/local/app/app-warganet-staging/html
date '+%F %T %Z'
stat -c 'htaccess mode %a' "$HTML/.htaccess"
grep -oE 'SetEnv [A-Z0-9_]+' "$HTML/.htaccess" || echo "SetEnv: tidak ada"
echo "grep webroot cocok pola: $(grep -rliE 'fonnte|tokenwa' "$HTML" 2>/dev/null | wc -l) berkas"
for p in / /member/login_otp.php /cust/in.php /finance/in.php /cron/wa_isolir.php; do
  echo "$(docker exec warganet-staging curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1$p") $p"
done
cat > /tmp/a49-fin.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
$r = $conn->query("SELECT COUNT(*) c FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL");
echo "918/919/920 logged+NULL: ", $r->fetch_assoc()['c'], "/3\n";
$r = $conn->query("SELECT COUNT(*) c FROM pelanggan WHERE no_hp IN ('6289900000491','6289900000492')");
echo "fixture pelanggan sisa: ", $r->fetch_assoc()['c'], "\n";
PHP
docker cp /tmp/a49-fin.php warganet-staging:/tmp/a49-fin.php
docker exec warganet-staging php /tmp/a49-fin.php
docker exec warganet-staging rm -f /tmp/a49-fin.php
docker exec warganet-staging sh -c 'ls /tmp/a49-* 2>/dev/null | wc -l'
