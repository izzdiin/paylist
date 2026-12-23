#!/bin/bash
# Audit109-B composed smoke disposable laptopgrt2 iso saja.
# WG MariaDB 11.8.9 + deV2 MariaDB 11.4.14, schema-only
# aktual staging (74 trigger tiap billing, --no-data),
# DDL kandidat + wrapper final provision-a108 (bukan a107)
# + config final restricted + CLI operator release aktual
# WG/deV2 + duplikat ACK 200 + merchant route-hold +
# targeted unlock-verification-loss/recovery.
# Produksi/staging live TIDAK dimutasi
# (hanya dump schema --no-data --single-transaction WG +
# berkas dump deV2 yang sudah diambil read-only).
# Secret acak per run, tidak dicetak, cleanup trap.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit109b-work
CAND=/root/audit106-work/candidate
A89=/root/audit89-work/final
cd "$BASE" || exit 2
for f in dev2-schema-raw.sql trghex-dev2-staging.tsv provision-a108.py harness-a109b.php canonical-fp.sql normalize-triggers.py gen-config-a109.py unlock-loss-a109.py; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$CAND" ] && [ -d "$A89" ] || { echo "GAGAL kandidat/a89"; exit 2; }
echo "MODE=audit109b-composed mulai=$(date -Is) host=$(hostname)"
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
DEF_WG_PW=$(pw); DEF_V2_PW=$(pw)
export A106_WG_NOTIFY_PW=$(pw) A106_WG_WRITER_PW=$(pw) A106_WG_RO_PW=$(pw)
export A106_WG_WORKER_PW=$(pw) A106_WG_WEB_PW=$(pw) A106_WG_DEFINER_PW=$(pw)
export A106_V2_NOTIFY_PW=$(pw) A106_V2_WRITER_PW=$(pw) A106_V2_RO_PW=$(pw)
export A106_V2_WORKER_PW=$(pw) A106_V2_WEB_PW=$(pw) A106_V2_DEFINER_PW=$(pw)
export A109B_NOTIFY_SECRET=$(pw)
SINK_PID=""
cleanup() {
  [ -n "$SINK_PID" ] && kill "$SINK_PID" >/dev/null 2>&1
  docker rm -f a109b-db-wg a109b-db-v2 a109b-exec a109b-nonexec >/dev/null 2>&1
  docker network rm a109b-net >/dev/null 2>&1
  rm -rf "$BASE/gen" "$BASE/tls" "$BASE/wg-schema-raw.sql" \
    "$BASE/wg-schema-import.sql" "$BASE/dev2-schema-import.sql"
  true
}
trap cleanup EXIT
cleanup
mkdir -p "$BASE/gen" "$BASE/tls/wg" "$BASE/tls/v2"; chmod 700 "$BASE/gen"

# --- Pin raw kandidat ---
echo "== pin raw kandidat =="
(cd "$CAND" && sha256sum -c hashes-final.txt) > "$BASE/gen/cand-verify.log" 2>&1; RC=$?
cat "$BASE/gen/cand-verify.log"; ck "manifest kandidat 28 entri hash cocok" $RC
echo "manifest_sha256=$(sha256sum "$CAND/hashes-final.txt" | cut -d' ' -f1)"
for f in topup-ddl.sql qris-release-ddl.sql marker_guard_trigger.sql principal-delta.sql; do
  echo "raw $f sha256=$(sha256sum "$CAND/$f" | cut -d' ' -f1)"
done
echo "provision-a108.py sha256=$(sha256sum provision-a108.py | cut -d' ' -f1)"
[ "$(sha256sum provision-a108.py | cut -d' ' -f1)" = "399cb56c1002ce7b2642115fbbc20703e29b74a5e24bb52b7b34e9e056b66ca6" ]
ck "wrapper final provision-a108 persis (bukan a107)" $?
echo "gen-config-a109.py sha256=$(sha256sum gen-config-a109.py | cut -d' ' -f1)"
echo "unlock-loss-a109.py sha256=$(sha256sum unlock-loss-a109.py | cut -d' ' -f1)"
echo "harness-a109b.php sha256=$(sha256sum harness-a109b.php | cut -d' ' -f1)"

# --- Image persis ---
if docker image inspect mariadb:11.4.14 >/dev/null 2>&1; then
  echo "image mariadb:11.4.14 sudah ada lokal"
else
  echo "pull mariadb:11.4.14 (image disposable rehearsal, tersisa sesudah cleanup)"
  timeout 600 docker pull mariadb:11.4.14 > "$BASE/gen/pull.log" 2>&1; RC=$?
  tail -n 5 "$BASE/gen/pull.log"; ck "pull mariadb:11.4.14" $RC
  [ $RC -eq 0 ] || exit 2
fi
echo "image wg $(docker image inspect mariadb:11.8.9 --format '{{.Id}} {{json .RepoDigests}}')"
echo "image v2 $(docker image inspect mariadb:11.4.14 --format '{{.Id}} {{json .RepoDigests}}')"
echo "image web $(docker image inspect html-v2-php8:latest --format '{{.Id}}')"

# --- Schema-only aktual WG (read-only staging) ---
echo "== schema-only aktual =="
mariadb-dump -uroot --no-data --triggers --routines --events \
  --single-transaction --no-tablespaces warganet_staging \
  > "$BASE/wg-schema-raw.sql" 2>"$BASE/gen/wg-dump.err"; RC=$?
cat "$BASE/gen/wg-dump.err"; ck "dump schema-only WG staging --no-data" $RC
chmod 600 "$BASE/wg-schema-raw.sql" "$BASE/dev2-schema-raw.sql"
for pair in "wg $BASE/wg-schema-raw.sql" "v2 $BASE/dev2-schema-raw.sql"; do
  set -- $pair
  echo "schema-raw $1 sha256=$(sha256sum "$2" | cut -d' ' -f1) bytes=$(stat -c %s "$2") insert_lines=$(grep -c '^INSERT' "$2" || true) trigger_lines=$(grep -c 'TRIGGER' "$2" || true)"
  echo "schema-raw $1 definers: $(grep -o 'DEFINER=`[^`]*`@`[^`]*`' "$2" | sort | uniq -c | tr '\n' ';')"
  [ "$(grep -c '^INSERT' "$2" || true)" = "0" ] && [ "$(grep -c 'TRIGGER' "$2" || true)" = "74" ]
  ck "schema-raw $1 nol INSERT + 74 trigger" $?
