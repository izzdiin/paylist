#!/usr/bin/env python3
"""Audit97-A ISO: provenance sinyal hold ingress (gap re-audit audit96
PR #8 7860514291), di atas model audit96. Sintetis saja, loopback
127.0.0.1 port efemeral.

Gap audit96: Hold._handle jalur resume meneruskan X-Hold-Contract +
body hold upstream apa adanya; sender classify menganggap 503/header/
body cocok = pre-forward walau origin sudah berefek -> efek 2x.
Koreksi audit97 (patch minimal jalur forwarded saja): sinyal hold
hanya diterbitkan proxy sebelum forwarding; sesudah dispatch header
X-Hold-Contract/Retry-After upstream di-strip dan 503/body-hold
upstream dinormalisasi jadi 502 non-hold ambigu (manual_review,
tanpa resend). X-Ack-Contract tetap diteruskan: ack memang berasal
dari upstream sesudah efek, men-strip-nya memutus ack durabel; ack
palsu tanpa efek adalah pelanggaran kontrak origin yang tidak bisa
dibedakan proxy — residual provenance/auth, dicatat di ingress.md.

Gap audit95: sender_deliver memperlakukan semua non-200/OSError sebagai
pending (response-loss sesudah efek -> kirim ulang -> efek ganda) dan
semua 200 sebagai ack tanpa cek durabilitas aplikasi.

Model terkoreksi (sender sintetis, JANGAN ditransplant ke APK/sender
aktual sebelum kontrak aktual terbukti):
- HANYA 503 hold terverifikasi boleh kembali pending/retry: status 503
  + header X-Hold-Contract persis + body persis kontrak hold
  (forwarded=false). Itu satu-satunya bukti pre-forward dalam model ini.
- Ambigu -> manual_review durabel (owner + SLA + reason tercatat),
  TIDAK blind resend: timeout/OSError/HTTPException sesudah dispatch,
  5xx non-hold, 503 tak terverifikasi, respons tak dikenal.
- 200 hanya ack bila kontrak ack terverifikasi: header X-Ack-Contract
  persis + body JSON {ack, event_id cocok, durable=true} persis.
  200 lain -> manual_review.
- Restart/recovery: sending -> manual_review; pending (hold
  terverifikasi) tetap retry; manual_review beku selamanya bagi pass
  otomatis. Origin tanpa dedupe: duplikat terlihat sebagai efek ganda.
- Hold-only inti audit95 dipertahankan ringkas: 503 varian host/path/
  metode, body tidak dibaca/disimpan/dijurnal/direplay, resume hanya
  ke fail-closed, legacy ditolak.

Produksi tidak disentuh. Custody sender nyata BLOCKED. Topup NOT RUN.
"""
import hashlib, http.client, json, os, posixpath, shutil, sqlite3
import subprocess, sys, threading, time, urllib.parse
from datetime import datetime, timedelta, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HERE = os.path.dirname(os.path.abspath(__file__))
STATE = os.path.join(HERE, "ingress-iso-state")
HOLD_DIR = os.path.join(STATE, "hold")
SENDER_DIR = os.path.join(STATE, "sender")
CONFIG = os.path.join(HOLD_DIR, "config.json")
DB = os.path.join(SENDER_DIR, "queue.db")
OLD_DB = os.path.join(SENDER_DIR, "queue-old95.db")
MUTATING = {"/notify.php", "/callback.php", "/webhook.php"}
PROXY_TOKEN = "iso-proxy-token-96"
AUTHORITY = "failclosed-tree-authority-iso-v1"
AUTHORITY_SHA = hashlib.sha256(AUTHORITY.encode()).hexdigest()
MAX_ATTEMPTS = 50
OWNER = "operator-rekonsiliasi-iso"
SLA_HOURS = 24

HOLD_CONTRACT = "ingress-hold-v1"
HOLD_BODY = b'{"forwarded":false,"hold":"ingress-hold-v1"}'
ACK_CONTRACT = "durable-ack-v1"

def ack_body(event_id, durable=True):
    return json.dumps({"ack": ACK_CONTRACT, "durable": durable,
                       "event_id": event_id},
                      sort_keys=True, separators=(",", ":")).encode()

def now_iso():
    return datetime.now(timezone.utc).isoformat(timespec="seconds")

def sla_iso():
    return (datetime.now(timezone.utc)
            + timedelta(hours=SLA_HOURS)).isoformat(timespec="seconds")

# ---------------- sender terkoreksi (custody durabel) ----------------
def db_conn(path=DB):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    c = sqlite3.connect(path, timeout=10)
    c.execute("PRAGMA synchronous=FULL")
    c.execute("CREATE TABLE IF NOT EXISTS queue("
              "id TEXT PRIMARY KEY, payload TEXT, status TEXT, attempts INT,"
              "owner TEXT, sla_deadline TEXT, reason TEXT, updated_at TEXT)")
    c.commit()
    return c

def sender_enqueue(items):
    c = db_conn()
    for i, p in items:
        c.execute("INSERT OR IGNORE INTO queue VALUES(?,?,?,0,NULL,NULL,NULL,?)",
                  (i, p, "pending", now_iso()))
    c.commit(); c.close()

def sender_status():
    c = db_conn()
    rows = c.execute("SELECT id,status,attempts,payload,owner,sla_deadline,"
                     "reason FROM queue ORDER BY id").fetchall()
    c.close()
    return rows

def to_manual(c, iid, reason):
    c.execute("UPDATE queue SET status='manual_review', owner=?,"
              "sla_deadline=?, reason=?, updated_at=? WHERE id=?",
              (OWNER, sla_iso(), reason, now_iso(), iid))

def sender_recover(c):
    """Restart: sending ambigu -> manual_review; cap -> manual_review.
    Pending hold dan manual_review tidak disentuh."""
    for (iid,) in c.execute(
            "SELECT id FROM queue WHERE status='sending'").fetchall():
        to_manual(c, iid, "restart_sending")
    for (iid,) in c.execute(
            "SELECT id FROM queue WHERE status='pending' AND attempts>=?",
            (MAX_ATTEMPTS,)).fetchall():
        to_manual(c, iid, "attempt_cap")
    c.commit()

