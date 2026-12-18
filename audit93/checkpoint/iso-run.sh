#!/bin/bash
# Audit93 checkpoint runner — laptopgrt2 saja, staging terisolasi.
# 2 DB MariaDB TLS terpisah (wg 172.31.0.98 / v2 .99), executor
# .100 kedua tree + authority, non-executor .101 bayarQR saja
# tanpa provisi. Web SAPI uid1002/gid1006 disjoint operator
# 1000/backup1001/grup authority1005. Tree: audit89 final +
# merged-final audit93 checkpoint (basis merged-final audit91).
# Secret acak per run, tidak dicetak, dibuang cleanup.
# Produksi/deV2/device tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit93-checkpoint-work
A91BASE=/root/audit91-composed-work
A89=/root/audit89-work
for f in iso-harness.php iso-gen-config.py finaltree-poin.php \
         finaltree-kontak.php qris-release-ddl.sql support/kode_unik_alloc.php \
         merged-final/bayarQR/release_authority.php merged-final/bayarQR/containment_b.php \
         merged-final/bayarQR/containment_release.php merged-final/paylist/containment_b.php \
         merged-final/paylist/containment_release.php \
         merged-final/bayarQR/release_authority.php \
         merged-final/paylist/release_authority.php \
         merged-final/bayarQR/qris_apply.php checkpoint_sink.py checkpoint_client.py marker_guard_trigger.sql notify_principal.sql; do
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
  && grep -q "Audit93 checkpoint integrasi" "$BASE/merged-final/bayarQR/release_authority.php" \
  && cmp -s "$BASE/merged-final/bayarQR/release_authority.php" "$BASE/merged-final/paylist/release_authority.php" \
  || { echo "GAGAL overlay tidak memuat checkpoint audit93/identik"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-poin.php" | cut -d' ' -f1)" = "5cb9090b0d51e37055246e9d1ce4aa2064933bd292a75a8172f48bd6877d73a2" ] || { echo "GAGAL hash poin helper deV2"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-kontak.php" | cut -d' ' -f1)" = "0c40a4d256db3ca7d88bf9e1baf5150424229927f89b54487d130a440dc3dbc8" ] || { echo "GAGAL hash kontak helper deV2"; exit 2; }
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A93_RO_WG_PW=$(pw) A93_WR_WG_PW=$(pw) A93_RO_V2_PW=$(pw) A93_WR_V2_PW=$(pw)
export A93_ADMIN_WG_PW=$(pw) A93_ADMIN_V2_PW=$(pw)
export A93_WEB_WG_PW=$(pw) A93_WEB_V2_PW=$(pw)
export A93_NOTIFY_WG_PW=$(pw) A93_NOTIFY_V2_PW=$(pw)
export A93_NOTIFY_SECRET=$(pw)
SINK_PID=""
cleanup() {
  [ -n "$SINK_PID" ] && kill "$SINK_PID" >/dev/null 2>&1
  docker rm -f a93c-exec a93c-nonexec a93c-db-wg a93c-db-v2 >/dev/null 2>&1
  docker network rm a93c-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/wg-schema.sql"
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.31.0.0/16 a93c-net >/dev/null || exit 2
echo "network iso a93c-net 172.31.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"; chmod 700 "$BASE/gen"
echo "AUDIT93 checkpoint mulai waktu=$(date -Is) host=$(hostname)"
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
mk_tls "$BASE/tls/wg" 172.31.0.98 a93c-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.31.0.99 a93c-db-v2 || exit 2
start_db() {
  docker run -d --name "$1" --network a93c-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a93c-db-wg 172.31.0.98 a93c-db-wg 9301 "$BASE/tls/wg" "$ROOT_WG_PW" || exit 2
start_db a93c-db-v2 172.31.0.99 a93c-db-v2 9302 "$BASE/tls/v2" "$ROOT_V2_PW" || exit 2
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db a93c-db-wg "$ROOT_WG_PW"; ck "DB wg iso TLS hidup 172.31.0.98" $?
wait_db a93c-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso TLS hidup 172.31.0.99" $?
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a93c-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a93_wg_iso;
  CREATE USER 'a93_admin_wg'@'172.%' IDENTIFIED BY '$A93_ADMIN_WG_PW';
  GRANT ALL PRIVILEGES ON a93_wg_iso.* TO 'a93_admin_wg'@'172.%';
  CREATE USER 'a93_ro_wg'@'172.%' IDENTIFIED BY '$A93_RO_WG_PW' REQUIRE SSL;
  GRANT SELECT ON a93_wg_iso.* TO 'a93_ro_wg'@'172.%';
  CREATE USER 'a93_writer_wg'@'172.%' IDENTIFIED BY '$A93_WR_WG_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a93_wg_iso.* TO 'a93_writer_wg'@'172.%';
  CREATE USER 'a93_web_wg'@'172.%' IDENTIFIED BY '$A93_WEB_WG_PW';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a93c-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a93_v2_iso;
  CREATE USER 'a93_admin_v2'@'172.%' IDENTIFIED BY '$A93_ADMIN_V2_PW';
  GRANT ALL PRIVILEGES ON a93_v2_iso.* TO 'a93_admin_v2'@'172.%';
  CREATE USER 'a93_ro_v2'@'172.%' IDENTIFIED BY '$A93_RO_V2_PW' REQUIRE SSL;
  GRANT SELECT ON a93_v2_iso.* TO 'a93_ro_v2'@'172.%';
  CREATE USER 'a93_writer_v2'@'172.%' IDENTIFIED BY '$A93_WR_V2_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a93_v2_iso.* TO 'a93_writer_v2'@'172.%';
  CREATE USER 'a93_web_v2'@'172.%' IDENTIFIED BY '$A93_WEB_V2_PW';
  FLUSH PRIVILEGES;" || exit 2
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a93c-db-wg mariadb -h127.0.0.1 -uroot a93_wg_iso \
  < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a93c-db-v2 mariadb -h127.0.0.1 -uroot a93_v2_iso \
  < "$DEV2_SCHEMA" || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a93c-db-v2 mariadb -h127.0.0.1 -uroot a93_v2_iso \
  < "$BASE/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg staging + v2 deV2 + DDL tuple terimpor waktu=$(date -Is)"
# Tabel seed harness dibuat SEBELUM grant web agar grant
# least-privilege per-tabel mencakupnya (run1: paylist_config
# v2 lahir sesudah grant -> notify v2 401).
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a93c-db-v2 mariadb -h127.0.0.1 -uroot a93_v2_iso -e "
  CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64));
  CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64));
  CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64));
  CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT);
  CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT);
  CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL);" || exit 2
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a93c-db-wg mariadb -h127.0.0.1 -uroot a93_wg_iso -e "
  CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL);" || exit 2
