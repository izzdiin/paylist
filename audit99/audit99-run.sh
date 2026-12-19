#!/bin/bash
# Audit99 runner iso — laptopgrt2 saja (staging).
# Container MariaDB iso a99-db-iso (network none, netns dibagi
# container harness PHP) + skema warganet_staging TANPA data
# (mysqldump --no-data read-only) diimpor ke DB a99_iso.
# Produksi tidak disentuh; staging hanya dibaca skemanya.
# Cleanup wajib terverifikasi sisa 0.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit99-work
[ -f "$BASE/audit99-harness.php" ] && [ -d "$BASE/final/paylist" ] || { echo "GAGAL prasyarat $BASE"; exit 2; }
cleanup_iso() { docker rm -f a99-harness-iso a99-db-iso >/dev/null 2>&1; true; }
trap cleanup_iso EXIT
cleanup_iso
# Skema saja, tanpa baris data (nol PII ke iso).
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers warganet_staging > "$BASE/schema.sql" \
  || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/schema.sql"
chmod 600 "$BASE/schema.sql"
echo "skema staging bytes=$(stat -c%s "$BASE/schema.sql") waktu=$(date -Is)"
docker run -d --name a99-db-iso --network none \
  -e MARIADB_ROOT_PASSWORD=AUDIT99-root-fixture \
  mariadb:10.11.14 --default-time-zone='+07:00' --skip-name-resolve >/dev/null \
  || { echo "GAGAL container DB iso"; exit 2; }
for i in $(seq 1 120); do
  docker exec a99-db-iso mariadb -uroot -pAUDIT99-root-fixture -N -e "SELECT 1" >/dev/null 2>&1 && break
  sleep 1
done
docker exec a99-db-iso mariadb -uroot -pAUDIT99-root-fixture -N -e "SELECT 1" >/dev/null 2>&1 \
  || { echo "GAGAL DB iso tidak hidup"; docker logs a99-db-iso 2>&1 | tail -20; exit 2; }
docker exec a99-db-iso mariadb -uroot -pAUDIT99-root-fixture -e "
  CREATE DATABASE a99_iso;
  CREATE USER 'a99_admin'@'127.0.0.1' IDENTIFIED BY 'AUDIT99-admin-fixture';
  GRANT ALL PRIVILEGES ON a99_iso.* TO 'a99_admin'@'127.0.0.1';
  FLUSH PRIVILEGES;" || exit 2
docker exec -i a99-db-iso mariadb -uroot -pAUDIT99-root-fixture a99_iso < "$BASE/schema.sql" \
  || { echo "GAGAL impor skema ke iso"; exit 2; }
echo "DB iso hidup + skema terimpor waktu=$(date -Is)"
docker run -d --name a99-harness-iso --network container:a99-db-iso \
  -e TZ=Asia/Jakarta --entrypoint sleep html-v2-php8:latest infinity >/dev/null \
  || { echo "GAGAL container harness iso"; exit 2; }
HC=a99-harness-iso
docker cp "$BASE/final" $HC:/tmp/a99-html || exit 2
docker cp "$BASE/audit99-harness.php" $HC:/tmp/audit99-harness.php || exit 2
cat > "$BASE/iso-db_config.php" <<'PHP'
<?php
date_default_timezone_set('Asia/Jakarta');
define('DB_HOST', '127.0.0.1');
define('DB_USERNAME', 'a99_admin');
define('DB_PASSWORD', 'AUDIT99-admin-fixture');
define('DB_NAME', 'a99_iso');
$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306);
if ($conn->connect_error) { die('db iso gagal'); }
PHP
chmod 600 "$BASE/iso-db_config.php"
docker cp "$BASE/iso-db_config.php" $HC:/tmp/a99-html/db_config.php || exit 2
rm -f "$BASE/iso-db_config.php"
docker exec $HC php -l /tmp/audit99-harness.php || exit 2
for f in paylist/paylist_match.php paylist/paylist_apply.php paylist/first_delivery_guard.php payment/kode_unik_alloc.php; do
  docker exec $HC php -l "/tmp/a99-html/$f" || exit 2
done
docker exec $HC sh -c 'cd /tmp/a99-html && sha256sum paylist/paylist_match.php paylist/paylist_apply.php paylist/notify.php payment/checkout.php'
echo "=== HARNESS AUDIT99 ==="
docker exec -e TZ=Asia/Jakarta $HC php -d date.timezone=Asia/Jakarta /tmp/audit99-harness.php /tmp/a99-html; RC=$?
echo "rc_a99=$RC waktu=$(date -Is)"
cleanup_iso
rm -f "$BASE/schema.sql"
LEFTC=$(docker ps -a --filter name=a99-db-iso --filter name=a99-harness-iso -q | wc -l)
echo "container iso sisa=$LEFTC (wajib 0)"
[ "$LEFTC" = "0" ] || exit 3
exit $RC
