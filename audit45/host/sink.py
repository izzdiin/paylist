#!/usr/bin/env python3
"""Sink isolasi staging audit45: tidak meneruskan apa pun.

Listener: TLS 443+465 (catat SNI saja), TCP 80 (catat+ tutup),
TCP 587 (banner SMTP palsu lalu tutup), DNS 53 UDP+TCP tertutup
(hanya nama terdaftar dijawab ke sink/internal, selain itu
NXDOMAIN). Log hanya waktu/asal/port/SNI/nama DNS — TANPA payload,
header, token, atau isi pesan.
"""
import socket, ssl, struct, threading, datetime

LOG = '/var/log/sink.log'
SINK_IP = '172.20.0.250'
# Nama legacy server-side -> sink (selaras extra_hosts compose).
LEGACY = [
    'api.fonnte.com', 'wa.netter.my.id', 'wawarga.netter.my.id',
    'smtp.zoho.com', 'tripay.co.id', 'assets.tripay.co.id',
    'api.midtrans.com', 'app.midtrans.com',
    'api.sandbox.midtrans.com', 'app.sandbox.midtrans.com',
    'www.google.com', 'web.whatsapp.com', 'bill.netterhome.net',
    'nominatim.openstreetmap.org', 'router.project-osrm.org',
]
NAMES = {n: SINK_IP for n in LEGACY}
NAMES.update({
    'staging-sink': SINK_IP,
    'deV2': '172.20.0.4',
    'dev2': '172.20.0.4',
    'deV2-db-iso': '172.20.0.5',
    'dev2-db-iso': '172.20.0.5',
    'localhost': '127.0.0.1',
})

def log(msg):
    line = '%s %s' % (datetime.datetime.now().isoformat(timespec='seconds'), msg)
    try:
        with open(LOG, 'a') as f:
            f.write(line + '\n')
    except Exception:
        pass
    print(line, flush=True)

def handle_tls(conn, addr, port):
    sni = {'name': None}
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain('/sink/cert.pem', '/sink/key.pem')
    def sni_cb(sock, server_name, _ctx):
        sni['name'] = server_name
    ctx.set_servername_callback(sni_cb)
    try:
        tls = ctx.wrap_socket(conn, server_side=True)
        log('TLS-OK port=%s dari=%s sni=%s' % (port, addr[0], sni['name']))
        tls.close()  # tanpa membaca payload
    except Exception as e:
        log('TLS-GAGAL port=%s dari=%s sni=%s (%s)' % (port, addr[0], sni['name'], type(e).__name__))
        try: conn.close()
        except Exception: pass

def handle_plain(conn, addr, port):
    log('TCP port=%s dari=%s ditutup-tanpa-terus' % (port, addr[0]))
    try:
        if port == 587:
            conn.sendall(b'220 staging-sink ESMTP\r\n')
        conn.close()
    except Exception:
        pass

def serve_tcp(port, handler):
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    s.bind(('0.0.0.0', port))
    s.listen(50)
    log('sink mendengarkan tcp/%s' % port)
    while True:
        conn, addr = s.accept()
        threading.Thread(target=handler, args=(conn, addr, port), daemon=True).start()

def dns_response(data):
    """Jawaban DNS minimal; None bila paket tak terbaca."""
    if len(data) < 12:
        return None, None, None
    tid, flags, qd = struct.unpack('>HHH', data[:6])
    if qd < 1:
        return None, None, None
    # parse qname
    pos = 12
    labels = []
    while pos < len(data):
        ln = data[pos]; pos += 1
        if ln == 0:
            break
        if ln > 63 or pos + ln > len(data):
            return None, None, None
        labels.append(data[pos:pos+ln].decode('ascii', 'replace'))
        pos += ln
    if pos + 4 > len(data):
        return None, None, None
    qtype, qclass = struct.unpack('>HH', data[pos:pos+4])
    question = data[12:pos+4]
    name = '.'.join(labels)
    ip = NAMES.get(name) or NAMES.get(name.lower())
    rd = flags & 0x0100
    if ip is None:
        rcode, answers = 3, b''  # NXDOMAIN
        ancount = 0
    elif qtype == 1:  # A
        rcode, ancount = 0, 1
        answers = b'\xc0\x0c' + struct.pack('>HHIH', 1, 1, 60, 4) + socket.inet_aton(ip)
    else:  # AAAA dll: NODATA (tanpa bypass IPv6)
        rcode, answers, ancount = 0, b'', 0
    header = struct.pack('>HHHHHH', tid, 0x8000 | rd | 0x0080 | rcode, 1, ancount, 0, 0)
    return header + question + answers, name, rcode

def serve_dns_udp():
    s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    s.bind(('0.0.0.0', 53))
    log('sink mendengarkan udp/53 (DNS tertutup)')
    while True:
        data, addr = s.recvfrom(4096)
        resp, name, rcode = dns_response(data)
        if resp is None:
            continue
        log('DNS-UDP dari=%s nama=%s rcode=%s' % (addr[0], name, rcode))
        s.sendto(resp, addr)

def handle_dns_tcp(conn, addr, port):
    try:
        hdr = conn.recv(2)
        if len(hdr) == 2:
            ln = struct.unpack('>H', hdr)[0]
            data = b''
            while len(data) < ln:
                chunk = conn.recv(ln - len(data))
                if not chunk:
                    break
                data += chunk
            resp, name, rcode = dns_response(data)
            if resp is not None:
                log('DNS-TCP dari=%s nama=%s rcode=%s' % (addr[0], name, rcode))
                conn.sendall(struct.pack('>H', len(resp)) + resp)
    except Exception:
        pass
    finally:
        try: conn.close()
        except Exception: pass

threading.Thread(target=serve_tcp, args=(443, handle_tls), daemon=True).start()
threading.Thread(target=serve_tcp, args=(465, handle_tls), daemon=True).start()
threading.Thread(target=serve_tcp, args=(80, handle_plain), daemon=True).start()
threading.Thread(target=serve_tcp, args=(587, handle_plain), daemon=True).start()
threading.Thread(target=serve_tcp, args=(53, handle_dns_tcp), daemon=True).start()
serve_dns_udp()
