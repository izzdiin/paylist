#!/bin/bash
# Unit lokal audit49: helper stub tetap + identitas + immutable ID.
cd "$(dirname "$0")"
. ./paylist-run-lib.a49.sh
pass=0; fail=0
ck(){ if [ "$2" = "$3" ]; then echo "PASS $1"; pass=$((pass+1)); else echo "FAIL $1 harap=[$3] dapat=[$2]"; fail=$((fail+1)); fi }
ID=$(printf 'a%.0s' $(seq 1 64))
run_case(){ # nama envline harap_rc harap_out
  docker(){ printf 'PATH=/usr/bin\n%s\n' "$FAKE_ENV"; }
  FAKE_ENV="$2"; out=$(prl_wa_stub_env "$ID"); rc=$?
  ck "$1 rc" "$rc" "$3"; ck "$1 out" "$out" "$4"
}
run_case "url tetap persis" "PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send" 0 "http://127.0.0.1:18099/send"
run_case "absen" "PHP_VERSION=8.4" 0 ""
run_case "loopback port lain" "PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18098/send" 1 ""
run_case "loopback path lain" "PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/admin" 1 ""
run_case "gateway nyata https" "PAYLIST_WA_GATEWAY_URL=https://wawarga.netter.my.id/send" 1 ""
run_case "ip lan" "PAYLIST_WA_GATEWAY_URL=http://192.168.11.5:4660/send" 1 ""
run_case "query" "PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send?x=1" 1 ""
run_case "localhost nama" "PAYLIST_WA_GATEWAY_URL=http://localhost:18099/send" 1 ""
# nama container (bukan ID 64-hex) ditolak walau env benar
docker(){ printf 'PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send\n'; }
out=$(prl_wa_stub_env warganet-staging); rc=$?; ck "nama bukan ID ditolak rc" "$rc" "1"
out=$(prl_wa_stub_env "${ID:0:63}"); rc=$?; ck "ID 63 hex ditolak rc" "$rc" "1"
docker(){ return 1; }
out=$(prl_wa_stub_env "$ID"); rc=$?; ck "inspect gagal rc" "$rc" "1"
# identitas: penanda persis lolos, salah/hilang gagal, argumen exec = ID
docker(){ echo "EXEC-ARG:$2" >> /tmp/a49-exec-args.log; printf 'PAYLIST-WA-STUB-IDENTITY-v1'; }
rm -f /tmp/a49-exec-args.log
prl_wa_stub_identity_ok "$ID"; ck "identitas penanda persis" "$?" "0"
ck "exec memakai ID immutable" "$(cat /tmp/a49-exec-args.log)" "EXEC-ARG:$ID"
docker(){ printf 'BUKAN-STUB'; }
prl_wa_stub_identity_ok "$ID"; ck "identitas listener salah ditolak" "$?" "1"
docker(){ printf ''; }
prl_wa_stub_identity_ok "$ID"; ck "identitas stub hilang ditolak" "$?" "1"
docker(){ return 1; }
prl_wa_stub_identity_ok "$ID"; ck "identitas exec gagal ditolak" "$?" "1"
prl_wa_stub_identity_ok warganet-staging; ck "identitas nama bukan ID ditolak" "$?" "1"
echo "HASIL HELPER A49: $pass PASS, $fail FAIL"
[ $fail -eq 0 ]
