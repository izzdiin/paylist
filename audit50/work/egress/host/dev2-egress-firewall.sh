#!/bin/bash
# Audit50 — deny-default egress deV2 staging (172.20.0.4), fail-closed.
# Audit50 (re-audit 7673656985): mode deny/check-deny/clear-deny/
# deny-present = deny independen per IP aktual (rantai
# DEV2-EGRESS-DENY LOG+REJECT, lompatan posisi 1 FORWARD/
# DOCKER-USER/INPUT) untuk pause gagal/lock timeout/identitas
# salah; check normal GAGAL selama lompatan deny aktif
# (containment bukan keadaan terverifikasi). Tag aturan normal
# tetap dev2-egress-a49 (tanpa churn aturan audit49).
# Menjawab re-audit ChatGPT PR #8 7668597945 atas audit46:
#  1) Verifikasi PREFIX KONTIGU PERSIS, bukan subsequence/first-rule:
#     aturan pertama tiap rantai induk (FORWARD/DOCKER-USER/INPUT)
#     wajib lompatan ke rantai khusus DEV2-EGRESS-* dan isi rantai
#     khusus wajib persis seluruhnya berurutan (tidak ada aturan
#     lain). ACCEPT tak bertanda yang terselip sebelum lompatan,
#     di dalam rantai khusus, atau aturan -s 172.20.0.4 lain di
#     rantai filter mana pun membuat check GAGAL. ACCEPT sesudah
#     lompatan tidak terjangkau untuk sumber ini karena rantai
#     khusus berakhir REJECT tanpa RETURN.
#  2) Koneksi existing dibatasi per destinasi: tidak ada lagi
#     RELATED,ESTABLISHED tanpa destinasi. Setiap ACCEPT menyebut
#     destinasi+port; balasan web hanya sport 80 ESTABLISHED ke
#     LAN/docker-subnet (FORWARD) atau host (INPUT). Koneksi
#     existing ke destinasi tak terotorisasi jatuh ke REJECT.
#  3) Update ATOMIK terserialisasi: isi rantai khusus diganti satu
#     transaksi iptables-restore --noflush (flush+isi dalam satu
#     COMMIT kernel), di bawah flock eksklusif berkas ini +
#     xtables lock (iptables -w). Tidak ada penghapusan posisional
#     untuk set aktif; aturan lama audit45/46 dihapus per
#     spesifikasi eksak sesudah lompatan baru terpasang+terverifikasi.
#  4) Mode prearm memasang deny persisten FORWARD+INPUT (rantai
#     khusus+lompatan posisi 1) sebelum dockerd/container staging
#     apa pun diterima; admisi container deV2 sendiri digerbangi
#     dev2-staging-admission.sh (restart=no), jadi kegagalan
#     prearm/reconcile = container staging tidak diterima /
#     di-pause, bukan diabaikan (lihat unit + drop-in audit49).
# Izinkan hanya: DB iso 172.20.0.1:3307 + 172.20.0.5:3306,
# staging-sink 172.20.0.250 tcp 80/443/465/587/53 + udp 53
# (NEW,RELATED,ESTABLISHED per destinasi), balasan web sport 80
# ESTABLISHED terbatas. Sisanya LOG terbatas + REJECT.
# Pakai: dev2-egress-firewall.sh [apply|check|prearm|check-prearm|deny ip...|check-deny ip|clear-deny|deny-present]
set -u
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
SRC=172.20.0.4/32
TAG=dev2-egress-a49
DENY_CHAIN=DEV2-EGRESS-DENY
DENY_TAG=dev2-egress-a50-deny
FWD=DEV2-EGRESS-FWD
IN=DEV2-EGRESS-IN
MODE="${1:-apply}"
case "$MODE" in apply|check|prearm|check-prearm|deny|check-deny|clear-deny|deny-present) ;; *) echo "pakai: $0 [apply|check|prearm|check-prearm|deny ip...|check-deny ip|clear-deny|deny-present]" >&2; exit 2;; esac

