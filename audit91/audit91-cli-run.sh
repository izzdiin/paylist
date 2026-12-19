#!/bin/bash
# Audit91 CLI runner — laptopgrt2 saja, staging terisolasi.
# Executor WG: kedua tree final komposit audit90+audit91,
# config/journal/lock/CA di luar webroot 0770 grup authority,
# db_config web host SALAH + 0640 grup web (operator/backup
# tidak bisa baca). Non-executor: kedua tree tanpa provisi.
# 2 host DB MariaDB TLS CA terpisah, RO/writer scoped
# REQUIRE SSL. Produksi tidak disentuh. Secret acak per run,
# tidak dicetak, dibuang cleanup.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit91-work
for f in audit91-cli-harness.php audit91-cli-gen-config.py audit91-probe-nonexecutor.php \
         finaltree-poin.php finaltree-kontak.php qris-release-ddl.sql \
         support/kode_unik_alloc.php; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$BASE/finalfull/bayarQR" ] && [ -d "$BASE/finalfull/paylist" ] \
  || { echo "GAGAL tree finalfull"; exit 2; }
DEV2_SCHEMA=/root/audit88-parity-work/dev2-schema.sql
[ -f "$DEV2_SCHEMA" ] || { echo "GAGAL dev2-schema prasyarat"; exit 2; }
echo "dev2-schema sha256=$(sha256sum "$DEV2_SCHEMA" | cut -d' ' -f1)"
for f in bayarQR/release_authority.php paylist/release_authority.php \
         bayarQR/containment_release.php paylist/containment_release.php \
         bayarQR/containment_b.php paylist/containment_b.php \
         bayarQR/qris_apply.php; do
  echo "final $f sha256=$(sha256sum "$BASE/finalfull/$f" | cut -d' ' -f1)"
done
echo "helper poin asli deV2 sha256=$(sha256sum "$BASE/finaltree-poin.php" | cut -d' ' -f1)"
echo "helper kontak asli deV2 sha256=$(sha256sum "$BASE/finaltree-kontak.php" | cut -d' ' -f1)"
[ "$(sha256sum "$BASE/finalfull/bayarQR/qris_apply.php" | cut -d' ' -f1)" = "07fcb6d45ed4b49957c24b4d46bc49da0ad9c613bb012d3a205d08e1dcc92285" ] || { echo "GAGAL hash qris_apply bukan tree final audit89"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-poin.php" | cut -d' ' -f1)" = "5cb9090b0d51e37055246e9d1ce4aa2064933bd292a75a8172f48bd6877d73a2" ] || { echo "GAGAL hash poin bukan helper deV2"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-kontak.php" | cut -d' ' -f1)" = "0c40a4d256db3ca7d88bf9e1baf5150424229927f89b54487d130a440dc3dbc8" ] || { echo "GAGAL hash kontak bukan helper deV2"; exit 2; }
cmp -s "$BASE/finalfull/bayarQR/release_authority.php" "$BASE/finalfull/paylist/release_authority.php" \
  || { echo "GAGAL release_authority kedua tree tidak identik"; exit 2; }
grep -q "paylist_release_authority_cli_executor_conn" "$BASE/finalfull/bayarQR/containment_release.php" \
  && grep -q "paylist_release_authority_cli_executor_conn" "$BASE/finalfull/paylist/containment_release.php" \
  || { echo "GAGAL entry eksekutor audit91 absen"; exit 2; }
if grep -rn "cli_conn(\$treeBilling" "$BASE/finalfull/bayarQR/containment_release.php" "$BASE/finalfull/paylist/containment_release.php" | grep -q writer; then
  echo "GAGAL writer tree hardcoded audit90 masih ada"; exit 2
