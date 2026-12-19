#!/bin/bash
# Audit101-B harness iso grant SELECT sempit principal notify.
# laptopgrt2 saja; container MariaDB sintetik sekali pakai,
# tanpa network, tanpa staging/produksi/deV2. Secret acak per
# run, tidak dicetak, dibuang cleanup.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
cd "$(dirname "$0")"
PASS=0; FAIL=0
ok()  { PASS=$((PASS+1)); echo "PASS $1"; }
bad() { FAIL=$((FAIL+1)); echo "FAIL $1"; }
CT=a101g-db
cleanup() { docker rm -f "$CT" >/dev/null 2>&1; true; }
trap cleanup EXIT
cleanup

# --- Statik: delta tidak memuat grant lebar/tulis ---
if grep -E '^GRANT' grant-delta.sql | grep -qvE '^GRANT SELECT'; then
  bad "S1 delta memuat GRANT non-SELECT"
else ok "S1 semua GRANT delta = SELECT"; fi
if grep -E '^GRANT SELECT ON' grant-delta.sql | grep -qvE 'notify_(tuple|binding|release|watch|receipt_claim)_status'; then
  bad "S2 SELECT tabel utuh di luar view status"
else ok "S2 SELECT tabel utuh hanya view status"; fi
NGRANT=$(grep -c '^GRANT' grant-delta.sql)
[ "$NGRANT" = "13" ] && ok "S3 jumlah GRANT delta=13" || bad "S3 GRANT=$NGRANT mau 13"

