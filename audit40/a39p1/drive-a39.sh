#!/bin/bash
# Drive uji stub sintetis Audit39-P1 D21 — jalan di HOST staging.
# Pakai: drive-a39.sh CTR DIR_CONTAINER HTML_SRC EXTRA_MOUNT SUPFILE STYLE
# STYLE=dev2|wg. Tanpa produksi/router nyata/antrean lama/DB.
set -u
CTR="$1"; DIR="$2"; HTML="$3"; EXTRA="$4"; SUPFILE="$5"; STYLE="$6"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
# shellcheck source=/usr/local/bin/paylist-run-lib.sh
. /usr/local/bin/paylist-run-lib.sh || { echo "lib tidak terbaca"; exit 125; }
PASS=0; FAIL=0
ok()   { PASS=$((PASS+1)); echo "PASS $1"; }
bad()  { FAIL=$((FAIL+1)); echo "FAIL $1"; }
chk()  { if [ "$2" -eq 0 ]; then ok "$1"; else bad "$1"; fi; }
eq()   { [ "$2" = "$3" ]; chk "$1 (dapat=$2 harap=$3)" $?; }

export PRL_CTR="$CTR" PRL_DIR="$DIR" PRL_HTML_SRC="$HTML"
export PRL_EXTRA_MOUNT="$EXTRA" PRL_SUPERVISOR="$DIR/$SUPFILE"
export PRL_LABEL=test-a39 PRL_HOST_TIMEOUT=30

sup_args() { # $1=deadline $2=stubbasename
  if [ "$STYLE" = dev2 ]; then echo "--deadline=$1 --grace=2 -- php /tmp/$2";
  else echo "--timeout=$1 --grace=2 --label=test-a39 -- /tmp/$2"; fi
}
run_stub() { # $1=deadline $2=stubbasename $3=extra-test-env
  export PRL_TEST_ENV="PAYLIST_SUPERVISOR_ALLOW_TEST=1 ${3:-}"
  export PRL_TEST_MOUNT="/tmp/a39-stubs/$2:/tmp/$2:ro"
  # shellcheck disable=SC2046
  ( flock -w 60 9 || exit 3; prl_run_job $(sup_args "$1" "$2") ) 9>"$LOCK"
}
fence_absent() {
  [ "$(prl_host_fence_state)" = absent ] && \
  docker exec "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1
}
fence_dirty() { [ "$(prl_host_fence_state)" = ok ]; }
ctr_id=$(prl_container_id "$CTR")
echo "drive-a39 ctr=$CTR id=$ctr_id style=$STYLE $(date -Is)"

# Tunggu tick berjalan selesai, lalu intent menahan tick baru.
for i in $(seq 1 35); do fence_absent && break; sleep 2; done
fence_absent; chk "awal fence host+container absen" $?
printf 'drive-a39 pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT"
cleanup() { rm -f "$INTENT"; rm -rf /tmp/a39-stubs /tmp/a39-fakeproc; }
trap cleanup EXIT
mkdir -p /tmp/a39-stubs
cp "$(dirname "$0")/stubs/"*.php /tmp/a39-stubs/

gen0=$(cat "$PRL_GEN_FILE" 2>/dev/null || echo 0)
echo "generasi awal=$gen0"

# 1. Normal ack cocok -> clear
out=$(run_stub 10 a39-stub-ok.php 2>&1); rc=$?; echo "$out"
eq "stub normal rc0" "$rc" 0
fence_absent; chk "stub normal fence dibersihkan sesudah ack" $?
gen1=$(cat "$PRL_GEN_FILE"); [ "$gen1" -gt "$gen0" ]; chk "generasi monotonik naik $gen0->$gen1" $?

# 2. Exit normal bukan nol + ack -> clear, rc diteruskan
out=$(run_stub 10 a39-stub-exit7.php 2>&1); rc=$?; echo "$out"
eq "stub exit7 rc diteruskan" "$rc" 7
fence_absent; chk "stub exit7 fence dibersihkan sesudah ack" $?

# 3. Orphan cepat reparented/new-session -> 125, marker tidak ada
out=$(run_stub 10 a39-stub-orphan.php 2>&1); rc=$?; echo "$out"
eq "orphan cepat rc125" "$rc" 125
fence_dirty; chk "orphan fence host kotor (tanpa clear ketiadaan)" $?
ack_dir=$(prl_host_fence_get ack_dir)
sleep 9
[ ! -e "$ack_dir/orphan-marker" ]; chk "orphan marker tidak tertulis sesudah 9dtk" $?
[ ! -e "$ack_dir/ack.json" ]; chk "orphan tanpa ack positif" $?

