#!/bin/bash
# Audit88 runner — laptopgrt2 saja, staging terisolasi.
# Model executor-host-only: 2 host aplikasi (container FS
# terpisah, tanpa volume bersama) + 2 host DB MariaDB TLS
# terpisah. Hanya executor (warganet) memegang config/
# journal/lock/CA/kredensial RO+writer kedua billing.
# Produksi tidak disentuh. Secret digenerate acak di host,
# tidak dicetak, berkas secret dihapus saat cleanup.
# Prasyarat /root/audit88-work/{final/,audit88-harness.php,
# audit88-gen-config.py}
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit88-work
for f in audit88-harness.php audit88-gen-config.py; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$BASE/final/paylist" ] || { echo "GAGAL final"; exit 2; }
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A88_RO_WG_PW=$(pw) A88_WR_WG_PW=$(pw) A88_RO_V2_PW=$(pw) A88_WR_V2_PW=$(pw)
PRIM_WG_PW=$(pw); PRIM_V2_PW=$(pw)
cleanup() {
  docker rm -f a88x-exec a88x-nonexec a88x-db-wg a88x-db-v2 >/dev/null 2>&1
  docker network rm a88x-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen"
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.22.0.0/16 a88x-net >/dev/null || exit 2
echo "network iso a88x-net 172.22.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"
chmod 700 "$BASE/gen"
echo "AUDIT88 mulai waktu=$(date -Is) host=$(hostname)"
# --- CA + sertifikat server per host DB ---
mk_tls() { # dir ip cn
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=AUDIT88 CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls "$BASE/tls/wg" 172.22.0.98 a88-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.22.0.99 a88-db-v2 || exit 2
for h in wg v2; do
  echo "TLS $h ca_fp=$(openssl x509 -in "$BASE/tls/$h/ca.pem" -noout -fingerprint -sha256 | cut -d= -f2)"
  echo "TLS $h server_san=$(openssl x509 -in "$BASE/tls/$h/server-cert.pem" -noout -ext subjectAltName 2>/dev/null | tail -1 | tr -d ' ')"
done
# --- container DB iso terpisah per billing ---
start_db() { # name ip hostname serverid tlsdir rootpw
  docker run -d --name "$1" --network a88x-net --ip "$2" --hostname "$3" \
    --memory=384m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    mariadb:10.11.14 --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=30 >/dev/null
}
start_db a88x-db-wg 172.22.0.98 a88-db-wg 8801 "$BASE/tls/wg" "$ROOT_WG_PW" || exit 2
start_db a88x-db-v2 172.22.0.99 a88-db-v2 8802 "$BASE/tls/v2" "$ROOT_V2_PW" || exit 2
wait_db() { # container rootpw
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
wait_db a88x-db-wg "$ROOT_WG_PW"; ck "DB wg iso hidup 172.22.0.98" $?
wait_db a88x-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso hidup 172.22.0.99" $?
DDL="CREATE TABLE paylist_log (id BIGINT PRIMARY KEY, amount BIGINT NULL,
  match_status VARCHAR(32) NULL, matched_id_payment BIGINT NULL,
  matched_id_pelanggan VARCHAR(64) NULL, applied_at DATETIME NULL,
  spent_of_log_id BIGINT NULL, apply_note TEXT NULL,
  dedupe_key VARCHAR(191) NULL, payload_json TEXT NULL);
CREATE TABLE paylist_manual_operations (id BIGINT PRIMARY KEY AUTO_INCREMENT, result_json TEXT NULL);
CREATE TABLE paylist_evidence_bindings (log_id BIGINT, evidence_key VARCHAR(191));
CREATE TABLE paylist_manual_releases (log_id BIGINT, evidence_key VARCHAR(191));
CREATE TABLE paylist_receipt_claims (log_id BIGINT, receipt_ref VARCHAR(191));
CREATE TABLE paylist_evidence_watch (log_id BIGINT, digits VARCHAR(64));
CREATE TABLE payment (id BIGINT PRIMARY KEY, id_pelanggan VARCHAR(64), status VARCHAR(32));
INSERT INTO paylist_log (id, amount, dedupe_key) VALUES
  (918,NULL,'A88-SEED-918'),(919,NULL,'A88-SEED-919'),(920,NULL,'A88-SEED-920');"
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a88x-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a88_wg_iso; USE a88_wg_iso; $DDL
  INSERT INTO paylist_log (id, amount, match_status, dedupe_key)
    VALUES (5001, 151059, 'ambiguous', 'A88-ORIGIN-1');
  CREATE USER 'a88_ro_wg'@'172.%' IDENTIFIED BY '$A88_RO_WG_PW' REQUIRE SSL;
  GRANT SELECT ON a88_wg_iso.* TO 'a88_ro_wg'@'172.%';
  CREATE USER 'a88_writer_wg'@'172.%' IDENTIFIED BY '$A88_WR_WG_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a88_wg_iso.* TO 'a88_writer_wg'@'172.%';
  CREATE USER 'a88_primary_wg'@'172.%' IDENTIFIED BY '$PRIM_WG_PW';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a88_wg_iso.* TO 'a88_primary_wg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a88x-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a88_v2_iso; USE a88_v2_iso; $DDL
  INSERT INTO paylist_log (id, amount, match_status, dedupe_key)
    VALUES (5002, 151059, 'ambiguous', 'A88-DEST-1');
  INSERT INTO payment (id, id_pelanggan, status) VALUES (7001, 'A88-CUST', 'UNPAID');
  CREATE USER 'a88_ro_v2'@'172.%' IDENTIFIED BY '$A88_RO_V2_PW' REQUIRE SSL;
  GRANT SELECT ON a88_v2_iso.* TO 'a88_ro_v2'@'172.%';
  CREATE USER 'a88_writer_v2'@'172.%' IDENTIFIED BY '$A88_WR_V2_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a88_v2_iso.* TO 'a88_writer_v2'@'172.%';
  CREATE USER 'a88_primary_v2'@'172.%' IDENTIFIED BY '$PRIM_V2_PW';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a88_v2_iso.* TO 'a88_primary_v2'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
echo "GRANT wg:"; docker exec -e MYSQL_PWD="$ROOT_WG_PW" a88x-db-wg mariadb -h127.0.0.1 -uroot -N -e \
  "SHOW GRANTS FOR 'a88_ro_wg'@'172.%'; SHOW GRANTS FOR 'a88_writer_wg'@'172.%';" | sed -E "s/IDENTIFIED BY PASSWORD '[^']*'/IDENTIFIED BY PASSWORD 'REDACTED'/g"
echo "GRANT v2:"; docker exec -e MYSQL_PWD="$ROOT_V2_PW" a88x-db-v2 mariadb -h127.0.0.1 -uroot -N -e \
  "SHOW GRANTS FOR 'a88_ro_v2'@'172.%'; SHOW GRANTS FOR 'a88_writer_v2'@'172.%';" | sed -E "s/IDENTIFIED BY PASSWORD '[^']*'/IDENTIFIED BY PASSWORD 'REDACTED'/g"
# --- host aplikasi iso: FS terpisah, tanpa volume bersama ---
docker run -d --name a88x-exec --network a88x-net --ip 172.22.0.100 \
  --hostname a88x-exec --memory=160m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a88x-nonexec --network a88x-net --ip 172.22.0.101 \
  --hostname a88x-nonexec --memory=160m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a88x-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a88x-nonexec --format '{{json .Mounts}}')"
setup_app() { # container dbhost dbuser dbpw dbname
  docker exec "$1" mkdir -p /srv/a88/html /srv/a88/harness /srv/a88/authority || return 1
  docker cp "$BASE/final/." "$1:/srv/a88/html/" || return 1
  docker cp "$BASE/audit88-harness.php" "$1:/srv/a88/harness/audit88-harness.php" || return 1
  cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
define('DB_HOST', '$2');
define('DB_USERNAME', '$3');
define('DB_PASSWORD', '$4');
define('DB_NAME', '$5');
\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
  chmod 600 "$BASE/gen/db_config.php"
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a88/html/db_config.php" || return 1
  rm -f "$BASE/gen/db_config.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a88 /srv/a88/authority /srv/a88/html/db_config.php
    chmod 0750 /srv/a88 /srv/a88/authority
    chmod 0640 /srv/a88/html/db_config.php
    find /srv/a88/html -type d -exec chmod 0755 {} +
    find /srv/a88/html -type f -exec chmod 0644 {} +
    chown 1000:1005 /srv/a88/html/db_config.php; chmod 0640 /srv/a88/html/db_config.php
    chmod 0755 /srv/a88/harness
    chmod 0644 /srv/a88/harness/audit88-harness.php
    php -l /srv/a88/harness/audit88-harness.php >/dev/null
    php -l /srv/a88/html/paylist/release_authority.php >/dev/null'
}
setup_app a88x-exec 172.22.0.98 a88_primary_wg "$PRIM_WG_PW" a88_wg_iso
ck "setup host executor (tree audit87 + db_config 0640 grup)" $?
setup_app a88x-nonexec 172.22.0.99 a88_primary_v2 "$PRIM_V2_PW" a88_v2_iso
ck "setup host non-executor (tanpa config/journal/lock/CA)" $?
H() { docker exec "$1" setpriv --reuid="$2" --regid=1005 --clear-groups \
        php /srv/a88/harness/audit88-harness.php "${@:3}"; }
# --- provisi executor pola Fase 1 ---
docker cp "$BASE/tls/wg/ca.pem" a88x-exec:/srv/a88/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a88x-exec:/srv/a88/authority/ca-v2.pem || exit 2
docker exec a88x-exec sh -c 'chown 1000:1005 /srv/a88/authority/ca-wg.pem /srv/a88/authority/ca-v2.pem
  chmod 0644 /srv/a88/authority/ca-wg.pem /srv/a88/authority/ca-v2.pem' || exit 2
python3 "$BASE/audit88-gen-config.py" "$BASE/gen/config.json" 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a88x-exec:/srv/a88/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a88x-exec sh -c 'chown 1000:1005 /srv/a88/paylist-release-authority.json
  chmod 0640 /srv/a88/paylist-release-authority.json' || exit 2
OUT=$(H a88x-exec 1000 init Izzudin); echo "init: $OUT"
has "$OUT" '"ok":true'; ck "journal genesis init operator uid1000 (release_enabled=false)" $?
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/audit88-gen-config.py" "$BASE/gen/config.json" 1 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a88x-exec:/srv/a88/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a88x-exec sh -c 'chown 1000:1005 /srv/a88/paylist-release-authority.json
  chmod 0640 /srv/a88/paylist-release-authority.json' || exit 2
echo "stat provisi executor (mode uid gid path):"
docker exec a88x-exec stat -c '%a %u %g %n' /srv/a88 /srv/a88/authority \
  /srv/a88/paylist-release-authority.json /srv/a88/authority/release.lock \
  /srv/a88/authority/cross-audit.jsonl /srv/a88/authority/ca-wg.pem \
  /srv/a88/authority/ca-v2.pem /srv/a88/html/db_config.php
OUT=$(H a88x-exec 1000 probe-config); echo "probe operator: $OUT"
has "$OUT" '"ok":true' && has "$OUT" '"journal_ok":true'
ck "config+journal valid operator uid1000" $?
OUT=$(H a88x-exec 1001 probe-config); echo "probe backup: $OUT"
has "$OUT" '"ok":true'; ck "config+journal terbaca backup uid1001 via grup 1005" $?
docker exec a88x-exec setpriv --reuid=1002 --regid=1002 --clear-groups \
  sh -c 'cat /srv/a88/paylist-release-authority.json' >/dev/null 2>&1
[ $? -ne 0 ]; ck "uid luar 1002 tidak bisa membaca config" $?
docker exec a88x-exec setpriv --reuid=1002 --regid=1002 --clear-groups \
  sh -c 'cat /srv/a88/authority/cross-audit.jsonl /srv/a88/html/db_config.php' >/dev/null 2>&1
[ $? -ne 0 ]; ck "uid luar 1002 tidak bisa membaca journal/db_config" $?
OUT=$(docker exec a88x-exec setpriv --reuid=1002 --regid=1002 --clear-groups php /srv/a88/harness/audit88-harness.php probe-config 2>&1); echo "probe uid luar: $OUT"
printf '%s' "$OUT" | grep -qE '"ok":false|Permission denied|Could not open input file'; ck "probe-config uid luar fail-closed (harness/config tidak terbaca)" $?
# route inventory executor tanpa secret
docker exec a88x-exec setpriv --reuid=1000 --regid=1005 --clear-groups \
  php /srv/a88/html/paylist/route_inventory.php --label=a88x-executor \
  > "$BASE/gen/route.json" 2>/dev/null
has "$(cat "$BASE/gen/route.json")" '"executor_billing":"warganet"' && \
has "$(cat "$BASE/gen/route.json")" '"actual_route_proven":false'
ck "route_inventory executor: executor warganet, rute aktual UNKNOWN jujur" $?
LEAK=0
for s in "$A88_RO_WG_PW" "$A88_WR_WG_PW" "$A88_RO_V2_PW" "$A88_WR_V2_PW" "$PRIM_WG_PW"; do
  grep -q "$s" "$BASE/gen/route.json" && LEAK=1
done
rm -f "$BASE/gen/route.json"
[ "$LEAK" = "0" ]; ck "route_inventory tanpa secret" $?
# --- non-executor tanpa provisi: fail-closed ---
OUT=$(H a88x-nonexec 1000 probe-config); echo "nonexec probe: $OUT"
has "$OUT" '"ok":false'; ck "non-executor tanpa config fail-closed" $?
OUT=$(H a88x-nonexec 1000 run-nonexec 1); echo "nonexec run: $OUT"
has "$OUT" '"inner_called":false' && has "$OUT" 'BLOCK_DISABLED'
ck "release dari host non-executor BLOCK_DISABLED inner tidak jalan" $?
# --- koneksi RO/writer antar-host TLS ---
for spec in "warganet ro" "warganet writer" "v2new ro" "v2new writer"; do
  OUT=$(H a88x-exec 1000 conn $spec); echo "conn $spec: $OUT"
  has "$OUT" '"ok":true' && has "$OUT" '"cipher":"[A-Z]'
  ck "koneksi $spec TLS terverifikasi + pin + grant scoped" $?
  case "$spec" in
    *ro) has "$OUT" '"ro_write_blocked":true'; ck "RO $spec menolak INSERT" $? ;;
    *writer) has "$OUT" '"writer_dml_ok":true' && has "$OUT" '"writer_ddl_blocked":true'
      ck "writer $spec DML ok, DDL ditolak" $? ;;
  esac
