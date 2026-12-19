#!/usr/bin/env python3
"""Audit95-B ISO: ingress HOLD-ONLY 503, tanpa jurnal/replay/capture.

Model pengganti audit94 (jurnal+replay DILARANG deploy per re-audit PR #8
7848469312):
- Lapisan hold: request mutating eksternal (varian host/path apa pun) ->
  503 + Retry-After. Body TIDAK dibaca, TIDAK disimpan, TIDAK dijurnal,
  TIDAK di-replay. Nol capture payload, nol live dispatch selama hold.
- Custody ada di SENDER: antrean durabel (SQLite synchronous=FULL) milik
  sender sintetis. 503 -> item tetap pending, retry terbatas (attempt cap).
- Resume HANYA ke pohon fail-closed terverifikasi (target + authority).
  Resume/rollback ke legacy DITOLAK; config ditamper ke legacy -> proxy
  tetap 503; config korup -> 503 fail-closed.
- Recovery terbatas: item 'sending' saat crash = ambigu (efek mungkin
  sudah/sudah tidak terjadi) -> manual_review, TIDAK dikirim ulang otomatis.
  Tepat-sekali hanya diklaim untuk jalur pending/acked teramati; ambigu
  butuh rekonsiliasi manual. Tidak ada dedupe Idempotency-Key sintetis:
  origin fail-closed menerapkan setiap request yang sampai, jadi duplikat
  akan terlihat sebagai efek ganda.
- Semua loopback 127.0.0.1 port efemeral, host/path sintetis .iso.
  Produksi tidak disentuh. Topup: UNKNOWN NOT RUN.
"""
import hashlib, http.client, json, os, posixpath, signal, sqlite3, subprocess
import sys, threading, time, urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HERE = os.path.dirname(os.path.abspath(__file__))
STATE = os.path.join(HERE, "ingress-iso-state")
HOLD_DIR = os.path.join(STATE, "hold")
SENDER_DIR = os.path.join(STATE, "sender")
CONFIG = os.path.join(HOLD_DIR, "config.json")
DB = os.path.join(SENDER_DIR, "queue.db")
MUTATING = {"/notify.php", "/callback.php", "/webhook.php"}
PROXY_TOKEN = "iso-proxy-token-95"
AUTHORITY = "failclosed-tree-authority-iso-v1"
AUTHORITY_SHA = hashlib.sha256(AUTHORITY.encode()).hexdigest()
MAX_ATTEMPTS = 50

# ---------------- sender (custody durabel) ----------------
def db_conn(path=DB):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    c = sqlite3.connect(path, timeout=10)
    c.execute("PRAGMA synchronous=FULL")
    c.execute("CREATE TABLE IF NOT EXISTS queue("
              "id TEXT PRIMARY KEY, payload TEXT, status TEXT, attempts INT)")
    c.commit()
    return c

def sender_enqueue(items):
    c = db_conn()
    for i, p in items:
        c.execute("INSERT OR IGNORE INTO queue VALUES(?,?,?,0)", (i, p, "pending"))
    c.commit(); c.close()

def sender_status():
    c = db_conn()
    rows = c.execute("SELECT id,status,attempts,payload FROM queue ORDER BY id").fetchall()
    c.close()
    return rows

def sender_deliver(url, crash=None):
    """Satu pass. Recovery dulu: sending->manual_review (ambigu, no resend)."""
    c = db_conn()
    c.execute("UPDATE queue SET status='manual_review' WHERE status='sending'")
    c.execute("UPDATE queue SET status='manual_review' WHERE status='pending' AND attempts>=?",
              (MAX_ATTEMPTS,))
    c.commit()
    rows = c.execute("SELECT id,payload FROM queue WHERE status='pending' ORDER BY id").fetchall()
    host, port = url
    for iid, payload in rows:
        c.execute("UPDATE queue SET status='sending', attempts=attempts+1 WHERE id=?", (iid,))
        c.commit()  # durabel sebelum POST
        if crash == "before_post":
            os._exit(43)  # crash sesudah tandai sending, sebelum POST
        try:
            conn = http.client.HTTPConnection(host, port, timeout=5)
            conn.request("POST", "/notify.php", body=payload.encode(),
                         headers={"Host": "billing-utama.iso",
                                  "X-Sender-Item": iid})
            resp = conn.getresponse(); resp.read(); st = resp.status
            conn.close()
        except OSError:
            st = 0
        if st == 200:
            if crash == "after_response":
                os._exit(42)  # efek sudah terjadi, ack belum tercatat
            c.execute("UPDATE queue SET status='acked' WHERE id=?", (iid,))
        else:  # 503 hold / error: custody tetap di sender
            c.execute("UPDATE queue SET status='pending' WHERE id=?", (iid,))
        c.commit()
    c.close()

