#!/bin/bash
# Drive Audit37 P0 deV2 staging — dijalankan di host stbjkt dari
# /tmp/a37-drive/. Memegang flock singlewriter selama uji (cron
# worker/watchdog/alert dilewati/ditunda wrapper).
set -u
cd "$(dirname "$0")"
CTR=deV2
H=/tmp/a37-harness-dev2.php
R=/tmp/a37-runner-dev2.php
FAILED=0
dexec() { docker exec "$CTR" "$@"; }
run_h() { echo "=== $1 ==="; dexec php "$H" "$1"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }

exec 8>/var/lock/paylist-staging-singlewriter.lock
flock -n 8 || { echo "LOCK-BUSY singlewriter"; exit 3; }
echo "lock singlewriter dipegang (inode $(stat -c %i /var/lock/paylist-staging-singlewriter.lock)); cron dilewati selama uji"
echo "=== SHA LIVE A37 ==="
dexec sha256sum /var/www/html/bayarQR/qris_match.php /var/www/html/bayarQR/qris_apply.php /var/www/html/bayarQR/effect_outbox.php /var/www/html/bayarQR/effect_worker.php /var/www/html/bayarQR/alert_worker.php /var/www/html/bayarQR/run_bounded.php
docker cp a37-harness-dev2.php "$CTR:$H"
docker cp a37-runner-dev2.php "$CTR:$R"
dexec php -l "$H"; dexec php -l "$R"

run_h setup
for m in p0-mutate p0-ref p0-deleted p0-namespace p0-genuine-inside p0-genuine-outside p0-rollback; do run_h "$m"; done

echo "=== p0-race (apply bersamaan, barrier) ==="
OUT=$(dexec php "$H" p0-race-prep); echo "$OUT"
LA=$(echo "$OUT" | grep -o 'RACE-LOG-A=[0-9]*' | cut -d= -f2)
PA=$(echo "$OUT" | grep -o 'RACE-PROF-A=[0-9]*' | cut -d= -f2)
LB=$(echo "$OUT" | grep -o 'RACE-LOG-B=[0-9]*' | cut -d= -f2)
PB=$(echo "$OUT" | grep -o 'RACE-PROF-B=[0-9]*' | cut -d= -f2)
AMT=$(echo "$OUT" | grep -o 'RACE-AMOUNT=[0-9]*' | cut -d= -f2)
BARRIER=$(python3 -c 'import time; print(time.time()+3)')
dexec php "$R" apply "$LA" "$BARRIER" > /tmp/a37-race-a.log 2>&1 &
dexec php "$R" apply "$LB" "$BARRIER" > /tmp/a37-race-b.log 2>&1 &
wait
cat /tmp/a37-race-a.log /tmp/a37-race-b.log
echo "=== p0-race-check ==="
dexec php "$H" p0-race-check "$LA" "$PA" "$LB" "$PB" "$AMT" || FAILED=1

echo "=== p0-matchrace (match+apply bersamaan, barrier) ==="
OUT=$(dexec php "$H" p0-matchrace-prep); echo "$OUT"
LA=$(echo "$OUT" | grep -o 'MRACE-LOG-A=[0-9]*' | cut -d= -f2)
PA=$(echo "$OUT" | grep -o 'MRACE-PROF-A=[0-9]*' | cut -d= -f2)
LB=$(echo "$OUT" | grep -o 'MRACE-LOG-B=[0-9]*' | cut -d= -f2)
PB=$(echo "$OUT" | grep -o 'MRACE-PROF-B=[0-9]*' | cut -d= -f2)
AMT=$(echo "$OUT" | grep -o 'MRACE-AMOUNT=[0-9]*' | cut -d= -f2)
BARRIER=$(python3 -c 'import time; print(time.time()+3)')
dexec php "$R" matchapply "$LA" "$BARRIER" > /tmp/a37-mrace-a.log 2>&1 &
dexec php "$R" matchapply "$LB" "$BARRIER" > /tmp/a37-mrace-b.log 2>&1 &
wait
cat /tmp/a37-mrace-a.log /tmp/a37-mrace-b.log
echo "=== p0-matchrace-check ==="
dexec php "$H" p0-matchrace-check "$LA" "$PA" "$LB" "$PB" "$AMT" || FAILED=1


echo "=== p0-matchrace1 (match+apply bersamaan, 1 invoice, barrier) ==="
OUT=$(dexec php "$H" p0-matchrace1-prep); echo "$OUT"
LA=$(echo "$OUT" | grep -o 'MR1-LOG-A=[0-9]*' | cut -d= -f2)
PA=$(echo "$OUT" | grep -o 'MR1-PROF=[0-9]*' | cut -d= -f2)
LB=$(echo "$OUT" | grep -o 'MR1-LOG-B=[0-9]*' | cut -d= -f2)
AMT=$(echo "$OUT" | grep -o 'MR1-AMOUNT=[0-9]*' | cut -d= -f2)
BARRIER=$(python3 -c 'import time; print(time.time()+3)')
dexec php "$R" matchapply "$LA" "$BARRIER" > /tmp/a37-mr1-a.log 2>&1 &
dexec php "$R" matchapply "$LB" "$BARRIER" > /tmp/a37-mr1-b.log 2>&1 &
wait
cat /tmp/a37-mr1-a.log /tmp/a37-mr1-b.log
echo "=== p0-matchrace1-check ==="
dexec php "$H" p0-matchrace1-check "$LA" "$PA" "$LB" "$AMT" || FAILED=1

run_h cleanup
echo "=== STATE AKHIR ==="
dexec php "$H" state || true
dexec rm -f "$H" "$R"
rm -f /tmp/a37-race-a.log /tmp/a37-race-b.log /tmp/a37-mrace-a.log /tmp/a37-mrace-b.log
[ $FAILED -eq 0 ] && echo "DRIVE-A37-P0-DEV2: SEMUA LULUS" || echo "DRIVE-A37-P0-DEV2: ADA YANG GAGAL"
exit $FAILED
