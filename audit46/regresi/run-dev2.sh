#!/bin/bash
# Audit46 regresi konsolidasi kanonis deV2 staging saja (host stbjkt).
set -u
cd /root/a46-regresi
mkdir -p logs
echo "MULAI DEV2 $(date -Is) host=$(hostname)"
docker cp state-probe.php deV2:/tmp/a46-state-probe.php
docker cp per-row-nonfixture.php deV2:/tmp/a46-per-row.php
docker exec deV2 php /tmp/a46-state-probe.php | tee logs/state-awal-dev2.log
docker exec deV2 php /tmp/a46-per-row.php > logs/per-row-awal-dev2.log 2>&1; grep -E "TOTAL|legacy|918" logs/per-row-awal-dev2.log
docker exec deV2 sh -c 'cd /var/www/html/bayarQR && sha256sum paylist_fence.php run_bounded.php effect_outbox.php effect_worker.php alert_worker.php qris_match.php qris_apply.php notify.php qris_rematch.php mikrotik_watchdog.php mikrotik_requeue.php; sha256sum /var/www/html/finance/in.php' | tee logs/sha-awal-dev2.log
sha256sum /usr/local/bin/paylist-run-lib.sh /usr/local/bin/paylist-dev2-cron.sh | tee -a logs/sha-awal-dev2.log
run() { local nama=$1; shift; echo "=== $nama : $* $(date -Is) ==="; "$@" > "logs/$nama.log" 2>&1; local rc=$?; echo "$nama rc=$rc PASS=$(grep -c '^PASS' logs/$nama.log) FAIL=$(grep -c '^FAIL' logs/$nama.log)"; grep '^FAIL' "logs/$nama.log" | head -n 15; tail -n 3 "logs/$nama.log"; }
run dev2-d20 bash dev2/regress-d20/drive-a36d20-dev2.sh test
run dev2-x4c bash dev2/regress-x4c/drive-a35x4c-dev2.sh test
run dev2-mt bash dev2/regress-a34/drive-dev2.sh test
run dev2-manual-a41 bash dev2/a41/drive-dev2.sh
run dev2-manual-a42 bash dev2/a42/drive-dev2.sh test
rm -rf /root/a44-stubs; mkdir -p /root/a44-stubs; cp stubs/*.php /root/a44-stubs/
export A44_CTR=deV2 A44_DIR=/var/www/html/bayarQR A44_HTML=/usr/local/app/deV2/html
export A44_SUP=/var/www/html/bayarQR/run_bounded.php A44_STYLE=dev2 A44_CRONWRAP=/usr/local/bin/paylist-dev2-cron.sh
export A44_EXTRA=/usr/local/app/deV2/.env:/var/www/.env
export A44_EFFECT_FN=qris_effect_flush A44_ALERT_FN=qris_alert_flush A44_MATCH_FILE=qris_match.php
run dev2-containment bash drive-a44.sh
rm -rf /root/a44-stubs /root/a44-markers
{
echo "== grep flush di entrypoint web dev2 =="
docker exec deV2 grep -n "qris_effect_flush\|qris_alert_flush" /var/www/html/bayarQR/notify.php /var/www/html/bayarQR/qris_rematch.php || echo "tidak ada flush inline di notify/rematch dev2"
echo "== flush langsung container utama (harap FENCE-REFUSED) =="
docker exec deV2 php -r 'require "/var/www/html/db_config.php"; require_once "/var/www/html/bayarQR/effect_outbox.php"; try { qris_effect_flush($conn, ["mikrotik"=>0,"wa"=>0,"email"=>0]); echo "FLUSH-LANGSUNG-LOLOS\n"; } catch (Throwable $e) { echo "FLUSH-LANGSUNG-DITOLAK: ".$e->getMessage()."\n"; }'
echo "smoke_root=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/)"
echo "smoke_notify_get=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/bayarQR/notify.php)"
echo "smoke_fence_web=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/bayarQR/paylist_fence.php)"
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
docker ps --format '{{.Names}}' | grep paylist-job || echo "tidak ada sisa job container"
} > logs/dev2-enqueue-smoke.log 2>&1; cat logs/dev2-enqueue-smoke.log
docker exec deV2 php /tmp/a46-state-probe.php | tee logs/state-akhir-dev2.log
docker exec deV2 php /tmp/a46-per-row.php > logs/per-row-akhir-dev2.log 2>&1; grep -E "TOTAL|legacy|918" logs/per-row-akhir-dev2.log
grep -v "^db=" logs/per-row-awal-dev2.log > /tmp/pr-a; grep -v "^db=" logs/per-row-akhir-dev2.log > /tmp/pr-b; diff /tmp/pr-a /tmp/pr-b && echo "PER-ROW-IDENTIK"
echo "SELESAI DEV2 $(date -Is)"
