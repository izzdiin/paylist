#!/bin/sh
# staging-firewall v5 — firewall container warganet-staging.
#
# v5 menjawab P1 audit 7416938417 atas v4:
# 1. SEMUA operasi mutasi di jalur bangun TERCEK. build_chain
#    berhenti pada kegagalan pertama; rantai baru hanya dirujuk
#    lompatan SESUDAH isinya terverifikasi persis kanonis
#    (validate_chain). Kegagalan di titik mana pun membuang
#    rantai sementara dan membiarkan kebijakan aktif utuh —
#    skrip keluar nonzero, tidak pernah setengah terpasang.
# 2. Jalur pemulihan NEW basi tidak lagi bisa menunjuk rantai
#    kosong: rantai pengganti dibangun + divalidasi di nama OLD
#    (tidak dirujuk pada keadaan sehat) dan lompatan dialihkan
#    ke rantai tervalidasi itu sebelum NEW dibuang.
# 3. check_ok memeriksa PRESEDENSI, bukan hanya isi: lompatan
#    staging harus menjadi aturan pertama di DOCKER-USER dan
#    INPUT (v4) serta INPUT v6; lompatan FW6 mendahului setiap
#    ACCEPT/RETURN di FORWARD v6; di FORWARD v4 hanya lompatan
#    DOCKER-USER yang boleh mendahului guard.
# 4. ensure_guard menyisipkan guard baru pada posisinya SEBELUM
#    menghapus salinan lama (menghapus per nomor baris dari
#    bawah); kegagalan sisip membiarkan guard lama utuh.
# 5. Rantai STAGING-IN6 (ip6tables INPUT): semua lalu lintas
#    dari bridge staging ke host v6 di-DROP — simetris IN v4.
#
# Warisan v3/v4 yang dipertahankan: serialisasi flock semua
# jalur; lompatan deklaratif tepat satu; rename mengikuti
# rujukan; guard boot + posisi guard; STAGING-IN; flush
# conntrack subnet sesudah pemasangan; verifikasi akhir di
# bawah kunci yang sama.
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
CHAININ6=STAGING-IN6
CHAININ6_NEW=STAGING-IN6-NEW
CHAININ6_OLD=STAGING-IN6-OLD
PARENT4=DOCKER-USER
PARENT6=FORWARD
PARENTIN=INPUT
PARENTIN6=INPUT
SUBNET=172.21.0.0/16
LOCK=/run/staging-firewall.lock

die() { echo "GAGAL: $*" >&2; exit 2; }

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

rules_in6() {
    echo "-A $1 -i $BRIDGE -j DROP"
    echo "-A $1 -j RETURN"
}

# validate_chain TABEL RANTAI FUNGSI_RULES — isi persis kanonis?
validate_chain() {
    [ "$("$1" -S "$2" 2>/dev/null | grep '^-A')" = "$("$3" "$2")" ]
}

# build_chain TABEL RANTAI FUNGSI_RULES — bangun TERCEK +
# validasi; gagal => rantai dibuang, return 1.
# CATATAN: variabel lokal bernama _b* — shell POSIX berbagi
# ruang variabel antar-fungsi; awalan berbeda per fungsi itu
# wajib (tabrakan _N antara swap_chain dan build_chain pernah
# menggagalkan jalur basi pada rehearsal v5 pertama).
build_chain() {
    _bt=$1; _bn=$2; _br=$3
    "$_bt" -N "$_bn" 2>/dev/null || return 1
    _btmp=$(mktemp /run/fw-rules.XXXXXX) || return 1
    "$_br" "$_bn" > "$_btmp"
    _bfail=0
    while read -r _bline; do
        # shellcheck disable=SC2086
        "$_bt" $_bline || { _bfail=1; break; }
    done < "$_btmp"
    rm -f "$_btmp"
    if [ "$_bfail" = "1" ]; then
        "$_bt" -F "$_bn" 2>/dev/null || true
        "$_bt" -X "$_bn" 2>/dev/null || true
        return 1
    fi
    if ! validate_chain "$_bt" "$_bn" "$_br"; then
        "$_bt" -F "$_bn" 2>/dev/null || true
        "$_bt" -X "$_bn" 2>/dev/null || true
        return 1
    fi
    return 0
}

