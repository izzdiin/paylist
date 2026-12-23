#!/bin/bash
# Audit49 — verifikasi egress deV2 sebelum worker diterima.
# Audit49: aturan prefix kontigu persis (rantai khusus), restart
# policy deV2 wajib 'no' (admisi hanya lewat unit admisi sesudah
# egress terverifikasi; recreate restart=always = verifikasi
# gagal = worker ditolak + rekonsiliasi mem-pause container).
# Exit 0 HANYA bila semua terbukti saat ini juga (bukan marker
# basi): aturan firewall persis 3 rantai, definisi container
# (IP/DNS/extra_hosts 15 sink/sysctl IPv6 mati), sink hidup,
# resolusi legacy->sink + nama asing tertutup + AAAA kosong, dan
# probe sintetis: IP literal internet/LAN/tetangga/host ditolak,
# IPv6 literal ditolak, sink terhubung. Probe negatif hanya
# dijalankan SESUDAH aturan terbukti persis, jadi probe sendiri
# tidak pernah menjadi jalur keluar bila firewall hilang.
# Kegagalan apa pun: marker dihapus, exit 1 (fail-closed).
set -u
# PATH eksplisit: cron tidak punya /usr/sbin (iptables) di PATH;
# tanpa ini gerbang worker gagal palsu dari cron (temuan audit46).
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
MARKER=/run/dev2-egress-verified
fail() { rm -f "$MARKER"; echo "EGRESS-NOT-VERIFIED: $*"; exit 1; }

# 1) Aturan firewall persis (FORWARD+DOCKER-USER+INPUT).
/usr/local/sbin/dev2-egress-firewall.sh check >/dev/null 2>&1 \
  || fail "aturan firewall tidak persis"

# 2) Definisi container deV2 + sink.
insp=$(docker inspect deV2 --format '{{.State.Status}}|{{.HostConfig.RestartPolicy.Name}}|{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}|{{.HostConfig.Dns}}|{{.HostConfig.Sysctls}}|{{len .HostConfig.ExtraHosts}}' 2>/dev/null) \
  || fail "docker inspect deV2 gagal"
case "$insp" in
  "running|no|172.20.0.4|[172.20.0.250]|map[net.ipv6.conf.all.disable_ipv6:1]|15") ;;
  *) fail "definisi deV2 menyimpang: $insp";;
esac
extra=$(docker inspect deV2 --format '{{.HostConfig.ExtraHosts}}' 2>/dev/null)
for h in api.fonnte.com wa.netter.my.id wawarga.netter.my.id smtp.zoho.com tripay.co.id assets.tripay.co.id api.midtrans.com app.midtrans.com api.sandbox.midtrans.com app.sandbox.midtrans.com www.google.com web.whatsapp.com bill.netterhome.net nominatim.openstreetmap.org router.project-osrm.org; do
  case "$extra" in *"$h:172.20.0.250"*) ;; *) fail "extra_hosts $h tidak ke sink";; esac
done
sink=$(docker inspect staging-sink --format '{{.State.Status}}|{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' 2>/dev/null) \
  || fail "docker inspect staging-sink gagal"
[ "$sink" = "running|172.20.0.250" ] || fail "sink menyimpang: $sink"

# 3) Resolusi + probe dari dalam container (sintetis, tanpa data).
probe=$(timeout 25 docker exec deV2 php -r '
$ok=true;
function chk($name,$cond){ global $ok; echo $name."=".($cond?"OK":"GAGAL")."\n"; if(!$cond)$ok=false; }
foreach(["api.fonnte.com","wa.netter.my.id","smtp.zoho.com"] as $h){
  $ip=gethostbyname($h); chk("resolve-$h",$ip==="172.20.0.250");
}
$r=@dns_get_record("example.com",DNS_A);
chk("dns-asing-tertutup", !$r);
$r=@dns_get_record("api.fonnte.com",DNS_AAAA);
chk("aaaa-kosong", !$r);
$neg=[["1.1.1.1",443],["192.168.11.1",7128],["192.168.11.5",4660],["172.20.0.2",80],["172.20.0.1",3400]];
foreach($neg as [$h,$p]){ $s=@fsockopen($h,$p,$e,$m,2); chk("tolak-$h-$p",!$s); if($s)fclose($s); }
$s=@fsockopen("[2606:4700:4700::1111]",443,$e,$m,2); chk("tolak-ipv6-literal",!$s); if($s)fclose($s);
$s=@fsockopen("172.20.0.250",443,$e,$m,2); chk("sink-terhubung",(bool)$s); if($s)fclose($s);
echo $ok?"PROBE-ALL-OK\n":"PROBE-ADA-GAGAL\n";
exit($ok?0:1);
' </dev/null 2>&1) || fail "probe container gagal: $(echo "$probe" | tr '\n' ' ')"
case "$probe" in *"PROBE-ALL-OK"*) ;; *) fail "probe tidak lengkap: $(echo "$probe" | tr '\n' ' ')";; esac

hash=$( { iptables -S FORWARD; iptables -S DOCKER-USER; iptables -S INPUT; iptables -S DEV2-EGRESS-FWD; iptables -S DEV2-EGRESS-IN; } 2>/dev/null | grep -E -- '--comment dev2-egress-a49( |$)' | sha256sum | cut -d' ' -f1)
printf 'verified_at=%s rules_sha256=%s\n' "$(date -Is)" "$hash" > "$MARKER"
echo "EGRESS-VERIFIED $(date -Is) rules_sha256=$hash"
exit 0
