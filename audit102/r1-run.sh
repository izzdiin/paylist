#!/bin/bash
# Audit102-R1 iso laptopgrt2 saja. Container unik
# audit102r1-*, network audit102r1-net, work di home
# (/root/audit102r1-work, bukan /tmp tmpfs). Skema sintetis
# minimal, tanpa dump staging/produksi, release OFF di
# luar iso, tanpa merge/deploy/pilot/live. Fase:
# repro (kode+view audit101) -> final (kode+delta R1)
# -> ekuivalensi fungsi MariaDB 10.5.28. Secret acak per
# run, tidak dicetak, dibuang cleanup.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit102r1-work
cd "$BASE" || exit 2
for f in harness.php schema-iso.sql candidate/principal-delta.sql \
         old/principal-delta.sql candidate/paylist/paylist_match.php \
         old/paylist/paylist_match.php candidate/paylist/notify.php \
         candidate/paylist/first_delivery_guard.php \
         candidate/paylist/c2_fence.php \
         candidate/paylist/disburse_guard.php \
         candidate/kode_unik_alloc.php; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
echo "AUDIT102-R1 mulai waktu=$(date -Is) host=$(hostname)"
echo "sha256 berkas kandidat:"
sha256sum candidate/paylist/paylist_match.php old/paylist/paylist_match.php \
  candidate/principal-delta.sql old/principal-delta.sql harness.php \
  schema-iso.sql candidate/paylist/notify.php \
  candidate/paylist/first_delivery_guard.php \
  candidate/paylist/c2_fence.php candidate/paylist/disburse_guard.php \
  candidate/kode_unik_alloc.php
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
pw() { openssl rand -hex 18; }
ROOT_PW=$(pw); ADMIN_PW=$(pw); WRITER_PW=$(pw); NOTIFY_PW=$(pw)
NOTIFY_SECRET=$(pw)
cleanup() {
  docker rm -f audit102r1-web audit102r1-db audit102r1-db105 >/dev/null 2>&1
  docker network rm audit102r1-net >/dev/null 2>&1
  rm -rf "$BASE/gen"
  true
}
trap cleanup EXIT
cleanup
mkdir -p "$BASE/gen"; chmod 700 "$BASE/gen"
docker network create --subnet 172.35.0.0/16 audit102r1-net >/dev/null || exit 2
echo "network iso audit102r1-net 172.35.0.0/16 dibuat"
docker run -d --name audit102r1-db --network audit102r1-net \
  --ip 172.35.0.98 --hostname audit102r1-db --memory=320m \
  -e MARIADB_ROOT_PASSWORD="$ROOT_PW" mariadb:10.11.14 \
  --default-time-zone='+07:00' --skip-name-resolve \
  --innodb-buffer-pool-size=32M --performance-schema=OFF \
  --max-connections=40 >/dev/null || exit 2
for i in $(seq 1 240); do
  docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db \
    mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && break
  sleep 1
done
docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db \
  mariadb -h127.0.0.1 -uroot -N -e "SELECT VERSION()" \
  || { docker logs --tail 40 audit102r1-db; exit 2; }
ck "DB iso MariaDB 10.11 hidup" $?

