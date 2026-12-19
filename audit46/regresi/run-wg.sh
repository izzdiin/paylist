#!/bin/bash
# Audit46 regresi konsolidasi kanonis warganet staging saja (host laptopgrt2).
set -u
cd /root/a46-regresi
mkdir -p logs
echo "MULAI WG $(date -Is) host=$(hostname)"
docker cp state-probe.php warganet-staging:/tmp/a46-state-probe.php
docker cp per-row-nonfixture.php warganet-staging:/tmp/a46-per-row.php
docker exec warganet-staging php /tmp/a46-state-probe.php | tee logs/state-awal-wg.log
docker exec warganet-staging php /tmp/a46-per-row.php > logs/per-row-awal-wg.log 2>&1; grep -E "TOTAL|legacy|918" logs/per-row-awal-wg.log
docker exec warganet-staging sh -c 'cd /var/www/html/paylist && sha256sum paylist_fence.php worker_supervisor.php effect_outbox.php effect_worker.php alert_worker.php paylist_match.php paylist_apply.php notify.php paylist_rematch.php mikrotik_watchdog.php mikrotik_requeue.php; sha256sum /var/www/html/finance/manual_in.php' | tee logs/sha-awal-wg.log
sha256sum /usr/local/bin/paylist-run-lib.sh /usr/local/bin/paylist-wg-cron.sh | tee -a logs/sha-awal-wg.log
run() { local nama=$1; shift; echo "=== $nama : $* $(date -Is) ==="; "$@" > "logs/$nama.log" 2>&1; local rc=$?; echo "$nama rc=$rc PASS=$(grep -c '^PASS' logs/$nama.log) FAIL=$(grep -c '^FAIL' logs/$nama.log)"; grep '^FAIL' "logs/$nama.log" | head -n 15; tail -n 3 "logs/$nama.log"; }
run wg-d20 bash wg/drive-a36d20-wg.sh test
run wg-cross bash wg/drive-a35x-wg.sh test
run wg-x4c bash wg/drive-a36d20-regress-x4c-wg.sh test
run wg-mt bash wg/drive-a34-wg.sh test
run wg-manual-a41 bash wg/a41/drive-wg.sh test
run wg-manual-a42 bash wg/a42/drive-wg.sh test
# containment job audit44 (stub-only)
rm -rf /root/a44-stubs; mkdir -p /root/a44-stubs; cp stubs/*.php /root/a44-stubs/
export A44_CTR=warganet-staging A44_DIR=/var/www/html/paylist A44_HTML=/usr/local/app/app-warganet-staging/html
export A44_SUP=/var/www/html/paylist/worker_supervisor.php A44_STYLE=wg A44_CRONWRAP=/usr/local/bin/paylist-wg-cron.sh A44_EXTRA=
export A44_EFFECT_FN=paylist_effect_flush A44_ALERT_FN=paylist_alert_flush A44_MATCH_FILE=paylist_match.php
run wg-containment bash drive-a44.sh
rm -rf /root/a44-stubs /root/a44-markers
# DDL migrasi v3 fail-closed + pemulihan (tabel uji; live verify ddl=0)
docker cp migrate-outbox-source-v3.php warganet-staging:/tmp/a44-migrate-outbox-source-v3.php
docker cp harness-migv3-a44.php warganet-staging:/tmp/a44-harness-migv3.php
docker cp probe-router-a44.php warganet-staging:/tmp/a44-probe-router.php
run wg-ddl-migv3 bash drive-migv3-a44.sh
# enqueue-only web + flush langsung ditolak
{
echo "== grep flush di entrypoint web wg =="
docker exec warganet-staging grep -n "paylist_effect_flush\|paylist_alert_flush" /var/www/html/paylist/paylist_rematch.php /var/www/html/paylist/notify.php || echo "tidak ada flush inline di rematch/notify wg"
echo "== flush langsung container utama (harap FENCE-REFUSED) =="
docker exec warganet-staging php -r 'require "/var/www/html/db_config.php"; require_once "/var/www/html/paylist/effect_outbox.php"; try { paylist_effect_flush($conn, ["mikrotik"=>0,"wa"=>0,"email"=>0]); echo "FLUSH-LANGSUNG-LOLOS\n"; } catch (Throwable $e) { echo "FLUSH-LANGSUNG-DITOLAK: ".$e->getMessage()."\n"; }'
echo "smoke_root=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:3110/)"
echo "smoke_notify_get=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:3110/paylist/notify.php)"
echo "smoke_fence_web=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:3110/paylist/paylist_fence.php)"
ls /var/lock/paylist-staging-fence.host /var/lock/paylist-staging-deploy-intent 2>&1
docker ps --format '{{.Names}}' | grep paylist-job || echo "tidak ada sisa job container"
} > logs/wg-enqueue-smoke.log 2>&1; cat logs/wg-enqueue-smoke.log
docker exec warganet-staging php /tmp/a46-state-probe.php | tee logs/state-akhir-wg.log
docker exec warganet-staging php /tmp/a46-per-row.php > logs/per-row-akhir-wg.log 2>&1; grep -E "TOTAL|legacy|918" logs/per-row-akhir-wg.log
diff logs/per-row-awal-wg.log logs/per-row-akhir-wg.log > logs/per-row-diff-wg.log 2>&1; echo "per-row diff rc=$? (0=identik selain waktu di baris db=)"
grep -v "^db=" logs/per-row-awal-wg.log > /tmp/pr-a; grep -v "^db=" logs/per-row-akhir-wg.log > /tmp/pr-b; diff /tmp/pr-a /tmp/pr-b && echo "PER-ROW-IDENTIK"
echo "SELESAI WG $(date -Is)"
