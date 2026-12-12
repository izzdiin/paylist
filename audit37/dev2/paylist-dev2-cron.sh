#!/bin/bash
# Wrapper cron deV2 staging Audit37 — satu lock bersama untuk semua
# writer terjadwal (worker, watchdog, alert), eksekusi terbatas
# terawasi di dalam container (run_bounded.php), dan penghormatan
# intent deploy agar deploy --wait tidak kelaparan oleh tick cron
# yang menyalip antrean flock non-FIFO.
#   paylist-dev2-cron.sh worker|watchdog|alert
# Lock: /var/lock/paylist-staging-singlewriter.lock (inode yang sama
# untuk semua pihak; berkas lock TIDAK PERNAH dihapus).
# Intent deploy: /var/lock/paylist-staging-deploy-intent — bila ada
# dan umurnya <180 dtk, tick dilewati (deploy sedang menunggu lock).
# Intent basi (>=180 dtk, deploy crash) diabaikan agar cron tidak
# berhenti selamanya.
# Batas berlapis worker/alert: deadline lunak flush 40 dtk ->
# supervisor TERM grup 45 dtk -> KILL grup +5 dtk -> GNU timeout
# worker 50/-k5 (bila supervisor dibunuh) -> host timeout 58 dtk
# atas docker exec (flock host dipegang sampai supervisor keluar).
# Watchdog: supervisor 25/+5, GNU timeout 30/-k5, host 38.
# Watchdog menunggu flock maks 25 dtk (bukan -n) agar tidak
# kelaparan di belakang tick worker yang panjang; worker -n
# (tick terlewat diamati di log, backlog diproses tick berikut);
# alert menunggu maks 10 dtk.
set -u
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
CTR=deV2
role="${1:-}"

intent_active() {
  [ -f "$INTENT" ] || return 1
  local now mtime age
  now=$(date +%s); mtime=$(stat -c %Y "$INTENT" 2>/dev/null || echo 0)
  age=$((now - mtime))
  [ "$age" -lt 180 ]
}

run_role() {
  case "$role" in
    worker)
      exec timeout 58 docker exec "$CTR" php /var/www/html/bayarQR/run_bounded.php --deadline=45 --grace=5 -- timeout -k 5 50 php effect_worker.php --deadline-seconds=40
      ;;
    watchdog)
      exec timeout 38 docker exec "$CTR" php /var/www/html/bayarQR/run_bounded.php --deadline=25 --grace=5 -- timeout -k 5 30 php mikrotik_watchdog.php
      ;;
    alert)
      exec timeout 58 docker exec "$CTR" php /var/www/html/bayarQR/run_bounded.php --deadline=45 --grace=5 -- timeout -k 5 50 php alert_worker.php
      ;;
    *) echo "pakai: $0 worker|watchdog|alert" >&2; exit 2 ;;
  esac
}

case "$role" in
  worker)   WAIT_ARGS="-n" ;;
  watchdog) WAIT_ARGS="-w 25" ;;
  alert)    WAIT_ARGS="-w 10" ;;
  *) echo "pakai: $0 worker|watchdog|alert" >&2; exit 2 ;;
esac

# Intent dicek SEBELUM dan SESUDAH memperoleh lock: deploy yang
# memasang intent selagi tick berjalan membuat tick BERIKUTNYA
# dilewati; tick yang sudah memegang lock menyelesaikan batasnya.
if intent_active; then
  echo "$(date -Is) $role dilewati: intent deploy aktif"
  exit 0
fi
exec 9>"$LOCK"
# shellcheck disable=SC2086
if ! flock $WAIT_ARGS 9; then
  echo "$(date -Is) $role dilewati: lock sibuk (tick terlewat)"
  exit 0
fi
if intent_active; then
  echo "$(date -Is) $role dilewati: intent deploy aktif (sesudah lock)"
  exit 0
fi
run_role
