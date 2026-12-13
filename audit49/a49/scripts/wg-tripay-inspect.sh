#!/bin/bash
set -u
HTML=/usr/local/app/app-warganet-staging/html
echo "-- Tripay PAID branch: kata kunci efek samping (nomor baris saja + potong)"
sed -n '68,400p' "$HTML/payment/Tripay.php" | grep -nE 'curl_|router|Router|connect|sleep|UPDATE|INSERT|DELETE|masa_aktif|poin|saldo|mitra|require|echo|return|json_encode|status.*SUCCESS|duplicate' | cut -c1-190 | head -80
echo "-- konstruktor Tripay baris 18-50 (potong)"
sed -n '18,50p' "$HTML/payment/Tripay.php" | cut -c1-190
