#!/bin/bash
set -u
echo "HOST $(hostname) $(date -Is) uptime:$(uptime)"
ls -la /var/lock/paylist-staging-* 2>&1 | head -n 20
flock -n /var/lock/paylist-staging-singlewriter.lock -c true 2>/dev/null && echo LOCK-BEBAS || echo LOCK-SIBUK-ATAU-TIDAK-ADA
ps aux | grep -E 'a5[89]|harness|drive-|effect_worker|alert_worker|gradle' | grep -v grep | head -n 20
docker ps --format '{{.Names}} {{.Status}} {{.Ports}}' 2>&1 | head -n 20
docker ps --format '{{.Names}}' | grep paylist-job || echo "tidak ada job container"
echo "--- routes laptopgrt2 (konteks, subnet desain di stbjkt) ---"
ip route show table all 2>&1 | head -n 30
ip -brief addr 2>&1 | head -n 20
for n in $(docker network ls --format '{{.Name}}'); do
  echo "NET $n ipam=$(docker network inspect "$n" --format '{{json .IPAM.Config}}' 2>/dev/null)"
done
echo "--- hash kandidat warganet ---"
docker exec warganet-staging sh -c 'cd /var/www/html/paylist && sha256sum paylist_match.php paylist_apply.php effect_outbox.php mikrotik_requeue.php mikrotik_watchdog.php notify.php paylist_rematch.php' 2>&1
echo "--- D34 source ada? ---"
ls -la /home/warganet/paylist-a53-test/app/src/main/java/com/netter/paylist/EvidenceHold.kt 2>&1
ls /root/a58c-regresi /root/a57-regresi 2>&1 | head
echo "PROBE-WG-SELESAI"