run_version() {
  IMG=$1; TAG=$2
  echo "== MariaDB $IMG =="
  ROOTPW=$(openssl rand -hex 18); WGPW=$(openssl rand -hex 18); V2PW=$(openssl rand -hex 18)
  cleanup
  docker run -d --name "$CT" --network none --memory=320m \
    -e MARIADB_ROOT_PASSWORD="$ROOTPW" "$IMG" \
    --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=20 >/dev/null \
    || { bad "$TAG container start"; return; }
  for i in $(seq 1 90); do
    docker exec -e MYSQL_PWD="$ROOTPW" "$CT" mariadb -uroot -N -e "SELECT 1" >/dev/null 2>&1 && break
    sleep 1
  done
  VER=$(docker exec -e MYSQL_PWD="$ROOTPW" "$CT" mariadb -uroot -N -e "SELECT VERSION()" 2>/dev/null)
  echo "$TAG version=$VER"
  root_sql() { docker exec -i -e MYSQL_PWD="$ROOTPW" "$CT" mariadb -uroot -N 2>&1; }
  wg_sql()   { docker exec -i -e MYSQL_PWD="$WGPW" "$CT" mariadb -unotify_wg -N wg_iso 2>&1; }
  v2_sql()   { docker exec -i -e MYSQL_PWD="$V2PW" "$CT" mariadb -unotify_v2 -N v2_iso 2>&1; }
  pos() { # label userfn sql expect-substr
    OUT=$(printf '%s' "$3" | $2); RC=$?
    if [ $RC -eq 0 ] && printf '%s' "$OUT" | grep -qF "$4"; then ok "$TAG $1"
    else bad "$TAG $1 rc=$RC out=$(printf '%s' "$OUT" | head -c 160)"; fi
  }
  neg() { # label userfn sql
    OUT=$(printf '%s' "$3" | $2); RC=$?
    if [ $RC -ne 0 ] && printf '%s' "$OUT" | grep -qE 'ERROR (1142|1143|1044|1045)'; then ok "$TAG $1 ditolak"
    else bad "$TAG $1 rc=$RC out=$(printf '%s' "$OUT" | head -c 160)"; fi
  }

  # Skema sintetik + kolom sensitif ekstra + user tanpa grant target.
  root_sql >/dev/null <<SQL
CREATE DATABASE wg_iso; CREATE DATABASE v2_iso; CREATE DATABASE other_iso;
CREATE TABLE other_iso.secret (x VARCHAR(32)); INSERT INTO other_iso.secret VALUES ('rahasia-iso');
CREATE USER 'notify_wg'@'%' IDENTIFIED BY '$WGPW';
CREATE USER 'notify_v2'@'%' IDENTIFIED BY '$V2PW';
CREATE TABLE wg_iso.paylist_legacy_tombstone_total (total BIGINT PRIMARY KEY, note VARCHAR(64));
INSERT INTO wg_iso.paylist_legacy_tombstone_total VALUES (150159,'catatan-sensitif');
CREATE TABLE wg_iso.paylist_code_tombstone (id BIGINT PRIMARY KEY, invoice_id BIGINT, idtrx VARCHAR(64), reason VARCHAR(64), expected_nominal BIGINT);
INSERT INTO wg_iso.paylist_code_tombstone VALUES (1,777,'trx-sensitif','alasan-sensitif',160217);
CREATE TABLE wg_iso.paylist_allocation_generations (id BIGINT PRIMARY KEY, payment_id BIGINT, kode_unik INT, expected_nominal BIGINT, kind VARCHAR(24), allocated_at DATETIME);
INSERT INTO wg_iso.paylist_allocation_generations VALUES (1,777,217,160217,'alloc','2026-12-01 00:00:00');
CREATE TABLE wg_iso.paylist_manual_operations (account VARCHAR(64), operation_key_hash CHAR(64) PRIMARY KEY, actor VARCHAR(64), payment_id INT, id_pelanggan INT, state VARCHAR(16), result_code INT, result_json TEXT, idtrx VARCHAR(64), amount BIGINT);
INSERT INTO wg_iso.paylist_manual_operations VALUES ('wg','aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','operator-iso',777,0,'settled',200,'{"kind":"paylist-release84","tuple":{"log_id":55,"payment_id":777,"target":"089900000001","amount":160217,"actor":"operator-iso","provider":"gopay","evidence_key":"bukti-sintetik-123456","paid_at":"2026-12-01 10:00:00","action":"manual-release","candidates":[777],"ledger_snapshot_ids":[]},"tuple_sha256":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","settlement":{"idtrx":"trx-iso-1"}}','trx-iso-1',160217);
CREATE TABLE wg_iso.paylist_evidence_bindings (evidence_key VARCHAR(191) PRIMARY KEY, log_id BIGINT, target_id BIGINT, action VARCHAR(24), bound_by VARCHAR(64));
INSERT INTO wg_iso.paylist_evidence_bindings VALUES ('bukti-sintetik-123456',55,777,'manual-release','operator-iso');
CREATE TABLE wg_iso.paylist_manual_releases (id BIGINT PRIMARY KEY, account VARCHAR(64), log_id BIGINT, payment_id INT, evidence_key VARCHAR(191), bound_by VARCHAR(64), provider VARCHAR(16), amount BIGINT, action VARCHAR(24), consumed_at DATETIME NULL, idtrx VARCHAR(64));
INSERT INTO wg_iso.paylist_manual_releases VALUES (1,'wg',55,777,'bukti-sintetik-123456','operator-iso','gopay',160217,'manual-release','2026-12-01 10:01:00','trx-iso-1');
CREATE TABLE wg_iso.paylist_evidence_watch (digits VARCHAR(32), account VARCHAR(64), provider VARCHAR(16), log_id BIGINT, target_id BIGINT, PRIMARY KEY(digits,account));
INSERT INTO wg_iso.paylist_evidence_watch VALUES ('123456789012','wg','gopay',55,777);
CREATE TABLE wg_iso.paylist_receipt_claims (receipt_ref VARCHAR(191) PRIMARY KEY, log_id BIGINT, account VARCHAR(64));
INSERT INTO wg_iso.paylist_receipt_claims VALUES ('shopee:123456789012',55,'wg');
CREATE TABLE wg_iso.paylist_retention_config (merchant_id VARCHAR(64) PRIMARY KEY, retention_days INT, updated_by VARCHAR(64));
INSERT INTO wg_iso.paylist_retention_config VALUES ('__default__',30,'operator-iso');
CREATE TABLE v2_iso.paylist_code_tombstone (id BIGINT PRIMARY KEY, invoice_id BIGINT, reason VARCHAR(64), expected_nominal BIGINT);
INSERT INTO v2_iso.paylist_code_tombstone VALUES (1,888,'alasan-sensitif',170118);
CREATE TABLE v2_iso.qris_allocation_generations (id BIGINT PRIMARY KEY, payment_id BIGINT, kode_unik INT, expected_nominal BIGINT, kind VARCHAR(24), allocated_at DATETIME);
INSERT INTO v2_iso.qris_allocation_generations VALUES (1,888,118,170118,'alloc','2026-12-01 00:00:00');
CREATE TABLE v2_iso.qris_release_operations (account VARCHAR(64), operation_key_hash CHAR(64) PRIMARY KEY, actor VARCHAR(64), payment_id INT, id_pelanggan INT, state VARCHAR(16), result_code INT, result_json TEXT, idtrx VARCHAR(64), amount BIGINT);
INSERT INTO v2_iso.qris_release_operations VALUES ('v2','cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc','operator-iso',888,999,'settled',200,'{"kind":"qris-release84","tuple":{"log_id":66,"payment_id":888,"target":"999","amount":170118,"actor":"operator-iso","provider":"shopeepay","evidence_key":"bukti-v2-654321","paid_at":"2026-12-01 10:00:00","action":"manual-release","candidates":[888],"ledger_snapshot_ids":[]},"tuple_sha256":"dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd","settlement":{"idtrx":"trx-v2-1"}}','trx-v2-1',170118);
CREATE TABLE v2_iso.qris_evidence_bindings (evidence_key VARCHAR(191) PRIMARY KEY, log_id BIGINT, target_id BIGINT, action VARCHAR(24), bound_by VARCHAR(64));
INSERT INTO v2_iso.qris_evidence_bindings VALUES ('bukti-v2-654321',66,888,'manual-release','operator-iso');
CREATE TABLE v2_iso.qris_manual_releases (id BIGINT PRIMARY KEY, account VARCHAR(64), log_id BIGINT, payment_id INT, evidence_key VARCHAR(191), bound_by VARCHAR(64), provider VARCHAR(16), amount BIGINT, action VARCHAR(24), consumed_at DATETIME NULL, idtrx VARCHAR(64));
INSERT INTO v2_iso.qris_manual_releases VALUES (1,'v2',66,888,'bukti-v2-654321','operator-iso','shopeepay',170118,'manual-release','2026-12-01 10:01:00','trx-v2-1');
SQL
  [ $? -eq 0 ] && ok "$TAG setup sintetik" || bad "$TAG setup sintetik"

  # Baseline pra-delta: gap audit100 ter-reproduksi (ditolak).
  neg "B1 pra-delta tombstone WG" wg_sql "SELECT total FROM paylist_legacy_tombstone_total;"
  neg "B2 pra-delta ops WG" wg_sql "SELECT state FROM paylist_manual_operations;"

  # Terapkan delta (placeholder -> iso; definer root HANYA sintetik,
  # produksi wajib writer otoritas — lihat grant-delta.sql).
  sed -e 's/<schema_wg>/wg_iso/g' -e 's/<schema_v2>/v2_iso/g' \
      -e "s/'paylist_notify_wg'@'<host>'/'notify_wg'@'%'/g" \
      -e "s/'qris_notify_v2'@'<host>'/'notify_v2'@'%'/g" \
      -e "s/DEFINER='<writer_wg>'@'<writer_host>'/DEFINER='root'@'localhost'/" \
      -e "s/DEFINER='<writer_v2>'@'<writer_host>'/DEFINER='root'@'localhost'/" \
      grant-delta.sql | root_sql >/dev/null
  [ $? -eq 0 ] && ok "$TAG delta terpasang iso" || bad "$TAG delta terpasang iso"

  EVH=$(printf 'bukti-sintetik-123456' | sha256sum | cut -d' ' -f1)
  DGH=$(printf '123456789012' | sha256sum | cut -d' ' -f1)
  RCH=$(printf 'shopee:123456789012' | sha256sum | cut -d' ' -f1)
  EV2=$(printf 'bukti-v2-654321' | sha256sum | cut -d' ' -f1)

  # Positif: bentuk query persis matcher/view.
  pos "P1 tombstone total WG" wg_sql "SELECT total FROM paylist_legacy_tombstone_total;" "150159"
  pos "P2 code tombstone WG" wg_sql "SELECT expected_nominal, invoice_id FROM paylist_code_tombstone;" "160217"
  pos "P3 generasi WG" wg_sql "SELECT id, payment_id, kode_unik, expected_nominal, kind, allocated_at FROM paylist_allocation_generations WHERE payment_id=777 ORDER BY id DESC LIMIT 1;" "alloc"
  pos "P4 tuple view WG settled+hash" wg_sql "SELECT state, tuple_log_id, tuple_target, tuple_evidence_sha256, settlement_idtrx FROM paylist_notify_tuple_status WHERE operation_key_hash=REPEAT('a',64);" "$EVH"
  pos "P5 binding view WG via hash" wg_sql "SELECT log_id, target_id, action FROM paylist_notify_binding_status WHERE evidence_sha256='$EVH';" "777"
  pos "P6 release view WG" wg_sql "SELECT payment_id, evidence_sha256, consumed_at IS NOT NULL FROM paylist_notify_release_status WHERE log_id=55;" "$EVH"
  pos "P7 watch view WG via hash" wg_sql "SELECT provider, log_id FROM paylist_notify_watch_status WHERE digits_sha256='$DGH' AND account='wg';" "gopay"
  pos "P8 receipt claim view WG via hash" wg_sql "SELECT log_id FROM paylist_notify_receipt_claim_status WHERE receipt_sha256='$RCH';" "55"
  pos "P9 code tombstone v2" v2_sql "SELECT expected_nominal, invoice_id FROM paylist_code_tombstone;" "170118"
  pos "P10 generasi v2" v2_sql "SELECT id, payment_id, kode_unik, expected_nominal, kind, allocated_at FROM qris_allocation_generations WHERE payment_id=888 ORDER BY id DESC LIMIT 1;" "alloc"
  pos "P11 tuple view v2 settled+hash" v2_sql "SELECT state, tuple_evidence_sha256 FROM qris_notify_tuple_status WHERE operation_key_hash=REPEAT('c',64);" "$EV2"
  pos "P12 binding+release view v2" v2_sql "SELECT (SELECT log_id FROM qris_notify_binding_status WHERE evidence_sha256='$EV2'), (SELECT payment_id FROM qris_notify_release_status WHERE log_id=66);" "888"

  # Negatif privilege: kolom sensitif, tulis, DDL, lintas skema.
  neg "N1 note tombstone WG" wg_sql "SELECT note FROM paylist_legacy_tombstone_total;"
  neg "N2 reason/idtrx code tombstone WG" wg_sql "SELECT reason, idtrx FROM paylist_code_tombstone;"
  neg "N3 INSERT generasi WG" wg_sql "INSERT INTO paylist_allocation_generations VALUES (2,777,1,1,'alloc',NOW());"
  neg "N4 result_json ops WG" wg_sql "SELECT result_json FROM paylist_manual_operations;"
  neg "N5 evidence_key bindings WG" wg_sql "SELECT evidence_key FROM paylist_evidence_bindings;"
  neg "N6 evidence_key releases WG" wg_sql "SELECT evidence_key FROM paylist_manual_releases;"
  neg "N7 digits watch mentah WG" wg_sql "SELECT digits FROM paylist_evidence_watch;"
  neg "N8 receipt_ref mentah WG" wg_sql "SELECT receipt_ref FROM paylist_receipt_claims;"
  neg "N9 UPDATE ops WG" wg_sql "UPDATE paylist_manual_operations SET state='bound';"
  neg "N10 INSERT bindings WG" wg_sql "INSERT INTO paylist_evidence_bindings VALUES ('x',1,1,'a','b');"
  neg "N11 DELETE releases WG" wg_sql "DELETE FROM paylist_manual_releases;"
  neg "N12 UPDATE consumed releases WG" wg_sql "UPDATE paylist_manual_releases SET consumed_at=NULL;"
  neg "N13 retention tanpa grant WG" wg_sql "SELECT retention_days FROM paylist_retention_config;"
  neg "N14 skema lain WG" wg_sql "SELECT x FROM other_iso.secret;"
  neg "N15 DDL WG" wg_sql "CREATE TABLE wg_iso.jahat (x INT);"
  neg "N16 GRANT WG" wg_sql "GRANT SELECT ON wg_iso.paylist_code_tombstone TO 'notify_wg'@'%';"
  neg "N17 lintas billing WG->v2 view" wg_sql "SELECT state FROM v2_iso.qris_notify_tuple_status;"
  neg "N18 result_json ops v2" v2_sql "SELECT result_json FROM qris_release_operations;"
  neg "N19 evidence_key bindings v2" v2_sql "SELECT evidence_key FROM qris_evidence_bindings;"
  neg "N20 UPDATE consumed releases v2" v2_sql "UPDATE qris_manual_releases SET consumed_at=NULL;"
  neg "N21 INSERT generasi v2" v2_sql "INSERT INTO qris_allocation_generations VALUES (2,888,1,1,'alloc',NOW());"
  neg "N22 lintas billing v2->WG view" v2_sql "SELECT state FROM wg_iso.paylist_notify_tuple_status;"

  # SHOW GRANTS: hitung baris grant non-USAGE persis.
  GW=$(printf "SHOW GRANTS FOR 'notify_wg'@'%%';" | root_sql | grep -cv 'GRANT USAGE')
  GV=$(printf "SHOW GRANTS FOR 'notify_v2'@'%%';" | root_sql | grep -cv 'GRANT USAGE')
  echo "$TAG grants notify_wg=$GW notify_v2=$GV"
  [ "$GW" = "8" ] && ok "$TAG SHOW GRANTS WG=8" || bad "$TAG SHOW GRANTS WG=$GW mau 8"
  [ "$GV" = "5" ] && ok "$TAG SHOW GRANTS v2=5" || bad "$TAG SHOW GRANTS v2=$GV mau 5"
  # Bukti mentah tidak bocor lewat view (cek isi, bukan hanya grant).
  OUT=$(printf "SELECT CONCAT_WS('|',tuple_kind,tuple_target,tuple_provider) FROM paylist_notify_tuple_status;" | wg_sql)
  printf '%s' "$OUT" | grep -q 'bukti-sintetik' && bad "$TAG bukti mentah bocor di view" || ok "$TAG bukti mentah absen di view WG"
  cleanup
  LEFT=$(docker ps -a --format '{{.Names}}' | grep -c "^$CT$" || true)
  [ "$LEFT" = "0" ] && ok "$TAG cleanup container sisa 0" || bad "$TAG cleanup sisa $LEFT"
}

echo "AUDIT101-B grant iso mulai $(date -Is) host=$(hostname)"
run_version mariadb:10.11.14 M1011
run_version mariadb:10.5.28 M105
echo "TOTAL PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
