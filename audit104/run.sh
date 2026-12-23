#!/bin/bash
# Audit104-A target-version rehearsal — laptopgrt2 iso saja.
# WG MariaDB 11.8.9 binary host disposable (datadir sendiri,
# bind gateway iso 172.37.0.1:13306), v2 docker 10.5.28.
# Basis principal-run audit102; delta langsung diganti M1
# audit103 terpin (migrate-a104.py). Produksi tidak dimutasi,
# staging live hanya dump skema --no-data, nol baris pelanggan,
# nol outbox dispatch.
# 2 DB MariaDB TLS terpisah (wg gateway .1:13306 / v2 .99), executor
# .100 kedua tree + authority, non-executor .101 bayarQR saja
# tanpa provisi. Web SAPI uid1002/gid1006 disjoint operator
# 1000/backup1001/grup authority1005. Tree: audit89 final +
# final gabungan audit101-principal rerun = checkpoint merged-final
# (authority audit94 identik c88fd4d1, checkpoint bootstrap audit94 + scan
# audit85-handoff) + WG paylist_apply 23e5c561. Sink CAS
# checkpoint_sink.py audit94 e27e9963 di host iso 172.37.0.1:18997,
# genesis tercheckpoint via recovery disabled sebelum enable
# iso. Release OFF di luar iso.
# Secret acak per run, tidak dicetak, dibuang cleanup.
# Produksi/deV2/device tidak disentuh.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit104-work
FINAL=candidate/final
TRIGGER=candidate/marker_guard_trigger.sql
echo "MODE=audit104-target-version"
A91BASE=/root/audit91-composed-work
A89=/root/audit89-work
for f in harness.php gen-config.py migrate-a104.py principal-delta-audit101.sql candidate/finaltree-poin.php \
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
export A104_RO_WG_PW=$(pw) A104_WR_WG_PW=$(pw) A104_RO_V2_PW=$(pw) A104_WR_V2_PW=$(pw)
export A104_ADMIN_WG_PW=$(pw) A104_ADMIN_V2_PW=$(pw)
export A104_NOTIFY_WG_PW=$(pw) A104_NOTIFY_V2_PW=$(pw)
export A104_DEF_WG_PW=$(pw) A104_DEF_V2_PW=$(pw)
export A104_NOTIFY_SECRET=$(pw)
SINK_PID=""; WG_PID=""
cleanup() {
  [ -n "$SINK_PID" ] && kill "$SINK_PID" >/dev/null 2>&1
  docker rm -f a104-exec a104-nonexec a104-db-v2 >/dev/null 2>&1
  if [ -n "$WG_PID" ] && kill -0 "$WG_PID" 2>/dev/null; then
    kill "$WG_PID" >/dev/null 2>&1
    for i in $(seq 1 30); do kill -0 "$WG_PID" 2>/dev/null || break; sleep 1; done
    kill -9 "$WG_PID" >/dev/null 2>&1
  fi
  docker network rm a104-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/wg-schema.sql" "/var/tmp/audit104-wgdata" "/var/tmp/audit104-wgtmp" /var/tmp/audit104-wgtls
  true
}
trap cleanup EXIT
cleanup
docker network create --subnet 172.37.0.0/16 a104-net >/dev/null || exit 2
echo "network iso a104-net 172.37.0.0/16 dibuat (staging-net tidak diubah)"
mkdir -p "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/gen"; chmod 700 "$BASE/gen"
echo "AUDIT104-A target-version mulai waktu=$(date -Is) host=$(hostname)"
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
mk_tls "$BASE/tls/wg" 172.37.0.1 a104-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.37.0.99 a104-db-v2 || exit 2
start_db() {
  docker run -d --name "$1" --network a104-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    "$7" --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a104-db-v2 172.37.0.99 a104-db-v2 10402 "$BASE/tls/v2" "$ROOT_V2_PW" mariadb:10.5.28 || exit 2
echo "image v2: $(docker image inspect mariadb:10.5.28 --format '{{.Id}} {{json .RepoDigests}}')"
echo "binary wg host: $(mariadbd --version)"
# WG disposable dari binary host 11.8.9 persis staging: datadir
# sendiri, bind hanya gateway network iso, TLS SAN 172.37.0.1,
# collation server uca1400 seperti staging (campuran tabel).
mkdir -p "/var/tmp/audit104-wgdata" "/var/tmp/audit104-wgtmp" /var/tmp/audit104-wgtls
chown -R mysql:mysql "/var/tmp/audit104-wgdata" "/var/tmp/audit104-wgtmp" /var/tmp/audit104-wgtls
mkdir -p /var/tmp/audit104-wgtls
cp "$BASE/tls/wg/ca.pem" "$BASE/tls/wg/server-cert.pem" "$BASE/tls/wg/server-key.pem" /var/tmp/audit104-wgtls/
chown -R mysql:mysql /var/tmp/audit104-wgtls; chmod 700 /var/tmp/audit104-wgtls
chmod 600 /var/tmp/audit104-wgtls/server-key.pem
chmod 700 "/var/tmp/audit104-wgdata"
mariadb-install-db --no-defaults --user=mysql --datadir="/var/tmp/audit104-wgdata" \
  --auth-root-authentication-method=normal --skip-test-db \
  > "$BASE/gen/wg-install.log" 2>&1 || { cat "$BASE/gen/wg-install.log"; exit 2; }
mariadbd --no-defaults --user=mysql --datadir="/var/tmp/audit104-wgdata" \
  --socket=/var/tmp/audit104-wgtmp/wg.sock --pid-file=/var/tmp/audit104-wgtmp/wg.pid \
  --tmpdir="/var/tmp/audit104-wgtmp" --bind-address=172.37.0.1 --port=13306 \
  --server-id=10401 --skip-name-resolve \
  --character-set-server=utf8mb4 \
  --collation-server=utf8mb4_uca1400_ai_ci \
  --sql-mode=STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION \
  --default-time-zone='+07:00' \
  --ssl-ca=/var/tmp/audit104-wgtls/ca.pem --ssl-cert=/var/tmp/audit104-wgtls/server-cert.pem \
  --ssl-key=/var/tmp/audit104-wgtls/server-key.pem \
  --innodb-buffer-pool-size=64M --performance-schema=OFF \
  --max-connections=40 --log-error="$BASE/gen/wg-error.log" &
WG_PID=$!
root_wg() { MYSQL_PWD="$ROOT_WG_PW" mariadb --no-defaults -h172.37.0.1 -P13306 -uroot \
  --ssl-ca="$BASE/tls/wg/ca.pem" --ssl-verify-server-cert "$@"; }
root_v2() { MYSQL_PWD="$ROOT_V2_PW" mariadb --no-defaults -h172.37.0.99 -uroot \
  --ssl-ca="$BASE/tls/v2/ca.pem" --ssl-verify-server-cert "$@"; }
wait_db() {
  for i in $(seq 1 120); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}
for i in $(seq 1 120); do
  mariadb --no-defaults --socket=/var/tmp/audit104-wgtmp/wg.sock -uroot \
    -N -e "SELECT 1" >/dev/null 2>&1 && break; sleep 1; done
printf "ALTER USER 'root'@'localhost' IDENTIFIED BY '%s'; CREATE USER 'root'@'172.%%' IDENTIFIED BY '%s' REQUIRE SSL; GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%%' WITH GRANT OPTION; CREATE USER 'root'@'192.168.%%' IDENTIFIED BY '%s' REQUIRE SSL; GRANT ALL PRIVILEGES ON *.* TO 'root'@'192.168.%%' WITH GRANT OPTION; FLUSH PRIVILEGES;" \
  "$ROOT_WG_PW" "$ROOT_WG_PW" "$ROOT_WG_PW" | mariadb --no-defaults \
  --socket=/var/tmp/audit104-wgtmp/wg.sock -uroot || exit 2
# root awal tanpa kata sandi hanya via socket datadir disposable;
# sesudah baris di atas root wajib kata sandi acak (TCP wajib TLS).
printf 'SELECT VERSION()' | root_wg >/dev/null 2>&1
ck "DB wg iso TLS hidup binary host 11.8.9 172.37.0.1:13306" $?
printf 'SELECT VERSION(),@@server_id,@@hostname,@@collation_server' | root_wg
wait_db a104-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso TLS hidup 172.37.0.99" $?
printf 'SELECT VERSION(),@@server_id,@@hostname,@@collation_server' | root_v2
printf "CREATE DATABASE a104_wg_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
  CREATE USER 'a104_admin_wg'@'172.%%' IDENTIFIED BY '%s';
  GRANT ALL PRIVILEGES ON a104_wg_iso.* TO 'a104_admin_wg'@'172.%%';
  CREATE USER 'a104_ro_wg'@'172.%%' IDENTIFIED BY '%s' REQUIRE SSL;
  GRANT SELECT ON a104_wg_iso.* TO 'a104_ro_wg'@'172.%%';
  CREATE USER 'a104_writer_wg'@'172.%%' IDENTIFIED BY '%s' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a104_wg_iso.* TO 'a104_writer_wg'@'172.%%';
  FLUSH PRIVILEGES;" "$A104_ADMIN_WG_PW" "$A104_RO_WG_PW" "$A104_WR_WG_PW" \
  | root_wg || exit 2
echo "definer wg TIDAK dibuat runner: provisi oleh M1 migrate-a104"
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a104-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE DATABASE a104_v2_iso;
  CREATE USER 'a104_admin_v2'@'172.%' IDENTIFIED BY '$A104_ADMIN_V2_PW';
  GRANT ALL PRIVILEGES ON a104_v2_iso.* TO 'a104_admin_v2'@'172.%';
  CREATE USER 'a104_ro_v2'@'172.%' IDENTIFIED BY '$A104_RO_V2_PW' REQUIRE SSL;
  GRANT SELECT ON a104_v2_iso.* TO 'a104_ro_v2'@'172.%';
  CREATE USER 'a104_writer_v2'@'172.%' IDENTIFIED BY '$A104_WR_V2_PW' REQUIRE SSL;
  GRANT SELECT,INSERT,UPDATE,DELETE ON a104_v2_iso.* TO 'a104_writer_v2'@'172.%';
  FLUSH PRIVILEGES;" || exit 2
mariadb-dump -uroot --no-data --no-tablespaces --skip-triggers \
  warganet_staging > "$BASE/wg-schema.sql" || { echo "GAGAL dump skema staging"; exit 2; }
sed -i -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' "$BASE/wg-schema.sql"
chmod 600 "$BASE/wg-schema.sql"
echo "wg-schema.sql (dump skema saja --no-data) sha256=$(sha256sum "$BASE/wg-schema.sql" | cut -d' ' -f1) baris=$(wc -l < "$BASE/wg-schema.sql")"
root_wg a104_wg_iso < "$BASE/wg-schema.sql" || { echo "GAGAL impor skema wg"; exit 2; }
root_wg a104_wg_iso < "$BASE/candidate/topup-ddl.sql" || { echo "GAGAL DDL topup varchar wg iso"; exit 2; }
printf "SELECT COLUMN_TYPE,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='a104_wg_iso' AND TABLE_NAME='paylist_log' AND COLUMN_NAME='matched_id_pelanggan'" | root_wg -N
printf "SELECT TABLE_COLLATION,COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='a104_wg_iso' GROUP BY 1" | root_wg -N
echo "DDL topup audit101-principal terpasang wg iso saja"
sed 's/utf8mb4_uca1400_ai_ci/utf8mb4_general_ci/g' "$DEV2_SCHEMA" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a104-db-v2 mariadb -h127.0.0.1 -uroot a104_v2_iso \
  || { echo "GAGAL impor skema deV2"; exit 2; }
docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a104-db-v2 mariadb -h127.0.0.1 -uroot a104_v2_iso \
  < "$BASE/candidate/qris-release-ddl.sql" || { echo "GAGAL DDL tuple qris"; exit 2; }
echo "skema wg staging + v2 deV2 + DDL tuple terimpor waktu=$(date -Is)"
# Tabel seed harness dibuat SEBELUM grant web agar grant
# least-privilege per-tabel mencakupnya (run1: paylist_config
# v2 lahir sesudah grant -> notify v2 401).
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a104-db-v2 mariadb -h127.0.0.1 -uroot a104_v2_iso -e "
  CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64));
  CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64));
  CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64));
  CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT);
  CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT);
  CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL);" || exit 2
