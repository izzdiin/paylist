#!/bin/bash
# Audit93: backup konsisten segar Warganet dari standby laptopgrt2 (produksi
# laptopgrt tidak disentuh) + restore iso network-none + invarian.
# Dump dipegang flock sync yang sama (/var/tmp/sync/sync.lock) hanya selama
# dump, agar sync */30 tidak bisa mulai di tengah dump; flock dilepas
# sebelum restore iso. Abort bila sync/backup lain berjalan atau dekat
# jendela sync (:00/:30).
set -u
BASE=/root/audit93-backup
BK="$BASE/mariadb-warganet-audit93-20261218.sql.gz"
CTR=a93-db-iso
DB=a93_restore_iso
mkdir -p "$BASE"; chmod 700 "$BASE"
echo "host=$(hostname) start=$(date -Is)"
MIN=$(date +%M); MIN=$((10#$MIN))
if [ "$MIN" -ge 57 ] || [ "$MIN" -le 4 ] || { [ "$MIN" -ge 27 ] && [ "$MIN" -le 34 ]; }; then
  echo "ABORT dekat jendela sync menit=$MIN"; exit 4
fi
if pgrep -f 'sync-from-laptopgrt|backup-to-drive' >/dev/null; then
  echo "ABORT sync/backup sedang berjalan"; exit 4
fi
ls -ld /var/tmp/sync /var/tmp/sync/sync.lock 2>/dev/null || true
tail -n 2 /var/log/laptopgrt-sync.log
# Baseline invarian standby (agregat saja, READ ONLY)
cat > "$BASE/invariants.sql" <<'SQL'
SELECT CONCAT('tables=',COUNT(*)) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE';
SELECT CONCAT('triggers=',COUNT(*)) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE();
SELECT CONCAT('paylist_log_total=',COUNT(*),' max_id=',COALESCE(MAX(id),0),' last_received=',COALESCE(MAX(received_at),'NULL')) FROM paylist_log;
SELECT CONCAT('hb_route=',SUBSTRING_INDEX(SUBSTRING(dedupe_key,4),'-',5),' device=',COALESCE(device,'NULL'),' total=',COUNT(*),' last=',MAX(received_at)) FROM paylist_log WHERE dedupe_key LIKE 'hb-%' AND dedupe_key REGEXP '^hb-[0-9a-f]{8}-' GROUP BY SUBSTRING_INDEX(SUBSTRING(dedupe_key,4),'-',5),device;
SELECT CONCAT('ambiguous_unapplied=',SUM(match_status='ambiguous' AND applied_at IS NULL),' matched_unapplied=',SUM(match_status='matched' AND applied_at IS NULL)) FROM paylist_log;
SELECT CONCAT('inv_',id,' status=',match_status,' amount=',COALESCE(amount,'NULL'),' applied=',COALESCE(applied_at,'NULL'),' device=',COALESCE(device,'NULL')) FROM paylist_log WHERE id IN (918,919,920) ORDER BY id;
SELECT CONCAT('kohort49_total=',COUNT(*),' null=',SUM(nama_mitra IS NULL),' empty=',SUM(nama_mitra='')) FROM payment WHERE status='UNPAID' AND (nama_mitra IS NULL OR nama_mitra='');
SELECT CONCAT('payment_total=',COUNT(*),' pemasukan_total=',(SELECT COUNT(*) FROM pemasukan),' pelanggan_total=',(SELECT COUNT(*) FROM pelanggan)) FROM payment;
SELECT CONCAT('dudin_payment1288=',COUNT(*),' status=',COALESCE(MAX(status),'NULL'),' processed=',COALESCE(MAX(processed),'NULL'),' metode=',COALESCE(MAX(metode),'NULL')) FROM payment WHERE id=1288;
SELECT CONCAT('dudin_pemasukan1591=',COALESCE(SUM(id_pembayaran=1591),0),' 1592=',COALESCE(SUM(id_pembayaran=1592),0)) FROM pemasukan WHERE id_pembayaran IN (1591,1592);
SELECT CONCAT('dudin_pelanggan89049=',COUNT(*),' status=',COALESCE(MAX(status_pembayaran),'NULL'),' masa=',COALESCE(MAX(masa_aktif),'NULL'),' poin=',COALESCE(MAX(poin),'NULL')) FROM pelanggan WHERE id_pelanggan=89049;
SELECT CONCAT('dudin_log4115=',COUNT(*),' status=',COALESCE(MAX(match_status),'NULL')) FROM paylist_log WHERE id=4115;
SQL
chmod 600 "$BASE/invariants.sql"
echo "--- baseline standby warganet (sebelum dump) ---"
mysql -u root -N -B warganet -e "SET SESSION TRANSACTION READ ONLY; START TRANSACTION;" \
  >/dev/null 2>&1 || true
mysql -u root -N -B warganet < "$BASE/invariants.sql" | tee "$BASE/baseline-standby.txt"
echo "baseline_rc=${PIPESTATUS[0]}"
# Dump segar di bawah flock sync
exec 9>/var/tmp/sync/sync.lock
if ! flock -n 9; then echo "ABORT flock sync terpegang (sync berjalan)"; exit 4; fi
echo "flock_sync=acquired dump_start=$(date -Is)"
T1=$(date +%s)
set -o pipefail
mysqldump --single-transaction --quick --routines --triggers --events -u root warganet \
  2>"$BASE/mysqldump.err" | gzip -9 > "$BK.tmp"
RC=$?
set +o pipefail
echo "dump_rc=$RC dump_dur_s=$(( $(date +%s)-T1 )) dump_end=$(date -Is)"
flock -u 9; exec 9>&-
echo "flock_sync=released"
[ "$RC" = 0 ] || { cat "$BASE/mysqldump.err"; exit 3; }
[ -s "$BASE/mysqldump.err" ] && { echo "mysqldump_stderr:"; cat "$BASE/mysqldump.err"; } || echo "mysqldump_stderr=empty"
mv "$BK.tmp" "$BK"; chmod 600 "$BK"
gzip -t "$BK" && echo "gzip_test=OK size_bytes=$(stat -c %s "$BK") mode=$(stat -c %a "$BK") dir_mode=$(stat -c %a "$BASE")"
cd "$BASE" && sha256sum "$(basename "$BK")" | tee "$(basename "$BK").sha256"
chmod 600 "$BK.sha256"
echo "create_table_count=$(gzip -dc "$BK" | grep -c '^CREATE TABLE')"
gzip -dc "$BK" | head -n 5 | grep -E 'MariaDB dump|Host:|Server version' || true
gzip -dc "$BK" | tail -n 3 | grep -E 'Dump completed' || echo "dump_completed_marker=ABSENT"
# Restore iso
if docker inspect "$CTR" >/dev/null 2>&1; then echo "FAIL container $CTR sudah ada"; exit 2; fi
docker image inspect mariadb:10.11.14 >/dev/null 2>&1 && echo "image=mariadb:10.11.14 local" || { echo "FAIL image lokal absen, tidak pull"; exit 2; }
PW=$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
cleanup() { docker rm -f "$CTR" >/dev/null 2>&1 || true; }
trap cleanup EXIT
T2=$(date +%s)
docker run -d --name "$CTR" --network none --memory=512m \
  -e MARIADB_ROOT_PASSWORD="$PW" \
  mariadb:10.11.14 --default-time-zone='+07:00' --server-id=9303 --skip-name-resolve >/dev/null \
  || { echo "FAIL docker run"; exit 2; }
echo "container_started=$(date -Is) network=$(docker inspect -f '{{.HostConfig.NetworkMode}}' "$CTR") ports=$(docker inspect -f '{{json .NetworkSettings.Ports}}' "$CTR")"
READY=0
for i in $(seq 1 60); do
  PID1=$(docker exec "$CTR" sh -c 'cat /proc/1/comm' 2>/dev/null || true)
  if [ "$PID1" = "mariadbd" ] && docker exec "$CTR" mariadb -uroot -p"$PW" -N -e "SELECT 1" >/dev/null 2>&1; then READY=1; break; fi
  sleep 2
done
echo "ready=$READY wait_s=$(( $(date +%s)-T2 ))"
[ "$READY" = 1 ] || { echo "FAIL iso tidak siap"; exit 2; }
docker exec "$CTR" mariadb -uroot -p"$PW" -N -B -e "SELECT CONCAT('iso_version=',VERSION()); CREATE DATABASE $DB;"
T3=$(date +%s)
set -o pipefail
gzip -dc "$BK" | sed -E 's/DEFINER=`[^`]+`@`[^`]+`/DEFINER=CURRENT_USER/g' \
  | docker exec -i "$CTR" mariadb -uroot -p"$PW" "$DB"
RC=$?
set +o pipefail
echo "restore_rc=$RC restore_dur_s=$(( $(date +%s)-T3 )) done=$(date -Is)"
[ "$RC" = 0 ] || exit 3
echo "--- invarian iso ---"
docker exec -i "$CTR" mariadb -uroot -p"$PW" -N -B "$DB" < "$BASE/invariants.sql" | tee "$BASE/invariants-iso.txt"
echo "invariants_rc=${PIPESTATUS[0]}"
echo "--- check table ---"
docker exec "$CTR" mariadb -uroot -p"$PW" -N -B "$DB" -e "CHECK TABLE paylist_log,payment,pemasukan,pelanggan;"
echo "--- diff baseline vs iso ---"
if diff -u "$BASE/baseline-standby.txt" "$BASE/invariants-iso.txt"; then echo "diff_baseline_iso=IDENTIK"; else echo "diff_baseline_iso=BERBEDA"; fi
cleanup; trap - EXIT; sleep 1
echo "iso_container_sisa=$(docker ps -a --format '{{.Names}}' | grep -c '^a93-db-iso$' || true)"
cd "$BASE" && sha256sum -c "$(basename "$BK").sha256" && echo "backup_sha256_after=OK"
echo "sync_log_tail:"; tail -n 4 /var/log/laptopgrt-sync.log
echo "end=$(date -Is)"
