#!/bin/bash
set -u
INC=/root/audit46-staging-incoming
BK=/usr/local/app/deV2/backup-audit46-20261213
INTENT=/var/lock/paylist-staging-deploy-intent
LOCK=/var/lock/paylist-staging-singlewriter.lock
fail(){ echo "A46-FAIL: $*"; exit 1; }
printf 'deploy-audit46 pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT" || fail intent
cleanup(){ rm -f "$INTENT"; }
trap cleanup EXIT
exec 9>"$LOCK"
flock -w 90 9 || fail "lock sibuk 90dtk, tidak ada tulisan"
echo "LOCK-OK intent terpasang"
[ ! -e /var/lock/paylist-staging-fence.host ] || fail "fence host aktif"
docker exec deV2 php /var/www/html/bayarQR/paylist_fence.php status </dev/null || fail "fence container tidak absen"
echo "FENCE-ABSENT terverifikasi"
mkdir -p "$BK/host" || fail mkdir-backup
chmod 700 "$BK"
for f in /usr/local/sbin/dev2-egress-firewall.sh /etc/systemd/system/dev2-egress-firewall.service /usr/local/bin/paylist-dev2-cron.sh /usr/local/app/deV2/compose.egress.yml; do
  [ -e "$BK/host/$(basename $f).bak" ] || cp -a "$f" "$BK/host/$(basename $f).bak" || fail "backup $f"
done
for f in /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh /etc/systemd/system/dev2-egress-reconcile.service /etc/systemd/system/dev2-egress-reconcile.timer /etc/systemd/system/docker.service.d/10-dev2-egress.conf; do
  [ -e "$f" ] && cp -a "$f" "$BK/host/$(basename $f).bak" || echo "belum ada (baru audit46): $f"
done
[ -e "$BK/host/iptables-before.txt" ] || iptables -S > "$BK/host/iptables-before.txt"
[ -e "$BK/host/deV2-inspect-before.json" ] || docker inspect deV2 > "$BK/host/deV2-inspect-before.json"
chmod -R go-rwx "$BK"
echo "BACKUP-OK $BK"
echo "SHA sebelum:"; sha256sum /usr/local/sbin/dev2-egress-firewall.sh /etc/systemd/system/dev2-egress-firewall.service /usr/local/bin/paylist-dev2-cron.sh
# pasang berkas baru
install -m 750 -o root -g root "$INC/host/dev2-egress-firewall.sh" /usr/local/sbin/dev2-egress-firewall.sh || fail install-firewall
install -m 750 -o root -g root "$INC/host/dev2-egress-verify.sh" /usr/local/sbin/dev2-egress-verify.sh || fail install-verify
install -m 750 -o root -g root "$INC/host/dev2-egress-reconcile.sh" /usr/local/sbin/dev2-egress-reconcile.sh || fail install-reconcile
install -m 644 -o root -g root "$INC/host/dev2-egress-firewall.service" /etc/systemd/system/dev2-egress-firewall.service || fail install-unit
install -m 644 -o root -g root "$INC/host/dev2-egress-reconcile.service" /etc/systemd/system/dev2-egress-reconcile.service || fail install-reconcile-unit
install -m 644 -o root -g root "$INC/host/dev2-egress-reconcile.timer" /etc/systemd/system/dev2-egress-reconcile.timer || fail install-timer
mkdir -p /etc/systemd/system/docker.service.d
install -m 644 -o root -g root "$INC/host/docker.service.d/10-dev2-egress.conf" /etc/systemd/system/docker.service.d/10-dev2-egress.conf || fail install-dropin
bash -n /usr/local/sbin/dev2-egress-firewall.sh /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh || fail "bash -n"
echo "INSTALL-FILES-OK"
# gerbang worker di wrapper cron (in-place, owner/mode dipertahankan)
python3 - <<'PY'
import pathlib, sys
p = pathlib.Path('/usr/local/bin/paylist-dev2-cron.sh')
t = p.read_text()
if 'EGRESS-NOT-VERIFIED' in t:
    print('gerbang egress sudah ada, lewati'); sys.exit(0)
