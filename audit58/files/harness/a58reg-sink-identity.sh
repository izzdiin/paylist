#!/bin/bash
set -u
echo "HOST $(hostname) $(date -Is)"
echo "--- DNS dari deV2 ke sink 172.20.0.250 ---"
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
dnsq("api.fonnte.com");
dnsq("contoh-tidak-diizinkan.invalid");
' 2>&1
sleep 1
echo "--- log sink 6 baris terakhir ---"
docker logs --tail 6 staging-sink 2>&1
echo "--- egress negatif dari deV2 (ulang ringkas) ---"
docker exec deV2 php -r '
foreach([["1.1.1.1",443],["172.20.0.7",80],["172.20.0.1",3400]] as [$h,$p]){
 $s=@fsockopen($h,$p,$e,$es,3); printf("%s:%d %s\n",$h,$p,$s?"OPEN-BOCOR":"tertutup"); if($s) fclose($s);
}
foreach([["172.20.0.250",80],["172.20.0.250",443],["172.20.0.5",3306]] as [$h,$p]){
 $s=@fsockopen($h,$p,$e,$es,3); printf("%s:%d %s\n",$h,$p,$s?"OPEN":"GAGAL"); if($s) fclose($s);
}' 2>&1
echo "SINK-IDENTITY-SELESAI"
