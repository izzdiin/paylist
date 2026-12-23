#!/usr/bin/env python3
"""Audit51 egress deV2: uji cek IP terkonfigurasi dan IPv6 secara
INDEPENDEN terhadap validator terpasang di host staging (stbjkt).

Latar: sim live audit50 59 PASS/2 FAIL — pin-current atas pengganti
`created` berhenti lebih dulu di `endpoint-network-id-menyimpang`
(NetworkID endpoint kosong sebelum container pernah start), sehingga
alasan spesifik IP/IPv6 tidak tercatat live. Harness ini mengisolasi
jalur IP-salah dan IPv6 dengan fixture inspect sintetis yang
endpoint NetworkID-nya BENAR (seperti container yang pernah start),
dijalankan lewat skrip admisi + common TERPASANG di host, dengan
docker/firewall/verify stub dan pin/marker/lock di direktori tmp.
Tidak ada container/firewall/pin/marker nyata yang disentuh, tidak
ada start/unpause nyata, daemon Docker tidak di-restart.

Kontrol negatif endpoint membuktikan penolakan endpoint lebih awal
TIDAK dilemahkan/diurut ulang: endpoint kosong/salah + IP salah +
IPv6 tetap ditolak dengan alasan endpoint lebih dulu.

Path skrip bisa dioverride untuk dry-run lokal:
  A51_COMMON, A51_ADMISSION (default /usr/local/sbin/... terpasang).
"""
import copy, hashlib, json, os, pathlib, socket, subprocess, sys, tempfile, time

COMMON = os.environ.get("A51_COMMON", "/usr/local/sbin/dev2-egress-common.sh")
ADMISSION = os.environ.get("A51_ADMISSION", "/usr/local/sbin/dev2-staging-admission.sh")
DEV2_ID, NET_ID, SINK_ID, DB_ID = "1" * 64, "2" * 64, "3" * 64, "4" * 64
EXTRA = ["%s:172.20.0.250" % h for h in [
    "api.fonnte.com", "wa.netter.my.id", "wawarga.netter.my.id", "smtp.zoho.com",
    "tripay.co.id", "assets.tripay.co.id", "api.midtrans.com", "app.midtrans.com",
    "api.sandbox.midtrans.com", "app.sandbox.midtrans.com", "www.google.com",
    "web.whatsapp.com", "bill.netterhome.net", "nominatim.openstreetmap.org",
    "router.project-osrm.org"]]


def container(name, cid, ip, mac, image, restart, status="exited", paused=False,
              configured=True, dns=None, extra=None, sysctls=None, ports=None):
    running = status in ("running", "paused")
    ep = {
        "IPAMConfig": ({"IPv4Address": ip} if configured else None),
        "Links": None, "Aliases": [name, cid[:12]], "NetworkID": NET_ID,
        "EndpointID": "5" * 64 if running else "",
        "Gateway": "172.20.0.1" if running else "",
        "IPAddress": ip if running else "", "IPPrefixLen": 16 if running else 0,
        "IPv6Gateway": "", "GlobalIPv6Address": "", "GlobalIPv6PrefixLen": 0,
        "MacAddress": mac if running else "", "DriverOpts": None,
    }
    return {"Id": cid, "Image": image, "Name": "/" + name,
            "State": {"Status": status, "Paused": paused},
            "HostConfig": {"NetworkMode": NET_ID if name == "deV2" else "html_default",
                           "RestartPolicy": {"Name": restart},
                           "Dns": dns or [], "ExtraHosts": extra,
                           "Sysctls": sysctls, "Privileged": False,
                           "CapAdd": None, "PortBindings": ports or {}},
            "NetworkSettings": {"Networks": {"html_default": ep}},
            "Config": {"Labels": {}}}


