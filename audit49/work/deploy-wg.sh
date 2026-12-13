#!/bin/bash
# Audit49 deploy staging warganet saja (host laptopgrt2).
set -eu
cd /root/a49-work
echo "MULAI DEPLOY WG $(date -Is) host=$(hostname)"
sha256sum paylist-run-lib.a49.sh effect_outbox.a49.php
bash -n paylist-run-lib.a49.sh && echo "bash -n run-lib OK"
docker cp effect_outbox.a49.php warganet-staging:/tmp/a49-effect_outbox.php
docker exec warganet-staging php -l /tmp/a49-effect_outbox.php
exec 9>/var/lock/paylist-staging-singlewriter.lock
flock -w 70 9 || { echo "GAGAL flock singlewriter"; exit 1; }
echo "flock singlewriter dipegang"
touch /var/lock/paylist-staging-deploy-intent
trap 'rm -f /var/lock/paylist-staging-deploy-intent' EXIT
[ ! -e /var/lock/paylist-staging-fence.host ] || { echo "GAGAL fence host ada"; exit 1; }
docker exec warganet-staging php /var/www/html/paylist/paylist_fence.php status >/dev/null \
  || { echo "GAGAL fence container tidak absen"; exit 1; }
echo "fence host+container absen"
# SHA live harus persis pra-audit49, kalau tidak berhenti (drift).
[ "$(sha256sum /usr/local/bin/paylist-run-lib.sh | cut -d' ' -f1)" = "02785f7156e0f64eb516aaa51ad95f39fe226e4f4b499fd3edc869c72cc05ac2" ] \
  || { echo "GAGAL SHA run-lib live drift"; exit 1; }
[ "$(sha256sum /usr/local/app/app-warganet-staging/html/paylist/effect_outbox.php | cut -d' ' -f1)" = "4dbff76ef4592eabac113b645e52fe2715e79f6c69e7f69775451cafa90f53d5" ] \
  || { echo "GAGAL SHA effect_outbox live drift"; exit 1; }
BK=/usr/local/app/app-warganet-staging/backup-audit49-20261213
mkdir -p "$BK"; chmod 700 "$BK"
cp -a /usr/local/bin/paylist-run-lib.sh "$BK/paylist-run-lib.sh.bak"
cp -a /usr/local/app/app-warganet-staging/html/paylist/effect_outbox.php "$BK/effect_outbox.php.bak"
sha256sum "$BK"/*.bak; ls -la "$BK"
# Instal atomik: tmp di direktori target + chmod/chown + mv.
cp paylist-run-lib.a49.sh /usr/local/bin/.paylist-run-lib.a49.tmp
chmod 755 /usr/local/bin/.paylist-run-lib.a49.tmp
chown root:root /usr/local/bin/.paylist-run-lib.a49.tmp
mv /usr/local/bin/.paylist-run-lib.a49.tmp /usr/local/bin/paylist-run-lib.sh
cp effect_outbox.a49.php /usr/local/app/app-warganet-staging/html/paylist/.effect_outbox.a49.tmp
chmod 644 /usr/local/app/app-warganet-staging/html/paylist/.effect_outbox.a49.tmp
chown www-data:www-data /usr/local/app/app-warganet-staging/html/paylist/.effect_outbox.a49.tmp
mv /usr/local/app/app-warganet-staging/html/paylist/.effect_outbox.a49.tmp \
   /usr/local/app/app-warganet-staging/html/paylist/effect_outbox.php
sha256sum /usr/local/bin/paylist-run-lib.sh \
  /usr/local/app/app-warganet-staging/html/paylist/effect_outbox.php
stat -c '%a %U:%G %n' /usr/local/bin/paylist-run-lib.sh \
  /usr/local/app/app-warganet-staging/html/paylist/effect_outbox.php
docker exec warganet-staging php -l /var/www/html/paylist/effect_outbox.php
bash -n /usr/local/bin/paylist-run-lib.sh && echo "bash -n run-lib live OK"
rm -f /var/lock/paylist-staging-deploy-intent
trap - EXIT
echo "smoke_root=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:3110/)"
echo "smoke_notify_get=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:3110/paylist/notify.php)"
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1 || true
echo "SELESAI DEPLOY WG $(date -Is)"