setup_schema() { # $1 = delta file (old|new)
  docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db \
    mariadb -h127.0.0.1 -uroot -e "
    DROP DATABASE IF EXISTS a102r1_iso;
    CREATE DATABASE a102r1_iso CHARACTER SET utf8mb4;
    CREATE USER IF NOT EXISTS 'a102r1_admin'@'172.%' IDENTIFIED BY '$ADMIN_PW';
    CREATE USER IF NOT EXISTS 'a102r1_writer'@'172.%' IDENTIFIED BY '$WRITER_PW';
    CREATE USER IF NOT EXISTS 'paylist_notify_wg'@'172.%' IDENTIFIED BY '$NOTIFY_PW';
    GRANT ALL PRIVILEGES ON a102r1_iso.* TO 'a102r1_admin'@'172.%';
    GRANT SELECT,INSERT,UPDATE,DELETE ON a102r1_iso.* TO 'a102r1_writer'@'172.%';
    FLUSH PRIVILEGES;" || return 1
  docker exec -i -e MYSQL_PWD="$ROOT_PW" audit102r1-db \
    mariadb -h127.0.0.1 -uroot a102r1_iso < "$BASE/schema-iso.sql" || return 1
  # Grant minimal principal notify jalur duplikat +
  # SELECT releases pra-delta (delta mencabutnya, seperti
  # audit94 -> audit101). Tanpa ops/bindings/watch mentah.
  docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db \
    mariadb -h127.0.0.1 -uroot -e "
    GRANT SELECT (id, secret_hash) ON a102r1_iso.paylist_config TO 'paylist_notify_wg'@'172.%';
    GRANT SELECT, INSERT ON a102r1_iso.paylist_log TO 'paylist_notify_wg'@'172.%';
    GRANT UPDATE (id, device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, payload_json, match_status, apply_note, matched_id_payment, matched_id_pelanggan, applied_at, spent_of_log_id, receipt_ref, rematch_count, last_rematch_at, rematched_by) ON a102r1_iso.paylist_log TO 'paylist_notify_wg'@'172.%';
    GRANT SELECT ON a102r1_iso.payment TO 'paylist_notify_wg'@'172.%';
    GRANT SELECT ON a102r1_iso.pemasukan TO 'paylist_notify_wg'@'172.%';
    GRANT SELECT ON a102r1_iso.pemasukan_hotspot TO 'paylist_notify_wg'@'172.%';
    GRANT SELECT ON a102r1_iso.paylist_manual_releases TO 'paylist_notify_wg'@'172.%';
    FLUSH PRIVILEGES;" || return 1
  sed -n '/=== Warganet ===/,/=== v2New ===/p' "$1" \
    | sed -e "s/<schema_wg>/a102r1_iso/g" -e "s/<host>/172.%/g" \
          -e "s/<writer_wg>/a102r1_writer/g" -e "s/<writer_host>/172.%/g" \
    | docker exec -i -e MYSQL_PWD="$ROOT_PW" audit102r1-db \
        mariadb -h127.0.0.1 -uroot || return 1
  # Berkas recreate view tuple untuk uji view-absen harness
  # (pernyataan view persis dari delta yang terpasang).
  python3 - "$1" "$BASE/gen/view-recreate.sql" <<'PYEOF'
import re, sys
t = open(sys.argv[1]).read()
t = (t.replace('<schema_wg>', 'a102r1_iso')
      .replace('<writer_wg>', 'a102r1_writer')
      .replace('<writer_host>', '172.%'))
m = re.search(r"CREATE OR REPLACE\s+DEFINER='a102r1_writer'@'172\.%' SQL SECURITY DEFINER\s+VIEW `a102r1_iso`\.paylist_notify_tuple_status AS.*?FROM `a102r1_iso`\.paylist_manual_operations;",
              t, re.S)
assert m, 'view tuple tidak ditemukan di delta'
open(sys.argv[2], 'w').write(m.group(0) + "\n")
PYEOF
}

docker run -d --name audit102r1-web --network audit102r1-net \
  --ip 172.35.0.100 --hostname audit102r1-web --memory=192m \
  -e TZ=Asia/Jakarta --entrypoint sleep html-v2-php8:latest \
  infinity >/dev/null || exit 2
docker exec audit102r1-web sh -c '
  mkdir -p /srv/a102r1/html/paylist /srv/a102r1/html/payment /srv/a102r1/harness /srv/a102r1/sess
  php -v | head -1'