def classify(status, headers, body, event_id):
    """-> (status_baru, reason). Hanya dua jalur non-manual."""
    if (status == 503
            and headers.get("x-hold-contract") == HOLD_CONTRACT
            and body == HOLD_BODY):
        return "pending", "hold_verified"
    if status == 200:
        try:
            obj = json.loads(body.decode())
        except Exception:
            obj = None
        if (headers.get("x-ack-contract") == ACK_CONTRACT
                and obj == {"ack": ACK_CONTRACT, "durable": True,
                            "event_id": event_id}):
            return "acked", "ack_durable_verified"
        return "manual_review", "ack_non_durable"
    if status == 503:
        return "manual_review", "hold_unverified"
    if 500 <= status <= 599:
        return "manual_review", "http_5xx_non_hold"
    return "manual_review", "unknown_response"

def sender_deliver(url, crash=None, timeout=5):
    c = db_conn()
    sender_recover(c)
    rows = c.execute("SELECT id,payload FROM queue WHERE status='pending' "
                     "ORDER BY id").fetchall()
    host, port = url
    for iid, payload in rows:
        c.execute("UPDATE queue SET status='sending', attempts=attempts+1,"
                  "updated_at=? WHERE id=?", (now_iso(), iid))
        c.commit()  # durabel sebelum dispatch
        if crash == "before_post":
            os._exit(43)
        try:
            conn = http.client.HTTPConnection(host, port, timeout=timeout)
            conn.request("POST", "/notify.php", body=payload.encode(),
                         headers={"Host": "billing-utama.iso",
                                  "X-Sender-Item": iid})
            resp = conn.getresponse()
            body = resp.read()
            headers = {k.lower(): v for k, v in resp.getheaders()}
            status = resp.status
            conn.close()
            new_status, reason = classify(status, headers, body, iid)
        except (OSError, http.client.HTTPException):
            # Tak bisa membuktikan pre-dispatch: fail-closed, jangan resend.
            new_status, reason = "manual_review", "transport_ambiguous"
        if crash == "after_response":
            os._exit(42)  # respons teramati, hasil belum tercatat
        if new_status == "manual_review":
            to_manual(c, iid, reason)
        else:
            c.execute("UPDATE queue SET status=?, owner=NULL,"
                      "sla_deadline=NULL, reason=?, updated_at=? WHERE id=?",
                      (new_status, reason, now_iso(), iid))
        c.commit()
    c.close()

# ---------------- sender lama audit95 (reproduksi gap SAJA) ----------------
def old_db_conn():
    os.makedirs(SENDER_DIR, exist_ok=True)
    c = sqlite3.connect(OLD_DB, timeout=10)
    c.execute("PRAGMA synchronous=FULL")
    c.execute("CREATE TABLE IF NOT EXISTS queue("
              "id TEXT PRIMARY KEY, payload TEXT, status TEXT, attempts INT)")
    c.commit()
    return c

def old_enqueue(items):
    c = old_db_conn()
    for i, p in items:
        c.execute("INSERT OR IGNORE INTO queue VALUES(?,?,?,0)",
                  (i, p, "pending"))
    c.commit(); c.close()

def old_status():
    c = old_db_conn()
    rows = c.execute("SELECT id,status,attempts FROM queue ORDER BY id").fetchall()
    c.close()
    return rows

def old_sender_deliver(port):
    """Logika audit95 apa adanya: OSError->st=0, non-200->pending,
    200 apa pun->acked. Hanya untuk reproduksi gap."""
    c = old_db_conn()
    c.execute("UPDATE queue SET status='manual_review' WHERE status='sending'")
    c.commit()
    rows = c.execute("SELECT id,payload FROM queue WHERE status='pending' "
                     "ORDER BY id").fetchall()
    for iid, payload in rows:
        c.execute("UPDATE queue SET status='sending', attempts=attempts+1 "
                  "WHERE id=?", (iid,))
        c.commit()
        try:
            conn = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
            conn.request("POST", "/notify.php", body=payload.encode(),
                         headers={"Host": "billing-utama.iso",
                                  "X-Sender-Item": iid})
            resp = conn.getresponse(); resp.read(); st = resp.status
            conn.close()
        except OSError:
            st = 0
        if st == 200:
            c.execute("UPDATE queue SET status='acked' WHERE id=?", (iid,))
        else:
            c.execute("UPDATE queue SET status='pending' WHERE id=?", (iid,))
        c.commit()
    c.close()