printf "CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL)" \
  | root_wg a104_wg_iso || exit 2
# Principal notify audit94 + trigger marker audit101-principal-C
# (BINARY byte equality) diterapkan LITERAL
# dari notify_principal.sql / marker_guard_trigger.sql (sed
# placeholder schema/host/password/writer/matched_id saja).
# Pool web umum tidak dibuat: db_config = principal notify.
sed -n '/=== Warganet/,/=== v2New/p' "$BASE/candidate/notify_principal.sql" \
  | sed -e "s/<schema_wg>/a104_wg_iso/g" -e "s/<host>/172.%/g" \
        -e "s/<dari-secret-store>/$A104_NOTIFY_WG_PW/g" \
  | root_wg
ck "principal notify wg audit94 literal (tanpa ops/DELETE/DDL)" $?
sed -n '/=== v2New/,$p' "$BASE/candidate/notify_principal.sql" \
  | sed -e "s/<schema_v2>/a104_v2_iso/g" -e "s/<host>/172.%/g" \
        -e "s/<dari-secret-store>/$A104_NOTIFY_V2_PW/g" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a104-db-v2 mariadb -h127.0.0.1 -uroot
ck "principal notify v2 audit94 literal (konsumsi release dicabut)" $?
sed -e 's/<schema>/a104_wg_iso/g' -e 's/<log>/paylist_log/g' \
  -e 's/<matched_id>/matched_id_payment/g' \
  -e 's/<writer_user>/a104_writer_wg/g' "$BASE/$TRIGGER" \
  | root_wg
