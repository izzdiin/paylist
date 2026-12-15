#!/bin/bash
# Audit59 fence fixture: peran DB migrasi vs runtime vs lama di DB
# fixture terisolasi a60_fence_fixture. STAGING SAJA. Password acak
# hanya di env proses ini, tidak dicetak; fixture+user+role dibuang
# di akhir. Argumen: wg|dev2
set -u
MODE=$1
SRC_DB=warganet_staging; [ "$MODE" = dev2 ] && SRC_DB=deV2
PASS=0; FAIL=0
cek(){ if [ "$2" = 0 ]; then PASS=$((PASS+1)); echo "PASS $1"; else FAIL=$((FAIL+1)); echo "FAIL $1 — $3"; fi; }
admin(){ if [ "$MODE" = wg ]; then mariadb -uroot -N -e "$1" 2>&1; else docker exec -i deV2-db-iso mariadb -uroot -N -e "$1" 2>&1; fi; }
asuser(){ # user pass sql
  if [ "$MODE" = wg ]; then MYSQL_PWD="$2" mariadb -u"$1" -N a60_fence_fixture -e "$3" 2>&1;
  else docker exec -i -e A60_P="$2" -e A60_U="$1" -e A60_Q="$3" deV2-db-iso sh -c 'mariadb -u"$A60_U" -p"$A60_P" -N a60_fence_fixture -e "$A60_Q"' 2>&1; fi
}
P_MIG=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
P_RUN=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
P_OLD=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
cleanup(){
  admin "DROP DATABASE IF EXISTS a60_fence_fixture; DROP USER IF EXISTS 'a60_mig'@'localhost'; DROP USER IF EXISTS 'a60_run'@'localhost'; DROP USER IF EXISTS 'a60_old'@'localhost'; DROP ROLE IF EXISTS a60_migration_role; DROP ROLE IF EXISTS a60_runtime_role; DROP ROLE IF EXISTS a60_old_role;" >/dev/null
}
cleanup
SQLF=$(mktemp /tmp/a60-fence-setup.XXXXXX.sql)
cat > "$SQLF" <<SQL
CREATE DATABASE a60_fence_fixture;
CREATE TABLE a60_fence_fixture.paylist_writer_fence LIKE $SRC_DB.paylist_writer_fence;
INSERT INTO a60_fence_fixture.paylist_writer_fence SELECT * FROM $SRC_DB.paylist_writer_fence;
UPDATE a60_fence_fixture.paylist_writer_fence SET min_writer_version=2, updated_by='a60-fixture';
CREATE TABLE a60_fence_fixture.pemasukan (id INT AUTO_INCREMENT PRIMARY KEY, amount INT NOT NULL, note VARCHAR(64) NULL) ENGINE=InnoDB;
CREATE TABLE a60_fence_fixture.invoice_fixture (id INT PRIMARY KEY, status VARCHAR(16) NOT NULL, kode_unik INT NULL) ENGINE=InnoDB;
INSERT INTO a60_fence_fixture.invoice_fixture VALUES (1,'UNPAID',123),(2,'UNPAID',124);
CREATE TABLE a60_fence_fixture.paylist_merchant_alias LIKE $SRC_DB.paylist_merchant_alias;
CREATE TABLE a60_fence_fixture.paylist_retention_config LIKE $SRC_DB.paylist_retention_config;
CREATE TABLE a60_fence_fixture.paylist_retention_config_history LIKE $SRC_DB.paylist_retention_config_history;
CREATE TABLE a60_fence_fixture.paylist_merchant_tenant LIKE $SRC_DB.paylist_merchant_tenant;
DELIMITER //
CREATE TRIGGER a60_fence_fixture.trg_a60_f_pemasukan_ins BEFORE INSERT ON a60_fence_fixture.pemasukan FOR EACH ROW BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM a60_fence_fixture.paylist_writer_fence WHERE id=1; IF v>=2 AND COALESCE(@paylist_writer_version,0)<v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END//
CREATE TRIGGER a60_fence_fixture.trg_a60_f_invoice_upd BEFORE UPDATE ON a60_fence_fixture.invoice_fixture FOR EACH ROW BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM a60_fence_fixture.paylist_writer_fence WHERE id=1; IF v>=2 AND COALESCE(@paylist_writer_version,0)<v AND NEW.status<>OLD.status THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END//
CREATE TRIGGER a60_fence_fixture.trg_a60_f_alias_ins BEFORE INSERT ON a60_fence_fixture.paylist_merchant_alias FOR EACH ROW BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM a60_fence_fixture.paylist_writer_fence WHERE id=1; IF v>=2 AND COALESCE(@paylist_writer_version,0)<v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END//
DELIMITER ;
CREATE ROLE a60_migration_role; CREATE ROLE a60_runtime_role; CREATE ROLE a60_old_role;
GRANT ALL PRIVILEGES ON a60_fence_fixture.* TO a60_migration_role;
GRANT SELECT,INSERT,UPDATE,DELETE ON a60_fence_fixture.pemasukan TO a60_runtime_role;
GRANT SELECT,INSERT,UPDATE,DELETE ON a60_fence_fixture.invoice_fixture TO a60_runtime_role;
GRANT SELECT,INSERT,UPDATE,DELETE ON a60_fence_fixture.paylist_merchant_alias TO a60_runtime_role;
GRANT SELECT ON a60_fence_fixture.paylist_writer_fence TO a60_runtime_role;
GRANT SELECT,INSERT,UPDATE ON a60_fence_fixture.paylist_retention_config TO a60_runtime_role;
GRANT SELECT,INSERT,UPDATE ON a60_fence_fixture.paylist_retention_config_history TO a60_runtime_role;
GRANT SELECT ON a60_fence_fixture.paylist_merchant_tenant TO a60_runtime_role;
GRANT SELECT ON a60_fence_fixture.pemasukan TO a60_old_role;
GRANT SELECT ON a60_fence_fixture.invoice_fixture TO a60_old_role;
CREATE USER 'a60_mig'@'localhost' IDENTIFIED BY '$P_MIG';
CREATE USER 'a60_run'@'localhost' IDENTIFIED BY '$P_RUN';
CREATE USER 'a60_old'@'localhost' IDENTIFIED BY '$P_OLD';
GRANT a60_migration_role TO 'a60_mig'@'localhost';
GRANT a60_runtime_role TO 'a60_run'@'localhost';
GRANT a60_old_role TO 'a60_old'@'localhost';
SET DEFAULT ROLE a60_migration_role FOR 'a60_mig'@'localhost';
SET DEFAULT ROLE a60_runtime_role FOR 'a60_run'@'localhost';
SET DEFAULT ROLE a60_old_role FOR 'a60_old'@'localhost';
SELECT min_writer_version FROM a60_fence_fixture.paylist_writer_fence WHERE id=1;
SQL
if [ "$MODE" = wg ]; then OUT=$(mariadb -uroot -N < "$SQLF" 2>&1); else OUT=$(docker exec -i deV2-db-iso mariadb -uroot -N < "$SQLF" 2>&1); fi
rm -f "$SQLF"
echo "fixture min_writer_version=$OUT"
[ "$OUT" = 2 ]; cek "fixture fence min=2 (hanya fixture, steady-state tidak disentuh)" $? "$OUT"

