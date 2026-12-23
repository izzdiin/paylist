#!/usr/bin/env python3
"""Audit93 gabungan rerun final: bangun artefak terpin.

Overlay final = checkpoint merged-final audit93 (authority
kedua tree identik b0db9ba2 (amendemen key 0640 grup
 authority dari 1a97fd06, takeover backup run2 BLOCK):
 checkpoint CAS setiap append
termasuk receipt_check + scan snapshot RO + dedupe
audit85-handoff ikut scan, perbaikan D2) + WG paylist_apply
23e5c561 (UNKNOWN tri-state). Sink CAS checkpoint_sink.py
cd530dd7 disalin dari checkpoint/. Harness/runner/gen-config
dipertahankan di tree ini (turunan takeover audit92 + seksi
W/D + provisi sink/genesis-recover rerun); build ini tidak
menimpanya. Staging iso saja, release OFF di luar iso,
produksi tidak disentuh.
"""
import hashlib, os, shutil, sys

HERE = os.path.dirname(os.path.abspath(__file__))
CKPT = os.path.normpath(os.path.join(HERE, "..", "checkpoint"))
A92 = os.path.normpath(os.path.join(HERE, "..", "..", "audit92-work"))
FINAL = os.path.join(HERE, "final")
AUTH = "b0db9ba29b06175c8cf7e8cc41fdb9984cf624f04f5c0f5993d317c149f7d9a6"


def sha(p):
    return hashlib.sha256(open(p, "rb").read()).hexdigest()


def must(cond, msg):
    if not cond:
        print("GAGAL", msg)
        sys.exit(2)


if os.path.isdir(FINAL):
    shutil.rmtree(FINAL)
shutil.copytree(os.path.join(CKPT, "merged-final"), FINAL)
shutil.copy(os.path.join(A92, "wg", "final", "paylist", "paylist_apply.php"),
            os.path.join(FINAL, "paylist", "paylist_apply.php"))
shutil.copy(os.path.join(CKPT, "checkpoint_sink.py"),
            os.path.join(HERE, "checkpoint_sink.py"))
must(sha(os.path.join(FINAL, "paylist", "paylist_apply.php"))
     == "23e5c56154c9fbe446866258fda7fedc0d35923bc21839e7e25d856fb8425076",
     "hash WG paylist_apply")
for tree in ("paylist", "bayarQR"):
    must(sha(os.path.join(FINAL, tree, "release_authority.php")) == AUTH,
         "hash authority checkpoint identik " + tree)
must(sha(os.path.join(HERE, "checkpoint_sink.py"))
     == "cd530dd796654eb3cb2853f701301f7c405f850e4e2b4663edfc12201bd827c4",
     "hash sink CAS")
auth = open(os.path.join(FINAL, "paylist", "release_authority.php")).read()
must("Audit93 checkpoint integrasi" in auth, "checkpoint terintegrasi")
must("audit85-handoff" in auth, "dedupe audit85-handoff ikut scan (D2)")
must("START TRANSACTION WITH CONSISTENT SNAPSHOT" in auth,
     "scan snapshot RO ada")
for f in ("gabungan-harness.php", "gabungan-run.sh",
          "gabungan-gen-config.py"):
    must(os.path.isfile(os.path.join(HERE, f)), "berkas tree " + f)
runner = open(os.path.join(HERE, "gabungan-run.sh")).read()
must("checkpoint_sink.py" in runner and "checkpoint-recover" in runner,
     "runner memprovisi sink CAS + genesis recover")
gen = open(os.path.join(HERE, "gabungan-gen-config.py")).read()
must('"checkpoint"' in gen and "172.30.0.1:18793" in gen,
     "gen-config memuat config checkpoint sink iso")

lines = []
for root, _dirs, files in os.walk(FINAL):
    for f in sorted(files):
        p = os.path.join(root, f)
        lines.append("%s  %s" % (sha(p), os.path.relpath(p, HERE)))
for f in ("gabungan-harness.php", "gabungan-run.sh",
          "gabungan-gen-config.py", "build-gabungan.py",
          "checkpoint_sink.py"):
    lines.append("%s  %s" % (sha(os.path.join(HERE, f)), f))
open(os.path.join(HERE, "gabungan-manifest.txt"), "w").write(
    "\n".join(lines) + "\n")
print("\n".join(lines))
print("BUILD OK authority checkpoint identik sha256=", AUTH)
