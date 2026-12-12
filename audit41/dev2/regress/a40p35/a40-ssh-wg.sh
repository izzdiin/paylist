#!/bin/bash
set -u
F="$1"; shift
B=$(basename "$F")
scp -o UserKnownHostsFile=$HOME/.ssh/known_hosts -i $HOME/.ssh/muse_bridge -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname laptopgrt2.netter.my.id" "$F" root@laptopgrt2.netter.my.id:/tmp/$B </dev/null || exit 10
ssh -o UserKnownHostsFile=$HOME/.ssh/known_hosts -i $HOME/.ssh/muse_bridge -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname laptopgrt2.netter.my.id" root@laptopgrt2.netter.my.id "exec 8>/var/lock/paylist-staging-singlewriter.lock; flock -w 180 8 || { echo LOCK-BUSY; exit 3; }; docker cp /tmp/$B warganet-staging:/tmp/$B && docker exec warganet-staging php -l /tmp/$B && docker exec warganet-staging php /tmp/$B $*; echo rc=\$?" </dev/null