# 3b. Bypass saat fence kotor: requeue/deploy/direct/cron
out=$(/usr/local/bin/paylist-staging-requeue.sh --container "$CTR" --dir "$DIR" -- --outbox=1 --actor=a39 --reason=uji-bypass 2>&1); rc=$?; echo "$out"
eq "bypass requeue wrapper saat kotor rc126" "$rc" 126
sha_fence=$(docker exec "$CTR" sha256sum "$DIR/paylist_fence.php" | cut -d' ' -f1)
rel_fence="${DIR#/var/www/html/}/paylist_fence.php"
printf '%s|%s|%s|/root/a39-p1/paylist_fence.php|0\n' "$rel_fence" "$sha_fence" "$sha_fence" > /tmp/a39-spec.txt
out=$(/usr/local/bin/paylist-staging-deploy.sh --lock "$LOCK" --mode deploy --wait 30 \
  --container "$CTR" --backup-dir /tmp/a39-backup --bak-tag a39 \
  --spec /tmp/a39-spec.txt --fence-php "$DIR/paylist_fence.php" --no-smoke 2>&1); rc=$?; echo "$out"
eq "bypass deploy saat kotor rc6" "$rc" 6
sha_after=$(docker exec "$CTR" sha256sum "$DIR/paylist_fence.php" | cut -d' ' -f1)
eq "deploy ditolak tanpa tulis SHA tetap" "$sha_after" "$sha_fence"
docker exec "$CTR" php "$DIR/mikrotik_requeue.php" --outbox=1 --actor=a39 --reason=uji >/dev/null 2>&1; rc=$?
eq "requeue langsung container rc126" "$rc" 126
docker exec "$CTR" php "$DIR/effect_worker.php" >/dev/null 2>&1; rc=$?
eq "worker langsung rc126" "$rc" 126
if [ "$STYLE" = dev2 ]; then
  docker exec "$CTR" php "$DIR/$SUPFILE" --deadline=5 --grace=1 -- php effect_worker.php >/dev/null 2>&1; rc=$?
else
  docker exec "$CTR" php "$DIR/$SUPFILE" --timeout=5 --grace=1 --label=effect -- effect_worker.php >/dev/null 2>&1; rc=$?
fi
eq "supervisor langsung tanpa konteks host rc126" "$rc" 126
cron_script=/usr/local/bin/paylist-dev2-cron.sh; [ "$STYLE" = wg ] && cron_script=/usr/local/bin/paylist-wg-cron.sh
rm -f "$INTENT"
out=$("$cron_script" worker 2>&1); rc=$?; echo "$out"
printf 'drive-a39 pid=%s\n' "$$" > "$INTENT"
eq "cron tick saat kotor dilewati rc0" "$rc" 0
printf '%s' "$out" | grep -q FENCE-ACTIVE; chk "cron tick FENCE-ACTIVE" $?

# 3c. Clear-verify target salah / tanpa rekonsiliasi ditolak
out=$(/usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
  --fence-php "$DIR/paylist_fence.php" --confirm-quiescent \
  --expect-container-id 0000000000000000000000000000000000000000000000000000000000000000 \
  --reconcile-uncertain-effects="uji target salah" 2>&1); rc=$?; echo "$out"
eq "clear-verify target salah rc125" "$rc" 125
fence_dirty; chk "target salah fence tetap kotor" $?
out=$(/usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
  --fence-php "$DIR/paylist_fence.php" --confirm-quiescent \
  --expect-container-id "$ctr_id" 2>&1); rc=$?; echo "$out"
eq "clear-verify tanpa ack/rekonsiliasi rc125" "$rc" 125
fence_dirty; chk "tanpa rekonsiliasi fence tetap kotor" $?
out=$(/usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
  --fence-php "$DIR/paylist_fence.php" --confirm-quiescent \
  --expect-container-id "$ctr_id" \
  --reconcile-uncertain-effects="stub orphan sintetis, marker absen, tidak ada efek DB" 2>&1); rc=$?; echo "$out"
eq "clear-verify isolasi+rekonsiliasi rc0" "$rc" 0
fence_absent; chk "pemulihan fence bersih" $?

