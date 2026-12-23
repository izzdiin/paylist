#!/bin/bash
# Drive A37 P0 warganet staging (host laptopgrt2). Lock bersama dipegang
# selama fase fixture (cron dilewati). HTTP manual-release lewat jalur
# autentikasi staging sungguhan: login.php -> sesi -> payment/index.php
# (CSRF) -> paylist_rematch.php action=manual-release.
set -u
cd "$(dirname "$0")"
CTR=warganet-staging
H=/tmp/a37-harness-wg.php
FAILED=0
dexec() { docker exec "$CTR" "$@"; }
run_h() { echo "=== $* ==="; dexec php "$H" "$@"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }
cksh() { if [ "$2" = "1" ]; then echo "PASS $1"; else echo "FAIL $1"; FAILED=1; fi; }

exec 8>/var/lock/paylist-staging-singlewriter.lock
flock -w 120 8 || { echo "LOCK-BUSY"; exit 3; }
echo "lock bersama dipegang inode=$(stat -c %i /var/lock/paylist-staging-singlewriter.lock)"
docker cp a37-harness-wg.php "$CTR:$H"
docker cp a37-apply-runner.php "$CTR:/tmp/a37-apply-runner.php"
dexec php -l "$H" && dexec php -l /tmp/a37-apply-runner.php
echo "=== SHA LIVE ==="
dexec sha256sum /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php /var/www/html/paylist/paylist_rematch.php /var/www/html/payment/index.php /var/www/html/paylist/effect_outbox.php /var/www/html/paylist/worker_supervisor.php
run_h setup
# (1) race barrier dua apply bersamaan
OUT=$(run_h p0-race-prep); echo "$OUT"
LOG1=$(echo "$OUT" | sed -n 's/.*RACE-LOG1=\([0-9]*\).*/\1/p')
LOG2=$(echo "$OUT" | sed -n 's/.*RACE-LOG2=\([0-9]*\).*/\1/p')
dexec rm -f /tmp/a37-barrier
dexec php /tmp/a37-apply-runner.php "$LOG1" > /tmp/a37-race1.log 2>&1 &
P1=$!
dexec php /tmp/a37-apply-runner.php "$LOG2" > /tmp/a37-race2.log 2>&1 &
P2=$!
sleep 2
dexec touch /tmp/a37-barrier
wait $P1; wait $P2
cat /tmp/a37-race1.log /tmp/a37-race2.log
run_h p0-race-check "$LOG1" "$LOG2"
run_h p0-variants
run_h p0-retention
run_h p0-namespace
run_h p0-legit
# (7) manual-release HTTP terautentikasi sungguhan
OUT=$(run_h p0-manual-prep); echo "$OUT"
MLOG2=$(echo "$OUT" | sed -n 's/.*MAN-LOG2=\([0-9]*\).*/\1/p')
MPAY2=$(echo "$OUT" | sed -n 's/.*MAN-PAY2=\([0-9]*\).*/\1/p')
MLOG3=$(echo "$OUT" | sed -n 's/.*MAN-LOG3=\([0-9]*\).*/\1/p')
MPAY3=$(echo "$OUT" | sed -n 's/.*MAN-PAY3=\([0-9]*\).*/\1/p')
JAR=/tmp/a37-cookies.txt; rm -f "$JAR"
echo "=== HTTP login a37-admin (fixture staging) ==="
CODE=$(curl -s -o /tmp/a37-login.html -w '%{http_code}' -c "$JAR" -b "$JAR" \
  --data-urlencode "login=1" --data-urlencode "username=a37-admin" \
  --data-urlencode "password=A37-Admin-Staging-2026!" http://127.0.0.1:3110/login.php)
echo "login http=$CODE (302=berhasil redirect)"
cksh "http login redirect 302" "$([ "$CODE" = 302 ] && echo 1 || echo 0)"
curl -s -b "$JAR" http://127.0.0.1:3110/payment/index.php -o /tmp/a37-payment-index.html
CSRF=$(sed -n "s/.*PAYLIST_CSRF = '\([a-f0-9]*\)'.*/\1/p" /tmp/a37-payment-index.html | head -1)
echo "csrf=${CSRF:0:8}... tombol-lepas-manual=$(grep -c 'Lepas manual' /tmp/a37-payment-index.html)"
cksh "http payment/index memuat CSRF + tombol Lepas manual" "$([ -n "$CSRF" ] && grep -q 'Lepas manual' /tmp/a37-payment-index.html && echo 1 || echo 0)"
echo "=== HTTP manual-release log=$MLOG2 payment=$MPAY2 ==="
RESP=$(curl -s -b "$JAR" --data-urlencode "action=manual-release" --data-urlencode "log_id=$MLOG2" \
  --data-urlencode "payment_id=$MPAY2" --data-urlencode "bukti=BUKTI-A37-MANUAL-HTTP-003" \
  --data-urlencode "provider=gopay" --data-urlencode "csrf_token=$CSRF" \
  http://127.0.0.1:3110/paylist/paylist_rematch.php)
echo "respons: $RESP"
cksh "http manual-release ok+applied" "$(echo "$RESP" | grep -q '"applied":true' && echo 1 || echo 0)"
echo "=== HTTP rematch sesudah lunas (harus tidak ganda) ==="
RESP2=$(curl -s -b "$JAR" --data-urlencode "action=rematch" --data-urlencode "log_id=$MLOG2" \
  --data-urlencode "csrf_token=$CSRF" http://127.0.0.1:3110/paylist/paylist_rematch.php)
echo "respons: $RESP2"
cksh "http rematch sesudah lunas applied=false" "$(echo "$RESP2" | grep -q '"applied":false' && echo 1 || echo 0)"
echo "=== HTTP bukti sama untuk log lain (harus ditolak) ==="
RESP3=$(curl -s -b "$JAR" --data-urlencode "action=manual-release" --data-urlencode "log_id=$MLOG3" \
  --data-urlencode "payment_id=$MPAY3" --data-urlencode "bukti=BUKTI-A37-MANUAL-HTTP-003" \
  --data-urlencode "provider=gopay" --data-urlencode "csrf_token=$CSRF" \
  http://127.0.0.1:3110/paylist/paylist_rematch.php)
echo "respons: $RESP3"
cksh "http bukti pakai-ulang ditolak" "$(echo "$RESP3" | grep -q '"applied":true' && echo 0 || echo 1)"
echo "=== HTTP tanpa sesi (harus 401) ==="
CODE401=$(curl -s -o /dev/null -w '%{http_code}' --data-urlencode "action=manual-release" \
  --data-urlencode "log_id=$MLOG3" --data-urlencode "payment_id=$MPAY3" \
  --data-urlencode "bukti=X" --data-urlencode "csrf_token=x" \
  http://127.0.0.1:3110/paylist/paylist_rematch.php)
echo "tanpa-sesi http=$CODE401"
cksh "http tanpa sesi 401" "$([ "$CODE401" = 401 ] && echo 1 || echo 0)"
run_h p0-manual-check "$MLOG2" "$MPAY2"
run_h p2-scan
run_h state
flock -u 8; exec 8>&-
echo "lock dilepas"
[ $FAILED -eq 0 ] && echo "DRIVE-A37-P0: SEMUA LULUS" || echo "DRIVE-A37-P0: ADA YANG GAGAL"
exit $FAILED
