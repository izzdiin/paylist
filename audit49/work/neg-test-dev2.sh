#!/bin/bash
# Audit49 kontrol negatif live staging deV2 (host stbjkt).
set -u
. /usr/local/bin/paylist-run-lib.sh
exec 9>/var/lock/paylist-staging-singlewriter.lock
flock -w 70 9 || { echo "GAGAL flock singlewriter"; exit 1; }
touch /var/lock/paylist-staging-deploy-intent
trap 'rm -f /var/lock/paylist-staging-deploy-intent' EXIT
echo "flock+intent dipegang selama uji negatif"
pass=0; fail=0
ck(){ if [ "$2" = "$3" ]; then echo "PASS $1"; pass=$((pass+1)); else echo "FAIL $1 harap=[$3] dapat=[$2]"; fail=$((fail+1)); fi }
CTR=deV2
ID=$(prl_container_id "$CTR"); echo "container_id=$ID"
out=$(prl_wa_stub_env "$ID"); rc=$?
ck "helper env absen deV2 kosong (fail-closed worker)" "$rc:[$out]" "0:[]"
out=$(prl_wa_stub_env "$CTR"); rc=$?
ck "helper nama bukan ID ditolak" "$rc" "1"
IMG=$(docker inspect -f '{{.Image}}' "$ID")
for spec in "a49-dummy-port:http://127.0.0.1:18098/send" "a49-dummy-live:https://wa.netter.my.id/send"; do
  name="${spec%%:*}"; url="${spec#*:}"
  docker rm -f "$name" >/dev/null 2>&1 || true
  docker create --name "$name" -e "PAYLIST_WA_GATEWAY_URL=$url" "$IMG" true >/dev/null
  did=$(prl_container_id "$name")
  out=$(prl_wa_stub_env "$did"); rc=$?
  ck "helper env $url ditolak" "$rc" "1"
  docker rm "$name" >/dev/null
done
docker cp /root/a49-work/neg-dev2.php "$CTR:/tmp/a49-neg-dev2.php"
docker exec "$CTR" sh -c 'pkill -f "php -S 127.0.0.1:18099" 2>/dev/null; sleep 1; rm -f /tmp/a49-hits.log'
echo "== stub hilang (alert) =="
docker exec "$CTR" php /tmp/a49-neg-dev2.php hilang; ck "php hilang rc" "$?" "0"
echo "== listener lokal salah (alert) =="
docker exec "$CTR" sh -c 'cat > /tmp/a49-wrong.php <<PHP
<?php
file_put_contents("/tmp/a49-hits.log", \$_SERVER["REQUEST_METHOD"] . " " . \$_SERVER["REQUEST_URI"] . " " . file_get_contents("php://input") . "\n", FILE_APPEND);
header("Content-Type: application/json");
echo json_encode(["results" => ["message_id" => "listener-salah"]]);
PHP
rm -f /tmp/a49-hits.log
php -S 127.0.0.1:18099 /tmp/a49-wrong.php >/tmp/a49-wrong-server.log 2>&1 &
sleep 1'
docker exec "$CTR" php /tmp/a49-neg-dev2.php salah; ck "php salah rc" "$?" "0"
echo "-- hits listener salah --"; docker exec "$CTR" cat /tmp/a49-hits.log
hits=$(docker exec "$CTR" cat /tmp/a49-hits.log)
ck "listener salah nol POST payload alert" "$(printf '%s\n' "$hits" | grep -c '^POST' || true)" "0"
ck "listener salah semua hits probe GET identity" "$(printf '%s\n' "$hits" | grep -vc '^GET /identity $' || true)" "0"
docker exec "$CTR" sh -c 'pkill -f "php -S 127.0.0.1:18099"; sleep 1'
echo "== stub benar (alert) =="
docker exec "$CTR" sh -c 'cat > /tmp/a49-right.php <<PHP
<?php
if ((\$_SERVER["REQUEST_URI"] ?? "") === "/identity") { echo "PAYLIST-WA-STUB-IDENTITY-v1"; exit; }
file_put_contents("/tmp/a49-hits.log", \$_SERVER["REQUEST_METHOD"] . " " . \$_SERVER["REQUEST_URI"] . "\n", FILE_APPEND);
header("Content-Type: application/json");
echo json_encode(["results" => ["message_id" => "a49-alert-stub-1"]]);
PHP
rm -f /tmp/a49-hits.log
php -S 127.0.0.1:18099 /tmp/a49-right.php >/tmp/a49-right-server.log 2>&1 &
sleep 1'
prl_wa_stub_identity_ok "$ID"; ck "identitas stub benar lolos (run-lib)" "$?" "0"
docker exec "$CTR" php /tmp/a49-neg-dev2.php benar; ck "php benar rc" "$?" "0"
docker exec "$CTR" cat /tmp/a49-hits.log
ck "stub benar tepat 1 POST alert" "$(docker exec "$CTR" cat /tmp/a49-hits.log)" "POST /send/message"
docker exec "$CTR" sh -c 'pkill -f "php -S 127.0.0.1:18099"; sleep 1; rm -f /tmp/a49-hits.log /tmp/a49-wrong.php /tmp/a49-right.php /tmp/a49-neg-dev2.php'
echo "== alert deV2 env/container =="
docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$ID" | grep -iE 'PAYLIST_WA|NOTIF2_WA' || echo "env WA stub container deV2 absen (alert/effect fail-closed tanpa env harness)"
docker inspect -f '{{json .HostConfig.ExtraHosts}}' "$ID"
[ -e /var/lock/paylist-staging-fence.host ] && ck "fence host absen akhir" ada absen || ck "fence host absen akhir" absen absen
rm -f /var/lock/paylist-staging-deploy-intent; trap - EXIT
echo "HASIL NEGATIF A49 DEV2-SHELL: $pass PASS, $fail FAIL"
[ $fail -eq 0 ]