# 4. Exit abnormal 125 tanpa ack + ack salah ditanam
out=$(run_stub 10 a39-stub-exit125.php 2>&1); rc=$?; echo "$out"
eq "stub exit125 rc125" "$rc" 125
fence_dirty; chk "exit abnormal fence kotor" $?
ack_dir=$(prl_host_fence_get ack_dir); gen=$(prl_host_fence_get generation)
[ ! -e "$ack_dir/ack.json" ]; chk "exit abnormal tanpa ack" $?
# Tanam ack generasi salah: recovery tanpa rekonsiliasi wajib gagal.
python3 - "$ack_dir/ack.json" "$gen" "$ctr_id" <<'PY'
import json,sys
json.dump({"v":39,"token_hash":"0"*64,"generation":int(sys.argv[2])+999,
 "label":"test-a39","exit":0,"container_id":sys.argv[3],
 "job_name":"paylist-job-salah","verified_quiescence":1},open(sys.argv[1],"w"))
PY
out=$(/usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
  --fence-php "$DIR/paylist_fence.php" --confirm-quiescent \
  --expect-container-id "$ctr_id" 2>&1); rc=$?; echo "$out"
eq "ack token/generasi salah recovery rc125" "$rc" 125
fence_dirty; chk "ack salah fence tetap kotor" $?
out=$(/usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
  --fence-php "$DIR/paylist_fence.php" --confirm-quiescent \
  --expect-container-id "$ctr_id" \
  --reconcile-uncertain-effects="stub exit125 sintetis tanpa efek" 2>&1); rc=$?; echo "$out"
eq "exit abnormal isolasi+rekonsiliasi rc0" "$rc" 0
fence_absent; chk "pemulihan sesudah exit abnormal" $?

# 4b. Unit verifikasi ack: semua field salah ditolak
mkdir -p /tmp/a39-ackunit
python3 - <<'PY'
import json,hashlib
th=hashlib.sha256(b"token-uji").hexdigest()
base={"v":39,"token_hash":th,"generation":42,"label":"effect","exit":0,
 "container_id":"a"*64,"job_name":"paylist-job-42-x","verified_quiescence":1}
json.dump(base,open("/tmp/a39-ackunit/ok.json","w"))
for k,v in [("token_hash","0"*64),("generation",43),("label","alert"),
            ("exit",7),("container_id","b"*64),("job_name","paylist-job-43-x"),
            ("verified_quiescence",0)]:
    d=dict(base); d[k]=v
    json.dump(d,open(f"/tmp/a39-ackunit/bad-{k}.json","w"))
PY
th=$(printf 'token-uji' | sha256sum | cut -d' ' -f1)
prl_verify_ack /tmp/a39-ackunit/ok.json "$th" 42 effect 0 "$(printf 'a%.0s' $(seq 64))" paylist-job-42-x
chk "unit ack cocok diterima" $?
for k in token_hash generation label exit container_id job_name verified_quiescence; do
  prl_verify_ack "/tmp/a39-ackunit/bad-$k.json" "$th" 42 effect 0 "$(printf 'a%.0s' $(seq 64))" paylist-job-42-x
  [ $? -ne 0 ]; chk "unit ack $k salah ditolak" $?
done
rm -rf /tmp/a39-ackunit

# 5. Start terlambat melewati batas host (sebelum acquire/spawn)
export PRL_START_BY_OVERRIDE=$(( $(date +%s) - 5 ))
out=$(run_stub 10 a39-stub-ok.php 2>&1); rc=$?; echo "$out"
unset PRL_START_BY_OVERRIDE
eq "start terlambat rc125" "$rc" 125
printf '%s' "$out" | grep -q LATE-START-REFUSED; chk "start terlambat log LATE-START-REFUSED" $?
fence_dirty; chk "start terlambat fence kotor tanpa ack" $?
out=$(/usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
  --fence-php "$DIR/paylist_fence.php" --confirm-quiescent \
  --expect-container-id "$ctr_id" \
  --reconcile-uncertain-effects="stub tidak pernah start, tanpa efek" 2>&1); rc=$?; echo "$out"
eq "start terlambat pemulihan rc0" "$rc" 0

# 6. Visibilitas proc parsial: entri rusak = bukti tidak cukup
mkdir -p /tmp/a39-fakeproc/self /tmp/a39-fakeproc/999
printf '1 (php) S 0 1 1 0 -1 0 0 0 0 0 0 0 0 0 0 0 0 0 100 0\n' > /tmp/a39-fakeproc/self/stat
printf 'rusak-tidak-utuh\n' > /tmp/a39-fakeproc/999/stat
printf '1\n' > /tmp/a39-fakeproc/cgroup.procs
export PRL_TEST_MOUNT2="/tmp/a39-fakeproc:/tmp/a39-fakeproc:ro"
out=$(run_stub 10 a39-stub-ok.php "PAYLIST_FENCE_PROC_ROOT=/tmp/a39-fakeproc PAYLIST_FENCE_CGROUP_PROCS=/tmp/a39-fakeproc/cgroup.procs" 2>&1); rc=$?; echo "$out"
unset PRL_TEST_MOUNT2
eq "proc parsial rc125 anak tidak dimulai" "$rc" 125
fence_dirty; chk "proc parsial fence kotor" $?
out=$(/usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
  --fence-php "$DIR/paylist_fence.php" --confirm-quiescent \
  --expect-container-id "$ctr_id" \
  --reconcile-uncertain-effects="stub tidak start karena bukti proc parsial sintetis" 2>&1); rc=$?; echo "$out"
