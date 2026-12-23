#!/bin/bash
# Audit109-C remote disposable di laptopgrt2 SAJA.
# Raw literal fingerprint (TANPA normalisasi lossy) + behavioral
# 2 trigger callback original-vs-import + DDL kandidat melintasi
# 74 trigger asli. Staging hanya dibaca (dump schema WG --no-data
# + summary/show-create yang sudah diambil); produksi tak disentuh.
# Secret acak per run, tidak dicetak, cleanup trap.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit109c-work
CAND=/root/audit106-work/candidate
cd "$BASE" || exit 2
for f in raw-fp.sql raw-fp-full.sql a109c-helpers.py \
  summary-wg-staging.tsv summary-v2-staging.tsv dev2-schema-raw.sql \
  hex-wg-orig-2.tsv hex-v2-orig-2.tsv \
  show-wg-orig-trg_a58_cb_upd.tsv show-wg-orig-trg_a71_cb_identity_ins.tsv \
  show-v2-orig-trg_a58_cb_upd.tsv show-v2-orig-trg_a71_cb_identity_ins.tsv; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$CAND" ] || { echo "GAGAL kandidat $CAND"; exit 2; }
echo "MODE=audit109c-fingerprint mulai=$(date -Is) host=$(hostname)"
PASS=0; FAIL=0; NOTRUN=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw); DEF_WG_PW=$(pw); DEF_V2_PW=$(pw)
export A109C_WG_PW="$ROOT_WG_PW" A109C_V2_PW="$ROOT_V2_PW"
SQL_MODE='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'
CHARSET='utf8mb4'; COLLATION='utf8mb4_uca1400_ai_ci'
cleanup() {
  docker rm -f a109c-db-wg a109c-db-v2 >/dev/null 2>&1
  docker network rm a109c-net >/dev/null 2>&1
  rm -rf "$BASE/gen" "$BASE/wg-schema-raw.sql" "$BASE/wg-schema-import.sql" \
    "$BASE/dev2-schema-raw.sql" "$BASE/dev2-schema-import.sql" \
    "$BASE/summary-wg-staging.tsv" "$BASE/summary-v2-staging.tsv" \
    "$BASE"/show-*.tsv "$BASE"/hex-*.tsv
  true
}
trap cleanup EXIT
mkdir -p "$BASE/gen"; chmod 700 "$BASE/gen"

# --- Pin raw kandidat + rendered DDL SEBELUM mutasi disposable ---
echo "== pin raw + rendered DDL (sebelum mutasi disposable) =="
echo "manifest hashes-final.txt sha256=$(sha256sum "$CAND/hashes-final.txt" | cut -d' ' -f1)"
[ "$(sha256sum "$CAND/hashes-final.txt" | cut -d' ' -f1)" = "68f0ea0abe634e469db35475e94d8ad4890c43aadaa5fda86a192d2ebca9df44" ]
ck "manifest kandidat 68f0ea0a cocok" $?
for pair in "topup-ddl.sql 56eb32a6a02d79d6e57c445cbf9f3fda7dc13a64c0ce2b65e33f540b1b7153d9" \
  "qris-release-ddl.sql e6d37f3f67e4bfdde5186ed06476e13ac19994703e6bbcba030c8a574077a487" \
  "marker_guard_trigger.sql 43565a1b7d664bdb28697d60a86b09f838dcf6a988e948c672a44c1dc95f04d8"; do
  set -- $pair
  echo "raw $1 sha256=$(sha256sum "$CAND/$1" | cut -d' ' -f1)"
  [ "$(sha256sum "$CAND/$1" | cut -d' ' -f1)" = "$2" ]; ck "raw $1 pin cocok" $?
done
cp "$CAND/topup-ddl.sql" "$BASE/gen/rendered-topup-wg.sql"
cp "$CAND/qris-release-ddl.sql" "$BASE/gen/rendered-qris-v2.sql"
sed -e 's/<schema>/a109c_wg_iso/g' -e 's/<log>/paylist_log/g' \
  -e 's/<matched_id>/matched_id_payment/g' \
  -e 's/<writer_user>/a106_writer_wg/g' "$CAND/marker_guard_trigger.sql" \
  > "$BASE/gen/rendered-marker-wg.sql"
sed -e 's/<schema>/a109c_v2_iso/g' -e 's/<log>/qris_notif_log/g' \
  -e 's/<matched_id>/matched_id_proforma/g' \
  -e 's/<writer_user>/a106_writer_v2/g' "$CAND/marker_guard_trigger.sql" \
  > "$BASE/gen/rendered-marker-v2.sql"
chmod 600 "$BASE"/gen/rendered-*.sql
for f in rendered-topup-wg rendered-qris-v2 rendered-marker-wg rendered-marker-v2; do
  echo "PIN_RENDERED $f sha256=$(sha256sum "$BASE/gen/$f.sql" | cut -d' ' -f1) bytes=$(stat -c %s "$BASE/gen/$f.sql")"
