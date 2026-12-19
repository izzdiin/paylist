#!/bin/bash
# Audit50 — verifikasi egress deV2 sebelum worker diterima.
# Identitas runtime wajib persis: ID container immutable terpin,
# network html_default ber-ID pin, IP terkonfigurasi+runtime
# 172.20.0.4, IPv6 apa pun ditolak, DNS/extra_hosts sink,
# sysctl IPv6 mati, restart=no, sink+db ID terpin runtime
# persis. Aturan prefix kontigu persis + tanpa deny independen
# aktif. Probe sintetis hanya ke sink + literal negatif.
# Marker verified terikat ID container+network dan hanya
# ditulis sesudah revalidasi akhir; marker bukan pengganti
# verifikasi live ini. Gagal apa pun: marker dihapus, exit 1.
set -u
if [ "${DEV2_EGRESS_ALLOW_TEST_OVERRIDES:-}" = "1" ] && [ -n "${DEV2_EGRESS_COMMON:-}" ]; then
  # shellcheck disable=SC1090
  . "$DEV2_EGRESS_COMMON" || { echo "EGRESS-NOT-VERIFIED: common tidak terbaca"; exit 1; }
  IPTABLES_BIN="${DEV2_EGRESS_IPTABLES_BIN:-iptables}"
else
  # shellcheck disable=SC1091
  . /usr/local/sbin/dev2-egress-common.sh || { echo "EGRESS-NOT-VERIFIED: common tidak terbaca"; exit 1; }
  IPTABLES_BIN=iptables
fi
[ "$#" -eq 0 ] || { echo "pakai: $0" >&2; exit 2; }

fail() {
  rm -f "$VERIFIED_MARKER"
  echo "EGRESS-NOT-VERIFIED: $*"
  exit 1
}

# Shared lifecycle lock: tidak balapan dengan admisi/rekonsiliasi
# yang memegang lock eksklusif, kecuali dipanggil pemegangnya.
if [ "${DEV2_EGRESS_LIFECYCLE_HELD:-}" != "1" ]; then
  exec 8>"$LIFECYCLE_LOCK" || fail "lifecycle lock tidak bisa dibuka"
  flock -s -w "$VERIFY_LOCK_WAIT" 8 \
    || fail "lifecycle lock sibuk ${VERIFY_LOCK_WAIT}dtk, verifikasi ditolak fail-closed"
fi

validate_dev2_identity pin runtime || fail "identitas deV2 tidak persis ($CTR_REASON)"
VERIFY_ID="$CTR_ID"; VERIFY_NET="$NET_ID"
validate_deps_identity pin runtime || fail "identitas sink/db tidak persis"
"$FIREWALL_BIN" check 8>&- >/dev/null 2>&1 || fail "aturan firewall tidak persis"
deny_present && fail "deny independen aktif (containment), bukan keadaan terverifikasi"

probe=$(timeout 25 "$DOCKER_BIN" exec "$VERIFY_ID" php -r '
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
' </dev/null 8>&- 2>&1) || fail "probe container gagal: $(echo "$probe" | tr '\n' ' ')"
case "$probe" in *"PROBE-ALL-OK"*) ;; *) fail "probe tidak lengkap: $(echo "$probe" | tr '\n' ' ')";; esac

# Revalidasi sesudah probe: ID/aturan/deny tidak berubah.
validate_dev2_identity pin runtime || fail "identitas berubah sesudah probe ($CTR_REASON)"
[ "$CTR_ID" = "$VERIFY_ID" ] && [ "$NET_ID" = "$VERIFY_NET" ] \
  || fail "ID container/network berubah sesudah probe (penggantian)"
"$FIREWALL_BIN" check 8>&- >/dev/null 2>&1 || fail "aturan berubah sesudah probe"
deny_present && fail "deny independen aktif sesudah probe"

hash=$( { "$IPTABLES_BIN" -S FORWARD; "$IPTABLES_BIN" -S DOCKER-USER; "$IPTABLES_BIN" -S INPUT; "$IPTABLES_BIN" -S DEV2-EGRESS-FWD; "$IPTABLES_BIN" -S DEV2-EGRESS-IN; } 8>&- 2>/dev/null | grep -E -- '--comment dev2-egress-a49( |$)' | sha256sum | cut -d' ' -f1)
write_marker "$VERIFIED_MARKER" "verified" "rules_sha256=$hash" \
  || fail "tulis marker verified gagal"
echo "EGRESS-VERIFIED $(date -Is) container_id=$CTR_ID network_id=$NET_ID rules_sha256=$hash"
exit 0
