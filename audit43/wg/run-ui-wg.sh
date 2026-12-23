#!/bin/bash
# Jalan di host laptopgrt2: render fixture di bawah singlewriter+intent.
set -u
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
CTR=warganet-staging
touch "$INTENT"
exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
for i in $(seq 1 30); do
  if [ ! -f /var/lock/paylist-staging-fence.host ] && docker exec $CTR php /var/www/html/paylist/paylist_fence.php status >/dev/null 2>&1; then break; fi
  sleep 2
done
echo "LOCK-OK fence absen, cron dilewati"
docker cp /root/a43-work/ui-sim-wg.php $CTR:/tmp/a43-ui-sim.php
docker exec $CTR chmod 644 /tmp/a43-ui-sim.php
docker exec -u www-data $CTR php -l /tmp/a43-ui-sim.php
docker exec $CTR php /tmp/a43-ui-sim.php; rc=$?
echo "ui-sim rc=$rc"
docker cp $CTR:/tmp/a43ui-history.html /root/a43-work/logs/a43ui-history.html
docker exec $CTR rm -f /tmp/a43-ui-sim.php /tmp/a43ui-history.html
flock -u 8; exec 8>&-; rm -f "$INTENT"
echo "LOCK-LEPAS"
exit $rc
