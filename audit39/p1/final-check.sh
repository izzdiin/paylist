#!/bin/bash
CTR="$1"; DIR="$2"; SUP="$3"; CRON="$4"; LOG="$5"
echo "host=$(hostname) $(date -Is) ctr=$CTR id=$(docker inspect -f '{{.Id}}' $CTR)"
ls -l /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
echo "generation=$(cat /var/lock/paylist-staging-generation 2>/dev/null)"
docker exec "$CTR" php "$DIR/paylist_fence.php" status; echo "fence_rc=$?"
docker exec "$CTR" sha256sum "$DIR/paylist_fence.php" "$DIR/$SUP"
sha256sum "/usr/local/bin/$CRON" /usr/local/bin/paylist-run-lib.sh /usr/local/bin/paylist-staging-fence.sh /usr/local/bin/paylist-staging-requeue.sh /usr/local/bin/paylist-staging-deploy.sh
docker ps -a --filter 'name=paylist-job-' --format '{{.Names}} {{.Status}}'
ls -d /tmp/a39-stubs /tmp/a39-fakeproc /tmp/a39-spec.txt 2>&1
ls /var/lock/paylist-job-acks/ 2>&1
echo "--- cron log tail $LOG"
tail -n 15 "$LOG" 2>/dev/null
echo "--- ack log tail"
tail -n 3 /var/log/paylist-job-acks.log 2>/dev/null | cut -c1-220
echo "--- clear log tail"
tail -n 3 /var/log/paylist-fence-clear.log 2>/dev/null
