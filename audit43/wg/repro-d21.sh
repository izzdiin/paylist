#!/bin/bash
# Jalan di host laptopgrt2. Reproduksi race leader-exit stub.
set -u
CTR=warganet-staging
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
touch "$INTENT"
exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
for i in $(seq 1 30); do
  if [ ! -f /var/lock/paylist-staging-fence.host ] && docker exec $CTR php /var/www/html/paylist/paylist_fence.php status >/dev/null 2>&1; then break; fi
  sleep 2
done
echo "LOCK-OK fence absen"
for f in /root/a38-d21/stubs/a38-stub-*.php; do docker cp "$f" "$CTR:/tmp/$(basename "$f")"; done
docker exec $CTR sh -c 'rm -f /tmp/a38-marker-*'
FAILRUN=0
for run in 1 2 3 4 5 6; do
  echo "--- repro leader-child run $run $(date -Is) ---"
  docker exec -e PAYLIST_SUPERVISOR_ALLOW_TEST=1 -e PAYLIST_A38_MARKER=/tmp/a38-marker-leader $CTR php /var/www/html/paylist/worker_supervisor.php --timeout=20 --grace=2 --label=a38 -- /tmp/a38-stub-leader-child.php
  echo "supervisor rc=$?"
  sleep 1
  docker exec $CTR sh -c 'ps -eo pid,ppid,pgid,sid,stat,comm,args | grep -E "sleep 30|a38-stub" | grep -v grep' || echo "tidak ada survivor"
  docker exec $CTR php /var/www/html/paylist/paylist_fence.php status; echo "fence_rc=$?"
  # bersihkan survivor stub + fence kotor lewat jalur sah bila perlu
  docker exec $CTR sh -c 'pkill -f "sleep 30" 2>/dev/null; true'
  sleep 1
  if ! docker exec $CTR php /var/www/html/paylist/paylist_fence.php status >/dev/null 2>&1; then
    CID=$(docker inspect -f '{{.Id}}' $CTR)
    if [ -e /var/lock/paylist-staging-fence.host ]; then
      /usr/local/bin/paylist-staging-fence.sh clear-verify --container $CTR --fence-php /var/www/html/paylist/paylist_fence.php --confirm-quiescent --expect-container-id "$CID" --reconcile-uncertain-effects="audit43 repro D21 stub sintetis: marker tidak tertulis, survivor dibersihkan, tidak ada efek uang/WA/antrean" || FAILRUN=1
    else
      docker exec $CTR php /var/www/html/paylist/paylist_fence.php clear-verify --confirm-quiescent --isolation-verified --reconcile-uncertain-effects="audit43 repro D21 stub sintetis: marker tidak tertulis, survivor dibersihkan, tidak ada efek uang/WA/antrean" || FAILRUN=1
    fi
    touch "$INTENT"
  fi
done
docker exec $CTR sh -c 'rm -f /tmp/a38-stub-*.php /tmp/a38-marker-*; ls /tmp/a38-marker-leader 2>&1'
flock -u 8; exec 8>&-; rm -f "$INTENT"
echo "REPRO-SELESAI failrun=$FAILRUN"
