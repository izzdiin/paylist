#!/usr/bin/env python3
import subprocess, sys
BASE = ["-o", "UserKnownHostsFile=/home/hatch/.ssh/known_hosts", "-i",
        "/home/hatch/.ssh/muse_bridge", "-o",
        "ProxyCommand=/home/hatch/workspace/bin/cloudflared access ssh --hostname laptopgrt2.netter.my.id",
        "-o", "ConnectTimeout=25"]
def run(cmd, check=True):
    r = subprocess.run(cmd, capture_output=True, text=True, timeout=300)
    print(r.stdout); print(r.stderr, file=sys.stderr)
    if check and r.returncode:
        sys.exit(r.returncode)
    return r
for f in ["wg-stub.php", "wg-harness.php"]:
    run(["scp"] + BASE + [f"/home/hatch/workspace/pl28d-work/mvp-p1/a49/scripts/{f}",
                          f"root@laptopgrt2.netter.my.id:/tmp/a49-{f}"])
run(["ssh"] + BASE + ["root@laptopgrt2.netter.my.id", "bash -s"], check=False) if False else None
script = r'''
set -u
HTML=/usr/local/app/app-warganet-staging/html
BK=/usr/local/app/app-warganet-staging/backup-audit49-20261213
cp -a "$HTML/.htaccess" "$BK/htaccess.bak" 2>/dev/null; chmod 600 "$BK/htaccess.bak" 2>/dev/null
echo "--- htaccess sebelum:"; cat "$HTML/.htaccess"
grep -q A49_WA_GATEWAY_URL "$HTML/.htaccess" || echo 'SetEnv A49_WA_GATEWAY_URL http://127.0.0.1:18098/send/message' >> "$HTML/.htaccess"
docker cp /tmp/a49-wg-stub.php warganet-staging:/tmp/a49-stub.php
docker cp /tmp/a49-wg-harness.php warganet-staging:/tmp/a49-harness.php
docker exec warganet-staging sh -c 'chmod 644 /tmp/a49-stub.php /tmp/a49-harness.php; php -l /tmp/a49-stub.php; php -l /tmp/a49-harness.php; rm -f /tmp/a49-stub-hits.log; echo success > /tmp/a49-stub-mode'
docker exec -d warganet-staging php -S 127.0.0.1:18098 /tmp/a49-stub.php
sleep 2
docker exec warganet-staging curl -s -o /dev/null -w 'stub probe %{http_code}\n' -X POST -d '{"phone":"0","message":"probe"}' http://127.0.0.1:18098/send/message
docker exec warganet-staging sh -c 'rm -f /tmp/a49-stub-hits.log'
docker exec warganet-staging php /tmp/a49-harness.php; echo "harness rc=$?"
docker exec warganet-staging sh -c 'echo hits=$(wc -l < /tmp/a49-stub-hits.log 2>/dev/null || echo 0)'
# matikan stub + pulihkan htaccess
docker exec warganet-staging sh -c 'kill $(ps aux | grep "[a]49-stub" | awk "{print \$2}") 2>/dev/null; sleep 1; curl -s -m 2 -o /dev/null -w "stub sesudah mati: %{http_code}\n" http://127.0.0.1:18098/ || echo "stub sesudah mati: koneksi ditolak"'
cp -a "$BK/htaccess.bak" "$HTML/.htaccess"
chmod 644 "$HTML/.htaccess"
stat -c 'htaccess pulih mode %a' "$HTML/.htaccess"
echo "--- htaccess sesudah pulih:"; cat "$HTML/.htaccess"
docker exec warganet-staging sh -c 'rm -f /tmp/sess_a49*'
docker exec warganet-staging rm -f /tmp/a49-stub.php /tmp/a49-harness.php /tmp/a49-stub-hits.log /tmp/a49-stub-mode /tmp/a49-wg-probe.php
'''
open("/tmp/a49-wg-run.sh", "w").write(script)
run(["scp"] + BASE + ["/tmp/a49-wg-run.sh", "root@laptopgrt2.netter.my.id:/tmp/a49-wg-run.sh"])
run(["ssh"] + BASE + ["root@laptopgrt2.netter.my.id", "bash /tmp/a49-wg-run.sh"], check=False)
