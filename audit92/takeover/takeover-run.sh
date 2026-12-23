#!/bin/bash
# Audit92 takeover runner — laptopgrt2 saja, staging terisolasi.
# 2 DB MariaDB TLS terpisah (wg 172.29.0.98 / v2 .99), executor
# .100 kedua tree + authority, non-executor .101 bayarQR saja
# tanpa provisi. Web SAPI uid1002/gid1006 disjoint operator
# 1000/backup1001/grup authority1005. Tree: audit89 final +
# merged-final audit92 takeover (basis merged-final audit91).
# Secret acak per run, tidak dicetak, dibuang cleanup.
# Produksi/deV2/device tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit92-takeover-work
A91BASE=/root/audit91-composed-work
A89=/root/audit89-work
for f in takeover-harness.php takeover-gen-config.py finaltree-poin.php \
         finaltree-kontak.php qris-release-ddl.sql support/kode_unik_alloc.php \
         merged-final/bayarQR/release_authority.php merged-final/bayarQR/containment_b.php \
         merged-final/bayarQR/containment_release.php merged-final/paylist/containment_b.php \
         merged-final/paylist/containment_release.php \
         merged-final/bayarQR/release_authority.php \
         merged-final/paylist/release_authority.php \
         merged-final/bayarQR/qris_apply.php; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$A89/final/bayarQR" ] && [ -d "$A89/final/paylist" ] \
  || { echo "GAGAL tree audit89 final"; exit 2; }
DEV2_SCHEMA=/root/audit88-parity-work/dev2-schema.sql
[ -f "$DEV2_SCHEMA" ] || { echo "GAGAL dev2-schema prasyarat"; exit 2; }
echo "dev2-schema sha256=$(sha256sum "$DEV2_SCHEMA" | cut -d' ' -f1)"
for f in merged-final/bayarQR/release_authority.php merged-final/paylist/release_authority.php \
         merged-final/bayarQR/qris_apply.php finaltree-poin.php finaltree-kontak.php; do
  echo "$f sha256=$(sha256sum "$BASE/$f" | cut -d' ' -f1)"
