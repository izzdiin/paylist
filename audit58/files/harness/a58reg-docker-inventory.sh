#!/bin/bash
# Audit58-C inventaris Docker/egress/sink read-only stbjkt.
set -u
echo "HOST $(hostname) $(date -Is)"
echo "--- egress check resmi ---"
/usr/local/sbin/dev2-egress-firewall.sh check; echo "egress-check rc=$?"
/usr/local/sbin/dev2-egress-verify.sh 2>&1 | head -n 20; echo "verify rc=$?"
echo "--- routes host ---"
ip route 2>&1 | head -n 20
ip -brief addr 2>&1 | head -n 20
echo "--- sink container ---"
docker inspect -f 'image={{.Config.Image}} cmd={{.Config.Cmd}} entry={{.Config.Entrypoint}} mounts={{range .Mounts}}{{.Source}}->{{.Destination}} {{end}} restart={{.HostConfig.RestartPolicy.Name}}' staging-sink
docker logs --tail 15 staging-sink 2>&1 | sed -E 's/(token|secret|password)=[^ ]+/\1=<redacted>/gi'
echo "--- sink dari host: TCP + HTTP ---"
python3 - <<'PY'
import socket
for port in (80,443,465,587,53):
    s=socket.socket(); s.settimeout(3)
    try:
        s.connect(("172.20.0.250",port)); print(f"sink tcp {port} OPEN")
        if port==80:
            s.sendall(b"GET /a58c-identity HTTP/1.0\r\nHost: staging-sink\r\n\r\n")
            data=s.recv(512); print("sink http80 balas:", data[:200])
    except Exception as e:
        print(f"sink tcp {port} GAGAL {e}")
    s.close()
PY
echo "--- compose files (nama saja) ---"
ls /usr/local/app/deV2/compose.egress.yml /usr/local/app/v2New/html/docker-compose.yml /usr/local/app/iqra/html/docker-compose.yml 2>&1
grep -E 'ipv4_address|networks:|subnet|172\.20' /usr/local/app/deV2/compose.egress.yml 2>&1 | head -n 20
echo "--- daemon.json kunci saja ---"
python3 -c "import json; d=json.load(open('/etc/docker/daemon.json')); print(sorted(d.keys())); print('live-restore=',d.get('live-restore')); print('default-address-pools=',d.get('default-address-pools'))" 2>&1
echo "INVENTARIS-SELESAI"