done
cmp -s "$CAND/topup-ddl.sql" "$BASE/gen/rendered-topup-wg.sql"
ck "rendered topup == raw (tanpa placeholder)" $?
cmp -s "$CAND/qris-release-ddl.sql" "$BASE/gen/rendered-qris-v2.sql"
ck "rendered qris == raw (tanpa placeholder)" $?
! grep -q '<schema>\|<log>\|<matched_id>\|<writer_user>' \
  "$BASE/gen/rendered-marker-wg.sql" "$BASE/gen/rendered-marker-v2.sql"
ck "rendered marker nol placeholder tersisa" $?
PIN_TOPUP=$(sha256sum "$BASE/gen/rendered-topup-wg.sql" | cut -d' ' -f1)
PIN_QRIS=$(sha256sum "$BASE/gen/rendered-qris-v2.sql" | cut -d' ' -f1)
PIN_MWG=$(sha256sum "$BASE/gen/rendered-marker-wg.sql" | cut -d' ' -f1)
PIN_MV2=$(sha256sum "$BASE/gen/rendered-marker-v2.sql" | cut -d' ' -f1)

# --- Preflight disposable: nama bebas, image persis ---
echo "== preflight disposable =="
[ -z "$(docker ps -a --filter name=a109c-db-wg --filter name=a109c-db-v2 -q)" ] \
  && [ -z "$(docker network ls --filter name=a109c-net -q)" ]
ck "nama container/network a109c bebas (tak menimpa run lain)" $?
echo "image wg $(docker image inspect mariadb:11.8.9 --format '{{.Id}} {{json .RepoDigests}}')"
echo "image v2 $(docker image inspect mariadb:11.4.14 --format '{{.Id}} {{json .RepoDigests}}')"

# --- Schema-only aktual WG (read-only) + deV2 (sudah diambil) ---
echo "== schema-only aktual =="
mariadb-dump -uroot --no-data --triggers --routines --events \
  --single-transaction --no-tablespaces warganet_staging \
  > "$BASE/wg-schema-raw.sql" 2> "$BASE/gen/wg-dump.err"; RC=$?
cat "$BASE/gen/wg-dump.err"; ck "dump schema-only WG staging --no-data" $RC
chmod 600 "$BASE/wg-schema-raw.sql" "$BASE/dev2-schema-raw.sql"
for pair in "wg $BASE/wg-schema-raw.sql" "v2 $BASE/dev2-schema-raw.sql"; do
  set -- $pair
  echo "schema-raw $1 sha256=$(sha256sum "$2" | cut -d' ' -f1) bytes=$(stat -c %s "$2") insert_lines=$(grep -c '^INSERT' "$2" || true) trigger_lines=$(grep -c 'TRIGGER' "$2" || true)"
  echo "schema-raw $1 definers: $(grep -o 'DEFINER=`[^`]*`@`[^`]*`' "$2" | sort | uniq -c | tr '\n' ';')"
  [ "$(grep -c '^INSERT' "$2" || true)" = "0" ] && [ "$(grep -c 'TRIGGER' "$2" || true)" = "74" ]
  ck "schema-raw $1 nol INSERT + 74 trigger" $?
done
python3 a109c-helpers.py dump-probe "$BASE/wg-schema-raw.sql" --label wg-dump-raw
python3 a109c-helpers.py dump-probe "$BASE/dev2-schema-raw.sql" --label v2-dump-raw
echo "catatan: klien mariadb default --skip-comments membuang komentar body saat import/clone via stdin; clone faithful di bawah memakai --comments + body HEX verbatim"
# Render import: hanya strip AUTO_INCREMENT (metadata hitung baris).
# Buktikan tak ada baris TRIGGER yang berubah oleh render ini.
for pair in "wg $BASE/wg-schema-raw.sql $BASE/wg-schema-import.sql" \
            "v2 $BASE/dev2-schema-raw.sql $BASE/dev2-schema-import.sql"; do
  set -- $pair
  sed -E 's/ AUTO_INCREMENT=[0-9]+//g' "$2" > "$3"; chmod 600 "$3"
  echo "schema-import $1 sha256=$(sha256sum "$3" | cut -d' ' -f1) autoinc_stripped_lines=$(diff "$2" "$3" | grep -c '^<' || true)"
  [ "$(diff "$2" "$3" | grep '^[<>]' | grep -c 'TRIGGER' || true)" = "0" ]
  ck "render import $1 nol baris TRIGGER berubah (strip AUTO_INCREMENT saja)" $?
