#!/bin/bash
# Drive Audit34-MT deV2 staging — dijalankan di host stbjkt (bukan container).
#   ./drive-dev2.sh migrate   — salin + jalankan migrasi (di bawah host lock Audit33)
#   ./drive-dev2.sh test      — seluruh harness t1..t11 + cleanup
#   ./drive-dev2.sh state     — cek keadaan pasca-uji
# Cron worker + watchdog DITAHAN selama test (flock kedua lock cron).
# Fake MikroTik berjalan DI DALAM container (127.0.0.1:7128).
set -u
cd "$(dirname "$0")"
CTR=deV2
H=/tmp/a34-harness-dev2.php
M=/tmp/a34-manual-dev2.php
MG=/tmp/a34-migrate-dev2.php
F=/tmp/a34-fake-mt.php
FAKE_DIR=/tmp/a34fake
FAILED=0

dexec() { docker exec "$CTR" "$@"; }
cp_in() { docker cp "$1" "$CTR:$2"; }
run_h() { echo "=== $1 ==="; dexec php "$H" "$1"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }

start_fake() {
  dexec php "$F" --dir="$FAKE_DIR" --port=7128 --maxdetik=1800 >/tmp/a34fake-start.log 2>&1 &
  sleep 2
  dexec php -r '$s=@fsockopen("127.0.0.1",7128,$e,$es,2); echo $s?"FAKE-UP\n":"FAKE-DOWN\n"; if($s) fclose($s);'
}
stop_fake() {
  dexec pkill -f a34-fake-mt.php 2>/dev/null || true
  dexec rm -rf "$FAKE_DIR"
  sleep 1
}

case "${1:-}" in
migrate)
  # Di bawah host lock Audit33 agar tidak tabrakan dengan agen paralel.
  flock -n /var/lock/audit33-deploy-dev2.lock -c "
    docker cp a34-migrate-dev2.php $CTR:$MG
    docker exec $CTR php $MG
  " || { echo "MIGRATE-LOCK-BUSY atau gagal (rc=$?)"; exit 3; }
  ;;
test)
  # Tahan lock BERSAMA (singlewriter) + kedua lock cron (worker + watchdog)
  # selama seluruh uji regresi — deploy paralel tidak boleh mendarat di
  # tengah uji, dan cron tidak boleh mengeksekusi berkas yang sedang diuji.
  exec 8>/var/lock/paylist-staging-singlewriter.lock
  flock -w 120 8 || { echo "LOCK-BUSY singlewriter"; exit 3; }
  echo "lock singlewriter+worker+watchdog dipegang; cron dilewati selama uji"
  stop_fake
  cp_in a34-harness-dev2.php "$H"
  cp_in a34-manual-dev2.php "$M"
  cp_in a34-fake-mt.php "$F"
  run_h setup
  run_h t1
  # t2-t4: MikroTik MATI (server palsu belum dinyalakan).
  dexec php -r '$s=@fsockopen("127.0.0.1",7128,$e,$es,2); echo $s?"FAKE-UP (SALAH, harus DOWN)\n":"FAKE-DOWN ok\n"; if($s) fclose($s);'
  run_h t2
  run_h t3
  run_h t4
  run_h t4clean
  start_fake
  run_h t5
  run_h t6
  run_h t7
  run_h t8
  run_h t9
  run_h t10
  echo "=== t11 driver manual ==="
  dexec php "$M"; [ $? -ne 0 ] && FAILED=1
  echo "=== t11 flush manual ==="
  dexec php "$M" flush; [ $? -ne 0 ] && FAILED=1
  run_h cleanup
  stop_fake
  echo "=== STATE AKHIR ==="
  dexec php "$H" state || true
  dexec rm -f "$H" "$M" "$MG" "$F" /tmp/a34hold.php /tmp/a34hold.ready /tmp/a34hold.log
  [ $FAILED -eq 0 ] && echo "DRIVE-DEV2: SEMUA LULUS" || echo "DRIVE-DEV2: ADA YANG GAGAL (lihat di atas)"
  exit $FAILED
  ;;
state)
  dexec php "$H" state
  ;;
*)
  echo "pakai: $0 migrate|test|state"; exit 2
  ;;
esac
