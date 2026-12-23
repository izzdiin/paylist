#!/usr/bin/env python3
"""Audit110-A: proxy TCP penghitung attempt di pin kandidat
172.20.0.1:3307. Target dibaca dari berkas per koneksi agar
mini-DB varian cert/identitas bisa diuji tanpa menyentuh DB
utama; default target DB deV2 iso 172.20.0.12:3306.
Setiap koneksi masuk = 1 baris attempt (nol retry di proxy).
"""
import socket
import sys
import threading

count_path, target_path = sys.argv[1], sys.argv[2]
srv = socket.socket()
srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
srv.bind(("172.20.0.1", 3307))
srv.listen(32)
print("proxy listening 172.20.0.1:3307", flush=True)


def pump(a, b):
    try:
        while True:
            d = a.recv(65536)
            if not d:
                break
            b.sendall(d)
    except OSError:
        pass
    finally:
        try:
            b.shutdown(socket.SHUT_WR)
        except OSError:
            pass


def handle(c):
    with open(count_path, "a") as fh:
        fh.write("attempt\n")
    try:
        raw = open(target_path).read().strip()
        host, port = raw.rsplit(":", 1)
        up = socket.create_connection((host, int(port)), timeout=5)
    except (OSError, ValueError):
        c.close()
        return
    threading.Thread(target=pump, args=(c, up), daemon=True).start()
    threading.Thread(target=pump, args=(up, c), daemon=True).start()


while True:
    c, _ = srv.accept()
    threading.Thread(target=handle, args=(c,), daemon=True).start()
