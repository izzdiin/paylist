#!/bin/sh
# staging-fw-guard — penutup jendela boot SEC-FW.
# Dipasang oleh staging-fw-guard.service (Before=docker.service):
# memastikan aturan DROP FORWARD untuk subnet staging SUDAH ada
# sebelum Docker menyala, supaya container yang start lebih dulu
# tidak mendapat egress default Docker. Skrip ini hanya menjamin
# KEHADIRAN; posisi akhir (tepat sesudah lompatan DOCKER-USER)
# ditegakkan staging-firewall.sh pada install boot + self-heal.
set -u
SUBNET=172.21.0.0/16
LOCK=/run/staging-firewall.lock

exec 9>"$LOCK"
flock -w 60 9 || exit 1

n=$(iptables -S FORWARD 2>/dev/null | grep -c "^-A FORWARD -s $SUBNET -j DROP\$")
if [ "$n" = "0" ]; then
    iptables -I FORWARD 1 -s "$SUBNET" -j DROP
    echo "guard boot terpasang: DROP FORWARD $SUBNET"
else
    echo "guard boot sudah ada ($n)"
fi
exit 0
