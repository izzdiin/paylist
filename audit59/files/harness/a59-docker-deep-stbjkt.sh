#!/bin/bash
# Audit59-C Docker dalam read-only + simulasi identitas sink terisolasi
# di dalam container deV2 (server sementara 127.0.0.1, dibunuh sesudah).
set -u
echo "HOST $(hostname) $(date -Is)"
echo "--- check-prearm / deny-present / verify (mode baca) ---"
/usr/local/sbin/dev2-egress-firewall.sh check-prearm; echo "check-prearm rc=$?"
/usr/local/sbin/dev2-egress-firewall.sh deny-present; echo "deny-present rc=$? (1=tidak ada deny-all aktif, diharapkan saat normal)"
/usr/local/sbin/dev2-egress-verify.sh; echo "verify rc=$?"
echo "--- urutan unit prearm vs docker ---"
systemctl show dev2-egress-prearm.service -p Before -p After -p ExecStart -p ActiveState -p SubState 2>&1
systemctl show docker.service -p ExecStartPre -p ExecStartPost -p ActiveState 2>&1 | head -n 10
systemctl show dev2-staging-admission.service -p After -p Requires -p ExecStart -p ActiveState 2>&1
echo "--- sink HTTP nyata dari host + deV2 (harap: ditutup kosong, bukan identitas) ---"
python3 - <<'PY'
import socket
for port in (80,443,465,587,53):
    s=socket.socket(); s.settimeout(3)
    try:
        s.connect(("172.20.0.250",port)); print(f"host->sink tcp {port} OPEN")
        if port==80:
            s.sendall(b"GET /a59c-identity HTTP/1.0\r\nHost: staging-sink\r\nX-A59C-Nonce: a59c-nonce-1\r\n\r\n")
            print("host->sink http80 balas:", s.recv(512))
    except Exception as e:
        print(f"host->sink tcp {port} GAGAL {e}")
    s.close()
PY
docker exec deV2 sh -c 'curl -s -m 5 -o /tmp/a59c-sink -w "deV2->sink80 http=%{http_code} bytes=%{size_download} time=%{time_total}\n" http://172.20.0.250/a59c-identity; head -c 200 /tmp/a59c-sink; echo' 2>&1
echo "--- DNS identitas sink dari deV2 ---"
docker exec deV2 php -r '
function dnsq($name){
  $id=random_int(0,65535);
  $q=pack("nnnnnn",$id,0x0100,1,0,0,0);
  foreach(explode(".",$name) as $p){ $q.=chr(strlen($p)).$p; }
  $q.="\x00\x00\x01\x00\x01";
  $s=stream_socket_client("udp://172.20.0.250:53",$e,$es,3);
  if(!$s){ echo "$name GAGAL-KONEK $es\n"; return; }
  stream_set_timeout($s,3); fwrite($s,$q); $r=fread($s,512); fclose($s);
  if($r===false||strlen($r)<12){ echo "$name TANPA-BALASAN\n"; return; }
  $h=unpack("nid/nflags/nqd/nan",$r);
  printf("%s rcode=%d ancount=%d bytes=%d\n",$name,$h["flags"]&15,$h["an"],strlen($r));
}
dnsq("api.fonnte.com"); dnsq("a59c-tidak-diizinkan.invalid");
' 2>&1
sleep 1
echo "--- log sink terakhir (sumber harus 172.20.0.4) ---"
docker logs --tail 8 staging-sink 2>&1
echo "--- egress dari deV2: negatif + positif ---"
docker exec deV2 php -r '
$neg=[["1.1.1.1",443],["8.8.8.8",53],["172.20.0.7",80],["172.20.0.8",80],["172.20.0.2",80],["172.20.0.6",80],["172.20.0.1",3400],["192.168.11.1",80],["192.168.11.5",22],["10.241.1.200",80],["172.30.0.4",80]];
foreach($neg as [$h,$p]){ $t=microtime(true); $s=@fsockopen($h,$p,$e,$es,3);
 printf("NEG %s:%d %s %.2fs %s\n",$h,$p,$s?"OPEN-BOCOR":"tertutup",microtime(true)-$t,$s?"":$es); if($s) fclose($s); }
$pos=[["172.20.0.250",80],["172.20.0.250",443],["172.20.0.250",465],["172.20.0.250",587],["172.20.0.250",53],["172.20.0.5",3306],["172.20.0.1",3307]];
foreach($pos as [$h,$p]){ $t=microtime(true); $s=@fsockopen($h,$p,$e,$es,3);
 printf("POS %s:%d %s %.2fs %s\n",$h,$p,$s?"OPEN":"GAGAL",microtime(true)-$t,$s?"":$es); if($s) fclose($s); }
' 2>&1
echo "DOCKER-DEEP-SELESAI"
