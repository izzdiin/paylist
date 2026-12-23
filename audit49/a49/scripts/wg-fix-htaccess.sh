#!/bin/bash
set -u
HTML=/usr/local/app/app-warganet-staging/html
BK=/usr/local/app/app-warganet-staging/backup-audit49-20261213
mkdir -p "$BK"; chmod 700 "$BK"
cp -a "$HTML/.htaccess" "$BK/htaccess-600.bak"; chmod 600 "$BK/htaccess-600.bak"
echo "sebelum: $(stat -c '%a %U:%G' "$HTML/.htaccess")"
chmod 644 "$HTML/.htaccess"
echo "sesudah: $(stat -c '%a %U:%G' "$HTML/.htaccess")"
echo "-- cron/.htaccess direktif (huruf kecil, tanpa nilai rahasia)"
grep -oiE '^[[:space:]]*(require|deny|allow|order|files|filesmatch|options|php_[a-z_]+)' "$HTML/cron/.htaccess" | sort | uniq -c
wc -c "$HTML/cron/.htaccess"
echo "-- HTTP sesudah chmod 644"
for p in / /member/login_otp.php /cron/wa_isolir.php /cron/wa-paid.php /cust/save.php /cust/in.php /finance/in.php /task/servicechange.php; do
  code=$(docker exec warganet-staging curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1$p")
  echo "$code $p"
done
echo "-- tabel tripay: kolom + baris + panjang nilai saja"
cat > /tmp/a49-tr.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
$r = $conn->query("SHOW COLUMNS FROM tripay");
if (!$r) { echo "tripay: ERR\n"; exit; }
$c = []; while ($x = $r->fetch_assoc()) $c[] = $x['Field'];
echo "tripay cols: ", implode(',', $c), "\n";
$r = $conn->query("SELECT * FROM tripay LIMIT 1");
$row = $r ? $r->fetch_assoc() : null;
if ($row) foreach ($row as $k => $v) echo "$k len=", strlen((string)$v), "\n";
$r = $conn->query("SELECT COUNT(*) c FROM tripay");
echo "tripay rows: ", $r->fetch_assoc()['c'], "\n";
PHP
docker cp /tmp/a49-tr.php warganet-staging:/tmp/a49-tr.php
docker exec warganet-staging php /tmp/a49-tr.php
docker exec warganet-staging rm -f /tmp/a49-tr.php
echo "-- callback.php baris kode (string panjang dipotong)"
grep -nE 'SELECT|FROM|private|api|Tripay|callback|header' "$HTML/payment/callback.php" | cut -c1-180
echo "-- session save path CLI vs Apache ini"
docker exec warganet-staging php -i | grep -E '^session.save_path|^Loaded Configuration'
docker exec warganet-staging sh -c 'ls /usr/local/etc/php/conf.d/ 2>/dev/null; grep -Rhs "session.save_path" /usr/local/etc/php/ /etc/php* 2>/dev/null | head -5'
