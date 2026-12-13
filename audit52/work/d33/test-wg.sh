#!/bin/bash
# Audit52/D33 uji containment warganet staging (drive-a44 kanonis).
set -u
rm -rf /root/a44-stubs; mkdir -p /root/a44-stubs
cp /tmp/a52-d33/stubs/*.php /root/a44-stubs/
export A44_CTR=warganet-staging A44_DIR=/var/www/html/paylist A44_HTML=/usr/local/app/app-warganet-staging/html
export A44_SUP=/var/www/html/paylist/worker_supervisor.php A44_STYLE=wg
export A44_CRONWRAP=/usr/local/bin/paylist-wg-cron.sh A44_EXTRA=
export A44_EFFECT_FN=paylist_effect_flush A44_ALERT_FN=paylist_alert_flush A44_MATCH_FILE=paylist_match.php
bash /tmp/a52-d33/drive-a44.sh 2>&1 | tee /tmp/a52-d33/containment-wg.log
echo "containment_rc=${PIPESTATUS[0]}"
grep -c '^PASS' /tmp/a52-d33/containment-wg.log
grep '^FAIL' /tmp/a52-d33/containment-wg.log || echo "FAIL=0"
rm -rf /root/a44-stubs /root/a44-markers
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
docker exec warganet-staging php /tmp/a46-state-probe.php
