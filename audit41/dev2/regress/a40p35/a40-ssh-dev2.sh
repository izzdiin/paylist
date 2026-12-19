#!/bin/bash
# $1 = file php lokal, $2.. = argumen harness; jalan di container deV2 stbjkt di bawah flock
set -u
F="$1"; shift
B=$(basename "$F")
scp -o UserKnownHostsFile=$HOME/.ssh/known_hosts -i $HOME/.ssh/muse_bridge -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname stbjkt.netter.my.id" "$F" root@stbjkt.netter.my.id:/tmp/$B </dev/null || exit 10
ssh -o UserKnownHostsFile=$HOME/.ssh/known_hosts -i $HOME/.ssh/muse_bridge -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname stbjkt.netter.my.id" root@stbjkt.netter.my.id "exec 8>/var/lock/paylist-staging-singlewriter.lock; flock -w 180 8 || { echo LOCK-BUSY; exit 3; }; docker cp /tmp/$B deV2:/tmp/$B && docker exec deV2 php -l /tmp/$B && docker exec deV2 php /tmp/$B $*; echo rc=\$?" </dev/null
