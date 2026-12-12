#!/bin/bash
# Drive Audit35-x4c — deV2 staging. Dijalankan di host stbjkt.
#   ./drive-a35x4c-dev2.sh test   — setup + x4c..x4c-noref + cleanup + state
#   ./drive-a35x4c-dev2.sh state  — cek keadaan pasca-uji
# Cron worker + watchdog DITAHAN selama test (flock 3 lock host).
# Tanpa fake MikroTik (tidak ada flush di mode mana pun).
# Staging saja; tanpa produksi/merge/deploy/pilot/capture; tanpa sentuh
# antrean lama (918/919/920); tanpa putus-respons pasca-commit.
# Verifikasi SHA di awal: qris_match.php HARUS sudah patch x4c, ketiga
# berkas P1 lain HARUS tetap sama (bukti hanya match.php yang berubah).
set -u
cd "$(dirname "$0")"
CTR=deV2
H=/tmp/a35x4c-harness-dev2.php
FAILED=0
SHA_MATCH=2aa1d8028c3dab6515d4fc134b93d344fac5f6911c79194c83825e9a0daa7e6d
SHA_APPLY=b086decf3ee782cd33345a83e72978293cdc96e5190397e55782ea025fbead68
SHA_EO=3f79324d621a64fc30f54c0c41f5ec5bb706911f39d0085468c51947516efab3
SHA_RQ=7ac2d3b1270085e0216a99f23b18d2393dfa0f13fa677d2ec8ab944a47130e63

dexec() { docker exec "$CTR" "$@"; }
cp_in() { docker cp "$1" "$CTR:$2"; }
run_h() { echo "=== $1 ==="; dexec php "$H" "$1"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }

case "${1:-}" in
test)
  exec 8>/var/lock/paylist-staging-singlewriter.lock
  flock -w 120 8 || { echo "LOCK-BUSY singlewriter"; exit 3; }
  echo "lock singlewriter A37 dipegang; cron dilewati selama uji"
  echo "=== SHA LIVE (match=x4c, apply/outbox/requeue=P1) ==="
  dexec sha256sum /var/www/html/bayarQR/qris_match.php /var/www/html/bayarQR/qris_apply.php /var/www/html/bayarQR/effect_outbox.php /var/www/html/bayarQR/mikrotik_requeue.php
  LIVE_MATCH=$(dexec sha256sum /var/www/html/bayarQR/qris_match.php | cut -d' ' -f1)
  LIVE_APPLY=$(dexec sha256sum /var/www/html/bayarQR/qris_apply.php | cut -d' ' -f1)
  LIVE_EO=$(dexec sha256sum /var/www/html/bayarQR/effect_outbox.php | cut -d' ' -f1)
  LIVE_RQ=$(dexec sha256sum /var/www/html/bayarQR/mikrotik_requeue.php | cut -d' ' -f1)
  [ "$LIVE_MATCH" = "$SHA_MATCH" ] && [ "$LIVE_APPLY" = "$SHA_APPLY" ] && [ "$LIVE_EO" = "$SHA_EO" ] && [ "$LIVE_RQ" = "$SHA_RQ" ] \
    && echo "SHA-COCOK (x4c + P1 utuh)" || { echo "SHA-TIDAK-COCOK — BERHENTI"; exit 4; }
  echo "=== SMOKE ==="
  echo -n "bayar.php: "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 http://127.0.0.1:4600/bayar.php
  echo -n "notify POST {}: "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:4600/bayarQR/notify.php
  cp_in a35x4c-harness-dev2.php "$H"
  dexec php -l "$H"
  run_h setup
  for m in x4c x4c-rematch x4c-release x4c-legit x4c-shopee x4c-nocand x4c-noref; do run_h "$m"; done
  run_h cleanup
  echo "=== STATE AKHIR ==="
  dexec php "$H" state || true
  dexec rm -f "$H"
  [ $FAILED -eq 0 ] && echo "DRIVE-A35X4C-DEV2: SEMUA LULUS" || echo "DRIVE-A35X4C-DEV2: ADA YANG GAGAL (lihat di atas)"
  exit $FAILED
  ;;
state)
  dexec php "$H" state
  ;;
*)
  echo "pakai: $0 test|state"; exit 2
  ;;
esac
