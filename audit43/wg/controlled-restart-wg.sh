#!/bin/bash
# Audit43 controlled restart warganet-staging (host laptopgrt2).
# Fence kotor sah via job stub exit125 -> recreate container ID baru
# (clone config persis, env image-default saja) -> clear-verify
# restart old/new persis + rekonsiliasi. Intent+singlewriter dipegang
# selama proses; cron dilewati.
set -u
CTR=warganet-staging
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
FENCE_PHP=/var/www/html/paylist/paylist_fence.php
PASS=0; FAIL=0
ck() { if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; fi; }
touch "$INTENT"
exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
cleanup_lock() { flock -u 8; exec 8>&-; rm -f "$INTENT"; }
for i in $(seq 1 30); do
  if [ ! -f /var/lock/paylist-staging-fence.host ] && docker exec $CTR php $FENCE_PHP status >/dev/null 2>&1; then break; fi
  sleep 2
done
OLD_ID=$(docker inspect -f '{{.Id}}' $CTR)
echo "OLD_ID=$OLD_ID"
docker inspect -f 'old image={{.Config.Image}} created={{.Created}} restart={{.HostConfig.RestartPolicy.Name}}' $CTR
# Simpan inspect lama di host saja (rollback), mode 600, tidak diterbitkan.
docker inspect $CTR > /root/a43-work/inspect-warganet-staging-old.json
chmod 600 /root/a43-work/inspect-warganet-staging-old.json
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 http://127.0.0.1:3110/)
echo "smoke awal http=$code"; [ "$code" = "302" ]; ck "smoke awal 302" $?

echo "--- buat fence kotor sah: job stub leader-child exit125 ---"
. /usr/local/bin/paylist-run-lib.sh
export PRL_CTR=warganet-staging PRL_DIR=/var/www/html/paylist
export PRL_HTML_SRC=/usr/local/app/app-warganet-staging/html
export PRL_EXTRA_MOUNT="" PRL_SUPERVISOR=/var/www/html/paylist/worker_supervisor.php
export PRL_LABEL=a43restart PRL_HOST_TIMEOUT=30
export PRL_TEST_ENV="PAYLIST_SUPERVISOR_ALLOW_TEST=1 PAYLIST_A38_MARKER=/tmp/a38-marker-leader"
export PRL_TEST_MOUNT="/root/a43-work/d21/stubs/a38-stub-leader-child.php:/tmp/a38-stub-leader-child.php"
prl_run_job --timeout=20 --grace=2 --label=a43restart -- /tmp/a38-stub-leader-child.php
rc=$?; echo "prl_run_job rc=$rc"
[ "$rc" -eq 125 ]; ck "job stub abnormal exit125, tanpa ack" $?
/usr/local/bin/paylist-staging-fence.sh status --container $CTR --fence-php $FENCE_PHP; [ $? -eq 6 ]; ck "fence host+container kotor sesudah job abnormal" $?

echo "--- negatif: clear-verify restart ID salah ditolak ---"
/usr/local/bin/paylist-staging-fence.sh clear-verify --container $CTR --fence-php $FENCE_PHP \
  --confirm-quiescent --expect-old-container-id "$OLD_ID" \
  --expect-new-container-id "0000000000000000000000000000000000000000000000000000000000000000" \
  --reconcile-uncertain-effects="audit43 negatif target salah" 2>&1
[ $? -eq 125 ]; ck "clear restart new-id salah ditolak 125" $?
[ -f /var/lock/paylist-staging-fence.host ]; ck "fence host tetap kotor sesudah negatif" $?

echo "--- recreate container terkendali (clone config persis) ---"
docker stop -t 20 $CTR
docker rename $CTR warganet-staging-a43-old
python3 - <<'PY'
import json, subprocess, sys
old = json.load(open('/root/a43-work/inspect-warganet-staging-old.json'))[0]
cfg, host = old['Config'], old['HostConfig']
args = ['docker','create','--name','warganet-staging',
        '--restart', host['RestartPolicy']['Name'],
        '--network','staging-net',
        '-p','3110:80',
        '-v','/usr/local/app/app-warganet-staging/html:/var/www/html']
for h in host.get('ExtraHosts') or []:
    args += ['--add-host', h]
for d in host.get('Dns') or []:
    args += ['--dns', d]
# Env hanya default image (terverifikasi kunci saja); salin persis
# agar perilaku identik, tanpa mencetak nilainya.
for e in cfg.get('Env') or []:
    args += ['-e', e]
