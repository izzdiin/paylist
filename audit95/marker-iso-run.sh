#!/bin/bash
# Audit95-C marker byte equality iso runner — laptopgrt2 saja.
# Satu container MariaDB 10.11.14 TLS terisolasi, dua skema
# dialek (paylist_log WG + qris_notif_log v2 bentuk
# staging/deV2), principal notify/writer/web per dialek.
# Collation dipin sesuai skema tercatat audit68: tabel
# utf8mb4_general_ci, payload_json v2 utf8mb4_bin.
# Produksi/staging/device tidak disentuh; secret acak per run,
# tidak dicetak, dibuang cleanup.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit95-marker-work
for f in marker_guard_trigger.sql marker_guard_trigger-audit94.sql \
         marker-iso-harness.py; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
echo "marker_guard_trigger.sql sha256=$(sha256sum "$BASE/marker_guard_trigger.sql" | cut -d' ' -f1)"
echo "marker_guard_trigger-audit94.sql sha256=$(sha256sum "$BASE/marker_guard_trigger-audit94.sql" | cut -d' ' -f1)"
echo "marker-iso-harness.py sha256=$(sha256sum "$BASE/marker-iso-harness.py" | cut -d' ' -f1)"
if docker ps -a --format '{{.Names}}' | grep -qx a95m-db; then
  echo "GAGAL container a95m-db sudah ada (tidak dihapus paksa)"; exit 2
fi
if docker network ls --format '{{.Name}}' | grep -qx a95m-net; then
  echo "GAGAL network a95m-net sudah ada (tidak dihapus paksa)"; exit 2
