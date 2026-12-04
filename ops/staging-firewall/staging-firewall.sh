#!/bin/sh
# staging-firewall v3 — firewall container warganet-staging.
#
# v3 memperbaiki cacat v2 yang terbukti saat uji reboot 4 Des 2026:
# pemasangan boot (staging-egress.service) dan timer self-heal
# berjalan BERSAMAAN tanpa kunci — dua pemasangan saling sela,
# lompatan DOCKER-USER tergandakan, isi rantai tercampur, dan
# perhitungan posisi -R v2 runtuh pada lompatan ganda
# ("Illegal number"). Perbaikan v3:
# - SEMUA jalur (install penuh + --check) diserialkan flock.
# - Lompatan dikelola deklaratif: hapus SEMUA lompatan ke rantai
#   staging, lalu pasang tepat SATU. Tanpa aritmetika posisi -R.
# - Rantai dibangun di nama sementara, dirujuk lompatan tunggal,
#   lalu diganti nama ke nama kanonis (rujukan ikut berganti) —
#   jendela tanpa kebijakan tidak ada; kegagalan di tengah
#   meninggalkan rantai lama tetap berlaku (fail-closed).
# - --check memverifikasi: tepat satu lompatan, isi rantai v4
#   persis, rantai v6 ada + dirujuk. Menyimpang -> pasang ulang
#   (di bawah kunci yang sama).
#
# Kebijakan: rantai khusus STAGING-FW/STAGING-FW6; DOCKER-USER
# hanya menerima satu aturan lompat. Sesudah pemasangan, entri
# conntrack jaringan staging dibuang supaya sesi egress lama
# tidak lestari lewat aturan ESTABLISHED.
set -u
CHAIN=STAGING-FW
CHAIN_NEW=STAGING-FW-NEW
CHAIN_OLD=STAGING-FW-OLD
CHAIN6=STAGING-FW6
CHAIN6_NEW=STAGING-FW6-NEW
CHAIN6_OLD=STAGING-FW6-OLD
SUBNET=172.21.0.0/16
LOCK=/run/staging-firewall.lock

exec 9>"$LOCK"
flock -w 60 9 || { echo "tidak dapat kunci $LOCK"; exit 1; }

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
    iptables -S "$CHAIN" 2>/dev/null | grep '^-A'
}

jump_count() {
    iptables -S DOCKER-USER 2>/dev/null | grep -c "^-A DOCKER-USER -j $CHAIN\$"
}

check_ok() {
    [ "$(jump_count)" = "1" ] || return 1
    [ "$(current_v4)" = "$(rules_v4 "$CHAIN")" ] || return 1
    ip6tables -S "$CHAIN6" >/dev/null 2>&1 || return 1
    ip6tables -C FORWARD -j "$CHAIN6" 2>/dev/null || return 1
    return 0
}

if [ "${1:-}" = "--check" ]; then
    if check_ok; then
        exit 0
    fi
    echo "drift terdeteksi — memasang ulang"
fi

# --- bersihkan sisa rantai sementara dari run sebelumnya ---
# Lompatan ke rantai kanonis TIDAK disentuh di sini (menjaga tidak
# ada jendela tanpa kebijakan); lompatan ke nama sementara hanya
# ada bila run terdahulu mati di tengah — menghapusnya adalah
# jalur pemulihan crash.
for T in "$CHAIN_NEW" "$CHAIN_OLD"; do
    while iptables -D DOCKER-USER -j "$T" 2>/dev/null; do :; done
done
iptables -F "$CHAIN_OLD" 2>/dev/null || true
iptables -X "$CHAIN_OLD" 2>/dev/null || true
iptables -F "$CHAIN_NEW" 2>/dev/null || true
iptables -X "$CHAIN_NEW" 2>/dev/null || true

# --- bangun rantai baru (v4), alihkan, lalu rapikan ---
iptables -N "$CHAIN_NEW"
rules_v4 "$CHAIN_NEW" | while read -r line; do
    # shellcheck disable=SC2086
    iptables $line
done
iptables -S "$CHAIN" >/dev/null 2>&1 || iptables -N "$CHAIN"
iptables -I DOCKER-USER 1 -j "$CHAIN_NEW"
while iptables -D DOCKER-USER -j "$CHAIN" 2>/dev/null; do :; done
while iptables -D DOCKER-USER -j "$CHAIN_OLD" 2>/dev/null; do :; done
iptables -E "$CHAIN" "$CHAIN_OLD" 2>/dev/null || true
iptables -E "$CHAIN_NEW" "$CHAIN"
iptables -F "$CHAIN_OLD" 2>/dev/null || true
iptables -X "$CHAIN_OLD" 2>/dev/null || true

# --- IPv6: deny-all forwarding di bridge staging ---
for T in "$CHAIN6_NEW" "$CHAIN6_OLD"; do
    while ip6tables -D FORWARD -j "$T" 2>/dev/null; do :; done
done
ip6tables -F "$CHAIN6_OLD" 2>/dev/null || true
ip6tables -X "$CHAIN6_OLD" 2>/dev/null || true
ip6tables -F "$CHAIN6_NEW" 2>/dev/null || true
ip6tables -X "$CHAIN6_NEW" 2>/dev/null || true
ip6tables -N "$CHAIN6_NEW"
ip6tables -A "$CHAIN6_NEW" -i "$BRIDGE" -j DROP
ip6tables -A "$CHAIN6_NEW" -o "$BRIDGE" -j DROP
ip6tables -A "$CHAIN6_NEW" -j RETURN
ip6tables -S "$CHAIN6" >/dev/null 2>&1 || ip6tables -N "$CHAIN6"
ip6tables -I FORWARD 1 -j "$CHAIN6_NEW"
while ip6tables -D FORWARD -j "$CHAIN6" 2>/dev/null; do :; done
while ip6tables -D FORWARD -j "$CHAIN6_OLD" 2>/dev/null; do :; done
ip6tables -E "$CHAIN6" "$CHAIN6_OLD" 2>/dev/null || true
ip6tables -E "$CHAIN6_NEW" "$CHAIN6"
ip6tables -F "$CHAIN6_OLD" 2>/dev/null || true
ip6tables -X "$CHAIN6_OLD" 2>/dev/null || true

# --- putus sesi lama jaringan staging (dua arah) ---
if command -v conntrack >/dev/null 2>&1; then
    conntrack -D -s "$SUBNET" >/dev/null 2>&1 || true
    conntrack -D -d "$SUBNET" >/dev/null 2>&1 || true
fi

# --- verifikasi akhir di bawah kunci yang sama ---
if check_ok; then
    echo "firewall staging v3 terpasang untuk container $IP (bridge $BRIDGE)"
    exit 0
fi
echo "GAGAL: keadaan sesudah pemasangan tidak sesuai kebijakan"
exit 2
