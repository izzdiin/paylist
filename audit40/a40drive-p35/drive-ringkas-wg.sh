#!/bin/bash
# Drive ringkas Audit40 poin 3+5 warganet — rerun konsolidasi.
# TANPA langkah backup/indeks drive penuh (backup pra-ubah tidak ditimpa,
# indeks sudah terpasang): state+map+verify+explain sesudah, lalu
# setup fixture -> backfill fixture -> replay -> cleanup -> verify -> state.
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
exec 8>"$LOCK"; flock -w 300 8 || { echo LOCK-BUSY; exit 3; }
for f in backfill-wg.php index-wg.php harness-wg.php; do
  docker cp "$f" warganet-staging:/tmp/a40-$f || exit 10
  docker exec warganet-staging php -l /tmp/a40-$f || exit 11
done
echo "sha paylist_match live: $(docker exec warganet-staging sha256sum /var/www/html/paylist/paylist_match.php)"
FAIL=0
run(){ echo "=== $* ==="; docker exec warganet-staging php "$@"; rc=$?; echo "rc=$rc"; [ $rc -ne 0 ] && FAIL=1; }
run /tmp/a40-harness-wg.php state
run /tmp/a40-backfill-wg.php map
run /tmp/a40-backfill-wg.php verify
run /tmp/a40-index-wg.php explain sesudah
run /tmp/a40-harness-wg.php setup
echo "=== backfill fixture legacy ==="
run /tmp/a40-backfill-wg.php backfill
run /tmp/a40-harness-wg.php replay
run /tmp/a40-harness-wg.php cleanup
run /tmp/a40-backfill-wg.php verify
run /tmp/a40-harness-wg.php state
docker exec warganet-staging rm -f /tmp/a40-backfill-wg.php /tmp/a40-index-wg.php /tmp/a40-harness-wg.php
flock -u 8; exec 8>&-
echo "DRIVE-RINGKAS-WG-SELESAI fail=$FAIL"
exit $FAIL
