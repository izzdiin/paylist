#!/bin/bash
# Audit51: admisi normal live deV2 staging + smoke. Intent +
# singlewriter lock menahan cron selama jendela singkat ini.
# Tanpa restart daemon, tanpa produksi (hanya baca StartedAt v2New).
set -u
INTENT=/var/lock/paylist-staging-deploy-intent
LOCK=/var/lock/paylist-staging-singlewriter.lock
PASS=0; FAIL=0
ck(){ if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS $1"; else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
if [ -f "$INTENT" ]; then
  age=$(( $(date +%s) - $(stat -c %Y "$INTENT") ))
  echo "intent segar ada umur=${age}dtk isi=$(cat "$INTENT")"
  [ "$age" -lt 180 ] && { echo "LIVE-FAIL intent segar aktif, pekerjaan lain mungkin jalan; berhenti"; exit 1; }
fi
printf 'audit51-egress pid=%s %s\n' "$$" "$(date -Is)" > "$INTENT"
exec 9>"$LOCK"; flock -w 90 9 || { echo "LIVE-FAIL singlewriter lock"; rm -f "$INTENT"; exit 1; }
cleanup(){ rm -f "$INTENT"; }
trap cleanup EXIT
touch_intent(){ printf 'audit51-egress pid=%s %s\n' "$$" "$(date -Is)" > "$INTENT"; }

date -Is
DEV2_ID0=$(docker inspect deV2 --format '{{.Id}}' </dev/null)
DEV2_STARTED0=$(docker inspect deV2 --format '{{.State.StartedAt}}' </dev/null)
V2NEW_STARTED0=$(docker inspect v2New --format '{{.State.StartedAt}}' </dev/null)
PIN_SHA0=$(sha256sum /var/lib/dev2-egress/pinned-identity | cut -d' ' -f1)
GEN0=$(cat /var/lock/paylist-staging-generation 2>/dev/null || echo tidak-ada)
echo "awal deV2 id=$DEV2_ID0 started=$DEV2_STARTED0 v2New_started=$V2NEW_STARTED0 generasi=$GEN0"

touch_intent; /usr/local/sbin/dev2-staging-admission.sh; ck "admisi normal live deV2 PASS" $?
touch_intent
grep -q "^container_id=$DEV2_ID0\$" /run/dev2-egress-verified; ck "marker verified terikat ID deV2" $?
/usr/local/sbin/dev2-egress-firewall.sh check >/dev/null 2>&1; ck "firewall check persis sesudah admisi" $?
/usr/local/sbin/dev2-egress-firewall.sh deny-present >/dev/null 2>&1; [ $? -ne 0 ]; ck "deny tidak aktif sesudah admisi" $?

code_root=$(curl -s -m 5 -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/)
echo "smoke root4600 $code_root"; [ "$code_root" = "302" ]; ck "smoke root 302" $?
code_notify=$(curl -s -m 5 -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:4600/bayarQR/notify.php)
echo "smoke notify-nosecret $code_notify"; [ "$code_notify" = "401" ]; ck "smoke notify tanpa secret 401" $?

[ "$(docker inspect deV2 --format '{{.Id}}' </dev/null)" = "$DEV2_ID0" ]; ck "ID deV2 utuh" $?
[ "$(docker inspect deV2 --format '{{.State.StartedAt}}' </dev/null)" = "$DEV2_STARTED0" ]; ck "deV2 StartedAt tidak berubah (tidak di-restart)" $?
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' </dev/null)
[ "$st" = "running|false" ]; ck "deV2 running tidak ter-pause ($st)" $?
[ "$(docker inspect v2New --format '{{.State.StartedAt}}' </dev/null)" = "$V2NEW_STARTED0" ]; ck "produksi v2New StartedAt tidak berubah" $?
[ "$(sha256sum /var/lib/dev2-egress/pinned-identity | cut -d' ' -f1)" = "$PIN_SHA0" ]; ck "pin nyata tidak berubah" $?
[ "$(cat /var/lock/paylist-staging-generation 2>/dev/null || echo tidak-ada)" = "$GEN0" ]; ck "generasi fence tidak berubah ($GEN0)" $?
systemctl is-active dev2-egress-reconcile.timer docker.service
date -Is
echo "LIVE-PASS=$PASS LIVE-FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
