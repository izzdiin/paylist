#!/bin/bash
set -u
. /usr/local/bin/paylist-run-lib.sh
pass=0; fail=0
ck(){ if [ "$2" = "$3" ]; then echo "PASS $1"; pass=$((pass+1)); else echo "FAIL $1 harap=[$3] dapat=[$2]"; fail=$((fail+1)); fi }
echo "== helper container nyata =="
out=$(prl_wa_stub_env warganet-staging); rc=$?; echo "url=$out rc=$rc"
ck "helper loopback" "$rc:$out" "0:http://127.0.0.1:18099/send"
echo "== PRL_TEST_ENV label nyata (harap 125 sebelum fence) =="
export PRL_CTR=warganet-staging PRL_DIR=/var/www/html/paylist PRL_HTML_SRC=/usr/local/app/app-warganet-staging/html
export PRL_EXTRA_MOUNT="" PRL_SUPERVISOR=/var/www/html/paylist/worker_supervisor.php PRL_LABEL=effect PRL_HOST_TIMEOUT=58
PRL_TEST_ENV="PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send" prl_run_job --timeout=50 --grace=5 --label=effect -- effect_worker.php --mt=0 --wa=2 --email=0; rc=$?
echo "rc=$rc"; ck "PRL_TEST_ENV label effect ditolak" "$rc" "125"
unset PRL_TEST_ENV
[ -e /var/lock/paylist-staging-fence.host ] && ck "fence host absen sesudah tolak" "ada" "absen" || ck "fence host absen sesudah tolak" "absen" "absen"
echo "== dummy container env gateway nyata (tidak pernah start) =="
docker rm -f a47-dummy-badenv >/dev/null 2>&1 || true
IMG=$(docker inspect -f '{{.Image}}' warganet-staging)
docker create --name a47-dummy-badenv -e PAYLIST_WA_GATEWAY_URL=https://wawarga.netter.my.id/send "$IMG" true >/dev/null
out=$(prl_wa_stub_env a47-dummy-badenv); rc=$?; echo "helper dummy rc=$rc out=[$out]"
ck "helper env nyata ditolak" "$rc" "1"
export PRL_CTR=a47-dummy-badenv
prl_run_job --timeout=50 --grace=5 --label=effect -- effect_worker.php --mt=0 --wa=2 --email=0; rc=$?
echo "rc=$rc"; ck "job env nyata ditolak sebelum fence" "$rc" "125"
docker rm a47-dummy-badenv >/dev/null && echo "dummy dihapus"
[ -e /var/lock/paylist-staging-fence.host ] && ck "fence host absen akhir" "ada" "absen" || ck "fence host absen akhir" "absen" "absen"
docker ps -a --format '{{.Names}}' | grep -q '^paylist-job' && ck "tidak ada job container" "ada" "absen" || ck "tidak ada job container" "absen" "absen"
echo "HASIL NEGATIF A47: $pass PASS, $fail FAIL"
[ $fail -eq 0 ]
