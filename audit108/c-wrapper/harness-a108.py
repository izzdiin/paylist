#!/usr/bin/env python3
# Audit108 jalur C harness disposable: fixture in-memory
# murni (tanpa MariaDB/server/jaringan/produksi). Menguji
# logika koreksi sempit butir 4 re-audit 7878066769:
# unlock-then-verification-loss, pre-existing active +
# second failure, interruption/unknown, dan recover_park
# yang tetap mencoba lock/park/drain sisanya.
# Bukan bukti runtime MariaDB/staging.
import contextlib, importlib.util, inspect, io, json, os, re, sys
from types import SimpleNamespace

HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location(
    "provision_a108", os.path.join(HERE, "provision-a108.py"))
prov = importlib.util.module_from_spec(spec)
spec.loader.exec_module(prov)
prov.time = SimpleNamespace(sleep=lambda _s: None)  # poll drain

CHECKS = []
def ck(name, cond, detail=""):
    CHECKS.append((name, bool(cond)))
    print("%s %s%s" % ("PASS" if cond else "FAIL", name,
                       (" | " + str(detail)) if detail and not cond else ""))

class FakeDB:
    """Antarmuka rows/run/scalar yang sama dengan DB asli,
    state akun/grant/sesi in-memory + injeksi kegagalan."""
    def __init__(self, key, state="locked-exact"):
        self.key = key
        self.accounts = prov.ACCOUNTS[key]
        self.locked = {u: True for u in self.accounts.values()}
        if state == "active-exact":
            for role, u in self.accounts.items():
                self.locked[u] = (role == "definer")
        self.views = set(prov.VIEWS[key])       # grant notify
        self.proc_grant = True                  # EXECUTE notify
        self.sessions = []                      # [id,user,host,cmd]
        self.log = []
        # injeksi
        self.fail_locked_read_once = set()      # unlock terpasang, verifikasi hilang
        self.interrupt_unlock = set()           # unlock terpasang, KeyboardInterrupt
        self.unknown_unlock = set()             # unlock terpasang, RuntimeError
        self.fail_lock = set()                  # ACCOUNT LOCK gagal, tidak terpasang
        self.fail_revoke = set()                # objek REVOKE gagal non-toleransi
        self.fail_hosts = set()                 # enumerasi host user unknown
        self.fail_all_hosts = False
        self.fail_kill = set()

    def _user(self, sql):
        m = re.search(r"User='([^']+)'", sql)
        return m.group(1) if m else None

    def rows(self, sql):
        if "PROCESSLIST" in sql:
            return [list(s) for s in self.sessions]
        if "mysql.user" in sql:
            user = self._user(sql)
            if self.fail_all_hosts or user in self.fail_hosts:
                raise prov.Block("simulasi enumerasi host unknown %s" % user)
            return [[prov.HOST_PATTERN]] if user in self.locked else []
        if "tables_priv" in sql:
            if "Db<>" in sql:
                return []
            if self._user(sql) == self.accounts["notify"]:
                return [[v, "Select"] for v in sorted(self.views)]
            return []
        if "columns_priv" in sql:
            return []
        if "procs_priv" in sql:
            if "Db<>" in sql:
                return []
            if self._user(sql) == self.accounts["notify"] and self.proc_grant:
                return [[prov.PROC[self.key], "Execute"]]
            return []
        raise AssertionError("query tak dikenal harness: " + sql)

    def scalar(self, sql):
        if "global_priv" in sql:
            user = self._user(sql)
            if user in self.fail_locked_read_once:
                self.fail_locked_read_once.discard(user)
                raise prov.Block(
                    "simulasi verification-loss baca account_locked %s" % user)
            return json.dumps({"account_locked": self.locked[user]})
        raise AssertionError("scalar tak dikenal harness: " + sql)

    def run(self, sql, batch=True):
        self.log.append(sql)
        m = re.match(r"ALTER USER '([^']+)'@'[^']+' ACCOUNT (LOCK|UNLOCK)", sql)
        if m:
            user, action = m.group(1), m.group(2)
            if action == "LOCK" and user in self.fail_lock:
                raise prov.Block("simulasi ACCOUNT LOCK gagal %s" % user)
            self.locked[user] = (action == "LOCK")  # terpasang dulu
            if action == "UNLOCK" and user in self.interrupt_unlock:
                raise KeyboardInterrupt("simulasi interupsi sesudah unlock")
            if action == "UNLOCK" and user in self.unknown_unlock:
                raise RuntimeError("simulasi unknown sesudah unlock")
            return ""
        m = re.match(r"REVOKE (?:SELECT|EXECUTE) ON (?:PROCEDURE )?`[^`]+`\.`([^`]+)` FROM", sql)
        if m:
            obj = m.group(1)
            if obj in self.fail_revoke:
                raise prov.Block("simulasi REVOKE gagal 9999 %s" % obj)
            self.views.discard(obj)
            if obj == prov.PROC[self.key]:
                self.proc_grant = False
            return ""
        m = re.match(r"KILL CONNECTION (\d+)", sql)
        if m:
            sid = int(m.group(1))
            if sid in self.fail_kill:
                raise prov.Block("simulasi KILL gagal %d" % sid)
            self.sessions = [s for s in self.sessions if s[0] != sid]
            return ""
        raise AssertionError("stmt tak dikenal harness: " + sql)

