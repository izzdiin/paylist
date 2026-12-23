#!/bin/bash
# Drive A37 P1 warganet staging (host laptopgrt2): supervisor container,
# stub WA sukses + respons tidak pasti, fake MikroTik sukses + lambat
# (timeout supervisor, tanpa tulis router sesudah flock lepas), lalu
# deploy/watchdog/requeue. Lock bersama dipegang fase fixture; tick
# manual memakai flock+supervisor yang sama seperti cron.
set -u
cd "$(dirname "$0")"
CTR=warganet-staging
H=/tmp/a37-harness-wg.php
LOCK=/var/lock/paylist-staging-singlewriter.lock
FAILED=0
dexec() { docker exec "$CTR" "$@"; }
run_h() { echo "=== $* ==="; dexec php "$H" "$@"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }
cksh() { if [ "$2" = "1" ]; then echo "PASS $1"; else echo "FAIL $1"; FAILED=1; fi; }
sup() { # sup <timeout> <label> <env...> -- args...
  local t="$1" label="$2"; shift 2
  flock -w 60 "$LOCK" timeout 55 docker exec "$@" "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout="$t" --label="$label" -- effect_worker.php --mt=0 --wa=2 --email=0
}

exec 8>"$LOCK"; flock -w 120 8 || { echo LOCK-BUSY; exit 3; }
echo "lock dipegang inode=$(stat -c %i "$LOCK")"
docker cp a37-harness-wg.php "$CTR:$H"
docker cp a37-wa-stub.php "$CTR:/tmp/a37-wa-stub.php"
docker cp a37-long-worker.php "$CTR:/tmp/a37-long-worker.php"
docker cp a35x-fake-mt.php "$CTR:/tmp/a37-fake-mt.php"
docker cp a37-kill-stubs.php "$CTR:/tmp/a37-kill-stubs.php"
run_h setup
# stub WA di container
dexec sh -c 'kill $(cat /tmp/a37-wa-stub.pid 2>/dev/null) 2>/dev/null; rm -f /tmp/a37-wa-store.json; setsid nohup php -S 127.0.0.1:18099 /tmp/a37-wa-stub.php >/tmp/a37-wa-stub.log 2>&1 < /dev/null & echo $! > /tmp/a37-wa-stub.pid; sleep 1; curl -s -X POST -H "Content-Type: application/json" -d "{\"phone\":\"6280000000000\",\"message\":\"ping\",\"dedupe_key\":\"a37-ping\"}" "http://127.0.0.1:18099/send/message?mode=success"; echo'
# fake MT
dexec sh -c 'kill $(cat /tmp/a37fake.pid 2>/dev/null) 2>/dev/null; rm -rf /tmp/a37fake; mkdir -p /tmp/a37fake; printf "%s" "{\"secrets\":{\"999999906\":{\".id\":\"*1\",\"profile\":\"ISOLIR\",\"comment\":\"\"}},\"profiles\":[\"A37-Profile\",\"ISOLIR\"]}" > /tmp/a37fake/mt-state.json; setsid nohup php /tmp/a37-fake-mt.php --dir=/tmp/a37fake --port=7128 --maxdetik=1800 >/tmp/a37fake.log 2>&1 < /dev/null & echo $! > /tmp/a37fake.pid; sleep 2; php -r "\$s=@fsockopen(\"127.0.0.1\",7128,\$e,\$es,2); echo \$s?\"FAKE-MT-UP\\n\":\"FAKE-MT-DOWN\\n\";"'

echo "=== P1 long worker + child, supervisor timeout=3 ==="
dexec rm -f /tmp/a37-long-marker /tmp/a37-long-child-marker
flock -u 8; exec 8>&-
START=$(date +%s)
flock -w 60 "$LOCK" timeout 55 docker exec -e PAYLIST_SUPERVISOR_ALLOW_TEST=1 "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout=3 --label=longtest -- /tmp/a37-long-worker.php
RC=$?; DUR=$(( $(date +%s) - START ))
echo "supervisor long rc=$RC dur=${DUR}s (harap 124, ~3-8s)"
cksh "long supervisor exit 124 timeout" "$([ $RC -eq 124 ] && echo 1 || echo 0)"
sleep 2
LEFT=$(dexec sh -c 'ps aux | grep -E "a37-long|sleep 30" | grep -v grep | wc -l')
echo "proses tersisa=$LEFT marker=$(dexec sh -c 'ls /tmp/a37-long-marker /tmp/a37-long-child-marker 2>/dev/null | wc -l')"
cksh "long tidak ada PHP/child tersisa" "$([ "$LEFT" = 0 ] && echo 1 || echo 0)"
cksh "long marker tidak tertulis" "$([ "$(dexec sh -c 'ls /tmp/a37-long-marker /tmp/a37-long-child-marker 2>/dev/null | wc -l')" = 0 ] && echo 1 || echo 0)"
flock -n "$LOCK" echo "flock bebas sesudah supervisor" && cksh "flock bebas sesudah timeout" 1 || cksh "flock bebas sesudah timeout" 0
exec 8>"$LOCK"; flock -w 60 8

