#!/bin/sh
# staging-fw-guard v6 — penutup jendela boot SEC-FW.
# Dipasang oleh staging-fw-guard.service (Before=docker.service)
# dan menjadi dependensi keras Docker lewat drop-in
# docker.service.d/10-staging-guard.conf (Requires +
# ExecStartPre): bila skrip ini gagal, Docker tidak boleh
# menyala — fail-closed.
#
# v6 menjawab source-review audit 7427573597 atas v5:
# - Cakupan diperluas dari FORWARD IPv4 saja menjadi:
#   FORWARD v4 (DROP subnet, seperti v5), FORWARD v6 (DROP
#   dua arah pada interface bridge staging), dan INPUT host
#   v4+v6 dalam bentuk DROP boot yang DISUPERSEDE oleh rantai
#   STAGING-IN/IN6 begitu installer berjalan (guard menghapus
#   DROP boot-nya sendiri bila lompatan staging sudah ada,
#   dan memasangnya bila belum).
# - Setiap penyisipan TERCEK dan diverifikasi; kegagalan
#   apa pun = exit 1.
# - Nama bridge dibaca dari /etc/staging-fw/bridge (ditulis
#   installer v6); Docker belum tentu hidup saat guard jalan.
set -u
SUBNET=172.21.0.0/16
LOCK=/run/staging-firewall.lock

exec 9>"$LOCK"
flock -w 60 9 || exit 1

BRIDGE=""
[ -f /etc/staging-fw/bridge ] && BRIDGE=$(cat /etc/staging-fw/bridge 2>/dev/null)
if [ -z "$BRIDGE" ] && command -v docker >/dev/null 2>&1; then
    BRIDGE=$(docker network inspect staging-net -f '{{index .Options "com.docker.network.bridge.name"}}' 2>/dev/null)
    [ -n "$BRIDGE" ] || BRIDGE="br-$(docker network inspect staging-net -f '{{.Id}}' 2>/dev/null | cut -c1-12)"
fi
[ -n "$BRIDGE" ] || { echo "GAGAL: nama bridge tidak diketahui" >&2; exit 1; }

fail() { echo "GAGAL: $*" >&2; exit 1; }

# --- FORWARD v4: DROP subnet (perilaku v5, dipertahankan) ---
n=$(iptables -S FORWARD 2>/dev/null | grep -c "^-A FORWARD -s $SUBNET -j DROP\$")
if [ "$n" = "0" ]; then
    iptables -I FORWARD 1 -s "$SUBNET" -j DROP || fail "sisip guard boot v4 gagal"
    echo "guard boot terpasang: DROP FORWARD $SUBNET"
fi
gd=$(iptables -S FORWARD 2>/dev/null | grep -n "^-A FORWARD -s $SUBNET -j DROP\$" | head -1 | cut -d: -f1)
[ -n "$gd" ] || fail "guard v4 tidak ditemukan sesudah sisip"
if [ "$gd" -gt 2 ]; then
    above=$(iptables -S FORWARD 2>/dev/null | sed -n "2,$((gd - 1))p" | grep '^-A' | grep -e '-j ACCEPT' -e '-j RETURN' | grep -c .)
    [ "$above" = "0" ] || fail "ada ACCEPT/RETURN mendahului guard di FORWARD v4"
fi

# --- FORWARD v6: DROP dua arah pada bridge staging ---
for dir in i o; do
    n6=$(ip6tables -S FORWARD 2>/dev/null | grep -c "^-A FORWARD -$dir $BRIDGE -j DROP\$")
    if [ "$n6" = "0" ]; then
        ip6tables -I FORWARD 1 -$dir "$BRIDGE" -j DROP || fail "sisip guard boot v6 (-$dir) gagal"
        echo "guard boot terpasang: DROP FORWARD v6 -$dir $BRIDGE"
    fi
done

# --- INPUT boot DROP + supersede ---
# v4: rujukan STAGING-IN ada -> DROP boot harus tidak ada;
# belum ada -> tepat satu DROP boot di posisi pertama INPUT.
if iptables -C INPUT -j STAGING-IN 2>/dev/null; then
    while iptables -D INPUT -s "$SUBNET" -j DROP 2>/dev/null; do :; done
else
    nin=$(iptables -S INPUT 2>/dev/null | grep -c "^-A INPUT -s $SUBNET -j DROP\$")
    if [ "$nin" = "0" ]; then
        iptables -I INPUT 1 -s "$SUBNET" -j DROP || fail "sisip guard INPUT v4 gagal"
        echo "guard boot terpasang: DROP INPUT $SUBNET"
    fi
fi
# v6: sama, berbasis interface bridge.
if ip6tables -C INPUT -j STAGING-IN6 2>/dev/null; then
    while ip6tables -D INPUT -i "$BRIDGE" -j DROP 2>/dev/null; do :; done
else
    nin6=$(ip6tables -S INPUT 2>/dev/null | grep -c "^-A INPUT -i $BRIDGE -j DROP\$")
    if [ "$nin6" = "0" ]; then
        ip6tables -I INPUT 1 -i "$BRIDGE" -j DROP || fail "sisip guard INPUT v6 gagal"
        echo "guard boot terpasang: DROP INPUT v6 -i $BRIDGE"
    fi
fi
exit 0