def cfg(key):
    return dict(key=key, schema=prov.PIN_TARGET[key]["schema"])

def prepared(wg_state="locked-exact", v2_state="locked-exact"):
    dbs = {"wg": FakeDB("wg", wg_state), "v2": FakeDB("v2", v2_state)}
    prep = {k: (cfg(k), dbs[k], {"state": s}) for k, s in
            (("wg", wg_state), ("v2", v2_state))}
    return prep, dbs

def fake_verify_exact(db, c, want_state):
    # Pengganti klasifikasi penuh (fingerprint/grant exact di
    # luar cakupan jalur C): pola lock active-exact saja.
    if want_state == "active-exact":
        for role, u in prov.ACCOUNTS[c["key"]].items():
            want_locked = (role == "definer")
            if db.locked[u] is not want_locked:
                raise prov.Block("fake postcondition %s/%s" % (c["key"], role))
    return {"state": want_state}
prov.verify_exact = fake_verify_exact

def capture(fn):
    buf = io.StringIO()
    try:
        with contextlib.redirect_stdout(buf):
            result = fn()
        return result, None, buf.getvalue()
    except BaseException as e:  # harness mencatat, bukan menelan
        return None, e, buf.getvalue()

def all_locked(db):
    return all(db.locked.values())

def parked(db):
    return not db.views and not db.proc_grant

def unlocks(db):
    return [s for s in db.log if "ACCOUNT UNLOCK" in s]

# --- S0: external hold wajib sebelum unlock apa pun ---
prep, dbs = prepared()
_, e, _ = capture(lambda: prov.activate_both(prep, external_hold_confirmed=False))
ck("S0 activate tanpa external-hold ditolak", isinstance(e, prov.Block), e)
ck("S0 nol UNLOCK + semua tetap terkunci",
   not unlocks(dbs["wg"]) and not unlocks(dbs["v2"])
   and all_locked(dbs["wg"]) and all_locked(dbs["v2"]))
args = SimpleNamespace(candidate_dir="/nonexistent", target="both",
                       gate_held=True, activate=True,
                       external_hold_confirmed=False)
rc, e, out = capture(lambda: prov.run_provision(args))
ck("S0 run_provision --activate tanpa external-hold rc=2 sebelum mutasi",
   rc == 2 and e is None and "external-hold-confirmed wajib" in out, (rc, e, out))

# --- S1: aktivasi sukses tidak berubah (regresi) ---
prep, dbs = prepared()
_, e, _ = capture(lambda: prov.activate_both(prep, external_hold_confirmed=True))
ck("S1 aktivasi sukses kedua target", e is None, e)
ck("S1 non-definer unlock, definer tetap terkunci, tanpa park",
   all(dbs[k].locked[prov.ACCOUNTS[k]["definer"]] is True
       and all(dbs[k].locked[u] is False for r, u in prov.ACCOUNTS[k].items()
               if r != "definer")
       and not parked(dbs[k]) for k in ("wg", "v2")))

# --- S2 (wajib): unlock-then-verification-loss ---
prep, dbs = prepared()
dbs["wg"].sessions = [[101, prov.ACCOUNTS["wg"]["notify"], "172.0.0.9", "Sleep"]]
dbs["v2"].sessions = [[201, prov.ACCOUNTS["v2"]["writer"], "172.0.0.9", "Sleep"]]
dbs["wg"].fail_locked_read_once = {prov.ACCOUNTS["wg"]["notify"]}
_, e, out = capture(lambda: prov.activate_both(prep, external_hold_confirmed=True))
msg = str(e)
ck("S2 verification-loss -> Block aktivasi gagal", isinstance(e, prov.Block), e)
ck("S2 attempted wg/notify tercatat walau verifikasi hilang",
   "attempted=[('wg', 'notify')]" in msg, msg)
ck("S2 laporan recover-park kedua target terverifikasi + external hold tetap",
   "recover-park kedua target terverifikasi" in msg
   and "external hold wajib tetap" in msg, msg)