echo "=== P1 WA stub SUKSES ==="
OUT=$(run_h ext-wa-prep WA1 1000000); echo "$OUT"
WAID=$(echo "$OUT" | sed -n 's/.*EXT-WA=\([0-9]*\).*/\1/p')
# lepas lock fixture agar tick manual flock seperti cron
flock -u 8; exec 8>&-
sup 50 wa-success -e PAYLIST_WA_GATEWAY_URL="http://127.0.0.1:18099/send/message?mode=success"
echo "tick wa-success rc=$?"
exec 8>"$LOCK"; flock -w 60 8
run_h ext-check "$WAID" sent
SENDS=$(dexec sh -c 'cat /tmp/a37-wa-store.json')
echo "wa-store: $SENDS"

echo "=== P1 WA respons TIDAK PASTI (stub terima, respons > timeout klien) ==="
OUT=$(run_h ext-wa-prep WA2 1010000); echo "$OUT"
WAID2=$(echo "$OUT" | sed -n 's/.*EXT-WA=\([0-9]*\).*/\1/p')
flock -u 8; exec 8>&-
sup 50 wa-uncertain -e PAYLIST_WA_GATEWAY_URL="http://127.0.0.1:18099/send/message?mode=uncertain"
echo "tick wa-uncertain-1 rc=$? (curl timeout 10 dtk, supervisor 50)"
exec 8>"$LOCK"; flock -w 60 8
run_h ext-check "$WAID2" pending
run_h clear-backoff "$WAID2"
flock -u 8; exec 8>&-
sup 50 wa-uncertain-retry -e PAYLIST_WA_GATEWAY_URL="http://127.0.0.1:18099/send/message?mode=uncertain"
echo "tick wa-uncertain-retry rc=$?"
exec 8>"$LOCK"; flock -w 60 8
run_h ext-check "$WAID2" sent
echo "wa-store: $(dexec sh -c 'cat /tmp/a37-wa-store.json')"
REPORTS=$(dexec php -r 'require "/var/www/html/db_config.php"; $r=$conn->query("SELECT COUNT(*) n FROM report WHERE target='\''6280000000000'\'' AND status='\''sent'\''"); echo $r->fetch_assoc()["n"];')
echo "report sent fixture=$REPORTS (harap 2: WA1+WA2, tanpa duplikat uncertain)"
cksh "wa uncertain report tepat 2 tanpa duplikat" "$([ "$REPORTS" = 2 ] && echo 1 || echo 0)"

echo "=== P1 MikroTik fake SUKSES ==="
OUT=$(run_h ext-mt-prep MT1 1020000); echo "$OUT"
MTID=$(echo "$OUT" | sed -n 's/.*EXT-MT=\([0-9]*\).*/\1/p')
flock -u 8; exec 8>&-
flock -w 60 "$LOCK" timeout 55 docker exec "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout=50 --label=mt-success -- effect_worker.php --mt=2 --wa=0 --email=0
echo "tick mt-success rc=$?"
exec 8>"$LOCK"; flock -w 60 8
run_h ext-check "$MTID" sent
echo "fake state: $(dexec cat /tmp/a37fake/mt-state.json)"
cksh "mt profil berubah ke A37-Profile" "$(dexec grep -q 'A37-Profile' /tmp/a37fake/mt-state.json && echo 1 || echo 0)"

echo "=== P1 MikroTik lambat: supervisor timeout=3 di tengah print ==="
dexec sh -c 'printf "%s" "{\"secrets\":{\"999999906\":{\".id\":\"*1\",\"profile\":\"ISOLIR\",\"comment\":\"\"}},\"profiles\":[\"A37-Profile\",\"ISOLIR\"]}" > /tmp/a37fake/mt-state.json; echo 8 > /tmp/a37fake/mt-delay-print; : > /tmp/a37fake/mt-log.jsonl'
OUT=$(run_h ext-mt-prep MT2 1030000); echo "$OUT"
MTID2=$(echo "$OUT" | sed -n 's/.*EXT-MT=\([0-9]*\).*/\1/p')
PROV2=$(echo "$OUT" | sed -n 's/.*EXT-PROV=\([0-9]*\).*/\1/p')
flock -u 8; exec 8>&-
START=$(date +%s)
flock -w 60 "$LOCK" timeout 55 docker exec "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout=3 --label=mt-slow -- effect_worker.php --mt=2 --wa=0 --email=0
RC=$?; echo "supervisor mt-slow rc=$RC dur=$(( $(date +%s)-START ))s (harap 124)"
cksh "mt-slow supervisor timeout 124" "$([ $RC -eq 124 ] && echo 1 || echo 0)"
LEFT=$(dexec sh -c 'ps aux | grep effect_worker | grep -v grep | wc -l')
cksh "mt-slow tidak ada PHP worker tersisa" "$([ "$LEFT" = 0 ] && echo 1 || echo 0)"
echo "menunggu 10 dtk: pastikan tidak ada tulis router sesudah flock lepas..."
sleep 10
echo "fake state sesudah tunggu: $(dexec cat /tmp/a37fake/mt-state.json)"
echo "fake log: $(dexec cat /tmp/a37fake/mt-log.jsonl)"
cksh "mt-slow profil TIDAK berubah sesudah flock lepas" "$(dexec grep -q '"profile":"ISOLIR"' /tmp/a37fake/mt-state.json && echo 1 || echo 0)"
dexec rm -f /tmp/a37fake/mt-delay-print
echo "=== sesudah timeout: watchdog + deploy idempotent + requeue ==="
flock -w 60 "$LOCK" timeout 55 docker exec "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout=50 --label=watchdog -- mikrotik_watchdog.php
echo "watchdog rc=$? (2=anomali heartbeat/stuck dapat diterima, dicatat)"
bash deploy-a37-wg.sh > /tmp/a37-deploy-idem.log 2>&1; echo "deploy idempotent rc=$?"; tail -n 3 /tmp/a37-deploy-idem.log
exec 8>"$LOCK"; flock -w 60 8
# klaim sending MT2 basi -> tuakan + watchdog reap -> tick sukses
dexec php -r 'require "/var/www/html/db_config.php"; $conn->query("UPDATE paylist_effect_outbox SET claimed_at=(NOW()-INTERVAL 200 SECOND) WHERE id='"$MTID2"'"); echo "klaim MT2 dituakan 200 dtk\n";'
flock -u 8; exec 8>&-
flock -w 60 "$LOCK" timeout 55 docker exec "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout=50 --label=watchdog -- mikrotik_watchdog.php
echo "watchdog reap rc=$?"
flock -w 60 "$LOCK" timeout 55 docker exec "$CTR" php /var/www/html/paylist/worker_supervisor.php --timeout=50 --label=mt-retry -- effect_worker.php --mt=2 --wa=0 --email=0
echo "tick mt-retry rc=$?"
exec 8>"$LOCK"; flock -w 60 8
run_h ext-check "$MTID2" sent
echo "fake state akhir: $(dexec cat /tmp/a37fake/mt-state.json)"
cksh "mt-retry profil A37-Profile sesudah reap" "$(dexec grep -q 'A37-Profile' /tmp/a37fake/mt-state.json && echo 1 || echo 0)"
# requeue: prov failed buatan -> requeue CLI di bawah lock
dexec php -r 'require "/var/www/html/db_config.php"; $conn->query("UPDATE paylist_mikrotik_provisioning SET status='\''failed'\'' WHERE id='"$PROV2"'"); $conn->query("UPDATE paylist_effect_outbox SET status='\''failed'\'' WHERE id='"$MTID2"'"); echo "prov+outbox dibuat failed untuk uji requeue\n";'
flock -u 8; exec 8>&-
echo "requeue di bawah lock:"
flock -w 60 "$LOCK" docker exec "$CTR" php /var/www/html/paylist/mikrotik_requeue.php --outbox="$MTID2" --actor=a37 --reason="uji-a37-sesudah-timeout" || true
exec 8>"$LOCK"; flock -w 60 8
run_h ext-check "$MTID2" pending
run_h cleanup
dexec php /tmp/a37-kill-stubs.php
dexec sh -c 'rm -rf /tmp/a37fake /tmp/a37-wa-store.json* /tmp/a37-long-marker /tmp/a37-long-child-marker; echo stub-dibersihkan'
flock -u 8; exec 8>&-
[ $FAILED -eq 0 ] && echo "DRIVE-A37-P1: SEMUA LULUS" || echo "DRIVE-A37-P1: ADA YANG GAGAL"
exit $FAILED