# Kode lama: kredensial lama tanpa DML moneter
O=$(asuser a60_old "$P_OLD" "INSERT INTO pemasukan (amount,note) VALUES (1000,'old')"); echo "$O" | grep -qi "denied"; cek "old role INSERT pemasukan ditolak privilege" $? "$O"
O=$(asuser a60_old "$P_OLD" "SET @paylist_writer_version=2; INSERT INTO pemasukan (amount,note) VALUES (1000,'old-var')"); echo "$O" | grep -qi "denied"; cek "old role + set session var tetap ditolak (boundary nyata)" $? "$O"
O=$(asuser a60_old "$P_OLD" "UPDATE invoice_fixture SET status='PAID' WHERE id=1"); echo "$O" | grep -qi "denied"; cek "old role UPDATE invoice PAID ditolak privilege" $? "$O"
O=$(asuser a60_old "$P_OLD" "SELECT status FROM invoice_fixture WHERE id=1"); [ "$O" = UNPAID ]; cek "old role baca saja jalan, state utuh" $? "$O"

# Runtime tanpa writer version = perilaku kode lama di kredensial runtime
O=$(asuser a60_run "$P_RUN" "INSERT INTO pemasukan (amount,note) VALUES (2000,'no-var')"); echo "$O" | grep -q "FENCED-ROLLBACK"; cek "runtime tanpa writer_version ditolak FENCED-ROLLBACK min=2" $? "$O"
O=$(asuser a60_run "$P_RUN" "UPDATE invoice_fixture SET status='PAID' WHERE id=1"); echo "$O" | grep -q "FENCED-ROLLBACK"; cek "runtime tanpa writer_version UPDATE PAID ditolak fence" $? "$O"

# Jalur terotorisasi min=2 (gen2)
O=$(asuser a60_run "$P_RUN" "SET @paylist_writer_version=2; INSERT INTO pemasukan (amount,note) VALUES (2000,'gen2'); SELECT COUNT(*) FROM pemasukan WHERE note='gen2'"); [ "$(echo "$O"|tail -1)" = 1 ]; cek "jalur terotorisasi 1: runtime gen2 INSERT pemasukan min=2" $? "$O"
O=$(asuser a60_run "$P_RUN" "SET @paylist_writer_version=2; UPDATE invoice_fixture SET status='PAID' WHERE id=1; SELECT status FROM invoice_fixture WHERE id=1"); [ "$(echo "$O"|tail -1)" = PAID ]; cek "jalur terotorisasi 2: runtime gen2 UPDATE invoice PAID min=2" $? "$O"
O=$(asuser a60_run "$P_RUN" "SET @paylist_writer_version=2; INSERT INTO paylist_merchant_alias (merchant_id,alias_name,alias_hash,kind,valid_from_utc) VALUES ('mid_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','A60-FIX',SHA2('a60fix',256),'alias',UTC_TIMESTAMP()); SELECT COUNT(*) FROM paylist_merchant_alias"); [ "$(echo "$O"|tail -1)" = 1 ]; cek "jalur terotorisasi 3: runtime gen2 INSERT alias min=2" $? "$O"

