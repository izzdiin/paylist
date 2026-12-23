#!/bin/bash
# Drive Audit41 warganet staging — jalan di HOST laptopgrt2.
# Mode: migrate | test | migtest | state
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
run_h() { echo "=== harness $* ==="; docker exec $CTR php /tmp/a41-harness-wg.php "$@"; rc=$?; echo "rc=$rc"; [ $rc -ne 0 ] && FAIL=1; }
# Audit46: flush worker lewat job effect kanonis (env stub WA tidak bisa
# diteruskan ke job nyata — PRL_TEST_ENV stub-only; assertion asal utuh).
STATS_B64=""
flush_job() {
  echo "=== flush job kanonis mt=0 wa=2 email=0 ==="
  local out rc
  . /usr/local/bin/paylist-run-lib.sh || { FAIL=1; return 125; }
  export PRL_CTR=warganet-staging PRL_DIR=/var/www/html/paylist PRL_HTML_SRC=/usr/local/app/app-warganet-staging/html
  export PRL_EXTRA_MOUNT="" PRL_SUPERVISOR=/var/www/html/paylist/worker_supervisor.php
  export PRL_LABEL=effect PRL_HOST_TIMEOUT=58
  out=$(prl_run_job --timeout=50 --grace=5 --label=effect -- effect_worker.php --mt=0 --wa=2 --email=0 2>&1); rc=$?
  echo "$out"; echo "flush job rc=$rc"
  [ $rc -ne 0 ] && FAIL=1
  STATS_B64=$(printf '%s' "$out" | sed -n 's/.*effect_flush \({.*}\) failed_total=.*/\1/p' | tail -n 1 | base64 -w0)
  [ -n "$STATS_B64" ] || STATS_B64=$(printf '{}' | base64 -w0)
}

case "${1:-}" in
migrate)
  acquire
  docker cp migrate-audit41.php $CTR:/tmp/a41-migrate.php
  docker cp migrate-outbox-source-v2.php $CTR:/tmp/a41-migrate-outbox-v2.php
  docker exec $CTR chmod 644 /tmp/a41-migrate.php /tmp/a41-migrate-outbox-v2.php
  docker exec -u www-data $CTR php -l /tmp/a41-migrate.php || FAIL=1
  docker exec -u www-data $CTR php -l /tmp/a41-migrate-outbox-v2.php || FAIL=1
  echo "=== migrasi tabel audit41 ==="
  docker exec $CTR php /tmp/a41-migrate.php || FAIL=1
  echo "=== migrasi outbox live verify-only (sudah termigrasi audit40) ==="
  docker exec $CTR php /tmp/a41-migrate-outbox-v2.php || FAIL=1
  release
  echo "MIGRATE-SELESAI fail=$FAIL"; exit $FAIL;;
migtest)
  acquire
  docker cp harness-wg.php $CTR:/tmp/a41-harness-wg.php
  docker cp migrate-outbox-source-v2.php $CTR:/tmp/a41-migrate-outbox-v2.php
  docker exec $CTR chmod 644 /tmp/a41-harness-wg.php /tmp/a41-migrate-outbox-v2.php
  for crash in after-col after-add after-drop none; do
    echo "=== migtest crash=$crash ==="
    run_h migsetup
    if [ "$crash" != "none" ]; then
      docker exec -e A41_CRASH_AT=$crash $CTR php /tmp/a41-migrate-outbox-v2.php --table=a41_outbox_mig_test; rc=$?
      echo "crash rc=$rc (harap 99)"; [ $rc -eq 99 ] || FAIL=1
      echo "-- keadaan sesudah crash --"
      docker exec $CTR php -r 'require "/var/www/html/db_config.php"; $r=$conn->query("SHOW INDEX FROM a41_outbox_mig_test"); $i=[]; while($x=$r->fetch_assoc()) $i[$x["Key_name"]][]=$x["Column_name"]; echo json_encode($i)." n=".$conn->query("SELECT COUNT(*) n FROM a41_outbox_mig_test")->fetch_assoc()["n"]."\n";'
    fi
    echo "-- rerun konvergen --"
    docker exec $CTR php /tmp/a41-migrate-outbox-v2.php --table=a41_outbox_mig_test || FAIL=1
    echo "-- rerun lagi (restart/no-op) --"
    docker exec $CTR php /tmp/a41-migrate-outbox-v2.php --table=a41_outbox_mig_test || FAIL=1
    run_h migverify
  done
  docker exec $CTR php -r 'require "/var/www/html/db_config.php"; $conn->query("DROP TABLE IF EXISTS a41_outbox_mig_test"); echo "tabel uji dihapus\n";'
  release
  echo "MIGTEST-SELESAI fail=$FAIL"; exit $FAIL;;
