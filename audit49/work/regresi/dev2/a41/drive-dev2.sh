#!/bin/bash
# Drive Audit41 deV2 staging di HOST stbjkt.
set -u
cd "$(dirname "$0")"
chmod -R a+rX patched-dev2 2>/dev/null; chmod 644 *.php *.sh *.txt 2>/dev/null
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
touch "$INTENT"
exec 8>"$LOCK"; flock -w 180 8 || { echo LOCK-BUSY; rm -f "$INTENT"; exit 3; }
for i in $(seq 1 30); do
  if [ ! -f /var/lock/paylist-staging-fence.host ] && docker exec deV2 php /var/www/html/bayarQR/paylist_fence.php status >/dev/null 2>&1; then break; fi
  sleep 2
done
docker cp harness-dev2.php deV2:/tmp/a41-harness-dev2.php
docker cp runner-dev2.php deV2:/tmp/a41-runner-dev2.php
docker cp match-one.php deV2:/tmp/a41-match-one.php
docker cp apply-one.php deV2:/tmp/a41-apply-one.php
docker cp wa-stub.php deV2:/tmp/a41-wa-stub.php
docker cp migrate-a41.php deV2:/tmp/a41-migrate.php
docker exec deV2 chmod 644 /tmp/a41-harness-dev2.php /tmp/a41-runner-dev2.php /tmp/a41-match-one.php /tmp/a41-apply-one.php /tmp/a41-wa-stub.php /tmp/a41-migrate.php
for f in /tmp/a41-harness-dev2.php /tmp/a41-runner-dev2.php /tmp/a41-match-one.php /tmp/a41-apply-one.php /tmp/a41-wa-stub.php /tmp/a41-migrate.php; do
  docker exec -u www-data deV2 php -l "$f" || exit 1
done
FAIL=0
run(){ echo "=== $* ==="; docker exec deV2 php /tmp/a41-harness-dev2.php "$@"; rc=$?; echo "rc=$rc"; [ $rc -ne 0 ] && FAIL=1; }
run state
HASH=$(docker exec deV2 php /tmp/a41-harness-dev2.php state | sed -n 's/.*nonfixtureClaims=\([^ ]*\).*/\1/p')
echo "nonfixture hash awal=$HASH"
run setup
run legacy
run manual
run p1
echo "=== HTTP negatif ==="
for spec in "GET /finance/in.php 405" "GET /cust/in.php 410"; do
  set -- $spec; code=$(curl -s -o /tmp/a41-http.out -w '%{http_code}' --max-time 10 "http://127.0.0.1:4600$2"); echo "$1 $2 => $code (harap $3) $(head -c 160 /tmp/a41-http.out)"
  [ "$code" = "$3" ] || FAIL=1
done
code=$(curl -s -o /tmp/a41-http.out -w '%{http_code}' --max-time 10 -X POST -d 'id=999999790&override=1' "http://127.0.0.1:4600/finance/in.php")
echo "POST /finance/in.php tanpa sesi => $code (harap 401) $(head -c 160 /tmp/a41-http.out)"
[ "$code" = "401" ] || FAIL=1
echo "=== grep CURDATE/override/fallback WA jalur paylist ==="
docker exec deV2 grep -n "CURDATE()" /var/www/html/finance/in.php /var/www/html/bayarQR/qris_match.php /var/www/html/bayarQR/qris_apply.php | grep -vE ":[0-9]+:\s*//" | grep -v "bukan CURDATE" && { echo CURDATE-DITEMUKAN; FAIL=1; } || echo "tidak ada CURDATE() eksekusi di jalur manual/matcher/apply"
docker exec deV2 grep -nE "\\\$_POST\[.(override|force|force_manual|bypass_409).\]|\\\$_GET\[.(override|force).\]|\\\$_REQUEST\[.(override|force).\]" /var/www/html/finance/in.php /var/www/html/bayarQR/qris_match.php && { echo OVERRIDE-DIBACA; FAIL=1; } || echo "tidak ada pembacaan override/force dari klien"
docker exec deV2 grep -n "wa.netter.my.id" /var/www/html/bayarQR/effect_outbox.php /var/www/html/bayarQR/qris_match.php && { echo FALLBACK-WA-LIVE; FAIL=1; } || echo "tidak ada fallback gateway WA live di effect_outbox/qris_match"
run cleanup "$HASH"
run state
docker exec deV2 rm -f /tmp/a41-harness-dev2.php /tmp/a41-runner-dev2.php /tmp/a41-match-one.php /tmp/a41-apply-one.php /tmp/a41-wa-stub.php
flock -u 8; exec 8>&-
rm -f "$INTENT"
echo "DRIVE-DEV2-SELESAI fail=$FAIL"
exit $FAIL
