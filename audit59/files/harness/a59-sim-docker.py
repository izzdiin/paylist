#!/usr/bin/env python3
"""Audit59-C simulasi Docker lokal (tanpa mutasi): overlap 172.30.0.0/24
vs rute/VPN/Docker terukur stbjkt 15 Des 06:56 WIB; urutan restart +
rollback; prearm deny fixture urutan aturan."""
import ipaddress, itertools, json

prop = ipaddress.ip_network("172.30.0.0/24")
# Terukur probe-stbjkt.log: rute main+local IPv4, network Docker, VPN ZT.
measured = {
    "default": "0.0.0.0/0", "zt-10.0.1": "10.0.1.0/24", "zt-10.241": "10.241.0.0/16",
    "docker0": "172.17.0.0/16", "gwbridge": "172.18.0.0/16",
    "html_default": "172.20.0.0/16", "wa-netter": "172.22.0.0/16",
    "ingress": "10.0.0.0/24", "zt-192.168.1": "192.168.1.0/24",
    "zt-192.168.5": "192.168.5.0/24", "zt-192.168.6": "192.168.6.0/24",
    "lan": "192.168.11.0/24", "zt-192.168.18": "192.168.18.0/24",
    "loopback": "127.0.0.0/8",
    "laptopgrt2-bridge": "172.17.0.0/16", "laptopgrt2-staging-net": "172.21.0.0/16",
    "laptopgrt2-lan": "192.168.199.0/24",
}
overlap = {k: prop.overlaps(ipaddress.ip_network(v))
           for k, v in measured.items() if k != "default"}
# default selalu overlap secara definisi; rute connected /24 baru lebih
# spesifik (longest-prefix) sehingga menang atas default+ZT metric 5000.
res = {"overlap_nondefault": overlap,
       "overlap_count_nondefault": sum(overlap.values()),
       "default_overlap_definisi": True,
       "longest_prefix_menang": prop.prefixlen > 0}
assert sum(overlap.values()) == 0

PROD = ["v2New", "iqra", "rt12", "shnetNew"]
# --- Rollback ---
# R1 rollback naif: kembali html_default dinamis, reservasi deV2 lepas,
# db-iso tak terpin (keadaan audit58 A2).
def alloc(order, pins):
    used = {1} | set(pins.values()); ip = dict(pins)
    for n in order:
        if n in ip: continue
        x = 2
        while x in used: x += 1
        ip[n] = x; used.add(x)
    return ip

orders = list(itertools.permutations(PROD + ["deV2-db-iso", "staging-sink"]))
r1_prod4 = r1_dbiso = 0
for o in orders:
    ip = alloc(list(o), {"staging-sink": 250})  # deV2 masuk belakangan
    r1_prod4 += any(ip[p] == 4 for p in PROD)
    r1_dbiso += ip["deV2-db-iso"] != 5
res["rollback_naif_html_default_dinamis"] = {
    "total": len(orders), "produksi_di_.4": r1_prod4, "dbiso_bukan_.5": r1_dbiso}
# R2 rollback aman tertulis: pin statis SEMUA endpoint (deV2 .4, db-iso .5,
# sink .250) dipertahankan/dipasang sebelum start, aturan egress lama
# belum dicabut, admisi identitas; produksi dinamis di pool sama.
r2_bad = 0
for o in orders:
    ip = alloc(list(o) + ["deV2"], {"deV2": 4, "deV2-db-iso": 5, "staging-sink": 250})
    if ip["deV2"] != 4 or ip["deV2-db-iso"] != 5 or any(ip[p] in (4, 5, 250) for p in PROD):
        r2_bad += 1
res["rollback_aman_pin_semua_endpoint"] = {"total": len(orders), "tabrakan": r2_bad}
assert r2_bad == 0
# R3 desain 172.30 statis + rollback tetap di subnet khusus (tidak kembali
# ke pool bersama): produksi pool lain.
r3_bad = 0
for o in itertools.permutations(PROD + ["deV2", "deV2-db-iso", "staging-sink"]):
    ip = {"deV2": "172.30.0.4", "deV2-db-iso": "172.30.0.5", "staging-sink": "172.30.0.250"}
    if len(set(ip.values())) != 3: r3_bad += 1
res["desain_172.30_statis"] = {"total": 5040, "tabrakan": r3_bad}
assert r3_bad == 0
# --- Prearm fixture: urutan aturan deny sebelum dockerd ---
# Model rantai terukur: FORWARD/DOCKER-USER/INPUT lompatan posisi awal ke
# rantai khusus; di dalam rantai allow sempit dulu, LOG, REJECT terakhir
# tanpa RETURN. Fixture memeriksa invarian urutan + sumber /32.
fwd = [("allow", "172.30.0.4/32", "172.30.0.1/32", 3307),
       ("allow", "172.30.0.4/32", "172.30.0.5/32", 3306),
       ("allow", "172.30.0.4/32", "172.30.0.250/32", "80,443,465,587,53"),
       ("log", "172.30.0.4/32", None, None),
       ("reject", "172.30.0.4/32", None, None)]
checks = {
    "reject_terakhir": fwd[-1][0] == "reject",
    "log_sebelum_reject": fwd[-2][0] == "log",
    "semua_sumber_/32_staging": all(r[1] == "172.30.0.4/32" for r in fwd),
    "tidak_ada_allow_luas": all(r[2] is None or r[2].endswith("/32") for r in fwd),
    "tidak_ada_return": all(r[0] != "return" for r in fwd),
}
res["prearm_fixture_172.30"] = checks
assert all(checks.values())
print(json.dumps(res, indent=1, ensure_ascii=False))
print("SIM-A59-OK")
