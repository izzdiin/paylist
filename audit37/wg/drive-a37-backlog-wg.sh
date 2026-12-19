#!/bin/bash
# Drive A37 backlog/gateway lambat >300 dtk + deploy wait 120 non-FIFO.
# Host laptopgrt2, staging saja. Lock bersama dipegang seluruh drive:
# tick manual dijalankan di bawah lock yang sama (docker exec supervisor
# langsung, tanpa flock kedua yang akan deadlock), sedangkan tick cron
# asli flock -n akan terlewat dan teramati dari log cron yang tidak tumbuh.
# Kadens tick manual 60 dtk meniru cron; gateway WA stub slow9 (9 dtk/kirim),
# budget WA 2/tick -> progres terbatas 2 per menit.
set -u
cd "$(dirname "$0")"
CTR=warganet-staging
H=/tmp/a37-harness-wg.php
LOCK=/var/lock/paylist-staging-singlewriter.lock
WLOG=/var/log/wg-staging-effect-worker.log
DLOG=/var/log/wg-staging-a34-watchdog.log
ALOG=/var/log/wg-staging-alert-worker.log
FAILED=0
dexec() { docker exec "$CTR" "$@"; }
run_h() { echo "=== $* ==="; dexec php "$H" "$@"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }
cksh() { if [ "$2" = "1" ]; then echo "PASS $1"; else echo "FAIL $1"; FAILED=1; fi; }
lines() { wc -l < "$1" 2>/dev/null || echo 0; }

exec 8>"$LOCK"; flock -w 120 8 || { echo LOCK-BUSY; exit 3; }
echo "lock dipegang inode=$(stat -c %i "$LOCK") mulai=$(date -Is)"
docker cp a37-harness-wg.php "$CTR:$H"
docker cp a37-wa-stub.php "$CTR:/tmp/a37-wa-stub.php"
docker cp a37-kill-stubs.php "$CTR:/tmp/a37-kill-stubs.php"
run_h setup
run_h backlog-prep 14
dexec sh -c 'rm -f /tmp/a37-wa-store.json; setsid nohup php -S 127.0.0.1:18099 /tmp/a37-wa-stub.php >/tmp/a37-wa-stub.log 2>&1 < /dev/null & echo $! > /tmp/a37-wa-stub.pid; sleep 1; curl -s -X POST -H "Content-Type: application/json" -d "{\"phone\":\"6280000000000\",\"message\":\"ping\",\"dedupe_key\":\"a37-ping\"}" "http://127.0.0.1:18099/send/message?mode=success"; echo'
run_h backlog-state
W0=$(lines "$WLOG"); D0=$(lines "$DLOG"); A0=$(lines "$ALOG")
echo "cron log awal worker=$W0 watchdog=$D0 alert=$A0"
SHA_BEFORE=$(dexec sha256sum /var/www/html/paylist/paylist_match.php | cut -d' ' -f1)
# Deploy wait 120 di latar: harus LOCK-BUSY rc3 sesudah ~120 dtk, tanpa tulis.
DEP_START=$(date +%s)
bash ./audit35-singlewriter.sh --lock "$LOCK" --mode deploy --wait 120 \
  --container "$CTR" \
  --backup-dir /usr/local/app/app-warganet-staging/backup-audit37-20261212 \
  --bak-tag audit37 --spec "$PWD/spec-a37-wg.txt" \
  --smoke-url http://127.0.0.1:3110/:200 \
  --auth-probe http://127.0.0.1:3110/paylist/notify.php:401 \
  > /tmp/a37-deploy-wait.log 2>&1 &
DEP_PID=$!
echo "deploy-wait pid=$DEP_PID mulai epoch=$DEP_START (menunggu lock maks 120 dtk)"
# Pendatang baru flock -n selama deploy menunggu: juga ditolak (lock dipegang),
# membuktikan tidak ada antrean FIFO yang memberi prioritas; siapa pun yang
# datang saat lock bebas dapat menang, waiter lama tidak dijamin urutan.
sleep 2
if flock -n "$LOCK" -c true 2>/dev/null; then echo "pendatang flock -n: DAPAT lock (tidak diharapkan)"; else echo "pendatang flock -n: ditolak selama lock dipegang (non-FIFO: tidak ada jaminan urutan waiter)"; fi

