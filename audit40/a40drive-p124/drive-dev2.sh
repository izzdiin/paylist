#!/bin/bash
# Drive Audit40 deV2 staging poin 2/4 — jalan di HOST stbjkt.
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
touch "$INTENT"
exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
for i in $(seq 1 30); do
  if [ ! -f /var/lock/paylist-staging-fence.host ] && docker exec deV2 php /var/www/html/bayarQR/paylist_fence.php status >/dev/null 2>&1; then break; fi
  sleep 2
done
docker cp harness-dev2.php deV2:/tmp/a40-harness-dev2.php
docker cp runner-dev2.php deV2:/tmp/a40-runner-dev2.php
docker exec deV2 chmod 644 /tmp/a40-harness-dev2.php /tmp/a40-runner-dev2.php
docker exec -u www-data deV2 php -l /tmp/a40-harness-dev2.php
docker exec -u www-data deV2 php -l /tmp/a40-runner-dev2.php
FAIL=0
run(){ echo "=== $* ==="; docker exec deV2 php /tmp/a40-harness-dev2.php "$@"; rc=$?; echo "rc=$rc"; [ $rc -ne 0 ] && FAIL=1; }
run state
run setup
run tanggal
run window
echo "=== HTTP stub lama ==="
for spec in "GET /cust/in.php 410" "GET /finance/status.php 410" "GET /finance/in.php 405"; do
  set -- $spec; code=$(curl -s -o /tmp/a40-http.out -w '%{http_code}' --max-time 10 "http://127.0.0.1:4600$2"); echo "$1 $2 => $code (harap $3) $(head -c 160 /tmp/a40-http.out)"
  [ "$code" = "$3" ] || FAIL=1
done
code=$(curl -s -o /tmp/a40-http.out -w '%{http_code}' --max-time 10 -X POST -d 'id=999999820&override=1&force=1' "http://127.0.0.1:4600/finance/in.php")
echo "POST /finance/in.php tanpa sesi+override => $code (harap 401) $(head -c 160 /tmp/a40-http.out)"
[ "$code" = "401" ] || FAIL=1
echo "=== grep override jalur manual ==="
docker exec deV2 grep -nE "\\\$_POST\[.(override|force|force_manual|bypass_409).\]|\\\$_GET\[.(override|force).\]|\\\$_REQUEST\[.(override|force).\]" /var/www/html/finance/in.php /var/www/html/bayarQR/qris_match.php && { echo "OVERRIDE-DIBACA"; FAIL=1; } || echo "tidak ada pembacaan field override/force dari klien"
run cleanup
run state
docker exec deV2 rm -f /tmp/a40-harness-dev2.php /tmp/a40-runner-dev2.php
flock -u 8; exec 8>&-
rm -f "$INTENT"
echo "DRIVE-DEV2-SELESAI fail=$FAIL"
exit $FAIL
