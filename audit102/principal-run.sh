#!/bin/bash
# Audit101-A gabungan final runner — laptopgrt2 saja, staging terisolasi.
# 2 DB MariaDB TLS terpisah (wg 172.33.0.98 / v2 .99), executor
# .100 kedua tree + authority, non-executor .101 bayarQR saja
# tanpa provisi. Web SAPI uid1002/gid1006 disjoint operator
# 1000/backup1001/grup authority1005. Tree: audit89 final +
# final gabungan audit101-principal rerun = checkpoint merged-final
# (authority audit94 identik c88fd4d1, checkpoint bootstrap audit94 + scan
# audit85-handoff) + WG paylist_apply 23e5c561. Sink CAS
# checkpoint_sink.py audit94 e27e9963 di host iso 172.33.0.1:18996,
# genesis tercheckpoint via recovery disabled sebelum enable
# iso. Release OFF di luar iso.
# Secret acak per run, tidak dicetak, dibuang cleanup.
# Produksi/deV2/device tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit102-integrated-work
FINAL=candidate/final
TRIGGER=candidate/marker_guard_trigger.sql
echo "MODE=principal-audit101a"
A91BASE=/root/audit91-composed-work
A89=/root/audit89-work
for f in principal-harness.php principal-gen-config.py candidate/finaltree-poin.php \
         candidate/finaltree-kontak.php candidate/qris-release-ddl.sql candidate/support/kode_unik_alloc.php \
         $FINAL/bayarQR/release_authority.php $FINAL/bayarQR/containment_b.php \
         $FINAL/bayarQR/containment_release.php $FINAL/paylist/containment_b.php \
         $FINAL/paylist/containment_release.php \
         $FINAL/bayarQR/release_authority.php \
         $FINAL/paylist/release_authority.php \
         $FINAL/bayarQR/qris_apply.php $FINAL/paylist/paylist_apply.php candidate/checkpoint_sink.py \
         candidate/marker_guard_trigger.sql candidate/notify_principal.sql candidate/principal-delta.sql candidate/hashes-final.txt; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$A89/final/bayarQR" ] && [ -d "$A89/final/paylist" ] \
  || { echo "GAGAL tree audit89 final"; exit 2; }
DEV2_SCHEMA=/root/audit88-parity-work/dev2-schema.sql
[ -f "$DEV2_SCHEMA" ] || { echo "GAGAL dev2-schema prasyarat"; exit 2; }
echo "dev2-schema sha256=$(sha256sum "$DEV2_SCHEMA" | cut -d' ' -f1)"
for f in $FINAL/bayarQR/release_authority.php $FINAL/paylist/release_authority.php \
         $FINAL/bayarQR/qris_apply.php candidate/finaltree-poin.php candidate/finaltree-kontak.php; do
  echo "$f sha256=$(sha256sum "$BASE/$f" | cut -d' ' -f1)"
done
grep -q "BLOCK_DIALECT_MISMATCH" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "prepare_resolve" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "Audit92 takeover deferred" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "START TRANSACTION WITH CONSISTENT SNAPSHOT" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "Audit93 checkpoint integrasi" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "audit85-handoff" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "paylist_checkpoint_empty_sink_gate" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "UNKNOWN commit ekonomi" "$BASE/$FINAL/paylist/paylist_apply.php" \
  && cmp -s "$BASE/$FINAL/bayarQR/release_authority.php" "$BASE/$FINAL/paylist/release_authority.php" \
  || { echo "GAGAL overlay tidak memuat checkpoint audit101-principal/scan audit85-handoff/identik"; exit 2; }
