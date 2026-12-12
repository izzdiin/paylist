#!/bin/bash
# Drive regresi x4c pasca-D20 — warganet staging (salinan Audit35, SHA match + ekspektasi x4d diperbarui ke perilaku D20). Dijalankan di host laptopgrt2.
#   ./drive-a35x-wg.sh test   — setup + x1a..x5 + cleanup + state
#   ./drive-a35x-wg.sh state  — cek keadaan pasca-uji
# Cron worker + watchdog DITAHAN selama test (flock 3 lock host).
# Fake MikroTik berjalan DI DALAM container (127.0.0.1:7128).
# Staging saja; tanpa produksi/merge/deploy/pilot/capture; tanpa sentuh
# antrean lama (918/919/920); tanpa putus-respons pasca-commit.
# Verifikasi SHA perbaikan P1 di awal; bila SHA tidak cocok -> BERHENTI.
set -u
cd "$(dirname "$0")"
CTR=warganet-staging
H=/tmp/a36d20-regress-x4c-harness-wg.php
HA=/tmp/a35x-apply-wg.php
HN=/tmp/a35x-apply-wg-nomatch.php
HM=/tmp/a35x-match-wg.php
F=/tmp/a35x-fake-mt.php
FAKE_DIR=/tmp/a35xfake
FAILED=0
SHA_EO=061ad979e6e544a39958a724d5eef1db5c84e91eec3868581266674539af9fad
# SHA match SESUDAH perbaikan x4c (11 Des 2026, keputusan owner 19:58 WIB):
# penjaga notif_time repost GoPay >72 jam (88a2e694, basis 497c241d).
# SHA apply SESUDAH perbaikan a35x (11 Des 2026): ke-1 fail-closed
# klaim-resi (bb503fd4, basis 2366d71c) + ke-2 catatan penolakan klaim
# (cbc37a78, basis bb503fd4).
SHA_APPLY=26a9282692a04a8b22947dc23d0eb2c026ded4c30f2605d3c80c3d0e4a8892eb
SHA_MATCH=00bae6315b779a365121a3c01b6a25ff4f6e86bbf74fa8aad3baf9a695ebaac2
SHA_RQ=6f4b696ca9e5c2191a5dac4cf456b2b22965d30bed4601b0a04c7f2097e36f49
SHA_WD=bdee908e8ee576f80aaad24573da09306fdafb991c931b1fc956c92999e5634b

dexec() { docker exec "$CTR" "$@"; }
cp_in() { docker cp "$1" "$CTR:$2"; }
run_h() { echo "=== $1 ==="; dexec php "$H" "$1"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }

start_fake() {
  dexec php "$F" --dir="$FAKE_DIR" --port=7128 --maxdetik=1800 >/tmp/a35xfake-start.log 2>&1 &
  sleep 2
  dexec php -r '$s=@fsockopen("127.0.0.1",7128,$e,$es,2); echo $s?"FAKE-UP\n":"FAKE-DOWN\n"; if($s) fclose($s);'
}
stop_fake() {
  dexec pkill -f a35x-fake-mt.php 2>/dev/null || true
  dexec rm -rf "$FAKE_DIR"
  sleep 1
}

case "${1:-}" in
test)
  exec 8>/var/lock/paylist-staging-singlewriter.lock
  flock -w 120 8 || { echo "LOCK-BUSY singlewriter"; exit 3; }
  echo "lock singlewriter+worker+watchdog dipegang; cron dilewati selama uji"
  echo "=== SHA LIVE PERBAIKAN P1 (harus cocok) ==="
  dexec sha256sum /var/www/html/paylist/effect_outbox.php /var/www/html/paylist/paylist_apply.php /var/www/html/paylist/paylist_match.php /var/www/html/paylist/mikrotik_requeue.php /var/www/html/paylist/mikrotik_watchdog.php
  LIVE_EO=$(dexec sha256sum /var/www/html/paylist/effect_outbox.php | cut -d' ' -f1)
  LIVE_APPLY=$(dexec sha256sum /var/www/html/paylist/paylist_apply.php | cut -d' ' -f1)
  LIVE_MATCH=$(dexec sha256sum /var/www/html/paylist/paylist_match.php | cut -d' ' -f1)
  LIVE_RQ=$(dexec sha256sum /var/www/html/paylist/mikrotik_requeue.php | cut -d' ' -f1)
  LIVE_WD=$(dexec sha256sum /var/www/html/paylist/mikrotik_watchdog.php | cut -d' ' -f1)
  [ "$LIVE_EO" = "$SHA_EO" ] && [ "$LIVE_APPLY" = "$SHA_APPLY" ] && [ "$LIVE_MATCH" = "$SHA_MATCH" ] && [ "$LIVE_RQ" = "$SHA_RQ" ] && [ "$LIVE_WD" = "$SHA_WD" ] \
    && echo "SHA-P1-COCOK" || { echo "SHA-P1-TIDAK-COCOK — BERHENTI"; exit 4; }
  echo "=== SMOKE ==="
  echo -n "wg /: "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 http://127.0.0.1:3110/
  echo -n "notify POST {}: "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:3110/paylist/notify.php
  stop_fake
  cp_in a36d20-regress-x4c-harness-wg.php "$H"
  cp_in a35x-apply-wg.php "$HA"
  cp_in a35x-apply-wg-nomatch.php "$HN"
  cp_in a35x-match-wg.php "$HM"
  cp_in a35x-fake-mt.php "$F"
  dexec php -l "$H"; dexec php -l "$HA"; dexec php -l "$HN"; dexec php -l "$HM"
  run_h setup
  start_fake
  for m in x1a x1b x1c x1d x2 x3a x3b x3c x3d x4a x4b x4c x4d x5; do run_h "$m"; done
  run_h cleanup
  stop_fake
  echo "=== STATE AKHIR ==="
  dexec php "$H" state || true
  dexec rm -f "$H" "$HA" "$HN" "$HM" "$F" /tmp/a35xfake-start.log /tmp/a35xca.log /tmp/a35xca.rc /tmp/a35xcb.log /tmp/a35xcb.rc /tmp/a35xma.log /tmp/a35xma.rc /tmp/a35xmb.log /tmp/a35xmb.rc /tmp/a35xda.log /tmp/a35xda.rc /tmp/a35xdb.log /tmp/a35xdb.rc
  [ $FAILED -eq 0 ] && echo "DRIVE-A36D20-REGRESS-X4C-WG: SEMUA LULUS" || echo "DRIVE-A36D20-REGRESS-X4C-WG: ADA YANG GAGAL (lihat di atas)"
  exit $FAILED
  ;;
state)
  dexec php "$H" state
  ;;
*)
  echo "pakai: $0 test|state"; exit 2
  ;;
esac
