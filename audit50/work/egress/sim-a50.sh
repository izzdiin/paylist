#!/bin/bash
# Simulasi negatif Audit50 egress deV2 TANPA restart daemon Docker.
# Intent+singlewriter lock menahan cron; sink sintetis saja,
# tanpa kirim live. Fence paylist kotor pra-ada tidak dibersihkan.
set -u
INC=/root/audit50-egress-incoming
INTENT=/var/lock/paylist-staging-deploy-intent
LOCK=/var/lock/paylist-staging-singlewriter.lock
PASS=0; FAIL=0
ck(){ if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS $1"; else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
touch_intent(){ printf 'sim-audit50 pid=%s %s\n' "$$" "$(date -Is)" > "$INTENT"; }
if [ -f "$INTENT" ]; then
  age=$(( $(date +%s) - $(stat -c %Y "$INTENT") ))
  [ "$age" -lt 180 ] && { echo "SIM-FAIL intent segar aktif umur ${age}dtk"; exit 1; }
fi
touch_intent
exec 9>"$LOCK"; flock -w 90 9 || { echo "SIM-FAIL lock"; rm -f "$INTENT"; exit 1; }
systemctl stop dev2-egress-reconcile.timer 2>/dev/null || true
RENAMED=0
cleanup(){
  touch_intent
  # Pulihkan nama/container asli bila sim berhenti di tengah.
  if [ "$RENAMED" = "1" ]; then
    docker rm -f deV2 >/dev/null 2>&1 || true
    docker rename deV2-a50-orig deV2 >/dev/null 2>&1 || true
    RENAMED=0
  fi
  /usr/local/sbin/dev2-egress-reconcile.sh >/dev/null 2>&1 || true
  /usr/local/sbin/dev2-staging-admission.sh >/dev/null 2>&1 || true
  systemctl start dev2-egress-reconcile.timer 2>/dev/null || true
  rm -f "$INTENT"
}
trap cleanup EXIT
state_now(){ docker cp "$INC/state-probe.php" deV2:/tmp/a50-state-probe.php >/dev/null 2>&1; docker exec deV2 php /tmp/a50-state-probe.php </dev/null; }
DEV2_ID0=$(docker inspect deV2 --format '{{.Id}}' </dev/null)
STARTED0=$(docker inspect deV2 --format '{{.State.StartedAt}}' </dev/null)
V2NEW_STARTED0=$(docker inspect v2New --format '{{.State.StartedAt}}' </dev/null)
GEN0=$(cat /var/lock/paylist-staging-generation 2>/dev/null || echo tidak-ada)
echo "deV2 id=$DEV2_ID0 started=$STARTED0 generasi=$GEN0"
STATE0=$(state_now); echo "STATE0 $STATE0"
[ "$(echo "$STATE0" | grep -o '"match_status":"logged"' | wc -l)" -eq 3 ]
ck "log 918/919/920 logged 3/3 awal" $?
probe_sink(){ docker exec deV2 php -r '$s=@fsockopen("172.20.0.250",443,$e,$m,2); echo $s?"sink-terhubung\n":"sink-ditolak errno=$e\n"; if($s)fclose($s); exit($s?0:1);' </dev/null; }
probe_neg(){
  docker exec deV2 php -r '
$neg=[["1.1.1.1",443],["192.168.11.1",7128],["192.168.11.5",4660],["172.20.0.2",80],["172.20.0.1",3400]];
foreach($neg as [$h,$p]){ $s=@fsockopen($h,$p,$e,$m,2); printf("probe %s:%d %s errno=%d\n",$h,$p,$s?"TERHUBUNG":"ditolak",$e); if($s)fclose($s); }
$s=@fsockopen("[2606:4700:4700::1111]",443,$e,$m,2); printf("probe ipv6 %s errno=%d\n",$s?"TERHUBUNG":"ditolak",$e); if($s)fclose($s);
$s=@fsockopen("172.20.0.250",443,$e,$m,2); echo "probe sink:443 ".($s?"terhubung":"GAGAL")."\n"; if($s)fclose($s);
' </dev/null
}

echo "== dasar =="
touch_intent; /usr/local/sbin/dev2-egress-verify.sh; ck "verify dasar identitas terpin" $?
grep -q "^container_id=$DEV2_ID0\$" /run/dev2-egress-verified; ck "marker verified terikat ID container" $?
touch_intent; /usr/local/sbin/dev2-egress-reconcile.sh >/dev/null; ck "reconcile dasar" $?
touch_intent; /usr/local/sbin/dev2-staging-admission.sh >/dev/null; ck "admisi dasar jalan verifikasi ulang" $?
probe_neg | tee /tmp/a50-probe-base.txt
grep -q TERHUBUNG /tmp/a50-probe-base.txt; [ $? -ne 0 ]; ck "probe negatif+IPv6 semua ditolak dasar" $?
grep -q 'sink:443 terhubung' /tmp/a50-probe-base.txt; ck "sink sintetis terhubung dasar" $?

echo "== deny independen live =="
touch_intent; docker pause deV2 >/dev/null; echo "deV2 di-pause manual untuk pasang deny"
/usr/local/sbin/dev2-egress-firewall.sh deny 172.20.0.4; ck "firewall deny .4" $?
/usr/local/sbin/dev2-egress-firewall.sh check-deny 172.20.0.4; ck "check-deny .4 terbukti" $?
/usr/local/sbin/dev2-egress-firewall.sh check >/tmp/a50-check-deny.log 2>&1; [ $? -ne 0 ]
ck "check normal MENOLAK selama deny aktif" $?; cat /tmp/a50-check-deny.log
/usr/local/sbin/dev2-egress-firewall.sh deny 192.168.11.5 >/tmp/a50-deny-lan.log 2>&1; [ $? -ne 0 ]
ck "deny IP LAN host ditolak firewall" $?; cat /tmp/a50-deny-lan.log
touch_intent; docker unpause deV2 >/dev/null
probe_sink; [ $? -ne 0 ]; ck "sink tertutup selama deny aktif (deV2 jalan)" $?
touch_intent; /usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile pulih dari deny (pause-ours->clear->apply->unpause->verify)" $?
probe_sink >/dev/null; ck "sink terhubung lagi sesudah reconcile" $?
[ "$(docker inspect deV2 --format '{{.State.StartedAt}}' </dev/null)" = "$STARTED0" ]
ck "StartedAt tidak berubah deny/reconcile (pause/unpause saja)" $?

echo "== lock timeout live: deny independen =="
touch_intent
flock -x /var/lock/dev2-egress-lifecycle.lock sleep 8 &
LOCKPID=$!
sleep 1
DEV2_EGRESS_ALLOW_TEST_OVERRIDES=1 DEV2_EGRESS_RECONCILE_LOCK_WAIT=2 \
  /usr/local/sbin/dev2-egress-reconcile.sh; [ $? -ne 0 ]
ck "reconcile lock timeout exit nonzero" $?
/usr/local/sbin/dev2-egress-firewall.sh check-deny 172.20.0.4 >/dev/null
ck "lock timeout membuktikan containment check-deny" $?
grep -q '^reason=lock-timeout$' /run/dev2-egress-reconcile-failed && \
grep -q "^container_id=$DEV2_ID0\$" /run/dev2-egress-reconcile-failed
ck "marker lock-timeout terikat ID" $?
probe_sink; [ $? -ne 0 ]; ck "sink tertutup sesudah lock timeout deny" $?
wait "$LOCKPID"
touch_intent; /usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile pulih sesudah lock lepas" $?

echo "== admisi konkuren live =="
touch_intent
pids=""
for n in 1 2 3; do /usr/local/sbin/dev2-staging-admission.sh >"/tmp/a50-conc-adm-$n.log" 2>&1 & pids="$pids $!"; done
conc_ok=0; for pid in $pids; do wait "$pid" || conc_ok=1; done
cat /tmp/a50-conc-adm-*.log
ck "3 admisi konkuren semua exit0 terserialisasi" "$conc_ok"
[ "$(docker inspect deV2 --format '{{.State.StartedAt}}' </dev/null)" = "$STARTED0" ]
ck "StartedAt tidak berubah admisi konkuren" $?

echo "== pause manual tidak di-unpause =="
touch_intent; docker pause deV2 >/dev/null
/usr/local/sbin/dev2-egress-reconcile.sh; [ $? -ne 0 ]; ck "reconcile menolak unpause pause manual" $?
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' </dev/null)
case "$st" in paused\|true|running\|true) ck "deV2 tetap paused sesudah reconcile ($st)" 0;; *) ck "deV2 tetap paused sesudah reconcile ($st)" 1;; esac
touch_intent; /usr/local/sbin/dev2-staging-admission.sh; [ $? -ne 0 ]
ck "admisi menolak unpause pause manual" $?
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' </dev/null)
case "$st" in paused\|true|running\|true) ck "deV2 tetap paused sesudah admisi ($st)" 0;; *) ck "deV2 tetap paused sesudah admisi ($st)" 1;; esac
touch_intent; /usr/local/sbin/dev2-staging-admission.sh --resume-manual
ck "admisi --resume-manual eksplisit memulihkan" $?

