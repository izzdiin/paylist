#!/bin/bash
# Audit93 ingress runner — laptopgrt2 saja, staging iso.
# Network sendiri a93-net 172.29.0.0/16: DB MariaDB iso .98
# (skema wg schema-only warganet_staging + skema deV2 file
# audit88 + DDL tuple), harness/web .100 dua docroot
# (wg paylist + v2 bayarQR kandidat audit89 final) + stub
# hold eksternal 503. Secret acak per run, dibuang cleanup.
# Produksi/deV2 live/device tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit93-ingress-work
A89=/root/audit89-work
DEV2_SCHEMA=/root/audit88-parity-work/dev2-schema.sql
DDL=/root/audit88-parity-work/qris-release-ddl.sql
for f in ingress-harness.php legacy-wg-notify.php legacy-v2-notify.php kode_unik_alloc.php; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$A89/final/paylist" ] && [ -d "$A89/final/bayarQR" ] || { echo "GAGAL tree audit89"; exit 2; }
[ -f "$DEV2_SCHEMA" ] && [ -f "$DDL" ] || { echo "GAGAL skema prasyarat"; exit 2; }
echo "kandidat wg notify sha256=$(sha256sum "$A89/final/paylist/notify.php" | cut -d' ' -f1)"
echo "kandidat v2 notify sha256=$(sha256sum "$A89/final/bayarQR/notify.php" | cut -d' ' -f1)"
echo "kandidat wg guard sha256=$(sha256sum "$A89/final/paylist/first_delivery_guard.php" | cut -d' ' -f1)"
echo "kandidat v2 guard sha256=$(sha256sum "$A89/final/bayarQR/first_delivery_guard.php" | cut -d' ' -f1)"
echo "legacy wg notify sha256=$(sha256sum "$BASE/legacy-wg-notify.php" | cut -d' ' -f1)"
echo "legacy v2 notify sha256=$(sha256sum "$BASE/legacy-v2-notify.php" | cut -d' ' -f1)"
echo "dev2-schema sha256=$(sha256sum "$DEV2_SCHEMA" | cut -d' ' -f1)"
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
pw() { openssl rand -hex 18; }
ROOT_PW=$(pw)
export A93_ADMIN_PASS=$(pw) A93_WEB_WG_PASS=$(pw) A93_WEB_V2_PASS=$(pw)
export A93_NOTIFY_SECRET=$(pw) A93_DB_HOST=172.29.0.98
cleanup() {
  docker rm -f a93-web a93-db >/dev/null 2>&1
  docker network rm a93-net >/dev/null 2>&1
  rm -rf "$BASE/gen" "$BASE/wg-schema.sql"
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.29.0.0/16 a93-net >/dev/null || exit 2
echo "network iso a93-net 172.29.0.0/16 dibuat waktu=$(date -Is)"
mkdir -p "$BASE/gen"; chmod 700 "$BASE/gen"
docker run -d --name a93-db --network a93-net --ip 172.29.0.98 \
  --hostname a93-db --memory=384m \
  -e MARIADB_ROOT_PASSWORD="$ROOT_PW" mariadb:10.11.14 \
  --default-time-zone='+07:00' --server-id=9301 --skip-name-resolve \
  --innodb-buffer-pool-size=32M --performance-schema=OFF \
  --max-connections=40 >/dev/null || exit 2
for i in $(seq 1 300); do
  docker exec -e MYSQL_PWD="$ROOT_PW" a93-db mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && break
  sleep 1
done
docker exec -e MYSQL_PWD="$ROOT_PW" a93-db mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1
ck "DB iso hidup 172.29.0.98" $?
docker exec -e MYSQL_PWD="$ROOT_PW" a93-db mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a93_wg_iso; CREATE DATABASE a93_v2_iso;
  CREATE USER 'a93_admin'@'172.%' IDENTIFIED BY '$A93_ADMIN_PASS';
  GRANT ALL PRIVILEGES ON a93_wg_iso.* TO 'a93_admin'@'172.%';
  GRANT ALL PRIVILEGES ON a93_v2_iso.* TO 'a93_admin'@'172.%';
  CREATE USER 'a93_web_wg'@'172.%' IDENTIFIED BY '$A93_WEB_WG_PASS';
  GRANT SELECT,INSERT,UPDATE ON a93_wg_iso.* TO 'a93_web_wg'@'172.%';
  CREATE USER 'a93_web_v2'@'172.%' IDENTIFIED BY '$A93_WEB_V2_PASS';
  GRANT SELECT,INSERT,UPDATE ON a93_v2_iso.* TO 'a93_web_v2'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
docker exec -i -e MYSQL_PWD="$ROOT_PW" a93-db mariadb -h127.0.0.1 -uroot a93_wg_iso \
  < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_PW" a93-db mariadb -h127.0.0.1 -uroot a93_v2_iso \
  < "$DEV2_SCHEMA" || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_PW" a93-db mariadb -h127.0.0.1 -uroot a93_v2_iso \
  < "$DDL" || { echo "GAGAL DDL tuple"; exit 2; }
echo "skema wg staging schema-only + v2 deV2 + DDL tuple terimpor waktu=$(date -Is)"
docker run -d --name a93-web --network a93-net --ip 172.29.0.100 \
  --hostname a93-web --memory=256m -e TZ=Asia/Jakarta \
  -e A93_ADMIN_PASS -e A93_NOTIFY_SECRET -e A93_DB_HOST \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker exec a93-web mkdir -p /srv/a93/wg/html/functions /srv/a93/v2/html/functions \
  /srv/a93/wg/html/payment /srv/a93/wg-sess /srv/a93/v2-sess /srv/a93/stub || exit 2
docker cp "$A89/final/paylist" a93-web:/srv/a93/wg/html/paylist || exit 2
docker cp "$BASE/kode_unik_alloc.php" a93-web:/srv/a93/wg/html/payment/kode_unik_alloc.php || exit 2
echo "kode_unik_alloc sha256=$(sha256sum "$BASE/kode_unik_alloc.php" | cut -d' ' -f1)"
docker cp "$A89/final/bayarQR" a93-web:/srv/a93/v2/html/bayarQR || exit 2
docker cp "$BASE/ingress-harness.php" a93-web:/srv/a93/ingress-harness.php || exit 2
docker cp "$BASE/legacy-wg-notify.php" a93-web:/srv/a93/legacy-wg-notify.php || exit 2
docker cp "$BASE/legacy-v2-notify.php" a93-web:/srv/a93/legacy-v2-notify.php || exit 2
docker exec a93-web cp /srv/a93/wg/html/paylist/notify.php /srv/a93/candidate-wg-notify.php || exit 2
mk_db_config() { # file user pass db
  cat > "$1" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '172.29.0.98');
define('DB_USERNAME', '$2');
define('DB_PASSWORD', '$3');
define('DB_NAME', '$4');
\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
  chmod 600 "$1"
}
mk_db_config "$BASE/gen/db_wg.php" a93_web_wg "$A93_WEB_WG_PASS" a93_wg_iso
mk_db_config "$BASE/gen/db_v2.php" a93_web_v2 "$A93_WEB_V2_PASS" a93_v2_iso
docker cp "$BASE/gen/db_wg.php" a93-web:/srv/a93/wg/html/db_config.php || exit 2
docker cp "$BASE/gen/db_v2.php" a93-web:/srv/a93/v2/html/db_config.php || exit 2
rm -f "$BASE/gen/db_wg.php" "$BASE/gen/db_v2.php"
cat > "$BASE/gen/stub.php" <<'PHP'
<?php
http_response_code(503);
header('Content-Type: application/json');
echo json_encode(['ok' => false, 'error' => 'ingress_hold_external']);
PHP
cat > "$BASE/gen/poin.php" <<'PHP'
<?php
function beriPoinPembayaran($db, $idPelanggan, $statusLama) { return 0; }
PHP
cat > "$BASE/gen/kontak.php" <<'PHP'
<?php
function kontak_daftar_email($pel) { return []; }
function kontak_daftar_wa($pel) { return []; }
PHP
cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
for t in wg v2; do
  docker cp "$BASE/gen/poin.php" "a93-web:/srv/a93/$t/html/functions/poin.php" || exit 2
  docker cp "$BASE/gen/kontak.php" "a93-web:/srv/a93/$t/html/functions/kontak.php" || exit 2
  docker cp "$BASE/gen/csrf.php" "a93-web:/srv/a93/$t/html/csrf.php" || exit 2
