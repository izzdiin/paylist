#!/usr/bin/env python3
"""Audit117 leg A — harness disposable guard composed audit116.

Menyalin kandidat beku audit116 + manifest ke direktori tmp per
kasus; kandidat beku tidak pernah diubah. Tanpa mutasi
produksi/staging, tanpa publish/posting.

Kasus:
  1 utuh                -> verify exit 0
  2 missing file        -> verify exit nonzero
  3 extra file          -> verify exit nonzero
  4 drift 1 byte        -> verify exit nonzero
  5 manifest tamper     -> verify exit nonzero (digest pin)
  6 parser input absent -> assemble-guarded exit nonzero,
                           sentinel OUT utuh, manifest tidak terbit
  7 parser hash salah   -> assemble-guarded exit nonzero,
                           sentinel OUT utuh, manifest tidak terbit
  8 subset 28 berkas    -> verify exit nonzero (baseline provision
                           28 bukan pengganti exact 71)
  9 parser kandidat drift -> verify exit nonzero (pin parser)

Full re-assembly assemble-guarded NOT RUN: base/ audit116 tidak
dipublish (hanya kandidat+manifest), jadi jalur rakit penuh tidak
bisa dibuktikan di sini; yang dibuktikan = preflight fail-closed
sebelum mutasi + guard atas kandidat beku.

Log ditulis ke harness.log di samping berkas ini. Exit 0 hanya
bila semua kasus sesuai harapan.
"""
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

sys.dont_write_bytecode = True

HERE = Path(__file__).resolve().parent
MVP = HERE.parent.parent
FROZEN_CANDIDATE = MVP / "audit116-publish/audit116/candidate"
FROZEN_MANIFEST = (MVP / "audit116-publish/audit116/b-composed"
                   / "composed-manifest.txt")
VERIFY = HERE / "verify-composed.py"
ASSEMBLE = HERE / "assemble-guarded.py"
LOG = HERE / "harness.log"

results = []


def record(name, ok, detail):
    results.append((name, ok, detail))
    print(f"{'PASS' if ok else 'FAIL'} {name}: {detail}")


def run_verify(candidate, manifest):
    proc = subprocess.run(
        [sys.executable, str(VERIFY), str(candidate), str(manifest)],
        capture_output=True, text=True)
    return proc.returncode, (proc.stdout + proc.stderr).strip()


def fresh_copy(tmp, name):
    case = Path(tmp) / name
    candidate = case / "candidate"
    shutil.copytree(FROZEN_CANDIDATE, candidate)
    manifest = case / "composed-manifest.txt"
    shutil.copyfile(FROZEN_MANIFEST, manifest)
    return candidate, manifest


def run_assemble(tmp, name, parser_dir):
    case = Path(tmp) / name
    out = case / "out"
    out.mkdir(parents=True)
    sentinel = out / "sentinel.txt"
    sentinel.write_text("jangan diubah\n")
    manifest = case / "composed-manifest.txt"
    env = dict(os.environ)
    env["AUDIT117_PARSER_DIR"] = str(parser_dir)
    env["AUDIT117_OUT_DIR"] = str(out)
    env["AUDIT117_MANIFEST_PATH"] = str(manifest)
    proc = subprocess.run([sys.executable, str(ASSEMBLE)],
                          capture_output=True, text=True, env=env)
    untouched = (sentinel.is_file()
                 and sentinel.read_text() == "jangan diubah\n"
                 and sorted(p.name for p in out.iterdir())
                 == ["sentinel.txt"])
    return proc.returncode, untouched, manifest.exists(), (
        proc.stdout + proc.stderr).strip()


