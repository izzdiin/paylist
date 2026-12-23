#!/bin/bash
# Audit106-A composed restricted roles — laptopgrt2 iso saja.
# SATU kandidat: WG MariaDB 11.8.9 binary host disposable +
# v2 docker 10.5.28, skema nyata schema-only fixture (dump
# staging --no-data WG + dev2-schema v2), fresh provisioning
# (nol principal kandidat pra-ada), notify hold/alert/read
# tanpa tulis ekonomi langsung/tanpa kredensial writer,
# writer = otoritas CLI executor-host-only (release existing),
# durable hold/ACK + operator release existing, worker claim
# saja, web baca+nama, definer terkunci sebelum grant.
# Preflight fingerprint skema/constraint/trigger terpaku +
# uji schema drift, checker exact allowlist + locked eksplisit.
# Produksi tidak dimutasi, staging live tidak diubah (hanya
# dump skema --no-data), nol dispatch outbox, release OFF
# di luar iso. Secret acak per run, dibuang cleanup.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit106-work
FINAL=candidate/final
TRIGGER=candidate/marker_guard_trigger.sql
echo "MODE=audit106-composed"
A91BASE=/root/audit91-composed-work
A89=/root/audit89-work
for f in harness.php gen-config.py provision-a106.py check_principals_a106.py candidate/finaltree-poin.php \
         candidate/finaltree-kontak.php candidate/qris-release-ddl.sql candidate/support/kode_unik_alloc.php \
         $FINAL/bayarQR/release_authority.php $FINAL/bayarQR/containment_b.php \
         $FINAL/bayarQR/containment_release.php $FINAL/paylist/containment_b.php \
         $FINAL/paylist/containment_release.php \
         $FINAL/bayarQR/release_authority.php \
         $FINAL/paylist/release_authority.php \
         $FINAL/bayarQR/qris_apply.php $FINAL/paylist/paylist_apply.php candidate/checkpoint_sink.py \
         candidate/marker_guard_trigger.sql candidate/notify_principal.sql candidate/principal-delta.sql candidate/hashes-final.txt; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
[ -d "$A89/final/bayarQR" ] && [ -d "$A89/final/paylist" ] \
  || { echo "GAGAL tree audit89 final"; exit 2; }
DEV2_SCHEMA=/root/audit88-parity-work/dev2-schema.sql
[ -f "$DEV2_SCHEMA" ] || { echo "GAGAL dev2-schema prasyarat"; exit 2; }
echo "dev2-schema sha256=$(sha256sum "$DEV2_SCHEMA" | cut -d' ' -f1)"
for f in $FINAL/bayarQR/release_authority.php $FINAL/paylist/release_authority.php \
         $FINAL/bayarQR/qris_apply.php candidate/finaltree-poin.php candidate/finaltree-kontak.php; do
  echo "$f sha256=$(sha256sum "$BASE/$f" | cut -d' ' -f1)"
done
grep -q "BLOCK_DIALECT_MISMATCH" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "prepare_resolve" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "Audit92 takeover deferred" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "START TRANSACTION WITH CONSISTENT SNAPSHOT" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "Audit93 checkpoint integrasi" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "audit85-handoff" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "paylist_checkpoint_empty_sink_gate" "$BASE/$FINAL/bayarQR/release_authority.php" \
  && grep -q "UNKNOWN commit ekonomi" "$BASE/$FINAL/paylist/paylist_apply.php" \
  && cmp -s "$BASE/$FINAL/bayarQR/release_authority.php" "$BASE/$FINAL/paylist/release_authority.php" \
  || { echo "GAGAL overlay tidak memuat checkpoint audit101-principal/scan audit85-handoff/identik"; exit 2; }