done
docker cp "$BASE/gen/stub.php" a93-web:/srv/a93/stub/index.php || exit 2
rm -f "$BASE/gen/stub.php" "$BASE/gen/poin.php" "$BASE/gen/kontak.php" "$BASE/gen/csrf.php"
docker exec a93-web sh -c 'chmod -R a+rX /srv/a93; chmod 0644 /srv/a93/wg/html/db_config.php /srv/a93/v2/html/db_config.php'
echo "lint PHP kandidat+harness+legacy:"
docker exec a93-web sh -c 'fail=0; for f in /srv/a93/wg/html/paylist/*.php /srv/a93/v2/html/bayarQR/*.php /srv/a93/ingress-harness.php /srv/a93/legacy-wg-notify.php /srv/a93/legacy-v2-notify.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree kandidat audit89+harness+legacy audit80" $?
start_web() { # port docroot sess
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 a93-web php \
    -d session.save_path="$3" -d opcache.enable=0 -d display_errors=0 \
    -S "0.0.0.0:$1" -t "$2"
  for i in $(seq 1 50); do
    docker exec a93-web sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$1) ? 0 : 1);'" && return 0
    sleep 0.2
  done
  return 1
}
start_web 18601 /srv/a93/wg/html /srv/a93/wg-sess; ck "web SAPI WG kandidat hidup :18601" $?
start_web 18602 /srv/a93/v2/html /srv/a93/v2-sess; ck "web SAPI v2 kandidat hidup :18602" $?
start_web 18603 /srv/a93/stub /srv/a93/wg-sess; ck "stub hold eksternal 503 hidup :18603" $?
docker exec a93-web php /srv/a93/ingress-harness.php > "$BASE/gen/harness.log" 2>&1
RC=$?
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'AUDIT93-INGRESS PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a93-web --filter name=a93-db -q | wc -l)
LEFTN=$(docker network ls --filter name=a93-net -q | wc -l)
LEFTF=0; [ -e "$BASE/gen" ] && LEFTF=1; [ -e "$BASE/wg-schema.sql" ] && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/skema sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT93 INGRESS PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL rc=$RC) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] && [ "$RC" = "0" ] || exit 1
exit 0