done
echo "staging summary wg sha256=$(sha256sum summary-wg-staging.tsv | cut -d' ' -f1) lines=$(wc -l < summary-wg-staging.tsv)"
echo "staging summary v2 sha256=$(sha256sum summary-v2-staging.tsv | cut -d' ' -f1) lines=$(wc -l < summary-v2-staging.tsv)"
[ "$(wc -l < summary-wg-staging.tsv)" = "74" ] && [ "$(wc -l < summary-v2-staging.tsv)" = "74" ]
ck "staging summary raw 74 trigger tiap billing" $?

# --- Network + DB disposable (tanpa TLS: leg ini bukan uji principal/TLS) ---
docker network create --subnet 172.44.0.0/16 a109c-net >/dev/null || exit 2
echo "network iso a109c-net 172.44.0.0/16"
start_db() { # name ip hostname serverid rootpw image
  docker run -d --name "$1" --network a109c-net --ip "$2" --hostname "$3" \
    --memory=320m -e MARIADB_ROOT_PASSWORD="$5" \
    "$6" --default-time-zone='+07:00' \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 \
    --character-set-server=utf8mb4 \
    --collation-server=utf8mb4_uca1400_ai_ci >/dev/null
}
start_db a109c-db-wg 172.44.0.11 a109c-db-wg 10901 "$ROOT_WG_PW" mariadb:11.8.9 || exit 2
start_db a109c-db-v2 172.44.0.12 a109c-db-v2 10902 "$ROOT_V2_PW" mariadb:11.4.14 || exit 2
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N \
      -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done; return 1
}
wait_db a109c-db-wg "$ROOT_WG_PW"; ck "DB wg iso 11.8.9 hidup" $?
wait_db a109c-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso 11.4.14 hidup" $?
root_wg() { MYSQL_PWD="$ROOT_WG_PW" mariadb --no-defaults -h172.44.0.11 -uroot "$@"; }
root_v2() { MYSQL_PWD="$ROOT_V2_PW" mariadb --no-defaults -h172.44.0.12 -uroot "$@"; }
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a109c-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'root'@'172.%' IDENTIFIED BY '$ROOT_WG_PW';
  GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
  CREATE DATABASE a109c_wg_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
  CREATE DATABASE a109c_wg_orig CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
  CREATE DATABASE a109c_wg_imp CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
  CREATE DATABASE a109c_wg_isoc CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
  CREATE USER 'warganet_stg'@'172.%' IDENTIFIED BY '$DEF_WG_PW';
  GRANT ALL PRIVILEGES ON a109c_wg_iso.* TO 'warganet_stg'@'172.%';
  GRANT ALL PRIVILEGES ON a109c_wg_orig.* TO 'warganet_stg'@'172.%';
  GRANT ALL PRIVILEGES ON a109c_wg_imp.* TO 'warganet_stg'@'172.%';
  GRANT ALL PRIVILEGES ON a109c_wg_isoc.* TO 'warganet_stg'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a109c-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'root'@'172.%' IDENTIFIED BY '$ROOT_V2_PW';
  GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
  CREATE DATABASE a109c_v2_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
  CREATE DATABASE a109c_v2_orig CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
  CREATE DATABASE a109c_v2_imp CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
  CREATE DATABASE a109c_v2_isoc CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
  CREATE USER 'dev2_stg'@'%' IDENTIFIED BY '$DEF_V2_PW';
  GRANT ALL PRIVILEGES ON a109c_v2_iso.* TO 'dev2_stg'@'%';
  GRANT ALL PRIVILEGES ON a109c_v2_orig.* TO 'dev2_stg'@'%';
  GRANT ALL PRIVILEGES ON a109c_v2_imp.* TO 'dev2_stg'@'%';
  GRANT ALL PRIVILEGES ON a109c_v2_isoc.* TO 'dev2_stg'@'%';
  FLUSH PRIVILEGES;" || exit 2
echo "definer placeholder iso/clone: warganet_stg@172.% / dev2_stg@% (nama/host literal staging, pw acak, ALL hanya skema iso/clone; tanpa REQUIRE SSL di leg ini)"
printf 'SELECT VERSION(),@@hostname,@@server_id,@@sql_mode,@@collation_server' | root_wg -N --raw
printf 'SELECT VERSION(),@@hostname,@@server_id,@@sql_mode,@@collation_server' | root_v2 -N --raw

