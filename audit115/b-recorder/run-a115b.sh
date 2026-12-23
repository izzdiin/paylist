#!/bin/bash
# Audit115 leg B iso disposable laptopgrt2: recorder
# INSERT strict (ganti blanket INSERT IGNORE audit114)
# + delta grant least-privilege audit114 tetap, di atas
# principal kandidat
# restricted (subset notify WG provision-a108: SELECT
# payment/pelanggan/pemasukan, paylist_log kolom sempit
# tanpa applied_at, SELECT id+secret_hash paylist_config).
# DB MariaDB 11.8.9 + web html-v2-php8 disposable, TLS
# verify, secret acak per run tidak dicetak, cleanup trap.
# Produksi/staging live tidak dimutasi (catat.php salinan
# read-only staging WG pin 531fedda, skema catat_* persis
# SHOW CREATE staging schema-only 23 Des 2026).
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit115b-work
cd "$BASE" || exit 2
for f in catat.php catat-patched.php catat-ignore-a114.php harness-a115b.php recorder-grant-delta.sql \
         recorder-grant-rollback.sql recorder-state-check.sql; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
echo "MODE=audit115b-recorder mulai=$(date -Is) host=$(hostname)"
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
pw() { openssl rand -hex 18; }
ROOT_PW=$(pw); NOTIFY_PW=$(pw); SECRET=$(pw)
cleanup() {
  docker rm -f -v a115b-db a115b-web >/dev/null 2>&1
  docker network rm a115b-net >/dev/null 2>&1
  rm -rf "$BASE/gen" "$BASE/tls"
  true
}
trap cleanup EXIT
cleanup
mkdir -p "$BASE/gen" "$BASE/tls"; chmod 700 "$BASE/gen"

echo "catat.php sha256=$(sha256sum catat.php | cut -d' ' -f1)"
echo "catat-patched.php sha256=$(sha256sum catat-patched.php | cut -d' ' -f1)"
echo "catat-ignore-a114.php sha256=$(sha256sum catat-ignore-a114.php | cut -d' ' -f1)"
[ "$(sha256sum catat.php | cut -d' ' -f1)" = "531fedda765c3b72af930e2ee27524d5abd8b58aabbcda734da0107ad300feae" ] \
  && [ "$(sha256sum catat-patched.php | cut -d' ' -f1)" = "f13fa7501e66af5334b2f584ab83896d17de71d126241e7b6117f1e48ebe9ffd" ] \
  && [ "$(sha256sum catat-ignore-a114.php | cut -d' ' -f1)" = "060530d955f9548a99b194c678d4d4e1872393e9890cb031be1bd20f53946846" ] \
  && grep -q 'prepare("INSERT INTO catat_uang' catat-patched.php \
  && ! grep -q 'prepare("INSERT IGNORE' catat-patched.php \
  && ! grep -q 'ON DUPLICATE KEY UPDATE id = id' catat-patched.php \
  && grep -q 'uq_catat_dedupe' catat-patched.php
ck "catat.php lama persis staging pin audit113 + terpatch INSERT strict audit115-B (nol INSERT IGNORE/ON DUPLICATE) + kontrol ignore audit114" $?
for f in recorder-grant-delta.sql recorder-grant-rollback.sql \
         recorder-state-check.sql harness-a115b.php; do
  echo "$f sha256=$(sha256sum "$f" | cut -d' ' -f1)"
done
# Render delta/rollback/state-check pola principal-delta.
for f in recorder-grant-delta recorder-grant-rollback recorder-state-check; do
  sed -e 's/<schema_wg>/a115_wg_iso/g' -e 's/<host>/172.%/g' \
    "$BASE/$f.sql" > "$BASE/gen/$f.rendered.sql"
  echo "rendered $f sha256=$(sha256sum "$BASE/gen/$f.rendered.sql" | cut -d' ' -f1)"
done
grep -c "^GRANT" "$BASE/gen/recorder-grant-delta.rendered.sql"
[ "$(grep -c '^GRANT' "$BASE/gen/recorder-grant-delta.rendered.sql")" = "2" ] \
  && [ "$(grep -c '^REVOKE' "$BASE/gen/recorder-grant-rollback.rendered.sql")" = "2" ] \
  && ! grep -qiE "GRANT (SELECT|INSERT|UPDATE|DELETE) ON" "$BASE/gen/recorder-grant-delta.rendered.sql"
ck "delta 2 GRANT kolom saja append-only (nol grant tabel-utuh/UPDATE), rollback 2 REVOKE cermin" $?

docker network create --subnet 172.29.0.0/16 --gateway 172.29.0.1 a115b-net >/dev/null || exit 2
( cd "$BASE/tls" || exit 2
  openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
    -days 2 -nodes -subj "/CN=A115B CA" >/dev/null 2>&1 || exit 2
  openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
    -nodes -subj "/CN=172.29.0.11" >/dev/null 2>&1 || exit 2
  printf 'subjectAltName=IP:172.29.0.11,DNS:a115b-db\n' > san.cnf
  openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
    -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
    >/dev/null 2>&1 || exit 2
  chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem ) || exit 2