ck "trigger marker audit101-principal-C wg terpasang" $?
sed -e 's/<schema>/a104_v2_iso/g' -e 's/<log>/qris_notif_log/g' \
  -e 's/<matched_id>/matched_id_proforma/g' \
  -e 's/<writer_user>/a104_writer_v2/g' "$BASE/$TRIGGER" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a104-db-v2 mariadb -h127.0.0.1 -uroot
ck "trigger marker audit101-principal-C v2 terpasang" $?
# Keadaan existing A101 (pra-M1): view definer writer + INSERT
# watch langsung notify (celah R2 lama) kedua billing.
[ "$(sha256sum "$BASE/principal-delta-audit101.sql" | cut -d' ' -f1)" = \
  "6322cb9c020490d93bcf4aaaacedf59202a79dc0a334ec8f314c5d533da38797" ] \
  || { echo "GAGAL hash delta A101"; exit 2; }
sed -n '/=== Warganet ===/,/=== v2New ===/p' "$BASE/principal-delta-audit101.sql" \
  | sed -e "s/<schema_wg>/a104_wg_iso/g" -e "s/<host>/172.%/g" \
        -e "s/DEFINER='<writer_wg>'@'<writer_host>'/DEFINER='a104_writer_wg'@'172.%'/g" \
  | root_wg