(cd "$BASE/candidate" && sha256sum -c hashes-final.txt) || { echo "GAGAL manifest hash $MODE"; exit 2; }
[ "$(sha256sum "$BASE/candidate/checkpoint_sink.py" | cut -d' ' -f1)" = "e27e9963b5636261e29b97527be394b7217f9e13ce937179521ad7b9a3a3f20a" ] || { echo "GAGAL hash sink audit94 e27e9963"; exit 2; }
[ "$(sha256sum "$BASE/candidate/notify_principal.sql" | cut -d' ' -f1)" = "d03def7576ff73372174a14a4f3ffc6e9000f1d49ece5af996726d115e8af977" ] || { echo "GAGAL hash principal audit94 d03def75"; exit 2; }
[ "$(sha256sum "$BASE/candidate/finaltree-poin.php" | cut -d' ' -f1)" = "5cb9090b0d51e37055246e9d1ce4aa2064933bd292a75a8172f48bd6877d73a2" ] || { echo "GAGAL hash poin helper deV2"; exit 2; }
[ "$(sha256sum "$BASE/candidate/finaltree-kontak.php" | cut -d' ' -f1)" = "0c40a4d256db3ca7d88bf9e1baf5150424229927f89b54487d130a440dc3dbc8" ] || { echo "GAGAL hash kontak helper deV2"; exit 2; }
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
has() { printf '%s' "$1" | grep -q "$2"; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A106_RO_WG_PW=$(pw) A106_WR_WG_PW=$(pw) A106_RO_V2_PW=$(pw) A106_WR_V2_PW=$(pw)
export A106_ADMIN_WG_PW=$(pw) A106_ADMIN_V2_PW=$(pw)
export A106_NOTIFY_WG_PW=$(pw) A106_NOTIFY_V2_PW=$(pw)
export A106_DEF_WG_PW=$(pw) A106_DEF_V2_PW=$(pw)
export A106_WORKER_WG_PW=$(pw) A106_WORKER_V2_PW=$(pw)
export A106_WEB_WG_PW=$(pw) A106_WEB_V2_PW=$(pw)
export A106_NOTIFY_SECRET=$(pw)
SINK_PID=""; WG_PID=""
cleanup() {
  [ -n "$SINK_PID" ] && kill "$SINK_PID" >/dev/null 2>&1
  docker rm -f a106-exec a106-nonexec a106-db-v2 >/dev/null 2>&1
  if [ -n "$WG_PID" ] && kill -0 "$WG_PID" 2>/dev/null; then
    kill "$WG_PID" >/dev/null 2>&1
    for i in $(seq 1 30); do kill -0 "$WG_PID" 2>/dev/null || break; sleep 1; done
    kill -9 "$WG_PID" >/dev/null 2>&1
  fi
  docker network rm a106-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/wg-schema.sql" "/var/tmp/audit106-wgdata" "/var/tmp/audit106-wgtmp" /var/tmp/audit106-wgtls
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.39.0.0/16 a106-net >/dev/null || exit 2
echo "network iso a106-net 172.39.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"; chmod 700 "$BASE/gen"
echo "AUDIT106 composed mulai waktu=$(date -Is) host=$(hostname)"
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
mk_tls "$BASE/tls/wg" 172.39.0.1 a106-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.39.0.99 a106-db-v2 || exit 2
start_db() {
  docker run -d --name "$1" --network a106-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    "$7" --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a106-db-v2 172.39.0.99 a106-db-v2 10602 "$BASE/tls/v2" "$ROOT_V2_PW" mariadb:10.5.28 || exit 2
echo "image v2: $(docker image inspect mariadb:10.5.28 --format '{{.Id}} {{json .RepoDigests}}')"
echo "binary wg host: $(mariadbd --version)"
# WG disposable dari binary host 11.8.9 persis staging: datadir
# sendiri, bind hanya gateway network iso, TLS SAN 172.39.0.1,
# collation server uca1400 seperti staging (campuran tabel).
mkdir -p "/var/tmp/audit106-wgdata" "/var/tmp/audit106-wgtmp" /var/tmp/audit106-wgtls
chown -R mysql:mysql "/var/tmp/audit106-wgdata" "/var/tmp/audit106-wgtmp" /var/tmp/audit106-wgtls
mkdir -p /var/tmp/audit106-wgtls
cp "$BASE/tls/wg/ca.pem" "$BASE/tls/wg/server-cert.pem" "$BASE/tls/wg/server-key.pem" /var/tmp/audit106-wgtls/
chown -R mysql:mysql /var/tmp/audit106-wgtls; chmod 700 /var/tmp/audit106-wgtls
chmod 600 /var/tmp/audit106-wgtls/server-key.pem
chmod 700 "/var/tmp/audit106-wgdata"
mariadb-install-db --no-defaults --user=mysql --datadir="/var/tmp/audit106-wgdata" \
  --auth-root-authentication-method=normal --skip-test-db \
  > "$BASE/gen/wg-install.log" 2>&1 || { cat "$BASE/gen/wg-install.log"; exit 2; }
mariadbd --no-defaults --user=mysql --datadir="/var/tmp/audit106-wgdata" \
  --socket=/var/tmp/audit106-wgtmp/wg.sock --pid-file=/var/tmp/audit106-wgtmp/wg.pid \
  --tmpdir="/var/tmp/audit106-wgtmp" --bind-address=172.39.0.1 --port=13307 \
  --server-id=10601 --skip-name-resolve \
  --character-set-server=utf8mb4 \
  --collation-server=utf8mb4_uca1400_ai_ci \
  --sql-mode=STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION \
  --default-time-zone='+07:00' \
  --ssl-ca=/var/tmp/audit106-wgtls/ca.pem --ssl-cert=/var/tmp/audit106-wgtls/server-cert.pem \
  --ssl-key=/var/tmp/audit106-wgtls/server-key.pem \
  --innodb-buffer-pool-size=64M --performance-schema=OFF \
  --max-connections=40 --log-error="$BASE/gen/wg-error.log" &
WG_PID=$!
root_wg() { MYSQL_PWD="$ROOT_WG_PW" mariadb --no-defaults -h172.39.0.1 -P13307 -uroot \
  --ssl-ca="$BASE/tls/wg/ca.pem" --ssl-verify-server-cert "$@"; }
root_v2() { MYSQL_PWD="$ROOT_V2_PW" mariadb --no-defaults -h172.39.0.99 -uroot \
  --ssl-ca="$BASE/tls/v2/ca.pem" --ssl-verify-server-cert "$@"; }
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
for i in $(seq 1 120); do
  mariadb --no-defaults --socket=/var/tmp/audit106-wgtmp/wg.sock -uroot \
    -N -e "SELECT 1" >/dev/null 2>&1 && break; sleep 1; done
printf "ALTER USER 'root'@'localhost' IDENTIFIED BY '%s'; CREATE USER 'root'@'172.%%' IDENTIFIED BY '%s' REQUIRE SSL; GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%%' WITH GRANT OPTION; CREATE USER 'root'@'192.168.%%' IDENTIFIED BY '%s' REQUIRE SSL; GRANT ALL PRIVILEGES ON *.* TO 'root'@'192.168.%%' WITH GRANT OPTION; FLUSH PRIVILEGES;" \
  "$ROOT_WG_PW" "$ROOT_WG_PW" "$ROOT_WG_PW" | mariadb --no-defaults \
  --socket=/var/tmp/audit106-wgtmp/wg.sock -uroot || exit 2
# root awal tanpa kata sandi hanya via socket datadir disposable;
# sesudah baris di atas root wajib kata sandi acak (TCP wajib TLS).
printf 'SELECT VERSION()' | root_wg >/dev/null 2>&1
ck "DB wg iso TLS hidup binary host 11.8.9 172.39.0.1:13307" $?
printf 'SELECT VERSION(),@@server_id,@@hostname,@@collation_server' | root_wg
wait_db a106-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso TLS hidup 172.39.0.99" $?
printf 'SELECT VERSION(),@@server_id,@@hostname,@@collation_server' | root_v2
printf "CREATE DATABASE a106_wg_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
  CREATE USER 'a106_admin_wg'@'172.%%' IDENTIFIED BY '%s';
  GRANT ALL PRIVILEGES ON a106_wg_iso.* TO 'a106_admin_wg'@'172.%%';
  FLUSH PRIVILEGES;" "$A106_ADMIN_WG_PW" \
  | root_wg || exit 2
echo "principal kandidat wg TIDAK dibuat runner: fresh provisioning provision-a106"
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a106-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a106_v2_iso;
  CREATE USER 'a106_admin_v2'@'172.%' IDENTIFIED BY '$A106_ADMIN_V2_PW';
  GRANT ALL PRIVILEGES ON a106_v2_iso.* TO 'a106_admin_v2'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
echo "wg-schema.sql (dump skema saja --no-data) sha256=$(sha256sum "$BASE/wg-schema.sql" | cut -d' ' -f1) baris=$(wc -l < "$BASE/wg-schema.sql")"
root_wg a106_wg_iso < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
root_wg a106_wg_iso < "$BASE/candidate/topup-ddl.sql" || { echo "GAGAL DDL topup varchar wg iso"; exit 2; }
printf "SELECT COLUMN_TYPE,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='a106_wg_iso' AND TABLE_NAME='paylist_log' AND COLUMN_NAME='matched_id_pelanggan'" | root_wg -N
printf "SELECT TABLE_COLLATION,COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='a106_wg_iso' GROUP BY 1" | root_wg -N
echo "DDL topup audit101-principal terpasang wg iso saja"
sed 's/utf8mb4_uca1400_ai_ci/utf8mb4_general_ci/g' "$DEV2_SCHEMA" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a106-db-v2 mariadb -h127.0.0.1 -uroot a106_v2_iso \
  || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a106-db-v2 mariadb -h127.0.0.1 -uroot a106_v2_iso \
  < "$BASE/candidate/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg staging + v2 deV2 + DDL tuple terimpor waktu=$(date -Is)"
# Tabel seed harness dibuat SEBELUM grant web agar grant
# least-privilege per-tabel mencakupnya (run1: paylist_config
# v2 lahir sesudah grant -> notify v2 401).
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a106-db-v2 mariadb -h127.0.0.1 -uroot a106_v2_iso -e "
  CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64));
  CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64));
  CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64));
  CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT);
  CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT);
  CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL);" || exit 2
