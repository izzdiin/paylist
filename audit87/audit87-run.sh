#!/bin/bash
# Audit87 terintegrasi runner gabungan — laptopgrt2 saja,
# staging terisolasi. Container MariaDB iso a87-db-iso
# (172.21.0.87, CA fixture SAN IP itu) + container harness
# berbagi netns yang sama (firewall staging tidak diubah).
# Fase executor (a87x_*) lalu fase RO/restore/rollback
# (a87_*) atas tree final yang sama, HTTP SAPI asli.
# Restore dump aktual warganet_staging ke DB iso.
# Produksi tidak disentuh. Cleanup wajib terverifikasi.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit87-integrated-work
for f in audit87-exec-harness.php audit87-ro-harness.php audit87-manifest-final.txt; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$BASE/final/paylist" ] && [ -d "$BASE/audit86-final/paylist" ] && [ -d "$BASE/audit80" ] || { echo "GAGAL final/audit86-final/audit80"; exit 2; }
cleanup_iso() {
  docker rm -f a87-harness-iso a87-db-iso >/dev/null 2>&1
  true
}
trap cleanup_iso EXIT
# --- CA fixture + sertifikat server SAN IP 172.21.0.87 ---
rm -rf "$BASE/tls"
mkdir -p "$BASE/tls"; chmod 755 "$BASE/tls"
cd "$BASE/tls" || exit 2
openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem -days 2 -nodes \
  -subj "/CN=AUDIT87 ISO CA" >/dev/null 2>&1 || exit 2
openssl req -x509 -newkey rsa:2048 -keyout wrong-ca-key.pem -out wrong-ca.pem -days 2 -nodes \
  -subj "/CN=AUDIT87 WRONG CA" >/dev/null 2>&1 || exit 2
openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr -nodes \
  -subj "/CN=172.21.0.87" >/dev/null 2>&1 || exit 2
printf 'subjectAltName=IP:172.21.0.87,DNS:a87-db-iso\n' > san.cnf
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial \
  -out server-cert.pem -days 2 -extfile san.cnf >/dev/null 2>&1 || exit 2
chmod 600 ca-key.pem wrong-ca-key.pem
# kunci server fixture iso harus terbaca user mysql container
chmod 644 ca.pem wrong-ca.pem server-cert.pem server-key.pem
echo "CA fixture dibuat san=$(openssl x509 -in server-cert.pem -noout -ext subjectAltName 2>/dev/null | tail -1)"
# --- container MariaDB iso ---
cleanup_iso
docker run -d --name a87-db-iso --network staging-net --ip 172.21.0.87 \
  -v "$BASE/tls:/tls:ro" -e MARIADB_ROOT_PASSWORD=REDACTED \
  mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem --ssl-cert=/tls/server-cert.pem \
  --ssl-key=/tls/server-key.pem --server-id=8701 --skip-name-resolve >/dev/null \
  || { echo "GAGAL container DB iso"; exit 2; }
for i in $(seq 1 180); do
  docker exec a87-db-iso mariadb -uroot -pREDACTED -N -e "SELECT 1" >/dev/null 2>&1 && break
  sleep 1
done
docker exec a87-db-iso mariadb -uroot -pREDACTED -N -e "SELECT 1" >/dev/null 2>&1 \
  || { echo "GAGAL DB iso tidak hidup"; docker logs a87-db-iso 2>&1 | tail -20; exit 2; }