# ---------------- origin sintetis ----------------
class Origin:
    def __init__(self, name, need_authority):
        self.name, self.need_authority, self.effects = name, need_authority, []
        outer = self
        class H(BaseHTTPRequestHandler):
            def log_message(self, *a): pass
            def do_GET(self):
                if self.path == "/__iso_effects":
                    body = json.dumps(outer.effects).encode()
                    self.send_response(200); self.send_header("Content-Length", str(len(body)))
                    self.end_headers(); self.wfile.write(body)
                else:
                    self.send_response(404); self.end_headers()
            def do_POST(self):
                n = int(self.headers.get("Content-Length") or 0)
                body = self.rfile.read(n) if n else b""
                if self.headers.get("X-Proxy-Token") != PROXY_TOKEN:
                    self.send_response(403); self.end_headers(); return
                if outer.need_authority and \
                        hashlib.sha256((self.headers.get("X-Authority") or "").encode()).hexdigest() != AUTHORITY_SHA:
                    self.send_response(403); self.end_headers(); return
                outer.effects.append(body.decode(errors="replace"))  # tanpa dedupe
                self.send_response(200); self.send_header("Content-Length", "2")
                self.end_headers(); self.wfile.write(b"ok")
        self.srv = ThreadingHTTPServer(("127.0.0.1", 0), H)
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

# ---------------- lapisan hold-only ----------------
def normalize(raw_path):
    u = urllib.parse.urlsplit(raw_path)
    p = urllib.parse.unquote(u.path).lower()
    p = p.split(";")[0]
    if p == "/index.php":
        q = urllib.parse.parse_qs(u.query)
        route = (q.get("route") or [""])[0].lower()
        p = "/" + route + ".php" if route else p
    p = posixpath.normpath("/" + p.lstrip("/"))
    return p

