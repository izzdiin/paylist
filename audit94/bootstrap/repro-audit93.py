#!/usr/bin/env python3
"""Reproduksi gate2 audit93: store established hilang di-auto-create
dan kandidat journal lama (tail seq2) bisa di-push dari genesis ke
sink kosong (re-bootstrap membenarkan kandidat basi). Iso lokal."""
import hashlib, os, sys, tempfile, threading
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)),
                                "..", "..", "audit93-work", "checkpoint"))
from checkpoint_sink import Sink, make_handler, ZERO
from checkpoint_client import CheckpointClient
from http.server import ThreadingHTTPServer

GEN = hashlib.sha256(b"genesis-a94").hexdigest()
H = lambda n: hashlib.sha256(("head-%d" % n).encode()).hexdigest()
KEY = "ab" * 32
tmp = tempfile.mkdtemp(prefix="a94-repro-")
store = os.path.join(tmp, "cp.jsonl")
cfg = {"authority_id": "a94-staging", "genesis_sha256": GEN,
       "hmac_key_hex": KEY, "store_path": store}

def serve(sink):
    srv = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(sink))
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    return srv, CheckpointClient(
        "http://127.0.0.1:%d" % srv.server_address[1],
        "a94-staging", GEN, KEY)

# Established: genesis + seq1 tercheckpoint.
sink = Sink(cfg); srv, cli = serve(sink)
a0 = cli.checkpoint(0, GEN, "authority_genesis", -1, ZERO, ZERO)
a1 = cli.checkpoint(1, H(1), "origin_reservation", 0, GEN,
                    a0["checkpoint_sha256"])
print("established latest seq", cli.latest()["seq"])
srv.shutdown(); sink.close()
# Store established hilang (loss/recreate sink host).
os.unlink(store)
print("store dihapus, ada?", os.path.exists(store))
# Cacat: sink restart auto-create kosong, recovery push kandidat
# lama genesis..seq2 (outcome) dari awal -> ter-ack semua.
sink2 = Sink(cfg)
print("BUG store auto-create sesudah hilang?", os.path.exists(store),
      "records", len(sink2.records))
srv2, cli2 = serve(sink2)
print("signed empty diterima recovery?", cli2.latest(allow_empty=True))
b0 = cli2.checkpoint(0, GEN, "authority_genesis", -1, ZERO, ZERO)
b1 = cli2.checkpoint(1, H(1), "origin_reservation", 0, GEN,
                     b0["checkpoint_sha256"])
b2 = cli2.checkpoint(2, H(2), "release_outcome", 1, H(1),
                     b1["checkpoint_sha256"])
credit = 1 if b2["ack"] == "appended" else 0
print("BUG kandidat lama tail seq2 ter-push, ack", b2["ack"],
      "kredit iso", credit)
srv2.shutdown(); sink2.close()
print("REPRODUCED" if credit == 1 else "NOT-REPRODUCED")
sys.exit(0 if credit == 1 else 1)