fi
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A91_RO_WG_PW=$(pw) A91_WR_WG_PW=$(pw) A91_RO_V2_PW=$(pw) A91_WR_V2_PW=$(pw)
export A91_ADMIN_WG_PW=$(pw) A91_ADMIN_V2_PW=$(pw)
cleanup() {
  docker rm -f a91-exec a91-nonexec a91-db-wg a91-db-v2 >/dev/null 2>&1
  docker network rm a91-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/wg-schema.sql"
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.26.0.0/16 a91-net >/dev/null || exit 2
echo "network iso a91-net 172.26.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"
chmod 700 "$BASE/gen"
echo "AUDIT91 CLI mulai waktu=$(date -Is) host=$(hostname)"
mk_tls() {
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=AUDIT91 CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls "$BASE/tls/wg" 172.26.0.98 a91-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.26.0.99 a91-db-v2 || exit 2
for h in wg v2; do
  echo "TLS $h ca_fp=$(openssl x509 -in "$BASE/tls/$h/ca.pem" -noout -fingerprint -sha256 | cut -d= -f2)"
  echo "TLS $h server_san=$(openssl x509 -in "$BASE/tls/$h/server-cert.pem" -noout -ext subjectAltName 2>/dev/null | tail -1 | tr -d ' ')"
done
start_db() {
  docker run -d --name "$1" --network a91-net --ip "$2" --hostname "$3" \
    --memory=256m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a91-db-wg 172.26.0.98 a91-db-wg 9001 "$BASE/tls/wg" "$ROOT_WG_PW" || exit 2
start_db a91-db-v2 172.26.0.99 a91-db-v2 9002 "$BASE/tls/v2" "$ROOT_V2_PW" || exit 2
wait_db() {
  for i in $(seq 1 240); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db a91-db-wg "$ROOT_WG_PW"; ck "DB wg iso hidup 172.26.0.98" $?
wait_db a91-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso hidup 172.26.0.99" $?
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a91-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a91_wg_iso;
  CREATE USER 'a91_admin_wg'@'172.%' IDENTIFIED BY '$A91_ADMIN_WG_PW';
  GRANT ALL PRIVILEGES ON a91_wg_iso.* TO 'a91_admin_wg'@'172.%';
  CREATE USER 'a91_ro_wg'@'172.%' IDENTIFIED BY '$A91_RO_WG_PW' REQUIRE SSL;
  GRANT SELECT ON a91_wg_iso.* TO 'a91_ro_wg'@'172.%';
  CREATE USER 'a91_writer_wg'@'172.%' IDENTIFIED BY '$A91_WR_WG_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a91_wg_iso.* TO 'a91_writer_wg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a91-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a91_v2_iso;
  CREATE USER 'a91_admin_v2'@'172.%' IDENTIFIED BY '$A91_ADMIN_V2_PW';
  GRANT ALL PRIVILEGES ON a91_v2_iso.* TO 'a91_admin_v2'@'172.%';
  CREATE USER 'a91_ro_v2'@'172.%' IDENTIFIED BY '$A91_RO_V2_PW' REQUIRE SSL;
  GRANT SELECT ON a91_v2_iso.* TO 'a91_ro_v2'@'172.%';
  CREATE USER 'a91_writer_v2'@'172.%' IDENTIFIED BY '$A91_WR_V2_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a91_v2_iso.* TO 'a91_writer_v2'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
echo "user DB scoped dibuat (RO SELECT REQUIRE SSL, writer DML REQUIRE SSL, admin per-skema; tanpa user primer web)"
GRANTS_WG=$(docker exec -e MYSQL_PWD="$ROOT_WG_PW" a91-db-wg mariadb -h127.0.0.1 -uroot -N -e "SHOW GRANTS FOR 'a91_ro_wg'@'172.%'; SHOW GRANTS FOR 'a91_writer_wg'@'172.%';")
echo "grants wg (hash redaksi): $(printf '%s' "$GRANTS_WG" | sed -E "s/IDENTIFIED BY PASSWORD '[^']*'/IDENTIFIED BY PASSWORD '<redacted>'/g")"
printf '%s' "$GRANTS_WG" | grep -q "GRANT SELECT ON \`a91_wg_iso\`" \
  && printf '%s' "$GRANTS_WG" | grep -q "GRANT SELECT, INSERT, UPDATE, DELETE ON \`a91_wg_iso\`" \
  && ! printf '%s' "$GRANTS_WG" | grep -v "GRANT USAGE" | grep -q "ON \*\.\*"
ck "grant RO/writer wg scoped skema saja (USAGE *.* saja)" $?
GRANTS_V2=$(docker exec -e MYSQL_PWD="$ROOT_V2_PW" a91-db-v2 mariadb -h127.0.0.1 -uroot -N -e "SHOW GRANTS FOR 'a91_ro_v2'@'172.%'; SHOW GRANTS FOR 'a91_writer_v2'@'172.%';")
echo "grants v2 (hash redaksi): $(printf '%s' "$GRANTS_V2" | sed -E "s/IDENTIFIED BY PASSWORD '[^']*'/IDENTIFIED BY PASSWORD '<redacted>'/g")"
printf '%s' "$GRANTS_V2" | grep -q "GRANT SELECT ON \`a91_v2_iso\`" \
  && printf '%s' "$GRANTS_V2" | grep -q "GRANT SELECT, INSERT, UPDATE, DELETE ON \`a91_v2_iso\`" \
  && ! printf '%s' "$GRANTS_V2" | grep -v "GRANT USAGE" | grep -q "ON \*\.\*"
ck "grant RO/writer v2 scoped skema saja (USAGE *.* saja)" $?
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a91-db-wg mariadb -h127.0.0.1 -uroot a91_wg_iso \
  < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a91-db-v2 mariadb -h127.0.0.1 -uroot a91_v2_iso \
  < "$DEV2_SCHEMA" || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a91-db-v2 mariadb -h127.0.0.1 -uroot a91_v2_iso \
  < "$BASE/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg (staging schema-only) + v2 (deV2) + DDL tuple qris terimpor waktu=$(date -Is)"
docker run -d --name a91-exec --network a91-net --ip 172.26.0.100 \
  --hostname a91-exec --memory=160m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a91-nonexec --network a91-net --ip 172.26.0.101 \
  --hostname a91-nonexec --memory=160m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a91-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a91-nonexec --format '{{json .Mounts}}')"
setup_tree() {
  docker exec "$1" mkdir -p /srv/a91/html/functions /srv/a91/html/payment /srv/a91/sess /srv/a91/harness || return 1
  docker cp "$BASE/finalfull/bayarQR" "$1:/srv/a91/html/bayarQR" || return 1
  docker cp "$BASE/finalfull/paylist" "$1:/srv/a91/html/paylist" || return 1
  docker cp "$BASE/finaltree-poin.php" "$1:/srv/a91/html/functions/poin.php" || return 1
  docker cp "$BASE/finaltree-kontak.php" "$1:/srv/a91/html/functions/kontak.php" || return 1
  docker cp "$BASE/support/kode_unik_alloc.php" "$1:/srv/a91/html/payment/kode_unik_alloc.php" || return 1
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a91/html/csrf.php" || return 1
  # db_config web: host salah + kredensial salah + hanya grup web.
  cat > "$BASE/gen/db_config.php" <<'PHP'
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '127.0.0.1');
define('DB_USERNAME', 'a91_web_wrong');
define('DB_PASSWORD', 'wrong-iso-only');
define('DB_NAME', 'a91_wrong_iso');
$conn = @new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306);
PHP
  chmod 600 "$BASE/gen/db_config.php"
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a91/html/db_config.php" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a91 /srv/a91/sess
    chmod 0751 /srv/a91; chmod 0750 /srv/a91/sess
    find /srv/a91/html -type d -exec chmod 0755 {} +
    find /srv/a91/html -type f -exec chmod 0644 {} +
    chown 0:1006 /srv/a91/html/db_config.php; chmod 0640 /srv/a91/html/db_config.php'
}
setup_tree a91-exec; ck "setup executor kedua tree final db_config salah 0640 grup web" $?
setup_tree a91-nonexec; ck "setup non-executor kedua tree final tanpa provisi otoritas" $?
docker exec a91-exec mkdir -p /srv/a91/authority || exit 2
for f in audit91-cli-harness.php audit91-probe-nonexecutor.php qris-release-ddl.sql; do
  docker cp "$BASE/$f" "a91-exec:/srv/a91/harness/$f" || exit 2