eq "proc parsial pemulihan rc0" "$rc" 0

# 6b. ENOENT vs rusak/tak terbaca pada fence container
docker exec -e PAYLIST_SUPERVISOR_ALLOW_TEST=1 -e PAYLIST_FENCE_PATH=/tmp/a39-fence-absent.json \
  "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1; rc=$?
eq "fence ENOENT status rc0" "$rc" 0
docker exec "$CTR" sh -c 'printf "bukan-json" > /tmp/a39-fence-corrupt.json; mkdir -p /tmp/a39-fence-dir.json'
docker exec -e PAYLIST_SUPERVISOR_ALLOW_TEST=1 -e PAYLIST_FENCE_PATH=/tmp/a39-fence-corrupt.json \
  "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1; rc=$?
eq "fence rusak status rc125 bukan absen" "$rc" 125
docker exec -e PAYLIST_SUPERVISOR_ALLOW_TEST=1 -e PAYLIST_FENCE_PATH=/tmp/a39-fence-dir.json \
  "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1; rc=$?
eq "fence tak terbaca status rc125 bukan absen" "$rc" 125
docker exec "$CTR" rm -rf /tmp/a39-fence-corrupt.json /tmp/a39-fence-dir.json

# 7. Client/wrapper mati: job selesai + ack, fence kotor,
#    pemulihan ack-recovery tanpa rekonsiliasi.
export PRL_TEST_ENV="PAYLIST_SUPERVISOR_ALLOW_TEST=1 PAYLIST_A39_SLEEP=6 PAYLIST_A39_MARKER=/run/paylist-job/sleep-marker"
export PRL_TEST_MOUNT="/tmp/a39-stubs/a39-stub-sleep.php:/tmp/a39-stub-sleep.php:ro"
cat > /tmp/a39-client.sh <<EOS
#!/bin/bash
. /usr/local/bin/paylist-run-lib.sh
export PRL_CTR="$CTR" PRL_DIR="$DIR" PRL_HTML_SRC="$HTML" PRL_EXTRA_MOUNT="$EXTRA"
export PRL_SUPERVISOR="$DIR/$SUPFILE" PRL_LABEL=test-a39 PRL_HOST_TIMEOUT=30
export PRL_TEST_ENV="$PRL_TEST_ENV" PRL_TEST_MOUNT="$PRL_TEST_MOUNT"
exec 9>"$LOCK"; flock -w 60 9 || exit 3
prl_run_job $(sup_args 20 a39-stub-sleep.php)
EOS
chmod +x /tmp/a39-client.sh
setsid /tmp/a39-client.sh > /tmp/a39-client.log 2>&1 &
client_pid=$!
# Tunggu job benar-benar running sebelum client dibunuh
# (docker create di SD lambat; membunuh sebelum start adalah
# skenario start-tertunda, bukan client-mati-saat-jalan).
for i in $(seq 1 40); do
  jid=$(prl_host_fence_get job_id)
  if [ -n "$jid" ]; then
    read -r jst _ <<< "$(prl_job_state "$jid")"
    [ "$jst" = "running" ] && break
  fi
  sleep 0.5
done
echo "job state sebelum client dibunuh: ${jst:-?}"
kill -KILL -"$client_pid" 2>/dev/null || kill -KILL "$client_pid" 2>/dev/null
wait "$client_pid" 2>/dev/null
echo "client wrapper dibunuh; log:"; cat /tmp/a39-client.log
ack_dir=$(prl_host_fence_get ack_dir)
for i in $(seq 1 20); do [ -f "$ack_dir/ack.json" ] && break; sleep 0.5; done
fence_dirty; chk "client mati fence tetap kotor sesudah job selesai" $?
[ -f "$ack_dir/ack.json" ]; chk "client mati ack positif tertulis job" $?
[ -f "$ack_dir/sleep-marker" ]; chk "client mati stub selesai di job" $?
out=$(/usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
  --fence-php "$DIR/paylist_fence.php" --confirm-quiescent \
  --expect-container-id "$ctr_id" 2>&1); rc=$?; echo "$out"
