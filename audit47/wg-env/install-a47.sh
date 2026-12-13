#!/bin/bash
# Audit47 wg: env stub WA loopback di definisi container + pewarisan
# allowlist ke job kanonis. Jalan di HOST laptopgrt2 saja.
set -u
CTR=warganet-staging
OLDNAME=warganet-staging-pre-a47-20261213
BACKUP=/usr/local/app/app-warganet-staging/backup-audit47-20261213
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
WORK=/root/a47-work
mkdir -p "$WORK/logs"
echo "MULAI A47 $(date -Is) host=$(hostname)"

# --- Preflight: abort bila pekerjaan lain / drift ---
[ -e /var/lock/paylist-staging-fence.host ] && { echo "ABORT fence host ada"; exit 3; }
[ -e "$INTENT" ] && { echo "ABORT intent ada (pekerjaan paralel?)"; ls -la "$INTENT"; exit 3; }
docker ps -a --format '{{.Names}}' | grep -q '^paylist-job' && { echo "ABORT sisa job container"; exit 3; }
docker ps -a --format '{{.Names}}' | grep -qx "$OLDNAME" && { echo "ABORT $OLDNAME sudah ada"; exit 3; }
CID=$(docker inspect -f '{{.Id}}' $CTR) || { echo "ABORT container tidak ada"; exit 3; }
echo "container_id_awal=$CID"
[ "$CID" = "694a33fd370d3d6d48816e2e8b20126bfa84afd6f1bb7ffe093c944d25af6caa" ] || { echo "ABORT ID container berubah dari audit46"; exit 3; }
IMG=$(docker inspect -f '{{.Image}}' $CTR); echo "image=$IMG"
[ "$IMG" = "sha256:faae0a736491f9cb33547d9204632f9b67a903966ceaf3bf2743d7d6c4f3fb96" ] || { echo "ABORT image berubah"; exit 3; }
SHA_LIB=$(sha256sum /usr/local/bin/paylist-run-lib.sh | cut -d' ' -f1); echo "runlib_sha_awal=$SHA_LIB"
[ "$SHA_LIB" = "83a5990ac80227517e46e5507b0eac66c0c7b81ebef546ca20fd6994dd4d92ab" ] || { echo "ABORT run-lib drift"; exit 3; }
sha256sum /root/a46-regresi/wg/a41/drive-wg.sh /root/a46-regresi/wg/a41/harness-wg.php /root/a46-regresi/state-probe.php /root/a46-regresi/per-row-nonfixture.php | tee "$WORK/logs/sha-tools-awal.log"
docker exec $CTR php /var/www/html/paylist/paylist_fence.php status || { echo "ABORT fence container tidak absen"; exit 3; }
docker cp /root/a46-regresi/state-probe.php $CTR:/tmp/a47-state-probe.php
docker cp /root/a46-regresi/per-row-nonfixture.php $CTR:/tmp/a47-per-row.php
docker exec $CTR php /tmp/a47-state-probe.php | tee "$WORK/logs/state-awal.log"
docker exec $CTR php /tmp/a47-per-row.php > "$WORK/logs/per-row-awal.log" 2>&1; grep -E "TOTAL|legacy|918" "$WORK/logs/per-row-awal.log"

