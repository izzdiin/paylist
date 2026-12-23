#!/usr/bin/env python3
"""Audit93 uji kecil kritis lokal (tanpa DB/produksi)."""
import hashlib, json, os, sys, tempfile, threading
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import checkpoint_sink as sinkmod
from checkpoint_sink import Sink, make_handler, sign, ZERO
from checkpoint_client import CheckpointClient, CheckpointBlock
from marker_inventory import classify
from http.server import ThreadingHTTPServer
import urllib.request, urllib.error

P = F = 0
def ck(name, cond):
    global P, F
    if cond: P += 1; print("PASS", name)
    else: F += 1; print("FAIL", name)

GEN = hashlib.sha256(b"genesis-a93").hexdigest()
H = lambda n: hashlib.sha256(("head-%d" % n).encode()).hexdigest()
KEY = "ab" * 32
tmp = tempfile.mkdtemp(prefix="a93-")
cfg = {"authority_id": "a93-staging", "genesis_sha256": GEN,
       "hmac_key_hex": KEY, "store_path": os.path.join(tmp, "cp.jsonl")}
sink = Sink(cfg)
srv = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(sink))
threading.Thread(target=srv.serve_forever, daemon=True).start()
base = "http://127.0.0.1:%d" % srv.server_address[1]
cli = CheckpointClient(base, "a93-staging", GEN, KEY)

def blocked(fn):
    try:
        fn(); return False
    except CheckpointBlock:
        return True

ck("latest kosong BLOCK normal", blocked(lambda: cli.latest()))
ck("latest kosong terbukti untuk recovery",
   cli.latest(allow_empty=True) is None)
ck("genesis CAS ack", cli.checkpoint(
    0, GEN, "authority_genesis", -1, ZERO, ZERO)["ack"] == "appended")
lat = cli.assert_exact_tail(0, GEN, "authority_genesis")
ck("exact tail genesis", lat["seq"] == 0)
# Cabang tak terkait seq lebih tinggi (cacat re-audit): ditolak.
ck("cabang seq2 tanpa ancestry ditolak", blocked(lambda: cli.checkpoint(
    2, H(2), "origin_reservation", 1, H(99), lat["checkpoint_sha256"])))
ck("lompat seq ditolak", blocked(lambda: cli.checkpoint(
    5, H(5), "origin_reservation", 0, GEN, lat["checkpoint_sha256"])))
ck("prev_head salah ditolak", blocked(lambda: cli.checkpoint(
    1, H(1), "origin_reservation", 0, H(99),
    lat["checkpoint_sha256"])))
ck("prev_checkpoint salah ditolak", blocked(lambda: cli.checkpoint(
    1, H(1), "origin_reservation", 0, GEN, H(99))))
ack1 = cli.checkpoint(1, H(1), "origin_reservation", 0, GEN,
                      lat["checkpoint_sha256"])
ck("reservasi seq1 ack", ack1["ack"] == "appended")
# Dua penulis basi dari tail sama: pertama menang, kedua 409.
lat1 = cli.latest()
a = cli.checkpoint(2, H(2), "receipt_check", 1, H(1),
                   lat1["checkpoint_sha256"])
ck("receipt_check tercheckpoint seq2", a["ack"] == "appended")
ck("penulis basi seq2 cabang lain ditolak",
   blocked(lambda: cli.checkpoint(2, H(22), "release_decision",
                                  1, H(1), lat1["checkpoint_sha256"])))
ck("retry persis receipt_check dedupe", cli.checkpoint(
    2, H(2), "receipt_check", 1, H(1),
    lat1["checkpoint_sha256"])["ack"] == "duplicate")
lat2 = cli.assert_exact_tail(2, H(2), "receipt_check")
ck("exact tail sesudah receipt_check (release berikutnya lolos)",
   lat2["seq"] == 2)
ack3 = cli.checkpoint(3, H(3), "release_decision", 2, H(2),
                      lat2["checkpoint_sha256"])
ck("decision sesudah receipt_check ack", ack3["ack"] == "appended")
ck("kind asing ditolak", blocked(lambda: cli.checkpoint(
    4, H(4), "kind_asing", 3, H(3), ack3["checkpoint_sha256"])))
bad = CheckpointClient(base, "a93-staging", GEN, "cd" * 32)
ck("HMAC salah ditolak append",
   blocked(lambda: bad.checkpoint(4, H(4), "release_outcome",
                                  3, H(3), ack3["checkpoint_sha256"])))
ck("latest tanpa auth sah ditolak", blocked(lambda: bad.latest()))
# GET tanpa header auth mentah
try:
    urllib.request.urlopen(base + "/latest", timeout=2); code = 200
except urllib.error.HTTPError as e:
    code = e.code
ck("GET /latest tanpa HMAC 403", code == 403)
for method in ("PUT", "PATCH", "DELETE"):
    req = urllib.request.Request(base + "/checkpoint", data=b"{}",
                                 method=method)
    try:
        urllib.request.urlopen(req, timeout=2); code = 200
    except urllib.error.HTTPError as e:
        code = e.code
    ck("rute %s tidak ada (%d)" % (method, code), code in (404, 501))
# Single-writer: instans kedua atas store sama BLOCK.
try:
    Sink(cfg); second_blocked = False
except SystemExit:
    second_blocked = True
