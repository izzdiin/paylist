#!/bin/bash
# Audit50 install egress deV2 staging (stbjkt saja).
# Tanpa restart daemon Docker, tanpa produksi disentuh.
# Fence paylist kotor pra-ada (alert gen3872 sejak 20:50)
# TIDAK dibersihkan di sini; intent+singlewriter lock menahan
# cron, generasi/fence diverifikasi tidak berubah.
set -u
INC=/root/audit50-egress-incoming
BK=/usr/local/app/deV2/backup-audit50-20261213
INTENT=/var/lock/paylist-staging-deploy-intent
LOCK=/var/lock/paylist-staging-singlewriter.lock
fail(){ echo "A50-FAIL: $*"; systemctl start dev2-egress-reconcile.timer 2>/dev/null || true; exit 1; }
# Kerja paralel: intent segar orang lain = berhenti, jangan timpa.
if [ -f "$INTENT" ]; then
  age=$(( $(date +%s) - $(stat -c %Y "$INTENT") ))
  [ "$age" -lt 180 ] && fail "intent deploy segar aktif (umur ${age}dtk), kerja paralel diduga; berhenti"
fi
printf 'deploy-audit50-egress pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT" || fail intent
cleanup(){ rm -f "$INTENT"; }
trap cleanup EXIT
touch_intent(){ printf 'deploy-audit50-egress pid=%s %s\n' "$$" "$(date -Is)" > "$INTENT"; }
exec 9>"$LOCK"; flock -w 90 9 || fail "singlewriter lock sibuk"
echo "LOCK OK; fence pra-ada (tidak dibersihkan):"
ls -l /var/lock/paylist-staging-fence.host 2>&1 || true
GEN0=$(cat /var/lock/paylist-staging-generation 2>/dev/null || echo tidak-ada)
echo "generasi awal=$GEN0"
systemctl stop dev2-egress-reconcile.timer 2>/dev/null || true
state_now(){ docker cp "$INC/state-probe.php" deV2:/tmp/a50-state-probe.php >/dev/null 2>&1; docker exec deV2 php /tmp/a50-state-probe.php </dev/null; }
STATE0=$(state_now); echo "STATE0 $STATE0"
echo "$STATE0" | grep -q '"match_status":"logged"' || fail "state awal log918 tidak terbaca"
[ "$(echo "$STATE0" | grep -o '"match_status":"logged"' | wc -l)" -eq 3 ] || fail "log 918/919/920 tidak logged 3/3 awal"
mkdir -p "$BK/host" || fail mkdir-backup
chmod 700 "$BK"
for f in /usr/local/sbin/dev2-egress-firewall.sh /usr/local/sbin/dev2-egress-verify.sh \
         /usr/local/sbin/dev2-egress-reconcile.sh /usr/local/sbin/dev2-egress-docker-hook.sh \
         /usr/local/sbin/dev2-staging-admission.sh \
         /etc/systemd/system/dev2-egress-firewall.service \
         /etc/systemd/system/dev2-egress-reconcile.service \
         /etc/systemd/system/dev2-egress-reconcile.timer \
         /etc/systemd/system/dev2-egress-prearm.service \
         /etc/systemd/system/dev2-staging-admission.service \
         /etc/systemd/system/docker.service.d/10-dev2-egress.conf \
         /usr/local/app/deV2/compose.egress.yml; do
  if [ -e "$f" ]; then
    [ -e "$BK/host/$(basename "$f").bak" ] || cp -a "$f" "$BK/host/$(basename "$f").bak" || fail "backup $f"
  else
    echo "tidak ada sebelum audit50: $f"
  fi
done
for f in /usr/local/sbin/dev2-egress-common.sh /var/lib/dev2-egress/pinned-identity; do
  if [ -e "$f" ]; then
    [ -e "$BK/host/$(basename "$f").bak" ] || cp -a "$f" "$BK/host/$(basename "$f").bak" || fail "backup $f"
  else
    echo "baru audit50 (rollback=hapus): $f"
  fi