printf "CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL)" \
  | root_wg a106_wg_iso || exit 2
# Trigger marker (BINARY byte equality) literal; principal
# kandidat TIDAK dipasang di sini (fresh provisioning sesudah
# fingerprint preflight). db_config web = principal notify saja.
sed -e 's/<schema>/a106_wg_iso/g' -e 's/<log>/paylist_log/g' \
  -e 's/<matched_id>/matched_id_payment/g' \
  -e 's/<writer_user>/a106_writer_wg/g' "$BASE/$TRIGGER" \
  | root_wg
ck "trigger marker audit101-principal-C wg terpasang" $?
sed -e 's/<schema>/a106_v2_iso/g' -e 's/<log>/qris_notif_log/g' \
  -e 's/<matched_id>/matched_id_proforma/g' \
  -e 's/<writer_user>/a106_writer_v2/g' "$BASE/$TRIGGER" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a106-db-v2 mariadb -h127.0.0.1 -uroot
ck "trigger marker audit101-principal-C v2 terpasang" $?
# --- Fresh provisioning composed audit106 ---
cat "$BASE/tls/wg/ca.pem" "$BASE/tls/v2/ca.pem" > "$BASE/gen/ca-bundle.pem"
export A106_WG_HOST=172.39.0.1 A106_WG_PORT=13307 A106_WG_SCHEMA=a106_wg_iso \
  A106_WG_ADMIN_USER=root A106_WG_ADMIN_PW="$ROOT_WG_PW" \
  A106_WG_NOTIFY_PW="$A106_NOTIFY_WG_PW" A106_WG_WRITER_PW="$A106_WR_WG_PW" \
  A106_WG_RO_PW="$A106_RO_WG_PW" A106_WG_WORKER_PW="$A106_WORKER_WG_PW" \
  A106_WG_WEB_PW="$A106_WEB_WG_PW" A106_WG_DEFINER_PW="$A106_DEF_WG_PW" \
  A106_V2_HOST=172.39.0.99 A106_V2_PORT=3306 A106_V2_SCHEMA=a106_v2_iso \
  A106_V2_ADMIN_USER=root A106_V2_ADMIN_PW="$ROOT_V2_PW" \
  A106_V2_NOTIFY_PW="$A106_NOTIFY_V2_PW" A106_V2_WRITER_PW="$A106_WR_V2_PW" \
  A106_V2_RO_PW="$A106_RO_V2_PW" A106_V2_WORKER_PW="$A106_WORKER_V2_PW" \
  A106_V2_WEB_PW="$A106_WEB_V2_PW" A106_V2_DEFINER_PW="$A106_DEF_V2_PW" \
  A106_SSL_CA="$BASE/gen/ca-bundle.pem"
