#!/usr/bin/env python3
"""Mock rclone untuk iso audit96-B. Remote = direktori lokal.

Pemetaan: argumen berawalan 'mockremote:' -> $MOCK_REMOTE_ROOT/<sisa>.
Argumen lain = path lokal biasa. Perintah: mkdir, lsf, copyto, cat.

Semantik sengaja TIDAK immutable secara default: copyto menimpa tujuan
yang sudah ada (seperti rclone copyto tanpa --immutable), supaya harness
membuktikan publisher tidak bergantung pada no-overwrite remote —
perlindungan datang dari nama unik + flock + cek collision ber-rc.
MOCK_IMMUTABLE=1 membuat copyto ke tujuan ada gagal rc=5 (uji lapis kedua).

Injeksi gagal (env):
  MOCK_FAIL_LSF=1              lsf exit 3
  MOCK_FAIL_MKDIR=1            mkdir exit 3
  MOCK_FAIL_COPYTO_MATCH=s     copyto yang tujuan/src mengandung s exit 4
  MOCK_FAIL_COPYTO_SUFFIX=s    copyto yang tujuannya berakhiran s exit 4
  MOCK_FAIL_READBACK_SUFFIX=s  copyto dari remote (src mockremote:) yang
                               src-nya berakhiran s exit 4 — kegagalan
                               unduh-balik/readback, upload tetap sukses
  MOCK_CORRUPT_SUFFIX=s        sesudah copyto sukses KE remote yang
                               tujuannya berakhiran s, balik 1 byte di
                               berkas remote (korupsi sisi remote)
  MOCK_CORRUPT_READBACK_SUFFIX=s
                               sesudah copyto sukses DARI remote yang
                               src-nya berakhiran s, balik 1 byte di
                               salinan lokal hasil unduh (remote utuh,
                               readback tidak cocok)
  MOCK_SLEEP_COPYTO=detik      tidur di tiap copyto (uji serialisasi flock
                               dan snapshot input immutable)
Log urutan: $MOCK_LOG, satu baris per perintah remote.
Tidak ada perintah delete: publisher tidak boleh menghapus remote.
"""
import os, shutil, sys, time

ROOT = os.environ.get("MOCK_REMOTE_ROOT", "")
LOG = os.environ.get("MOCK_LOG", "")

def resolve(p):
    if p.startswith("mockremote:"):
        return os.path.join(ROOT, p[len("mockremote:"):].lstrip("/"))
    return p

def log(line):
    if LOG:
        with open(LOG, "a") as f:
            f.write(line + "\n")

def flip_first_byte(path):
    with open(path, "r+b") as f:
        b = f.read(1)
        f.seek(0)
        f.write(bytes([b[0] ^ 0xFF]) if b else b"X")

def main(argv):
    if len(argv) < 2:
        print("mock-rclone: perintah kurang", file=sys.stderr); return 2
    cmd = argv[1]
    if cmd == "mkdir":
        dst = resolve(argv[2]); log(f"mkdir {argv[2]}")
        if os.environ.get("MOCK_FAIL_MKDIR") == "1":
            print("mock mkdir gagal (injeksi)", file=sys.stderr); return 3
        os.makedirs(dst, exist_ok=True); return 0
    if cmd == "lsf":
        dst = resolve(argv[2]); log(f"lsf {argv[2]}")
        if os.environ.get("MOCK_FAIL_LSF") == "1":
            print("mock lsf gagal (injeksi): backend error", file=sys.stderr)
            return 3
        if not os.path.isdir(dst):
            print("mock lsf: direktori tidak ada", file=sys.stderr); return 1
        for n in sorted(os.listdir(dst)):
            print(n)
        return 0
    if cmd == "copyto":
        src, dst = resolve(argv[2]), resolve(argv[3])
        log(f"copyto {argv[2]} -> {argv[3]}")
        sl = os.environ.get("MOCK_SLEEP_COPYTO", "")
        if sl:
            time.sleep(float(sl))
        m = os.environ.get("MOCK_FAIL_COPYTO_MATCH", "")
        ms = os.environ.get("MOCK_FAIL_COPYTO_SUFFIX", "")
        if (m and (m in argv[2] or m in argv[3])) or (ms and argv[3].endswith(ms)):
            print(f"mock copyto gagal (injeksi match={m})", file=sys.stderr)
            return 4
        rb = os.environ.get("MOCK_FAIL_READBACK_SUFFIX", "")
        if rb and argv[2].startswith("mockremote:") and argv[2].endswith(rb):
            print("mock readback gagal (injeksi)", file=sys.stderr)
            return 4
        if not os.path.isfile(src):
            print("mock copyto: src tidak ada", file=sys.stderr); return 1
        if os.path.exists(dst) and os.environ.get("MOCK_IMMUTABLE") == "1":
            print("mock copyto: tujuan ada, immutable", file=sys.stderr)
            return 5
        os.makedirs(os.path.dirname(dst) or ".", exist_ok=True)
        shutil.copyfile(src, dst)
        cm = os.environ.get("MOCK_CORRUPT_SUFFIX", "")
        if cm and argv[3].endswith(cm) and argv[3].startswith("mockremote:"):
            flip_first_byte(dst)
            log(f"corrupt-remote {argv[3]}")
        cr = os.environ.get("MOCK_CORRUPT_READBACK_SUFFIX", "")
        if cr and argv[2].startswith("mockremote:") and argv[2].endswith(cr):
            flip_first_byte(dst)
            log(f"corrupt-readback {argv[2]} -> {argv[3]}")
        return 0
    if cmd == "cat":
        src = resolve(argv[2]); log(f"cat {argv[2]}")
        if not os.path.isfile(src):
            print("mock cat: tidak ada", file=sys.stderr); return 1
        with open(src, "rb") as f:
            sys.stdout.buffer.write(f.read())
        return 0
    print(f"mock-rclone: perintah tak dikenal {cmd}", file=sys.stderr)
    return 2

if __name__ == "__main__":
    sys.exit(main(sys.argv))