def base_state(dev2_status="exited", dev2_paused=False):
    return {
        "containers": {
            "deV2": container("deV2", DEV2_ID, "172.20.0.4", "02:42:ac:14:00:04",
                "sha256:5670c236aa853639ff994fc3ba5a06149f435b2d99d4e8bda62df7a9eab28988",
                "no", dev2_status, dev2_paused, True, ["172.20.0.250"], EXTRA,
                {"net.ipv6.conf.all.disable_ipv6": "1"},
                {"80/tcp": [{"HostIp": "", "HostPort": "4600"}]}),
            "staging-sink": container("staging-sink", SINK_ID, "172.20.0.250",
                "02:42:ac:14:00:fa",
                "sha256:95841b52afccd2e35c8dc984e4c6b2d5e6d2f95d8349bfdca504c92358f135d8",
                "unless-stopped", "running"),
            "deV2-db-iso": container("deV2-db-iso", DB_ID, "172.20.0.5",
                "02:42:ac:14:00:05",
                "sha256:8ed1c0b6a8dda02abf6f747ac8c7e6f90597c50e15a5ccd4686ab7797a1fa167",
                "unless-stopped", "running", False, False, None, None, None,
                {"3306/tcp": [{"HostIp": "172.20.0.1", "HostPort": "3307"}]}),
        },
        "network": {"Id": NET_ID, "Name": "html_default", "Driver": "bridge",
                    "Scope": "local", "EnableIPv6": False,
                    "IPAM": {"Driver": "default", "Config": [
                        {"Subnet": "172.20.0.0/16", "Gateway": "172.20.0.1"}]},
                    "Options": {}, "Labels": {}},
    }


DOCKER_STUB = r'''#!/usr/bin/env python3
import json,os,pathlib,sys
root=pathlib.Path(os.environ["STUB_ROOT"])
state=json.loads((root/"state.json").read_text())
def log(*a):
    with (root/"calls.log").open("a") as f: f.write("docker "+" ".join(a)+"\n")
def save(): (root/"state.json").write_text(json.dumps(state))
def find(ref):
    for name,c in state["containers"].items():
        if ref in (name,c["Id"],"/"+name): return name,c
    return None,None
args=sys.argv[1:]; log(*args)
if args[:2]==["network","inspect"]:
    print(json.dumps([state["network"]])); sys.exit(0)
if args and args[0]=="inspect":
    name,c=find(args[1])
    if c is None: print("Error: No such object",file=sys.stderr); sys.exit(1)
    print(json.dumps([c])); sys.exit(0)
if args and args[0] in ("pause","unpause","start","stop"):
    action,ref=args[0],args[1]; name,c=find(ref)
    if c is None: sys.exit(1)
    st=c["State"]; ep=list(c["NetworkSettings"]["Networks"].values())[0]
    ips={"deV2":"172.20.0.4","staging-sink":"172.20.0.250","deV2-db-iso":"172.20.0.5"}
    macs={"deV2":"02:42:ac:14:00:04","staging-sink":"02:42:ac:14:00:fa","deV2-db-iso":"02:42:ac:14:00:05"}
    if action=="pause":
        if st["Status"]!="running" or st["Paused"]: sys.exit(1)
        st["Status"]="paused"; st["Paused"]=True
    elif action=="unpause":
        if not st["Paused"]: sys.exit(1)
        st["Status"]="running"; st["Paused"]=False
    elif action=="start":
        if st["Status"]=="running" and not st["Paused"]: sys.exit(1)
        st["Status"]="running"; st["Paused"]=False
        ep["IPAddress"]=ips[name]; ep["IPPrefixLen"]=16; ep["Gateway"]="172.20.0.1"
        ep["MacAddress"]=macs[name]; ep["EndpointID"]="5"*64
    elif action=="stop":
        st["Status"]="exited"; st["Paused"]=False; ep["IPAddress"]=""
    save(); print(ref); sys.exit(0)
if args and args[0]=="exec":
    print("PROBE-ALL-OK"); sys.exit(0)
print("stub docker: perintah tak dikenal %r"%args,file=sys.stderr); sys.exit(2)
'''

