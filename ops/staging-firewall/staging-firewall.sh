#!/bin/sh
# staging-firewall v4 — firewall container warganet-staging.
#
# v4 menjawab sisa audit 7409631844 atas v3 (keputusan owner
# 4 Des 2026, paket sesuai rekomendasi):
# 1. ADOPSI pada jalur pemulihan crash (menutup cacat P3b yang
#    terbukti lewat uji injeksi atas v3): memperbaiki kematian di
#    tengah swap TIDAK lagi melewati keadaan 0 lompatan. Lompatan
#    ke rantai NEW hanya disisipkan SETELAH NEW lengkap, jadi NEW
#    yang dirujuk lompatan selalu lengkap: bila isinya kanonis
#    untuk IP container saat ini, NEW langsung diadopsi (rename)
#    tanpa menghapus lompatan yang sedang berlaku; bila basi,
#    lompatan ke rantai kanonis dipasang DULU (dua lompatan sama-
#    sama menegakkan kebijakan) sebelum NEW dibuang.
# 2. GUARD BOOT: aturan DROP FORWARD untuk subnet staging tepat
#    sesudah lompatan DOCKER-USER, dipasang unit
#    staging-fw-guard.service (Before=docker.service) dan dijaga
#    skrip ini — menutup jendela boot saat container menyala
#    sebelum rantai staging terpasang. Catatan cakupan: lalu
#    lintas subnet yang lolos dari STAGING-FW hanyalah RETURN
#    tepercaya (sumber bukan subnet) dan ACCEPT ESTABLISHED yang
#    terminal di dalam rantai, jadi guard hanya efektif persis
#    pada jendela tanpa lompatan — sesuai rancangan.
# 3. Rantai STAGING-IN di INPUT: container staging tidak lagi
#    bebas menjangkau listener host (sshd, docker-proxy, dsb.) —
#    koneksi baru dari subnet staging ke host DITOLAK kecuali
#    tcp/3306 (MariaDB, memang by design); ESTABLISHED diterima.
# 4. Timer self-heal diperpendek jadi 15 detik (unit terpisah).
#
# Warisan v3 yang dipertahankan: serialisasi flock untuk SEMUA
# jalur; lompatan deklaratif tepat satu per rantai; bangun di
# nama sementara lalu rename (rujukan ikut); flush conntrack
# subnet sesudah pemasangan; verifikasi akhir di bawah kunci.
set -u
CHAIN=STAGING-FW
CHAIN_NEW=STAGING-FW-NEW
CHAIN_OLD=STAGING-FW-OLD
CHAIN6=STAGING-FW6
CHAIN6_NEW=STAGING-FW6-NEW
CHAIN6_OLD=STAGING-FW6-OLD
CHAININ=STAGING-IN
CHAININ_NEW=STAGING-IN-NEW
CHAININ_OLD=STAGING-IN-OLD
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

rules_v6() {
    echo "-A $1 -i $BRIDGE -j DROP"
    echo "-A $1 -o $BRIDGE -j DROP"
    echo "-A $1 -j RETURN"
}

rules_in() {
    echo "-A $1 -s $SUBNET -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT"
    echo "-A $1 -s $SUBNET -p tcp -m tcp --dport 3306 -m conntrack --ctstate NEW -j ACCEPT"
    echo "-A $1 -s $SUBNET -j DROP"
    echo "-A $1 -j RETURN"
}

build_chain() {
    # $1 = tabel (iptables|ip6tables), $2 = nama rantai baru,
    # $3 = fungsi rules
    "$1" -N "$2"
    "$3" "$2" | while read -r line; do
        # shellcheck disable=SC2086
        "$1" $line
    done
}