(cd "$BASE/candidate" && sha256sum -c hashes-final.txt) || { echo "GAGAL manifest hash $MODE"; exit 2; }
[ "$(sha256sum "$BASE/candidate/checkpoint_sink.py" | cut -d' ' -f1)" = "e27e9963b5636261e29b97527be394b7217f9e13ce937179521ad7b9a3a3f20a" ] || { echo "GAGAL hash sink audit94 e27e9963"; exit 2; }
[ "$(sha256sum "$BASE/candidate/notify_principal.sql" | cut -d' ' -f1)" = "d03def7576ff73372174a14a4f3ffc6e9000f1d49ece5af996726d115e8af977" ] || { echo "GAGAL hash principal audit94 d03def75"; exit 2; }
[ "$(sha256sum "$BASE/candidate/finaltree-poin.php" | cut -d' ' -f1)" = "5cb9090b0d51e37055246e9d1ce4aa2064933bd292a75a8172f48bd6877d73a2" ] || { echo "GAGAL hash poin helper deV2"; exit 2; }
[ "$(sha256sum "$BASE/candidate/finaltree-kontak.php" | cut -d' ' -f1)" = "0c40a4d256db3ca7d88bf9e1baf5150424229927f89b54487d130a440dc3dbc8" ] || { echo "GAGAL hash kontak helper deV2"; exit 2; }
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A101A_RO_WG_PW=$(pw) A101A_WR_WG_PW=$(pw) A101A_RO_V2_PW=$(pw) A101A_WR_V2_PW=$(pw)
export A101A_ADMIN_WG_PW=$(pw) A101A_ADMIN_V2_PW=$(pw)
export A101A_NOTIFY_WG_PW=$(pw) A101A_NOTIFY_V2_PW=$(pw)
export A101A_DEF_WG_PW=$(pw) A101A_DEF_V2_PW=$(pw)
export A101A_NOTIFY_SECRET=$(pw)
SINK_PID=""
cleanup() {
  [ -n "$SINK_PID" ] && kill "$SINK_PID" >/dev/null 2>&1
  docker rm -f a101a-exec a101a-nonexec a101a-db-wg a101a-db-v2 >/dev/null 2>&1
  docker network rm a101a-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/wg-schema.sql"
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.33.0.0/16 a101a-net >/dev/null || exit 2
echo "network iso a101a-net 172.33.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"; chmod 700 "$BASE/gen"
echo "AUDIT101-A principal mulai waktu=$(date -Is) host=$(hostname)"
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
mk_tls "$BASE/tls/wg" 172.33.0.98 a101a-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.33.0.99 a101a-db-v2 || exit 2
start_db() {
  docker run -d --name "$1" --network a101a-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    "$7" --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a101a-db-wg 172.33.0.98 a101a-db-wg 10101 "$BASE/tls/wg" "$ROOT_WG_PW" mariadb:10.11.14 || exit 2
start_db a101a-db-v2 172.33.0.99 a101a-db-v2 10102 "$BASE/tls/v2" "$ROOT_V2_PW" mariadb:10.5.28 || exit 2
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db a101a-db-wg "$ROOT_WG_PW"; ck "DB wg iso TLS hidup 172.33.0.98" $?
wait_db a101a-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso TLS hidup 172.33.0.99" $?
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a101a-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a101a_wg_iso;
  CREATE USER 'a101a_admin_wg'@'172.%' IDENTIFIED BY '$A101A_ADMIN_WG_PW';
  GRANT ALL PRIVILEGES ON a101a_wg_iso.* TO 'a101a_admin_wg'@'172.%';
  CREATE USER 'a101a_ro_wg'@'172.%' IDENTIFIED BY '$A101A_RO_WG_PW' REQUIRE SSL;
  GRANT SELECT ON a101a_wg_iso.* TO 'a101a_ro_wg'@'172.%';
  CREATE USER 'a101a_writer_wg'@'172.%' IDENTIFIED BY '$A101A_WR_WG_PW' REQUIRE SSL;
  CREATE USER 'a101a_definer_wg'@'172.%' IDENTIFIED BY '$A101A_DEF_WG_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a101a_wg_iso.* TO 'a101a_writer_wg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a101a-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a101a_v2_iso;
  CREATE USER 'a101a_admin_v2'@'172.%' IDENTIFIED BY '$A101A_ADMIN_V2_PW';
  GRANT ALL PRIVILEGES ON a101a_v2_iso.* TO 'a101a_admin_v2'@'172.%';
  CREATE USER 'a101a_ro_v2'@'172.%' IDENTIFIED BY '$A101A_RO_V2_PW' REQUIRE SSL;
  GRANT SELECT ON a101a_v2_iso.* TO 'a101a_ro_v2'@'172.%';
  CREATE USER 'a101a_writer_v2'@'172.%' IDENTIFIED BY '$A101A_WR_V2_PW' REQUIRE SSL;
  CREATE USER 'a101a_definer_v2'@'172.%' IDENTIFIED BY '$A101A_DEF_V2_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a101a_v2_iso.* TO 'a101a_writer_v2'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a101a-db-wg mariadb -h127.0.0.1 -uroot a101a_wg_iso \
  < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a101a-db-wg mariadb -h127.0.0.1 -uroot a101a_wg_iso \
  < "$BASE/candidate/topup-ddl.sql" || { echo "GAGAL DDL topup varchar wg iso"; exit 2; }
echo "DDL topup audit101-principal terpasang wg iso saja"
sed 's/utf8mb4_uca1400_ai_ci/utf8mb4_general_ci/g' "$DEV2_SCHEMA" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101a-db-v2 mariadb -h127.0.0.1 -uroot a101a_v2_iso \
  || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101a-db-v2 mariadb -h127.0.0.1 -uroot a101a_v2_iso \
  < "$BASE/candidate/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg staging + v2 deV2 + DDL tuple terimpor waktu=$(date -Is)"
# Tabel seed harness dibuat SEBELUM grant web agar grant
# least-privilege per-tabel mencakupnya (run1: paylist_config
# v2 lahir sesudah grant -> notify v2 401).
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a101a-db-v2 mariadb -h127.0.0.1 -uroot a101a_v2_iso -e "
  CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64));
  CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64));
  CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64));
  CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT);
  CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT);
  CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL);" || exit 2
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a101a-db-wg mariadb -h127.0.0.1 -uroot a101a_wg_iso -e "
  CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL);" || exit 2
