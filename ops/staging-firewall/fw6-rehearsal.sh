#!/bin/bash
# Rehearsal SEC-FW v6 — rantai coretan TFW-* (fungsi diekstrak
# verbatim dari staging-firewall6.sh) + keadaan interupsi
# berulang yang dibangun tangan sesuai jejak algoritma lama.
set -u
cd /root
FUNCS=/root/fw6-funcs.sh
PASS=0; FAIL=0
ok()  { if [ "$1" = "0" ]; then echo "PASS: $2"; PASS=$((PASS+1)); else echo "FAIL: $2"; FAIL=$((FAIL+1)); fi }

{ echo 'die() { echo "GAGAL: $*" >&2; exit 2; }'; sed -n '/^rules_v4()/,/^# === MAIN ===/p' /root/staging-firewall-v6.sh | sed -e 's/DOCKER-USER/TFW-DU/g' -e 's/\bFORWARD\b/TFW-FWD/g'; } > "$FUNCS"
sed -i '/=== MAIN/d' "$FUNCS"

cat > /root/fw6-env.sh <<'ENV'
CHAIN=TFW-FW; CHAIN_NEW=TFW-FW-NEW; CHAIN_OLD=TFW-FW-OLD
CHAIN6=TFW-FW6; CHAIN6_NEW=TFW-FW6-NEW; CHAIN6_OLD=TFW-FW6-OLD
CHAININ=TFW-IN; CHAININ_NEW=TFW-IN-NEW; CHAININ_OLD=TFW-IN-OLD
CHAININ6=TFW-IN6; CHAININ6_NEW=TFW-IN6-NEW; CHAININ6_OLD=TFW-IN6-OLD
PARENT4=TFW-DU; PARENT6=TFW-FWD6; PARENTIN=TFW-PIN; PARENTIN6=TFW-PIN6
SUBNET=172.21.0.0/16
IP=172.21.0.2
BRIDGE=br-test000000
SRCS="127.0.0.1/32 172.21.0.0/16 192.168.199.0/24 192.168.11.0/24 192.168.5.0/24 100.64.0.0/10"
ENV

setup_parents() {
    for c in TFW-DU TFW-FWD6 TFW-PIN TFW-PIN6 TFW-FWD; do
        iptables -N $c 2>/dev/null || true
        ip6tables -N $c 2>/dev/null || true
    done
}
wipe_family() { # bersihkan satu keluarga v4 di TFW-DU
    for ch in TFW-FW TFW-FW-NEW TFW-FW-OLD TFW-FW-TMP; do
        while iptables -D TFW-DU -j $ch 2>/dev/null; do :; done
        iptables -F $ch 2>/dev/null; iptables -X $ch 2>/dev/null
    done
}
mkvalid() { # $1 tabel $2 rantai $3 fungsi — bangun isi kanonis
    $1 -N $2 2>/dev/null || true
    $1 -F $2 2>/dev/null
    ( . /root/fw6-env.sh; . "$FUNCS"; build_chain $1 $2 $3 ) >/dev/null 2>&1 || true
    # build_chain membuat rantai baru; bila sudah ada, isi manual:
    if ! ( . /root/fw6-env.sh; . "$FUNCS"; validate_chain $1 $2 $3 ) 2>/dev/null; then
        $1 -F $2 2>/dev/null
        ( . /root/fw6-env.sh; . "$FUNCS"; $3 $2 ) | while read -r line; do $1 $line || true; done
    fi
}
mkbad() { # rantai dengan isi TIDAK kanonis
    $1 -N $2 2>/dev/null || true
    $1 -F $2 2>/dev/null
    $1 -A $2 -j RETURN 2>/dev/null || true
}
run_swap() {
    ( . /root/fw6-env.sh; . "$FUNCS"; swap_chain iptables TFW-DU TFW-FW TFW-FW-NEW TFW-FW-OLD rules_v4 ) >/dev/null 2>&1
}
converged() { # tepat 1 lompatan, ke TFW-FW, isinya kanonis
    [ "$(iptables -S TFW-DU | grep -c '^-A')" = "1" ] || return 1
    iptables -C TFW-DU -j TFW-FW 2>/dev/null || return 1
    ( . /root/fw6-env.sh; . "$FUNCS"; validate_chain iptables TFW-FW rules_v4 ) 2>/dev/null
}