# ---------------- origin sintetis + fault injection ----------------
class Origin:
    """Tanpa dedupe. mode mengatur FI; effects = efek durabel tercatat."""
    def __init__(self, name, need_authority=False, need_token=True):
        self.name, self.effects, self.mode = name, [], "normal"
        self.need_authority, self.need_token = need_authority, need_token
        outer = self

        class H(BaseHTTPRequestHandler):
            def log_message(self, *a): pass
            def handle_error(self, *a): pass
            def _send(self, st, body=b"", extra=None):
                try:
                    self.send_response(st)
                    for k, v in (extra or {}).items():
                        self.send_header(k, v)
                    self.send_header("Content-Length", str(len(body)))
                    self.send_header("Connection", "close")
                    self.end_headers()
                    if body:
                        self.wfile.write(body)
                except OSError:
                    pass
                self.close_connection = True
            def do_POST(self):
                n = int(self.headers.get("Content-Length") or 0)
                body = self.rfile.read(n) if n else b""
                if outer.need_token and \
                        self.headers.get("X-Proxy-Token") != PROXY_TOKEN:
                    return self._send(403)
                if outer.need_authority and hashlib.sha256(
                        (self.headers.get("X-Authority") or "").encode()
                        ).hexdigest() != AUTHORITY_SHA:
                    return self._send(403)
                iid = self.headers.get("X-Sender-Item") or "?"
                mode = outer.mode
                if mode == "ack_plain":      # 200 tanpa durabilitas
                    return self._send(200, b"ok")
                if mode == "ack_not_durable":
                    return self._send(200, ack_body(iid, durable=False),
                                      {"X-Ack-Contract": ACK_CONTRACT})
                if mode == "hold_unverified":  # 503 tanpa provenance
                    return self._send(503, b"hold", {"Retry-After": "60"})
                if mode == "hold_bad_body":    # header benar, body salah
                    return self._send(503, b"hold",
                                      {"X-Hold-Contract": HOLD_CONTRACT})
                if mode == "upstream_hold_exact_noeffect":
                    # 503 kontrak persis dari upstream, TANPA efek.
                    return self._send(503, HOLD_BODY,
                                      {"X-Hold-Contract": HOLD_CONTRACT,
                                       "Retry-After": "60"})
                outer.effects.append(body.decode(errors="replace"))
                if mode == "upstream_hold_exact_effect":
                    # Efek SUDAH tercatat, lalu upstream membalas sinyal
                    # hold persis (gap provenance audit96).
                    return self._send(503, HOLD_BODY,
                                      {"X-Hold-Contract": HOLD_CONTRACT,
                                       "Retry-After": "60"})
                if mode == "upstream_hold_header_effect":
                    return self._send(503, b"hold",
                                      {"X-Hold-Contract": HOLD_CONTRACT,
                                       "Retry-After": "60"})
                if mode == "upstream_hold_body_effect":
                    return self._send(503, HOLD_BODY,
                                      {"Retry-After": "60"})
                if mode == "commit_drop":    # efek commit, respons hilang
                    self.close_connection = True
                    try:
                        self.connection.shutdown(2)
                    except OSError:
                        pass
                    self.connection.close()
                    return
                if mode == "timeout":
                    time.sleep(2.5)
                    return self._send(200, ack_body(iid),
                                      {"X-Ack-Contract": ACK_CONTRACT})
                if mode == "ack_wrong_id":
                    return self._send(200, ack_body("evt-lain"),
                                      {"X-Ack-Contract": ACK_CONTRACT})
                if mode == "error500":
                    return self._send(500, b"upstream-error")
                if mode == "unknown201":
                    return self._send(201, ack_body(iid),
                                      {"X-Ack-Contract": ACK_CONTRACT})
                return self._send(200, ack_body(iid),
                                  {"X-Ack-Contract": ACK_CONTRACT})
        self.srv = ThreadingHTTPServer(("127.0.0.1", 0), H)
        self.srv.handle_error = lambda *a: None
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

# ---------------- lapisan hold-only (inti audit95) ----------------
def normalize(raw_path):
    u = urllib.parse.urlsplit(raw_path)
    p = urllib.parse.unquote(u.path).lower().split(";")[0]
    if p == "/index.php":
        q = urllib.parse.parse_qs(u.query)
        route = (q.get("route") or [""])[0].lower()
        p = "/" + route + ".php" if route else p
    return posixpath.normpath("/" + p.lstrip("/"))

class Hold:
    def __init__(self, failclosed_port):
        self.fc = failclosed_port
        self.held = 0; self.forwarded = 0
        outer = self

        class H(BaseHTTPRequestHandler):
            def log_message(self, *a): pass
            def handle_error(self, *a): pass
            def _send(self, st, body=b"", extra=None):
                try:
                    self.send_response(st)
                    for k, v in (extra or {}).items():
                        self.send_header(k, v)
                    self.send_header("Content-Length", str(len(body)))
                    self.send_header("Connection", "close")
                    self.end_headers()
                    if body:
                        self.wfile.write(body)
                except OSError:
                    pass
                self.close_connection = True
            def _hold(self):
                outer.held += 1
                # Body TIDAK dibaca/disimpan/dijurnal/direplay.
                self._send(503, HOLD_BODY,
                           {"Retry-After": "60",
                            "X-Hold-Contract": HOLD_CONTRACT})
            def _handle(self):
                if self.path == "/health" and self.command == "GET":
                    return self._send(200, b"ok")
                if normalize(self.path) not in MUTATING:
                    return self._send(404)
                cfg = outer.read_config()
                ok = (cfg and cfg.get("mode") == "resume"
                      and cfg.get("target") == "failclosed"
                      and cfg.get("authority_sha256") == AUTHORITY_SHA)
                if not ok:
                    return self._hold()
                n = int(self.headers.get("Content-Length") or 0)
                body = self.rfile.read(n) if n else b""
                outer.forwarded += 1
                try:
                    conn = http.client.HTTPConnection("127.0.0.1", outer.fc,
                                                      timeout=5)
                    conn.request("POST", normalize(self.path), body=body,
                                 headers={
                                     "X-Proxy-Token": PROXY_TOKEN,
                                     "X-Authority": AUTHORITY,
                                     "X-Sender-Item":
                                         self.headers.get("X-Sender-Item")
                                         or "?"})
                    r = conn.getresponse(); rb = r.read()
                    # Provenance (audit97): sinyal hold HANYA diterbitkan
                    # proxy ini sebelum forwarding (_hold). Sesudah
                    # dispatch, X-Hold-Contract/Retry-After upstream
                    # di-strip dan 503/body-hold upstream dinormalisasi
                    # jadi non-hold ambigu: origin mungkin sudah berefek,
                    # jadi jangan fabrikasi bukti pre-forward.
                    extra = {k: v for k, v in r.getheaders()
                             if k.lower() == "x-ack-contract"}
                    st = r.status; conn.close()
                except (OSError, http.client.HTTPException):
                    # Upstream ambigu sesudah dispatch: BUKAN hold.
                    return self._send(502, b"upstream-ambiguous")
                if st == 503 or rb == HOLD_BODY:
                    return self._send(502, b"upstream-ambiguous")
                return self._send(st, rb, extra)
            do_GET = do_POST = do_PUT = do_PATCH = do_DELETE = _handle
        self.srv = ThreadingHTTPServer(("127.0.0.1", 0), H)
        self.srv.handle_error = lambda *a: None
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

    def read_config(self):
        try:
            with open(CONFIG) as f:
                return json.load(f)
        except Exception:
            return None

    def write_config(self, cfg):
        os.makedirs(HOLD_DIR, exist_ok=True)
        tmp = CONFIG + ".tmp"
        with open(tmp, "w") as f:
            json.dump(cfg, f, sort_keys=True); f.flush(); os.fsync(f.fileno())
        os.rename(tmp, CONFIG)
        fd = os.open(HOLD_DIR, os.O_DIRECTORY); os.fsync(fd); os.close(fd)

    def install_hold(self):
        self.write_config({"mode": "hold", "target": None,
                           "authority_sha256": None})

    def resume(self, target, authority):
        if target != "failclosed":
            return False, f"target {target!r} ditolak: resume hanya fail-closed"
        if hashlib.sha256((authority or "").encode()).hexdigest() != AUTHORITY_SHA:
            return False, "authority tidak sah: resume ditolak"
        self.write_config({"mode": "resume", "target": "failclosed",
                           "authority_sha256": AUTHORITY_SHA})
        return True, "resumed ke fail-closed"

