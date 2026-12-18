#!/bin/bash
# Audit89-B runner journal+web — laptopgrt2 saja, staging
# terisolasi. Container MariaDB iso + harness berbagi netns
# (firewall staging tidak diubah). Skema wg = dump schema-only
# warganet_staging (read-only, tanpa data), skema v2 =
# dev2-schema.sql + DDL tuple qris audit88. Secret fixture
# acak, tidak dicetak, dibuang saat cleanup. Produksi dan
# deV2 live tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit89-journal-web-work
for f in journal-web-harness.php qris-release-ddl.sql dev2-schema.sql; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$BASE/final/bayarQR" ] && [ -d "$BASE/final/paylist" ] \
  && [ -d "$BASE/wg-final/paylist" ] || { echo "GAGAL tree final"; exit 2; }
pw() { openssl rand -hex 18; }
ROOT_PW=$(pw)
export A89J_ADMIN_PASS=$(pw) A89J_RO_PASS=$(pw) \
  A89J_WR_WG_PASS=$(pw) A89J_WR_V2_PASS=$(pw) \
  A89J_NOTIFY_SECRET=$(pw) A89J_DB_HOST=172.21.0.89 \
  A89J_ADMIN_USER=a89j_admin
cleanup() {
  docker rm -f a89j-harness-iso a89j-db-iso >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/wg-schema.sql"
  true
}
trap cleanup EXIT
rm -rf "$BASE/tls"; mkdir -p "$BASE/tls"; chmod 755 "$BASE/tls"
cd "$BASE/tls" || exit 2
openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem -days 2 -nodes \
  -subj "/CN=AUDIT89 JOURNAL WEB ISO CA" >/dev/null 2>&1 || exit 2
openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr -nodes \
  -subj "/CN=172.21.0.89" >/dev/null 2>&1 || exit 2
printf 'subjectAltName=IP:172.21.0.89,DNS:a89j-db-iso\n' > san.cnf
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial \
  -out server-cert.pem -days 2 -extfile san.cnf >/dev/null 2>&1 || exit 2
chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem
echo "CA fixture dibuat waktu=$(date -Is)"
docker rm -f a89j-harness-iso a89j-db-iso >/dev/null 2>&1
docker run -d --name a89j-db-iso --network staging-net --ip 172.21.0.89 \
  -v "$BASE/tls:/tls:ro" -e MARIADB_ROOT_PASSWORD="$ROOT_PW" \
  mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
  --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
  --server-id=8801 --skip-name-resolve >/dev/null \
  || { echo "GAGAL container DB iso"; exit 2; }
for i in $(seq 1 300); do
  docker exec a89j-db-iso mariadb --skip-ssl -uroot -p"$ROOT_PW" -N -e "SELECT 1" >/dev/null 2>&1 && break
  sleep 1
done
for i in $(seq 1 120); do
  docker exec a89j-db-iso mariadb --skip-ssl -uroot -p"$ROOT_PW" -N -e "SELECT 1" >/dev/null 2>&1 && break
  sleep 2
done
docker exec a89j-db-iso mariadb --skip-ssl -uroot -p"$ROOT_PW" -N -e "SELECT 1" >/dev/null 2>&1 \
  || { echo "GAGAL DB iso tidak hidup"; docker logs a89j-db-iso 2>&1 | tail -20; exit 2; }
echo "DB iso hidup 172.21.0.89:3306 waktu=$(date -Is)"
sleep 5
docker exec a89j-db-iso mariadb --skip-ssl -uroot -p"$ROOT_PW" -e "
  CREATE DATABASE a89j_wg_iso; CREATE DATABASE a89j_v2_iso;
  CREATE USER 'a89j_admin'@'172.%' IDENTIFIED BY '$A89J_ADMIN_PASS';
  GRANT ALL PRIVILEGES ON a89j_wg_iso.* TO 'a89j_admin'@'172.%';
  GRANT ALL PRIVILEGES ON a89j_v2_iso.* TO 'a89j_admin'@'172.%';
  CREATE USER 'a89j_ro_wg'@'172.%' IDENTIFIED BY '$A89J_RO_PASS';
  GRANT SELECT ON a89j_wg_iso.* TO 'a89j_ro_wg'@'172.%';
  CREATE USER 'a89j_ro_v2'@'172.%' IDENTIFIED BY '$A89J_RO_PASS';
  GRANT SELECT ON a89j_v2_iso.* TO 'a89j_ro_v2'@'172.%';
  CREATE USER 'a89j_wg_writer'@'172.%' IDENTIFIED BY '$A89J_WR_WG_PASS';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a89j_wg_iso.* TO 'a89j_wg_writer'@'172.%';
  CREATE USER 'a89j_v2_writer'@'172.%' IDENTIFIED BY '$A89J_WR_V2_PASS';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a89j_v2_iso.* TO 'a89j_v2_writer'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
echo "DB iso+RO/writer per-skema dibuat"
# skema wg schema-only dari staging (read-only, tanpa data)
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
docker exec -i a89j-db-iso mariadb --skip-ssl -uroot -p"$ROOT_PW" a89j_wg_iso \
  < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
docker exec -i a89j-db-iso mariadb --skip-ssl -uroot -p"$ROOT_PW" a89j_v2_iso \
  < "$BASE/dev2-schema.sql" || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i a89j-db-iso mariadb --skip-ssl -uroot -p"$ROOT_PW" a89j_v2_iso \
  < "$BASE/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg+v2+DDL tuple terimpor waktu=$(date -Is)"
docker run -d --name a89j-harness-iso --network container:a89j-db-iso \
  -e TZ=Asia/Jakarta -e A89J_ADMIN_PASS -e A89J_RO_PASS \
  -e A89J_WR_WG_PASS -e A89J_WR_V2_PASS -e A89J_NOTIFY_SECRET \
  -e A89J_DB_HOST -e A89J_ADMIN_USER \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null \
  || { echo "GAGAL container harness iso"; exit 2; }
HC=a89j-harness-iso
docker cp "$BASE/wg-final" $HC:/tmp/a89j-wg-src || exit 2
docker cp "$BASE/final" $HC:/tmp/a89j-v2-src || exit 2
docker exec $HC mkdir -p /tmp/a89j-ca || exit 2
docker cp "$BASE/tls/ca.pem" "$HC:/tmp/a89j-ca/ca.pem" || exit 2
docker cp "$BASE/journal-web-harness.php" "$HC:/tmp/journal-web-harness.php" || exit 2
echo "lint PHP tree bayarQR+paylist88+harness:"
docker exec $HC sh -c 'fail=0; for f in /tmp/a89j-v2-src/bayarQR/*.php /tmp/a89j-v2-src/paylist/*.php /tmp/journal-web-harness.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail' || exit 2
docker exec $HC php /tmp/journal-web-harness.php /tmp/a89j-wg-src /tmp/a89j-v2-src
RC=$?
echo "harness_rc=$RC waktu=$(date -Is)"
cleanup
LEFT=$(docker ps -a --filter name=a89j- --format '{{.Names}}' | wc -l)
echo "cleanup container a89j sisa=$LEFT"
[ "$LEFT" = "0" ] || exit 3
exit $RC
