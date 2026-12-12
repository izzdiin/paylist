#!/bin/bash
# Instalasi Audit39-P1 D21 staging saja, di host staging.
# Pakai: install-a39.sh CTR DIR RELDIR BACKUP SUPFILE CRONSCRIPT PORT
# Backup .bak di luar webroot sebelum ubah berkas; flock+intent
# menahan tick cron; fence wajib absen sebelum/sesudah.
set -eu
CTR="$1"; DIR="$2"; RELDIR="$3"; BACKUP="$4"; SUPFILE="$5"; CRONSCRIPT="$6"; PORT="$7"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
cd /root/a39-p1
mkdir -p "$BACKUP"
# Tunggu fence absen (tick berjalan), lalu intent+flock.
for i in $(seq 1 35); do
  if [ ! -e /var/lock/paylist-staging-fence.host ] && \
     docker exec "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1; then break; fi
  sleep 2
done
[ ! -e /var/lock/paylist-staging-fence.host ] || { echo "FENCE host aktif — instalasi ditolak"; exit 6; }
docker exec "$CTR" php "$DIR/paylist_fence.php" status
printf 'install-a39p1 pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT"
exec 9>"$LOCK"
flock -w 120 9 || { echo "LOCK-BUSY instalasi ditolak"; rm -f "$INTENT"; exit 3; }
cleanup() { rm -f "$INTENT"; }
trap cleanup EXIT
# Cek ulang di bawah flock: pekerjaan lain tidak sedang memakai berkas.
[ ! -e /var/lock/paylist-staging-fence.host ] || { echo "FENCE host muncul — instalasi ditolak"; exit 6; }
docker exec "$CTR" php "$DIR/paylist_fence.php" status

echo "=== SHA sebelum ==="
docker exec "$CTR" sha256sum "$DIR/paylist_fence.php" "$DIR/$SUPFILE"
sha256sum "/usr/local/bin/$CRONSCRIPT" /usr/local/bin/paylist-staging-fence.sh \
  /usr/local/bin/paylist-staging-requeue.sh /usr/local/bin/paylist-staging-deploy.sh
ls -l /usr/local/bin/paylist-run-lib.sh 2>/dev/null || echo "paylist-run-lib.sh belum ada (install-new)"

echo "=== backup .bak luar webroot: $BACKUP ==="
for f in paylist_fence.php "$SUPFILE"; do
  docker cp "$CTR:$DIR/$f" "$BACKUP/$f.bak-a39p1-pre"
done
for f in "$CRONSCRIPT" paylist-staging-fence.sh paylist-staging-requeue.sh \
         paylist-staging-deploy.sh paylist-run-lib.sh; do
  [ -f "/usr/local/bin/$f" ] && cp -a "/usr/local/bin/$f" "$BACKUP/$f.bak-a39p1-pre" || true
done
ls -la "$BACKUP"

echo "=== php -l + bash -n patch ==="
docker exec "$CTR" sh -c "rm -rf /tmp/a39-lint && mkdir -p /tmp/a39-lint"
for f in paylist_fence.php "patched/$SUPFILE" stubs/*.php; do
  docker cp "$f" "$CTR:/tmp/a39-lint/$(basename "$f")"
  docker exec "$CTR" chmod 644 "/tmp/a39-lint/$(basename "$f")"
  docker exec -u www-data "$CTR" php -l "/tmp/a39-lint/$(basename "$f")"
done
docker exec "$CTR" rm -rf /tmp/a39-lint
for f in host/*.sh drive-a39.sh install-a39.sh; do bash -n "$f"; echo "bash -n OK $f"; done

echo "=== install container (tmp+rename, www-data 644) ==="
for f in paylist_fence.php "$SUPFILE"; do
  src="paylist_fence.php"; [ "$f" = "$SUPFILE" ] && src="patched/$SUPFILE"
  docker cp "$src" "$CTR:/tmp/a39-$f.new"
  docker exec "$CTR" sh -c 'cp "$1" "$2" && chown www-data:www-data "$2" && chmod 644 "$2" && mv "$2" "$3" && rm -f "$1"' \
    _ "/tmp/a39-$f.new" "$DIR/.$f.a39tmp" "$DIR/$f"
done
echo "=== install host wrapper + lib ==="
install -m 0755 host/paylist-run-lib.sh /usr/local/bin/paylist-run-lib.sh
install -m 0755 "host/$CRONSCRIPT" "/usr/local/bin/$CRONSCRIPT"
install -m 0755 host/paylist-staging-fence.sh /usr/local/bin/paylist-staging-fence.sh
install -m 0755 host/paylist-staging-requeue.sh /usr/local/bin/paylist-staging-requeue.sh
install -m 0755 host/paylist-staging-deploy.sh /usr/local/bin/paylist-staging-deploy.sh

echo "=== SHA sesudah + verifikasi ==="
docker exec "$CTR" sha256sum "$DIR/paylist_fence.php" "$DIR/$SUPFILE"
sha256sum "/usr/local/bin/$CRONSCRIPT" /usr/local/bin/paylist-run-lib.sh \
  /usr/local/bin/paylist-staging-fence.sh /usr/local/bin/paylist-staging-requeue.sh \
  /usr/local/bin/paylist-staging-deploy.sh
for f in paylist_fence.php "$SUPFILE"; do
  docker exec -u www-data "$CTR" php -l "$DIR/$f"
done
docker exec "$CTR" php "$DIR/paylist_fence.php" status
[ ! -e /var/lock/paylist-staging-fence.host ] && echo "FENCE-ABSENT host"
echo -n "fence via web (harus 403): "
curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 "http://127.0.0.1:$PORT/$RELDIR/paylist_fence.php"
echo -n "supervisor via web (harus 403): "
curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 "http://127.0.0.1:$PORT/$RELDIR/$SUPFILE"
echo -n "notify POST kosong (harus 401): "
curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 -X POST -H 'Content-Type: application/json' -d '{}' "http://127.0.0.1:$PORT/$RELDIR/notify.php"
echo "INSTALL-OK $CTR"
