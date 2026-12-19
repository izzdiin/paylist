#!/bin/bash
set -u
CTR="$1"; DIR="$2"
echo "host=$(hostname) ctr=$CTR"
docker inspect -f 'id={{.Id}} image={{.Image}} entrypoint={{json .Config.Entrypoint}} cmd={{json .Config.Cmd}} user={{.Config.User}} workdir={{.Config.WorkingDir}}' "$CTR"
echo "env_keys:"; docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$CTR" | cut -d= -f1 | sort
echo "host_scripts:"; ls -l /usr/local/bin/paylist-*.sh 2>/dev/null; ls -l ~/paylist-*.sh /root/paylist-*.sh 2>/dev/null; crontab -l 2>/dev/null | grep -i paylist
echo "sha_host:"; sha256sum /usr/local/bin/paylist-*.sh 2>/dev/null
echo "sha_container:"; docker exec "$CTR" sh -c "sha256sum $DIR/paylist_fence.php $DIR/run_bounded.php $DIR/worker_supervisor.php $DIR/effect_worker.php $DIR/mikrotik_watchdog.php $DIR/alert_worker.php $DIR/mikrotik_requeue.php 2>/dev/null; ls -l /run/lock/paylist-staging-fence.json 2>&1; id; php -v | head -1; ls -ld /var/www/html /var/www/.env 2>&1"
echo "cgroup_container:"; docker exec "$CTR" sh -c 'cat /proc/self/cgroup; head -5 /sys/fs/cgroup/cgroup.procs; wc -l < /sys/fs/cgroup/cgroup.procs; ls /sys/fs/cgroup | head'
