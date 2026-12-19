#!/usr/bin/env python3
"""Audit92 staging: executor-side checkpoint gate (fail-closed).

Mirror of checkpoint_client.php protocol. Rules:
- Before a critical journal append, latest off-host checkpoint must
  equal current journal tail exactly; unreachable/behind/ahead/fork
  = BLOCK, no reservation, no economic effect.
- After a critical append (reservation/outcome/closure/takeover),
  checkpoint of the new head must be acked before the next step
  (economic apply for reservation; any new release for outcome).
  Timeout = unknown: retry the identical (seq, head, kind); sink
  dedupes. Never infer success from a lost ack.
"""
import json, urllib.request, urllib.error
from checkpoint_sink import sign, CRITICAL_KINDS

class CheckpointBlock(Exception):
    pass

class CheckpointClient:
    def __init__(self, base_url, authority_id, genesis, key_hex, timeout=3):
        self.base = base_url.rstrip("/")
        self.authority_id = authority_id
        self.genesis = genesis
        self.key_hex = key_hex
        self.timeout = timeout

    def _call(self, method, path, payload=None):
        data = json.dumps(payload).encode() if payload is not None else None
        req = urllib.request.Request(self.base + path, data=data, method=method,
                                     headers={"Content-Type": "application/json"})
        try:
            with urllib.request.urlopen(req, timeout=self.timeout) as r:
                return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            try:
                return e.code, json.loads(e.read())
            except Exception:
                raise CheckpointBlock("BLOCK_CHECKPOINT_UNPROVABLE http %s" % e.code)
        except Exception as e:  # unreachable/timeout: fail closed
            raise CheckpointBlock("BLOCK_CHECKPOINT_UNPROVABLE %s" % type(e).__name__)

    def latest(self):
        code, body = self._call("GET", "/latest")
        if code != 200:
            raise CheckpointBlock("BLOCK_CHECKPOINT_UNPROVABLE %s" % body.get("error"))
        if (body.get("authority_id") != self.authority_id
                or body.get("genesis_sha256") != self.genesis):
            raise CheckpointBlock("BLOCK_CHECKPOINT_IDENTITY")
        return body

    def assert_exact_tail(self, tail_seq, tail_head):
        last = self.latest()
        if last["seq"] != tail_seq or last["head_sha256"] != tail_head:
            raise CheckpointBlock(
                "BLOCK_CHECKPOINT_STALE latest seq=%s journal tail seq=%s"
                % (last["seq"], tail_seq))
        return last

    def checkpoint(self, seq, head, kind):
        if kind not in CRITICAL_KINDS:
            raise CheckpointBlock("BLOCK_CHECKPOINT_KIND")
        req = {"v": 1, "authority_id": self.authority_id,
               "genesis_sha256": self.genesis, "seq": seq,
               "head_sha256": head, "kind": kind}
        req["hmac"] = sign(self.key_hex, req)
        code, body = self._call("POST", "/checkpoint", req)
        if code != 200 or body.get("seq") != seq or body.get("head_sha256") != head:
            raise CheckpointBlock("BLOCK_CHECKPOINT_REJECTED %s" % body.get("error"))
        return body