ck "existing A101 wg terpasang (view writer + INSERT watch langsung)" $?
sed -n '/=== v2New ===/,$p' "$BASE/principal-delta-audit101.sql" \
  | sed -e "s/<schema_v2>/a104_v2_iso/g" -e "s/<host>/172.%/g" \
        -e "s/DEFINER='<writer_v2>'@'<writer_host>'/DEFINER='a104_writer_v2'@'172.%'/g" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a104-db-v2 mariadb -h127.0.0.1 -uroot
ck "existing A101 v2 terpasang" $?
# --- Migrasi M1 audit103 terpin audit104-A ---
cat "$BASE/tls/wg/ca.pem" "$BASE/tls/v2/ca.pem" > "$BASE/gen/ca-bundle.pem"
export A103_WG_HOST=172.37.0.1 A103_WG_PORT=13306 A103_WG_SCHEMA=a104_wg_iso \
  A103_WG_ADMIN_USER=root A103_WG_ADMIN_PW="$ROOT_WG_PW" \
  A103_WG_WRITER_USER=a104_writer_wg A103_WG_DEFINER_USER=a104_definer_wg \
  A103_WG_DEFINER_PW="$A104_DEF_WG_PW" \
  A103_V2_HOST=172.37.0.99 A103_V2_PORT=3306 A103_V2_SCHEMA=a104_v2_iso \
  A103_V2_ADMIN_USER=root A103_V2_ADMIN_PW="$ROOT_V2_PW" \
  A103_V2_WRITER_USER=a104_writer_v2 A103_V2_DEFINER_USER=a104_definer_v2 \
  A103_V2_DEFINER_PW="$A104_DEF_V2_PW" \
  A103_NOTIFY_HOST_PATTERN='172.%' A103_DEFINER_HOST_PATTERN='172.%' \
  A103_SSL_CA="$BASE/gen/ca-bundle.pem"
grants_hash() {
  { printf "SHOW GRANTS FOR 'paylist_notify_wg'@'172.%%'" | root_wg -N
    printf "SHOW GRANTS FOR 'qris_notify_v2'@'172.%%'" | root_v2 -N
  } | sed -E "s/IDENTIFIED BY PASSWORD '[^']*'/IDENTIFIED BY PASSWORD 'x'/" \
    | sha256sum | cut -d' ' -f1
}
GH0=$(grants_hash); echo "grants notify pra-negatif sha256=$GH0"
migrate104() { _d="$1"; shift; python3 "$BASE/migrate-a104.py" --candidate-dir "$_d" --gate-held "$@"; }
# Tamper 1: berkas diubah + hash manifest dihitung ulang konsisten.
cp -r "$BASE/candidate" "$BASE/gen/cand-tamper"
echo "-- tamper audit104" >> "$BASE/gen/cand-tamper/principal-delta.sql"
python3 - "$BASE/gen/cand-tamper" <<'PY'
import hashlib, os, sys
d = sys.argv[1]; lines = []
for line in open(os.path.join(d, "hashes-final.txt")):
    want, rel = line.split(None, 1); rel = rel.strip()
    p = os.path.join(d, rel.removeprefix("./"))
    lines.append("%s  %s" % (hashlib.sha256(open(p, "rb").read()).hexdigest(), rel))
open(os.path.join(d, "hashes-final.txt"), "w").write("\n".join(lines) + "\n")
PY
migrate104 "$BASE/gen/cand-tamper" > "$BASE/gen/tamper1.log" 2>&1; RC=$?
cat "$BASE/gen/tamper1.log"
[ $RC -ne 0 ] && grep -q "pin manifest digest beda" "$BASE/gen/tamper1.log" \
  && [ "$(grants_hash)" = "$GH0" ]
ck "tamper manifest konsisten-internal ditolak pin digest, grants utuh" $?
# Tamper 2: manifest kosong.
cp -r "$BASE/candidate" "$BASE/gen/cand-empty"; : > "$BASE/gen/cand-empty/hashes-final.txt"
migrate104 "$BASE/gen/cand-empty" > "$BASE/gen/tamper2.log" 2>&1; RC=$?
[ $RC -ne 0 ] && grep -q "pin manifest" "$BASE/gen/tamper2.log" \
  && [ "$(grants_hash)" = "$GH0" ]
ck "manifest kosong ditolak, grants utuh" $?
# Tamper 3: path ekstra konsisten.
cp -r "$BASE/candidate" "$BASE/gen/cand-extra"
echo x > "$BASE/gen/cand-extra/ekstra.sql"
python3 - "$BASE/gen/cand-extra" <<'PY'
import hashlib, os, sys
d = sys.argv[1]
h = hashlib.sha256(open(os.path.join(d, "ekstra.sql"), "rb").read()).hexdigest()
open(os.path.join(d, "hashes-final.txt"), "a").write("%s  ./ekstra.sql\n" % h)
PY
migrate104 "$BASE/gen/cand-extra" > "$BASE/gen/tamper3.log" 2>&1; RC=$?
[ $RC -ne 0 ] && grep -q "pin manifest" "$BASE/gen/tamper3.log" \
  && [ "$(grants_hash)" = "$GH0" ]
