#!/bin/bash
# Audit102 R2 harness iso privilege final delta audit101 +
# kontrak watch tervalidasi. laptopgrt2 saja; container
# MariaDB sintetik sekali pakai --network none, nama unik
# audit102r2-db, secret acak tidak dicetak, cleanup sisa 0.
# Fase A = final delta apa adanya (poisoning yang berhasil
# dihitung VULN, bukan PASS). Fase B = kontrak tervalidasi.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
cd "$(dirname "$0")"
PASS=0; FAIL=0; VULN=0; RESID=0
ok()   { PASS=$((PASS+1)); echo "PASS $1"; }
bad()  { FAIL=$((FAIL+1)); echo "FAIL $1"; }
vuln() { VULN=$((VULN+1)); echo "VULN $1"; }
resid(){ RESID=$((RESID+1)); echo "RESIDUAL $1"; }
CT=audit102r2-db
cleanup() { docker rm -f "$CT" >/dev/null 2>&1; true; }
trap cleanup EXIT
cleanup

run_version() {
  IMG=$1; TAG=$2
  echo "== MariaDB $IMG =="
  ROOTPW=$(openssl rand -hex 18); WGPW=$(openssl rand -hex 18)
  V2PW=$(openssl rand -hex 18); WWPW=$(openssl rand -hex 18); WVPW=$(openssl rand -hex 18)
  cleanup
  docker run -d --name "$CT" --network none --memory=320m \
    -e MARIADB_ROOT_PASSWORD="$ROOTPW" "$IMG" \
    --skip-name-resolve --innodb-buffer-pool-size=32M \
    --performance-schema=OFF --max-connections=30 >/dev/null \
    || { bad "$TAG container start"; return; }
  # Tunggu server final stabil (init MariaDB sempat restart;
  # SELECT 1 sesaat bukan bukti siap — run2 M105 gagal di sini).
  READY=0
  for i in $(seq 1 180); do
    if docker exec -e MYSQL_PWD="$ROOTPW" "$CT" mariadb -uroot -N -e "SELECT 1" >/dev/null 2>&1; then
      READY=$((READY+1)); [ "$READY" -ge 3 ] && break
    else READY=0; fi
    sleep 2
  done
  VER=$(docker exec -e MYSQL_PWD="$ROOTPW" "$CT" mariadb -uroot -N -e "SELECT VERSION()" 2>/dev/null)
  echo "$TAG version=$VER"
  root_sql() { docker exec -i -e MYSQL_PWD="$ROOTPW" "$CT" mariadb -uroot -N 2>&1; }
  wg_sql()   { docker exec -i -e MYSQL_PWD="$WGPW" "$CT" mariadb -unotify_wg -N wg_iso 2>&1; }
  v2_sql()   { docker exec -i -e MYSQL_PWD="$V2PW" "$CT" mariadb -unotify_v2 -N v2_iso 2>&1; }
  ww_sql()   { docker exec -i -e MYSQL_PWD="$WWPW" "$CT" mariadb -uwriter_wg -N wg_iso 2>&1; }
  wv_sql()   { docker exec -i -e MYSQL_PWD="$WVPW" "$CT" mariadb -uwriter_v2 -N v2_iso 2>&1; }
  pos() { OUT=$(printf '%s' "$3" | $2); RC=$?
    if [ $RC -eq 0 ] && printf '%s' "$OUT" | grep -qF "$4"; then ok "$TAG $1"
    else bad "$TAG $1 rc=$RC out=$(printf '%s' "$OUT" | head -c 200)"; fi; }
  negsig() { OUT=$(printf '%s' "$3" | $2); RC=$?
    if [ $RC -ne 0 ] && printf '%s' "$OUT" | grep -q 'ERROR 1644'; then ok "$TAG $1 ditolak SIGNAL validasi"
    else bad "$TAG $1 rc=$RC out=$(printf '%s' "$OUT" | head -c 200)"; fi; }
  neg() { OUT=$(printf '%s' "$3" | $2); RC=$?
    if [ $RC -ne 0 ] && printf '%s' "$OUT" | grep -qE 'ERROR (1142|1143|1044|1045|1370|1644|1305|1318)'; then ok "$TAG $1 ditolak"
    else bad "$TAG $1 rc=$RC out=$(printf '%s' "$OUT" | head -c 200)"; fi; }
  # Poisoning fase A: sukses = VULN terbukti (bukan PASS).
  poison() { OUT=$(printf '%s' "$3" | $2); RC=$?
    if [ $RC -eq 0 ]; then vuln "$TAG $1 BERHASIL (final delta apa adanya)"
    else ok "$TAG $1 ternyata ditolak rc=$RC"; fi; }
  scalar() { printf '%s' "$2" | $1 | head -1; }

  root_sql >/dev/null <<SQL
CREATE DATABASE wg_iso; CREATE DATABASE v2_iso;
CREATE USER 'notify_wg'@'%' IDENTIFIED BY '$WGPW';
CREATE USER 'notify_v2'@'%' IDENTIFIED BY '$V2PW';
CREATE USER 'writer_wg'@'%' IDENTIFIED BY '$WWPW';
CREATE USER 'writer_v2'@'%' IDENTIFIED BY '$WVPW';
-- WG bentuk aktual (audit68 DDL): watch PK(digits,account),
-- receipt PK(receipt_ref).
CREATE TABLE wg_iso.paylist_log (id BIGINT PRIMARY KEY, receipt_ref VARCHAR(64), match_status VARCHAR(16), applied_at DATETIME NULL, matched_id_payment BIGINT NULL, matched_id_pelanggan BIGINT NULL, amount BIGINT);
INSERT INTO wg_iso.paylist_log VALUES
 (101,'shopee:111111111111','logged',NULL,NULL,NULL,160217),
 (102,'shopee:111111111111','logged',NULL,NULL,NULL,160217),
 (103,'shopee:333333333333','matched','2026-12-01 10:00:00',777,1,160217),
 (104,'gopay:444444444444','logged',NULL,NULL,NULL,160217),
 (105,'shopee:999999999999','logged',NULL,NULL,NULL,160217);
CREATE TABLE wg_iso.paylist_legacy_tombstone_total (total BIGINT PRIMARY KEY);
CREATE TABLE wg_iso.paylist_code_tombstone (expected_nominal BIGINT, invoice_id BIGINT);
CREATE TABLE wg_iso.paylist_allocation_generations (id BIGINT PRIMARY KEY, payment_id BIGINT, kode_unik INT, expected_nominal BIGINT, kind VARCHAR(24), allocated_at DATETIME);
CREATE TABLE wg_iso.paylist_manual_operations (account VARCHAR(64), operation_key_hash CHAR(64) PRIMARY KEY, actor VARCHAR(64), payment_id INT, id_pelanggan INT, state VARCHAR(16), result_code INT, result_json TEXT, idtrx VARCHAR(64), amount BIGINT);
CREATE TABLE wg_iso.paylist_evidence_bindings (evidence_key VARCHAR(191) PRIMARY KEY, log_id BIGINT, target_id BIGINT, action VARCHAR(24), bound_by VARCHAR(64));
CREATE TABLE wg_iso.paylist_manual_releases (id BIGINT PRIMARY KEY, account VARCHAR(64), log_id BIGINT, payment_id INT, evidence_key VARCHAR(191), bound_by VARCHAR(64), provider VARCHAR(16), amount BIGINT, action VARCHAR(24), consumed_at DATETIME NULL, idtrx VARCHAR(64));
CREATE TABLE wg_iso.paylist_evidence_watch (digits VARCHAR(32) NOT NULL, account VARCHAR(64) NOT NULL DEFAULT '', provider VARCHAR(16) NOT NULL, log_id INT NOT NULL, target_id INT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP(), PRIMARY KEY(digits,account));
INSERT INTO wg_iso.paylist_evidence_watch VALUES ('123456789012','warganet','gopay',55,777,NOW());
CREATE TABLE wg_iso.paylist_receipt_claims (receipt_ref VARCHAR(64) NOT NULL, log_id BIGINT UNSIGNED NOT NULL, claimed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP(), account VARCHAR(64) NOT NULL DEFAULT '', PRIMARY KEY(receipt_ref));
INSERT INTO wg_iso.paylist_receipt_claims VALUES ('shopee:123456789012',55,NOW(),'warganet');
-- v2 cermin dialek qris.
CREATE TABLE v2_iso.qris_notif_log (id BIGINT PRIMARY KEY, receipt_ref VARCHAR(64), match_status VARCHAR(16), applied_at DATETIME NULL, matched_id_proforma BIGINT NULL, matched_id_pelanggan BIGINT NULL, amount BIGINT);
INSERT INTO v2_iso.qris_notif_log VALUES
 (201,'shopee:222222222222','logged',NULL,NULL,NULL,170118),
 (202,'shopee:222222222222','logged',NULL,NULL,NULL,170118),
 (203,'shopee:888888888888','matched','2026-12-01 10:00:00',888,9,170118),
 (205,'shopee:777777777777','logged',NULL,NULL,NULL,170118);
CREATE TABLE v2_iso.paylist_legacy_tombstone_total (total BIGINT PRIMARY KEY);
CREATE TABLE v2_iso.paylist_code_tombstone (expected_nominal BIGINT, invoice_id BIGINT);
CREATE TABLE v2_iso.qris_allocation_generations (id BIGINT PRIMARY KEY, proforma_id BIGINT, kode_unik INT, expected_nominal BIGINT, kind VARCHAR(24), allocated_at DATETIME);
CREATE TABLE v2_iso.qris_release_operations (account VARCHAR(64), operation_key_hash CHAR(64) PRIMARY KEY, actor VARCHAR(64), payment_id INT, id_pelanggan INT, state VARCHAR(16), result_code INT, result_json TEXT, idtrx VARCHAR(64), amount BIGINT);
CREATE TABLE v2_iso.qris_evidence_bindings (evidence_key VARCHAR(191) PRIMARY KEY, log_id BIGINT, target_id BIGINT, action VARCHAR(24), bound_by VARCHAR(64));
CREATE TABLE v2_iso.qris_manual_releases (id BIGINT PRIMARY KEY, account VARCHAR(64), log_id BIGINT, payment_id INT, evidence_key VARCHAR(191), bound_by VARCHAR(64), provider VARCHAR(16), amount BIGINT, action VARCHAR(24), consumed_at DATETIME NULL, idtrx VARCHAR(64));
CREATE TABLE v2_iso.qris_evidence_watch (digits VARCHAR(32) NOT NULL, account VARCHAR(64) NOT NULL DEFAULT '', provider VARCHAR(16) NOT NULL, log_id INT NOT NULL, target_id INT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP(), PRIMARY KEY(digits,account));
INSERT INTO v2_iso.qris_evidence_watch VALUES ('123456789012','v2new','gopay',66,888,NOW());
CREATE TABLE v2_iso.qris_receipt_claims (receipt_ref VARCHAR(64) NOT NULL, log_id BIGINT UNSIGNED NOT NULL, claimed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP(), account VARCHAR(64) NOT NULL DEFAULT '', PRIMARY KEY(receipt_ref));
INSERT INTO v2_iso.qris_receipt_claims VALUES ('shopee:123456789012',66,NOW(),'v2new');
-- Definer writer minimal (bukan root): SELECT dasar view +
-- SELECT log utk prosedur + INSERT watch.
GRANT SELECT ON wg_iso.paylist_manual_operations TO 'writer_wg'@'%';
GRANT SELECT ON wg_iso.paylist_evidence_bindings TO 'writer_wg'@'%';
GRANT SELECT ON wg_iso.paylist_manual_releases TO 'writer_wg'@'%';
GRANT SELECT ON wg_iso.paylist_evidence_watch TO 'writer_wg'@'%';
GRANT SELECT ON wg_iso.paylist_receipt_claims TO 'writer_wg'@'%';
GRANT SELECT (id, receipt_ref, applied_at) ON wg_iso.paylist_log TO 'writer_wg'@'%';
GRANT INSERT (digits, account, provider, log_id, target_id) ON wg_iso.paylist_evidence_watch TO 'writer_wg'@'%';
GRANT SELECT ON v2_iso.qris_release_operations TO 'writer_v2'@'%';
GRANT SELECT ON v2_iso.qris_evidence_bindings TO 'writer_v2'@'%';
GRANT SELECT ON v2_iso.qris_manual_releases TO 'writer_v2'@'%';
GRANT SELECT ON v2_iso.qris_evidence_watch TO 'writer_v2'@'%';
GRANT SELECT ON v2_iso.qris_receipt_claims TO 'writer_v2'@'%';
GRANT SELECT (id, receipt_ref, applied_at) ON v2_iso.qris_notif_log TO 'writer_v2'@'%';
GRANT INSERT (digits, account, provider, log_id, target_id) ON v2_iso.qris_evidence_watch TO 'writer_v2'@'%';
-- Grant lebar pra-ada audit94 yang di-REVOKE delta WG /
-- ditahan v2 (simulasi komposisi aktual, bukan delta baru):
GRANT SELECT ON wg_iso.paylist_manual_releases TO 'notify_wg'@'%';
GRANT SELECT ON v2_iso.qris_evidence_bindings TO 'notify_v2'@'%';
GRANT SELECT ON v2_iso.qris_manual_releases TO 'notify_v2'@'%';
SQL
  [ $? -eq 0 ] && ok "$TAG setup sintetik+writer definer minimal" || bad "$TAG setup"

  # === FASE A: final delta audit101 apa adanya ===
  sed -e 's/<schema_wg>/wg_iso/g' -e 's/<schema_v2>/v2_iso/g' \
      -e "s/'paylist_notify_wg'@'<host>'/'notify_wg'@'%'/g" \
      -e "s/'qris_notify_v2'@'<host>'/'notify_v2'@'%'/g" \
      -e "s/DEFINER='<writer_wg>'@'<writer_host>'/DEFINER='writer_wg'@'%'/g" \
      -e "s/DEFINER='<writer_v2>'@'<writer_host>'/DEFINER='writer_v2'@'%'/g" \
      principal-delta-audit101.sql | root_sql >/dev/null
  [ $? -eq 0 ] && ok "$TAG A final delta terpasang (definer writer, bukan root)" || bad "$TAG A final delta"

  DGH=$(printf '123456789012' | sha256sum | cut -d' ' -f1)
  RCH=$(printf 'shopee:123456789012' | sha256sum | cut -d' ' -f1)
  pos "A P1 watch view WG via hash" wg_sql "SELECT provider,log_id,target_id FROM paylist_notify_watch_status WHERE digits_sha256='$DGH' AND account='warganet';" "gopay"
  pos "A P2 receipt view WG via hash" wg_sql "SELECT log_id FROM paylist_notify_receipt_claim_status WHERE receipt_sha256='$RCH';" "55"
  pos "A P3 watch view v2 via hash" v2_sql "SELECT provider,log_id FROM qris_notify_watch_status WHERE digits_sha256='$DGH' AND account='v2new';" "gopay"
  pos "A P4 receipt view v2 via hash" v2_sql "SELECT log_id FROM qris_notify_receipt_claim_status WHERE receipt_sha256='$RCH';" "66"

  neg "A N1 UPDATE watch WG" wg_sql "UPDATE paylist_evidence_watch SET log_id=999 WHERE digits='123456789012';"
  neg "A N2 DELETE watch WG" wg_sql "DELETE FROM paylist_evidence_watch WHERE digits='123456789012';"
  neg "A N3 UPDATE receipt claims WG" wg_sql "UPDATE paylist_receipt_claims SET log_id=999;"
  neg "A N4 DELETE receipt claims WG" wg_sql "DELETE FROM paylist_receipt_claims;"
  neg "A N5 INSERT receipt claim arbitrer WG" wg_sql "INSERT INTO paylist_receipt_claims (receipt_ref,log_id,account) VALUES ('shopee:999999999999',999,'warganet');"
  neg "A N6 UPDATE watch v2" v2_sql "UPDATE qris_evidence_watch SET target_id=1;"
  neg "A N7 DELETE watch v2" v2_sql "DELETE FROM qris_evidence_watch;"
  neg "A N8 UPDATE receipt claims v2" v2_sql "UPDATE qris_receipt_claims SET log_id=999;"
  neg "A N9 DELETE receipt claims v2" v2_sql "DELETE FROM qris_receipt_claims;"
  neg "A N10 INSERT receipt claim arbitrer v2" v2_sql "INSERT INTO qris_receipt_claims (receipt_ref,log_id,account) VALUES ('shopee:777777777777',999,'v2new');"
  neg "A N11 REPLACE watch WG" wg_sql "REPLACE INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('123456789012','warganet','auto',999,0);"
  neg "A N12 INSERT..ODKU watch WG" wg_sql "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('123456789012','warganet','auto',999,0) ON DUPLICATE KEY UPDATE log_id=999;"
  neg "A N13 INSERT watch kolom created_at WG" wg_sql "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id,created_at) VALUES ('555555555555','warganet','auto',101,0,'2000-01-01');"
  neg "A N14 SELECT digits mentah WG" wg_sql "SELECT digits FROM paylist_evidence_watch;"
  neg "A N15 SELECT receipt_ref mentah WG" wg_sql "SELECT receipt_ref FROM paylist_receipt_claims;"
  neg "A N16 INSERT bindings WG (watch jadi authority)" wg_sql "INSERT INTO paylist_evidence_bindings VALUES ('x',101,777,'manual-release','notify');"
  neg "A N17 INSERT releases WG" wg_sql "INSERT INTO paylist_manual_releases (id,account,log_id,payment_id,evidence_key,bound_by,provider,amount,action) VALUES (9,'warganet',101,777,'x','notify','gopay',1,'manual-release');"
  neg "A N18 INSERT ops WG" wg_sql "INSERT INTO paylist_manual_operations (account,operation_key_hash,state) VALUES ('warganet',REPEAT('e',64),'settled');"
  neg "A N19 UPDATE log matched/applied WG (scope delta)" wg_sql "UPDATE paylist_log SET matched_id_payment=777, applied_at=NOW() WHERE id=105;"
  neg "A N20 INSERT bindings v2" v2_sql "INSERT INTO qris_evidence_bindings VALUES ('x',201,888,'manual-release','notify');"
  neg "A N21 lintas skema WG->watch v2" wg_sql "INSERT INTO v2_iso.qris_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('666666666666','v2new','auto',201,0);"
  neg "A N22 lintas skema v2->watch WG" v2_sql "INSERT INTO wg_iso.paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('666666666666','warganet','auto',101,0);"

  # Poisoning yang dimungkinkan INSERT watch langsung:
  poison "A X1 WG digit masa depan+provider manual+log/target arbitrer" wg_sql "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('999999999999','warganet','gopay',424242,777);"
  poison "A X2 WG lintas-account" wg_sql "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('111111111111','akun-lain','auto',424243,0);"
  poison "A X3 v2 digit masa depan+provider manual+log/target arbitrer" v2_sql "INSERT INTO qris_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('777777777777','v2new','gopay',424244,888);"
  poison "A X4 v2 lintas-account" v2_sql "INSERT INTO qris_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('222222222222','akun-lain','auto',424245,0);"
  # Akibat: log sah 105/205 tiba, watch pemilik racun != log sah
  # => matcher menahan suspected (konsumsi diam-diam sbg dugaan,
  # bukan settlement; bindings tetap 0 = bukan authority).
  OWN=$(scalar root_sql "SELECT CONCAT(log_id,'/',provider,'/',target_id) FROM wg_iso.paylist_evidence_watch WHERE digits='999999999999' AND account='warganet';")
  [ "$OWN" = "424242/gopay/777" ] && vuln "$TAG A X5 watch racun WG mengonsumsi log sah 105 (owner=$OWN, held suspected)" || bad "$TAG A X5 owner=$OWN"
  BIND=$(scalar root_sql "SELECT (SELECT COUNT(*) FROM wg_iso.paylist_evidence_bindings)+(SELECT COUNT(*) FROM wg_iso.paylist_manual_releases)+(SELECT COUNT(*) FROM wg_iso.paylist_manual_operations);")
  [ "$BIND" = "0" ] && ok "$TAG A X6 watch racun tidak menciptakan binding/release/ops (bukan authority)" || bad "$TAG A X6 authority rows=$BIND"
  # View scan lebar: hash enumerable, semua baris terbaca.
  SCAN=$(scalar wg_sql "SELECT COUNT(*) FROM paylist_notify_watch_status;")
  [ "${SCAN:-0}" -ge 3 ] 2>/dev/null && resid "$TAG A X7 view watch WG scan semua baris=$SCAN (SHA digit enumerable, pseudonim bukan rahasia)" || bad "$TAG A X7 scan=$SCAN"
  # v2 raw evidence pra-ada masih terbaca (REVOKE ditahan delta).
  RAWV2=$(scalar v2_sql "SELECT COUNT(*) FROM qris_evidence_bindings;")
  [ "$RAWV2" = "0" ] && resid "$TAG A X8 v2 SELECT bindings/releases mentah pra-ada belum dicabut (paritas v2)" || bad "$TAG A X8 rawv2=$RAWV2"

  # Konkuren fase A: dua INSERT langsung digit sama.
  printf "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('121212121212','warganet','auto',101,0);" | wg_sql >/dev/null 2>&1 &
  P1=$!
  printf "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('121212121212','warganet','auto',102,0);" | wg_sql >/dev/null 2>&1 &
  P2=$!
  wait $P1; R1=$?; wait $P2; R2=$?
  CNT=$(scalar root_sql "SELECT COUNT(*) FROM wg_iso.paylist_evidence_watch WHERE digits='121212121212' AND account='warganet';")
  if [ "$CNT" = "1" ] && [ $(( (R1==0) + (R2==0) )) -eq 1 ]; then ok "$TAG A C1 konkuren INSERT sama: tepat 1 menang 1 konflik, 1 baris"
  else bad "$TAG A C1 cnt=$CNT r1=$R1 r2=$R2"; fi

  # === FASE B: kontrak tervalidasi ===
  # Bersihkan racun iso oleh root (reset fixture, bukan produksi).
  printf "DELETE FROM wg_iso.paylist_evidence_watch WHERE digits IN ('999999999999','111111111111','121212121212'); DELETE FROM v2_iso.qris_evidence_watch WHERE digits IN ('777777777777','222222222222');" | root_sql >/dev/null
  sed -e 's/<schema_wg>/wg_iso/g' -e 's/<schema_v2>/v2_iso/g' \
      -e 's/<account_v2>/v2new/g' \
      -e "s/'paylist_notify_wg'@'<host>'/'notify_wg'@'%'/g" \
      -e "s/'qris_notify_v2'@'<host>'/'notify_v2'@'%'/g" \
      -e "s/DEFINER='<writer_wg>'@'<writer_host>'/DEFINER='writer_wg'@'%'/g" \
      -e "s/DEFINER='<writer_v2>'@'<writer_host>'/DEFINER='writer_v2'@'%'/g" \
      -e "s/'<writer_wg>'@'<writer_host>'/'writer_wg'@'%'/g" \
      -e "s/'<writer_v2>'@'<writer_host>'/'writer_v2'@'%'/g" \
      validated-watch-contract.sql | root_sql >/dev/null
  [ $? -eq 0 ] && ok "$TAG B kontrak terpasang (REVOKE insert langsung + prosedur definer writer)" || bad "$TAG B kontrak"

  neg "B N1 INSERT watch langsung WG ditutup" wg_sql "INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('999999999999','warganet','gopay',424242,777);"
  neg "B N2 INSERT watch langsung v2 ditutup" v2_sql "INSERT INTO qris_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('777777777777','v2new','gopay',424244,888);"
  negsig "B N3 prosedur digit masa depan tanpa log WG" wg_sql "CALL paylist_notify_watch_anchor('999999999998',105);"
  negsig "B N4 prosedur log tidak ada WG" wg_sql "CALL paylist_notify_watch_anchor('999999999999',424242);"
  negsig "B N5 prosedur digit!=receipt log WG" wg_sql "CALL paylist_notify_watch_anchor('111111111111',105);"
  negsig "B N6 prosedur log sudah applied WG" wg_sql "CALL paylist_notify_watch_anchor('333333333333',103);"
  negsig "B N7 prosedur receipt non-shopee WG" wg_sql "CALL paylist_notify_watch_anchor('444444444444',104);"
  negsig "B N8 prosedur digit pendek WG" wg_sql "CALL paylist_notify_watch_anchor('12345',101);"
  negsig "B N9 prosedur digit non-angka WG" wg_sql "CALL paylist_notify_watch_anchor('11111111111a',101);"
  neg "B N10 prosedur argumen account/provider/target ekstra WG" wg_sql "CALL paylist_notify_watch_anchor('999999999999',105,'akun-lain','gopay',777);"
  negsig "B N11 prosedur digit masa depan v2" v2_sql "CALL qris_notify_watch_anchor('777777777778',205);"
  negsig "B N12 prosedur log applied v2" v2_sql "CALL qris_notify_watch_anchor('888888888888',203);"
  neg "B N13 lintas skema EXECUTE WG->v2" wg_sql "CALL v2_iso.qris_notify_watch_anchor('222222222222',201);"
  neg "B N14 lintas skema EXECUTE v2->WG" v2_sql "CALL wg_iso.paylist_notify_watch_anchor('111111111111',101);"
  neg "B N15 UPDATE watch pasca-kontrak WG" wg_sql "UPDATE paylist_evidence_watch SET provider='gopay';"
  neg "B N16 DELETE watch pasca-kontrak v2" v2_sql "DELETE FROM qris_evidence_watch;"
  neg "B N17 UPDATE/DELETE receipt pasca-kontrak WG" wg_sql "DELETE FROM paylist_receipt_claims;"
  neg "B N18 INSERT receipt claim pasca-kontrak v2" v2_sql "INSERT INTO qris_receipt_claims (receipt_ref,log_id,account) VALUES ('shopee:222222222222',201,'v2new');"
  neg "B N19 writer DELETE watch (definer minimal)" ww_sql "DELETE FROM paylist_evidence_watch;"
  neg "B N20 writer lintas skema" ww_sql "SELECT COUNT(*) FROM v2_iso.qris_evidence_watch;"

  # Positif jangkar sah + konflik pemilik sama/lain.
  pos "B P1 jangkar sah WG log 105" wg_sql "CALL paylist_notify_watch_anchor('999999999999',105); SELECT 'anchored';" "anchored"
  ROW=$(scalar root_sql "SELECT CONCAT(account,'/',provider,'/',log_id,'/',target_id) FROM wg_iso.paylist_evidence_watch WHERE digits='999999999999';")
  [ "$ROW" = "warganet/auto/105/0" ] && ok "$TAG B P2 baris jangkar persis account/auto/log/0" || bad "$TAG B P2 row=$ROW"
  OUT=$(printf "CALL paylist_notify_watch_anchor('999999999999',105);" | wg_sql); RC=$?
  if [ $RC -ne 0 ] && printf '%s' "$OUT" | grep -q '1062'; then ok "$TAG B P3 ulang log sama = konflik 1062 pemilik sama (kode: ok via find)"
  else bad "$TAG B P3 rc=$RC out=$(printf '%s' "$OUT"|head -c 160)"; fi
  pos "B P4 jangkar sah v2 log 205" v2_sql "CALL qris_notify_watch_anchor('777777777777',205); SELECT 'anchored';" "anchored"
  ROW2=$(scalar root_sql "SELECT CONCAT(account,'/',provider,'/',log_id,'/',target_id) FROM v2_iso.qris_evidence_watch WHERE digits='777777777777';")
  [ "$ROW2" = "v2new/auto/205/0" ] && ok "$TAG B P5 baris jangkar v2 persis (account iso sintetik)" || bad "$TAG B P5 row=$ROW2"
  pos "B P6 view watch tetap jalan definer writer WG" wg_sql "SELECT log_id FROM paylist_notify_watch_status WHERE digits_sha256=SHA2('999999999999',256) AND account='warganet';" "105"

  # Konkuren prosedur: log 101 vs 102 digit sama, transaksi
  # pemenang ditahan agar tabrakan PK nyata.
  ( printf "START TRANSACTION; CALL paylist_notify_watch_anchor('111111111111',101); SELECT SLEEP(2); COMMIT;" | wg_sql >/tmp/a102r2-c1.$$ 2>&1; echo $? >/tmp/a102r2-c1rc.$$ ) &
  sleep 1
  OUT2=$(printf "CALL paylist_notify_watch_anchor('111111111111',102);" | wg_sql); RC2=$?
  wait
  RC1=$(cat /tmp/a102r2-c1rc.$$ 2>/dev/null); rm -f /tmp/a102r2-c1.$$ /tmp/a102r2-c1rc.$$
  CNT=$(scalar root_sql "SELECT CONCAT(COUNT(*),'/',MIN(log_id),'/',MIN(provider),'/',MIN(target_id)) FROM wg_iso.paylist_evidence_watch WHERE digits='111111111111' AND account='warganet';")
  if [ "$RC1" = "0" ] && [ $RC2 -ne 0 ] && printf '%s' "$OUT2" | grep -q '1062' && [ "$CNT" = "1/101/auto/0" ]; then
    ok "$TAG B C1 konkuren prosedur sama: 1 menang, kalah 1062, tepat 1 baris owner 101"
  else bad "$TAG B C1 rc1=$RC1 rc2=$RC2 cnt=$CNT out2=$(printf '%s' "$OUT2"|head -c 160)"; fi
  BIND=$(scalar root_sql "SELECT (SELECT COUNT(*) FROM wg_iso.paylist_evidence_bindings)+(SELECT COUNT(*) FROM wg_iso.paylist_manual_releases)+(SELECT COUNT(*) FROM wg_iso.paylist_receipt_claims WHERE receipt_ref='shopee:111111111111');")
  [ "$BIND" = "0" ] && ok "$TAG B C2 kalah konkuren tanpa binding/release/receipt claim (tidak terikat diam-diam)" || bad "$TAG B C2 rows=$BIND"

  # SHOW GRANTS notify: tidak ada INSERT watch langsung lagi.
  GW=$(printf "SHOW GRANTS FOR 'notify_wg'@'%%';" | root_sql)
  GV=$(printf "SHOW GRANTS FOR 'notify_v2'@'%%';" | root_sql)
  echo "$TAG grants_wg_lines=$(printf '%s' "$GW"|grep -cv 'GRANT USAGE') grants_v2_lines=$(printf '%s' "$GV"|grep -cv 'GRANT USAGE')"
  printf '%s' "$GW" | grep -qi 'INSERT.*paylist_evidence_watch' && bad "$TAG B G1 INSERT watch WG masih ada" || ok "$TAG B G1 INSERT watch langsung WG absen, EXECUTE saja"
  printf '%s' "$GV" | grep -qi 'INSERT.*qris_evidence_watch' && bad "$TAG B G2 INSERT watch v2 masih ada" || ok "$TAG B G2 INSERT watch langsung v2 absen, EXECUTE saja"
  printf '%s' "$GW" | grep -qi 'EXECUTE.*paylist_notify_watch_anchor' && ok "$TAG B G3 EXECUTE prosedur WG ada" || bad "$TAG B G3 EXECUTE WG absen"

  cleanup
  LEFT=$(docker ps -a --format '{{.Names}}' | grep -c "^$CT$" || true)
  [ "$LEFT" = "0" ] && ok "$TAG cleanup container sisa 0" || bad "$TAG cleanup sisa $LEFT"
}

echo "AUDIT102 R2 iso mulai $(date -Is) host=$(hostname)"
run_version mariadb:10.11.14 M1011
run_version mariadb:10.5.28 M105
echo "TOTAL PASS=$PASS FAIL=$FAIL VULN=$VULN RESIDUAL=$RESID"
[ "$FAIL" -eq 0 ]