FIREWALL_STUB = r'''#!/usr/bin/env python3
import json,os,pathlib,sys
root=pathlib.Path(os.environ["STUB_ROOT"])
fw=json.loads((root/"fw.json").read_text())
with (root/"calls.log").open("a") as f: f.write("firewall "+" ".join(sys.argv[1:])+"\n")
def save(): (root/"fw.json").write_text(json.dumps(fw))
mode=sys.argv[1] if len(sys.argv)>1 else ""
if mode in ("check","check-prearm"):
    ok=fw.get("rules_ok",True) and not fw.get("deny_ips")
    print("check %s"%("OK" if ok else "GAGAL")); sys.exit(0 if ok else 1)
if mode in ("apply","prearm"):
    fw["rules_ok"]=True; save(); print(mode+" OK"); sys.exit(0)
if mode=="deny":
    for ip in sys.argv[2:]:
        if ip not in fw.setdefault("deny_ips",[]): fw["deny_ips"].append(ip)
    save(); print("deny OK"); sys.exit(0)
if mode=="check-deny":
    sys.exit(0 if sys.argv[2] in fw.get("deny_ips",[]) else 1)
if mode=="clear-deny":
    fw["deny_ips"]=[]; save(); print("clear-deny OK"); sys.exit(0)
if mode=="deny-present":
    sys.exit(0 if fw.get("deny_ips") else 1)
sys.exit(2)
'''

VERIFY_STUB = r'''#!/usr/bin/env python3
import os,pathlib,sys
root=pathlib.Path(os.environ["STUB_ROOT"])
with (root/"calls.log").open("a") as f: f.write("verify\n")
sys.exit(0)
'''

PASS = 0; FAIL = 0; FAILURES = []
def ck(label, cond, detail=""):
    global PASS, FAIL
    if cond:
        PASS += 1; print("PASS %s" % label)
    else:
        FAIL += 1; FAILURES.append(label)
        print("FAIL %s %s" % (label, detail))


class Env:
    def __init__(self, state=None):
        self.dir = pathlib.Path(tempfile.mkdtemp(prefix="a51-harness-"))
        (self.dir / "state.json").write_text(json.dumps(state or base_state()))
        (self.dir / "fw.json").write_text(json.dumps({"rules_ok": True, "deny_ips": []}))
        (self.dir / "calls.log").write_text("")
        for name, body in [("docker-stub", DOCKER_STUB), ("firewall-stub", FIREWALL_STUB),
                           ("verify-stub", VERIFY_STUB)]:
            p = self.dir / name; p.write_text(body); p.chmod(0o755)
        (self.dir / "markers").mkdir()
        self.pin = self.dir / "pinned-identity"
        self.pin.write_text(
            "container_id=%s\nnetwork_id=%s\nsink_id=%s\ndb_id=%s\n"
            "container_image=sha256:5670c236aa853639ff994fc3ba5a06149f435b2d99d4e8bda62df7a9eab28988\n"
            "sink_image=sha256:95841b52afccd2e35c8dc984e4c6b2d5e6d2f95d8349bfdca504c92358f135d8\n"
            "db_image=sha256:8ed1c0b6a8dda02abf6f747ac8c7e6f90597c50e15a5ccd4686ab7797a1fa167\n"
            % (DEV2_ID, NET_ID, SINK_ID, DB_ID))
        self.pin_before = self.pin.read_text()
        self.env = dict(os.environ)
        self.env.update({
            "STUB_ROOT": str(self.dir),
            "DEV2_EGRESS_ALLOW_TEST_OVERRIDES": "1",
            "DEV2_EGRESS_COMMON": COMMON,
            "DEV2_EGRESS_DOCKER_BIN": str(self.dir / "docker-stub"),
            "DEV2_EGRESS_FIREWALL_BIN": str(self.dir / "firewall-stub"),
            "DEV2_EGRESS_VERIFY_BIN": str(self.dir / "verify-stub"),
            "DEV2_EGRESS_RECONCILE_BIN": str(self.dir / "verify-stub"),
            "DEV2_EGRESS_LIFECYCLE_LOCK": str(self.dir / "lifecycle.lock"),
            "DEV2_EGRESS_PIN_FILE": str(self.pin),
            "DEV2_EGRESS_MARKER_DIR": str(self.dir / "markers"),
            "DEV2_EGRESS_ADMISSION_LOCK_WAIT": "10",
        })

    def run(self, *args):
        return subprocess.run(["bash", ADMISSION, *args],
                              capture_output=True, text=True, env=self.env, timeout=60)

    def calls(self):
        return (self.dir / "calls.log").read_text()

    def fw(self):
        return json.loads((self.dir / "fw.json").read_text())

    def marker(self, name="dev2-egress-admission-failed"):
        p = self.dir / "markers" / name
        return p.read_text() if p.exists() else ""