# --- Impor schema aktual ---
root_wg a109c_wg_iso < "$BASE/wg-schema-import.sql" > "$BASE/gen/import-wg.log" 2>&1; RC=$?
cat "$BASE/gen/import-wg.log"; ck "impor schema aktual WG 74 trigger ke 11.8.9" $RC
root_v2 a109c_v2_iso < "$BASE/dev2-schema-import.sql" > "$BASE/gen/import-v2.log" 2>&1; RC=$?
cat "$BASE/gen/import-v2.log"; ck "impor schema aktual deV2 74 trigger ke 11.4.14" $RC
counts() { # rootfn schema
  printf "SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='%s' AND TABLE_TYPE='BASE TABLE'),(SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='%s'),(SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='%s'),(SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='%s')" "$2" "$2" "$2" "$2" | $1 -N
}
echo "counts wg tables/triggers/views/routines: $(counts root_wg a109c_wg_iso)"
echo "counts v2 tables/triggers/views/routines: $(counts root_v2 a109c_v2_iso)"
[ "$(counts root_wg a109c_wg_iso)" = "$(printf '96\t74\t0\t0')" ]; ck "counts WG aktual 96/74/0/0" $?
[ "$(counts root_v2 a109c_v2_iso)" = "$(printf '94\t74\t0\t0')" ]; ck "counts deV2 aktual 94/74/0/0" $?

# --- Raw literal iso vs staging: TANPA normalisasi ---
echo "== raw literal staging vs import (tanpa normalisasi) =="
summary_of() { # rootfn schema outfile
  sed "s/__SCHEMA__/$2/g" raw-fp.sql | $1 -N --raw > "$3"
}
summary_of root_wg a109c_wg_iso "$BASE/gen/summary-wg-iso.tsv"
summary_of root_v2 a109c_v2_iso "$BASE/gen/summary-v2-iso.tsv"
echo "iso summary wg sha256=$(sha256sum "$BASE/gen/summary-wg-iso.tsv" | cut -d' ' -f1) lines=$(wc -l < "$BASE/gen/summary-wg-iso.tsv")"
echo "iso summary v2 sha256=$(sha256sum "$BASE/gen/summary-v2-iso.tsv" | cut -d' ' -f1) lines=$(wc -l < "$BASE/gen/summary-v2-iso.tsv")"
python3 a109c-helpers.py compare summary-wg-staging.tsv "$BASE/gen/summary-wg-iso.tsv" \
  --label wg-staging-vs-import --only-body-fields \
  --expect-diff trg_a58_cb_upd,trg_a71_cb_identity_ins
ck "WG raw: 72/74 identik literal, beda persis 2 body callback (field lain sama)" $?
python3 a109c-helpers.py compare summary-v2-staging.tsv "$BASE/gen/summary-v2-iso.tsv" \
  --label v2-staging-vs-import --only-body-fields \
  --expect-diff trg_a58_cb_upd,trg_a71_cb_identity_ins
ck "deV2 raw: 72/74 identik literal, beda persis 2 body callback (field lain sama)" $?

# --- Import ulang dengan --comments: raw harus identik staging 74/74 ---
echo "== import --comments (metode pin raw) =="
root_wg --comments a109c_wg_isoc < "$BASE/wg-schema-import.sql" > "$BASE/gen/import-wg-isoc.log" 2>&1; RC=$?
cat "$BASE/gen/import-wg-isoc.log"; ck "impor WG --comments ke 11.8.9" $RC
root_v2 --comments a109c_v2_isoc < "$BASE/dev2-schema-import.sql" > "$BASE/gen/import-v2-isoc.log" 2>&1; RC=$?
cat "$BASE/gen/import-v2-isoc.log"; ck "impor deV2 --comments ke 11.4.14" $RC
echo "counts wg isoc: $(counts root_wg a109c_wg_isoc)"
echo "counts v2 isoc: $(counts root_v2 a109c_v2_isoc)"
[ "$(counts root_wg a109c_wg_isoc)" = "$(printf '96\t74\t0\t0')" ]; ck "counts WG isoc 96/74/0/0" $?
[ "$(counts root_v2 a109c_v2_isoc)" = "$(printf '94\t74\t0\t0')" ]; ck "counts deV2 isoc 94/74/0/0" $?
summary_of root_wg a109c_wg_isoc "$BASE/gen/summary-wg-isoc.tsv"
summary_of root_v2 a109c_v2_isoc "$BASE/gen/summary-v2-isoc.tsv"
echo "isoc summary wg sha256=$(sha256sum "$BASE/gen/summary-wg-isoc.tsv" | cut -d' ' -f1) lines=$(wc -l < "$BASE/gen/summary-wg-isoc.tsv")"
echo "isoc summary v2 sha256=$(sha256sum "$BASE/gen/summary-v2-isoc.tsv" | cut -d' ' -f1) lines=$(wc -l < "$BASE/gen/summary-v2-isoc.tsv")"
python3 a109c-helpers.py compare-exact summary-wg-staging.tsv "$BASE/gen/summary-wg-isoc.tsv" --label wg-staging-vs-import-comments
ck "WG import --comments raw identik staging 74/74 (tanpa normalisasi)" $?
python3 a109c-helpers.py compare-exact summary-v2-staging.tsv "$BASE/gen/summary-v2-isoc.tsv" --label v2-staging-vs-import-comments
ck "deV2 import --comments raw identik staging 74/74 (tanpa normalisasi)" $?
sed 's/__SCHEMA__/a109c_wg_isoc/g' raw-fp-full.sql | root_wg -N --raw > "$BASE/gen/full-wg-isoc.tsv"
sed 's/__SCHEMA__/a109c_v2_isoc/g' raw-fp-full.sql | root_v2 -N --raw > "$BASE/gen/full-v2-isoc.tsv"
awk -F'\t' '$1=="trg_a58_cb_upd"||$1=="trg_a71_cb_identity_ins"' "$BASE/gen/full-wg-isoc.tsv" > "$BASE/gen/hex-wg-isoc-2.tsv"
awk -F'\t' '$1=="trg_a58_cb_upd"||$1=="trg_a71_cb_identity_ins"' "$BASE/gen/full-v2-isoc.tsv" > "$BASE/gen/hex-v2-isoc-2.tsv"
cmp -s hex-wg-orig-2.tsv "$BASE/gen/hex-wg-isoc-2.tsv"
ck "WG hex2 callback isoc == staging literal persis" $?
cmp -s hex-v2-orig-2.tsv "$BASE/gen/hex-v2-isoc-2.tsv"
ck "deV2 hex2 callback isoc == staging literal persis" $?