done
for spec in "warganet ro" "v2new writer"; do
  OUT=$(H a88x-exec 1000 plain-connect $spec); echo "plain $spec: $OUT"
  has "$OUT" '"connected":false'; ck "koneksi plain tanpa TLS $spec ditolak REQUIRE SSL" $?
  OUT=$(H a88x-exec 1000 cross-connect $spec); echo "cross $spec: $OUT"
  has "$OUT" '"connected":false'; ck "kredensial $spec ke host DB billing lain ditolak" $?
done
# --- negatif config/conn/journal ---
OUT=$(H a88x-exec 1000 negatives); echo "negatives: $OUT"
NB=$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(sum(1 for c in d["cases"] if c["blocked"]), len(d["cases"]), d["restored_ok"])')
echo "negatives blocked/total/restored: $NB"
[ "$NB" = "15 15 True" ]; ck "15 mutasi config/CA/grant/uid/grup/pin/identitas semua BLOCK + config pulih" $?
# --- lock contention antar-proses/uid di host executor ---
docker exec a88x-exec setpriv --reuid=1000 --regid=1005 --clear-groups \
  php /srv/a88/harness/audit88-harness.php lock-hold 3.5 > "$BASE/gen/holder.log" 2>&1 &
HPID=$!
for i in $(seq 1 50); do grep -q LOCK_HELD "$BASE/gen/holder.log" 2>/dev/null && break; sleep 0.1; done
OUT=$(H a88x-exec 1001 lock-try); echo "lock waiter timeout: $OUT"
has "$OUT" '"ok":false' && has "$OUT" 'sibuk melewati timeout'
ck "lock contention: backup menunggu lalu BLOCK timeout fail-closed" $?
wait $HPID; echo "holder: $(cat "$BASE/gen/holder.log")"
docker exec a88x-exec setpriv --reuid=1001 --regid=1005 --clear-groups \
  php /srv/a88/harness/audit88-harness.php lock-hold 1.2 > "$BASE/gen/holder.log" 2>&1 &
