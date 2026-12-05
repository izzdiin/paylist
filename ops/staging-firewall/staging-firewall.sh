#!/bin/sh
# staging-firewall v6 — firewall container warganet-staging.
#
# v6 menjawab source-review audit 7427573597 atas v5:
# A. swap_chain ditulis ulang survivor-first: rantai DIRUJUK
#    yang tervalidasi selalu dipertahankan; rantai aktif tidak
#    pernah dihapus sebelum pengganti tervalidasi dirujuk.
#    Keadaan interupsi di titik mana pun (termasuk sesudah
#    redirect ke OLD) konvergen pada lari berikutnya.
# B. check_ok menegakkan JUMLAH lompatan eksak per induk dan
#    PRESEDENSI EFEKTIF: aturan sebelum lompatan staging yang
#    dapat mencocoki lalu lintas staging tidak boleh ACCEPT/
#    RETURN, dan lompatan ke rantai lain diperiksa isinya
#    (satu tingkat) dengan filter kecocokan yang sama.
# C. rules_in: ACCEPT 3306 dibatasi destinasi DB eksplisit
#    172.21.0.1/32 (DB_HOST staging).
# D. Nama bridge dicatat ke /etc/staging-fw/bridge untuk
#    guard boot (docker belum tentu hidup saat guard jalan).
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
    echo "-A $1 -s $SUBNET -d 172.21.0.1/32 -p tcp -m tcp --dport 3306 -m conntrack --ctstate NEW -j ACCEPT"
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
# Invariant v6: pada SETIAP saat, induk merujuk minimal satu
# rantai tervalidasi ATAU rantai yang sedang menegakkan; rantai
# yang dirujuk tidak pernah dihapus sebelum pengganti
# tervalidasi dirujuk lebih dulu. Survivor-first:
#  1. Bila ada rantai dirujuk yang tervalidasi (prioritas
#     C > OLD > NEW), pertahankan dia: buang rujukan lain,
#     konvergenkan namanya ke C, buang sisa tak dirujuk.
#  2. Bila tidak ada, bangun pengganti di nama scratch yang
#     TIDAK dirujuk (NEW, OLD, atau C-TMP), validasi, rujuk
#     induk kepadanya, BARU buang rujukan + rantai lama dan
#     rename ke C. Nama TMP menjamin selalu ada scratch bebas
#     kecuali TMP sendiri dirujuk secara patologis (menyerah
#     fail-closed tanpa menyentuh kebijakan).
swap_chain() {
    _T=$1; _P=$2; _C=$3; _N=$4; _O=$5; _R=$6; _M="${_C}-TMP"
    _S=""
    for _K in "$_C" "$_O" "$_N"; do
        if "$_T" -C "$_P" -j "$_K" 2>/dev/null && validate_chain "$_T" "$_K" "$_R"; then _S="$_K"; break; fi
    done
    if [ -n "$_S" ]; then
        for _K in "$_C" "$_O" "$_N"; do
            [ "$_K" != "$_S" ] && del_jumps "$_T" "$_P" "$_K"
        done
        if [ "$_S" != "$_C" ]; then
            drop_chain "$_T" "$_C"
            "$_T" -E "$_S" "$_C" || die "rename survivor $_S -> $_C gagal"
        fi
        for _K in "$_O" "$_N" "$_M"; do drop_chain "$_T" "$_K"; done
        return 0
    fi
    _B=""
    for _K in "$_N" "$_O" "$_M"; do
        if ! "$_T" -C "$_P" -j "$_K" 2>/dev/null; then _B="$_K"; break; fi
    done
    [ -n "$_B" ] || die "tidak ada nama scratch bebas untuk $_C; kebijakan dibiarkan"
    drop_chain "$_T" "$_B"
    build_chain "$_T" "$_B" "$_R" || die "bangun pengganti $_C gagal; rujukan lama dibiarkan"
    "$_T" -I "$_P" 1 -j "$_B" || die "lompatan ke pengganti $_C gagal"
    for _K in "$_C" "$_O" "$_N"; do
        [ "$_K" != "$_B" ] && del_jumps "$_T" "$_P" "$_K"
    done
    for _K in "$_C" "$_O" "$_N"; do
        [ "$_K" != "$_B" ] && drop_chain "$_T" "$_K"
    done
    if [ "$_B" != "$_C" ]; then
        "$_T" -E "$_B" "$_C" || die "rename pengganti $_B -> $_C gagal"
    fi
    [ "$_B" != "$_M" ] && drop_chain "$_T" "$_M"
    return 0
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

jump_count() { # TABEL INDUK RANTAI — jumlah lompatan persis
    "$1" -S "$2" 2>/dev/null | grep '^-A' | grep -c -- "-j $3\$"
}

# may_match_staging BARIS — dapatkah aturan ini mencocoki lalu
# lintas staging (bridge/SUBNET)? Konservatif: aturan tanpa
# pembatas -i/-o bridge lain dan tanpa -s asing dianggap dapat.
may_match_staging() {
    case "$1" in
        *" -i "*)
            case "$1" in *" -i $BRIDGE "*) : ;; *) return 1 ;; esac ;;
    esac
    case "$1" in
        *" -o "*)
            case "$1" in *" -o $BRIDGE "*) : ;; *) return 1 ;; esac ;;
    esac
    case "$1" in
        *" -s "*)
            _ms=$(echo "$1" | sed -n 's/.* -s \([^ ]*\).*/\1/p')
            case "$_ms" in
                "$SUBNET"|"0.0.0.0/0"|"::/0") : ;;
                *) return 1 ;;
            esac ;;
    esac
    return 0
}

