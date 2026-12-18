#!/usr/bin/env python3
"""Audit94-B staging: off-host append-only checkpoint sink v2 (CAS)
+ bootstrap BLOCK (re-audit audit93 7847884031 gate 2).

- Provisioning eksplisit satu kali terpin identitas di config
  sink (admin sink, di luar eksekutor): provisioning.mode
  bootstrap_genesis|established + provision_id + authority_id +
  genesis_sha256 persis. Config lama tanpa pin = BLOCK start.
- bootstrap_genesis: store hilang/kosong hanya untuk genesis
  seq0; ack genesis menulis marker established persisten
  (<store>.established.json, 0600, fsync) sebelum ack, jadi
  bootstrap terkonsumsi satu kali walau config belum dibalik.
- established (mode config ATAU marker ada): store hilang/kosong
  = BLOCK start, TIDAK auto-create, tidak re-bootstrap; pulihkan
  riwayat tepercaya off-host lalu mode established. Kandidat
  journal lama tidak pernah dibenarkan dari sink kosong:
  recovery eksekutor hanya genesis seq0 (lihat authority PHP).
- Direktori store wajib 0700, store/lock/marker reguler bukan
  symlink mode tanpa bit grup/other. Migrasi journal existing
  TIDAK diimplementasikan sebagai jalur otomatis: restore
  riwayat tepercaya + established, atau BLOCK.
- CAS mempercayai predecessor yang disuplai eksekutor
  terautentikasi HMAC; bukan verifikasi independen isi journal
  penuh terhadap pemegang kunci jahat (dinyatakan apa adanya).

Audit93 basis:

Menjawab re-audit audit92 (7842318680) P0 checkpoint:
- CAS ancestry terautentikasi: tiap append wajib menyebut
  prev_seq + prev_head_sha256 + prev_checkpoint_sha256 persis
  tail sink dan seq = prev_seq+1 (berurutan ketat, tanpa lompat).
  Cabang tak terkait seq lebih tinggi dan penulis basi bersamaan
  ditolak 409; hanya retry persis record yang sudah ada di rantai
  yang dedupe (ack hilang aman diulang identik).
- Single-writer: flock eksklusif non-blocking atas lockfile store
  dipegang seumur proses; instans/proses kedua atas store sama
  BLOCK saat start. Thread lock saja tidak diklaim cukup.
- Checkpoint SETIAP append journal, termasuk receipt_check:
  kind = seluruh kind journal otoritas; kind asing ditolak.
- Gagal tulis/fsync/parsial: tidak pernah ack, sink poisoned —
  append/latest berikutnya BLOCK sampai restart + verifikasi
  rantai penuh; tidak append di atas keadaan disk tak pasti.
- GET /latest terautentikasi HMAC dua arah: request wajib header
  ts+auth, respons ditandatangani HMAC. Bukan TLS-identity saja.
- Kredensial eksekutor hanya POST /checkpoint + GET /latest;
  tidak ada rute PUT/PATCH/DELETE. Riwayat rantai hash O_APPEND
  0600, fsync sebelum ack, load verifikasi penuh, tamper BLOCK.
Provisioning owner (host sink terpisah, TLS, admin berbeda,
append-only storage chattr/object-lock, rotasi kunci) tetap
gerbang provisi, TIDAK dilakukan di sini. Release OFF.
"""
import fcntl, hashlib, hmac, json, os, re, stat, sys, threading, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

JOURNAL_KINDS = {"authority_genesis", "origin_reservation",
                 "origin_takeover", "release_decision",
                 "release_outcome", "receipt_check",
                 "handoff_hold_closed"}
ZERO = "0" * 64
REQ_FIELDS = ("v", "authority_id", "genesis_sha256", "seq",
              "head_sha256", "kind", "prev_seq",
              "prev_head_sha256", "prev_checkpoint_sha256")

def canonical(d):
    return json.dumps(d, sort_keys=True, separators=(",", ":")).encode()

def _hmac(key_hex, body):
    return hmac.new(bytes.fromhex(key_hex), canonical(body),
                    hashlib.sha256).hexdigest()