done
docker cp "$BASE/tls/wg/ca.pem" a91-exec:/srv/a91/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a91-exec:/srv/a91/authority/ca-v2.pem || exit 2
docker exec a91-exec sh -c '
  chown 1000:1005 /srv/a91/authority /srv/a91/authority/ca-wg.pem /srv/a91/authority/ca-v2.pem
  chmod 0770 /srv/a91/authority
  chmod 0644 /srv/a91/authority/ca-wg.pem /srv/a91/authority/ca-v2.pem
  chmod 0755 /srv/a91/harness; chmod 0644 /srv/a91/harness/*'
echo "lint PHP final kedua tree+helper+harness+probe:"
docker exec a91-exec sh -c 'fail=0; for f in /srv/a91/html/bayarQR/*.php /srv/a91/html/paylist/*.php /srv/a91/harness/audit91-cli-harness.php /srv/a91/harness/audit91-probe-nonexecutor.php /srv/a91/html/functions/poin.php /srv/a91/html/functions/kontak.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree final kedua+harness" $?
docker exec a91-nonexec sh -c 'test ! -e /srv/a91/paylist-release-authority.json && test ! -e /srv/a91/authority'
ck "non-executor tanpa config/journal/lock/CA" $?
# wrong host: kedua tree CLI di non-executor wajib BLOCK disabled
for tree in bayarQR paylist; do
  OUT=$(docker exec a91-nonexec sh -c "cd /srv/a91/html && setpriv --reuid=1000 --regid=1005 --clear-groups php $tree/containment_release.php --log=1 --payment=1 --actor=Izzudin --evidence=A91-BUKTI-HOST-9001 --paid-at='2026-12-18 08:00:00' --target=1 --provider=shopeepay" 2>&1)
  echo "nonexec $tree release: $OUT"
  has "$OUT" 'BLOCK_DISABLED'; ck "wrong host non-executor $tree release BLOCK_DISABLED nol kredit" $?
  OUT=$(docker exec a91-nonexec sh -c "cd /srv/a91/html && setpriv --reuid=1000 --regid=1005 --clear-groups php $tree/containment_release.php --list" 2>&1)
  echo "nonexec $tree list: $OUT"
  has "$OUT" 'BLOCK'; ck "wrong host non-executor $tree list BLOCK" $?
done
# config disabled -> genesis via bayarQR -> enabled iso
python3 "$BASE/audit91-cli-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 0 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a91-exec:/srv/a91/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a91-exec sh -c 'chown 1000:1005 /srv/a91/paylist-release-authority.json; chmod 0640 /srv/a91/paylist-release-authority.json'
OUT=$(docker exec a91-exec sh -c 'cd /srv/a91/html && setpriv --reuid=1000 --regid=1005 --clear-groups php bayarQR/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal bayarQR (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal operator uid1000 via bayarQR config disabled" $?
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/audit91-cli-gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a91-exec:/srv/a91/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a91-exec sh -c 'chown 1000:1005 /srv/a91/paylist-release-authority.json; chmod 0640 /srv/a91/paylist-release-authority.json'
echo "stat provisi executor (mode uid gid path):"
docker exec a91-exec stat -c '%a %u %g %n' /srv/a91 /srv/a91/authority \
  /srv/a91/paylist-release-authority.json /srv/a91/authority/release.lock \
  /srv/a91/authority/cross-audit.jsonl /srv/a91/authority/ca-wg.pem \
  /srv/a91/authority/ca-v2.pem /srv/a91/html/db_config.php
HENV="-e A91_ADMIN_WG_PW -e A91_ADMIN_V2_PW"
docker exec $HENV a91-exec php /srv/a91/harness/audit91-cli-harness.php \
  > "$BASE/gen/harness.log" 2>&1
HRC=$?
cat "$BASE/gen/harness.log"
ck "harness CLI audit91" $HRC
HPASS=$(grep -h -o 'PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -h -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
echo "harness PASS=$HPASS FAIL=$HFAIL"
docker exec a91-nonexec sh -c 'test ! -e /srv/a91/paylist-release-authority.json && test ! -e /srv/a91/authority'
ck "non-executor tetap tanpa provisi akhir" $?
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a91-exec --filter name=a91-nonexec \
  --filter name=a91-db-wg --filter name=a91-db-v2 -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
[ -e "$BASE/wg-schema.sql" ] && LEFTF=1
LEFTN=$(docker network ls --filter name=a91-net -q | wc -l)
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT91 CLI PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] || exit 1
exit 0