echo "DB iso hidup 172.21.0.87:3306 waktu=$(date -Is)"
docker exec a87-db-iso mariadb -uroot -pREDACTED -e "
  CREATE DATABASE a87_wg_iso; CREATE DATABASE a87_v2_iso; CREATE DATABASE a87_restore_iso;
  CREATE DATABASE a87x_wg_iso; CREATE DATABASE a87x_v2_iso;
  CREATE USER 'a87_admin'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT ALL PRIVILEGES ON a87_wg_iso.* TO 'a87_admin'@'172.%';
  GRANT ALL PRIVILEGES ON a87_v2_iso.* TO 'a87_admin'@'172.%';
  GRANT ALL PRIVILEGES ON a87_restore_iso.* TO 'a87_admin'@'172.%';
  GRANT ALL PRIVILEGES ON a87x_wg_iso.* TO 'a87_admin'@'172.%';
  GRANT ALL PRIVILEGES ON a87x_v2_iso.* TO 'a87_admin'@'172.%';
  CREATE USER 'a87_wg_writer'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a87_wg_iso.* TO 'a87_wg_writer'@'172.%';
  CREATE USER 'a87_v2_writer'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a87_v2_iso.* TO 'a87_v2_writer'@'172.%';
  CREATE USER 'a87x_ro_wg'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT SELECT ON a87x_wg_iso.* TO 'a87x_ro_wg'@'172.%';
  CREATE USER 'a87x_ro_v2'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT SELECT ON a87x_v2_iso.* TO 'a87x_ro_v2'@'172.%';
  CREATE USER 'a87x_wg_writer'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a87x_wg_iso.* TO 'a87x_wg_writer'@'172.%';
  CREATE USER 'a87x_v2_writer'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a87x_v2_iso.* TO 'a87x_v2_writer'@'172.%';
  CREATE USER 'a87_ro_wg'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT SELECT ON a87_wg_iso.* TO 'a87_ro_wg'@'172.%';
  CREATE USER 'a87_ro_v2'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT SELECT ON a87_v2_iso.* TO 'a87_ro_v2'@'172.%';
  CREATE USER 'a87_ro_wide'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT SELECT ON a87_wg_iso.* TO 'a87_ro_wide'@'172.%';
  GRANT SELECT ON a87_v2_iso.* TO 'a87_ro_wide'@'172.%';
  CREATE USER 'a87_ro_all'@'172.%' IDENTIFIED BY 'REDACTED';
  GRANT ALL PRIVILEGES ON a87_v2_iso.* TO 'a87_ro_all'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
echo "DB iso+RO per-skema dibuat"
# --- dump aktual warganet_staging (read-only) + hitungan ---
mariadb -uroot -N -e "
  SELECT CONCAT('tables=', COUNT(*)) FROM information_schema.tables
    WHERE table_schema='warganet_staging' AND table_type='BASE TABLE';
  SELECT CONCAT('paylist_log=', COUNT(*)) FROM warganet_staging.paylist_log;
  SELECT CONCAT('payment=', COUNT(*)) FROM warganet_staging.payment;
  SELECT CONCAT('pemasukan=', COUNT(*)) FROM warganet_staging.pemasukan;
  SELECT CONCAT('queue=', COUNT(*)) FROM warganet_staging.paylist_log
    WHERE applied_at IS NULL AND (match_status IN ('ambiguous','logged','matched')
    OR spent_of_log_id IS NOT NULL);" > "$BASE/restore-counts.txt" || exit 2
QUEUE_IDS=$(mariadb -uroot -N -e "SELECT id FROM warganet_staging.paylist_log WHERE applied_at IS NULL AND (match_status IN ('ambiguous','logged','matched') OR spent_of_log_id IS NOT NULL) ORDER BY id;" | paste -sd,)
echo "queue_sha256=$(printf '%s' "$QUEUE_IDS" | sha256sum | cut -d' ' -f1)" >> "$BASE/restore-counts.txt"
mariadb-dump -uroot --single-transaction --no-tablespaces \
  warganet_staging > "$BASE/restore-dump-raw.sql" || { echo "GAGAL dump staging"; exit 2; }
sed -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/restore-dump-raw.sql" > "$BASE/restore-dump.sql"
rm -f "$BASE/restore-dump-raw.sql"
chmod 600 "$BASE/restore-dump.sql"
mariadb -uroot -N -e "SELECT CONCAT('triggers=', COUNT(*)) FROM information_schema.triggers WHERE trigger_schema='warganet_staging';" >> "$BASE/restore-counts.txt"
echo "dump staging aktual bytes=$(stat -c%s "$BASE/restore-dump.sql") counts: $(tr '\n' ' ' < "$BASE/restore-counts.txt")"
# Restore drill aktual: impor dump staging ke DB iso terpisah.
RESTORE_T0=$(date +%s)
docker exec -i a87-db-iso mariadb -uroot -pREDACTED a87_restore_iso < "$BASE/restore-dump.sql"   || { echo "GAGAL restore dump ke iso"; exit 2; }
QUEUE_IDS_AFTER=$(mariadb -uroot -N -e "SELECT id FROM warganet_staging.paylist_log WHERE applied_at IS NULL AND (match_status IN ('ambiguous','logged','matched') OR spent_of_log_id IS NOT NULL) ORDER BY id;" | paste -sd,)
echo "queue_sha256_after=$(printf '%s' "$QUEUE_IDS_AFTER" | sha256sum | cut -d' ' -f1)" >> "$BASE/restore-counts.txt"
echo "restore dump ke a87_restore_iso selesai durasi=$(( $(date +%s) - RESTORE_T0 ))s waktu=$(date -Is)"
# --- container harness berbagi netns DB iso ---
docker run -d --name a87-harness-iso --network container:a87-db-iso \
  -e TZ=Asia/Jakarta --entrypoint sleep html-v2-php8:latest infinity >/dev/null \
  || { echo "GAGAL container harness iso"; exit 2; }