HPID=$!
for i in $(seq 1 50); do grep -q LOCK_HELD "$BASE/gen/holder.log" 2>/dev/null && break; sleep 0.1; done
OUT=$(H a88x-exec 1000 append-probe contention); echo "lock waiter sukses: $OUT"
WAITMS=$(printf '%s' "$OUT" | python3 -c 'import json,sys; print(json.load(sys.stdin).get("wait_ms") or 0)')
has "$OUT" '"ok":true' && has "$OUT" '"appended":true' && [ "$WAITMS" -ge 700 ]
ck "lock contention: operator menunggu ${WAITMS}ms lalu append journal di bawah lock" $?
wait $HPID
# append konkuren 6 proses bergantian uid
PIDS=""
for i in 1 2 3 4 5 6; do
  U=1000; [ $((i % 2)) = 0 ] && U=1001
  H a88x-exec $U append-probe "conc-$i" > "$BASE/gen/conc-$i.log" 2>&1 &
  PIDS="$PIDS $!"
done
for p in $PIDS; do wait $p; done
NOK=$(grep -l '"appended":true' "$BASE"/gen/conc-*.log | wc -l)
echo "append konkuren ok=$NOK/6"; cat "$BASE"/gen/conc-*.log
[ "$NOK" = "6" ]; ck "6 append journal konkuren uid bergantian terserialisasi lock" $?
OUT=$(H a88x-exec 1001 journal-seq); echo "journal: $OUT"
has "$OUT" '"ok":true'; ck "rantai hash journal utuh sesudah contention (backup baca)" $?
# --- lock antar-host TIDAK bersama (batas model, bukti negatif) ---
docker exec a88x-exec setpriv --reuid=1000 --regid=1005 --clear-groups \
  php /srv/a88/harness/audit88-harness.php lock-hold 2.5 > "$BASE/gen/holder.log" 2>&1 &