docker cp "$BASE/candidate/paylist/notify.php" audit102r1-web:/srv/a102r1/html/paylist/notify.php
docker cp "$BASE/candidate/paylist/first_delivery_guard.php" audit102r1-web:/srv/a102r1/html/paylist/first_delivery_guard.php
docker cp "$BASE/candidate/paylist/c2_fence.php" audit102r1-web:/srv/a102r1/html/paylist/c2_fence.php
docker cp "$BASE/candidate/paylist/disburse_guard.php" audit102r1-web:/srv/a102r1/html/paylist/disburse_guard.php
docker cp "$BASE/candidate/kode_unik_alloc.php" audit102r1-web:/srv/a102r1/html/payment/kode_unik_alloc.php
docker cp "$BASE/harness.php" audit102r1-web:/srv/a102r1/harness/harness.php
cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
\$conn = new mysqli('172.35.0.98', 'paylist_notify_wg', '$NOTIFY_PW', 'a102r1_iso');
if (\$conn->connect_error) { die('db iso gagal'); }
\$conn->set_charset('utf8mb4');
PHP
chmod 600 "$BASE/gen/db_config.php"
docker cp "$BASE/gen/db_config.php" audit102r1-web:/srv/a102r1/html/db_config.php
rm -f "$BASE/gen/db_config.php"
docker exec -d -e PHP_CLI_SERVER_WORKERS=4 audit102r1-web \
  php -d session.save_path=/srv/a102r1/sess -d opcache.enable=0 \
  -S 0.0.0.0:18729 -t /srv/a102r1/html
for i in $(seq 1 50); do
  docker exec audit102r1-web sh -c \
    'php -r '\''exit(@fsockopen("127.0.0.1",18729) ? 0 : 1);'\''' && break
  sleep 0.2
done
ck "web iso hidup port 18729 db_config principal notify" $?

run_harness() { # $1 mode
  docker cp "$BASE/gen/view-recreate.sql" \
    audit102r1-web:/srv/a102r1/harness/view-recreate.sql
  docker exec \
    -e A102R1_MODE="$1" -e A102R1_DB_HOST=172.35.0.98 \
    -e A102R1_DB_NAME=a102r1_iso \
    -e A102R1_ADMIN_USER=a102r1_admin -e A102R1_ADMIN_PW="$ADMIN_PW" \
    -e A102R1_NOTIFY_USER=paylist_notify_wg \
    -e A102R1_NOTIFY_PW="$NOTIFY_PW" \
    -e A102R1_NOTIFY_SECRET="$NOTIFY_SECRET" -e A102R1_ROOT_PW="$ROOT_PW" \
    audit102r1-web php /srv/a102r1/harness/harness.php \
    > "$BASE/gen/harness-$1.log" 2>&1
  RC=$?
  cat "$BASE/gen/harness-$1.log"
  HP=$(grep -o 'harness PASS=[0-9]*' "$BASE/gen/harness-$1.log" | tail -1 | cut -d= -f2)
  HF=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness-$1.log" | tail -1 | cut -d= -f2)
  PASS=$((PASS + ${HP:-0})); FAIL=$((FAIL + ${HF:-1}))
  [ "$RC" = "0" ]
}

echo "=== FASE REPRO audit101 lama ==="
setup_schema "$BASE/old/principal-delta.sql"
ck "setup iso repro delta audit101 WG" $?
docker cp "$BASE/old/paylist/paylist_match.php" \
  audit102r1-web:/srv/a102r1/html/paylist/paylist_match.php
docker exec audit102r1-web sh -c \
  'for f in /srv/a102r1/html/paylist/*.php /srv/a102r1/harness/harness.php; do php -l "$f" >/dev/null || exit 1; done'
ck "lint PHP repro" $?
run_harness repro
ck "harness repro rc=0 (false-ACK lama tereproduksi)" $?

echo "=== FASE FINAL audit102-R1 ==="
setup_schema "$BASE/candidate/principal-delta.sql"
ck "setup iso final delta R1 WG (fungsi DEFINER+view)" $?
# Delta diterapkan ulang (idempoten provisi): grant ulang
# releases dulu agar REVOKE delta punya sasaran, seperti
# keadaan pra-delta.
docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db \
  mariadb -h127.0.0.1 -uroot -e "
  GRANT SELECT ON a102r1_iso.paylist_manual_releases TO 'paylist_notify_wg'@'172.%';" \
  && sed -n '/=== Warganet ===/,/=== v2New ===/p' \
       "$BASE/candidate/principal-delta.sql" \
     | sed -e "s/<schema_wg>/a102r1_iso/g" -e "s/<host>/172.%/g" \
           -e "s/<writer_wg>/a102r1_writer/g" -e "s/<writer_host>/172.%/g" \
     | docker exec -i -e MYSQL_PWD="$ROOT_PW" audit102r1-db \
         mariadb -h127.0.0.1 -uroot