def ep_of(state):
    return state["containers"]["deV2"]["NetworkSettings"]["Networks"]["html_default"]


def no_start_unpause(e):
    c = e.calls()
    return "docker start" not in c and "docker unpause" not in c


print("host=%s waktu=%s" % (socket.gethostname(), time.strftime("%Y-%m-%dT%H:%M:%S%z")))
for p in (COMMON, ADMISSION):
    data = pathlib.Path(p).read_bytes()
    print("skrip=%s sha256=%s" % (p, hashlib.sha256(data).hexdigest()))

# --- pin-current: isolasi alasan spesifik -------------------------------
# P1 IP terkonfigurasi salah, endpoint BENAR, tanpa IPv6.
st = base_state(); ep_of(st)["IPAMConfig"]["IPv4Address"] = "172.20.0.9"
e = Env(st); r = e.run("--pin-current"); out = r.stdout + r.stderr
print("--- P1 pin-current IP salah ---\n" + out)
ck("P1 pin-current IP salah exit nonzero", r.returncode != 0, out)
ck("P1 alasan spesifik ip-terkonfigurasi-menyimpang:172.20.0.9 tercatat",
   "ip-terkonfigurasi-menyimpang:172.20.0.9" in out, out)
ck("P1 bukan tertutup alasan endpoint", "endpoint-network-id-menyimpang" not in out, out)
ck("P1 marker pin-current-identitas-ditolak terikat ID",
   "reason=pin-current-identitas-ditolak" in e.marker() and DEV2_ID in e.marker(),
   e.marker())
ck("P1 pin tmp tidak berubah", e.pin.read_text() == e.pin_before)
ck("P1 tanpa start/unpause/pause, tanpa clear-deny/apply",
   no_start_unpause(e) and "docker pause" not in e.calls()
   and "firewall clear-deny" not in e.calls() and "firewall apply" not in e.calls(),
   e.calls())

# P2 IPv6 terkonfigurasi, IPv4 BENAR, endpoint BENAR.
st = base_state(); ep_of(st)["IPAMConfig"]["IPv6Address"] = "fd00::4"
e = Env(st); r = e.run("--pin-current"); out = r.stdout + r.stderr
print("--- P2 pin-current IPv6 terkonfigurasi ---\n" + out)
ck("P2 pin-current IPv6 terkonfigurasi exit nonzero", r.returncode != 0, out)
ck("P2 alasan spesifik ipv6-terkonfigurasi-ditolak tercatat",
   "ipv6-terkonfigurasi-ditolak" in out, out)
ck("P2 bukan tertutup alasan endpoint/IP",
   "endpoint-network-id-menyimpang" not in out
   and "ip-terkonfigurasi-menyimpang" not in out, out)
ck("P2 marker pin-current-identitas-ditolak terikat ID",
   "reason=pin-current-identitas-ditolak" in e.marker() and DEV2_ID in e.marker(),
   e.marker())
ck("P2 pin tmp tidak berubah", e.pin.read_text() == e.pin_before)
ck("P2 tanpa start/unpause/pause, tanpa clear-deny/apply",
   no_start_unpause(e) and "docker pause" not in e.calls()
   and "firewall clear-deny" not in e.calls() and "firewall apply" not in e.calls(),
   e.calls())

# P3 IPv6 runtime saja, IPv4 terkonfigurasi BENAR, endpoint BENAR.
st = base_state()
ep_of(st)["GlobalIPv6Address"] = "fd00::4"; ep_of(st)["GlobalIPv6PrefixLen"] = 64
e = Env(st); r = e.run("--pin-current"); out = r.stdout + r.stderr
print("--- P3 pin-current IPv6 runtime ---\n" + out)
ck("P3 pin-current IPv6 runtime exit nonzero + alasan ipv6-runtime-ditolak",
   r.returncode != 0 and "ipv6-runtime-ditolak" in out, out)
