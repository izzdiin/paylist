#!/bin/bash
set -u
CTR=warganet-staging
INTENT=/var/lock/paylist-staging-deploy-intent
LOCK=/var/lock/paylist-staging-singlewriter.lock
OLD_ID=41d6fc896001a90adf06ce50c76013b884622039efff3f8424d73f9bf3352009
echo "waktu $(date -Is) host $(hostname)"
docker inspect -f 'container={{.Name}} id={{.Id}} status={{.State.Status}} started={{.State.StartedAt}} restart={{.RestartCount}} image={{.Config.Image}}' $CTR
touch "$INTENT"
exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
for i in $(seq 1 30); do
  if [ ! -f /var/lock/paylist-staging-fence.host ] && docker exec $CTR php /var/www/html/paylist/paylist_fence.php status >/dev/null 2>&1; then break; fi
  sleep 2
done
echo "--- state akhir ---"
docker cp /root/a43-work/harness-a42-wg.php $CTR:/tmp/a43-harness-a42.php
docker exec $CTR chmod 644 /tmp/a43-harness-a42.php
docker exec $CTR php /tmp/a43-harness-a42.php state
docker exec $CTR rm -f /tmp/a43-harness-a42.php
echo "--- fence ---"
/usr/local/bin/paylist-staging-fence.sh status --container $CTR --fence-php /var/www/html/paylist/paylist_fence.php; echo "fence_status_rc=$?"
ls /var/lock/paylist-staging-fence.host 2>&1
echo "--- sha live ---"
docker exec $CTR sha256sum /var/www/html/paylist/worker_supervisor.php /var/www/html/paylist/paylist_fence.php /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php /var/www/html/finance/manual_in.php /var/www/html/finance/history_proforma.php
docker exec $CTR sh -c 'ps aux | grep -E "a38-stub|sleep 30" | grep -v grep' || echo "tidak ada proses stub tersisa"
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 http://127.0.0.1:3110/)
echo "smoke http=$code"
echo "--- hapus container lama rollback persis ID ---"
CUR_OLD=$(docker inspect -f '{{.Id}} {{.State.Status}}' warganet-staging-a43-old 2>/dev/null || echo "absen")
echo "old=$CUR_OLD"
if [ "$CUR_OLD" = "$OLD_ID exited" ]; then docker rm "$OLD_ID"; echo "container lama dihapus persis ID"; else echo "container lama TIDAK dihapus (tidak cocok)"; fi
flock -u 8; exec 8>&-; rm -f "$INTENT"
ls /var/lock/paylist-staging-deploy-intent 2>&1
echo "--- tick watchdog nyata akhir ---"
OUT=$(/usr/local/bin/paylist-wg-cron.sh watchdog 2>&1); echo "$OUT"
echo "$OUT" | grep -q 'verified_quiescence=1' && echo "WATCHDOG-AKHIR OK" || echo "WATCHDOG-AKHIR GAGAL"
/usr/local/bin/paylist-staging-fence.sh status --container $CTR --fence-php /var/www/html/paylist/paylist_fence.php; echo "fence_akhir_rc=$?"