drop_chain() { # TABEL RANTAI — buang rantai tak dirujuk (best effort)
    "$1" -F "$2" 2>/dev/null || true
    "$1" -X "$2" 2>/dev/null || true
}

del_jumps() { # TABEL INDUK RANTAI — hapus semua lompatan ke RANTAI
    while "$1" -D "$2" -j "$3" 2>/dev/null; do :; done
}

# swap_chain TABEL INDUK RANTAI NEW OLD FUNGSI_RULES
# Invariant: lompatan hanya pernah menunjuk rantai yang
# terverifikasi kanonis pada pemasangan ini.
swap_chain() {
    _T=$1; _P=$2; _C=$3; _N=$4; _O=$5; _R=$6
    if "$_T" -C "$_P" -j "$_N" 2>/dev/null; then
        if validate_chain "$_T" "$_N" "$_R"; then
            # adopsi: NEW tervalidasi sedang menegakkan.
            del_jumps "$_T" "$_P" "$_C"
            del_jumps "$_T" "$_P" "$_O"
            drop_chain "$_T" "$_O"
            "$_T" -E "$_C" "$_O" 2>/dev/null || true
            "$_T" -E "$_N" "$_C" || die "rename adopsi $_N -> $_C gagal"
            drop_chain "$_T" "$_O"
            return 0
        fi
        # NEW basi/tidak valid: bangun pengganti tervalidasi di
        # nama OLD, alihkan lompatan ke sana, baru buang NEW.
        del_jumps "$_T" "$_P" "$_O"
        drop_chain "$_T" "$_O"
        build_chain "$_T" "$_O" "$_R" || die "bangun pengganti $_O gagal; kebijakan lama dibiarkan"
        "$_T" -I "$_P" 1 -j "$_O" || die "lompatan ke pengganti $_O gagal"
        del_jumps "$_T" "$_P" "$_N"
        drop_chain "$_T" "$_N"
        del_jumps "$_T" "$_P" "$_C"
        drop_chain "$_T" "$_C"
        "$_T" -E "$_O" "$_C" || die "rename pengganti $_O -> $_C gagal"
        return 0
    fi
    # NEW tidak dirujuk: buang sisa bila ada.
    drop_chain "$_T" "$_N"
    del_jumps "$_T" "$_P" "$_O"
    drop_chain "$_T" "$_O"
    # bangun + validasi NEW, baru alihkan lompatan.
    build_chain "$_T" "$_N" "$_R" || die "bangun $_N gagal; kebijakan aktif dibiarkan"
    "$_T" -S "$_C" >/dev/null 2>&1 || "$_T" -N "$_C" || die "siapkan $_C gagal"
    "$_T" -I "$_P" 1 -j "$_N" || die "lompatan ke $_N gagal"
    del_jumps "$_T" "$_P" "$_C"
    del_jumps "$_T" "$_P" "$_O"
    "$_T" -E "$_C" "$_O" 2>/dev/null || true
    "$_T" -E "$_N" "$_C" || die "rename $_N -> $_C gagal"
    drop_chain "$_T" "$_O"
}

guard_lines() { # nomor baris (-S) semua guard di FORWARD
    iptables -S FORWARD 2>/dev/null | grep -n "^-A FORWARD -s $SUBNET -j DROP\$" | cut -d: -f1
}

guard_count() { guard_lines | grep -c . ; }

guard_pos_ok() {
    _du=$(iptables -S FORWARD 2>/dev/null | grep -n '^-A FORWARD -j DOCKER-USER$' | head -1 | cut -d: -f1)
    _gd=$(guard_lines | head -1)
    [ -n "$_du" ] && [ -n "$_gd" ] && [ "$_gd" = "$((_du + 1))" ]
}

