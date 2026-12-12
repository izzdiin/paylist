#!/usr/bin/env python3
# Migrasi salinan regresi a39-final -> a40-final (Audit40).
# Hanya gerbang SHA diarahkan ke SHA live Audit40 (poin 1/2/4):
# deV2 qris_match, warganet paylist_match/paylist_apply/effect_outbox.
# Ekspektasi harness tidak diubah.
import pathlib, sys
B = pathlib.Path(__file__).parent
REPL = [
    # deV2 qris_match audit39 -> audit40 (helper tanggal WIB + jendela WIB)
    ("2aa1d8028c3dab6515d4fc134b93d344fac5f6911c79194c83825e9a0daa7e6d",
     "8e432b36c2b56293fc08212b7ff69555839d35fe476aef6e8983b29c23d27248"),
    # warganet paylist_match audit39 -> audit40 (manual-ledger plant/hold, tanggal WIB)
    ("0f08675fb4c30e68ae88471cbc77f080f7fa9f71d8538588585bcdba59512daf",
     "94c261fbfe0a91e1c3f4eb2a0e27436a360654b8ddf7d2a6137adbab60474929"),
    # warganet paylist_apply audit39 -> audit40
    ("a77e730cafcc402b785d93280bc9afa20d151e75c88c678543ffbdb29fdb9a99",
     "2ddeb8c1074bc6af1ac5002e5b2b4b8663fa192d526e4200fe44870c3e475f19"),
    # warganet effect_outbox audit39 -> audit40 (kolom source)
    ("061ad979e6e544a39958a724d5eef1db5c84e91eec3868581266674539af9fad",
     "685f1400d52f07a6c0176e6c5a41406720daa5b9fe7d08abe7d21d504d80aa9e"),
    # fix1020 (regresi rerun audit39-p0 wg): klasifikasi errno 1020
    ("94c261fbfe0a91e1c3f4eb2a0e27436a360654b8ddf7d2a6137adbab60474929",
     "8464f33c0faa55f7b1686418ac80ec97395f337586ff06b61ad7c465ad3f276d"),
    ("2ddeb8c1074bc6af1ac5002e5b2b4b8663fa192d526e4200fe44870c3e475f19",
     "50670caa28a9f2520d0882d3a992a79849f0d2b3726ffe2de5732aed035f11a9"),
]
n = 0
for p in sorted(B.rglob("*.sh")):
    s = p.read_text()
    orig = s
    for old, new in REPL:
        s = s.replace(old, new)
    if s != orig:
        p.write_text(s); n += 1; print("OK SHA", p.relative_to(B))

# Perbaikan harness x4c deV2 (ditemukan drive ringkas p35): cleanup
# memakai sentinel idList='0' bila fixture log sudah bersih, lalu
# DELETE klaim log_id IN (0) menghapus SEMUA klaim log_id=0
# (manual-ledger + backfill Audit40: klaim deV2 73 -> 54,
# uncovered 0 -> 19). Sentinel wajib -1; log_id=0 bukan fixture.
_x4c = B / "regress-dev2/regress-x4c/a35x4c-harness-dev2.php"
_xs = _x4c.read_text()
if "$idList = $ids ? implode(',', $ids) : '0';" in _xs:
    _x4c.write_text(_xs.replace(
        "$idList = $ids ? implode(',', $ids) : '0';",
        "$idList = $ids ? implode(',', $ids) : '-1'; // Audit40: log_id=0 = klaim manual/backfill, bukan fixture", 1))
    print("OK x4c sentinel -1")
print(f"berkas dimigrasi: {n}")
if n == 0:
    sys.exit(1)
