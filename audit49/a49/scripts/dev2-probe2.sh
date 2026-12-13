#!/bin/bash
set -u
HTML=/usr/local/app/deV2/html
echo "-- otp_auth kepala + send"
sed -n '1,14p;81,110p' "$HTML/member/otp_auth.php" | cut -c1-190
echo "-- login.php cabang kirim gagal struktur 120-170"
sed -n '120,170p' "$HTML/member/login.php" | grep -nE 'if|else|sent|pending|pesan|audit|record' | cut -c1-190
echo "-- finance/in efek sesudah settle 380-560 kata kunci"
sed -n '380,560p' "$HTML/finance/in.php" | grep -nE 'curl_|WA_|kontak_|outbox|INSERT|UPDATE|email|report|mikrotik|provision|return|success' | cut -c1-190 | head -60
echo "-- servicechange deV2 kata kunci kirim"
grep -nE 'curl_|WA_|http|fonnte|token' "$HTML/task/servicechange.php" | cut -c1-160 || echo "(tidak ada panggilan keluar)"
echo "-- kolom tabel deV2 (nama saja)"
cat > /tmp/a49-dev2-cols.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
foreach (['users','pelanggan','proforma','pemasukan','task','pppoe','otp','report','router','qris_manual_operations','qris_effect_outbox','audit_log','qris_notif_log'] as $t) {
  $r = $conn->query("SHOW COLUMNS FROM `$t`");
  if (!$r) { echo "$t: ERR\n"; continue; }
  $c = []; while ($x = $r->fetch_assoc()) $c[] = $x['Field'];
  echo "$t cols: ", implode(',', $c), "\n";
}
$r = $conn->query("SELECT id,match_status,applied_at FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id");
while ($x = $r->fetch_assoc()) echo "qris_log {$x['id']} {$x['match_status']} applied_at=", var_export($x['applied_at'], true), "\n";
PHP
docker cp /tmp/a49-dev2-cols.php deV2:/tmp/a49-dev2-cols.php
docker exec deV2 php /tmp/a49-dev2-cols.php
docker exec deV2 rm -f /tmp/a49-dev2-cols.php
echo "-- HTTP lokal deV2"
for p in /cust/in.php /task/servicechange.php /member/login.php /finance/in.php; do
  code=$(docker exec deV2 curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1$p")
  echo "$code $p"
done
docker exec deV2 php -v | head -1
