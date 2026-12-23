#!/bin/bash
set -u
HTML=/usr/local/app/app-warganet-staging/html
sed -n '140,200p' "$HTML/payment/Tripay.php" | grep -nE 'if|else|namaMitra|query\(|return|success' | cut -c1-180
echo "-- eksekusi queryPAID"
grep -n 'queryPAID' "$HTML/payment/Tripay.php" | cut -c1-180
echo "-- pppoe layanan fixture"
cat > /tmp/a49-pp.php <<'PHP'
<?php
require '/var/www/html/db_config.php';
$r = $conn->query("SELECT name, comment, masa_aktif FROM pppoe ORDER BY name");
while ($x = $r->fetch_assoc()) echo "{$x['name']} | comment={$x['comment']} | masa={$x['masa_aktif']}\n";
PHP
docker cp /tmp/a49-pp.php warganet-staging:/tmp/a49-pp.php
docker exec warganet-staging php /tmp/a49-pp.php
docker exec warganet-staging rm -f /tmp/a49-pp.php
