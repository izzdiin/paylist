#!/bin/bash
# Audit52/D33 deploy supervisor deV2 staging saja (stbjkt).
set -u
mkdir -p /tmp/a52-d33
cat > /tmp/a52-d33/spec-dev2.txt <<'SPEC'
bayarQR/run_bounded.php|7266dda12ae74849dc9ee47e4f73a0589de8b24266c153ff1f6ed3843e4d93c0|0f454c9a36027cb2db2a95697a615931063748719fd5a40096235436ddbc08d4|/tmp/a52-d33/run_bounded.patched.php|0
SPEC
sha256sum /tmp/a52-d33/run_bounded.patched.php /usr/local/app/deV2/html/bayarQR/run_bounded.php
/usr/local/bin/paylist-staging-deploy.sh \
  --lock /var/lock/paylist-staging-singlewriter.lock \
  --mode deploy --container deV2 \
  --fence-php /var/www/html/bayarQR/paylist_fence.php \
  --backup-dir /usr/local/app/deV2/backup-audit52-d33v2-20261214 \
  --bak-tag audit52d33v2 \
  --spec /tmp/a52-d33/spec-dev2.txt \
  --wait 90 \
  --smoke-url http://127.0.0.1:4600/:200 \
  --auth-probe http://127.0.0.1:4600/bayarQR/notify.php:401
echo "deploy_rc=$?"
sha256sum /usr/local/app/deV2/html/bayarQR/run_bounded.php
ls -la /usr/local/app/deV2/backup-audit52-d33v2-20261214/ 2>&1
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
