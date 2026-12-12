#!/bin/bash
set -u
cd /tmp/a41-regress/regress/a40p35
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
touch "$INTENT"
exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
for f in backfill-dev2.php harness-dev2.php; do
  docker cp "$f" deV2:/tmp/a40-$f || exit 10
  docker exec deV2 chmod 644 /tmp/a40-$f
  docker exec -u www-data deV2 php -l /tmp/a40-$f || exit 11
done
FAIL=0
run(){ echo "=== $* ==="; docker exec deV2 php "$@"; rc=$?; echo "rc=$rc"; [ $rc -ne 0 ] && FAIL=1; }
run /tmp/a40-harness-dev2.php state
run /tmp/a40-backfill-dev2.php map
run /tmp/a40-harness-dev2.php setup
run /tmp/a40-backfill-dev2.php backfill
run /tmp/a40-harness-dev2.php replay
run /tmp/a40-harness-dev2.php cleanup
run /tmp/a40-backfill-dev2.php verify
run /tmp/a40-harness-dev2.php state
flock -u 8; exec 8>&-
rm -f "$INTENT"
echo "DRIVE-RINGKAS-A40P35 fail=$FAIL"
exit $FAIL
