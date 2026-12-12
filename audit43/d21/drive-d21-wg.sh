#!/bin/bash
# Drive uji Audit38-D21 warganet — stub sintetis terisolasi saja.
# Tanpa router nyata/produksi/antrean lama. Jalan di host staging
# dari /root/a38-d21 (berkas host terpasang di /usr/local/bin).
set -u
CTR=warganet-staging
DIR=/var/www/html/paylist
SUPFILE=worker_supervisor.php
CRONWRAP=/usr/local/bin/paylist-wg-cron.sh
LOCK=/var/lock/paylist-staging-singlewriter.lock
HOST_FENCE=/var/lock/paylist-staging-fence.host
INTENT=/var/lock/paylist-staging-deploy-intent
PASS=0; FAIL=0
ck() { if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; fi; }
dexec() { docker exec "$@"; }
sup() { # $1 deadline $2 grace $3 stub; env tambahan lewat SUPENV array
  docker exec -e PAYLIST_SUPERVISOR_ALLOW_TEST=1 "${SUPENV[@]}" "$CTR" php "$DIR/worker_supervisor.php" --timeout="$1" --grace="$2" --label=a38 -- "/tmp/$3"
}
fence_status() { dexec "$CTR" php "$DIR/paylist_fence.php" status; }
clear_verify() { local CID; CID=$(docker inspect -f '{{.Id}}' "$CTR"); if [ -e "$HOST_FENCE" ]; then /usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" --fence-php "$DIR/paylist_fence.php" --confirm-quiescent --expect-container-id "$CID" --reconcile-uncertain-effects="audit43 D21 stub sintetis a38: marker tidak tertulis, tidak ada survivor, tidak ada efek uang/WA/antrean"; else docker exec "$CTR" php "$DIR/paylist_fence.php" clear-verify --confirm-quiescent --isolation-verified --reconcile-uncertain-effects="audit43 D21 stub sintetis a38: marker tidak tertulis, tidak ada survivor, tidak ada efek uang/WA/antrean"; fi; }
intent_on() { printf 'drive-a42b-d21 pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT"; }
intent_off() { rm -f "$INTENT"; }
no_stub_procs() { ! dexec "$CTR" sh -c 'ps aux | grep -E "a38-stub|sleep 30" | grep -v grep' | grep -q .; }

echo "=== A38-D21 drive warganet $(date -Is) ==="
# Pasang stub ke container /tmp (sintetis, dibersihkan di akhir).
for f in stubs/a38-stub-*.php; do docker cp "$f" "$CTR:/tmp/$(basename "$f")"; done
dexec "$CTR" sh -c 'rm -f /tmp/a38-marker-* /tmp/a38-counter /tmp/a38-heartbeat'
intent_on; echo "intent drive terpasang (cron nyata dilewati selama fase stub)"
for i in $(seq 1 35); do fence_status >/dev/null 2>&1 && [ ! -e "$HOST_FENCE" ] && break; sleep 2; done
fence_status; ck "fence awal absen" $?
[ ! -e "$HOST_FENCE" ]; ck "fence host awal absen" $?

echo "--- 1 gate langsung tanpa supervisor ditolak 126 ---"
dexec "$CTR" php "$DIR/effect_worker.php" >/dev/null 2>&1; [ $? -eq 126 ]; ck "effect_worker langsung 126" $?
dexec "$CTR" php "$DIR/mikrotik_watchdog.php" >/dev/null 2>&1; [ $? -eq 126 ]; ck "watchdog langsung 126" $?
dexec "$CTR" php "$DIR/alert_worker.php" >/dev/null 2>&1; [ $? -eq 126 ]; ck "alert langsung 126" $?

echo "--- 2 stub normal ---"
SUPENV=(); sup 10 2 a38-stub-ok.php; rc=$?
[ "$rc" -eq 0 ]; ck "stub ok rc0" $?
fence_status >/dev/null; ck "fence dibersihkan sesudah stub ok" $?

echo "--- 3 leader exit normal, child hidup ---"
T0=$(date +%s)
SUPENV=(-e PAYLIST_A38_MARKER=/tmp/a38-marker-leader); sup 20 2 a38-stub-leader-child.php; rc=$?
T1=$(date +%s); echo "leader-child rc=$rc dur=$((T1-T0))dtk"
[ "$rc" -eq 125 ]; ck "leader-child exit125 fencing event" $?
[ $((T1-T0)) -lt 15 ]; ck "supervisor tidak menunggu child 30dtk" $?
sleep 3
dexec "$CTR" test ! -e /tmp/a38-marker-leader; ck "marker child tidak tertulis" $?
no_stub_procs; ck "tidak ada child tersisa" $?
fence_status >/dev/null; ck "fence container dibersihkan sesudah quiescence terverifikasi" $?

echo "--- 4 nested process group + GNU timeout pg sendiri ---"
OUT=$(SUPENV=(-e PAYLIST_A38_MARKER=/tmp/a38-marker-nested); sup 3 2 a38-stub-nested.php 2>&1); rc=$?
echo "$OUT"
[ "$rc" -eq 124 ]; ck "nested deadline rc124" $?
echo "$OUT" | grep -Eq 'observed_pgids=([2-9]|[0-9]{2,})'; ck "snapshot mencatat >1 pgid (nested/GNU timeout)" $?
sleep 2
dexec "$CTR" test ! -e /tmp/a38-marker-nested; ck "marker nested tidak tertulis" $?
no_stub_procs; ck "tidak ada survivor nested" $?
fence_status >/dev/null; ck "fence bersih sesudah nested" $?

echo "--- 5 bukti proc hilang: fail-closed 125, berikutnya ditolak ---"
SUPENV=(-e PAYLIST_FENCE_PROC_ROOT=/tmp/a38-no-proc); sup 5 2 a38-stub-ok.php; rc=$?
[ "$rc" -eq 125 ]; ck "proc hilang exit125 anak tidak dimulai" $?
fence_status; [ $? -eq 6 ]; ck "fence kotor ditinggalkan" $?
SUPENV=(); sup 5 2 a38-stub-ok.php >/dev/null 2>&1; [ $? -eq 126 ]; ck "writer berikutnya ditolak 126" $?
dexec "$CTR" php "$DIR/mikrotik_requeue.php" --outbox=999999999 --actor=a38 --reason=uji-fence >/dev/null 2>&1; [ $? -eq 126 ]; ck "requeue berikutnya ditolak 126" $?
SHA_SUP=$(dexec "$CTR" sha256sum "$DIR/$SUPFILE" | cut -d' ' -f1)
printf '%s|%s|%s|%s|0\n' "paylist/$SUPFILE" "$SHA_SUP" "$SHA_SUP" "/root/a43-work/worker_supervisor.php.patched" > /tmp/a38-spec-idem.txt
bash /usr/local/bin/paylist-staging-deploy.sh --lock "$LOCK" --mode deploy --wait 10 --container "$CTR" --backup-dir /usr/local/app/app-warganet-staging/backup-audit43-20261213 --bak-tag audit43 --spec /tmp/a38-spec-idem.txt --fence-php "$DIR/paylist_fence.php" --no-smoke; rc=$?
[ "$rc" -eq 6 ]; ck "deploy berikutnya ditolak FENCE-REFUSED rc6" $?
SHA_SUP2=$(dexec "$CTR" sha256sum "$DIR/$SUPFILE" | cut -d' ' -f1)
[ "$SHA_SUP" = "$SHA_SUP2" ]; ck "deploy ditolak tanpa tulis (SHA tetap)" $?
clear_verify; ck "clear-verify sesudah quiescence" $?; intent_on
SUPENV=(); sup 5 2 a38-stub-ok.php >/dev/null; ck "writer jalan lagi sesudah clear-verify" $?

echo "--- 6 supervisor dibunuh SIGKILL ---"
SUPENV=(-e PAYLIST_A38_SLEEP=30 -e PAYLIST_A38_MARKER=/tmp/a38-marker-supdeath); sup 8 2 a38-stub-sleep.php &
SUPJOB=$!
sleep 3
fence_status >/dev/null 2>&1; [ $? -eq 6 ]; ck "fence aktif selagi supervisor jalan" $?
dexec "$CTR" sh -c 'for p in /proc/[0-9]*; do if grep -qa "a38-stub-sleep" "$p/cmdline" 2>/dev/null && grep -qa "worker_supervisor.php" "$p/cmdline" 2>/dev/null; then echo ${p#/proc/}; fi; done' > /tmp/a38-sup-pids.txt
cat /tmp/a38-sup-pids.txt
while read -r p; do [ -n "$p" ] && dexec "$CTR" kill -9 "$p" 2>/dev/null; done < /tmp/a38-sup-pids.txt
wait $SUPJOB 2>/dev/null; echo "supervisor job rc=$?"
SUPENV=(); sup 5 2 a38-stub-ok.php >/dev/null 2>&1; [ $? -eq 126 ]; ck "writer ditolak sesudah supervisor mati (fence persisten)" $?
# GNU timeout internal (deadline+grace=10) membatasi anak yatim.
for i in $(seq 1 15); do no_stub_procs && break; sleep 2; done
no_stub_procs; ck "anak yatim dibatasi GNU timeout, tidak ada survivor" $?
dexec "$CTR" test ! -e /tmp/a38-marker-supdeath; ck "marker anak yatim tidak tertulis" $?
fence_status >/dev/null 2>&1; [ $? -eq 6 ]; ck "fence tetap kotor sesudah supervisor mati" $?
clear_verify; ck "clear-verify supervisor-death" $?
SUPENV=(); sup 5 2 a38-stub-ok.php >/dev/null; ck "writer jalan lagi sesudah clear supervisor-death" $?

intent_off
echo "--- 7 host client + wrapper SIGKILL sebelum deadline ---"
cat > /tmp/a38-wrapper-mimic.sh <<MIMIC
#!/bin/bash
exec 9>"$LOCK"
flock -n 9 || exit 3
printf 'token=mimic label=cron-worker started=%s host_pid=%s\n' "\$(date -Is)" "\$\$" > "$HOST_FENCE"
timeout 58 docker exec -e PAYLIST_SUPERVISOR_ALLOW_TEST=1 -e PAYLIST_A38_SLEEP=30 -e PAYLIST_A38_MARKER=/tmp/a38-marker-hostkill "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout=6 --grace=2 --label=a38 -- /tmp/a38-stub-sleep.php
echo "mimic rc=\$?"
MIMIC
chmod +x /tmp/a38-wrapper-mimic.sh
setsid bash /tmp/a38-wrapper-mimic.sh > /tmp/a38-mimic.log 2>&1 &
MIMIC_PID=$!
sleep 3
fence_status >/dev/null 2>&1; [ $? -eq 6 ]; ck "fence container aktif sebelum host kill" $?
kill -9 -"$MIMIC_PID" 2>/dev/null
# GNU timeout membuat process group sendiri untuk client docker:
# bunuh client-nya eksplisit (simulasi host client SIGKILL).
for p in $(pgrep -f 'docker exec.*a38-stub-sleep' 2>/dev/null); do kill -9 "$p" 2>/dev/null; echo "host client docker pid=$p SIGKILL"; done
sleep 1
flock -n "$LOCK" -c true; ck "flock host bebas sesudah wrapper/client SIGKILL" $?
OUT=$("$CRONWRAP" worker 2>&1); echo "$OUT"
echo "$OUT" | grep -q 'FENCE-ACTIVE'; ck "tick cron berikutnya dilewati fence (bukan flock)" $?
SUPENV=(); sup 5 2 a38-stub-ok.php >/dev/null 2>&1; [ $? -eq 126 ]; ck "writer ditolak fence sesudah host kill" $?
/usr/local/bin/paylist-staging-requeue.sh --container "$CTR" --dir "$DIR" -- --outbox=999999999 --actor=a38 --reason=uji-fence >/dev/null 2>&1; [ $? -eq 126 ]; ck "requeue wrapper ditolak fence sesudah host kill" $?
bash /usr/local/bin/paylist-staging-deploy.sh --lock "$LOCK" --mode deploy --wait 5 --container "$CTR" --backup-dir /usr/local/app/app-warganet-staging/backup-audit43-20261213 --bak-tag audit43 --spec /tmp/a38-spec-idem.txt --fence-php "$DIR/paylist_fence.php" --no-smoke >/dev/null 2>&1; [ $? -eq 6 ]; ck "deploy ditolak fence sesudah host kill" $?
# Supervisor container tetap menegakkan deadline 6+grace2.
for i in $(seq 1 12); do fence_status >/dev/null 2>&1 && break; sleep 2; done
fence_status >/dev/null; ck "supervisor membersihkan fence container sesudah deadline" $?
dexec "$CTR" test ! -e /tmp/a38-marker-hostkill; ck "marker host-kill tidak tertulis" $?
[ -e "$HOST_FENCE" ]; ck "fence host tetap kotor sampai clear-verify" $?
OUT=$("$CRONWRAP" worker 2>&1); echo "$OUT"
echo "$OUT" | grep -q 'FENCE-ACTIVE'; ck "tick tetap dilewati fence host kotor" $?
clear_verify; ck "clear-verify host-kill" $?
[ ! -e "$HOST_FENCE" ]; ck "fence host bersih sesudah clear-verify" $?

intent_on
echo "--- 8 deploy fence sukses (idempotent) ---"
bash /usr/local/bin/paylist-staging-deploy.sh --lock "$LOCK" --mode deploy --wait 30 --container "$CTR" --backup-dir /usr/local/app/app-warganet-staging/backup-audit43-20261213 --bak-tag audit43 --spec /tmp/a38-spec-idem.txt --fence-php "$DIR/paylist_fence.php" --no-smoke; rc=$?
[ "$rc" -eq 0 ]; ck "deploy idempotent fence rc0" $?
fence_status >/dev/null; ck "fence bersih sesudah deploy" $?
[ ! -e "$HOST_FENCE" ] && [ ! -e "$INTENT" ]; ck "fence host + intent bersih sesudah deploy" $?

echo "--- 9 backlog berkelanjutan + progres watchdog terbatas ---"
dexec "$CTR" sh -c 'rm -f /tmp/a38-counter /tmp/a38-heartbeat'
for round in 1 2 3 4; do
  SUPENV=(-e PAYLIST_A38_COUNTER=/tmp/a38-counter); sup 10 2 a38-stub-backlog.php || break
  SUPENV=(-e PAYLIST_A38_HEARTBEAT=/tmp/a38-heartbeat); sup 10 2 a38-stub-watchdog.php || break
  fence_status >/dev/null || break
done
COUNT=$(dexec "$CTR" cat /tmp/a38-counter 2>/dev/null || echo 0)
HB=$(dexec "$CTR" sh -c 'wc -l < /tmp/a38-heartbeat' 2>/dev/null || echo 0)
echo "backlog counter=$COUNT heartbeat=$HB"
[ "$COUNT" -eq 8 ]; ck "backlog progres terbatas tepat 2/tick x4" $?
[ "$HB" -eq 4 ]; ck "watchdog progres tiap sela backlog (4/4)" $?

intent_off
echo "--- 10 intent deploy contention ---"
( flock -x "$LOCK" sleep 12 ) &
HOLDER=$!
sleep 1
bash /usr/local/bin/paylist-staging-deploy.sh --lock "$LOCK" --mode deploy --wait 30 --container "$CTR" --backup-dir /usr/local/app/app-warganet-staging/backup-audit43-20261213 --bak-tag audit43 --spec /tmp/a38-spec-idem.txt --fence-php "$DIR/paylist_fence.php" --no-smoke > /tmp/a38-deploy-intent.log 2>&1 &
DEPLOYJOB=$!
sleep 2
[ -e "$INTENT" ]; ck "intent deploy terpasang selagi menunggu flock" $?
OUT=$("$CRONWRAP" worker 2>&1); echo "$OUT"
echo "$OUT" | grep -q 'intent deploy'; ck "tick cron dilewati intent (tidak menyalip deploy)" $?
wait $DEPLOYJOB; rc=$?
cat /tmp/a38-deploy-intent.log
[ "$rc" -eq 0 ]; ck "deploy memperoleh lock sesudah holder, rc0" $?
[ ! -e "$INTENT" ]; ck "intent bersih sesudah deploy" $?
wait $HOLDER 2>/dev/null
OUT=$("$CRONWRAP" watchdog 2>&1); rc=$?; echo "$OUT"
echo "$OUT" | grep -q 'verified_quiescence=1'; ck "tick watchdog nyata jalan lagi sesudah deploy" $?
fence_status >/dev/null; ck "fence bersih akhir intent test" $?
[ ! -e "$HOST_FENCE" ]; ck "fence host bersih akhir" $?

intent_off
echo "--- cleanup stub ---"
dexec "$CTR" sh -c 'rm -f /tmp/a38-stub-*.php /tmp/a38-marker-* /tmp/a38-counter /tmp/a38-heartbeat'
no_stub_procs; ck "tidak ada proses stub tersisa" $?
echo "HASIL warganet: PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
