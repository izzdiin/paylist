#!/bin/bash
# Audit93 gabungan runner — laptopgrt2 saja, staging terisolasi.
# 2 DB MariaDB TLS terpisah (wg 172.30.0.98 / v2 .99), executor
# .100 kedua tree + authority, non-executor .101 bayarQR saja
# tanpa provisi. Web SAPI uid1002/gid1006 disjoint operator
# 1000/backup1001/grup authority1005. Tree: audit89 final +
# final gabungan audit93 rerun = checkpoint merged-final
# (authority identik b0db9ba2, checkpoint CAS + scan
# audit85-handoff) + WG paylist_apply 23e5c561. Sink CAS
# checkpoint_sink.py cd530dd7 di host iso 172.30.0.1:18793,
# genesis tercheckpoint via recovery disabled sebelum enable
# iso. Release OFF di luar iso.
# Secret acak per run, tidak dicetak, dibuang cleanup.
# Produksi/deV2/device tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit93-gabungan-work
A91BASE=/root/audit91-composed-work
A89=/root/audit89-work
for f in gabungan-harness.php gabungan-gen-config.py finaltree-poin.php \
         finaltree-kontak.php qris-release-ddl.sql support/kode_unik_alloc.php \
         final/bayarQR/release_authority.php final/bayarQR/containment_b.php \
         final/bayarQR/containment_release.php final/paylist/containment_b.php \
         final/paylist/containment_release.php \
         final/bayarQR/release_authority.php \
         final/paylist/release_authority.php \
         final/bayarQR/qris_apply.php final/paylist/paylist_apply.php checkpoint_sink.py; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$A89/final/bayarQR" ] && [ -d "$A89/final/paylist" ] \
  || { echo "GAGAL tree audit89 final"; exit 2; }
DEV2_SCHEMA=/root/audit88-parity-work/dev2-schema.sql
[ -f "$DEV2_SCHEMA" ] || { echo "GAGAL dev2-schema prasyarat"; exit 2; }
echo "dev2-schema sha256=$(sha256sum "$DEV2_SCHEMA" | cut -d' ' -f1)"
for f in final/bayarQR/release_authority.php final/paylist/release_authority.php \
         final/bayarQR/qris_apply.php finaltree-poin.php finaltree-kontak.php; do
  echo "$f sha256=$(sha256sum "$BASE/$f" | cut -d' ' -f1)"
done
grep -q "BLOCK_DIALECT_MISMATCH" "$BASE/final/bayarQR/release_authority.php" \
  && grep -q "prepare_resolve" "$BASE/final/bayarQR/release_authority.php" \
  && grep -q "Audit92 takeover deferred" "$BASE/final/bayarQR/release_authority.php" \
  && grep -q "START TRANSACTION WITH CONSISTENT SNAPSHOT" "$BASE/final/bayarQR/release_authority.php" \
  && grep -q "Audit93 checkpoint integrasi" "$BASE/final/bayarQR/release_authority.php" \
  && grep -q "audit85-handoff" "$BASE/final/bayarQR/release_authority.php" \
  && grep -q "UNKNOWN commit ekonomi" "$BASE/final/paylist/paylist_apply.php" \
  && cmp -s "$BASE/final/bayarQR/release_authority.php" "$BASE/final/paylist/release_authority.php" \
  || { echo "GAGAL overlay tidak memuat checkpoint audit93/scan audit85-handoff/identik"; exit 2; }
