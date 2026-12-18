#!/usr/bin/env python3
"""Audit93 checkpoint failure/recovery vs kriteria re-audit
7842318680 P0. Sintetis lokal, tanpa jaringan/produksi.

Modul diuji = checkpoint_sink/client yang tersedia (default
audit92-work/recovery; override env CHECKPOINT_DIR bila fix
audit93 saudara tersedia). Kriteria PASS = perilaku aman yang
diminta re-audit, BUKAN perilaku kode saat ini: cacat yang
direproduksi re-audit tampil FAIL apa adanya.

K2/K3: sink wajib CAS expected prior seq/head + linkage head
journal berurutan; writer basi bersamaan tepat satu ack.
K4: receipt_check wajib bisa dicheckpoint (checkpoint tiap
append journal) agar exact-tail tidak putus operasi normal.
K10: integrasi PHP di authority final gabungan wajib ada.
"""
import hashlib, os, sys, tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
CKDIR = os.environ.get("CHECKPOINT_DIR") or os.path.normpath(
    os.path.join(HERE, "..", "..", "audit92-work", "recovery"))
sys.path.insert(0, CKDIR)
import checkpoint_sink as _sinkmod  # noqa: E402
from checkpoint_sink import Sink, sign  # noqa: E402
CAS = "prev_seq" in getattr(_sinkmod, "REQ_FIELDS", ())
ZERO = "0" * 64
from checkpoint_client import CheckpointClient, CheckpointBlock  # noqa: E402

GEN = hashlib.sha256(b"audit93-genesis-sintetis").hexdigest()
KEY = hashlib.sha256(b"audit93-key-sintetis-bukan-secret").hexdigest()
H = lambda n: hashlib.sha256(("audit93-head-%s" % n).encode()).hexdigest()
PASS = FAIL = 0

def ck(label, cond, extra=""):
    global PASS, FAIL
    if cond:
        PASS += 1; print("PASS %s %s" % (label, extra))
    else:
        FAIL += 1; print("FAIL %s %s" % (label, extra))

def cfg(path):
    return {"authority_id": "audit93-sintetis", "genesis_sha256": GEN,
            "hmac_key_hex": KEY, "store_path": path}

def req(seq, head, kind, prev=None, **extra):
    # prev=(prev_seq, prev_head, prev_checkpoint) untuk protokol CAS
    # audit93; protokol audit92 mengabaikannya (cacat K2/K3).
    r = {"v": 2 if CAS else 1, "authority_id": "audit93-sintetis",
         "genesis_sha256": GEN, "seq": seq, "head_sha256": head,
         "kind": kind}
    if CAS:
        ps, ph, pc = prev if prev else (-1, ZERO, ZERO)
        r.update({"prev_seq": ps, "prev_head_sha256": ph,
                  "prev_checkpoint_sha256": pc})
    r.update(extra)
    r["hmac"] = sign(KEY, r)
    return r

class Wrap:
    """Lacak tail ter-ack untuk CAS prev yang benar."""
    def __init__(self, sink):
        self.s = sink; self.tail = (-1, ZERO, ZERO)
    def append(self, seq, head, kind, prev=None, **extra):
        code, body = self.s.append(
            req(seq, head, kind, prev or self.tail, **extra))
        if code == 200 and body.get("ack") == "appended":
            self.tail = (seq, head, body["checkpoint_sha256"])
        return code, body
    @property
    def records(self):
        return self.s.records
    def latest(self):
        return self.s.latest()
    def close(self):
        if hasattr(self.s, "close"):
            self.s.close()

tmp = tempfile.mkdtemp(prefix="a93-ckpt-")
print("modul checkpoint:", CKDIR)
for f in ("checkpoint_sink.py", "checkpoint_client.py"):
    p = os.path.join(CKDIR, f)
    if os.path.exists(p):
        print(f, "sha256=" + hashlib.sha256(open(p, "rb").read()).hexdigest())

# K1 genesis + seq1
s = Wrap(Sink(cfg(os.path.join(tmp, "k1.jsonl"))))
c1, _ = s.append(0, GEN, "authority_genesis")
c2, _ = s.append(1, H("A1"), "origin_reservation")
ck("K1 genesis seq0 + reservasi seq1 ack", c1 == 200 and c2 == 200,
   "codes=%s,%s" % (c1, c2))

# K2 cabang tak berhubungan / expected-prev salah wajib ditolak
c3, b3 = s.append(2, H("B2-unrelated"), "release_outcome",
                  prev=(1, H("salah"), s.tail[2]))
ck("K2 seq lebih tinggi cabang lain/expected-prev salah ditolak CAS",
   c3 != 200, "code=%s body=%s" % (c3, b3))

# K5 retry duplikat persis dedupe (ack hilang aman diulang)
s5 = Wrap(Sink(cfg(os.path.join(tmp, "k5.jsonl"))))
s5.append(0, GEN, "authority_genesis")
s5.append(1, H("A1"), "origin_reservation")
c5, b5 = s5.append(1, H("A1"), "origin_reservation",
                   prev=(0, GEN, s5.records[0]["checkpoint_sha256"]))