# Audit93 principal notify terenumerasi (notify_principal.sql)
# + trigger marker eksklusif writer otoritas. Grant hanya tabel
# yang ada di skema iso; yang absen dicatat, bukan dilewati diam.
grant_if() { # container rootpw schema user table privs
  N=$(docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e \
    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$3' AND TABLE_NAME='$5'")
  if [ "$N" = "1" ]; then
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -e \
      "GRANT $6 ON \`$3\`.\`$5\` TO '$4'@'172.%'; FLUSH PRIVILEGES;" || return 1
  else
    echo "grant notify dilewati tabel absen iso: $3.$5"
  fi
}
grant_col_if() { # container rootpw schema user table column priv
  N=$(docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e \
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$3' AND TABLE_NAME='$5' AND COLUMN_NAME='$6'")
  if [ "$N" = "1" ]; then
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -e \
      "GRANT $7 ($6) ON \`$3\`.\`$5\` TO '$4'@'172.%'; FLUSH PRIVILEGES;" || return 1
  else
    echo "grant notify dilewati kolom absen iso: $3.$5.$6"
  fi
}
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a93c-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'paylist_notify_wg'@'172.%' IDENTIFIED BY '$A93_NOTIFY_WG_PW' REQUIRE SSL; FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a93c-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'qris_notify_v2'@'172.%' IDENTIFIED BY '$A93_NOTIFY_V2_PW' REQUIRE SSL; FLUSH PRIVILEGES;" || exit 2
for spec in "paylist_log:SELECT,INSERT" "payment:SELECT,UPDATE" \
  "pelanggan:SELECT,UPDATE" "pemasukan:SELECT,INSERT" \
  "pemasukan_hotspot:SELECT,INSERT" "poin_status:SELECT" "pppoe:SELECT" \
  "mitra:SELECT,UPDATE" "saldo_mitra:SELECT" "saldo_history:INSERT" \
  "paylist_event_claims:SELECT,INSERT" "paylist_spent_claims:SELECT,INSERT" \
  "paylist_spent_amount_locks:SELECT,INSERT" \
  "paylist_legacy_quarantine_claims:INSERT,UPDATE" \
  "paylist_alert_config:SELECT" "paylist_alert_outbox:SELECT,INSERT,UPDATE" \
  "paylist_effect_outbox:INSERT" "report:INSERT" "paylist_manual_releases:SELECT"; do
  grant_if a93c-db-wg "$ROOT_WG_PW" a93_wg_iso paylist_notify_wg \
    "${spec%%:*}" "${spec##*:}" || exit 2
done
grant_col_if a93c-db-wg "$ROOT_WG_PW" a93_wg_iso paylist_notify_wg paylist_config secret_hash SELECT || exit 2
grant_col_if a93c-db-wg "$ROOT_WG_PW" a93_wg_iso paylist_notify_wg paylist_config id SELECT || exit 2
for col in id device source_pkg amount raw_title raw_text notif_time dedupe_key payload_json match_status apply_note matched_id_payment matched_id_pelanggan \
  applied_at spent_of_log_id receipt_ref rematch_count last_rematch_at rematched_by; do
  grant_col_if a93c-db-wg "$ROOT_WG_PW" a93_wg_iso paylist_notify_wg paylist_log "$col" UPDATE || exit 2
done
ck "principal notify wg terenumerasi (tanpa ops/DELETE/DDL)" $?
for spec in "qris_notif_log:SELECT,INSERT" "proforma:SELECT,UPDATE" \
  "payment:SELECT" "pelanggan:SELECT,UPDATE" "pemasukan:SELECT,INSERT" \
  "router:SELECT" "qris_event_claims:SELECT,INSERT" \
  "qris_spent_claims:SELECT,INSERT" \
  "qris_legacy_quarantine_claims:INSERT,UPDATE" \
  "qris_allocation_generations:SELECT,INSERT" \
  "paylist_code_tombstone:SELECT,INSERT" \
  "paylist_merchant_registry:SELECT,INSERT,UPDATE" \
  "paylist_merchant_alias:SELECT,INSERT,UPDATE" \
  "paylist_merchant_tenant:SELECT,INSERT" \
  "paylist_retention_config:SELECT,INSERT" \
  "paylist_retention_config_history:SELECT,INSERT" \
  "qris_alert_config:SELECT" "qris_alert_outbox:SELECT,INSERT,UPDATE" \
  "qris_effect_outbox:INSERT" "report:INSERT" \
  "qris_evidence_bindings:SELECT" "qris_manual_releases:SELECT"; do
  grant_if a93c-db-v2 "$ROOT_V2_PW" a93_v2_iso qris_notify_v2 \
    "${spec%%:*}" "${spec##*:}" || exit 2
done
grant_col_if a93c-db-v2 "$ROOT_V2_PW" a93_v2_iso qris_notify_v2 paylist_config secret_hash SELECT || exit 2
grant_col_if a93c-db-v2 "$ROOT_V2_PW" a93_v2_iso qris_notify_v2 paylist_config id SELECT || exit 2
for col in id device source_pkg amount raw_title raw_text notif_time dedupe_key payload_json match_status apply_note matched_id_proforma matched_id_pelanggan \
  applied_at spent_of_log_id receipt_ref rematch_count last_rematch_at rematched_by; do
  grant_col_if a93c-db-v2 "$ROOT_V2_PW" a93_v2_iso qris_notify_v2 qris_notif_log "$col" UPDATE || exit 2
done
for col in consumed_at idtrx; do
  grant_col_if a93c-db-v2 "$ROOT_V2_PW" a93_v2_iso qris_notify_v2 qris_manual_releases "$col" UPDATE || exit 2
done
ck "principal notify v2 terenumerasi (ops tanpa akses)" $?
# Trigger marker eksklusif: writer otoritas per DB saja.
sed -e 's/<schema>/a93_wg_iso/g' -e 's/<log>/paylist_log/g' \
  -e 's/<writer_user>/a93_writer_wg/g' "$BASE/marker_guard_trigger.sql" \
  | docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a93c-db-wg mariadb -h127.0.0.1 -uroot || exit 2
sed -e 's/<schema>/a93_v2_iso/g' -e 's/<log>/qris_notif_log/g' \
  -e 's/<writer_user>/a93_writer_v2/g' "$BASE/marker_guard_trigger.sql" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a93c-db-v2 mariadb -h127.0.0.1 -uroot || exit 2
ck "trigger marker eksklusif writer kedua DB terpasang" $?
docker run -d --name a93c-exec --network a93c-net --ip 172.31.0.100 \
  --hostname a93c-exec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a93c-nonexec --network a93c-net --ip 172.31.0.101 \
  --hostname a93c-nonexec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a93c-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a93c-nonexec --format '{{json .Mounts}}')"
setup_users() {
  docker exec "$1" sh -c '
    groupadd -g 1005 a93authority; groupadd -g 1006 a93webgrp
    useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a93op
    useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a93backup
    useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a93web
    mkdir -p /srv/a93/html/functions /srv/a93/sess /srv/a93/harness'
}
setup_common() { # container dbhost notifyuser notifypw dbname cafile
  setup_users "$1" || return 1
  docker cp "$A89/final/bayarQR" "$1:/srv/a93/html/bayarQR" || return 1
  docker cp "$BASE/finaltree-poin.php" "$1:/srv/a93/html/functions/poin.php" || return 1
  docker cp "$BASE/finaltree-kontak.php" "$1:/srv/a93/html/functions/kontak.php" || return 1
  docker cp "$BASE/merged-final/bayarQR/containment_b.php" "$1:/srv/a93/html/bayarQR/containment_b.php" || return 1
  docker cp "$BASE/merged-final/bayarQR/containment_release.php" "$1:/srv/a93/html/bayarQR/containment_release.php" || return 1
  docker cp "$BASE/merged-final/bayarQR/release_authority.php" "$1:/srv/a93/html/bayarQR/release_authority.php" || return 1
  docker cp "$BASE/merged-final/bayarQR/qris_apply.php" "$1:/srv/a93/html/bayarQR/qris_apply.php" || return 1
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a93/html/csrf.php" || return 1
  cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '$2');
define('DB_USERNAME', '$3');
define('DB_PASSWORD', '$4');
define('DB_NAME', '$5');
\$conn = mysqli_init();
\$conn->ssl_set(null, null, '/srv/a93/html/ca-db.pem', null, null);
\$conn->real_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306, null,
    MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
  chmod 600 "$BASE/gen/db_config.php"
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a93/html/db_config.php" || return 1
  docker cp "$6" "$1:/srv/a93/html/ca-db.pem" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a93; chmod 0751 /srv/a93
    find /srv/a93/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
    find /srv/a93/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
    chown 1000:1006 /srv/a93/html/db_config.php; chmod 0640 /srv/a93/html/db_config.php
    chown 1002:1006 /srv/a93/sess; chmod 0700 /srv/a93/sess
    chown root:root /srv/a93/harness; chmod 0755 /srv/a93/harness'
}
setup_common a93c-exec 172.31.0.98 paylist_notify_wg "$A93_NOTIFY_WG_PW" a93_wg_iso "$BASE/tls/wg/ca.pem"
ck "setup executor web1002 db_config principal notify wg saja" $?
setup_common a93c-nonexec 172.31.0.99 qris_notify_v2 "$A93_NOTIFY_V2_PW" a93_v2_iso "$BASE/tls/v2/ca.pem"
ck "setup non-executor web1002 db_config principal notify v2 saja tanpa provisi" $?
docker exec a93c-exec mkdir -p /srv/a93/html/payment /srv/a93/authority/backups || exit 2
docker cp "$A89/final/paylist" a93c-exec:/srv/a93/html/paylist || exit 2
docker cp "$BASE/merged-final/paylist/containment_b.php" a93c-exec:/srv/a93/html/paylist/containment_b.php || exit 2
docker cp "$BASE/merged-final/paylist/containment_release.php" a93c-exec:/srv/a93/html/paylist/containment_release.php || exit 2
docker cp "$BASE/merged-final/paylist/release_authority.php" a93c-exec:/srv/a93/html/paylist/release_authority.php || exit 2
docker cp "$BASE/support/kode_unik_alloc.php" a93c-exec:/srv/a93/html/payment/kode_unik_alloc.php || exit 2
docker cp "$BASE/iso-harness.php" a93c-exec:/srv/a93/harness/iso-harness.php || exit 2
docker cp "$BASE/tls/wg/ca.pem" a93c-exec:/srv/a93/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a93c-exec:/srv/a93/authority/ca-v2.pem || exit 2
docker exec a93c-exec sh -c '
  chown 1000:1005 /srv/a93/authority /srv/a93/authority/backups /srv/a93/authority/ca-wg.pem /srv/a93/authority/ca-v2.pem
  chmod 0770 /srv/a93/authority /srv/a93/authority/backups
  chmod 0640 /srv/a93/authority/ca-wg.pem /srv/a93/authority/ca-v2.pem
  find /srv/a93/html/paylist /srv/a93/html/payment -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a93/html/paylist /srv/a93/html/payment -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chmod 0644 /srv/a93/harness/iso-harness.php'