ck("S2 attempted principal akhirnya terkunci terverifikasi",
   dbs["wg"].locked[prov.ACCOUNTS["wg"]["notify"]] is True)
ck("S2 semua principal kedua target terkunci (termasuk belum attempted v2)",
   all_locked(dbs["wg"]) and all_locked(dbs["v2"]))
ck("S2 notify kedua target parked + sesi kandidat 0",
   parked(dbs["wg"]) and parked(dbs["v2"])
   and not dbs["wg"].sessions and not dbs["v2"].sessions)
ck("S2 tepat 1 UNLOCK (wg notify), nol UNLOCK pada pemulihan",
   len(unlocks(dbs["wg"])) == 1 and not unlocks(dbs["v2"]),
   (dbs["wg"].log, dbs["v2"].log))

# --- S3 (wajib): pre-existing active + second failure ---
prep, dbs = prepared(wg_state="active-exact")
dbs["wg"].sessions = [[102, prov.ACCOUNTS["wg"]["writer"], "172.0.0.9", "Sleep"]]
dbs["v2"].fail_locked_read_once = {prov.ACCOUNTS["v2"]["writer"]}
_, e, out = capture(lambda: prov.activate_both(prep, external_hold_confirmed=True))
msg = str(e)
ck("S3 second-target verification-loss -> Block", isinstance(e, prov.Block), e)
ck("S3 previously_active wg + attempted v2 notify/writer dilaporkan",
   "previously_active=['wg']" in msg
   and "('v2', 'notify')" in msg and "('v2', 'writer')" in msg, msg)
ck("S3 previously active wg tidak dilewati: semua principal wg terkunci",
   all_locked(dbs["wg"])
   and any("ACCOUNT LOCK" in s and prov.ACCOUNTS["wg"]["notify"] in s
           for s in dbs["wg"].log))
ck("S3 wg parked + sesi lama terdrain; v2 terkunci/parked",
   parked(dbs["wg"]) and not dbs["wg"].sessions
   and all_locked(dbs["v2"]) and parked(dbs["v2"]))
ck("S3 nol UNLOCK wg, pemulihan tidak unlock",
   not unlocks(dbs["wg"]) and len(unlocks(dbs["v2"])) == 2,
   (dbs["wg"].log, dbs["v2"].log))

# --- S4: interruption sesudah unlock terpasang ---
prep, dbs = prepared()
dbs["wg"].sessions = [[103, prov.ACCOUNTS["wg"]["notify"], "172.0.0.9", "Sleep"]]
dbs["wg"].interrupt_unlock = {prov.ACCOUNTS["wg"]["writer"]}
_, e, out = capture(lambda: prov.activate_both(prep, external_hold_confirmed=True))
msg = str(e)
ck("S4 KeyboardInterrupt diubah Block sesudah containment",
   isinstance(e, prov.Block) and "KeyboardInterrupt" in msg, e)
ck("S4 semua terkunci/parked/sesi 0 sesudah interupsi",
   all_locked(dbs["wg"]) and all_locked(dbs["v2"])
   and parked(dbs["wg"]) and parked(dbs["v2"]) and not dbs["wg"].sessions)

# --- S5: unknown + recovery satu target gagal = partial jujur ---
prep, dbs = prepared(v2_state="active-exact")
dbs["wg"].unknown_unlock = {prov.ACCOUNTS["wg"]["notify"]}
dbs["v2"].fail_all_hosts = True   # recovery v2 unknown, aktivasi melewatinya
_, e, out = capture(lambda: prov.activate_both(prep, external_hold_confirmed=True))
msg = str(e)
ck("S5 unknown -> Block PARTIAL/UNKNOWN", isinstance(e, prov.Block)
   and "PARTIAL/UNKNOWN" in msg and "RuntimeError" in msg, msg)
ck("S5 tidak mengklaim kedua target held/terverifikasi",
   "TIDAK diklaim kedua target held" in msg
   and "recover-park kedua target terverifikasi" not in msg, msg)
ck("S5 wg contained, v2 jujur masih mungkin aktif (non-definer unlock)",
   all_locked(dbs["wg"]) and parked(dbs["wg"])
   and dbs["v2"].locked[prov.ACCOUNTS["v2"]["notify"]] is False)
ck("S5 external hold wajib tetap pada partial",
   "external hold WAJIB tetap" in msg, msg)

# --- S6: recover_park, satu lock gagal -> sisanya tetap dicoba ---
db = FakeDB("wg", "active-exact")
db.locked[prov.ACCOUNTS["wg"]["definer"]] = False
db.fail_lock = {prov.ACCOUNTS["wg"]["writer"]}
db.sessions = [[104, prov.ACCOUNTS["wg"]["notify"], "172.0.0.9", "Sleep"],
               [105, prov.ACCOUNTS["wg"]["writer"], "172.0.0.9", "Sleep"]]
