#!/usr/bin/env python3
# Verifikasi source live Audit40: berkas berubah = SHA audit40/fix1020
# yang tercatat di bukti; berkas lain = manifest audit39 (drift 0).
import hashlib, pathlib
B = pathlib.Path(__file__).parent; R = B.parent
def sha(p): return hashlib.sha256(pathlib.Path(p).read_bytes()).hexdigest()
a39 = {}
for line in (R / "a39-final/publish/audit39/MANIFEST.tsv").read_text().splitlines()[1:]:
    repo, local, by, exp = line.split("\t"); a39[repo] = exp
expected_changed = {
    # deV2 poin 2/4
    "live-dev2/finance/in.php": "33e1ffb05f2600bee593c0a1c044f86e213159adc15ffa190d6b2d928cac6480",
    "live-dev2/bayarQR/qris_match.php": "8e432b36c2b56293fc08212b7ff69555839d35fe476aef6e8983b29c23d27248",
    # warganet poin 1/2/4 + fix1020
    "live-wg/finance/manual_in.php": "badc6376b1132ff6a02dbbd746368afabd005a1af775dcb82fc6b4f53d610dbc",
    "live-wg/finance/history_proforma.php": "893504c05fd35e759ade11535ccc59babee9d61c691b096f02c323a4fcfdde37",
    "live-wg/paylist/paylist_match.php": "8464f33c0faa55f7b1686418ac80ec97395f337586ff06b61ad7c465ad3f276d",
    "live-wg/paylist/paylist_apply.php": "50670caa28a9f2520d0882d3a992a79849f0d2b3726ffe2de5732aed035f11a9",
    "live-wg/paylist/effect_outbox.php": "685f1400d52f07a6c0176e6c5a41406720daa5b9fe7d08abe7d21d504d80aa9e",
}
checks = []
for live in sorted((B / "live-dev2").rglob("*")) + sorted((B / "live-wg").rglob("*")):
    if not live.is_file(): continue
    rel = str(live.relative_to(B))
    if rel in expected_changed:
        checks.append((f"A40 {rel}", sha(live), expected_changed[rel]))
    else:
        billing, rest = rel.split("/", 1)
        repo = f"audit39/{'dev2' if billing == 'live-dev2' else 'wg'}/{rest}"
        checks.append((f"A39-unchanged {rel}", sha(live), a39[repo]))
for name in ["paylist-run-lib.sh", "paylist-staging-deploy.sh",
             "paylist-staging-fence.sh", "paylist-staging-requeue.sh"]:
    for host in ["host-dev2", "host-wg"]:
        checks.append((f"host {host}/{name}", sha(B / host / name),
                       a39[f"audit39/host/{name}"]))
checks.append(("host host-dev2/paylist-dev2-cron.sh",
               sha(B / "host-dev2/paylist-dev2-cron.sh"),
               a39["audit39/host/paylist-dev2-cron.sh"]))
checks.append(("host host-wg/paylist-wg-cron.sh",
               sha(B / "host-wg/paylist-wg-cron.sh"),
               a39["audit39/host/paylist-wg-cron.sh"]))
bad = 0
for name, got, exp in checks:
    ok = got == exp; bad += 0 if ok else 1
    print(("OK " if ok else "DRIFT ") + name + " " + got)
print(f"TOTAL {len(checks)} cek, drift {bad}")
raise SystemExit(1 if bad else 0)
