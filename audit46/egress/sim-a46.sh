#!/bin/bash
# Simulasi lifecycle audit46 TANPA restart daemon Docker.
# deV2 di-pause selama wipe aturan; intent deploy menahan cron.
set -u
INTENT=/var/lock/paylist-staging-deploy-intent
LOCK=/var/lock/paylist-staging-singlewriter.lock
pass=0; failn=0
ok(){ if [ "$1" = 0 ]; then echo "PASS $2"; pass=$((pass+1)); else echo "FAIL $2"; failn=$((failn+1)); fi; }
printf 'sim-audit46 pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT"
exec 9>"$LOCK"; flock -w 90 9 || { echo "SIM-FAIL lock"; rm -f "$INTENT"; exit 1; }
[ ! -e /var/lock/paylist-staging-fence.host ] || { echo "SIM-FAIL fence aktif"; rm -f "$INTENT"; exit 1; }
docker exec deV2 php /var/www/html/bayarQR/paylist_fence.php status </dev/null || { echo "SIM-FAIL fence container"; rm -f "$INTENT"; exit 1; }
echo "FENCE-ABSENT, intent+lock terpasang"
wipe(){ # $1=chain: hapus aturan bertanda a46 eksak (simulasi daemon recreate)
  local line
  while line=$(iptables -S "$1" | grep -n -m1 -E -- '--comment dev2-egress-a46( |$)' | cut -d: -f1) && [ -n "$line" ]; do
    iptables -D "$1" $((line-1))
  done
}
probe_matrix(){
  docker exec deV2 php -r '
$neg=[["1.1.1.1",443],["192.168.11.1",7128],["192.168.11.5",4660],["172.20.0.2",80]];
foreach($neg as [$h,$p]){ $s=@fsockopen($h,$p,$e,$m,2); printf("probe %s:%d %s errno=%d\n",$h,$p,$s?"TERHUBUNG":"ditolak",$e); if($s)fclose($s); }
$s=@fsockopen("[2606:4700:4700::1111]",443,$e,$m,2); printf("probe ipv6-literal %s errno=%d\n",$s?"TERHUBUNG":"ditolak",$e); if($s)fclose($s);
foreach(["api.fonnte.com","wa.netter.my.id"] as $h) echo "resolve $h=".gethostbyname($h)."\n";
$r=@dns_get_record("example.com",DNS_A); echo "dns example.com=".json_encode($r?array_column($r,"ip"):[])."\n";
$r=@dns_get_record("api.fonnte.com",DNS_AAAA); echo "aaaa fonnte=".json_encode($r?:[])."\n";
$s=@fsockopen("172.20.0.250",443,$e,$m,2); echo "probe sink:443 ".($s?"terhubung":"GAGAL")."\n"; if($s)fclose($s);
' </dev/null
}
echo "== SIM-A: wipe DOCKER-USER saja (daemon recreate), deV2 pause =="
docker pause deV2 >/dev/null && echo "deV2 paused"
wipe DOCKER-USER
echo "sisa bertanda DOCKER-USER: $(iptables -S DOCKER-USER | grep -cE -- '--comment dev2-egress-a46( |$)' || true)"
/usr/local/sbin/dev2-egress-firewall.sh check >/dev/null 2>&1; [ $? -ne 0 ]; ok $? "check gagal sesudah wipe DOCKER-USER"
touch "$INTENT"
systemctl start dev2-egress-reconcile.service; rc=$?
# reconcile verify probe gagal karena container pause -> exit mungkin 1;
# yang dibuktikan di sini: aturan pulih oleh unit rekonsiliasi.
echo "reconcile.service exit=$rc (verify probe wajar gagal saat pause)"
/usr/local/sbin/dev2-egress-firewall.sh check; ok $? "aturan pulih persis oleh unit rekonsiliasi"
docker unpause deV2 >/dev/null && echo "deV2 unpaused"
touch "$INTENT"
/usr/local/sbin/dev2-egress-reconcile.sh; ok $? "reconcile+verify penuh sesudah unpause"