# ---------------- Hold lama audit96 (reproduksi gap SAJA) ----------------
class LegacyHold96:
    """Jalur forwarded audit96 apa adanya: header X-Hold-Contract +
    Retry-After + body upstream diteruskan tanpa strip/normalisasi.
    Selalu resume ke origin-nya. Hanya untuk reproduksi gap."""
    def __init__(self, fc_port):
        self.fc = fc_port; self.forwarded = 0
        outer = self

        class H(BaseHTTPRequestHandler):
            def log_message(self, *a): pass
            def handle_error(self, *a): pass
            def _send(self, st, body=b"", extra=None):
                try:
                    self.send_response(st)
                    for k, v in (extra or {}).items():
                        self.send_header(k, v)
                    self.send_header("Content-Length", str(len(body)))
                    self.send_header("Connection", "close")
                    self.end_headers()
                    if body:
                        self.wfile.write(body)
                except OSError:
                    pass
                self.close_connection = True
            def do_POST(self):
                n = int(self.headers.get("Content-Length") or 0)
                body = self.rfile.read(n) if n else b""
                outer.forwarded += 1
                conn = http.client.HTTPConnection("127.0.0.1", outer.fc,
                                                  timeout=5)
                conn.request("POST", "/notify.php", body=body,
                             headers={
                                 "X-Proxy-Token": PROXY_TOKEN,
                                 "X-Authority": AUTHORITY,
                                 "X-Sender-Item":
                                     self.headers.get("X-Sender-Item")
                                     or "?"})
                r = conn.getresponse(); rb = r.read()
                extra = {k: v for k, v in r.getheaders()
                         if k.lower() in ("x-ack-contract",
                                          "x-hold-contract",
                                          "retry-after")}
                st = r.status; conn.close()
                return self._send(st, rb, extra)
        self.srv = ThreadingHTTPServer(("127.0.0.1", 0), H)
        self.srv.handle_error = lambda *a: None
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

# ---------------- harness ----------------
RESULTS = []
def check(name, ok, detail=""):
    RESULTS.append({"name": name, "ok": bool(ok), "detail": detail})
    print(f"{'PASS' if ok else 'FAIL'}  {name}  {detail}", flush=True)

def req(port, method, path, host="billing-utama.iso", body=b"", headers=None):
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    h = {"Host": host}; h.update(headers or {})
    conn.request(method, path, body=body if body else None, headers=h)
    r = conn.getresponse(); data = r.read(); st = r.status
    hdrs = {k.lower(): v for k, v in r.getheaders()}
    conn.close()
    return st, data, hdrs

def is_verified_hold(st, body, hdrs):
    return (st == 503 and body == HOLD_BODY
            and hdrs.get("x-hold-contract") == HOLD_CONTRACT
            and hdrs.get("retry-after") == "60")

def run_sender(*args):
    return subprocess.run([sys.executable, os.path.abspath(__file__), *args],
                          capture_output=True, text=True, timeout=60)

def rows_by_id():
    return {x[0]: x for x in sender_status()}

def manual_ok(row, reason):
    return (row[1] == "manual_review" and row[4] == OWNER
            and bool(row[5]) and row[5] > now_iso() and row[6] == reason)

ENQUEUED = {}
def enqueue(items):
    ENQUEUED.update(dict(items))
    sender_enqueue(items)