ck("P3 pin tmp tidak berubah, tanpa start/unpause",
   e.pin.read_text() == e.pin_before and no_start_unpause(e), e.calls())

# P4 kontrol: endpoint KOSONG (created-like) + IP salah + IPv6.
st = base_state()
ep_of(st)["NetworkID"] = ""
ep_of(st)["IPAMConfig"]["IPv4Address"] = "172.20.0.9"
ep_of(st)["IPAMConfig"]["IPv6Address"] = "fd00::4"
e = Env(st); r = e.run("--pin-current"); out = r.stdout + r.stderr
print("--- P4 kontrol endpoint kosong ---\n" + out)
ck("P4 endpoint kosong tetap ditolak lebih dulu (tidak dilemahkan)",
   r.returncode != 0 and "endpoint-network-id-menyimpang" in out, out)
ck("P4 alasan IP/IPv6 tidak mendahului endpoint",
   "ip-terkonfigurasi-menyimpang" not in out
   and "ipv6-terkonfigurasi-ditolak" not in out, out)
ck("P4 pin tmp tidak berubah, tanpa start/unpause",
   e.pin.read_text() == e.pin_before and no_start_unpause(e), e.calls())

# P5 kontrol: endpoint ID lain + IP salah.
st = base_state()
ep_of(st)["NetworkID"] = "8" * 64
ep_of(st)["IPAMConfig"]["IPv4Address"] = "172.20.0.9"
e = Env(st); r = e.run("--pin-current"); out = r.stdout + r.stderr
print("--- P5 kontrol endpoint ID lain ---\n" + out)
ck("P5 endpoint ID lain tetap ditolak lebih dulu",
   r.returncode != 0 and "endpoint-network-id-menyimpang" in out
   and "ip-terkonfigurasi-menyimpang" not in out, out)
ck("P5 pin tmp tidak berubah, tanpa start/unpause",
   e.pin.read_text() == e.pin_before and no_start_unpause(e), e.calls())

# P6 valid exited: pin-current sah, pin tmp tertulis, tanpa start.
e = Env(); r = e.run("--pin-current"); out = r.stdout + r.stderr
print("--- P6 pin-current valid ---\n" + out)
ck("P6 pin-current valid exit0, pin tmp tertulis ID fixture",
   r.returncode == 0 and ("container_id=" + DEV2_ID) in e.pin.read_text(), out)
ck("P6 pin-current tidak men-start apa pun", no_start_unpause(e), e.calls())

# --- admisi normal: marker alasan spesifik + deny + fail-closed ---------
# A1 IP salah exited.
st = base_state(); ep_of(st)["IPAMConfig"]["IPv4Address"] = "172.20.0.9"
e = Env(st); r = e.run(); out = r.stdout + r.stderr
print("--- A1 admisi IP salah ---\n" + out + "marker:\n" + e.marker())
ck("A1 admisi IP salah exit nonzero", r.returncode != 0, out)
ck("A1 marker alasan spesifik identitas-ditolak:ip-terkonfigurasi-menyimpang:172.20.0.9",
   "reason=identitas-ditolak:ip-terkonfigurasi-menyimpang:172.20.0.9" in e.marker(),
   e.marker())
ck("A1 deny independen .9+.4 terbukti check-deny",
   "172.20.0.9" in e.fw()["deny_ips"] and "172.20.0.4" in e.fw()["deny_ips"]
   and "firewall check-deny 172.20.0.9" in e.calls(), e.calls())
ck("A1 tanpa start/unpause/apply", no_start_unpause(e)
   and "firewall apply" not in e.calls(), e.calls())

# A2 IPv6 terkonfigurasi exited, IPv4 benar.
st = base_state(); ep_of(st)["IPAMConfig"]["IPv6Address"] = "fd00::4"
e = Env(st); r = e.run(); out = r.stdout + r.stderr
print("--- A2 admisi IPv6 terkonfigurasi ---\n" + out + "marker:\n" + e.marker())
ck("A2 admisi IPv6 exit nonzero", r.returncode != 0, out)
ck("A2 marker alasan spesifik identitas-ditolak:ipv6-terkonfigurasi-ditolak",
   "reason=identitas-ditolak:ipv6-terkonfigurasi-ditolak" in e.marker(), e.marker())