# Principal notify audit94 + trigger marker audit101-principal-C
# (BINARY byte equality) diterapkan LITERAL
# dari notify_principal.sql / marker_guard_trigger.sql (sed
# placeholder schema/host/password/writer/matched_id saja).
# Pool web umum tidak dibuat: db_config = principal notify.
sed -n '/=== Warganet/,/=== v2New/p' "$BASE/candidate/notify_principal.sql" \
  | sed -e "s/<schema_wg>/a101a_wg_iso/g" -e "s/<host>/172.%/g" \
        -e "s/<dari-secret-store>/$A101A_NOTIFY_WG_PW/g" \
  | docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a101a-db-wg mariadb -h127.0.0.1 -uroot
ck "principal notify wg audit94 literal (tanpa ops/DELETE/DDL)" $?
sed -n '/=== v2New/,$p' "$BASE/candidate/notify_principal.sql" \
  | sed -e "s/<schema_v2>/a101a_v2_iso/g" -e "s/<host>/172.%/g" \
        -e "s/<dari-secret-store>/$A101A_NOTIFY_V2_PW/g" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101a-db-v2 mariadb -h127.0.0.1 -uroot
ck "principal notify v2 audit94 literal (konsumsi release dicabut)" $?
sed -e 's/<schema>/a101a_wg_iso/g' -e 's/<log>/paylist_log/g' \
  -e 's/<matched_id>/matched_id_payment/g' \
  -e 's/<writer_user>/a101a_writer_wg/g' "$BASE/$TRIGGER" \
  | docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a101a-db-wg mariadb -h127.0.0.1 -uroot
ck "trigger marker audit101-principal-C wg terpasang" $?
sed -e 's/<schema>/a101a_v2_iso/g' -e 's/<log>/qris_notif_log/g' \
  -e 's/<matched_id>/matched_id_proforma/g' \
  -e 's/<writer_user>/a101a_writer_v2/g' "$BASE/$TRIGGER" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101a-db-v2 mariadb -h127.0.0.1 -uroot
