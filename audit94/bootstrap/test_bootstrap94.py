#!/usr/bin/env python3
"""Audit94-B uji iso lokal bootstrap BLOCK (tanpa DB/produksi).

Kredit iso = penghitung harness: 1 hanya bila recovery candidate
(genesis..release_outcome seq2) ter-ack penuh dari sink; jalur
BLOCK wajib 0. Bukan kredit DB nyata, dinyatakan apa adanya.
PHP authority diuji terpisah (php-gate94.php di laptopgrt2) +
cek statis paritas di sini."""
import hashlib, json, os, sys, tempfile, threading
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from checkpoint_sink import Sink, make_handler, ZERO
from checkpoint_client import (CheckpointClient, CheckpointBlock,
                               empty_sink_gate)
from http.server import ThreadingHTTPServer

P = F = 0
def ck(name, cond):
    global P, F
    if cond: P += 1; print("PASS", name)
    else: F += 1; print("FAIL", name)

GEN = hashlib.sha256(b"genesis-a94").hexdigest()
H = lambda n: hashlib.sha256(("head-%d" % n).encode()).hexdigest()
KEY = "ab" * 32
PID = "prov-a94-bootstrap-01"
AUTH = "a94-staging"

def cfg(store, mode="bootstrap_genesis", pid=PID, auth=AUTH, gen=GEN):
    return {"authority_id": auth, "genesis_sha256": gen,
            "hmac_key_hex": KEY, "store_path": store,
            "provisioning": {"mode": mode, "provision_id": pid,
                             "authority_id": auth,
                             "genesis_sha256": gen}}

def serve(sink, mode="bootstrap_genesis", pid=PID):
    srv = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(sink))
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    return srv, CheckpointClient(
        "http://127.0.0.1:%d" % srv.server_address[1],
        AUTH, GEN, KEY, mode, pid)

def blocked_start(c):
    try:
        s = Sink(c); s.close(); return False
    except SystemExit:
        return True

def blocked(fn):
    try:
        fn(); return False
    except CheckpointBlock:
        return True

def recovery_credit(cli, mode, candidate):
    """Cermin keputusan recovery PHP: latest kosong -> gerbang
    -> push berurutan. Kredit 1 hanya outcome seq2 ter-ack."""
    tail = candidate[-1][0]
    try:
        latest = cli.latest(allow_empty=True)
    except CheckpointBlock:
        return 0
    if latest is None and empty_sink_gate(mode, tail) is not None:
        return 0
    prev_seq, prev_head, prev_cp = -1, ZERO, ZERO
    if latest is not None:
        return 0  # harness ini hanya jalur sink kosong
    credit = 0
    for seq, head, kind in candidate:
        try:
            ack = cli.checkpoint(seq, head, kind, prev_seq,
                                 prev_head, prev_cp)
        except CheckpointBlock:
            return credit
        if kind == "release_outcome":
            credit = 1
        prev_seq, prev_head, prev_cp = seq, head, \
            ack["checkpoint_sha256"]
    return credit

OLD_CANDIDATE = [(0, GEN, "authority_genesis"),
                 (1, H(1), "origin_reservation"),
                 (2, H(2), "release_outcome")]

# --- 1. Bootstrap segar genesis-only positif + established ---
tmp = tempfile.mkdtemp(prefix="a94-")
store = os.path.join(tmp, "cp.jsonl")
sink = Sink(cfg(store))
ck("bootstrap store hilang dibuat eksplisit kosong",
   os.path.exists(store) and os.path.getsize(store) == 0)
srv, cli = serve(sink)
ck("signed-empty bootstrap diterima recovery",
   cli.latest(allow_empty=True) is None)
ck("latest normal kosong BLOCK", blocked(lambda: cli.latest()))
ck("append seq1 langsung ke sink kosong ditolak genesis-only",
   blocked(lambda: cli.checkpoint(
       1, H(1), "origin_reservation", 0, GEN, ZERO)))
ck("kandidat lama tail2 ke sink kosong BLOCK nol kredit iso",
   recovery_credit(cli, "bootstrap_genesis", OLD_CANDIDATE) == 0
   and os.path.getsize(store) == 0)
a0 = cli.checkpoint(0, GEN, "authority_genesis", -1, ZERO, ZERO)
ck("genesis ack established=true", a0["ack"] == "appended"
   and a0["established"] is True)
ck("marker established persisten 0600",
   os.path.exists(store + ".established.json")
   and (os.stat(store + ".established.json").st_mode & 0o777)
       == 0o600)
a1 = cli.checkpoint(1, H(1), "receipt_check", 0, GEN,
                    a0["checkpoint_sha256"])
ck("receipt_check seq1 sesudah genesis ack",
   a1["ack"] == "appended")
# Regresi CAS audit93: cabang basi ditolak, retry persis dedupe.
ck("cabang basi seq1 lain ditolak 409", blocked(
    lambda: cli.checkpoint(1, H(11), "release_decision", 0, GEN,
                           a0["checkpoint_sha256"])))
ck("retry persis dedupe", cli.checkpoint(
    1, H(1), "receipt_check", 0, GEN,
    a0["checkpoint_sha256"])["ack"] == "duplicate")
try:
    Sink(cfg(store, "established")); second = False
except SystemExit:
    second = True
ck("writer kedua flock BLOCK", second)
srv.shutdown(); sink.close()
# Restart established: prefix sah, suffix lanjut.
sink = Sink(cfg(store, "established"))
srv, cli = serve(sink, "established")
ck("restart established latest seq1 prefix sah",
   cli.latest()["seq"] == 1
   and cli.latest()["established"] is True)
