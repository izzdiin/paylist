#!/bin/bash
# Drive Audit42-A warganet staging — jalan di HOST laptopgrt2.
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
CTR=warganet-staging
acquire() {
  touch "$INTENT"
  exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
  for i in $(seq 1 30); do
    if [ ! -f /var/lock/paylist-staging-fence.host ] && docker exec $CTR php /var/www/html/paylist/paylist_fence.php status >/dev/null 2>&1; then break; fi
    sleep 2
  done
  echo "LOCK-OK singlewriter, fence absen, cron dilewati"
}
release() { flock -u 8; exec 8>&-; rm -f "$INTENT"; echo "LOCK-LEPAS"; }
FAIL=0
run_h() { echo "=== harness $* ==="; docker exec $CTR php /tmp/a42-harness-wg.php "$@"; rc=$?; echo "rc=$rc"; [ $rc -ne 0 ] && FAIL=1; }
case "${1:-}" in
test)
  acquire
  docker cp harness-wg.php $CTR:/tmp/a42-harness-wg.php
  docker cp runner-wg.php $CTR:/tmp/a42-runner-wg.php
  docker exec $CTR chmod 644 /tmp/a42-harness-wg.php /tmp/a42-runner-wg.php
  docker exec -u www-data $CTR php -l /tmp/a42-harness-wg.php || FAIL=1
  docker exec -u www-data $CTR php -l /tmp/a42-runner-wg.php || FAIL=1
  run_h state
  run_h setup
  run_h quarantine
  run_h operation
  run_h nulllock
  echo "=== HTTP smoke ==="
  code=$(curl -s -o /tmp/a42-http.out -w '%{http_code}' --max-time 10 "http://127.0.0.1:3110/finance/manual_in.php")
  echo "GET /finance/manual_in.php => $code (harap 405) $(head -c 160 /tmp/a42-http.out)"; [ "$code" = "405" ] || FAIL=1
  code=$(curl -sL -o /tmp/a42-http.out -w '%{http_code}' --max-time 10 "http://127.0.0.1:3110/")
  echo "GET / => $code (harap 200)"; [ "$code" = "200" ] || FAIL=1
  echo "=== grep semantik lama ==="
  docker exec $CTR grep -n "UPDATE paylist_legacy_ambiguity" /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php && { echo RELEASE-GLOBAL-MASIH-ADA; FAIL=1; } || echo "tidak ada UPDATE global paylist_legacy_ambiguity"
  docker exec $CTR grep -nE "operation_key = \?|\(account, operation_key" /var/www/html/finance/manual_in.php && { echo OPERATION-RAW-MASIH-ADA; FAIL=1; } || echo "tidak ada lookup/simpan operation_key mentah"
  docker exec $CTR grep -n "paylist_legacy_quarantine_release\|paylist_legacy_fresh_hold" /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php
  run_h cleanup
  run_h state
  docker exec $CTR rm -f /tmp/a42-harness-wg.php /tmp/a42-runner-wg.php /tmp/a42-match.php /tmp/a42-apply.php /tmp/a42-release.php /tmp/a42-holder-manual.php /tmp/a42-holder-auto.php /tmp/a42-nonfixture.json
  release
  echo "DRIVE-WG-SELESAI fail=$FAIL"; exit $FAIL;;
state)
  docker cp harness-wg.php $CTR:/tmp/a42-harness-wg.php
  docker exec $CTR chmod 644 /tmp/a42-harness-wg.php
  docker exec $CTR php /tmp/a42-harness-wg.php state
  docker exec $CTR php /var/www/html/paylist/paylist_fence.php status; echo fence_rc=$?
  ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
  docker exec $CTR sha256sum /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php /var/www/html/finance/manual_in.php
  ;;
*) echo "pakai: $0 test|state"; exit 2;;
esac
