#!/bin/bash
# Drive Audit44 D21 containment — stub sintetis di job container
# terkelola host saja. Tanpa router/WA/email live, tanpa antrean lama.
set -u
CTR="${A44_CTR:?}"; DIR="${A44_DIR:?}"; HTML="${A44_HTML:?}"; SUP="${A44_SUP:?}"
STYLE="${A44_STYLE:?}"; CRONWRAP="${A44_CRONWRAP:?}"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
HOST_FENCE=/var/lock/paylist-staging-fence.host
MARKDIR=/root/a44-markers
mkdir -p "$MARKDIR"; rm -f "$MARKDIR"/*
. /usr/local/bin/paylist-run-lib.sh || exit 125
PASS=0; FAIL=0
ck(){ if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; fi; }
intent_on(){ printf 'drive-a44 pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT"; }
intent_off(){ rm -f "$INTENT"; }
fence_absent(){ [ ! -e "$HOST_FENCE" ] && docker exec "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1; }
fence_dirty(){ [ -e "$HOST_FENCE" ]; }
clear_verify(){ # $1=reconcile kosong=ack-recovery
  local CID; CID=$(docker inspect -f '{{.Id}}' "$CTR")
  intent_on
  if [ -n "${1:-}" ]; then
    /usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" --fence-php "$DIR/paylist_fence.php" --confirm-quiescent --expect-container-id "$CID" --reconcile-uncertain-effects="$1"
  else
    /usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" --fence-php "$DIR/paylist_fence.php" --confirm-quiescent --expect-container-id "$CID"
  fi
}
sup_args(){ # $1 timeout $2 scriptpath
  if [ "$STYLE" = wg ]; then echo "--timeout=$1 --grace=2 --label=a44stub -- $2";
  else echo "--deadline=$1 --grace=2 -- php $2"; fi
}
run_stub(){ # $1 timeout $2 stubfile $3 markername $4 extra env
  local t="$1" f="$2" marker="${3:-}" extra="${4:-}"
  intent_on
  export PRL_CTR="$CTR" PRL_DIR="$DIR" PRL_LABEL=a44stub PRL_HOST_TIMEOUT=40
  export PRL_HTML_SRC="$HTML" PRL_EXTRA_MOUNT="${A44_EXTRA:-}" PRL_SUPERVISOR="$SUP"
  export PRL_TEST_ENV="PAYLIST_SUPERVISOR_ALLOW_TEST=1 PAYLIST_A44_DIR=$DIR PAYLIST_A44_EFFECT_FN=${A44_EFFECT_FN} PAYLIST_A44_ALERT_FN=${A44_ALERT_FN} PAYLIST_A44_MATCH_FILE=${A44_MATCH_FILE} $extra"
  [ -n "$marker" ] && PRL_TEST_ENV="$PRL_TEST_ENV PAYLIST_A44_MARKER=/tmp/a44-markers/$marker"
  export PRL_TEST_MOUNT="/root/a44-stubs:/tmp/a44-stubs:ro"
  export PRL_TEST_MOUNT2="$MARKDIR:/tmp/a44-markers"
  exec 9>"$LOCK"; flock -w 60 9 || { echo "LOCK-BUSY drive"; return 3; }
  # shellcheck disable=SC2086
  prl_run_job $(sup_args "$t" "/tmp/a44-stubs/$f"); local rc=$?
  flock -u 9; exec 9>&-
  return $rc
}
echo "=== A44-D21 drive $CTR $(date -Is) ==="
intent_on
for i in $(seq 1 30); do fence_absent && break; sleep 2; done
fence_absent; ck "fence awal absen host+container" $?

echo "--- 1 supervisor/worker langsung di container utama ditolak ---"
docker exec "$CTR" mkdir -p /tmp/a44-stubs && docker cp /root/a44-stubs/a44-stub-ok.php "$CTR:/tmp/a44-stubs/a44-stub-ok.php" >/dev/null
if [ "$STYLE" = wg ]; then
  docker exec -e PAYLIST_SUPERVISOR_ALLOW_TEST=1 "$CTR" php "$SUP" --timeout=5 --grace=2 --label=a44stub -- /tmp/a44-stubs/a44-stub-ok.php >/tmp/a44-direct.log 2>&1; rc=$?
else
  docker exec -e PAYLIST_SUPERVISOR_ALLOW_TEST=1 "$CTR" php "$SUP" --deadline=5 --grace=2 -- php /tmp/a44-stubs/a44-stub-ok.php >/tmp/a44-direct.log 2>&1; rc=$?
fi
cat /tmp/a44-direct.log; [ "$rc" -eq 126 ]; ck "supervisor stub langsung container utama 126 (tanpa job boundary)" $?
docker exec "$CTR" rm -rf /tmp/a44-stubs
for w in effect_worker.php mikrotik_watchdog.php alert_worker.php mikrotik_requeue.php; do
  docker exec "$CTR" php "$DIR/$w" >/dev/null 2>&1; [ $? -eq 126 ]; ck "$w langsung 126" $?
done
fence_absent; ck "fence tetap absen sesudah penolakan langsung" $?

echo "--- 2 stub normal di job container ---"
run_stub 10 a44-stub-ok.php; rc=$?; [ "$rc" -eq 0 ]; ck "stub ok job rc0 ack" $?
fence_absent; ck "fence bersih sesudah stub ok" $?

echo "--- 3 descendant detached sesi-sendiri + leader exit cepat ---"
run_stub 20 a44-stub-detached.php detached; rc=$?
[ "$rc" -eq 125 ]; ck "detached setsid rc125 fencing event (bukan quiescence palsu)" $?
fence_dirty; ck "fence host kotor persisten sesudah detached" $?
run_stub 5 a44-stub-ok.php >/dev/null 2>&1; [ $? -eq 126 ]; ck "writer berikutnya ditolak 126 fence kotor" $?
sleep 9; [ ! -e "$MARKDIR/detached" ]; ck "marker detached tidak tertulis (descendant terkandung cgroup job)" $?
clear_verify "audit44 stub sintetis detached: marker absen, job exit, tanpa efek uang/WA/email/router"; ck "clear-verify isolasi+rekonsiliasi detached" $?
fence_absent; ck "fence bersih sesudah clear detached" $?

echo "--- 4 leader exit cepat, child hidup ---"
run_stub 20 a44-stub-leader-child.php leader; rc=$?
[ "$rc" -eq 125 ]; ck "leader-child rc125" $?
fence_dirty; ck "fence kotor leader-child" $?
sleep 9; [ ! -e "$MARKDIR/leader" ]; ck "marker leader-child tidak tertulis" $?
clear_verify "audit44 stub sintetis leader-child: marker absen, job exit, tanpa efek nyata"; ck "clear-verify leader-child" $?

echo "--- 5 nested process group/session, deadline ---"
run_stub 3 a44-stub-nested.php nested; rc=$?
[ "$rc" -eq 124 ]; ck "nested deadline rc124" $?
fence_dirty; ck "fence kotor nested (tanpa ack)" $?
sleep 9; [ ! -e "$MARKDIR/nested" ]; ck "marker nested tidak tertulis" $?
clear_verify "audit44 stub sintetis nested: marker absen, job exit, tanpa efek nyata"; ck "clear-verify nested" $?

echo "--- 6 jalur stub-only menolak efek nyata ---"
OUT=$(run_stub 15 a44-stub-real-effect.php 2>&1); rc=$?; echo "$OUT"
[ "$rc" -eq 0 ]; ck "stub real-effect rc0 (semua percobaan ditolak di dalam)" $?
echo "$OUT" | grep -q "REAL-EFFECT-DITOLAK-SEMUA"; ck "spawn worker + flush efek + flush alert ditolak stub-only" $?
fence_absent; ck "fence bersih sesudah stub real-effect (ack stub)" $?
# supervisor mode uji + worker nyata di dalam job pun ditolak
intent_on
export PRL_CTR="$CTR" PRL_DIR="$DIR" PRL_LABEL=a44stub PRL_HOST_TIMEOUT=40 PRL_HTML_SRC="$HTML" PRL_EXTRA_MOUNT="${A44_EXTRA:-}" PRL_SUPERVISOR="$SUP"
export PRL_TEST_ENV="PAYLIST_SUPERVISOR_ALLOW_TEST=1" PRL_TEST_MOUNT="/root/a44-stubs:/tmp/a44-stubs:ro" PRL_TEST_MOUNT2="$MARKDIR:/tmp/a44-markers"
exec 9>"$LOCK"; flock -w 60 9
if [ "$STYLE" = wg ]; then prl_run_job --timeout=5 --grace=2 --label=a44stub -- effect_worker.php; rc=$?;
else prl_run_job --deadline=5 --grace=2 -- php effect_worker.php; rc=$?; fi
flock -u 9; exec 9>&-
[ "$rc" -eq 126 ]; ck "supervisor stub-only + worker nyata di job ditolak 126" $?
fence_dirty; ck "fence kotor sesudah penolakan stub-only worker nyata" $?
clear_verify "audit44 stub-only worker nyata ditolak sebelum spawn, tanpa efek"; ck "clear-verify stub-only worker nyata" $?

echo "--- 7 supervisor (PID1 job) dibunuh SIGKILL ---"
( run_stub 30 a44-stub-sleep.php supdeath "PAYLIST_A44_SLEEP=20" ) > /tmp/a44-supdeath.log 2>&1 &
DRIVEJOB=$!
for i in $(seq 1 30); do [ -e "$HOST_FENCE" ] && break; sleep 1; done
sleep 3
JOBID=$(python3 -c 'import json; print(json.load(open("/var/lock/paylist-staging-fence.host")).get("job_id",""))' 2>/dev/null)
echo "job_id=$JOBID"; [ -n "$JOBID" ]; ck "job stub terdaftar di fence host" $?
docker kill "$JOBID" >/dev/null 2>&1; echo "docker kill job (supervisor PID1 SIGKILL) rc=$?"
wait $DRIVEJOB; rc=$?; cat /tmp/a44-supdeath.log; echo "run_stub rc=$rc"
[ "$rc" -eq 137 ]; ck "supervisor mati rc137 tanpa ack" $?
fence_dirty; ck "fence kotor persisten supervisor mati" $?
sleep 2; [ ! -e "$MARKDIR/supdeath" ]; ck "marker supervisor-mati tidak tertulis (namespace job hancur)" $?
docker ps --filter 'name=paylist-job-' --format '{{.Names}} {{.Status}}' | grep -q .; [ $? -ne 0 ]; ck "tidak ada job container berjalan supervisor-mati" $?
clear_verify "audit44 stub sintetis supervisor SIGKILL: job exit persis ID, marker absen, tanpa efek nyata"; ck "clear-verify supervisor mati" $?

echo "--- 8 host wrapper mati sebelum ack ---"
cat > /tmp/a44-wrapper.sh <<WRAP
#!/bin/bash
set -u
. /usr/local/bin/paylist-run-lib.sh
export PRL_CTR="$CTR" PRL_DIR="$DIR" PRL_LABEL=a44stub PRL_HOST_TIMEOUT=40
export PRL_HTML_SRC="$HTML" PRL_EXTRA_MOUNT="${A44_EXTRA:-}" PRL_SUPERVISOR="$SUP"
export PRL_TEST_ENV="PAYLIST_SUPERVISOR_ALLOW_TEST=1 PAYLIST_A44_MARKER=/tmp/a44-markers/hostdeath PAYLIST_A44_SLEEP=6"
export PRL_TEST_MOUNT="/root/a44-stubs:/tmp/a44-stubs:ro" PRL_TEST_MOUNT2="$MARKDIR:/tmp/a44-markers"
exec 9>"$LOCK"; flock -w 60 9 || exit 3
WRAP
if [ "$STYLE" = wg ]; then echo "prl_run_job --timeout=20 --grace=2 --label=a44stub -- /tmp/a44-stubs/a44-stub-sleep.php" >> /tmp/a44-wrapper.sh;
else echo "prl_run_job --deadline=20 --grace=2 -- php /tmp/a44-stubs/a44-stub-sleep.php" >> /tmp/a44-wrapper.sh; fi
intent_on
setsid bash /tmp/a44-wrapper.sh > /tmp/a44-hostdeath.log 2>&1 &
WPID=$!
for i in $(seq 1 30); do [ -e "$HOST_FENCE" ] && break; sleep 1; done
# Audit46: tunggu job benar-benar running (create deV2 lambat; kill
# sebelum docker start membuat job Created tak pernah jalan).
for i in $(seq 1 30); do docker ps --filter 'name=paylist-job-' -q | grep -q . && break; sleep 1; done
sleep 2; kill -9 -"$WPID" 2>/dev/null; echo "host wrapper pgid=$WPID SIGKILL"
for i in $(seq 1 10); do flock -n "$LOCK" -c true && break; sleep 1; done; flock -n "$LOCK" -c true; ck "flock host bebas sesudah wrapper mati" $?
fence_dirty; ck "fence kotor sesudah host wrapper mati (bukan clear dari ketiadaan)" $?
# job menyelesaikan stub + ack; tunggu job exit
for i in $(seq 1 30); do docker ps --filter 'name=paylist-job-' -q | grep -q . || break; sleep 1; done
cat /tmp/a44-hostdeath.log
[ -e "$MARKDIR/hostdeath" ]; ck "stub host-death selesai di job (marker sintetis tertulis)" $?
clear_verify ""; ck "clear-verify ack-recovery host wrapper mati (tanpa rekonsiliasi)" $?
fence_absent; ck "fence bersih sesudah ack-recovery" $?

echo "--- 9 pemulihan + watchdog nyata ---"
run_stub 10 a44-stub-ok.php; rc=$?; [ "$rc" -eq 0 ]; ck "stub ok lagi sesudah semua clear" $?
intent_off
unset PRL_TEST_ENV PRL_TEST_MOUNT PRL_TEST_MOUNT2
OUT=$("$CRONWRAP" watchdog 2>&1); rc=$?; echo "$OUT"
echo "$OUT" | grep -q 'verified_quiescence=1'; ck "watchdog nyata job ack verified_quiescence=1" $?
fence_absent; ck "fence akhir absen" $?
docker ps -a --filter 'name=paylist-job-' --format '{{.Names}}' | grep -q .; [ $? -ne 0 ]; ck "tidak ada sisa job container" $?
rm -f "$MARKDIR"/* /tmp/a44-wrapper.sh
echo "HASIL $CTR: PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