eq "pemulihan ack-recovery rc0 tanpa rekonsiliasi" "$rc" 0
fence_absent; chk "ack-recovery fence bersih" $?

# 8. Timeout host: kill job persis, fence kotor, marker absen
export PRL_HOST_TIMEOUT=3
out=$(run_stub 30 a39-stub-sleep.php "PAYLIST_A39_SLEEP=20 PAYLIST_A39_MARKER=/run/paylist-job/sleep-marker" 2>&1); rc=$?; echo "$out"
export PRL_HOST_TIMEOUT=30
eq "timeout host rc125" "$rc" 125
fence_dirty; chk "timeout fence kotor tanpa clear ketiadaan" $?
ack_dir=$(prl_host_fence_get ack_dir); job_id=$(prl_host_fence_get job_id)
[ ! -e "$ack_dir/sleep-marker" ]; chk "timeout marker tidak tertulis" $?
read -r job_status _ <<< "$(prl_job_state "$job_id")"
eq "timeout job persis ID exited" "$job_status" exited
out=$(/usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
  --fence-php "$DIR/paylist_fence.php" --confirm-quiescent \
  --expect-container-id "$ctr_id" \
  --reconcile-uncertain-effects="stub sleep sintetis dibunuh timeout, tanpa efek DB" 2>&1); rc=$?; echo "$out"
eq "timeout pemulihan isolasi+rekonsiliasi rc0" "$rc" 0

# 9. Deploy normal idempotent ack + SHA mismatch ack (tanpa tulis)
out=$(/usr/local/bin/paylist-staging-deploy.sh --lock "$LOCK" --mode deploy --wait 30 \
  --container "$CTR" --backup-dir /tmp/a39-backup --bak-tag a39 \
  --spec /tmp/a39-spec.txt --fence-php "$DIR/paylist_fence.php" --no-smoke 2>&1); rc=$?; echo "$out"
eq "deploy idempotent rc0" "$rc" 0
fence_absent; chk "deploy idempotent fence dibersihkan ack" $?
rel_worker="${DIR#/var/www/html/}/effect_worker.php"
sha_worker=$(docker exec "$CTR" sha256sum "$DIR/effect_worker.php" | cut -d' ' -f1)
sha_stub=$(sha256sum /root/a39-p1/stubs/a39-stub-ok.php | cut -d' ' -f1)
printf '%s|%s|%s|/root/a39-p1/stubs/a39-stub-ok.php|0\n' "$rel_worker" \
  0000000000000000000000000000000000000000000000000000000000000000 "$sha_stub" > /tmp/a39-spec-bad.txt
out=$(/usr/local/bin/paylist-staging-deploy.sh --lock "$LOCK" --mode deploy --wait 30 \
  --container "$CTR" --backup-dir /tmp/a39-backup --bak-tag a39 \
  --spec /tmp/a39-spec-bad.txt --fence-php "$DIR/paylist_fence.php" --no-smoke 2>&1); rc=$?; echo "$out"
eq "deploy SHA mismatch rc4" "$rc" 4
fence_absent; chk "deploy mismatch tanpa tulis fence dibersihkan ack" $?

# 10. Generasi rusak unit: fail-closed tanpa reset
mkdir -p /tmp/a39-genunit; printf 'rusak\n' > /tmp/a39-genunit/gen
( PRL_GEN_FILE=/tmp/a39-genunit/gen; prl_next_generation >/dev/null 2>&1 ); rc=$?
eq "generasi rusak rc125" "$rc" 125
eq "generasi rusak tidak di-reset" "$(cat /tmp/a39-genunit/gen)" rusak
rm -rf /tmp/a39-genunit /tmp/a39-spec.txt /tmp/a39-spec-bad.txt /tmp/a39-client.sh /tmp/a39-client.log
rm -rf /tmp/a39-backup

# 11. Pemulihan akhir normal
out=$(run_stub 10 a39-stub-ok.php 2>&1); rc=$?; echo "$out"
eq "pemulihan akhir stub normal rc0" "$rc" 0
fence_absent; chk "keadaan akhir fence absen" $?
gen_end=$(cat "$PRL_GEN_FILE")
[ "$gen_end" -gt "$gen1" ]; chk "generasi akhir monotonik $gen1->$gen_end" $?
docker ps -a --filter 'name=paylist-job-' --format '{{.Names}} {{.Status}}' | grep . && bad "sisa job container" || ok "tidak ada sisa job container"

echo "HASIL drive-a39 $CTR PASS=$PASS FAIL=$FAIL generasi=$gen0->$gen_end"
[ "$FAIL" -eq 0 ]
