#!/usr/bin/env python3
"""Audit92 recovery targeted tests (staging lokal, tanpa DB/produksi)."""
import hashlib, json, os, subprocess, sys, tempfile, threading, time
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from checkpoint_sink import Sink, make_handler, sign
from checkpoint_client import CheckpointClient, CheckpointBlock
from marker_inventory import classify
from http.server import ThreadingHTTPServer
import urllib.request, urllib.error

P = F = 0
def ck(name, cond):
    global P, F
    if cond: P += 1; print("PASS", name)
    else: F += 1; print("FAIL", name)

GEN = hashlib.sha256(b"genesis-a92").hexdigest()
H = lambda n: hashlib.sha256(("head-%d" % n).encode()).hexdigest()
KEY = "ab" * 32
tmp = tempfile.mkdtemp(prefix="a92-rec-")
cfg = {"authority_id": "a92-staging", "genesis_sha256": GEN,
       "hmac_key_hex": KEY, "store_path": os.path.join(tmp, "cp.jsonl")}
sink = Sink(cfg)
srv = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(sink))
threading.Thread(target=srv.serve_forever, daemon=True).start()
base = "http://127.0.0.1:%d" % srv.server_address[1]
cli = CheckpointClient(base, "a92-staging", GEN, KEY)

def blocked(fn):
    try:
        fn(); return False
    except CheckpointBlock:
        return True

# Gate fail-closed sebelum genesis tercheckpoint
ck("latest kosong = BLOCK", blocked(lambda: cli.assert_exact_tail(0, GEN)))
ck("checkpoint non-genesis pertama ditolak",
   blocked(lambda: cli.checkpoint(1, H(1), "origin_reservation")))
ck("genesis checkpoint ack", cli.checkpoint(0, GEN, "authority_genesis")["ack"] == "appended")
ck("exact tail genesis lulus", cli.assert_exact_tail(0, GEN)["seq"] == 0)
ck("reservasi checkpoint ack",
   cli.checkpoint(3, H(3), "origin_reservation")["ack"] == "appended")
ck("retry identik dedupe (ack hilang)",
   cli.checkpoint(3, H(3), "origin_reservation")["ack"] == "duplicate")
ck("tail di depan checkpoint = BLOCK (belum terbukti)",
   blocked(lambda: cli.assert_exact_tail(4, H(4))))
ck("rollback seq lama ditolak",
   blocked(lambda: cli.checkpoint(2, H(2), "release_outcome")))
ck("fork seq sama head beda ditolak",
   blocked(lambda: cli.checkpoint(3, H(99), "origin_reservation")))
ck("outcome checkpoint ack",
   cli.checkpoint(5, H(5), "release_outcome")["ack"] == "appended")
bad = CheckpointClient(base, "a92-staging", GEN, "cd" * 32)
ck("HMAC salah ditolak", blocked(lambda: bad.checkpoint(6, H(6), "release_outcome")))
wrong = CheckpointClient(base, "lain", GEN, KEY)
ck("authority lain ditolak", blocked(lambda: wrong.checkpoint(6, H(6), "release_outcome")))
ck("kind non-kritis ditolak klien",
   blocked(lambda: cli.checkpoint(6, H(6), "receipt_check")))
# Tidak ada rute update/delete
for method in ("PUT", "PATCH", "DELETE"):
    req = urllib.request.Request(base + "/checkpoint", data=b"{}", method=method)
    try:
        urllib.request.urlopen(req, timeout=2); code = 200
    except urllib.error.HTTPError as e:
        code = e.code
    ck("rute %s tidak ada (%d)" % (method, code), code in (404, 501))