HPID=$!
for i in $(seq 1 50); do grep -q LOCK_HELD "$BASE/gen/holder.log" 2>/dev/null && break; sleep 0.1; done
T0=$(date +%s%3N)
docker exec a88x-nonexec sh -c 'flock -n /tmp/a88-local.lock -c true'; RC=$?
T1=$(date +%s%3N)
echo "flock lokal nonexec saat lock executor dipegang: rc=$RC durasi=$((T1-T0))ms"
[ "$RC" = "0" ]; ck "BUKTI NEGATIF: flock host lain tidak contend (shared lock antar-host TIDAK ada)" $?
wait $HPID
# salinan config saja ke non-executor
docker cp a88x-exec:/srv/a88/paylist-release-authority.json "$BASE/gen/copy.json" || exit 2
chmod 600 "$BASE/gen/copy.json"
docker cp "$BASE/gen/copy.json" a88x-nonexec:/srv/a88/paylist-release-authority.json || exit 2
docker exec a88x-nonexec sh -c 'chown 1000:1005 /srv/a88/paylist-release-authority.json; chmod 0640 /srv/a88/paylist-release-authority.json'
OUT=$(H a88x-nonexec 1000 probe-config); echo "nonexec config-saja: $OUT"
has "$OUT" '"ok":false'; ck "salinan config saja di non-executor BLOCK (journal/lock/CA absen)" $?
# salinan penuh config+journal+lock+CA ke non-executor
for f in authority/release.lock authority/cross-audit.jsonl authority/ca-wg.pem authority/ca-v2.pem; do
  docker cp "a88x-exec:/srv/a88/$f" "$BASE/gen/copy.bin" || exit 2
  chmod 600 "$BASE/gen/copy.bin"
  docker cp "$BASE/gen/copy.bin" "a88x-nonexec:/srv/a88/$f" || exit 2
