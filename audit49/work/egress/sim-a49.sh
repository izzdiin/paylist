#!/bin/bash
# Simulasi negatif audit49 egress deV2 TANPA restart daemon Docker.
# intent+singlewriter lock menahan cron; deV2 di-pause saat aturan
# sengaja dirusak supaya tidak ada jendela egress nyata.
set -u
INTENT=/var/lock/paylist-staging-deploy-intent
LOCK=/var/lock/paylist-staging-singlewriter.lock
PASS=0; FAIL=0
ck(){ if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS $1"; else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
touch_intent(){ printf 'sim-audit49 pid=%s %s\n' "$$" "$(date -Is)" > "$INTENT"; }
touch_intent
for i in $(seq 1 45); do
  touch_intent
  if [ ! -e /var/lock/paylist-staging-fence.host ] && docker exec deV2 php /var/www/html/bayarQR/paylist_fence.php status </dev/null >/dev/null 2>&1; then break; fi
  [ "$i" = 45 ] && { echo "SIM-FAIL fence"; rm -f "$INTENT"; exit 1; }
  sleep 2
done
exec 9>"$LOCK"; flock -w 90 9 || { echo "SIM-FAIL lock"; rm -f "$INTENT"; exit 1; }
systemctl stop dev2-egress-reconcile.timer 2>/dev/null || true
cleanup(){ touch_intent; /usr/local/sbin/dev2-egress-reconcile.sh >/dev/null 2>&1 || true; systemctl start dev2-egress-reconcile.timer 2>/dev/null || true; rm -f "$INTENT"; }
trap cleanup EXIT
state_now(){ docker cp /root/audit49-egress-incoming/state-probe.php deV2:/tmp/a49-state-probe.php >/dev/null 2>&1; docker exec deV2 php /tmp/a49-state-probe.php </dev/null; }
STATE0=$(state_now); echo "$STATE0"
[ "$(echo "$STATE0" | grep -o '"match_status":"logged"' | wc -l)" -eq 3 ]; ck "log 918/919/920 logged 3/3 awal" $?
probe_neg(){
  docker exec deV2 php -r '
$neg=[["1.1.1.1",443],["192.168.11.1",7128],["192.168.11.5",4660],["172.20.0.2",80],["172.20.0.1",3400],["172.20.0.1",4499]];
foreach($neg as [$h,$p]){ $s=@fsockopen($h,$p,$e,$m,2); printf("probe %s:%d %s errno=%d\n",$h,$p,$s?"TERHUBUNG":"ditolak",$e); if($s)fclose($s); }
$s=@fsockopen("[2606:4700:4700::1111]",443,$e,$m,2); printf("probe ipv6 %s errno=%d\n",$s?"TERHUBUNG":"ditolak",$e); if($s)fclose($s);
$s=@fsockopen("172.20.0.250",443,$e,$m,2); echo "probe sink:443 ".($s?"terhubung":"GAGAL")."\n"; if($s)fclose($s);
' </dev/null
}
echo "== dasar =="
/usr/local/sbin/dev2-egress-firewall.sh check; ck "check prefix kontigu dasar" $?
touch_intent; /usr/local/sbin/dev2-egress-verify.sh; ck "verify penuh dasar" $?
# established per destinasi: setiap ACCEPT wajib -d, tak ada blanket
blanket=$( { iptables -S DEV2-EGRESS-FWD; iptables -S DEV2-EGRESS-IN; } | grep -E 'ctstate (RELATED,)?ESTABLISHED' | grep -vc -- ' -d ' || true)
[ "$blanket" = 0 ]; ck "tidak ada established tanpa destinasi (blanket=$blanket)" $?
probe_neg | tee /tmp/a49-probe-base.txt
grep -q TERHUBUNG /tmp/a49-probe-base.txt; [ $? -ne 0 ]; ck "probe negatif semua ditolak dasar" $?
grep -q 'sink:443 terhubung' /tmp/a49-probe-base.txt; ck "sink terhubung dasar" $?

interleaved(){ # $1=label $2=perintah sisip (deV2 paused saat sisip)
  echo "== terselip: $1 =="
  docker pause deV2 >/dev/null; touch_intent
  eval "$2"
  /usr/local/sbin/dev2-egress-firewall.sh check >/tmp/a49-check.log 2>&1; [ $? -ne 0 ]
  ck "check MENOLAK $1" $?; cat /tmp/a49-check.log
  docker unpause deV2 >/dev/null; touch_intent
  /usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile memulihkan $1 (pause->apply atomik->unpause->verify)" $?
  /usr/local/sbin/dev2-egress-firewall.sh check >/dev/null; ck "check persis sesudah $1" $?
}
interleaved "ACCEPT tak bertanda sebelum lompatan FORWARD" \
  "iptables -w 10 -I FORWARD 1 -s 172.20.0.4/32 -j ACCEPT"
interleaved "ACCEPT terselip di dalam rantai khusus DEV2-EGRESS-FWD" \
  "iptables -w 10 -I DEV2-EGRESS-FWD 1 -s 172.20.0.4/32 -j ACCEPT"
interleaved "ACCEPT sesudah lompatan DOCKER-USER (subsequence lama lolos)" \
  "iptables -w 10 -I DOCKER-USER 2 -s 172.20.0.4/32 -j ACCEPT"
interleaved "ACCEPT sebelum lompatan INPUT" \
  "iptables -w 10 -I INPUT 1 -s 172.20.0.4/32 -j ACCEPT"

echo "== stray di rantai lain: reconcile gagal = pause fail-closed =="
docker pause deV2 >/dev/null; touch_intent
iptables -w 10 -I DOCKER 1 -s 172.20.0.4/32 -j ACCEPT
docker unpause deV2 >/dev/null; touch_intent
/usr/local/sbin/dev2-egress-reconcile.sh; [ $? -ne 0 ]; ck "reconcile MENOLAK stray rantai DOCKER" $?
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' </dev/null)
[ "$st" = "paused|true" ]; ck "deV2 ter-pause fail-closed ($st)" $?
[ ! -e /run/dev2-egress-verified ]; ck "marker verified terhapus saat gagal" $?
iptables -w 10 -D DOCKER -s 172.20.0.4/32 -j ACCEPT; touch_intent
/usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile pulih sesudah stray dicabut (unpause+verify)" $?
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' </dev/null)
[ "$st" = "running|false" ]; ck "deV2 jalan lagi ($st)" $?

echo "== prearm saja, DOCKER-USER kosong =="
docker pause deV2 >/dev/null; touch_intent
iptables -w 10 -D DOCKER-USER -s 172.20.0.4/32 -m comment --comment dev2-egress-a49 -j DEV2-EGRESS-FWD
/usr/local/sbin/dev2-egress-firewall.sh prearm; ck "prearm FORWARD+INPUT" $?
/usr/local/sbin/dev2-egress-firewall.sh check-prearm >/dev/null; ck "check-prearm persis" $?
/usr/local/sbin/dev2-egress-firewall.sh check >/dev/null 2>&1; [ $? -ne 0 ]; ck "check penuh menolak DOCKER-USER kosong" $?
docker unpause deV2 >/dev/null; touch_intent
probe_neg | tee /tmp/a49-probe-prearm.txt
grep -q TERHUBUNG /tmp/a49-probe-prearm.txt; [ $? -ne 0 ]; ck "probe tetap ditolak FORWARD/INPUT saat DOCKER-USER kosong" $?
/usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile memulihkan DOCKER-USER+verify" $?

echo "== rekonsiliasi konkuren =="
docker pause deV2 >/dev/null; touch_intent
iptables -w 10 -I DOCKER-USER 2 -s 172.20.0.4/32 -j ACCEPT
docker unpause deV2 >/dev/null; touch_intent
pids=""
for n in 1 2 3 4; do /usr/local/sbin/dev2-egress-reconcile.sh > "/tmp/a49-conc-$n.log" 2>&1 & pids="$pids $!"; done
conc_ok=0; for pid in $pids; do wait "$pid" || conc_ok=1; done
cat /tmp/a49-conc-*.log
ck "4 reconcile konkuren semua exit0 terserialisasi" $conc_ok
/usr/local/sbin/dev2-egress-firewall.sh check >/dev/null; ck "check persis sesudah konkuren" $?
pids=""
for n in 1 2 3; do /usr/local/sbin/dev2-egress-firewall.sh apply > "/tmp/a49-apply-$n.log" 2>&1 & pids="$pids $!"; done
for n in 1 2 3; do /usr/local/sbin/dev2-egress-firewall.sh check > "/tmp/a49-checkc-$n.log" 2>&1 & pids="$pids $!"; done
conc_ok=0; for pid in $pids; do wait "$pid" || conc_ok=1; done
ck "apply+check konkuren semua exit0 (flock bersama)" $conc_ok

echo "== koneksi existing tak terotorisasi =="
cat > /tmp/a49-listener.py <<'PY'
import socket,sys,time
s=socket.socket(); s.setsockopt(socket.SOL_SOCKET,socket.SO_REUSEADDR,1)
s.bind(("172.20.0.1",4499)); s.listen(1); s.settimeout(30)
print("listener-ready",flush=True)
c,a=s.accept(); c.settimeout(20)
d1=c.recv(100); print("recv1=%r"%d1,flush=True)
try:
    d2=c.recv(100); print("recv2=%r"%d2,flush=True)
except Exception as e:
    print("recv2-error=%s"%e,flush=True)
time.sleep(1); c.close(); s.close()
PY
rm -f /tmp/a49-listener.log
python3 /tmp/a49-listener.py > /tmp/a49-listener.log 2>&1 &
LPID=$!
for i in $(seq 1 20); do grep -q listener-ready /tmp/a49-listener.log 2>/dev/null && break; sleep 0.5; done
# izinkan sementara hanya untuk membangun koneksi existing
iptables -w 10 -I DEV2-EGRESS-FWD 1 -s 172.20.0.4/32 -d 172.20.0.1/32 -p tcp --dport 4499 -j ACCEPT
# paket ke IP host lewat INPUT, jadi izin sementara juga di rantai IN
iptables -w 10 -I DEV2-EGRESS-IN 1 -s 172.20.0.4/32 -d 172.20.0.1/32 -p tcp --dport 4499 -j ACCEPT
touch_intent
docker exec -d deV2 php -r '
$s=@fsockopen("172.20.0.1",4499,$e,$m,3);
if(!$s){ file_put_contents("/tmp/a49-existing-result.txt","connect-gagal errno=$e"); exit; }
fwrite($s,"HELLO1\n"); sleep(9);
$r=@fwrite($s,"HELLO2\n");
stream_set_timeout($s,3); $resp=@fread($s,100);
file_put_contents("/tmp/a49-existing-result.txt","write2=".var_export($r,true)." resp=".var_export($resp,true));
fclose($s);' </dev/null
for i in $(seq 1 20); do grep -q recv1 /tmp/a49-listener.log 2>/dev/null && break; sleep 0.5; done
cat /tmp/a49-listener.log
grep -q "HELLO1" /tmp/a49-listener.log; ck "koneksi existing terbangun saat izin sementara" $?
touch_intent
/usr/local/sbin/dev2-egress-reconcile.sh; ck "reconcile mencabut izin sementara (rantai atomik)" $?
wait "$LPID" 2>/dev/null; cat /tmp/a49-listener.log
grep -q "HELLO2" /tmp/a49-listener.log; [ $? -ne 0 ]; ck "data koneksi existing tak terotorisasi TIDAK sampai sesudah reconcile" $?
docker exec deV2 cat /tmp/a49-existing-result.txt </dev/null; echo
probe_neg | tee /tmp/a49-probe-after-existing.txt
grep -q '172.20.0.1:4499 ditolak' /tmp/a49-probe-after-existing.txt; ck "koneksi baru ke destinasi sama ditolak" $?

echo "== kegagalan prearm: admisi ditolak, staging tidak diterima =="
touch_intent
cp -a /usr/local/sbin/dev2-egress-firewall.sh /root/dev2-egress-firewall.sh.a49-sim-bak
printf '#!/bin/bash\necho "simulasi kegagalan prearm audit49" >&2\nexit 1\n' > /usr/local/sbin/dev2-egress-firewall.sh
chmod 750 /usr/local/sbin/dev2-egress-firewall.sh
docker stop deV2 >/dev/null; echo "deV2 stopped untuk uji admisi"
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.HostConfig.RestartPolicy.Name}}' </dev/null)
[ "$st" = "exited|no" ]; ck "deV2 stopped + restart=no ($st)" $?
/usr/local/sbin/dev2-egress-docker-hook.sh prearm; hrc=$?
echo "hook prearm exit=$hrc (docker tidak digagalkan, kegagalan tercatat)"
[ -e /run/dev2-egress-prearm-failed ]; ck "marker prearm-failed tercatat, tidak diabaikan" $?
/usr/local/sbin/dev2-staging-admission.sh; [ $? -ne 0 ]; ck "admisi MENOLAK saat prearm gagal" $?
st=$(docker inspect deV2 --format '{{.State.Status}}' </dev/null)
[ "$st" = "exited" ]; ck "deV2 tetap tidak diterima ($st), HTTP/worker tidak jalan" $?
[ -e /run/dev2-egress-admission-failed ]; ck "marker admission-failed tercatat" $?
cp -a /root/dev2-egress-firewall.sh.a49-sim-bak /usr/local/sbin/dev2-egress-firewall.sh
chmod 750 /usr/local/sbin/dev2-egress-firewall.sh
touch_intent
/usr/local/sbin/dev2-staging-admission.sh; ck "admisi menerima sesudah prearm pulih (start+verify)" $?
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}|{{.HostConfig.RestartPolicy.Name}}' </dev/null)
[ "$st" = "running|false|no" ]; ck "deV2 jalan restart=no ($st)" $?
[ ! -e /run/dev2-egress-admission-failed ]; ck "marker admission-failed bersih sesudah admisi OK" $?