anchor = '# shellcheck disable=SC2086\nprl_run_job $SUP_ARGS\n'
assert t.count(anchor) == 1, 'anchor prl_run_job tidak tunggal'
gate = '''# Audit46: worker/watchdog/alert tidak diterima sebelum egress
# deV2 terverifikasi saat ini juga (termasuk jendela startup /
# sesudah restart daemon Docker). Gagal -> coba rekonsiliasi
# sekali -> tetap gagal = tick dilewati fail-closed, generasi
# tidak naik, tidak ada job yang jalan.
if ! timeout 30 /usr/local/sbin/dev2-egress-verify.sh >>/var/log/dev2-egress-verify.log 2>&1; then
  echo "$(date -Is) $role: EGRESS-NOT-VERIFIED, rekonsiliasi dicoba"
  timeout 60 /usr/local/sbin/dev2-egress-reconcile.sh >>/var/log/dev2-egress-verify.log 2>&1 || true
  if ! timeout 30 /usr/local/sbin/dev2-egress-verify.sh >>/var/log/dev2-egress-verify.log 2>&1; then
    echo "$(date -Is) $role dilewati: EGRESS-NOT-VERIFIED fail-closed, worker tidak diterima"
    exit 0
  fi
  echo "$(date -Is) $role: egress terverifikasi sesudah rekonsiliasi"
fi
'''
p.write_text(t.replace(anchor, gate + anchor))
print('gerbang egress terpasang di wrapper')
PY
[ $? -eq 0 ] || fail "patch wrapper"
bash -n /usr/local/bin/paylist-dev2-cron.sh || fail "bash -n wrapper"
stat -c '%a %U:%G %n' /usr/local/bin/paylist-dev2-cron.sh /usr/local/sbin/dev2-egress-firewall.sh /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh
touch "$INTENT"
systemctl daemon-reload || fail daemon-reload
systemctl enable dev2-egress-firewall.service dev2-egress-reconcile.timer 2>&1 | tail -n 4
# restart unit firewall saja (BUKAN daemon Docker): menerapkan
# set a46 termasuk rantai FORWARD baru.
systemctl restart dev2-egress-firewall.service || fail "restart unit firewall"
systemctl start dev2-egress-reconcile.timer || fail "start timer"
echo "is-enabled:"; systemctl is-enabled dev2-egress-firewall.service dev2-egress-reconcile.timer
echo "is-active:"; systemctl is-active dev2-egress-firewall.service dev2-egress-reconcile.timer
echo "== systemd-analyze verify =="
systemd-analyze verify dev2-egress-firewall.service dev2-egress-reconcile.service dev2-egress-reconcile.timer docker.service 2>&1 | head -n 20; echo "analyze-exit=$?"
echo "== binding unit =="
systemctl show dev2-egress-firewall.service -p PartOf -p After -p Requires -p WantedBy --no-pager
echo "== dropin docker =="; systemctl cat docker.service | tail -n 8
echo "== timer =="; systemctl list-timers dev2-egress-reconcile.timer --no-pager
touch "$INTENT"
echo "== verify penuh =="; time /usr/local/sbin/dev2-egress-verify.sh || fail verify
echo "== reconcile idempoten (kedua) =="; /usr/local/sbin/dev2-egress-reconcile.sh || fail reconcile2
echo "== aturan bertanda =="; iptables -S FORWARD | grep dev2-egress; iptables -S DOCKER-USER | grep dev2-egress; iptables -S INPUT | grep dev2-egress
echo "SHA sesudah:"; sha256sum /usr/local/sbin/dev2-egress-firewall.sh /usr/local/sbin/dev2-egress-verify.sh /usr/local/sbin/dev2-egress-reconcile.sh /etc/systemd/system/dev2-egress-firewall.service /etc/systemd/system/dev2-egress-reconcile.service /etc/systemd/system/dev2-egress-reconcile.timer /etc/systemd/system/docker.service.d/10-dev2-egress.conf /usr/local/bin/paylist-dev2-cron.sh
echo "A46-INSTALL-OK"
