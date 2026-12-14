#!/bin/bash
# Manifest freeze audit53 warganet staging (host laptopgrt2), TSV.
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
echo "## audit53 OTP warganet"
sha256sum /usr/local/app/app-warganet-staging/html/member/login_otp.php \
          /usr/local/app/app-warganet-staging/html/.htaccess
stat -c 'mode %a %U:%G %n' /usr/local/app/app-warganet-staging/html/member/login_otp.php \
  /usr/local/app/app-warganet-staging/html/.htaccess
grep -c 'A5x_' /usr/local/app/app-warganet-staging/html/.htaccess | sed 's/^/htaccess_A5x_baris=/'
docker exec warganet-staging php -r 'require "/var/www/html/db_config.php"; $db=$conn??($mysqli??null); $r=$db->query("SELECT COLUMN_NAME,COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='\''member_otp_challenge'\'' ORDER BY ORDINAL_POSITION"); while($x=$r->fetch_assoc()) echo "otp_col\t".$x["COLUMN_NAME"]."\t".$x["COLUMN_TYPE"]."\n"; $r=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='\''member_otp_challenge'\''"); echo "otp_engine=".($r->fetch_assoc()["ENGINE"]??"absen")."\n"; foreach(["member_otp_challenge","otp"] as $t){$r=$db->query("SELECT COUNT(*) n FROM $t"); echo "rows_$t=".($r?$r->fetch_assoc()["n"]:"ERR")."\n";}'
echo "## audit53 alert warganet + skema/indeks"
ls /etc/cron.d/wg-staging-alert-worker 2>&1 | sed 's/^/cron_alert_wg: /'
ls /etc/cron.d/ | sed 's/^/cron_d: /'
docker cp /root/a53-regresi/schema-probe.php warganet-staging:/tmp/a53-schema.php
docker exec warganet-staging php /tmp/a53-schema.php