ck "manifest path ekstra ditolak pin, grants utuh" $?
rm -rf "$BASE/gen/cand-tamper" "$BASE/gen/cand-empty" "$BASE/gen/cand-extra"
# Wrong target 1: WG diarahkan ke server v2 (versi/server_id beda).
A103_WG_HOST=172.37.0.99 A103_WG_PORT=3306 A103_WG_ADMIN_PW="$ROOT_V2_PW" \
  migrate104 "$BASE/candidate" > "$BASE/gen/wrong1.log" 2>&1; RC=$?
cat "$BASE/gen/wrong1.log"
[ $RC -ne 0 ] && grep -q "wrong target" "$BASE/gen/wrong1.log" \
  && [ "$(grants_hash)" = "$GH0" ]
ck "wrong target versi/server WG->v2 ditolak sebelum mutasi, grants utuh" $?
# Wrong target 2: skema v2 salah (WG benar; preflight dua billing
# wajib menolak sebelum WG dimutasi).
A103_V2_SCHEMA=a104_v2_salah migrate104 "$BASE/candidate" \
  > "$BASE/gen/wrong2.log" 2>&1; RC=$?
[ $RC -ne 0 ] && grep -q "wrong target" "$BASE/gen/wrong2.log" \
  && [ "$(grants_hash)" = "$GH0" ]
ck "wrong target skema v2 ditolak sebelum mutasi WG, grants utuh" $?
# Migrasi M1 sah existing A101 -> A102 di versi target.
migrate104 "$BASE/candidate" --manifest-out "$BASE/gen/manifest-a104.json" \
  > "$BASE/gen/migrate.log" 2>&1; RC=$?
cat "$BASE/gen/migrate.log"
ck "migrasi M1 existing A101->A102 WG 11.8.9 + v2 10.5.28 rc=0" $RC
NPC=$(grep -c "PASS post" "$BASE/gen/migrate.log" || true)
echo "postcondition M1 PASS lines=$NPC FAIL lines=$(grep -c 'FAIL post' "$BASE/gen/migrate.log" || true)"
[ "$NPC" -gt 80 ] && ! grep -q "FAIL post" "$BASE/gen/migrate.log"
ck "postcondition M1 hijau kedua billing ($NPC PASS)" $?
migrate104 "$BASE/candidate" > "$BASE/gen/migrate-rerun.log" 2>&1; RC=$?
ck "rerun M1 idempoten already-revoked aman" $RC
docker run -d --name a104-exec --network a104-net --ip 172.37.0.100 \
  --hostname a104-exec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
docker run -d --name a104-nonexec --network a104-net --ip 172.37.0.101 \
  --hostname a104-nonexec --memory=192m -e TZ=Asia/Jakarta \
  --entrypoint sleep html-v2-php8:latest infinity >/dev/null || exit 2
echo "mounts exec=$(docker inspect a104-exec --format '{{json .Mounts}}') nonexec=$(docker inspect a104-nonexec --format '{{json .Mounts}}')"
setup_users() {
  docker exec "$1" sh -c '
    groupadd -g 1005 a104authority; groupadd -g 1006 a104webgrp
    useradd -u 1000 -g 1005 -M -s /usr/sbin/nologin a104op
    useradd -u 1001 -g 1005 -M -s /usr/sbin/nologin a104backup
    useradd -u 1002 -g 1006 -M -s /usr/sbin/nologin a104web
    mkdir -p /srv/a104/html/functions /srv/a104/sess /srv/a104/harness'
}
setup_common() { # container dbhost notifyuser notifypw dbname cafile dbport
  setup_users "$1" || return 1
  docker cp "$A89/final/bayarQR" "$1:/srv/a104/html/bayarQR" || return 1
  docker cp "$BASE/candidate/finaltree-poin.php" "$1:/srv/a104/html/functions/poin.php" || return 1
  docker cp "$BASE/candidate/finaltree-kontak.php" "$1:/srv/a104/html/functions/kontak.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/containment_b.php" "$1:/srv/a104/html/bayarQR/containment_b.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/containment_release.php" "$1:/srv/a104/html/bayarQR/containment_release.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/release_authority.php" "$1:/srv/a104/html/bayarQR/release_authority.php" || return 1
  docker cp "$BASE/$FINAL/bayarQR/qris_apply.php" "$1:/srv/a104/html/bayarQR/qris_apply.php" || return 1
  for f in qris_match.php notify.php first_delivery_guard.php; do
    docker cp "$BASE/$FINAL/bayarQR/$f" "$1:/srv/a104/html/bayarQR/$f" || return 1
  done
  cat > "$BASE/gen/csrf.php" <<'PHP'
<?php
function csrf_token() { return $_SESSION['csrf_token'] ?? ''; }
function csrf_token_valid() { return hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? '')); }
PHP
  docker cp "$BASE/gen/csrf.php" "$1:/srv/a104/html/csrf.php" || return 1
  cat > "$BASE/gen/db_config.php" <<PHP
