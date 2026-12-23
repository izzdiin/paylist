#!/usr/bin/env python3
"""Audit117 leg A — deployment guard kandidat composed audit116.

Menjawab re-audit audit116 review-7980873771 poin 2: assemble.py
audit116 diam-diam melewati overlay parser bila input parser absen,
sehingga kandidat tanpa parser exact-package bisa terakit dan
manifest final tetap terbit. Guard ini fail-closed dan mandiri:
wajib dijalankan (dan lulus) SEBELUM mutasi apa pun (deploy/apply).

Pin beku (dari audit116-publish/audit116/b-composed/
composed-manifest.txt, diambil persis):
  - digest manifest composed : be0ad5f2... (SHA-256 atas byte
    berkas manifest itu sendiri)
  - jumlah berkas kandidat   : tepat 71 (exact set)
  - parser paylist_match.php : 61e93009...
  - parser qris_match.php    : f3a5239d...

Catatan: manifest baseline 28 entri di dalam provision-final.py
BUKAN pengganti manifest composed 71 berkas ini. Baseline 28 hanya
mengikat subset kandidat audit106; guard ini mengikat seluruh 71
berkas kandidat deployment (source+sql+config+provision). Subset
28 berkas akan ditolak (count/set tidak cocok).

Pemakaian:
  verify-composed.py <candidate_dir> <manifest_path>

Exit 0 hanya bila semua cocok persis. Exit nonzero (1) bila ada
drift/missing/extra/tamper manifest/parser tidak cocok, exit 2
bila argumen salah. Tidak menulis/mengubah apa pun (read-only).
"""
import hashlib
import re
import sys
from pathlib import Path

sys.dont_write_bytecode = True

EXPECTED_MANIFEST_SHA256 = (
    "be0ad5f2faea23bd0ca22641b4646f1a24ad20cf69df73b1d95e26c9bdc05843"
)
EXPECTED_FILE_COUNT = 71
EXPECTED_PARSER_SHA256 = {
    "source/paylist/paylist_match.php":
        "61e93009eaaf6f3803c987437e0646bf364f0d2e236e30c1871501737a2d83d4",
    "source/bayarQR/qris_match.php":
        "f3a5239d91c420a92815b0de0bf6c81f7a36720daecab94036216db79880fd58",
}
LINE_RE = re.compile(r"^([0-9a-f]{64})  \./(.+)$")


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def main(argv) -> int:
    if len(argv) != 3:
        print("usage: verify-composed.py <candidate_dir> <manifest_path>",
              file=sys.stderr)
        return 2
    candidate = Path(argv[1])
    manifest_path = Path(argv[2])
    errors = []

    if not candidate.is_dir() or candidate.is_symlink():
        print(f"FAIL candidate_dir bukan direktori nyata: {candidate}")
        return 1
    if not manifest_path.is_file() or manifest_path.is_symlink():
        print(f"FAIL manifest bukan berkas nyata: {manifest_path}")
        return 1

    # 1. Tamper manifest: digest byte manifest wajib sama pin,
    #    dicek sebelum isi manifest dipercaya.
    manifest_bytes = manifest_path.read_bytes()
    digest = sha256_bytes(manifest_bytes)
    if digest != EXPECTED_MANIFEST_SHA256:
        errors.append(
            f"manifest digest drift/tamper: {digest} "
            f"!= pin {EXPECTED_MANIFEST_SHA256}")

    # 2. Parse manifest ketat: format, tanpa duplikat, terurut.
    entries = {}
    order = []
    try:
        text = manifest_bytes.decode("utf-8")
    except UnicodeDecodeError as exc:
        print(f"FAIL manifest bukan UTF-8: {exc}")
        return 1
    for lineno, line in enumerate(text.splitlines(), 1):
        m = LINE_RE.match(line)
        if not m:
            errors.append(f"manifest baris {lineno} format salah: {line!r}")
            continue
        rel = m.group(2)
        if rel in entries:
            errors.append(f"manifest duplikat: {rel}")
        if rel.startswith("/") or ".." in Path(rel).parts:
            errors.append(f"manifest path tidak aman: {rel}")
        entries[rel] = m.group(1)
        order.append(rel)
    if order != sorted(order):
        errors.append("manifest tidak terurut")
    if len(entries) != EXPECTED_FILE_COUNT:
        errors.append(
            f"manifest count {len(entries)} != pin {EXPECTED_FILE_COUNT} "
            "(baseline provision 28 bukan pengganti 71)")

    # 3. Pin parser di dalam manifest wajib persis.
    for rel, pin in EXPECTED_PARSER_SHA256.items():
        if entries.get(rel) != pin:
            errors.append(
                f"parser pin manifest {rel}: {entries.get(rel)} != {pin}")

    # 4. Exact set berkas aktual vs manifest: missing/extra ditolak.
    #    Symlink dan berkas non-reguler ditolak (fail-closed),
    #    termasuk __pycache__/*.pyc sebagai extra.
    actual = {}
    for path in sorted(candidate.rglob("*")):
        rel = path.relative_to(candidate).as_posix()
        if path.is_symlink():
            errors.append(f"symlink ditolak: {rel}")
        elif path.is_file():
            actual[rel] = path
        elif not path.is_dir():
            errors.append(f"bukan berkas/direktori reguler: {rel}")
    for rel in sorted(set(entries) - set(actual)):
        errors.append(f"missing: {rel}")
    for rel in sorted(set(actual) - set(entries)):
        errors.append(f"extra: {rel}")
    # Direktori kosong liar juga extra (exact set direktori turunan).
    expected_dirs = {str(Path(r).parent) for r in entries}
    expected_dirs |= {str(p) for r in entries
                      for p in Path(r).parents if str(p) != "."}
    for path in sorted(candidate.rglob("*")):
        if path.is_dir() and not path.is_symlink():
            rel = path.relative_to(candidate).as_posix()
            if rel not in expected_dirs:
                errors.append(f"extra dir: {rel}")
    if len(actual) != EXPECTED_FILE_COUNT:
        errors.append(
            f"candidate count {len(actual)} != pin {EXPECTED_FILE_COUNT}")

    # 5. Hash tiap berkas vs manifest (drift 1 byte pun ditolak),
    #    parser dicek juga terhadap pin langsung.
    for rel in sorted(set(entries) & set(actual)):
        got = sha256_file(actual[rel])
        if got != entries[rel]:
            errors.append(f"drift: {rel} {got} != manifest {entries[rel]}")
        pin = EXPECTED_PARSER_SHA256.get(rel)
        if pin is not None and got != pin:
            errors.append(f"parser drift: {rel} {got} != pin {pin}")

    if errors:
        for err in errors:
            print(f"FAIL {err}")
        print(f"FAIL verify-composed: {len(errors)} masalah, "
              f"candidate={candidate} manifest={manifest_path}")
        return 1
    print(f"PASS verify-composed: {EXPECTED_FILE_COUNT}/{EXPECTED_FILE_COUNT} "
          f"berkas exact, manifest digest {digest}, "
          f"parser paylist_match+qris_match cocok pin")
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv))
