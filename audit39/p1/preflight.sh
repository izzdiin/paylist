#!/bin/bash
CTR="$1"; DIR="$2"; SUP="$3"; CRON="$4"
echo "host=$(hostname) $(date -Is) ctr=$CTR"
ls -l /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
docker exec "$CTR" php "$DIR/paylist_fence.php" status; echo "fence_rc=$?"
docker exec "$CTR" sha256sum "$DIR/paylist_fence.php" "$DIR/$SUP"
sha256sum "/usr/local/bin/$CRON" /usr/local/bin/paylist-staging-fence.sh /usr/local/bin/paylist-staging-requeue.sh /usr/local/bin/paylist-staging-deploy.sh
ls /usr/local/bin/paylist-run-lib.sh 2>&1
docker ps -a --filter 'name=paylist-job-' --format '{{.Names}} {{.Status}}'