[ "$(sha256sum "$BASE/final/paylist/release_authority.php" | cut -d' ' -f1)" = "b0db9ba29b06175c8cf7e8cc41fdb9984cf624f04f5c0f5993d317c149f7d9a6" ] || { echo "GAGAL hash authority checkpoint b0db9ba2"; exit 2; }
[ "$(sha256sum "$BASE/checkpoint_sink.py" | cut -d' ' -f1)" = "cd530dd796654eb3cb2853f701301f7c405f850e4e2b4663edfc12201bd827c4" ] || { echo "GAGAL hash sink CAS cd530dd7"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-poin.php" | cut -d' ' -f1)" = "5cb9090b0d51e37055246e9d1ce4aa2064933bd292a75a8172f48bd6877d73a2" ] || { echo "GAGAL hash poin helper deV2"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-kontak.php" | cut -d' ' -f1)" = "0c40a4d256db3ca7d88bf9e1baf5150424229927f89b54487d130a440dc3dbc8" ] || { echo "GAGAL hash kontak helper deV2"; exit 2; }
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A93G_RO_WG_PW=$(pw) A93G_WR_WG_PW=$(pw) A93G_RO_V2_PW=$(pw) A93G_WR_V2_PW=$(pw)
export A93G_ADMIN_WG_PW=$(pw) A93G_ADMIN_V2_PW=$(pw)
export A93G_WEB_WG_PW=$(pw) A93G_WEB_V2_PW=$(pw)
export A93G_NOTIFY_SECRET=$(pw)
SINK_PID=""
cleanup() {
  [ -n "$SINK_PID" ] && kill "$SINK_PID" >/dev/null 2>&1
  docker rm -f a93g-exec a93g-nonexec a93g-db-wg a93g-db-v2 >/dev/null 2>&1
  docker network rm a93g-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/wg-schema.sql"
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.30.0.0/16 a93g-net >/dev/null || exit 2
echo "network iso a93g-net 172.30.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"; chmod 700 "$BASE/gen"
echo "AUDIT93 gabungan mulai waktu=$(date -Is) host=$(hostname)"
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
mk_tls "$BASE/tls/wg" 172.30.0.98 a93g-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.30.0.99 a93g-db-v2 || exit 2
start_db() {
  docker run -d --name "$1" --network a93g-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a93g-db-wg 172.30.0.98 a93g-db-wg 9301 "$BASE/tls/wg" "$ROOT_WG_PW" || exit 2
start_db a93g-db-v2 172.30.0.99 a93g-db-v2 9302 "$BASE/tls/v2" "$ROOT_V2_PW" || exit 2
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db a93g-db-wg "$ROOT_WG_PW"; ck "DB wg iso TLS hidup 172.30.0.98" $?
wait_db a93g-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso TLS hidup 172.30.0.99" $?
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a93g-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a93g_wg_iso;
  CREATE USER 'a93g_admin_wg'@'172.%' IDENTIFIED BY '$A93G_ADMIN_WG_PW';
  GRANT ALL PRIVILEGES ON a93g_wg_iso.* TO 'a93g_admin_wg'@'172.%';
  CREATE USER 'a93g_ro_wg'@'172.%' IDENTIFIED BY '$A93G_RO_WG_PW' REQUIRE SSL;
  GRANT SELECT ON a93g_wg_iso.* TO 'a93g_ro_wg'@'172.%';
  CREATE USER 'a93g_writer_wg'@'172.%' IDENTIFIED BY '$A93G_WR_WG_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a93g_wg_iso.* TO 'a93g_writer_wg'@'172.%';
  CREATE USER 'a93g_web_wg'@'172.%' IDENTIFIED BY '$A93G_WEB_WG_PW';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a93g-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a93g_v2_iso;
  CREATE USER 'a93g_admin_v2'@'172.%' IDENTIFIED BY '$A93G_ADMIN_V2_PW';
  GRANT ALL PRIVILEGES ON a93g_v2_iso.* TO 'a93g_admin_v2'@'172.%';
  CREATE USER 'a93g_ro_v2'@'172.%' IDENTIFIED BY '$A93G_RO_V2_PW' REQUIRE SSL;
  GRANT SELECT ON a93g_v2_iso.* TO 'a93g_ro_v2'@'172.%';
  CREATE USER 'a93g_writer_v2'@'172.%' IDENTIFIED BY '$A93G_WR_V2_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a93g_v2_iso.* TO 'a93g_writer_v2'@'172.%';
  CREATE USER 'a93g_web_v2'@'172.%' IDENTIFIED BY '$A93G_WEB_V2_PW';
  FLUSH PRIVILEGES;" || exit 2
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a93g-db-wg mariadb -h127.0.0.1 -uroot a93g_wg_iso \
  < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a93g-db-v2 mariadb -h127.0.0.1 -uroot a93g_v2_iso \
  < "$DEV2_SCHEMA" || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a93g-db-v2 mariadb -h127.0.0.1 -uroot a93g_v2_iso \
  < "$BASE/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg staging + v2 deV2 + DDL tuple terimpor waktu=$(date -Is)"
# Tabel seed harness dibuat SEBELUM grant web agar grant
# least-privilege per-tabel mencakupnya (run1: paylist_config
# v2 lahir sesudah grant -> notify v2 401).
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a93g-db-v2 mariadb -h127.0.0.1 -uroot a93g_v2_iso -e "
  CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64));
  CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64));
  CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64));
  CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT);
  CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT);
  CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL);" || exit 2
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a93g-db-wg mariadb -h127.0.0.1 -uroot a93g_wg_iso -e "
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
grant_web a93g-db-wg "$ROOT_WG_PW" a93g_wg_iso a93g_web_wg "'paylist_manual_operations','paylist_manual_releases'"
ck "grant web wg least-privilege (tanpa ops release/DELETE/skema lain)" $?
grant_web a93g-db-v2 "$ROOT_V2_PW" a93g_v2_iso a93g_web_v2 "'qris_release_operations','qris_manual_releases','qris_manual_operations'"
ck "grant web v2 least-privilege (tanpa ops release/DELETE/skema lain)" $?
docker run -d --name a93g-exec --network a93g-net --ip 172.30.0.100 \
  --hostname a93g-exec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a93g-nonexec --network a93g-net --ip 172.30.0.101 \
  --hostname a93g-nonexec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a93g-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a93g-nonexec --format '{{json .Mounts}}')"
