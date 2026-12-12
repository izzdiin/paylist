#!/bin/bash
set -u
CTR="$1"; HTML="$2"; EXTRA="${3:-}"
IMG=$(docker inspect -f '{{.Image}}' "$CTR")
echo "ctr=$CTR img=$IMG"
args=(run --rm --network "container:$CTR" --entrypoint php -v "$HTML:/var/www/html")
[ -n "$EXTRA" ] && args+=(-v "$EXTRA")
timeout 30 docker "${args[@]}" "$IMG" -r 'echo "jobhost=".gethostname()." pid=".getmypid()."\n"; echo "cgroup=".trim(file_get_contents("/proc/self/cgroup"))."\n"; echo "procs=".str_replace("\n",",",trim(file_get_contents("/sys/fs/cgroup/cgroup.procs")))."\n"; $p=proc_open(["/usr/bin/setsid","/bin/sh","-c","sleep 20; echo ORPHAN-SURVIVED"],[0=>["file","/dev/null","r"],1=>STDOUT,2=>STDERR],$x); echo "spawned leader, exiting now\n";'
echo "job_rc=$? (orphan sleep 20 must NOT print ORPHAN-SURVIVED; immediate return proves pid-ns teardown)"
docker ps -a --filter name=paylist-job --format '{{.Names}} {{.Status}}'
grep -R "paylist-.*cron" /etc/cron.d/ /etc/crontab /var/spool/cron/crontabs/ 2>/dev/null | sed 's/:[0-9]*:/:/'
