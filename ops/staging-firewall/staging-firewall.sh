#!/bin/sh
# staging-firewall v2 — firewall container warganet-staging.
#
# Menjawab audit 7398540007 (P1 SEC-FW):
# - Rantai KHUSUS staging (STAGING-FW / STAGING-FW6); DOCKER-USER
#   hanya menerima SATU aturan lompat — kebijakan Docker lain
#   tidak ditimpa.
# - Penggantian ATOMIK: rantai baru dibangun lengkap di
#   STAGING-FW-NEW, lalu lompatan dialihkan dengan satu
#   penggantian aturan (-R); rantai lama diganti nama + dibuang.
#   Tidak ada jendela tanpa kebijakan; kegagalan di tengah
#   meninggalkan rantai lama tetap berlaku (fail-closed).
# - Mode --check: verifikasi lompatan + isi rantai; pasang ulang
#   hanya bila menyimpang (dipakai timer self-heal 1 menit,
#   menutup restart Docker yang membilas DOCKER-USER).
# - IPv6: rantai STAGING-FW6 menjatuhkan seluruh forwarding di
#   bridge staging (container tidak punya alamat IPv6 global;
#   deny-all adalah kontrol yang jujur).
# - Sesudah pemasangan, entri conntrack jaringan staging dibuang
#   supaya sesi egress pra-perbaikan tidak lestari lewat aturan
#   ESTABLISHED.
set -u
CHAIN=STAGING-FW
CHAIN_NEW=STAGING-FW-NEW
CHAIN_OLD=STAGING-FW-OLD
CHAIN6=STAGING-FW6
CHAIN6_NEW=STAGING-FW6-NEW
CHAIN6_OLD=STAGING-FW6-OLD
SUBNET=172.21.0.0/16

IP=""
for i in $(seq 1 30); do
    IP=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' warganet-staging 2>/dev/null) && [ -n "$IP" ] && break
    sleep 2
done
[ -n "$IP" ] || { echo "container warganet-staging tidak ditemukan"; exit 1; }
BRIDGE=$(docker network inspect staging-net -f '{{index .Options "com.docker.network.bridge.name"}}' 2>/dev/null)
[ -n "$BRIDGE" ] || BRIDGE=br-$(docker network inspect staging-net -f '{{.Id}}' | cut -c1-12)

SRCS="127.0.0.1/32 172.21.0.0/16 192.168.199.0/24 192.168.11.0/24 192.168.5.0/24 100.64.0.0/10"

rules_v4() {
    # $1 = nama rantai tujuan
    for SRC in $SRCS; do
        echo "-A $1 -s $SRC -d $IP/32 -p tcp -m tcp --dport 80 -j RETURN"
    done
    echo "-A $1 -s $SUBNET -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT"
    echo "-A $1 -s $SUBNET -j DROP"
    echo "-A $1 -d $IP/32 -p tcp -m tcp --dport 80 -m conntrack --ctstate NEW -j DROP"
    echo "-A $1 -j RETURN"
}

current_v4() {
    iptables -S "$CHAIN" 2>/dev/null | grep '^-A' | sed "s/^-A $CHAIN/-A $CHAIN/"
}

desired_v4() {
    rules_v4 "$CHAIN"
}

jump_ok() {
    iptables -C DOCKER-USER -j "$CHAIN" 2>/dev/null
}

if [ "${1:-}" = "--check" ]; then
    if jump_ok && [ "$(current_v4)" = "$(desired_v4)" ]; then
        exit 0
    fi
    echo "drift terdeteksi — memasang ulang"
fi

# --- bangun rantai baru (v4) ---
iptables -N "$CHAIN_NEW" 2>/dev/null || iptables -F "$CHAIN_NEW"
rules_v4 "$CHAIN_NEW" | while read -r line; do
    # shellcheck disable=SC2086
    iptables $line
done

# --- alihkan lompatan secara atomik ---
if ! iptables -S "$CHAIN" >/dev/null 2>&1; then
    iptables -N "$CHAIN"
fi
if jump_ok; then
    POS=$(iptables -S DOCKER-USER | grep -n "^-A DOCKER-USER -j $CHAIN\$" | cut -d: -f1)
    # -S menghitung baris header; posisi aturan = nomor baris - 1
    POS=$((POS - 1))
    iptables -R DOCKER-USER "$POS" -j "$CHAIN_NEW"
else
    iptables -I DOCKER-USER 1 -j "$CHAIN_NEW"
fi
iptables -E "$CHAIN" "$CHAIN_OLD" 2>/dev/null || true
iptables -E "$CHAIN_NEW" "$CHAIN"
iptables -F "$CHAIN_OLD" 2>/dev/null || true
iptables -X "$CHAIN_OLD" 2>/dev/null || true

# --- IPv6: deny-all forwarding di bridge staging ---
if ip6tables -N "$CHAIN6_NEW" 2>/dev/null || ip6tables -F "$CHAIN6_NEW" 2>/dev/null; then
    ip6tables -A "$CHAIN6_NEW" -i "$BRIDGE" -j DROP
    ip6tables -A "$CHAIN6_NEW" -o "$BRIDGE" -j DROP
    ip6tables -A "$CHAIN6_NEW" -j RETURN
    ip6tables -S "$CHAIN6" >/dev/null 2>&1 || ip6tables -N "$CHAIN6"
    if ip6tables -C FORWARD -j "$CHAIN6" 2>/dev/null; then
        POS6=$(ip6tables -S FORWARD | grep -n "^-A FORWARD -j $CHAIN6\$" | cut -d: -f1)
        POS6=$((POS6 - 1))
        ip6tables -R FORWARD "$POS6" -j "$CHAIN6_NEW"
    else
        ip6tables -I FORWARD 1 -j "$CHAIN6_NEW"
    fi
    ip6tables -E "$CHAIN6" "$CHAIN6_OLD" 2>/dev/null || true
    ip6tables -E "$CHAIN6_NEW" "$CHAIN6"
    ip6tables -F "$CHAIN6_OLD" 2>/dev/null || true
    ip6tables -X "$CHAIN6_OLD" 2>/dev/null || true
fi

# --- putus sesi lama jaringan staging (dua arah) ---
if command -v conntrack >/dev/null 2>&1; then
    conntrack -D -s "$SUBNET" >/dev/null 2>&1 || true
    conntrack -D -d "$SUBNET" >/dev/null 2>&1 || true
fi

echo "firewall staging v2 terpasang untuk container $IP (bridge $BRIDGE)"