# Serialisasi: semua mode memegang flock yang sama (check=shared,
# apply/prearm=exclusive) sehingga pembaca tidak pernah melihat
# keadaan tengah update dan dua rekonsiliasi tidak balapan.
exec 9>/var/lock/dev2-egress-firewall.lock
case "$MODE" in
  check|check-prearm|check-deny|deny-present) flock -s -w 30 9 || { echo "dev2-egress: lock shared sibuk, check GAGAL fail-closed" >&2; exit 1; } ;;
  *) flock -w 30 9 || { echo "dev2-egress: lock eksklusif sibuk 30dtk, $MODE GAGAL fail-closed" >&2; exit 1; } ;;
esac
ipt() { iptables -w 10 "$@"; }

# Isi persis rantai khusus (serialisasi iptables -S di host ini:
# ctstate tampil NEW,RELATED,ESTABLISHED; --log-level 4 default
# tidak tampil).
expected_chain() { # $1=DEV2-EGRESS-FWD|DEV2-EGRESS-IN
  case "$1" in
    "$FWD")
      cat <<EOF
-N $FWD
-A $FWD -s $SRC -d 172.20.0.1/32 -p tcp -m tcp --dport 3307 -m conntrack --ctstate NEW,RELATED,ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 172.20.0.5/32 -p tcp -m tcp --dport 3306 -m conntrack --ctstate NEW,RELATED,ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 172.20.0.250/32 -p tcp -m multiport --dports 80,443,465,587,53 -m conntrack --ctstate NEW,RELATED,ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 172.20.0.250/32 -p udp -m udp --dport 53 -m conntrack --ctstate NEW,RELATED,ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 172.20.0.0/24 -p tcp -m tcp --sport 80 -m conntrack --ctstate ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 192.168.11.0/24 -p tcp -m tcp --sport 80 -m conntrack --ctstate ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -m limit --limit 5/min --limit-burst 10 -m comment --comment $TAG -j LOG --log-prefix "DEV2-EGRESS-DENY:"
-A $FWD -s $SRC -m comment --comment $TAG -j REJECT --reject-with icmp-port-unreachable
EOF
      ;;
    "$IN")
      cat <<EOF
-N $IN
-A $IN -s $SRC -d 172.20.0.1/32 -p tcp -m tcp --dport 3307 -m conntrack --ctstate NEW,RELATED,ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $IN -s $SRC -d 172.20.0.1/32 -p tcp -m tcp --sport 80 -m conntrack --ctstate ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $IN -s $SRC -m limit --limit 5/min --limit-burst 10 -m comment --comment $TAG -j LOG --log-prefix "DEV2-EGRESS-DENY-IN:"
-A $IN -s $SRC -m comment --comment $TAG -j REJECT --reject-with icmp-port-unreachable
EOF
      ;;
  esac
}
jump_rule() { # $1=parent -> baris -S lompatan yang diharapkan
  case "$1" in
    INPUT) echo "-A INPUT -s $SRC -m comment --comment $TAG -j $IN" ;;
    *) echo "-A $1 -s $SRC -m comment --comment $TAG -j $FWD" ;;
  esac
}
parents_for_mode() {
  case "$MODE" in
    prearm|check-prearm) echo "FORWARD INPUT" ;;
    *) echo "FORWARD DOCKER-USER INPUT" ;;
  esac
}