setup_parents

# T1: interupsi sesudah redirect ke OLD — lompatan ke OLD
# (valid) DAN ke NEW (basi, dirujuk), CANON tidak ada.
wipe_family
mkvalid iptables TFW-FW-OLD rules_v4; mkbad iptables TFW-FW-NEW
iptables -A TFW-DU -j TFW-FW-OLD; iptables -A TFW-DU -j TFW-FW-NEW
( . /root/fw6-env.sh; . "$FUNCS"; validate_chain iptables TFW-FW-OLD rules_v4 ) 2>/dev/null
ok $? "T1 keadaan awal: OLD dirujuk + valid (kebijakan menegakkan)"
run_swap; ok $? "T1 swap dari keadaan redirect-ke-OLD berjalan"
converged; ok $? "T1 konvergen: 1 lompatan ke rantai kanonis"

# T2: hanya OLD valid yang dirujuk.
wipe_family
mkvalid iptables TFW-FW-OLD rules_v4
iptables -A TFW-DU -j TFW-FW-OLD
run_swap; converged; ok $? "T2 konvergen dari OLD-saja"

# T3: NEW valid dirujuk; CANON basi dirujuk; OLD basi ada.
wipe_family
mkvalid iptables TFW-FW-NEW rules_v4; mkbad iptables TFW-FW; mkbad iptables TFW-FW-OLD
iptables -A TFW-DU -j TFW-FW; iptables -A TFW-DU -j TFW-FW-NEW
run_swap; converged; ok $? "T3 konvergen: survivor NEW diadopsi"

# T4: semua dirujuk basi (CANON+OLD), NEW bebas -> scratch NEW.
wipe_family
mkbad iptables TFW-FW; mkbad iptables TFW-FW-OLD
iptables -A TFW-DU -j TFW-FW; iptables -A TFW-DU -j TFW-FW-OLD
run_swap; converged; ok $? "T4 konvergen lewat scratch (semua dirujuk basi)"

# T5: CANON+OLD+NEW semua dirujuk dan basi -> scratch TMP.
wipe_family
mkbad iptables TFW-FW; mkbad iptables TFW-FW-OLD; mkbad iptables TFW-FW-NEW
iptables -A TFW-DU -j TFW-FW; iptables -A TFW-DU -j TFW-FW-OLD; iptables -A TFW-DU -j TFW-FW-NEW
run_swap; converged; ok $? "T5 konvergen lewat scratch TMP"

# T6: idempotensi — swap dua kali dari keadaan T1.
wipe_family
mkvalid iptables TFW-FW-OLD rules_v4; mkbad iptables TFW-FW-NEW
iptables -A TFW-DU -j TFW-FW-OLD; iptables -A TFW-DU -j TFW-FW-NEW
run_swap; run_swap; converged; ok $? "T6 swap ganda idempoten"

# T7: keadaan sehat biasa (CANON valid dirujuk) tetap utuh.
wipe_family
mkvalid iptables TFW-FW rules_v4
iptables -A TFW-DU -j TFW-FW
run_swap; converged; ok $? "T7 keadaan sehat tidak berubah"

echo "== rehearsal v6 (coretan): PASS=$PASS FAIL=$FAIL"
# bersihkan coretan
wipe_family
for ch in TFW-IN TFW-IN-NEW TFW-IN-OLD TFW-IN-TMP TFW-FW6 TFW-FW6-NEW TFW-FW6-OLD TFW-FW6-TMP TFW-IN6 TFW-IN6-NEW TFW-IN6-OLD TFW-IN6-TMP; do
    iptables -F $ch 2>/dev/null; iptables -X $ch 2>/dev/null
    ip6tables -F $ch 2>/dev/null; ip6tables -X $ch 2>/dev/null
done
for c in TFW-DU TFW-FWD6 TFW-PIN TFW-PIN6 TFW-FWD; do
    iptables -F $c 2>/dev/null; iptables -X $c 2>/dev/null
    ip6tables -F $c 2>/dev/null; ip6tables -X $c 2>/dev/null
done