done
rm -f "$BASE/gen/copy.json" "$BASE/gen/copy.bin"
docker exec a88x-nonexec sh -c 'chown 1000:1005 /srv/a88/authority/release.lock /srv/a88/authority/cross-audit.jsonl /srv/a88/authority/ca-wg.pem /srv/a88/authority/ca-v2.pem
  chmod 0660 /srv/a88/authority/release.lock /srv/a88/authority/cross-audit.jsonl
  chmod 0644 /srv/a88/authority/ca-wg.pem /srv/a88/authority/ca-v2.pem
  stat -c "%a %u %g %D %i %n" /srv/a88/authority/release.lock /srv/a88/authority/cross-audit.jsonl'
docker exec a88x-exec stat -c '%a %u %g %D %i %n' /srv/a88/authority/release.lock /srv/a88/authority/cross-audit.jsonl
OUT=$(H a88x-nonexec 1000 run-nonexec 1); echo "nonexec salinan-penuh run: $OUT"
has "$OUT" '"inner_called":false'
ck "salinan provisi penuh di non-executor tetap BLOCK (identitas/non-executor), inner tidak jalan" $?
docker exec a88x-nonexec rm -f /srv/a88/paylist-release-authority.json \
  /srv/a88/authority/release.lock /srv/a88/authority/cross-audit.jsonl \
  /srv/a88/authority/ca-wg.pem /srv/a88/authority/ca-v2.pem