echo "== SIM-B: wipe 3 rantai, prearm saja, DOCKER-USER masih kosong =="
docker pause deV2 >/dev/null && echo "deV2 paused"
wipe FORWARD; wipe DOCKER-USER; wipe INPUT
/usr/local/sbin/dev2-egress-firewall.sh prearm; ok $? "prearm memasang FORWARD+INPUT"
echo "bertanda FORWARD=$(iptables -S FORWARD | grep -cE -- '--comment dev2-egress-a46( |$)') DOCKER-USER=$(iptables -S DOCKER-USER | grep -cE -- '--comment dev2-egress-a46( |$)' || true) INPUT=$(iptables -S INPUT | grep -cE -- '--comment dev2-egress-a46( |$)')"
docker unpause deV2 >/dev/null && echo "deV2 unpaused (DOCKER-USER kosong, FORWARD+INPUT deny aktif)"
touch "$INTENT"
echo "-- probe saat DOCKER-USER kosong (harus tetap ditolak oleh FORWARD/INPUT):"
probe_matrix
/usr/local/sbin/dev2-egress-verify.sh; [ $? -ne 0 ]; ok $? "verify menolak worker selama DOCKER-USER belum pulih"
touch "$INTENT"
/usr/local/sbin/dev2-egress-reconcile.sh; ok $? "reconcile memulihkan DOCKER-USER + verify PASS"
echo "-- probe sesudah pulih penuh:"
probe_matrix

echo "== SIM-C: rekonsiliasi gagal = worker tidak diterima (fail-closed) =="
docker pause deV2 >/dev/null && echo "deV2 paused"
wipe DOCKER-USER
cp -a /usr/local/sbin/dev2-egress-firewall.sh /root/dev2-egress-firewall.sh.sim-bak
printf '#!/bin/bash\necho "simulasi kegagalan rekonsiliasi" >&2\nexit 1\n' > /usr/local/sbin/dev2-egress-firewall.sh
chmod 750 /usr/local/sbin/dev2-egress-firewall.sh
docker unpause deV2 >/dev/null && echo "deV2 unpaused, firewall script distub gagal"
gen_before=$(cat /var/lock/paylist-staging-generation); echo "generasi sebelum=$gen_before"
# lepas intent+lock agar wrapper worker benar-benar mencapai gerbang egress
rm -f "$INTENT"; flock -u 9; exec 9>&-
echo "-- jalan wrapper worker manual (harus dilewati EGRESS-NOT-VERIFIED):"
/usr/local/bin/paylist-dev2-cron.sh worker; echo "wrapper exit=$?"
gen_after=$(cat /var/lock/paylist-staging-generation); echo "generasi sesudah=$gen_after"
[ "$gen_before" = "$gen_after" ]; ok $? "generasi tidak naik, worker tidak diterima"
[ ! -e /run/dev2-egress-verified ]; ok $? "marker verified terhapus"
[ ! -e /var/lock/paylist-staging-fence.host ]; ok $? "fence host tetap absent (tidak ada job)"
# pulihkan
cp -a /root/dev2-egress-firewall.sh.sim-bak /usr/local/sbin/dev2-egress-firewall.sh
chmod 750 /usr/local/sbin/dev2-egress-firewall.sh
printf 'sim-audit46-restore pid=%s %s\n' "$$" "$(date -Is)" > "$INTENT"
exec 9>"$LOCK"; flock -w 90 9 || echo "lock restore sibuk (cron tick mungkin jalan)"
/usr/local/sbin/dev2-egress-reconcile.sh; ok $? "script dipulihkan, reconcile+verify PASS"
rm -f "$INTENT"; flock -u 9; exec 9>&-

echo "== SIM-D: tick worker normal sesudah pulih =="
gen_before=$(cat /var/lock/paylist-staging-generation); echo "generasi sebelum=$gen_before"
/usr/local/bin/paylist-dev2-cron.sh worker; echo "wrapper exit=$?"
gen_after=$(cat /var/lock/paylist-staging-generation); echo "generasi sesudah=$gen_after"
[ "$gen_after" -gt "$gen_before" ]; ok $? "generasi naik, tick diterima sesudah egress terverifikasi"
[ ! -e /var/lock/paylist-staging-fence.host ]; ok $? "fence absent akhir"

echo "== smoke + state =="
curl -s -m 5 -o /dev/null -w 'root %{http_code}\n' http://127.0.0.1:4600/
curl -s -m 5 -w '\nnotify-nosecret %{http_code}\n' -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:4600/bayarQR/notify.php
docker exec deV2 php -r 'require "/var/www/html/db_config.php"; $db=$conn; $r=$db->query("SELECT id,match_status,applied_at FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id"); while($x=$r->fetch_assoc()) echo json_encode($x)."\n";' </dev/null
echo "== timer + journal rekonsiliasi =="
systemctl list-timers dev2-egress-reconcile.timer --no-pager
journalctl -u dev2-egress-reconcile.service --no-pager --since '-10 min' 2>/dev/null | grep -E 'EGRESS|Started|Finished' | tail -n 15
echo "== container tetangga (produksi tidak disentuh) =="
docker ps --format '{{.Names}} {{.Status}}' </dev/null
echo "SIM-PASS=$pass SIM-FAIL=$failn"
[ "$failn" = 0 ]