# --- Clone original (SHOW CREATE staging, --comments) vs clone import (SHOW CREATE iso, --comments) ---
echo "== clone original vs import (2 trigger callback) =="
for t in trg_a58_cb_upd trg_a71_cb_identity_ins; do
  root_wg -N --raw -e "SHOW CREATE TRIGGER a109c_wg_iso.$t" > "$BASE/gen/show-wg-imp-$t.tsv"
  root_v2 -N --raw -e "SHOW CREATE TRIGGER a109c_v2_iso.$t" > "$BASE/gen/show-v2-imp-$t.tsv"
  echo "show-create iso wg $t sha256=$(sha256sum "$BASE/gen/show-wg-imp-$t.tsv" | cut -d' ' -f1)"
  echo "show-create iso v2 $t sha256=$(sha256sum "$BASE/gen/show-v2-imp-$t.tsv" | cut -d' ' -f1)"
done
printf 'CREATE TABLE a109c_wg_orig.paylist_callback_allocations LIKE a109c_wg_iso.paylist_callback_allocations; CREATE TABLE a109c_wg_imp.paylist_callback_allocations LIKE a109c_wg_iso.paylist_callback_allocations;' | root_wg
ck "clone tabel callback WG orig+imp (LIKE iso)" $?
printf 'CREATE TABLE a109c_v2_orig.qris_callback_allocations LIKE a109c_v2_iso.qris_callback_allocations; CREATE TABLE a109c_v2_imp.qris_callback_allocations LIKE a109c_v2_iso.qris_callback_allocations;' | root_v2
ck "clone tabel callback deV2 orig+imp (LIKE iso)" $?
render_clone() { # showfile clone_schema table trigger outfile
  python3 a109c-helpers.py render-clone "$1" "$5" --trigger "$4" \
    --clone-schema "$2" --table "$3" --sql-mode "$SQL_MODE" \
    --charset "$CHARSET" --collation "$COLLATION"
}
# Pin rendered clone DDL sebelum eksekusi clone mana pun.
render_clone show-wg-orig-trg_a58_cb_upd.tsv a109c_wg_orig paylist_callback_allocations trg_a58_cb_upd "$BASE/gen/clone-wg-orig-trg_a58_cb_upd.sql"; ck "render clone wg orig trg_a58_cb_upd" $?
render_clone show-wg-orig-trg_a71_cb_identity_ins.tsv a109c_wg_orig paylist_callback_allocations trg_a71_cb_identity_ins "$BASE/gen/clone-wg-orig-trg_a71_cb_identity_ins.sql"; ck "render clone wg orig trg_a71_cb_identity_ins" $?
render_clone "$BASE/gen/show-wg-imp-trg_a58_cb_upd.tsv" a109c_wg_imp paylist_callback_allocations trg_a58_cb_upd "$BASE/gen/clone-wg-imp-trg_a58_cb_upd.sql"; ck "render clone wg imp trg_a58_cb_upd" $?
render_clone "$BASE/gen/show-wg-imp-trg_a71_cb_identity_ins.tsv" a109c_wg_imp paylist_callback_allocations trg_a71_cb_identity_ins "$BASE/gen/clone-wg-imp-trg_a71_cb_identity_ins.sql"; ck "render clone wg imp trg_a71_cb_identity_ins" $?
render_clone show-v2-orig-trg_a58_cb_upd.tsv a109c_v2_orig qris_callback_allocations trg_a58_cb_upd "$BASE/gen/clone-v2-orig-trg_a58_cb_upd.sql"; ck "render clone v2 orig trg_a58_cb_upd" $?
render_clone show-v2-orig-trg_a71_cb_identity_ins.tsv a109c_v2_orig qris_callback_allocations trg_a71_cb_identity_ins "$BASE/gen/clone-v2-orig-trg_a71_cb_identity_ins.sql"; ck "render clone v2 orig trg_a71_cb_identity_ins" $?
render_clone "$BASE/gen/show-v2-imp-trg_a58_cb_upd.tsv" a109c_v2_imp qris_callback_allocations trg_a58_cb_upd "$BASE/gen/clone-v2-imp-trg_a58_cb_upd.sql"; ck "render clone v2 imp trg_a58_cb_upd" $?
render_clone "$BASE/gen/show-v2-imp-trg_a71_cb_identity_ins.tsv" a109c_v2_imp qris_callback_allocations trg_a71_cb_identity_ins "$BASE/gen/clone-v2-imp-trg_a71_cb_identity_ins.sql"; ck "render clone v2 imp trg_a71_cb_identity_ins" $?
chmod 600 "$BASE"/gen/clone-*.sql
for f in "$BASE"/gen/clone-*.sql; do
  echo "PIN_RENDERED_CLONE $(basename "$f") sha256=$(sha256sum "$f" | cut -d' ' -f1)"