done
[ -e "$BK/host/iptables-before.txt" ] || iptables -S > "$BK/host/iptables-before.txt"
[ -e "$BK/host/deV2-inspect-before.json" ] || docker inspect deV2 > "$BK/host/deV2-inspect-before.json"
chmod -R go-rwx "$BK"
echo "BACKUP-OK $BK (luar webroot, mode 700)"
echo "SHA sebelum:"
sha256sum /usr/local/sbin/dev2-egress-firewall.sh /usr/local/sbin/dev2-egress-verify.sh \
  /usr/local/sbin/dev2-egress-reconcile.sh /usr/local/sbin/dev2-egress-docker-hook.sh \
  /usr/local/sbin/dev2-staging-admission.sh \
  /etc/systemd/system/dev2-egress-firewall.service /etc/systemd/system/dev2-egress-reconcile.service \
  /etc/systemd/system/dev2-egress-reconcile.timer /etc/systemd/system/dev2-egress-prearm.service \
  /etc/systemd/system/dev2-staging-admission.service \
  /etc/systemd/system/docker.service.d/10-dev2-egress.conf /usr/local/app/deV2/compose.egress.yml
ls -l /usr/local/sbin/dev2-egress-common.sh /var/lib/dev2-egress/pinned-identity 2>&1 || true
docker inspect deV2 --format 'deV2 id={{.Id}} status={{.State.Status}} paused={{.State.Paused}} restart={{.HostConfig.RestartPolicy.Name}} started={{.State.StartedAt}}' </dev/null
docker inspect v2New --format 'v2New id={{.Id}} status={{.State.Status}} started={{.State.StartedAt}}' </dev/null

touch_intent
install -m 750 -o root -g root "$INC/host/dev2-egress-common.sh" /usr/local/sbin/dev2-egress-common.sh || fail install-common
install -m 750 -o root -g root "$INC/host/dev2-egress-firewall.sh" /usr/local/sbin/dev2-egress-firewall.sh || fail install-firewall
install -m 750 -o root -g root "$INC/host/dev2-egress-verify.sh" /usr/local/sbin/dev2-egress-verify.sh || fail install-verify
install -m 750 -o root -g root "$INC/host/dev2-egress-reconcile.sh" /usr/local/sbin/dev2-egress-reconcile.sh || fail install-reconcile
install -m 750 -o root -g root "$INC/host/dev2-egress-docker-hook.sh" /usr/local/sbin/dev2-egress-docker-hook.sh || fail install-hook
install -m 750 -o root -g root "$INC/host/dev2-staging-admission.sh" /usr/local/sbin/dev2-staging-admission.sh || fail install-admission
install -m 644 -o root -g root "$INC/host/dev2-egress-firewall.service" /etc/systemd/system/dev2-egress-firewall.service || fail install-unit-fw
install -m 644 -o root -g root "$INC/host/dev2-egress-reconcile.service" /etc/systemd/system/dev2-egress-reconcile.service || fail install-unit-rec
install -m 644 -o root -g root "$INC/host/dev2-egress-reconcile.timer" /etc/systemd/system/dev2-egress-reconcile.timer || fail install-timer
install -m 644 -o root -g root "$INC/host/dev2-egress-prearm.service" /etc/systemd/system/dev2-egress-prearm.service || fail install-prearm-unit
install -m 644 -o root -g root "$INC/host/dev2-staging-admission.service" /etc/systemd/system/dev2-staging-admission.service || fail install-admission-unit
mkdir -p /etc/systemd/system/docker.service.d
install -m 644 -o root -g root "$INC/host/docker.service.d/10-dev2-egress.conf" /etc/systemd/system/docker.service.d/10-dev2-egress.conf || fail install-dropin
for f in /usr/local/sbin/dev2-egress-common.sh /usr/local/sbin/dev2-egress-firewall.sh \
         /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh \
         /usr/local/sbin/dev2-egress-docker-hook.sh /usr/local/sbin/dev2-staging-admission.sh; do
  bash -n "$f" || fail "bash -n $f"
done
echo "INSTALL-FILES-OK bash-n bersih"
touch_intent
echo "== pin identitas aktual (validasi konfigurasi persis dulu) =="
bash -c '. /usr/local/sbin/dev2-egress-common.sh; validate_dev2_identity nopin configured && validate_deps_identity nopin configured && write_pin "$CTR_ID" "$NET_ID" "$SINK_ID" "$DB_ID" && echo "PIN-OK container_id=$CTR_ID network_id=$NET_ID sink_id=$SINK_ID db_id=$DB_ID"' \
  || fail "pin identitas gagal"