_, e, _ = capture(lambda: prov.recover_park(db, cfg("wg")))
msg = str(e)
ck("S6 lock writer gagal -> Block PARTIAL/UNKNOWN",
   isinstance(e, prov.Block) and "PARTIAL/UNKNOWN" in msg
   and "writer" in msg, msg)
ck("S6 principal lain tetap terkunci, writer jujur belum terkunci",
   all(db.locked[u] for r, u in prov.ACCOUNTS["wg"].items() if r != "writer")
   and db.locked[prov.ACCOUNTS["wg"]["writer"]] is False)
ck("S6 park + drain tetap jalan walau lock gagal, nol UNLOCK",
   parked(db) and not db.sessions and not unlocks(db))

# --- S7: recover_park, park gagal -> drain tetap jalan (inti a107) ---
db = FakeDB("v2", "active-exact")
db.fail_revoke = {prov.VIEWS["v2"][0]}
db.sessions = [[202, prov.ACCOUNTS["v2"]["notify"], "172.0.0.9", "Sleep"]]
_, e, _ = capture(lambda: prov.recover_park(db, cfg("v2")))
msg = str(e)
ck("S7 park gagal -> Block PARTIAL/UNKNOWN, bukan contained",
   isinstance(e, prov.Block) and "park notify gagal" in msg, msg)
ck("S7 semua principal terkunci + sesi terdrain walau park gagal",
   all_locked(db) and not db.sessions)
ck("S7 REVOKE sisanya tetap dicoba (view lain + proc tercabut)",
   db.views == {prov.VIEWS["v2"][0]} and db.proc_grant is False
   and not unlocks(db), db.views)

# --- S8: recover_park, enumerasi satu principal unknown ---
db = FakeDB("wg", "active-exact")
db.fail_hosts = {prov.ACCOUNTS["wg"]["writer"]}
db.sessions = [[106, prov.ACCOUNTS["wg"]["notify"], "172.0.0.9", "Sleep"]]
_, e, _ = capture(lambda: prov.recover_park(db, cfg("wg")))
msg = str(e)
ck("S8 enumerasi writer unknown -> Block PARTIAL/UNKNOWN",
   isinstance(e, prov.Block) and "enumerasi host unknown" in msg, msg)
ck("S8 principal terjangkau terkunci, park+drain jalan, nol UNLOCK",
   all(db.locked[u] for r, u in prov.ACCOUNTS["wg"].items() if r != "writer")
   and parked(db) and not db.sessions and not unlocks(db))

# --- S9: recover_park, satu KILL gagal -> KILL sisanya + verifikasi sesi ---
db = FakeDB("wg", "active-exact")
db.sessions = [[107, prov.ACCOUNTS["wg"]["notify"], "172.0.0.9", "Sleep"],
               [108, prov.ACCOUNTS["wg"]["writer"], "172.0.0.9", "Sleep"]]
db.fail_kill = {107}
_, e, _ = capture(lambda: prov.recover_park(db, cfg("wg")))
msg = str(e)
ck("S9 KILL gagal -> Block PARTIAL/UNKNOWN sesi belum terdrain",
   isinstance(e, prov.Block) and "belum terdrain" in msg, msg)
ck("S9 sesi lain tetap dimatikan, semua terkunci/parked, nol UNLOCK",
   [s[0] for s in db.sessions] == [107] and all_locked(db)
   and parked(db) and not unlocks(db))

# --- S10: recover_park sukses tetap contained (regresi) ---
db = FakeDB("v2", "active-exact")
db.sessions = [[203, prov.ACCOUNTS["v2"]["worker"], "172.0.0.9", "Sleep"]]
result, e, _ = capture(lambda: prov.recover_park(db, cfg("v2")))
ck("S10 recover_park sukses = contained terverifikasi lock+sesi",
   result == "contained" and e is None and all_locked(db)
   and parked(db) and not db.sessions, (result, e))

# --- S11: statis sempit ---
src_act = inspect.getsource(prov.activate_both)
ck("S11 attempted.append mendahului set_account_lock unlock",
   src_act.index("attempted.append") < src_act.index("set_account_lock(db, c, role, False)"))
ck("S11 recover_park/park tidak memuat UNLOCK",
   "UNLOCK" not in inspect.getsource(prov.recover_park)
   and "UNLOCK" not in inspect.getsource(prov.park))

passed = sum(1 for _, ok in CHECKS if ok)
print("HASIL harness-a108 disposable in-memory: %d/%d PASS, %d FAIL"
      % (passed, len(CHECKS), len(CHECKS) - passed))
sys.exit(0 if passed == len(CHECKS) else 1)