echo "== marker pause ID lain tidak memberi hak unpause =="
touch_intent; docker pause deV2 >/dev/null
printf 'container_id=%s\nnetwork_id=%s\nreason=uji-marker-asing\n' \
  "9999999999999999999999999999999999999999999999999999999999999999" \
  "$(docker network inspect html_default --format '{{.Id}}' </dev/null)" \
  > /run/dev2-egress-paused-by-reconcile
chmod 600 /run/dev2-egress-paused-by-reconcile
/usr/local/sbin/dev2-egress-reconcile.sh; [ $? -ne 0 ]
ck "reconcile menolak unpause marker ID lain" $?
touch_intent; /usr/local/sbin/dev2-staging-admission.sh; [ $? -ne 0 ]
ck "admisi menolak unpause marker ID lain" $?
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' </dev/null)
case "$st" in paused\|true|running\|true) ck "deV2 tetap paused marker asing ($st)" 0;; *) ck "deV2 tetap paused marker asing ($st)" 1;; esac
rm -f /run/dev2-egress-paused-by-reconcile
touch_intent; /usr/local/sbin/dev2-staging-admission.sh --resume-manual
ck "pulih --resume-manual sesudah marker asing dibuang operator" $?

echo "== pin dirusak = penggantian ID ditolak + pause/deny =="
cp -a /var/lib/dev2-egress/pinned-identity /root/a50-pin.bak; chmod 600 /root/a50-pin.bak
PIN_SHA0=$(sha256sum /var/lib/dev2-egress/pinned-identity | cut -d' ' -f1)
sed -i 's/^container_id=.*/container_id=9999999999999999999999999999999999999999999999999999999999999999/' /var/lib/dev2-egress/pinned-identity
touch_intent; /usr/local/sbin/dev2-staging-admission.sh; [ $? -ne 0 ]
ck "admisi menolak ID tidak cocok pin" $?
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' </dev/null)
case "$st" in paused\|true|running\|true) ck "deV2 ter-pause fail-closed pin salah ($st)" 0;; *) ck "deV2 ter-pause fail-closed pin salah ($st)" 1;; esac
/usr/local/sbin/dev2-egress-firewall.sh check-deny 172.20.0.4 >/dev/null
ck "deny independen aktif pin salah" $?
grep -q "^container_id=$DEV2_ID0\$" /run/dev2-egress-admission-failed
ck "marker admission-failed ID aktual" $?
cp -a /root/a50-pin.bak /var/lib/dev2-egress/pinned-identity; chmod 600 /var/lib/dev2-egress/pinned-identity
[ "$(sha256sum /var/lib/dev2-egress/pinned-identity | cut -d' ' -f1)" = "$PIN_SHA0" ]
ck "pin dipulihkan persis SHA" $?
touch_intent; /usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile pulih sesudah pin benar" $?