class Hold:
    def __init__(self, failclosed_port, legacy_port):
        self.fc, self.legacy = failclosed_port, legacy_port
        self.held = 0; self.forwarded = 0
        outer = self
        class H(BaseHTTPRequestHandler):
            def log_message(self, *a): pass
            def _send(self, st, body=b"", extra=None):
                self.send_response(st)
                for k, v in (extra or {}).items(): self.send_header(k, v)
                self.send_header("Content-Length", str(len(body)))
                self.send_header("Connection", "close")
                self.end_headers()
                if body: self.wfile.write(body)
                self.close_connection = True
            def _handle(self):
                if self.path == "/health" and self.command == "GET":
                    return self._send(200, b"ok")
                if self.path == "/__iso_stats" and self.command == "GET":
                    return self._send(200, json.dumps(
                        {"held": outer.held, "forwarded": outer.forwarded}).encode())
                if normalize(self.path) not in MUTATING:
                    return self._send(404)  # tidak diteruskan
                cfg = outer.read_config()
                ok = (cfg and cfg.get("mode") == "resume"
                      and cfg.get("target") == "failclosed"          # legacy ditolak di proxy
                      and cfg.get("authority_sha256") == AUTHORITY_SHA)
                if not ok:
                    outer.held += 1
                    # HOLD-ONLY: body tidak dibaca/disimpan/dijurnal sama sekali.
                    return self._send(503, b"hold", {"Retry-After": "60"})
                n = int(self.headers.get("Content-Length") or 0)
                body = self.rfile.read(n) if n else b""
                conn = http.client.HTTPConnection("127.0.0.1", outer.fc, timeout=5)
                conn.request("POST", normalize(self.path), body=body, headers={
                    "X-Proxy-Token": PROXY_TOKEN, "X-Authority": AUTHORITY})
                r = conn.getresponse(); rb = r.read(); conn.close()
                outer.forwarded += 1
                return self._send(r.status, rb)
            do_GET = do_POST = do_PUT = do_PATCH = do_DELETE = _handle
        self.srv = ThreadingHTTPServer(("127.0.0.1", 0), H)
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

    def read_config(self):
        try:
            with open(CONFIG) as f: return json.load(f)
        except Exception:
            return None  # korup/hilang -> fail-closed 503

    def write_config(self, cfg):
        os.makedirs(HOLD_DIR, exist_ok=True)
        tmp = CONFIG + ".tmp"
        with open(tmp, "w") as f:
            json.dump(cfg, f, sort_keys=True); f.flush(); os.fsync(f.fileno())
        os.rename(tmp, CONFIG)
        fd = os.open(HOLD_DIR, os.O_DIRECTORY); os.fsync(fd); os.close(fd)

    def install_hold(self):
        self.write_config({"mode": "hold", "target": None, "authority_sha256": None})

    def resume(self, target, authority):
        """Operator resume: hanya fail-closed + authority sah. Selain itu ditolak,
        config tidak berubah (tidak ada rollback ke legacy/baseline)."""
        if target != "failclosed":
            return False, f"target {target!r} ditolak: resume hanya ke pohon fail-closed"
        if hashlib.sha256((authority or "").encode()).hexdigest() != AUTHORITY_SHA:
            return False, "authority tidak sah: resume ditolak, hold berlanjut"
        self.write_config({"mode": "resume", "target": "failclosed",
                           "authority_sha256": AUTHORITY_SHA})
        return True, "resumed ke fail-closed"

# ---------------- harness ----------------
RESULTS = []
def check(name, ok, detail=""):
    RESULTS.append({"name": name, "ok": bool(ok), "detail": detail})
    print(f"{'PASS' if ok else 'FAIL'}  {name}  {detail}")

def req(port, method, path, host="billing-utama.iso", body=b"", headers=None):
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    h = {"Host": host}; h.update(headers or {})
    conn.request(method, path, body=body if body else None, headers=h)
    r = conn.getresponse(); data = r.read(); st = r.status
    retry = r.getheader("Retry-After"); conn.close()
    return st, data, retry

def run_sender(*args):
    return subprocess.run([sys.executable, os.path.abspath(__file__), *args],
                          capture_output=True, text=True, timeout=60)

