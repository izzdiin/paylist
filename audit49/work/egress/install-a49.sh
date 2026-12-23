#!/bin/bash
# Audit49 install egress deV2 staging (stbjkt saja).
# Tanpa restart daemon Docker, tanpa produksi disentuh.
set -u
INC=/root/audit49-egress-incoming
BK=/usr/local/app/deV2/backup-audit49-20261213
INTENT=/var/lock/paylist-staging-deploy-intent
LOCK=/var/lock/paylist-staging-singlewriter.lock
fail(){ echo "A49-FAIL: $*"; systemctl start dev2-egress-reconcile.timer 2>/dev/null || true; exit 1; }
printf 'deploy-audit49-egress pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT" || fail intent
cleanup(){ rm -f "$INTENT"; }
trap cleanup EXIT
# tunggu fence absen (job cron transient), intent menahan tick baru
for i in $(seq 1 45); do
  touch "$INTENT"
  if [ ! -e /var/lock/paylist-staging-fence.host ] && docker exec deV2 php /var/www/html/bayarQR/paylist_fence.php status </dev/null >/dev/null 2>&1; then break; fi
  [ "$i" = 45 ] && fail "fence tidak absen 90dtk"
  sleep 2
done
exec 9>"$LOCK"; flock -w 90 9 || fail "lock sibuk"
[ ! -e /var/lock/paylist-staging-fence.host ] || fail "fence host aktif sesudah lock"
docker exec deV2 php /var/www/html/bayarQR/paylist_fence.php status </dev/null || fail "fence container tidak absen"
echo "LOCK+FENCE-ABSENT OK"
systemctl stop dev2-egress-reconcile.timer 2>/dev/null || true
mkdir -p "$BK/host" || fail mkdir-backup
chmod 700 "$BK"
for f in /usr/local/sbin/dev2-egress-firewall.sh /usr/local/sbin/dev2-egress-verify.sh \
         /usr/local/sbin/dev2-egress-reconcile.sh /etc/systemd/system/dev2-egress-firewall.service \
         /etc/systemd/system/dev2-egress-reconcile.service /etc/systemd/system/dev2-egress-reconcile.timer \
         /etc/systemd/system/docker.service.d/10-dev2-egress.conf /usr/local/app/deV2/compose.egress.yml \
         /usr/local/bin/paylist-dev2-cron.sh; do
  [ -e "$f" ] && { [ -e "$BK/host/$(basename "$f").bak" ] || cp -a "$f" "$BK/host/$(basename "$f").bak" || fail "backup $f"; }
done
for f in /usr/local/sbin/dev2-egress-docker-hook.sh /usr/local/sbin/dev2-staging-admission.sh \
         /etc/systemd/system/dev2-egress-prearm.service /etc/systemd/system/dev2-staging-admission.service; do
  [ -e "$f" ] && cp -a "$f" "$BK/host/$(basename "$f").bak" || echo "baru audit49 (rollback=hapus): $f"
done
[ -e "$BK/host/iptables-before.txt" ] || iptables -S > "$BK/host/iptables-before.txt"
[ -e "$BK/host/deV2-inspect-before.json" ] || docker inspect deV2 > "$BK/host/deV2-inspect-before.json"
chmod -R go-rwx "$BK"
echo "BACKUP-OK $BK"
echo "SHA sebelum:"; sha256sum /usr/local/sbin/dev2-egress-firewall.sh /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh /etc/systemd/system/docker.service.d/10-dev2-egress.conf
docker inspect deV2 --format 'restart-sebelum={{.HostConfig.RestartPolicy.Name}} status={{.State.Status}}' </dev/null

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
for f in /usr/local/sbin/dev2-egress-firewall.sh /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh /usr/local/sbin/dev2-egress-docker-hook.sh /usr/local/sbin/dev2-staging-admission.sh; do
  bash -n "$f" || fail "bash -n $f"
done
echo "INSTALL-FILES-OK"
# compose durable: restart always -> "no" (admisi terkendali)
python3 - <<'PY' || fail "patch compose restart"
import pathlib
p=pathlib.Path('/usr/local/app/deV2/compose.egress.yml')
t=p.read_text()
if 'restart: "no"' in t:
    print('compose restart sudah no')