ck "trigger marker audit101-principal-C v2 terpasang" $?
# Delta audit101-A: grant kolom matcher + view proyeksi hash
# + INSERT watch sempit + REVOKE releases WG (kode view).
# Definer view = writer otoritas iso per billing.
sed -n '/=== Warganet ===/,/=== v2New ===/p' "$BASE/candidate/principal-delta.sql" \
  | sed -e "s/<schema_wg>/a101a_wg_iso/g" -e "s/<host>/172.%/g" \
        -e "s/<definer_wg>/a101a_definer_wg/g" -e "s/<definer_host>/172.%/g" \
  | docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a101a-db-wg mariadb -h127.0.0.1 -uroot
ck "delta principal wg audit101-A (grant sempit+view+revoke releases)" $?
sed -n '/=== v2New ===/,$p' "$BASE/candidate/principal-delta.sql" \
  | sed -e "s/<schema_v2>/a101a_v2_iso/g" -e "s/<host>/172.%/g" \
        -e "s/<definer_v2>/a101a_definer_v2/g" -e "s/<definer_host>/172.%/g" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101a-db-v2 mariadb -h127.0.0.1 -uroot
ck "delta principal v2 audit101-A (legacy tombstone+view, revoke ditahan)" $?
docker run -d --name a101a-exec --network a101a-net --ip 172.33.0.100 \
  --hostname a101a-exec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a101a-nonexec --network a101a-net --ip 172.33.0.101 \
  --hostname a101a-nonexec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a101a-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a101a-nonexec --format '{{json .Mounts}}')"
setup_users() {
  docker exec "$1" sh -c '
    groupadd -g 1005 a101aauthority; groupadd -g 1006 a101awebgrp
    useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a101aop
    useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a101abackup
    useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a101aweb
    mkdir -p /srv/a101a/html/functions /srv/a101a/sess /srv/a101a/harness'
}
setup_common() { # container dbhost notifyuser notifypw dbname cafile
  setup_users "$1" || return 1
  docker cp "$A89/final/bayarQR" "$1:/srv/a101a/html/bayarQR" || return 1
  docker cp "$BASE/candidate/finaltree-poin.php" "$1:/srv/a101a/html/functions/poin.php" || return 1
  docker cp "$BASE/candidate/finaltree-kontak.php" "$1:/srv/a101a/html/functions/kontak.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/containment_b.php" "$1:/srv/a101a/html/bayarQR/containment_b.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/containment_release.php" "$1:/srv/a101a/html/bayarQR/containment_release.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/release_authority.php" "$1:/srv/a101a/html/bayarQR/release_authority.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/qris_apply.php" "$1:/srv/a101a/html/bayarQR/qris_apply.php" || return 1
  for f in qris_match.php notify.php first_delivery_guard.php; do
    docker cp "$BASE/$FINAL/bayarQR/$f" "$1:/srv/a101a/html/bayarQR/$f" || return 1
  done
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a101a/html/csrf.php" || return 1
  cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '$2');
define('DB_USERNAME', '$3');
define('DB_PASSWORD', '$4');
define('DB_NAME', '$5');
\$conn = mysqli_init();
\$conn->ssl_set(null, null, '/srv/a101a/html/ca-db.pem', null, null);
\$conn->real_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306, null,
    MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
  chmod 600 "$BASE/gen/db_config.php"
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a101a/html/db_config.php" || return 1
  docker cp "$6" "$1:/srv/a101a/html/ca-db.pem" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a101a; chmod 0751 /srv/a101a
    find /srv/a101a/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
    find /srv/a101a/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
    chown 1000:1006 /srv/a101a/html/db_config.php; chmod 0640 /srv/a101a/html/db_config.php
    chown 1002:1006 /srv/a101a/sess; chmod 0700 /srv/a101a/sess
    chown root:root /srv/a101a/harness; chmod 0755 /srv/a101a/harness'
}
setup_common a101a-exec 172.33.0.98 paylist_notify_wg "$A101A_NOTIFY_WG_PW" a101a_wg_iso "$BASE/tls/wg/ca.pem"
ck "setup executor web1002 db_config principal notify wg saja" $?
setup_common a101a-nonexec 172.33.0.99 qris_notify_v2 "$A101A_NOTIFY_V2_PW" a101a_v2_iso "$BASE/tls/v2/ca.pem"
ck "setup non-executor web1002 db_config principal notify v2 saja tanpa provisi" $?
docker exec a101a-exec mkdir -p /srv/a101a/html/payment /srv/a101a/authority/backups || exit 2
docker cp "$A89/final/paylist" a101a-exec:/srv/a101a/html/paylist || exit 2
docker cp "$BASE/$FINAL/paylist/containment_b.php" a101a-exec:/srv/a101a/html/paylist/containment_b.php || exit 2
docker cp "$BASE/$FINAL/paylist/containment_release.php" a101a-exec:/srv/a101a/html/paylist/containment_release.php || exit 2
docker cp "$BASE/$FINAL/paylist/release_authority.php" a101a-exec:/srv/a101a/html/paylist/release_authority.php || exit 2
docker cp "$BASE/$FINAL/paylist/paylist_apply.php" a101a-exec:/srv/a101a/html/paylist/paylist_apply.php || exit 2
for f in paylist_match.php first_delivery_guard.php notify.php c2_fence.php disburse_guard.php; do
  docker cp "$BASE/$FINAL/paylist/$f" "a101a-exec:/srv/a101a/html/paylist/$f" || exit 2
