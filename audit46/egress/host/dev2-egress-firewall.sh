#!/bin/bash
# Audit46 — deny-default egress deV2 staging (172.20.0.4), lifecycle.
# Audit45 hanya DOCKER-USER+INPUT dan unit boot saja: restart manual
# daemon Docker membuat ulang DOCKER-USER sehingga aturan hilang
# sampai operator rerun unit. Audit46 menambah:
#  - rantai FORWARD (aturan berkunci sumber di posisi teratas,
#    sebelum lompatan DOCKER-USER; tidak dibuat ulang dockerd
#    sebagaimana DOCKER-USER, jadi menutup jendela startup),
#  - mode check (idempoten tanpa churn bila persis),
#  - mode prearm (INPUT+FORWARD saja; dipasang ExecStartPre
#    docker.service sebelum dockerd/container apa pun jalan),
#  - rebuild fail-closed: REJECT sementara di posisi 1 selama
#    aturan lama diganti; kegagalan di tengah meninggalkan REJECT
#    itu (staging tertutup, bukan bocor).
# Izinkan hanya: established/related, DB iso 172.20.0.1:3307 +
# 172.20.0.5:3306, staging-sink 172.20.0.250 tcp 80/443/465/587/53
# + udp 53. Sisanya LOG terbatas + REJECT.
# Pakai: dev2-egress-firewall.sh [apply|check|prearm]
set -u
# PATH eksplisit: cron tidak punya /usr/sbin (iptables) di PATH;
# tanpa ini gerbang worker gagal palsu dari cron (temuan audit46).
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
SRC=172.20.0.4/32
TAG=dev2-egress-a46
OLDTAG=dev2-egress-a45
TMPTAG=dev2-egress-a46-tmp
MODE="${1:-apply}"

# Tanda tangan yang diharapkan per rantai (urutan wajib persis).
expected() { # $1=chain
  case "$1" in
    FORWARD|DOCKER-USER)
      cat <<EOF
-A $1 -s $SRC -m conntrack --ctstate RELATED,ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A $1 -s $SRC -d 172.20.0.1/32 -p tcp -m tcp --dport 3307 -m comment --comment $TAG -j ACCEPT
-A $1 -s $SRC -d 172.20.0.5/32 -p tcp -m tcp --dport 3306 -m comment --comment $TAG -j ACCEPT
-A $1 -s $SRC -d 172.20.0.250/32 -p tcp -m multiport --dports 80,443,465,587,53 -m comment --comment $TAG -j ACCEPT
-A $1 -s $SRC -d 172.20.0.250/32 -p udp -m udp --dport 53 -m comment --comment $TAG -j ACCEPT
-A $1 -s $SRC -m limit --limit 5/min --limit-burst 10 -m comment --comment $TAG -j LOG --log-prefix "DEV2-EGRESS-DENY:"
-A $1 -s $SRC -m comment --comment $TAG -j REJECT --reject-with icmp-port-unreachable
EOF
      ;;
    INPUT)
      cat <<EOF
-A INPUT -s $SRC -m conntrack --ctstate RELATED,ESTABLISHED -m comment --comment $TAG -j ACCEPT
-A INPUT -s $SRC -p tcp -m tcp --dport 3307 -m comment --comment $TAG -j ACCEPT
-A INPUT -s $SRC -m limit --limit 5/min --limit-burst 10 -m comment --comment $TAG -j LOG --log-prefix "DEV2-EGRESS-DENY-IN:"
-A INPUT -s $SRC -m comment --comment $TAG -j REJECT --reject-with icmp-port-unreachable
EOF
      ;;
  esac
}

actual() { # $1=chain -> baris bertanda TAG eksak urut kemunculan
  iptables -S "$1" 2>/dev/null | grep -E -- "--comment $TAG( |$)" || true
}

chain_ok() { # $1=chain: persis + blok aturan mulai di posisi 1
  local chain="$1" exp act first
  exp=$(expected "$chain"); act=$(actual "$chain")
  [ "$exp" = "$act" ] || return 1
  # aturan bertanda pertama harus aturan pertama rantai (baris -S
  # pertama policy, jadi aturan pertama = baris ke-2)
  first=$(iptables -S "$chain" 2>/dev/null | sed -n '2p')
  case "$first" in *"--comment $TAG "*) return 0;; *) return 1;; esac
}

chains_for_mode() {
  if [ "$MODE" = "prearm" ]; then echo "FORWARD INPUT"; else echo "FORWARD DOCKER-USER INPUT"; fi
}

check_all() {
  local c
  for c in $(chains_for_mode); do
    chain_ok "$c" || { echo "dev2-egress: rantai $c TIDAK persis"; return 1; }
  done
  # tidak boleh ada sisa tag lama / tmp
  if iptables -S 2>/dev/null | grep -qE -- "--comment $OLDTAG( |$)"; then
    echo "dev2-egress: sisa tag lama $OLDTAG"; return 1
  fi
  if iptables -S 2>/dev/null | grep -qE -- "--comment $TMPTAG( |$)"; then
    echo "dev2-egress: REJECT sementara masih terpasang"; return 1
  fi
  return 0
}

