#!/bin/bash
# Audit107 entrypoint safety harness — laptopgrt2 iso saja.
# Dua MariaDB docker disposable (wg 11.8.9 + v2 10.5.28),
# skema sintetis minimal (schema-iso.sql audit106 + stub
# tabel grant), TLS verify, akun host 172.%.
# Salinan harness provision-a107.py di-re-pin terukur
# (target/fingerprint/rendered/manifest fixture harness);
# berkas kiriman provision-a107.py TIDAK diubah pin-nya.
# Produksi/staging live tidak disentuh. Secret acak per run.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit107-work
cd "$BASE" || exit 2
for f in provision-a107.py principal-delta.sql schema-iso.sql; do
  [ -f "$BASE/$f" ] || { echo "GAGAL prasyarat $BASE/$f"; exit 2; }
done
echo "MODE=audit107-entrypoint mulai=$(date -Is) host=$(hostname)"
echo "provision-a107.py sha256=$(sha256sum provision-a107.py | cut -d' ' -f1)"
echo "principal-delta.sql sha256=$(sha256sum principal-delta.sql | cut -d' ' -f1)"
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
pw() { openssl rand -hex 18; }
ROOT_WG_PW=$(pw); ROOT_V2_PW=$(pw)
export A106_WG_NOTIFY_PW=$(pw) A106_WG_WRITER_PW=$(pw) A106_WG_RO_PW=$(pw)
export A106_WG_WORKER_PW=$(pw) A106_WG_WEB_PW=$(pw) A106_WG_DEFINER_PW=$(pw)
export A106_V2_NOTIFY_PW=$(pw) A106_V2_WRITER_PW=$(pw) A106_V2_RO_PW=$(pw)
export A106_V2_WORKER_PW=$(pw) A106_V2_WEB_PW=$(pw) A106_V2_DEFINER_PW=$(pw)
SLEEP_PID=""
cleanup() {
  [ -n "$SLEEP_PID" ] && kill "$SLEEP_PID" >/dev/null 2>&1
  docker rm -f a107-db-wg a107-db-v2 >/dev/null 2>&1
  docker network rm a107-net >/dev/null 2>&1
  rm -rf "$BASE/gen" "$BASE/tls" "$BASE/candidate" "$BASE/candidate-bad"
  true
}
trap cleanup EXIT
cleanup
mkdir -p "$BASE/gen" "$BASE/tls/wg" "$BASE/tls/v2" "$BASE/candidate"
chmod 700 "$BASE/gen"
docker network create --subnet 172.41.0.0/16 a107-net >/dev/null || exit 2
echo "network iso a107-net 172.41.0.0/16 dibuat"
mk_tls() {
  ( cd "$1" || exit 2
    openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem \
      -days 2 -nodes -subj "/CN=A107 CA $3" >/dev/null 2>&1 || exit 2
    openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
      -nodes -subj "/CN=$2" >/dev/null 2>&1 || exit 2
    printf 'subjectAltName=IP:%s,DNS:%s\n' "$2" "$3" > san.cnf
    openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
      -CAcreateserial -out server-cert.pem -days 2 -extfile san.cnf \
      >/dev/null 2>&1 || exit 2
    chmod 600 ca-key.pem; chmod 644 ca.pem server-cert.pem server-key.pem )
}
mk_tls "$BASE/tls/wg" 172.41.0.11 a107-db-wg || exit 2
mk_tls "$BASE/tls/v2" 172.41.0.12 a107-db-v2 || exit 2
cat "$BASE/tls/wg/ca.pem" "$BASE/tls/v2/ca.pem" > "$BASE/gen/ca-bundle.pem"
start_db() { # name ip hostname serverid tlsdir rootpw image
  docker run -d --name "$1" --network a107-net --ip "$2" --hostname "$3" \
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \
    "$7" --default-time-zone='+07:00' --ssl-ca=/tls/ca.pem \
    --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem \
    --server-id="$4" --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=40 >/dev/null
}
start_db a107-db-wg 172.41.0.11 a107-db-wg 10701 "$BASE/tls/wg" "$ROOT_WG_PW" mariadb:11.8.9 || exit 2
start_db a107-db-v2 172.41.0.12 a107-db-v2 10702 "$BASE/tls/v2" "$ROOT_V2_PW" mariadb:10.5.28 || exit 2
echo "image wg: $(docker image inspect mariadb:11.8.9 --format '{{.Id}}')"
echo "image v2: $(docker image inspect mariadb:10.5.28 --format '{{.Id}}')"
wait_db() { # container rootpw
  for i in $(seq 1 90); do
    docker exec -e MYSQL_PWD="$2" "$1" mariadb -h127.0.0.1 -uroot -N \
      -e "SELECT 1" >/dev/null 2>&1 && return 0
    sleep 1
  done; return 1
}
wait_db a107-db-wg "$ROOT_WG_PW"; ck "DB wg iso 11.8.9 hidup" $?
wait_db a107-db-v2 "$ROOT_V2_PW"; ck "DB v2 iso 10.5.28 hidup" $?
root_wg() { MYSQL_PWD="$ROOT_WG_PW" mariadb --no-defaults -h172.41.0.11 \
  -uroot --ssl-ca="$BASE/gen/ca-bundle.pem" --ssl-verify-server-cert "$@"; }