ck("K5 retry identik dedupe ack tanpa append kedua",
   c5 == 200 and b5.get("ack") == "duplicate"
   and len(s5.records) == 2, "code=%s body=%s" % (c5, b5))

# K6 rollback/fork seq sama head beda ditolak
c6, _ = s5.append(1, H("fork"), "origin_reservation",
                  prev=(0, GEN, s5.records[0]["checkpoint_sha256"]))
ck("K6 fork seq sama head beda ditolak", c6 == 409, "code=%s" % c6)

# K3 dua writer basi bersamaan: tepat satu ack
p3 = os.path.join(tmp, "k3.jsonl")
sa = Wrap(Sink(cfg(p3))); sa.append(0, GEN, "authority_genesis")
sa.append(1, H("A1"), "origin_reservation")
try:
    sb = Wrap(Sink(cfg(p3)))  # instance kedua, tail sama
    sb.tail = sa.tail
    ca, _ = sa.append(2, H("writer-a"), "release_outcome")
    cb, _ = sb.append(2, H("writer-b"), "release_outcome")
    k3 = sorted([ca, cb]) == [200, 409]; k3x = "codes=%s,%s" % (ca, cb)
    sb.close()
except SystemExit as e:
    k3 = True; k3x = "writer kedua BLOCK saat start: %s" % e
ck("K3 dua Sink writer basi seq sama: tepat satu ack (ownership/CAS)",
   k3, k3x)
sa.close()
try:
    Sink(cfg(p3)).close() if hasattr(Sink, "close") else Sink(cfg(p3))
    restart_ok = True
except SystemExit:
    restart_ok = False
ck("K3b restart sesudah writer bersamaan: rantai utuh, bukan BLOCK",
   restart_ok)

# K4 receipt_check bisa dicheckpoint (exact-tail operasi normal)
cli = CheckpointClient("http://127.0.0.1:1", "audit93-sintetis", GEN, KEY)
try:
    if CAS:
        cli.checkpoint(2, H("rc"), "receipt_check", 1, H("A1"), ZERO)
    else:
        cli.checkpoint(2, H("rc"), "receipt_check")
    k4 = False; k4x = "lolos client (sink mati harusnya BLOCK sesudah kind lolos)"
except CheckpointBlock as e:
    k4 = "BLOCK_CHECKPOINT_KIND" not in str(e)
    k4x = str(e)
ck("K4 kind receipt_check diterima protokol checkpoint", k4, k4x)
c4, b4 = s5.append(2, H("rc"), "receipt_check")
ck("K4b sink menerima checkpoint receipt_check seq berurutan",
   c4 == 200, "code=%s body=%s" % (c4, b4))

# K7 sink mati: client BLOCK fail-closed
try:
    cli.latest(); k7 = False
except CheckpointBlock:
    k7 = True
ck("K7 sink tak terjangkau: client BLOCK fail-closed", k7)

# K8 restart latest lestari + tamper BLOCK
_latest5 = dict(s5.latest()); s5.close()
s8 = Sink(cfg(os.path.join(tmp, "k5.jsonl")))
ck("K8 restart latest lestari seq/head persis",
   s8.latest()["seq"] == _latest5["seq"]
   and s8.latest()["head_sha256"] == _latest5["head_sha256"])
p8 = os.path.join(tmp, "tamper.jsonl")
st = Wrap(Sink(cfg(p8))); st.append(0, GEN, "authority_genesis"); st.close()
raw = open(p8).read().replace(GEN[:8], "deadbeef", 1)
open(p8, "w").write(raw)
try:
    Sink(cfg(p8)); k8b = False
except SystemExit:
    k8b = True
ck("K8b store tamper: load BLOCK", k8b)

# K9 partial-write (baris terpotong tanpa newline): load BLOCK,
# tidak append di atas keadaan disk tak pasti
p9 = os.path.join(tmp, "partial.jsonl")
sp = Wrap(Sink(cfg(p9))); sp.append(0, GEN, "authority_genesis"); sp.close()
with open(p9, "ab") as fh:
    fh.write(b'{"seq":1,"head_sha256":"abc')
try:
    Sink(cfg(p9)); k9 = False
except SystemExit:
    k9 = True
ck("K9 partial-write terpotong: load BLOCK", k9)

# K10 integrasi PHP authority final gabungan
auth = open(os.path.join(HERE, "final", "paylist",
                         "release_authority.php")).read()
ck("K10 checkpoint terintegrasi authority PHP final (pre/post-effect gate)",
   "checkpoint" in auth.lower(),
   "grep checkpoint authority final: %s" %
   ("ada" if "checkpoint" in auth.lower() else "tidak ada"))

print("AUDIT93 checkpoint PASS=%d FAIL=%d" % (PASS, FAIL))
sys.exit(0 if FAIL == 0 else 1)
