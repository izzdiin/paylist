#!/bin/bash
# Audit45 — deny-default egress deV2 staging (172.20.0.4).
# Job worker Paylist memakai --network container:deV2, jadi ikut
# tercakup. Dua rantai wajib:
#  DOCKER-USER: trafik diteruskan (internet, LAN, antar-container).
#  INPUT: trafik ke IP host sendiri (172.17.0.1, 192.168.11.5,
#         gateway 172.20.0.1) — tidak lewat DOCKER-USER; terbukti
#         audit45 verifikasi pertama 4660/7557 masih terhubung
#         sebelum aturan INPUT ini.
# Izinkan hanya: balasan established, DB iso (gateway
# 172.20.0.1:3307 docker-proxy sesuai DB_HOST + langsung
# 172.20.0.5:3306), staging-sink 172.20.0.250 (80/443/465/587/53).
# Sisanya LOG terbatas + REJECT. Idempoten berkomentar
# dev2-egress-a45 di kedua rantai.
set -eu
SRC=172.20.0.4/32
TAG=dev2-egress-a45
for chain in DOCKER-USER INPUT; do
  # hapus per nomor urut (baris pertama -S adalah policy/chain,
  # jadi nomor aturan = nomor baris - 1); rekonstruksi spesifikasi
  # rapuh untuk argumen berkuotip seperti --log-prefix.
  while line=$(iptables -S "$chain" | grep -n -m1 -- "--comment $TAG" | cut -d: -f1) && [ -n "$line" ]; do
    iptables -D "$chain" $((line - 1))
  done
done
pos=1
add() { iptables -I DOCKER-USER "$pos" -s "$SRC" "$@" -m comment --comment "$TAG"; pos=$((pos+1)); }
add -m conntrack --ctstate ESTABLISHED,RELATED -j ACCEPT
add -d 172.20.0.1/32 -p tcp --dport 3307 -j ACCEPT
add -d 172.20.0.5/32 -p tcp --dport 3306 -j ACCEPT
add -d 172.20.0.250/32 -p tcp -m multiport --dports 80,443,465,587,53 -j ACCEPT
add -d 172.20.0.250/32 -p udp --dport 53 -j ACCEPT
add -m limit --limit 5/min --limit-burst 10 -j LOG --log-prefix "DEV2-EGRESS-DENY:" --log-level 4
add -j REJECT --reject-with icmp-port-unreachable
pos=1
addi() { iptables -I INPUT "$pos" -s "$SRC" "$@" -m comment --comment "$TAG"; pos=$((pos+1)); }
addi -m conntrack --ctstate ESTABLISHED,RELATED -j ACCEPT
addi -p tcp --dport 3307 -j ACCEPT
addi -m limit --limit 5/min --limit-burst 10 -j LOG --log-prefix "DEV2-EGRESS-DENY-IN:" --log-level 4
addi -j REJECT --reject-with icmp-port-unreachable
echo "dev2-egress-firewall: aturan $TAG terpasang untuk $SRC (DOCKER-USER+INPUT)"
iptables -S DOCKER-USER | grep -- "$TAG" || true
iptables -S INPUT | grep -- "$TAG" || true