if [ "$MODE" = "check" ]; then
  if check_all; then echo "dev2-egress: check OK (FORWARD+DOCKER-USER+INPUT persis)"; exit 0; fi
  exit 1
fi
case "$MODE" in apply|prearm) ;; *) echo "pakai: $0 [apply|check|prearm]" >&2; exit 2;; esac

# Idempoten tanpa churn: sudah persis -> tidak sentuh apa pun.
if check_all >/dev/null 2>&1; then
  echo "dev2-egress: sudah persis, tidak ada perubahan (mode=$MODE)"
  exit 0
fi

# DOCKER-USER wajib ada pada mode apply (dockerd sudah jalan);
# absen = gagal terlihat, bukan diam-diam melewatkan rantai.
if [ "$MODE" = "apply" ] && ! err=$(iptables -S DOCKER-USER 2>&1 >/dev/null); then
  echo "dev2-egress: rantai DOCKER-USER tidak terbaca ($err), apply GAGAL fail-closed" >&2
  exit 1
fi

delete_tagged() { # $1=chain $2=tag: hapus per nomor urut
  local chain="$1" tag="$2" line
  while line=$(iptables -S "$chain" 2>/dev/null | grep -n -m1 -E -- "--comment $tag( |$)" | cut -d: -f1) && [ -n "$line" ]; do
    iptables -D "$chain" $((line - 1)) || return 1
  done
}

# 1) REJECT sementara posisi 1 tiap rantai sasaran (fail-closed
#    selama rebuild). Bila langkah ini gagal, berhenti.
for chain in $(chains_for_mode); do
  if ! iptables -S "$chain" 2>/dev/null | grep -qE -- "--comment $TMPTAG( |$)"; then
    iptables -I "$chain" 1 -s "$SRC" -m comment --comment "$TMPTAG" \
      -j REJECT --reject-with icmp-port-unreachable || {
        echo "dev2-egress: gagal pasang REJECT sementara $chain" >&2; exit 1; }
  fi
done

# 2) Hapus aturan lama (a45+a46) di semua rantai yang dikenal.
for chain in FORWARD DOCKER-USER INPUT; do
  iptables -S "$chain" >/dev/null 2>&1 || continue
  delete_tagged "$chain" "$OLDTAG" || { echo "dev2-egress: gagal hapus $OLDTAG $chain, REJECT sementara ditinggalkan" >&2; exit 1; }
  delete_tagged "$chain" "$TAG" || { echo "dev2-egress: gagal hapus $TAG $chain, REJECT sementara ditinggalkan" >&2; exit 1; }
done

# 3) Sisipkan set baru tepat di bawah REJECT sementara (posisi 2..).
insert_set() { # $1=chain
  local chain="$1" pos=2
  add() { iptables -I "$chain" "$pos" -s "$SRC" "$@" -m comment --comment "$TAG" || return 1; pos=$((pos+1)); }
  add -m conntrack --ctstate ESTABLISHED,RELATED -j ACCEPT || return 1
  if [ "$chain" = "INPUT" ]; then
    add -p tcp --dport 3307 -j ACCEPT || return 1
    add -m limit --limit 5/min --limit-burst 10 -j LOG --log-prefix "DEV2-EGRESS-DENY-IN:" --log-level 4 || return 1
  else
    add -d 172.20.0.1/32 -p tcp --dport 3307 -j ACCEPT || return 1
    add -d 172.20.0.5/32 -p tcp --dport 3306 -j ACCEPT || return 1
    add -d 172.20.0.250/32 -p tcp -m multiport --dports 80,443,465,587,53 -j ACCEPT || return 1
    add -d 172.20.0.250/32 -p udp --dport 53 -j ACCEPT || return 1
    add -m limit --limit 5/min --limit-burst 10 -j LOG --log-prefix "DEV2-EGRESS-DENY:" --log-level 4 || return 1
  fi
  add -j REJECT --reject-with icmp-port-unreachable || return 1
}
for chain in $(chains_for_mode); do
  insert_set "$chain" || { echo "dev2-egress: gagal sisip set $chain, REJECT sementara ditinggalkan" >&2; exit 1; }
done

# 4) Verifikasi set baru persis (tmp masih di posisi 1, jadi cek
#    isi bertanda saja), baru cabut REJECT sementara.
for chain in $(chains_for_mode); do
  if [ "$(expected "$chain")" != "$(actual "$chain")" ]; then
    echo "dev2-egress: verifikasi set $chain gagal, REJECT sementara ditinggalkan" >&2
    exit 1
  fi
done
for chain in $(chains_for_mode); do
  delete_tagged "$chain" "$TMPTAG" || { echo "dev2-egress: gagal cabut REJECT sementara $chain" >&2; exit 1; }
done

# 5) Cek akhir penuh untuk mode apply; prearm hanya rantainya.
if ! check_all; then
  echo "dev2-egress: cek akhir gagal (mode=$MODE)" >&2
  exit 1
fi
echo "dev2-egress: aturan $TAG terpasang persis (mode=$MODE, rantai: $(chains_for_mode))"