provision106() { python3 "$BASE/provision-a106.py" --candidate-dir "$BASE/candidate" --gate-held "$@"; }
cand_count() {
  { printf "SELECT COUNT(*) FROM mysql.user WHERE User IN ('paylist_notify_wg','a106_writer_wg','a106_ro_wg','a106_worker_wg','a106_web_wg','a106_definer_wg')" | root_wg -N
    printf "SELECT COUNT(*) FROM mysql.user WHERE User IN ('qris_notify_v2','a106_writer_v2','a106_ro_v2','a106_worker_v2','a106_web_v2','a106_definer_v2')" | root_v2 -N
  } | awk '{s+=$1} END {print s+0}'
}
[ "$(cand_count)" = "0" ]
ck "fresh: nol principal kandidat pra-ada kedua billing" $?
if [ "${A106_PRINT_FP:-0}" = "1" ]; then
  provision106 --mode print-fingerprint
  echo "PRINT_FP selesai (eksplorasi ukur fingerprint, nol provisi)"
  exit 0
fi
# Schema drift 1: kolom ekstra WG -> BLOCK sebelum mutasi.
printf "ALTER TABLE a106_wg_iso.payment ADD COLUMN a106_drift INT NULL" | root_wg
provision106 > "$BASE/gen/drift1.log" 2>&1; RC=$?
cat "$BASE/gen/drift1.log"
[ $RC -ne 0 ] && grep -q "fingerprint.*drift" "$BASE/gen/drift1.log" && [ "$(cand_count)" = "0" ]
ck "schema drift kolom WG ditolak fingerprint sebelum mutasi, nol principal tercipta" $?
printf "ALTER TABLE a106_wg_iso.payment DROP COLUMN a106_drift" | root_wg
# Schema drift 2: trigger ekstra v2 -> BLOCK sebelum mutasi WG.
printf "CREATE TRIGGER a106_v2_iso.a106_drift_trg BEFORE INSERT ON a106_v2_iso.proforma FOR EACH ROW SET @a106_drift=1" | root_v2
provision106 > "$BASE/gen/drift2.log" 2>&1; RC=$?
cat "$BASE/gen/drift2.log"
[ $RC -ne 0 ] && grep -q "fingerprint.*drift" "$BASE/gen/drift2.log" && [ "$(cand_count)" = "0" ]
ck "schema drift trigger v2 ditolak fingerprint sebelum mutasi WG, nol principal" $?
printf "DROP TRIGGER a106_v2_iso.a106_drift_trg" | root_v2
# Schema drift 3: constraint/index ekstra WG -> BLOCK.
printf "CREATE INDEX a106_drift_idx ON a106_wg_iso.payment (status)" | root_wg
provision106 > "$BASE/gen/drift3.log" 2>&1; RC=$?
[ $RC -ne 0 ] && grep -q "fingerprint.*drift" "$BASE/gen/drift3.log" && [ "$(cand_count)" = "0" ]
ck "schema drift index/constraint WG ditolak fingerprint sebelum mutasi" $?
printf "DROP INDEX a106_drift_idx ON a106_wg_iso.payment" | root_wg
# Wrong target: skema v2 salah -> BLOCK sebelum mutasi.
A106_V2_SCHEMA=a106_v2_salah provision106 > "$BASE/gen/wrong.log" 2>&1; RC=$?
[ $RC -ne 0 ] && grep -q "wrong target\|!= pin" "$BASE/gen/wrong.log" && [ "$(cand_count)" = "0" ]
ck "wrong target skema v2 ditolak sebelum mutasi, nol principal" $?
# Fresh provisioning sah.
provision106 > "$BASE/gen/provision.log" 2>&1; RC=$?
cat "$BASE/gen/provision.log"
ck "fresh provisioning composed restricted WG 11.8.9 + v2 10.5.28 rc=0" $RC
grep -q "account_locked=True terverifikasi sebelum grant privileged" "$BASE/gen/provision.log"
ck "definer terkunci + terverifikasi SEBELUM grant privileged (log provisi)" $?
[ "$(cand_count)" = "12" ]
ck "12 principal kandidat tercipta (6 per billing, tepat satu host masing-masing)" $?
# Checker exact allowlist kedua billing.
A106_CHECK_PW="$ROOT_WG_PW" python3 "$BASE/check_principals_a106.py" \
  --host 172.39.0.1 --port 13307 --ca "$BASE/tls/wg/ca.pem" --billing wg \
  > "$BASE/gen/check-wg.log" 2>&1; RC=$?