done
grep -q "BLOCK_DIALECT_MISMATCH" "$BASE/merged-final/bayarQR/release_authority.php" \
  && grep -q "prepare_resolve" "$BASE/merged-final/bayarQR/release_authority.php" \
  && grep -q "Audit92 takeover deferred" "$BASE/merged-final/bayarQR/release_authority.php" \
  && cmp -s "$BASE/merged-final/bayarQR/release_authority.php" "$BASE/merged-final/paylist/release_authority.php" \
  || { echo "GAGAL overlay tidak memuat binding takeover audit92/identik"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-poin.php" | cut -d' ' -f1)" = "5cb9090b0d51e37055246e9d1ce4aa2064933bd292a75a8172f48bd6877d73a2" ] || { echo "GAGAL hash poin helper deV2"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-kontak.php" | cut -d' ' -f1)" = "0c40a4d256db3ca7d88bf9e1baf5150424229927f89b54487d130a440dc3dbc8" ] || { echo "GAGAL hash kontak helper deV2"; exit 2; }
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A92T_RO_WG_PW=$(pw) A92T_WR_WG_PW=$(pw) A92T_RO_V2_PW=$(pw) A92T_WR_V2_PW=$(pw)
export A92T_ADMIN_WG_PW=$(pw) A92T_ADMIN_V2_PW=$(pw)
export A92T_WEB_WG_PW=$(pw) A92T_WEB_V2_PW=$(pw)
export A92T_NOTIFY_SECRET=$(pw)
cleanup() {
  docker rm -f a92t-exec a92t-nonexec a92t-db-wg a92t-db-v2 >/dev/null 2>&1
  docker network rm a92t-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/wg-schema.sql"
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.29.0.0/16 a92t-net >/dev/null || exit 2
echo "network iso a92t-net 172.29.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"; chmod 700 "$BASE/gen"
echo "AUDIT92 takeover mulai waktu=$(date -Is) host=$(hostname)"
mk_tls() {
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=AUDIT92T CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls "$BASE/tls/wg" 172.29.0.98 a92t-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.29.0.99 a92t-db-v2 || exit 2
start_db() {
  docker run -d --name "$1" --network a92t-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a92t-db-wg 172.29.0.98 a92t-db-wg 9201 "$BASE/tls/wg" "$ROOT_WG_PW" || exit 2
start_db a92t-db-v2 172.29.0.99 a92t-db-v2 9202 "$BASE/tls/v2" "$ROOT_V2_PW" || exit 2
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db a92t-db-wg "$ROOT_WG_PW"; ck "DB wg iso TLS hidup 172.29.0.98" $?
wait_db a92t-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso TLS hidup 172.29.0.99" $?
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a92t-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a92t_wg_iso;
  CREATE USER 'a92t_admin_wg'@'172.%' IDENTIFIED BY '$A92T_ADMIN_WG_PW';
  GRANT ALL PRIVILEGES ON a92t_wg_iso.* TO 'a92t_admin_wg'@'172.%';
  CREATE USER 'a92t_ro_wg'@'172.%' IDENTIFIED BY '$A92T_RO_WG_PW' REQUIRE SSL;
  GRANT SELECT ON a92t_wg_iso.* TO 'a92t_ro_wg'@'172.%';
  CREATE USER 'a92t_writer_wg'@'172.%' IDENTIFIED BY '$A92T_WR_WG_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a92t_wg_iso.* TO 'a92t_writer_wg'@'172.%';
  CREATE USER 'a92t_web_wg'@'172.%' IDENTIFIED BY '$A92T_WEB_WG_PW';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a92t-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a92t_v2_iso;
  CREATE USER 'a92t_admin_v2'@'172.%' IDENTIFIED BY '$A92T_ADMIN_V2_PW';
  GRANT ALL PRIVILEGES ON a92t_v2_iso.* TO 'a92t_admin_v2'@'172.%';
  CREATE USER 'a92t_ro_v2'@'172.%' IDENTIFIED BY '$A92T_RO_V2_PW' REQUIRE SSL;
  GRANT SELECT ON a92t_v2_iso.* TO 'a92t_ro_v2'@'172.%';
  CREATE USER 'a92t_writer_v2'@'172.%' IDENTIFIED BY '$A92T_WR_V2_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a92t_v2_iso.* TO 'a92t_writer_v2'@'172.%';
  CREATE USER 'a92t_web_v2'@'172.%' IDENTIFIED BY '$A92T_WEB_V2_PW';
  FLUSH PRIVILEGES;" || exit 2
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a92t-db-wg mariadb -h127.0.0.1 -uroot a92t_wg_iso \
  < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a92t-db-v2 mariadb -h127.0.0.1 -uroot a92t_v2_iso \
  < "$DEV2_SCHEMA" || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a92t-db-v2 mariadb -h127.0.0.1 -uroot a92t_v2_iso \
  < "$BASE/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg staging + v2 deV2 + DDL tuple terimpor waktu=$(date -Is)"
# Tabel seed harness dibuat SEBELUM grant web agar grant
# least-privilege per-tabel mencakupnya (run1: paylist_config
# v2 lahir sesudah grant -> notify v2 401).
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a92t-db-v2 mariadb -h127.0.0.1 -uroot a92t_v2_iso -e "
  CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64));
  CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64));
  CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64));
  CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT);
  CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT);
  CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL);" || exit 2
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a92t-db-wg mariadb -h127.0.0.1 -uroot a92t_wg_iso -e "
  CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL);" || exit 2