docker run -d --name a115b-db --network a115b-net --ip 172.29.0.11 \
  --hostname a115b-db --memory=320m -v "$BASE/tls:/tls:ro" \
  -e MARIADB_ROOT_PASSWORD="$ROOT_PW" mariadb:11.8.9 \
  --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
  --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
  --server-id=11501 --skip-name-resolve --innodb-buffer-pool-size=32M \
  --performance-schema=OFF --max-connections=40 \
  --character-set-server=utf8mb4 \
  --collation-server=utf8mb4_uca1400_ai_ci >/dev/null || exit 2
for i in $(seq 1 300); do
  docker exec -e MYSQL_PWD="$ROOT_PW" a115b-db mariadb --skip-ssl \
    -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && break
  sleep 1
done
docker exec -e MYSQL_PWD="$ROOT_PW" a115b-db mariadb --skip-ssl \
  -h127.0.0.1 -uroot -N -e "SELECT VERSION(),@@hostname,@@server_id"
ck "DB iso mariadb 11.8.9 hidup" $?

SECRET_HASH=$(printf '%s' "$SECRET" | sha256sum | cut -d' ' -f1)
docker exec -i -e MYSQL_PWD="$ROOT_PW" a115b-db mariadb --skip-ssl \
  -h127.0.0.1 -uroot <<SQL || exit 2