done
# Render import: hanya strip AUTO_INCREMENT (metadata hitung baris)
sed -E 's/ AUTO_INCREMENT=[0-9]+//g' "$BASE/wg-schema-raw.sql" > "$BASE/wg-schema-import.sql"
sed -E 's/ AUTO_INCREMENT=[0-9]+//g' "$BASE/dev2-schema-raw.sql" > "$BASE/dev2-schema-import.sql"
chmod 600 "$BASE/wg-schema-import.sql" "$BASE/dev2-schema-import.sql"
echo "schema-import wg sha256=$(sha256sum "$BASE/wg-schema-import.sql" | cut -d' ' -f1)"
echo "schema-import v2 sha256=$(sha256sum "$BASE/dev2-schema-import.sql" | cut -d' ' -f1)"
# Fingerprint kanonis staging WG segar (read-only)
sed 's/__SCHEMA__/warganet_staging/g' canonical-fp.sql > "$BASE/gen/fp-wg-staging.sql"
mariadb -uroot -N < "$BASE/gen/fp-wg-staging.sql" > "$BASE/gen/fp-wg-staging.txt" 2>/dev/null
echo "canonical-fp staging WG sha256=$(sha256sum "$BASE/gen/fp-wg-staging.txt" | cut -d' ' -f1) lines=$(wc -l < "$BASE/gen/fp-wg-staging.txt")"
echo "canonical-fp staging deV2 (diukur terpisah read-only stbjkt) sha256=6fdd5bebf44a43625865dce42f168c1e29fe7fac6720e088ce34befad7287b84 lines=1174"