fi
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
pw() { openssl rand -hex 18; }
export A95_ROOT_PW=$(pw) A95_NOTIFY_WG_PW=$(pw) A95_NOTIFY_V2_PW=$(pw)
export A95_WR_WG_PW=$(pw) A95_WR_V2_PW=$(pw) A95_WEB_WG_PW=$(pw) A95_WEB_V2_PW=$(pw)
export A95_BASE="$BASE"
cleanup() {
  docker rm -f a95m-db >/dev/null 2>&1
  docker network rm a95m-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen"
  true
}
trap cleanup EXIT
mkdir -p "$BASE/tls" "$BASE/gen"; chmod 700 "$BASE/gen"; chmod 755 "$BASE/tls"
echo "AUDIT95-C marker iso mulai waktu=$(date -Is) host=$(hostname)"
( cd "$BASE/tls" || exit 2
  openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
    -days 2 -nodes -subj "/CN=AUDIT95M CA" >/dev/null 2>&1 || exit 2
  openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
    -nodes -subj "/CN=172.31.95.10" >/dev/null 2>&1 || exit 2
  printf 'subjectAltName=IP:172.31.95.10,DNS:a95m-db\n' > san.cnf
  openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
    -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
    >/dev/null 2>&1 || exit 2
  chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
ck "TLS iso dibuat" $?
export A95_CA="$BASE/tls/ca.pem"
docker network create --subnet 172.31.95.0/24 a95m-net >/dev/null || exit 2
docker run -d --name a95m-db --network a95m-net --ip 172.31.95.10 \
  --hostname a95m-db --memory=256m -v "$BASE/tls:/tls:ro" \
  -e MARIADB_ROOT_PASSWORD="$A95_ROOT_PW" mariadb:10.11.14 \
  --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
  --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
  --server-id=9501 --skip-name-resolve --innodb-buffer-pool-size=32M \
  --performance-schema=OFF --max-connections=30 >/dev/null || exit 2
for i in $(seq 1 90); do
  docker exec -e MYSQL_PWD="$A95_ROOT_PW" a95m-db \
    mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && break
  if [ "$(docker inspect -f '{{.State.Running}}' a95m-db 2>/dev/null)" != "true" ]; then
    echo "GAGAL container a95m-db mati saat start, log:"; docker logs a95m-db 2>&1 | tail -n 40; exit 2
  fi
  sleep 1
done
docker exec -e MYSQL_PWD="$A95_ROOT_PW" a95m-db \
  mariadb -h127.0.0.1 -uroot -N -e "SELECT VERSION()" > "$BASE/gen/ver.txt" 2>&1
ck "DB iso TLS hidup 172.31.95.10 versi=$(cat "$BASE/gen/ver.txt")" $?

# Skema + principal bentuk final audit94 (notify tanpa grant
# konsumsi manual-release; tabel release/ops di luar cakupan C).
# Trigger awal = audit94 untuk repro byte; harness menukar ke
# audit95 sebelum uji final.
cat > "$BASE/gen/setup.sql" <<SQL
CREATE DATABASE a95_wg_iso;
CREATE DATABASE a95_v2_iso;
CREATE TABLE a95_wg_iso.paylist_log (
  id BIGINT NOT NULL AUTO_INCREMENT,
  received_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  device VARCHAR(64) DEFAULT NULL, source_pkg VARCHAR(128) DEFAULT NULL,
  amount BIGINT DEFAULT NULL, raw_title VARCHAR(500) DEFAULT NULL,
  raw_text VARCHAR(500) DEFAULT NULL, notif_time VARCHAR(32) DEFAULT NULL,
  dedupe_key VARCHAR(128) NOT NULL,
  match_status ENUM('logged','matched','ambiguous') DEFAULT 'logged',
  matched_id_pelanggan BIGINT DEFAULT NULL, matched_id_payment INT DEFAULT NULL,
  payload_json LONGTEXT DEFAULT NULL, applied_at TIMESTAMP NULL DEFAULT NULL,
  apply_note VARCHAR(255) DEFAULT NULL, spent_of_log_id BIGINT DEFAULT NULL,
  rematch_count INT NOT NULL DEFAULT 0, last_rematch_at TIMESTAMP NULL DEFAULT NULL,
  rematched_by VARCHAR(64) DEFAULT NULL, receipt_ref VARCHAR(64) DEFAULT NULL,
  PRIMARY KEY (id), UNIQUE KEY dedupe_key (dedupe_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE a95_v2_iso.qris_notif_log (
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
  payload_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (JSON_VALID(payload_json)),
  rematch_count INT NOT NULL DEFAULT 0, last_rematch_at DATETIME DEFAULT NULL,
  rematched_by VARCHAR(64) DEFAULT NULL, receipt_ref VARCHAR(64) DEFAULT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_dedupe (dedupe_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO a95_wg_iso.paylist_log (id,device,amount,dedupe_key,match_status,payload_json)
  VALUES (918,'A95',NULL,'A95-SEED-918','logged','{}'),
         (919,'A95',NULL,'A95-SEED-919','logged','{}'),
         (920,'A95',NULL,'A95-SEED-920','logged','{}');
INSERT INTO a95_v2_iso.qris_notif_log (id,device,amount,dedupe_key,match_status,payload_json)
  VALUES (918,'A95',NULL,'A95-SEED-918','logged','{}'),
         (919,'A95',NULL,'A95-SEED-919','logged','{}'),
         (920,'A95',NULL,'A95-SEED-920','logged','{}');
  VALUES ('warganet',9101,777,'a95-ev-wg','Izzudin','gopay',151059);
  VALUES ('netter-shopeepay',9101,777,'a95-ev-v2','Izzudin','shopeepay',151059);
CREATE USER 'a95_writer_wg'@'172.31.95.%' IDENTIFIED BY '$A95_WR_WG_PW' REQUIRE SSL;
CREATE USER 'a95_writer_v2'@'172.31.95.%' IDENTIFIED BY '$A95_WR_V2_PW' REQUIRE SSL;
CREATE USER 'paylist_notify_wg'@'172.31.95.%' IDENTIFIED BY '$A95_NOTIFY_WG_PW' REQUIRE SSL;
CREATE USER 'qris_notify_v2'@'172.31.95.%' IDENTIFIED BY '$A95_NOTIFY_V2_PW' REQUIRE SSL;
CREATE USER 'a95_web_wg'@'172.31.95.%' IDENTIFIED BY '$A95_WEB_WG_PW' REQUIRE SSL;
CREATE USER 'a95_web_v2'@'172.31.95.%' IDENTIFIED BY '$A95_WEB_V2_PW' REQUIRE SSL;
GRANT SELECT,INSERT,UPDATE ON a95_wg_iso.paylist_log TO 'a95_writer_wg'@'172.31.95.%';
GRANT SELECT,INSERT,UPDATE ON a95_v2_iso.qris_notif_log TO 'a95_writer_v2'@'172.31.95.%';
GRANT SELECT,INSERT ON a95_wg_iso.paylist_log TO 'paylist_notify_wg'@'172.31.95.%';
GRANT UPDATE (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,
  payload_json,match_status,apply_note,matched_id_payment,matched_id_pelanggan,
  applied_at,spent_of_log_id,receipt_ref,rematch_count,last_rematch_at,rematched_by)
  ON a95_wg_iso.paylist_log TO 'paylist_notify_wg'@'172.31.95.%';
GRANT SELECT,INSERT ON a95_v2_iso.qris_notif_log TO 'qris_notify_v2'@'172.31.95.%';
GRANT UPDATE (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,
  payload_json,match_status,apply_note,matched_id_proforma,matched_id_pelanggan,
  applied_at,spent_of_log_id,receipt_ref,rematch_count,last_rematch_at,rematched_by)
  ON a95_v2_iso.qris_notif_log TO 'qris_notify_v2'@'172.31.95.%';
GRANT SELECT,INSERT,UPDATE ON a95_wg_iso.paylist_log TO 'a95_web_wg'@'172.31.95.%';
GRANT SELECT,INSERT,UPDATE ON a95_v2_iso.qris_notif_log TO 'a95_web_v2'@'172.31.95.%';
FLUSH PRIVILEGES;
SQL
chmod 600 "$BASE/gen/setup.sql"
docker exec -i -e MYSQL_PWD="$A95_ROOT_PW" a95m-db \
  mariadb -h127.0.0.1 -uroot < "$BASE/gen/setup.sql" || exit 2
ck "skema dua dialek collation terpin + principal audit94 terpasang" $?
sed -e 's/<schema>/a95_wg_iso/g' -e 's/<log>/paylist_log/g' \
  -e 's/<matched_id>/matched_id_payment/g' \
  -e 's/<writer_user>/a95_writer_wg/g' "$BASE/marker_guard_trigger-audit94.sql" \
  | docker exec -i -e MYSQL_PWD="$A95_ROOT_PW" a95m-db mariadb -h127.0.0.1 -uroot || exit 2
sed -e 's/<schema>/a95_v2_iso/g' -e 's/<log>/qris_notif_log/g' \
  -e 's/<matched_id>/matched_id_proforma/g' \
  -e 's/<writer_user>/a95_writer_v2/g' "$BASE/marker_guard_trigger-audit94.sql" \
  | docker exec -i -e MYSQL_PWD="$A95_ROOT_PW" a95m-db mariadb -h127.0.0.1 -uroot || exit 2
ck "trigger audit94 baseline terpasang untuk repro byte" $?

python3 "$BASE/marker-iso-harness.py" > "$BASE/gen/harness.log" 2>&1
RC=$?
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a95m-db -q | wc -l)
LEFTN=$(docker network ls --filter name=a95m-net -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT95-C marker PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL rc=$RC) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] && [ "$RC" = "0" ] || exit 1
exit 0