ck("writer kedua store sama BLOCK flock", second_blocked)
# Gagal fsync: poison, tidak ack, append/latest berikutnya BLOCK.
real_fsync = os.fsync
sinkmod.os.fsync = lambda fd: (_ for _ in ()).throw(OSError("fsync"))
try:
    lat3 = cli.latest()
    poisoned = blocked(lambda: cli.checkpoint(
        4, H(4), "release_outcome", 3, H(3),
        lat3["checkpoint_sha256"]))
finally:
    sinkmod.os.fsync = real_fsync
ck("fsync gagal tidak ack", poisoned)
ck("sink poisoned latest BLOCK", blocked(lambda: cli.latest()))
srv.shutdown()
sink.close()
# Restart: baris seq4 sempat tertulis penuh sebelum fsync gagal;
# rantai verifikasi, latest seq4, retry persis dedupe.
sink2 = Sink(cfg)
ck("restart rantai verifikasi latest seq4",
   sink2.latest()["seq"] == 4
   and sink2.latest()["head_sha256"] == H(4))
srv2 = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(sink2))
threading.Thread(target=srv2.serve_forever, daemon=True).start()
cli2 = CheckpointClient("http://127.0.0.1:%d" % srv2.server_address[1],
                        "a93-staging", GEN, KEY)
ck("retry persis sesudah restart dedupe", cli2.checkpoint(
    4, H(4), "release_outcome", 3, H(3),
    ack3["checkpoint_sha256"])["ack"] == "duplicate")
srv2.shutdown(); sink2.close()
# Tamper store BLOCK load.
raw = open(cfg["store_path"]).read().replace(H(2), H(23))
open(cfg["store_path"], "w").write(raw)
try:
    Sink(cfg); tamper_blocked = False
except SystemExit:
    tamper_blocked = True
ck("store ditamper BLOCK load", tamper_blocked)

# Classifier marker: blocker lengkap + konflik bukan ok.
jh = {"a" * 64, "b" * 64, "c" * 64, "d" * 64}
rows = [
 {"id": 1, "dedupe_key": "x1", "apply_note":
  "audit87 handoff-closed: origin_hash=%s billing=v2new payment=9 evidence_sha256=%s aktor=Izzudin;" % ("a"*64, "e"*64),
  "payload_json": "{}"},
 {"id": 2, "dedupe_key": "x2", "apply_note": "",
  "payload_json": json.dumps({"audit86_handoff":
                              {"origin_hash": "b"*64}})},
 {"id": 3, "dedupe_key": "audit86-handoff:%s" % ("c"*64),
  "apply_note": "", "payload_json": "{}"},
 {"id": 4, "dedupe_key": "audit85-handoff:%s" % ("d"*64),
  "apply_note": "", "payload_json": "{}"},
 {"id": 5, "dedupe_key": "audit87-handoff:%s" % ("a"*64),
  "apply_note": "audit87 handoff-closed: origin_hash=%s billing=v2new payment=9 evidence_sha256=%s aktor=Izzudin;" % ("b"*64, "e"*64),
  "payload_json": "{}"},
 {"id": 6, "dedupe_key": "x6", "apply_note":
  "audit87 origin-pending: origin_hash=%s destination=v2new payment=9;" % ("f"*64),
  "payload_json": "{}"},
]
inv = classify(rows, jh)
ck("marker 87 sah ok", inv["ok_87"] == 1)
ck("payload_85_86 saja blocker", 2 in inv["blocker_ids"])
ck("dedupe_86 saja blocker", 3 in inv["blocker_ids"])
ck("dedupe_85 blocker", 4 in inv["blocker_ids"])
ck("hash konflik bukan ok_87 blocker",
   inv["conflicting_marker_row"] == [5] and 5 in inv["blocker_ids"])
ck("tanpa reservasi blocker", 6 in inv["blocker_ids"])
ck("total blocker unik 5", inv["blockers"] == 5)

# Statis integrasi PHP/SQL
here = os.path.dirname(os.path.abspath(__file__))
auth = open(os.path.join(
    here, "merged-final/paylist/release_authority.php")).read()
auth2 = open(os.path.join(
    here, "merged-final/bayarQR/release_authority.php")).read()
ck("authority kedua tree identik", auth == auth2)
ck("receipt_check kind checkpoint PHP",
   "'receipt_check', 'handoff_hold_closed'" in auth)
ck("pre-gate+ack di audit_append",
   "paylist_checkpoint_assert_exact_tail($cfg, $records)" in auth
   and "paylist_checkpoint_append_record($cfg, $record," in auth)
ck("checkpoint-recover disabled operator",
   "paylist_release_authority_checkpoint_recover" in auth
   and "checkpoint-recover hanya release_enabled=false" in auth)
ck("scan snapshot+dedupe85+legacy BLOCK",
   "START TRANSACTION WITH CONSISTENT SNAPSHOT" in auth
   and "audit85-handoff:%" in auth
   and "marker legacy 85/86" in auth)
nsql = open(os.path.join(here, "notify_principal.sql")).read()
ck("principal tanpa DELETE/DDL/ops tulis",
   "GRANT DELETE" not in nsql and "REQUIRE SSL" in nsql
   and "GRANT SELECT, INSERT, UPDATE, DELETE" not in nsql)
tsql = open(os.path.join(here, "marker_guard_trigger.sql")).read()
ck("trigger marker writer eksklusif",
   "USER()" in tsql and "SIGNAL SQLSTATE '45000'" in tsql)

print("TOTAL %d/%d" % (P, F))
sys.exit(1 if F else 0)
