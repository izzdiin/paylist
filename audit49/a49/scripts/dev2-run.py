#!/usr/bin/env python3
import subprocess, sys
BASE = ["-o", "UserKnownHostsFile=/home/hatch/.ssh/known_hosts", "-i",
        "/home/hatch/.ssh/muse_bridge", "-o",
        "ProxyCommand=/home/hatch/workspace/bin/cloudflared access ssh --hostname stbjkt.netter.my.id",
        "-o", "ConnectTimeout=25"]
def run(cmd, check=True):
    r = subprocess.run(cmd, capture_output=True, text=True, timeout=300)
    print(r.stdout); print(r.stderr, file=sys.stderr)
    if check and r.returncode:
        sys.exit(r.returncode)
    return r
for f in ["wg-stub.php", "dev2-harness.php"]:
    run(["scp"] + BASE + [f"/home/hatch/workspace/pl28d-work/mvp-p1/a49/scripts/{f}",
                          f"root@stbjkt.netter.my.id:/tmp/a49-{f}"])
script = r'''
set -u
docker cp /tmp/a49-wg-stub.php deV2:/tmp/a49-stub.php
docker cp /tmp/a49-dev2-harness.php deV2:/tmp/a49-dev2-harness.php
docker exec deV2 sh -c 'chmod 644 /tmp/a49-stub.php /tmp/a49-dev2-harness.php; php -l /tmp/a49-stub.php; php -l /tmp/a49-dev2-harness.php; rm -f /tmp/a49-stub-hits.log; echo success > /tmp/a49-stub-mode'
docker exec -d deV2 php -S 127.0.0.1:18098 /tmp/a49-stub.php
sleep 2
docker exec deV2 curl -s -o /dev/null -w 'stub probe %{http_code}\n' -X POST -d '{"phone":"0","message":"probe"}' http://127.0.0.1:18098/send/message
docker exec deV2 sh -c 'rm -f /tmp/a49-stub-hits.log'
docker exec deV2 php /tmp/a49-dev2-harness.php; echo "harness rc=$?"
docker exec deV2 sh -c 'echo hits=$(wc -l < /tmp/a49-stub-hits.log 2>/dev/null || echo 0)'
docker exec deV2 sh -c 'kill $(ps aux | grep "[a]49-stub" | awk "{print \$2}") 2>/dev/null; sleep 1; curl -s -m 2 -o /dev/null -w "stub sesudah mati: %{http_code}\n" http://127.0.0.1:18098/ || echo "stub sesudah mati: koneksi ditolak"'
docker exec deV2 sh -c 'rm -f /tmp/sess_a49d* /tmp/a49-stub.php /tmp/a49-dev2-harness.php /tmp/a49-stub-hits.log /tmp/a49-stub-mode'
'''
open("/tmp/a49-dev2-run.sh", "w").write(script)
run(["scp"] + BASE + ["/tmp/a49-dev2-run.sh", "root@stbjkt.netter.my.id:/tmp/a49-dev2-run.sh"])
run(["ssh"] + BASE + ["root@stbjkt.netter.my.id", "bash /tmp/a49-dev2-run.sh"], check=False)