# precedence_ok TABEL INDUK RANTAI — sebelum lompatan staging:
# tidak ada aturan pencocok-staging ber-target ACCEPT/RETURN,
# dan lompatan ke rantai lain tidak boleh memuat ACCEPT
# pencocok-staging sebelum DROP di dalam rantai itu.
precedence_ok() {
    _pt=$1; _pp=$2; _pc=$3
    _pf=$(mktemp /run/fw-prec.XXXXXX) || return 1
    "$_pt" -S "$_pp" 2>/dev/null | grep '^-A' > "$_pf"
    _pok=0
    while IFS= read -r _pline; do
        case "$_pline" in
            *" -j $_pc") _pok=1; break ;;
        esac
        may_match_staging "$_pline" || continue
        _ptg=$(echo "$_pline" | sed -n 's/.* -j \([^ ]*\).*/\1/p')
        case "$_ptg" in
            ACCEPT|RETURN) _pok=0; break ;;
            DROP|LOG|NFLOG|MARK|CONNMARK|CT) : ;;
            *) # lompatan ke rantai lain: periksa isinya
                _cf=$(mktemp /run/fw-prec-c.XXXXXX) || { _pok=0; break; }
                "$_pt" -S "$_ptg" 2>/dev/null | grep '^-A' > "$_cf"
                _cbad=0
                while IFS= read -r _cline; do
                    may_match_staging "$_cline" || continue
                    _ctg=$(echo "$_cline" | sed -n 's/.* -j \([^ ]*\).*/\1/p')
                    case "$_ctg" in
                        ACCEPT|RETURN) _cbad=1; break ;;
                        DROP) break ;;
                        *) : ;;
                    esac
                done < "$_cf"
                rm -f "$_cf"
                [ "$_cbad" = "1" ] && { _pok=0; break; }
                ;;
        esac
    done < "$_pf"
    rm -f "$_pf"
    [ "$_pok" = "1" ]
}

check_ok() {
    validate_chain iptables "$CHAIN" rules_v4 || return 1
    [ "$(jump_count iptables "$PARENT4" "$CHAIN")" = "1" ] || return 1
    [ "$(iptables -S "$PARENT4" 2>/dev/null | grep '^-A' | head -1)" = "-A $PARENT4 -j $CHAIN" ] || return 1
    validate_chain ip6tables "$CHAIN6" rules_v6 || return 1
    [ "$(jump_count ip6tables "$PARENT6" "$CHAIN6")" = "1" ] || return 1
    precedence_ok ip6tables "$PARENT6" "$CHAIN6" || return 1
    validate_chain iptables "$CHAININ" rules_in || return 1
    [ "$(jump_count iptables "$PARENTIN" "$CHAININ")" = "1" ] || return 1
    precedence_ok iptables "$PARENTIN" "$CHAININ" || return 1
    validate_chain ip6tables "$CHAININ6" rules_in6 || return 1
    [ "$(jump_count ip6tables "$PARENTIN6" "$CHAININ6")" = "1" ] || return 1
    precedence_ok ip6tables "$PARENTIN6" "$CHAININ6" || return 1
    [ "$(guard_count)" = "1" ] || return 1
    guard_pos_ok || return 1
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
    mkdir -p /etc/staging-fw && printf "%s\n" "$BRIDGE" > /etc/staging-fw/bridge
    echo "firewall staging v6 terpasang untuk container $IP (bridge $BRIDGE)"
    exit 0
fi
echo "GAGAL: keadaan sesudah pemasangan tidak sesuai kebijakan"
exit 2