<?php
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
define('DB_HOST', '$2');
define('DB_USERNAME', '$3');
define('DB_PASSWORD', '$4');
define('DB_NAME', '$5');
\$conn = mysqli_init();
\$conn->ssl_set(null, null, '/srv/a104/html/ca-db.pem', null, null);
\$conn->real_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, $7, null,
    MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
if (\$conn->connect_error) { die('db iso gagal'); }
PHP
  chmod 600 "$BASE/gen/db_config.php"
  docker cp "$BASE/gen/db_config.php" "$1:/srv/a104/html/db_config.php" || return 1
  docker cp "$6" "$1:/srv/a104/html/ca-db.pem" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"
  docker exec "$1" sh -c '
    chown 1000:1005 /srv/a104; chmod 0751 /srv/a104
    find /srv/a104/html -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
    find /srv/a104/html -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
    chown 1000:1006 /srv/a104/html/db_config.php; chmod 0640 /srv/a104/html/db_config.php
    chown 1002:1006 /srv/a104/sess; chmod 0700 /srv/a104/sess
    chown root:root /srv/a104/harness; chmod 0755 /srv/a104/harness'
}
setup_common a104-exec 172.37.0.1 paylist_notify_wg "$A104_NOTIFY_WG_PW" a104_wg_iso "$BASE/tls/wg/ca.pem" 13306
ck "setup executor web1002 db_config principal notify wg saja" $?
setup_common a104-nonexec 172.37.0.99 qris_notify_v2 "$A104_NOTIFY_V2_PW" a104_v2_iso "$BASE/tls/v2/ca.pem" 3306
ck "setup non-executor web1002 db_config principal notify v2 saja tanpa provisi" $?
docker exec a104-exec mkdir -p /srv/a104/html/payment /srv/a104/authority/backups || exit 2
docker cp "$A89/final/paylist" a104-exec:/srv/a104/html/paylist || exit 2
docker cp "$BASE/$FINAL/paylist/containment_b.php" a104-exec:/srv/a104/html/paylist/containment_b.php || exit 2
docker cp "$BASE/$FINAL/paylist/containment_release.php" a104-exec:/srv/a104/html/paylist/containment_release.php || exit 2
docker cp "$BASE/$FINAL/paylist/release_authority.php" a104-exec:/srv/a104/html/paylist/release_authority.php || exit 2
docker cp "$BASE/$FINAL/paylist/paylist_apply.php" a104-exec:/srv/a104/html/paylist/paylist_apply.php || exit 2
for f in paylist_match.php first_delivery_guard.php notify.php c2_fence.php disburse_guard.php; do
  docker cp "$BASE/$FINAL/paylist/$f" "a104-exec:/srv/a104/html/paylist/$f" || exit 2
done
docker cp "$BASE/candidate/support/kode_unik_alloc.php" a104-exec:/srv/a104/html/payment/kode_unik_alloc.php || exit 2
docker cp "$BASE/harness.php" a104-exec:/srv/a104/harness/harness.php || exit 2
docker cp "$BASE/tls/wg/ca.pem" a104-exec:/srv/a104/authority/ca-wg.pem || exit 2
docker cp "$BASE/tls/v2/ca.pem" a104-exec:/srv/a104/authority/ca-v2.pem || exit 2
openssl rand -hex 32 > "$BASE/gen/checkpoint.key"; chmod 600 "$BASE/gen/checkpoint.key"
docker cp "$BASE/gen/checkpoint.key" a104-exec:/srv/a104/authority/checkpoint.key || exit 2
docker exec a104-exec sh -c 'chown 1000:1005 /srv/a104/authority/checkpoint.key; chmod 640 /srv/a104/authority/checkpoint.key'
docker exec a104-exec sh -c '
  chown 1000:1005 /srv/a104/authority /srv/a104/authority/backups /srv/a104/authority/ca-wg.pem /srv/a104/authority/ca-v2.pem
  chmod 0770 /srv/a104/authority /srv/a104/authority/backups
  chmod 0640 /srv/a104/authority/ca-wg.pem /srv/a104/authority/ca-v2.pem
  find /srv/a104/html/paylist /srv/a104/html/payment -type d -exec chown 1000:1005 {} + -exec chmod 0755 {} +
  find /srv/a104/html/paylist /srv/a104/html/payment -type f -exec chown 1000:1005 {} + -exec chmod 0644 {} +
  chmod 0644 /srv/a104/harness/harness.php'
