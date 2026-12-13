#!/bin/bash
# Manifest freeze audit49 warganet staging (host laptopgrt2), TSV.
set -u
echo -e "host\t$(hostname)\twaktu\t$(date -Is)"
docker inspect -f 'container{{"\t"}}{{.Name}}{{"\t"}}{{.Id}}{{"\t"}}{{.Image}}{{"\t"}}{{.State.Status}}' warganet-staging
docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' warganet-staging | grep '^PAYLIST_' | sed 's/^/env\t/'
docker inspect -f 'extra_hosts{{"\t"}}{{json .HostConfig.ExtraHosts}}' warganet-staging
docker inspect -f 'restart{{"\t"}}{{.HostConfig.RestartPolicy.Name}}' warganet-staging
for f in paylist_fence.php worker_supervisor.php effect_outbox.php effect_worker.php \
         alert_worker.php paylist_match.php paylist_apply.php notify.php \
         paylist_rematch.php mikrotik_watchdog.php mikrotik_requeue.php; do
  sha256sum "/usr/local/app/app-warganet-staging/html/paylist/$f"
done
sha256sum /usr/local/app/app-warganet-staging/html/finance/manual_in.php \
          /usr/local/app/app-warganet-staging/html/finance/history_proforma.php \
          /usr/local/bin/paylist-run-lib.sh \
          /usr/local/bin/paylist-wg-cron.sh \
          /usr/local/bin/paylist-staging-fence.sh \
          /usr/local/bin/paylist-staging-deploy.sh \
          /usr/local/bin/paylist-staging-requeue.sh
stat -c 'mode %a %U:%G %n' /usr/local/bin/paylist-run-lib.sh \
  /usr/local/app/app-warganet-staging/html/paylist/effect_outbox.php
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
