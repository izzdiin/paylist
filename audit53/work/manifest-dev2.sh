#!/bin/bash
# Manifest freeze audit53 deV2 staging (host stbjkt), TSV.
set -u
echo -e "host\t$(hostname)\twaktu\t$(date -Is)"
docker inspect -f 'container{{"\t"}}{{.Name}}{{"\t"}}{{.Id}}{{"\t"}}{{.Image}}{{"\t"}}{{.State.Status}}' deV2
docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' deV2 | grep -E '^(PAYLIST_|NOTIF2_)' | sed 's/^/env\t/' || echo -e "env\tPAYLIST_WA_GATEWAY_URL absen; PAYLIST_WA_STUB_URL absen; NOTIF2_WA_URL absen"
docker inspect -f 'extra_hosts{{"\t"}}{{json .HostConfig.ExtraHosts}}' deV2
docker inspect -f 'restart{{"\t"}}{{.HostConfig.RestartPolicy.Name}}' deV2
for f in paylist_fence.php run_bounded.php effect_outbox.php effect_worker.php \
         alert_worker.php qris_match.php qris_apply.php notify.php \
         qris_rematch.php mikrotik_watchdog.php mikrotik_requeue.php; do
  sha256sum "/usr/local/app/deV2/html/bayarQR/$f"
done
sha256sum /usr/local/app/deV2/html/finance/in.php \
          /usr/local/app/deV2/html/functions/kontak.php \
          /usr/local/bin/paylist-run-lib.sh \
          /usr/local/bin/paylist-dev2-cron.sh \
          /usr/local/bin/paylist-staging-fence.sh \
          /usr/local/bin/paylist-staging-deploy.sh \
          /usr/local/bin/paylist-staging-requeue.sh
stat -c 'mode %a %U:%G %n' /usr/local/bin/paylist-run-lib.sh \
  /usr/local/app/deV2/html/bayarQR/effect_outbox.php \
  /usr/local/app/deV2/html/functions/kontak.php \
  /usr/local/app/deV2/html/bayarQR/qris_match.php
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
echo "## audit53 egress deV2 terpasang"
sha256sum /usr/local/sbin/dev2-egress-common.sh /usr/local/sbin/dev2-egress-firewall.sh \
  /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh \
  /usr/local/sbin/dev2-egress-docker-hook.sh /usr/local/sbin/dev2-staging-admission.sh \
  /etc/systemd/system/dev2-egress-firewall.service /etc/systemd/system/dev2-egress-reconcile.service \
  /etc/systemd/system/dev2-egress-reconcile.timer /etc/systemd/system/dev2-egress-prearm.service \
  /etc/systemd/system/dev2-staging-admission.service \
  /etc/systemd/system/docker.service.d/10-dev2-egress.conf /usr/local/app/deV2/compose.egress.yml
stat -c 'mode %a %U:%G %n' /usr/local/sbin/dev2-egress-common.sh /usr/local/sbin/dev2-staging-admission.sh
echo "## audit53 skema/indeks deV2"
ls /etc/cron.d/ | sed 's/^/cron_d: /'
docker cp /root/a53-regresi/schema-probe.php deV2:/tmp/a53-schema.php
docker exec deV2 php /tmp/a53-schema.php
