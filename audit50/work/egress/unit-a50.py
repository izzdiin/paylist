#!/usr/bin/env python3
"""Unit stub Audit50 egress: admission/reconcile/verify/hook logic
dengan docker/firewall stub. Tanpa jaringan, tanpa kirim live."""
import copy, json, os, pathlib, subprocess, sys, tempfile, threading, time

HOST = pathlib.Path(__file__).resolve().parent / "host"
DEV2_ID, NET_ID, SINK_ID, DB_ID = "1"*64, "2"*64, "3"*64, "4"*64
REPL_ID = "9"*64
EXTRA = ["%s:172.20.0.250" % h for h in [
    "api.fonnte.com","wa.netter.my.id","wawarga.netter.my.id","smtp.zoho.com",
    "tripay.co.id","assets.tripay.co.id","api.midtrans.com","app.midtrans.com",
    "api.sandbox.midtrans.com","app.sandbox.midtrans.com","www.google.com",
    "web.whatsapp.com","bill.netterhome.net","nominatim.openstreetmap.org",
    "router.project-osrm.org"]]

def container(name, cid, ip, mac, image, restart, status="exited", paused=False,
              configured=True, dns=None, extra=None, sysctls=None, ports=None):
    running = status in ("running", "paused")
    ep = {
        "IPAMConfig": ({"IPv4Address": ip} if configured else None),
        "Links": None, "Aliases": [name, cid[:12]], "NetworkID": NET_ID,
        "EndpointID": "5"*64 if running else "",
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
        "control": {}, "inspect_dev2_count": 0,
    }

DOCKER_STUB = r'''#!/usr/bin/env python3
import json,os,pathlib,sys
root=pathlib.Path(os.environ["STUB_ROOT"])
state=json.loads((root/"state.json").read_text())
calls=root/"calls.log"
def log(*a):
    with calls.open("a") as f: f.write("docker "+" ".join(a)+"\n")
def save(): (root/"state.json").write_text(json.dumps(state))
def find(ref):
    for name,c in state["containers"].items():
        if ref in (name,c["Id"],"/"+name): return name,c
    return None,None
args=sys.argv[1:]; log(*args)
ctl=state.get("control") or {}
if args[:2]==["network","inspect"]:
    print(json.dumps([state["network"]])); sys.exit(0)
if args and args[0]=="inspect":
    name,c=find(args[1])
    if c is None: print("Error: No such object",file=sys.stderr); sys.exit(1)
    if name=="deV2":
        state["inspect_dev2_count"]=state.get("inspect_dev2_count",0)+1
        swap=ctl.get("swap_id_after_inspects")
        if swap is not None and state["inspect_dev2_count"]>swap:
            c["Id"]="9"*64
            ep=list(c["NetworkSettings"]["Networks"].values())[0]
            ep["Aliases"]=["deV2","9"*12]
        save()
    print(json.dumps([c])); sys.exit(0)
if args and args[0] in ("pause","unpause","start","stop"):
    action,ref=args[0],args[1]; name,c=find(ref)
    if c is None: sys.exit(1)
    if ctl.get(action+"_fail"): print("simulasi %s gagal"%action,file=sys.stderr); sys.exit(1)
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
    if ctl.get("exec_fail"): sys.exit(1)
    print("resolve-api.fonnte.com=OK\nPROBE-ALL-OK"); sys.exit(0)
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
    if fw.get("apply_fail"): print("apply gagal simulasi",file=sys.stderr); sys.exit(1)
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
import os,pathlib,sys,time
root=pathlib.Path(os.environ["STUB_ROOT"])
with (root/"calls.log").open("a") as f: f.write("verify\n")
sleep=float((root/"verify_sleep").read_text()) if (root/"verify_sleep").exists() else 0
if sleep: time.sleep(sleep)
sys.exit(1 if (root/"verify_fail").exists() else 0)
'''

