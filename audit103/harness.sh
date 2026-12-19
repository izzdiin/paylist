#!/bin/bash
# Audit103 M1 harness iso laptopgrt2 saja. Dua container
# MariaDB TLS (WG 10.11.14 172.35.0.98, v2 10.5.28 .99),
# network iso unik, secret acak per run tidak dicetak,
# cleanup sisa 0. Produksi/staging live tidak disentuh;
# skema sintetis schema-iso.sql (tanpa baris pelanggan).
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit103-m1-work
cd "$BASE" || exit 2
PASS=0; FAIL=0; VULN=0
ok()  { PASS=$((PASS+1)); echo "PASS $1"; }
bad() { FAIL=$((FAIL+1)); echo "FAIL $1"; }
ck()  { if [ "$2" = "0" ]; then ok "$1"; else bad "$1"; fi; }
pw()  { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
NOTIFY_WG_PW=$(pw); NOTIFY_V2_PW=$(pw)
WRITER_WG_PW=$(pw); WRITER_V2_PW=$(pw)
DEF_WG_PW=$(pw); DEF_V2_PW=$(pw)
export A103_WG_HOST=172.35.0.98 A103_WG_SCHEMA=a103_wg_iso \
  A103_WG_ADMIN_USER=root A103_WG_ADMIN_PW="$ROOT_WG_PW" \
  A103_WG_WRITER_USER=writer_wg A103_WG_DEFINER_USER=a103_definer_wg \
  A103_WG_DEFINER_PW="$DEF_WG_PW" \
  A103_V2_HOST=172.35.0.99 A103_V2_SCHEMA=a103_v2_iso \
  A103_V2_ADMIN_USER=root A103_V2_ADMIN_PW="$ROOT_V2_PW" \
  A103_V2_WRITER_USER=writer_v2 A103_V2_DEFINER_USER=a103_definer_v2 \
  A103_V2_DEFINER_PW="$DEF_V2_PW" \
  A103_NOTIFY_HOST_PATTERN='172.%' A103_DEFINER_HOST_PATTERN='172.%'
cleanup() {
  docker rm -f a103m1-db-wg a103m1-db-v2 >/dev/null 2>&1
  docker network rm a103m1-net >/dev/null 2>&1
  rm -rf "$BASE/tls" "$BASE/gen" "$BASE/cand-drift"
  true
}
trap cleanup EXIT
cleanup
echo "AUDIT103 M1 iso mulai $(date -Is) host=$(hostname)"
# --- Runtime manifest: hash warisan/kandidat SEBELUM jalan ---
echo "image wg: $(docker image inspect mariadb:10.11.14 --format '{{.Id}} {{json .RepoDigests}}')"
echo "image v2: $(docker image inspect mariadb:10.5.28 --format '{{.Id}} {{json .RepoDigests}}')"
(cd candidate && sha256sum -c hashes-final.txt >/dev/null) \
  && ok "manifest hash kandidat A102 terverifikasi sebelum copy/jalan" \
  || bad "manifest hash kandidat"
[ "$(sha256sum inherited-a89-hashes.txt | cut -d' ' -f1)" = \
  "4e042897611a5613b78a6b07aac8fbf313202ce2e2f46304328fec73956ce5b8" ] \
  && ok "hash berkas warisan a89 terverifikasi (inventaris, tree PHP tidak dipakai jalur SQL M1)" \
  || bad "hash warisan a89"
[ "$(sha256sum principal-delta-audit101.sql | cut -d' ' -f1)" = \
  "6322cb9c020490d93bcf4aaaacedf59202a79dc0a334ec8f314c5d533da38797" ] \
  && ok "hash delta A101 6322cb9c terverifikasi" || bad "hash delta A101"
echo "schema-iso.sql sha256=$(sha256sum schema-iso.sql | cut -d' ' -f1) (fingerprint sanitized sebelum import)"
echo "migrate-a102.py sha256=$(sha256sum migrate-a102.py | cut -d' ' -f1)"
mkdir -p tls/wg tls/v2 gen; chmod 700 gen
mk_tls() {
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=A103M1 CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls tls/wg 172.35.0.98 a103m1-db-wg || exit 2
mk_tls tls/v2 172.35.0.99 a103m1-db-v2 || exit 2
docker network create --subnet 172.35.0.0/16 a103m1-net >/dev/null || exit 2
start_db() { # name ip host serverid tlsdir rootpw image
  docker run -d --name "$1" --network a103m1-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$BASE/$5:/tls:ro" \
    -e MARIADB_ROOT_PASSWORD="$6" -e MARIADB_ROOT_HOST='%' \
    "$7" --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a103m1-db-wg 172.35.0.98 a103m1-db-wg 10301 tls/wg "$ROOT_WG_PW" mariadb:10.11.14 || exit 2
start_db a103m1-db-v2 172.35.0.99 a103m1-db-v2 10302 tls/v2 "$ROOT_V2_PW" mariadb:10.5.28 || exit 2
# Klien dari host via bridge; CA per billing dipilih per panggilan.
sql_as() { # ip user pw ca db ; SQL dari stdin
  MYSQL_PWD="$3" mariadb -h "$1" -u "$2" --ssl-ca="$4" \
    --ssl-verify-server-cert -N -B ${5:+"$5"} 2>&1
}
root_wg() { sql_as 172.35.0.98 root "$ROOT_WG_PW" "$BASE/tls/wg/ca.pem" "${1:-}"; }
root_v2() { sql_as 172.35.0.99 root "$ROOT_V2_PW" "$BASE/tls/v2/ca.pem" "${1:-}"; }
notify_wg() { sql_as 172.35.0.98 paylist_notify_wg "$NOTIFY_WG_PW" "$BASE/tls/wg/ca.pem" a103_wg_iso; }
notify_v2() { sql_as 172.35.0.99 qris_notify_v2 "$NOTIFY_V2_PW" "$BASE/tls/v2/ca.pem" a103_v2_iso; }
writer_wg() { sql_as 172.35.0.98 writer_wg "$WRITER_WG_PW" "$BASE/tls/wg/ca.pem" a103_wg_iso; }
writer_v2() { sql_as 172.35.0.99 writer_v2 "$WRITER_V2_PW" "$BASE/tls/v2/ca.pem" a103_v2_iso; }
wait_db() { for i in $(seq 1 120); do
  printf 'SELECT 1' | $1 >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }
wait_db root_wg; ck "DB WG iso TLS hidup 10.11.14" $?
wait_db root_v2; ck "DB v2 iso TLS hidup 10.5.28" $?
printf 'SELECT VERSION()' | root_wg
printf 'SELECT VERSION()' | root_v2
# Seed tuple kanonis (python, tanpa secret): ops + log jangkar.
python3 - > gen/seed.sql <<'PY'
import hashlib, json
def esc(s): return s.replace("\\","\\\\").replace("'","\\'")
def tuple_doc(log_id, payment_id, evidence):
    t = {"v":84,"log_id":log_id,"payment_id":payment_id,
         "target":"11000015","amount":160217,"actor":"operator103",
         "provider":"shopeepay","evidence_key":evidence,
         "evidence_sha256":hashlib.sha256(evidence.encode()).hexdigest(),
         "paid_at":"2026-12-19 10:00:00","paid_at_tz":"Asia/Jakarta",
         "action":"resolve","candidates":[1],"ledger_snapshot_ids":[2]}
    canon = json.dumps(t, separators=(",",":"), ensure_ascii=True)
    doc = {"kind":"paylist-release84","tuple":t,
           "tuple_sha256":hashlib.sha256(canon.encode()).hexdigest(),
           "settlement":{"idtrx":"TRX103"}}
    return json.dumps(doc, separators=(",",":"), ensure_ascii=True)
for schema, ops, log, logid, payid, ev, key in [
  ("a103_wg_iso","paylist_manual_operations","paylist_log",105,777,
   "shopee:999999999999","a103-wg-op"),
  ("a103_v2_iso","qris_release_operations","qris_notif_log",205,888,
   "shopee:777777777777","a103-v2-op")]:
    kh = hashlib.sha256(key.encode()).hexdigest()
    print(f"INSERT INTO {schema}.{log} VALUES ({logid},'{ev}',NULL);")
    print(f"INSERT INTO {schema}.{ops} VALUES ('{kh}','acct','operator103',"
          f"{payid},15,'settled',200,'{esc(tuple_doc(logid,payid,ev))}',"
          f"'TRX103',160217);")
PY
fingerprint() { # rootfn schema -> hash information_schema sanitized
  printf "SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,CHARACTER_SET_NAME,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='%s' ORDER BY 1,2" "$2" \
    | $1 | sha256sum | cut -d' ' -f1
}
reset_path() { # fresh|existing
  local mode=$1
  printf "DROP DATABASE IF EXISTS a103_wg_iso; CREATE DATABASE a103_wg_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
DROP USER IF EXISTS 'paylist_notify_wg'@'172.%%'; DROP USER IF EXISTS 'writer_wg'@'172.%%';
DROP USER IF EXISTS 'a103_definer_wg'@'172.%%'; DROP ROLE IF EXISTS a103_watch_role;" | root_wg >/dev/null
  printf "DROP DATABASE IF EXISTS a103_v2_iso; CREATE DATABASE a103_v2_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
DROP USER IF EXISTS 'qris_notify_v2'@'172.%%'; DROP USER IF EXISTS 'writer_v2'@'172.%%';
DROP USER IF EXISTS 'a103_definer_v2'@'172.%%';" | root_v2 >/dev/null
  sed -n '/=== WG ===/,/=== V2 ===/p' schema-iso.sql | root_wg a103_wg_iso >/dev/null
  sed -n '/=== V2 ===/,$p' schema-iso.sql | root_v2 a103_v2_iso >/dev/null
  grep '^INSERT INTO a103_wg' gen/seed.sql | root_wg >/dev/null
  grep '^INSERT INTO a103_v2' gen/seed.sql | root_v2 >/dev/null
  echo "$mode fingerprint skema WG=$(fingerprint root_wg a103_wg_iso) v2=$(fingerprint root_v2 a103_v2_iso) (sanitized, sebelum migrasi)"
  # Baseline A94 relevan: notify REQUIRE SSL + log + SELECT mentah;
  # writer authority DML schema REQUIRE SSL.
  printf "CREATE USER 'paylist_notify_wg'@'172.%%' IDENTIFIED BY '%s' REQUIRE SSL;
CREATE USER 'writer_wg'@'172.%%' IDENTIFIED BY '%s' REQUIRE SSL;
GRANT SELECT,INSERT ON a103_wg_iso.paylist_log TO 'paylist_notify_wg'@'172.%%';
GRANT SELECT ON a103_wg_iso.paylist_manual_releases TO 'paylist_notify_wg'@'172.%%';
GRANT SELECT,INSERT,UPDATE,DELETE ON a103_wg_iso.* TO 'writer_wg'@'172.%%';" \
    "$NOTIFY_WG_PW" "$WRITER_WG_PW" | root_wg >/dev/null
  printf "CREATE USER 'qris_notify_v2'@'172.%%' IDENTIFIED BY '%s' REQUIRE SSL;
CREATE USER 'writer_v2'@'172.%%' IDENTIFIED BY '%s' REQUIRE SSL;
GRANT SELECT,INSERT ON a103_v2_iso.qris_notif_log TO 'qris_notify_v2'@'172.%%';
GRANT SELECT ON a103_v2_iso.qris_evidence_bindings TO 'qris_notify_v2'@'172.%%';
GRANT SELECT ON a103_v2_iso.qris_manual_releases TO 'qris_notify_v2'@'172.%%';
GRANT SELECT,INSERT,UPDATE,DELETE ON a103_v2_iso.* TO 'writer_v2'@'172.%%';" \
    "$NOTIFY_V2_PW" "$WRITER_V2_PW" | root_v2 >/dev/null
  if [ "$mode" = existing ]; then
    # A101 terpasang: view lama definer writer + INSERT watch kolom
    # + REVOKE mentah WG; v2 mentah ditahan delta A101.
    sed -n '/=== Warganet ===/,/=== v2New ===/p' principal-delta-audit101.sql \
      | sed -e 's/<schema_wg>/a103_wg_iso/g' -e "s/'paylist_notify_wg'@'<host>'/'paylist_notify_wg'@'172.%'/g" \
            -e "s/DEFINER='<writer_wg>'@'<writer_host>'/DEFINER='writer_wg'@'172.%'/g" \
      | root_wg >/dev/null
    sed -n '/=== v2New ===/,$p' principal-delta-audit101.sql \
      | sed -e 's/<schema_v2>/a103_v2_iso/g' -e "s/'qris_notify_v2'@'<host>'/'qris_notify_v2'@'172.%'/g" \
            -e "s/DEFINER='<writer_v2>'@'<writer_host>'/DEFINER='writer_v2'@'172.%'/g" \
      | root_v2 >/dev/null
    # Partial/basi: prosedur lama VARCHAR(32) non-BINARY (gaya
    # validated-watch-contract A102) WG saja, EXECUTE notify+writer;
    # view receipt WG hilang; mentah v2 sudah dicabut manual.
    printf "DROP VIEW a103_wg_iso.paylist_notify_receipt_claim_status;
DELIMITER \$\$
CREATE DEFINER='writer_wg'@'172.%%' PROCEDURE a103_wg_iso.paylist_notify_watch_anchor(IN p_digits VARCHAR(32), IN p_log_id BIGINT) SQL SECURITY DEFINER BEGIN IF NOT EXISTS (SELECT 1 FROM a103_wg_iso.paylist_log WHERE id=p_log_id AND receipt_ref=CONCAT('shopee:',p_digits) AND applied_at IS NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='basi'; END IF; INSERT INTO a103_wg_iso.paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES (p_digits,'warganet','auto',p_log_id,0); END\$\$
DELIMITER ;
GRANT EXECUTE ON PROCEDURE a103_wg_iso.paylist_notify_watch_anchor TO 'paylist_notify_wg'@'172.%%';
GRANT EXECUTE ON PROCEDURE a103_wg_iso.paylist_notify_watch_anchor TO 'writer_wg'@'172.%%';
CREATE ROLE a103_watch_role;
GRANT INSERT ON a103_wg_iso.paylist_evidence_watch TO a103_watch_role;
GRANT a103_watch_role TO 'paylist_notify_wg'@'172.%%';
SET DEFAULT ROLE a103_watch_role FOR 'paylist_notify_wg'@'172.%%';" | root_wg >/dev/null
    printf "GRANT INSERT ON a103_v2_iso.qris_evidence_watch TO 'qris_notify_v2'@'172.%%';
GRANT INSERT ON a103_v2_iso.* TO 'qris_notify_v2'@'172.%%';
GRANT INSERT ON *.* TO 'qris_notify_v2'@'172.%%';
REVOKE SELECT ON a103_v2_iso.qris_evidence_bindings FROM 'qris_notify_v2'@'172.%%';
REVOKE SELECT ON a103_v2_iso.qris_manual_releases FROM 'qris_notify_v2'@'172.%%';" | root_v2 >/dev/null
  fi
}
migrate() { # extra args... ; A103_SSL_CA per billing tidak bisa satu
  # env: skrip memakai CA WG untuk WG; v2 CA berbeda -> jalankan
  # dengan CA gabungan bundle.
  A103_SSL_CA="$BASE/gen/ca-bundle.pem" python3 migrate-a102.py \
    --candidate-dir candidate --gate-held "$@"
}
cat tls/wg/ca.pem tls/v2/ca.pem > gen/ca-bundle.pem
# --- Drift: kandidat ditamper harus BLOCK sebelum mutasi ---
reset_path fresh
cp -r candidate cand-drift; echo "-- tamper" >> cand-drift/principal-delta.sql
A103_SSL_CA="$BASE/gen/ca-bundle.pem" python3 migrate-a102.py \
  --candidate-dir cand-drift --gate-held > gen/drift.log 2>&1
[ $? -ne 0 ] && grep -q "drift hash" gen/drift.log \
  && ok "drift hash kandidat = BLOCK, migrasi tidak jalan" \
  || bad "drift hash kandidat"
rm -rf cand-drift
# --- Jalur FRESH A94 -> A102 ---
echo "== JALUR FRESH =="
OUT=$(printf "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('999999999999','warganet','gopay',424242,777)" | notify_wg); RC=$?
[ $RC -ne 0 ] && ok "fresh pra: INSERT watch langsung memang absen" || bad "fresh pra INSERT watch rc=$RC"
# Error SQL lain tidak diabaikan: nama view ditempati tabel.
printf "CREATE TABLE a103_wg_iso.paylist_notify_watch_status (x INT)" | root_wg >/dev/null
migrate > gen/fresh-error.log 2>&1; RC=$?
[ $RC -ne 0 ] && grep -q "FAIL-CLOSED" gen/fresh-error.log \
  && ok "fresh: error SQL delta (view ditempati tabel) abort fail-closed rc=$RC" \
  || bad "fresh error SQL rc=$RC"
printf "DROP TABLE a103_wg_iso.paylist_notify_watch_status" | root_wg >/dev/null
# Interrupted terencana sesudah delta WG (v2 belum disentuh).
migrate --stop-after delta-wg > gen/fresh-stop.log 2>&1; RC=$?
[ $RC -eq 3 ] && ok "fresh interrupted sesudah delta WG rc=3 partial terencana" || bad "fresh stop rc=$RC"
OUT=$(printf "SELECT COUNT(*) FROM qris_evidence_bindings" | notify_v2); RC=$?
[ $RC -eq 0 ] && ok "fresh partial: v2 belum disentuh (mentah masih ada, gate ditahan)" || bad "fresh partial v2"
migrate --manifest-out manifest-fresh.json > gen/fresh.log 2>&1; RC=$?
tail -5 gen/fresh.log
ck "fresh rerun migrasi penuh konvergen rc=0" $RC
NPC=$(grep -c "PASS post" gen/fresh.log); echo "fresh postcondition PASS lines=$NPC"
[ "$NPC" -gt 40 ] && ! grep -q "FAIL post" gen/fresh.log && ok "fresh postcondition hijau ($NPC PASS, 0 FAIL)" || bad "fresh postcondition"
check_path() { # label
  local L=$1
  OUT=$(printf "SELECT CURRENT_USER()" | notify_wg)
  [ "$OUT" = "paylist_notify_wg@172.%" ] && ok "$L CURRENT_USER WG intended ($OUT)" || bad "$L CURRENT_USER WG=$OUT"
  OUT=$(printf "SELECT CURRENT_USER()" | notify_v2)
  [ "$OUT" = "qris_notify_v2@172.%" ] && ok "$L CURRENT_USER v2 intended ($OUT)" || bad "$L CURRENT_USER v2=$OUT"
  # Positif duplicate ACK: recomputed == stored kedua billing.
  OUT=$(printf "SELECT tuple_recomputed_sha256=tuple_sha256 FROM paylist_notify_tuple_status" | notify_wg)
  [ "$OUT" = "1" ] && ok "$L duplicate ACK positif WG recomputed=stored" || bad "$L ACK WG=$OUT"
  OUT=$(printf "SELECT tuple_recomputed_sha256=tuple_sha256 FROM qris_notify_tuple_status" | notify_v2)
  [ "$OUT" = "1" ] && ok "$L duplicate ACK positif v2 recomputed=stored" || bad "$L ACK v2=$OUT"
  # Negatif R1: mutasi candidates, hash tersimpan utuh.
  printf "UPDATE a103_wg_iso.paylist_manual_operations SET result_json=REPLACE(result_json,'\"candidates\":[1]','\"candidates\":[1,7]')" | root_wg >/dev/null
  printf "UPDATE a103_v2_iso.qris_release_operations SET result_json=REPLACE(result_json,'\"candidates\":[1]','\"candidates\":[1,7]')" | root_v2 >/dev/null
  OUT=$(printf "SELECT COALESCE(tuple_recomputed_sha256=tuple_sha256,0) FROM paylist_notify_tuple_status" | notify_wg)
  [ "$OUT" = "0" ] && ok "$L R1 false-ACK WG ditolak (recomputed!=stored)" || bad "$L R1 WG=$OUT"
  OUT=$(printf "SELECT COALESCE(tuple_recomputed_sha256=tuple_sha256,0) FROM qris_notify_tuple_status" | notify_v2)
  [ "$OUT" = "0" ] && ok "$L R1 false-ACK v2 ditolak" || bad "$L R1 v2=$OUT"
  printf "UPDATE a103_wg_iso.paylist_manual_operations SET result_json=REPLACE(result_json,'\"candidates\":[1,7]','\"candidates\":[1]')" | root_wg >/dev/null
  printf "UPDATE a103_v2_iso.qris_release_operations SET result_json=REPLACE(result_json,'\"candidates\":[1,7]','\"candidates\":[1]')" | root_v2 >/dev/null
  OUT=$(printf "SELECT tuple_recomputed_sha256=tuple_sha256 FROM paylist_notify_tuple_status" | notify_wg)
  [ "$OUT" = "1" ] && ok "$L R1 tuple dipulihkan WG ACK lagi" || bad "$L R1 pulih WG=$OUT"
  # Negatif R2 poisoning langsung + via prosedur salah log.
  OUT=$(printf "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('999999999999','warganet','gopay',424242,777)" | notify_wg); RC=$?
  [ $RC -ne 0 ] && ok "$L R2 INSERT watch langsung WG ditolak efektif" || bad "$L R2 INSERT WG lolos"
  OUT=$(printf "INSERT INTO qris_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('777777777777','netter-shopeepay','gopay',424244,888)" | notify_v2); RC=$?
  [ $RC -ne 0 ] && ok "$L R2 INSERT watch langsung v2 ditolak efektif" || bad "$L R2 INSERT v2 lolos"
  OUT=$(printf "CALL paylist_notify_watch_anchor('999999999998',105)" | notify_wg); RC=$?
  [ $RC -ne 0 ] && printf '%s' "$OUT" | grep -q "1644" && ok "$L R2 prosedur digit masa depan WG SIGNAL" || bad "$L R2 proc WG rc=$RC $OUT"
  OUT=$(printf "CALL qris_notify_watch_anchor('777777777778',205)" | notify_v2); RC=$?
  [ $RC -ne 0 ] && printf '%s' "$OUT" | grep -q "1644" && ok "$L R2 prosedur digit masa depan v2 SIGNAL" || bad "$L R2 proc v2 rc=$RC $OUT"
  # Positif jangkar sah prosedur.
  OUT=$(printf "CALL paylist_notify_watch_anchor('999999999999',105); SELECT 'anchored'" | notify_wg); RC=$?
  ROW=$(printf "SELECT CONCAT(account,'/',provider,'/',log_id,'/',target_id) FROM a103_wg_iso.paylist_evidence_watch WHERE digits='999999999999'" | root_wg)
  [ $RC -eq 0 ] && [ "$ROW" = "warganet/auto/105/0" ] && ok "$L jangkar sah WG persis ($ROW)" || bad "$L jangkar WG rc=$RC row=$ROW"
  OUT=$(printf "CALL qris_notify_watch_anchor('777777777777',205); SELECT 'anchored'" | notify_v2); RC=$?
  ROW=$(printf "SELECT CONCAT(account,'/',provider,'/',log_id,'/',target_id) FROM a103_v2_iso.qris_evidence_watch WHERE digits='777777777777'" | root_v2)
  [ $RC -eq 0 ] && [ "$ROW" = "netter-shopeepay/auto/205/0" ] && ok "$L jangkar sah v2 persis ($ROW)" || bad "$L jangkar v2 rc=$RC row=$ROW"
  # Mentah + writer EXECUTE + definer login.
  OUT=$(printf "SELECT COUNT(*) FROM paylist_manual_releases" | notify_wg); RC=$?
  [ $RC -ne 0 ] && ok "$L SELECT mentah releases WG ditolak" || bad "$L mentah WG lolos"
  OUT=$(printf "SELECT COUNT(*) FROM qris_evidence_bindings" | notify_v2); RC=$?
  [ $RC -ne 0 ] && ok "$L SELECT mentah bindings v2 ditolak" || bad "$L mentah v2 lolos"
  OUT=$(printf "CALL paylist_notify_watch_anchor('999999999999',105)" | writer_wg); RC=$?
  [ $RC -ne 0 ] && ok "$L writer tanpa EXECUTE prosedur WG (rc=$RC)" || bad "$L writer EXECUTE WG lolos"
  OUT=$(printf "CALL qris_notify_watch_anchor('777777777777',205)" | writer_v2); RC=$?
  [ $RC -ne 0 ] && ok "$L writer tanpa EXECUTE prosedur v2 (rc=$RC)" || bad "$L writer EXECUTE v2 lolos"
  OUT=$(sql_as 172.35.0.98 a103_definer_wg "$DEF_WG_PW" "$BASE/tls/wg/ca.pem" a103_wg_iso <<< "SELECT 1"); RC=$?
  [ $RC -ne 0 ] && ok "$L definer WG tidak bisa login aplikasi (lock/non-login, rc=$RC)" || bad "$L definer WG bisa login"
  OUT=$(sql_as 172.35.0.99 a103_definer_v2 "$DEF_V2_PW" "$BASE/tls/v2/ca.pem" a103_v2_iso <<< "SELECT 1"); RC=$?
  [ $RC -ne 0 ] && ok "$L definer v2 tidak bisa login aplikasi (rc=$RC)" || bad "$L definer v2 bisa login"
}
check_path fresh
# Rerun idempoten (already-revoked aman) + definisi sama.
migrate --manifest-out manifest-fresh-rerun.json > gen/fresh-rerun.log 2>&1; RC=$?
ck "fresh rerun penuh idempoten already-revoked aman" $RC
# Rollback park fresh.
migrate --mode rollback-park > gen/fresh-park.log 2>&1; RC=$?
ck "fresh rollback-park rc=0" $RC
OUT=$(printf "SELECT COUNT(*) FROM paylist_notify_tuple_status" | notify_wg); RC=$?
[ $RC -ne 0 ] && ok "fresh park: SELECT view dicabut (ACK park)" || bad "fresh park view lolos"
OUT=$(printf "CALL paylist_notify_watch_anchor('999999999999',105)" | notify_wg); RC=$?
[ $RC -ne 0 ] && ok "fresh park: EXECUTE prosedur dicabut" || bad "fresh park proc lolos"
OUT=$(printf "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('111111111111','warganet','auto',105,0)" | notify_wg); RC=$?
[ $RC -ne 0 ] && ok "fresh park: INSERT watch tetap absen (no fallback A101)" || bad "fresh park INSERT lolos"
OUT=$(printf "SHOW CREATE PROCEDURE a103_wg_iso.paylist_notify_watch_anchor" | root_wg)
printf '%s' "$OUT" | grep -qi "charset ascii" && printf '%s' "$OUT" | grep -qi "binary" \
  && ok "fresh park: definisi prosedur baru dipertahankan" || bad "fresh park definisi basi"
migrate --manifest-out manifest-fresh.json > gen/fresh-restore.log 2>&1; RC=$?
ck "fresh sesudah park rerun migrasi pulih" $RC
# --- Jalur EXISTING/PARTIAL A101 -> A102 ---
echo "== JALUR EXISTING/PARTIAL A101 =="
reset_path existing
OUT=$(printf "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('999999999999','warganet','gopay',424242,777)" | notify_wg); RC=$?
if [ $RC -eq 0 ]; then VULN=$((VULN+1)); echo "VULN existing pra: poisoning INSERT watch WG BERHASIL (keadaan A101)"
  printf "DELETE FROM a103_wg_iso.paylist_evidence_watch WHERE digits='999999999999'" | root_wg >/dev/null
else bad "existing pra poisoning tidak tereproduksi rc=$RC"; fi
OUT=$(printf "SELECT tuple_sha256 IS NOT NULL FROM paylist_notify_tuple_status" | notify_wg); RC=$?
[ $RC -eq 0 ] && ok "existing pra: view lama A101 tanpa recomputed (R1 terbuka)" || bad "existing pra view lama"
# Interrupted sesudah fase revoke.
migrate --stop-after revoke > gen/existing-stop.log 2>&1; RC=$?
tail -6 gen/existing-stop.log
[ $RC -eq 3 ] && ok "existing interrupted sesudah revoke rc=3" || bad "existing stop rc=$RC"
grep -E "revoke (INSERT watch|SELECT mentah)" gen/existing-stop.log | head -6
OUT=$(printf "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('999999999999','warganet','gopay',424242,777)" | notify_wg); RC=$?
[ $RC -ne 0 ] && ok "existing partial: INSERT watch WG (kolom+role) sudah tertutup" || bad "existing partial INSERT WG lolos"
OUT=$(printf "INSERT INTO qris_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('777777777777','netter-shopeepay','gopay',424244,888)" | notify_v2); RC=$?
[ $RC -ne 0 ] && ok "existing partial: INSERT watch v2 (kolom+tabel+db+global) tertutup" || bad "existing partial INSERT v2 lolos"
OUT=$(printf "SELECT COUNT(*) FROM paylist_notify_tuple_status" | notify_wg); RC=$?
[ $RC -ne 0 ] && ok "existing partial: view lama terparkir (SELECT dicabut)" || bad "existing partial view lolos"
migrate --manifest-out manifest-existing.json > gen/existing.log 2>&1; RC=$?
tail -5 gen/existing.log
ck "existing rerun migrasi penuh konvergen rc=0" $RC
NPC=$(grep -c "PASS post" gen/existing.log); echo "existing postcondition PASS lines=$NPC"
[ "$NPC" -gt 40 ] && ! grep -q "FAIL post" gen/existing.log && ok "existing postcondition hijau ($NPC PASS, 0 FAIL)" || bad "existing postcondition"
check_path existing
migrate --manifest-out manifest-existing-rerun.json > gen/existing-rerun.log 2>&1; RC=$?
ck "existing rerun penuh idempoten already-revoked aman" $RC
migrate --mode rollback-park > gen/existing-park.log 2>&1; RC=$?
ck "existing rollback-park rc=0" $RC
OUT=$(printf "SELECT COUNT(*) FROM qris_notify_tuple_status" | notify_v2); RC=$?
[ $RC -ne 0 ] && ok "existing park: SELECT view v2 dicabut" || bad "existing park view lolos"
OUT=$(printf "INSERT INTO qris_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('222222222222','netter-shopeepay','auto',205,0)" | notify_v2); RC=$?
[ $RC -ne 0 ] && ok "existing park: INSERT watch tetap absen" || bad "existing park INSERT lolos"
migrate --manifest-out manifest-existing.json > gen/existing-restore.log 2>&1; RC=$?
ck "existing sesudah park rerun migrasi pulih" $RC
# --- Konvergensi persis fresh vs existing ---
python3 - <<'PY'
import json, sys
f=json.load(open("manifest-fresh.json")); e=json.load(open("manifest-existing.json"))
fr=json.load(open("manifest-fresh-rerun.json")); er=json.load(open("manifest-existing-rerun.json"))
ok=True
for b in ("wg","v2"):
    for k in ("definitions","grants","definer_account_locked"):
        same = f[b][k]==e[b][k]
        print(f"konvergensi {b} {k}: {'SAMA PERSIS' if same else 'BEDA'}")
        if not same:
            ok=False
            if k=="definitions":
                for n in f[b][k]:
                    if f[b][k][n]!=e[b][k].get(n): print(" beda",n,f[b][k][n],e[b][k].get(n))
            if k=="grants":
                for w in f[b][k]:
                    if f[b][k][w]!=e[b][k].get(w):
                        print(" beda grants",w); print("  fresh",f[b][k][w]); print("  exist",e[b][k].get(w))
    print(f"rerun definisi {b} fresh={'sama' if f[b]['definitions']==fr[b]['definitions'] else 'BEDA'} existing={'sama' if e[b]['definitions']==er[b]['definitions'] else 'BEDA'}")
    ok = ok and f[b]['definitions']==fr[b]['definitions'] and e[b]['definitions']==er[b]['definitions']
    for n,h in sorted(f[b]["definitions"].items()): print(f" def {b} {n} sha256={h}")
sys.exit(0 if ok else 1)
PY
ck "konvergensi definisi+grants+lock fresh=existing persis, rerun stabil" $?
cleanup; trap - EXIT
LEFTC=$(docker ps -a --filter name=a103m1-db-wg --filter name=a103m1-db-v2 -q | wc -l)
LEFTN=$(docker network ls --filter name=a103m1-net -q | wc -l)
LEFTF=0; [ -e tls ] && LEFTF=1; [ -e gen ] && LEFTF=1
echo "container iso sisa=$LEFTC network sisa=$LEFTN berkas tls/gen sisa=$LEFTF (wajib 0)"
[ "$LEFTC" = 0 ] && [ "$LEFTN" = 0 ] && [ "$LEFTF" = 0 ]
ck "cleanup container+network+secret iso" $?
echo "AUDIT103 M1 PASS=$PASS FAIL=$FAIL VULN_PRA=$VULN waktu=$(date -Is)"
[ "$FAIL" = 0 ]
