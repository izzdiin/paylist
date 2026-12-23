#!/bin/bash
# Deploy A37 warganet staging — dijalankan DI HOST laptopgrt2.
# Migrasi DB dulu di bawah lock bersama, lalu deploy berkas via
# singlewriter (lock bersama saja, --wait 120). Backup .bak luar webroot.
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
echo "=== MIGRASI DB (lock bersama) ==="
exec 8>"$LOCK"
flock -w 120 8 || { echo "LOCK-BUSY migrasi"; exit 3; }
docker cp a37-migrate.php warganet-staging:/tmp/a37-migrate.php || exit 1
docker exec warganet-staging php -l /tmp/a37-migrate.php || exit 1
docker exec warganet-staging php /tmp/a37-migrate.php || exit 1
flock -u 8; exec 8>&-
echo "=== DEPLOY BERKAS ==="
bash ./audit35-singlewriter.sh --lock "$LOCK" --mode deploy --wait 120 \
  --container warganet-staging \
  --backup-dir /usr/local/app/app-warganet-staging/backup-audit37-20261212 \
  --bak-tag audit37 --spec "$PWD/spec-a37-wg.txt" \
  --smoke-url http://127.0.0.1:3110/:200 \
  --auth-probe http://127.0.0.1:3110/paylist/notify.php:401