done
docker cp "$BASE/candidate/support/kode_unik_alloc.php" a101a-exec:/srv/a101a/html/payment/kode_unik_alloc.php || exit 2
docker cp "$BASE/principal-harness.php" a101a-exec:/srv/a101a/harness/principal-harness.php || exit 2
docker cp "$BASE/tls/wg/ca.pem" a101a-exec:/srv/a101a/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a101a-exec:/srv/a101a/authority/ca-v2.pem || exit 2
openssl rand -hex 32 > "$BASE/gen/checkpoint.key"; chmod 600 "$BASE/gen/checkpoint.key"
docker cp "$BASE/gen/checkpoint.key" a101a-exec:/srv/a101a/authority/checkpoint.key || exit 2
docker exec a101a-exec sh -c 'chown 1000:1005 /srv/a101a/authority/checkpoint.key; chmod 640 /srv/a101a/authority/checkpoint.key'
docker exec a101a-exec sh -c '
  chown 1000:1005 /srv/a101a/authority /srv/a101a/authority/backups /srv/a101a/authority/ca-wg.pem /srv/a101a/authority/ca-v2.pem
  chmod 0770 /srv/a101a/authority /srv/a101a/authority/backups
  chmod 0640 /srv/a101a/authority/ca-wg.pem /srv/a101a/authority/ca-v2.pem
  find /srv/a101a/html/paylist /srv/a101a/html/payment -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a101a/html/paylist /srv/a101a/html/payment -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chmod 0644 /srv/a101a/harness/principal-harness.php'