setup_users() {
  docker exec "$1" sh -c '
    groupadd -g 1005 a93gauthority; groupadd -g 1006 a93gwebgrp
    useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a93gop
    useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a93gbackup
    useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a93gweb
    mkdir -p /srv/a93g/html/functions /srv/a93g/sess /srv/a93g/harness'
}
setup_common() { # container dbhost webuser webpw dbname
  setup_users "$1" || return 1
  docker cp "$A89/final/bayarQR" "$1:/srv/a93g/html/bayarQR" || return 1
  docker cp "$BASE/finaltree-poin.php" "$1:/srv/a93g/html/functions/poin.php" || return 1
  docker cp "$BASE/finaltree-kontak.php" "$1:/srv/a93g/html/functions/kontak.php" || return 1
  docker cp "$BASE/final/bayarQR/containment_b.php" "$1:/srv/a93g/html/bayarQR/containment_b.php" || return 1
  docker cp "$BASE/final/bayarQR/containment_release.php" "$1:/srv/a93g/html/bayarQR/containment_release.php" || return 1
  docker cp "$BASE/final/bayarQR/release_authority.php" "$1:/srv/a93g/html/bayarQR/release_authority.php" || return 1
  docker cp "$BASE/final/bayarQR/qris_apply.php" "$1:/srv/a93g/html/bayarQR/qris_apply.php" || return 1
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a93g/html/csrf.php" || return 1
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
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a93g/html/db_config.php" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a93g; chmod 0751 /srv/a93g
    find /srv/a93g/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
    find /srv/a93g/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
    chown 1000:1006 /srv/a93g/html/db_config.php; chmod 0640 /srv/a93g/html/db_config.php
    chown 1002:1006 /srv/a93g/sess; chmod 0700 /srv/a93g/sess
    chown root:root /srv/a93g/harness; chmod 0755 /srv/a93g/harness'
}
setup_common a93g-exec 172.30.0.98 a93g_web_wg "$A93G_WEB_WG_PW" a93g_wg_iso
ck "setup executor web1002 disjoint db_config web wg saja" $?
setup_common a93g-nonexec 172.30.0.99 a93g_web_v2 "$A93G_WEB_V2_PW" a93g_v2_iso
ck "setup non-executor web1002 db_config web v2 saja tanpa provisi" $?
docker exec a93g-exec mkdir -p /srv/a93g/html/payment /srv/a93g/authority/backups || exit 2
docker cp "$A89/final/paylist" a93g-exec:/srv/a93g/html/paylist || exit 2
docker cp "$BASE/final/paylist/containment_b.php" a93g-exec:/srv/a93g/html/paylist/containment_b.php || exit 2
docker cp "$BASE/final/paylist/containment_release.php" a93g-exec:/srv/a93g/html/paylist/containment_release.php || exit 2
docker cp "$BASE/final/paylist/release_authority.php" a93g-exec:/srv/a93g/html/paylist/release_authority.php || exit 2
docker cp "$BASE/final/paylist/paylist_apply.php" a93g-exec:/srv/a93g/html/paylist/paylist_apply.php || exit 2
docker cp "$BASE/support/kode_unik_alloc.php" a93g-exec:/srv/a93g/html/payment/kode_unik_alloc.php || exit 2
docker cp "$BASE/gabungan-harness.php" a93g-exec:/srv/a93g/harness/gabungan-harness.php || exit 2
docker cp "$BASE/tls/wg/ca.pem" a93g-exec:/srv/a93g/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a93g-exec:/srv/a93g/authority/ca-v2.pem || exit 2
openssl rand -hex 32 > "$BASE/gen/checkpoint.key"; chmod 600 "$BASE/gen/checkpoint.key"
docker cp "$BASE/gen/checkpoint.key" a93g-exec:/srv/a93g/authority/checkpoint.key || exit 2
docker exec a93g-exec sh -c 'chown 1000:1005 /srv/a93g/authority/checkpoint.key; chmod 640 /srv/a93g/authority/checkpoint.key'
docker exec a93g-exec sh -c '
  chown 1000:1005 /srv/a93g/authority /srv/a93g/authority/backups /srv/a93g/authority/ca-wg.pem /srv/a93g/authority/ca-v2.pem
  chmod 0770 /srv/a93g/authority /srv/a93g/authority/backups
  chmod 0640 /srv/a93g/authority/ca-wg.pem /srv/a93g/authority/ca-v2.pem
  find /srv/a93g/html/paylist /srv/a93g/html/payment -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a93g/html/paylist /srv/a93g/html/payment -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chmod 0644 /srv/a93g/harness/gabungan-harness.php'