done
root_wg --comments < "$BASE/gen/clone-wg-orig-trg_a58_cb_upd.sql" && root_wg --comments < "$BASE/gen/clone-wg-orig-trg_a71_cb_identity_ins.sql"
ck "pasang clone wg orig 2 trigger (SQL_MODE staging, --comments)" $?
root_wg --comments < "$BASE/gen/clone-wg-imp-trg_a58_cb_upd.sql" && root_wg --comments < "$BASE/gen/clone-wg-imp-trg_a71_cb_identity_ins.sql"
ck "pasang clone wg imp 2 trigger (SQL_MODE staging)" $?
root_v2 --comments < "$BASE/gen/clone-v2-orig-trg_a58_cb_upd.sql" && root_v2 --comments < "$BASE/gen/clone-v2-orig-trg_a71_cb_identity_ins.sql"
ck "pasang clone v2 orig 2 trigger (SQL_MODE staging)" $?
root_v2 --comments < "$BASE/gen/clone-v2-imp-trg_a58_cb_upd.sql" && root_v2 --comments < "$BASE/gen/clone-v2-imp-trg_a71_cb_identity_ins.sql"
ck "pasang clone v2 imp 2 trigger (SQL_MODE staging)" $?
summary_of root_wg a109c_wg_orig "$BASE/gen/summary-wg-orig.tsv"
summary_of root_wg a109c_wg_imp "$BASE/gen/summary-wg-imp.tsv"
summary_of root_v2 a109c_v2_orig "$BASE/gen/summary-v2-orig.tsv"
summary_of root_v2 a109c_v2_imp "$BASE/gen/summary-v2-imp.tsv"
awk -F'\t' '$1=="trg_a58_cb_upd"||$1=="trg_a71_cb_identity_ins"' summary-wg-staging.tsv > "$BASE/gen/summary-wg-staging-2.tsv"
awk -F'\t' '$1=="trg_a58_cb_upd"||$1=="trg_a71_cb_identity_ins"' "$BASE/gen/summary-wg-iso.tsv" > "$BASE/gen/summary-wg-iso-2.tsv"
awk -F'\t' '$1=="trg_a58_cb_upd"||$1=="trg_a71_cb_identity_ins"' summary-v2-staging.tsv > "$BASE/gen/summary-v2-staging-2.tsv"
awk -F'\t' '$1=="trg_a58_cb_upd"||$1=="trg_a71_cb_identity_ins"' "$BASE/gen/summary-v2-iso.tsv" > "$BASE/gen/summary-v2-iso-2.tsv"
python3 a109c-helpers.py compare-exact "$BASE/gen/summary-wg-staging-2.tsv" "$BASE/gen/summary-wg-orig.tsv" --label wg-orig-clone-vs-staging
ck "clone wg orig raw == staging 2 trigger persis (nama/definer/body/SQL_MODE/dll)" $?
python3 a109c-helpers.py compare-exact "$BASE/gen/summary-wg-iso-2.tsv" "$BASE/gen/summary-wg-imp.tsv" --label wg-imp-clone-vs-iso
ck "clone wg imp raw == iso import 2 trigger persis" $?
python3 a109c-helpers.py compare-exact "$BASE/gen/summary-v2-staging-2.tsv" "$BASE/gen/summary-v2-orig.tsv" --label v2-orig-clone-vs-staging
ck "clone v2 orig raw == staging 2 trigger persis (nama/definer/body/SQL_MODE/dll)" $?
python3 a109c-helpers.py compare-exact "$BASE/gen/summary-v2-iso-2.tsv" "$BASE/gen/summary-v2-imp.tsv" --label v2-imp-clone-vs-iso
ck "clone v2 imp raw == iso import 2 trigger persis" $?
python3 a109c-helpers.py compare "$BASE/gen/summary-wg-orig.tsv" "$BASE/gen/summary-wg-imp.tsv" \
  --label wg-orig-vs-imp-clone --only-body-fields \
  --expect-diff trg_a58_cb_upd,trg_a71_cb_identity_ins