root_v2() { MYSQL_PWD="$ROOT_V2_PW" mariadb --no-defaults -h172.41.0.12 \
  -uroot --ssl-ca="$BASE/gen/ca-bundle.pem" --ssl-verify-server-cert "$@"; }
docker exec -e MYSQL_PWD="$ROOT_WG_PW" a107-db-wg mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'root'@'172.%' IDENTIFIED BY '$ROOT_WG_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
  CREATE DATABASE a107_wg_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
  FLUSH PRIVILEGES;" || exit 2
docker exec -e MYSQL_PWD="$ROOT_V2_PW" a107-db-v2 mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'root'@'172.%' IDENTIFIED BY '$ROOT_V2_PW' REQUIRE SSL;
  GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
  CREATE DATABASE a107_v2_iso CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
  FLUSH PRIVILEGES;" || exit 2
# Skema sintetis: schema-iso per seksi + stub tabel grant.
sed -n '/^-- === WG ===/,/^-- === V2 ===/p' schema-iso.sql | head -n -1 \
  | root_wg a107_wg_iso || exit 2
sed -n '/^-- === V2 ===/,$p' schema-iso.sql | root_v2 a107_v2_iso || exit 2
python3 - "$BASE" <<'PY' || exit 2
import importlib.util, pathlib, sys
base = pathlib.Path(sys.argv[1])
spec = importlib.util.spec_from_file_location(
    "prov", base / "provision-a107.py")
prov = importlib.util.module_from_spec(spec); spec.loader.exec_module(prov)
iso = {"wg": {"paylist_log","paylist_manual_operations",
  "paylist_evidence_bindings","paylist_manual_releases",
  "paylist_evidence_watch","paylist_receipt_claims",
  "paylist_legacy_tombstone_total","paylist_code_tombstone",
  "paylist_allocation_generations"},
 "v2": {"qris_notif_log","qris_release_operations",
  "qris_evidence_bindings","qris_manual_releases",
  "qris_evidence_watch","qris_receipt_claims",
  "paylist_legacy_tombstone_total","paylist_code_tombstone",
  "qris_allocation_generations"}}
for key in ("wg", "v2"):
    cols = {}
    for grants in prov.grants_for(key).values():
        for _priv, table, c in grants:
            cols.setdefault(table, set())
            if c:
                cols[table].update(x.strip() for x in c.split(","))
    lines = []
    for table in sorted(cols):
        cs = sorted(cols[table] - {"id"})
        if table in iso[key]:
            for c in cs:
                lines.append(
                    "ALTER TABLE `%s` ADD COLUMN IF NOT EXISTS "
                    "`%s` VARCHAR(191) NULL;" % (table, c))
        else:
            defs = ["`id` BIGINT PRIMARY KEY"] + [
                "`%s` VARCHAR(191) NULL" % c for c in cs]
            lines.append(
                "CREATE TABLE `%s` (%s) ENGINE=InnoDB DEFAULT "
                "CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;"
                % (table, ", ".join(defs)))
    (base / "gen" / ("stub-%s.sql" % key)).write_text(
        "\n".join(lines) + "\n")
    print("stub %s tabel=%d" % (key, len(cols)))
