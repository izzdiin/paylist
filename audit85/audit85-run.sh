#!/bin/bash
# Audit85 runner — laptopgrt2 saja, staging terisolasi.
# Prasyarat /root/audit85-work/{final/,audit84-final/,rollback/,
# audit85-harness.php,audit85-regression-*.php,
# audit85-manifest-final.txt}
# DB iso a85_wg_iso + a85_v2_iso (sintetis, skema klon staging).
# Produksi tidak disentuh, tanpa DDL baru di tree final.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit85-work
for f in audit85-harness.php audit85-regression-c13.php audit85-regression-b13.php audit85-regression-b45.php audit85-manifest-final.txt rollback/notify.php.patched rollback/containment_b.php.patched; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$BASE/final/paylist" ] && [ -d "$BASE/audit84-final/paylist" ] || { echo "GAGAL final/audit84-final"; exit 2; }
mariadb -uroot -e "CREATE DATABASE IF NOT EXISTS a85_wg_iso;
  CREATE DATABASE IF NOT EXISTS a85_v2_iso;
  GRANT ALL PRIVILEGES ON a85_wg_iso.* TO 'warganet_stg'@'172.%';
  GRANT ALL PRIVILEGES ON a85_v2_iso.* TO 'warganet_stg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
echo "DB iso dibuat+grant waktu=$(date -Is)"
docker exec warganet-staging rm -rf /tmp/a85-fix-html /tmp/a85-audit84-final /tmp/a85-harness /tmp/a85-rollback /tmp/a85-manifest.txt /tmp/a85-iso /tmp/a85-c13-iso /tmp/a85-b13-iso /tmp/a85-b45-iso || exit 2
docker cp "$BASE/final" warganet-staging:/tmp/a85-fix-html || exit 2
docker cp "$BASE/audit84-final" warganet-staging:/tmp/a85-audit84-final || exit 2
docker exec warganet-staging mkdir -p /tmp/a85-harness || exit 2
for f in audit85-harness.php audit85-regression-c13.php audit85-regression-b13.php audit85-regression-b45.php; do
  docker cp "$BASE/$f" "warganet-staging:/tmp/a85-harness/$f" || exit 2
  docker exec warganet-staging php -l "/tmp/a85-harness/$f" || exit 2
done
docker cp "$BASE/rollback" warganet-staging:/tmp/a85-rollback || exit 2
docker exec warganet-staging cp /var/www/html/db_config.php /tmp/a85-fix-html/db_config.php || exit 2
docker exec warganet-staging cp /var/www/html/db_config.php /tmp/a85-audit84-final/db_config.php || exit 2
for f in paylist/containment_b.php paylist/containment_release.php paylist/cross_receipt_check.php paylist/cross_receipt_guard.php paylist/first_delivery_guard.php paylist/paylist_match.php paylist/paylist_rematch.php paylist/release_authority.php paylist/route_inventory.php; do
  docker exec warganet-staging php -l "/tmp/a85-fix-html/$f" || exit 2
done
docker cp "$BASE/audit85-manifest-final.txt" warganet-staging:/tmp/a85-manifest.txt || exit 2
docker exec warganet-staging sh -c 'cd /tmp/a85-fix-html && sha256sum -c /tmp/a85-manifest.txt' || exit 2
RC1=0; RC2=0; RC3=0; RC4=0
echo "=== REGRESI C1-C3 teradaptasi otoritas audit85 ==="
docker exec warganet-staging php /tmp/a85-harness/audit85-regression-c13.php after /tmp/a85-fix-html; RC1=$?
echo "rc_c13=$RC1 waktu=$(date -Is)"
echo "=== REGRESI B13 teradaptasi otoritas audit85 ==="
docker exec warganet-staging php /tmp/a85-harness/audit85-regression-b13.php /tmp/a85-fix-html; RC2=$?
echo "rc_b13=$RC2 waktu=$(date -Is)"
echo "=== REGRESI B45 teradaptasi otoritas audit85 ==="
docker exec warganet-staging php /tmp/a85-harness/audit85-regression-b45.php after /tmp/a85-fix-html; RC3=$?
echo "rc_b45=$RC3 waktu=$(date -Is)"
echo "=== HARNESS AUDIT85 otoritas+handoff+rollback+konkurensi ==="
docker exec warganet-staging php /tmp/a85-harness/audit85-harness.php /tmp/a85-fix-html /tmp/a85-audit84-final /tmp/a85-rollback; RC4=$?
echo "rc_a85=$RC4 waktu=$(date -Is)"
docker exec warganet-staging rm -rf /tmp/a85-fix-html /tmp/a85-audit84-final /tmp/a85-harness /tmp/a85-rollback /tmp/a85-manifest.txt /tmp/a85-iso /tmp/a85-c13-iso /tmp/a85-b13-iso /tmp/a85-b45-iso
LEFTF=$(docker exec warganet-staging sh -c 'ls -d /tmp/a85-fix-html /tmp/a85-audit84-final /tmp/a85-harness /tmp/a85-rollback /tmp/a85-manifest.txt /tmp/a85-iso /tmp/a85-c13-iso /tmp/a85-b13-iso /tmp/a85-b45-iso 2>/dev/null | wc -l')
mariadb -uroot -e "DROP DATABASE IF EXISTS a85_wg_iso; DROP DATABASE IF EXISTS a85_v2_iso;"
LEFT=$(mariadb -uroot -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name IN ('a85_wg_iso','a85_v2_iso');")
echo "DB iso sisa=$LEFT (wajib 0) berkas container sisa=$LEFTF (wajib 0)"
echo "RC_C13=$RC1 RC_B13=$RC2 RC_B45=$RC3 RC_A85=$RC4 waktu=$(date -Is)"
[ "$LEFT" = "0" ] && [ "$LEFTF" = "0" ] || exit 3
[ "$RC1" = "0" ] && [ "$RC2" = "0" ] && [ "$RC3" = "0" ] && [ "$RC4" = "0" ] || exit 1
exit 0