ensure_guard() {
    if [ "$(guard_count)" = "1" ] && guard_pos_ok; then
        return 0
    fi
    _du=$(iptables -S FORWARD 2>/dev/null | grep -n '^-A FORWARD -j DOCKER-USER$' | head -1 | cut -d: -f1)
    if [ -n "$_du" ]; then
        iptables -I FORWARD "$_du" -s "$SUBNET" -j DROP || die "sisip guard gagal; guard lama dibiarkan"
    else
        iptables -A FORWARD -s "$SUBNET" -j DROP || die "tambah guard gagal; guard lama dibiarkan"
    fi
    # buang salinan lain per nomor baris, dari bawah ke atas.
    _keep=$(guard_lines | head -1)
    for _ln in $(guard_lines | sort -rn); do
        if [ "$_ln" != "$_keep" ]; then
            iptables -D FORWARD "$((_ln - 1))" || die "buang guard duplikat baris $_ln gagal"
        fi
    done
    [ "$(guard_count)" = "1" ] && guard_pos_ok || die "guard tidak konvergen"
}

check_ok() {
    validate_chain iptables "$CHAIN" rules_v4 || return 1
    [ "$(iptables -S "$PARENT4" 2>/dev/null | grep '^-A' | head -1)" = "-A $PARENT4 -j $CHAIN" ] || return 1
    validate_chain ip6tables "$CHAIN6" rules_v6 || return 1
    # FW6 mendahului ACCEPT/RETURN pertama di FORWARD v6.
    _f6=$(ip6tables -S FORWARD 2>/dev/null | grep '^-A' | grep -n -e "-j $CHAIN6\$" -e '-j ACCEPT' -e '-j RETURN' | head -1)
    case "$_f6" in *"-j $CHAIN6"*) : ;; *) return 1 ;; esac
    validate_chain iptables "$CHAININ" rules_in || return 1
    [ "$(iptables -S "$PARENTIN" 2>/dev/null | grep '^-A' | head -1)" = "-A $PARENTIN -j $CHAININ" ] || return 1
    validate_chain ip6tables "$CHAININ6" rules_in6 || return 1
    [ "$(ip6tables -S "$PARENTIN6" 2>/dev/null | grep '^-A' | head -1)" = "-A $PARENTIN6 -j $CHAININ6" ] || return 1
    [ "$(guard_count)" = "1" ] || return 1
    guard_pos_ok || return 1
    # di FORWARD v4, di atas guard hanya boleh ada tepat satu
    # aturan -A: lompatan DOCKER-USER (baris -S: 1 = -P, maka
    # rentang 2..gd-1 harus memuat tepat 1 aturan -A).
    _gd=$(guard_lines | head -1)
    [ -n "$_gd" ] || return 1
    [ "$(iptables -S FORWARD 2>/dev/null | sed -n "2,$((_gd - 1))p" | grep -c '^-A')" = "1" ] || return 1
    return 0
}

# === MAIN ===
if [ "${1:-}" = "--check" ]; then
    if check_ok; then
        exit 0
    fi
    echo "drift terdeteksi — memasang ulang"
fi

swap_chain iptables "$PARENT4" "$CHAIN" "$CHAIN_NEW" "$CHAIN_OLD" rules_v4
swap_chain ip6tables "$PARENT6" "$CHAIN6" "$CHAIN6_NEW" "$CHAIN6_OLD" rules_v6
swap_chain iptables "$PARENTIN" "$CHAININ" "$CHAININ_NEW" "$CHAININ_OLD" rules_in
swap_chain ip6tables "$PARENTIN6" "$CHAININ6" "$CHAININ6_NEW" "$CHAININ6_OLD" rules_in6
ensure_guard

if command -v conntrack >/dev/null 2>&1; then
    conntrack -D -s "$SUBNET" >/dev/null 2>&1 || true
    conntrack -D -d "$SUBNET" >/dev/null 2>&1 || true
fi

if check_ok; then
    echo "firewall staging v5 terpasang untuk container $IP (bridge $BRIDGE)"
    exit 0
fi
echo "GAGAL: keadaan sesudah pemasangan tidak sesuai kebijakan"
exit 2
