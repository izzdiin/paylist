#!/bin/bash
# Audit91-anchor runner — laptopgrt2 saja, staging terisolasi.
# Network/container baru a91a-*, tree audit89 final dioverlay
# final audit91-anchor (authority+containment kedua tree),
# DB MariaDB iso TLS satu host dua skema sintetis bentuk
# marker/tuple, operator1000/backup1001/web1002 grup
# authority1005. Secret acak per run, tidak dicetak, dibuang
# cleanup. Produksi/deV2/device tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit91-anchor-work
A89=/root/audit89-work
for f in audit91-anchor-harness.php audit91-anchor-seed.php \
         audit91-anchor-gen-config.py \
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
export A91_ADMIN_PW=$(pw) A91_RO_WG_PW=$(pw) A91_WR_WG_PW=$(pw) \
  A91_RO_V2_PW=$(pw) A91_WR_V2_PW=$(pw)
cleanup() {
  docker rm -f a91a-exec a91a-db >/dev/null 2>&1
  docker network rm a91a-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen"
  true
}
trap cleanup EXIT
cleanup
echo "AUDIT91-ANCHOR mulai waktu=$(date -Is) host=$(hostname)"
echo "hash final teruji:"
sha256sum "$BASE/final/bayarQR/release_authority.php" "$BASE/final/paylist/release_authority.php" "$BASE/final/bayarQR/containment_release.php" "$BASE/final/paylist/containment_release.php"
docker network create --subnet 172.28.0.0/16 a91a-net >/dev/null || exit 2
echo "network iso a91a-net 172.28.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls" "$BASE/gen"; chmod 700 "$BASE/gen"
cd "$BASE/tls" || exit 2
openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem -days 2 -nodes \
  -subj "/CN=AUDIT91 ANCHOR ISO CA" >/dev/null 2>&1 || exit 2
openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr -nodes \
  -subj "/CN=172.28.0.90" >/dev/null 2>&1 || exit 2
printf 'subjectAltName=IP:172.28.0.90,DNS:a91-db\n' > san.cnf
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial \
  -out server-cert.pem -days 2 -extfile san.cnf >/dev/null 2>&1 || exit 2
chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem
echo "TLS ca_fp=$(openssl x509 -in ca.pem -noout -fingerprint -sha256 | cut -d= -f2)"
docker run -d --name a91a-db --network a91a-net --ip 172.28.0.90 \
  --hostname a91-db --memory=384m -v "$BASE/tls:/tls:ro" \
  -e MARIADB_ROOT_PASSWORD="$ROOT_PW" \
  mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
  --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
  --server-id=9101 --skip-name-resolve --innodb-buffer-pool-size=32M \
  --performance-schema=OFF --max-connections=40 >/dev/null || exit 2
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$ROOT_PW" a91a-db mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db; ck "DB iso TLS hidup 172.28.0.90 server_id9101" $?
docker exec -i -e MYSQL_PWD="$ROOT_PW" a91a-db mariadb -h127.0.0.1 -uroot <<SQL || exit 2
CREATE DATABASE a91_wg_iso; CREATE DATABASE a91_v2_iso;
CREATE USER 'a91_admin'@'172.%' IDENTIFIED BY '$A91_ADMIN_PW';
GRANT ALL PRIVILEGES ON a91_wg_iso.* TO 'a91_admin'@'172.%';
GRANT ALL PRIVILEGES ON a91_v2_iso.* TO 'a91_admin'@'172.%';
CREATE USER 'a91_ro_wg'@'172.%' IDENTIFIED BY '$A91_RO_WG_PW' REQUIRE SSL;
GRANT SELECT ON a91_wg_iso.* TO 'a91_ro_wg'@'172.%';
CREATE USER 'a91_writer_wg'@'172.%' IDENTIFIED BY '$A91_WR_WG_PW' REQUIRE SSL;
GRANT SELECT,INSERT,UPDATE,DELETE ON a91_wg_iso.* TO 'a91_writer_wg'@'172.%';
CREATE USER 'a91_ro_v2'@'172.%' IDENTIFIED BY '$A91_RO_V2_PW' REQUIRE SSL;
GRANT SELECT ON a91_v2_iso.* TO 'a91_ro_v2'@'172.%';
CREATE USER 'a91_writer_v2'@'172.%' IDENTIFIED BY '$A91_WR_V2_PW' REQUIRE SSL;
GRANT SELECT,INSERT,UPDATE,DELETE ON a91_v2_iso.* TO 'a91_writer_v2'@'172.%';
CREATE TABLE a91_wg_iso.paylist_log (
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
CREATE TABLE a91_wg_iso.paylist_manual_operations (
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
CREATE TABLE a91_v2_iso.qris_notif_log (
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
CREATE TABLE a91_v2_iso.qris_release_operations (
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
INSERT INTO a91_wg_iso.paylist_log (id,device,source_pkg,amount,dedupe_key,match_status) VALUES
  (918,'seed','seed',1,'seed-918','logged'),(919,'seed','seed',1,'seed-919','logged'),
  (920,'seed','seed',1,'seed-920','logged');
INSERT INTO a91_v2_iso.qris_notif_log (id,device,source_pkg,amount,dedupe_key,match_status) VALUES
  (918,'seed','seed',1,'seed-918','logged'),(919,'seed','seed',1,'seed-919','logged'),
  (920,'seed','seed',1,'seed-920','logged');
FLUSH PRIVILEGES;
SQL
ck "skema iso sintetis + user scoped RO/writer REQUIRE SSL" $?
docker run -d --name a91a-exec --network a91a-net --ip 172.28.0.100 \
  --hostname a91a-exec --memory=256m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a91a-exec --format '{{json .Mounts}}') db=$(docker inspect a91a-db --format '{{json .Mounts}}')"
docker exec a91a-exec sh -c '
  groupadd -g 1005 a91authority; groupadd -g 1006 a91webgrp
  useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a91op
  useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a91backup
  useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a91web
  mkdir -p /srv/a91/html /srv/a91/authority/backups /srv/a91/harness' || exit 2
docker cp "$A89/final/bayarQR" a91a-exec:/srv/a91/html/bayarQR || exit 2
docker cp "$A89/final/paylist" a91a-exec:/srv/a91/html/paylist || exit 2
docker cp "$BASE/final/bayarQR/release_authority.php" a91a-exec:/srv/a91/html/bayarQR/release_authority.php || exit 2
docker cp "$BASE/final/paylist/release_authority.php" a91a-exec:/srv/a91/html/paylist/release_authority.php || exit 2
docker cp "$BASE/final/bayarQR/containment_release.php" a91a-exec:/srv/a91/html/bayarQR/containment_release.php || exit 2
docker cp "$BASE/final/paylist/containment_release.php" a91a-exec:/srv/a91/html/paylist/containment_release.php || exit 2
docker cp "$BASE/audit91-anchor-harness.php" a91a-exec:/srv/a91/harness/audit91-anchor-harness.php || exit 2
docker cp "$BASE/audit91-anchor-seed.php" a91a-exec:/srv/a91/harness/audit91-anchor-seed.php || exit 2
docker cp "$BASE/tls/ca.pem" a91a-exec:/srv/a91/authority/ca.pem || exit 2
docker exec a91a-exec sh -c '
  chown 1000:1005 /srv/a91; chmod 0751 /srv/a91
  chown 1000:1005 /srv/a91/html; chmod 0755 /srv/a91/html
  find /srv/a91/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a91/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chown 1000:1005 /srv/a91/authority /srv/a91/authority/backups /srv/a91/authority/ca.pem
  chmod 0770 /srv/a91/authority /srv/a91/authority/backups
  chmod 0644 /srv/a91/authority/ca.pem
  chown root:root /srv/a91/harness; chmod 0711 /srv/a91/harness
  chown root:root /srv/a91/harness/audit91-anchor-harness.php; chmod 0600 /srv/a91/harness/audit91-anchor-harness.php
  chown 1000:1005 /srv/a91/harness/audit91-anchor-seed.php; chmod 0640 /srv/a91/harness/audit91-anchor-seed.php' || exit 2
ck "provisi OS web1002/1006 operator1000 backup1001 grup authority1005" $?
echo "lint PHP tree+harness:"
docker exec a91a-exec sh -c 'fail=0; for f in /srv/a91/html/bayarQR/*.php /srv/a91/html/paylist/*.php /srv/a91/harness/*.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree audit91-anchor+harness" $?
# Config disabled flag provisioning false -> genesis -> config disabled
python3 "$BASE/audit91-anchor-gen-config.py" "$BASE/gen/config.json" 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 0 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a91a-exec:/srv/a91/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a91a-exec sh -c 'chown 1000:1005 /srv/a91/paylist-release-authority.json; chmod 0640 /srv/a91/paylist-release-authority.json'
OUT=$(docker exec a91a-exec sh -c 'cd /srv/a91/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php bayarQR/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false flag=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal+anchor operator config disabled" $?; has "$OUT" '"ok":true' || exit 2
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/audit91-anchor-gen-config.py" "$BASE/gen/config.json" 0 0 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" 0 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a91a-exec:/srv/a91/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a91a-exec sh -c 'chown 1000:1005 /srv/a91/paylist-release-authority.json; chmod 0640 /srv/a91/paylist-release-authority.json'
echo "stat provisi (mode uid gid path):"
docker exec a91a-exec stat -c '%a %u %g %n' /srv/a91 /srv/a91/authority \
  /srv/a91/paylist-release-authority.json /srv/a91/authority/release.lock \
  /srv/a91/authority/cross-audit.jsonl \
  /srv/a91/authority/cross-audit.jsonl.head-anchor.json \
  /srv/a91/authority/ca.pem
docker exec -e A91_ADMIN_PW a91a-exec \
  php /srv/a91/harness/audit91-anchor-harness.php
RC=$?
echo "harness_rc=$RC waktu=$(date -Is)"
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a91a-exec --filter name=a91a-db -q | wc -l)
LEFTN=$(docker network ls --filter name=a91a-net -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
echo "AUDIT91-ANCHOR runner PASS=$PASS FAIL=$FAIL harness_rc=$RC waktu=$(date -Is)"
[ "$FAIL" = "0" ] && [ "$RC" = "0" ] || exit 1
exit 0