def main():
    shutil.rmtree(STATE, ignore_errors=True)
    os.makedirs(HOLD_DIR); os.makedirs(SENDER_DIR)
    legacy = Origin("legacy")
    fc = Origin("failclosed", need_authority=True)
    fault = Origin("fault-direct", need_token=False)
    hold = Hold(fc.port)
    P = hold.port

    # ===== R: reproduksi gap kode lama audit95 =====
    fault.mode = "commit_drop"
    old_enqueue([("old-drop", "CANARY96-old-drop")])
    old_sender_deliver(fault.port)
    r = {x[0]: x for x in old_status()}["old-drop"]
    check("REPRO lama commit->respons hilang: pending attempts=1 efek=1",
          r[1] == "pending" and r[2] == 1
          and fault.effects.count("CANARY96-old-drop") == 1,
          f"status={r[1]} attempts={r[2]} effects={fault.effects}")
    fault.mode = "normal"
    old_sender_deliver(fault.port)
    r = {x[0]: x for x in old_status()}["old-drop"]
    check("REPRO lama pass berikut: acked attempts=2 efek=2 (DUPLIKAT)",
          r[1] == "acked" and r[2] == 2
          and fault.effects.count("CANARY96-old-drop") == 2,
          f"status={r[1]} attempts={r[2]} effects={fault.effects}")
    fault.mode = "ack_plain"
    old_enqueue([("old-plain", "CANARY96-old-plain")])
    old_sender_deliver(fault.port)
    r = {x[0]: x for x in old_status()}["old-plain"]
    check("REPRO lama 200 non-durable 'ok' tetap acked (gap ack)",
          r[1] == "acked"
          and "CANARY96-old-plain" not in fault.effects,
          f"status={r[1]} durable_effects={fault.effects}")
    fault.effects.clear(); fault.mode = "normal"

    # ===== R97: reproduksi gap provenance Hold lama audit96 =====
    fc_legacy = Origin("failclosed-legacy96", need_authority=True)
    legacy_hold = LegacyHold96(fc_legacy.port)
    enqueue([("evt-repro97", "CANARY97-repro")])
    fc_legacy.mode = "upstream_hold_exact_effect"
    run_sender("sender-deliver", str(legacy_hold.port))
    row = rows_by_id()["evt-repro97"]
    check("REPRO97 Hold lama: upstream efek->503 hold persis diteruskan, "
          "sender pending hold_verified attempts=1 efek=1 forwarded=1",
          row[1] == "pending" and row[6] == "hold_verified"
          and row[2] == 1
          and fc_legacy.effects.count("CANARY97-repro") == 1
          and legacy_hold.forwarded == 1,
          f"status={row[1]} reason={row[6]} attempts={row[2]} "
          f"effects={fc_legacy.effects} forwarded={legacy_hold.forwarded}")
    fc_legacy.mode = "normal"
    run_sender("sender-deliver", str(legacy_hold.port))
    row = rows_by_id()["evt-repro97"]
    check("REPRO97 Hold lama pass berikut: acked attempts=2 efek=2 "
          "forwarded=2 (DUPLIKAT)",
          row[1] == "acked" and row[2] == 2
          and fc_legacy.effects.count("CANARY97-repro") == 2
          and legacy_hold.forwarded == 2,
          f"status={row[1]} attempts={row[2]} "
          f"effects={fc_legacy.effects} forwarded={legacy_hold.forwarded}")

    # ===== H: hold-only inti =====
    hold.install_hold()
    cfg1 = open(CONFIG, "rb").read(); hold.install_hold()
    check("install hold atomik + idempoten",
          open(CONFIG, "rb").read() == cfg1)
    for h in ["billing-utama.iso", "fallback.iso", "BILLING-UTAMA.ISO",
              "billing-utama.iso."]:
        st, body, hdrs = req(P, "POST", "/notify.php", host=h,
                             body=b"CANARY96-host")
        check(f"hold terverifikasi 503 host {h}",
              is_verified_hold(st, body, hdrs), f"st={st} body={body!r}")
    for p in ["//notify.php", "/x/../notify.php", "/%6eotify.php",
              "/NOTIFY.PHP", "/index.php?route=notify", "/callback.php"]:
        st, body, hdrs = req(P, "POST", p, body=b"CANARY96-path")
        check(f"hold terverifikasi 503 path {p}",
              is_verified_hold(st, body, hdrs), f"st={st}")
    for m in ["PUT", "DELETE", "GET"]:
        st, body, hdrs = req(P, m, "/notify.php", body=b"CANARY96-method")
        check(f"hold terverifikasi 503 metode {m}",
              is_verified_hold(st, body, hdrs), f"st={st}")
    st, _, _ = req(P, "GET", "/health")
    check("health GET tetap 200 selama hold", st == 200, f"st={st}")
    st, _, _ = req(P, "POST", "/tidak-ada.php", body=b"CANARY96-unknown")
    check("path tak dikenal 404 tidak diteruskan", st == 404, f"st={st}")
    st, _, _ = req(fc.port, "POST", "/notify.php", body=b"CANARY96-direct")
    check("direct origin tanpa token proxy 403 nol efek",
          st == 403 and not fc.effects, f"st={st}")
    st, _, _ = req(fc.port, "POST", "/notify.php", body=b"CANARY96-noauth",
                   headers={"X-Proxy-Token": PROXY_TOKEN})
    check("fail-closed origin tanpa authority 403 nol efek",
          st == 403 and not fc.effects, f"st={st}")
    st, body, hdrs = req(P, "POST", "/notify.php",
                         body=b"CANARY96-direct-held-noreplay")
    check("request langsung selama hold: 503 terverifikasi, nol forward/efek",
          is_verified_hold(st, body, hdrs) and hold.forwarded == 0
          and not fc.effects and not legacy.effects,
          f"forwarded={hold.forwarded} held={hold.held}")

    def canary_scan():
        hits = []
        for root, _, files in os.walk(HOLD_DIR):
            for fn in files:
                if b"CANARY96" in open(os.path.join(root, fn), "rb").read():
                    hits.append(fn)
        return hits
    check("nol capture/jurnal: state hold hanya config.json, canary absen",
          sorted(os.listdir(HOLD_DIR)) == ["config.json"]
          and canary_scan() == [],
          f"files={sorted(os.listdir(HOLD_DIR))} hits={canary_scan()}")

    # ===== S1: 503 terverifikasi pre-forward -> pending, resume tepat sekali
    enqueue([("evt-hold-1", "CANARY96-hold-1"),
             ("evt-hold-2", "CANARY96-hold-2")])
    r = run_sender("sender-deliver", str(P))
    rows = rows_by_id()
    check("503 terverifikasi: 2 pending retryable, nol efek/forward",
          r.returncode == 0
          and all(rows[i][1] == "pending" and rows[i][2] == 1
                  and rows[i][6] == "hold_verified"
                  for i in ("evt-hold-1", "evt-hold-2"))
          and not fc.effects and hold.forwarded == 0,
          f"rows={[(rows[i][1], rows[i][2]) for i in rows]}")
    run_sender("sender-deliver", str(P))
    rows = rows_by_id()
    check("503 terverifikasi pass kedua: tetap pending attempts=2 nol efek",
          all(rows[i][1] == "pending" and rows[i][2] == 2
              for i in ("evt-hold-1", "evt-hold-2")) and not fc.effects)

    before = open(CONFIG, "rb").read()
    ok, msg = hold.resume("legacy", AUTHORITY)
    st, body, hdrs = req(P, "POST", "/notify.php", body=b"CANARY96-legacy")
    check("resume legacy DITOLAK, config utuh, tetap hold terverifikasi",
          not ok and open(CONFIG, "rb").read() == before
          and is_verified_hold(st, body, hdrs) and not legacy.effects, msg)
    hold.write_config({"mode": "resume", "target": "legacy",
                       "authority_sha256": AUTHORITY_SHA})
    st, body, hdrs = req(P, "POST", "/notify.php", body=b"CANARY96-tamper")
    check("config tamper legacy: tetap hold terverifikasi, legacy nol efek",
          is_verified_hold(st, body, hdrs) and not legacy.effects)
    with open(CONFIG, "wb") as f:
        f.write(b"{korup")
    st, body, hdrs = req(P, "POST", "/notify.php", body=b"CANARY96-corrupt")
    check("config korup: hold terverifikasi fail-closed nol efek",
          is_verified_hold(st, body, hdrs) and not fc.effects)
    hold.install_hold()
    ok, msg = hold.resume("failclosed", AUTHORITY)
    check("resume fail-closed + authority sah diterima", ok, msg)
    fc.mode = "normal"
    run_sender("sender-deliver", str(P))
    rows = rows_by_id()
    check("resume: 2 acked ack-durable terverifikasi, efek tepat 1x tiap item",
          all(rows[i][1] == "acked"
              and rows[i][6] == "ack_durable_verified"
              for i in ("evt-hold-1", "evt-hold-2"))
          and fc.effects.count("CANARY96-hold-1") == 1
          and fc.effects.count("CANARY96-hold-2") == 1
          and "CANARY96-direct-held-noreplay" not in fc.effects,
          f"effects={fc.effects}")
    run_sender("sender-deliver", str(P))
    check("pass sesudah ack no-op: tetap 2 efek, nol replay",
          len(fc.effects) == 2, f"effects={fc.effects}")

    # ===== S2: FI commit->respons hilang (via hold, upstream drop) =====
    enqueue([("evt-drop", "CANARY96-drop")])
    fc.mode = "commit_drop"
    run_sender("sender-deliver", str(P))
    rows = rows_by_id()
    check("FI commit->respons hilang: manual_review owner/SLA/reason, efek 1x",
          manual_ok(rows["evt-drop"], "http_5xx_non_hold")
          and fc.effects.count("CANARY96-drop") == 1,
          f"row={rows['evt-drop']}")
    fc.mode = "normal"
    att = rows["evt-drop"][2]
    run_sender("sender-deliver", str(P))
    rows = rows_by_id()
    check("FI commit->respons hilang: TIDAK blind resend, attempts beku efek 1x",
          rows["evt-drop"][1] == "manual_review"
          and rows["evt-drop"][2] == att
          and fc.effects.count("CANARY96-drop") == 1)

    # ===== S3: FI OSError transport langsung + timeout =====
    enqueue([("evt-oserr", "CANARY96-oserr")])
    fault.mode = "commit_drop"
    run_sender("sender-deliver", str(fault.port))
    rows = rows_by_id()
    check("FI OSError sesudah dispatch: manual_review transport_ambiguous efek 1x",
          manual_ok(rows["evt-oserr"], "transport_ambiguous")
          and fault.effects.count("CANARY96-oserr") == 1,
          f"row={rows['evt-oserr']}")
    fault.mode = "normal"
    run_sender("sender-deliver", str(fault.port))
    check("FI OSError: tidak dikirim ulang, efek tetap 1x",
          fault.effects.count("CANARY96-oserr") == 1
          and rows_by_id()["evt-oserr"][2] == 1)

    enqueue([("evt-timeout", "CANARY96-timeout")])
    fault.mode = "timeout"
    run_sender("sender-deliver", str(fault.port), "1")
    rows = rows_by_id()
    check("FI timeout sesudah dispatch: manual_review transport_ambiguous efek 1x",
          manual_ok(rows["evt-timeout"], "transport_ambiguous")
          and fault.effects.count("CANARY96-timeout") == 1,
          f"row={rows['evt-timeout']}")
    fault.mode = "normal"
    time.sleep(2.0)  # biarkan handler timeout selesai, tanpa efek baru
    run_sender("sender-deliver", str(fault.port))
    check("FI timeout: tidak dikirim ulang, efek tetap 1x",
          fault.effects.count("CANARY96-timeout") == 1)

    # ===== S4: FI 200 non-durable (3 varian) =====
    for iid, mode in [("evt-ack-plain", "ack_plain"),
                      ("evt-ack-flag", "ack_not_durable"),
                      ("evt-ack-wrongid", "ack_wrong_id")]:
        enqueue([(iid, f"CANARY96-{iid}")])
        fc.mode = mode
        run_sender("sender-deliver", str(P))
        row = rows_by_id()[iid]
        check(f"FI 200 non-durable {mode}: manual_review ack_non_durable",
              manual_ok(row, "ack_non_durable"), f"row={row}")
    fc.mode = "normal"
    run_sender("sender-deliver", str(P))
    rows = rows_by_id()
    check("FI 200 non-durable: nol resend (attempts=1), efek <=1x, event utuh",
          all(rows[i][2] == 1 and rows[i][3] == ENQUEUED[i]
              for i in ("evt-ack-plain", "evt-ack-flag", "evt-ack-wrongid"))
          and fc.effects.count("CANARY96-evt-ack-plain") == 0
          and fc.effects.count("CANARY96-evt-ack-flag") == 0
          and fc.effects.count("CANARY96-evt-ack-wrongid") == 1)

    # ===== S5: 503 tak terverifikasi / 5xx non-hold / respons tak dikenal
    # audit97: 503 upstream apa pun dinormalisasi proxy jadi 502
    # non-hold, jadi reason sender http_5xx_non_hold (bukan lagi
    # hold_unverified); manual_review + nol resend tidak berubah.
    for iid, mode, reason, exp_eff in [
            ("evt-hold-unver", "hold_unverified", "http_5xx_non_hold", 0),
            ("evt-hold-badbody", "hold_bad_body", "http_5xx_non_hold", 0),
            ("evt-err500", "error500", "http_5xx_non_hold", 1),
            ("evt-unknown201", "unknown201", "unknown_response", 1)]:
        enqueue([(iid, f"CANARY96-{iid}")])
        fc.mode = mode
        run_sender("sender-deliver", str(P))
        row = rows_by_id()[iid]
        check(f"ambigu {mode}: manual_review {reason}, efek {exp_eff}x, bukan pending",
              manual_ok(row, reason)
              and fc.effects.count(f"CANARY96-{iid}") == exp_eff,
              f"row={row}")
    fc.mode = "normal"
    run_sender("sender-deliver", str(P))
    rows = rows_by_id()
    check("ambigu 503/5xx/unknown: nol blind resend (attempts beku=1)",
          all(rows[i][1] == "manual_review" and rows[i][2] == 1
              for i in ("evt-hold-unver", "evt-hold-badbody",
                        "evt-err500", "evt-unknown201")))

    # ===== S7 audit97: provenance hold jalur forwarded =====
    # FI utama: upstream berefek lalu balas 503 hold persis.
    enqueue([("evt-up-hold", "CANARY97-up-hold")])
    fc.mode = "upstream_hold_exact_effect"
    fwd0 = hold.forwarded
    run_sender("sender-deliver", str(P))
    row = rows_by_id()["evt-up-hold"]
    check("FI97 upstream efek->503 hold persis: manual_review "
          "http_5xx_non_hold owner/SLA, BUKAN pending, efek 1x",
          manual_ok(row, "http_5xx_non_hold") and row[2] == 1
          and fc.effects.count("CANARY97-up-hold") == 1
          and hold.forwarded == fwd0 + 1,
          f"row={row} forwarded={hold.forwarded}")
    fc.mode = "normal"
    run_sender("sender-deliver", str(P))
    row = rows_by_id()["evt-up-hold"]
    check("FI97 pass berikut: TIDAK resend, attempts beku=1 efek tetap 1x",
          row[1] == "manual_review" and row[2] == 1
          and fc.effects.count("CANARY97-up-hold") == 1
          and hold.forwarded == fwd0 + 1,
          f"row={row} forwarded={hold.forwarded}")

    # 503 hold persis upstream TANPA efek pun ambigu sesudah dispatch:
    # proxy tidak bisa membuktikan pre-forward -> manual_review juga.
    enqueue([("evt-up-hold-noeff", "CANARY97-up-hold-noeff")])
    fc.mode = "upstream_hold_exact_noeffect"
    run_sender("sender-deliver", str(P))
    row = rows_by_id()["evt-up-hold-noeff"]
    check("FI97 upstream 503 hold persis tanpa efek: tetap manual_review "
          "http_5xx_non_hold, nol efek, bukan pending",
          manual_ok(row, "http_5xx_non_hold") and row[2] == 1
          and "CANARY97-up-hold-noeff" not in fc.effects,
          f"row={row}")
    fc.mode = "normal"
    run_sender("sender-deliver", str(P))
    check("FI97 tanpa efek: tidak dikirim ulang, attempts beku=1 nol efek",
          rows_by_id()["evt-up-hold-noeff"][2] == 1
          and "CANARY97-up-hold-noeff" not in fc.effects)

    # Normalisasi langsung di kawat: varian sinyal hold upstream pada
    # jalur forwarded tidak pernah sampai sender sebagai hold.
    for mode in ("upstream_hold_exact_effect",
                 "upstream_hold_header_effect",
                 "upstream_hold_body_effect"):
        fc.mode = mode
        st, body, hdrs = req(P, "POST", "/notify.php",
                             body=f"CANARY97-wire-{mode}".encode())
        check(f"wire97 {mode}: 502 non-hold, X-Hold-Contract+Retry-After "
              f"di-strip, bukan hold terverifikasi",
              st == 502 and body == b"upstream-ambiguous"
              and "x-hold-contract" not in hdrs
              and "retry-after" not in hdrs
              and not is_verified_hold(st, body, hdrs),
              f"st={st} body={body!r} hdrs={sorted(hdrs)}")
    fc.mode = "normal"

    # Kontrol positif: hold sejati pre-forward tetap pending, lalu ack
    # durabel tepat 1x sesudah resume.
    hold.install_hold()
    enqueue([("evt-true-hold97", "CANARY97-true-hold")])
    fwd0 = hold.forwarded
    run_sender("sender-deliver", str(P))
    row = rows_by_id()["evt-true-hold97"]
    check("positif97 hold sejati pre-forward: pending hold_verified "
          "attempts=1 nol efek nol forward",
          row[1] == "pending" and row[6] == "hold_verified"
          and row[2] == 1
          and "CANARY97-true-hold" not in fc.effects
          and hold.forwarded == fwd0,
          f"row={row} forwarded={hold.forwarded}")
    ok, msg = hold.resume("failclosed", AUTHORITY)
    fc.mode = "normal"
    run_sender("sender-deliver", str(P))
    row = rows_by_id()["evt-true-hold97"]
    check("positif97 resume: acked ack-durable attempts=2 efek tepat 1x",
          ok and row[1] == "acked"
          and row[6] == "ack_durable_verified" and row[2] == 2
          and fc.effects.count("CANARY97-true-hold") == 1,
          f"row={row} effects={fc.effects.count('CANARY97-true-hold')}")
    run_sender("sender-deliver", str(P))
    check("positif97 pass sesudah ack no-op: efek tetap tepat 1x",
          fc.effects.count("CANARY97-true-hold") == 1
          and rows_by_id()["evt-true-hold97"][2] == 2)

    # ===== S6: restart =====
    enqueue([("evt-crash-pre", "CANARY96-crash-pre")])
    r = run_sender("sender-deliver-crash-before", str(P))
    check("crash sebelum POST: rc=43 status sending nol efek",
          r.returncode == 43
          and rows_by_id()["evt-crash-pre"][1] == "sending"
          and "CANARY96-crash-pre" not in fc.effects, f"rc={r.returncode}")
    r = run_sender("sender-recover")
    row = rows_by_id()["evt-crash-pre"]
    check("restart: sending->manual_review owner/SLA restart_sending",
          r.returncode == 0 and manual_ok(row, "restart_sending"),
          f"row={row}")

    enqueue([("evt-crash-ack", "CANARY96-crash-ack")])
    fc.mode = "normal"
    r = run_sender("sender-deliver-crash-after", str(P))
    check("crash sesudah ack terverifikasi sebelum catat: rc=42 efek 1x sending",
          r.returncode == 42
          and rows_by_id()["evt-crash-ack"][1] == "sending"
          and fc.effects.count("CANARY96-crash-ack") == 1,
          f"rc={r.returncode}")
    run_sender("sender-deliver", str(P))  # restart recovery + pass
    row = rows_by_id()["evt-crash-ack"]
    check("restart: crash-ack manual_review, TIDAK resend, efek tetap 1x",
          manual_ok(row, "restart_sending")
          and fc.effects.count("CANARY96-crash-ack") == 1, f"row={row}")

    manual_snapshot = {i: rows_by_id()[i][2] for i in rows_by_id()
                       if rows_by_id()[i][1] == "manual_review"}
    hold.install_hold()
    enqueue([("evt-hold-restart", "CANARY96-hold-restart")])
    run_sender("sender-deliver", str(P))
    check("hold lagi: item baru pending hold terverifikasi nol efek",
          rows_by_id()["evt-hold-restart"][1] == "pending"
          and "CANARY96-hold-restart" not in fc.effects)
    run_sender("sender-recover")  # restart tanpa deliver
    row = rows_by_id()["evt-hold-restart"]
    check("restart: pending hold TETAP pending (retryable), manual beku",
          row[1] == "pending"
          and all(rows_by_id()[i][1] == "manual_review"
                  and rows_by_id()[i][2] == a
                  for i, a in manual_snapshot.items()))
    run_sender("sender-deliver", str(P))
    check("restart: pending hold retry lagi, tetap pending nol efek",
          rows_by_id()["evt-hold-restart"][1] == "pending"
          and rows_by_id()["evt-hold-restart"][2] == 2
          and "CANARY96-hold-restart" not in fc.effects)
    ok, _ = hold.resume("failclosed", AUTHORITY)
    fc.mode = "normal"
    run_sender("sender-deliver", str(P))
    rows = rows_by_id()
    check("resume sesudah restart: pending hold acked tepat 1x, manual tetap beku",
          ok and rows["evt-hold-restart"][1] == "acked"
          and fc.effects.count("CANARY96-hold-restart") == 1
          and all(rows[i][1] == "manual_review" and rows[i][2] == a
                  for i, a in manual_snapshot.items()))

    # attempt cap
    enqueue([("evt-cap", "CANARY96-cap")])
    c = db_conn()
    c.execute("UPDATE queue SET attempts=? WHERE id='evt-cap'",
              (MAX_ATTEMPTS,)); c.commit(); c.close()
    run_sender("sender-deliver", str(P))
    row = rows_by_id()["evt-cap"]
    check("attempt cap: manual_review attempt_cap owner/SLA, tidak dikirim",
          manual_ok(row, "attempt_cap")
          and "CANARY96-cap" not in fc.effects, f"row={row}")

    # ===== final: nol duplikat, nol hilang =====
    rows = rows_by_id()
    all_effects = fc.effects + fault.effects
    check("nol duplikat efek: tiap payload efek <=1x di semua origin",
          len(all_effects) == len(set(all_effects)),
          f"fc={fc.effects} fault={fault.effects}")
    check("nol event hilang: semua enqueue tercatat, payload utuh",
          set(rows) == set(ENQUEUED)
          and all(rows[i][3] == ENQUEUED[i] for i in ENQUEUED)
          and all(rows[i][1] in ("acked", "manual_review")
                  for i in ENQUEUED),
          f"total={len(rows)} acked="
          f"{sum(1 for i in rows if rows[i][1]=='acked')} manual="
          f"{sum(1 for i in rows if rows[i][1]=='manual_review')}")
    check("semua manual_review punya owner+SLA+reason tercatat",
          all(r[4] == OWNER and r[5] and r[5] > now_iso() and r[6]
              for r in rows.values() if r[1] == "manual_review"))
    check("legacy nol efek + nol capture/jurnal akhir",
          not legacy.effects
          and sorted(os.listdir(HOLD_DIR)) == ["config.json"]
          and canary_scan() == [])

    passed = sum(1 for x in RESULTS if x["ok"])
    print(f"\n{passed}/{len(RESULTS)} PASS, {len(RESULTS)-passed} FAIL")
    print("Custody sender nyata: BLOCKED; Topup: UNKNOWN NOT RUN")
    with open(os.path.join(STATE, "results.json"), "w") as f:
        json.dump({"passed": passed, "total": len(RESULTS),
                   "results": RESULTS, "fc_effects": fc.effects,
                   "fault_effects": fault.effects,
                   "legacy_effects": legacy.effects,
                   "fc_legacy96_effects": fc_legacy.effects,
                   "legacy96_forwarded": legacy_hold.forwarded,
                   "held": hold.held, "forwarded": hold.forwarded,
                   "queue": [list(r) for r in sender_status()]},
                  f, indent=1)
    return 0 if passed == len(RESULTS) else 1

if __name__ == "__main__":
    a = sys.argv[1:]
    if a and a[0] == "sender-deliver":
        sender_deliver(("127.0.0.1", int(a[1])),
                       timeout=float(a[2]) if len(a) > 2 else 5)
    elif a and a[0] == "sender-deliver-crash-after":
        sender_deliver(("127.0.0.1", int(a[1])), crash="after_response")
    elif a and a[0] == "sender-deliver-crash-before":
        sender_deliver(("127.0.0.1", int(a[1])), crash="before_post")
    elif a and a[0] == "sender-recover":
        c = db_conn(); sender_recover(c); c.close()
    else:
        sys.exit(main())
