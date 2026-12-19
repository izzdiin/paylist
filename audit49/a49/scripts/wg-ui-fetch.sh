#!/bin/bash
set -eu
HTML=/usr/local/app/app-warganet-staging/html
mkdir -p /tmp/a49sim
for f in member/login_otp.php member/index.php member/index_promonotif.php member/index_trafik.php; do
  cp "$HTML/$f" "/tmp/a49sim/$(basename "$f")"
  chmod 600 "/tmp/a49sim/$(basename "$f")"
done
docker exec warganet-staging curl -s http://127.0.0.1/member/login_otp.php > /tmp/a49sim/login_otp-render.html
chmod 600 /tmp/a49sim/login_otp-render.html
ls -la /tmp/a49sim | awk '{print $1,$5,$9}'
grep -ciE 'fonnte|tokenwa' /tmp/a49sim/* || true