echo "sha256 overlay gabungan:"; sha256sum "$BASE/$FINAL/paylist/release_authority.php" "$BASE/$FINAL/bayarQR/release_authority.php" "$BASE/$FINAL/paylist/paylist_apply.php" "$BASE/harness.php"
echo "lint PHP tree gabungan+harness:"
docker exec a104-exec sh -c 'fail=0; for f in /srv/a104/html/bayarQR/*.php /srv/a104/html/paylist/*.php /srv/a104/harness/harness.php /srv/a104/html/functions/poin.php /srv/a104/html/functions/kontak.php; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; php -l "$f"; fail=1; }; done; echo "lint_fail=$fail"; exit $fail'
ck "lint PHP tree audit101-principal+harness" $?
docker exec a104-nonexec sh -c 'test ! -e /srv/a104/paylist-release-authority.json && test ! -e /srv/a104/authority && test ! -e /srv/a104/html/paylist'
ck "non-executor tanpa config/journal/lock/CA/tree paylist" $?
start_web() {
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$1" setpriv --reuid=1002 --regid=1006 \
    --clear-groups --no-new-privs php -d session.save_path=/srv/a104/sess -d opcache.enable=0 \
    -S "0.0.0.0:$2" -t /srv/a104/html
  for i in $(seq 1 50); do
    docker exec "$1" sh -c "php -r 'exit(@fsockopen(\"127.0.0.1\",$2) ? 0 : 1);'" && return 0
    sleep 0.2
  done
  return 1
}
start_web a104-exec 18737; ck "web SAPI executor hidup uid1002 gid1006" $?
start_web a104-nonexec 18738; ck "web SAPI non-executor hidup uid1002 gid1006" $?
python3 "$BASE/gen-config.py" "$BASE/gen/config.json" 0 0 0 0 0 1 \
  0000000000000000000000000000000000000000000000000000000000000000 0 1 >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a104-exec:/srv/a104/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a104-exec sh -c 'chown 1000:1005 /srv/a104/paylist-release-authority.json; chmod 0640 /srv/a104/paylist-release-authority.json'
OUT=$(docker exec a104-exec sh -c 'cd /srv/a104/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --init-journal --actor=Izzudin')
echo "init-journal operator uid1000 (release_enabled=false): $OUT"
has "$OUT" '"ok":true'; ck "genesis journal+anchor operator config disabled" $?; has "$OUT" '"ok":true' || exit 2
read JDEV JINO GEN LDEV LINO <<EOF
$(printf '%s' "$OUT" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["journal_identity"]["device"], d["journal_identity"]["inode"], d["journal_identity"]["genesis_sha256"], d["lock_identity"]["device"], d["lock_identity"]["inode"])')
EOF
python3 "$BASE/gen-config.py" "$BASE/gen/config.json" 0 0 0 0 \
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2
docker cp "$BASE/gen/config.json" a104-exec:/srv/a104/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a104-exec sh -c 'chown 1000:1005 /srv/a104/paylist-release-authority.json; chmod 0640 /srv/a104/paylist-release-authority.json'
python3 - "$BASE/gen/sink.json" "$BASE/gen/checkpoint.key" "$GEN" "$BASE/gen/cp.jsonl" <<'PYEOF2'
import json, sys
cfg = {"authority_id": "audit104-target-staging-executor-host-only",
       "genesis_sha256": sys.argv[3],
       "hmac_key_hex": open(sys.argv[2]).read().strip(),
       "store_path": sys.argv[4], "bind": "172.37.0.1", "port": 18997,
       "provisioning": {"mode": "bootstrap_genesis",
                        "provision_id": "prov-a104-topup-01",
                        "authority_id": "audit104-target-staging-executor-host-only",
                        "genesis_sha256": sys.argv[3]}}
open(sys.argv[1], "w").write(json.dumps(cfg))
PYEOF2
chmod 600 "$BASE/gen/sink.json"
python3 "$BASE/candidate/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink.log" 2>&1 &
SINK_PID=$!
for i in $(seq 1 50); do grep -q listening "$BASE/gen/sink.log" && break; sleep 0.2; done
grep -q listening "$BASE/gen/sink.log"; ck "sink checkpoint CAS hidup host iso 172.37.0.1:18997" $?
python3 "$BASE/candidate/checkpoint_sink.py" "$BASE/gen/sink.json" > "$BASE/gen/sink2.log" 2>&1
[ $? -ne 0 ] && grep -q "writer lain" "$BASE/gen/sink2.log"
ck "sink writer kedua store sama BLOCK flock" $?
docker exec a104-exec php -r 'foreach ([18997,13306] as $p) { $s=@fsockopen("172.37.0.1",$p,$e,$es,3); echo "diag gateway:$p ".($s?"terhubung":"gagal $e $es")."\n"; if($s) fclose($s); }'
for _try in 1 2 3; do
OUT=$(docker exec a104-exec sh -c 'cd /srv/a104/html && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/containment_release.php --checkpoint-recover --actor=Izzudin')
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
docker cp "$BASE/gen/config.json" a104-exec:/srv/a104/paylist-release-authority.json || exit 2
rm -f "$BASE/gen/config.json"
docker exec a104-exec sh -c 'chown 1000:1005 /srv/a104/paylist-release-authority.json; chmod 0640 /srv/a104/paylist-release-authority.json'
echo "stat provisi executor (mode uid gid path):"
docker exec a104-exec stat -c '%a %u %g %n' /srv/a104 /srv/a104/authority \
  /srv/a104/paylist-release-authority.json /srv/a104/authority/release.lock \
  /srv/a104/authority/cross-audit.jsonl /srv/a104/authority/checkpoint.key /srv/a104/html/db_config.php
