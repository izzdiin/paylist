#!/bin/bash
# Drive Audit42-A deV2 staging — jalan di HOST stbjkt.
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
CTR=deV2
FAIL=0
run_h() { echo "=== harness $* ==="; docker exec $CTR php /tmp/a42-harness-dev2.php "$@"; rc=$?; echo "rc=$rc"; [ $rc -ne 0 ] && FAIL=1; }
case "${1:-}" in
test)
  touch "$INTENT"
  exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
  for i in $(seq 1 30); do
    if [ ! -f /var/lock/paylist-staging-fence.host ] && docker exec $CTR php /var/www/html/bayarQR/paylist_fence.php status >/dev/null 2>&1; then break; fi
    sleep 2
  done
  echo "LOCK-OK singlewriter, fence absen, cron dilewati"
  docker cp harness-dev2.php $CTR:/tmp/a42-harness-dev2.php
  docker cp runner-dev2.php $CTR:/tmp/a42-runner-dev2.php
  docker exec $CTR chmod 644 /tmp/a42-harness-dev2.php /tmp/a42-runner-dev2.php
  docker exec -u www-data $CTR php -l /tmp/a42-harness-dev2.php || FAIL=1
  docker exec -u www-data $CTR php -l /tmp/a42-runner-dev2.php || FAIL=1
  run_h state
  run_h setup
  run_h operation
  echo "=== grep scope akun ==="
  docker exec $CTR grep -n "qris_spent_account" /var/www/html/finance/in.php
  run_h cleanup
  run_h state
  docker exec $CTR rm -f /tmp/a42-harness-dev2.php /tmp/a42-runner-dev2.php /tmp/a42-nonfixture-dev2.json
  flock -u 8; exec 8>&-; rm -f "$INTENT"; echo "LOCK-LEPAS"
  echo "DRIVE-DEV2-SELESAI fail=$FAIL"; exit $FAIL;;
state)
  docker cp harness-dev2.php $CTR:/tmp/a42-harness-dev2.php
  docker exec $CTR chmod 644 /tmp/a42-harness-dev2.php
  docker exec $CTR php /tmp/a42-harness-dev2.php state
  docker exec $CTR php /var/www/html/bayarQR/paylist_fence.php status; echo fence_rc=$?
  ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
  docker exec $CTR sha256sum /var/www/html/finance/in.php
  ;;
*) echo "pakai: $0 test|state"; exit 2;;
esac
