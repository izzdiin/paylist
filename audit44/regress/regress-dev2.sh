#!/bin/bash
# Regresi final audit44 deV2 staging saja: drive D21 job + smoke notify.
set -u
rm -rf /root/a44-stubs; mkdir -p /root/a44-stubs
cp /root/a44-work/stubs/*.php /root/a44-stubs/
export A44_CTR=deV2 A44_DIR=/var/www/html/bayarQR
export A44_HTML=/usr/local/app/deV2/html
export A44_SUP=/var/www/html/bayarQR/run_bounded.php
export A44_STYLE=dev2 A44_CRONWRAP=/usr/local/bin/paylist-dev2-cron.sh
export A44_EXTRA=/usr/local/app/deV2/.env:/var/www/.env
export A44_EFFECT_FN=qris_effect_flush A44_ALERT_FN=qris_alert_flush
export A44_MATCH_FILE=qris_match.php
bash /root/a44-work/drive-a44.sh; echo "DRIVE-D21-DEV2 rc=$?"
rm -rf /root/a44-stubs /root/a44-markers
echo "smoke_root=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/)"
echo "smoke_notify_get=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/bayarQR/notify.php)"
echo "smoke_fence_web=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/bayarQR/paylist_fence.php)"
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
docker ps --format '{{.Names}}' | grep paylist-job || echo "tidak ada sisa job container"
docker exec deV2 php /tmp/a44-state-probe.php
docker exec deV2 php /tmp/a44-per-row.php | grep -E 'TOTAL|legacy|918-920'
