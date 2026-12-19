#!/bin/bash
# Audit90-A runner OS+journal — laptopgrt2 saja, staging
# terisolasi. Network/container baru a90a-*, tree audit89
# final dioverlay final audit90 (authority+containment),
# DB MariaDB iso TLS satu host dua skema sintetis bentuk
# marker/tuple persis, web uid1002/gid1006 terpisah
# operator1000/backup1001/grup authority1005.
# Secret acak per run, tidak dicetak, dibuang cleanup.
# Produksi/deV2/device tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit90-work
A89=/root/audit89-work
for f in audit90-harness.php audit90-seed.php audit90-gen-config.py \
         final/bayarQR/release_authority.php final/paylist/release_authority.php \
         final/bayarQR/containment_release.php final/paylist/containment_release.php; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$A89/final/bayarQR" ] && [ -d "$A89/final/paylist" ] \
  || { echo "GAGAL tree audit89 final"; exit 2; }
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_PW=$(pw)
export A90_ADMIN_PW=$(pw) A90_RO_WG_PW=$(pw) A90_WR_WG_PW=$(pw) \
  A90_RO_V2_PW=$(pw) A90_WR_V2_PW=$(pw) A90_WEB_PW=$(pw) \
  A90_NOTIFY_SECRET=$(pw)
cleanup() {
  docker rm -f a90a-exec a90a-db >/dev/null 2>&1
  docker network rm a90a-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen"
  true
}
trap cleanup EXIT
cleanup
echo "AUDIT90-A mulai waktu=$(date -Is) host=$(hostname)"
docker network create --subnet 172.25.0.0/16 a90a-net >/dev/null || exit 2
echo "network iso a90a-net 172.25.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls" "$BASE/gen"; chmod 700 "$BASE/gen"
cd "$BASE/tls" || exit 2
openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem -days 2 -nodes \
  -subj "/CN=AUDIT90 ISO CA" >/dev/null 2>&1 || exit 2
openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr -nodes \
  -subj "/CN=172.25.0.90" >/dev/null 2>&1 || exit 2
printf 'subjectAltName=IP:172.25.0.90,DNS:a90-db\n' > san.cnf
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial \
  -out server-cert.pem -days 2 -extfile san.cnf >/dev/null 2>&1 || exit 2
chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem
echo "TLS ca_fp=$(openssl x509 -in ca.pem -noout -fingerprint -sha256 | cut -d= -f2)"
docker run -d --name a90a-db --network a90a-net --ip 172.25.0.90 \
  --hostname a90-db --memory=384m -v "$BASE/tls:/tls:ro" \
  -e MARIADB_ROOT_PASSWORD="$ROOT_PW" \
  mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
  --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
  --server-id=9001 --skip-name-resolve --innodb-buffer-pool-size=32M \
  --performance-schema=OFF --max-connections=40 >/dev/null || exit 2
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$ROOT_PW" a90a-db mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db; ck "DB iso TLS hidup 172.25.0.90 server_id9001" $?
NOTIFY_HASH=$(printf '%s' "$A90_NOTIFY_SECRET" | sha256sum | cut -d' ' -f1)
docker exec -i -e MYSQL_PWD="$ROOT_PW" a90a-db mariadb -h127.0.0.1 -uroot <<SQL || exit 2
CREATE DATABASE a90_wg_iso; CREATE DATABASE a90_v2_iso;
CREATE USER 'a90_admin'@'172.%' IDENTIFIED BY '$A90_ADMIN_PW';
GRANT ALL PRIVILEGES ON a90_wg_iso.* TO 'a90_admin'@'172.%';
GRANT ALL PRIVILEGES ON a90_v2_iso.* TO 'a90_admin'@'172.%';
CREATE USER 'a90_ro_wg'@'172.%' IDENTIFIED BY '$A90_RO_WG_PW' REQUIRE SSL;
GRANT SELECT ON a90_wg_iso.* TO 'a90_ro_wg'@'172.%';
CREATE USER 'a90_writer_wg'@'172.%' IDENTIFIED BY '$A90_WR_WG_PW' REQUIRE SSL;
GRANT SELECT,INSERT,UPDATE,DELETE ON a90_wg_iso.* TO 'a90_writer_wg'@'172.%';
CREATE USER 'a90_ro_v2'@'172.%' IDENTIFIED BY '$A90_RO_V2_PW' REQUIRE SSL;
GRANT SELECT ON a90_v2_iso.* TO 'a90_ro_v2'@'172.%';
CREATE USER 'a90_writer_v2'@'172.%' IDENTIFIED BY '$A90_WR_V2_PW' REQUIRE SSL;
GRANT SELECT,INSERT,UPDATE,DELETE ON a90_v2_iso.* TO 'a90_writer_v2'@'172.%';
CREATE USER 'a90_web_v2'@'172.%' IDENTIFIED BY '$A90_WEB_PW';
CREATE TABLE a90_wg_iso.paylist_log (
  id BIGINT NOT NULL AUTO_INCREMENT, received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  device VARCHAR(64) DEFAULT NULL, source_pkg VARCHAR(128) DEFAULT NULL,
  amount BIGINT DEFAULT NULL, raw_title VARCHAR(500) DEFAULT NULL,
  raw_text VARCHAR(500) DEFAULT NULL, notif_time VARCHAR(32) DEFAULT NULL,
  dedupe_key VARCHAR(128) NOT NULL,
  match_status ENUM('logged','matched','ambiguous') DEFAULT 'logged',
  matched_id_pelanggan BIGINT DEFAULT NULL, matched_id_payment INT DEFAULT NULL,
  payload_json LONGTEXT DEFAULT NULL, applied_at TIMESTAMP NULL DEFAULT NULL,
  apply_note VARCHAR(255) DEFAULT NULL, spent_of_log_id BIGINT DEFAULT NULL,
  PRIMARY KEY (id), UNIQUE KEY dedupe_key (dedupe_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE a90_wg_iso.paylist_manual_operations (
  account VARCHAR(64) NOT NULL, operation_key_hash CHAR(64) NOT NULL,
  actor VARCHAR(64) NOT NULL, payment_id INT NOT NULL,
  id_pelanggan INT NOT NULL,
  state ENUM('bound','settled','rejected') NOT NULL DEFAULT 'bound',
  result_code INT DEFAULT NULL, result_json TEXT DEFAULT NULL,
  idtrx VARCHAR(255) DEFAULT NULL, amount BIGINT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (operation_key_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE a90_v2_iso.qris_notif_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  device VARCHAR(64) NOT NULL, source_pkg VARCHAR(128) NOT NULL DEFAULT '',
  amount BIGINT UNSIGNED DEFAULT NULL, raw_title VARCHAR(500) NOT NULL DEFAULT '',
  raw_text VARCHAR(500) NOT NULL DEFAULT '', notif_time VARCHAR(32) NOT NULL DEFAULT '',
  dedupe_key VARCHAR(128) NOT NULL,
  match_status ENUM('logged','matched','ambiguous') NOT NULL DEFAULT 'logged',
  matched_id_pelanggan INT UNSIGNED DEFAULT NULL,
  matched_id_proforma INT UNSIGNED DEFAULT NULL,
  applied_at TIMESTAMP NULL DEFAULT NULL,
  spent_of_log_id BIGINT UNSIGNED DEFAULT NULL,
  apply_note VARCHAR(255) DEFAULT NULL,
  payload_json LONGTEXT DEFAULT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_dedupe (dedupe_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE a90_v2_iso.qris_release_operations (
  account VARCHAR(64) NOT NULL, operation_key_hash CHAR(64) NOT NULL,
  actor VARCHAR(64) NOT NULL, payment_id INT NOT NULL,
  id_pelanggan INT NOT NULL,
  state ENUM('bound','settled','rejected') NOT NULL DEFAULT 'bound',
  result_code INT DEFAULT NULL, result_json TEXT DEFAULT NULL,
  idtrx VARCHAR(255) DEFAULT NULL, amount BIGINT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (operation_key_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE a90_v2_iso.paylist_config (
  id INT NOT NULL PRIMARY KEY, secret_hash CHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO a90_v2_iso.paylist_config (id, secret_hash) VALUES (1, '$NOTIFY_HASH');
GRANT USAGE ON a90_v2_iso.* TO 'a90_web_v2'@'172.%';
GRANT SELECT ON a90_v2_iso.paylist_config TO 'a90_web_v2'@'172.%';
GRANT SELECT,INSERT,UPDATE ON a90_v2_iso.qris_notif_log TO 'a90_web_v2'@'172.%';
INSERT INTO a90_wg_iso.paylist_log (id,device,source_pkg,amount,dedupe_key,match_status) VALUES
  (918,'seed','seed',1,'seed-918','logged'),(919,'seed','seed',1,'seed-919','logged'),
  (920,'seed','seed',1,'seed-920','logged');
INSERT INTO a90_v2_iso.qris_notif_log (id,device,source_pkg,amount,dedupe_key,match_status) VALUES
  (918,'seed','seed',1,'seed-918','logged'),(919,'seed','seed',1,'seed-919','logged'),
  (920,'seed','seed',1,'seed-920','logged');
FLUSH PRIVILEGES;
SQL
ck "skema iso sintetis + user scoped RO/writer REQUIRE SSL + web primer tabel notify saja" $?
docker run -d --name a90a-exec --network a90a-net --ip 172.25.0.100 \
  --hostname a90a-exec --memory=256m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a90a-exec --format '{{json .Mounts}}') db=$(docker inspect a90a-db --format '{{json .Mounts}}')"
docker exec a90a-exec sh -c '
  groupadd -g 1005 a90authority; groupadd -g 1006 a90webgrp
  useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a90op
  useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a90backup
  useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a90web
  mkdir -p /srv/a90/html /srv/a90/authority/backups /srv/a90/sess /srv/a90/harness' || exit 2
docker cp "$A89/final/bayarQR" a90a-exec:/srv/a90/html/bayarQR || exit 2
docker cp "$A89/final/paylist" a90a-exec:/srv/a90/html/paylist || exit 2
docker cp "$BASE/final/bayarQR/release_authority.php" a90a-exec:/srv/a90/html/bayarQR/release_authority.php || exit 2
docker cp "$BASE/final/paylist/release_authority.php" a90a-exec:/srv/a90/html/paylist/release_authority.php || exit 2
docker cp "$BASE/final/bayarQR/containment_release.php" a90a-exec:/srv/a90/html/bayarQR/containment_release.php || exit 2
docker cp "$BASE/final/paylist/containment_release.php" a90a-exec:/srv/a90/html/paylist/containment_release.php || exit 2
docker cp "$BASE/audit90-harness.php" a90a-exec:/srv/a90/harness/audit90-harness.php || exit 2
docker cp "$BASE/audit90-seed.php" a90a-exec:/srv/a90/harness/audit90-seed.php || exit 2
docker cp "$BASE/tls/ca.pem" a90a-exec:/srv/a90/authority/ca.pem || exit 2
cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '172.25.0.90');
define('DB_USERNAME', 'a90_web_v2');
define('DB_PASSWORD', '$A90_WEB_PW');
define('DB_NAME', 'a90_v2_iso');
\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
chmod 600 "$BASE/gen/db_config.php"
docker cp "$BASE/gen/db_config.php" a90a-exec:/srv/a90/html/db_config.php || exit 2
rm -f "$BASE/gen/db_config.php"
docker exec a90a-exec sh -c '
  chown 1000:1005 /srv/a90; chmod 0751 /srv/a90
  chown 1000:1005 /srv/a90/html; chmod 0755 /srv/a90/html
  find /srv/a90/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a90/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chown 1000:1006 /srv/a90/html/db_config.php; chmod 0640 /srv/a90/html/db_config.php
  chown 1000:1005 /srv/a90/authority /srv/a90/authority/backups /srv/a90/authority/ca.pem
  chmod 0770 /srv/a90/authority /srv/a90/authority/backups
  chmod 0644 /srv/a90/authority/ca.pem
  chown 1002:1006 /srv/a90/sess; chmod 0700 /srv/a90/sess
  chown root:root /srv/a90/harness; chmod 0711 /srv/a90/harness
  chown root:root /srv/a90/harness/audit90-harness.php; chmod 0600 /srv/a90/harness/audit90-harness.php
  chown 1000:1005 /srv/a90/harness/audit90-seed.php; chmod 0640 /srv/a90/harness/audit90-seed.php' || exit 2
ck "provisi OS web1002/1006 operator1000 backup1001 grup authority1005 perms strict" $?
echo "lint PHP tree+harness:"
docker exec a90a-exec sh -c 'fail=0; for f in /srv/a90/html/bayarQR/*.php /srv/a90/html/paylist/*.php /srv/a90/harness/*.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree audit90+harness" $?
# Config disabled -> genesis operator -> enabled iso
python3 "$BASE/audit90-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a90a-exec:/srv/a90/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a90a-exec sh -c 'chown 1000:1005 /srv/a90/paylist-release-authority.json; chmod 0640 /srv/a90/paylist-release-authority.json'
OUT=$(docker exec a90a-exec sh -c 'cd /srv/a90/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php bayarQR/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal+anchor operator config disabled web_identity terpin" $?; has "$OUT" '"ok":true' || exit 2
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/audit90-gen-config.py" "$BASE/gen/config.json" 1 1 1 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a90a-exec:/srv/a90/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a90a-exec sh -c 'chown 1000:1005 /srv/a90/paylist-release-authority.json; chmod 0640 /srv/a90/paylist-release-authority.json'
echo "stat provisi (mode uid gid path):"
docker exec a90a-exec stat -c '%a %u %g %n' /srv/a90 /srv/a90/authority \
  /srv/a90/paylist-release-authority.json /srv/a90/authority/release.lock \
  /srv/a90/authority/cross-audit.jsonl \
  /srv/a90/authority/cross-audit.jsonl.head-anchor.json \
  /srv/a90/authority/ca.pem /srv/a90/html/db_config.php
# Web SAPI sebagai uid web terpisah, NoNewPrivs
docker exec -d -e PHP_CLI_SERVER_WORKERS=2 a90a-exec \
  setpriv --reuid=1002 --regid=1006 --clear-groups --no-new-privs \
  php -d session.save_path=/srv/a90/sess -d opcache.enable=0 \
  -S 127.0.0.1:18495 -t /srv/a90/html
for i in $(seq 1 50); do
  docker exec a90a-exec sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",18495) ? 0 : 1);'" && break
  sleep 0.2
done
docker exec a90a-exec sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",18495) ? 0 : 1);'"
ck "web SAPI hidup uid1002 gid1006 NoNewPrivs" $?
docker exec -e A90_ADMIN_PW -e A90_WEB_PW -e A90_NOTIFY_SECRET a90a-exec \
  php /srv/a90/harness/audit90-harness.php
RC=$?
echo "harness_rc=$RC waktu=$(date -Is)"
HPASS=0; HFAIL=0
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a90a-exec --filter name=a90a-db -q | wc -l)
LEFTN=$(docker network ls --filter name=a90a-net -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
echo "AUDIT90-A runner PASS=$PASS FAIL=$FAIL harness_rc=$RC waktu=$(date -Is)"
[ "$FAIL" = "0" ] && [ "$RC" = "0" ] || exit 1
exit 0