START=$(date +%s)
for tick in 1 2 3 4 5 6 7; do
  TICK_START=$(date +%s)
  echo "--- tick manual $tick t=$((TICK_START-START))s $(date -Is) ---"
  timeout 55 docker exec -e PAYLIST_WA_GATEWAY_URL="http://127.0.0.1:18099/send/message?mode=slow9" "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout=50 --label=backlog -- effect_worker.php --mt=0 --wa=2 --email=0
  echo "tick $tick rc=$? dur=$(( $(date +%s)-TICK_START ))s"
  run_h backlog-state
  # Watchdog di sela tick (di bawah lock yang sama).
  timeout 55 docker exec "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout=50 --label=backlog-watchdog -- mikrotik_watchdog.php
  echo "watchdog sela tick $tick rc=$? (2=anomali heartbeat dapat diterima, dicatat)"
  if [ "$tick" = "3" ]; then
    wait $DEP_PID; DEP_RC=$?; DEP_DUR=$(( $(date +%s)-DEP_START ))
    echo "deploy-wait selesai rc=$DEP_RC dur=${DEP_DUR}s"; cat /tmp/a37-deploy-wait.log
    cksh "deploy wait 120 LOCK-BUSY rc3" "$([ $DEP_RC -eq 3 ] && echo 1 || echo 0)"
    cksh "deploy wait durasi >=115 dtk" "$([ $DEP_DUR -ge 115 ] && echo 1 || echo 0)"
    SHA_AFTER=$(dexec sha256sum /var/www/html/paylist/paylist_match.php | cut -d' ' -f1)
    cksh "deploy wait tidak menulis (SHA match tetap)" "$([ "$SHA_BEFORE" = "$SHA_AFTER" ] && echo 1 || echo 0)"
  fi
  # Jaga kadens 60 dtk dari awal tick (kecuali tick terakhir).
  if [ "$tick" -lt 7 ]; then
    ELAPSED=$(( $(date +%s)-TICK_START )); WAIT=$((60-ELAPSED)); [ $WAIT -lt 0 ] && WAIT=0
    echo "tunggu kadens ${WAIT}s"; sleep $WAIT
  fi
done
TOTAL=$(( $(date +%s)-START ))
echo "backlog total dur=${TOTAL}s"
cksh "backlog berlangsung >300 dtk" "$([ $TOTAL -gt 300 ] && echo 1 || echo 0)"
run_h backlog-state
STATE=$(dexec php "$H" backlog-state); echo "$STATE"
cksh "backlog 14 sent sesudah 7 tick x budget2" "$(echo "$STATE" | grep -q 'sent=14' && echo 1 || echo 0)"
W1=$(lines "$WLOG"); D1=$(lines "$DLOG"); A1=$(lines "$ALOG")
echo "cron log akhir worker=$W1 watchdog=$D1 alert=$A1 (awal $W0/$D0/$A0)"
cksh "tick cron worker terlewat selama lock dipegang (log tidak tumbuh)" "$([ "$W1" = "$W0" ] && echo 1 || echo 0)"
cksh "tick cron watchdog terlewat selama lock dipegang (log tidak tumbuh)" "$([ "$D1" = "$D0" ] && echo 1 || echo 0)"
echo "wa-store: $(dexec sh -c 'cat /tmp/a37-wa-store.json')"
run_h cleanup
dexec php /tmp/a37-kill-stubs.php
dexec sh -c 'rm -f /tmp/a37-wa-store.json*; echo stub-dibersihkan'
run_h state
flock -u 8; exec 8>&-
echo "lock dilepas $(date -Is); menunggu tick cron berikutnya maks 75 dtk..."
sleep 75
W2=$(lines "$WLOG"); D2=$(lines "$DLOG")
echo "cron log sesudah lepas+75s worker=$W2 watchdog=$D2"
cksh "cron worker jalan lagi sesudah lock lepas" "$([ "$W2" -gt "$W1" ] && echo 1 || echo 0)"
cksh "cron watchdog jalan lagi sesudah lock lepas" "$([ "$D2" -gt "$D1" ] && echo 1 || echo 0)"
tail -n 2 "$WLOG"; tail -n 2 "$DLOG"
[ $FAILED -eq 0 ] && echo "DRIVE-A37-BACKLOG: SEMUA LULUS" || echo "DRIVE-A37-BACKLOG: ADA YANG GAGAL"
exit $FAILED
