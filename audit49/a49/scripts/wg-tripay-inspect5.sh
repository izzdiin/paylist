#!/bin/bash
set -u
HTML=/usr/local/app/app-warganet-staging/html
sed -n '1,17p' "$HTML/payment/Tripay.php" | cut -c1-160
echo "-- apache error log Tripay/callback ekor"
docker logs warganet-staging --tail 60 2>&1 | grep -iE 'tripay|callback|fatal|warning' | cut -c1-240 | tail -20