cat "$BASE/gen/check-wg.log"
ck "checker exact allowlist+whitelist+locked eksplisit WG" $RC
A106_CHECK_PW="$ROOT_V2_PW" python3 "$BASE/check_principals_a106.py" \
  --host 172.39.0.99 --port 3306 --ca "$BASE/tls/v2/ca.pem" --billing v2 \
  > "$BASE/gen/check-v2.log" 2>&1; RC=$?
cat "$BASE/gen/check-v2.log"
ck "checker exact allowlist+whitelist+locked eksplisit v2" $RC
# Poison checker: host ekstra persis-nama (generik sah, allowlist tolak).
printf "CREATE USER 'a106_web_wg'@'172.39.%%' IDENTIFIED BY '%s' REQUIRE SSL" "$(pw)" | root_wg
A106_CHECK_PW="$ROOT_WG_PW" python3 "$BASE/check_principals_a106.py" \
  --host 172.39.0.1 --port 13307 --ca "$BASE/tls/wg/ca.pem" --billing wg \
  > "$BASE/gen/poison-host.log" 2>&1; RC=$?
cat "$BASE/gen/poison-host.log"
[ $RC -ne 0 ] && grep -q "allowlist persis" "$BASE/gen/poison-host.log"
ck "poison checker: akun host ekstra ditolak exact allowlist" $?
printf "DROP USER 'a106_web_wg'@'172.39.%%'" | root_wg
# Poison checker: locked state unknown (kunci dihapus dari
# global_priv root iso) -> fail-closed, bukan bool(None).
printf "UPDATE mysql.global_priv SET Priv=JSON_REMOVE(Priv,'$.account_locked') WHERE User='a106_worker_wg' AND Host='172.%%'; FLUSH PRIVILEGES" | root_wg
A106_CHECK_PW="$ROOT_WG_PW" python3 "$BASE/check_principals_a106.py" \
  --host 172.39.0.1 --port 13307 --ca "$BASE/tls/wg/ca.pem" --billing wg \
  > "$BASE/gen/poison-locked.log" 2>&1; RC=$?
cat "$BASE/gen/poison-locked.log"
[ $RC -ne 0 ] && grep -q "account_locked='UNKNOWN'" "$BASE/gen/poison-locked.log"
ck "poison checker: locked unknown ditolak fail-closed" $?
printf "ALTER USER 'a106_worker_wg'@'172.%%' ACCOUNT UNLOCK" | root_wg
A106_CHECK_PW="$ROOT_WG_PW" python3 "$BASE/check_principals_a106.py" \
  --host 172.39.0.1 --port 13307 --ca "$BASE/tls/wg/ca.pem" --billing wg \
  > "$BASE/gen/check-wg2.log" 2>&1; RC=$?
ck "checker WG hijau lagi sesudah poison dibersihkan" $RC
# Rerun provisioning idempoten (state existing exact).
provision106 > "$BASE/gen/provision-rerun.log" 2>&1; RC=$?
ck "rerun provisioning idempoten existing-exact rc=0" $RC
docker run -d --name a106-exec --network a106-net --ip 172.39.0.100 \
  --hostname a106-exec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a106-nonexec --network a106-net --ip 172.39.0.101 \
  --hostname a106-nonexec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a106-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a106-nonexec --format '{{json .Mounts}}')"
setup_users() {
  docker exec "$1" sh -c '
    groupadd -g 1005 a106authority; groupadd -g 1006 a106webgrp
    useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a106op
    useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a106backup
    useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a106web
    mkdir -p /srv/a106/html/functions /srv/a106/sess /srv/a106/harness'
}
setup_common() { # container dbhost notifyuser notifypw dbname cafile dbport
  setup_users "$1" || return 1
  docker cp "$A89/final/bayarQR" "$1:/srv/a106/html/bayarQR" || return 1
  docker cp "$BASE/candidate/finaltree-poin.php" "$1:/srv/a106/html/functions/poin.php" || return 1
  docker cp "$BASE/candidate/finaltree-kontak.php" "$1:/srv/a106/html/functions/kontak.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/containment_b.php" "$1:/srv/a106/html/bayarQR/containment_b.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/containment_release.php" "$1:/srv/a106/html/bayarQR/containment_release.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/release_authority.php" "$1:/srv/a106/html/bayarQR/release_authority.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/qris_apply.php" "$1:/srv/a106/html/bayarQR/qris_apply.php" || return 1
  for f in qris_match.php notify.php first_delivery_guard.php; do
    docker cp "$BASE/$FINAL/bayarQR/$f" "$1:/srv/a106/html/bayarQR/$f" || return 1
  done
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a106/html/csrf.php" || return 1
  cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '$2');
