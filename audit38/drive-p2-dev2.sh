#!/bin/bash
set -u; cd /tmp/a38final
exec 8>/var/lock/paylist-staging-singlewriter.lock; flock -w 120 8 || { echo LOCK-BUSY; exit 3; }
docker cp p2-dev2.php deV2:/tmp/a38final-p2.php
docker cp p2-claim-race-dev2.php deV2:/tmp/a38final-race.php
docker exec deV2 php -l /tmp/a38final-p2.php; docker exec deV2 php -l /tmp/a38final-race.php
docker exec deV2 php /tmp/a38final-p2.php
echo "=== lomba klaim sintetis 8 proses PK sama ==="
EPOCH=$(python3 -c 'import time;print(time.time()+3)')
for i in 1 2 3 4 5 6 7 8; do docker exec deV2 php /tmp/a38final-race.php "$EPOCH" > /tmp/a38final-race-$i.log 2>&1 & done; wait
cat /tmp/a38final-race-*.log; echo "MENANG=$(grep -h -c MENANG /tmp/a38final-race-*.log | awk '{s+=$1} END {print s}') KALAH=$(grep -h -c KALAH /tmp/a38final-race-*.log | awk '{s+=$1} END {print s}')"
docker exec deV2 php -r 'require "/var/www/html/db_config.php"; $db=$conn??($mysqli??null); $n=$db->query("SELECT COUNT(*) n FROM qris_spent_claims WHERE account='\''a38final-p2'\''")->fetch_assoc()["n"]; echo "klaim_fixture=$n\n"; $db->query("DELETE FROM qris_spent_claims WHERE account='\''a38final-p2'\''"); $n=$db->query("SELECT COUNT(*) n FROM qris_spent_claims WHERE account='\''a38final-p2'\''")->fetch_assoc()["n"]; echo "klaim_fixture_sesudah_cleanup=$n\n"; $r=$db->query("SELECT id,match_status FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id"); while($x=$r->fetch_assoc()) echo $x["id"]."=".$x["match_status"]." "; echo "\n";'
docker exec deV2 rm -f /tmp/a38final-p2.php /tmp/a38final-race.php
flock -u 8; exec 8>&-; echo P2-DEV2-SELESAI