echo "sha256 overlay gabungan:"; sha256sum "$BASE/final/paylist/release_authority.php" "$BASE/final/bayarQR/release_authority.php" "$BASE/final/paylist/paylist_apply.php" "$BASE/gabungan-harness.php"
echo "lint PHP tree gabungan+harness:"
docker exec a93g-exec sh -c 'fail=0; for f in /srv/a93g/html/bayarQR/*.php /srv/a93g/html/paylist/*.php /srv/a93g/harness/gabungan-harness.php /srv/a93g/html/functions/poin.php /srv/a93g/html/functions/kontak.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree audit93-gabungan+harness" $?
docker exec a93g-nonexec sh -c 'test ! -e /srv/a93g/paylist-release-authority.json && test ! -e /srv/a93g/authority && test ! -e /srv/a93g/html/paylist'
ck "non-executor tanpa config/journal/lock/CA/tree paylist" $?
start_web() {
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1002 --regid=1006 \
    --clear-groups --no-new-privs php -d session.save_path=/srv/a93g/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a93g/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done
  return 1
}
start_web a93g-exec 18607; ck "web SAPI executor hidup uid1002 gid1006" $?
start_web a93g-nonexec 18608; ck "web SAPI non-executor hidup uid1002 gid1006" $?
python3 "$BASE/gabungan-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a93g-exec:/srv/a93g/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a93g-exec sh -c 'chown 1000:1005 /srv/a93g/paylist-release-authority.json; chmod 0640 /srv/a93g/paylist-release-authority.json'
OUT=$(docker exec a93g-exec sh -c 'cd /srv/a93g/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal+anchor operator config disabled" $?; has "$OUT" '"ok":true' || exit 2
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/gabungan-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a93g-exec:/srv/a93g/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a93g-exec sh -c 'chown 1000:1005 /srv/a93g/paylist-release-authority.json; chmod 0640 /srv/a93g/paylist-release-authority.json'
python3 - "$BASE/gen/sink.json" "$BASE/gen/checkpoint.key" "$GEN" "$BASE/gen/cp.jsonl" <<'PYEOF2'
import json, sys
cfg = {"authority_id": "audit93-gabungan-staging-executor-host-only",
       "genesis_sha256": sys.argv[3],
       "hmac_key_hex": open(sys.argv[2]).read().strip(),
       "store_path": sys.argv[4], "bind": "172.30.0.1", "port": 18793}
open(sys.argv[1], "w").write(json.dumps(cfg))
PYEOF2
chmod 600 "$BASE/gen/sink.json"
python3 "$BASE/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink.log" 2>&1 &
SINK_PID=$!
for i in $(seq 1 50); do grep -q listening "$BASE/gen/sink.log" && break; sleep 0.2; done
grep -q listening "$BASE/gen/sink.log"; ck "sink checkpoint CAS hidup host iso 172.30.0.1:18793" $?
python3 "$BASE/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink2.log" 2>&1
[ $? -ne 0 ] && grep -q "writer lain" "$BASE/gen/sink2.log"
ck "sink writer kedua store sama BLOCK flock" $?
OUT=$(docker exec a93g-exec sh -c 'cd /srv/a93g/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --checkpoint-recover --actor=Izzudin')
echo "checkpoint-recover genesis disabled: $OUT"
has "$OUT" '"ok":true' && has "$OUT" '"checkpoint_pushed":1'
ck "genesis tercheckpoint via recovery disabled pushed1" $?; has "$OUT" '"ok":true' || exit 2
python3 "$BASE/gabungan-gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a93g-exec:/srv/a93g/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a93g-exec sh -c 'chown 1000:1005 /srv/a93g/paylist-release-authority.json; chmod 0640 /srv/a93g/paylist-release-authority.json'
echo "stat provisi executor (mode uid gid path):"
docker exec a93g-exec stat -c '%a %u %g %n' /srv/a93g /srv/a93g/authority \
  /srv/a93g/paylist-release-authority.json /srv/a93g/authority/release.lock \
  /srv/a93g/authority/cross-audit.jsonl /srv/a93g/authority/checkpoint.key /srv/a93g/html/db_config.php
docker exec -e A93G_ADMIN_WG_PW -e A93G_ADMIN_V2_PW -e A93G_NOTIFY_SECRET \
  -e A93G_WEB_WG_PW -e A93G_WEB_V2_PW \
  a93g-exec php /srv/a93g/harness/gabungan-harness.php \
  > "$BASE/gen/harness.log" 2>&1
RC=$?
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
docker exec a93g-nonexec sh -c 'test ! -e /srv/a93g/paylist-release-authority.json && test ! -e /srv/a93g/authority'
ck "non-executor tetap tanpa provisi akhir" $?
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a93g-exec --filter name=a93g-nonexec \
  --filter name=a93g-db-wg --filter name=a93g-db-v2 -q | wc -l)
LEFTN=$(docker network ls --filter name=a93g-net -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
[ -e "$BASE/wg-schema.sql" ] && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT93 gabungan PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL rc=$RC) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] && [ "$RC" = "0" ] || exit 1
exit 0
