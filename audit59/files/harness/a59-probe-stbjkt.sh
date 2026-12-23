#!/bin/bash
# Audit59-C probe read-only stbjkt: rute/VPN overlap 172.30.0.0/24,
# prearm, sink, egress, lock/kandidat. Tanpa mutasi.
set -u
echo "HOST $(hostname) $(date -Is) uptime:$(uptime)"
echo "--- lock/fence/intent/proses ---"
ls -la /var/lock/paylist-staging-* 2>&1 | head -n 20
flock -n /var/lock/paylist-staging-singlewriter.lock -c true 2>/dev/null && echo LOCK-BEBAS || echo LOCK-SIBUK-ATAU-TIDAK-ADA
ps aux | grep -E 'a5[89]|harness|drive-|effect_worker|alert_worker' | grep -v grep | head -n 20
docker ps --format '{{.Names}} {{.Status}} {{.Ports}}' 2>&1
docker ps --format '{{.Names}}' | grep paylist-job || echo "tidak ada job container"
echo "--- ip route all tables ---"
ip route show table all 2>&1
echo "--- ip rule ---"
ip rule 2>&1
echo "--- ip addr brief ---"
ip -brief addr 2>&1
echo "--- route get 172.30.0.1/.4/.5/.250 ---"
for ip in 172.30.0.1 172.30.0.4 172.30.0.5 172.30.0.250; do echo -n "$ip -> "; ip route get "$ip" 2>&1 | head -n 2; done
echo "--- VPN interfaces/proses (nama saja) ---"
ip -brief link 2>&1 | grep -iE 'zt|tailscale|wg|tun|tap|vpn|cloudflare' || echo "tidak ada iface vpn bernama itu"
ps aux | grep -iE 'zerotier|tailscale|wireguard|openvpn|cloudflared' | grep -v grep | awk '{print $11,$12}' | head -n 10
systemctl list-units --all --no-legend 2>/dev/null | grep -iE 'zerotier|tailscale|wireguard|openvpn' || echo "tidak ada unit vpn terdaftar"
echo "--- docker networks IPAM ---"
for n in $(docker network ls --format '{{.Name}}'); do
  echo "NET $n driver=$(docker network inspect "$n" --format '{{.Driver}}' 2>/dev/null) ipam=$(docker network inspect "$n" --format '{{json .IPAM.Config}}' 2>/dev/null) internal=$(docker network inspect "$n" --format '{{.Internal}}' 2>/dev/null)"
done
echo "--- endpoint html_default ---"
docker network inspect html_default --format '{{range $k,$v := .Containers}}{{$v.Name}} {{$v.IPv4Address}}{{"\n"}}{{end}}' 2>&1
echo "--- grep 172.30 di compose/config docker (nama berkas saja) ---"
grep -rl '172\.30\.' /usr/local/app/deV2 /usr/local/app/v2New/html/docker-compose.yml /usr/local/app/iqra/html/docker-compose.yml /etc/docker 2>/dev/null | head -n 20 || true
echo "grep172.30 selesai rc=$?"
python3 -c "import json; d=json.load(open('/etc/docker/daemon.json')); print('daemon keys',sorted(d.keys())); print('live-restore=',d.get('live-restore')); print('default-address-pools=',d.get('default-address-pools'))" 2>&1
echo "--- prearm/egress units+dropin ---"
systemctl list-units --all --no-legend 2>/dev/null | grep -iE 'dev2|egress' || echo "tidak ada unit dev2/egress"
systemctl list-timers --all --no-legend 2>/dev/null | grep -iE 'dev2|egress' || echo "tidak ada timer dev2/egress"
ls -la /etc/systemd/system/docker.service.d/ /etc/systemd/system/*egress* /etc/systemd/system/*dev2* 2>&1 | head -n 40
for f in /etc/systemd/system/docker.service.d/* /etc/systemd/system/*egress*.service /etc/systemd/system/*dev2*.service; do
  [ -f "$f" ] || continue; echo "== $f"; grep -vE 'token|secret|password' "$f" | head -n 40
done
ls -la /usr/local/sbin/dev2-egress* /usr/local/bin/dev2-egress* 2>&1
for f in /usr/local/sbin/dev2-egress* /usr/local/bin/dev2-egress*; do
  [ -f "$f" ] || continue; echo "$f sha=$(sha256sum "$f" | cut -c1-16) mode=$(stat -c '%a %U:%G' "$f")"
  grep -nE 'prearm|check|apply|verify|REJECT|DROP|LOG' "$f" | head -n 30
done
echo "--- egress check resmi (read-only) ---"
/usr/local/sbin/dev2-egress-firewall.sh check; echo "egress-check rc=$?"
echo "tagged=$(iptables -S 2>/dev/null | grep -c 'dev2-egress-a49') case-insens=$(iptables -S 2>/dev/null | grep -ci 'dev2-egress')"
iptables -S DEV2-EGRESS-FWD 2>&1; iptables -S DEV2-EGRESS-IN 2>&1
iptables -S FORWARD 2>/dev/null | grep -i dev2; iptables -S DOCKER-USER 2>/dev/null | grep -i dev2; iptables -S INPUT 2>/dev/null | grep -i dev2
ls -la /run/dev2-egress-verified 2>&1; cat /run/dev2-egress-verified 2>/dev/null | head -c 500; echo
echo "--- sink: inspect + struktur sink.py (tanpa secret) ---"
docker inspect -f 'id={{slice .Id 0 12}} image={{.Config.Image}} cmd={{.Config.Cmd}} restart={{.HostConfig.RestartPolicy.Name}} nets={{range $k,$v := .NetworkSettings.Networks}}{{$k}}={{$v.IPAddress}} {{end}} labels proj={{index .Config.Labels "com.docker.compose.project"}} svc={{index .Config.Labels "com.docker.compose.service"}}' staging-sink 2>&1
ls -la /root/staging-sink/ 2>&1
grep -nE 'def |port|PORT|bind|listen|HTTP|GET|POST|DNS|rcode|identity|health' /root/staging-sink/sink.py 2>/dev/null | sed -E 's/(token|secret|password)[^ ]*/\1=<redacted>/gi' | head -n 80
echo "--- deV2/db-iso identitas ---"
for c in deV2 deV2-db-iso staging-sink; do
  docker inspect -f '{{.Name}} id={{slice .Id 0 12}} restart={{.HostConfig.RestartPolicy.Name}} nets={{range $k,$v := .NetworkSettings.Networks}}{{$k}}={{$v.IPAddress}} {{end}} proj={{index .Config.Labels "com.docker.compose.project"}} svc={{index .Config.Labels "com.docker.compose.service"}}' "$c" 2>&1
done
echo "--- hash kandidat deV2 ---"
docker exec deV2 sh -c 'cd /var/www/html/bayarQR && sha256sum qris_match.php qris_apply.php effect_outbox.php mikrotik_requeue.php mikrotik_watchdog.php notify.php qris_rematch.php' 2>&1
echo "PROBE-STBJKT-SELESAI"
