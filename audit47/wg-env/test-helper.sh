#!/bin/bash
. /tmp/a47/paylist-run-lib.patched.sh
pass=0; fail=0
ck(){ if [ "$2" = "$3" ]; then echo "PASS $1"; pass=$((pass+1)); else echo "FAIL $1 harap=[$3] dapat=[$2]"; fail=$((fail+1)); fi }
run_case(){ # $1=nama $2=envline $3=harap_rc $4=harap_out
  docker(){ printf 'PATH=/usr/bin\n%s\n' "$FAKE_ENV"; }
  FAKE_ENV="$2"; out=$(prl_wa_stub_env fake-ctr); rc=$?
  ck "$1 rc" "$rc" "$3"; ck "$1 out" "$out" "$4"
}
run_case "loopback stub" "PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send" 0 "http://127.0.0.1:18099/send"
run_case "absen" "PHP_VERSION=8.4" 0 ""
run_case "gateway nyata https" "PAYLIST_WA_GATEWAY_URL=https://wawarga.netter.my.id/send" 1 ""
run_case "ip lan" "PAYLIST_WA_GATEWAY_URL=http://192.168.11.5:4660/send" 1 ""
run_case "loopback path lain" "PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/admin" 1 ""
run_case "userinfo/query" "PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send?x=1" 1 ""
run_case "localhost nama" "PAYLIST_WA_GATEWAY_URL=http://localhost:18099/send" 1 ""
docker(){ return 1; }
out=$(prl_wa_stub_env fake-ctr); rc=$?; ck "inspect gagal rc" "$rc" "1"
echo "HASIL HELPER: $pass PASS, $fail FAIL"
[ $fail -eq 0 ]