def record_hash(rec):
    return hashlib.sha256(canonical(
        {k: rec[k] for k in REQ_FIELDS})).hexdigest()

def sign(key_hex, req):
    return _hmac(key_hex, {k: req[k] for k in REQ_FIELDS})

def sign_ack(key_hex, ack):
    body = {k: ack[k] for k in ("ack", "seq", "head_sha256",
            "checkpoint_sha256", "prev_checkpoint_sha256",
            "provision_id", "established")}
    return _hmac(key_hex, body)

def sign_latest(key_hex, body):
    keys = ("authority_id", "genesis_sha256", "seq", "head_sha256",
            "kind", "checkpoint_sha256", "ts", "provision_mode",
            "provision_id", "established")
    return _hmac(key_hex, {k: body.get(k) for k in keys})

def latest_auth(key_hex, authority_id, genesis, ts):
    return _hmac(key_hex, {"op": "latest",
                           "authority_id": authority_id,
                           "genesis_sha256": genesis, "ts": ts})

def _is_hash(s):
    return isinstance(s, str) and len(s) == 64 and \
        all(c in "0123456789abcdef" for c in s)

PROVISION_MODES = ("bootstrap_genesis", "established")
PROVISION_ID_RE = re.compile(r"^[A-Za-z0-9_-]{16,64}$")

def _fsync_dir(path):
    dfd = os.open(os.path.dirname(path) or ".", os.O_RDONLY)
    try:
        os.fsync(dfd)
    finally:
        os.close(dfd)

def _restricted_file(path, what):
    """Lstat berkas ada: reguler, bukan symlink, tanpa bit
    grup/other. Return stat atau SystemExit BLOCK."""
    try:
        st = os.lstat(path)
    except OSError:
        raise SystemExit("checkpoint %s tidak terbaca: BLOCK" % what)
    if (not stat.S_ISREG(st.st_mode)
            or (st.st_mode & 0o777) & 0o077):
        raise SystemExit(
            "checkpoint %s bukan reguler 0600/bukan symlink: BLOCK"
            % what)
    return st

