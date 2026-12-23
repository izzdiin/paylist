#!/bin/bash
# Audit110-A integrated exact-runtime disposable laptopgrt2 iso saja.
# WG MariaDB 11.8.9 + deV2 MariaDB 11.4.14, schema-only
# aktual staging (74 trigger tiap billing, --no-data),
# DDL kandidat + wrapper final provision-a108 (bukan a107)
# + kandidat config fail-closed audit109-A phase2-final
# (env_loader/db_config persis, notify deV2 via pin
# 172.20.0.1:3307 proxy penghitung attempt, skema deV2,
# server_id 1) + config otoritas restricted + CLI operator
# release aktual WG/deV2 + duplikat ACK 200 + merchant
# route-hold + privilege boundary principal final +
# injeksi kegagalan transaksi (trigger SIGNAL notify WG +
# CLI apply kedua billing) tidak pernah jadi ACK sukses.
# Unlock-loss audit109 diterima, TIDAK diulang di sini.
# Produksi/staging live TIDAK dimutasi
# (hanya dump schema --no-data --single-transaction WG +
# berkas dump deV2 yang sudah diambil read-only).
# Secret acak per run, tidak dicetak, cleanup trap.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit110a-work
CAND=/root/audit106-work/candidate
A89=/root/audit89-work/final
cd "$BASE" || exit 2
for f in dev2-schema-raw.sql trghex-dev2-staging.tsv provision-a108.py harness-a110a.php canonical-fp.sql normalize-triggers.py gen-config-a110.py candidate/env_loader.php candidate/db_config.php entry.php proxy.py fp-dev2-staging.txt; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$CAND" ] && [ -d "$A89" ] || { echo "GAGAL kandidat/a89"; exit 2; }
echo "MODE=audit110a-integrated mulai=$(date -Is) host=$(hostname)"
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
export A110A_NOTIFY_SECRET=$(pw)
SINK_PID=""; PROXY_PID=""
cleanup() {
  [ -n "$SINK_PID" ] && kill "$SINK_PID" >/dev/null 2>&1
  [ -n "$PROXY_PID" ] && kill "$PROXY_PID" >/dev/null 2>&1
  docker rm -f -v a110a-db-wg a110a-db-v2 a110a-db-mini a110a-exec a110a-nonexec a110a-probe >/dev/null 2>&1
  docker network rm a110a-net >/dev/null 2>&1
  rm -rf "$BASE/gen" "$BASE/tls" "$BASE/wg-schema-raw.sql" \
    "$BASE/wg-schema-import.sql" "$BASE/dev2-schema-import.sql"
  true
}
trap cleanup EXIT
cleanup
mkdir -p "$BASE/gen/fixtures" "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/tls/mini-wrong" "$BASE/tls/mini-expired" "$BASE/tls/mini-ident"; chmod 700 "$BASE/gen" "$BASE/gen/fixtures"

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
echo "gen-config-a110.py sha256=$(sha256sum gen-config-a110.py | cut -d' ' -f1)"
echo "candidate env_loader.php sha256=$(sha256sum candidate/env_loader.php | cut -d' ' -f1)"
echo "candidate db_config.php sha256=$(sha256sum candidate/db_config.php | cut -d' ' -f1)"
[ "$(sha256sum candidate/env_loader.php | cut -d' ' -f1)" = "8d09aae19ee96512941deba3c5fe932e47094bd8394654466e8c02c6d2ab1645" ] \
  && [ "$(sha256sum candidate/db_config.php | cut -d' ' -f1)" = "7251034edcd674cf1af09fbad5ef672eb7e2b6209f72bef745cdd1a1b9d70c93" ]
ck "kandidat config audit109-A byte-identik (env_loader+db_config)" $?
echo "proxy.py sha256=$(sha256sum proxy.py | cut -d' ' -f1) entry.php sha256=$(sha256sum entry.php | cut -d' ' -f1)"
echo "harness-a110a.php sha256=$(sha256sum harness-a110a.php | cut -d' ' -f1)"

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
echo "php iso: $(docker run --rm --network none --entrypoint php html-v2-php8:latest -v 2>/dev/null | head -n 1) arch=$(uname -m)"
echo "NOT RUN valid-connect PHP persis deV2 8.4.27 arm64 (image persis hanya di stbjkt arm64, DB iso di laptopgrt2 x86_64, tanpa rute); iso terdekat 8.4.28 x86_64, kandidat byte-identik audit109 yang lint+CLI-negatifnya terbukti di image persis"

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
cp "$BASE/fp-dev2-staging.txt" "$BASE/gen/fp-v2-staging.txt"
echo "canonical-fp staging deV2 segar (read-only stbjkt) sha256=$(sha256sum "$BASE/gen/fp-v2-staging.txt" | cut -d' ' -f1) lines=$(wc -l < "$BASE/gen/fp-v2-staging.txt")"