OUT=$(H a88x-nonexec 1000 probe-config)
has "$OUT" '"ok":false'; ck "non-executor kembali tanpa provisi sesudah salinan dihapus" $?
# --- release executor -> tujuan v2 antar-host ---
OUT=$(H a88x-exec 1000 run-release 1); echo "run-release wg->v2: $OUT"
has "$OUT" '"ok":true' && has "$OUT" '"applied":true' && has "$OUT" '"inner_called":true'
ck "executor warganet release tujuan v2new antar-host via writer TLS tepat sekali" $?
V2APPLIED=$(docker exec -e MYSQL_PWD="$ROOT_V2_PW" a88x-db-v2 mariadb -h127.0.0.1 -uroot -N -e \
  "SELECT COUNT(*) FROM a88_v2_iso.paylist_log WHERE id=5002 AND applied_at IS NOT NULL;")
WGPENDING=$(docker exec -e MYSQL_PWD="$ROOT_WG_PW" a88x-db-wg mariadb -h127.0.0.1 -uroot -N -e \
  "SELECT COUNT(*) FROM a88_wg_iso.paylist_log WHERE id=5001 AND apply_note LIKE 'audit87 origin-pending:%';")
echo "v2 applied=$V2APPLIED wg origin_pending=$WGPENDING"
[ "$V2APPLIED" = "1" ] && [ "$WGPENDING" = "1" ]
ck "efek DB: log v2 applied 1, origin wg pending ingress-visible 1" $?
# --- DB tujuan mati: fail-closed, journal tidak bergerak ---
SEQ1=$(H a88x-exec 1000 journal-seq | python3 -c 'import json,sys; print(json.load(sys.stdin)["records"])')
docker stop a88x-db-v2 >/dev/null
OUT=$(H a88x-exec 1000 conn v2new ro); echo "conn v2 saat DB mati: $OUT"
has "$OUT" '"ok":false'; ck "DB v2 mati: koneksi RO BLOCK fail-closed" $?
OUT=$(H a88x-exec 1000 run-release 2); echo "run-release saat DB v2 mati: $OUT"
has "$OUT" '"inner_called":false' && has "$OUT" '"ok":false'
ck "DB v2 mati: release BLOCK sebelum settlement, inner tidak jalan" $?
SEQ2=$(H a88x-exec 1000 journal-seq | python3 -c 'import json,sys; print(json.load(sys.stdin)["records"])')
echo "journal records sebelum=$SEQ1 sesudah=$SEQ2"
[ "$SEQ1" = "$SEQ2" ]; ck "journal tidak bergerak saat release BLOCK DB mati" $?
docker start a88x-db-v2 >/dev/null
wait_db a88x-db-v2 "$ROOT_V2_PW"; ck "DB v2 hidup lagi" $?
OUT=$(H a88x-exec 1000 conn v2new ro); echo "conn v2 pulih: $OUT"
has "$OUT" '"ok":true'; ck "koneksi RO v2 pulih sesudah DB hidup lagi" $?
# --- berkas hilang/mode longgar fail-closed ---
docker exec a88x-exec mv /srv/a88/authority/cross-audit.jsonl /srv/a88/authority/cross-audit.jsonl.bak88
OUT=$(H a88x-exec 1000 probe-config); echo "journal hilang: $OUT"
has "$OUT" '"ok":false'; ck "journal hilang BLOCK, tidak dibuat ulang" $?
docker exec a88x-exec mv /srv/a88/authority/cross-audit.jsonl.bak88 /srv/a88/authority/cross-audit.jsonl
docker exec a88x-exec mv /srv/a88/authority/release.lock /srv/a88/authority/release.lock.bak88
OUT=$(H a88x-exec 1000 probe-config); echo "lock hilang: $OUT"
has "$OUT" '"ok":false'; ck "lockfile hilang BLOCK, tidak dibuat ulang" $?
docker exec a88x-exec mv /srv/a88/authority/release.lock.bak88 /srv/a88/authority/release.lock
docker exec a88x-exec chmod 0666 /srv/a88/paylist-release-authority.json
OUT=$(H a88x-exec 1000 probe-config); echo "config 0666: $OUT"
has "$OUT" '"ok":false'; ck "config mode 0666 BLOCK" $?
docker exec a88x-exec chmod 0640 /srv/a88/paylist-release-authority.json
OUT=$(H a88x-exec 1000 probe-config); echo "probe akhir: $OUT"
has "$OUT" '"ok":true'; ck "provisi pulih persis sesudah negatif berkas" $?
# --- invarian seed ---
for spec in "a88x-db-wg $ROOT_WG_PW a88_wg_iso" "a88x-db-v2 $ROOT_V2_PW a88_v2_iso"; do
  set -- $spec
  N=$(docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e \
    "SELECT COUNT(*) FROM $3.paylist_log WHERE id IN (918,919,920) AND applied_at IS NULL;")
  echo "seed 918-920 $3 utuh=$N"
  [ "$N" = "3" ]; ck "918/919/920 lestari $3" $?
done
OUT=$(H a88x-exec 1000 journal-seq); echo "journal akhir: $OUT"
# --- cleanup terverifikasi ---
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a88x-exec --filter name=a88x-nonexec \
  --filter name=a88x-db-wg --filter name=a88x-db-v2 -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
LEFTN=$(docker network ls --filter name=a88x-net -q | wc -l)
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]; ck "cleanup container+secret iso terverifikasi" $?
echo "AUDIT88 PASS=$PASS FAIL=$FAIL waktu=$(date -Is)"
[ "$FAIL" = "0" ] || exit 1
exit 0
