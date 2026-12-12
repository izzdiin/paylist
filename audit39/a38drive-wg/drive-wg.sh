#!/bin/bash
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
exec 8>"$LOCK"; flock -w 120 8 || { echo LOCK-BUSY; exit 3; }
docker cp harness-wg.php warganet-staging:/tmp/a38-harness-wg.php
docker cp runner-wg.php warganet-staging:/tmp/a38-runner-wg.php
docker exec warganet-staging php -l /tmp/a38-harness-wg.php && docker exec warganet-staging php -l /tmp/a38-runner-wg.php
run(){ echo "=== $* ==="; docker exec warganet-staging php /tmp/a38-harness-wg.php "$@"; echo "rc=$?"; }
run state
run setup
run inspect
run rollback
run ref
run history51
OUT=$(docker exec warganet-staging php /tmp/a38-harness-wg.php race-prep); echo "$OUT"
PAY=$(echo "$OUT"|sed -n 's/.*RC-PAY=\([0-9]*\).*/\1/p'); LOG=$(echo "$OUT"|sed -n 's/.*RC-LOG=\([0-9]*\).*/\1/p'); AMT=$(echo "$OUT"|sed -n 's/.*RC-AMOUNT=\([0-9]*\).*/\1/p')
EPOCH=$(python3 -c 'import time;print(time.time()+3)')
echo "=== lomba manual-release vs auto rematch epoch=$EPOCH ==="
docker exec warganet-staging php /tmp/a38-runner-wg.php manual "$EPOCH" "$LOG" "$PAY" > /tmp/a38-race-manual.log 2>&1 &
docker exec warganet-staging php /tmp/a38-runner-wg.php auto "$EPOCH" "$LOG" > /tmp/a38-race-auto.log 2>&1 &
wait
cat /tmp/a38-race-manual.log; cat /tmp/a38-race-auto.log
run race-check "$PAY" "$LOG" "$AMT"
run authz
echo "=== authz HTTP tanpa sesi (harap 401) ==="
curl -s -w '\nHTTP=%{http_code}\n' --max-time 10 -X POST -d 'log_id=1&action=manual-release&payment_id=1&bukti=x' http://127.0.0.1:3110/paylist/paylist_rematch.php
run cleanup
run state
docker exec warganet-staging rm -f /tmp/a38-harness-wg.php /tmp/a38-runner-wg.php
flock -u 8; exec 8>&-
echo "DRIVE-WG-SELESAI"
