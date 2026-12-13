#!/bin/bash
# Audit49 — deny-default egress deV2 staging (172.20.0.4), fail-closed.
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
# Pakai: dev2-egress-firewall.sh [apply|check|prearm|check-prearm]
set -u
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
SRC=172.20.0.4/32
TAG=dev2-egress-a49
FWD=DEV2-EGRESS-FWD
IN=DEV2-EGRESS-IN
MODE="${1:-apply}"
case "$MODE" in apply|check|prearm|check-prearm) ;; *) echo "pakai: $0 [apply|check|prearm|check-prearm]" >&2; exit 2;; esac

# Serialisasi: semua mode memegang flock yang sama (check=shared,
# apply/prearm=exclusive) sehingga pembaca tidak pernah melihat
# keadaan tengah update dan dua rekonsiliasi tidak balapan.
exec 9>/var/lock/dev2-egress-firewall.lock
case "$MODE" in
  check|check-prearm) flock -s -w 30 9 || { echo "dev2-egress: lock shared sibuk, check GAGAL fail-closed" >&2; exit 1; } ;;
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

if [ "$MODE" = "check" ] || [ "$MODE" = "check-prearm" ]; then
  if check_all; then echo "dev2-egress: check OK prefix kontigu persis (mode=$MODE, rantai: $(parents_for_mode))"; exit 0; fi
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
