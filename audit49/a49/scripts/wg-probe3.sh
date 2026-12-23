#!/bin/bash
set -u
HTML=/usr/local/app/app-warganet-staging/html
echo "-- pemilik/mode htaccess + direktori"
stat -c '%a %U:%G %n' "$HTML/.htaccess" "$HTML" "$HTML/cron" "$HTML/cust" "$HTML/member" 2>/dev/null
find "$HTML" -maxdepth 2 -name '.htaccess' -exec stat -c '%a %U:%G %n' {} \; 2>/dev/null
echo "-- direktif htaccess (kata kunci saja)"
for f in $(find "$HTML" -maxdepth 2 -name '.htaccess' 2>/dev/null); do
  echo "== ${f#$HTML/}"
  grep -E '^[[:space:]]*(Require|Deny|Allow|Files|FilesMatch|Directory|Rewrite|SetEnv|Options)' "$f" | sed -E 's/SetEnv.*/SetEnv [NAMA DIREDAKSI]/' | head -20
done
echo "-- apache error log ekor (tanpa isi berkas)"
docker exec warganet-staging sh -c 'tail -5 /var/log/apache2/error.log 2>/dev/null || tail -5 /var/log/apache2/*error* 2>/dev/null' | cut -c1-220
echo "-- Tripay.php referensi kunci (baris kode, string panjang dipotong)"
grep -nE 'paymentGW|api_PKey|apiKey|private|merchant|callback\.php|function handle|tabel_trans|field_status' "$HTML/payment/Tripay.php" | cut -c1-200 | head -40
echo "-- callback.php ada?"
ls -la "$HTML/payment/" | awk '{print $1,$5,$9}'
grep -nE 'Tripay|handleCallback|callback' "$HTML/payment/callback.php" 2>/dev/null | cut -c1-200 | head -20
echo "-- struktur nilai paymentGW (kunci JSON saja, tanpa nilai)"
cat > /tmp/a49-gw.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
$r = $conn->query("SELECT * FROM paymentGW LIMIT 1");
$row = $r->fetch_assoc();
foreach ($row as $k => $v) {
  $j = json_decode((string)$v, true);
  if (is_array($j)) echo "$k: JSON keys=", implode(',', array_keys($j)), "\n";
  else echo "$k: non-JSON len=", strlen((string)$v), "\n";
}
PHP
docker cp /tmp/a49-gw.php warganet-staging:/tmp/a49-gw.php
docker exec warganet-staging php /tmp/a49-gw.php
docker exec warganet-staging rm -f /tmp/a49-gw.php
