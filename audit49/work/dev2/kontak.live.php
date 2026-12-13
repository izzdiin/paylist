<?php
// Helper kontak notifikasi 2 penerima (12 Des 2026, keputusan user:
// cukup 2 WA + 2 email per pelanggan).
//
// Kontak utama tetap pelanggan.no_hp / pelanggan.email — kolom itu
// identitas login/OTP member, maknanya TIDAK diubah. Penerima kedua
// di pelanggan.no_hp2 / email2, flag anti-ulangnya wa2 / email_flag2
// meniru wa / email_flag.
//
// Semua pengirim notifikasi pelanggan mengambil daftar penerima dari
// sini supaya normalisasi, validasi, dan dedupe konsisten.

if (!function_exists('kontak_normalisasi_wa')) {

// Terima 08..., +62..., 62..., 8..., dengan spasi/strip/titik;
// kembalikan bentuk kanonis 62... atau null bila tidak valid.
function kontak_normalisasi_wa($raw): ?string
{
    $d = preg_replace('/\D+/', '', (string)$raw);
    if ($d === '' || $d === null) return null;
    if ($d[0] === '0') {
        $d = '62' . substr($d, 1);
    } elseif ($d[0] === '8') {
        $d = '62' . $d;
    }
    if (!preg_match('/^62\d{8,13}$/', $d)) return null;
    return $d;
}

// Kembalikan email ter-trim bila valid, null bila kosong/invalid.
function kontak_validasi_email($raw): ?string
{
    $e = trim((string)$raw);
    if ($e === '') return null;
    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) return null;
    return $e;
}

// Daftar penerima WA dari baris pelanggan.
// Kembalikan list ['target' => nomor, 'slot' => 1|2].
// Utama dikirim apa adanya seperti perilaku lama (data lama sudah
// berformat 62); kedua hanya bila ternormalisasi valid dan beda
// dari utama (dedupe terhadap bentuk kanonis utama).
function kontak_daftar_wa(array $row): array
{
    $out = [];
    $utama = trim((string)($row['no_hp'] ?? ''));
    if ($utama !== '') {
        $out[] = ['target' => $utama, 'slot' => 1];
    }
    $kedua = kontak_normalisasi_wa($row['no_hp2'] ?? '');
    if ($kedua !== null) {
        $utamaKanonis = kontak_normalisasi_wa($utama);
        if ($utamaKanonis === null || $kedua !== $utamaKanonis) {
            $out[] = ['target' => $kedua, 'slot' => 2];
        }
    }
    return $out;
}

// Daftar penerima email dari baris pelanggan, pola sama dengan WA.
function kontak_daftar_email(array $row): array
{
    $out = [];
    $utama = trim((string)($row['email'] ?? ''));
    if ($utama !== '') {
        $out[] = ['target' => $utama, 'slot' => 1];
    }
    $kedua = kontak_validasi_email($row['email2'] ?? '');
    if ($kedua !== null && strcasecmp($kedua, $utama) !== 0) {
        $out[] = ['target' => $kedua, 'slot' => 2];
    }
    return $out;
}

// Audit42-B P1: helper legacy di luar Paylist fail-closed sama
// seperti jalur paylist. TIDAK ada fallback gateway live: endpoint
// hanya stub terisolasi dari env (kontak_wa_stub_endpoint di bawah);
// env hilang/invalid/host publik = null, pemanggil wajib melewati
// kirim WA tanpa curl. Boundary egress staging diperkuat extra_hosts
// container (gateway WA + smtp -> staging-sink) untuk pemanggil
// legacy lain yang masih hardcode host gateway.
function kontak_wa_endpoint(): ?string
{
    return kontak_wa_stub_endpoint('image');
}

// Audit41 P1 (12 Des 2026): endpoint WA jalur paylist staging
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
        || preg_match('/^127\.\d+\.\d+\.\d+$/', $host)
        || preg_match('/^10\.\d+\.\d+\.\d+$/', $host)
        || preg_match('/^192\.168\.\d+\.\d+$/', $host)
        || preg_match('/^172\.(1[6-9]|2\d|3[01])\.\d+\.\d+$/', $host);
    if (!$terisolasi) return null;
    if ($jenis === 'message') {
        $url = str_replace('/send/image', '/send/message', $url);
    } elseif ($jenis === 'image') {
        $url = str_replace('/send/message', '/send/image', $url);
    }
    return $url;
}

}
