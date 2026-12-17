#!/bin/bash
# Audit86 runner — laptopgrt2 saja, staging terisolasi.
# Prasyarat /root/audit86-work/{final/,audit85-final/,
# audit86-harness.php,audit86-manifest-final.txt}
# DB iso a86_wg_iso + a86_v2_iso + a86_restore_iso
# (sintetis, skema klon staging). User RO a86_ro SELECT-only
# scoped kedua DB iso. Produksi tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit86-work
for f in audit86-harness.php audit86-manifest-final.txt; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$BASE/final/paylist" ] && [ -d "$BASE/audit85-final/paylist" ] || { echo "GAGAL final/audit85-final"; exit 2; }
mariadb -uroot -e "CREATE DATABASE IF NOT EXISTS a86_wg_iso;
  CREATE DATABASE IF NOT EXISTS a86_v2_iso;
  CREATE DATABASE IF NOT EXISTS a86_restore_iso;
  GRANT ALL PRIVILEGES ON a86_wg_iso.* TO 'warganet_stg'@'172.%';
  GRANT ALL PRIVILEGES ON a86_v2_iso.* TO 'warganet_stg'@'172.%';
  GRANT ALL PRIVILEGES ON a86_restore_iso.* TO 'warganet_stg'@'172.%';
  DROP USER IF EXISTS 'a86_ro'@'172.%';
  CREATE USER 'a86_ro'@'172.%' IDENTIFIED BY 'RO_PASSWORD_FIXTURE_REDACTED';
  GRANT SELECT ON a86_wg_iso.* TO 'a86_ro'@'172.%';
  GRANT SELECT ON a86_v2_iso.* TO 'a86_ro'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
echo "DB iso+RO SELECT-only dibuat waktu=$(date -Is)"
docker exec warganet-staging rm -rf /tmp/a86-fix-html /tmp/a86-audit85-final /tmp/a86-harness /tmp/a86-manifest.txt /tmp/a86-iso || exit 2
docker cp "$BASE/final" warganet-staging:/tmp/a86-fix-html || exit 2
docker cp "$BASE/audit85-final" warganet-staging:/tmp/a86-audit85-final || exit 2
docker exec warganet-staging mkdir -p /tmp/a86-harness || exit 2
docker cp "$BASE/audit86-harness.php" "warganet-staging:/tmp/a86-harness/audit86-harness.php" || exit 2
docker exec warganet-staging php -l "/tmp/a86-harness/audit86-harness.php" || exit 2
docker exec warganet-staging cp /var/www/html/db_config.php /tmp/a86-fix-html/db_config.php || exit 2
docker exec warganet-staging cp /var/www/html/db_config.php /tmp/a86-audit85-final/db_config.php || exit 2
for f in paylist/containment_b.php paylist/containment_release.php paylist/cross_receipt_check.php paylist/first_delivery_guard.php paylist/paylist_apply.php paylist/paylist_match.php paylist/release_authority.php paylist/route_inventory.php; do
  docker exec warganet-staging php -l "/tmp/a86-fix-html/$f" || exit 2
done
docker cp "$BASE/audit86-manifest-final.txt" warganet-staging:/tmp/a86-manifest.txt || exit 2
docker exec warganet-staging sh -c 'cd /tmp/a86-fix-html && sha256sum -c /tmp/a86-manifest.txt' || exit 2
echo "=== HARNESS AUDIT86 terarah ==="
docker exec warganet-staging php /tmp/a86-harness/audit86-harness.php /tmp/a86-fix-html /tmp/a86-audit85-final; RC=$?
echo "rc_a86=$RC waktu=$(date -Is)"
docker exec warganet-staging rm -rf /tmp/a86-fix-html /tmp/a86-audit85-final /tmp/a86-harness /tmp/a86-manifest.txt /tmp/a86-iso
LEFTF=$(docker exec warganet-staging sh -c 'ls -d /tmp/a86-fix-html /tmp/a86-audit85-final /tmp/a86-harness /tmp/a86-manifest.txt /tmp/a86-iso 2>/dev/null | wc -l')
mariadb -uroot -e "DROP DATABASE IF EXISTS a86_wg_iso; DROP DATABASE IF EXISTS a86_v2_iso; DROP DATABASE IF EXISTS a86_restore_iso; DROP USER IF EXISTS 'a86_ro'@'172.%'; FLUSH PRIVILEGES;"
LEFT=$(mariadb -uroot -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name IN ('a86_wg_iso','a86_v2_iso','a86_restore_iso');")
LEFTU=$(mariadb -uroot -N -e "SELECT COUNT(*) FROM mysql.user WHERE user='a86_ro';")
echo "DB iso sisa=$LEFT user RO sisa=$LEFTU berkas container sisa=$LEFTF (wajib 0)"
echo "RC_A86=$RC waktu=$(date -Is)"
[ "$LEFT" = "0" ] && [ "$LEFTU" = "0" ] && [ "$LEFTF" = "0" ] || exit 3
[ "$RC" = "0" ] || exit 1
exit 0
