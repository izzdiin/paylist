#!/bin/bash
set -u
HTML=/usr/local/app/app-warganet-staging/html
echo "-- handle callback baris 68-110 (potong 190)"
sed -n '68,110p' "$HTML/payment/Tripay.php" | cut -c1-190
echo "-- callback.php utuh (potong 190)"
cat "$HTML/payment/callback.php" | cut -c1-190
echo "-- file sesi di container (nama+mode+pemilik saja)"
docker exec warganet-staging sh -c 'ls -la /tmp/ | grep -E "sess_|a49" | head -20; ls -ld /var/lib/php/sessions 2>/dev/null; ls /var/lib/php/sessions 2>/dev/null | head -5'