else:
    assert t.count('restart: always')==1, 'anchor restart compose tidak tunggal'
    p.write_text(t.replace('restart: always','restart: "no"  # audit49: admisi hanya unit dev2-staging-admission sesudah egress terverifikasi'))
    print('compose restart -> no')
PY
touch "$INTENT"
systemctl daemon-reload || fail daemon-reload
systemctl enable dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.timer 2>&1 | tail -n 6
# restart policy container staging saja (bukan daemon, bukan produksi)
docker update --restart=no deV2 >/dev/null || fail "docker update restart=no"
docker inspect deV2 --format 'restart-sesudah={{.HostConfig.RestartPolicy.Name}} status={{.State.Status}}' </dev/null
touch "$INTENT"
echo "== firewall apply (migrasi a46 -> rantai khusus a49) =="
/usr/local/sbin/dev2-egress-firewall.sh apply || fail "firewall apply"
touch "$INTENT"
/usr/local/sbin/dev2-egress-firewall.sh check || fail "firewall check"
echo "== verify penuh =="; /usr/local/sbin/dev2-egress-verify.sh || fail verify
echo "== reconcile idempoten =="; /usr/local/sbin/dev2-egress-reconcile.sh || fail reconcile
echo "== admission (deV2 sudah jalan, verifikasi ulang) =="
/usr/local/sbin/dev2-staging-admission.sh || fail admission
touch "$INTENT"
systemctl start dev2-egress-prearm.service || fail "start prearm unit"
systemctl start dev2-egress-firewall.service || fail "start firewall unit"
systemctl start dev2-staging-admission.service || fail "start admission unit"
systemctl start dev2-egress-reconcile.timer || fail "start timer"
echo "is-enabled:"; systemctl is-enabled dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.timer
echo "is-active:"; systemctl is-active dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.timer docker.service
echo "== systemd-analyze verify =="
systemd-analyze verify dev2-egress-prearm.service dev2-staging-admission.service dev2-egress-firewall.service dev2-egress-reconcile.service dev2-egress-reconcile.timer docker.service 2>&1 | head -n 20; echo "analyze-pipe-exit=${PIPESTATUS[0]}"
echo "== binding =="
systemctl show dev2-staging-admission.service -p PartOf -p After -p Requires --no-pager
systemctl show dev2-egress-prearm.service -p Before -p After --no-pager
echo "== dropin docker =="; systemctl cat docker.service | tail -n 16
echo "== aturan =="
iptables -S FORWARD | head -n 3; iptables -S DOCKER-USER; iptables -S INPUT | head -n 3
iptables -S DEV2-EGRESS-FWD; iptables -S DEV2-EGRESS-IN
echo "sisa a45/a46: $(iptables -S | grep -cE 'dev2-egress-a4[56]' || true)"
stat -c '%a %U:%G %n' /usr/local/sbin/dev2-egress-*.sh /usr/local/sbin/dev2-staging-admission.sh /etc/systemd/system/dev2-egress-*.service /etc/systemd/system/dev2-staging-admission.service /etc/systemd/system/docker.service.d/10-dev2-egress.conf
echo "SHA sesudah:"; sha256sum /usr/local/sbin/dev2-egress-firewall.sh /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh /usr/local/sbin/dev2-egress-docker-hook.sh /usr/local/sbin/dev2-staging-admission.sh /etc/systemd/system/dev2-egress-firewall.service /etc/systemd/system/dev2-egress-reconcile.service /etc/systemd/system/dev2-egress-reconcile.timer /etc/systemd/system/dev2-egress-prearm.service /etc/systemd/system/dev2-staging-admission.service /etc/systemd/system/docker.service.d/10-dev2-egress.conf /usr/local/app/deV2/compose.egress.yml
curl -s -m 5 -o /dev/null -w 'root4600 %{http_code}\n' http://127.0.0.1:4600/
docker ps --format '{{.Names}} {{.Status}}' </dev/null
echo "A49-EGRESS-INSTALL-OK"
