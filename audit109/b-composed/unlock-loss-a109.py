#!/usr/bin/env python3
"""Audit109-B targeted: unlock-verification-loss pada DB
disposable nyata (WG 11.8.9 + deV2 11.4.14, skema aktual
74 trigger). Mengimpor salinan harness provision-a108
(re-pin target/fingerprint/rendered iso saja; logika wrapper
final tidak diubah), membangun prepared locked-exact persis
run_provision, lalu monkeypatch set_account_lock HANYA di
proses ini: unlock wg/writer benar-benar terpasang di
MariaDB, sesudah itu verifikasi disimulasikan hilang
(RuntimeError). activate_both final wajib recover-park
kedua target; postcondition diperiksa terhadap DB nyata:
state locked-parked kedua billing, semua principal
account_locked=True, sesi kandidat nol. Bukan bukti
kegagalan jaringan nyata; label persis itu.
Env: A106_* sama runner. Argumen: path provision-harness.py
"""
import importlib.util
import sys

spec = importlib.util.spec_from_file_location("prov", sys.argv[1])
prov = importlib.util.module_from_spec(spec)
spec.loader.exec_module(prov)

prepared = {}
for key in ("wg", "v2"):
    c = prov.cfg_for(key)
    db = prov.DB(c)
    info = prov.preflight(db, c)
    assert info["state"] == "locked-exact", (key, info["state"])
    prepared[key] = (c, db, info)
print("prepared locked-exact kedua billing")

orig = prov.set_account_lock
fired = []


def patched(db, c, role, locked):
    orig(db, c, role, locked)
    if c["key"] == "wg" and role == "writer" and locked is False:
        fired.append((c["key"], role))
        raise RuntimeError(
            "simulasi verifikasi account_locked hilang "
            "sesudah unlock wg/writer terpasang")


prov.set_account_lock = patched
try:
    prov.activate_both(prepared, external_hold_confirmed=True)
    print("FAIL activate_both tidak raise")
    sys.exit(1)
except prov.Block as e:
    msg = str(e)
    print("BLOCK tertangkap: " + msg)
    assert fired == [("wg", "writer")], fired
    assert "attempted=[('wg', 'notify'), ('wg', 'writer')]" in msg, msg
    assert "recover-park kedua target terverifikasi" in msg, msg
    assert "PARTIAL" not in msg, msg
print("PASS unlock-loss: attempted sebelum unlock, "
      "recover-park kedua target terverifikasi")

# Postcondition DB nyata (bukan klaim log saja)
for key in ("wg", "v2"):
    c, db, _ = prepared[key]
    info = prov.classify_target(db, c)
    assert info["state"] == "locked-parked", (key, info["state"])
    for role, user in prov.ACCOUNTS[key].items():
        got = prov.locked_state(db, user, prov.HOST_PATTERN)
        assert got is True, (key, role, got)
    users = ",".join(prov.qlit(u) for u in prov.ACCOUNTS[key].values())
    sess = db.scalar(
        "SELECT COUNT(*) FROM information_schema.PROCESSLIST "
        "WHERE USER IN (%s)" % users)
    assert str(sess) == "0", (key, sess)
    print("PASS postcondition %s state=locked-parked "
          "6/6 account_locked=True sesi_kandidat=0" % key)
print("RESULT unlock-loss-a109 PASS=3 FAIL=0")
