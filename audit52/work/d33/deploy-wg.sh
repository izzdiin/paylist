#!/bin/bash
# Audit52/D33 deploy supervisor warganet staging saja (laptopgrt2).
set -u
mkdir -p /tmp/a52-d33
cat > /tmp/a52-d33/spec-wg.txt <<'SPEC'
paylist/worker_supervisor.php|2353edfa73fe037a0a0b48170252b324e3a6bd539e8c0cdf6ae3d94bd694d47c|a4c57efa8d13b07590657565e9e21edbd95ad322893d05ad737cb7fe9f0ffa5d|/tmp/a52-d33/worker_supervisor.patched.php|0
SPEC
sha256sum /tmp/a52-d33/worker_supervisor.patched.php /usr/local/app/app-warganet-staging/html/paylist/worker_supervisor.php
/usr/local/bin/paylist-staging-deploy.sh \
  --lock /var/lock/paylist-staging-singlewriter.lock \
  --mode deploy --container warganet-staging \
  --fence-php /var/www/html/paylist/paylist_fence.php \
  --backup-dir /usr/local/app/app-warganet-staging/backup-audit52-d33v2-20261214 \
  --bak-tag audit52d33v2 \
  --spec /tmp/a52-d33/spec-wg.txt \
  --wait 90 \
  --smoke-url http://127.0.0.1:3110/:200 \
  --auth-probe http://127.0.0.1:3110/paylist/notify.php:401
echo "deploy_rc=$?"
sha256sum /usr/local/app/app-warganet-staging/html/paylist/worker_supervisor.php
ls -la /usr/local/app/app-warganet-staging/backup-audit52-d33v2-20261214/ 2>&1
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
