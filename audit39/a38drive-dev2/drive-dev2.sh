#!/bin/bash
# Drive Audit38 deV2 di host stbjkt, flock singlewriter dipegang drive.
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
exec 8>"$LOCK"; flock -w 120 8 || { echo LOCK-BUSY; exit 3; }
docker cp harness-dev2.php deV2:/tmp/a38-harness-dev2.php
docker cp runner-dev2.php deV2:/tmp/a38-runner-dev2.php
docker exec deV2 php -l /tmp/a38-harness-dev2.php && docker exec deV2 php -l /tmp/a38-runner-dev2.php
run(){ echo "=== $* ==="; docker exec deV2 php /tmp/a38-harness-dev2.php "$@"; echo "rc=$?"; }
run state
run setup
run inspect
run rollback
run ref
OUT=$(docker exec deV2 php /tmp/a38-harness-dev2.php manual-prep); echo "$OUT"
PA=$(echo "$OUT"|sed -n 's/.*MN-PROF-A=\([0-9]*\).*/\1/p'); PB=$(echo "$OUT"|sed -n 's/.*MN-PROF-B=\([0-9]*\).*/\1/p'); AMT=$(echo "$OUT"|sed -n 's/.*MN-AMOUNT=\([0-9]*\).*/\1/p'); PEL=$(echo "$OUT"|sed -n 's/.*MN-PEL=\([0-9]*\).*/\1/p')
echo "=== finance manual nyata ==="
docker exec deV2 php /tmp/a38-runner-dev2.php finance 0 "$PEL" 450000; echo "rc=$?"
run manual-check "$PA" "$PB" "$AMT"
run manual-ledger
OUT=$(docker exec deV2 php /tmp/a38-harness-dev2.php manual-kodenull-prep); echo "$OUT"
PA=$(echo "$OUT"|sed -n 's/.*KN-PROF-A=\([0-9]*\).*/\1/p'); PB=$(echo "$OUT"|sed -n 's/.*KN-PROF-B=\([0-9]*\).*/\1/p'); AMT=$(echo "$OUT"|sed -n 's/.*KN-AMOUNT=\([0-9]*\).*/\1/p'); PEL=$(echo "$OUT"|sed -n 's/.*KN-PEL=\([0-9]*\).*/\1/p')
echo "=== finance manual kode-null ==="
docker exec deV2 php /tmp/a38-runner-dev2.php finance 0 "$PEL" 490000; echo "rc=$?"
run manual-kodenull-check "$PA" "$PB" "$AMT"
OUT=$(docker exec deV2 php /tmp/a38-harness-dev2.php race-prep); echo "$OUT"
PA=$(echo "$OUT"|sed -n 's/.*RC-PROF-A=\([0-9]*\).*/\1/p'); PB=$(echo "$OUT"|sed -n 's/.*RC-PROF-B=\([0-9]*\).*/\1/p'); LOG=$(echo "$OUT"|sed -n 's/.*RC-LOG=\([0-9]*\).*/\1/p'); AMT=$(echo "$OUT"|sed -n 's/.*RC-AMOUNT=\([0-9]*\).*/\1/p'); PEL=$(echo "$OUT"|sed -n 's/.*RC-PEL=\([0-9]*\).*/\1/p')
EPOCH=$(python3 -c 'import time;print(time.time()+3)')
echo "=== lomba manual finance vs auto apply epoch=$EPOCH ==="
docker exec deV2 php /tmp/a38-runner-dev2.php finance "$EPOCH" "$PEL" 510000 > /tmp/a38-race-finance.log 2>&1 &
docker exec deV2 php /tmp/a38-runner-dev2.php apply "$EPOCH" "$LOG" > /tmp/a38-race-apply.log 2>&1 &
wait
cat /tmp/a38-race-finance.log; cat /tmp/a38-race-apply.log
run race-check "$PA" "$PB" "$LOG" "$AMT"
run cleanup
run state
docker exec deV2 rm -f /tmp/a38-harness-dev2.php /tmp/a38-runner-dev2.php
flock -u 8; exec 8>&-
echo "DRIVE-DEV2-SELESAI"
