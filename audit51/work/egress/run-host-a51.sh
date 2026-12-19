#!/bin/bash
# Audit51: harness fixture sintetis di host stbjkt melawan skrip
# egress TERPASANG. Stub docker/firewall + pin/marker/lock tmp:
# container/firewall/pin nyata tidak disentuh. Tanpa restart daemon.
set -u
INC=/root/audit51-egress-incoming
echo "== state nyata sebelum harness =="
date -Is
if [ -f /var/lock/paylist-staging-deploy-intent ]; then
  age=$(( $(date +%s) - $(stat -c %Y /var/lock/paylist-staging-deploy-intent) ))
  echo "intent ada umur=${age}dtk isi=$(cat /var/lock/paylist-staging-deploy-intent)"
else echo "intent tidak-ada"; fi
echo "generation=$(cat /var/lock/paylist-staging-generation 2>/dev/null || echo tidak-ada)"
docker inspect deV2 --format 'deV2 id={{.Id}} status={{.State.Status}} paused={{.State.Paused}} started={{.State.StartedAt}}' </dev/null
docker inspect v2New --format 'v2New id={{.Id}} status={{.State.Status}} started={{.State.StartedAt}}' </dev/null
sha256sum /usr/local/sbin/dev2-egress-common.sh /usr/local/sbin/dev2-staging-admission.sh /var/lib/dev2-egress/pinned-identity "$INC/harness-a51.py"
DEV2_STARTED0=$(docker inspect deV2 --format '{{.State.StartedAt}}' </dev/null)
V2NEW_STARTED0=$(docker inspect v2New --format '{{.State.StartedAt}}' </dev/null)
PIN_SHA0=$(sha256sum /var/lib/dev2-egress/pinned-identity | cut -d' ' -f1)
GEN0=$(cat /var/lock/paylist-staging-generation 2>/dev/null || echo tidak-ada)

echo "== harness fixture sintetis (skrip terpasang, stub) =="
python3 "$INC/harness-a51.py"
HARNESS_RC=$?
echo "harness rc=$HARNESS_RC"

echo "== state nyata sesudah harness =="
date -Is
docker inspect deV2 --format 'deV2 id={{.Id}} status={{.State.Status}} paused={{.State.Paused}} started={{.State.StartedAt}}' </dev/null
docker inspect v2New --format 'v2New id={{.Id}} status={{.State.Status}} started={{.State.StartedAt}}' </dev/null
[ "$(docker inspect deV2 --format '{{.State.StartedAt}}' </dev/null)" = "$DEV2_STARTED0" ] \
  && echo "PASS deV2 StartedAt tidak berubah selama harness" \
  || echo "FAIL deV2 StartedAt berubah selama harness"
[ "$(docker inspect v2New --format '{{.State.StartedAt}}' </dev/null)" = "$V2NEW_STARTED0" ] \
  && echo "PASS produksi v2New StartedAt tidak berubah" \
  || echo "FAIL produksi v2New StartedAt berubah"
[ "$(sha256sum /var/lib/dev2-egress/pinned-identity | cut -d' ' -f1)" = "$PIN_SHA0" ] \
  && echo "PASS pin nyata tidak berubah" || echo "FAIL pin nyata berubah"
[ "$(cat /var/lock/paylist-staging-generation 2>/dev/null || echo tidak-ada)" = "$GEN0" ] \
  && echo "PASS generasi fence tidak berubah ($GEN0)" || echo "FAIL generasi fence berubah"
/usr/local/sbin/dev2-egress-firewall.sh check >/dev/null 2>&1 \
  && echo "PASS firewall check nyata OK" || echo "FAIL firewall check nyata"
/usr/local/sbin/dev2-egress-firewall.sh deny-present >/dev/null 2>&1 \
  && echo "FAIL deny nyata aktif tak terduga" || echo "PASS deny nyata tidak aktif"
exit "$HARNESS_RC"