# Prefix kontigu persis: (a) isi rantai khusus == expected utuh,
# (b) aturan PERTAMA rantai induk == lompatan (prefix panjang 1,
#     bukan subsequence: aturan apa pun sebelum lompatan gagal),
# (c) tidak ada aturan -s $SRC lain di seluruh tabel filter
#     selain lompatan-lompatan itu dan isi rantai khusus.
check_all() {
  local parent chain exp act first stray
  for chain in "$FWD" "$IN"; do
    exp=$(expected_chain "$chain")
    act=$(ipt -S "$chain" 2>/dev/null) || { echo "dev2-egress: rantai $chain tidak ada"; return 1; }
    if [ "$exp" != "$act" ]; then
      echo "dev2-egress: isi rantai $chain TIDAK persis kontigu"
      diff <(printf '%s\n' "$exp") <(printf '%s\n' "$act") | head -n 20
      return 1
    fi
  done
  for parent in $(parents_for_mode); do
    first=$(ipt -S "$parent" 2>/dev/null | sed -n '2p')
    if [ "$first" != "$(jump_rule "$parent")" ]; then
      echo "dev2-egress: prefix $parent bukan lompatan egress persis (pertama: ${first:-kosong})"
      return 1
    fi
  done
  if ipt -S 2>/dev/null | grep -qE -- "-j $DENY_CHAIN( |$)"; then
    echo "dev2-egress: deny independen aktif (containment), bukan keadaan terverifikasi"
    return 1
  fi
  # Aturan sumber lain di filter (termasuk tag lama a45/a46 dan
  # ACCEPT tak bertanda terselip di rantai mana pun) = gagal.
  # Pengecualian sah hanya: lompatan a49 + isi dua rantai khusus.
  stray=$(ipt -S 2>/dev/null | grep -F -- "-s $SRC" \
    | grep -vE -- "^-A (FORWARD|DOCKER-USER) -s 172\.20\.0\.4/32 -m comment --comment $TAG -j $FWD\$" \
    | grep -vE -- "^-A INPUT -s 172\.20\.0\.4/32 -m comment --comment $TAG -j $IN\$" \
    | grep -vE -- "^-A ($FWD|$IN) " || true)
  if [ -n "$stray" ]; then
    echo "dev2-egress: aturan sumber tak terotorisasi di filter:"
    printf '%s\n' "$stray" | head -n 10
    return 1
  fi
  return 0
}


# --- Deny independen audit50 -------------------------------------------
# Hanya IP docker privat yang boleh di-deny per sumber: menolak
# loopback/LAN host supaya deny tidak bisa memutus host sendiri.
valid_deny_ip() {
  local ip="$1" o1 o2 o3 o4
  case "$ip" in *[!0-9.]*|"") return 1;; esac
  IFS=. read -r o1 o2 o3 o4 <<EOF_IP
