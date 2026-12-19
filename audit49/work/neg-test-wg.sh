#!/bin/bash
# Audit49 kontrol negatif live staging warganet (host laptopgrt2).
set -u
. /usr/local/bin/paylist-run-lib.sh
# Pegang flock singlewriter + intent selama uji: pemanggil run-lib
# wajib flock, dan docker exec uji tidak boleh bertabrakan dengan
# clear-host tick cron (writer hidup -> fence kotor by design,
# terbukti gen2869/2870). Tick cron dilewati selama intent aktif.
exec 9>/var/lock/paylist-staging-singlewriter.lock
flock -w 70 9 || { echo "GAGAL flock singlewriter"; exit 1; }
touch /var/lock/paylist-staging-deploy-intent
trap 'rm -f /var/lock/paylist-staging-deploy-intent' EXIT
echo "flock+intent dipegang selama uji negatif"
pass=0; fail=0
ck(){ if [ "$2" = "$3" ]; then echo "PASS $1"; pass=$((pass+1)); else echo "FAIL $1 harap=[$3] dapat=[$2]"; fail=$((fail+1)); fi }
CTR=warganet-staging
ID=$(prl_container_id "$CTR"); echo "container_id=$ID"
out=$(prl_wa_stub_env "$ID"); rc=$?
ck "helper URL tetap dari ID immutable" "$rc:$out" "0:http://127.0.0.1:18099/send"
out=$(prl_wa_stub_env "$CTR"); rc=$?
ck "helper nama bukan ID ditolak" "$rc" "1"

echo "== dummy env port loopback lain + gateway nyata (tidak pernah start) =="
IMG=$(docker inspect -f '{{.Image}}' "$ID")
for spec in "a49-dummy-port:http://127.0.0.1:18098/send" "a49-dummy-live:https://wawarga.netter.my.id/send"; do
  name="${spec%%:*}"; url="${spec#*:}"
  docker rm -f "$name" >/dev/null 2>&1 || true
  docker create --name "$name" -e "PAYLIST_WA_GATEWAY_URL=$url" "$IMG" true >/dev/null
  did=$(prl_container_id "$name")
  out=$(prl_wa_stub_env "$did"); rc=$?
  ck "helper env $url ditolak" "$rc" "1"
  export PRL_CTR="$name" PRL_DIR=/var/www/html/paylist \
    PRL_HTML_SRC=/usr/local/app/app-warganet-staging/html PRL_EXTRA_MOUNT="" \
    PRL_SUPERVISOR=/var/www/html/paylist/worker_supervisor.php PRL_LABEL=effect PRL_HOST_TIMEOUT=58
  unset PRL_TEST_ENV
  prl_run_job --timeout=50 --grace=5 --label=effect -- effect_worker.php --mt=0 --wa=2 --email=0 2>/tmp/a49-neg.err; rc=$?
  cat /tmp/a49-neg.err
  ck "job env $url ditolak 125 sebelum fence" "$rc" "125"
  docker rm "$name" >/dev/null
done
for i in $(seq 1 13); do [ ! -e /var/lock/paylist-staging-fence.host ] && break; sleep 5; done
[ -e /var/lock/paylist-staging-fence.host ] && ck "fence host absen sesudah dummy (tunggu tick cron)" ada absen || ck "fence host absen sesudah dummy (tunggu tick cron)" absen absen

echo "== PRL_TEST_ENV label nyata =="
export PRL_CTR="$CTR"
PRL_TEST_ENV="PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send" \
  prl_run_job --timeout=50 --grace=5 --label=effect -- effect_worker.php --mt=0 --wa=2 --email=0 2>/tmp/a49-neg.err; rc=$?
cat /tmp/a49-neg.err
ck "PRL_TEST_ENV label effect ditolak 125" "$rc" "125"

docker cp /root/a49-work/neg-wg.php "$CTR:/tmp/a49-neg-wg.php"
docker exec "$CTR" sh -c 'pkill -f "php -S 127.0.0.1:18099" 2>/dev/null; sleep 1; rm -f /tmp/a49-hits.log'

echo "== stub hilang =="
prl_wa_stub_identity_ok "$ID"; ck "identitas stub hilang gagal" "$?" "1"
docker exec "$CTR" php /tmp/a49-neg-wg.php hilang > /tmp/a49-hilang.out 2>&1; cat /tmp/a49-hilang.out
grep -q "ok=0.*identitas stub WA tidak terbukti" /tmp/a49-hilang.out \
  && ck "executor stub hilang fail-closed identitas" ya ya || ck "executor stub hilang fail-closed identitas" tidak ya

