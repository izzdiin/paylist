#!/bin/bash
# Drive Audit40 warganet staging poin 1/2/4 — jalan di HOST laptopgrt2.
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
touch "$INTENT"
exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
for i in $(seq 1 30); do
  if [ ! -f /var/lock/paylist-staging-fence.host ] && docker exec warganet-staging php /var/www/html/paylist/paylist_fence.php status >/dev/null 2>&1; then break; fi
  sleep 2
done
docker cp harness-wg.php warganet-staging:/tmp/a40-harness-wg.php
docker cp runner-wg.php warganet-staging:/tmp/a40-runner-wg.php
docker exec warganet-staging chmod 644 /tmp/a40-harness-wg.php /tmp/a40-runner-wg.php
docker exec -u www-data warganet-staging php -l /tmp/a40-harness-wg.php
docker exec -u www-data warganet-staging php -l /tmp/a40-runner-wg.php
FAIL=0
run(){ echo "=== $* ==="; docker exec warganet-staging php /tmp/a40-harness-wg.php "$@"; rc=$?; echo "rc=$rc"; [ $rc -ne 0 ] && FAIL=1; }
run state
run setup
run auth
run window
run tanggal
echo "=== HTTP stub lama + rute baru ==="
for spec in "GET /finance/in.php?id=999999840 410" "GET /cust/in.php?idPelanggan=999999840 410" "GET /finance/manual_in.php 405"; do
  set -- $spec; code=$(curl -s -o /tmp/a40-http.out -w '%{http_code}' --max-time 10 "http://127.0.0.1:3110$2"); echo "$1 $2 => $code (harap $3) $(head -c 160 /tmp/a40-http.out)"
  [ "$code" = "$3" ] || FAIL=1
done
code=$(curl -s -o /tmp/a40-http.out -w '%{http_code}' --max-time 10 -X POST -d 'id=999999840&override=1&force=1' "http://127.0.0.1:3110/finance/manual_in.php")
echo "POST /finance/manual_in.php tanpa sesi+override => $code (harap 401) $(head -c 160 /tmp/a40-http.out)"
[ "$code" = "401" ] || FAIL=1
echo "=== grep override jalur manual ==="
docker exec warganet-staging grep -nE "\\\$_POST\[.(override|force|force_manual|bypass_409).\]|\\\$_GET\[.(override|force).\]|\\\$_REQUEST\[.(override|force).\]" /var/www/html/finance/manual_in.php /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php && { echo "OVERRIDE-DIBACA"; FAIL=1; } || echo "tidak ada pembacaan field override/force dari klien"
run cleanup
run state
docker exec warganet-staging rm -f /tmp/a40-harness-wg.php /tmp/a40-runner-wg.php
flock -u 8; exec 8>&-
rm -f "$INTENT"
echo "DRIVE-WG-SELESAI fail=$FAIL"
exit $FAIL