define('DB_USERNAME', '$3');
define('DB_PASSWORD', '$4');
define('DB_NAME', '$5');
\$conn = mysqli_init();
\$conn->ssl_set(null, null, '/srv/a106/html/ca-db.pem', null, null);
\$conn->real_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, $7, null,
    MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
  chmod 600 "$BASE/gen/db_config.php"
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a106/html/db_config.php" || return 1
  docker cp "$6" "$1:/srv/a106/html/ca-db.pem" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a106; chmod 0751 /srv/a106
    find /srv/a106/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
    find /srv/a106/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
    chown 1000:1006 /srv/a106/html/db_config.php; chmod 0640 /srv/a106/html/db_config.php
    chown 1002:1006 /srv/a106/sess; chmod 0700 /srv/a106/sess
    chown root:root /srv/a106/harness; chmod 0755 /srv/a106/harness'
}
setup_common a106-exec 172.39.0.1 paylist_notify_wg "$A106_NOTIFY_WG_PW" a106_wg_iso "$BASE/tls/wg/ca.pem" 13307
ck "setup executor web1002 db_config principal notify wg saja" $?
setup_common a106-nonexec 172.39.0.99 qris_notify_v2 "$A106_NOTIFY_V2_PW" a106_v2_iso "$BASE/tls/v2/ca.pem" 3306
ck "setup non-executor web1002 db_config principal notify v2 saja tanpa provisi" $?
docker exec a106-exec mkdir -p /srv/a106/html/payment /srv/a106/authority/backups || exit 2
docker cp "$A89/final/paylist" a106-exec:/srv/a106/html/paylist || exit 2
docker cp "$BASE/$FINAL/paylist/containment_b.php" a106-exec:/srv/a106/html/paylist/containment_b.php || exit 2
docker cp "$BASE/$FINAL/paylist/containment_release.php" a106-exec:/srv/a106/html/paylist/containment_release.php || exit 2
docker cp "$BASE/$FINAL/paylist/release_authority.php" a106-exec:/srv/a106/html/paylist/release_authority.php || exit 2
docker cp "$BASE/$FINAL/paylist/paylist_apply.php" a106-exec:/srv/a106/html/paylist/paylist_apply.php || exit 2
for f in paylist_match.php first_delivery_guard.php notify.php c2_fence.php disburse_guard.php; do
  docker cp "$BASE/$FINAL/paylist/$f" "a106-exec:/srv/a106/html/paylist/$f" || exit 2
done
docker cp "$BASE/candidate/support/kode_unik_alloc.php" a106-exec:/srv/a106/html/payment/kode_unik_alloc.php || exit 2
docker cp "$BASE/harness.php" a106-exec:/srv/a106/harness/harness.php || exit 2
docker cp "$BASE/tls/wg/ca.pem" a106-exec:/srv/a106/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a106-exec:/srv/a106/authority/ca-v2.pem || exit 2
openssl rand -hex 32 > "$BASE/gen/checkpoint.key"; chmod 600 "$BASE/gen/checkpoint.key"
docker cp "$BASE/gen/checkpoint.key" a106-exec:/srv/a106/authority/checkpoint.key || exit 2
docker exec a106-exec sh -c 'chown 1000:1005 /srv/a106/authority/checkpoint.key; chmod 640 /srv/a106/authority/checkpoint.key'
docker exec a106-exec sh -c '
  chown 1000:1005 /srv/a106/authority /srv/a106/authority/backups /srv/a106/authority/ca-wg.pem /srv/a106/authority/ca-v2.pem
  chmod 0770 /srv/a106/authority /srv/a106/authority/backups
  chmod 0640 /srv/a106/authority/ca-wg.pem /srv/a106/authority/ca-v2.pem
  find /srv/a106/html/paylist /srv/a106/html/payment -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a106/html/paylist /srv/a106/html/payment -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chmod 0644 /srv/a106/harness/harness.php'