# --- Network + TLS + DB disposable ---
docker network create --subnet 172.43.0.0/16 a109b-net >/dev/null || exit 2
echo "network iso a109b-net 172.43.0.0/16"
mk_tls() {
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=A109B CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls "$BASE/tls/wg" 172.43.0.11 a109b-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.43.0.12 a109b-db-v2 || exit 2
cat "$BASE/tls/wg/ca.pem" "$BASE/tls/v2/ca.pem" > "$BASE/gen/ca-bundle.pem"
start_db() { # name ip hostname serverid tlsdir rootpw image
  docker run -d --name "$1" --network a109b-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    "$7" --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 \
    --character-set-server=utf8mb4 \
    --collation-server=utf8mb4_uca1400_ai_ci >/dev/null
}
start_db a109b-db-wg 172.43.0.11 a109b-db-wg 10901 "$BASE/tls/wg" "$ROOT_WG_PW" mariadb:11.8.9 || exit 2
start_db a109b-db-v2 172.43.0.12 a109b-db-v2 10902 "$BASE/tls/v2" "$ROOT_V2_PW" mariadb:11.4.14 || exit 2
wait_db() {
  for i in $(seq 1 300); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N \
      -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done; return 1
}
wait_db a109b-db-wg "$ROOT_WG_PW"; ck "DB wg iso 11.8.9 hidup" $?
wait_db a109b-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso 11.4.14 hidup" $?
root_wg() { MYSQL_PWD="$ROOT_WG_PW" mariadb --no-defaults -h172.43.0.11 \
  -uroot --ssl-ca="$BASE/gen/ca-bundle.pem" --ssl-verify-server-cert "$@"; }
root_v2() { MYSQL_PWD="$ROOT_V2_PW" mariadb --no-defaults -h172.43.0.12 \
  -uroot --ssl-ca="$BASE/gen/ca-bundle.pem" --ssl-verify-server-cert "$@"; }
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a109b-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'root'@'172.%' IDENTIFIED BY '$ROOT_WG_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
  CREATE DATABASE a109_wg_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
  CREATE USER 'warganet_stg'@'172.%' IDENTIFIED BY '$DEF_WG_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON a109_wg_iso.* TO 'warganet_stg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a109b-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'root'@'172.%' IDENTIFIED BY '$ROOT_V2_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
  CREATE DATABASE a109_v2_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
  CREATE USER 'dev2_stg'@'%' IDENTIFIED BY '$DEF_V2_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON a109_v2_iso.* TO 'dev2_stg'@'%';
  FLUSH PRIVILEGES;" || exit 2
echo "definer placeholder iso: warganet_stg@172.% / dev2_stg@% REQUIRE SSL, ALL hanya skema iso, pw acak tak dikenal aplikasi"
printf 'SELECT VERSION(),@@hostname,@@server_id,@@collation_server' | root_wg
printf 'SELECT VERSION(),@@hostname,@@server_id,@@collation_server' | root_v2

# --- Impor schema aktual ---
root_wg a109_wg_iso < "$BASE/wg-schema-import.sql" > "$BASE/gen/import-wg.log" 2>&1; RC=$?
cat "$BASE/gen/import-wg.log"; ck "impor schema aktual WG 74 trigger ke 11.8.9" $RC
root_v2 a109_v2_iso < "$BASE/dev2-schema-import.sql" > "$BASE/gen/import-v2.log" 2>&1; RC=$?
cat "$BASE/gen/import-v2.log"; ck "impor schema aktual deV2 74 trigger ke 11.4.14" $RC
counts() { # rootfn schema
  printf "SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='%s' AND TABLE_TYPE='BASE TABLE'),(SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='%s'),(SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='%s'),(SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='%s')" "$2" "$2" "$2" "$2" | $1 -N
}
echo "counts wg tables/triggers/views/routines: $(counts root_wg a109_wg_iso)"
echo "counts v2 tables/triggers/views/routines: $(counts root_v2 a109_v2_iso)"
[ "$(counts root_wg a109_wg_iso)" = "$(printf '96\t74\t0\t0')" ]; ck "counts WG aktual 96/74/0/0" $?
[ "$(counts root_v2 a109_v2_iso)" = "$(printf '94\t74\t0\t0')" ]; ck "counts deV2 aktual 94/74/0/0" $?
# Fingerprint kanonis iso vs staging
sed 's/__SCHEMA__/a109_wg_iso/g' canonical-fp.sql > "$BASE/gen/fp-wg-iso.sql"
root_wg -N < "$BASE/gen/fp-wg-iso.sql" > "$BASE/gen/fp-wg-iso.txt"
sed 's/__SCHEMA__/a109_v2_iso/g' canonical-fp.sql > "$BASE/gen/fp-v2-iso.sql"
root_v2 -N < "$BASE/gen/fp-v2-iso.sql" > "$BASE/gen/fp-v2-iso.txt"
FP_WG_ISO=$(sha256sum "$BASE/gen/fp-wg-iso.txt" | cut -d' ' -f1)
FP_WG_STG=$(sha256sum "$BASE/gen/fp-wg-staging.txt" | cut -d' ' -f1)
FP_V2_ISO=$(sha256sum "$BASE/gen/fp-v2-iso.txt" | cut -d' ' -f1)
echo "canonical-fp iso WG sha256=$FP_WG_ISO lines=$(wc -l < "$BASE/gen/fp-wg-iso.txt")"
echo "canonical-fp iso deV2 sha256=$FP_V2_ISO lines=$(wc -l < "$BASE/gen/fp-v2-iso.txt")"
if [ "$FP_WG_ISO" != "$FP_WG_STG" ]; then echo "fp WG diff (staging vs iso, metadata saja):"; diff "$BASE/gen/fp-wg-staging.txt" "$BASE/gen/fp-wg-iso.txt" | head -n 40; echo "fp WG diff lines=$(diff "$BASE/gen/fp-wg-staging.txt" "$BASE/gen/fp-wg-iso.txt" | grep -c '^[<>]')"; fi
grep -v '^TR|' "$BASE/gen/fp-wg-staging.txt" > "$BASE/gen/fp-wg-staging-nontrg.txt"
grep -v '^TR|' "$BASE/gen/fp-wg-iso.txt" > "$BASE/gen/fp-wg-iso-nontrg.txt"
grep -v '^TR|' "$BASE/gen/fp-v2-iso.txt" > "$BASE/gen/fp-v2-iso-nontrg.txt"
echo "canonical-nontrigger wg staging sha256=$(sha256sum "$BASE/gen/fp-wg-staging-nontrg.txt" | cut -d' ' -f1) iso sha256=$(sha256sum "$BASE/gen/fp-wg-iso-nontrg.txt" | cut -d' ' -f1)"
echo "canonical-nontrigger v2 iso sha256=$(sha256sum "$BASE/gen/fp-v2-iso-nontrg.txt" | cut -d' ' -f1) staging=2336e264005b7c1c58f77f2579173b6d85a435329c2aea888687ddd50e7ec034"
cmp -s "$BASE/gen/fp-wg-staging-nontrg.txt" "$BASE/gen/fp-wg-iso-nontrg.txt"
ck "fingerprint kanonis non-trigger WG iso == staging aktual persis" $?
[ "$(sha256sum "$BASE/gen/fp-v2-iso-nontrg.txt" | cut -d' ' -f1)" = "2336e264005b7c1c58f77f2579173b6d85a435329c2aea888687ddd50e7ec034" ]
ck "fingerprint kanonis non-trigger deV2 iso == staging aktual persis" $?
# Body trigger: hash mentah 2/74 berubah normalisasi dump/import
# (komentar/escape); buktikan semantik ternormalisasi identik.
mariadb -uroot -N -e "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,HEX(ACTION_STATEMENT) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='warganet_staging' ORDER BY TRIGGER_NAME" > "$BASE/gen/trghex-wg-staging.tsv"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,HEX(ACTION_STATEMENT) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_wg_iso' ORDER BY TRIGGER_NAME" | root_wg -N > "$BASE/gen/trghex-wg-iso.tsv"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,HEX(ACTION_STATEMENT) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_v2_iso' ORDER BY TRIGGER_NAME" | root_v2 -N > "$BASE/gen/trghex-v2-iso.tsv"
python3 normalize-triggers.py < "$BASE/gen/trghex-wg-staging.tsv" > "$BASE/gen/trgnorm-wg-staging.txt" 2>/dev/null
python3 normalize-triggers.py < "$BASE/gen/trghex-wg-iso.tsv" > "$BASE/gen/trgnorm-wg-iso.txt" 2>/dev/null
cp "$BASE/trghex-dev2-staging.tsv" "$BASE/gen/trghex-v2-staging.tsv"
python3 normalize-triggers.py < "$BASE/gen/trghex-v2-iso.tsv" > "$BASE/gen/trgnorm-v2-iso.txt" 2>/dev/null
python3 normalize-triggers.py < "$BASE/gen/trghex-v2-staging.tsv" > "$BASE/gen/trgnorm-v2-staging.txt" 2>/dev/null
echo "trigger-normalized wg staging sha256=$(sha256sum "$BASE/gen/trgnorm-wg-staging.txt" | cut -d' ' -f1) iso sha256=$(sha256sum "$BASE/gen/trgnorm-wg-iso.txt" | cut -d' ' -f1)"
echo "trigger-normalized v2 staging sha256=$(sha256sum "$BASE/gen/trgnorm-v2-staging.txt" | cut -d' ' -f1) iso sha256=$(sha256sum "$BASE/gen/trgnorm-v2-iso.txt" | cut -d' ' -f1)"
cmp -s "$BASE/gen/trgnorm-wg-staging.txt" "$BASE/gen/trgnorm-wg-iso.txt"
ck "74 body trigger WG semantik ternormalisasi identik staging (raw hash beda 2/74 normalisasi dump)" $?
cmp -s "$BASE/gen/trgnorm-v2-staging.txt" "$BASE/gen/trgnorm-v2-iso.txt"
ck "74 body trigger deV2 semantik ternormalisasi identik staging" $?
# Inventaris trigger body-hash sebelum DDL
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_wg_iso' ORDER BY TRIGGER_NAME" | root_wg -N > "$BASE/gen/trg-wg-before.txt"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_v2_iso' ORDER BY TRIGGER_NAME" | root_v2 -N > "$BASE/gen/trg-v2-before.txt"
echo "trigger-inventory wg before sha256=$(sha256sum "$BASE/gen/trg-wg-before.txt" | cut -d' ' -f1) n=$(wc -l < "$BASE/gen/trg-wg-before.txt")"
echo "trigger-inventory v2 before sha256=$(sha256sum "$BASE/gen/trg-v2-before.txt" | cut -d' ' -f1) n=$(wc -l < "$BASE/gen/trg-v2-before.txt")"

# --- Varchar preservation WG (nilai positif existing sintetis) ---
echo "== varchar preservation WG =="
printf "SELECT COLUMN_TYPE,IFNULL(COLLATION_NAME,'-') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='a109_wg_iso' AND TABLE_NAME='paylist_log' AND COLUMN_NAME='matched_id_pelanggan'" | root_wg -N
root_wg a109_wg_iso -e "
INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json,matched_id_pelanggan) VALUES
('A109B','synthetic',NULL,'','',NULL,'A109B-VC1','logged','{}',89900000101),
('A109B','synthetic',NULL,'','',NULL,'A109B-VC2','logged','{}',12345),
('A109B','synthetic',NULL,'','',NULL,'A109B-VC3','logged','{}',9999999999999),
('A109B','synthetic',NULL,'','',NULL,'A109B-VC4','logged','{}',89900000101),
('A109B','synthetic',NULL,'','',NULL,'A109B-VC5','logged','{}',NULL);" > "$BASE/gen/vc-insert.log" 2>&1; RC=$?
cat "$BASE/gen/vc-insert.log"; ck "insert 5 baris sintetis paylist_log di bawah 3 trigger existing" $RC
printf "SELECT dedupe_key,CAST(matched_id_pelanggan AS CHAR) FROM a109_wg_iso.paylist_log WHERE dedupe_key LIKE 'A109B-VC%%' ORDER BY dedupe_key" | root_wg -N > "$BASE/gen/vc-before.txt"
cat "$BASE/gen/vc-before.txt"
echo "vc-before sha256=$(sha256sum "$BASE/gen/vc-before.txt" | cut -d' ' -f1)"
# DDL topup raw == rendered (tanpa placeholder)
echo "rendered topup-ddl sha256=$(sha256sum "$CAND/topup-ddl.sql" | cut -d' ' -f1) (raw==rendered, tanpa placeholder)"
root_wg a109_wg_iso < "$CAND/topup-ddl.sql" > "$BASE/gen/ddl-topup.log" 2>&1; RC=$?
cat "$BASE/gen/ddl-topup.log"; ck "DDL topup varchar WG di 11.8.9 + 74 trigger" $RC
printf "SELECT dedupe_key,matched_id_pelanggan FROM a109_wg_iso.paylist_log WHERE dedupe_key LIKE 'A109B-VC%%' ORDER BY dedupe_key" | root_wg -N > "$BASE/gen/vc-after.txt"
cat "$BASE/gen/vc-after.txt"
cmp -s "$BASE/gen/vc-before.txt" "$BASE/gen/vc-after.txt"
ck "varchar preservation: multiset nilai positif existing identik string sesudah ALTER" $?
printf "SELECT COLUMN_TYPE,COLLATION_NAME,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='a109_wg_iso' AND TABLE_NAME='paylist_log' AND COLUMN_NAME='matched_id_pelanggan'" | root_wg -N
[ "$(printf "SELECT CONCAT(COLUMN_TYPE,'|',COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='a109_wg_iso' AND TABLE_NAME='paylist_log' AND COLUMN_NAME='matched_id_pelanggan'" | root_wg -N)" = "varchar(20)|utf8mb4_general_ci" ]
ck "kolom matched_id_pelanggan varchar(20) utf8mb4_general_ci" $?

# --- DDL qris tuple v2 ---
echo "rendered qris-release-ddl sha256=$(sha256sum "$CAND/qris-release-ddl.sql" | cut -d' ' -f1) (raw==rendered, tanpa placeholder)"
root_v2 a109_v2_iso < "$CAND/qris-release-ddl.sql" > "$BASE/gen/ddl-qris.log" 2>&1; RC=$?
cat "$BASE/gen/ddl-qris.log"; ck "DDL qris tuple v2 di 11.4.14 + 74 trigger" $RC
echo "counts v2 sesudah DDL: $(counts root_v2 a109_v2_iso)"
[ "$(counts root_v2 a109_v2_iso)" = "$(printf '96\t74\t0\t0')" ]; ck "v2 tabel 94->96 trigger tetap 74" $?

# --- Marker guard rendered ---
sed -e 's/<schema>/a109_wg_iso/g' -e 's/<log>/paylist_log/g' \
  -e 's/<matched_id>/matched_id_payment/g' \
  -e 's/<writer_user>/a106_writer_wg/g' "$CAND/marker_guard_trigger.sql" \
  > "$BASE/gen/marker-wg-rendered.sql"
sed -e 's/<schema>/a109_v2_iso/g' -e 's/<log>/qris_notif_log/g' \
  -e 's/<matched_id>/matched_id_proforma/g' \
  -e 's/<writer_user>/a106_writer_v2/g' "$CAND/marker_guard_trigger.sql" \
  > "$BASE/gen/marker-v2-rendered.sql"
echo "rendered marker wg sha256=$(sha256sum "$BASE/gen/marker-wg-rendered.sql" | cut -d' ' -f1)"
echo "rendered marker v2 sha256=$(sha256sum "$BASE/gen/marker-v2-rendered.sql" | cut -d' ' -f1)"
root_wg < "$BASE/gen/marker-wg-rendered.sql" > "$BASE/gen/marker-wg.log" 2>&1; RC=$?
cat "$BASE/gen/marker-wg.log"; ck "marker guard WG terpasang" $RC
root_v2 < "$BASE/gen/marker-v2-rendered.sql" > "$BASE/gen/marker-v2.log" 2>&1; RC=$?
cat "$BASE/gen/marker-v2.log"; ck "marker guard v2 terpasang" $RC
echo "counts wg sesudah marker: $(counts root_wg a109_wg_iso)"
echo "counts v2 sesudah marker: $(counts root_v2 a109_v2_iso)"
[ "$(printf "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_wg_iso'" | root_wg -N)" = "76" ]
ck "trigger WG 74 existing + 2 marker = 76" $?
[ "$(printf "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_v2_iso'" | root_v2 -N)" = "76" ]
ck "trigger v2 74 existing + 2 marker = 76" $?
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_wg_iso' AND TRIGGER_NAME NOT LIKE 'paylist_marker_guard%%' ORDER BY TRIGGER_NAME" | root_wg -N > "$BASE/gen/trg-wg-after.txt"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_v2_iso' AND TRIGGER_NAME NOT LIKE 'paylist_marker_guard%%' ORDER BY TRIGGER_NAME" | root_v2 -N > "$BASE/gen/trg-v2-after.txt"
cmp -s "$BASE/gen/trg-wg-before.txt" "$BASE/gen/trg-wg-after.txt"
ck "74 trigger existing WG utuh (nama/event/timing/tabel/definer/body-hash) sesudah DDL+marker" $?
cmp -s "$BASE/gen/trg-v2-before.txt" "$BASE/gen/trg-v2-after.txt"
ck "74 trigger existing deV2 utuh sesudah DDL+marker" $?
printf "SELECT TRIGGER_NAME,DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_wg_iso' AND TRIGGER_NAME LIKE 'paylist_marker_guard%%' ORDER BY 1" | root_wg -N
printf "SELECT TRIGGER_NAME,DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_v2_iso' AND TRIGGER_NAME LIKE 'paylist_marker_guard%%' ORDER BY 1" | root_v2 -N

# --- Provision-a107 re-pin harness (pin kiriman tak diubah) ---
cp provision-a108.py "$BASE/gen/provision-harness.py"
repin() {
  python3 - "$@" <<'PY'
import pathlib, re, sys
p = pathlib.Path(sys.argv[1]); s = p.read_text()
for pair in sys.argv[2:]:
    pat, repl = pair.split("=>", 1)
    s, n = re.subn(pat, repl, s, count=1)
    assert n == 1, (pat, n)
p.write_text(s)
PY
}
ZERO64=$(printf '0%.0s' $(seq 1 64))
repin "$BASE/gen/provision-harness.py" \
  'version="11\.8\.9", server_id="10601"=>version="11.8.9", server_id="10901"' \
  'hostname="laptopgrt2", schema="a106_wg_iso"=>hostname="a109b-db-wg", schema="a109_wg_iso"' \
  'version="10\.5\.28", server_id="10602"=>version="11.4.14", server_id="10902"' \
  'hostname="a106-db-v2", schema="a106_v2_iso"=>hostname="a109b-db-v2", schema="a109_v2_iso"' \
  "\"wg\": {\"fresh\": \"[0-9a-f]{64}\", \"provisioned\": \"[0-9a-f]{64}\"}=>\"wg\": {\"fresh\": \"$ZERO64\", \"provisioned\": \"$ZERO64\"}" \
  "\"v2\": {\"fresh\": \"[0-9a-f]{64}\", \"provisioned\": \"[0-9a-f]{64}\"}=>\"v2\": {\"fresh\": \"$ZERO64\", \"provisioned\": \"$ZERO64\"}" \
  "PIN_RENDERED_DELTA = {[^}]*}=>PIN_RENDERED_DELTA = {\"wg\": \"$ZERO64\", \"v2\": \"$ZERO64\"}" \
  || exit 2
export A106_WG_HOST=172.43.0.11 A106_WG_PORT=3306 A106_WG_SCHEMA=a109_wg_iso \
  A106_WG_ADMIN_USER=root A106_WG_ADMIN_PW="$ROOT_WG_PW" \
  A106_V2_HOST=172.43.0.12 A106_V2_PORT=3306 A106_V2_SCHEMA=a109_v2_iso \
  A106_V2_ADMIN_USER=root A106_V2_ADMIN_PW="$ROOT_V2_PW" \
  A106_SSL_CA="$BASE/gen/ca-bundle.pem"
prov() { python3 "$BASE/gen/provision-harness.py" --candidate-dir "$CAND" "$@"; }
prov --mode print-fingerprint > "$BASE/gen/fp-fresh.log" 2>&1; RC=$?
cat "$BASE/gen/fp-fresh.log"; ck "print-fingerprint fresh (schema aktual+DDL+marker) rc=0" $RC
FP_WG_FRESH=$(awk '/^FINGERPRINT wg/{print $3}' "$BASE/gen/fp-fresh.log")
FP_V2_FRESH=$(awk '/^FINGERPRINT v2/{print $3}' "$BASE/gen/fp-fresh.log")
prov --mode print-rendered-pin > "$BASE/gen/rendered.log" 2>&1; RC=$?
cat "$BASE/gen/rendered.log"; ck "print-rendered-pin principal-delta rc=0" $RC
RD_WG=$(awk '/^RENDERED wg/{print $3}' "$BASE/gen/rendered.log")
RD_V2=$(awk '/^RENDERED v2/{print $3}' "$BASE/gen/rendered.log")
echo "pin rendered principal-delta wg=$RD_WG v2=$RD_V2 (schema/host/definer iso a109)"
repin "$BASE/gen/provision-harness.py" \
  "\"wg\": {\"fresh\": \"$ZERO64\"=>\"wg\": {\"fresh\": \"$FP_WG_FRESH\"" \
  "\"v2\": {\"fresh\": \"$ZERO64\"=>\"v2\": {\"fresh\": \"$FP_V2_FRESH\"" \
  "PIN_RENDERED_DELTA = {\"wg\": \"$ZERO64\", \"v2\": \"$ZERO64\"}=>PIN_RENDERED_DELTA = {\"wg\": \"$RD_WG\", \"v2\": \"$RD_V2\"}" \
  || exit 2
locked_wg() { printf "SELECT COUNT(*) FROM mysql.global_priv WHERE User IN ('paylist_notify_wg','a106_writer_wg','a106_ro_wg','a106_worker_wg','a106_web_wg','a106_definer_wg') AND JSON_EXTRACT(Priv,'\$.account_locked')=true" | root_wg -N; }
locked_v2() { printf "SELECT COUNT(*) FROM mysql.global_priv WHERE User IN ('qris_notify_v2','a106_writer_v2','a106_ro_v2','a106_worker_v2','a106_web_v2','a106_definer_v2') AND JSON_EXTRACT(Priv,'\$.account_locked')=true" | root_v2 -N; }
cand_v2() { printf "SELECT COUNT(*) FROM mysql.user WHERE User IN ('qris_notify_v2','a106_writer_v2','a106_ro_v2','a106_worker_v2','a106_web_v2','a106_definer_v2')" | root_v2 -N; }
# Tahap ukur provisioned WG
prov --gate-held > "$BASE/gen/prov1.log" 2>&1; RC=$?
cat "$BASE/gen/prov1.log"
[ $RC -ne 0 ] && grep -q "PROVISION-PARTIAL-HELD" "$BASE/gen/prov1.log" \
  && [ "$(locked_wg)" = "6" ] && [ "$(cand_v2)" = "0" ]
ck "provision tahap WG schema aktual: partial-held 6/6 terkunci, v2 nol akun" $?
prov --mode print-fingerprint > "$BASE/gen/fp-prov1.log" 2>&1; cat "$BASE/gen/fp-prov1.log"
FP_WG_PROV=$(awk '/^FINGERPRINT wg/{print $3}' "$BASE/gen/fp-prov1.log")
python3 - "$BASE/gen/provision-harness.py" "$FP_WG_PROV" "$ZERO64" <<'PY' || exit 2
import pathlib, sys
p=pathlib.Path(sys.argv[1]); s=p.read_text()
s=s.replace('"provisioned": "%s"'%sys.argv[3],'"provisioned": "%s"'%sys.argv[2],1)
assert s.count(sys.argv[3])==1
p.write_text(s); print("pin provisioned wg="+sys.argv[2])
PY
prov --gate-held > "$BASE/gen/prov2.log" 2>&1; RC=$?
cat "$BASE/gen/prov2.log"
[ $RC -ne 0 ] && grep -q "PROVISION-PARTIAL-HELD" "$BASE/gen/prov2.log" \
  && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "provision tahap v2 schema aktual: 12/12 terkunci held" $?
prov --mode print-fingerprint > "$BASE/gen/fp-prov2.log" 2>&1; cat "$BASE/gen/fp-prov2.log"
FP_V2_PROV=$(awk '/^FINGERPRINT v2/{print $3}' "$BASE/gen/fp-prov2.log")
python3 - "$BASE/gen/provision-harness.py" "$FP_V2_PROV" "$ZERO64" <<'PY' || exit 2
import pathlib, sys
p=pathlib.Path(sys.argv[1]); s=p.read_text()
s=s.replace('"provisioned": "%s"'%sys.argv[3],'"provisioned": "%s"'%sys.argv[2],1)
assert sys.argv[3] not in s
p.write_text(s); print("pin provisioned v2="+sys.argv[2])
PY
echo "fingerprint provision wg fresh=$FP_WG_FRESH provisioned=$FP_WG_PROV"
echo "fingerprint provision v2 fresh=$FP_V2_FRESH provisioned=$FP_V2_PROV"
prov --gate-held > "$BASE/gen/prov3.log" 2>&1; RC=$?
cat "$BASE/gen/prov3.log"
[ $RC -eq 0 ] && grep -q "CONTROL_STATE=locked-held" "$BASE/gen/prov3.log" \
  && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "provision schema aktual berakhir locked-held 12/12" $?
echo "counts wg sesudah provision: $(counts root_wg a109_wg_iso)"
echo "counts v2 sesudah provision: $(counts root_v2 a109_v2_iso)"
# --- Aktivasi wrapper final: external-hold wajib ---
prov --gate-held --activate > "$BASE/gen/activate-nohold.log" 2>&1; RC=$?
cat "$BASE/gen/activate-nohold.log"
[ $RC -eq 2 ] && grep -q "external-hold-confirmed wajib" "$BASE/gen/activate-nohold.log" \
  && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "activate tanpa external-hold ditolak rc=2 nol unlock (12/12 tetap terkunci)" $?
# --- Targeted unlock-verification-loss + recovery ---
python3 "$BASE/unlock-loss-a109.py" "$BASE/gen/provision-harness.py" \
  > "$BASE/gen/unlock-loss.log" 2>&1; RC=$?
cat "$BASE/gen/unlock-loss.log"
[ $RC -eq 0 ] && grep -q "RESULT unlock-loss-a109 PASS=3 FAIL=0" "$BASE/gen/unlock-loss.log" \
  && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "unlock-verification-loss disposable: recover-park kedua target, postcondition locked-parked 12/12 terkunci" $?
prov --gate-held --activate --external-hold-confirmed > "$BASE/gen/activate.log" 2>&1; RC=$?
cat "$BASE/gen/activate.log"
[ $RC -eq 0 ] && grep -q "CONTROL_STATE=active" "$BASE/gen/activate.log" \
  && [ "$(locked_wg)" = "1" ] && [ "$(locked_v2)" = "1" ]
ck "aktivasi sesudah recovery: non-definer unlock, definer tetap terkunci" $?

# --- Executor + non-executor php disposable ---
# Config final restricted: db_config notify saja per billing
# (bukan legacy dev2_stg/warganet_stg, bukan stub broad);
# authority JSON ro/writer restricted hanya executor.
docker run -d --name a109b-exec --network a109b-net --ip 172.43.0.21 \
  --hostname a109b-exec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a109b-nonexec --network a109b-net --ip 172.43.0.22 \
  --hostname a109b-nonexec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
setup_users() {
  docker exec "$1" sh -c '
    groupadd -g 1005 a109authority; groupadd -g 1006 a109webgrp
    useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a109op
    useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a109backup
    useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a109web
    mkdir -p /srv/a109/html/functions /srv/a109/html/payment /srv/a109/sess /srv/a109/harness'
}
setup_common() { # container dbhost notifyuser notifypw dbname cafile
  setup_users "$1" || return 1
  docker cp "$A89/bayarQR" "$1:/srv/a109/html/bayarQR" || return 1
  for f in containment_b.php containment_release.php release_authority.php qris_apply.php qris_match.php notify.php first_delivery_guard.php; do
    docker cp "$CAND/final/bayarQR/$f" "$1:/srv/a109/html/bayarQR/$f" || return 1
  done
  docker cp "$CAND/finaltree-poin.php" "$1:/srv/a109/html/functions/poin.php" || return 1
  docker cp "$CAND/finaltree-kontak.php" "$1:/srv/a109/html/functions/kontak.php" || return 1
  docker cp "$CAND/support/kode_unik_alloc.php" "$1:/srv/a109/html/payment/kode_unik_alloc.php" || return 1
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a109/html/csrf.php" || return 1
  cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '$2');
define('DB_USERNAME', '$3');
define('DB_PASSWORD', '$4');
define('DB_NAME', '$5');
\$conn = mysqli_init();
\$conn->ssl_set(null, null, '/srv/a109/html/ca-db.pem', null, null);
\$conn->real_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306, null,
    MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
  chmod 600 "$BASE/gen/db_config.php"
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a109/html/db_config.php" || return 1
  docker cp "$6" "$1:/srv/a109/html/ca-db.pem" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a109; chmod 0751 /srv/a109
    find /srv/a109/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
    find /srv/a109/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
    chown 1000:1006 /srv/a109/html/db_config.php; chmod 0640 /srv/a109/html/db_config.php
    chown 1002:1006 /srv/a109/sess; chmod 0700 /srv/a109/sess
    chown root:root /srv/a109/harness; chmod 0755 /srv/a109/harness'
}
setup_common a109b-exec 172.43.0.11 paylist_notify_wg "$A106_WG_NOTIFY_PW" a109_wg_iso "$BASE/tls/wg/ca.pem"
ck "setup executor db_config notify WG restricted saja" $?
setup_common a109b-nonexec 172.43.0.12 qris_notify_v2 "$A106_V2_NOTIFY_PW" a109_v2_iso "$BASE/tls/v2/ca.pem"
ck "setup non-executor db_config notify deV2 restricted saja" $?
docker exec a109b-exec mkdir -p /srv/a109/authority/backups || exit 2
docker cp "$A89/paylist" a109b-exec:/srv/a109/html/paylist || exit 2
for f in containment_b.php containment_release.php release_authority.php paylist_apply.php paylist_match.php notify.php first_delivery_guard.php disburse_guard.php c2_fence.php; do
  docker cp "$CAND/final/paylist/$f" "a109b-exec:/srv/a109/html/paylist/$f" || exit 2
done
docker cp "$BASE/harness-a109b.php" a109b-exec:/srv/a109/harness/harness-a109b.php || exit 2
docker cp "$BASE/tls/wg/ca.pem" a109b-exec:/srv/a109/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a109b-exec:/srv/a109/authority/ca-v2.pem || exit 2
openssl rand -hex 32 > "$BASE/gen/checkpoint.key"; chmod 600 "$BASE/gen/checkpoint.key"
docker cp "$BASE/gen/checkpoint.key" a109b-exec:/srv/a109/authority/checkpoint.key || exit 2
docker exec a109b-exec sh -c '
  chown 1000:1005 /srv/a109/authority /srv/a109/authority/backups /srv/a109/authority/ca-wg.pem /srv/a109/authority/ca-v2.pem /srv/a109/authority/checkpoint.key
  chmod 0770 /srv/a109/authority /srv/a109/authority/backups
  chmod 0640 /srv/a109/authority/ca-wg.pem /srv/a109/authority/ca-v2.pem /srv/a109/authority/checkpoint.key
  find /srv/a109/html/paylist -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a109/html/paylist -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chmod 0644 /srv/a109/harness/harness-a109b.php'
docker exec a109b-exec sh -c 'fail=0; for f in /srv/a109/html/bayarQR/*.php /srv/a109/html/paylist/*.php /srv/a109/harness/harness-a109b.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; fail=1; }; done; exit $fail'
ck "lint php tree kandidat final+harness" $?
docker exec a109b-nonexec sh -c 'test ! -e /srv/a109/paylist-release-authority.json && test ! -e /srv/a109/authority && test ! -e /srv/a109/html/paylist'
ck "non-executor tanpa config otoritas/authority/tree paylist" $?
start_web() { # container port
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1002 --regid=1006 \
    --clear-groups --no-new-privs php -d session.save_path=/srv/a109/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a109/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done; return 1
}
start_web a109b-exec 18757; ck "web executor hidup uid1002" $?
start_web a109b-nonexec 18758; ck "web non-executor hidup uid1002" $?

# --- Authority config final restricted + checkpoint sink ---
export A106_RO_WG_PW="$A106_WG_RO_PW" A106_WR_WG_PW="$A106_WG_WRITER_PW" \
  A106_RO_V2_PW="$A106_V2_RO_PW" A106_WR_V2_PW="$A106_V2_WRITER_PW"
gen_cfg() { python3 "$BASE/gen-config-a109.py" "$BASE/gen/config.json" "$@"; }
push_cfg() {
  docker cp "$BASE/gen/config.json" a109b-exec:/srv/a109/paylist-release-authority.json || exit 2
  rm -f "$BASE/gen/config.json"
  docker exec a109b-exec sh -c 'chown 1000:1005 /srv/a109/paylist-release-authority.json; chmod 0640 /srv/a109/paylist-release-authority.json'
}
gen_cfg 0 0 0 0 0 1 0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
push_cfg
OUT=$(docker exec a109b-exec sh -c 'cd /srv/a109/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false): $OUT"
printf '%s' "$OUT" | grep -q '"ok":true'; ck "genesis journal+anchor operator config disabled" $?
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
gen_cfg 0 0 0 0 "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
push_cfg
python3 - "$BASE/gen/sink.json" "$BASE/gen/checkpoint.key" "$GEN" "$BASE/gen/cp.jsonl" <<'PYEOF2'
import json, sys
cfg = {"authority_id": "audit109b-target-staging-executor-host-only",
       "genesis_sha256": sys.argv[3],
       "hmac_key_hex": open(sys.argv[2]).read().strip(),
       "store_path": sys.argv[4], "bind": "172.43.0.1", "port": 18999,
       "provisioning": {"mode": "bootstrap_genesis",
                        "provision_id": "prov-a109b-composed-01",
                        "authority_id": "audit109b-target-staging-executor-host-only",
                        "genesis_sha256": sys.argv[3]}}
open(sys.argv[1], "w").write(json.dumps(cfg))
PYEOF2
chmod 600 "$BASE/gen/sink.json"
python3 "$CAND/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink.log" 2>&1 &
SINK_PID=$!
for i in $(seq 1 50); do grep -q listening "$BASE/gen/sink.log" && break; sleep 0.2; done
grep -q listening "$BASE/gen/sink.log"; ck "sink checkpoint CAS hidup gateway iso 172.43.0.1:18999" $?
for _try in 1 2 3; do
  OUT=$(docker exec a109b-exec sh -c 'cd /srv/a109/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --checkpoint-recover --actor=Izzudin')
  echo "checkpoint-recover genesis disabled percobaan $_try: $OUT"
  printf '%s' "$OUT" | grep -q '"checkpoint_pushed":1' && break
  sleep 3
done
printf '%s' "$OUT" | grep -q '"ok":true' && printf '%s' "$OUT" | grep -q '"checkpoint_pushed":1'
ck "genesis tercheckpoint via recovery disabled pushed1" $?
gen_cfg 1 1 1 0 "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" established >/dev/null || exit 2
push_cfg
echo "config otoritas final restricted enabled iso (ro/writer per billing, TLS verify)"

docker exec \
  -e A109B_NOTIFY_SECRET \
  -e A109B_ROOT_WG_PW="$ROOT_WG_PW" -e A109B_ROOT_V2_PW="$ROOT_V2_PW" \
  -e A109B_NOTIFY_V2_PW="$A106_V2_NOTIFY_PW" \
  a109b-exec php /srv/a109/harness/harness-a109b.php \
  > "$BASE/gen/harness.log" 2>&1; HRC=$?
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness-a109b PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
[ "$HRC" = "0" ]; ck "harness composed CLI/ACK/merchant rc=0" $?

# --- Trigger utuh akhir + counts ---
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_wg_iso' AND TRIGGER_NAME NOT LIKE 'paylist_marker_guard%%' ORDER BY TRIGGER_NAME" | root_wg -N > "$BASE/gen/trg-wg-final.txt"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a109_v2_iso' AND TRIGGER_NAME NOT LIKE 'paylist_marker_guard%%' ORDER BY TRIGGER_NAME" | root_v2 -N > "$BASE/gen/trg-v2-final.txt"
cmp -s "$BASE/gen/trg-wg-before.txt" "$BASE/gen/trg-wg-final.txt"
ck "74 trigger existing WG utuh akhir composed" $?
cmp -s "$BASE/gen/trg-v2-before.txt" "$BASE/gen/trg-v2-final.txt"
ck "74 trigger existing deV2 utuh akhir composed" $?
echo "counts final wg: $(counts root_wg a109_wg_iso) v2: $(counts root_v2 a109_v2_iso)"
echo "outbox attempts wg effect/alert: $(printf "SELECT (SELECT IFNULL(SUM(attempts),0) FROM a109_wg_iso.paylist_effect_outbox),(SELECT IFNULL(SUM(attempts),0) FROM a109_wg_iso.paylist_alert_outbox)" | root_wg -N 2>/dev/null || echo NA)"
echo "outbox attempts v2 effect/alert: $(printf "SELECT (SELECT IFNULL(SUM(attempts),0) FROM a109_v2_iso.qris_effect_outbox),(SELECT IFNULL(SUM(attempts),0) FROM a109_v2_iso.qris_alert_outbox)" | root_v2 -N 2>/dev/null || echo NA)"

cleanup
rm -f "$BASE/dev2-schema-raw.sql" "$BASE/trghex-dev2-staging.tsv"
trap - EXIT
LEFTC=$(docker ps -a --filter name=a109b-db-wg --filter name=a109b-db-v2 \
  --filter name=a109b-exec --filter name=a109b-nonexec -q | wc -l)
LEFTN=$(docker network ls --filter name=a109b-net -q | wc -l)
LEFTF=0
for p in "$BASE/gen" "$BASE/tls" "$BASE/wg-schema-raw.sql" \
  "$BASE/dev2-schema-raw.sql" "$BASE/trghex-dev2-staging.tsv" "$BASE/wg-schema-import.sql" \
  "$BASE/dev2-schema-import.sql"; do [ -e "$p" ] && LEFTF=1; done
echo "cleanup container sisa=$LEFTC network sisa=$LEFTN berkas schema/secret/tls sisa=$LEFTF"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup disposable terverifikasi" $?
TOTAL_PASS=$((PASS+HPASS)); TOTAL_FAIL=$((FAIL+HFAIL))
echo "RESULT audit109b-composed PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL) selesai=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ]