echo "== pengganti stopped: IP salah / network tak dikenal / IPv6 =="
IMAGE=sha256:5670c236aa853639ff994fc3ba5a06149f435b2d99d4e8bda62df7a9eab28988
EXTRA_ARGS=""
for h in api.fonnte.com wa.netter.my.id wawarga.netter.my.id smtp.zoho.com tripay.co.id assets.tripay.co.id api.midtrans.com app.midtrans.com api.sandbox.midtrans.com app.sandbox.midtrans.com www.google.com web.whatsapp.com bill.netterhome.net nominatim.openstreetmap.org router.project-osrm.org; do
  EXTRA_ARGS="$EXTRA_ARGS --add-host $h:172.20.0.250"
done
touch_intent; docker stop deV2 >/dev/null; echo "deV2 stopped untuk uji pengganti (tidak pernah men-start pengganti)"
docker rename deV2 deV2-a50-orig; RENAMED=1
# a) IP terkonfigurasi salah .9, konfigurasi lain sedekat mungkin persis
# shellcheck disable=SC2086
docker create --name deV2 --network html_default --ip 172.20.0.9 --restart=no \
  --dns 172.20.0.250 --sysctl net.ipv6.conf.all.disable_ipv6=1 -p 4600:80 \
  $EXTRA_ARGS "$IMAGE" >/dev/null