test)
  acquire
  docker cp harness-wg.php $CTR:/tmp/a41-harness-wg.php
  docker cp runner-wg.php $CTR:/tmp/a41-runner-wg.php
  docker exec $CTR chmod 644 /tmp/a41-harness-wg.php /tmp/a41-runner-wg.php
  docker exec -u www-data $CTR php -l /tmp/a41-harness-wg.php || FAIL=1
  docker exec -u www-data $CTR php -l /tmp/a41-runner-wg.php || FAIL=1
  run_h state
  run_h setup
  run_h legacy
  run_h manual
  run_h lockorder
  run_h topup
  run_h source
  run_h wa-prep
  flush_job
  run_h wa-check "$STATS_B64"
  echo "=== HTTP stub/rute ==="
  for spec in "GET /finance/in.php?id=999999820 410" "GET /cust/in.php?idPelanggan=999999820 410" "GET /finance/manual_in.php 405"; do
    set -- $spec; code=$(curl -s -o /tmp/a41-http.out -w '%{http_code}' --max-time 10 "http://127.0.0.1:3110$2")
    echo "$1 $2 => $code (harap $3) $(head -c 160 /tmp/a41-http.out)"; [ "$code" = "$3" ] || FAIL=1
  done
  code=$(curl -s -o /tmp/a41-http.out -w '%{http_code}' --max-time 10 -X POST -d 'id=999999820&override=1&force=1' "http://127.0.0.1:3110/finance/manual_in.php")
  echo "POST manual tanpa sesi+override => $code (harap 401) $(head -c 160 /tmp/a41-http.out)"; [ "$code" = "401" ] || FAIL=1
  echo "=== grep override + gateway live + urutan lock ==="
  docker exec $CTR grep -nE "\\\$_POST\[.(override|force|force_manual|bypass_409).\]|\\\$_GET\[.(override|force).\]|\\\$_REQUEST\[.(override|force).]" /var/www/html/finance/manual_in.php /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php && { echo OVERRIDE-DIBACA; FAIL=1; } || echo "tidak ada pembacaan override/force klien"
  docker exec $CTR grep -n "wawarga.netter" /var/www/html/paylist/effect_outbox.php && { echo GATEWAY-LIVE-FALLBACK-ADA; FAIL=1; } || echo "tidak ada URL gateway live fallback di kode"
  docker exec $CTR grep -n "paylist_amount_lock_acquire\|FOR UPDATE" /var/www/html/finance/manual_in.php /var/www/html/paylist/paylist_apply.php | head -n 30
  run_h cleanup
  run_h state
  docker exec $CTR rm -f /tmp/a41-harness-wg.php /tmp/a41-runner-wg.php /tmp/a41-match.php /tmp/a41-apply.php /tmp/a41-holder.php /tmp/a41-wa-stub.php
  release
  echo "DRIVE-WG-SELESAI fail=$FAIL"; exit $FAIL;;
state)
  docker cp harness-wg.php $CTR:/tmp/a41-harness-wg.php
  docker exec $CTR php /tmp/a41-harness-wg.php state
  docker exec $CTR php /var/www/html/paylist/paylist_fence.php status; echo fence_rc=$?
  ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
  docker exec $CTR sha256sum /var/www/html/finance/manual_in.php /var/www/html/finance/history_proforma.php /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php /var/www/html/paylist/effect_outbox.php
  ;;
*) echo "pakai: $0 migrate|migtest|test|state"; exit 2;;
esac