$ip
EOF_IP
  [ -n "${o1:-}" ] && [ -n "${o2:-}" ] && [ -n "${o3:-}" ] && [ -n "${o4:-}" ] || return 1
  local o
  for o in "$o1" "$o2" "$o3" "$o4"; do
    case "$o" in ""|*[!0-9]*) return 1;; esac
    [ "$o" -le 255 ] 2>/dev/null || return 1
  done
  case "$o1.$o2" in
    10.*) return 0;;
    172.1[6-9]|172.2[0-9]|172.3[01]) return 0;;
    192.168) [ "$o3" = "11" ] && return 1; return 0;;
    *) return 1;;
  esac
}
deny_parents() {
  echo "FORWARD INPUT"
  if ipt -S DOCKER-USER >/dev/null 2>&1; then echo "DOCKER-USER"; fi
}
deny_jump_rule() { echo "-A $1 -s $2/32 -m comment --comment $DENY_TAG -j $DENY_CHAIN"; }
expected_deny_chain() {
  cat <<EOF_DENY
-N $DENY_CHAIN
-A $DENY_CHAIN -m limit --limit 5/min --limit-burst 10 -m comment --comment $DENY_TAG -j LOG --log-prefix "DEV2-DENYALL:"
-A $DENY_CHAIN -m comment --comment $DENY_TAG -j REJECT --reject-with icmp-port-unreachable
EOF_DENY
}
check_deny_ip() { # $1=ip
  local ip="$1" parent first act
  act=$(ipt -S "$DENY_CHAIN" 2>/dev/null) || { echo "dev2-egress: rantai deny tidak ada"; return 1; }
  if [ "$act" != "$(expected_deny_chain)" ]; then
    echo "dev2-egress: isi rantai deny TIDAK persis"; return 1
  fi
  for parent in $(deny_parents); do
    first=$(ipt -S "$parent" 2>/dev/null | grep -F -- "-s $ip/32" | head -n 1 || true)
    if [ "$first" != "$(deny_jump_rule "$parent" "$ip")" ]; then
      echo "dev2-egress: deny $ip di $parent bukan aturan sumber pertama (pertama: ${first:-kosong})"
      return 1
    fi
  done
  return 0
}
do_deny() { # ip...
  [ "$#" -ge 1 ] || { echo "pakai: $0 deny ip..." >&2; exit 2; }
  local ip parent first
  for ip in "$@"; do
    valid_deny_ip "$ip" || { echo "dev2-egress: IP deny ditolak (bukan docker privat / LAN host): $ip" >&2; exit 1; }
  done
  # Rantai deny atomik satu transaksi (flush+isi satu COMMIT).
  deny_payload() {
    cat <<EOF_DENY_PAYLOAD
*filter
:$DENY_CHAIN - [0:0]
-F $DENY_CHAIN
-A $DENY_CHAIN -m limit --limit 5/min --limit-burst 10 -m comment --comment $DENY_TAG -j LOG --log-prefix "DEV2-DENYALL:" --log-level 4
-A $DENY_CHAIN -m comment --comment $DENY_TAG -j REJECT --reject-with icmp-port-unreachable
COMMIT
EOF_DENY_PAYLOAD
  }
  deny_payload | iptables-restore -w 10 --noflush --test 2>/dev/null || {
    echo "dev2-egress: uji transaksi deny GAGAL, tidak ada perubahan" >&2; exit 1; }
  deny_payload | iptables-restore -w 10 --noflush || {
    echo "dev2-egress: transaksi deny GAGAL fail-closed" >&2; exit 1; }
  for ip in "$@"; do
    for parent in $(deny_parents); do
      first=$(ipt -S "$parent" 2>/dev/null | grep -F -- "-s $ip/32" | head -n 1 || true)
      if [ "$first" != "$(deny_jump_rule "$parent" "$ip")" ]; then
        ipt -I "$parent" 1 -s "$ip/32" -m comment --comment "$DENY_TAG" -j "$DENY_CHAIN" || {
          echo "dev2-egress: gagal pasang lompatan deny $ip di $parent" >&2; exit 1; }
      fi
    done
    check_deny_ip "$ip" || { echo "dev2-egress: check-deny $ip gagal sesudah deny" >&2; exit 1; }
    echo "dev2-egress: deny independen aktif+terbukti untuk $ip (rantai: $(deny_parents | tr '\n' ' '))"
  done
  exit 0
}
do_clear_deny() {
  local parent line spec
  for parent in FORWARD DOCKER-USER INPUT; do
    ipt -S "$parent" >/dev/null 2>&1 || continue
    while IFS= read -r line; do
      [ -n "$line" ] || continue
      spec="${line#-A $parent }"
      if ! eval "ipt -D \"$parent\" $spec" >/dev/null 2>&1; then
        echo "dev2-egress: gagal hapus lompatan deny $parent: $line" >&2; exit 1
      fi
    done <<EOF_CLEAR
$(ipt -S "$parent" 2>/dev/null | grep -F -- "--comment $DENY_TAG" | grep -F -- "-j $DENY_CHAIN" || true)
EOF_CLEAR
  done
  if ipt -S "$DENY_CHAIN" >/dev/null 2>&1; then
    ipt -F "$DENY_CHAIN" || { echo "dev2-egress: gagal flush rantai deny" >&2; exit 1; }
    ipt -X "$DENY_CHAIN" || { echo "dev2-egress: gagal hapus rantai deny (masih dirujuk?)" >&2; exit 1; }
  fi
  if ipt -S 2>/dev/null | grep -qE -- "-j $DENY_CHAIN( |$)"; then
    echo "dev2-egress: lompatan deny masih ada sesudah clear-deny" >&2; exit 1
  fi
  echo "dev2-egress: deny independen dibersihkan"
  exit 0
}
case "$MODE" in
  deny) shift; do_deny "$@";;
  check-deny)
    [ "$#" -eq 2 ] || { echo "pakai: $0 check-deny ip" >&2; exit 2; }
    valid_deny_ip "$2" || { echo "dev2-egress: IP check-deny ditolak: $2" >&2; exit 1; }
    if check_deny_ip "$2"; then echo "dev2-egress: check-deny OK $2"; exit 0; fi
    exit 1;;
  clear-deny) do_clear_deny;;
  deny-present)
    if ipt -S 2>/dev/null | grep -qE -- "-j $DENY_CHAIN( |$)"; then
      echo "dev2-egress: deny independen aktif"; exit 0
    fi
    echo "dev2-egress: deny independen tidak aktif"; exit 1;;
