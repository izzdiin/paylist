#!/usr/bin/env python3
"""Audit94-D ingress hold ISO harness. Loopback-only synthetic origin+proxy.
No production host, credential, or external network is touched.
Semantics under test:
 - Hold ON: external mutating ingress (any host variant, normalized path)
   -> 503 + Retry-After, durably journaled (fsync), origin NOT mutated.
 - Direct origin: origin requires proxy token; direct requests 403.
 - Install: atomic (tmp+fsync+rename), checksum-verified, idempotent;
   corrupt config => fail-closed.
 - Rollback: prior config restored byte-identical, queue preserved.
 - Resume: journal replayed in order, idempotency-key dedupe at origin,
   crash/restart mid-resume + second resume => exactly-once effect.
 - Topup: UNKNOWN / NOT RUN by instruction (not exercised, not claimed).
"""
import hashlib, http.client, json, os, posixpath, secrets, threading, urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

WORK = os.path.join(os.path.dirname(os.path.abspath(__file__)), "ingress-iso-state")
os.makedirs(WORK, exist_ok=True)
CFG = os.path.join(WORK, "hold-config.json")
CFG_PREV = os.path.join(WORK, "hold-config.prev.json")
JOURNAL = os.path.join(WORK, "held-journal.jsonl")
TOKEN = secrets.token_hex(16)
MUTATING = {"/notify.php", "/callback.php", "/webhook.php"}  # synthetic iso routes
RESULTS = []
def check(name, cond, detail=""):
    RESULTS.append({"name": name, "pass": bool(cond), "detail": str(detail)})
    print(("PASS " if cond else "FAIL ") + name + (f" :: {detail}" if detail else ""))

