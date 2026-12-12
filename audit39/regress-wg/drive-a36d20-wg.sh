#!/bin/bash
# Drive Audit36-D20 — warganet staging. Dijalankan di host laptopgrt2.
#   ./drive-a36d20-wg.sh test   — setup + d20-* + race + restart + cleanup + state
#   ./drive-a36d20-wg.sh state  — cek keadaan pasca-uji
# Cron worker + watchdog DITAHAN selama test (flock 3 lock host).
# Tanpa fake MikroTik (tidak ada flush, kecuali SATU tick worker --mt saja
# di d20-restart-check, tanpa WA/email).
# Staging saja; tanpa produksi/merge/deploy/pilot/capture; tanpa sentuh
# antrean lama (918/919/920); tanpa putus-respons pasca-commit.
# Verifikasi SHA di awal: paylist_match.php HARUS sudah patch D20, ketiga
# berkas P1 lain HARUS tetap sama.
set -u
cd "$(dirname "$0")"
CTR=warganet-staging
H=/tmp/a36d20-harness-wg.php
RA=/tmp/a36d20-apply-wg.php
FAILED=0
SHA_MATCH=0f08675fb4c30e68ae88471cbc77f080f7fa9f71d8538588585bcdba59512daf
SHA_APPLY=a77e730cafcc402b785d93280bc9afa20d151e75c88c678543ffbdb29fdb9a99
SHA_EO=061ad979e6e544a39958a724d5eef1db5c84e91eec3868581266674539af9fad
SHA_RQ=6f4b696ca9e5c2191a5dac4cf456b2b22965d30bed4601b0a04c7f2097e36f49

dexec() { docker exec "$CTR" "$@"; }
job_run() { # $1 label, sisa argumen supervisor; drive memegang flock
  local label=$1; shift
  . /usr/local/bin/paylist-run-lib.sh || return 125
  export PRL_CTR=warganet-staging PRL_DIR=/var/www/html/paylist PRL_HTML_SRC=/usr/local/app/app-warganet-staging/html
  export PRL_EXTRA_MOUNT=""
  export PRL_SUPERVISOR=/var/www/html/paylist/worker_supervisor.php
  export PRL_LABEL="$label" PRL_HOST_TIMEOUT=58
  prl_run_job "$@"
}

cp_in() { docker cp "$1" "$CTR:$2"; }
run_h() { echo "=== $1 ==="; dexec php "$H" "$1"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }

case "${1:-}" in
test)
  exec 8>/var/lock/paylist-staging-singlewriter.lock
  flock -w 120 8 || { echo "LOCK-BUSY singlewriter"; exit 3; }
  echo "lock singlewriter+worker+watchdog dipegang; cron dilewati selama uji"
  echo "=== SHA LIVE (match=D20, apply/outbox/requeue=P1) ==="
  dexec sha256sum /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php /var/www/html/paylist/effect_outbox.php /var/www/html/paylist/mikrotik_requeue.php
  LIVE_MATCH=$(dexec sha256sum /var/www/html/paylist/paylist_match.php | cut -d' ' -f1)
  LIVE_APPLY=$(dexec sha256sum /var/www/html/paylist/paylist_apply.php | cut -d' ' -f1)
  LIVE_EO=$(dexec sha256sum /var/www/html/paylist/effect_outbox.php | cut -d' ' -f1)
  LIVE_RQ=$(dexec sha256sum /var/www/html/paylist/mikrotik_requeue.php | cut -d' ' -f1)
  [ "$LIVE_MATCH" = "$SHA_MATCH" ] && [ "$LIVE_APPLY" = "$SHA_APPLY" ] && [ "$LIVE_EO" = "$SHA_EO" ] && [ "$LIVE_RQ" = "$SHA_RQ" ] \
    && echo "SHA-COCOK (D20 + P1 utuh)" || { echo "SHA-TIDAK-COCOK — BERHENTI"; exit 4; }
  echo "=== SMOKE ==="
  echo -n "bayar.php: "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 http://127.0.0.1:3110/
  echo -n "notify POST {}: "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:3110/paylist/notify.php
  cp_in a36d20-harness-wg.php "$H"
  cp_in a36d20-apply-wg.php "$RA"
  dexec php -l "$H"
  dexec php -l "$RA"
  run_h setup
  for m in d20-replay d20-ref d20-ambig d20-release d20-legit d20-concurrent d20-apply; do run_h "$m"; done
  # --- Lomba apply paralel (runner tanpa match.php) ---
  echo "=== d20-race ==="
  RACE_OUT=$(dexec php "$H" d20-race-prep)
  echo "$RACE_OUT"
  LS=$(echo "$RACE_OUT" | grep -o 'RACE-LOG-SHOPEE=[0-9]*' | cut -d= -f2)
  PS=$(echo "$RACE_OUT" | grep -o 'RACE-PROF-SHOPEE=[0-9]*' | cut -d= -f2)
  LG=$(echo "$RACE_OUT" | grep -o 'RACE-LOG-GOPAY=[0-9]*' | cut -d= -f2)
  PG=$(echo "$RACE_OUT" | grep -o 'RACE-PROF-GOPAY=[0-9]*' | cut -d= -f2)
  [ -n "$LS" ] && [ -n "$LG" ] || { echo "RACE-PREP gagal membaca id log — BERHENTI"; exit 1; }
  dexec php "$RA" "$LS" > /tmp/a36d20-race-s1.log 2>&1 &
  dexec php "$RA" "$LS" > /tmp/a36d20-race-s2.log 2>&1 &
  dexec php "$RA" "$LG" > /tmp/a36d20-race-g1.log 2>&1 &
  dexec php "$RA" "$LG" > /tmp/a36d20-race-g2.log 2>&1 &
  wait
  echo "--- race ShopeePay (2x paralel):"; cat /tmp/a36d20-race-s1.log /tmp/a36d20-race-s2.log
  echo "--- race GoPay (2x paralel):"; cat /tmp/a36d20-race-g1.log /tmp/a36d20-race-g2.log
  echo "=== d20-race-check ==="
  dexec php "$H" d20-race-check "$LS" "$PS" "$LG" "$PG" || FAILED=1
  # --- Restart container ---
  echo "=== d20-restart ==="
  run_h d20-restart
  echo "--- restart container warganet-staging ---"
  docker restart warganet-staging
  # Warganet / mengembalikan 302 (redirect login) saat sehat — 200 ATAU
  # 302 diterima sebagai sehat; notify 401 sesudahnya memastikan PHP hidup.
  echo "--- tunggu sehat (/ 200/302, maks 90 dtk) ---"
  OK=0
  for i in $(seq 1 30); do
    CODE=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 http://127.0.0.1:3110/ || echo 000)
    if [ "$CODE" = "200" ] || [ "$CODE" = "302" ]; then OK=1; echo "sehat sesudah ${i}x3 dtk (/ $CODE)"; break; fi
    sleep 3
  done
  [ "$OK" = "1" ] || { echo "CONTAINER-TIDAK-SEHAT sesudah restart — BERHENTI"; exit 1; }
  echo -n "notify POST {} sesudah restart: "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:3110/paylist/notify.php
  echo "--- satu tick worker job kanonis Audit39-P1 --mt=2 --wa=0 --email=0 sesudah restart ---"
  job_run effect --timeout=50 --grace=5 --label=effect -- effect_worker.php --mt=2 --wa=0 --email=0 || echo "worker tick rc=$? (dicatat, bukan gagal drive)"
  echo "=== d20-restart-check ==="
  dexec php "$H" d20-restart-check || FAILED=1
  run_h cleanup
  echo "=== STATE AKHIR ==="
  dexec php "$H" state || true
  dexec rm -f "$H" "$RA" /tmp/a36d20-qris_match.new
  rm -f /tmp/a36d20-race-s1.log /tmp/a36d20-race-s2.log /tmp/a36d20-race-g1.log /tmp/a36d20-race-g2.log
  [ $FAILED -eq 0 ] && echo "DRIVE-A36D20-WG: SEMUA LULUS" || echo "DRIVE-A36D20-WG: ADA YANG GAGAL (lihat di atas)"
  exit $FAILED
  ;;
state)
  dexec php "$H" state
  ;;
*)
  echo "pakai: $0 test|state"; exit 2
  ;;
esac