touch_intent; /usr/local/sbin/dev2-staging-admission.sh --pin-current > /tmp/a50-repl-ip.log 2>&1; [ $? -ne 0 ]
ck "pin-current menolak IP terkonfigurasi salah .9" $?; cat /tmp/a50-repl-ip.log
grep -q 'ip-terkonfigurasi-menyimpang' /tmp/a50-repl-ip.log; ck "alasan IP terkonfigurasi tercatat" $?
touch_intent; /usr/local/sbin/dev2-staging-admission.sh >/tmp/a50-repl-ip-adm.log 2>&1; [ $? -ne 0 ]
ck "admisi menolak pengganti IP salah" $?; cat /tmp/a50-repl-ip-adm.log
st=$(docker inspect deV2 --format '{{.State.Status}}' </dev/null)
[ "$st" = "exited" ] || [ "$st" = "created" ]; ck "pengganti IP salah tidak pernah di-start ($st)" $?
/usr/local/sbin/dev2-egress-firewall.sh check-deny 172.20.0.9 >/dev/null
ck "deny IP aktual pengganti .9 terbukti" $?
docker rm deV2 >/dev/null
docker rename deV2-a50-orig deV2; RENAMED=0
touch_intent; /usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile stopped asli pulih sesudah pengganti IP salah dibuang" $?
# b) network tak dikenal bridge
docker rename deV2 deV2-a50-orig; RENAMED=1
docker create --name deV2 --network bridge --restart=no "$IMAGE" >/dev/null
touch_intent; /usr/local/sbin/dev2-staging-admission.sh --pin-current > /tmp/a50-repl-net.log 2>&1; [ $? -ne 0 ]
ck "pin-current menolak network tak dikenal bridge" $?; cat /tmp/a50-repl-net.log
touch_intent; /usr/local/sbin/dev2-staging-admission.sh >/tmp/a50-repl-net-adm.log 2>&1; [ $? -ne 0 ]
ck "admisi menolak pengganti network tak dikenal" $?; cat /tmp/a50-repl-net-adm.log
st=$(docker inspect deV2 --format '{{.State.Status}}' </dev/null)
[ "$st" = "exited" ] || [ "$st" = "created" ]; ck "pengganti network tak dikenal tidak pernah di-start ($st)" $?
docker rm deV2 >/dev/null
docker rename deV2-a50-orig deV2; RENAMED=0
touch_intent; /usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile stopped asli pulih sesudah pengganti network dibuang" $?
# c) IPv6 terkonfigurasi
docker rename deV2 deV2-a50-orig; RENAMED=1
# shellcheck disable=SC2086
if docker create --name deV2 --network html_default --ip 172.20.0.9 --ip6 fd00::4 \
     --restart=no --dns 172.20.0.250 --sysctl net.ipv6.conf.all.disable_ipv6=1 \
     -p 4600:80 $EXTRA_ARGS "$IMAGE" >/dev/null 2>/tmp/a50-repl-ipv6-create.log; then
  touch_intent; /usr/local/sbin/dev2-staging-admission.sh --pin-current > /tmp/a50-repl-ipv6.log 2>&1; [ $? -ne 0 ]
  ck "pin-current menolak IPv6 terkonfigurasi" $?; cat /tmp/a50-repl-ipv6.log
  grep -q 'ipv6' /tmp/a50-repl-ipv6.log; ck "alasan IPv6 tercatat" $?
  touch_intent; /usr/local/sbin/dev2-staging-admission.sh >/tmp/a50-repl-ipv6-adm.log 2>&1; [ $? -ne 0 ]
  ck "admisi menolak pengganti IPv6" $?; cat /tmp/a50-repl-ipv6-adm.log
  st=$(docker inspect deV2 --format '{{.State.Status}}' </dev/null)
  [ "$st" = "exited" ] || [ "$st" = "created" ]; ck "pengganti IPv6 tidak pernah di-start ($st)" $?
  docker rm deV2 >/dev/null
