#!/bin/bash
# Audit88 drill restore terisolasi — STAGING saja.
# Sumber: DB warganet_staging di host laptopgrt2 (read-only dump).
# Backup terpreservasi: berkas .sql.gz + .sha256 di
# /root/audit88-drill/ (700, berkas 600, di luar webroot),
# TIDAK dihapus sesudah drill.
# Tujuan restore: container MariaDB iso a88-db-iso
# (--network none, tanpa port terbit), DB a88_restore_iso.
# Produksi tidak disentuh; DB warganet (standby) tidak disentuh.
# Cleanup hanya container iso; backup tetap ada + checksum
# diverifikasi ulang sesudah cleanup.
set -u
set -o pipefail

[ "$(hostname)" = "laptopgrt2" ] || { echo "FAIL host bukan laptopgrt2: $(hostname)"; exit 2; }
SRC_DB=warganet_staging
ISO_DB=a88_restore_iso
ISO_CTR=a88-db-iso
[ "$ISO_DB" != "warganet" ] && [ "$ISO_DB" != "warganet_staging" ] || { echo "FAIL nama DB iso terlarang"; exit 2; }
BASE=/root/audit88-drill
mkdir -p "$BASE"; chmod 700 "$BASE"
TS=$(date +%Y%m%d-%H%M%S)
BACKUP="${A88_BACKUP:-$BASE/warganet_staging-audit88-$TS.sql.gz}"
SUMFILE="$BACKUP.sha256"
LOG="$BASE/drill-$TS.log"
exec > >(tee -a "$LOG") 2>&1

T_TOTAL0=$(date +%s)
echo "=== AUDIT88 DRILL RESTORE STAGING TERISOLASI ==="
echo "mulai=$(date -Is) host=$(hostname) sumber=$SRC_DB tujuan_container=$ISO_CTR tujuan_db=$ISO_DB"
echo "backup_terpreservasi=$BACKUP"

cleanup_iso() { docker rm -f "$ISO_CTR" >/dev/null 2>&1; true; }
trap cleanup_iso EXIT

# --- preflight ---
if docker ps -a --format '{{.Names}}' | grep -qx "$ISO_CTR"; then
  echo "FAIL container $ISO_CTR sudah ada; berhenti tanpa menyentuhnya"; exit 2
fi
if [ -n "${A88_BACKUP:-}" ]; then
  [ -f "$BACKUP" ] && [ -f "$BACKUP.sha256" ] || { echo "FAIL backup terpreservasi/checksum tidak ada"; exit 2; }
  echo "mode_backup=terpreservasi_ada (dump tidak diulang)"
else
  [ ! -e "$BACKUP" ] || { echo "FAIL backup tujuan sudah ada"; exit 2; }
fi
AVAIL_KB=$(df -Pk "$BASE" | awk 'NR==2{print $4}')
echo "disk_tersedia_kb=$AVAIL_KB"
[ "$AVAIL_KB" -gt 1048576 ] || { echo "FAIL disk tersedia <=1GiB"; exit 2; }
docker image inspect mariadb:10.11.14 >/dev/null 2>&1 || { echo "FAIL image mariadb:10.11.14 tidak ada lokal (tidak pull)"; exit 2; }
echo "image=mariadb:10.11.14 lokal_ada=ya"

