#!/bin/bash
# Drive ringkas Audit40 poin 3+5 deV2 — rerun konsolidasi.
# TANPA langkah backup/indeks drive penuh (backup pra-ubah tidak ditimpa,
# indeks sudah terpasang): state+map+verify+explain sesudah, lalu
# setup fixture -> backfill fixture -> replay -> cleanup -> verify -> state.
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
exec 8>"$LOCK"; flock -w 300 8 || { echo LOCK-BUSY; exit 3; }
for f in backfill-dev2.php index-dev2.php harness-dev2.php; do
  docker cp "$f" deV2:/tmp/a40-$f || exit 10
  docker exec deV2 php -l /tmp/a40-$f || exit 11
done
echo "sha qris_match live: $(docker exec deV2 sha256sum /var/www/html/bayarQR/qris_match.php)"
FAIL=0
run(){ echo "=== $* ==="; docker exec deV2 php "$@"; rc=$?; echo "rc=$rc"; [ $rc -ne 0 ] && FAIL=1; }
run /tmp/a40-harness-dev2.php state
run /tmp/a40-backfill-dev2.php map
run /tmp/a40-backfill-dev2.php verify
run /tmp/a40-index-dev2.php explain sesudah
run /tmp/a40-harness-dev2.php setup
echo "=== backfill fixture legacy ==="
run /tmp/a40-backfill-dev2.php backfill
run /tmp/a40-harness-dev2.php replay
run /tmp/a40-harness-dev2.php cleanup
run /tmp/a40-backfill-dev2.php verify
run /tmp/a40-harness-dev2.php state
docker exec deV2 rm -f /tmp/a40-backfill-dev2.php /tmp/a40-index-dev2.php /tmp/a40-harness-dev2.php
flock -u 8; exec 8>&-
echo "DRIVE-RINGKAS-DEV2-SELESAI fail=$FAIL"
exit $FAIL
