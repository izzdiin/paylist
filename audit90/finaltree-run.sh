#!/bin/bash
# Audit90-B finaltree runner gabungan lintas-host — laptopgrt2 saja, staging
# terisolasi. Executor FS terpisah (config/journal/lock/CA hanya di
# sana), non-executor tanpa provisi, 2 host DB MariaDB TLS CA
# terpisah, writer/RO scoped REQUIRE SSL. Config disabled dulu
# (genesis journal), lalu enabled iso. Produksi tidak disentuh.
# Secret acak per run, tidak dicetak, dibuang saat cleanup.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit90-finaltree-work
for f in finaltree-harness.php finaltree-gen-config.py finaltree-poin.php \
         finaltree-kontak.php qris-release-ddl.sql support/kode_unik_alloc.php; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$BASE/final/bayarQR" ] && [ -d "$BASE/final/paylist" ] \
  || { echo "GAGAL tree final"; exit 2; }
DEV2_SCHEMA=/root/audit88-parity-work/dev2-schema.sql
[ -f "$DEV2_SCHEMA" ] || { echo "GAGAL dev2-schema prasyarat"; exit 2; }
echo "dev2-schema sha256=$(sha256sum "$DEV2_SCHEMA" | cut -d' ' -f1)"
echo "tree final qris_apply sha256=$(sha256sum "$BASE/final/bayarQR/qris_apply.php" | cut -d' ' -f1)"
echo "tree final release_authority sha256=$(sha256sum "$BASE/final/bayarQR/release_authority.php" | cut -d' ' -f1)"
echo "helper poin asli deV2 sha256=$(sha256sum "$BASE/finaltree-poin.php" | cut -d' ' -f1)"
echo "helper kontak asli deV2 sha256=$(sha256sum "$BASE/finaltree-kontak.php" | cut -d' ' -f1)"
[ "$(sha256sum "$BASE/final/bayarQR/qris_apply.php" | cut -d' ' -f1)" = "07fcb6d45ed4b49957c24b4d46bc49da0ad9c613bb012d3a205d08e1dcc92285" ] || { echo "GAGAL hash qris_apply bukan tree final audit89"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-poin.php" | cut -d' ' -f1)" = "5cb9090b0d51e37055246e9d1ce4aa2064933bd292a75a8172f48bd6877d73a2" ] || { echo "GAGAL hash poin bukan helper deV2"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-kontak.php" | cut -d' ' -f1)" = "0c40a4d256db3ca7d88bf9e1baf5150424229927f89b54487d130a440dc3dbc8" ] || { echo "GAGAL hash kontak bukan helper deV2"; exit 2; }
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A90FT_RO_WG_PW=$(pw) A90FT_WR_WG_PW=$(pw) A90FT_RO_V2_PW=$(pw) A90FT_WR_V2_PW=$(pw)
export A90FT_ADMIN_WG_PW=$(pw) A90FT_ADMIN_V2_PW=$(pw)
export A90FT_PRIM_WG_PW=$(pw) A90FT_PRIM_V2_PW=$(pw)
export A90FT_NOTIFY_SECRET=$(pw)
export A90FT_PRIM_V2_USER=a90ft_primary_v2
cleanup() {
  docker rm -f a90ft-exec a90ft-nonexec a90ft-db-wg a90ft-db-v2 >/dev/null 2>&1
  docker network rm a90ft-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/wg-schema.sql"
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.24.0.0/16 a90ft-net >/dev/null || exit 2
echo "network iso a90ft-net 172.24.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"
chmod 700 "$BASE/gen"
echo "AUDIT90-B finaltree mulai waktu=$(date -Is) host=$(hostname)"
mk_tls() {
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=AUDIT90FT CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls "$BASE/tls/wg" 172.24.0.98 a90ft-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.24.0.99 a90ft-db-v2 || exit 2
for h in wg v2; do
  echo "TLS $h ca_fp=$(openssl x509 -in "$BASE/tls/$h/ca.pem" -noout -fingerprint -sha256 | cut -d= -f2)"
  echo "TLS $h server_san=$(openssl x509 -in "$BASE/tls/$h/server-cert.pem" -noout -ext subjectAltName 2>/dev/null | tail -1 | tr -d ' ')"
done
start_db() {
  docker run -d --name "$1" --network a90ft-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a90ft-db-wg 172.24.0.98 a90ft-db-wg 9001 "$BASE/tls/wg" "$ROOT_WG_PW" || exit 2
start_db a90ft-db-v2 172.24.0.99 a90ft-db-v2 9002 "$BASE/tls/v2" "$ROOT_V2_PW" || exit 2
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db a90ft-db-wg "$ROOT_WG_PW"; ck "DB wg iso hidup 172.24.0.98" $?
wait_db a90ft-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso hidup 172.24.0.99" $?
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a90ft-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a90ft_wg_iso;
  CREATE USER 'a90ft_admin_wg'@'172.%' IDENTIFIED BY '$A90FT_ADMIN_WG_PW';
  GRANT ALL PRIVILEGES ON a90ft_wg_iso.* TO 'a90ft_admin_wg'@'172.%';
  CREATE USER 'a90ft_ro_wg'@'172.%' IDENTIFIED BY '$A90FT_RO_WG_PW' REQUIRE SSL;
  GRANT SELECT ON a90ft_wg_iso.* TO 'a90ft_ro_wg'@'172.%';
  CREATE USER 'a90ft_writer_wg'@'172.%' IDENTIFIED BY '$A90FT_WR_WG_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a90ft_wg_iso.* TO 'a90ft_writer_wg'@'172.%';
  CREATE USER 'a90ft_primary_wg'@'172.%' IDENTIFIED BY '$A90FT_PRIM_WG_PW';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a90ft_wg_iso.* TO 'a90ft_primary_wg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a90ft-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a90ft_v2_iso;
  CREATE USER 'a90ft_admin_v2'@'172.%' IDENTIFIED BY '$A90FT_ADMIN_V2_PW';
  GRANT ALL PRIVILEGES ON a90ft_v2_iso.* TO 'a90ft_admin_v2'@'172.%';
  GRANT ALL PRIVILEGES ON a90ft_ddl_neg.* TO 'a90ft_admin_v2'@'172.%';
  CREATE USER 'a90ft_ro_v2'@'172.%' IDENTIFIED BY '$A90FT_RO_V2_PW' REQUIRE SSL;
  GRANT SELECT ON a90ft_v2_iso.* TO 'a90ft_ro_v2'@'172.%';
  CREATE USER 'a90ft_writer_v2'@'172.%' IDENTIFIED BY '$A90FT_WR_V2_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a90ft_v2_iso.* TO 'a90ft_writer_v2'@'172.%';
  CREATE USER 'a90ft_primary_v2'@'172.%' IDENTIFIED BY '$A90FT_PRIM_V2_PW';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a90ft_v2_iso.* TO 'a90ft_primary_v2'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
echo "user DB scoped dibuat (RO SELECT REQUIRE SSL, writer DML REQUIRE SSL, admin/primary per-skema)"
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a90ft-db-wg mariadb -h127.0.0.1 -uroot a90ft_wg_iso \
  < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a90ft-db-v2 mariadb -h127.0.0.1 -uroot a90ft_v2_iso \
  < "$DEV2_SCHEMA" || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a90ft-db-v2 mariadb -h127.0.0.1 -uroot a90ft_v2_iso \
  < "$BASE/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg (staging schema-only) + v2 (deV2) + DDL tuple qris terimpor waktu=$(date -Is)"
docker run -d --name a90ft-exec --network a90ft-net --ip 172.24.0.100 \
  --hostname a90ft-exec --memory=160m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a90ft-nonexec --network a90ft-net --ip 172.24.0.101 \
  --hostname a90ft-nonexec --memory=160m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a90ft-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a90ft-nonexec --format '{{json .Mounts}}')"
setup_common() {
  docker exec "$1" mkdir -p /srv/a90ft/html/functions /srv/a90ft/sess /srv/a90ft/harness || return 1
  docker cp "$BASE/final/bayarQR" "$1:/srv/a90ft/html/bayarQR" || return 1
  docker cp "$BASE/finaltree-poin.php" "$1:/srv/a90ft/html/functions/poin.php" || return 1
  docker cp "$BASE/finaltree-kontak.php" "$1:/srv/a90ft/html/functions/kontak.php" || return 1
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a90ft/html/csrf.php" || return 1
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
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a90ft/html/db_config.php" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a90ft /srv/a90ft/html/db_config.php
    chmod 0750 /srv/a90ft
    chmod 0640 /srv/a90ft/html/db_config.php
    find /srv/a90ft/html -type d -exec chmod 0755 {} +
    find /srv/a90ft/html -type f -exec chmod 0644 {} +
    chown 1000:1005 /srv/a90ft/html/db_config.php; chmod 0640 /srv/a90ft/html/db_config.php
    chown 1000:1005 /srv/a90ft/sess; chmod 0750 /srv/a90ft/sess'
}
setup_common a90ft-exec 172.24.0.98 a90ft_primary_wg "$A90FT_PRIM_WG_PW" a90ft_wg_iso
ck "setup executor FS terpisah db_config wg REPORT_OFF 0640 grup" $?
setup_common a90ft-nonexec 172.24.0.99 a90ft_primary_v2 "$A90FT_PRIM_V2_PW" a90ft_v2_iso
ck "setup non-executor FS terpisah db_config v2 REPORT_OFF tanpa provisi" $?
docker exec a90ft-exec mkdir -p /srv/a90ft/html/payment /srv/a90ft/authority || exit 2
docker cp "$BASE/final/paylist" a90ft-exec:/srv/a90ft/html/paylist || exit 2
docker cp "$BASE/support/kode_unik_alloc.php" a90ft-exec:/srv/a90ft/html/payment/kode_unik_alloc.php || exit 2
for f in finaltree-harness.php qris-release-ddl.sql; do
  docker cp "$BASE/$f" "a90ft-exec:/srv/a90ft/harness/$f" || exit 2
done
docker cp "$BASE/tls/wg/ca.pem" a90ft-exec:/srv/a90ft/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a90ft-exec:/srv/a90ft/authority/ca-v2.pem || exit 2
docker exec a90ft-exec sh -c '
  chown 1000:1005 /srv/a90ft/authority /srv/a90ft/authority/ca-wg.pem /srv/a90ft/authority/ca-v2.pem
  chmod 0750 /srv/a90ft/authority
  chmod 0644 /srv/a90ft/authority/ca-wg.pem /srv/a90ft/authority/ca-v2.pem
  find /srv/a90ft/html/paylist /srv/a90ft/html/payment -type d -exec chmod 0755 {} +
  find /srv/a90ft/html/paylist /srv/a90ft/html/payment -type f -exec chmod 0644 {} +
  chmod 0755 /srv/a90ft/harness; chmod 0644 /srv/a90ft/harness/*'
echo "lint PHP final bayarQR+paylist+helper asli+harness:"
docker exec a90ft-exec sh -c 'fail=0; for f in /srv/a90ft/html/bayarQR/*.php /srv/a90ft/html/paylist/*.php /srv/a90ft/harness/finaltree-harness.php /srv/a90ft/html/functions/poin.php /srv/a90ft/html/functions/kontak.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree gabungan+harness" $?
docker exec a90ft-nonexec sh -c 'test ! -e /srv/a90ft/paylist-release-authority.json && test ! -e /srv/a90ft/authority && test ! -e /srv/a90ft/html/paylist'
ck "non-executor tanpa config/journal/lock/CA/tree paylist" $?
cat > "$BASE/gen/a90ft-sess.php" <<'PHP'
<?php
session_save_path('/srv/a90ft/sess');
session_id('a90ftsessIzzudin');
session_start();
$_SESSION['username'] = 'Izzudin';
$_SESSION['csrf_token'] = 'a90ft-csrf';
session_write_close();
echo 'ok';
PHP
for c in a90ft-exec a90ft-nonexec; do
  docker cp "$BASE/gen/a90ft-sess.php" "$c:/tmp/a90ft-sess.php"
  docker exec "$c" setpriv --reuid=1000 --regid=1005 --clear-groups php /tmp/a90ft-sess.php
  echo " sesi $c"
done
rm -f "$BASE/gen/a90ft-sess.php"
start_web() {
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1000 --regid=1005 \
    --clear-groups php -d session.save_path=/srv/a90ft/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a90ft/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done
  return 1
}
start_web a90ft-exec 18495; ck "web SAPI executor hidup uid1000" $?
start_web a90ft-nonexec 18496; ck "web SAPI non-executor hidup uid1000" $?
HENV="-e A90FT_ADMIN_WG_PW -e A90FT_ADMIN_V2_PW -e A90FT_NOTIFY_SECRET -e A90FT_PRIM_V2_PW -e A90FT_PRIM_V2_USER"
phase() {
  echo "--- fase $1 ---"
  docker exec $HENV a90ft-exec php /srv/a90ft/harness/finaltree-harness.php "$1" \
    > "$BASE/gen/phase-$1.log" 2>&1
  rc=$?
  cat "$BASE/gen/phase-$1.log"
  return $rc
}
# config disabled dulu -> genesis -> enabled iso
python3 "$BASE/finaltree-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a90ft-exec:/srv/a90ft/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a90ft-exec sh -c 'chown 1000:1005 /srv/a90ft/paylist-release-authority.json; chmod 0640 /srv/a90ft/paylist-release-authority.json'
OUT=$(docker exec a90ft-exec sh -c 'cd /srv/a90ft/html && setpriv --reuid=1000 --regid=1005 --clear-groups php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal operator uid1000 config disabled" $?
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/finaltree-gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a90ft-exec:/srv/a90ft/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a90ft-exec sh -c 'chown 1000:1005 /srv/a90ft/paylist-release-authority.json; chmod 0640 /srv/a90ft/paylist-release-authority.json'
echo "stat provisi executor (mode uid gid path):"
docker exec a90ft-exec stat -c '%a %u %g %n' /srv/a90ft /srv/a90ft/authority \
  /srv/a90ft/paylist-release-authority.json /srv/a90ft/authority/release.lock \
  /srv/a90ft/authority/cross-audit.jsonl /srv/a90ft/authority/ca-wg.pem \
  /srv/a90ft/authority/ca-v2.pem /srv/a90ft/html/db_config.php
phase setup; ck "fase setup" $?
phase main; ck "fase main helper asli+CAS otomatis+takeover UNKNOWN" $?
phase legacy; ck "fase legacy WG-only fail-closed+global OFF+ingress/queue" $?
docker exec a90ft-nonexec sh -c 'test ! -e /srv/a90ft/paylist-release-authority.json && test ! -e /srv/a90ft/authority'
ck "non-executor tetap tanpa provisi akhir" $?
HPASS=$(grep -h -o 'PASS=[0-9]*' "$BASE"/gen/phase-*.log | cut -d= -f2 | awk '{s+=$1} END {print s+0}')
HFAIL=$(grep -h -o 'FAIL=[0-9]*' "$BASE"/gen/phase-*.log | cut -d= -f2 | awk '{s+=$1} END {print s+0}')
echo "harness gabungan PASS=$HPASS FAIL=$HFAIL"
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a90ft-exec --filter name=a90ft-nonexec \
  --filter name=a90ft-db-wg --filter name=a90ft-db-v2 -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
[ -e "$BASE/wg-schema.sql" ] && LEFTF=1
LEFTN=$(docker network ls --filter name=a90ft-net -q | wc -l)
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT90-B finaltree PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] || exit 1
exit 0
