#!/usr/bin/env python3
import hashlib, pathlib
B=pathlib.Path(__file__).parent; R=B.parent
def sha(p): return hashlib.sha256(pathlib.Path(p).read_bytes()).hexdigest()
checks=[]
# P0 specs: live == patched SHA in spec
for spec, live in [("a39/spec-dev2.txt","live-dev2"),("a39/spec-wg.txt","live-wg")]:
    for line in (R/spec).read_text().splitlines():
        rel,base,patched,_,_=line.split("|")
        checks.append((f"P0 {live}/{rel}", sha(B/live/rel), patched))
# P1 manifest
p1map={"paylist_fence.php":[B/"live-dev2/bayarQR/paylist_fence.php",B/"live-wg/paylist/paylist_fence.php"],
"patched-dev2/run_bounded.php":[B/"live-dev2/bayarQR/run_bounded.php"],
"patched-wg/worker_supervisor.php":[B/"live-wg/paylist/worker_supervisor.php"],
"host/paylist-dev2-cron.sh":[B/"host-dev2/paylist-dev2-cron.sh"],
"host/paylist-wg-cron.sh":[B/"host-wg/paylist-wg-cron.sh"]}
for name in ["paylist-run-lib.sh","paylist-staging-deploy.sh","paylist-staging-fence.sh","paylist-staging-requeue.sh"]:
    p1map[f"host/{name}"]=[B/f"host-dev2/{name}",B/f"host-wg/{name}"]
for line in (R/"a39-p1/MANIFEST.tsv").read_text().splitlines():
    exp,rel=line.split()
    if rel in p1map:
        for p in p1map[rel]: checks.append((f"P1 {p.relative_to(B)}", sha(p), exp))
# audit38 unchanged files
a38={}
for line in (R/"a38-final/MANIFEST-audit38.tsv").read_text().splitlines()[1:]:
    repo,local,by,exp=line.split("\t"); a38[repo]=exp
unchanged={
"live-dev2/bayarQR/qris_match.php":"audit38/dev2/qris_match.php",
"live-dev2/bayarQR/qris_apply.php":"audit38/dev2/qris_apply.php",
"live-dev2/bayarQR/qris_rematch.php":"audit38/dev2/qris_rematch.php",
"live-dev2/bayarQR/effect_outbox.php":"audit38/dev2/effect_outbox.php",
"live-dev2/bayarQR/effect_worker.php":"audit38/dev2/effect_worker.php",
"live-dev2/bayarQR/mikrotik_requeue.php":"audit38/dev2/mikrotik_requeue.php",
"live-dev2/bayarQR/mikrotik_watchdog.php":"audit38/dev2/mikrotik_watchdog.php",
"live-dev2/bayarQR/alert_worker.php":"audit38/dev2/alert_worker.php",
"live-wg/paylist/paylist_rematch.php":"audit38/wg/paylist_rematch.php",
"live-wg/paylist/effect_outbox.php":"audit38/wg/effect_outbox.php",
"live-wg/paylist/effect_worker.php":"audit38/wg/effect_worker.php",
"live-wg/paylist/mikrotik_requeue.php":"audit38/wg/mikrotik_requeue.php",
"live-wg/paylist/mikrotik_watchdog.php":"audit38/wg/mikrotik_watchdog.php",
"live-wg/paylist/alert_worker.php":"audit38/wg/alert_worker.php",
}
for live,repo in unchanged.items(): checks.append((f"A38-unchanged {live}", sha(B/live), a38[repo]))
bad=0
for name,got,exp in checks:
    ok=got==exp; bad+=0 if ok else 1
    print(("OK " if ok else "DRIFT ")+name+" "+got)
print(f"TOTAL {len(checks)} cek, drift {bad}")
raise SystemExit(1 if bad else 0)