args += [cfg['Image']] + (cfg.get('Cmd') or [])
r = subprocess.run(args, capture_output=True, text=True)
print('create rc=', r.returncode, 'new_id=', r.stdout.strip())
if r.returncode: print(r.stderr); sys.exit(1)
PY
[ $? -eq 0 ]; ck "container baru terbuat clone config" $?
docker start $CTR >/dev/null; ck "container baru start" $?
NEW_ID=$(docker inspect -f '{{.Id}}' $CTR)
echo "NEW_ID=$NEW_ID"
[ "$NEW_ID" != "$OLD_ID" ] && [ ${#NEW_ID} -eq 64 ]; ck "ID baru berbeda dan 64 hex" $?
for i in $(seq 1 30); do
  code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 http://127.0.0.1:3110/ || echo 000)
  [ "$code" = "302" ] && break; sleep 2
done
echo "smoke container baru http=$code"; [ "$code" = "302" ]; ck "smoke container baru 302" $?
docker exec $CTR php $FENCE_PHP status; ck "fence container baru absen (namespace lama hancur)" $?
[ -f /var/lock/paylist-staging-fence.host ]; ck "fence host tetap kotor sebelum clear-verify restart" $?
docker exec $CTR sha256sum /var/www/html/paylist/worker_supervisor.php /var/www/html/paylist/paylist_match.php

echo "--- rekonsiliasi efek tak pasti ---"
docker cp /root/a43-work/harness-a42-wg.php $CTR:/tmp/a43-harness-a42.php
docker exec $CTR chmod 644 /tmp/a43-harness-a42.php
docker exec $CTR php /tmp/a43-harness-a42.php state | tee /root/a43-work/logs/state-sesudah-restart.log
grep -q '918logged=3 outbox=0 prov=0' /root/a43-work/logs/state-sesudah-restart.log; ck "918 logged 3, outbox/prov 0 sesudah restart" $?
grep -q '"spent":\[61,"115932722886"\]' /root/a43-work/logs/state-sesudah-restart.log; ck "klaim nonfixture tak berubah sesudah restart" $?
grep -q '"log918":"c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19"' /root/a43-work/logs/state-sesudah-restart.log; ck "hash log 918/919/920 tak berubah" $?

echo "--- negatif old-id salah, lalu clear-verify restart sah ---"
/usr/local/bin/paylist-staging-fence.sh clear-verify --container $CTR --fence-php $FENCE_PHP \
  --confirm-quiescent \
  --expect-old-container-id "1111111111111111111111111111111111111111111111111111111111111111" \
  --expect-new-container-id "$NEW_ID" \
  --reconcile-uncertain-effects="audit43 negatif old salah" 2>&1
[ $? -eq 125 ]; ck "clear restart old-id salah ditolak 125" $?
/usr/local/bin/paylist-staging-fence.sh clear-verify --container $CTR --fence-php $FENCE_PHP \
  --confirm-quiescent --expect-old-container-id "$OLD_ID" --expect-new-container-id "$NEW_ID" \
  --reconcile-uncertain-effects="audit43 controlled restart: job stub sintetis leader-child exit125 terkandung supervisor, marker tidak tertulis, outbox/prov 0, log 918/919/920 logged hash tak berubah, klaim nonfixture 61 crc tak berubah, tidak ada efek uang/WA/email/antrean; container lama dihentikan+rename, baru clone config persis"
rc=$?; echo "clear-verify restart rc=$rc"
[ "$rc" -eq 0 ]; ck "clear-verify restart old/new persis + rekonsiliasi" $?
/usr/local/bin/paylist-staging-fence.sh status --container $CTR --fence-php $FENCE_PHP; ck "fence host+container bersih sesudah clear" $?
cleanup_lock
echo "--- tick watchdog nyata sesudah restart ---"
OUT=$(/usr/local/bin/paylist-wg-cron.sh watchdog 2>&1); echo "$OUT"
echo "$OUT" | grep -q 'verified_quiescence=1'; ck "watchdog nyata jalan lagi sesudah restart" $?
echo "container lama rollback: $(docker inspect -f '{{.Id}} {{.State.Status}}' warganet-staging-a43-old)"
echo "HASIL CONTROLLED-RESTART: PASS=$PASS FAIL=$FAIL OLD_ID=$OLD_ID NEW_ID=$NEW_ID"
[ "$FAIL" -eq 0 ]