PY
root_wg a107_wg_iso < "$BASE/gen/stub-wg.sql" || exit 2
root_v2 a107_v2_iso < "$BASE/gen/stub-v2.sql" || exit 2
echo "skema sintetis iso terimpor $(date -Is)"
# Kandidat harness: delta persis + manifest 1 entri.
cp principal-delta.sql candidate/principal-delta.sql
(cd candidate && sha256sum principal-delta.sql > hashes-final.txt)
MANIFEST_SHA=$(sha256sum candidate/hashes-final.txt | cut -d' ' -f1)
# Salinan harness provision dengan pin fixture harness.
cp provision-a107.py gen/provision-harness.py
repin() { # file pasangan regex=repl... via python argv json sederhana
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
repin gen/provision-harness.py \
  'version="11\.8\.9", server_id="10601"=>version="11.8.9", server_id="10701"' \
  'hostname="laptopgrt2", schema="a106_wg_iso"=>hostname="a107-db-wg", schema="a107_wg_iso"' \
  'version="10\.5\.28", server_id="10602"=>version="10.5.28", server_id="10702"' \
  'hostname="a106-db-v2", schema="a106_v2_iso"=>hostname="a107-db-v2", schema="a107_v2_iso"' \
  "\"68f0ea0abe634e469db35475e94d8ad4890c43aadaa5fda86a192d2ebca9df44\"=>\"$MANIFEST_SHA\"" \
  'PIN_MANIFEST_ENTRIES = 28=>PIN_MANIFEST_ENTRIES = 1' \
  "\"wg\": \{\"fresh\": \"[0-9a-f]{64}\", \"provisioned\": \"[0-9a-f]{64}\"\}=>\"wg\": {\"fresh\": \"$ZERO64\", \"provisioned\": \"$ZERO64\"}" \
  "\"v2\": \{\"fresh\": \"[0-9a-f]{64}\", \"provisioned\": \"[0-9a-f]{64}\"\}=>\"v2\": {\"fresh\": \"$ZERO64\", \"provisioned\": \"$ZERO64\"}" \
  "PIN_RENDERED_DELTA = \{[^}]*\}=>PIN_RENDERED_DELTA = {\"wg\": \"$ZERO64\", \"v2\": \"$ZERO64\"}" \
  || exit 2
export A106_WG_HOST=172.41.0.11 A106_WG_PORT=3306 A106_WG_SCHEMA=a107_wg_iso \
  A106_WG_ADMIN_USER=root A106_WG_ADMIN_PW="$ROOT_WG_PW" \
  A106_V2_HOST=172.41.0.12 A106_V2_PORT=3306 A106_V2_SCHEMA=a107_v2_iso \
  A106_V2_ADMIN_USER=root A106_V2_ADMIN_PW="$ROOT_V2_PW" \
  A106_SSL_CA="$BASE/gen/ca-bundle.pem"
prov() { python3 "$BASE/gen/provision-harness.py" \
           --candidate-dir "$BASE/candidate" "$@"; }
cand_wg() { printf "SELECT COUNT(*) FROM mysql.user WHERE User IN ('paylist_notify_wg','a106_writer_wg','a106_ro_wg','a106_worker_wg','a106_web_wg','a106_definer_wg')" | root_wg -N; }
cand_v2() { printf "SELECT COUNT(*) FROM mysql.user WHERE User IN ('qris_notify_v2','a106_writer_v2','a106_ro_v2','a106_worker_v2','a106_web_v2','a106_definer_v2')" | root_v2 -N; }
locked_wg() { printf "SELECT COUNT(*) FROM mysql.global_priv WHERE User IN ('paylist_notify_wg','a106_writer_wg','a106_ro_wg','a106_worker_wg','a106_web_wg','a106_definer_wg') AND JSON_EXTRACT(Priv,'\$.account_locked')=true" | root_wg -N; }
locked_v2() { printf "SELECT COUNT(*) FROM mysql.global_priv WHERE User IN ('qris_notify_v2','a106_writer_v2','a106_ro_v2','a106_worker_v2','a106_web_v2','a106_definer_v2') AND JSON_EXTRACT(Priv,'\$.account_locked')=true" | root_v2 -N; }
try_login() { # host user pw
  MYSQL_PWD="$3" mariadb --no-defaults -h"$1" -u"$2" \
    --ssl-ca="$BASE/gen/ca-bundle.pem" --ssl-verify-server-cert \
    -N -e "SELECT 1" >/dev/null 2>&1
}
snapshot() { # outfile: auth hash+ssl+lock+grant counts, tidak dicetak
  { printf "SELECT User,Host,Password,ssl_type FROM mysql.user WHERE User LIKE 'a106%%' OR User LIKE 'paylist_notify%%' OR User LIKE 'qris_notify%%' ORDER BY 1,2" | root_wg -N
    printf "SELECT User,Host,Priv FROM mysql.global_priv WHERE User LIKE 'a106%%' OR User LIKE 'paylist_notify%%' ORDER BY 1,2" | root_wg -N
    printf "SELECT COUNT(*) FROM mysql.tables_priv WHERE User LIKE 'a106%%' OR User LIKE 'paylist_notify%%'" | root_wg -N
    printf "SELECT COUNT(*) FROM mysql.columns_priv WHERE User LIKE 'a106%%' OR User LIKE 'paylist_notify%%'" | root_wg -N
    printf "SELECT User,Host,Password,ssl_type FROM mysql.user WHERE User LIKE 'a106%%' OR User LIKE 'qris_notify%%' ORDER BY 1,2" | root_v2 -N
    printf "SELECT User,Host,Priv FROM mysql.global_priv WHERE User LIKE 'a106%%' OR User LIKE 'qris_notify%%' ORDER BY 1,2" | root_v2 -N
    printf "SELECT COUNT(*) FROM mysql.tables_priv WHERE User LIKE 'a106%%' OR User LIKE 'qris_notify%%'" | root_v2 -N
    printf "SELECT COUNT(*) FROM mysql.columns_priv WHERE User LIKE 'a106%%' OR User LIKE 'qris_notify%%'" | root_v2 -N
  } > "$1"
}
# Ukur fingerprint fresh + rendered, re-pin harness.
prov --mode print-fingerprint > gen/fp-fresh.log 2>&1; RC=$?
cat gen/fp-fresh.log; ck "print-fingerprint fresh rc=0" $RC
FP_WG_FRESH=$(awk '/^FINGERPRINT wg/{print $3}' gen/fp-fresh.log)
FP_V2_FRESH=$(awk '/^FINGERPRINT v2/{print $3}' gen/fp-fresh.log)
prov --mode print-rendered-pin > gen/rendered.log 2>&1; RC=$?
cat gen/rendered.log; ck "print-rendered-pin rc=0" $RC
RD_WG=$(awk '/^RENDERED wg/{print $3}' gen/rendered.log)
RD_V2=$(awk '/^RENDERED v2/{print $3}' gen/rendered.log)
repin gen/provision-harness.py \
  "\"wg\": \{\"fresh\": \"$ZERO64\"=>\"wg\": {\"fresh\": \"$FP_WG_FRESH\"" \
  "\"v2\": \{\"fresh\": \"$ZERO64\"=>\"v2\": {\"fresh\": \"$FP_V2_FRESH\"" \
  "PIN_RENDERED_DELTA = \{\"wg\": \"$ZERO64\", \"v2\": \"$ZERO64\"\}=>PIN_RENDERED_DELTA = {\"wg\": \"$RD_WG\", \"v2\": \"$RD_V2\"}" \
  || exit 2
echo "pin harness fresh wg=$FP_WG_FRESH v2=$FP_V2_FRESH rendered wg=$RD_WG v2=$RD_V2"
[ "$(cand_wg)" = "0" ] && [ "$(cand_v2)" = "0" ]
ck "fresh: nol akun kandidat kedua target" $?
# --- Negatif sebelum mutasi pertama ---
prov > gen/nogate.log 2>&1; RC=$?
cat gen/nogate.log
[ $RC -ne 0 ] && [ "$(cand_wg)" = "0" ] && [ "$(cand_v2)" = "0" ]
ck "provision tanpa --gate-held BLOCK nol mutasi" $?
cp -r candidate candidate-bad
echo "-- tamper" >> candidate-bad/principal-delta.sql
python3 gen/provision-harness.py --candidate-dir "$BASE/candidate-bad" \
  --gate-held > gen/tamper.log 2>&1; RC=$?
cat gen/tamper.log
[ $RC -ne 0 ] && grep -q "tamper" gen/tamper.log \
  && [ "$(cand_wg)" = "0" ] && [ "$(cand_v2)" = "0" ]
ck "kandidat tamper BLOCK sebelum koneksi/mutasi nol akun" $?
cp gen/provision-harness.py gen/provision-badrender.py
repin gen/provision-badrender.py \
  "\"v2\": \"$RD_V2\"\}=>\"v2\": \"$ZERO64\"}" || exit 2
python3 gen/provision-badrender.py --candidate-dir "$BASE/candidate" \
  --gate-held > gen/badrender.log 2>&1; RC=$?
cat gen/badrender.log
[ $RC -ne 0 ] && grep -q "sebelum mutasi pertama" gen/badrender.log \
  && [ "$(cand_wg)" = "0" ] && [ "$(cand_v2)" = "0" ]
ck "render pin mismatch target KEDUA: nol mutasi kedua target (a106 gagal di sini)" $?
docker stop a107-db-v2 >/dev/null
prov --gate-held > gen/v2down-pre.log 2>&1; RC=$?
cat gen/v2down-pre.log
[ $RC -ne 0 ] && [ "$(cand_wg)" = "0" ]
ck "target kedua unavailable di preflight: wg nol mutasi" $?
docker start a107-db-v2 >/dev/null; wait_db a107-db-v2 "$ROOT_V2_PW"
ck "v2 hidup lagi sesudah stop preflight" $?
# --- Provision bertahap ukur pin provisioned harness ---
# Tahap 1: pin provisioned dummy -> postcondition wg gagal,
# wg terkunci held, v2 belum tersentuh (partial-held).
prov --gate-held > gen/prov1.log 2>&1; RC=$?
cat gen/prov1.log
[ $RC -ne 0 ] && grep -q "PROVISION-PARTIAL-HELD" gen/prov1.log \
  && [ "$(locked_wg)" = "6" ] && [ "$(cand_v2)" = "0" ]
ck "postcondition wg gagal: wg 6/6 terkunci held, v2 nol akun" $?
try_login 172.41.0.11 paylist_notify_wg "$A106_WG_NOTIFY_PW"; RC=$?
[ $RC -ne 0 ]; ck "login notify wg ditolak saat locked-held (pw benar)" $?
prov --mode print-fingerprint > gen/fp-prov1.log 2>&1
cat gen/fp-prov1.log
FP_WG_PROV=$(awk '/^FINGERPRINT wg/{print $3}' gen/fp-prov1.log)
python3 - "$FP_WG_PROV" "$ZERO64" <<'PY' || exit 2
import pathlib, sys
p = pathlib.Path("gen/provision-harness.py"); s = p.read_text()
s = s.replace('"provisioned": "%s"' % sys.argv[2],
              '"provisioned": "%s"' % sys.argv[1], 1)
assert s.count(sys.argv[2]) == 1, "sisa dummy harus tepat v2"
p.write_text(s)
print("pin provisioned harness wg=%s (v2 masih dummy)" % sys.argv[1])
PY
# Tahap 2: wg locked-exact dilewati nol mutasi, v2 fresh
# dimutasi terkunci lalu postcondition dummy gagal.
prov --gate-held > gen/prov2.log 2>&1; RC=$?
cat gen/prov2.log
[ $RC -ne 0 ] && grep -q "PROVISION-PARTIAL-HELD" gen/prov2.log \
  && grep -q "held-check wg state=locked-exact" gen/prov2.log \
  && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "postcondition v2 gagal: kedua target 12/12 terkunci held" $?
prov --mode print-fingerprint > gen/fp-prov2.log 2>&1
cat gen/fp-prov2.log
FP_V2_PROV=$(awk '/^FINGERPRINT v2/{print $3}' gen/fp-prov2.log)
python3 - "$FP_V2_PROV" "$ZERO64" <<'PY' || exit 2
import pathlib, sys
p = pathlib.Path("gen/provision-harness.py"); s = p.read_text()
s = s.replace('"provisioned": "%s"' % sys.argv[2],
              '"provisioned": "%s"' % sys.argv[1], 1)
assert sys.argv[2] not in s, "dummy pin tersisa"
p.write_text(s)
print("pin provisioned harness v2=%s" % sys.argv[1])
PY
prov --gate-held > gen/prov3.log 2>&1; RC=$?
cat gen/prov3.log
[ $RC -eq 0 ] && grep -q "CONTROL_STATE=locked-held" gen/prov3.log \
  && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "provision default berakhir locked-held 12/12 terkunci" $?
try_login 172.41.0.12 a106_writer_v2 "$A106_V2_WRITER_PW"; RC=$?
[ $RC -ne 0 ]; ck "login writer v2 ditolak sebelum aktivasi" $?
# --- Existing exact nol reset ---
snapshot gen/snap1.txt
prov --gate-held > gen/prov-rerun.log 2>&1; RC=$?
cat gen/prov-rerun.log; snapshot gen/snap2.txt
[ $RC -eq 0 ] && cmp -s gen/snap1.txt gen/snap2.txt
ck "rerun locked-exact: auth/lock/SSL/grant identik nol reset" $?
# --- Interupsi antar-target: v2 reset fresh manual, wg held ---
printf "DROP USER 'qris_notify_v2'@'172.%%','a106_writer_v2'@'172.%%','a106_ro_v2'@'172.%%','a106_worker_v2'@'172.%%','a106_web_v2'@'172.%%','a106_definer_v2'@'172.%%'" | root_v2
printf "DROP VIEW IF EXISTS a107_v2_iso.qris_notify_tuple_status,a107_v2_iso.qris_notify_binding_status,a107_v2_iso.qris_notify_release_status,a107_v2_iso.qris_notify_watch_status,a107_v2_iso.qris_notify_receipt_claim_status; DROP PROCEDURE IF EXISTS a107_v2_iso.qris_notify_watch_anchor; DROP FUNCTION IF EXISTS a107_v2_iso.qris_php_json_string; DROP FUNCTION IF EXISTS a107_v2_iso.qris_tuple_id_array_canonical; DROP FUNCTION IF EXISTS a107_v2_iso.qris_notify_tuple_recomputed_sha256" | root_v2
prov --mode print-fingerprint > gen/fp-reset.log 2>&1
grep "^FINGERPRINT" gen/fp-reset.log
[ "$(awk '/^FINGERPRINT v2/{print $3}' gen/fp-reset.log)" = "$FP_V2_FRESH" ] \
  && [ "$(locked_wg)" = "6" ]
ck "simulasi interupsi: v2 fresh lagi, wg tetap terkunci held" $?
snapshot gen/snap-wg-before.txt
prov --gate-held > gen/prov-converge.log 2>&1; RC=$?
cat gen/prov-converge.log
[ $RC -eq 0 ] && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "konvergensi locked-exact + fresh -> kedua terkunci" $?
# --- Poison existing exact ---
printf "GRANT SELECT ON a107_wg_iso.payment TO 'a106_worker_wg'@'172.%%'" | root_wg
snapshot gen/snap-poison.txt
prov --gate-held > gen/poison-grant.log 2>&1; RC=$?
cat gen/poison-grant.log; snapshot gen/snap-poison2.txt
[ $RC -ne 0 ] && grep -q "tidak exact" gen/poison-grant.log \
  && cmp -s gen/snap-poison.txt gen/snap-poison2.txt
ck "poison grant ekstra BLOCK nol perubahan/reset" $?
printf "REVOKE SELECT ON a107_wg_iso.payment FROM 'a106_worker_wg'@'172.%%'" | root_wg
printf "ALTER USER 'a106_web_wg'@'172.%%' REQUIRE NONE" | root_wg
prov --gate-held > gen/poison-ssl.log 2>&1; RC=$?
cat gen/poison-ssl.log
[ $RC -ne 0 ] && grep -q "ssl_type" gen/poison-ssl.log \
  && [ "$(locked_wg)" = "6" ]
ck "poison SSL hilang BLOCK tetap terkunci" $?
printf "ALTER USER 'a106_web_wg'@'172.%%' REQUIRE SSL" | root_wg
printf "GRANT SELECT ON *.* TO 'a106_worker_wg'@'172.%%'" | root_wg
prov --gate-held > gen/poison-global.log 2>&1; RC=$?
cat gen/poison-global.log
[ $RC -ne 0 ] && grep -q "privilege global" gen/poison-global.log \
  && [ "$(locked_wg)" = "6" ]
ck "poison privilege global (access!=0) BLOCK tetap terkunci" $?
printf "REVOKE SELECT ON *.* FROM 'a106_worker_wg'@'172.%%'" | root_wg
# --- Aktivasi hanya cutover terencana ---
prov --activate > gen/activate-nogate.log 2>&1; RC=$?
cat gen/activate-nogate.log
[ $RC -ne 0 ] && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "--activate tanpa --gate-held BLOCK tetap terkunci" $?
docker stop a107-db-v2 >/dev/null
prov --gate-held --activate > gen/activate-v2down.log 2>&1; RC=$?
cat gen/activate-v2down.log
[ $RC -ne 0 ] && [ "$(locked_wg)" = "6" ]
ck "aktivasi saat target kedua unavailable: wg TIDAK ter-unlock" $?
docker start a107-db-v2 >/dev/null; wait_db a107-db-v2 "$ROOT_V2_PW"
prov --gate-held --activate > gen/activate.log 2>&1; RC=$?
cat gen/activate.log
[ $RC -eq 0 ] && grep -q "CONTROL_STATE=active" gen/activate.log \
  && [ "$(locked_wg)" = "1" ] && [ "$(locked_v2)" = "1" ]
ck "cutover --activate+--gate-held: non-definer unlock, definer tetap terkunci" $?
try_login 172.41.0.11 paylist_notify_wg "$A106_WG_NOTIFY_PW"; RC=$?
[ $RC -eq 0 ]; ck "login notify wg OK sesudah aktivasi" $?
try_login 172.41.0.11 a106_definer_wg "$A106_WG_DEFINER_PW"; RC=$?
[ $RC -ne 0 ]; ck "login definer wg tetap ditolak sesudah aktivasi" $?
snapshot gen/snap-active1.txt
prov --gate-held > gen/active-rerun.log 2>&1; RC=$?
cat gen/active-rerun.log; snapshot gen/snap-active2.txt
[ $RC -eq 0 ] && cmp -s gen/snap-active1.txt gen/snap-active2.txt \
  && [ "$(locked_wg)" = "1" ]
ck "rerun active-exact default: nol lock/reset tak terencana" $?
# --- Aktivasi parsial simulasi ---
printf "ALTER USER 'qris_notify_v2'@'172.%%' ACCOUNT LOCK; ALTER USER 'a106_writer_v2'@'172.%%' ACCOUNT LOCK; ALTER USER 'a106_ro_v2'@'172.%%' ACCOUNT LOCK; ALTER USER 'a106_worker_v2'@'172.%%' ACCOUNT LOCK; ALTER USER 'a106_web_v2'@'172.%%' ACCOUNT LOCK" | root_v2
prov --gate-held > gen/partial-default.log 2>&1; RC=$?
cat gen/partial-default.log
[ $RC -ne 0 ] && grep -q "aktivasi parsial" gen/partial-default.log \
  && [ "$(locked_wg)" = "1" ] && [ "$(locked_v2)" = "6" ]
ck "aktivasi parsial + default BLOCK nol mutasi kedua target" $?
prov --gate-held --activate > gen/partial-activate.log 2>&1; RC=$?
cat gen/partial-activate.log
[ $RC -eq 0 ] && [ "$(locked_wg)" = "1" ] && [ "$(locked_v2)" = "1" ]
ck "aktivasi parsial diselesaikan hanya --activate terencana" $?
# --- Emergency recover-park: sesi lama + target lain mati ---
MYSQL_PWD="$A106_WG_WRITER_PW" mariadb --no-defaults -h172.41.0.11 \
  -ua106_writer_wg --ssl-ca="$BASE/gen/ca-bundle.pem" \
  --ssl-verify-server-cert -N -e "SELECT SLEEP(30)" \
  > gen/sleep-session.log 2>&1 &
SLEEP_PID=$!
sleep 2
SESS=$(printf "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='a106_writer_wg'" | root_wg -N)
[ "$SESS" = "1" ]; ck "sesi writer wg lama hidup sebelum emergency" $?
docker stop a107-db-v2 >/dev/null
python3 gen/provision-harness.py --mode recover-park --target both \
  --external-hold-confirmed --candidate-dir /nonexistent-rusak \
  > gen/recover-partial.log 2>&1; RC=$?
cat gen/recover-partial.log
[ $RC -eq 3 ] && grep -q "PARTIAL" gen/recover-partial.log \
  && grep -q "RECOVER-PARKED" gen/recover-partial.log \
  && [ "$(locked_wg)" = "6" ]
ck "recover-park kandidat rusak + v2 mati: wg contained, hasil PARTIAL rc=3" $?
SESS=$(printf "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER IN ('paylist_notify_wg','a106_writer_wg','a106_ro_wg','a106_worker_wg','a106_web_wg','a106_definer_wg')" | root_wg -N)
[ "$SESS" = "0" ]; ck "sesi kandidat lama wg terdrain 0" $?
wait "$SLEEP_PID" 2>/dev/null; SLEEP_PID=""
try_login 172.41.0.11 a106_writer_wg "$A106_WG_WRITER_PW"; RC=$?
[ $RC -ne 0 ]; ck "denial efektif wg sesudah recover-park" $?
NOTIFY_VIEW=$(printf "SELECT COUNT(*) FROM mysql.tables_priv WHERE User='paylist_notify_wg' AND Table_name LIKE 'paylist_notify%%status'" | root_wg -N)
[ "$NOTIFY_VIEW" = "0" ]; ck "notify wg parked: grant view absen" $?
docker start a107-db-v2 >/dev/null; wait_db a107-db-v2 "$ROOT_V2_PW"
python3 gen/provision-harness.py --mode recover-park --target v2 \
  --external-hold-confirmed --candidate-dir /nonexistent-rusak \
  > gen/recover-v2.log 2>&1; RC=$?
cat gen/recover-v2.log
[ $RC -eq 0 ] && [ "$(locked_v2)" = "6" ] && [ "$(locked_wg)" = "6" ]
ck "recover-park v2 saja sesudah hidup: contained, wg tetap terkunci" $?
python3 gen/provision-harness.py --mode recover-park --target wg \
  > gen/recover-nohold.log 2>&1; RC=$?
cat gen/recover-nohold.log
[ $RC -ne 0 ] && [ "$(locked_wg)" = "6" ]
ck "recover-park tanpa external-hold BLOCK, tidak unlock" $?
# --- Park independen + unpark hanya aktivasi ---
prov --gate-held > gen/parked-default.log 2>&1; RC=$?
cat gen/parked-default.log
[ $RC -ne 0 ] && grep -q "parked" gen/parked-default.log \
  && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "state locked-parked + default BLOCK tetap held" $?
prov --gate-held --activate > gen/unpark-activate.log 2>&1; RC=$?
cat gen/unpark-activate.log
[ $RC -eq 0 ] && [ "$(locked_wg)" = "1" ] && [ "$(locked_v2)" = "1" ]
ck "unpark+aktivasi hanya cutover terencana" $?
docker stop a107-db-v2 >/dev/null
python3 gen/provision-harness.py --mode park --target wg \
  --external-hold-confirmed --candidate-dir /nonexistent-rusak \
  > gen/park-wg.log 2>&1; RC=$?
cat gen/park-wg.log
NOTIFY_VIEW=$(printf "SELECT COUNT(*) FROM mysql.tables_priv WHERE User='paylist_notify_wg' AND Table_name LIKE 'paylist_notify%%status'" | root_wg -N)
[ $RC -eq 0 ] && [ "$NOTIFY_VIEW" = "0" ]
ck "park wg independen saat v2 mati + kandidat rusak" $?
docker start a107-db-v2 >/dev/null; wait_db a107-db-v2 "$ROOT_V2_PW"
NOTIFY_VIEW_V2=$(printf "SELECT COUNT(*) FROM mysql.tables_priv WHERE User='qris_notify_v2' AND Table_name LIKE 'qris_notify%%status'" | root_v2 -N)
[ "$NOTIFY_VIEW_V2" = "5" ]
ck "park wg tidak menyentuh v2 (grant view v2 utuh 5)" $?
python3 gen/provision-harness.py --mode recover-park --target both \
  --external-hold-confirmed > gen/recover-final.log 2>&1; RC=$?
cat gen/recover-final.log
[ $RC -eq 0 ] && [ "$(locked_wg)" = "6" ] && [ "$(locked_v2)" = "6" ]
ck "recover-park final kedua target contained terkunci" $?
echo "RESULT audit107-entrypoint PASS=$PASS FAIL=$FAIL selesai=$(date -Is)"
[ "$FAIL" = "0" ]