CREATE USER 'root'@'172.%' IDENTIFIED BY '$ROOT_PW' REQUIRE SSL;
GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
CREATE DATABASE a115_wg_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
USE a115_wg_iso;
CREATE TABLE catat_config (
  id int(10) unsigned NOT NULL AUTO_INCREMENT,
  secret_hash char(64) NOT NULL,
  updated_at timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  updated_by varchar(64) DEFAULT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE catat_uang (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  received_at timestamp NULL DEFAULT current_timestamp(),
  device varchar(64) NOT NULL DEFAULT '',
  source_pkg varchar(128) NOT NULL DEFAULT '',
  direction enum('in','out','unknown') NOT NULL DEFAULT 'unknown',
  amount bigint(20) unsigned DEFAULT NULL,
  raw_title varchar(500) NOT NULL DEFAULT '',
  raw_text varchar(500) NOT NULL DEFAULT '',
  notif_time varchar(32) NOT NULL DEFAULT '',
  dedupe_key varchar(160) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_catat_dedupe (dedupe_key),
  KEY idx_catat_received (received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE paylist_config (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  secret_hash CHAR(64) NOT NULL) ENGINE=InnoDB;
CREATE TABLE payment (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  id_pelanggan VARCHAR(32) NOT NULL, status VARCHAR(32) NOT NULL,
  tagihan BIGINT NOT NULL DEFAULT 0) ENGINE=InnoDB;
CREATE TABLE pelanggan (id_pelanggan BIGINT UNSIGNED PRIMARY KEY,
  poin INT NOT NULL DEFAULT 0, masa_aktif INT NOT NULL DEFAULT 0) ENGINE=InnoDB;
CREATE TABLE pemasukan (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  id_pelanggan BIGINT UNSIGNED NOT NULL, amount BIGINT NOT NULL) ENGINE=InnoDB;
CREATE TABLE paylist_log (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device VARCHAR(64) NOT NULL DEFAULT '', source_pkg VARCHAR(128) NOT NULL DEFAULT '',
  amount BIGINT NULL, raw_title VARCHAR(500) NOT NULL DEFAULT '',
  raw_text VARCHAR(500) NOT NULL DEFAULT '', notif_time VARCHAR(32) NULL,
  dedupe_key VARCHAR(160) NOT NULL DEFAULT '', match_status VARCHAR(32) NOT NULL DEFAULT '',
  payload_json TEXT NULL, apply_note VARCHAR(255) NULL,
  matched_id_payment BIGINT NULL, matched_id_pelanggan VARCHAR(32) NULL,
  applied_at TIMESTAMP NULL, spent_of_log_id BIGINT NULL,
  receipt_ref VARCHAR(64) NULL, rematch_count INT NOT NULL DEFAULT 0,
  last_rematch_at TIMESTAMP NULL, rematched_by VARCHAR(64) NULL) ENGINE=InnoDB;
INSERT INTO catat_config (secret_hash, updated_by) VALUES ('$SECRET_HASH','a115b-fixture');
INSERT INTO paylist_config (secret_hash) VALUES ('$SECRET_HASH');
INSERT INTO pelanggan VALUES (999115001,7,5);
INSERT INTO payment (id,id_pelanggan,status,tagihan) VALUES (1,'999115001','UNPAID',80674);
-- Principal kandidat restricted subset (provision-a108 wg notify),
-- TANPA grant recorder: reproduksi state kandidat final audit113.
CREATE USER 'paylist_notify_wg'@'172.%' IDENTIFIED BY '$NOTIFY_PW' REQUIRE SSL;
GRANT SELECT (id,secret_hash) ON a115_wg_iso.paylist_config TO 'paylist_notify_wg'@'172.%';
GRANT SELECT ON a115_wg_iso.paylist_log TO 'paylist_notify_wg'@'172.%';
GRANT INSERT (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json)
  ON a115_wg_iso.paylist_log TO 'paylist_notify_wg'@'172.%';
GRANT UPDATE (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,payload_json,match_status,apply_note,matched_id_payment,matched_id_pelanggan,spent_of_log_id,receipt_ref,rematch_count,last_rematch_at,rematched_by)
  ON a115_wg_iso.paylist_log TO 'paylist_notify_wg'@'172.%';
GRANT SELECT ON a115_wg_iso.payment TO 'paylist_notify_wg'@'172.%';
GRANT SELECT ON a115_wg_iso.pelanggan TO 'paylist_notify_wg'@'172.%';
GRANT SELECT ON a115_wg_iso.pemasukan TO 'paylist_notify_wg'@'172.%';
FLUSH PRIVILEGES;
SQL
ck "skema iso + fixture collision + principal kandidat restricted tanpa recorder" $?

docker run -d --name a115b-web --network a115b-net --ip 172.29.0.21 \
  --hostname a115b-web --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker exec a115b-web mkdir -p /srv/a115/html/paylist /srv/a115/sess || exit 2
docker cp "$BASE/catat-patched.php" a115b-web:/srv/a115/html/paylist/catat.php || exit 2
docker cp "$BASE/catat.php" a115b-web:/srv/a115/html/paylist/catat-orig.php || exit 2
docker cp "$BASE/catat-ignore-a114.php" a115b-web:/srv/a115/html/paylist/catat-ignore.php || exit 2
docker cp "$BASE/harness-a115b.php" a115b-web:/srv/a115/harness-a115b.php || exit 2
docker cp "$BASE/gen/recorder-grant-delta.rendered.sql" a115b-web:/srv/a115/ || exit 2
docker cp "$BASE/gen/recorder-grant-rollback.rendered.sql" a115b-web:/srv/a115/ || exit 2
docker cp "$BASE/tls/ca.pem" a115b-web:/srv/a115/ca.pem || exit 2
cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
\$conn = mysqli_init();
\$conn->ssl_set(null, null, '/srv/a115/ca.pem', null, null);
\$conn->real_connect('172.29.0.11', 'paylist_notify_wg', '$NOTIFY_PW',
  'a115_wg_iso', 3306, null,
  MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
chmod 600 "$BASE/gen/db_config.php"
docker cp "$BASE/gen/db_config.php" a115b-web:/srv/a115/html/db_config.php || exit 2
rm -f "$BASE/gen/db_config.php"
docker exec a115b-web sh -c '
  groupadd -g 1006 a115webgrp
  useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a115web
  chown -R 1002:1006 /srv/a115/sess; chmod 0700 /srv/a115/sess
  chown root:1006 /srv/a115/html/db_config.php; chmod 0640 /srv/a115/html/db_config.php
  chmod 0644 /srv/a115/html/paylist/catat.php /srv/a115/html/paylist/catat-orig.php /srv/a115/html/paylist/catat-ignore.php /srv/a115/harness-a115b.php
  php -l /srv/a115/html/paylist/catat.php && php -l /srv/a115/html/paylist/catat-orig.php && php -l /srv/a115/html/paylist/catat-ignore.php && php -l /srv/a115/harness-a115b.php'
ck "web iso lint catat.php+harness" $?
docker exec -d -e PHP_CLI_SERVER_WORKERS=4 a115b-web \
  setpriv --reuid=1002 --regid=1006 --clear-groups --no-new-privs \
  php -d session.save_path=/srv/a115/sess -d opcache.enable=0 \
  -S 0.0.0.0:18767 -t /srv/a115/html
for i in $(seq 1 50); do
  docker exec a115b-web php -r 'exit(@fsockopen("127.0.0.1",18767) ? 0 : 1);' && break
  sleep 0.2
done
docker exec a115b-web php -r 'exit(@fsockopen("127.0.0.1",18767) ? 0 : 1);'
ck "web executor recorder hidup uid1002 db_config notify restricted TLS-verify" $?

docker exec -e A115B_SECRET="$SECRET" -e A115B_ROOT_PW="$ROOT_PW" \
  -e A115B_NOTIFY_PW="$NOTIFY_PW" \
  a115b-web php /srv/a115/harness-a115b.php > "$BASE/gen/harness.log" 2>&1; HRC=$?
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness-a115b PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
[ "$HRC" = "0" ]; ck "harness recorder delta/state/rollback rc=0" $?

cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a115b-db --filter name=a115b-web -q | wc -l)
LEFTN=$(docker network ls --filter name=a115b-net -q | wc -l)
LEFTF=0; for p in "$BASE/gen" "$BASE/tls"; do [ -e "$p" ] && LEFTF=1; done
echo "cleanup container sisa=$LEFTC network sisa=$LEFTN berkas secret/tls sisa=$LEFTF"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup disposable terverifikasi" $?
TOTAL_PASS=$((PASS+HPASS)); TOTAL_FAIL=$((FAIL+HFAIL))
echo "RESULT audit115b-recorder PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL) selesai=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ]
