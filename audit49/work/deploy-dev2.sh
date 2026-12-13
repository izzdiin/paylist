#!/bin/bash
# Audit49 deploy staging deV2 saja (host stbjkt). Produksi tidak disentuh.
set -eu
cd /root/a49-work
echo "MULAI DEPLOY DEV2 $(date -Is) host=$(hostname)"
sha256sum paylist-run-lib.a49.sh effect_outbox.a49.php kontak.a49.php qris_match.a49.php
bash -n paylist-run-lib.a49.sh && echo "bash -n run-lib OK"
for f in effect_outbox kontak qris_match; do
  docker cp "$f.a49.php" "deV2:/tmp/a49-$f.php"
  docker exec deV2 php -l "/tmp/a49-$f.php"
done
exec 9>/var/lock/paylist-staging-singlewriter.lock
flock -w 70 9 || { echo "GAGAL flock singlewriter"; exit 1; }
echo "flock singlewriter dipegang"
touch /var/lock/paylist-staging-deploy-intent
trap 'rm -f /var/lock/paylist-staging-deploy-intent' EXIT
[ ! -e /var/lock/paylist-staging-fence.host ] || { echo "GAGAL fence host ada"; exit 1; }
docker exec deV2 php /var/www/html/bayarQR/paylist_fence.php status >/dev/null \
  || { echo "GAGAL fence container tidak absen"; exit 1; }
echo "fence host+container absen"
chk() { [ "$(sha256sum "$1" | cut -d' ' -f1)" = "$2" ] || { echo "GAGAL SHA live drift $1"; exit 1; }; }
chk /usr/local/bin/paylist-run-lib.sh 83a5990ac80227517e46e5507b0eac66c0c7b81ebef546ca20fd6994dd4d92ab
chk /usr/local/app/deV2/html/bayarQR/effect_outbox.php 2b0c69785b563c65847199520266ab99252c199dff891e2205aef1e13dd1b68c
chk /usr/local/app/deV2/html/functions/kontak.php eebf5c0b6d4cfb17b3e8999764b03fbeb90c570357fe5b9dc68e2b4620baa2b6
chk /usr/local/app/deV2/html/bayarQR/qris_match.php 1064c2b292bf89515c78d650810cbcdbc9d29fda02d3f9c043ffef3aa7b1281c
BK=/usr/local/app/deV2/backup-audit49-20261213
mkdir -p "$BK"; chmod 700 "$BK"
cp -a /usr/local/bin/paylist-run-lib.sh "$BK/paylist-run-lib.sh.bak"
cp -a /usr/local/app/deV2/html/bayarQR/effect_outbox.php "$BK/effect_outbox.php.bak"
cp -a /usr/local/app/deV2/html/functions/kontak.php "$BK/kontak.php.bak"
cp -a /usr/local/app/deV2/html/bayarQR/qris_match.php "$BK/qris_match.php.bak"
sha256sum "$BK"/*.bak; ls -la "$BK"
pasang() { # src dst mode owner
  local tmp="$(dirname "$2")/.$(basename "$2").a49.tmp"
  cp "$1" "$tmp"; chmod "$3" "$tmp"; chown "$4" "$tmp"; mv "$tmp" "$2"
}
pasang paylist-run-lib.a49.sh /usr/local/bin/paylist-run-lib.sh 755 root:root
pasang effect_outbox.a49.php /usr/local/app/deV2/html/bayarQR/effect_outbox.php 644 www-data:www-data
pasang kontak.a49.php /usr/local/app/deV2/html/functions/kontak.php 644 root:nogroup
pasang qris_match.a49.php /usr/local/app/deV2/html/bayarQR/qris_match.php 644 www-data:www-data
sha256sum /usr/local/bin/paylist-run-lib.sh \
  /usr/local/app/deV2/html/bayarQR/effect_outbox.php \
  /usr/local/app/deV2/html/functions/kontak.php \
  /usr/local/app/deV2/html/bayarQR/qris_match.php
stat -c '%a %U:%G %n' /usr/local/bin/paylist-run-lib.sh \
  /usr/local/app/deV2/html/bayarQR/effect_outbox.php \
  /usr/local/app/deV2/html/functions/kontak.php \
  /usr/local/app/deV2/html/bayarQR/qris_match.php
docker exec deV2 php -l /var/www/html/bayarQR/effect_outbox.php
docker exec deV2 php -l /var/www/html/functions/kontak.php
docker exec deV2 php -l /var/www/html/bayarQR/qris_match.php
bash -n /usr/local/bin/paylist-run-lib.sh && echo "bash -n run-lib live OK"
rm -f /var/lock/paylist-staging-deploy-intent
trap - EXIT
echo "smoke_root=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/)"
echo "smoke_notify_get=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/bayarQR/notify.php)"
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1 || true
echo "SELESAI DEPLOY DEV2 $(date -Is)"