IPTABLES_STUB = r'''#!/usr/bin/env python3
import sys
print("-A %s -s 172.20.0.4/32 -m comment --comment dev2-egress-a49 -j DEV2-EGRESS-FWD"%(sys.argv[2] if len(sys.argv)>2 else "FORWARD"))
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
    def __init__(self, state=None, fw=None):
        self.dir = pathlib.Path(tempfile.mkdtemp(prefix="a50-unit-"))
        (self.dir / "state.json").write_text(json.dumps(state or base_state()))
        (self.dir / "fw.json").write_text(json.dumps(fw or {"rules_ok": True, "deny_ips": []}))
        (self.dir / "calls.log").write_text("")
        for name, body in [("docker-stub", DOCKER_STUB), ("firewall-stub", FIREWALL_STUB),
                           ("verify-stub", VERIFY_STUB), ("iptables-stub", IPTABLES_STUB)]:
            p = self.dir / name; p.write_text(body); p.chmod(0o755)
        (self.dir / "markers").mkdir()
        pin = self.dir / "pinned-identity"
        pin.write_text(
            "container_id=%s\nnetwork_id=%s\nsink_id=%s\ndb_id=%s\n"
            "container_image=sha256:5670c236aa853639ff994fc3ba5a06149f435b2d99d4e8bda62df7a9eab28988\n"
            "sink_image=sha256:95841b52afccd2e35c8dc984e4c6b2d5e6d2f95d8349bfdca504c92358f135d8\n"
            "db_image=sha256:8ed1c0b6a8dda02abf6f747ac8c7e6f90597c50e15a5ccd4686ab7797a1fa167\n"
            % (DEV2_ID, NET_ID, SINK_ID, DB_ID))
        self.env = dict(os.environ)
        self.env.update({
            "STUB_ROOT": str(self.dir),
            "DEV2_EGRESS_ALLOW_TEST_OVERRIDES": "1",
            "DEV2_EGRESS_COMMON": str(HOST / "dev2-egress-common.sh"),
            "DEV2_EGRESS_DOCKER_BIN": str(self.dir / "docker-stub"),
            "DEV2_EGRESS_FIREWALL_BIN": str(self.dir / "firewall-stub"),
            "DEV2_EGRESS_VERIFY_BIN": str(self.dir / "verify-stub"),
            "DEV2_EGRESS_RECONCILE_BIN": str(self.dir / "verify-stub"),
            "DEV2_EGRESS_IPTABLES_BIN": str(self.dir / "iptables-stub"),
            "DEV2_EGRESS_LIFECYCLE_LOCK": str(self.dir / "lifecycle.lock"),
            "DEV2_EGRESS_PIN_FILE": str(pin),
            "DEV2_EGRESS_MARKER_DIR": str(self.dir / "markers"),
            "DEV2_EGRESS_ADMISSION_LOCK_WAIT": "10",
            "DEV2_EGRESS_RECONCILE_LOCK_WAIT": "10",
            "DEV2_EGRESS_VERIFY_LOCK_WAIT": "1",
        })
        self.pin = pin
    def run(self, script, *args, env_extra=None):
        env = dict(self.env); env.update(env_extra or {})
        r = subprocess.run(["bash", str(HOST / script), *args],
                           capture_output=True, text=True, env=env, timeout=60)
        return r
    def calls(self):
        return (self.dir / "calls.log").read_text()
    def state(self):
        return json.loads((self.dir / "state.json").read_text())
    def fw(self):
        return json.loads((self.dir / "fw.json").read_text())
    def marker(self, name):
        p = self.dir / "markers" / name
        return p.read_text() if p.exists() else ""
    def write_marker(self, name, cid=DEV2_ID, net=NET_ID, reason="uji"):
        (self.dir / "markers" / name).write_text(
            "container_id=%s\nnetwork_id=%s\nreason=%s\n" % (cid, net, reason))

def dev2_ep(state):
    return state["containers"]["deV2"]["NetworkSettings"]["Networks"]["html_default"]

# --- Admission ---------------------------------------------------------
e = Env(); r = e.run("dev2-staging-admission.sh")
ck("admisi stopped identitas persis start by ID", r.returncode == 0 and
   ("docker start " + DEV2_ID) in e.calls(), r.stdout + r.stderr)

st = base_state(); dev2_ep(st)["IPAMConfig"]["IPv4Address"] = "172.20.0.9"
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi IP terkonfigurasi salah ditolak sebelum start + deny IP aktual",
   r.returncode != 0 and "docker start" not in e.calls() and
   "172.20.0.9" in e.fw()["deny_ips"] and "172.20.0.4" in e.fw()["deny_ips"] and
   DEV2_ID in e.marker("dev2-egress-admission-failed"), r.stdout + r.stderr)

st = base_state(); c = st["containers"]["deV2"]
c["NetworkSettings"]["Networks"] = {"bridge": list(c["NetworkSettings"]["Networks"].values())[0]}
c["HostConfig"]["NetworkMode"] = "bridge"
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi network tak dikenal ditolak sebelum start",
   r.returncode != 0 and "docker start" not in e.calls(), r.stdout + r.stderr)

st = base_state(); dev2_ep(st)["IPAMConfig"]["IPv6Address"] = "fd00::4"
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi IPv6 terkonfigurasi ditolak sebelum start",
   r.returncode != 0 and "docker start" not in e.calls(), r.stdout + r.stderr)

st = base_state("running"); st["containers"]["deV2"]["HostConfig"]["Sysctls"] = \
    {"net.ipv6.conf.all.disable_ipv6": "0"}
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi IPv6 sysctl aktif saat jalan: pause+deny, tanpa unpause",
   r.returncode != 0 and ("docker pause " + DEV2_ID) in e.calls() and
   "docker unpause" not in e.calls() and "172.20.0.4" in e.fw()["deny_ips"],
   r.stdout + r.stderr)

st = base_state(); st["containers"]["deV2"]["Id"] = REPL_ID
dev2_ep(st)["Aliases"] = ["deV2", REPL_ID[:12]]
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi penggantian container (ID beda pin) ditolak, marker ID aktual",
   r.returncode != 0 and "docker start" not in e.calls() and
   REPL_ID in e.marker("dev2-egress-admission-failed"), r.stdout + r.stderr)

st = base_state(); st["control"] = {"swap_id_after_inspects": 1}
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi penggantian di tengah admisi ditolak sebelum start",
   r.returncode != 0 and "docker start" not in e.calls(), r.stdout + r.stderr)

e = Env(base_state("paused", True)); r = e.run("dev2-staging-admission.sh")
ck("admisi pause manual tidak di-unpause",
   r.returncode != 0 and "docker unpause" not in e.calls(), r.stdout + r.stderr)

e = Env(base_state("paused", True)); r = e.run("dev2-staging-admission.sh", "--resume-manual")
ck("admisi --resume-manual eksplisit unpause sesudah validasi",
   r.returncode == 0 and ("docker unpause " + DEV2_ID) in e.calls(), r.stdout + r.stderr)

e = Env(base_state("paused", True))
e.write_marker("dev2-egress-paused-by-reconcile")
r = e.run("dev2-staging-admission.sh")
ck("admisi pause egress marker ID cocok di-unpause",
   r.returncode == 0 and ("docker unpause " + DEV2_ID) in e.calls(), r.stdout + r.stderr)

e = Env(base_state("paused", True))
e.write_marker("dev2-egress-paused-by-reconcile", cid=REPL_ID)
r = e.run("dev2-staging-admission.sh")
ck("admisi marker pause ID lain tidak memberi hak unpause",
   r.returncode != 0 and "docker unpause" not in e.calls(), r.stdout + r.stderr)

st = base_state("running"); st["control"] = {"pause_fail": True}
e = Env(st, {"rules_ok": False, "deny_ips": []}); r = e.run("dev2-staging-admission.sh")
ck("admisi pause gagal: deny independen, tanpa apply/unpause",
   r.returncode != 0 and "172.20.0.4" in e.fw()["deny_ips"] and
   "firewall apply" not in e.calls() and "docker unpause" not in e.calls(),
   r.stdout + r.stderr + e.calls())

e = Env(); (e.dir / "verify_sleep").write_text("2")
results = []
def run_adm():
    results.append(e.run("dev2-staging-admission.sh").returncode)
threads = [threading.Thread(target=run_adm) for _ in range(2)]
[t.start() for t in threads]; [t.join() for t in threads]
ck("admisi konkuren terserialisasi, start tepat sekali, keduanya OK",
   sorted(results) == [0, 0] and e.calls().count("docker start " + DEV2_ID) == 1,
   str(results) + e.calls())

e = Env()
lockp = subprocess.Popen(["flock", "-x", str(e.dir / "lifecycle.lock"), "sleep", "5"])
time.sleep(0.5)
r = e.run("dev2-staging-admission.sh", env_extra={"DEV2_EGRESS_ADMISSION_LOCK_WAIT": "1"})
lockp.wait()
ck("admisi lock timeout: deny independen + marker ID-bound, tanpa start",
   r.returncode != 0 and "172.20.0.4" in e.fw()["deny_ips"] and
   "docker start" not in e.calls() and
   "lock-timeout" in e.marker("dev2-egress-admission-failed") and
   DEV2_ID in e.marker("dev2-egress-admission-failed"), r.stdout + r.stderr)

st = base_state(); st["containers"]["deV2"]["HostConfig"]["RestartPolicy"]["Name"] = "always"
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi restart=always ditolak sebelum start",
   r.returncode != 0 and "docker start" not in e.calls(), r.stdout + r.stderr)

st = base_state()
st["containers"]["staging-sink"]["NetworkSettings"]["Networks"]["html_default"]["IPAMConfig"]["IPv4Address"] = "172.20.0.251"
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi sink IP terkonfigurasi salah: deV2 tidak di-start",
   r.returncode != 0 and ("docker start " + DEV2_ID) not in e.calls(), r.stdout + r.stderr)

st = base_state()
st["containers"]["staging-sink"]["State"] = {"Status": "paused", "Paused": True}
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi sink pause manual tidak di-unpause, deV2 tidak di-start",
   r.returncode != 0 and "docker unpause" not in e.calls() and
   ("docker start " + DEV2_ID) not in e.calls(), r.stdout + r.stderr)

st = base_state(); st["containers"]["deV2"]["Id"] = REPL_ID
dev2_ep(st)["Aliases"] = ["deV2", REPL_ID[:12]]
e = Env(st); r1 = e.run("dev2-staging-admission.sh", "--pin-current")
pin_ok = REPL_ID in e.pin.read_text()
r2 = e.run("dev2-staging-admission.sh")
ck("pin-current stopped pengganti sah: pin berubah, admisi lalu OK, pin tidak men-start",
   r1.returncode == 0 and pin_ok and r2.returncode == 0 and
   e.calls().count("docker start " + REPL_ID) == 1, r1.stdout + r1.stderr + r2.stdout + r2.stderr)

e = Env(base_state("running")); before = e.pin.read_text()
r = e.run("dev2-staging-admission.sh", "--pin-current")
ck("pin-current saat jalan ditolak, pin utuh",
   r.returncode != 0 and e.pin.read_text() == before, r.stdout + r.stderr)

st = base_state(); st["network"]["EnableIPv6"] = True
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi network IPv6 aktif ditolak sebelum start",
   r.returncode != 0 and "docker start" not in e.calls(), r.stdout + r.stderr)

st = base_state(); st["network"]["Id"] = "8"*64
dev2_ep(st)["NetworkID"] = "8"*64
st["containers"]["deV2"]["HostConfig"]["NetworkMode"] = "8"*64
e = Env(st); r = e.run("dev2-staging-admission.sh")
ck("admisi penggantian network (ID beda pin) ditolak sebelum start",
   r.returncode != 0 and "docker start" not in e.calls(), r.stdout + r.stderr)

# --- Reconcile ---------------------------------------------------------
e = Env(base_state("running")); r = e.run("dev2-egress-reconcile.sh")
ck("reconcile jalan persis OK", r.returncode == 0, r.stdout + r.stderr)

e = Env(base_state("running"), {"rules_ok": False, "deny_ips": []})
r = e.run("dev2-egress-reconcile.sh")
ck("reconcile aturan menyimpang: pause->apply->unpause->verify OK",
   r.returncode == 0 and ("docker pause " + DEV2_ID) in e.calls() and
   "firewall apply" in e.calls() and ("docker unpause " + DEV2_ID) in e.calls(),
   r.stdout + r.stderr + e.calls())

st = base_state("running"); st["control"] = {"pause_fail": True}
e = Env(st, {"rules_ok": False, "deny_ips": []}); r = e.run("dev2-egress-reconcile.sh")
ck("reconcile pause gagal: deny independen, tanpa apply/unpause",
   r.returncode != 0 and "172.20.0.4" in e.fw()["deny_ips"] and
   "firewall apply" not in e.calls() and "docker unpause" not in e.calls(),
   r.stdout + r.stderr + e.calls())

e = Env(base_state("paused", True)); r = e.run("dev2-egress-reconcile.sh")
ck("reconcile pause manual tidak di-unpause",
   r.returncode != 0 and "docker unpause" not in e.calls(), r.stdout + r.stderr)

e = Env(base_state("paused", True))
e.write_marker("dev2-egress-paused-by-reconcile")
r = e.run("dev2-egress-reconcile.sh")
ck("reconcile pause egress marker ID cocok di-unpause+verify",
   r.returncode == 0 and ("docker unpause " + DEV2_ID) in e.calls(), r.stdout + r.stderr)

e = Env(base_state("paused", True))
e.write_marker("dev2-egress-paused-by-reconcile", cid=REPL_ID)
r = e.run("dev2-egress-reconcile.sh")
ck("reconcile marker ID lain tidak memberi hak unpause",
   r.returncode != 0 and "docker unpause" not in e.calls(), r.stdout + r.stderr)

st = base_state("running"); dev2_ep(st)["IPAMConfig"]["IPv4Address"] = "172.20.0.9"
dev2_ep(st)["IPAddress"] = "172.20.0.9"
e = Env(st); r = e.run("dev2-egress-reconcile.sh")
ck("reconcile IP salah saat jalan: pause+deny IP aktual, tanpa apply/unpause",
   r.returncode != 0 and ("docker pause " + DEV2_ID) in e.calls() and
   "172.20.0.9" in e.fw()["deny_ips"] and "firewall apply" not in e.calls() and
   "docker unpause" not in e.calls(), r.stdout + r.stderr + e.calls())

e = Env(base_state("running"))
lockp = subprocess.Popen(["flock", "-x", str(e.dir / "lifecycle.lock"), "sleep", "5"])
time.sleep(0.5)
r = e.run("dev2-egress-reconcile.sh", env_extra={"DEV2_EGRESS_RECONCILE_LOCK_WAIT": "1"})
lockp.wait()
ck("reconcile lock timeout: deny independen + marker ID-bound",
   r.returncode != 0 and "172.20.0.4" in e.fw()["deny_ips"] and
   "lock-timeout" in e.marker("dev2-egress-reconcile-failed") and
   DEV2_ID in e.marker("dev2-egress-reconcile-failed"), r.stdout + r.stderr)

e = Env(base_state(), {"rules_ok": False, "deny_ips": []})
r = e.run("dev2-egress-reconcile.sh")
ck("reconcile stopped persis: apply, OK, tanpa start",
   r.returncode == 0 and "firewall apply" in e.calls() and
   "docker start" not in e.calls(), r.stdout + r.stderr)

st = base_state(); dev2_ep(st)["IPAMConfig"]["IPv4Address"] = "172.20.0.9"
e = Env(st); r = e.run("dev2-egress-reconcile.sh")
ck("reconcile stopped IP salah: deny, tanpa apply/start",
   r.returncode != 0 and "172.20.0.9" in e.fw()["deny_ips"] and
   "firewall apply" not in e.calls() and "docker start" not in e.calls(),
   r.stdout + r.stderr)

e = Env(base_state("running")); (e.dir / "verify_fail").write_text("1")
r = e.run("dev2-egress-reconcile.sh")
ck("reconcile verify gagal: pause + marker ours ID-bound",
   r.returncode != 0 and ("docker pause " + DEV2_ID) in e.calls() and
   DEV2_ID in e.marker("dev2-egress-paused-by-reconcile"), r.stdout + r.stderr)

st = base_state("running"); st["control"] = {"pause_fail": True}
e = Env(st); (e.dir / "verify_fail").write_text("1")
r = e.run("dev2-egress-reconcile.sh")
ck("reconcile verify gagal + pause gagal: deny independen",
   r.returncode != 0 and "172.20.0.4" in e.fw()["deny_ips"], r.stdout + r.stderr)

e = Env(base_state("running")); (e.dir / "verify_sleep").write_text("2")
results = []
def run_rec(): results.append(e.run("dev2-egress-reconcile.sh").returncode)
def run_adm2(): results.append(e.run("dev2-staging-admission.sh").returncode)
ts = [threading.Thread(target=run_rec), threading.Thread(target=run_adm2)]
[t.start() for t in ts]; [t.join() for t in ts]
ck("reconcile+admisi konkuren terserialisasi lifecycle lock, keduanya OK",
   sorted(results) == [0, 0], str(results))

# --- Verify nyata ------------------------------------------------------
e = Env(base_state("running")); r = e.run("dev2-egress-verify.sh")
ck("verify persis OK, marker terikat ID",
   r.returncode == 0 and DEV2_ID in e.marker("dev2-egress-verified") and
   NET_ID in e.marker("dev2-egress-verified"), r.stdout + r.stderr)

st = base_state("running"); st["containers"]["deV2"]["Id"] = REPL_ID
dev2_ep(st)["Aliases"] = ["deV2", REPL_ID[:12]]
e = Env(st); e.write_marker("dev2-egress-verified")
r = e.run("dev2-egress-verify.sh")
ck("verify penggantian container gagal, marker lama dihapus",
   r.returncode != 0 and e.marker("dev2-egress-verified") == "", r.stdout + r.stderr)

e = Env(base_state("running"), {"rules_ok": True, "deny_ips": ["172.20.0.4"]})
r = e.run("dev2-egress-verify.sh")
ck("verify deny aktif gagal fail-closed", r.returncode != 0, r.stdout + r.stderr)

e = Env(base_state("running"))
lockp = subprocess.Popen(["flock", "-x", str(e.dir / "lifecycle.lock"), "sleep", "4"])
time.sleep(0.5)
r = e.run("dev2-egress-verify.sh")
lockp.wait()
ck("verify shared lock sibuk gagal fail-closed", r.returncode != 0, r.stdout + r.stderr)

# --- Hook --------------------------------------------------------------
e = Env(base_state(), {"rules_ok": True, "deny_ips": [], "apply_fail": True})
r = e.run("dev2-egress-docker-hook.sh", "prearm")
ck("hook prearm gagal: exit0 docker aman, deny independen + marker deny_rc=0",
   r.returncode == 0 and "172.20.0.4" in e.fw()["deny_ips"] and
   "deny_rc=0" in e.marker("dev2-egress-prearm-failed"), r.stdout + r.stderr)

e = Env(base_state("running")); (e.dir / "verify_fail").write_text("1")
r = e.run("dev2-egress-docker-hook.sh", "post")
ck("hook post reconcile gagal: exit0, marker hook terikat ID",
   r.returncode == 0 and DEV2_ID in e.marker("dev2-egress-hook-failed"),
   r.stdout + r.stderr)

# --- valid_deny_ip firewall --------------------------------------------
fw_text = (HOST / "dev2-egress-firewall.sh").read_text()
start = fw_text.index("valid_deny_ip() {")
end = fw_text.index("\ndeny_parents()")
func = fw_text[start:end]
script = func + """
for ip in 172.20.0.4 172.17.0.2 10.0.0.5 192.168.99.5; do valid_deny_ip "$ip" && echo "OK $ip" || echo "TOLAK $ip"; done
for ip in 192.168.11.5 127.0.0.1 8.8.8.8 172.32.0.1 999.1.1.1 172.20.0; do valid_deny_ip "$ip" && echo "OK $ip" || echo "TOLAK $ip"; done
"""
r = subprocess.run(["bash", "-c", script], capture_output=True, text=True)
lines = r.stdout.strip().splitlines()
ck("valid_deny_ip: docker privat OK, LAN host/loopback/publik ditolak",
   lines == ["OK 172.20.0.4", "OK 172.17.0.2", "OK 10.0.0.5", "OK 192.168.99.5",
             "TOLAK 192.168.11.5", "TOLAK 127.0.0.1", "TOLAK 8.8.8.8",
             "TOLAK 172.32.0.1", "TOLAK 999.1.1.1", "TOLAK 172.20.0"],
   r.stdout + r.stderr)

print("UNIT-PASS=%d UNIT-FAIL=%d" % (PASS, FAIL))
if FAILURES:
    print("GAGAL: " + "; ".join(FAILURES))
sys.exit(1 if FAIL else 0)