class Sink:
    def __init__(self, cfg):
        self.authority_id = cfg["authority_id"]
        self.genesis = cfg["genesis_sha256"]
        self.key_hex = cfg["hmac_key_hex"]
        self.path = cfg["store_path"]
        self.lock = threading.Lock()
        self.records = []
        self.poisoned = False
        self._lock_fd = None
        # Pin identitas provisi (audit94-B): config lama tanpa
        # pin, mode asing, atau identitas tak persis = BLOCK.
        prov = cfg.get("provisioning")
        if (not isinstance(prov, dict)
                or prov.get("mode") not in PROVISION_MODES
                or not isinstance(prov.get("provision_id"), str)
                or not PROVISION_ID_RE.match(prov["provision_id"])
                or prov.get("authority_id") != self.authority_id
                or prov.get("genesis_sha256") != self.genesis
                or not _is_hash(self.genesis)):
            raise SystemExit(
                "checkpoint provisioning pin tidak valid/hilang "
                "(mode+provision_id+authority+genesis persis): BLOCK")
        self.provision_mode = prov["mode"]
        self.provision_id = prov["provision_id"]
        self.marker_path = self.path + ".established.json"
        # Direktori store/lock/marker terbatas 0700, bukan symlink.
        parent = os.path.dirname(self.path) or "."
        try:
            pst = os.lstat(parent)
        except OSError:
            raise SystemExit(
                "checkpoint store directory hilang: BLOCK")
        if (not stat.S_ISDIR(pst.st_mode)
                or (pst.st_mode & 0o777) != 0o700):
            raise SystemExit(
                "checkpoint store directory wajib 0700 bukan "
                "symlink: BLOCK")
        # Marker established persisten di luar eksekutor: ada =
        # established apa pun mode config (bootstrap terkonsumsi).
        self.established = self._read_marker()
        # Pre-check sebelum membuat berkas apa pun: established
        # hilang/kosong BLOCK tanpa auto-create store/lock baru.
        self._check_store_state()
        # Single-writer: flock eksklusif lockfile seumur proses.
        if os.path.lexists(self.path + ".lock"):
            _restricted_file(self.path + ".lock", "lockfile")
        self._lock_fd = os.open(self.path + ".lock",
                                os.O_WRONLY | os.O_CREAT, 0o600)
        try:
            fcntl.flock(self._lock_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            os.close(self._lock_fd)
            self._lock_fd = None
            raise SystemExit(
                "checkpoint store sudah dimiliki writer lain: BLOCK")
        try:
            # Ulangi di bawah flock (keadaan bisa berubah).
            self.established = self._read_marker()
            state = self._check_store_state()
            if state == "missing":
                # Hanya bootstrap_genesis eksplisit belum
                # established yang boleh membuat store kosong.
                fd = os.open(self.path,
                             os.O_WRONLY | os.O_CREAT | os.O_EXCL,
                             0o600)
                os.close(fd)
                _fsync_dir(self.path)
            elif state == "present":
                with open(self.path, "rb") as fh:
                    raw = fh.read()
                if raw and not raw.endswith(b"\n"):
                    raise SystemExit(
                        "checkpoint store truncated: BLOCK")
                for line in raw.decode().splitlines():
                    if not line.strip():
                        raise SystemExit(
                            "checkpoint store blank line: BLOCK")
                    self.records.append(json.loads(line))
                self._verify_chain()
                if self.records and not self.established:
                    # Genesis sudah ter-append run sebelumnya
                    # (marker gagal/terputus) atau admin membalik
                    # config ke established sesudah restore
                    # riwayat tepercaya: pin established sebelum
                    # melayani apa pun.
                    self._write_marker(
                        self.records[0]["checkpoint_sha256"])
            # state empty + bootstrap: store kosong pra-provisi,
            # genesis-only; established kosong sudah BLOCK di
            # _check_store_state.
        except BaseException:
            self.close()
            raise

    def _read_marker(self):
        if not os.path.lexists(self.marker_path):
            return False
        _restricted_file(self.marker_path, "established marker")
        try:
            with open(self.marker_path, "rb") as fh:
                m = json.loads(fh.read())
        except (OSError, ValueError):
            raise SystemExit(
                "checkpoint established marker korup: BLOCK")
        if (not isinstance(m, dict)
                or m.get("state") != "established"
                or m.get("provision_id") != self.provision_id
                or m.get("authority_id") != self.authority_id
                or m.get("genesis_sha256") != self.genesis
                or not _is_hash(m.get("genesis_checkpoint_sha256"))):
            raise SystemExit(
                "checkpoint established marker identitas tidak "
                "persis pin provisi: BLOCK")
        return True

    def _write_marker(self, genesis_checkpoint):
        body = {"state": "established",
                "provision_id": self.provision_id,
                "authority_id": self.authority_id,
                "genesis_sha256": self.genesis,
                "genesis_checkpoint_sha256": genesis_checkpoint}
        fd = os.open(self.marker_path,
                     os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        try:
            data = canonical(body) + b"\n"
            off = 0
            while off < len(data):
                n = os.write(fd, data[off:])
                if n <= 0:
                    raise OSError("short write marker")
                off += n
            os.fsync(fd)
        finally:
            os.close(fd)
        _fsync_dir(self.marker_path)
        self.established = True

    def _check_store_state(self):
        """missing|empty|present; established hilang/kosong
        SystemExit BLOCK (bukan re-bootstrap)."""
        established = self.established \
            or self.provision_mode == "established"
        if not os.path.lexists(self.path):
            if established:
                raise SystemExit(
                    "checkpoint store established hilang: BLOCK, "
                    "tidak auto-create/re-bootstrap; pulihkan "
                    "riwayat tepercaya off-host")
            return "missing"
        st = _restricted_file(self.path, "store")
        if st.st_size == 0:
            if established:
                raise SystemExit(
                    "checkpoint store established kosong: BLOCK, "
                    "tidak re-bootstrap; pulihkan riwayat "
                    "tepercaya off-host")
            return "empty"
        return "present"

    def close(self):
        if getattr(self, "_lock_fd", None) is not None:
            fcntl.flock(self._lock_fd, fcntl.LOCK_UN)
            os.close(self._lock_fd)
            self._lock_fd = None

    def _verify_chain(self):
        prev_cp, prev_head, prev_seq = ZERO, ZERO, -1
        for rec in self.records:
            if (rec.get("v") != 2
                    or rec["authority_id"] != self.authority_id
                    or rec["genesis_sha256"] != self.genesis
                    or rec["kind"] not in JOURNAL_KINDS
                    or rec["seq"] != prev_seq + 1
                    or rec["prev_seq"] != prev_seq
                    or rec["prev_head_sha256"] != prev_head
                    or rec["prev_checkpoint_sha256"] != prev_cp
                    or rec["checkpoint_sha256"] != record_hash(rec)
                    or (rec["seq"] == 0 and (
                        rec["head_sha256"] != self.genesis
                        or rec["kind"] != "authority_genesis"))):
                raise SystemExit("checkpoint chain broken: BLOCK")
            prev_cp = rec["checkpoint_sha256"]
            prev_head = rec["head_sha256"]
            prev_seq = rec["seq"]

    def latest(self):
        return self.records[-1] if self.records else None

    def _ack(self, ack, rec):
        body = {"ack": ack, "seq": rec["seq"],
                "head_sha256": rec["head_sha256"],
                "checkpoint_sha256": rec["checkpoint_sha256"],
                "prev_checkpoint_sha256":
                    rec["prev_checkpoint_sha256"],
                "provision_id": self.provision_id,
                "established": self.established}
        body["hmac"] = sign_ack(self.key_hex, body)
        return 200, body

    def append(self, req):
        """Return (status, payload). Fail-closed tiap mismatch."""
        with self.lock:
            if self.poisoned:
                return 500, {"error": "BLOCK_CHECKPOINT_POISONED"}
            try:
                if (req.get("v") != 2
                        or req.get("authority_id") != self.authority_id
                        or req.get("genesis_sha256") != self.genesis
                        or not isinstance(req.get("seq"), int)
                        or isinstance(req.get("seq"), bool)
                        or req["seq"] < 0
                        or not isinstance(req.get("prev_seq"), int)
                        or isinstance(req.get("prev_seq"), bool)
                        or req["prev_seq"] < -1
                        or not _is_hash(req.get("head_sha256"))
                        or not _is_hash(req.get("prev_head_sha256"))
                        or not _is_hash(req.get("prev_checkpoint_sha256"))
                        or req.get("kind") not in JOURNAL_KINDS):
                    return 400, {"error": "BLOCK_CHECKPOINT_INVALID"}
                if not hmac.compare_digest(str(req.get("hmac", "")),
                                           sign(self.key_hex, req)):
                    return 403, {"error": "BLOCK_CHECKPOINT_HMAC"}
            except (KeyError, TypeError, ValueError):
                return 400, {"error": "BLOCK_CHECKPOINT_INVALID"}
            # Retry persis record yang sudah di rantai: dedupe,
            # bukan fork (ack hilang sesudah commit sink).
            for rec in self.records:
                if all(req[k] == rec[k] for k in REQ_FIELDS):
                    return self._ack("duplicate", rec)
            last = self.latest()
            exp_seq = 0 if last is None else last["seq"] + 1
            exp_prev_seq = -1 if last is None else last["seq"]
            exp_prev_head = ZERO if last is None else last["head_sha256"]
            exp_prev_cp = ZERO if last is None \
                else last["checkpoint_sha256"]
            if (req["seq"] != exp_seq
                    or req["prev_seq"] != exp_prev_seq
                    or req["prev_head_sha256"] != exp_prev_head
                    or req["prev_checkpoint_sha256"] != exp_prev_cp
                    or (last is None and (
                        req["head_sha256"] != self.genesis
                        or req["kind"] != "authority_genesis"))):
                return 409, {
                    "error": "BLOCK_CHECKPOINT_CAS_ANCESTRY",
                    "latest_seq": exp_prev_seq,
                    "latest_head_sha256":
                        None if last is None else last["head_sha256"],
                    "latest_checkpoint_sha256":
                        None if last is None
                        else last["checkpoint_sha256"]}
            rec = {k: req[k] for k in REQ_FIELDS}
            rec["checkpoint_sha256"] = record_hash(rec)
            line = canonical(rec) + b"\n"
            try:
                fd = os.open(self.path, os.O_WRONLY | os.O_APPEND)
                try:
                    off = 0
                    while off < len(line):
                        n = os.write(fd, line[off:])
                        if n <= 0:
                            raise OSError("short write")
                        off += n
                    os.fsync(fd)
                finally:
                    os.close(fd)
            except OSError:
                # Keadaan disk tak pasti: jangan ack, jangan
                # append lagi di atasnya. Restart+verifikasi.
                self.poisoned = True
                return 500, {"error": "BLOCK_CHECKPOINT_WRITE"}
            self.records.append(rec)
            if rec["seq"] == 0 and not self.established:
                # Bootstrap terkonsumsi: marker established
                # persisten SEBELUM ack genesis. Gagal marker =
                # poisoned, tidak ack; restart verifikasi rantai
                # + tulis marker, retry persis dedupe.
                try:
                    self._write_marker(rec["checkpoint_sha256"])
                except OSError:
                    self.poisoned = True
                    return 500, {
                        "error": "BLOCK_CHECKPOINT_ESTABLISH"}
            return self._ack("appended", rec)

    def latest_body(self, ts):
        last = self.latest()
        body = {"authority_id": self.authority_id,
                "genesis_sha256": self.genesis, "ts": ts,
                "provision_mode": self.provision_mode,
                "provision_id": self.provision_id,
                "established": self.established,
                "seq": None if last is None else last["seq"],
                "head_sha256":
                    None if last is None else last["head_sha256"],
                "kind": None if last is None else last["kind"],
                "checkpoint_sha256":
                    None if last is None else last["checkpoint_sha256"]}
        body["hmac"] = sign_latest(self.key_hex, body)
        return body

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
            try:
                ts = int(self.headers.get("X-CP-Ts", ""))
            except ValueError:
                ts = 0
            auth = self.headers.get("X-CP-Auth", "")
            if (abs(int(time.time()) - ts) > 300
                    or not hmac.compare_digest(auth, latest_auth(
                        sink.key_hex, sink.authority_id,
                        sink.genesis, ts))):
                return self._send(403,
                                  {"error": "BLOCK_CHECKPOINT_HMAC"})
            if sink.poisoned:
                return self._send(500,
                                  {"error": "BLOCK_CHECKPOINT_POISONED"})
            body = sink.latest_body(ts)
            if sink.latest() is None:
                body["error"] = "BLOCK_CHECKPOINT_EMPTY"
                return self._send(409, body)
            self._send(200, body)
        def do_POST(self):
            if self.path != "/checkpoint":
                return self._send(404, {"error": "not_found"})
            try:
                n = int(self.headers.get("Content-Length", "0"))
                if n <= 0 or n > 8192:
                    raise ValueError
                req = json.loads(self.rfile.read(n))
                if not isinstance(req, dict):
                    raise ValueError
            except (ValueError, json.JSONDecodeError):
                return self._send(400,
                                  {"error": "BLOCK_CHECKPOINT_INVALID"})
            code, payload = sink.append(req)
            self._send(code, payload)
        # Tanpa handler PUT/PATCH/DELETE: 501 dari base class.
    return H

if __name__ == "__main__":
    with open(sys.argv[1]) as fh:
        cfg = json.load(fh)
    sink = Sink(cfg)
    srv = ThreadingHTTPServer((cfg.get("bind", "127.0.0.1"),
                               int(cfg.get("port", 0))),
                              make_handler(sink))
    print("listening", srv.server_address[1], flush=True)
    srv.serve_forever()