ck("A2 deny independen .4 terbukti check-deny",
   "172.20.0.4" in e.fw()["deny_ips"]
   and "firewall check-deny 172.20.0.4" in e.calls(), e.calls())
ck("A2 tanpa start/unpause/apply", no_start_unpause(e)
   and "firewall apply" not in e.calls(), e.calls())

# A3 kontrol endpoint kosong + IP salah + IPv6 pada admisi.
st = base_state()
ep_of(st)["NetworkID"] = ""
ep_of(st)["IPAMConfig"]["IPv4Address"] = "172.20.0.9"
ep_of(st)["IPAMConfig"]["IPv6Address"] = "fd00::4"
e = Env(st); r = e.run(); out = r.stdout + r.stderr
print("--- A3 admisi kontrol endpoint kosong ---\n" + out + "marker:\n" + e.marker())
ck("A3 marker endpoint lebih dulu, bukan IP/IPv6",
   r.returncode != 0
   and "reason=identitas-ditolak:endpoint-network-id-menyimpang" in e.marker(),
   e.marker())
ck("A3 deny .9+.4, tanpa start/unpause/apply",
   "172.20.0.9" in e.fw()["deny_ips"] and "172.20.0.4" in e.fw()["deny_ips"]
   and no_start_unpause(e) and "firewall apply" not in e.calls(), e.calls())

# A4 IP salah saat JALAN: pause by ID + deny, tanpa unpause/apply.
st = base_state("running")
ep_of(st)["IPAMConfig"]["IPv4Address"] = "172.20.0.9"
ep_of(st)["IPAddress"] = "172.20.0.9"
e = Env(st); r = e.run(); out = r.stdout + r.stderr
print("--- A4 admisi IP salah jalan ---\n" + out + "marker:\n" + e.marker())
ck("A4 IP salah jalan: exit nonzero + pause by ID + marker spesifik",
   r.returncode != 0 and ("docker pause " + DEV2_ID) in e.calls()
   and "ip-terkonfigurasi-menyimpang:172.20.0.9" in e.marker(), out + e.calls())
ck("A4 deny .9+.4, tanpa unpause/apply/start",
   "172.20.0.9" in e.fw()["deny_ips"] and "docker unpause" not in e.calls()
   and "firewall apply" not in e.calls() and "docker start" not in e.calls(),
   e.calls())

# A5 IPv6 runtime saat JALAN: pause by ID + deny.
st = base_state("running")
ep_of(st)["GlobalIPv6Address"] = "fd00::4"; ep_of(st)["GlobalIPv6PrefixLen"] = 64
e = Env(st); r = e.run(); out = r.stdout + r.stderr
print("--- A5 admisi IPv6 runtime jalan ---\n" + out + "marker:\n" + e.marker())
ck("A5 IPv6 runtime jalan: exit nonzero + pause by ID + marker spesifik",
   r.returncode != 0 and ("docker pause " + DEV2_ID) in e.calls()
   and "ipv6-runtime-ditolak" in e.marker(), out + e.calls())
ck("A5 deny .4, tanpa unpause/apply/start",
   "172.20.0.4" in e.fw()["deny_ips"] and "docker unpause" not in e.calls()
   and "firewall apply" not in e.calls() and "docker start" not in e.calls(),
   e.calls())

# A6 valid exited: admisi normal PASS, start by ID tepat sekali.
e = Env(); r = e.run(); out = r.stdout + r.stderr
print("--- A6 admisi valid ---\n" + out)
ck("A6 admisi valid exit0 ADMISSION-OK",
   r.returncode == 0 and "ADMISSION-OK" in out, out)
ck("A6 start by ID tepat sekali",
   e.calls().count("docker start " + DEV2_ID) == 1, e.calls())

print("HARNESS-PASS=%d HARNESS-FAIL=%d" % (PASS, FAIL))
if FAILURES:
    print("GAGAL: " + "; ".join(FAILURES))
sys.exit(1 if FAIL else 0)
