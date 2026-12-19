#!/bin/bash
# Audit89-A runner gabungan lintas-host — laptopgrt2 saja, staging
# terisolasi. Executor FS terpisah (config/journal/lock/CA hanya di
# sana), non-executor tanpa provisi, 2 host DB MariaDB TLS CA
# terpisah, writer/RO scoped REQUIRE SSL. Config disabled dulu
# (genesis journal), lalu enabled iso. Produksi tidak disentuh.
# Secret acak per run, tidak dicetak, dibuang saat cleanup.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit89-work
for f in audit89-harness.php audit89-gen-config.py audit89-ddl-verify.php \
         audit89-rollback-absent.php release-authority-config.example.json \
         qris-release-ddl.sql support/kode_unik_alloc.php; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$BASE/final/bayarQR" ] && [ -d "$BASE/final/paylist" ] \
  || { echo "GAGAL tree final"; exit 2; }
DEV2_SCHEMA=/root/audit88-parity-work/dev2-schema.sql
[ -f "$DEV2_SCHEMA" ] || { echo "GAGAL dev2-schema prasyarat"; exit 2; }
echo "dev2-schema sha256=$(sha256sum "$DEV2_SCHEMA" | cut -d' ' -f1)"
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A89_RO_WG_PW=$(pw) A89_WR_WG_PW=$(pw) A89_RO_V2_PW=$(pw) A89_WR_V2_PW=$(pw)
export A89_ADMIN_WG_PW=$(pw) A89_ADMIN_V2_PW=$(pw)
export A89_PRIM_WG_PW=$(pw) A89_PRIM_V2_PW=$(pw)
export A89_NOTIFY_SECRET=$(pw)
export A89_PRIM_V2_USER=a89_primary_v2
cleanup() {
  docker rm -f a89x-exec a89x-nonexec a89x-db-wg a89x-db-v2 >/dev/null 2>&1
  docker network rm a89x-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/wg-schema.sql"
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.23.0.0/16 a89x-net >/dev/null || exit 2
echo "network iso a89x-net 172.23.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"
chmod 700 "$BASE/gen"
echo "AUDIT89-A mulai waktu=$(date -Is) host=$(hostname)"
mk_tls() {
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=AUDIT89 CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls "$BASE/tls/wg" 172.23.0.98 a89-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.23.0.99 a89-db-v2 || exit 2
for h in wg v2; do
  echo "TLS $h ca_fp=$(openssl x509 -in "$BASE/tls/$h/ca.pem" -noout -fingerprint -sha256 | cut -d= -f2)"
  echo "TLS $h server_san=$(openssl x509 -in "$BASE/tls/$h/server-cert.pem" -noout -ext subjectAltName 2>/dev/null | tail -1 | tr -d ' ')"
done
start_db() {
  docker run -d --name "$1" --network a89x-net --ip "$2" --hostname "$3" \
    --memory=384m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a89x-db-wg 172.23.0.98 a89-db-wg 8901 "$BASE/tls/wg" "$ROOT_WG_PW" || exit 2
start_db a89x-db-v2 172.23.0.99 a89-db-v2 8902 "$BASE/tls/v2" "$ROOT_V2_PW" || exit 2
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db a89x-db-wg "$ROOT_WG_PW"; ck "DB wg iso hidup 172.23.0.98" $?
wait_db a89x-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso hidup 172.23.0.99" $?
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a89x-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a89_wg_iso;
  CREATE USER 'a89_admin_wg'@'172.%' IDENTIFIED BY '$A89_ADMIN_WG_PW';
  GRANT ALL PRIVILEGES ON a89_wg_iso.* TO 'a89_admin_wg'@'172.%';
  CREATE USER 'a89_ro_wg'@'172.%' IDENTIFIED BY '$A89_RO_WG_PW' REQUIRE SSL;
  GRANT SELECT ON a89_wg_iso.* TO 'a89_ro_wg'@'172.%';
  CREATE USER 'a89_writer_wg'@'172.%' IDENTIFIED BY '$A89_WR_WG_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a89_wg_iso.* TO 'a89_writer_wg'@'172.%';
  CREATE USER 'a89_primary_wg'@'172.%' IDENTIFIED BY '$A89_PRIM_WG_PW';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a89_wg_iso.* TO 'a89_primary_wg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a89x-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a89_v2_iso;
  CREATE USER 'a89_admin_v2'@'172.%' IDENTIFIED BY '$A89_ADMIN_V2_PW';
  GRANT ALL PRIVILEGES ON a89_v2_iso.* TO 'a89_admin_v2'@'172.%';
  GRANT ALL PRIVILEGES ON a89_ddl_neg.* TO 'a89_admin_v2'@'172.%';
  CREATE USER 'a89_ro_v2'@'172.%' IDENTIFIED BY '$A89_RO_V2_PW' REQUIRE SSL;
  GRANT SELECT ON a89_v2_iso.* TO 'a89_ro_v2'@'172.%';
  CREATE USER 'a89_writer_v2'@'172.%' IDENTIFIED BY '$A89_WR_V2_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a89_v2_iso.* TO 'a89_writer_v2'@'172.%';
  CREATE USER 'a89_primary_v2'@'172.%' IDENTIFIED BY '$A89_PRIM_V2_PW';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a89_v2_iso.* TO 'a89_primary_v2'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
echo "user DB scoped dibuat (RO SELECT REQUIRE SSL, writer DML REQUIRE SSL, admin/primary per-skema)"
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a89x-db-wg mariadb -h127.0.0.1 -uroot a89_wg_iso \
  < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a89x-db-v2 mariadb -h127.0.0.1 -uroot a89_v2_iso \
  < "$DEV2_SCHEMA" || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a89x-db-v2 mariadb -h127.0.0.1 -uroot a89_v2_iso \
  < "$BASE/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg (staging schema-only) + v2 (deV2) + DDL tuple qris terimpor waktu=$(date -Is)"
docker run -d --name a89x-exec --network a89x-net --ip 172.23.0.100 \
  --hostname a89x-exec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a89x-nonexec --network a89x-net --ip 172.23.0.101 \
  --hostname a89x-nonexec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a89x-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a89x-nonexec --format '{{json .Mounts}}')"
setup_common() {
  docker exec "$1" mkdir -p /srv/a89/html/functions /srv/a89/sess /srv/a89/harness || return 1
  docker cp "$BASE/final/bayarQR" "$1:/srv/a89/html/bayarQR" || return 1
  cat > "$BASE/gen/poin.php" <<'PHP'
<?php
function beriPoinPembayaran($db, $idPelanggan, $statusLama) {
  $db->query("UPDATE pelanggan SET poin = poin + 2 WHERE id_pelanggan = " . (int)$idPelanggan);
  return 2;
}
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
  docker cp "$BASE/gen/poin.php" "$1:/srv/a89/html/functions/poin.php" || return 1
  docker cp "$BASE/gen/kontak.php" "$1:/srv/a89/html/functions/kontak.php" || return 1
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a89/html/csrf.php" || return 1
  cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '$2');
define('DB_USERNAME', '$3');
define('DB_PASSWORD', '$4');
define('DB_NAME', '$5');
\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
  chmod 600 "$BASE/gen/db_config.php"
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a89/html/db_config.php" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/poin.php" "$BASE/gen/kontak.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a89 /srv/a89/html/db_config.php
    chmod 0750 /srv/a89
    chmod 0640 /srv/a89/html/db_config.php
    find /srv/a89/html -type d -exec chmod 0755 {} +
    find /srv/a89/html -type f -exec chmod 0644 {} +
    chown 1000:1005 /srv/a89/html/db_config.php; chmod 0640 /srv/a89/html/db_config.php
    chown 1000:1005 /srv/a89/sess; chmod 0750 /srv/a89/sess'
}
setup_common a89x-exec 172.23.0.98 a89_primary_wg "$A89_PRIM_WG_PW" a89_wg_iso
ck "setup executor FS terpisah db_config wg REPORT_OFF 0640 grup" $?
setup_common a89x-nonexec 172.23.0.99 a89_primary_v2 "$A89_PRIM_V2_PW" a89_v2_iso
ck "setup non-executor FS terpisah db_config v2 REPORT_OFF tanpa provisi" $?
docker exec a89x-exec mkdir -p /srv/a89/html/payment /srv/a89/authority || exit 2
docker cp "$BASE/final/paylist" a89x-exec:/srv/a89/html/paylist || exit 2
docker cp "$BASE/support/kode_unik_alloc.php" a89x-exec:/srv/a89/html/payment/kode_unik_alloc.php || exit 2
for f in audit89-harness.php audit89-ddl-verify.php audit89-rollback-absent.php \
         release-authority-config.example.json qris-release-ddl.sql; do
  docker cp "$BASE/$f" "a89x-exec:/srv/a89/harness/$f" || exit 2
done
docker cp "$BASE/tls/wg/ca.pem" a89x-exec:/srv/a89/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a89x-exec:/srv/a89/authority/ca-v2.pem || exit 2
docker exec a89x-exec sh -c '
  chown 1000:1005 /srv/a89/authority /srv/a89/authority/ca-wg.pem /srv/a89/authority/ca-v2.pem
  chmod 0750 /srv/a89/authority
  chmod 0644 /srv/a89/authority/ca-wg.pem /srv/a89/authority/ca-v2.pem
  find /srv/a89/html/paylist /srv/a89/html/payment -type d -exec chmod 0755 {} +
  find /srv/a89/html/paylist /srv/a89/html/payment -type f -exec chmod 0644 {} +
  chmod 0755 /srv/a89/harness; chmod 0644 /srv/a89/harness/*'
echo "lint PHP final bayarQR+paylist+harness+ddl-verify:"
docker exec a89x-exec sh -c 'fail=0; for f in /srv/a89/html/bayarQR/*.php /srv/a89/html/paylist/*.php /srv/a89/harness/audit89-harness.php /srv/a89/harness/audit89-ddl-verify.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree gabungan+harness" $?
docker exec a89x-nonexec sh -c 'test ! -e /srv/a89/paylist-release-authority.json && test ! -e /srv/a89/authority && test ! -e /srv/a89/html/paylist'
ck "non-executor tanpa config/journal/lock/CA/tree paylist" $?
cat > "$BASE/gen/a89-sess.php" <<'PHP'
<?php
session_save_path('/srv/a89/sess');
session_id('a89sessIzzudin');
session_start();
$_SESSION['username'] = 'Izzudin';
$_SESSION['csrf_token'] = 'a89-csrf';
session_write_close();
echo 'ok';
PHP
for c in a89x-exec a89x-nonexec; do
  docker cp "$BASE/gen/a89-sess.php" "$c:/tmp/a89-sess.php"
  docker exec "$c" setpriv --reuid=1000 --regid=1005 --clear-groups php /tmp/a89-sess.php
  echo " sesi $c"
done
rm -f "$BASE/gen/a89-sess.php"
start_web() {
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1000 --regid=1005 \
    --clear-groups php -d session.save_path=/srv/a89/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a89/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done
  return 1
}
start_web a89x-exec 18493; ck "web SAPI executor hidup uid1000" $?
start_web a89x-nonexec 18494; ck "web SAPI non-executor hidup uid1000" $?
HENV="-e A89_ADMIN_WG_PW -e A89_ADMIN_V2_PW -e A89_NOTIFY_SECRET -e A89_PRIM_V2_PW -e A89_PRIM_V2_USER"
phase() {
  echo "--- fase $1 ---"
  docker exec $HENV a89x-exec php /srv/a89/harness/audit89-harness.php "$1" \
    > "$BASE/gen/phase-$1.log" 2>&1
  rc=$?
  cat "$BASE/gen/phase-$1.log"
  return $rc
}
# config disabled dulu -> genesis -> enabled iso
python3 "$BASE/audit89-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a89x-exec:/srv/a89/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a89x-exec sh -c 'chown 1000:1005 /srv/a89/paylist-release-authority.json; chmod 0640 /srv/a89/paylist-release-authority.json'
OUT=$(docker exec a89x-exec sh -c 'cd /srv/a89/html && setpriv --reuid=1000 --regid=1005 --clear-groups php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal operator uid1000 config disabled" $?
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/audit89-gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a89x-exec:/srv/a89/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a89x-exec sh -c 'chown 1000:1005 /srv/a89/paylist-release-authority.json; chmod 0640 /srv/a89/paylist-release-authority.json'
echo "stat provisi executor (mode uid gid path):"
docker exec a89x-exec stat -c '%a %u %g %n' /srv/a89 /srv/a89/authority \
  /srv/a89/paylist-release-authority.json /srv/a89/authority/release.lock \
  /srv/a89/authority/cross-audit.jsonl /srv/a89/authority/ca-wg.pem \
  /srv/a89/authority/ca-v2.pem /srv/a89/html/db_config.php
phase setup; ck "fase setup" $?
phase main; ck "fase main settlement gabungan lintas-host" $?
docker exec a89x-nonexec sh -c 'printf "audit89\n" > /srv/a89/html/bayarQR/LEGACY_PAUSE'
phase legacy; ck "fase legacy pause" $?
docker exec a89x-nonexec rm -f /srv/a89/html/bayarQR/LEGACY_PAUSE
phase outage-prep; ck "fase outage-prep" $?
docker stop a89x-db-v2 >/dev/null
echo "DB v2 dihentikan untuk uji outage"
phase outage; ck "fase outage DB v2 mati fail-closed" $?
docker start a89x-db-v2 >/dev/null
wait_db a89x-db-v2 "$ROOT_V2_PW"; ck "DB v2 hidup lagi" $?
phase outage-recover; ck "fase outage-recover" $?
phase final; ck "fase final DDL/config-negatif/rollback/invarian" $?
docker exec a89x-nonexec sh -c 'test ! -e /srv/a89/paylist-release-authority.json && test ! -e /srv/a89/authority'
ck "non-executor tetap tanpa provisi akhir" $?
HPASS=$(grep -h -o 'PASS=[0-9]*' "$BASE"/gen/phase-*.log | cut -d= -f2 | awk '{s+=$1} END {print s+0}')
HFAIL=$(grep -h -o 'FAIL=[0-9]*' "$BASE"/gen/phase-*.log | cut -d= -f2 | awk '{s+=$1} END {print s+0}')
echo "harness gabungan PASS=$HPASS FAIL=$HFAIL"
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a89x-exec --filter name=a89x-nonexec \
  --filter name=a89x-db-wg --filter name=a89x-db-v2 -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
[ -e "$BASE/wg-schema.sql" ] && LEFTF=1
LEFTN=$(docker network ls --filter name=a89x-net -q | wc -l)
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT89-A PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] || exit 1
exit 0
