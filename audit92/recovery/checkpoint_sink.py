#!/usr/bin/env python3
"""Audit92 staging: off-host append-only checkpoint sink.

Trust source for journal head/seq, separate host from executor.
Executor credential can only APPEND a checkpoint and READ latest;
there is no update/delete/rewrite route. History is a hash chain in
an O_APPEND file, fsync before ack. Fork/rollback/gap-in-chain and
bad HMAC are rejected. Provisioning (authority_id + genesis + key)
is owner-pinned in a config file on the sink host; an unknown
authority or wrong genesis is rejected, never auto-provisioned.

Staging prototype (stdlib only). Production deployment, TLS
termination, host hardening (chattr +a / object-lock storage,
distinct sink admin) are owner provisioning, NOT done here.
"""
import hashlib, hmac, json, os, sys, threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

CRITICAL_KINDS = {"authority_genesis", "origin_reservation",
                  "release_decision", "release_outcome",
                  "handoff_hold_closed", "origin_takeover"}

def canonical(d):
    return json.dumps(d, sort_keys=True, separators=(",", ":")).encode()

def record_hash(rec):
    body = {k: rec[k] for k in ("v", "authority_id", "genesis_sha256",
            "seq", "head_sha256", "kind", "prev_checkpoint_sha256")}
    return hashlib.sha256(canonical(body)).hexdigest()

def sign(key_hex, rec):
    body = {k: rec[k] for k in ("v", "authority_id", "genesis_sha256",
            "seq", "head_sha256", "kind")}
    return hmac.new(bytes.fromhex(key_hex), canonical(body),
                    hashlib.sha256).hexdigest()

class Sink:
    def __init__(self, cfg):
        self.authority_id = cfg["authority_id"]
        self.genesis = cfg["genesis_sha256"]
        self.key_hex = cfg["hmac_key_hex"]
        self.path = cfg["store_path"]
        self.lock = threading.Lock()
        self.records = []
        if os.path.exists(self.path):
            with open(self.path, "rb") as fh:
                raw = fh.read()
            if raw and not raw.endswith(b"\n"):
                raise SystemExit("checkpoint store truncated: BLOCK")
            for line in raw.decode().splitlines():
                if not line.strip():
                    raise SystemExit("checkpoint store blank line: BLOCK")
                self.records.append(json.loads(line))
            self._verify_chain()
        else:
            fd = os.open(self.path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            os.close(fd)

    def _verify_chain(self):
        prev = "0" * 64
        last_seq = -1
        for rec in self.records:
            if (rec["authority_id"] != self.authority_id
                    or rec["genesis_sha256"] != self.genesis
                    or rec["prev_checkpoint_sha256"] != prev
                    or rec["checkpoint_sha256"] != record_hash(rec)
                    or rec["seq"] <= last_seq):
                raise SystemExit("checkpoint chain broken: BLOCK")
            prev = rec["checkpoint_sha256"]
            last_seq = rec["seq"]

    def latest(self):
        return self.records[-1] if self.records else None

    def append(self, req):
        """Return (status, payload). Fail-closed on every mismatch."""
        with self.lock:
            try:
                seq = req["seq"]; head = req["head_sha256"]; kind = req["kind"]
                if (req.get("v") != 1
                        or req.get("authority_id") != self.authority_id
                        or req.get("genesis_sha256") != self.genesis
                        or not isinstance(seq, int) or seq < 0
                        or len(head) != 64
                        or any(c not in "0123456789abcdef" for c in head)
                        or kind not in CRITICAL_KINDS):
                    return 400, {"error": "BLOCK_CHECKPOINT_INVALID"}
                if not hmac.compare_digest(str(req.get("hmac", "")),
                                           sign(self.key_hex, req)):
                    return 403, {"error": "BLOCK_CHECKPOINT_HMAC"}
            except (KeyError, TypeError, ValueError):
                return 400, {"error": "BLOCK_CHECKPOINT_INVALID"}
            last = self.latest()
            if last is None:
                # First checkpoint must be the pinned genesis itself.
                if seq != 0 or head != self.genesis or kind != "authority_genesis":
                    return 409, {"error": "BLOCK_CHECKPOINT_NO_GENESIS"}
            elif seq == last["seq"] and head == last["head_sha256"] \
                    and kind == last["kind"]:
                return 200, {"ack": "duplicate", "seq": seq, "head_sha256": head,
                             "checkpoint_sha256": last["checkpoint_sha256"]}
            elif seq <= last["seq"]:
                # Rollback or fork (same seq, different head): reject.
                return 409, {"error": "BLOCK_CHECKPOINT_FORK_OR_ROLLBACK",
                             "latest_seq": last["seq"]}
            rec = {"v": 1, "authority_id": self.authority_id,
                   "genesis_sha256": self.genesis, "seq": seq,
                   "head_sha256": head, "kind": kind,
                   "prev_checkpoint_sha256":
                       last["checkpoint_sha256"] if last else "0" * 64}
            rec["checkpoint_sha256"] = record_hash(rec)
            line = canonical(rec) + b"\n"
            fd = os.open(self.path, os.O_WRONLY | os.O_APPEND)
            try:
                if os.write(fd, line) != len(line):
                    return 500, {"error": "BLOCK_CHECKPOINT_WRITE"}
                os.fsync(fd)
            finally:
                os.close(fd)
            self.records.append(rec)
            return 200, {"ack": "appended", "seq": seq, "head_sha256": head,
                         "checkpoint_sha256": rec["checkpoint_sha256"]}

def make_handler(sink):
    class H(BaseHTTPRequestHandler):
        def log_message(self, *a):
            pass
        def _send(self, code, payload):
            body = canonical(payload)
            self.send_response(code)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
        def do_GET(self):
            if self.path != "/latest":
                return self._send(404, {"error": "not_found"})
            last = sink.latest()
            if last is None:
                return self._send(409, {"error": "BLOCK_CHECKPOINT_EMPTY"})
            self._send(200, {"seq": last["seq"],
                             "head_sha256": last["head_sha256"],
                             "kind": last["kind"],
                             "authority_id": sink.authority_id,
                             "genesis_sha256": sink.genesis,
                             "checkpoint_sha256": last["checkpoint_sha256"]})
        def do_POST(self):
            if self.path != "/checkpoint":
                return self._send(404, {"error": "not_found"})
            try:
                n = int(self.headers.get("Content-Length", "0"))
                if n <= 0 or n > 8192:
                    raise ValueError
                req = json.loads(self.rfile.read(n))
            except (ValueError, json.JSONDecodeError):
                return self._send(400, {"error": "BLOCK_CHECKPOINT_INVALID"})
            code, payload = sink.append(req)
            self._send(code, payload)
        # No PUT/PATCH/DELETE handlers: BaseHTTPRequestHandler 501s.
    return H

if __name__ == "__main__":
    with open(sys.argv[1]) as fh:
        cfg = json.load(fh)
    sink = Sink(cfg)
    srv = ThreadingHTTPServer((cfg.get("bind", "127.0.0.1"),
                               int(cfg.get("port", 0))), make_handler(sink))
    print("listening", srv.server_address[1], flush=True)
    srv.serve_forever()
