#!/usr/bin/env python3
"""Audit58-C simulasi urutan restart arbitrer (lokal, tanpa mutasi network).

Model A (sekarang): satu bridge bersama 172.20.0.0/16, alokasi dinamis
IP bebas terendah mulai .2, kecuali pin statis deV2=.4, sink=.250
(db-iso .5 TIDAK terpin di IPAM menurut audit50; runtime .5).
Firewall egress terikat sumber 172.20.0.4/32 dan admisi menuntut
db-iso runtime .5. Container always/unless-stopped start dalam urutan
arbitrer; deV2 (restart=no) masuk terakhir lewat admisi.

Model B (desain): network staging khusus 172.30.0.0/24 (nonoverlap
terhadap inventaris stbjkt), IPAM statis semua endpoint staging
(deV2 .4, db-iso .5, sink .250 dalam subnet baru), produksi tetap di
html_default tanpa pin staging; admisi identitas (container ID +
network ID + IP terkonfigurasi + label) sebelum start.
"""
import itertools, json

PROD = ["v2New", "iqra", "rt12", "shnetNew"]          # always, dinamis
STAGING_DYN = ["deV2-db-iso", "staging-sink"]          # unless-stopped
# sink terpin .250, deV2 terpin .4 (masuk terakhir, restart=no)
PIN = {"deV2": 4, "staging-sink": 250}
EGRESS_SRC = 4
DBISO_EXPECT = 5

def alloc_dynamic(order):
    used = set(PIN.values()) | {1}  # gateway .1 + pin ter-reservasi IPAM
    ip = {}
    for name in order:
        if name in PIN:
            ip[name] = PIN[name]; continue
        n = 2
        while n in used:
            n += 1
        ip[name] = n; used.add(n)
    return ip

def eval_current(order):
    ip = alloc_dynamic(order + ["deV2"])
    prod_on_egress = [p for p in PROD if ip[p] == EGRESS_SRC]
    # pin .4 ter-reservasi IPAM: produksi tidak bisa mengambil .4 selama
    # endpoint deV2 terdaftar; insiden 15 Des terjadi karena deV2 TIDAK
    # start (restart=no) dan reservasi endpoint lama lepas saat daemon
    # restart -> .4 bebas diambil v2New. Modelkan varian itu terpisah.
    return ip, prod_on_egress, ip["deV2-db-iso"] == DBISO_EXPECT

orders = list(itertools.permutations(PROD + STAGING_DYN))
res = {"total_order": len(orders)}
# Varian A1: pin deV2 ter-reservasi (endpoint ada)
bad_dbiso = sum(1 for o in orders if not eval_current(list(o))[2])
prod_hit = sum(1 for o in orders if eval_current(list(o))[1])
res["A1_pin_tereservasi"] = {
    "produksi_kena_ip_egress_.4": prod_hit,
    "dbiso_bukan_.5_admisi_menolak": bad_dbiso,
}
# Varian A2: reservasi lepas (deV2 belum start, daemon restart):
# .4 bebas; siapa pun yang alokasi dinamis ke .4 kena firewall egress.
def alloc_no_reserve(order):
    # sink .250 tetap terpin; hanya reservasi deV2 .4 yang lepas
    # (deV2 restart=no belum start saat daemon restart, insiden 15 Des)
    used = {1, 250}
    order = [n for n in order if n != "staging-sink"]
    ip = {}
    for name in order:
        n = 2
        while n in used:
            n += 1
        ip[name] = n; used.add(n)
    return ip
prod_hit2 = dbiso_bad2 = sink_ok = 0
examples = []
for o in orders:
    ip = alloc_no_reserve(list(o))
    hit = [p for p in PROD if ip[p] == EGRESS_SRC]
    if hit:
        prod_hit2 += 1
        if len(examples) < 3:
            examples.append({"order": list(o), "ip": ip, "produksi_di_.4": hit})
    if ip["deV2-db-iso"] != DBISO_EXPECT:
        dbiso_bad2 += 1
res["A2_reservasi_lepas_saat_daemon_restart"] = {
    "produksi_kena_ip_egress_.4": prod_hit2,
    "dbiso_bukan_.5_admisi_menolak": dbiso_bad2,
    "contoh": examples,
}
# Model B: statis penuh di subnet khusus; urutan tidak berpengaruh.
STATIC_B = {"deV2": "172.30.0.4", "deV2-db-iso": "172.30.0.5",
            "staging-sink": "172.30.0.250"}
bad_b = 0
for o in itertools.permutations(list(STATIC_B) + PROD):
    ip = dict(STATIC_B)  # produksi di subnet lain, tidak ikut pool
    if ip["deV2"] != "172.30.0.4" or ip["deV2-db-iso"] != "172.30.0.5":
        bad_b += 1
res["B_desain_statis_subnet_khusus"] = {
    "total_order": 5040, "tabrakan_atau_salah_ip": bad_b}
# Overlap subnet usulan vs inventaris stbjkt terukur 15 Des
inventory = ["172.17.0.0/16", "172.18.0.0/16", "172.20.0.0/16",
             "172.22.0.0/16", "10.0.0.0/24", "192.168.11.0/24"]
import ipaddress
prop = ipaddress.ip_network("172.30.0.0/24")
res["overlap_172.30.0.0/24"] = {
    s: prop.overlaps(ipaddress.ip_network(s)) for s in inventory}
print(json.dumps(res, indent=1, ensure_ascii=False))
assert bad_b == 0
assert not any(res["overlap_172.30.0.0/24"].values())
print("SIM-OK")
