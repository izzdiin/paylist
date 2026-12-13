#!/bin/bash
# Regresi final audit44 warganet staging saja: drive D21 job + migrasi v3.
set -u
rm -rf /root/a44-stubs; mkdir -p /root/a44-stubs
cp /root/a44-work/stubs/*.php /root/a44-stubs/
export A44_CTR=warganet-staging A44_DIR=/var/www/html/paylist
export A44_HTML=/usr/local/app/app-warganet-staging/html
export A44_SUP=/var/www/html/paylist/worker_supervisor.php
export A44_STYLE=wg A44_CRONWRAP=/usr/local/bin/paylist-wg-cron.sh A44_EXTRA=
export A44_EFFECT_FN=paylist_effect_flush A44_ALERT_FN=paylist_alert_flush
export A44_MATCH_FILE=paylist_match.php
bash /root/a44-work/drive-a44.sh; echo "DRIVE-D21-WG rc=$?"
rm -rf /root/a44-stubs /root/a44-markers
bash /root/a44-work/drive-migv3-a44.sh; echo "DRIVE-MIG-WG rc=$?"
echo "smoke_root=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:3110/)"
echo "smoke_notify_get=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:3110/paylist/notify.php)"
echo "smoke_fence_web=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:3110/paylist/paylist_fence.php)"
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
docker ps --format '{{.Names}}' | grep paylist-job || echo "tidak ada sisa job container"
docker exec warganet-staging php /tmp/a44-state-probe.php
docker exec warganet-staging php /tmp/a44-per-row.php | grep -E 'TOTAL|legacy|918-920'
