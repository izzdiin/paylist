#!/bin/bash
# Ambil source persis live staging (container) + wrapper host.
set -eu
B="$(cd "$(dirname "$0")" && pwd)"
fetch() { # $1 host $2 container $3 destdir $4.. rel paths
  local hn="$1" ctr="$2" dest="$3"; shift 3
  mkdir -p "$B/$dest"
  ssh -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge" \
    -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname $hn" "root@$hn" \
    "docker exec $ctr tar -cf - -C /var/www/html $*" </dev/null | tar --no-same-owner -xf - -C "$B/$dest"
  echo "OK $dest"
}
fetch stbjkt.netter.my.id deV2 live-dev2 \
  ajax/index2.php bayarQR/alert_worker.php bayarQR/effect_outbox.php \
  bayarQR/effect_worker.php bayarQR/mikrotik_requeue.php \
  bayarQR/mikrotik_watchdog.php bayarQR/paylist_fence.php \
  bayarQR/qris_apply.php bayarQR/qris_match.php bayarQR/qris_rematch.php \
  bayarQR/run_bounded.php cust/in.php finance/history_proforma.php \
  finance/in.php finance/status.php index.php
fetch laptopgrt2.netter.my.id warganet-staging live-wg \
  cust/in.php finance/history_proforma.php finance/in.php \
  finance/manual_in.php paylist/alert_worker.php paylist/effect_outbox.php \
  paylist/effect_worker.php paylist/mikrotik_requeue.php \
  paylist/mikrotik_watchdog.php paylist/paylist_apply.php \
  paylist/paylist_fence.php paylist/paylist_match.php \
  paylist/paylist_rematch.php paylist/worker_supervisor.php \
  payment/index.php
for pair in "stbjkt.netter.my.id host-dev2" "laptopgrt2.netter.my.id host-wg"; do
  set -- $pair; mkdir -p "$B/$2"
  scp -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge" \
    -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname $1" \
    "root@$1:/usr/local/bin/paylist-run-lib.sh" \
    "root@$1:/usr/local/bin/paylist-staging-deploy.sh" \
    "root@$1:/usr/local/bin/paylist-staging-fence.sh" \
    "root@$1:/usr/local/bin/paylist-staging-requeue.sh" "$B/$2/" </dev/null
  echo "OK $2"
done
# cron host: nama dari audit39
scp -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge" \
  -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname stbjkt.netter.my.id" \
  root@stbjkt.netter.my.id:/usr/local/bin/paylist-dev2-cron.sh "$B/host-dev2/" </dev/null || echo "cron dev2 nama lain?"
scp -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge" \
  -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname laptopgrt2.netter.my.id" \
  root@laptopgrt2.netter.my.id:/usr/local/bin/paylist-wg-cron.sh "$B/host-wg/" </dev/null || echo "cron wg nama lain?"
find "$B/live-dev2" "$B/live-wg" "$B/host-dev2" "$B/host-wg" -type f | sort
