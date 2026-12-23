#!/usr/bin/env python3
"""Audit94-B staging: klien checkpoint CAS eksekutor (fail-closed)
+ pin provisi bootstrap/established (cermin authority PHP):
signed-empty hanya diterima mode bootstrap_genesis belum
established dengan provision_id persis; established kosong/
hilang tidak pernah jadi jalur re-bootstrap kandidat lama.

Audit93 basis:

Cermin protokol checkpoint_client.php + integrasi otoritas:
- Sebelum append journal apa pun, latest sink wajib persis tail
  journal (seq+head+kind); tak terjangkau/tertinggal/di depan/
  fork/kosong = BLOCK, nol efek ekonomi.
- Sesudah append journal + anchor, ack checkpoint record baru
  (CAS prev seq/head/checkpoint persis tail sebelumnya) wajib
  sebelum langkah berikut. Timeout/ack hilang = unknown: ulangi
  request identik (sink dedupe record yang sudah tercommit);
  jangan menyimpulkan sukses/gagal dari ack hilang. 409/500
  definitif = BLOCK; suffix tertunda hanya dipulihkan jalur
  recovery disabled operator (checkpoint-recover), bukan append
  baru di atasnya.
- GET /latest terautentikasi HMAC dua arah + ack bertanda HMAC;
  respons tanpa tanda sah = BLOCK.
"""
import hmac, json, time, urllib.request, urllib.error
from checkpoint_sink import (sign, sign_ack, sign_latest, latest_auth,
                             JOURNAL_KINDS, ZERO)

class CheckpointBlock(Exception):
    pass

def empty_sink_gate(provision_mode, tail_seq):
    """Cermin paylist_checkpoint_empty_sink_gate PHP: sink kosong
    hanya boleh diisi genesis seq0 pada bootstrap eksplisit.
    Kandidat lama tail>0 / mode established = error BLOCK."""
    if provision_mode != "bootstrap_genesis":
        return "BLOCK_CHECKPOINT_ESTABLISHED_EMPTY"
    if tail_seq != 0:
        return "BLOCK_CHECKPOINT_BOOTSTRAP_CANDIDATE"
    return None

class CheckpointClient:
    def __init__(self, base_url, authority_id, genesis, key_hex,
                 provision_mode, provision_id, timeout=3):
        if provision_mode not in ("bootstrap_genesis",
                                  "established") \
                or not provision_id:
            raise CheckpointBlock("BLOCK_CHECKPOINT_PROVISION_PIN")
        self.base = base_url.rstrip("/")
        self.authority_id = authority_id
        self.genesis = genesis
        self.key_hex = key_hex
        self.provision_mode = provision_mode
        self.provision_id = provision_id
        self.timeout = timeout

    def _call(self, method, path, payload=None, headers=None):
        data = json.dumps(payload).encode() if payload is not None \
            else None
        hdrs = {"Content-Type": "application/json"}
        if headers:
            hdrs.update(headers)
        req = urllib.request.Request(self.base + path, data=data,
                                     method=method, headers=hdrs)
        try:
            with urllib.request.urlopen(req,
                                        timeout=self.timeout) as r:
                return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            try:
                return e.code, json.loads(e.read())
            except Exception:
                raise CheckpointBlock(
                    "BLOCK_CHECKPOINT_UNPROVABLE http %s" % e.code)
        except Exception as e:  # tak terjangkau/timeout: unknown
            raise CheckpointBlock(
                "BLOCK_CHECKPOINT_UNKNOWN %s" % type(e).__name__)

    def latest(self, allow_empty=False):
        """Latest terverifikasi HMAC; None hanya bila allow_empty
        dan sink terbukti kosong (jalur recovery genesis)."""
        last_err = None
        for _ in range(3):
            ts = int(time.time())
            try:
                code, body = self._call("GET", "/latest", headers={
                    "X-CP-Ts": str(ts),
                    "X-CP-Auth": latest_auth(
                        self.key_hex, self.authority_id,
                        self.genesis, ts)})
                break
            except CheckpointBlock as e:
                last_err = e
        else:
            raise last_err
        if (body.get("authority_id") != self.authority_id
                or body.get("genesis_sha256") != self.genesis
                or body.get("provision_id") != self.provision_id
                or body.get("provision_mode") not in
                    ("bootstrap_genesis", "established")
                or not isinstance(body.get("established"), bool)
                or body.get("ts") != ts
                or not hmac.compare_digest(
                    str(body.get("hmac", "")),
                    sign_latest(self.key_hex, body))):
            raise CheckpointBlock("BLOCK_CHECKPOINT_IDENTITY")
        if code == 409 and body.get("error") == \
                "BLOCK_CHECKPOINT_EMPTY":
            # Signed-empty hanya bootstrap genesis eksplisit
            # belum established di kedua sisi; selain itu store
            # established hilang/kosong = BLOCK, bukan recovery.
            if (allow_empty
                    and self.provision_mode == "bootstrap_genesis"
                    and body.get("provision_mode")
                        == "bootstrap_genesis"
                    and body.get("established") is False):
                return None
            raise CheckpointBlock(
                "BLOCK_CHECKPOINT_ESTABLISHED_EMPTY")
        if code != 200:
            raise CheckpointBlock(
                "BLOCK_CHECKPOINT_UNPROVABLE %s" % body.get("error"))
        return body

    def assert_exact_tail(self, tail_seq, tail_head, tail_kind):
        last = self.latest()
        if (last["seq"] != tail_seq
                or last["head_sha256"] != tail_head
                or last["kind"] != tail_kind):
            raise CheckpointBlock(
                "BLOCK_CHECKPOINT_STALE latest seq=%s journal "
                "tail seq=%s" % (last["seq"], tail_seq))
        return last

    def checkpoint(self, seq, head, kind, prev_seq, prev_head,
                   prev_checkpoint):
        if kind not in JOURNAL_KINDS:
            raise CheckpointBlock("BLOCK_CHECKPOINT_KIND")
        req = {"v": 2, "authority_id": self.authority_id,
               "genesis_sha256": self.genesis, "seq": seq,
               "head_sha256": head, "kind": kind,
               "prev_seq": prev_seq, "prev_head_sha256": prev_head,
               "prev_checkpoint_sha256": prev_checkpoint}
        req["hmac"] = sign(self.key_hex, req)
        last_err = None
        for _ in range(3):
            try:
                code, body = self._call("POST", "/checkpoint", req)
            except CheckpointBlock as e:
                # Ack hilang/unknown: ulangi identik persis.
                last_err = e
                continue
            if code != 200:
                raise CheckpointBlock(
                    "BLOCK_CHECKPOINT_REJECTED %s" % body.get("error"))
            if (body.get("seq") != seq
                    or body.get("head_sha256") != head
                    or body.get("prev_checkpoint_sha256")
                        != prev_checkpoint
                    or body.get("provision_id") != self.provision_id
                    or not isinstance(body.get("established"), bool)
                    or (seq == 0
                        and body.get("established") is not True)
                    or body.get("ack") not in ("appended", "duplicate")
                    or not hmac.compare_digest(
                        str(body.get("hmac", "")),
                        sign_ack(self.key_hex, body))):
                raise CheckpointBlock("BLOCK_CHECKPOINT_ACK")
            return body
        raise last_err
