#!/usr/bin/env python3
# Runner SSH generik Audit49: scp skrip bash lalu jalankan. Pakai: ssh-run.py <host> <script.sh> [args...]
import subprocess, sys, os
host = sys.argv[1]; script = sys.argv[2]; args = sys.argv[3:]
BASE = ["-o", "UserKnownHostsFile=/home/hatch/.ssh/known_hosts", "-i",
        "/home/hatch/.ssh/muse_bridge", "-o",
        f"ProxyCommand=/home/hatch/workspace/bin/cloudflared access ssh --hostname {host}",
        "-o", "ConnectTimeout=25"]
remote = "/tmp/" + os.path.basename(script)
r = subprocess.run(["scp"] + BASE + [script, f"root@{host}:{remote}"],
                   capture_output=True, text=True, timeout=120)
if r.returncode:
    print(r.stdout); print(r.stderr, file=sys.stderr); sys.exit(r.returncode)
r = subprocess.run(["ssh"] + BASE + [f"root@{host}", "bash", remote] + args,
                   capture_output=True, text=True, timeout=600)
print(r.stdout); print(r.stderr, file=sys.stderr)
sys.exit(r.returncode)