# --- fungsi invarian (agregat saja) ---
# $1 = label skema untuk information_schema, sisanya = perintah mariadb
invariants() {
  local schema="$1"; shift
  "$@" -N -B -e "
    SELECT CONCAT('tables=',COUNT(*)) FROM information_schema.tables WHERE table_schema='$schema' AND table_type='BASE TABLE';
    SELECT CONCAT('triggers=',COUNT(*)) FROM information_schema.triggers WHERE trigger_schema='$schema';
    SELECT CONCAT('routines=',COUNT(*)) FROM information_schema.routines WHERE routine_schema='$schema';
    SELECT CONCAT('events=',COUNT(*)) FROM information_schema.events WHERE event_schema='$schema';
    SELECT CONCAT('paylist_log=',COUNT(*)) FROM paylist_log;
    SELECT CONCAT('payment=',COUNT(*)) FROM payment;
    SELECT CONCAT('pemasukan=',COUNT(*)) FROM pemasukan;
    SELECT CONCAT('pelanggan=',COUNT(*)) FROM pelanggan;
    SELECT CONCAT('queue=',COUNT(*)) FROM paylist_log WHERE applied_at IS NULL AND (match_status IN ('ambiguous','logged','matched') OR spent_of_log_id IS NOT NULL);
    SELECT CONCAT('log918_920=',id,'|',match_status,'|amount_null=',(amount IS NULL),'|applied_null=',(applied_at IS NULL)) FROM paylist_log WHERE id IN (918,919,920) ORDER BY id;
    SELECT CONCAT('log918_920_count=',COUNT(*)) FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL;
    SELECT CONCAT('kohort_unpaid_null_empty=',COUNT(*),'|null=',COALESCE(SUM(nama_mitra IS NULL),0),'|empty=',COALESCE(SUM(nama_mitra=''),0)) FROM payment WHERE status='UNPAID' AND (nama_mitra IS NULL OR nama_mitra='');
    SELECT CONCAT('dudin89049_pelanggan=',COUNT(*),'|status=',COALESCE(MAX(status_pembayaran),'ABSENT'),'|masa=',COALESCE(MAX(masa_aktif),'ABSENT'),'|poin=',COALESCE(MAX(poin),'ABSENT')) FROM pelanggan WHERE id_pelanggan=89049;
    SELECT CONCAT('dudin_payment1288=',COUNT(*)) FROM payment WHERE id=1288;
    SELECT CONCAT('dudin_pemasukan1591=',COUNT(*)) FROM pemasukan WHERE id_pembayaran=1591;
    SELECT CONCAT('dudin_pemasukan1592=',COUNT(*)) FROM pemasukan WHERE id_pembayaran=1592;
    SELECT CONCAT('dudin_log4115=',COUNT(*)) FROM paylist_log WHERE id=4115;
  " || return 1
  local qids kids
  qids=$("$@" -N -B -e "SELECT id FROM paylist_log WHERE applied_at IS NULL AND (match_status IN ('ambiguous','logged','matched') OR spent_of_log_id IS NOT NULL) ORDER BY id;" | paste -sd,) || return 1
  echo "queue_ids_sha256=$(printf '%s' "$qids" | sha256sum | cut -d' ' -f1)"
  kids=$("$@" -N -B -e "SELECT id FROM payment WHERE status='UNPAID' AND (nama_mitra IS NULL OR nama_mitra='') ORDER BY id;" | paste -sd,) || return 1
  echo "kohort_ids_sha256=$(printf '%s' "$kids" | sha256sum | cut -d' ' -f1)"
  # rowcount persis per tabel
  local t c
  "$@" -N -B -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$schema' AND table_type='BASE TABLE' ORDER BY table_name;" |
  while IFS= read -r t; do
    c=$("$@" -N -B -e "SELECT COUNT(*) FROM \`$t\`;") || exit 1
    echo "rowcount.$t=$c"
  done
}

echo "--- invarian sumber sebelum dump ---"
invariants "$SRC_DB" mariadb -uroot "$SRC_DB" > "$BASE/invariants-source-before-$TS.txt" || { echo "FAIL invarian sumber"; exit 2; }
cat "$BASE/invariants-source-before-$TS.txt"

# --- backup terpreservasi (dump read-only) ---
if [ -n "${A88_BACKUP:-}" ]; then
  echo "dump_dilewati=ya backup_terpreservasi_bytes=$(stat -c%s "$BACKUP") mode=$(stat -c%a "$BACKUP")"
else
  T0=$(date +%s)
  mariadb-dump -uroot --single-transaction --routines --triggers --events --no-tablespaces \
    "$SRC_DB" | gzip -c > "$BACKUP.tmp" || { echo "FAIL dump/gzip rc=$?"; rm -f "$BACKUP.tmp"; exit 2; }
  mv "$BACKUP.tmp" "$BACKUP"; chmod 600 "$BACKUP"
  DUR_DUMP=$(( $(date +%s) - T0 ))
  echo "dump_selesai durasi_detik=$DUR_DUMP bytes=$(stat -c%s "$BACKUP") mode=$(stat -c%a "$BACKUP") waktu=$(date -Is)"
fi

# --- checksum + integritas gzip ---
if [ -z "${A88_BACKUP:-}" ]; then
  ( cd "$BASE" && sha256sum "$(basename "$BACKUP")" > "$(basename "$SUMFILE")" ) || { echo "FAIL tulis checksum"; exit 2; }
  chmod 600 "$SUMFILE"
fi
echo "sha256=$(cut -d' ' -f1 "$SUMFILE")"
T0=$(date +%s)
( cd "$BASE" && sha256sum -c "$(basename "$SUMFILE")" ) || { echo "FAIL verifikasi checksum sebelum restore"; exit 2; }
gzip -t "$BACKUP" || { echo "FAIL gzip -t"; exit 2; }
echo "checksum_sebelum_restore=OK gzip_t=OK durasi_detik=$(( $(date +%s) - T0 ))"

# --- container iso --network none ---
PW=$(openssl rand -hex 24)
T0=$(date +%s)
docker run -d --name "$ISO_CTR" --network none --memory=512m \
  -e MARIADB_ROOT_PASSWORD="$PW" -e MARIADB_DATABASE="$ISO_DB" \
  mariadb:10.11.14 --default-time-zone='+07:00' --server-id=8801 --skip-name-resolve >/dev/null \
  || { echo "FAIL start container iso"; exit 2; }