echo "sha256 overlay gabungan:"; sha256sum "$BASE/$FINAL/paylist/release_authority.php" "$BASE/$FINAL/bayarQR/release_authority.php" "$BASE/$FINAL/paylist/paylist_apply.php" "$BASE/principal-harness.php"
echo "lint PHP tree gabungan+harness:"
docker exec a101a-exec sh -c 'fail=0; for f in /srv/a101a/html/bayarQR/*.php /srv/a101a/html/paylist/*.php /srv/a101a/harness/principal-harness.php /srv/a101a/html/functions/poin.php /srv/a101a/html/functions/kontak.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree audit101-principal+harness" $?
docker exec a101a-nonexec sh -c 'test ! -e /srv/a101a/paylist-release-authority.json && test ! -e /srv/a101a/authority && test ! -e /srv/a101a/html/paylist'
ck "non-executor tanpa config/journal/lock/CA/tree paylist" $?
start_web() {
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1002 --regid=1006 \
    --clear-groups --no-new-privs php -d session.save_path=/srv/a101a/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a101a/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done
  return 1
}
start_web a101a-exec 18727; ck "web SAPI executor hidup uid1002 gid1006" $?
start_web a101a-nonexec 18728; ck "web SAPI non-executor hidup uid1002 gid1006" $?
python3 "$BASE/principal-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a101a-exec:/srv/a101a/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a101a-exec sh -c 'chown 1000:1005 /srv/a101a/paylist-release-authority.json; chmod 0640 /srv/a101a/paylist-release-authority.json'
OUT=$(docker exec a101a-exec sh -c 'cd /srv/a101a/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal+anchor operator config disabled" $?; has "$OUT" '"ok":true' || exit 2
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/principal-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a101a-exec:/srv/a101a/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a101a-exec sh -c 'chown 1000:1005 /srv/a101a/paylist-release-authority.json; chmod 0640 /srv/a101a/paylist-release-authority.json'
python3 - "$BASE/gen/sink.json" "$BASE/gen/checkpoint.key" "$GEN" "$BASE/gen/cp.jsonl" <<'PYEOF2'
import json, sys
cfg = {"authority_id": "audit101-principal-staging-executor-host-only",
       "genesis_sha256": sys.argv[3],
       "hmac_key_hex": open(sys.argv[2]).read().strip(),
       "store_path": sys.argv[4], "bind": "172.33.0.1", "port": 18996,
       "provisioning": {"mode": "bootstrap_genesis",
                        "provision_id": "prov-a101a-topup-01",
                        "authority_id": "audit101-principal-staging-executor-host-only",
                        "genesis_sha256": sys.argv[3]}}
open(sys.argv[1], "w").write(json.dumps(cfg))
PYEOF2
chmod 600 "$BASE/gen/sink.json"
python3 "$BASE/candidate/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink.log" 2>&1 &
SINK_PID=$!
for i in $(seq 1 50); do grep -q listening "$BASE/gen/sink.log" && break; sleep 0.2; done
grep -q listening "$BASE/gen/sink.log"; ck "sink checkpoint CAS hidup host iso 172.33.0.1:18996" $?
python3 "$BASE/candidate/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink2.log" 2>&1
[ $? -ne 0 ] && grep -q "writer lain" "$BASE/gen/sink2.log"
ck "sink writer kedua store sama BLOCK flock" $?
OUT=$(docker exec a101a-exec sh -c 'cd /srv/a101a/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --checkpoint-recover --actor=Izzudin')
echo "checkpoint-recover genesis disabled: $OUT"
has "$OUT" '"ok":true' && has "$OUT" '"checkpoint_pushed":1'
ck "genesis tercheckpoint via recovery disabled pushed1" $?; has "$OUT" '"ok":true' || exit 2
[ -f "$BASE/gen/cp.jsonl.established.json" ] && [ "$(stat -c %a "$BASE/gen/cp.jsonl.established.json")" = "600" ]
ck "marker established sink audit94 persisten 0600 sesudah ack genesis" $?
python3 "$BASE/principal-gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" established >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a101a-exec:/srv/a101a/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a101a-exec sh -c 'chown 1000:1005 /srv/a101a/paylist-release-authority.json; chmod 0640 /srv/a101a/paylist-release-authority.json'
echo "stat provisi executor (mode uid gid path):"
docker exec a101a-exec stat -c '%a %u %g %n' /srv/a101a /srv/a101a/authority \
  /srv/a101a/paylist-release-authority.json /srv/a101a/authority/release.lock \
  /srv/a101a/authority/cross-audit.jsonl /srv/a101a/authority/checkpoint.key /srv/a101a/html/db_config.php
docker exec -e A101A_ADMIN_WG_PW -e A101A_ADMIN_V2_PW -e A101A_NOTIFY_SECRET \
  -e A101A_NOTIFY_WG_PW -e A101A_NOTIFY_V2_PW -e A101A_WR_WG_PW \
  a101a-exec php /srv/a101a/harness/principal-harness.php \
  > "$BASE/gen/harness.log" 2>&1
RC=$?
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
docker exec a101a-nonexec sh -c 'test ! -e /srv/a101a/paylist-release-authority.json && test ! -e /srv/a101a/authority'
ck "non-executor tetap tanpa provisi akhir" $?
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a101a-exec --filter name=a101a-nonexec \
  --filter name=a101a-db-wg --filter name=a101a-db-v2 -q | wc -l)
LEFTN=$(docker network ls --filter name=a101a-net -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
[ -e "$BASE/wg-schema.sql" ] && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT101-A principal PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL rc=$RC) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] && [ "$RC" = "0" ] || exit 1
exit 0