# swap_chain TABEL INDUK RANTAI NEW OLD FUNGSI_RULES
# Menegakkan: tepat satu lompatan INDUK -> RANTAI berisi rules
# kanonis. Jalur adopsi menutup jendela 0-lompatan P3b.
swap_chain() {
    _T=$1; _P=$2; _C=$3; _N=$4; _O=$5; _R=$6
    # --- adopsi / pemulihan crash ---
    if "$_T" -C "$_P" -j "$_N" 2>/dev/null; then
        if [ "$("$_T" -S "$_N" 2>/dev/null | grep '^-A')" = "$($_R "$_N")" ]; then
            # NEW lengkap + kanonis dan sedang menegakkan: adopsi.
            while "$_T" -D "$_P" -j "$_C" 2>/dev/null; do :; done
            while "$_T" -D "$_P" -j "$_O" 2>/dev/null; do :; done
            "$_T" -F "$_O" 2>/dev/null || true
            "$_T" -X "$_O" 2>/dev/null || true
            "$_T" -E "$_C" "$_O" 2>/dev/null || true
            "$_T" -E "$_N" "$_C"
            "$_T" -F "$_O" 2>/dev/null || true
            "$_T" -X "$_O" 2>/dev/null || true
            return 0
        fi
        # NEW basi: tegakkan rantai kanonis DULU, baru buang NEW.
        "$_T" -S "$_C" >/dev/null 2>&1 || "$_T" -N "$_C"
        "$_T" -C "$_P" -j "$_C" 2>/dev/null || "$_T" -I "$_P" 1 -j "$_C"
        while "$_T" -D "$_P" -j "$_N" 2>/dev/null; do :; done
        "$_T" -F "$_N" 2>/dev/null || true
        "$_T" -X "$_N" 2>/dev/null || true
    else
        # NEW tidak dirujuk: aman dibuang bila ada sisa.
        "$_T" -F "$_N" 2>/dev/null || true
        "$_T" -X "$_N" 2>/dev/null || true
    fi
    # --- bersihkan OLD (tidak dirujuk pada keadaan sehat) ---
    while "$_T" -D "$_P" -j "$_O" 2>/dev/null; do :; done
    "$_T" -F "$_O" 2>/dev/null || true
    "$_T" -X "$_O" 2>/dev/null || true
    # --- bangun NEW, alihkan, rename ---
    build_chain "$_T" "$_N" "$_R"
    "$_T" -S "$_C" >/dev/null 2>&1 || "$_T" -N "$_C"
    "$_T" -I "$_P" 1 -j "$_N"
    while "$_T" -D "$_P" -j "$_C" 2>/dev/null; do :; done
    while "$_T" -D "$_P" -j "$_O" 2>/dev/null; do :; done
    "$_T" -E "$_C" "$_O" 2>/dev/null || true
    "$_T" -E "$_N" "$_C"
    "$_T" -F "$_O" 2>/dev/null || true
    "$_T" -X "$_O" 2>/dev/null || true
}

guard_count() {
    iptables -S FORWARD 2>/dev/null | grep -c "^-A FORWARD -s $SUBNET -j DROP\$"
}

guard_pos_ok() {
    # guard harus tepat sesudah lompatan DOCKER-USER di FORWARD
    _du=$(iptables -S FORWARD 2>/dev/null | grep -n '^-A FORWARD -j DOCKER-USER$' | head -1 | cut -d: -f1)
    _gd=$(iptables -S FORWARD 2>/dev/null | grep -n "^-A FORWARD -s $SUBNET -j DROP\$" | head -1 | cut -d: -f1)
    [ -n "$_du" ] && [ -n "$_gd" ] && [ "$_gd" = "$((_du + 1))" ]
}

ensure_guard() {
    while iptables -D FORWARD -s "$SUBNET" -j DROP 2>/dev/null; do :; done
    _du=$(iptables -S FORWARD 2>/dev/null | grep -n '^-A FORWARD -j DOCKER-USER$' | head -1 | cut -d: -f1)
    if [ -n "$_du" ]; then
        # baris -S ke-n = aturan ke-(n-1); sisipkan pada posisi aturan _du
        # (= tepat sesudah lompatan DOCKER-USER)
        iptables -I FORWARD "$_du" -s "$SUBNET" -j DROP
    else
        iptables -A FORWARD -s "$SUBNET" -j DROP
    fi
}

check_ok() {
    [ "$(iptables -S DOCKER-USER 2>/dev/null | grep -c "^-A DOCKER-USER -j $CHAIN\$")" = "1" ] || return 1
    [ "$(iptables -S "$CHAIN" 2>/dev/null | grep '^-A')" = "$(rules_v4 "$CHAIN")" ] || return 1
    ip6tables -S "$CHAIN6" >/dev/null 2>&1 || return 1
    [ "$(ip6tables -S "$CHAIN6" 2>/dev/null | grep '^-A')" = "$(rules_v6 "$CHAIN6")" ] || return 1
    ip6tables -C FORWARD -j "$CHAIN6" 2>/dev/null || return 1
    [ "$(iptables -S INPUT 2>/dev/null | grep -c "^-A INPUT -j $CHAININ\$")" = "1" ] || return 1
    [ "$(iptables -S "$CHAININ" 2>/dev/null | grep '^-A')" = "$(rules_in "$CHAININ")" ] || return 1
    [ "$(guard_count)" = "1" ] || return 1
    guard_pos_ok || return 1
    return 0
}

if [ "${1:-}" = "--check" ]; then
    if check_ok; then
        exit 0
    fi
    echo "drift terdeteksi — memasang ulang"
fi

swap_chain iptables DOCKER-USER "$CHAIN" "$CHAIN_NEW" "$CHAIN_OLD" rules_v4
swap_chain ip6tables FORWARD "$CHAIN6" "$CHAIN6_NEW" "$CHAIN6_OLD" rules_v6
swap_chain iptables INPUT "$CHAININ" "$CHAININ_NEW" "$CHAININ_OLD" rules_in
ensure_guard

# --- putus sesi lama jaringan staging (dua arah) ---
if command -v conntrack >/dev/null 2>&1; then
    conntrack -D -s "$SUBNET" >/dev/null 2>&1 || true
    conntrack -D -d "$SUBNET" >/dev/null 2>&1 || true
fi

# --- verifikasi akhir di bawah kunci yang sama ---
if check_ok; then
    echo "firewall staging v4 terpasang untuk container $IP (bridge $BRIDGE)"
    exit 0
fi
echo "GAGAL: keadaan sesudah pemasangan tidak sesuai kebijakan"
exit 2