stat -c '%a %U:%G %n' /var/lib/dev2-egress /var/lib/dev2-egress/pinned-identity
cat /var/lib/dev2-egress/pinned-identity
touch_intent
systemctl daemon-reload || fail daemon-reload
systemctl enable dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.timer 2>&1 | tail -n 6
echo "== firewall check + verify + reconcile + admission =="
/usr/local/sbin/dev2-egress-firewall.sh check || fail "firewall check"
/usr/local/sbin/dev2-egress-firewall.sh deny-present; echo "deny-present rc=$? (1=diharapkan tidak aktif)"
touch_intent
/usr/local/sbin/dev2-egress-verify.sh || fail verify
touch_intent
/usr/local/sbin/dev2-egress-reconcile.sh || fail reconcile
touch_intent
/usr/local/sbin/dev2-staging-admission.sh || fail admission
touch_intent
systemctl start dev2-egress-prearm.service || fail "start prearm unit"
systemctl start dev2-egress-firewall.service || fail "start firewall unit"
systemctl start dev2-staging-admission.service || fail "start admission unit"
systemctl start dev2-egress-reconcile.timer || fail "start timer"
echo "is-enabled:"; systemctl is-enabled dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.timer
echo "is-active:"; systemctl is-active dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.timer docker.service
echo "== systemd-analyze verify =="
systemd-analyze verify dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.service dev2-egress-reconcile.timer docker.service 2>&1 | head -n 20; echo "analyze-pipe-exit=${PIPESTATUS[0]}"
echo "== marker terikat ID =="
ls -l /run/dev2-egress-* 2>&1; for f in /run/dev2-egress-*; do [ -f "$f" ] && { echo "--$f"; cat "$f"; }; done
echo "== aturan =="
iptables -S FORWARD | head -n 3; iptables -S DOCKER-USER; iptables -S INPUT | head -n 3
iptables -S DEV2-EGRESS-FWD; iptables -S DEV2-EGRESS-IN
stat -c '%a %U:%G %n' /usr/local/sbin/dev2-egress-*.sh /usr/local/sbin/dev2-staging-admission.sh /etc/systemd/system/dev2-egress-*.service /etc/systemd/system/dev2-staging-admission.service /etc/systemd/system/docker.service.d/10-dev2-egress.conf
echo "SHA sesudah:"
sha256sum /usr/local/sbin/dev2-egress-common.sh /usr/local/sbin/dev2-egress-firewall.sh \
  /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh \
  /usr/local/sbin/dev2-egress-docker-hook.sh /usr/local/sbin/dev2-staging-admission.sh \
  /etc/systemd/system/dev2-egress-firewall.service /etc/systemd/system/dev2-egress-reconcile.service \
  /etc/systemd/system/dev2-egress-reconcile.timer /etc/systemd/system/dev2-egress-prearm.service \
  /etc/systemd/system/dev2-staging-admission.service \
  /etc/systemd/system/docker.service.d/10-dev2-egress.conf /usr/local/app/deV2/compose.egress.yml
curl -s -m 5 -o /dev/null -w 'root4600 %{http_code}\n' http://127.0.0.1:4600/
curl -s -m 5 -o /dev/null -w 'notify-nosecret %{http_code}\n' -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:4600/bayarQR/notify.php
STATE1=$(state_now); echo "STATE1 $STATE1"
[ "$STATE0" = "$STATE1" ] && echo "STATE-IDENTIK awal-akhir install" || echo "STATE-BERBEDA awal-akhir install (periksa di atas)"
GEN1=$(cat /var/lock/paylist-staging-generation 2>/dev/null || echo tidak-ada)
echo "generasi akhir=$GEN1 (awal=$GEN0)"
[ "$GEN0" = "$GEN1" ] || fail "generasi fence berubah selama install"
docker ps --format '{{.Names}} {{.Status}}' </dev/null
echo "A50-EGRESS-INSTALL-OK"
