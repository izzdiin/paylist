#!/bin/bash
set -u
HTML=/usr/local/app/app-warganet-staging/html
echo "-- baris 180-330 struktur (if/else/connect/return saja)"
sed -n '180,330p' "$HTML/payment/Tripay.php" | grep -nE '^\s*(if|else|elseif|\}|\$API|\$host|return|echo)' | cut -c1-170 | head -60
echo "-- nama_mitra kosong cabang baris 108-140 struktur"
sed -n '108,145p' "$HTML/payment/Tripay.php" | grep -nE 'if|else|namaMitra|return' | cut -c1-170
echo "-- RouterosAPI connect timeout default"
grep -nE 'timeout|function connect|fsockopen|stream_socket' "$HTML/payment/routeros_api.class.php" "$HTML/router/routeros_api.class.php" 2>/dev/null | cut -c1-170 | head -20
ls "$HTML/router/" 2>/dev/null | head
