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
job_run() { # $1 label, sisa argumen supervisor; drive memegang flock
  local label=$1; shift
  . /usr/local/bin/paylist-run-lib.sh || return 125
  export PRL_CTR=deV2 PRL_DIR=/var/www/html/bayarQR PRL_HTML_SRC=/usr/local/app/deV2/html
  export PRL_EXTRA_MOUNT="/usr/local/app/deV2/.env:/var/www/.env"
  export PRL_SUPERVISOR=/var/www/html/bayarQR/run_bounded.php
  export PRL_LABEL="$label" PRL_HOST_TIMEOUT=58
  prl_run_job "$@"
}
run_h_args() { echo "=== $* ==="; dexec php "$H" "$@"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }
watchdog_job() { # $1 skenario
  echo "=== t7 watchdog job kanonis ($1) ==="
  WD_OUT=$(job_run watchdog --deadline=25 --grace=5 -- php mikrotik_watchdog.php 2>&1); WD_RC=$?
  echo "$WD_OUT"; echo "watchdog job rc=$WD_RC"
}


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
  echo "=== t4a ==="; T4_OUT=$(dexec php "$H" t4a); echo "$T4_OUT"
  echo "$T4_OUT" | grep -q "^FAIL" && FAILED=1
  T4_PROV=$(echo "$T4_OUT" | sed -n 's/.*A39-PROV=\([0-9]*\).*/\1/p')
  T4_OID=$(echo "$T4_OUT" | sed -n 's/.*A39-OID=\([0-9]*\).*/\1/p')
  echo "=== t4 requeue job kanonis prov=$T4_PROV ==="
  job_run requeue --deadline=45 --grace=5 -- php mikrotik_requeue.php --prov="$T4_PROV"; T4_RC=$?; echo "requeue job rc=$T4_RC"
  run_h_args t4b "$T4_PROV" "$T4_OID" "$T4_RC"
  run_h t4clean
  start_fake
  run_h t5
  echo "=== t6a ==="; T6_OUT=$(dexec php "$H" t6a); echo "$T6_OUT"
  echo "$T6_OUT" | grep -q "^FAIL" && FAILED=1
  T6_PROV=$(echo "$T6_OUT" | sed -n 's/.*A39-PROV=\([0-9]*\).*/\1/p')
  T6_L4=$(echo "$T6_OUT" | sed -n 's/.*A39-L4=\([0-9]*\).*/\1/p')
  echo "=== t6 requeue --force job kanonis prov=$T6_PROV ==="
  job_run requeue --deadline=45 --grace=5 -- php mikrotik_requeue.php --prov="$T6_PROV" --force --actor=a34-t6 --reason="A34 t6 override diakui operator uji regresi"; T6_RC=$?; echo "requeue job rc=$T6_RC"
  run_h_args t6b "$T6_PROV" "$T6_L4" "$T6_RC"
  watchdog_job sehat; run_h_args t7check sehat "$WD_RC" 0
  run_h t7basi-prep
  watchdog_job basi; echo "$WD_OUT" | grep -qi worker && WD_HAS=1 || WD_HAS=0; run_h_args t7check basi "$WD_RC" "$WD_HAS"
  echo "=== t7macet-prep ==="; T7_OUT=$(dexec php "$H" t7macet-prep); echo "$T7_OUT"
  T7_PID=$(echo "$T7_OUT" | sed -n 's/.*A39-PID=\([0-9]*\).*/\1/p')
  watchdog_job macet; echo "$WD_OUT" | grep -qi macet && WD_HAS=1 || WD_HAS=0; run_h_args t7check macet "$WD_RC" "$WD_HAS"
  run_h_args t7sehat-prep "$T7_PID"
  watchdog_job sehat2; run_h_args t7check sehat2 "$WD_RC" 0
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