def main():
    import shutil
    shutil.rmtree(STATE, ignore_errors=True)
    os.makedirs(HOLD_DIR); os.makedirs(SENDER_DIR)
    legacy = Origin("legacy", need_authority=False)
    fc = Origin("failclosed", need_authority=True)
    hold = Hold(fc.port, legacy.port)
    P = hold.port
    url = ("127.0.0.1", P)

    hold.install_hold()
    cfg1 = open(CONFIG, "rb").read()
    hold.install_hold()
    check("install hold atomik + idempoten", open(CONFIG, "rb").read() == cfg1)

    hosts = ["billing-utama.iso", "fallback.iso", "unknown-host.iso", "127.0.0.1",
             "BILLING-UTAMA.ISO", "billing-utama.iso.", "fallback.iso:8443"]
    for i, h in enumerate(hosts):
        st, _, ra = req(P, "POST", "/notify.php", host=h,
                        body=f"CANARY95-host-{i}".encode())
        check(f"hold 503 host {h}", st == 503 and ra == "60", f"st={st} retry={ra}")
    paths = ["/notify.php", "//notify.php", "/./notify.php", "/x/../notify.php",
             "/%6eotify.php", "/notify.php/", "/NOTIFY.PHP", "/notify.php?src=retry",
             "/index.php?route=notify", "/notify.php;jsessionid=abc",
             "/callback.php", "/webhook.php"]
    for i, p in enumerate(paths):
        st, _, _ = req(P, "POST", p, body=f"CANARY95-path-{i}".encode())
        check(f"hold 503 path {p}", st == 503, f"st={st}")
    for m in ["PUT", "PATCH", "DELETE", "GET"]:
        st, _, _ = req(P, m, "/notify.php", body=b"CANARY95-method")
        check(f"hold 503 metode {m}", st == 503, f"st={st}")

    st, _, _ = req(P, "GET", "/health")
    check("health GET tetap 200 selama hold", st == 200, f"st={st}")
    st, _, _ = req(P, "POST", "/tidak-ada.php", body=b"CANARY95-unknown")
    check("path tak dikenal 404 tidak diteruskan", st == 404, f"st={st}")
    for name, port in [("failclosed", fc.port), ("legacy", legacy.port)]:
        st, _, _ = req(port, "POST", "/notify.php", body=b"CANARY95-direct")
        check(f"direct origin {name} tanpa token proxy 403", st == 403, f"st={st}")
    st, _, _ = req(fc.port, "POST", "/notify.php", body=b"CANARY95-direct2",
                   headers={"X-Proxy-Token": "salah"})
    check("direct origin token salah 403", st == 403, f"st={st}")
    st, _, _ = req(fc.port, "POST", "/notify.php", body=b"CANARY95-noauth",
                   headers={"X-Proxy-Token": PROXY_TOKEN})
    check("fail-closed origin tanpa authority 403 nol efek", st == 403 and not fc.effects,
          f"st={st} effects={len(fc.effects)}")

    # request langsung tertahan, TIDAK masuk antrean sender -> tak boleh muncul lagi
    st, _, _ = req(P, "POST", "/notify.php", body=b"CANARY95-direct-held-noreplay")
    check("request langsung selama hold 503", st == 503, f"st={st}")
    check("nol efek origin selama hold", not fc.effects and not legacy.effects,
          f"fc={len(fc.effects)} legacy={len(legacy.effects)}")
    check("nol forward selama hold", hold.forwarded == 0, f"forwarded={hold.forwarded} held={hold.held}")

    def canary_scan():
        hits = []
        for root, _, files in os.walk(HOLD_DIR):
            for fn in files:
                data = open(os.path.join(root, fn), "rb").read()
                if b"CANARY95" in data: hits.append(fn)
        return hits
    check("nol capture: canary payload absen di state hold", canary_scan() == [],
          f"hits={canary_scan()}")
    hold_files = sorted(os.listdir(HOLD_DIR))
    check("nol jurnal: state hold hanya config.json", hold_files == ["config.json"],
          f"files={hold_files}")

    # ---- custody sender sintetis ----
    items = [(f"evt-{i}", f"CANARY95-queued-{i}") for i in range(6)]
    r = run_sender("sender-enqueue", json.dumps(items))
    rows = sender_status()
    check("sender enqueue 6 durabel (subproses terpisah)",
          r.returncode == 0 and len(rows) == 6 and all(x[1] == "pending" for x in rows),
          f"rc={r.returncode} rows={[(x[0],x[1]) for x in rows]}")
    r = run_sender("sender-deliver", str(P))
    rows = sender_status()
    check("deliver selama hold: 6 tetap pending, nol acked, nol efek",
          r.returncode == 0 and all(x[1] == "pending" for x in rows)
          and not fc.effects and not legacy.effects,
          f"attempts={[x[2] for x in rows]}")
    # kill -9 sender di tengah masa hold (sesudah 1 pass, saat tidur antar-pass)
    ready = os.path.join(SENDER_DIR, "loop-ready")
    proc = subprocess.Popen([sys.executable, os.path.abspath(__file__),
                             "sender-loop", str(P), ready])
    for _ in range(100):
        if os.path.exists(ready): break
        time.sleep(0.1)
    proc.send_signal(signal.SIGKILL); proc.wait()
    rows = sender_status()
    payloads_ok = all(dict(items)[x[0]] == x[3] for x in rows)
    check("kill -9 sender selama hold: antrean utuh 6 pending payload utuh",
          len(rows) == 6 and all(x[1] == "pending" for x in rows) and payloads_ok,
          f"rows={[(x[0],x[1],x[2]) for x in rows]}")
    check("attempts terbatas selama hold (< cap)", all(x[2] < MAX_ATTEMPTS for x in rows),
          f"attempts={[x[2] for x in rows]} cap={MAX_ATTEMPTS}")

    # ---- resume hanya fail-closed ----
    before = open(CONFIG, "rb").read()
    ok, msg = hold.resume("legacy", AUTHORITY)
    st, _, _ = req(P, "POST", "/notify.php", body=b"CANARY95-legacy-try")
    check("resume ke legacy DITOLAK, config utuh, tetap 503",
          not ok and open(CONFIG, "rb").read() == before and st == 503, msg)
    ok, msg = hold.resume("failclosed", "authority-salah")
    st, _, _ = req(P, "POST", "/notify.php", body=b"CANARY95-badauth-try")
    check("resume authority salah DITOLAK, tetap 503", not ok and st == 503, msg)
    hold.write_config({"mode": "resume", "target": "legacy",
                       "authority_sha256": AUTHORITY_SHA})  # tamper langsung
    st, _, _ = req(P, "POST", "/notify.php", body=b"CANARY95-tamper")
    check("config tamper target=legacy: proxy tetap 503, legacy nol efek",
          st == 503 and not legacy.effects, f"st={st} legacy={len(legacy.effects)}")
    with open(CONFIG, "wb") as f: f.write(b"{korup")
    st, _, _ = req(P, "POST", "/notify.php", body=b"CANARY95-corrupt")
    check("config korup fail-closed 503 nol efek",
          st == 503 and not fc.effects and not legacy.effects, f"st={st}")
    hold.install_hold()
    ok, msg = hold.resume("failclosed", AUTHORITY)
    check("resume ke fail-closed + authority sah diterima", ok, msg)

    r = run_sender("sender-deliver", str(P))
    rows = sender_status()
    check("sesudah resume: 6 acked, efek fail-closed tepat 6 unik",
          r.returncode == 0 and all(x[1] == "acked" for x in rows)
          and len(fc.effects) == 6 and len(set(fc.effects)) == 6,
          f"effects={fc.effects}")
    check("nol replay: request langsung tertahan tidak muncul di origin",
          "CANARY95-direct-held-noreplay" not in fc.effects
          and not any("host-" in e or "path-" in e for e in fc.effects),
          f"effects={len(fc.effects)}")
    check("legacy tetap nol efek sesudah resume", not legacy.effects)
    run_sender("sender-deliver", str(P))
    check("pass deliver kedua no-op (tetap 6 efek)", len(fc.effects) == 6,
          f"effects={len(fc.effects)}")

    sender_enqueue([("evt-baru", "CANARY95-queued-baru")])
    run_sender("sender-deliver", str(P))
    check("item baru pasca-resume terkirim tepat sekali",
          fc.effects.count("CANARY95-queued-baru") == 1 and len(fc.effects) == 7,
          f"effects={len(fc.effects)}")

    # ---- ambigu: crash sesudah efek, sebelum ack ----
    sender_enqueue([("evt-amb", "CANARY95-queued-amb")])
    r = run_sender("sender-deliver-crash-after", str(P))
    check("crash sender sesudah respons sebelum ack (rc=42), efek 1x",
          r.returncode == 42 and fc.effects.count("CANARY95-queued-amb") == 1
          and len(fc.effects) == 8, f"rc={r.returncode} effects={len(fc.effects)}")
    run_sender("sender-deliver", str(P))  # recovery + pass
    rows = {x[0]: x for x in sender_status()}
    check("ambigu -> manual_review, TIDAK dikirim ulang (tetap tepat 1 efek)",
          rows["evt-amb"][1] == "manual_review"
          and fc.effects.count("CANARY95-queued-amb") == 1 and len(fc.effects) == 8,
          f"status={rows['evt-amb'][1]} attempts={rows['evt-amb'][2]}")
    att = rows["evt-amb"][2]
    run_sender("sender-deliver", str(P))
    rows = {x[0]: x for x in sender_status()}
    check("ambigu tidak di-retry pada pass berikut (attempts beku)",
          rows["evt-amb"][2] == att and len(fc.effects) == 8)

    # ---- ambigu konservatif: crash sebelum POST ----
    sender_enqueue([("evt-pre", "CANARY95-queued-pre")])
    r = run_sender("sender-deliver-crash-before", str(P))
    run_sender("sender-deliver", str(P))
    rows = {x[0]: x for x in sender_status()}
    check("crash sebelum POST: manual_review, nol efek, nol resend otomatis",
          r.returncode == 43 and rows["evt-pre"][1] == "manual_review"
          and "CANARY95-queued-pre" not in fc.effects and len(fc.effects) == 8,
          f"rc={r.returncode} status={rows['evt-pre'][1]}")

    # ---- siklus hold kedua + cap attempts ----
    hold.install_hold()
    sender_enqueue([("evt-c2a", "CANARY95-queued-c2a"), ("evt-c2b", "CANARY95-queued-c2b")])
    run_sender("sender-deliver", str(P))
    rows = {x[0]: x for x in sender_status()}
    check("hold kedua: item baru bertahan pending, nol efek baru",
          rows["evt-c2a"][1] == "pending" and rows["evt-c2b"][1] == "pending"
          and len(fc.effects) == 8)
    hold.resume("failclosed", AUTHORITY)
    run_sender("sender-deliver", str(P))
    check("resume kedua ke fail-closed: 2 item tepat sekali (total 10)",
          fc.effects.count("CANARY95-queued-c2a") == 1
          and fc.effects.count("CANARY95-queued-c2b") == 1 and len(fc.effects) == 10,
          f"effects={len(fc.effects)}")
    sender_enqueue([("evt-cap", "CANARY95-queued-cap")])
    c = db_conn(); c.execute("UPDATE queue SET attempts=? WHERE id='evt-cap'",
                             (MAX_ATTEMPTS,)); c.commit(); c.close()
    run_sender("sender-deliver", str(P))
    rows = {x[0]: x for x in sender_status()}
    check("attempt cap tercapai: karantina manual_review, tidak dikirim",
          rows["evt-cap"][1] == "manual_review"
          and "CANARY95-queued-cap" not in fc.effects and len(fc.effects) == 10)

    check("forwarded hanya request live pasca-resume (10), nol replay",
          hold.forwarded == 10, f"forwarded={hold.forwarded} held={hold.held}")
    check("nol capture akhir: canary absen di state hold", canary_scan() == [])
    check("nol jurnal akhir: state hold hanya config.json",
          sorted(os.listdir(HOLD_DIR)) == ["config.json"],
          f"files={sorted(os.listdir(HOLD_DIR))}")
    check("legacy nol efek di seluruh run", not legacy.effects)

    passed = sum(1 for x in RESULTS if x["ok"])
    print(f"\n{passed}/{len(RESULTS)} PASS, {len(RESULTS)-passed} FAIL")
    print("Topup: UNKNOWN NOT RUN")
    with open(os.path.join(STATE, "results.json"), "w") as f:
        json.dump({"passed": passed, "total": len(RESULTS), "results": RESULTS,
                   "fc_effects": fc.effects, "legacy_effects": legacy.effects,
                   "held": hold.held, "forwarded": hold.forwarded}, f, indent=1)
    return 0 if passed == len(RESULTS) else 1

if __name__ == "__main__":
    a = sys.argv[1:]
    if a and a[0] == "sender-enqueue":
        sender_enqueue(json.loads(a[1]))
    elif a and a[0] == "sender-deliver":
        sender_deliver(("127.0.0.1", int(a[1])))
    elif a and a[0] == "sender-deliver-crash-after":
        sender_deliver(("127.0.0.1", int(a[1])), crash="after_response")
    elif a and a[0] == "sender-deliver-crash-before":
        sender_deliver(("127.0.0.1", int(a[1])), crash="before_post")
    elif a and a[0] == "sender-loop":
        sender_deliver(("127.0.0.1", int(a[1])))
        with open(a[2], "w") as f: f.write("ready"); f.flush(); os.fsync(f.fileno())
        time.sleep(30)
    else:
        sys.exit(main())