HC=a87-harness-iso
docker cp "$BASE/final" $HC:/tmp/a87-fix-html || exit 2
docker cp "$BASE/audit86-final" $HC:/tmp/a87-audit86-final || exit 2
docker cp "$BASE/audit80" $HC:/tmp/a87-audit80 || exit 2
docker exec $HC mkdir -p /tmp/a87-harness /tmp/a87-ca || exit 2
docker cp "$BASE/audit87-ro-harness.php" "$HC:/tmp/a87-harness/audit87-ro-harness.php" || exit 2
docker cp "$BASE/audit87-exec-harness.php" "$HC:/tmp/a87-harness/audit87-exec-harness.php" || exit 2
docker cp "$BASE/tls/ca.pem" "$HC:/tmp/a87-ca/ca.pem" || exit 2
docker cp "$BASE/tls/wrong-ca.pem" "$HC:/tmp/a87-ca/wrong-ca.pem" || exit 2
docker cp "$BASE/restore-dump.sql" "$HC:/tmp/a87-restore-dump.sql" || exit 2
docker cp "$BASE/restore-counts.txt" "$HC:/tmp/a87-restore-counts.txt" || exit 2
docker exec $HC php -l "/tmp/a87-harness/audit87-ro-harness.php" || exit 2
docker exec $HC php -l "/tmp/a87-harness/audit87-exec-harness.php" || exit 2
# db_config iso saja (admin iso + restore iso; tanpa
# kredensial staging asli di container harness)
cat > "$BASE/iso-db_config.php" <<'PHP'
<?php
date_default_timezone_set('Asia/Jakarta');
define('DB_HOST', '172.21.0.87');
define('DB_USERNAME', 'a87_admin');
define('DB_PASSWORD', 'REDACTED');
define('DB_NAME', 'a87_restore_iso');
$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306);
if ($conn->connect_error) { die('db iso gagal'); }
PHP
chmod 600 "$BASE/iso-db_config.php"
docker cp "$BASE/iso-db_config.php" "$HC:/tmp/a87-fix-html/db_config.php" || exit 2
rm -f "$BASE/iso-db_config.php"
for f in paylist/containment_b.php paylist/containment_release.php paylist/cross_receipt_check.php paylist/first_delivery_guard.php paylist/paylist_apply.php paylist/paylist_match.php paylist/release_authority.php paylist/route_inventory.php; do
  docker exec $HC php -l "/tmp/a87-fix-html/$f" || exit 2
done
docker cp "$BASE/audit87-manifest-final.txt" $HC:/tmp/a87-manifest.txt || exit 2
docker exec $HC sh -c 'cd /tmp/a87-fix-html && sha256sum -c /tmp/a87-manifest.txt' || exit 2
echo "=== HARNESS AUDIT87 FASE EXECUTOR ==="
docker exec -e TZ=Asia/Jakarta $HC php -d date.timezone=Asia/Jakarta /tmp/a87-harness/audit87-exec-harness.php /tmp/a87-fix-html; RC1=$?
echo "rc_a87exec=$RC1 waktu=$(date -Is)"
echo "=== HARNESS AUDIT87 FASE RO ==="
docker exec -e TZ=Asia/Jakarta $HC php -d date.timezone=Asia/Jakarta /tmp/a87-harness/audit87-ro-harness.php /tmp/a87-fix-html /tmp/a87-audit86-final /tmp/a87-audit80 /tmp/a87-restore-dump.sql /tmp/a87-restore-counts.txt; RC2=$?
echo "rc_a87ro=$RC2 waktu=$(date -Is)"
RC=0; [ "$RC1" = "0" ] && [ "$RC2" = "0" ] || RC=1
# --- cleanup ---
cleanup_iso
rm -rf "$BASE/tls" "$BASE/restore-dump.sql" "$BASE/restore-counts.txt"
LEFTC=$(docker ps -a --filter name=a87-db-iso --filter name=a87-harness-iso -q | wc -l)
echo "container iso sisa=$LEFTC (wajib 0)"
echo "RC_A87=$RC rc_exec=$RC1 rc_ro=$RC2 waktu=$(date -Is)"
[ "$LEFTC" = "0" ] || exit 3
[ "$RC" = "0" ] || exit 1
exit 0
