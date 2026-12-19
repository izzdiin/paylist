#!/usr/bin/env python3
import pathlib, sys
W = pathlib.Path(__file__).parent
def sub(path, old, new, n=1):
    s = path.read_text(); c = s.count(old)
    if c != n: sys.exit(f"GAGAL {path} count={c} harap={n}: {old[:90]!r}")
    path.write_text(s.replace(old, new)); print(f"OK {path.name}")

kt = W / "dev2/kontak.a49.php"
sub(kt, """// Audit41 P1 (12 Des 2026): endpoint WA jalur paylist staging
// fail-closed ke stub terisolasi. Env PAYLIST_WA_STUB_URL (atau
// NOTIF2_WA_URL lama harness) wajib terisi URL valid berhost
// terisolasi (loopback / RFC1918 / hostname sink internal).
// Env hilang, invalid, atau menunjuk host publik/gateway live =
// null, pemanggil WAJIB gagal tanpa curl — tidak ada fallback
// diam-diam ke gateway live dari staging. $jenis: 'image'|'message'
// menyesuaikan sufiks /send/image <-> /send/message bila ada.
function kontak_wa_stub_endpoint(string $jenis = 'image'): ?string
{
    $env = getenv('PAYLIST_WA_STUB_URL');
    if (!is_string($env) || trim($env) === '') $env = getenv('NOTIF2_WA_URL');
    if (!is_string($env) || trim($env) === '') return null;
    $url = trim($env);
    $parts = parse_url($url);
    if ($parts === false || empty($parts['host'])
        || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) {
        return null;
    }
    $host = strtolower((string)$parts['host']);
    $terisolasi = $host === 'localhost' || $host === 'staging-sink'
        || str_ends_with($host, '.local') || str_ends_with($host, '.internal')
        || preg_match('/^127\\.\\d+\\.\\d+\\.\\d+$/', $host)
        || preg_match('/^10\\.\\d+\\.\\d+\\.\\d+$/', $host)
        || preg_match('/^192\\.168\\.\\d+\\.\\d+$/', $host)
        || preg_match('/^172\\.(1[6-9]|2\\d|3[01])\\.\\d+\\.\\d+$/', $host);
    if (!$terisolasi) return null;
    if ($jenis === 'message') {
        $url = str_replace('/send/image', '/send/message', $url);
    } elseif ($jenis === 'image') {
        $url = str_replace('/send/message', '/send/image', $url);
    }
    return $url;
}""",
"""// Audit41 P1 + Audit49: endpoint WA jalur paylist staging
// fail-closed ke stub tetap terisolasi. Loopback/RFC1918 saja
// bukan identitas: env PAYLIST_WA_STUB_URL (atau NOTIF2_WA_URL
// lama harness) wajib PERSIS salah satu URL stub tetap staging
// http://127.0.0.1:18099/send/image atau .../send/message.
// Env hilang/invalid/port lain/host lain/gateway live = null,
// pemanggil WAJIB gagal tanpa curl — tidak ada fallback diam-diam
// ke gateway live dari staging. $jenis: 'image'|'message'
// menyesuaikan sufiks /send/image <-> /send/message.
// Identitas listener dibuktikan terpisah oleh
// kontak_wa_stub_identity_ok() tepat sebelum POST payload:
// listener lokal yang salah / stub hilang = payload tidak dikirim.
function kontak_wa_stub_endpoint(string $jenis = 'image'): ?string
{
    $env = getenv('PAYLIST_WA_STUB_URL');
    if (!is_string($env) || trim($env) === '') $env = getenv('NOTIF2_WA_URL');
    if (!is_string($env) || trim($env) === '') return null;
    $url = trim($env);
    if ($url !== 'http://127.0.0.1:18099/send/image'
        && $url !== 'http://127.0.0.1:18099/send/message') {
        return null;
    }
    if ($jenis === 'message') {
        $url = str_replace('/send/image', '/send/message', $url);
    } elseif ($jenis === 'image') {
        $url = str_replace('/send/message', '/send/image', $url);
    }
    return $url;
}

// Audit49: bukti identitas listener stub tetap. GET /identity
// wajib menjawab penanda persis; selain itu (listener salah,
// stub hilang, timeout) false dan pemanggil wajib TIDAK
// mengirim payload WA. Probe ini tidak membawa data WA.
function kontak_wa_stub_identity_ok(): bool
{
    $c = curl_init('http://127.0.0.1:18099/identity');
    if ($c === false) return false;
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3]);
    $body = curl_exec($c);
    return is_string($body) && trim($body) === 'PAYLIST-WA-STUB-IDENTITY-v1';
}""")

eo = W / "dev2/effect_outbox.a49.php"
sub(eo, """    if ($waUrl === null) {
        return [false, null, 'gateway WA stub tidak dikonfigurasi/invalid (fail-closed staging, tanpa kirim live)'];
    }""",
"""    if ($waUrl === null) {
        return [false, null, 'gateway WA stub tidak dikonfigurasi/invalid (fail-closed staging, tanpa kirim live)'];
    }
    // Audit49: identitas listener stub tetap wajib terbukti tepat
    // sebelum POST; listener salah/hilang = payload tidak dikirim.
    if (!function_exists('kontak_wa_stub_identity_ok') || !kontak_wa_stub_identity_ok()) {
        return [false, null, 'identitas stub WA tidak terbukti di 127.0.0.1:18099/identity (listener salah/hilang) — payload tidak dikirim, fail-closed'];
    }""")

qm = W / "dev2/qris_match.a49.php"
sub(qm, """    if ($waUrl === null) {
        return [null, 'gateway WA stub tidak dikonfigurasi/invalid (fail-closed staging, tanpa kirim live)'];
    }""",
"""    if ($waUrl === null) {
        return [null, 'gateway WA stub tidak dikonfigurasi/invalid (fail-closed staging, tanpa kirim live)'];
    }
    // Audit49: jalur alert diverifikasi terpisah dari effect —
    // identitas listener stub tetap wajib terbukti tepat sebelum
    // POST alert; listener salah/hilang = payload alert tidak
    // dikirim, baris tetap pending/failed terbatas.
    if (!function_exists('kontak_wa_stub_identity_ok') || !kontak_wa_stub_identity_ok()) {
        return [null, 'identitas stub WA tidak terbukti di 127.0.0.1:18099/identity (listener salah/hilang) — payload alert tidak dikirim, fail-closed'];
    }""")
print("SELESAI")