ck "clone wg orig-vs-imp beda raw persis 2 body (reproduksi beda dump/import)" $?
python3 a109c-helpers.py compare "$BASE/gen/summary-v2-orig.tsv" "$BASE/gen/summary-v2-imp.tsv" \
  --label v2-orig-vs-imp-clone --only-body-fields \
  --expect-diff trg_a58_cb_upd,trg_a71_cb_identity_ins
ck "clone v2 orig-vs-imp beda raw persis 2 body (reproduksi beda dump/import)" $?

# --- Behavioral synthetic positive+negative original vs import ---
echo "== behavioral synthetic (SQL_MODE staging, charset/collation trigger) =="
python3 a109c-helpers.py behavior --wg-host 172.44.0.11 --v2-host 172.44.0.12 \
  --sql-mode "$SQL_MODE" --charset "$CHARSET" --collation "$COLLATION" \
  > "$BASE/gen/behavior.log" 2>&1; BRC=$?
cat "$BASE/gen/behavior.log"
BPASS=$(grep -o 'BEHAVIOR PASS=[0-9]*' "$BASE/gen/behavior.log" | tail -1 | cut -d= -f2)
BFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/behavior.log" | tail -1 | cut -d= -f2)
BNR=$(grep -o 'NOT_RUN=[0-9]*' "$BASE/gen/behavior.log" | tail -1 | cut -d= -f2)
PASS=$((PASS+${BPASS:-0})); FAIL=$((FAIL+${BFAIL:-1})); NOTRUN=$((NOTRUN+${BNR:-0}))
[ "$BRC" = "0" ]; echo "behavior rc=$BRC (dihitung per kasus di atas, bukan cek tambahan)"

# --- DDL kandidat: verifikasi pin rendered lagi sebelum mutasi ---
echo "== DDL kandidat melintasi 74 trigger asli =="
[ "$(sha256sum "$BASE/gen/rendered-topup-wg.sql" | cut -d' ' -f1)" = "$PIN_TOPUP" ] \
  && [ "$(sha256sum "$BASE/gen/rendered-qris-v2.sql" | cut -d' ' -f1)" = "$PIN_QRIS" ] \
  && [ "$(sha256sum "$BASE/gen/rendered-marker-wg.sql" | cut -d' ' -f1)" = "$PIN_MWG" ] \
  && [ "$(sha256sum "$BASE/gen/rendered-marker-v2.sql" | cut -d' ' -f1)" = "$PIN_MV2" ]
ck "pin rendered DDL utuh sesaat sebelum apply" $?
root_wg a109c_wg_iso < "$BASE/gen/rendered-topup-wg.sql" > "$BASE/gen/ddl-topup.log" 2>&1; RC=$?
cat "$BASE/gen/ddl-topup.log"; ck "DDL topup WG di 11.8.9" $RC
root_v2 a109c_v2_iso < "$BASE/gen/rendered-qris-v2.sql" > "$BASE/gen/ddl-qris.log" 2>&1; RC=$?
cat "$BASE/gen/ddl-qris.log"; ck "DDL qris tuple deV2 di 11.4.14" $RC
root_wg < "$BASE/gen/rendered-marker-wg.sql" > "$BASE/gen/ddl-marker-wg.log" 2>&1; RC=$?
cat "$BASE/gen/ddl-marker-wg.log"; ck "marker guard WG terpasang" $RC
root_v2 < "$BASE/gen/rendered-marker-v2.sql" > "$BASE/gen/ddl-marker-v2.log" 2>&1; RC=$?
cat "$BASE/gen/ddl-marker-v2.log"; ck "marker guard deV2 terpasang" $RC
echo "counts wg sesudah DDL: $(counts root_wg a109c_wg_iso)"
echo "counts v2 sesudah DDL: $(counts root_v2 a109c_v2_iso)"
[ "$(counts root_wg a109c_wg_iso)" = "$(printf '96\t76\t0\t0')" ]; ck "counts WG sesudah DDL 96 tabel/76 trigger (74+2 marker)" $?
[ "$(counts root_v2 a109c_v2_iso)" = "$(printf '96\t76\t0\t0')" ]; ck "counts deV2 sesudah DDL 96 tabel/76 trigger (94+2 tabel qris, 74+2 marker)" $?
summary_of root_wg a109c_wg_iso "$BASE/gen/summary-wg-iso-afterddl.tsv"
summary_of root_v2 a109c_v2_iso "$BASE/gen/summary-v2-iso-afterddl.tsv"
echo "iso-afterddl summary wg sha256=$(sha256sum "$BASE/gen/summary-wg-iso-afterddl.tsv" | cut -d' ' -f1) lines=$(wc -l < "$BASE/gen/summary-wg-iso-afterddl.tsv")"
echo "iso-afterddl summary v2 sha256=$(sha256sum "$BASE/gen/summary-v2-iso-afterddl.tsv" | cut -d' ' -f1) lines=$(wc -l < "$BASE/gen/summary-v2-iso-afterddl.tsv")"
python3 a109c-helpers.py compare-exact "$BASE/gen/summary-wg-iso.tsv" "$BASE/gen/summary-wg-iso-afterddl.tsv" \
  --label wg-74-asli-sebelum-vs-sesudah-ddl --exclude-prefix paylist_marker_guard