openssl rand -hex 32 > "$BASE/gen/checkpoint.key"; chmod 600 "$BASE/gen/checkpoint.key"
docker cp "$BASE/gen/checkpoint.key" a93c-exec:/srv/a93/authority/checkpoint.key || exit 2
docker exec a93c-exec sh -c 'chown 1000:1005 /srv/a93/authority/checkpoint.key; chmod 640 /srv/a93/authority/checkpoint.key'
echo "lint PHP tree gabungan+harness:"
docker exec a93c-exec sh -c 'fail=0; for f in /srv/a93/html/bayarQR/*.php /srv/a93/html/paylist/*.php /srv/a93/harness/iso-harness.php /srv/a93/html/functions/poin.php /srv/a93/html/functions/kontak.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree audit93-checkpoint+harness" $?
docker exec a93c-nonexec sh -c 'test ! -e /srv/a93/paylist-release-authority.json && test ! -e /srv/a93/authority && test ! -e /srv/a93/html/paylist'
ck "non-executor tanpa config/journal/lock/CA/tree paylist" $?
start_web() {
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1002 --regid=1006 \
    --clear-groups --no-new-privs php -d session.save_path=/srv/a93/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a93/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done
  return 1
}
start_web a93c-exec 18693; ck "web SAPI executor hidup uid1002 gid1006" $?
start_web a93c-nonexec 18694; ck "web SAPI non-executor hidup uid1002 gid1006" $?
python3 "$BASE/iso-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a93c-exec:/srv/a93/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a93c-exec sh -c 'chown 1000:1005 /srv/a93/paylist-release-authority.json; chmod 0640 /srv/a93/paylist-release-authority.json'
OUT=$(docker exec a93c-exec sh -c 'cd /srv/a93/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal+anchor operator config disabled" $?; has "$OUT" '"ok":true' || exit 2
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/iso-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a93c-exec:/srv/a93/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a93c-exec sh -c 'chown 1000:1005 /srv/a93/paylist-release-authority.json; chmod 0640 /srv/a93/paylist-release-authority.json'
python3 - "$BASE/gen/sink.json" "$BASE/gen/checkpoint.key" "$GEN" "$BASE/gen/cp.jsonl" <<'PYEOF'
import json, sys
cfg = {"authority_id": "audit93-checkpoint-staging-executor-host-only",
       "genesis_sha256": sys.argv[3],
       "hmac_key_hex": open(sys.argv[2]).read().strip(),
       "store_path": sys.argv[4], "bind": "172.31.0.1", "port": 18793}
open(sys.argv[1], "w").write(json.dumps(cfg))
PYEOF
chmod 600 "$BASE/gen/sink.json"
python3 "$BASE/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink.log" 2>&1 &
SINK_PID=$!
for i in $(seq 1 50); do grep -q listening "$BASE/gen/sink.log" && break; sleep 0.2; done
grep -q listening "$BASE/gen/sink.log"; ck "sink checkpoint CAS hidup host iso 172.31.0.1:18793" $?
python3 "$BASE/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink2.log" 2>&1
[ $? -ne 0 ] && grep -q "writer lain" "$BASE/gen/sink2.log"
ck "sink writer kedua store sama BLOCK flock" $?
OUT=$(docker exec a93c-exec sh -c 'cd /srv/a93/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --checkpoint-recover --actor=Izzudin')
echo "checkpoint-recover genesis disabled: $OUT"
has "$OUT" '"ok":true' && has "$OUT" '"checkpoint_pushed":1'
ck "genesis tercheckpoint via recovery disabled pushed1" $?
python3 "$BASE/iso-gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a93c-exec:/srv/a93/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a93c-exec sh -c 'chown 1000:1005 /srv/a93/paylist-release-authority.json; chmod 0640 /srv/a93/paylist-release-authority.json'
echo "stat provisi executor (mode uid gid path):"
docker exec a93c-exec stat -c '%a %u %g %n' /srv/a93 /srv/a93/authority \
  /srv/a93/paylist-release-authority.json /srv/a93/authority/release.lock \
  /srv/a93/authority/cross-audit.jsonl /srv/a93/html/db_config.php
docker exec -e A93_ADMIN_WG_PW -e A93_ADMIN_V2_PW -e A93_NOTIFY_SECRET \
  -e A93_NOTIFY_WG_PW -e A93_NOTIFY_V2_PW -e A93_WR_WG_PW \
  a93c-exec php /srv/a93/harness/iso-harness.php \
  > "$BASE/gen/harness.log" 2>&1
RC=$?
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
docker exec a93c-nonexec sh -c 'test ! -e /srv/a93/paylist-release-authority.json && test ! -e /srv/a93/authority'
ck "non-executor tetap tanpa provisi akhir" $?
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a93c-exec --filter name=a93c-nonexec \
  --filter name=a93c-db-wg --filter name=a93c-db-v2 -q | wc -l)
LEFTN=$(docker network ls --filter name=a93c-net -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
[ -e "$BASE/wg-schema.sql" ] && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT93 checkpoint PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL rc=$RC) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] && [ "$RC" = "0" ] || exit 1
exit 0