ck "delta R1 diterapkan ulang idempoten" $?
docker cp "$BASE/candidate/paylist/paylist_match.php" \
  audit102r1-web:/srv/a102r1/html/paylist/paylist_match.php
docker exec audit102r1-web sh -c \
  'for f in /srv/a102r1/html/paylist/*.php /srv/a102r1/harness/harness.php; do php -l "$f" >/dev/null || exit 1; done'
ck "lint PHP final" $?
echo "grant principal notify final:"
docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db \
  mariadb -h127.0.0.1 -uroot -N -e \
  "SHOW GRANTS FOR 'paylist_notify_wg'@'172.%'" \
  | sed -E "s/IDENTIFIED BY PASSWORD '[^']*'/IDENTIFIED BY PASSWORD '[redacted-iso]'/" 
run_harness final
ck "harness final rc=0" $?

echo "=== FASE MariaDB 10.5.28 ekuivalensi fungsi (aktor BMP; emoji di luar BMP jadi ? di JSON 10.5 = fail-closed, bukan ACK) ==="
docker rm -f audit102r1-db >/dev/null 2>&1
docker run -d --name audit102r1-db105 --network audit102r1-net \
  --ip 172.35.0.99 --hostname audit102r1-db105 --memory=320m \
  -e MARIADB_ROOT_PASSWORD="$ROOT_PW" mariadb:10.5.28 \
  --default-time-zone='+07:00' --skip-name-resolve \
  --innodb-buffer-pool-size=32M --performance-schema=OFF \
  --max-connections=20 >/dev/null || exit 2
for i in $(seq 1 240); do
  docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db105 \
    mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && break
  sleep 1
done
docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db105 \
  mariadb -h127.0.0.1 -uroot -N -e "SELECT VERSION()"
ck "DB iso MariaDB 10.5.28 hidup" $?
docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db105 \
  mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a102r1_iso CHARACTER SET utf8mb4;
  CREATE USER 'a102r1_writer'@'172.%' IDENTIFIED BY '$WRITER_PW';
  CREATE USER 'paylist_notify_wg'@'172.%' IDENTIFIED BY '$NOTIFY_PW';
  GRANT SELECT,INSERT,UPDATE,DELETE ON a102r1_iso.* TO 'a102r1_writer'@'172.%';
  FLUSH PRIVILEGES;" \
  && docker exec -i -e MYSQL_PWD="$ROOT_PW" audit102r1-db105 \
       mariadb -h127.0.0.1 -uroot a102r1_iso < "$BASE/schema-iso.sql" \
  && docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db105 \
       mariadb -h127.0.0.1 -uroot -e "
       GRANT SELECT ON a102r1_iso.paylist_manual_releases TO 'paylist_notify_wg'@'172.%';" \
  && sed -n '/=== Warganet ===/,/=== v2New ===/p' \
       "$BASE/candidate/principal-delta.sql" \
     | sed -e "s/<schema_wg>/a102r1_iso/g" -e "s/<host>/172.%/g" \
           -e "s/<writer_wg>/a102r1_writer/g" -e "s/<writer_host>/172.%/g" \
     | docker exec -i -e MYSQL_PWD="$ROOT_PW" audit102r1-db105 \
         mariadb -h127.0.0.1 -uroot
ck "delta R1 terpasang MariaDB 10.5.28" $?
python3 - "$BASE/gen/equiv105.sql" <<'PYEOF'
import hashlib, json, sys
tuple_ = {"v":84,"log_id":700001,"payment_id":800001,
  "target":"089900000101","amount":100823,
  "actor":"Siti é \"x\" \\ /","provider":"gopay",
  "evidence_key":"bukti-105-123456",
  "evidence_sha256":hashlib.sha256("bukti-105-123456".encode()).hexdigest(),
  "paid_at":"2026-12-19 10:00:00","paid_at_tz":"Asia/Jakarta",
  "action":"manual-release","candidates":[3,800001],
  "ledger_snapshot_ids":[9001,9002]}