esac

if [ "$MODE" = "check" ] || [ "$MODE" = "check-prearm" ]; then
  if check_all; then echo "dev2-egress: check OK prefix kontigu persis (mode=$MODE, rantai: $(parents_for_mode))"; exit 0; fi
  exit 1
fi

# Apply/prearm tidak pernah menghapus deny independen diam-diam:
# deny aktif = containment, hanya clear-deny eksplisit oleh
# admisi/rekonsiliasi saat container contained yang boleh
# membukanya, sesudah identitas terpin divalidasi.
if ipt -S 2>/dev/null | grep -qE -- "-j $DENY_CHAIN( |$)"; then
  echo "dev2-egress: deny independen aktif, $MODE ditolak fail-closed (clear-deny eksplisit saat contained)" >&2
  exit 1
fi

# Idempoten tanpa churn: sudah persis -> tidak sentuh apa pun.
if check_all >/dev/null 2>&1; then
  echo "dev2-egress: sudah persis, tidak ada perubahan (mode=$MODE)"
  exit 0
fi
if [ "$MODE" = "apply" ] && ! ipt -S DOCKER-USER >/dev/null 2>&1; then
  echo "dev2-egress: rantai DOCKER-USER tidak terbaca, apply GAGAL fail-closed" >&2
  exit 1
fi

# 1) Ganti isi rantai khusus secara ATOMIK satu transaksi
#    iptables-restore --noflush. Rantai dibuat bila belum ada;
#    -F + aturan dalam COMMIT yang sama, jadi pembaca kernel
#    tidak pernah melihat rantai setengah jadi. Bila transaksi
#    gagal, isi lama (bila ada) utuh.
restore_payload() {
  cat <<EOF
*filter
:$FWD - [0:0]
:$IN - [0:0]
-F $FWD
-F $IN
-A $FWD -s $SRC -d 172.20.0.1/32 -p tcp -m tcp --dport 3307 -m conntrack --ctstate NEW,ESTABLISHED,RELATED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 172.20.0.5/32 -p tcp -m tcp --dport 3306 -m conntrack --ctstate NEW,ESTABLISHED,RELATED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 172.20.0.250/32 -p tcp -m multiport --dports 80,443,465,587,53 -m conntrack --ctstate NEW,ESTABLISHED,RELATED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 172.20.0.250/32 -p udp -m udp --dport 53 -m conntrack --ctstate NEW,ESTABLISHED,RELATED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 172.20.0.0/24 -p tcp -m tcp --sport 80 -m conntrack --ctstate ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -d 192.168.11.0/24 -p tcp -m tcp --sport 80 -m conntrack --ctstate ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $FWD -s $SRC -m limit --limit 5/min --limit-burst 10 -m comment --comment $TAG -j LOG --log-prefix "DEV2-EGRESS-DENY:" --log-level 4
-A $FWD -s $SRC -m comment --comment $TAG -j REJECT --reject-with icmp-port-unreachable
-A $IN -s $SRC -d 172.20.0.1/32 -p tcp -m tcp --dport 3307 -m conntrack --ctstate NEW,ESTABLISHED,RELATED -m comment --comment $TAG -j ACCEPT
-A $IN -s $SRC -d 172.20.0.1/32 -p tcp -m tcp --sport 80 -m conntrack --ctstate ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $IN -s $SRC -m limit --limit 5/min --limit-burst 10 -m comment --comment $TAG -j LOG --log-prefix "DEV2-EGRESS-DENY-IN:" --log-level 4
-A $IN -s $SRC -m comment --comment $TAG -j REJECT --reject-with icmp-port-unreachable
COMMIT
EOF
}
if ! restore_payload | iptables-restore -w 10 --noflush --test 2>/dev/null; then
  echo "dev2-egress: uji transaksi iptables-restore GAGAL, tidak ada perubahan" >&2
  exit 1
