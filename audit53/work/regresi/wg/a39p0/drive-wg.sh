#!/bin/bash
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
exec 8>"$LOCK"; flock -w 120 8 || { echo LOCK-BUSY; exit 3; }
docker cp harness-wg.php warganet-staging:/tmp/a39-harness-wg.php
docker cp runner-wg.php warganet-staging:/tmp/a39-runner-wg.php
docker cp holder-wg.php warganet-staging:/tmp/a39-holder-wg.php
docker exec warganet-staging php -l /tmp/a39-harness-wg.php && docker exec warganet-staging php -l /tmp/a39-runner-wg.php && docker exec warganet-staging php -l /tmp/a39-holder-wg.php
run(){ echo "=== $* ==="; docker exec warganet-staging php /tmp/a39-harness-wg.php "$@"; echo "rc=$?"; }
run state
run setup
run deadlock
OUT=$(docker exec warganet-staging php /tmp/a39-harness-wg.php race-prep); echo "$OUT"
P1=$(echo "$OUT"|sed -n 's/.*RC-PAY1=\([0-9]*\).*/\1/p'); L1=$(echo "$OUT"|sed -n 's/.*RC-LOG1=\([0-9]*\).*/\1/p')
P2=$(echo "$OUT"|sed -n 's/.*RC-PAY2=\([0-9]*\).*/\1/p'); L2=$(echo "$OUT"|sed -n 's/.*RC-LOG2=\([0-9]*\).*/\1/p')
AMT=$(echo "$OUT"|sed -n 's/.*RC-AMOUNT=\([0-9]*\).*/\1/p')
EPOCH=$(python3 -c 'import time;print(time.time()+3)')
echo "=== lomba apply ref berbeda epoch=$EPOCH ==="
docker exec warganet-staging php /tmp/a39-runner-wg.php apply "$EPOCH" "$L1" > /tmp/a39-race1.log 2>&1 &
docker exec warganet-staging php /tmp/a39-runner-wg.php apply "$EPOCH" "$L2" > /tmp/a39-race2.log 2>&1 &
wait
cat /tmp/a39-race1.log; cat /tmp/a39-race2.log
run race-check "$P1" "$L1" "$P2" "$L2" "$AMT"
echo "=== lomba klaim 8 proses kelahiran kunci pertama ==="
EPOCH=$(python3 -c 'import time;print(time.time()+3)')
for i in 1 2 3 4 5 6 7 8; do docker exec warganet-staging php /tmp/a39-runner-wg.php claim "$EPOCH" > /tmp/a39-claim-$i.log 2>&1 & done
wait
cat /tmp/a39-claim-*.log
echo "MENANG=$(grep -h -c MENANG /tmp/a39-claim-*.log | awk '{s+=$1} END {print s}') KALAH=$(grep -h -c KALAH /tmp/a39-claim-*.log | awk '{s+=$1} END {print s}') DEADLOCK1213=$(grep -h -c 'KALAH 1213' /tmp/a39-claim-*.log | awk '{s+=$1} END {print s}')"
echo "=== HTTP stub ==="
for spec in "GET /finance/in.php?id=999999870 410" "GET /cust/in.php?idPelanggan=999999870 410" "GET /finance/status.php 404"; do
  set -- $spec; code=$(curl -s -o /tmp/a39-http.out -w '%{http_code}' --max-time 10 "http://127.0.0.1:3110$2"); echo "$1 $2 => $code (harap $3) $(head -c 160 /tmp/a39-http.out)"
done
run cleanup
run state
docker exec warganet-staging rm -f /tmp/a39-harness-wg.php /tmp/a39-runner-wg.php /tmp/a39-holder-wg.php
flock -u 8; exec 8>&-
echo "DRIVE-WG-SELESAI"