# --- Backup .bak luar webroot sebelum ubah apa pun ---
mkdir -p "$BACKUP"; chmod 700 "$BACKUP"
cp -a /usr/local/bin/paylist-run-lib.sh "$BACKUP/paylist-run-lib.sh.bak"
cp -a /usr/local/bin/paylist-wg-cron.sh "$BACKUP/paylist-wg-cron.sh.bak"
docker inspect $CTR > "$BACKUP/warganet-staging.inspect.json.bak"; chmod 600 "$BACKUP/warganet-staging.inspect.json.bak"
sha256sum "$BACKUP"/*.bak | tee "$WORK/logs/backup-sha.log"
ls -la "$BACKUP"

# --- Lock singlewriter + intent ---
touch "$INTENT"
exec 8>"$LOCK"; flock -w 180 8 || { echo "LOCK-BUSY"; rm -f "$INTENT"; exit 3; }
echo "LOCK-OK"
# cek ulang di bawah lock
[ -e /var/lock/paylist-staging-fence.host ] && { echo "ABORT fence muncul"; flock -u 8; rm -f "$INTENT"; exit 3; }
docker exec $CTR php /var/www/html/paylist/paylist_fence.php status || { echo "ABORT fence container muncul"; flock -u 8; rm -f "$INTENT"; exit 3; }

rollback() {
  echo "ROLLBACK A47 $(date -Is)"
  docker rm -f $CTR >/dev/null 2>&1 || true
  docker rename "$OLDNAME" $CTR 2>/dev/null || true
  docker start $CTR >/dev/null 2>&1 || true
  cp -a "$BACKUP/paylist-run-lib.sh.bak" /usr/local/bin/paylist-run-lib.sh
  sleep 3; curl -s -o /dev/null -w 'rollback_smoke_root=%{http_code}\n' --max-time 10 http://127.0.0.1:3110/ || true
  flock -u 8; exec 8>&-; rm -f "$INTENT"
}

# --- Pasang run-lib patched (atomik, mode dipertahankan) ---
MODE=$(stat -c %a /usr/local/bin/paylist-run-lib.sh)
cp "$WORK/paylist-run-lib.patched.sh" /usr/local/bin/paylist-run-lib.sh.new-a47
bash -n /usr/local/bin/paylist-run-lib.sh.new-a47 || { echo "ABORT bash -n run-lib baru gagal"; rm -f /usr/local/bin/paylist-run-lib.sh.new-a47; flock -u 8; rm -f "$INTENT"; exit 1; }
chmod "$MODE" /usr/local/bin/paylist-run-lib.sh.new-a47
mv /usr/local/bin/paylist-run-lib.sh.new-a47 /usr/local/bin/paylist-run-lib.sh
echo "runlib_sha_baru=$(sha256sum /usr/local/bin/paylist-run-lib.sh | cut -d' ' -f1) mode=$MODE"

# --- Recreate container: definisi identik + env stub loopback ---
touch "$INTENT"
docker stop $CTR >/dev/null || { echo "ABORT docker stop gagal"; flock -u 8; rm -f "$INTENT"; exit 1; }
docker rename $CTR "$OLDNAME" || { echo "ABORT rename gagal"; docker start $CTR; flock -u 8; rm -f "$INTENT"; exit 1; }
echo "container lama berhenti, nama=$OLDNAME (rollback)"
if ! docker run -d --name $CTR --restart unless-stopped \
  --network staging-net --ip 172.21.0.2 --dns 172.21.0.1 \
  -p 3110:80 \
  -v /usr/local/app/app-warganet-staging/html:/var/www/html \
  --add-host wa.netter.my.id:127.0.0.1 \
  --add-host wawarga.netter.my.id:127.0.0.1 \
  -e PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send \
  "$IMG" > "$WORK/logs/docker-run.log" 2>&1; then
  cat "$WORK/logs/docker-run.log"; echo "docker run gagal"; rollback; exit 1
fi
echo "container_id_baru=$(docker inspect -f '{{.Id}}' $CTR)"
sleep 4
SMOKE=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 http://127.0.0.1:3110/)
echo "smoke_root=$SMOKE"
if [ "$SMOKE" != "302" ]; then echo "smoke gagal"; rollback; exit 1; fi

# --- Verifikasi definisi + egress loopback (tanpa WA live) ---
{
echo "== inspect ringkas =="
docker inspect $CTR --format 'Id={{.Id}} Image={{.Image}} Restart={{.HostConfig.RestartPolicy.Name}} NetMode={{.HostConfig.NetworkMode}} Dns={{json .HostConfig.Dns}} ExtraHosts={{json .HostConfig.ExtraHosts}} Binds={{json .HostConfig.Binds}} Ports={{json .HostConfig.PortBindings}}'
docker inspect $CTR --format '{{range $k,$v := .NetworkSettings.Networks}}{{$k}} ip={{$v.IPAddress}} gateway={{$v.Gateway}}{{println}}{{end}}'
echo "env PAYLIST_WA_GATEWAY_URL:"
docker inspect $CTR --format '{{range .Config.Env}}{{println .}}{{end}}' | grep '^PAYLIST_WA_GATEWAY_URL='
docker exec $CTR sh -c 'echo "getenv container: $PAYLIST_WA_GATEWAY_URL"'
echo "== resolusi gateway nyata (harap loopback) =="
docker exec $CTR getent hosts wa.netter.my.id wawarga.netter.my.id || true
echo "== probe TCP tanpa payload ke nama gateway + stub port (stub mati, harap refused) =="
docker exec $CTR php -r 'foreach([["wa.netter.my.id",443],["wawarga.netter.my.id",443],["127.0.0.1",18099]] as $t){$s=@fsockopen($t[0],$t[1],$e,$m,3); echo $t[0].":".$t[1]." ".($s?"TERHUBUNG":"ditolak errno=$e")."\n"; if($s) fclose($s);}'
echo "fence:"; docker exec $CTR php /var/www/html/paylist/paylist_fence.php status; echo fence_rc=$?
} | tee "$WORK/logs/verify-definisi.log"

docker cp /root/a46-regresi/state-probe.php $CTR:/tmp/a47-state-probe.php
docker cp /root/a46-regresi/per-row-nonfixture.php $CTR:/tmp/a47-per-row.php
docker exec $CTR php /tmp/a47-state-probe.php | tee "$WORK/logs/state-sesudah-recreate.log"
docker exec $CTR php /tmp/a47-per-row.php > "$WORK/logs/per-row-sesudah-recreate.log" 2>&1; grep -E "TOTAL|legacy|918" "$WORK/logs/per-row-sesudah-recreate.log"
grep -v "^db=" "$WORK/logs/per-row-awal.log" > /tmp/a47-pr-a; grep -v "^db=" "$WORK/logs/per-row-sesudah-recreate.log" > /tmp/a47-pr-b
diff /tmp/a47-pr-a /tmp/a47-pr-b && echo "PER-ROW-IDENTIK sesudah recreate"

flock -u 8; exec 8>&-; rm -f "$INTENT"
echo "LOCK-LEPAS"
echo "SELESAI A47 INSTALL $(date -Is)"
