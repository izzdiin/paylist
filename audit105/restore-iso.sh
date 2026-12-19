#!/bin/bash
# Audit105-B: ambil arsip existing crypt:2026-12-18/mariadb-warganet.sql.gz
# READ-ONLY (copyto, tanpa tulis/hapus remote) + restore iso network-none.
# Izin owner review-7868623014. Produksi tidak disentuh. Publish STOP.
set -u
umask 077
BASE=/root/audit105-backup
ARC="$BASE/mariadb-warganet-20261218.sql.gz"
CTR=a105-wg-db-iso
export RCLONE_CONFIG=/root/.config/rclone/rclone.conf
echo "host=$(hostname) start=$(date '+%F %T %Z') dir_mode=$(stat -c %a "$BASE")"
echo "--remote-sebelum--"; rclone lsl crypt:2026-12-18/mariadb-warganet.sql.gz || exit 2
if [ -e "$ARC" ]; then echo "salinan lokal existing dipakai (run sebelumnya)"; else
rclone copyto crypt:2026-12-18/mariadb-warganet.sql.gz "$ARC" || { echo "FAIL copyto"; exit 2; }; fi
chmod 600 "$ARC"
echo "arc_size=$(stat -c %s "$ARC") arc_mode=$(stat -c %a "$ARC")"
sha256sum "$ARC"
gzip -t "$ARC" && echo "gzip_test=OK" || { echo "FAIL gzip"; exit 3; }
echo "--remote-sesudah-ambil--"; rclone lsl crypt:2026-12-18/mariadb-warganet.sql.gz
docker inspect "$CTR" >/dev/null 2>&1 && { echo "FAIL container sudah ada"; exit 2; }
PW=$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
cleanup() { docker rm -f "$CTR" >/dev/null 2>&1 || true; }
trap cleanup EXIT
docker run -d --name "$CTR" --network none --memory=640m \
  -e MARIADB_ROOT_PASSWORD="$PW" mariadb:11.8.9 \
  --default-time-zone='+07:00' --skip-name-resolve \
  --innodb-buffer-pool-size=192M >/dev/null || { echo "FAIL docker run"; exit 2; }
docker inspect -f 'inspect_network={{.HostConfig.NetworkMode}} inspect_ports={{json .NetworkSettings.Ports}}' "$CTR"
READY=0
for i in $(seq 1 60); do
  PID1=$(docker exec "$CTR" sh -c 'cat /proc/1/comm' 2>/dev/null || true)
  if { [ "$PID1" = "mariadbd" ] || [ "$PID1" = "mysqld" ]; } && docker exec "$CTR" mariadb -uroot -p"$PW" -N -e "SELECT 1" >/dev/null 2>&1; then READY=1; break; fi
  sleep 2
done
echo "ready=$READY"; [ "$READY" = 1 ] || { docker logs --tail 30 "$CTR"; exit 2; }
T2=$(date +%s); set -o pipefail
docker exec "$CTR" mariadb -uroot -p"$PW" -e "CREATE DATABASE warganet" || { echo "FAIL create db"; exit 2; }
gzip -dc "$ARC" | docker exec -i "$CTR" mariadb -uroot -p"$PW" warganet
RC=$?; set +o pipefail
echo "restore_rc=$RC restore_dur_s=$(( $(date +%s)-T2 ))"
[ "$RC" = 0 ] || { docker logs --tail 30 "$CTR"; exit 3; }
docker exec -i "$CTR" mariadb -uroot -p"$PW" -N -B warganet <<'SQL'
SELECT CONCAT('iso_version=',VERSION());
SELECT CONCAT('schemata=',GROUP_CONCAT(SCHEMA_NAME ORDER BY SCHEMA_NAME)) FROM information_schema.SCHEMATA;
SELECT 'tables', COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='warganet';
SELECT 'pelanggan', COUNT(*) FROM pelanggan;
SELECT 'payment', COUNT(*) FROM payment;
SELECT 'pemasukan', COUNT(*) FROM pemasukan;
SELECT 'paylist_log', COUNT(*) FROM paylist_log;
SELECT 'paylist_log_max_id', IFNULL(MAX(id),0) FROM paylist_log;
SELECT 'paylist_log_max_received_at', IFNULL(MAX(received_at),'1970-01-01 00:00:00') FROM paylist_log;
SELECT 'ambiguous', COUNT(*) FROM paylist_log WHERE match_status='ambiguous';
SELECT 'matched_unapplied', COUNT(*) FROM paylist_log WHERE match_status='matched' AND applied_at IS NULL;
SELECT 'unpaid_nama_mitra_kosong', COUNT(*) FROM payment WHERE status='UNPAID' AND (nama_mitra IS NULL OR nama_mitra='');
SELECT CONCAT('log_',id), match_status, IF(amount IS NULL,'amount_null','amount_ada'), IF(applied_at IS NULL,'unapplied','applied') FROM paylist_log WHERE id IN (918,919,920) ORDER BY id;
SELECT 'payment_status', status, COUNT(*) FROM payment GROUP BY status;
SQL
echo "invariants_rc=$?"
echo "done=$(date '+%F %T %Z')"
