#!/bin/bash
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
exec 8>"$LOCK"; flock -w 120 8 || { echo LOCK-BUSY; exit 3; }
docker cp harness-dev2.php deV2:/tmp/a39-harness-dev2.php
docker cp runner-dev2.php deV2:/tmp/a39-runner-dev2.php
docker exec deV2 php -l /tmp/a39-harness-dev2.php && docker exec deV2 php -l /tmp/a39-runner-dev2.php
run(){ echo "=== $* ==="; docker exec deV2 php /tmp/a39-harness-dev2.php "$@"; echo "rc=$?"; }
run state
run setup
run auth
run window
run explain
echo "=== HTTP stub/405/401 ==="
for spec in "GET /finance/in.php?id=999999870 405" "GET /cust/in.php?idPelanggan=999999870 410" "GET /finance/status.php 410"; do
  set -- $spec; code=$(curl -s -o /tmp/a39-http.out -w '%{http_code}' --max-time 10 "http://127.0.0.1:4600$2"); echo "$1 $2 => $code (harap $3) $(cat /tmp/a39-http.out)"
done
code=$(curl -s -o /tmp/a39-http.out -w '%{http_code}' --max-time 10 -X POST -d 'id=999999870' http://127.0.0.1:4600/finance/in.php); echo "POST /finance/in.php tanpa sesi => $code (harap 401) $(cat /tmp/a39-http.out)"
run cleanup
run state
docker exec deV2 rm -f /tmp/a39-harness-dev2.php /tmp/a39-runner-dev2.php
flock -u 8; exec 8>&-
echo "DRIVE-DEV2-SELESAI"