echo "== gerbang cron sesudah pulih =="
rm -f "$INTENT"; flock -u 9; exec 9>&-
gen_before=$(cat /var/lock/paylist-staging-generation); echo "generasi sebelum=$gen_before"
/usr/local/bin/paylist-dev2-cron.sh worker; echo "wrapper exit=$?"
gen_after=$(cat /var/lock/paylist-staging-generation); echo "generasi sesudah=$gen_after"
[ "$gen_after" -gt "$gen_before" ]; ck "tick worker diterima sesudah egress terverifikasi" $?
touch_intent; exec 9>"$LOCK"; flock -w 90 9 || echo "lock akhir sibuk"

echo "== smoke + state akhir =="
curl -s -m 5 -o /dev/null -w 'root4600 %{http_code}\n' http://127.0.0.1:4600/
curl -s -m 5 -w '\nnotify-nosecret %{http_code}\n' -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:4600/bayarQR/notify.php
STATE1=$(state_now); echo "$STATE1"
[ "$STATE0" = "$STATE1" ]; ck "state pembayaran/antrean/log918 identik awal-akhir" $?
systemctl start dev2-egress-reconcile.timer
systemctl is-active dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.timer docker.service
docker ps --format '{{.Names}} {{.Status}}' </dev/null
echo "SIM-PASS=$PASS SIM-FAIL=$FAIL"
trap - EXIT; rm -f "$INTENT"
[ "$FAIL" -eq 0 ]