dead = CheckpointClient("http://127.0.0.1:1", "a92-staging", GEN, KEY, timeout=1)
ck("sink tak terjangkau = BLOCK", blocked(lambda: dead.assert_exact_tail(5, H(5))))
# Restart: rantai terverifikasi, latest lestari
sink2 = Sink(cfg)
ck("restart latest lestari seq5", sink2.latest()["seq"] == 5)
# Tamper store: rantai putus = BLOCK saat load
raw = open(cfg["store_path"]).read().replace(H(3), H(33))
open(cfg["store_path"], "w").write(raw)
try:
    Sink(cfg); tamper_blocked = False
except SystemExit:
    tamper_blocked = True
ck("store ditamper = BLOCK load", tamper_blocked)
srv.shutdown()

# Marker inventory classifier (sintetis)
jh = {"a" * 64, "b" * 64, "c" * 64, "d" * 64}
rows = [
 {"id": 1, "dedupe_key": "x1", "apply_note":
  "audit87 handoff-closed: origin_hash=%s billing=v2new payment=9 evidence_sha256=%s aktor=Izzudin;" % ("a"*64, "e"*64),
  "payload_json": "{}"},
 {"id": 2, "dedupe_key": "x2", "apply_note":
  "audit86 handoff-closed: origin_hash=%s billing=v2new payment=9;" % ("b"*64),
  "payload_json": "{}"},
 {"id": 3, "dedupe_key": "audit85-handoff:%s" % ("c"*64),
  "apply_note": "", "payload_json": "{}"},
 {"id": 4, "dedupe_key": "audit86-handoff:%s" % ("d"*64),
  "apply_note": "", "payload_json": json.dumps(
      {"audit86_handoff": {"origin_hash": "d"*64}})},
 {"id": 5, "dedupe_key": "x5", "apply_note":
  "audit87 origin-pending: origin_hash=%s destination=v2new payment=9;" % ("f"*64),
  "payload_json": "{}"},
 {"id": 6, "dedupe_key": "audit87-handoff:rusak",
  "apply_note": "", "payload_json": "{}"},
]
inv = classify(rows, jh)
ck("marker 87 sah terhitung", inv["ok_87"] == 1)
ck("legacy closed 86 terinventaris", inv["legacy_closed_note_85_86"] == [2])
ck("dedupe 85 tak terscan terinventaris", inv["dedupe_85_unscanned"] == [3])
ck("payload/dedupe 86 terinventaris",
   inv["payload_85_86"] == [4] and inv["dedupe_86"] == [4])
ck("marker tanpa reservasi journal = blocker",
   inv["marker_without_journal_reservation"] == [5])
ck("marker korup = blocker", inv["unparseable_marker_row"] == [6])
ck("total blocker inventaris", inv["blockers"] == 4)

# Patch scan + SQL statis
here = os.path.dirname(os.path.abspath(__file__))
patch = open(os.path.join(here, "scan_ro_snapshot.patch")).read()
ck("patch scan snapshot konsisten",
   "START TRANSACTION WITH CONSISTENT SNAPSHOT" in patch
   and "REPEATABLE READ" in patch and "->commit()" in patch
   and "->rollback()" in patch)
ck("patch scan hanya fungsi divergensi (49 baris)",
   len(patch.splitlines()) <= 60)
msql = open(os.path.join(here, "marker_inventory.sql")).read()
ck("SQL inventaris RO + dedupe85 ikut",
   "READ ONLY" in msql and "audit85-handoff" in msql
   and "UPDATE" not in msql and "DELETE" not in msql
   and "INSERT" not in msql)
nsql = open(os.path.join(here, "notify_principal.sql")).read()
ck("SQL notify tanpa DELETE/DDL/ops",
   "GRANT DELETE" not in nsql and "paylist_manual_operations" in nsql
   and "REQUIRE SSL" in nsql and "UPDATE (match_status" in nsql)
php = open(os.path.join(here, "checkpoint_client.php")).read()
ck("klien PHP gate exact-tail + TLS verify",
   "paylist_checkpoint_assert_exact_tail" in php
   and "SSL_VERIFYPEER" in php and "hash_hmac" in php)

print("TOTAL %d/%d" % (P, F))
sys.exit(1 if F else 0)