# Web least-privilege: SELECT/INSERT/UPDATE tabel skema sendiri
# KECUALI tabel operasi release; tanpa DELETE, tanpa skema lain.
grant_web() { # container rootpw schema user exclude_csv
  # Tabel operasi/manual release: SELECT saja untuk matcher
  # (tanpa SELECT, cek klaim spent fail-closed A37); tulis
  # hanya writer otoritas. Tabel lain S/I/U skema sendiri.
  docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "
    SELECT CONCAT('GRANT SELECT,INSERT,UPDATE ON \`$3\`.\`', TABLE_NAME,
      '\` TO \'$4\'@\'172.%\';')
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA='$3' AND TABLE_NAME NOT IN ($5)
    UNION ALL
    SELECT CONCAT('GRANT SELECT ON \`$3\`.\`', TABLE_NAME,
      '\` TO \'$4\'@\'172.%\';')
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA='$3' AND TABLE_NAME IN ($5);" \
    | docker exec -i -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot \
    || return 1
  docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -e "FLUSH PRIVILEGES;"
}
grant_web a92t-db-wg "$ROOT_WG_PW" a92t_wg_iso a92t_web_wg "'paylist_manual_operations','paylist_manual_releases'"
ck "grant web wg least-privilege (tanpa ops release/DELETE/skema lain)" $?
grant_web a92t-db-v2 "$ROOT_V2_PW" a92t_v2_iso a92t_web_v2 "'qris_release_operations','qris_manual_releases','qris_manual_operations'"
ck "grant web v2 least-privilege (tanpa ops release/DELETE/skema lain)" $?
docker run -d --name a92t-exec --network a92t-net --ip 172.29.0.100 \
  --hostname a92t-exec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a92t-nonexec --network a92t-net --ip 172.29.0.101 \
  --hostname a92t-nonexec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a92t-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a92t-nonexec --format '{{json .Mounts}}')"
setup_users() {
  docker exec "$1" sh -c '
    groupadd -g 1005 a92tauthority; groupadd -g 1006 a92twebgrp
    useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a92top
    useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a92tbackup
    useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a92tweb
    mkdir -p /srv/a92t/html/functions /srv/a92t/sess /srv/a92t/harness'
}
setup_common() { # container dbhost webuser webpw dbname
  setup_users "$1" || return 1
  docker cp "$A89/final/bayarQR" "$1:/srv/a92t/html/bayarQR" || return 1
  docker cp "$BASE/finaltree-poin.php" "$1:/srv/a92t/html/functions/poin.php" || return 1
  docker cp "$BASE/finaltree-kontak.php" "$1:/srv/a92t/html/functions/kontak.php" || return 1
  docker cp "$BASE/merged-final/bayarQR/containment_b.php" "$1:/srv/a92t/html/bayarQR/containment_b.php" || return 1
  docker cp "$BASE/merged-final/bayarQR/containment_release.php" "$1:/srv/a92t/html/bayarQR/containment_release.php" || return 1
  docker cp "$BASE/merged-final/bayarQR/release_authority.php" "$1:/srv/a92t/html/bayarQR/release_authority.php" || return 1
  docker cp "$BASE/merged-final/bayarQR/qris_apply.php" "$1:/srv/a92t/html/bayarQR/qris_apply.php" || return 1
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a92t/html/csrf.php" || return 1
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
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a92t/html/db_config.php" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a92t; chmod 0751 /srv/a92t
    find /srv/a92t/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
    find /srv/a92t/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
    chown 1000:1006 /srv/a92t/html/db_config.php; chmod 0640 /srv/a92t/html/db_config.php
    chown 1002:1006 /srv/a92t/sess; chmod 0700 /srv/a92t/sess
    chown root:root /srv/a92t/harness; chmod 0755 /srv/a92t/harness'
}
setup_common a92t-exec 172.29.0.98 a92t_web_wg "$A92T_WEB_WG_PW" a92t_wg_iso
ck "setup executor web1002 disjoint db_config web wg saja" $?
setup_common a92t-nonexec 172.29.0.99 a92t_web_v2 "$A92T_WEB_V2_PW" a92t_v2_iso
ck "setup non-executor web1002 db_config web v2 saja tanpa provisi" $?
docker exec a92t-exec mkdir -p /srv/a92t/html/payment /srv/a92t/authority/backups || exit 2
docker cp "$A89/final/paylist" a92t-exec:/srv/a92t/html/paylist || exit 2
docker cp "$BASE/merged-final/paylist/containment_b.php" a92t-exec:/srv/a92t/html/paylist/containment_b.php || exit 2
docker cp "$BASE/merged-final/paylist/containment_release.php" a92t-exec:/srv/a92t/html/paylist/containment_release.php || exit 2
docker cp "$BASE/merged-final/paylist/release_authority.php" a92t-exec:/srv/a92t/html/paylist/release_authority.php || exit 2
docker cp "$BASE/support/kode_unik_alloc.php" a92t-exec:/srv/a92t/html/payment/kode_unik_alloc.php || exit 2
docker cp "$BASE/takeover-harness.php" a92t-exec:/srv/a92t/harness/takeover-harness.php || exit 2
docker cp "$BASE/tls/wg/ca.pem" a92t-exec:/srv/a92t/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a92t-exec:/srv/a92t/authority/ca-v2.pem || exit 2
docker exec a92t-exec sh -c '
  chown 1000:1005 /srv/a92t/authority /srv/a92t/authority/backups /srv/a92t/authority/ca-wg.pem /srv/a92t/authority/ca-v2.pem
  chmod 0770 /srv/a92t/authority /srv/a92t/authority/backups
  chmod 0640 /srv/a92t/authority/ca-wg.pem /srv/a92t/authority/ca-v2.pem
  find /srv/a92t/html/paylist /srv/a92t/html/payment -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a92t/html/paylist /srv/a92t/html/payment -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chmod 0644 /srv/a92t/harness/takeover-harness.php'