fi
if ! restore_payload | iptables-restore -w 10 --noflush; then
  echo "dev2-egress: transaksi iptables-restore GAGAL fail-closed" >&2
  exit 1
fi

# 2) Pasang lompatan di posisi 1 tiap rantai induk sasaran.
#    Lompatan lama a49 di posisi lain dihapus per spesifikasi
#    eksak (bukan posisional) lalu disisipkan ulang di posisi 1.
#    Selama langkah ini aturan lama a45/a46 (bila ada) masih di
#    bawah lompatan baru, jadi tidak ada jendela bocor.
for parent in $(parents_for_mode); do
  target="$FWD"; [ "$parent" = "INPUT" ] && target="$IN"
  first=$(ipt -S "$parent" 2>/dev/null | sed -n '2p')
  if [ "$first" != "$(jump_rule "$parent")" ]; then
    while ipt -C "$parent" -s "$SRC" -m comment --comment "$TAG" -j "$target" >/dev/null 2>&1; do
      ipt -D "$parent" -s "$SRC" -m comment --comment "$TAG" -j "$target" || {
        echo "dev2-egress: gagal hapus lompatan lama $parent" >&2; exit 1; }
    done
    ipt -I "$parent" 1 -s "$SRC" -m comment --comment "$TAG" -j "$target" || {
      echo "dev2-egress: gagal pasang lompatan $parent posisi 1" >&2; exit 1; }
  fi
done

# 3) Hapus aturan sumber lama/terselip di rantai induk per
#    spesifikasi eksak dari -S (bukan nomor posisi). Hanya aturan
#    -s $SRC di FORWARD/DOCKER-USER/INPUT selain lompatan a49;
#    aturan rantai lain tidak disentuh di sini — check akhir akan
#    gagal terlihat bila ada, dan admisi/pause menahan staging.
delete_stray_parent_rules() {
  local parent line spec
  for parent in FORWARD DOCKER-USER INPUT; do
    ipt -S "$parent" >/dev/null 2>&1 || continue
    while IFS= read -r line; do
      [ -n "$line" ] || continue
      [ "$line" = "$(jump_rule "$parent")" ] && continue
      # Ubah baris -A menjadi argumen -D. Spesifikasi berasal dari
      # iptables -S sendiri; eval dibatasi baris -s $SRC rantai ini.
      spec="${line#-A $parent }"
      if ! eval "ipt -D \"$parent\" $spec" >/dev/null 2>&1; then
        echo "dev2-egress: gagal hapus aturan lama $parent: $line" >&2
        return 1
      fi
    done <<EOF2
$(ipt -S "$parent" 2>/dev/null | grep -F -- "-A $parent -s $SRC" || true)
EOF2
  done
  return 0
}
delete_stray_parent_rules || exit 1

# 4) Cek akhir penuh; gagal = exit 1 terlihat (admisi/pause
#    fail-closed di pemanggil, bukan diabaikan).
if ! check_all; then
  echo "dev2-egress: cek akhir gagal (mode=$MODE) fail-closed" >&2
  exit 1
fi
echo "dev2-egress: prefix kontigu persis terpasang (mode=$MODE, rantai: $(parents_for_mode))"