READY=0
# Siap hanya bila PID1 sudah mariadbd utama (bukan server
# sementara entrypoint init, yang sempat menjawab SELECT 1
# pada run1 lalu restart -> socket hilang) + query sukses.
for i in $(seq 1 300); do
  PID1=$(docker exec "$ISO_CTR" sh -c 'cat /proc/1/comm' 2>/dev/null || true)
  if [ "$PID1" = "mariadbd" ] && docker exec "$ISO_CTR" mariadb -uroot -p"$PW" -N -e "SELECT 1" >/dev/null 2>&1; then READY=1; break; fi
  sleep 1
done
[ "$READY" = "1" ] || { echo "FAIL DB iso tidak siap"; docker logs "$ISO_CTR" 2>&1 | tail -20; exit 2; }
echo "container_iso_siap durasi_detik=$(( $(date +%s) - T0 )) network=none ports=$(docker port "$ISO_CTR" 2>/dev/null | wc -l) waktu=$(date -Is)"
docker exec "$ISO_CTR" mariadb -uroot -p"$PW" -N -B -e "SELECT CONCAT('iso_version=',VERSION()); SELECT CONCAT('iso_databases=',GROUP_CONCAT(schema_name ORDER BY schema_name)) FROM information_schema.schemata WHERE schema_name NOT IN ('information_schema','mysql','performance_schema','sys');" || exit 2

# --- restore dari backup terpreservasi (berkas tidak diubah;
# DEFINER distrip hanya di stream agar trigger/routine iso
# berdefiner root iso, sama pola audit87) ---
T0=$(date +%s)
gzip -dc "$BACKUP" | sed -E 's/DEFINER=`[^`]+`@`[^`]+` ?//g' \
  | docker exec -i "$ISO_CTR" mariadb -uroot -p"$PW" "$ISO_DB" \
  || { echo "FAIL restore rc=$?"; exit 2; }
DUR_RESTORE=$(( $(date +%s) - T0 ))
echo "restore_selesai durasi_detik=$DUR_RESTORE waktu=$(date -Is)"

# --- invarian iso + sumber sesudah ---
T0=$(date +%s)
invariants "$ISO_DB" docker exec "$ISO_CTR" mariadb -uroot -p"$PW" "$ISO_DB" > "$BASE/invariants-iso-$TS.txt" \
  || { echo "FAIL invarian iso"; exit 2; }
invariants "$SRC_DB" mariadb -uroot "$SRC_DB" > "$BASE/invariants-source-after-$TS.txt" \
  || { echo "FAIL invarian sumber sesudah"; exit 2; }
echo "--- invarian iso ---"; cat "$BASE/invariants-iso-$TS.txt"
FAIL=0
if diff -u "$BASE/invariants-source-before-$TS.txt" "$BASE/invariants-iso-$TS.txt" > "$BASE/diff-source-iso-$TS.txt"; then
  echo "diff_sumber_vs_iso=KOSONG (persis)"
else
  echo "diff_sumber_vs_iso=TIDAK_KOSONG"; cat "$BASE/diff-source-iso-$TS.txt"; FAIL=1
fi
if diff -u "$BASE/invariants-source-before-$TS.txt" "$BASE/invariants-source-after-$TS.txt" > "$BASE/diff-source-before-after-$TS.txt"; then
  echo "diff_sumber_sebelum_vs_sesudah=KOSONG (sumber tidak berubah)"
else
  echo "diff_sumber_sebelum_vs_sesudah=TIDAK_KOSONG"; cat "$BASE/diff-source-before-after-$TS.txt"; FAIL=1
fi
grep -qx 'log918_920_count=3' "$BASE/invariants-iso-$TS.txt" || { echo "FAIL 918/919/920 iso bukan 3 logged/null/null"; FAIL=1; }
echo "verifikasi_invarian_durasi_detik=$(( $(date +%s) - T0 ))"

# --- cleanup iso saja; backup dipertahankan ---
T0=$(date +%s)
cleanup_iso
trap - EXIT
LEFT=$(docker ps -a --filter "name=^/${ISO_CTR}$" -q | wc -l)
echo "cleanup_iso_selesai durasi_detik=$(( $(date +%s) - T0 )) container_iso_sisa=$LEFT"
[ "$LEFT" = "0" ] || FAIL=1
[ -f "$BACKUP" ] && [ -f "$SUMFILE" ] || { echo "FAIL backup/checksum hilang sesudah cleanup"; FAIL=1; }
( cd "$BASE" && sha256sum -c "$(basename "$SUMFILE")" ) || { echo "FAIL checksum sesudah cleanup"; FAIL=1; }
echo "backup_sesudah_cleanup=ADA bytes=$(stat -c%s "$BACKUP") checksum=OK"
echo "durasi_total_detik=$(( $(date +%s) - T_TOTAL0 )) selesai=$(date -Is)"
if [ "$FAIL" = "0" ]; then echo "HASIL_DRILL_MEKANIK=PASS"; else echo "HASIL_DRILL_MEKANIK=FAIL"; fi
echo "log=$LOG"
exit "$FAIL"
