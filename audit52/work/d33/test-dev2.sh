#!/bin/bash
# Audit52/D33 uji containment deV2 staging (drive-a44 kanonis).
set -u
rm -rf /root/a44-stubs; mkdir -p /root/a44-stubs
cp /tmp/a52-d33/stubs/*.php /root/a44-stubs/
export A44_CTR=deV2 A44_DIR=/var/www/html/bayarQR A44_HTML=/usr/local/app/deV2/html
export A44_SUP=/var/www/html/bayarQR/run_bounded.php A44_STYLE=dev2
export A44_CRONWRAP=/usr/local/bin/paylist-dev2-cron.sh
export A44_EXTRA=/usr/local/app/deV2/.env:/var/www/.env
export A44_EFFECT_FN=qris_effect_flush A44_ALERT_FN=qris_alert_flush A44_MATCH_FILE=qris_match.php
bash /tmp/a52-d33/drive-a44.sh 2>&1 | tee /tmp/a52-d33/containment-dev2.log
echo "containment_rc=${PIPESTATUS[0]}"
grep -c '^PASS' /tmp/a52-d33/containment-dev2.log
grep '^FAIL' /tmp/a52-d33/containment-dev2.log || echo "FAIL=0"
rm -rf /root/a44-stubs /root/a44-markers
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
docker exec deV2 php /tmp/a46-state-probe.php
