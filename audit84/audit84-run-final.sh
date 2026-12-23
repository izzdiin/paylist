#!/bin/bash
# Audit84 integrasi C1-C5 runner — laptopgrt2 saja, staging terisolasi.
# Prasyarat /root/audit84-final/{final/,audit84-harness-c13.php,
# audit84-harness-c45.php,audit84-regression-b13.php,
# audit84-regression-b45.php,audit84-manifest-final.txt,rollback/}
# DB iso a84fin_wg_iso + a84fin_v2_iso (sintetis, skema klon staging).
# Produksi tidak disentuh, tanpa DDL baru di tree final.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit84-final
for f in audit84-harness-c13.php audit84-harness-c45.php audit84-regression-b13.php audit84-regression-b45.php audit84-manifest-final.txt rollback/notify.php.patched rollback/containment_b.php.patched; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$BASE/final/paylist" ] || { echo "GAGAL final/"; exit 2; }
mariadb -uroot -e "CREATE DATABASE IF NOT EXISTS a84fin_wg_iso;
  CREATE DATABASE IF NOT EXISTS a84fin_v2_iso;
  GRANT ALL PRIVILEGES ON a84fin_wg_iso.* TO 'warganet_stg'@'172.%';
  GRANT ALL PRIVILEGES ON a84fin_v2_iso.* TO 'warganet_stg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
echo "DB iso dibuat+grant waktu=$(date -Is)"
docker exec warganet-staging rm -rf /tmp/a84fin-fix-html /tmp/a84fin-harness /tmp/a84fin-rollback /tmp/a84fin-manifest.txt /tmp/a84fin-cross-audit.jsonl /tmp/a84fin-c13-iso /tmp/a84fin-c45-iso /tmp/a84fin-b13-iso /tmp/a84fin-b45-iso || exit 2
docker cp "$BASE/final" warganet-staging:/tmp/a84fin-fix-html || exit 2
docker exec warganet-staging mkdir -p /tmp/a84fin-harness || exit 2
for f in audit84-harness-c13.php audit84-harness-c45.php audit84-regression-b13.php audit84-regression-b45.php; do
  docker cp "$BASE/$f" "warganet-staging:/tmp/a84fin-harness/$f" || exit 2
  docker exec warganet-staging php -l "/tmp/a84fin-harness/$f" || exit 2
done
docker cp "$BASE/rollback" warganet-staging:/tmp/a84fin-rollback || exit 2
docker exec warganet-staging cp /var/www/html/db_config.php /tmp/a84fin-fix-html/db_config.php || exit 2
for f in paylist/containment_b.php paylist/containment_release.php paylist/cross_receipt_check.php paylist/cross_receipt_guard.php paylist/first_delivery_guard.php paylist/notify.php paylist/paylist_apply.php paylist/paylist_match.php paylist/paylist_rematch.php paylist/route_inventory.php payment/index.php; do
  docker exec warganet-staging php -l "/tmp/a84fin-fix-html/$f" || exit 2
done
docker cp "$BASE/audit84-manifest-final.txt" warganet-staging:/tmp/a84fin-manifest.txt || exit 2
docker exec warganet-staging sh -c 'cd /tmp/a84fin-fix-html && sha256sum -c /tmp/a84fin-manifest.txt' || exit 2
RC1=0; RC2=0; RC3=0; RC4=0
echo "=== HARNESS C1-C3 (after, tree integrasi) ==="
docker exec warganet-staging php /tmp/a84fin-harness/audit84-harness-c13.php after /tmp/a84fin-fix-html; RC1=$?
echo "rc_c13=$RC1 waktu=$(date -Is)"
echo "=== REGRESI B13 teradaptasi cross-db ==="
docker exec warganet-staging php /tmp/a84fin-harness/audit84-regression-b13.php /tmp/a84fin-fix-html; RC2=$?
echo "rc_b13=$RC2 waktu=$(date -Is)"
echo "=== REGRESI B45 teradaptasi cross-db ==="
docker exec warganet-staging php /tmp/a84fin-harness/audit84-regression-b45.php after /tmp/a84fin-fix-html; RC3=$?
echo "rc_b45=$RC3 waktu=$(date -Is)"
echo "=== HARNESS C4-C5 + rollback audit80 (tree integrasi) ==="
docker exec warganet-staging php /tmp/a84fin-harness/audit84-harness-c45.php /tmp/a84fin-fix-html /tmp/a84fin-rollback; RC4=$?
echo "rc_c45=$RC4 waktu=$(date -Is)"
docker exec warganet-staging rm -rf /tmp/a84fin-fix-html /tmp/a84fin-harness /tmp/a84fin-rollback /tmp/a84fin-manifest.txt /tmp/a84fin-cross-audit.jsonl /tmp/a84fin-c13-iso /tmp/a84fin-c45-iso /tmp/a84fin-b13-iso /tmp/a84fin-b45-iso
LEFTF=$(docker exec warganet-staging sh -c 'ls -d /tmp/a84fin-fix-html /tmp/a84fin-harness /tmp/a84fin-rollback /tmp/a84fin-manifest.txt /tmp/a84fin-cross-audit.jsonl /tmp/a84fin-c13-iso /tmp/a84fin-c45-iso /tmp/a84fin-b13-iso /tmp/a84fin-b45-iso 2>/dev/null | wc -l')
mariadb -uroot -e "DROP DATABASE IF EXISTS a84fin_wg_iso; DROP DATABASE IF EXISTS a84fin_v2_iso;"
LEFT=$(mariadb -uroot -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name IN ('a84fin_wg_iso','a84fin_v2_iso');")
echo "DB iso sisa=$LEFT (wajib 0) berkas container sisa=$LEFTF (wajib 0)"
echo "RC_C13=$RC1 RC_B13=$RC2 RC_B45=$RC3 RC_C45=$RC4 waktu=$(date -Is)"
[ "$LEFT" = "0" ] && [ "$LEFTF" = "0" ] || exit 3
[ "$RC1" = "0" ] && [ "$RC2" = "0" ] && [ "$RC3" = "0" ] && [ "$RC4" = "0" ] || exit 1
exit 0