# Runtime tidak boleh DDL / menurunkan fence
O=$(asuser a60_run "$P_RUN" "SET @paylist_writer_version=2; UPDATE paylist_writer_fence SET min_writer_version=1 WHERE id=1"); echo "$O" | grep -qi "denied"; cek "runtime tidak bisa menurunkan fence" $? "$O"
O=$(asuser a60_run "$P_RUN" "CREATE TABLE evil (id INT)"); echo "$O" | grep -qi "denied"; cek "runtime DDL CREATE ditolak" $? "$O"
O=$(asuser a60_run "$P_RUN" "DROP TABLE pemasukan"); echo "$O" | grep -qi "denied"; cek "runtime DDL DROP ditolak" $? "$O"
O=$(asuser a60_run "$P_RUN" "DROP TRIGGER trg_a60_f_pemasukan_ins"); echo "$O" | grep -qi "denied"; cek "runtime DROP TRIGGER fence ditolak" $? "$O"

# Migrasi/admin terpisah
O=$(asuser a60_mig "$P_MIG" "CREATE TABLE mig_probe (id INT); ALTER TABLE mig_probe ADD COLUMN x INT; DROP TABLE mig_probe; SELECT 'ddl-ok'"); [ "$(echo "$O"|tail -1)" = ddl-ok ]; cek "migration role DDL jalan" $? "$O"
O=$(asuser a60_mig "$P_MIG" "SET @paylist_writer_version=2; UPDATE paylist_writer_fence SET min_writer_version=2 WHERE id=1; SELECT min_writer_version FROM paylist_writer_fence WHERE id=1"); [ "$(echo "$O"|tail -1)" = 2 ]; cek "migration role kelola fence (tetap 2)" $? "$O"

# Audit60: tabel D36 baru least-privilege
O=$(asuser a60_run "$P_RUN" "SET @paylist_writer_version=2; INSERT INTO paylist_retention_config_history (merchant_id,config_version,retention_days,effective_from_utc,updated_by) VALUES ('mid_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',1,7,UTC_TIMESTAMP(),'a60'); SELECT COUNT(*) FROM paylist_retention_config_history"); [ "$(echo "$O"|tail -1)" = 1 ]; cek "runtime gen2 INSERT riwayat config (set_retention)" $? "$O"
O=$(asuser a60_run "$P_RUN" "SELECT COUNT(*) FROM paylist_merchant_tenant"); [ "$(echo "$O"|tail -1)" = 0 ]; cek "runtime SELECT tenant binding jalan" $? "$O"
O=$(asuser a60_run "$P_RUN" "SET @paylist_writer_version=2; INSERT INTO paylist_merchant_tenant (merchant_id,tenant_key) VALUES ('mid_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb','tenant-x')"); echo "$O" | grep -qi "denied"; cek "runtime INSERT tenant binding ditolak (operator/migrasi saja)" $? "$O"
O=$(asuser a60_old "$P_OLD" "SET @paylist_writer_version=2; INSERT INTO paylist_retention_config_history (merchant_id,config_version,retention_days,effective_from_utc) VALUES ('mid_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',2,9,UTC_TIMESTAMP())"); echo "$O" | grep -qi "denied"; cek "old role INSERT riwayat config ditolak walau var=2" $? "$O"
O=$(asuser a60_run "$P_RUN" "GRANT SELECT ON a60_fence_fixture.pemasukan TO a60_old_role"); echo "$O" | grep -qi "denied"; cek "runtime GRANT ditolak" $? "$O"
O=$(asuser a60_mig "$P_MIG" "SET @paylist_writer_version=2; INSERT INTO paylist_merchant_tenant (merchant_id,tenant_key,provenance,created_at_utc) VALUES ('mid_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb','tenant-x','a60-fixture',UTC_TIMESTAMP()); SELECT COUNT(*) FROM paylist_merchant_tenant"); [ "$(echo "$O"|tail -1)" = 1 ]; cek "migration/operator INSERT tenant binding jalan" $? "$O"

cleanup
O=$(admin "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='a60_fence_fixture'")
[ "$O" = 0 ]; cek "fixture DB dibuang sesudah uji" $? "$O"
O=$(admin "SELECT COUNT(*) FROM mysql.user WHERE User LIKE 'a60_%'")
[ "$O" = 0 ]; cek "fixture user/role dibuang sesudah uji" $? "$O"
echo "HASIL-FENCE $PASS PASS / $FAIL FAIL"
[ $FAIL -eq 0 ]