echo "sha256 overlay gabungan:"; sha256sum "$BASE/$FINAL/paylist/release_authority.php" "$BASE/$FINAL/bayarQR/release_authority.php" "$BASE/$FINAL/paylist/paylist_apply.php" "$BASE/harness.php"
echo "lint PHP tree gabungan+harness:"
docker exec a106-exec sh -c 'fail=0; for f in /srv/a106/html/bayarQR/*.php /srv/a106/html/paylist/*.php /srv/a106/harness/harness.php /srv/a106/html/functions/poin.php /srv/a106/html/functions/kontak.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree audit101-principal+harness" $?
docker exec a106-nonexec sh -c 'test ! -e /srv/a106/paylist-release-authority.json && test ! -e /srv/a106/authority && test ! -e /srv/a106/html/paylist'
ck "non-executor tanpa config/journal/lock/CA/tree paylist" $?
start_web() {
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1002 --regid=1006 \
    --clear-groups --no-new-privs php -d session.save_path=/srv/a106/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a106/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done
  return 1
}
start_web a106-exec 18757; ck "web SAPI executor hidup uid1002 gid1006" $?
start_web a106-nonexec 18758; ck "web SAPI non-executor hidup uid1002 gid1006" $?
python3 "$BASE/gen-config.py" "$BASE/gen/config.json" 0 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a106-exec:/srv/a106/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a106-exec sh -c 'chown 1000:1005 /srv/a106/paylist-release-authority.json; chmod 0640 /srv/a106/paylist-release-authority.json'
OUT=$(docker exec a106-exec sh -c 'cd /srv/a106/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal+anchor operator config disabled" $?; has "$OUT" '"ok":true' || exit 2
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/gen-config.py" "$BASE/gen/config.json" 0 0 0 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a106-exec:/srv/a106/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a106-exec sh -c 'chown 1000:1005 /srv/a106/paylist-release-authority.json; chmod 0640 /srv/a106/paylist-release-authority.json'
python3 - "$BASE/gen/sink.json" "$BASE/gen/checkpoint.key" "$GEN" "$BASE/gen/cp.jsonl" <<'PYEOF2'
import json, sys
cfg = {"authority_id": "audit106-target-staging-executor-host-only",
       "genesis_sha256": sys.argv[3],
       "hmac_key_hex": open(sys.argv[2]).read().strip(),
       "store_path": sys.argv[4], "bind": "172.39.0.1", "port": 18999,
       "provisioning": {"mode": "bootstrap_genesis",
                        "provision_id": "prov-a106-topup-01",
                        "authority_id": "audit106-target-staging-executor-host-only",
                        "genesis_sha256": sys.argv[3]}}
open(sys.argv[1], "w").write(json.dumps(cfg))
PYEOF2
chmod 600 "$BASE/gen/sink.json"
python3 "$BASE/candidate/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink.log" 2>&1 &
SINK_PID=$!
for i in $(seq 1 50); do grep -q listening "$BASE/gen/sink.log" && break; sleep 0.2; done
grep -q listening "$BASE/gen/sink.log"; ck "sink checkpoint CAS hidup host iso 172.39.0.1:18999" $?
python3 "$BASE/candidate/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink2.log" 2>&1
[ $? -ne 0 ] && grep -q "writer lain" "$BASE/gen/sink2.log"
ck "sink writer kedua store sama BLOCK flock" $?
docker exec a106-exec php -r 'foreach ([18999,13307] as $p) { $s=@fsockopen("172.39.0.1",$p,$e,$es,3); echo "diag gateway:$p ".($s?"terhubung":"gagal $e $es")."\n"; if($s) fclose($s); }'
for _try in 1 2 3; do
OUT=$(docker exec a106-exec sh -c 'cd /srv/a106/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --checkpoint-recover --actor=Izzudin')
echo "checkpoint-recover genesis disabled percobaan $_try: $OUT"
printf '%s' "$OUT" | grep -q '"checkpoint_pushed":1' && break
sleep 3
done
grep -q listening "$BASE/gen/sink.log" && tail -3 "$BASE/gen/sink.log"
has "$OUT" '"ok":true' && has "$OUT" '"checkpoint_pushed":1'
ck "genesis tercheckpoint via recovery disabled pushed1" $?; has "$OUT" '"ok":true' || exit 2
[ -f "$BASE/gen/cp.jsonl.established.json" ] && [ "$(stat -c %a "$BASE/gen/cp.jsonl.established.json")" = "600" ]
ck "marker established sink audit94 persisten 0600 sesudah ack genesis" $?
python3 "$BASE/gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" established >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a106-exec:/srv/a106/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a106-exec sh -c 'chown 1000:1005 /srv/a106/paylist-release-authority.json; chmod 0640 /srv/a106/paylist-release-authority.json'
echo "stat provisi executor (mode uid gid path):"
docker exec a106-exec stat -c '%a %u %g %n' /srv/a106 /srv/a106/authority \
  /srv/a106/paylist-release-authority.json /srv/a106/authority/release.lock \
  /srv/a106/authority/cross-audit.jsonl /srv/a106/authority/checkpoint.key /srv/a106/html/db_config.php
docker exec -e A106_ADMIN_WG_PW -e A106_ADMIN_V2_PW -e A106_NOTIFY_SECRET \
  -e A106_NOTIFY_WG_PW -e A106_NOTIFY_V2_PW -e A106_WR_WG_PW -e A106_WR_V2_PW \
  -e A106_WORKER_WG_PW -e A106_WORKER_V2_PW -e A106_WEB_WG_PW -e A106_WEB_V2_PW \
  -e A106_DEF_WG_PW -e A106_DEF_V2_PW \
  a106-exec php /srv/a106/harness/harness.php \
  > "$BASE/gen/harness.log" 2>&1
RC=$?; HRC=$RC
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
# --- Rollback-park + HTTP park + rerun pulih ---
LED0=$(printf "SELECT COUNT(*) FROM pemasukan_hotspot WHERE idtrx='A106-T1'" | root_wg -N a106_wg_iso)
provision106 --mode park > "$BASE/gen/park.log" 2>&1; RC=$?
cat "$BASE/gen/park.log"
ck "rollback-park composed rc=0 kedua billing" $RC
cat > "$BASE/gen/probe.php" <<'PHP'
<?php
$secret = (string)getenv('A106_NOTIFY_SECRET');
$amt = 50461;
$body = json_encode(['type'=>'payment','device'=>'A106',
  'pkg'=>'com.gojek.gopaymerchant','dedupe_key'=>'A106-E1',
  'title'=>'GoPay Merchant',
  'text'=>'Rp' . number_format($amt, 0, ',', '.') . ' di Intermedia Network Solution.',
  'amount'=>$amt,'notif_time'=>'2026-12-19 12:00:00']);
$s = fsockopen('127.0.0.1', 18757);
fwrite($s, "POST /paylist/notify.php HTTP/1.1\r\nHost: x\r\n"
  . "Content-Type: application/json\r\nX-QRIS-Secret: $secret\r\n"
  . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
$raw = stream_get_contents($s); fclose($s);
preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m);
echo ($m[1] ?? '0') . "\n";
PHP
docker cp "$BASE/gen/probe.php" a106-exec:/srv/a106/harness/probe.php
CODE=$(docker exec -e A106_NOTIFY_SECRET a106-exec php /srv/a106/harness/probe.php)
LED1=$(printf "SELECT COUNT(*) FROM pemasukan_hotspot WHERE idtrx='A106-T1'" | root_wg -N a106_wg_iso)
echo "probe duplikat saat park HTTP=$CODE ledger $LED0->$LED1"
[ "$CODE" != "200" ] && [ "$LED0" = "$LED1" ]
ck "rollback-park: duplikat HTTP park (bukan ACK palsu), nol kredit" $?
provision106 > "$BASE/gen/provision-restore.log" 2>&1; RC=$?
ck "rerun provisioning sesudah park pulih rc=0" $RC
CODE=$(docker exec -e A106_NOTIFY_SECRET a106-exec php /srv/a106/harness/probe.php)
LED2=$(printf "SELECT COUNT(*) FROM pemasukan_hotspot WHERE idtrx='A106-T1'" | root_wg -N a106_wg_iso)
echo "probe duplikat sesudah pulih HTTP=$CODE ledger $LED1->$LED2"
[ "$CODE" = "200" ] && [ "$LED1" = "$LED2" ]
ck "sesudah pulih duplikat ACK 200 lagi, nol kredit kedua" $?
docker exec a106-nonexec sh -c 'test ! -e /srv/a106/paylist-release-authority.json && test ! -e /srv/a106/authority'
ck "non-executor tetap tanpa provisi akhir" $?
# Item3 interupsi: state parsial (principal hilang) + drift
# fingerprint (tabel ekstra) -> provision BLOCK, recover-park
# containment tetap jalan + terverifikasi kedua billing.
printf "DROP USER 'a106_web_v2'@'172.%%'" | root_v2
printf "CREATE TABLE a106_wg_iso.a106_partial_probe (id INT)" | root_wg
provision106 > "$BASE/gen/partial.log" 2>&1; RC=$?
cat "$BASE/gen/partial.log"
[ $RC -ne 0 ]
ck "state parsial+drift: provision BLOCK sebelum mutasi" $?
provision106 --mode recover-park > "$BASE/gen/recover-park.log" 2>&1; RC=$?
cat "$BASE/gen/recover-park.log"
ck "recover-park containment parsial rc=0 terverifikasi" $RC
grep -q "RECOVER-PARKED terverifikasi" "$BASE/gen/recover-park.log"
ck "recover-park kedua billing terverifikasi efektif" $?
LOCKED=$(printf "SELECT COUNT(*) FROM mysql.global_priv WHERE User IN ('paylist_notify_wg','a106_writer_wg','a106_ro_wg','a106_worker_wg','a106_web_wg','a106_definer_wg') AND JSON_EXTRACT(Priv,'$.account_locked')=true" | root_wg -N)
echo "principal wg terkunci sesudah recover-park=$LOCKED/6"
[ "$LOCKED" = "6" ]
ck "recover-park: semua principal WG terkunci efektif" $?
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a106-exec --filter name=a106-nonexec \
  --filter name=a106-db-v2 -q | wc -l)
LEFTN=$(docker network ls --filter name=a106-net -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
[ -e "$BASE/wg-schema.sql" ] && LEFTF=1
[ -e "/var/tmp/audit106-wgdata" ] && LEFTF=1
kill -0 "$WG_PID" 2>/dev/null && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT106 composed PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL rc=$HRC) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] && [ "$HRC" = "0" ] || exit 1
exit 0
