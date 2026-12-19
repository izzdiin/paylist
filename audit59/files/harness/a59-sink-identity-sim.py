#!/usr/bin/env python3
"""Audit59-C simulasi identitas sink HTTP terisolasi (lokal, tanpa network
staging/produksi): server identitas token+HMAC nonce di 127.0.0.1 port
ephemeral; klien positif (token benar) harus 200 JSON identitas+sumber+
nonce ter-echo+MAC cocok; negatif token salah/absen/path salah ditolak.
Ini membuktikan desain endpoint identitas, BUKAN sink live (sink live
menutup HTTP kosong, dicatat FAIL terpisah). Token acak per run, tidak
dicatat."""
import hashlib, hmac, json, secrets, threading, time
from http.server import BaseHTTPRequestHandler, HTTPServer
import urllib.request, urllib.error

TOKEN = secrets.token_hex(16)
NONCE = "a59c-" + secrets.token_hex(6)
results = []

def check(name, cond, detail=""):
    results.append((name, bool(cond), detail))
    print(("PASS " if cond else "FAIL ") + name + (f" {detail}" if detail else ""))

class H(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def do_GET(self):
        if self.path != "/a59c-identity":
            self.send_response(404); self.end_headers(); self.wfile.write(b'{"error":"path"}'); return
        tok = self.headers.get("X-Sink-Token", "")
        nonce = self.headers.get("X-Sink-Nonce", "")
        if not hmac.compare_digest(tok, TOKEN) or not nonce:
            self.send_response(403); self.end_headers(); self.wfile.write(b'{"error":"auth"}'); return
        body = {"sink": "staging-sink-sim", "subnet_desain": "172.30.0.0/24",
                "sumber": self.client_address[0], "nonce": nonce,
                "waktu": int(time.time())}
        mac = hmac.new(TOKEN.encode(), json.dumps(body, sort_keys=True).encode(),
                       hashlib.sha256).hexdigest()
        body["mac"] = mac
        data = json.dumps(body).encode()
        self.send_response(200); self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data))); self.end_headers()
        self.wfile.write(data)

srv = HTTPServer(("127.0.0.1", 0), H)
port = srv.server_address[1]
threading.Thread(target=srv.serve_forever, daemon=True).start()
base = f"http://127.0.0.1:{port}"

def get(path, headers):
    req = urllib.request.Request(base + path, headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=3) as r:
            return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read() or b"{}")

st, body = get("/a59c-identity", {"X-Sink-Token": TOKEN, "X-Sink-Nonce": NONCE})
check("positif token benar HTTP 200", st == 200, f"status={st}")
check("identitas sink benar", body.get("sink") == "staging-sink-sim")
check("nonce ter-echo persis", body.get("nonce") == NONCE)
check("sumber tercatat", body.get("sumber") == "127.0.0.1", str(body.get("sumber")))
mac = body.pop("mac", "")
expect = hmac.new(TOKEN.encode(), json.dumps(body, sort_keys=True).encode(),
                  hashlib.sha256).hexdigest()
check("MAC identitas cocok", hmac.compare_digest(mac, expect))
st2, _ = get("/a59c-identity", {"X-Sink-Token": "salah", "X-Sink-Nonce": NONCE})
check("negatif token salah 403", st2 == 403, f"status={st2}")
st3, _ = get("/a59c-identity", {"X-Sink-Nonce": NONCE})
check("negatif token absen 403", st3 == 403, f"status={st3}")
st4, _ = get("/lain", {"X-Sink-Token": TOKEN, "X-Sink-Nonce": NONCE})
check("negatif path salah 404", st4 == 404, f"status={st4}")
srv.shutdown()
p = sum(1 for _, ok, _ in results if ok); f = len(results) - p
print(f"SINK-SIM {p} PASS / {f} FAIL")
assert f == 0