echo "lint PHP tree gabungan+harness:"
docker exec a92t-exec sh -c 'fail=0; for f in /srv/a92t/html/bayarQR/*.php /srv/a92t/html/paylist/*.php /srv/a92t/harness/takeover-harness.php /srv/a92t/html/functions/poin.php /srv/a92t/html/functions/kontak.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree audit92-takeover+harness" $?
docker exec a92t-nonexec sh -c 'test ! -e /srv/a92t/paylist-release-authority.json && test ! -e /srv/a92t/authority && test ! -e /srv/a92t/html/paylist'
ck "non-executor tanpa config/journal/lock/CA/tree paylist" $?
start_web() {
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1002 --regid=1006 \
    --clear-groups --no-new-privs php -d session.save_path=/srv/a92t/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a92t/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done
  return 1
}
start_web a92t-exec 18597; ck "web SAPI executor hidup uid1002 gid1006" $?
start_web a92t-nonexec 18598; ck "web SAPI non-executor hidup uid1002 gid1006" $?
python3 "$BASE/takeover-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a92t-exec:/srv/a92t/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a92t-exec sh -c 'chown 1000:1005 /srv/a92t/paylist-release-authority.json; chmod 0640 /srv/a92t/paylist-release-authority.json'
OUT=$(docker exec a92t-exec sh -c 'cd /srv/a92t/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal+anchor operator config disabled" $?; has "$OUT" '"ok":true' || exit 2
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/takeover-gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a92t-exec:/srv/a92t/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a92t-exec sh -c 'chown 1000:1005 /srv/a92t/paylist-release-authority.json; chmod 0640 /srv/a92t/paylist-release-authority.json'
echo "stat provisi executor (mode uid gid path):"
docker exec a92t-exec stat -c '%a %u %g %n' /srv/a92t /srv/a92t/authority \
  /srv/a92t/paylist-release-authority.json /srv/a92t/authority/release.lock \
  /srv/a92t/authority/cross-audit.jsonl /srv/a92t/html/db_config.php
docker exec -e A92T_ADMIN_WG_PW -e A92T_ADMIN_V2_PW -e A92T_NOTIFY_SECRET \
  -e A92T_WEB_WG_PW -e A92T_WEB_V2_PW \
  a92t-exec php /srv/a92t/harness/takeover-harness.php \
  > "$BASE/gen/harness.log" 2>&1
RC=$?
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
docker exec a92t-nonexec sh -c 'test ! -e /srv/a92t/paylist-release-authority.json && test ! -e /srv/a92t/authority'
ck "non-executor tetap tanpa provisi akhir" $?
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a92t-exec --filter name=a92t-nonexec \
  --filter name=a92t-db-wg --filter name=a92t-db-v2 -q | wc -l)
LEFTN=$(docker network ls --filter name=a92t-net -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
[ -e "$BASE/wg-schema.sql" ] && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT92 takeover PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL rc=$RC) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] && [ "$RC" = "0" ] || exit 1
exit 0
