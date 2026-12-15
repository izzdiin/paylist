#!/bin/bash
# Audit60-C rehearsal TERISOLASI 172.30.0.0/24: network internal + dummy
# sink/client statis, tanpa menyentuh deV2/db-iso/sink/produksi, tanpa
# publish port, tanpa mount, tanpa pull image, tanpa ubah iptables host.
# Cleanup selalu: container + network dummy dihapus (rollback rehearsal).
set -u
NET=a60c-staging-net
SINK=a60c-sink-dummy
CLIENT=a60c-client-dummy
cleanup(){ docker rm -f "$CLIENT" "$SINK" >/dev/null 2>&1; docker network rm "$NET" >/dev/null 2>&1; echo "CLEANUP rc=$?"; }
trap cleanup EXIT
echo "HOST $(hostname) $(date -Is)"
echo "--- sebelum: endpoint html_default + status produksi ---"
docker network inspect html_default --format '{{range $k,$v := .Containers}}{{$v.Name}} {{$v.IPv4Address}}{{"\n"}}{{end}}' | sort
docker ps --format '{{.Names}} {{.Status}}' | sort
curl -s -o /dev/null -m 5 -w 'smoke v2New :4660 http=%{http_code}\n' http://127.0.0.1:4660/ || echo "smoke v2New GAGAL rc=$?"
curl -s -o /dev/null -m 5 -w 'smoke deV2 :4600 http=%{http_code}\n' http://127.0.0.1:4600/ || echo "smoke deV2 GAGAL rc=$?"
if docker network inspect "$NET" >/dev/null 2>&1; then echo "STOP network $NET sudah ada"; exit 3; fi
ip route get 172.30.0.4
echo "--- buat network internal 172.30.0.0/24 ---"
docker network create --internal --driver bridge --subnet 172.30.0.0/24 --gateway 172.30.0.1 "$NET" || exit 4
docker network inspect "$NET" --format 'internal={{.Internal}} ipv6={{.EnableIPv6}} ipam={{json .IPAM.Config}}'
ip route get 172.30.0.4; ip route show 172.30.0.0/24
echo "--- sink dummy identitas HTTP .250 ---"
docker run -d --name "$SINK" --network "$NET" --ip 172.30.0.250 --restart no python:3-alpine python3 -c '
from http.server import BaseHTTPRequestHandler,HTTPServer
import json
class H(BaseHTTPRequestHandler):
 def do_GET(self):
  if self.path=="/a60c-identity":
   body=json.dumps({"identity":"a60c-sink-dummy","nonce":self.headers.get("X-A60C-Nonce",""),"client":self.client_address[0]}).encode()
   self.send_response(200); self.send_header("Content-Type","application/json"); self.send_header("Content-Length",str(len(body))); self.end_headers(); self.wfile.write(body)
  else:
   self.send_response(404); self.end_headers()
 def log_message(self,*a): print("sink-req",self.client_address[0],self.path,flush=True)
HTTPServer(("0.0.0.0",80),H).serve_forever()
' || exit 5
sleep 2
echo "--- client dummy .4: identitas positif + egress negatif v4/v6 ---"
docker run --rm --name "$CLIENT" --network "$NET" --ip 172.30.0.4 --restart no python:3-alpine python3 -c '
import socket,urllib.request,json
req=urllib.request.Request("http://172.30.0.250/a60c-identity",headers={"X-A60C-Nonce":"a60c-nonce-60"})
with urllib.request.urlopen(req,timeout=5) as r:
 body=json.loads(r.read()); print("POS identity http",r.status,body)
 assert r.status==200 and body["identity"]=="a60c-sink-dummy" and body["nonce"]=="a60c-nonce-60" and body["client"]=="172.30.0.4"
try:
 urllib.request.urlopen("http://172.30.0.250/salah",timeout=5); print("POS wrong-path BOCOR")
except Exception as e: print("POS wrong-path tertutup",type(e).__name__,getattr(e,"code",""))
neg4=[("1.1.1.1",443),("8.8.8.8",53),("172.20.0.7",80),("172.20.0.8",80),("172.20.0.2",80),("192.168.11.1",80),("192.168.11.5",22),("10.241.1.200",80),("172.30.0.1",80),("172.30.0.1",3307),("172.30.0.5",3306)]
for h,p in neg4:
 s=socket.socket(); s.settimeout(3)
 try:
  s.connect((h,p)); print(f"NEG4 {h}:{p} OPEN-BOCOR")
 except Exception as e: print(f"NEG4 {h}:{p} tertutup {type(e).__name__}")
 s.close()
for h,p in [("2606:4700:4700::1111",443),("2001:4860:4860::8888",53)]:
 s=socket.socket(socket.AF_INET6); s.settimeout(3)
 try:
  s.connect((h,p,0,0)); print(f"NEG6 [{h}]:{p} OPEN-BOCOR")
 except Exception as e: print(f"NEG6 [{h}]:{p} tertutup {type(e).__name__}")
 s.close()
print("addr-v6",socket.getaddrinfo(socket.gethostname(),None,socket.AF_INET6) if False else "skip")
import subprocess; print(subprocess.run(["cat","/proc/net/if_inet6"],capture_output=True,text=True).stdout or "tidak ada alamat IPv6 global/link di client")
print("route-v4"); print(open("/proc/net/route").read())
'
echo "client rc=$?"
docker logs "$SINK" 2>&1 | tail -n 5
echo "--- sesudah rehearsal, sebelum cleanup: produksi utuh? ---"
docker network inspect html_default --format '{{range $k,$v := .Containers}}{{$v.Name}} {{$v.IPv4Address}}{{"\n"}}{{end}}' | sort
curl -s -o /dev/null -m 5 -w 'smoke v2New :4660 http=%{http_code}\n' http://127.0.0.1:4660/ || echo "smoke v2New GAGAL rc=$?"
cleanup; trap - EXIT
sleep 1
echo "--- rollback rehearsal terverifikasi ---"
docker network inspect "$NET" >/dev/null 2>&1 && echo "FAIL network dummy masih ada" || echo "network dummy hilang OK"
docker ps -a --format '{{.Names}}' | grep a60c && echo "FAIL container dummy tersisa" || echo "container dummy hilang OK"
ip route get 172.30.0.4
/usr/local/sbin/dev2-egress-firewall.sh check; echo "egress-check-akhir rc=$?"
echo "REHEARSAL-17230-SELESAI"
