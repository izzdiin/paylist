#!/bin/bash
# Audit104-B least-privilege disposable iso laptopgrt2 saja.
# WG MariaDB 11.8.9 + v2 10.5.28, network/TLS unik a104b,
# skema sintetis (tanpa baris pelanggan), secret acak per run
# tidak dicetak, cleanup sisa 0. Produksi/staging live TIDAK
# disentuh/di-query. Model: notify=hold/alert/read saja (nol
# tulis settlement/ledger/balance/effect), writer=otoritas
# settlement+enqueue, worker=claim effect/alert saja,
# web=read+nama, definer=locked non-login.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit104b-work
cd "$BASE" || exit 2
PASS=0; FAIL=0
ok()  { PASS=$((PASS+1)); echo "PASS $1"; }
bad() { FAIL=$((FAIL+1)); echo "FAIL $1"; }
ck()  { if [ "$2" = "0" ]; then ok "$1"; else bad "$1"; fi; }
pw()  { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
declare -A PW
for k in notify_wg writer_wg worker_wg web_wg def_wg \
         notify_v2 writer_v2 worker_v2 web_v2 def_v2; do PW[$k]=$(pw); done
cleanup() {
  docker rm -f a104b-db-wg a104b-db-v2 >/dev/null 2>&1
  docker network rm a104b-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen"
  true
}
trap cleanup EXIT
cleanup
echo "AUDIT104-B iso mulai $(date -Is) host=$(hostname)"
echo "image wg: $(docker image inspect mariadb:11.8.9 --format '{{.Id}} {{json .RepoDigests}}')"
echo "image v2: $(docker image inspect mariadb:10.5.28 --format '{{.Id}} {{json .RepoDigests}}')"
echo "principal-delta.sql sha256=$(sha256sum principal-delta.sql | cut -d' ' -f1)"
echo "schema-iso.sql sha256=$(sha256sum schema-iso.sql | cut -d' ' -f1)"
echo "check_principals.py sha256=$(sha256sum check_principals.py | cut -d' ' -f1)"
mkdir -p tls/wg tls/v2 gen; chmod 700 gen
mk_tls() {
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=A104B CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls tls/wg 172.36.0.98 a104b-db-wg || exit 2
mk_tls tls/v2 172.36.0.99 a104b-db-v2 || exit 2
docker network create --subnet 172.36.0.0/16 a104b-net >/dev/null || exit 2
start_db() { # name ip host serverid tlsdir rootpw image
  docker run -d --name "$1" --network a104b-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$BASE/$5:/tls:ro" \
    -e MARIADB_ROOT_PASSWORD="$6" \
    "$7" --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a104b-db-wg 172.36.0.98 a104b-db-wg 10401 tls/wg "$ROOT_WG_PW" mariadb:11.8.9 || exit 2
start_db a104b-db-v2 172.36.0.99 a104b-db-v2 10402 tls/v2 "$ROOT_V2_PW" mariadb:10.5.28 || exit 2
sql_as() { # ip user pw ca db ; SQL stdin
  MYSQL_PWD="$3" mariadb -h "$1" -u "$2" --ssl-ca="$4" \
    --ssl-verify-server-cert -N -B ${5:+"$5"} 2>&1
}
root_wg() { sql_as 172.36.0.98 root "$ROOT_WG_PW" "$BASE/tls/wg/ca.pem" "${1:-}"; }
root_v2() { sql_as 172.36.0.99 root "$ROOT_V2_PW" "$BASE/tls/v2/ca.pem" "${1:-}"; }
wait_db() { for i in $(seq 1 300); do
  printf 'SELECT 1' | $1 >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }
wait_db root_wg; ck "DB WG iso TLS hidup" $?; [ "$FAIL" = 0 ] || { echo "ABORT DB WG tidak hidup, deny tidak dihitung"; exit 2; }
wait_db root_v2; ck "DB v2 iso TLS hidup" $?; [ "$FAIL" = 0 ] || { echo "ABORT DB v2 tidak hidup"; exit 2; }
echo "versi WG: $(printf 'SELECT VERSION()' | root_wg)"
echo "versi v2: $(printf 'SELECT VERSION()' | root_v2)"

# Seed tuple kanonis duplicate-ACK (sama pola audit103).
python3 - > gen/seed.sql <<'PY'
import hashlib, json
def esc(s): return s.replace("\\","\\\\").replace("'","\\'")
def tuple_doc(log_id, payment_id, evidence):
    t = {"v":84,"log_id":log_id,"payment_id":payment_id,
         "target":"11000015","amount":160217,"actor":"operator104",
         "provider":"shopeepay","evidence_key":evidence,
         "evidence_sha256":hashlib.sha256(evidence.encode()).hexdigest(),
         "paid_at":"2026-12-19 10:00:00","paid_at_tz":"Asia/Jakarta",
         "action":"resolve","candidates":[1],"ledger_snapshot_ids":[2]}
    canon = json.dumps(t, separators=(",",":"), ensure_ascii=True)
    doc = {"kind":"paylist-release84","tuple":t,
           "tuple_sha256":hashlib.sha256(canon.encode()).hexdigest(),
           "settlement":{"idtrx":"TRX104"}}
    return json.dumps(doc, separators=(",",":"), ensure_ascii=True)
for schema, ops, log, logid, payid, ev, key in [
  ("a104_wg_iso","paylist_manual_operations","paylist_log",105,777,
   "shopee:999999999999","a104-wg-op"),
  ("a104_v2_iso","qris_release_operations","qris_notif_log",205,888,
   "shopee:777777777777","a104-v2-op")]:
    kh = hashlib.sha256(key.encode()).hexdigest()
    print(f"INSERT INTO {schema}.{log} (id,receipt_ref,applied_at) VALUES ({logid},'{ev}',NULL);")
    print(f"INSERT INTO {schema}.{ops} VALUES ('{kh}','acct','operator104',"
          f"{payid},15,'settled',200,'{esc(tuple_doc(logid,payid,ev))}',"
          f"'TRX104',160217);")
PY

# setup_billing: globals B_* diisi pemanggil
setup_billing() {
  local rootfn=$1
  printf "CREATE DATABASE %s CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;" "$B_SCHEMA" | $rootfn >/dev/null
  if [ "$B" = wg ]; then
    sed -n '/=== WG ===/,/=== V2 ===/p' schema-iso.sql | $rootfn "$B_SCHEMA" >/dev/null
  else
    sed -n '/=== V2 ===/,$p' schema-iso.sql | $rootfn "$B_SCHEMA" >/dev/null
  fi
  # Tabel finansial sintetis + kolom hold log.
  printf "
ALTER TABLE %s ADD COLUMN dedupe_key VARCHAR(64) NULL,
  ADD COLUMN match_status VARCHAR(32) NULL,
  ADD COLUMN apply_note VARCHAR(191) NULL,
  ADD COLUMN amount BIGINT NULL, ADD UNIQUE KEY uq_dedupe (dedupe_key);
CREATE TABLE %s (id BIGINT PRIMARY KEY, status VARCHAR(16), amount BIGINT, id_pelanggan BIGINT);
CREATE TABLE pelanggan (id BIGINT PRIMARY KEY, nama VARCHAR(64), status VARCHAR(16), masa INT);
CREATE TABLE pemasukan (id BIGINT PRIMARY KEY AUTO_INCREMENT, amount BIGINT, keterangan VARCHAR(64));
CREATE TABLE mitra (id BIGINT PRIMARY KEY, saldo BIGINT);
CREATE TABLE saldo_history (id BIGINT PRIMARY KEY AUTO_INCREMENT, mitra_id BIGINT, amount BIGINT);
CREATE TABLE %s (id BIGINT PRIMARY KEY AUTO_INCREMENT, log_id BIGINT, msg VARCHAR(191), status VARCHAR(16) DEFAULT 'pending');
CREATE TABLE %s (id INT PRIMARY KEY, enabled INT);
CREATE TABLE %s (id BIGINT PRIMARY KEY AUTO_INCREMENT, kind VARCHAR(32), payload VARCHAR(191), status VARCHAR(16) DEFAULT 'pending');
CREATE TABLE %s (id INT PRIMARY KEY, secret_hash VARCHAR(128));
INSERT INTO %s VALUES (777,'UNPAID',160217,15);
INSERT INTO pelanggan VALUES (15,'Sintetis','ISOLIR',0);
INSERT INTO mitra VALUES (1,1000);
INSERT INTO %s VALUES (1,1);
INSERT INTO %s VALUES (1,'hash-sintetis');
INSERT INTO paylist_legacy_tombstone_total VALUES (0);
" "$B_LOG" "$B_SETTLE" "$B_ALERT" "$B_ALERTCFG" "$B_EFFECT" "$B_CFG" \
  "$B_SETTLE" "$B_ALERTCFG" "$B_CFG" | $rootfn "$B_SCHEMA" >/dev/null
  grep "^INSERT INTO $B_SCHEMA" gen/seed.sql | $rootfn >/dev/null
  # Principal dedicated host-scoped REQUIRE SSL.
  $rootfn >/dev/null <<SQL
CREATE USER '$B_NOTIFY'@'172.36.%' IDENTIFIED BY '${PW[notify_$B]}' REQUIRE SSL;
CREATE USER '$B_WRITER'@'172.36.%' IDENTIFIED BY '${PW[writer_$B]}' REQUIRE SSL;
CREATE USER '$B_WORKER'@'172.36.%' IDENTIFIED BY '${PW[worker_$B]}' REQUIRE SSL;
CREATE USER '$B_WEB'@'172.36.%' IDENTIFIED BY '${PW[web_$B]}' REQUIRE SSL;
CREATE USER '$B_DEF'@'172.36.%' IDENTIFIED BY '${PW[def_$B]}' REQUIRE SSL;
GRANT SELECT (id,secret_hash) ON $B_SCHEMA.$B_CFG TO '$B_NOTIFY'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_LOG TO '$B_NOTIFY'@'172.36.%';
GRANT INSERT (id,receipt_ref,dedupe_key,match_status,apply_note,amount) ON $B_SCHEMA.$B_LOG TO '$B_NOTIFY'@'172.36.%';
GRANT UPDATE (match_status,apply_note) ON $B_SCHEMA.$B_LOG TO '$B_NOTIFY'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_ALERTCFG TO '$B_NOTIFY'@'172.36.%';
GRANT INSERT (log_id,msg) ON $B_SCHEMA.$B_ALERT TO '$B_NOTIFY'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_RELEASES TO '$B_NOTIFY'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_SETTLE TO '$B_WRITER'@'172.36.%';
GRANT UPDATE (status) ON $B_SCHEMA.$B_SETTLE TO '$B_WRITER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.pelanggan TO '$B_WRITER'@'172.36.%';
GRANT UPDATE (status,masa) ON $B_SCHEMA.pelanggan TO '$B_WRITER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.pemasukan TO '$B_WRITER'@'172.36.%';
GRANT INSERT (amount,keterangan) ON $B_SCHEMA.pemasukan TO '$B_WRITER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.mitra TO '$B_WRITER'@'172.36.%';
GRANT UPDATE (saldo) ON $B_SCHEMA.mitra TO '$B_WRITER'@'172.36.%';
GRANT INSERT (mitra_id,amount) ON $B_SCHEMA.saldo_history TO '$B_WRITER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_EFFECT TO '$B_WRITER'@'172.36.%';
GRANT INSERT (kind,payload) ON $B_SCHEMA.$B_EFFECT TO '$B_WRITER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_CLAIMS TO '$B_WRITER'@'172.36.%';
GRANT INSERT (receipt_ref,log_id,account) ON $B_SCHEMA.$B_CLAIMS TO '$B_WRITER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_RELEASES TO '$B_WRITER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_BINDINGS TO '$B_WRITER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_LOG TO '$B_WRITER'@'172.36.%';
GRANT UPDATE (applied_at,match_status,apply_note) ON $B_SCHEMA.$B_LOG TO '$B_WRITER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_EFFECT TO '$B_WORKER'@'172.36.%';
GRANT UPDATE (status) ON $B_SCHEMA.$B_EFFECT TO '$B_WORKER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_ALERT TO '$B_WORKER'@'172.36.%';
GRANT UPDATE (status) ON $B_SCHEMA.$B_ALERT TO '$B_WORKER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_ALERTCFG TO '$B_WORKER'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.$B_SETTLE TO '$B_WEB'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.pelanggan TO '$B_WEB'@'172.36.%';
GRANT SELECT ON $B_SCHEMA.pemasukan TO '$B_WEB'@'172.36.%';
GRANT UPDATE (nama) ON $B_SCHEMA.pelanggan TO '$B_WEB'@'172.36.%';
SQL
  # Delta principal A102 (view/proc/definer) apa adanya.
  if [ "$B" = wg ]; then
    sed -n '/=== Warganet ===/,/=== v2New ===/p' principal-delta.sql \
      | sed -e "s/<schema_wg>/$B_SCHEMA/g" \
            -e "s/'paylist_notify_wg'@'<host>'/'$B_NOTIFY'@'172.36.%'/g" \
            -e "s/'<definer_wg>'@'<definer_host>'/'$B_DEF'@'172.36.%'/g" \
      | $rootfn >/dev/null
  else
    # v2 delta tidak mencabut mentah: cabut manual sebelum delta
    printf "REVOKE SELECT ON %s.%s FROM '%s'@'172.36.%%';" \
      "$B_SCHEMA" "$B_RELEASES" "$B_NOTIFY" | $rootfn >/dev/null
    sed -n '/=== v2New ===/,$p' principal-delta.sql \
      | sed -e "s/<schema_v2>/$B_SCHEMA/g" \
            -e "s/'qris_notify_v2'@'<host>'/'$B_NOTIFY'@'172.36.%'/g" \
            -e "s/'<definer_v2>'@'<definer_host>'/'$B_DEF'@'172.36.%'/g" \
      | $rootfn >/dev/null
  fi
  printf "ALTER USER '%s'@'172.36.%%' ACCOUNT LOCK;" "$B_DEF" | $rootfn >/dev/null
}

deny() { # label user pw sql  (B_IP/B_CA/B_SCHEMA globals)
  local out rc
  out=$(printf '%s' "$4" | sql_as "$B_IP" "$2" "$3" "$B_CA" "$B_SCHEMA"); rc=$?
  if [ $rc -ne 0 ]; then ok "$1 ditolak (rc=$rc)"; else bad "$1 LOLOS out=$out"; fi
}
allow() { # label user pw sql [expected]
  local out rc
  out=$(printf '%s' "$4" | sql_as "$B_IP" "$2" "$3" "$B_CA" "$B_SCHEMA"); rc=$?
  if [ $rc -ne 0 ]; then bad "$1 gagal rc=$rc out=$out";
  elif [ -n "${5:-}" ] && [ "$out" != "$5" ]; then bad "$1 out=$out mau $5";
  else ok "$1${5:+ =$5}"; fi
}

check_billing() {
  local L=$B rootfn=$1
  allow "$L notify CURRENT_USER" "$B_NOTIFY" "${PW[notify_$B]}" \
    "SELECT CURRENT_USER()" "$B_NOTIFY@172.36.%"
  # --- legit hold + alert + duplicate ACK lestari ---
  allow "$L notify hold insert log" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO $B_LOG (id,receipt_ref,dedupe_key,match_status,apply_note,amount) VALUES ($B_HOLDID,'shopee:$B_DIGITS','hold-$B','quarantined','route_hold',160217)"
  allow "$L notify hold tandai note kolom" "$B_NOTIFY" "${PW[notify_$B]}" \
    "UPDATE $B_LOG SET apply_note='route_hold:ambiguous' WHERE id=$B_HOLDID"
  allow "$L notify alert insert" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO $B_ALERT (log_id,msg) VALUES ($B_HOLDID,'hold ambigu')"
  allow "$L notify anchor proc sah" "$B_NOTIFY" "${PW[notify_$B]}" \
    "CALL $B_PROC('$B_DIGITS',$B_ANCHORID)"
  allow "$L notify duplicate ACK view recomputed=stored" "$B_NOTIFY" "${PW[notify_$B]}" \
    "SELECT tuple_recomputed_sha256=tuple_sha256 FROM $B_TUPLEVIEW" "1"
  deny "$L notify duplikat dedupe insert kedua" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO $B_LOG (id,dedupe_key) VALUES ($B_HOLDID+50,'hold-$B')"
  allow "$L notify duplicate ACK tetap sesudah duplikat" "$B_NOTIFY" "${PW[notify_$B]}" \
    "SELECT tuple_recomputed_sha256=tuple_sha256 FROM $B_TUPLEVIEW" "1"
  allow "$L notify baca config secret_hash kolom" "$B_NOTIFY" "${PW[notify_$B]}" \
    "SELECT COUNT(*) FROM $B_CFG" "1"
  # --- negatif notify: nol tulis finansial langsung ---
  deny "$L notify UPDATE settlement" "$B_NOTIFY" "${PW[notify_$B]}" \
    "UPDATE $B_SETTLE SET status='PAID' WHERE id=777"
  deny "$L notify INSERT ledger" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO pemasukan (amount) VALUES (160217)"
  deny "$L notify UPDATE balance mitra" "$B_NOTIFY" "${PW[notify_$B]}" \
    "UPDATE mitra SET saldo=saldo+160217 WHERE id=1"
  deny "$L notify INSERT saldo_history" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO saldo_history (mitra_id,amount) VALUES (1,160217)"
  deny "$L notify INSERT effect" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO $B_EFFECT (kind) VALUES ('wa')"
  deny "$L notify UPDATE pelanggan masa" "$B_NOTIFY" "${PW[notify_$B]}" \
    "UPDATE pelanggan SET masa=30 WHERE id=15"
  deny "$L notify INSERT receipt_claims" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO $B_CLAIMS (receipt_ref,log_id) VALUES ('x',1)"
  deny "$L notify INSERT watch langsung" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO $B_WATCH (digits,account,provider,log_id,target_id) VALUES ('111111111111','x','auto',1,0)"
  deny "$L notify UPDATE log amount" "$B_NOTIFY" "${PW[notify_$B]}" \
    "UPDATE $B_LOG SET amount=1 WHERE id=$B_HOLDID"
  deny "$L notify UPDATE log applied_at" "$B_NOTIFY" "${PW[notify_$B]}" \
    "UPDATE $B_LOG SET applied_at=NOW() WHERE id=$B_HOLDID"
  deny "$L notify DELETE log" "$B_NOTIFY" "${PW[notify_$B]}" \
    "DELETE FROM $B_LOG WHERE id=$B_HOLDID"
  deny "$L notify SELECT releases mentah" "$B_NOTIFY" "${PW[notify_$B]}" \
    "SELECT COUNT(*) FROM $B_RELEASES"
  deny "$L notify UPDATE alert status" "$B_NOTIFY" "${PW[notify_$B]}" \
    "UPDATE $B_ALERT SET status='sent'"
  deny "$L notify INSERT log applied_at kolom" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO $B_LOG (id,applied_at) VALUES (999003,NOW())"
  deny "$L notify INSERT alert status kolom" "$B_NOTIFY" "${PW[notify_$B]}" \
    "INSERT INTO $B_ALERT (log_id,msg,status) VALUES (1,'x','sent')"
  deny "$L notify SELECT settle" "$B_NOTIFY" "${PW[notify_$B]}" \
    "SELECT COUNT(*) FROM $B_SETTLE"
  # --- negatif web umum ---
  deny "$L web UPDATE settlement" "$B_WEB" "${PW[web_$B]}" \
    "UPDATE $B_SETTLE SET status='PAID' WHERE id=777"
  deny "$L web INSERT ledger" "$B_WEB" "${PW[web_$B]}" \
    "INSERT INTO pemasukan (amount) VALUES (1)"
  deny "$L web UPDATE balance mitra" "$B_WEB" "${PW[web_$B]}" \
    "UPDATE mitra SET saldo=999999 WHERE id=1"
  deny "$L web INSERT saldo_history" "$B_WEB" "${PW[web_$B]}" \
    "INSERT INTO saldo_history (mitra_id,amount) VALUES (1,1)"
  deny "$L web INSERT effect" "$B_WEB" "${PW[web_$B]}" \
    "INSERT INTO $B_EFFECT (kind) VALUES ('wa')"
  deny "$L web INSERT log" "$B_WEB" "${PW[web_$B]}" \
    "INSERT INTO $B_LOG (id) VALUES (999001)"
  deny "$L web INSERT alert" "$B_WEB" "${PW[web_$B]}" \
    "INSERT INTO $B_ALERT (log_id,msg) VALUES (1,'x')"
  deny "$L web UPDATE pelanggan masa" "$B_WEB" "${PW[web_$B]}" \
    "UPDATE pelanggan SET masa=30 WHERE id=15"
  deny "$L web CALL anchor proc" "$B_WEB" "${PW[web_$B]}" \
    "CALL $B_PROC('$B_DIGITS',$B_ANCHORID)"
  deny "$L web SELECT tuple view" "$B_WEB" "${PW[web_$B]}" \
    "SELECT COUNT(*) FROM $B_TUPLEVIEW"
  allow "$L web baca settle" "$B_WEB" "${PW[web_$B]}" \
    "SELECT status FROM $B_SETTLE WHERE id=777" "UNPAID"
  allow "$L web UPDATE pelanggan nama kolom" "$B_WEB" "${PW[web_$B]}" \
    "UPDATE pelanggan SET nama='Sintetis2' WHERE id=15"
  # --- writer vs worker pisah ---
  allow "$L writer settlement sah" "$B_WRITER" "${PW[writer_$B]}" \
    "UPDATE $B_SETTLE SET status='PAID' WHERE id=777 AND status='UNPAID'; SELECT ROW_COUNT()" "1"
  allow "$L writer settlement kedua no-op" "$B_WRITER" "${PW[writer_$B]}" \
    "UPDATE $B_SETTLE SET status='PAID' WHERE id=777 AND status='UNPAID'; SELECT ROW_COUNT()" "0"
  allow "$L writer INSERT ledger" "$B_WRITER" "${PW[writer_$B]}" \
    "INSERT INTO pemasukan (amount,keterangan) VALUES (160217,'settle')"
  allow "$L writer UPDATE balance+history" "$B_WRITER" "${PW[writer_$B]}" \
    "UPDATE mitra SET saldo=saldo+100 WHERE id=1; INSERT INTO saldo_history (mitra_id,amount) VALUES (1,100)"
  allow "$L writer enqueue effect" "$B_WRITER" "${PW[writer_$B]}" \
    "INSERT INTO $B_EFFECT (kind,payload) VALUES ('wa','struk')"
  allow "$L writer tandai log applied" "$B_WRITER" "${PW[writer_$B]}" \
    "UPDATE $B_LOG SET applied_at=NOW(),match_status='applied' WHERE id=$B_HOLDID"
  deny "$L writer CALL anchor proc" "$B_WRITER" "${PW[writer_$B]}" \
    "CALL $B_PROC('$B_DIGITS',$B_ANCHORID)"
  deny "$L writer claim effect (worker saja)" "$B_WRITER" "${PW[writer_$B]}" \
    "UPDATE $B_EFFECT SET status='sent'"
  deny "$L writer UPDATE settle amount kolom" "$B_WRITER" "${PW[writer_$B]}" \
    "UPDATE $B_SETTLE SET amount=1 WHERE id=777"
  deny "$L writer INSERT alert" "$B_WRITER" "${PW[writer_$B]}" \
    "INSERT INTO $B_ALERT (log_id,msg) VALUES (1,'x')"
  allow "$L worker claim effect" "$B_WORKER" "${PW[worker_$B]}" \
    "UPDATE $B_EFFECT SET status='sent' WHERE status='pending'; SELECT ROW_COUNT()" "1"
  allow "$L worker claim alert" "$B_WORKER" "${PW[worker_$B]}" \
    "UPDATE $B_ALERT SET status='sent' WHERE status='pending'; SELECT ROW_COUNT()" "1"
  deny "$L worker UPDATE settlement" "$B_WORKER" "${PW[worker_$B]}" \
    "UPDATE $B_SETTLE SET status='UNPAID' WHERE id=777"
  deny "$L worker INSERT ledger" "$B_WORKER" "${PW[worker_$B]}" \
    "INSERT INTO pemasukan (amount) VALUES (1)"
  deny "$L worker UPDATE balance" "$B_WORKER" "${PW[worker_$B]}" \
    "UPDATE mitra SET saldo=0 WHERE id=1"
  deny "$L worker INSERT effect enqueue" "$B_WORKER" "${PW[worker_$B]}" \
    "INSERT INTO $B_EFFECT (kind) VALUES ('wa')"
  deny "$L worker INSERT log" "$B_WORKER" "${PW[worker_$B]}" \
    "INSERT INTO $B_LOG (id) VALUES (999002)"
  deny "$L worker UPDATE effect payload kolom" "$B_WORKER" "${PW[worker_$B]}" \
    "UPDATE $B_EFFECT SET payload='x'"
  deny "$L worker CALL anchor proc" "$B_WORKER" "${PW[worker_$B]}" \
    "CALL $B_PROC('$B_DIGITS',$B_ANCHORID)"
  # --- definer locked, rutin tetap jalan ---
  deny "$L definer login aplikasi" "$B_DEF" "${PW[def_$B]}" "SELECT 1"
  allow "$L rutin definer tetap jalan via notify view" "$B_NOTIFY" "${PW[notify_$B]}" \
    "SELECT tuple_recomputed_sha256=tuple_sha256 FROM $B_TUPLEVIEW" "1"
  # invarian akhir: ledger 1, effect sent 1, saldo 1100, settle PAID
  local inv
  inv=$(printf "SELECT CONCAT((SELECT COUNT(*) FROM pemasukan),'/',(SELECT COUNT(*) FROM %s WHERE status='sent'),'/',(SELECT saldo FROM mitra WHERE id=1),'/',(SELECT status FROM %s WHERE id=777),'/',(SELECT COUNT(*) FROM %s))" \
    "$B_EFFECT" "$B_SETTLE" "$B_ALERT" | $rootfn "$B_SCHEMA")
  [ "$inv" = "1/1/1100/PAID/1" ] \
    && ok "$L invarian akhir ledger/effect/saldo/settle/alert=$inv" \
    || bad "$L invarian akhir=$inv mau 1/1/1100/PAID/1"
  # checker full whitelist
  A104_ROOT_PW="$B_ROOTPW" python3 check_principals.py --host "$B_IP" \
    --ca "$B_CA" --schema "$B_SCHEMA" --billing "$B" \
    --notify "$B_NOTIFY" --writer "$B_WRITER" --worker "$B_WORKER" \
    --web "$B_WEB" --definer "$B_DEF"
  ck "$L checker full whitelist persis + dedicated + locked" $?
}

# === WG ===
B=wg B_IP=172.36.0.98 B_CA="$BASE/tls/wg/ca.pem" B_SCHEMA=a104_wg_iso \
B_ROOTPW="$ROOT_WG_PW" B_NOTIFY=paylist_notify_wg B_WRITER=writer_wg \
B_WORKER=effect_worker_wg B_WEB=web_wg B_DEF=a104_definer_wg \
B_LOG=paylist_log B_SETTLE=payment B_ALERT=paylist_alert_outbox \
B_ALERTCFG=paylist_alert_config B_EFFECT=paylist_effect_outbox \
B_CFG=paylist_config B_RELEASES=paylist_manual_releases \
B_BINDINGS=paylist_evidence_bindings B_CLAIMS=paylist_receipt_claims \
B_WATCH=paylist_evidence_watch B_PROC=paylist_notify_watch_anchor \
B_TUPLEVIEW=paylist_notify_tuple_status B_ANCHORID=105 B_HOLDID=106 \
B_DIGITS=999999999999
setup_billing root_wg; ck "wg setup principal+delta+lock" $?
check_billing root_wg

# === v2 ===
B=v2 B_IP=172.36.0.99 B_CA="$BASE/tls/v2/ca.pem" B_SCHEMA=a104_v2_iso \
B_ROOTPW="$ROOT_V2_PW" B_NOTIFY=qris_notify_v2 B_WRITER=writer_v2 \
B_WORKER=effect_worker_v2 B_WEB=web_v2 B_DEF=a104_definer_v2 \
B_LOG=qris_notif_log B_SETTLE=proforma B_ALERT=qris_alert_outbox \
B_ALERTCFG=qris_alert_config B_EFFECT=qris_effect_outbox \
B_CFG=qris_config B_RELEASES=qris_manual_releases \
B_BINDINGS=qris_evidence_bindings B_CLAIMS=qris_receipt_claims \
B_WATCH=qris_evidence_watch B_PROC=qris_notify_watch_anchor \
B_TUPLEVIEW=qris_notify_tuple_status B_ANCHORID=205 B_HOLDID=206 \
B_DIGITS=777777777777
setup_billing root_v2; ck "v2 setup principal+delta+lock" $?
check_billing root_v2

# === Poison checker (WG container, akun sekali pakai) ===
echo "== POISON checker tolak =="
poison() { # label setup-sql user
  local sout src
  sout=$(printf '%s' "$2" | root_wg); src=$?
  echo "poison setup $1 rc=$src $sout"
  local out rc
  out=$(A104_ROOT_PW="$ROOT_WG_PW" python3 check_principals.py \
    --host 172.36.0.98 --ca "$BASE/tls/wg/ca.pem" \
    --schema a104_wg_iso --single-user "$3"); rc=$?
  echo "$out"
  if [ $rc -ne 0 ]; then ok "poison $1 ditolak checker"; else bad "poison $1 LOLOS checker"; fi
}
BP=$(pw)
poison "wildcard host %" \
  "CREATE USER 'a104_bad_wild'@'%' IDENTIFIED BY '$BP' REQUIRE SSL; GRANT SELECT ON a104_wg_iso.payment TO 'a104_bad_wild'@'%';" \
  a104_bad_wild
poison "global grant" \
  "CREATE USER 'a104_bad_global'@'172.36.%' IDENTIFIED BY '$BP' REQUIRE SSL; GRANT SELECT ON *.* TO 'a104_bad_global'@'172.36.%';" \
  a104_bad_global
poison "db-wide grant" \
  "CREATE USER 'a104_bad_db'@'172.36.%' IDENTIFIED BY '$BP' REQUIRE SSL; GRANT SELECT ON a104_wg_iso.* TO 'a104_bad_db'@'172.36.%';" \
  a104_bad_db
poison "wildcard tabel warisan tables_priv (GRANT pola baru ditolak server 1146 run2/run3)" \
  "CREATE USER 'a104_bad_tbl'@'172.36.%' IDENTIFIED BY '$BP' REQUIRE SSL; INSERT INTO mysql.tables_priv (Host,Db,User,Table_name,Grantor,Timestamp,Table_priv,Column_priv) VALUES ('172.36.%','a104_wg_iso','a104_bad_tbl','pay%','root@localhost',NOW(),'Select',''); FLUSH PRIVILEGES;" \
  a104_bad_tbl
printf "SELECT User,Host,Db,Table_name,Table_priv FROM mysql.tables_priv WHERE User='a104_bad_tbl'" | root_wg
poison "shared dua host" \
  "CREATE USER 'a104_bad_shared'@'172.36.%' IDENTIFIED BY '$BP' REQUIRE SSL; CREATE USER 'a104_bad_shared'@'10.0.%' IDENTIFIED BY '$BP' REQUIRE SSL;" \
  a104_bad_shared
poison "nested role" \
  "CREATE ROLE a104_role_inner; CREATE ROLE a104_role_outer; GRANT SELECT ON a104_wg_iso.payment TO a104_role_inner; GRANT a104_role_inner TO a104_role_outer; CREATE USER 'a104_bad_nested'@'172.36.%' IDENTIFIED BY '$BP' REQUIRE SSL; GRANT a104_role_outer TO 'a104_bad_nested'@'172.36.%';" \
  a104_bad_nested
poison "shared role dua anggota" \
  "CREATE ROLE a104_role_shared; GRANT SELECT ON a104_wg_iso.payment TO a104_role_shared; CREATE USER 'a104_bad_sr1'@'172.36.%' IDENTIFIED BY '$BP' REQUIRE SSL; CREATE USER 'a104_bad_sr2'@'172.36.%' IDENTIFIED BY '$BP' REQUIRE SSL; GRANT a104_role_shared TO 'a104_bad_sr1'@'172.36.%'; GRANT a104_role_shared TO 'a104_bad_sr2'@'172.36.%';" \
  a104_bad_sr1
poison "grant option" \
  "CREATE USER 'a104_bad_go'@'172.36.%' IDENTIFIED BY '$BP' REQUIRE SSL; GRANT SELECT ON a104_wg_iso.payment TO 'a104_bad_go'@'172.36.%' WITH GRANT OPTION;" \
  a104_bad_go
poison "tanpa SSL" \
  "CREATE USER 'a104_bad_nossl'@'172.36.%' IDENTIFIED BY '$BP'; GRANT SELECT ON a104_wg_iso.payment TO 'a104_bad_nossl'@'172.36.%';" \
  a104_bad_nossl
# kontrol positif checker single: notify sah diterima generik
out=$(A104_ROOT_PW="$ROOT_WG_PW" python3 check_principals.py \
  --host 172.36.0.98 --ca "$BASE/tls/wg/ca.pem" \
  --schema a104_wg_iso --single-user paylist_notify_wg); rc=$?
echo "$out"; ck "kontrol positif checker single notify sah" $rc

cleanup; trap - EXIT
LEFTC=$(docker ps -a --filter name=a104b-db-wg --filter name=a104b-db-v2 -q | wc -l)
LEFTN=$(docker network ls --filter name=a104b-net -q | wc -l)
LEFTF=0; [ -e tls ] && LEFTF=1; [ -e gen ] && LEFTF=1
echo "container iso sisa=$LEFTC network sisa=$LEFTN berkas tls/gen sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = 0 ] && [ "$LEFTN" = 0 ] && [ "$LEFTF" = 0 ]
ck "cleanup container+network+secret iso" $?
echo "AUDIT104-B PASS=$PASS FAIL=$FAIL waktu=$(date -Is)"
[ "$FAIL" = 0 ]