docker exec -e A104_ADMIN_WG_PW -e A104_ADMIN_V2_PW -e A104_NOTIFY_SECRET \
  -e A104_NOTIFY_WG_PW -e A104_NOTIFY_V2_PW -e A104_WR_WG_PW \
  a104-exec php /srv/a104/harness/harness.php \
  > "$BASE/gen/harness.log" 2>&1
RC=$?; HRC=$RC
cat "$BASE/gen/harness.log"
HPASS=$(grep -o 'harness PASS=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HFAIL=$(grep -o 'FAIL=[0-9]*' "$BASE/gen/harness.log" | tail -1 | cut -d= -f2)
HPASS=${HPASS:-0}; HFAIL=${HFAIL:-1}
# --- Rollback-park + HTTP park + rerun pulih ---
LED0=$(printf "SELECT COUNT(*) FROM pemasukan_hotspot WHERE idtrx='A104-T1'" | root_wg -N a104_wg_iso)
python3 "$BASE/migrate-a104.py" --candidate-dir "$BASE/candidate" \
  --gate-held --mode rollback-park > "$BASE/gen/park.log" 2>&1; RC=$?
cat "$BASE/gen/park.log"
ck "rollback-park M1 rc=0 kedua billing" $RC
cat > "$BASE/gen/probe.php" <<'PHP'
<?php
$secret = (string)getenv('A104_NOTIFY_SECRET');
$amt = 50461;
$body = json_encode(['type'=>'payment','device'=>'A104',
  'pkg'=>'com.gojek.gopaymerchant','dedupe_key'=>'A104-E1',
  'title'=>'GoPay Merchant',
  'text'=>'Rp' . number_format($amt, 0, ',', '.') . ' di Intermedia Network Solution.',
  'amount'=>$amt,'notif_time'=>'2026-12-19 12:00:00']);
$s = fsockopen('127.0.0.1', 18737);
fwrite($s, "POST /paylist/notify.php HTTP/1.1\r\nHost: x\r\n"
  . "Content-Type: application/json\r\nX-QRIS-Secret: $secret\r\n"
  . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
$raw = stream_get_contents($s); fclose($s);
preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m);
echo ($m[1] ?? '0') . "\n";
PHP
docker cp "$BASE/gen/probe.php" a104-exec:/srv/a104/harness/probe.php
CODE=$(docker exec -e A104_NOTIFY_SECRET a104-exec php /srv/a104/harness/probe.php)
LED1=$(printf "SELECT COUNT(*) FROM pemasukan_hotspot WHERE idtrx='A104-T1'" | root_wg -N a104_wg_iso)
echo "probe duplikat saat park HTTP=$CODE ledger $LED0->$LED1"
[ "$CODE" != "200" ] && [ "$LED0" = "$LED1" ]
ck "rollback-park: duplikat HTTP park (bukan ACK palsu), nol kredit" $?
migrate104 "$BASE/candidate" > "$BASE/gen/migrate-restore.log" 2>&1; RC=$?
ck "rerun M1 sesudah park pulih rc=0" $RC
CODE=$(docker exec -e A104_NOTIFY_SECRET a104-exec php /srv/a104/harness/probe.php)
LED2=$(printf "SELECT COUNT(*) FROM pemasukan_hotspot WHERE idtrx='A104-T1'" | root_wg -N a104_wg_iso)
echo "probe duplikat sesudah pulih HTTP=$CODE ledger $LED1->$LED2"
[ "$CODE" = "200" ] && [ "$LED1" = "$LED2" ]
ck "sesudah pulih duplikat ACK 200 lagi, nol kredit kedua" $?
docker exec a104-nonexec sh -c 'test ! -e /srv/a104/paylist-release-authority.json && test ! -e /srv/a104/authority'
ck "non-executor tetap tanpa provisi akhir" $?
cleanup
trap - EXIT
LEFTC=$(docker ps -a --filter name=a104-exec --filter name=a104-nonexec \
  --filter name=a104-db-v2 -q | wc -l)
LEFTN=$(docker network ls --filter name=a104-net -q | wc -l)
LEFTF=0; [ -e "$BASE/tls" ] && LEFTF=1; [ -e "$BASE/gen" ] && LEFTF=1
[ -e "$BASE/wg-schema.sql" ] && LEFTF=1
[ -e "/var/tmp/audit104-wgdata" ] && LEFTF=1
kill -0 "$WG_PID" 2>/dev/null && LEFTF=1
echo "container iso sisa=$LEFTC network iso sisa=$LEFTN berkas secret/tls sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = "0" ] && [ "$LEFTN" = "0" ] && [ "$LEFTF" = "0" ]
ck "cleanup container+network+secret iso terverifikasi" $?
TOTAL_PASS=$((PASS + HPASS)); TOTAL_FAIL=$((FAIL + HFAIL))
echo "AUDIT104-A target-version PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL (runner=$PASS/$FAIL harness=$HPASS/$HFAIL rc=$HRC) waktu=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] && [ "$HRC" = "0" ] || exit 1
exit 0