canon = dict(tuple_)
canon["candidates"] = sorted(set(tuple_["candidates"]))
canon["ledger_snapshot_ids"] = sorted(set(tuple_["ledger_snapshot_ids"]))
# json.dumps ensure_ascii = escape \uXXXX PHP untuk
# non-ASCII/kontrol/kutip/backslash; '/' tidak di-escape.
canon_json = json.dumps(canon, ensure_ascii=True, separators=(",",":"))
h = hashlib.sha256(canon_json.encode()).hexdigest()
doc = {"kind":"paylist-release84","tuple":tuple_,"tuple_sha256":h,
       "settlement":None,"origin_hash":""}
key = hashlib.sha256(b"a102r1-105").hexdigest()
def esc(s): return s.replace("\\","\\\\").replace("'","\\'")
sql = ("INSERT INTO paylist_manual_operations (operation_key_hash, account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount) VALUES "
       f"('{key}','warganet','Izzudin',800001,0,'bound',NULL,'{esc(json.dumps(doc, ensure_ascii=False, separators=(',',':')))}',NULL,100823);\n")
# Mutasi candidates saja, hash utuh: recomputed wajib beda.
doc2 = json.loads(json.dumps(doc)); doc2["tuple"]["candidates"]=[999999]
key2 = hashlib.sha256(b"a102r1-105-mut").hexdigest()
sql += ("INSERT INTO paylist_manual_operations (operation_key_hash, account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount) VALUES "
       f"('{key2}','warganet','Izzudin',800001,0,'bound',NULL,'{esc(json.dumps(doc2, ensure_ascii=False, separators=(',',':')))}',NULL,100823);\n")
open(sys.argv[1],"w").write(sql)
print(f"equiv105 expected={h} key={key} mutkey={key2}")
PYEOF
docker exec -i -e MYSQL_PWD="$ROOT_PW" audit102r1-db105 \
  mariadb --default-character-set=utf8mb4 -h127.0.0.1 -uroot a102r1_iso < "$BASE/gen/equiv105.sql"
ck "seed ekuivalensi 10.5" $?
OUT105=$(docker exec -e A102R1_NOTIFY_PW="$NOTIFY_PW" audit102r1-web php -r '
  $db = new mysqli("172.35.0.99", "paylist_notify_wg", getenv("A102R1_NOTIFY_PW"), "a102r1_iso");
  if ($db->connect_error) { echo "CONNECT_FAIL"; exit; }
  foreach (["=", "<>"] as $op) {
    $r = $db->query("SELECT COUNT(*) AS n FROM paylist_notify_tuple_status WHERE tuple_log_id=700001 AND tuple_sha256 $op tuple_recomputed_sha256");
    echo $r ? $r->fetch_assoc()["n"] : "ERR".$db->errno;
    echo " ";
  }' 2>&1)
echo "equiv105 hasil principal (sah=1, mutasi beda=1): $OUT105"
docker exec -e MYSQL_PWD="$ROOT_PW" audit102r1-db105 \
  mariadb --default-character-set=utf8mb4 -h127.0.0.1 -uroot -N a102r1_iso -e "
  SELECT tuple_actor, HEX(tuple_actor), tuple_sha256, tuple_recomputed_sha256 FROM paylist_notify_tuple_status WHERE tuple_log_id=700001;" 
[ "$(printf '%s' "$OUT105" | tr -d ' \n')" = "11" ]
ck "MariaDB 10.5.28 hash sah sama + mutasi candidates beda via view principal" $?

cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=audit102r1-web \
  --filter name=audit102r1-db --filter name=audit102r1-db105 -q | wc -l)
LEFTN=$(docker network ls --filter name=audit102r1-net -q | wc -l)
LEFTF=0; [ -e "$BASE/gen" ] && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas gen/secret sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
echo "AUDIT102-R1 PASS=$PASS FAIL=$FAIL waktu=$(date -Is)"
[ "$FAIL" = "0" ] || exit 1
exit 0