else
  echo "NOT RUN live IPv6 terkonfigurasi: docker create --ip6 ditolak daemon sendiri:"
  cat /tmp/a50-repl-ipv6-create.log
  echo "(unit stub membuktikan penolakan IPv6 terkonfigurasi/runtime/network)"
fi
docker rename deV2-a50-orig deV2; RENAMED=0
touch_intent; /usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile stopped asli pulih sesudah uji IPv6" $?
[ "$(docker inspect deV2 --format '{{.Id}}' </dev/null)" = "$DEV2_ID0" ]
ck "ID deV2 asli utuh sesudah uji pengganti" $?
touch_intent; /usr/local/sbin/dev2-staging-admission.sh; ck "admisi men-start deV2 asli sesudah uji pengganti" $?

echo "NOT RUN live pause-gagal: tidak bisa diinduksi aman di host bersama; unit stub membuktikan pause gagal -> deny independen tanpa apply, deny live terbukti di atas"

echo "== smoke + state akhir =="
touch_intent
curl -s -m 5 -o /dev/null -w 'root4600 %{http_code}\n' http://127.0.0.1:4600/
code_root=$(curl -s -m 5 -o /dev/null -w '%{http_code}' http://127.0.0.1:4600/)
[ "$code_root" = "302" ]; ck "smoke root 302" $?
code_notify=$(curl -s -m 5 -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:4600/bayarQR/notify.php)
echo "notify-nosecret $code_notify"
[ "$code_notify" = "401" ]; ck "smoke notify tanpa secret 401" $?
probe_neg | tee /tmp/a50-probe-final.txt
grep -q TERHUBUNG /tmp/a50-probe-final.txt; [ $? -ne 0 ]; ck "probe negatif+IPv6 ditolak akhir, sink tertutup untuk selain sink" $?
grep -q 'sink:443 terhubung' /tmp/a50-probe-final.txt; ck "sink sintetis terhubung akhir" $?
STATE1=$(state_now); echo "STATE1 $STATE1"
[ "$STATE0" = "$STATE1" ]; ck "state log918/klaim/antrean identik awal-akhir" $?
GEN1=$(cat /var/lock/paylist-staging-generation 2>/dev/null || echo tidak-ada)
[ "$GEN0" = "$GEN1" ]; ck "generasi fence tidak berubah ($GEN0)" $?
[ "$(docker inspect v2New --format '{{.State.StartedAt}}' </dev/null)" = "$V2NEW_STARTED0" ]
ck "produksi v2New StartedAt tidak berubah" $?
systemctl start dev2-egress-reconcile.timer
systemctl is-active dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.timer docker.service
docker ps --format '{{.Names}} {{.Status}}' </dev/null
echo "SIM-PASS=$PASS SIM-FAIL=$FAIL"
trap - EXIT; rm -f "$INTENT"
[ "$FAIL" -eq 0 ]