def main():
    if not FROZEN_CANDIDATE.is_dir() or not FROZEN_MANIFEST.is_file():
        print(f"FAIL kandidat beku/manifest tidak ditemukan: "
              f"{FROZEN_CANDIDATE} {FROZEN_MANIFEST}")
        return 1
    with tempfile.TemporaryDirectory(prefix="audit117-a-guard-") as tmp:
        # 1 utuh
        cand, man = fresh_copy(tmp, "utuh")
        rc, out = run_verify(cand, man)
        record("1-utuh", rc == 0, f"exit={rc} {out.splitlines()[-1:]}")

        # 2 missing
        cand, man = fresh_copy(tmp, "missing")
        (cand / "source/paylist/catat.php").unlink()
        rc, out = run_verify(cand, man)
        record("2-missing-file", rc != 0 and "missing" in out,
               f"exit={rc}")

        # 3 extra
        cand, man = fresh_copy(tmp, "extra")
        (cand / "source/paylist/extra-liar.php").write_text("<?php\n")
        rc, out = run_verify(cand, man)
        record("3-extra-file", rc != 0 and "extra" in out, f"exit={rc}")

        # 4 drift 1 byte
        cand, man = fresh_copy(tmp, "drift")
        target = cand / "source/paylist/catat.php"
        data = bytearray(target.read_bytes())
        data[0] ^= 0x01
        target.write_bytes(bytes(data))
        rc, out = run_verify(cand, man)
        record("4-drift-1-byte", rc != 0 and "drift" in out, f"exit={rc}")

        # 5 manifest tamper (satu karakter hash dibalik)
        cand, man = fresh_copy(tmp, "tamper")
        text = man.read_text()
        man.write_text(("0" if text[0] != "0" else "1") + text[1:])
        rc, out = run_verify(cand, man)
        record("5-manifest-tamper",
               rc != 0 and "manifest digest" in out, f"exit={rc}")

        # 6 parser input absent (direktori parser kosong)
        empty_parser = Path(tmp) / "parser-kosong"
        empty_parser.mkdir()
        rc, untouched, man_exists, out = run_assemble(
            tmp, "parser-absent", empty_parser)
        record("6-parser-input-absent",
               rc != 0 and untouched and not man_exists
               and "absen" in out,
               f"exit={rc} sentinel_utuh={untouched} "
               f"manifest_terbit={man_exists}")

        # 7 parser hash salah (satu benar dari kandidat beku,
        #   satu diubah 1 byte)
        wrong = Path(tmp) / "parser-salah"
        (wrong / "final/paylist").mkdir(parents=True)
        (wrong / "final/bayarQR").mkdir(parents=True)
        shutil.copyfile(
            FROZEN_CANDIDATE / "source/paylist/paylist_match.php",
            wrong / "final/paylist/paylist_match.php")
        qris = bytearray(
            (FROZEN_CANDIDATE / "source/bayarQR/qris_match.php")
            .read_bytes())
        qris[0] ^= 0x01
        (wrong / "final/bayarQR/qris_match.php").write_bytes(bytes(qris))
        rc, untouched, man_exists, out = run_assemble(
            tmp, "parser-salah-hash", wrong)
        record("7-parser-hash-salah",
               rc != 0 and untouched and not man_exists
               and "hash salah" in out,
               f"exit={rc} sentinel_utuh={untouched} "
               f"manifest_terbit={man_exists}")

        # 8 subset 28 berkas (simulasi baseline provision sebagai
        #   pengganti: hanya 28 berkas pertama manifest dipertahankan)
        cand, man = fresh_copy(tmp, "subset28")
        rels = [line.split("  ./", 1)[1]
                for line in man.read_text().splitlines()]
        for rel in rels[28:]:
            (cand / rel).unlink()
        rc, out = run_verify(cand, man)
        record("8-subset-28-bukan-71", rc != 0, f"exit={rc}")

        # 9 parser kandidat drift
        cand, man = fresh_copy(tmp, "parser-drift")
        target = cand / "source/bayarQR/qris_match.php"
        data = bytearray(target.read_bytes())
        data[0] ^= 0x01
        target.write_bytes(bytes(data))
        rc, out = run_verify(cand, man)
        record("9-parser-kandidat-drift",
               rc != 0 and "parser drift" in out, f"exit={rc}")

    passed = sum(1 for _, ok, _ in results if ok)
    summary = (f"harness audit117-a-guard: {passed}/{len(results)} PASS, "
               f"{len(results) - passed} FAIL; full re-assembly NOT RUN "
               "(base audit116 tidak dipublish)")
    print(summary)
    LOG.write_text(
        "\n".join(f"{'PASS' if ok else 'FAIL'} {name}: {detail}"
                  for name, ok, detail in results)
        + f"\n{summary}\n")
    return 0 if passed == len(results) else 1


if __name__ == "__main__":
    raise SystemExit(main())