# --- Network + TLS + DB disposable ---
docker network create --subnet 172.20.0.0/16 --gateway 172.20.0.1 a110a-net >/dev/null || exit 2
echo "network iso a110a-net 172.20.0.0/16 gateway 172.20.0.1 (pin kandidat)"
: > "$BASE/gen/proxy-count.txt"; echo "172.20.0.12:3306" > "$BASE/gen/proxy-target.txt"
python3 "$BASE/proxy.py" "$BASE/gen/proxy-count.txt" "$BASE/gen/proxy-target.txt" > "$BASE/gen/proxy.log" 2>&1 &
PROXY_PID=$!
for i in $(seq 1 50); do grep -q listening "$BASE/gen/proxy.log" && break; sleep 0.2; done
grep -q listening "$BASE/gen/proxy.log"; ck "proxy penghitung attempt 172.20.0.1:3307 hidup" $?
mk_tls() {
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=A110A CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls "$BASE/tls/wg" 172.20.0.11 a110a-db-wg || exit 2
# deV2 cert: CN pin kandidat 172.20.0.1, SAN mencakup pin + IP langsung
# otoritas 172.20.0.12 (satu sertifikat server, dua jalur verify).
( cd "$BASE/tls/v2" || exit 2
  openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem -days 2 -nodes -subj "/CN=A110A CA v2" >/dev/null 2>&1 || exit 2
  openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr -nodes -subj "/CN=172.20.0.1" >/dev/null 2>&1 || exit 2
  printf 'subjectAltName=IP:172.20.0.1,IP:172.20.0.12,DNS:a110a-db-v2\n' > san.cnf
  openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf >/dev/null 2>&1 || exit 2
  chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem ) || exit 2
# Fixture mini-DB: cert identitas salah total, kedaluwarsa, CA buruk.
( cd "$BASE/tls" || exit 2
  openssl req -x509 -newkey rsa:2048 -keyout badca-key.pem -out bad-ca.pem -days 2 -nodes -subj "/CN=A110A Bad CA" >/dev/null 2>&1 || exit 2
  for v in mini-wrong mini-expired mini-ident; do cp v2/ca.pem v2/ca-key.pem "$v/"; done
  cd mini-wrong || exit 2
  openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr -nodes -subj "/CN=172.20.0.99" >/dev/null 2>&1 || exit 2
  printf 'subjectAltName=IP:172.20.0.99\n' > san.cnf
  openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf >/dev/null 2>&1 || exit 2
  cd ../mini-expired || exit 2
  openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr -nodes -subj "/CN=172.20.0.1" >/dev/null 2>&1 || exit 2
  printf 'subjectAltName=IP:172.20.0.1,IP:172.20.0.13\n' > san.cnf
  openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial -out server-cert.pem -not_before 20200101000000Z -not_after 20210101000000Z -extfile san.cnf >/dev/null 2>&1 || exit 2
  cd ../mini-ident || exit 2
  cp ../v2/server-cert.pem ../v2/server-key.pem . || exit 2
  chmod 644 "$BASE/tls/bad-ca.pem" "$BASE/tls/mini-wrong/server-cert.pem" "$BASE/tls/mini-wrong/server-key.pem" "$BASE/tls/mini-expired/server-cert.pem" "$BASE/tls/mini-expired/server-key.pem" "$BASE/tls/mini-ident/server-cert.pem" "$BASE/tls/mini-ident/server-key.pem" ) || exit 2
cat "$BASE/tls/wg/ca.pem" "$BASE/tls/v2/ca.pem" > "$BASE/gen/ca-bundle.pem"
start_db() { # name ip hostname serverid tlsdir rootpw image
  docker run -d --name "$1" --network a110a-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    "$7" --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 \
    --character-set-server=utf8mb4 \
    --collation-server=utf8mb4_uca1400_ai_ci >/dev/null
}
start_db a110a-db-wg 172.20.0.11 a110a-db-wg 11001 "$BASE/tls/wg" "$ROOT_WG_PW" mariadb:11.8.9 || exit 2
start_db a110a-db-v2 172.20.0.12 a110a-db-v2 1 "$BASE/tls/v2" "$ROOT_V2_PW" mariadb:11.4.14 || exit 2
wait_db() {
  for i in $(seq 1 300); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb --skip-ssl -h127.0.0.1 -uroot -N \
      -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done; return 1
}
wait_db a110a-db-wg "$ROOT_WG_PW"; ck "DB wg iso 11.8.9 hidup" $?
wait_db a110a-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso 11.4.14 hidup" $?
root_wg() { MYSQL_PWD="$ROOT_WG_PW" mariadb --no-defaults -h172.20.0.11 \
  -uroot --ssl-ca="$BASE/gen/ca-bundle.pem" --ssl-verify-server-cert "$@"; }
root_v2() { MYSQL_PWD="$ROOT_V2_PW" mariadb --no-defaults -h172.20.0.12 \
  -uroot --ssl-ca="$BASE/gen/ca-bundle.pem" --ssl-verify-server-cert "$@"; }
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a110a-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'root'@'172.%' IDENTIFIED BY '$ROOT_WG_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
  CREATE DATABASE a110_wg_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
  CREATE USER 'warganet_stg'@'172.%' IDENTIFIED BY '$DEF_WG_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON a110_wg_iso.* TO 'warganet_stg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a110a-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'root'@'172.%' IDENTIFIED BY '$ROOT_V2_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
  CREATE DATABASE deV2 CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
  CREATE USER 'dev2_stg'@'%' IDENTIFIED BY '$DEF_V2_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON deV2.* TO 'dev2_stg'@'%';
  FLUSH PRIVILEGES;" || exit 2
echo "definer placeholder iso: warganet_stg@172.% / dev2_stg@% REQUIRE SSL, ALL hanya skema iso, pw acak tak dikenal aplikasi"
printf 'SELECT VERSION(),@@hostname,@@server_id,@@collation_server' | root_wg
printf 'SELECT VERSION(),@@hostname,@@server_id,@@collation_server' | root_v2

# --- Impor schema aktual ---
root_wg a110_wg_iso < "$BASE/wg-schema-import.sql" > "$BASE/gen/import-wg.log" 2>&1; RC=$?
cat "$BASE/gen/import-wg.log"; ck "impor schema aktual WG 74 trigger ke 11.8.9" $RC
root_v2 deV2 < "$BASE/dev2-schema-import.sql" > "$BASE/gen/import-v2.log" 2>&1; RC=$?
cat "$BASE/gen/import-v2.log"; ck "impor schema aktual deV2 74 trigger ke 11.4.14" $RC
counts() { # rootfn schema
  printf "SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='%s' AND TABLE_TYPE='BASE TABLE'),(SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='%s'),(SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='%s'),(SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='%s')" "$2" "$2" "$2" "$2" | $1 -N
}
echo "counts wg tables/triggers/views/routines: $(counts root_wg a110_wg_iso)"
echo "counts v2 tables/triggers/views/routines: $(counts root_v2 deV2)"
[ "$(counts root_wg a110_wg_iso)" = "$(printf '96\t74\t0\t0')" ]; ck "counts WG aktual 96/74/0/0" $?
[ "$(counts root_v2 deV2)" = "$(printf '94\t74\t0\t0')" ]; ck "counts deV2 aktual 94/74/0/0" $?
# Fingerprint kanonis iso vs staging
sed 's/__SCHEMA__/a110_wg_iso/g' canonical-fp.sql > "$BASE/gen/fp-wg-iso.sql"
root_wg -N < "$BASE/gen/fp-wg-iso.sql" > "$BASE/gen/fp-wg-iso.txt"
sed 's/__SCHEMA__/deV2/g' canonical-fp.sql > "$BASE/gen/fp-v2-iso.sql"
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
grep -v '^TR|' "$BASE/gen/fp-v2-staging.txt" > "$BASE/gen/fp-v2-staging-nontrg.txt"
echo "canonical-nontrigger wg staging sha256=$(sha256sum "$BASE/gen/fp-wg-staging-nontrg.txt" | cut -d' ' -f1) iso sha256=$(sha256sum "$BASE/gen/fp-wg-iso-nontrg.txt" | cut -d' ' -f1)"
echo "canonical-nontrigger v2 staging sha256=$(sha256sum "$BASE/gen/fp-v2-staging-nontrg.txt" | cut -d' ' -f1) iso sha256=$(sha256sum "$BASE/gen/fp-v2-iso-nontrg.txt" | cut -d' ' -f1)"
cmp -s "$BASE/gen/fp-wg-staging-nontrg.txt" "$BASE/gen/fp-wg-iso-nontrg.txt"
ck "fingerprint kanonis non-trigger WG iso == staging aktual persis" $?
cmp -s "$BASE/gen/fp-v2-staging-nontrg.txt" "$BASE/gen/fp-v2-iso-nontrg.txt"
ck "fingerprint kanonis non-trigger deV2 iso == staging aktual segar persis" $?
# Body trigger: hash mentah 2/74 berubah normalisasi dump/import
# (komentar/escape); buktikan semantik ternormalisasi identik.
mariadb -uroot -N -e "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,HEX(ACTION_STATEMENT) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='warganet_staging' ORDER BY TRIGGER_NAME" > "$BASE/gen/trghex-wg-staging.tsv"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,HEX(ACTION_STATEMENT) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a110_wg_iso' ORDER BY TRIGGER_NAME" | root_wg -N > "$BASE/gen/trghex-wg-iso.tsv"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,HEX(ACTION_STATEMENT) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2' ORDER BY TRIGGER_NAME" | root_v2 -N > "$BASE/gen/trghex-v2-iso.tsv"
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
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a110_wg_iso' ORDER BY TRIGGER_NAME" | root_wg -N > "$BASE/gen/trg-wg-before.txt"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2' ORDER BY TRIGGER_NAME" | root_v2 -N > "$BASE/gen/trg-v2-before.txt"
echo "trigger-inventory wg before sha256=$(sha256sum "$BASE/gen/trg-wg-before.txt" | cut -d' ' -f1) n=$(wc -l < "$BASE/gen/trg-wg-before.txt")"
echo "trigger-inventory v2 before sha256=$(sha256sum "$BASE/gen/trg-v2-before.txt" | cut -d' ' -f1) n=$(wc -l < "$BASE/gen/trg-v2-before.txt")"

# --- Varchar preservation WG (nilai positif existing sintetis) ---
echo "== varchar preservation WG =="
printf "SELECT COLUMN_TYPE,IFNULL(COLLATION_NAME,'-') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='a110_wg_iso' AND TABLE_NAME='paylist_log' AND COLUMN_NAME='matched_id_pelanggan'" | root_wg -N
root_wg a110_wg_iso -e "
INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json,matched_id_pelanggan) VALUES
('A110A','synthetic',NULL,'','',NULL,'A110A-VC1','logged','{}',89900000101),
('A110A','synthetic',NULL,'','',NULL,'A110A-VC2','logged','{}',12345),
('A110A','synthetic',NULL,'','',NULL,'A110A-VC3','logged','{}',9999999999999),
('A110A','synthetic',NULL,'','',NULL,'A110A-VC4','logged','{}',89900000101),
('A110A','synthetic',NULL,'','',NULL,'A110A-VC5','logged','{}',NULL);" > "$BASE/gen/vc-insert.log" 2>&1; RC=$?
cat "$BASE/gen/vc-insert.log"; ck "insert 5 baris sintetis paylist_log di bawah 3 trigger existing" $RC
printf "SELECT dedupe_key,CAST(matched_id_pelanggan AS CHAR) FROM a110_wg_iso.paylist_log WHERE dedupe_key LIKE 'A110A-VC%%' ORDER BY dedupe_key" | root_wg -N > "$BASE/gen/vc-before.txt"
cat "$BASE/gen/vc-before.txt"
echo "vc-before sha256=$(sha256sum "$BASE/gen/vc-before.txt" | cut -d' ' -f1)"
# DDL topup raw == rendered (tanpa placeholder)
echo "rendered topup-ddl sha256=$(sha256sum "$CAND/topup-ddl.sql" | cut -d' ' -f1) (raw==rendered, tanpa placeholder)"
root_wg a110_wg_iso < "$CAND/topup-ddl.sql" > "$BASE/gen/ddl-topup.log" 2>&1; RC=$?
cat "$BASE/gen/ddl-topup.log"; ck "DDL topup varchar WG di 11.8.9 + 74 trigger" $RC
printf "SELECT dedupe_key,matched_id_pelanggan FROM a110_wg_iso.paylist_log WHERE dedupe_key LIKE 'A110A-VC%%' ORDER BY dedupe_key" | root_wg -N > "$BASE/gen/vc-after.txt"
cat "$BASE/gen/vc-after.txt"
cmp -s "$BASE/gen/vc-before.txt" "$BASE/gen/vc-after.txt"
ck "varchar preservation: multiset nilai positif existing identik string sesudah ALTER" $?
printf "SELECT COLUMN_TYPE,COLLATION_NAME,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='a110_wg_iso' AND TABLE_NAME='paylist_log' AND COLUMN_NAME='matched_id_pelanggan'" | root_wg -N
[ "$(printf "SELECT CONCAT(COLUMN_TYPE,'|',COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='a110_wg_iso' AND TABLE_NAME='paylist_log' AND COLUMN_NAME='matched_id_pelanggan'" | root_wg -N)" = "varchar(20)|utf8mb4_general_ci" ]
ck "kolom matched_id_pelanggan varchar(20) utf8mb4_general_ci" $?

# --- DDL qris tuple v2 ---
echo "rendered qris-release-ddl sha256=$(sha256sum "$CAND/qris-release-ddl.sql" | cut -d' ' -f1) (raw==rendered, tanpa placeholder)"
root_v2 deV2 < "$CAND/qris-release-ddl.sql" > "$BASE/gen/ddl-qris.log" 2>&1; RC=$?
cat "$BASE/gen/ddl-qris.log"; ck "DDL qris tuple v2 di 11.4.14 + 74 trigger" $RC
echo "counts v2 sesudah DDL: $(counts root_v2 deV2)"
[ "$(counts root_v2 deV2)" = "$(printf '96\t74\t0\t0')" ]; ck "v2 tabel 94->96 trigger tetap 74" $?

# --- Marker guard rendered ---
sed -e 's/<schema>/a110_wg_iso/g' -e 's/<log>/paylist_log/g' \
  -e 's/<matched_id>/matched_id_payment/g' \
  -e 's/<writer_user>/a106_writer_wg/g' "$CAND/marker_guard_trigger.sql" \
  > "$BASE/gen/marker-wg-rendered.sql"
sed -e 's/<schema>/deV2/g' -e 's/<log>/qris_notif_log/g' \
  -e 's/<matched_id>/matched_id_proforma/g' \
  -e 's/<writer_user>/a106_writer_v2/g' "$CAND/marker_guard_trigger.sql" \
  > "$BASE/gen/marker-v2-rendered.sql"
echo "rendered marker wg sha256=$(sha256sum "$BASE/gen/marker-wg-rendered.sql" | cut -d' ' -f1)"
echo "rendered marker v2 sha256=$(sha256sum "$BASE/gen/marker-v2-rendered.sql" | cut -d' ' -f1)"
root_wg < "$BASE/gen/marker-wg-rendered.sql" > "$BASE/gen/marker-wg.log" 2>&1; RC=$?
cat "$BASE/gen/marker-wg.log"; ck "marker guard WG terpasang" $RC
root_v2 < "$BASE/gen/marker-v2-rendered.sql" > "$BASE/gen/marker-v2.log" 2>&1; RC=$?
cat "$BASE/gen/marker-v2.log"; ck "marker guard v2 terpasang" $RC
echo "counts wg sesudah marker: $(counts root_wg a110_wg_iso)"
echo "counts v2 sesudah marker: $(counts root_v2 deV2)"
[ "$(printf "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a110_wg_iso'" | root_wg -N)" = "76" ]
ck "trigger WG 74 existing + 2 marker = 76" $?
[ "$(printf "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2'" | root_v2 -N)" = "76" ]
ck "trigger v2 74 existing + 2 marker = 76" $?
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a110_wg_iso' AND TRIGGER_NAME NOT LIKE 'paylist_marker_guard%%' ORDER BY TRIGGER_NAME" | root_wg -N > "$BASE/gen/trg-wg-after.txt"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2' AND TRIGGER_NAME NOT LIKE 'paylist_marker_guard%%' ORDER BY TRIGGER_NAME" | root_v2 -N > "$BASE/gen/trg-v2-after.txt"
cmp -s "$BASE/gen/trg-wg-before.txt" "$BASE/gen/trg-wg-after.txt"
ck "74 trigger existing WG utuh (nama/event/timing/tabel/definer/body-hash) sesudah DDL+marker" $?
cmp -s "$BASE/gen/trg-v2-before.txt" "$BASE/gen/trg-v2-after.txt"
ck "74 trigger existing deV2 utuh sesudah DDL+marker" $?
printf "SELECT TRIGGER_NAME,DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a110_wg_iso' AND TRIGGER_NAME LIKE 'paylist_marker_guard%%' ORDER BY 1" | root_wg -N
printf "SELECT TRIGGER_NAME,DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2' AND TRIGGER_NAME LIKE 'paylist_marker_guard%%' ORDER BY 1" | root_v2 -N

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
  'version="11\.8\.9", server_id="10601"=>version="11.8.9", server_id="11001"' \
  'hostname="laptopgrt2", schema="a106_wg_iso"=>hostname="a110a-db-wg", schema="a110_wg_iso"' \
  'version="10\.5\.28", server_id="10602"=>version="11.4.14", server_id="1"' \
  'hostname="a106-db-v2", schema="a106_v2_iso"=>hostname="a110a-db-v2", schema="deV2"' \
  "\"wg\": {\"fresh\": \"[0-9a-f]{64}\", \"provisioned\": \"[0-9a-f]{64}\"}=>\"wg\": {\"fresh\": \"$ZERO64\", \"provisioned\": \"$ZERO64\"}" \
  "\"v2\": {\"fresh\": \"[0-9a-f]{64}\", \"provisioned\": \"[0-9a-f]{64}\"}=>\"v2\": {\"fresh\": \"$ZERO64\", \"provisioned\": \"$ZERO64\"}" \
  "PIN_RENDERED_DELTA = {[^}]*}=>PIN_RENDERED_DELTA = {\"wg\": \"$ZERO64\", \"v2\": \"$ZERO64\"}" \
  || exit 2
export A106_WG_HOST=172.20.0.11 A106_WG_PORT=3306 A106_WG_SCHEMA=a110_wg_iso \
  A106_WG_ADMIN_USER=root A106_WG_ADMIN_PW="$ROOT_WG_PW" \
  A106_V2_HOST=172.20.0.12 A106_V2_PORT=3306 A106_V2_SCHEMA=deV2 \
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
echo "pin rendered principal-delta wg=$RD_WG v2=$RD_V2 (schema/host/definer iso a110)"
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
echo "counts wg sesudah provision: $(counts root_wg a110_wg_iso)"
echo "counts v2 sesudah provision: $(counts root_v2 deV2)"
# --- Aktivasi wrapper final: external-hold wajib ---
prov --gate-held --activate > "$BASE/gen/activate-nohold.log" 2>&1; RC=$?
cat "$BASE/gen/activate-nohold.log"
[ $RC -eq 2 ] && grep -q "external-hold-confirmed wajib" "$BASE/gen/activate-nohold.log" \
  && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "activate tanpa external-hold ditolak rc=2 nol unlock (12/12 tetap terkunci)" $?
echo "unlock-loss: TIDAK diulang (diterima audit109, perilaku wrapper tidak berubah)"
prov --gate-held --activate --external-hold-confirmed > "$BASE/gen/activate.log" 2>&1; RC=$?
cat "$BASE/gen/activate.log"
[ $RC -eq 0 ] && grep -q "CONTROL_STATE=active" "$BASE/gen/activate.log" \
  && [ "$(locked_wg)" = "1" ] && [ "$(locked_v2)" = "1" ]
ck "aktivasi external-hold: non-definer unlock, definer tetap terkunci" $?

# --- Executor + non-executor php disposable ---
# Executor: db_config notify WG restricted TLS-verify (kandidat
# fail-closed audit109-A hanya deV2; WG tidak diklaim kandidat).
# Non-executor: kandidat audit109-A PERSIS phase2-final notify
# (.env /var/www/.env, CA /var/www/tls/deV2-db-ca.pem, pin
# 172.20.0.1:3307 via proxy, skema deV2). Authority JSON
# ro/writer restricted hanya executor.
docker run -d --name a110a-exec --network a110a-net --ip 172.20.0.21 \
  --hostname a110a-exec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a110a-nonexec --network a110a-net --ip 172.20.0.22 \
  --hostname a110a-nonexec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
setup_users() {
  docker exec "$1" sh -c '
    groupadd -g 1005 a110authority; groupadd -g 1006 a110webgrp
    useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a110op
    useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a110backup
    useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a110web
    mkdir -p /srv/a110/html/functions /srv/a110/html/payment /srv/a110/sess /srv/a110/harness'
}
setup_common() { # container dbhost notifyuser notifypw dbname cafile mode(stub|candidate)
  setup_users "$1" || return 1
  docker cp "$A89/bayarQR" "$1:/srv/a110/html/bayarQR" || return 1
  for f in containment_b.php containment_release.php release_authority.php qris_apply.php qris_match.php notify.php first_delivery_guard.php; do
    docker cp "$CAND/final/bayarQR/$f" "$1:/srv/a110/html/bayarQR/$f" || return 1
  done
  docker cp "$CAND/finaltree-poin.php" "$1:/srv/a110/html/functions/poin.php" || return 1
  docker cp "$CAND/finaltree-kontak.php" "$1:/srv/a110/html/functions/kontak.php" || return 1
  docker cp "$CAND/support/kode_unik_alloc.php" "$1:/srv/a110/html/payment/kode_unik_alloc.php" || return 1
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a110/html/csrf.php" || return 1
  cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '$2');
define('DB_USERNAME', '$3');
define('DB_PASSWORD', '$4');
define('DB_NAME', '$5');
\$conn = mysqli_init();
\$conn->ssl_set(null, null, '/srv/a110/html/ca-db.pem', null, null);
\$conn->real_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306, null,
    MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
  if [ "$7" = "candidate" ]; then
    docker cp "$BASE/candidate/db_config.php" "$1:/srv/a110/html/db_config.php" || return 1
    docker cp "$BASE/candidate/env_loader.php" "$1:/srv/a110/html/env_loader.php" || return 1
    docker exec "$1" mkdir -p /var/www/tls || return 1
    docker cp "$6" "$1:/var/www/tls/deV2-db-ca.pem" || return 1
    { echo "DB_HOST=172.20.0.1:3307"; echo "DB_USERNAME=$3"
      echo "DB_PASSWORD=$4"; echo "DB_NAME=deV2"
      echo "INVOICE_DB_HOST=172.20.0.1:3307"; echo "INVOICE_DB_NAME=deV2"
      echo "DB_TLS_MODE=require-verify"
      echo "DB_TLS_CA=/var/www/tls/deV2-db-ca.pem"
      echo "DB_CONFIG_PHASE=phase2-final"; echo "DB_ROLE=notify"
    } > "$BASE/gen/nonexec.env"; chmod 600 "$BASE/gen/nonexec.env"
    docker cp "$BASE/gen/nonexec.env" "$1:/var/www/.env" || return 1
    rm -f "$BASE/gen/nonexec.env" "$BASE/gen/db_config.php"
  else
    chmod 600 "$BASE/gen/db_config.php"
    docker cp "$BASE/gen/db_config.php" "$1:/srv/a110/html/db_config.php" || return 1
    docker cp "$6" "$1:/srv/a110/html/ca-db.pem" || return 1
    rm -f "$BASE/gen/db_config.php"
  fi
  rm -f "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a110; chmod 0751 /srv/a110
    find /srv/a110/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
    find /srv/a110/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
    chown 1000:1006 /srv/a110/html/db_config.php; chmod 0640 /srv/a110/html/db_config.php
    if [ -f /var/www/.env ]; then chown 1000:1006 /var/www/.env; chmod 0640 /var/www/.env; chmod 0644 /var/www/tls/deV2-db-ca.pem /srv/a110/html/env_loader.php; fi
    chown 1002:1006 /srv/a110/sess; chmod 0700 /srv/a110/sess
    chown root:root /srv/a110/harness; chmod 0755 /srv/a110/harness'
}
setup_common a110a-exec 172.20.0.11 paylist_notify_wg "$A106_WG_NOTIFY_PW" a110_wg_iso "$BASE/tls/wg/ca.pem" stub
ck "setup executor db_config notify WG restricted saja" $?
setup_common a110a-nonexec 172.20.0.12 qris_notify_v2 "$A106_V2_NOTIFY_PW" deV2 "$BASE/tls/v2/ca.pem" candidate
ck "setup non-executor kandidat audit109-A phase2-final notify require-verify" $?
docker exec a110a-nonexec sh -c 'sha256sum /srv/a110/html/db_config.php /srv/a110/html/env_loader.php; grep -E "^(DB_HOST|DB_USERNAME|DB_NAME|DB_TLS_MODE|DB_CONFIG_PHASE|DB_ROLE)=" /var/www/.env; stat -c "%a %U:%G %n" /var/www/.env /var/www/tls/deV2-db-ca.pem; test ! -e /srv/a110/html/ca-db.pem'
[ "$(docker exec a110a-nonexec sha256sum /srv/a110/html/db_config.php | cut -d' ' -f1)" = "7251034edcd674cf1af09fbad5ef672eb7e2b6209f72bef745cdd1a1b9d70c93" ] \
  && [ "$(docker exec a110a-nonexec sha256sum /srv/a110/html/env_loader.php | cut -d' ' -f1)" = "8d09aae19ee96512941deba3c5fe932e47094bd8394654466e8c02c6d2ab1645" ] \
  && ! docker exec a110a-nonexec grep -qE "a106_writer|a106_ro|dev2_stg|plaintext" /var/www/.env
ck "non-executor kandidat byte-identik, .env notify saja tanpa writer/ro/legacy/plaintext" $?
docker exec a110a-exec mkdir -p /srv/a110/authority/backups || exit 2
docker cp "$A89/paylist" a110a-exec:/srv/a110/html/paylist || exit 2
for f in containment_b.php containment_release.php release_authority.php paylist_apply.php paylist_match.php notify.php first_delivery_guard.php disburse_guard.php c2_fence.php; do
  docker cp "$CAND/final/paylist/$f" "a110a-exec:/srv/a110/html/paylist/$f" || exit 2
done
docker cp "$BASE/harness-a110a.php" a110a-exec:/srv/a110/harness/harness-a110a.php || exit 2
docker cp "$BASE/tls/wg/ca.pem" a110a-exec:/srv/a110/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a110a-exec:/srv/a110/authority/ca-v2.pem || exit 2
openssl rand -hex 32 > "$BASE/gen/checkpoint.key"; chmod 600 "$BASE/gen/checkpoint.key"
docker cp "$BASE/gen/checkpoint.key" a110a-exec:/srv/a110/authority/checkpoint.key || exit 2
docker exec a110a-exec sh -c '
  chown 1000:1005 /srv/a110/authority /srv/a110/authority/backups /srv/a110/authority/ca-wg.pem /srv/a110/authority/ca-v2.pem /srv/a110/authority/checkpoint.key
  chmod 0770 /srv/a110/authority /srv/a110/authority/backups
  chmod 0640 /srv/a110/authority/ca-wg.pem /srv/a110/authority/ca-v2.pem /srv/a110/authority/checkpoint.key
  find /srv/a110/html/paylist -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a110/html/paylist -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chmod 0644 /srv/a110/harness/harness-a110a.php'
docker exec a110a-exec sh -c 'fail=0; for f in /srv/a110/html/bayarQR/*.php /srv/a110/html/paylist/*.php /srv/a110/harness/harness-a110a.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; fail=1; }; done; exit $fail'
ck "lint php tree kandidat final+harness" $?
docker exec a110a-nonexec sh -c 'test ! -e /srv/a110/paylist-release-authority.json && test ! -e /srv/a110/authority && test ! -e /srv/a110/html/paylist'
ck "non-executor tanpa config otoritas/authority/tree paylist" $?
start_web() { # container port
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1002 --regid=1006 \
    --clear-groups --no-new-privs php -d session.save_path=/srv/a110/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a110/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done; return 1
}
start_web a110a-exec 18767; ck "web executor hidup uid1002" $?
start_web a110a-nonexec 18768; ck "web non-executor hidup uid1002" $?

# --- Probe config final dedicated (container disposable, sesudah
# aktivasi principal final; dihapus sebelum harness composed) ---
echo "== probe config kandidat phase2-final =="
mkdir -p "$BASE/gen/probe-html"
cp "$BASE/candidate/db_config.php" "$BASE/candidate/env_loader.php" "$BASE/entry.php" "$BASE/gen/probe-html/"
chmod 644 "$BASE/gen/probe-html/"*
docker run -d --name a110a-probe --network a110a-net --ip 172.20.0.23 \
  --hostname a110a-probe --memory=192m -e TZ=Asia/Jakarta \
  -v "$BASE/gen/probe-html:/var/www/html:ro" \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker exec a110a-probe mkdir -p /var/www/tls
attempts() { wc -l < "$BASE/gen/proxy-count.txt" | tr -d ' '; }
mk_env() { # name phase role user pw tls [host] [schema]
  local f="$BASE/gen/fixtures/$1.env"
  { echo "DB_HOST=${7:-172.20.0.1:3307}"; echo "DB_USERNAME=$4"
    echo "DB_PASSWORD=$5"; echo "DB_NAME=${8:-deV2}"
    echo "INVOICE_DB_HOST=${7:-172.20.0.1:3307}"; echo "INVOICE_DB_NAME=${8:-deV2}"
    echo "DB_TLS_MODE=$6"
    [ "$6" = "require-verify" ] && echo "DB_TLS_CA=/var/www/tls/deV2-db-ca.pem"
    echo "DB_CONFIG_PHASE=$2"; echo "DB_ROLE=$3"
  } > "$f"; chmod 640 "$f"; echo "$f"
}
run_probe() { # envfile|NONE cafile|NONE
  if [ "$1" = "NONE" ]; then docker exec a110a-probe rm -f /var/www/.env
  else docker cp "$1" a110a-probe:/var/www/.env >/dev/null; docker exec a110a-probe chmod 640 /var/www/.env; fi
  if [ "$2" = "NONE" ]; then docker exec a110a-probe rm -f /var/www/tls/deV2-db-ca.pem
  else docker cp "$2" a110a-probe:/var/www/tls/deV2-db-ca.pem >/dev/null; docker exec a110a-probe chmod 644 /var/www/tls/deV2-db-ca.pem; fi
  local before; before=$(attempts)
  OUT=$(docker exec a110a-probe php /var/www/html/entry.php 2>"$BASE/gen/probe-err.txt"); RC=$?
  ERR=$(cat "$BASE/gen/probe-err.txt"); sleep 0.3
  DELTA=$(( $(attempts) - before ))
}
expect_ok() { # name role
  if [ "$RC" -eq 0 ] && [ "$DELTA" -eq 1 ] \
     && printf '%s' "$OUT" | grep -q "ENTRY_OK=1 phase=phase2-final role=$2"; then
    ck "$1 (rc=0 attempts=1 TLS require-verify)" 0
  else ck "$1 (rc=$RC attempts=$DELTA out=[$OUT])" 1; fi
}
expect_fail() { # name attempts
  if [ "$RC" -ne 0 ] && [ "$DELTA" -eq "$2" ] \
     && printf '%s' "$OUT$ERR" | grep -q 'Service unavailable' \
     && ! printf '%s' "$OUT$ERR" | grep -qi 'mysqli\|172\.20\|qris_notify\|a106_'; then
    ck "$1 (rc=$RC attempts=$DELTA generik)" 0
  else ck "$1 (rc=$RC attempts=$DELTA out=[$OUT] err=[$ERR])" 1; fi
}
F_NOTIFY=$(mk_env notify phase2-final notify qris_notify_v2 "$A106_V2_NOTIFY_PW" require-verify)
F_WORKER=$(mk_env worker phase2-final worker a106_worker_v2 "$A106_V2_WORKER_PW" require-verify)
F_CLI=$(mk_env cli phase2-final cli a106_writer_v2 "$A106_V2_WRITER_PW" require-verify)
F_WEB=$(mk_env web phase2-final web a106_web_v2 "$A106_V2_WEB_PW" require-verify)
CA_V2="$BASE/tls/v2/ca.pem"
run_probe "$F_NOTIFY" "$CA_V2"; expect_ok "config final notify dedicated connect" notify
run_probe "$F_WORKER" "$CA_V2"; expect_ok "config final worker dedicated connect" worker
run_probe "$F_CLI" "$CA_V2"; expect_ok "config final cli/writer dedicated connect (probe disposable saja)" cli
run_probe "$F_WEB" "$CA_V2"; expect_ok "config final web dedicated connect" web
run_probe NONE NONE; expect_fail "missing .env nol-connect CLI nonzero" 0
F_WRONGHOST=$(mk_env wronghost phase2-final notify qris_notify_v2 "$A106_V2_NOTIFY_PW" require-verify 192.168.11.5:3306)
run_probe "$F_WRONGHOST" "$CA_V2"; expect_fail "wrong-target host nol-connect" 0
F_WRONGSCHEMA=$(mk_env wrongschema phase2-final notify qris_notify_v2 "$A106_V2_NOTIFY_PW" require-verify 172.20.0.1:3307 v2)
run_probe "$F_WRONGSCHEMA" "$CA_V2"; expect_fail "wrong-target skema nol-connect" 0
F_LEGACY=$(mk_env legacy phase2-final notify dev2_stg "$DEF_V2_PW" require-verify)
run_probe "$F_LEGACY" "$CA_V2"; expect_fail "legacy dev2_stg di phase2-final nol-connect" 0
F_PLAIN=$(mk_env plain phase2-final notify qris_notify_v2 "$A106_V2_NOTIFY_PW" plaintext-staging-exception)
run_probe "$F_PLAIN" NONE; expect_fail "plaintext di phase2-final nol-connect (tanpa pengecualian implisit)" 0
run_probe "$F_NOTIFY" NONE; expect_fail "require-verify CA hilang nol-connect" 0
run_probe "$F_NOTIFY" "$BASE/tls/bad-ca.pem"; expect_fail "TLS bad CA ditolak tepat 1 attempt tanpa retry/fallback" 1
# Mini-DB varian cert/identitas via proxy target switch (DB utama utuh)
start_mini() { # tlsdir userhost
  docker rm -f -v a110a-db-mini >/dev/null 2>&1
  MINI_ROOT_PW=$(pw)
  docker run -d --name a110a-db-mini --network a110a-net --ip 172.20.0.13 \
    --hostname a110a-db-mini --memory=256m -v "$1:/tls:ro" \
    -e MARIADB_ROOT_PASSWORD="$MINI_ROOT_PW" mariadb:11.4.14 \
    --ssl-ca=/tls/ca.pem --ssl-cert=/tls/server-cert.pem \
    --ssl-key=/tls/server-key.pem --server-id=1 --skip-name-resolve \
    --innodb-buffer-pool-size=32M --performance-schema=OFF >/dev/null || return 1
  wait_db a110a-db-mini "$MINI_ROOT_PW" || return 1
  docker exec -e MYSQL_PWD="$MINI_ROOT_PW" a110a-db-mini mariadb --skip-ssl -h127.0.0.1 -uroot -e "
    CREATE DATABASE deV2;
    CREATE USER 'qris_notify_v2'@'$2' IDENTIFIED BY '$A106_V2_NOTIFY_PW' REQUIRE SSL;
    GRANT SELECT ON deV2.* TO 'qris_notify_v2'@'$2'; FLUSH PRIVILEGES;" >/dev/null
}
mini_case() { # label tlsdir userhost
  if start_mini "$2" "$3"; then
    ck "mini-DB $1 hidup 11.4.14 server_id=1" 0
    echo "172.20.0.13:3306" > "$BASE/gen/proxy-target.txt"; sleep 0.3
    run_probe "$F_NOTIFY" "$CA_V2"; expect_fail "$1 ditolak tepat 1 attempt tanpa fallback" 1
    echo "172.20.0.12:3306" > "$BASE/gen/proxy-target.txt"; sleep 0.3
  else
    ck "mini-DB $1 hidup 11.4.14 server_id=1" 1
    ck "$1 NOT RUN (mini-DB tidak siap, penolakan tidak diklaim)" 1
  fi
  docker rm -f -v a110a-db-mini >/dev/null 2>&1
}
mini_case "TLS cert identitas salah (CN+SAN 172.20.0.99)" "$BASE/tls/mini-wrong" '172.%'
mini_case "TLS cert kedaluwarsa" "$BASE/tls/mini-expired" '172.%'
mini_case "identitas CURRENT_USER mismatch (@% vs pin @172.%)" "$BASE/tls/mini-ident" '%'
run_probe "$F_NOTIFY" "$CA_V2"; expect_ok "config final notify pulih ke DB utama sesudah mini-DB" notify
# Web SAPI missing .env 503 generik (container sekali pakai)
docker run -d --name a110a-probe-web --network a110a-net --ip 172.20.0.24 \
  --memory=192m -v "$BASE/gen/probe-html:/var/www/html:ro" \
  --entrypoint php html-v2-php8:latest -S 0.0.0.0:18080 -t /var/www/html >/dev/null || exit 2
sleep 2
CODE=$(curl -s -o "$BASE/gen/webbody.txt" -w '%{http_code}' "http://172.20.0.24:18080/entry.php" || echo 000)
[ "$CODE" = "503" ] && grep -q 'Service unavailable' "$BASE/gen/webbody.txt"
ck "web missing .env 503 generik (code=$CODE)" $?
docker rm -f a110a-probe-web a110a-probe >/dev/null 2>&1
rm -rf "$BASE/gen/fixtures" "$BASE/gen/probe-html"
echo "probe config selesai, container probe + fixture peran (termasuk cli) dihapus sebelum composed"

# --- Authority config final restricted + checkpoint sink ---
export A106_RO_WG_PW="$A106_WG_RO_PW" A106_WR_WG_PW="$A106_WG_WRITER_PW" \
  A106_RO_V2_PW="$A106_V2_RO_PW" A106_WR_V2_PW="$A106_V2_WRITER_PW"
gen_cfg() { python3 "$BASE/gen-config-a110.py" "$BASE/gen/config.json" "$@"; }
push_cfg() {
  docker cp "$BASE/gen/config.json" a110a-exec:/srv/a110/paylist-release-authority.json || exit 2
  rm -f "$BASE/gen/config.json"
  docker exec a110a-exec sh -c 'chown 1000:1005 /srv/a110/paylist-release-authority.json; chmod 0640 /srv/a110/paylist-release-authority.json'
}
gen_cfg 0 0 0 0 0 1 0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
push_cfg
OUT=$(docker exec a110a-exec sh -c 'cd /srv/a110/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false): $OUT"
printf '%s' "$OUT" | grep -q '"ok":true'; ck "genesis journal+anchor operator config disabled" $?
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
gen_cfg 0 0 0 0 "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
push_cfg
python3 - "$BASE/gen/sink.json" "$BASE/gen/checkpoint.key" "$GEN" "$BASE/gen/cp.jsonl" <<'PYEOF2'
import json, sys
cfg = {"authority_id": "audit110a-target-staging-executor-host-only",
       "genesis_sha256": sys.argv[3],
       "hmac_key_hex": open(sys.argv[2]).read().strip(),
       "store_path": sys.argv[4], "bind": "172.20.0.1", "port": 18999,
       "provisioning": {"mode": "bootstrap_genesis",
                        "provision_id": "prov-a110a-integrated-01",
                        "authority_id": "audit110a-target-staging-executor-host-only",
                        "genesis_sha256": sys.argv[3]}}
open(sys.argv[1], "w").write(json.dumps(cfg))
PYEOF2
chmod 600 "$BASE/gen/sink.json"
python3 "$CAND/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink.log" 2>&1 &
SINK_PID=$!
for i in $(seq 1 50); do grep -q listening "$BASE/gen/sink.log" && break; sleep 0.2; done
grep -q listening "$BASE/gen/sink.log"; ck "sink checkpoint CAS hidup gateway iso 172.20.0.1:18999" $?
for _try in 1 2 3; do
  OUT=$(docker exec a110a-exec sh -c 'cd /srv/a110/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --checkpoint-recover --actor=Izzudin')
  echo "checkpoint-recover genesis disabled percobaan $_try: $OUT"
  printf '%s' "$OUT" | grep -q '"checkpoint_pushed":1' && break
  sleep 3
done
printf '%s' "$OUT" | grep -q '"ok":true' && printf '%s' "$OUT" | grep -q '"checkpoint_pushed":1'
ck "genesis tercheckpoint via recovery disabled pushed1" $?
gen_cfg 1 1 1 0 "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" established >/dev/null || exit 2
push_cfg
echo "config otoritas final restricted enabled iso (ro/writer per billing, TLS verify)"

PROXY_BEFORE=$(wc -l < "$BASE/gen/proxy-count.txt" | tr -d ' ')
docker exec \
  -e A110A_NOTIFY_SECRET \
  -e A110A_ROOT_WG_PW="$ROOT_WG_PW" -e A110A_ROOT_V2_PW="$ROOT_V2_PW" \
  -e A110A_NOTIFY_WG_PW="$A106_WG_NOTIFY_PW" -e A110A_NOTIFY_V2_PW="$A106_V2_NOTIFY_PW" \
  -e A110A_WEB_WG_PW="$A106_WG_WEB_PW" -e A110A_WEB_V2_PW="$A106_V2_WEB_PW" \
  -e A110A_WORKER_WG_PW="$A106_WG_WORKER_PW" -e A110A_WORKER_V2_PW="$A106_V2_WORKER_PW" \
  -e A110A_RO_WG_PW="$A106_WG_RO_PW" -e A110A_RO_V2_PW="$A106_V2_RO_PW" \
  a110a-exec php /srv/a110/harness/harness-a110a.php \
  > "$BASE/gen/harness.log" 2>&1; HRC=$?
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness-a110a PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
[ "$HRC" = "0" ]; ck "harness integrated CLI/ACK/merchant/privilege/txn-failure rc=0" $?
PROXY_AFTER=$(wc -l < "$BASE/gen/proxy-count.txt" | tr -d ' ')
echo "proxy attempts kandidat selama harness: sebelum=$PROXY_BEFORE sesudah=$PROXY_AFTER delta=$((PROXY_AFTER-PROXY_BEFORE))"
[ $((PROXY_AFTER-PROXY_BEFORE)) -gt 0 ]
ck "notify deV2 composed benar-benar lewat kandidat pin 172.20.0.1:3307 (delta attempt >0)" $?

# --- Trigger utuh akhir + counts ---
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a110_wg_iso' AND TRIGGER_NAME NOT LIKE 'paylist_marker_guard%%' ORDER BY TRIGGER_NAME" | root_wg -N > "$BASE/gen/trg-wg-final.txt"
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2' AND TRIGGER_NAME NOT LIKE 'paylist_marker_guard%%' ORDER BY TRIGGER_NAME" | root_v2 -N > "$BASE/gen/trg-v2-final.txt"
cmp -s "$BASE/gen/trg-wg-before.txt" "$BASE/gen/trg-wg-final.txt"
ck "74 trigger existing WG utuh akhir composed" $?
cmp -s "$BASE/gen/trg-v2-before.txt" "$BASE/gen/trg-v2-final.txt"
ck "74 trigger existing deV2 utuh akhir composed" $?
echo "counts final wg: $(counts root_wg a110_wg_iso) v2: $(counts root_v2 deV2)"
echo "outbox attempts wg effect/alert: $(printf "SELECT (SELECT IFNULL(SUM(attempts),0) FROM a110_wg_iso.paylist_effect_outbox),(SELECT IFNULL(SUM(attempts),0) FROM a110_wg_iso.paylist_alert_outbox)" | root_wg -N 2>/dev/null || echo NA)"
echo "outbox attempts v2 effect/alert: $(printf "SELECT (SELECT IFNULL(SUM(attempts),0) FROM deV2.qris_effect_outbox),(SELECT IFNULL(SUM(attempts),0) FROM deV2.qris_alert_outbox)" | root_v2 -N 2>/dev/null || echo NA)"

cleanup
rm -f "$BASE/dev2-schema-raw.sql" "$BASE/trghex-dev2-staging.tsv" "$BASE/fp-dev2-staging.txt"
trap - EXIT
LEFTC=$(docker ps -a --filter name=a110a-db-wg --filter name=a110a-db-v2 \
  --filter name=a110a-db-mini --filter name=a110a-exec \
  --filter name=a110a-nonexec --filter name=a110a-probe -q | wc -l)
LEFTN=$(docker network ls --filter name=a110a-net -q | wc -l)
LEFTF=0
for p in "$BASE/gen" "$BASE/tls" "$BASE/wg-schema-raw.sql" \
  "$BASE/dev2-schema-raw.sql" "$BASE/trghex-dev2-staging.tsv" "$BASE/fp-dev2-staging.txt" "$BASE/wg-schema-import.sql" \
  "$BASE/dev2-schema-import.sql"; do [ -e "$p" ] && LEFTF=1; done
echo "cleanup container sisa=$LEFTC network sisa=$LEFTN berkas schema/secret/tls sisa=$LEFTF"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup disposable terverifikasi" $?
TOTAL_PASS=$((PASS+HPASS)); TOTAL_FAIL=$((FAIL+HFAIL))
echo "RESULT audit110a-integrated PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL) selesai=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ]