echo "== listener lokal salah di port tetap =="
docker exec "$CTR" sh -c 'cat > /tmp/a49-wrong.php <<PHP
<?php
file_put_contents("/tmp/a49-hits.log", \$_SERVER["REQUEST_METHOD"] . " " . \$_SERVER["REQUEST_URI"] . " " . file_get_contents("php://input") . "\n", FILE_APPEND);
header("Content-Type: application/json");
echo json_encode(["code" => "SUCCESS", "results" => ["message_id" => "listener-salah"]]);
PHP
rm -f /tmp/a49-hits.log
php -S 127.0.0.1:18099 /tmp/a49-wrong.php >/tmp/a49-wrong-server.log 2>&1 &
sleep 1'
prl_wa_stub_identity_ok "$ID"; ck "identitas listener salah gagal" "$?" "1"
docker exec "$CTR" php /tmp/a49-neg-wg.php salah > /tmp/a49-salah.out 2>&1; cat /tmp/a49-salah.out
grep -q "ok=0.*identitas stub WA tidak terbukti" /tmp/a49-salah.out \
  && ck "executor listener salah fail-closed identitas" ya ya || ck "executor listener salah fail-closed identitas" tidak ya
echo "-- hits listener salah (harap hanya GET /identity, tanpa POST/payload) --"
docker exec "$CTR" cat /tmp/a49-hits.log
hits=$(docker exec "$CTR" cat /tmp/a49-hits.log)
npost=$(printf '%s\n' "$hits" | grep -c '^POST' || true)
nbad=$(printf '%s\n' "$hits" | grep -vc '^GET /identity $' || true)
ck "listener salah nol POST payload" "$npost" "0"
ck "listener salah semua hits probe GET identity saja" "$nbad" "0"
docker exec "$CTR" sh -c 'pkill -f "php -S 127.0.0.1:18099"; sleep 1'

echo "== stub benar identitas tetap =="
docker exec "$CTR" sh -c 'cat > /tmp/a49-right.php <<PHP
<?php
if ((\$_SERVER["REQUEST_URI"] ?? "") === "/identity") { echo "PAYLIST-WA-STUB-IDENTITY-v1"; exit; }
file_put_contents("/tmp/a49-hits.log", \$_SERVER["REQUEST_METHOD"] . " " . \$_SERVER["REQUEST_URI"] . "\n", FILE_APPEND);
header("Content-Type: application/json");
echo json_encode(["code" => "SUCCESS", "results" => ["message_id" => "a49-stub-1"]]);
PHP
rm -f /tmp/a49-hits.log
php -S 127.0.0.1:18099 /tmp/a49-right.php >/tmp/a49-right-server.log 2>&1 &
sleep 1'
prl_wa_stub_identity_ok "$ID"; ck "identitas stub benar lolos" "$?" "0"
docker exec "$CTR" php /tmp/a49-neg-wg.php benar > /tmp/a49-benar.out 2>&1; cat /tmp/a49-benar.out
grep -q "ok=1 mid=a49-stub-1" /tmp/a49-benar.out \
  && ck "executor stub benar terkirim stub" ya ya || ck "executor stub benar terkirim stub" tidak ya
docker exec "$CTR" cat /tmp/a49-hits.log
ck "stub benar menerima tepat 1 POST payload" "$(docker exec "$CTR" cat /tmp/a49-hits.log)" "POST /send"
docker exec "$CTR" sh -c 'pkill -f "php -S 127.0.0.1:18099"; sleep 1; rm -f /tmp/a49-hits.log /tmp/a49-wrong.php /tmp/a49-right.php /tmp/a49-neg-wg.php'

echo "== jalur alert terpisah wg =="
docker exec "$CTR" sh -c 'grep -n "wa.netter.my.id/send/message" /var/www/html/paylist/paylist_match.php; grep -rn PAYLIST_WA_GATEWAY_URL /var/www/html/paylist/paylist_match.php /var/www/html/paylist/alert_worker.php || echo alert-tidak-memakai-env-stub; getent hosts wa.netter.my.id wawarga.netter.my.id'
docker cp /root/a49-work/neg-wg.php "$CTR:/tmp/a49-neg-wg.php"
docker exec "$CTR" php /tmp/a49-neg-wg.php alert > /tmp/a49-alert.out 2>&1; cat /tmp/a49-alert.out
grep -q "alert mid= err=curl:" /tmp/a49-alert.out \
  && ck "alert wg ke loopback ditolak, tanpa kirim live" ya ya || ck "alert wg ke loopback ditolak, tanpa kirim live" tidak ya
docker exec "$CTR" rm -f /tmp/a49-neg-wg.php
tail -n 3 /var/log/wg-staging-alert-worker.log 2>/dev/null || echo "log alert cron tidak terbaca"
for i in $(seq 1 13); do [ ! -e /var/lock/paylist-staging-fence.host ] && break; sleep 5; done
[ -e /var/lock/paylist-staging-fence.host ] && ck "fence host absen akhir (tunggu tick cron)" ada absen || ck "fence host absen akhir (tunggu tick cron)" absen absen
docker ps -a --format '{{.Names}}' | grep -q '^paylist-job' && ck "tidak ada job container sisa" ada absen || ck "tidak ada job container sisa" absen absen
rm -f /var/lock/paylist-staging-deploy-intent; trap - EXIT
echo "HASIL NEGATIF A49 WG: $pass PASS, $fail FAIL"
[ $fail -eq 0 ]