a2 = cli.checkpoint(2, H(2), "release_decision", 1, H(1),
                    a1["checkpoint_sha256"])
ck("suffix seq2 di atas prefix sah ack", a2["ack"] == "appended")
srv.shutdown(); sink.close()

# --- 2. Established hilang: BLOCK, tidak dibuat ulang, nol kredit
os.unlink(store)
ck("established store hilang BLOCK mode established",
   blocked_start(cfg(store, "established"))
   and not os.path.exists(store))
ck("established store hilang BLOCK walau config bootstrap "
   "(marker terkonsumsi)",
   blocked_start(cfg(store, "bootstrap_genesis"))
   and not os.path.exists(store))
# Kredit iso jalur ini: sink tidak bisa start -> recovery tidak
# pernah push kandidat lama.
credit = 0
try:
    s = Sink(cfg(store, "established")); s.close(); credit = 1
except SystemExit:
    credit = 0
ck("store hilang + kandidat lama BLOCK nol kredit iso",
   credit == 0 and not os.path.exists(store))

# --- 3. Established kosong: BLOCK kedua mode, tetap kosong ---
open(store, "w").close(); os.chmod(store, 0o600)
ck("established store kosong BLOCK mode established",
   blocked_start(cfg(store, "established"))
   and os.path.getsize(store) == 0)
ck("established store kosong BLOCK walau config bootstrap",
   blocked_start(cfg(store, "bootstrap_genesis"))
   and os.path.getsize(store) == 0)

# --- 4. Pin/config lama/dir/symlink negatif ---
tmp2 = tempfile.mkdtemp(prefix="a94b-")
store2 = os.path.join(tmp2, "cp.jsonl")
old = cfg(store2); del old["provisioning"]
ck("config sink lama tanpa pin BLOCK start",
   blocked_start(old) and not os.path.exists(store2))
bad = cfg(store2); bad["provisioning"]["authority_id"] = "lain-auth"
ck("pin authority tak persis BLOCK", blocked_start(bad))
bad = cfg(store2); bad["provisioning"]["genesis_sha256"] = H(9)
ck("pin genesis tak persis BLOCK", blocked_start(bad))
bad = cfg(store2, pid="pendek")
ck("provision_id invalid BLOCK", blocked_start(bad))
os.chmod(tmp2, 0o755)
ck("direktori store 0755 BLOCK", blocked_start(cfg(store2)))
os.chmod(tmp2, 0o700)
target = os.path.join(tmp2, "target.jsonl")
open(target, "w").close(); os.chmod(target, 0o600)
os.symlink(target, store2)
ck("store symlink BLOCK", blocked_start(cfg(store2)))
os.unlink(store2)
# Marker provision_id lain: established milik provisi lain BLOCK.
sink = Sink(cfg(store2)); srv, cli = serve(sink)
cli.checkpoint(0, GEN, "authority_genesis", -1, ZERO, ZERO)
srv.shutdown(); sink.close()
ck("marker provision_id lain BLOCK",
   blocked_start(cfg(store2, "established",
                     pid="prov-a94-bootstrap-02")))
# Client established menolak signed-empty bootstrap; pin lain BLOCK.
tmp3 = tempfile.mkdtemp(prefix="a94c-")
store3 = os.path.join(tmp3, "cp.jsonl")
sink = Sink(cfg(store3)); srv, cli = serve(sink, "established")
ck("client established signed-empty BLOCK (bukan recovery)",
   blocked(lambda: cli.latest(allow_empty=True)))
srv.shutdown()
srv, cli = serve(sink, "bootstrap_genesis",
                 pid="prov-a94-bootstrap-99")
ck("latest provision_id tak persis BLOCK",
   blocked(lambda: cli.latest(allow_empty=True)))
srv.shutdown(); sink.close()
ck("gerbang murni established tail0 BLOCK",
   empty_sink_gate("established", 0) is not None)
ck("gerbang murni bootstrap tail2 BLOCK",
   empty_sink_gate("bootstrap_genesis", 2) is not None)
ck("gerbang murni bootstrap tail0 lolos",
   empty_sink_gate("bootstrap_genesis", 0) is None)

# --- 5. Statis PHP kedua tree ---
here = os.path.dirname(os.path.abspath(__file__))
auth = open(os.path.join(
    here, "merged-final/paylist/release_authority.php")).read()
auth2 = open(os.path.join(
    here, "merged-final/bayarQR/release_authority.php")).read()
ck("authority kedua tree identik", auth == auth2)
ck("PHP validate pin provisi wajib",
   "paylist_checkpoint_empty_sink_gate" in auth
   and "['bootstrap_genesis', 'established']" in auth
   and "provision_id" in auth)
ck("PHP recovery gerbang sink kosong sebelum push",
   "BLOCK_CHECKPOINT_BOOTSTRAP" in auth
   and auth.index("paylist_checkpoint_empty_sink_gate(\n"
                  "                $cfg, (int)$tail['seq'])")
       < auth.index("for ($i = $startSeq;"))
ck("PHP signed-empty established empty=false",
   "established kosong/hilang — BLOCK, tidak re-bootstrap"
   in auth)
ck("PHP ack verifikasi pin+genesis established",
   "provision_id'] ?? '')\n                === (string)($cfg"
   in auth or "['provision_id'] ?? '')" in auth)

print("TOTAL %d/%d" % (P, F))
sys.exit(1 if F else 0)
