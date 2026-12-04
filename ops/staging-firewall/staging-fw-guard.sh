#!/bin/sh
# staging-fw-guard v5 — penutup jendela boot SEC-FW.
# Dipasang oleh staging-fw-guard.service (Before=docker.service)
# dan menjadi dependensi keras Docker lewat drop-in
# docker.service.d/10-staging-guard.conf (Requires=): bila
# skrip ini gagal, Docker tidak boleh menyala — fail-closed.
#
# v5 menjawab audit 7416938417: v4 keluar 0 walau penyisipan
# gagal dan tidak memeriksa bypass. Kini: penyisipan TERCEK,
# dan sesudahnya diverifikasi bahwa (a) guard ada, dan (b)
# tidak ada aturan ACCEPT/RETURN di atasnya di FORWARD yang
# dapat meloloskan lalu lintas subnet staging lebih dulu.
# Kegagalan apa pun = exit 1.
set -u
SUBNET=172.21.0.0/16
LOCK=/run/staging-firewall.lock

exec 9>"$LOCK"
flock -w 60 9 || exit 1

n=$(iptables -S FORWARD 2>/dev/null | grep -c "^-A FORWARD -s $SUBNET -j DROP\$")
if [ "$n" = "0" ]; then
    iptables -I FORWARD 1 -s "$SUBNET" -j DROP || { echo "GAGAL: sisip guard boot gagal" >&2; exit 1; }
    echo "guard boot terpasang: DROP FORWARD $SUBNET"
else
    echo "guard boot sudah ada ($n)"
fi

# verifikasi presedensi: baris guard pertama tidak boleh
# didahului aturan ACCEPT (tanpa -s atau -s subnet) atau
# RETURN telanjang.
gd=$(iptables -S FORWARD 2>/dev/null | grep -n "^-A FORWARD -s $SUBNET -j DROP\$" | head -1 | cut -d: -f1)
[ -n "$gd" ] || { echo "GAGAL: guard tidak ditemukan sesudah sisip" >&2; exit 1; }
if [ "$gd" -gt 2 ]; then
    above=$(iptables -S FORWARD 2>/dev/null | sed -n "2,$((gd - 1))p" | grep '^-A' | grep -e '-j ACCEPT' -e '-j RETURN' | grep -v -e "-s $SUBNET" | grep -c .)
    above_subnet=$(iptables -S FORWARD 2>/dev/null | sed -n "2,$((gd - 1))p" | grep '^-A' | grep -e '-j ACCEPT' | grep -e "-s $SUBNET" | grep -c .)
    if [ "$above" != "0" ] || [ "$above_subnet" != "0" ]; then
        echo "GAGAL: ada ACCEPT/RETURN mendahului guard di FORWARD" >&2
        exit 1
    fi
fi
exit 0