ck "74 trigger asli WG raw identik melintasi DDL kandidat (nama/definer/body/SQL_MODE/dll)" $?
python3 a109c-helpers.py compare-exact "$BASE/gen/summary-v2-iso.tsv" "$BASE/gen/summary-v2-iso-afterddl.tsv" \
  --label v2-74-asli-sebelum-vs-sesudah-ddl --exclude-prefix paylist_marker_guard
ck "74 trigger asli deV2 raw identik melintasi DDL kandidat (nama/definer/body/SQL_MODE/dll)" $?
grep -v '^paylist_marker_guard' "$BASE/gen/summary-wg-iso-afterddl.tsv" > "$BASE/gen/summary-wg-iso-afterddl-74.tsv"
grep -v '^paylist_marker_guard' "$BASE/gen/summary-v2-iso-afterddl.tsv" > "$BASE/gen/summary-v2-iso-afterddl-74.tsv"
python3 a109c-helpers.py compare summary-wg-staging.tsv "$BASE/gen/summary-wg-iso-afterddl-74.tsv" \
  --label wg-staging-vs-iso-sesudah-ddl --only-body-fields \
  --expect-diff trg_a58_cb_upd,trg_a71_cb_identity_ins
ck "WG sesudah DDL vs staging: tetap 72 identik + persis 2 body callback beda" $?
python3 a109c-helpers.py compare summary-v2-staging.tsv "$BASE/gen/summary-v2-iso-afterddl-74.tsv" \
  --label v2-staging-vs-iso-sesudah-ddl --only-body-fields \
  --expect-diff trg_a58_cb_upd,trg_a71_cb_identity_ins
ck "deV2 sesudah DDL vs staging: tetap 72 identik + persis 2 body callback beda" $?
grep '^paylist_marker_guard' "$BASE/gen/summary-wg-iso-afterddl.tsv"
grep '^paylist_marker_guard' "$BASE/gen/summary-v2-iso-afterddl.tsv"

# --- Behavioral spot sesudah DDL di iso penuh ---
python3 a109c-helpers.py behavior-post --wg-host 172.44.0.11 --v2-host 172.44.0.12 \
  --sql-mode "$SQL_MODE" --charset "$CHARSET" --collation "$COLLATION" \
  > "$BASE/gen/behavior-post.log" 2>&1; BRC=$?
cat "$BASE/gen/behavior-post.log"
BPASS=$(grep -o 'BEHAVIOR_POST PASS=[0-9]*' "$BASE/gen/behavior-post.log" | tail -1 | cut -d= -f2)
BFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/behavior-post.log" | tail -1 | cut -d= -f2)
BNR=$(grep -o 'NOT_RUN=[0-9]*' "$BASE/gen/behavior-post.log" | tail -1 | cut -d= -f2)
PASS=$((PASS+${BPASS:-0})); FAIL=$((FAIL+${BFAIL:-1})); NOTRUN=$((NOTRUN+${BNR:-0}))
echo "behavior-post rc=$BRC (dihitung per kasus di atas)"

cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a109c-db-wg --filter name=a109c-db-v2 -q | wc -l)
LEFTN=$(docker network ls --filter name=a109c-net -q | wc -l)
LEFTF=0
for p in "$BASE/gen" "$BASE/wg-schema-raw.sql" "$BASE/dev2-schema-raw.sql" \
  "$BASE/summary-wg-staging.tsv" "$BASE/summary-v2-staging.tsv"; do
  [ -e "$p" ] && LEFTF=1
done
echo "cleanup container sisa=$LEFTC network sisa=$LEFTN berkas schema/gen sisa=$LEFTF workdir isi: $(ls "$BASE" | tr '\n' ' ')"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup disposable terverifikasi (before/ staging pin dipertahankan utk after-compare)" $?
echo "RESULT audit109c-remote PASS=$PASS FAIL=$FAIL NOT_RUN=$NOTRUN selesai=$(date -Is)"
[ "$FAIL" = "0" ] && [ "$NOTRUN" = "0" ]