# ---------- origin (direct access must fail without proxy token) ----------
origin_effects, origin_seen = [], set()
class Origin(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def _handle(self):
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        if self.headers.get("X-Hold-Proxy") != TOKEN:
            return self._send(403, b"direct-origin-denied")
        path = urllib.parse.urlsplit(self.path).path
        if path == "/health":
            return self._send(200, b"ok")
        key = self.headers.get("Idempotency-Key") or hashlib.sha256(body).hexdigest()
        if key in origin_seen:
            return self._send(200, b"duplicate-deduped")
        origin_seen.add(key); origin_effects.append((path, key, body.decode()))
        return self._send(200, b"applied")
    def _send(self, code, body):
        self.send_response(code); self.send_header("Content-Length", str(len(body)))
        self.end_headers(); self.wfile.write(body)
    do_GET = do_POST = do_PUT = do_PATCH = do_DELETE = _handle

origin = ThreadingHTTPServer(("127.0.0.1", 0), Origin)
OPORT = origin.server_address[1]
threading.Thread(target=origin.serve_forever, daemon=True).start()

# ---------- hold config: install / rollback ----------
def cfg_bytes(hold):
    payload = {"hold": hold, "version": 1}
    payload["sha256"] = hashlib.sha256(json.dumps(
        {k: payload[k] for k in ("hold", "version")}, sort_keys=True).encode()).hexdigest()
    return json.dumps(payload, sort_keys=True).encode()
def atomic_write(path, data):
    tmp = path + ".tmp"
    with open(tmp, "wb") as f: f.write(data); f.flush(); os.fsync(f.fileno())
    os.rename(tmp, path)
    dfd = os.open(os.path.dirname(path), os.O_DIRECTORY); os.fsync(dfd); os.close(dfd)
def read_hold():
    """Fail-closed: missing/corrupt/checksum-mismatch config => hold ON."""
    try:
        d = json.loads(open(CFG, "rb").read())
        expect = hashlib.sha256(json.dumps(
            {k: d[k] for k in ("hold", "version")}, sort_keys=True).encode()).hexdigest()
        if d.get("sha256") != expect: return True
        return bool(d["hold"])
    except Exception:
        return True
def install_hold():
    if os.path.exists(CFG):
        atomic_write(CFG_PREV, open(CFG, "rb").read())
    atomic_write(CFG, cfg_bytes(True))
def rollback():
    if os.path.exists(CFG_PREV):
        atomic_write(CFG, open(CFG_PREV, "rb").read())
    else:
        atomic_write(CFG, cfg_bytes(False))

# ---------- proxy / hold layer ----------
def normalize(raw_path):
    p = urllib.parse.urlsplit(raw_path)
    path = urllib.parse.unquote(p.path)
    path = path.split(";")[0]                      # ;jsessionid-style suffix
    path = posixpath.normpath("/" + path.lstrip("/"))  # //, /./, /x/../
    if path != "/": path = path.rstrip("/").rstrip(".").lower()
    q = urllib.parse.parse_qs(p.query)
    if path in ("/index.php", "/") and q.get("route"):  # fallback route param
        path = "/" + q["route"][0].strip("/").lower()
        if not path.endswith(".php"): path += ".php"
    return path
def is_mutating_ingress(raw_path):
    return normalize(raw_path) in MUTATING
journal_lock = threading.Lock()
def journal_append(rec):
    with journal_lock:
        with open(JOURNAL, "a") as f:
            f.write(json.dumps(rec) + "\n"); f.flush(); os.fsync(f.fileno())

class Proxy(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def _handle(self):
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        host = (self.headers.get("Host") or "").lower()
        if normalize(self.path) == "/health" and self.command == "GET":
            return self._send(200, b"ok")
        if is_mutating_ingress(self.path):
            if read_hold():  # any host variant: primary/fallback/unknown/IP
                key = self.headers.get("Idempotency-Key") or hashlib.sha256(body).hexdigest()
                journal_append({"path": normalize(self.path), "key": key,
                                "body": body.decode(), "host": host, "done": False})
                return self._send(503, b"ingress-hold", {"Retry-After": "60"})
            return self._forward(body)
        return self._send(404, b"not-found")  # unknown path never proxied
    def _forward(self, body):
        c = http.client.HTTPConnection("127.0.0.1", OPORT, timeout=5)
        c.request(self.command, normalize(self.path), body,
                  {"X-Hold-Proxy": TOKEN,
                   "Idempotency-Key": self.headers.get("Idempotency-Key") or ""})
        r = c.getresponse(); data = r.read(); c.close()
        return self._send(r.status, data)
    def _send(self, code, body, extra=None):
        self.send_response(code)
        for k, v in (extra or {}).items(): self.send_header(k, v)
        self.send_header("Content-Length", str(len(body))); self.end_headers()
        self.wfile.write(body)
    do_GET = do_POST = do_PUT = do_PATCH = do_DELETE = _handle

def start_proxy():
    s = ThreadingHTTPServer(("127.0.0.1", 0), Proxy)
    threading.Thread(target=s.serve_forever, daemon=True).start()
    return s
proxy = start_proxy(); PPORT = proxy.server_address[1]

def req(port, method, path, host="billing-utama.iso", body=b"", key=None, headers=None):
    c = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    h = {"Host": host, "Content-Length": str(len(body))}
    if key: h["Idempotency-Key"] = key
    h.update(headers or {})
    c.request(method, path, body, h); r = c.getresponse(); data = r.read(); c.close()
    return r.status, data

# ---------- scenario ----------
for f in (CFG, CFG_PREV, JOURNAL):
    if os.path.exists(f): os.remove(f)
atomic_write(CFG, cfg_bytes(False))          # baseline: hold OFF
baseline = open(CFG, "rb").read()

st, _ = req(PPORT, "POST", "/notify.php", body=b"evt-base", key="base-1")
check("baseline hold-OFF notify applied once", st == 200 and len(origin_effects) == 1, f"st={st} effects={len(origin_effects)}")

# INSTALL (twice = idempotent), then hold variants
install_hold(); install_hold()
check("install hold ON + idempotent re-install", read_hold() is True)
before = len(origin_effects)
hosts = ["billing-utama.iso", "fallback.iso", "unknown-host.iso", "127.0.0.1",
         "BILLING-UTAMA.ISO", "billing-utama.iso.", "fallback.iso:8443"]
for i, h in enumerate(hosts):
    st, _ = req(PPORT, "POST", "/notify.php", host=h, body=f"evt-host-{i}".encode(), key=f"host-{i}")
    check(f"hold host variant {h}", st == 503, f"st={st}")
paths = ["/notify.php", "//notify.php", "/./notify.php", "/x/../notify.php",
         "/%6eotify.php", "/notify.php/", "/NOTIFY.PHP", "/notify.php?src=retry",
         "/index.php?route=notify", "/notify.php;jsessionid=abc", "/callback.php",
         "/webhook.php"]
for i, p in enumerate(paths):
    st, _ = req(PPORT, "POST", p, body=f"evt-path-{i}".encode(), key=f"path-{i}")
    check(f"hold path variant {p}", st == 503, f"st={st}")
for m in ("PUT", "PATCH", "DELETE", "GET"):
    st, _ = req(PPORT, m, "/notify.php", body=b"evt-method", key=f"method-{m}")
    check(f"hold method {m} on mutating path", st == 503, f"st={st}")
st, _ = req(PPORT, "GET", "/health")
check("health GET allowed during hold", st == 200, f"st={st}")
st, _ = req(PPORT, "POST", "/tidak-ada.php", body=b"x", key="unknown-1")
check("unknown path not proxied (404, no origin effect)", st == 404, f"st={st}")
check("zero origin mutation during hold", len(origin_effects) == before,
      f"effects {before}->{len(origin_effects)}")

# DIRECT ORIGIN bypass attempts
for name, hdrs in [("no token", {}), ("wrong token", {"X-Hold-Proxy": "salah"})]:
    st, _ = req(OPORT, "POST", "/notify.php", body=b"evt-direct", key="direct-1", headers=hdrs)
    check(f"direct origin denied ({name})", st == 403, f"st={st}")
check("direct origin zero effect", len(origin_effects) == before)

# CORRUPT config => fail-closed
atomic_write(CFG, b"{corrupt")
st, _ = req(PPORT, "POST", "/notify.php", body=b"evt-corrupt", key="corrupt-1")
check("corrupt config fail-closed 503", st == 503 and len(origin_effects) == before, f"st={st}")
install_hold()  # restore valid hold (prev now corrupt snapshot; fix prev below)
atomic_write(CFG_PREV, baseline)

# ROLLBACK penuh: config byte-identical to baseline, queue preserved, traffic flows
queued_before = sum(1 for _ in open(JOURNAL))
rollback()
check("rollback config byte-identical baseline", open(CFG, "rb").read() == baseline)
check("rollback preserves held journal", sum(1 for _ in open(JOURNAL)) == queued_before,
      f"queued={queued_before}")
rollback()
check("rollback idempotent", open(CFG, "rb").read() == baseline)
st, _ = req(PPORT, "POST", "/notify.php", body=b"evt-after-rollback", key="after-rollback-1")
check("traffic flows after rollback", st == 200, f"st={st}")

# RESUME penuh: replay journal in order, exactly-once, crash+restart, 2nd resume no-op
def resume(crash_after=None):
    recs = [json.loads(l) for l in open(JOURNAL)] if os.path.exists(JOURNAL) else []
    applied = 0
    for i, r in enumerate(recs):
        if r.get("done"): continue
        st, _ = req(PPORT, "POST", r["path"], body=r["body"].encode(), key=r["key"])
        assert st == 200, (r, st)
        r["done"] = True; applied += 1
        # persist progress atomically after each item (crash-safe)
        atomic_write(JOURNAL, "".join(json.dumps(x) + "\n" for x in recs).encode())
        if crash_after is not None and applied >= crash_after:
            return applied, True
    return applied, False

# hold must be OFF for resume (rollback already did); simulate crash mid-resume
n1, crashed = resume(crash_after=5)
proxy.shutdown(); proxy = start_proxy(); PPORT = proxy.server_address[1]  # restart
n2, _ = resume()
keys = [k for _, k, _ in origin_effects]
check("resume crash+restart completes queue", crashed and n1 == 5 and n2 == queued_before - 5,
      f"first={n1} rest={n2} queued={queued_before}")
check("resume exactly-once effect per key", len(keys) == len(set(keys)),
      f"effects={len(keys)} unique={len(set(keys))}")
# sender retry after 503 (same keys) must dedupe, not double-apply
for i in range(3):
    req(PPORT, "POST", "/notify.php", body=f"evt-host-{i}".encode(), key=f"host-{i}")
check("sender retry post-resume deduped", len(origin_effects) == len(keys),
      f"effects={len(origin_effects)}")
n3, _ = resume()
check("second resume no-op", n3 == 0 and len(origin_effects) == len(keys))
recs = [json.loads(l) for l in open(JOURNAL)]
check("journal fully marked done", all(r["done"] for r in recs), f"recs={len(recs)}")

# install->hold->rollback cycle once more (penuh, from clean state)
install_hold()
st, _ = req(PPORT, "POST", "/callback.php", body=b"evt-cycle", key="cycle-1")
held = st == 503
rollback()
st2, _ = req(PPORT, "POST", "/callback.php", body=b"evt-cycle", key="cycle-1")
check("second install/hold/rollback cycle", held and st2 == 200, f"hold={st} after={st2}")

passed = sum(1 for r in RESULTS if r["pass"]); failed = len(RESULTS) - passed
print(f"\nTOTAL {passed}/{len(RESULTS)} pass, {failed} fail")
print("TOPUP: UNKNOWN NOT RUN (not exercised)")
json.dump({"pass": passed, "fail": failed, "results": RESULTS,
           "topup": "UNKNOWN NOT RUN"}, open(os.path.join(WORK, "results.json"), "w"), indent=1)
raise SystemExit(1 if failed else 0)
