#!/bin/bash
# Audit57 ukur start_by DEFAULT (tanpa override) laptopgrt2, job stub saja.
set -u
CTR=warganet-staging; DIR=/var/www/html/paylist; HTML=/usr/local/app/app-warganet-staging/html; SUP=/var/www/html/paylist/worker_supervisor.php
LOCK=/var/lock/paylist-staging-singlewriter.lock; INTENT=/var/lock/paylist-staging-deploy-intent; HOST_FENCE=/var/lock/paylist-staging-fence.host
mkdir -p /root/a57-stubs /root/a57-markers
printf '<?php echo "a57-stub-ok start=".time()." boundary=".getenv("PAYLIST_JOB_BOUNDARY")."\\n"; exit(0);\n' > /root/a57-stubs/a44-stub-a57.php
. /usr/local/bin/paylist-run-lib.sh || exit 125
intent_on(){ printf 'audit57-startby pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT"; }
intent_off(){ rm -f "$INTENT"; }
trap intent_off EXIT
fence_absent(){ [ ! -e "$HOST_FENCE" ] && docker exec "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1; }
run_one(){ # $1 fase $2 i
  intent_on
  for w in $(seq 1 45); do fence_absent && break; sleep 2; done
  if ! fence_absent; then echo "RESULT fase=$1 i=$2 rc=FENCE-BUSY wall_ms=0"; return; fi
  export PRL_CTR="$CTR" PRL_DIR="$DIR" PRL_LABEL=a44stub PRL_HOST_TIMEOUT=90
  unset PRL_START_BY_OVERRIDE
  export PRL_HTML_SRC="$HTML" PRL_EXTRA_MOUNT="" PRL_SUPERVISOR="$SUP"
  export PRL_TEST_ENV="PAYLIST_SUPERVISOR_ALLOW_TEST=1 PAYLIST_A44_DIR=$DIR PAYLIST_A44_EFFECT_FN=paylist_effect_flush PAYLIST_A44_ALERT_FN=paylist_alert_flush PAYLIST_A44_MATCH_FILE=paylist_match.php"
  export PRL_TEST_MOUNT="/root/a57-stubs:/tmp/a44-stubs:ro" PRL_TEST_MOUNT2="/root/a57-markers:/tmp/a57-markers"
  exec 9>"$LOCK"; flock -w 60 9 || { echo "RESULT fase=$1 i=$2 rc=LOCK-BUSY wall_ms=0"; return; }
  local t0 t1 rc out
  t0=$(date +%s%3N)
  out=$(prl_run_job --timeout=10 --grace=2 --label=a44stub -- /tmp/a44-stubs/a44-stub-a57.php 2>&1); rc=$?
  t1=$(date +%s%3N); flock -u 9; exec 9>&-
  echo "$out" | sed 's/^/  job: /'
  local dirty=absen; [ -e "$HOST_FENCE" ] && dirty=KOTOR
  echo "RESULT fase=$1 i=$2 rc=$rc wall_ms=$((t1-t0)) fence=$dirty load=$(cut -d' ' -f1 /proc/loadavg)"
  if [ "$dirty" = KOTOR ]; then
    echo "RECOVERY clear-verify operator (job stub, tanpa efek)"
    local CID; CID=$(docker inspect -f '{{.Id}}' "$CTR")
    /usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" --fence-php "$DIR/paylist_fence.php" --confirm-quiescent --expect-container-id "$CID" --reconcile-uncertain-effects="audit57 stub tanpa efek, anak tidak dimulai/diakhiri" || echo "RECOVERY-GAGAL"
    fence_absent && echo "RECOVERY-OK fence absen" || echo "RECOVERY fence masih ada"
  fi
}
echo "=== A57 start_by default $(date -Is) nproc=$(nproc) load=$(cat /proc/loadavg) ==="
for i in 1 2; do run_one idle $i; done
echo "--- beban sintetis TAK terisolasi: 4 CPU hog + 500MB ---"
for h in 1 2 3 4; do setsid python3 -c 'import time
end=time.time()+150
x=bytearray(125*1024*1024)
while time.time()<end: pass' >/dev/null 2>&1 & echo $! >> /tmp/a57-hogs.pid; done
sleep 5; echo "load=$(cat /proc/loadavg)"; free -m | head -2
for i in 1 2; do run_one beban-bebas $i; done
pkill -9 -f 'bytearray(125' 2>/dev/null; rm -f /tmp/a57-hogs.pid; sleep 3
echo "--- beban sintetis TERISOLASI: systemd-run CPUQuota=100% MemoryMax=512M (1 dari 2 CPU) ---"
systemd-run --scope --quiet -p CPUQuota=100% -p MemoryMax=512M setsid python3 -c 'import time,os
end=time.time()+150
x=bytearray(400*1024*1024)
pids=[os.fork() for _ in range(3)]
while time.time()<end: pass' >/dev/null 2>&1 &
echo $! > /tmp/a57-iso.pid; sleep 5; echo "load=$(cat /proc/loadavg)"; free -m | head -2
for i in 1 2; do run_one beban-terisolasi $i; done
kill $(cat /tmp/a57-iso.pid) 2>/dev/null; pkill -f "bytearray(400" 2>/dev/null; rm -f /tmp/a57-iso.pid
sleep 2; intent_off; trap - EXIT
echo "=== selesai $(date -Is) load=$(cat /proc/loadavg) fence=$([ -e $HOST_FENCE ] && echo KOTOR || echo absen) intent=$([ -e $INTENT ] && echo ada || echo absen) ==="
