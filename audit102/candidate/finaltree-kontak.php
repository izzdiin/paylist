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

// Audit68 merge drift: endpoint gateway WA eksplisit dari env,
// fail-closed, tanpa fallback diam-diam. Nilai yang diterima HANYA:
//  - stub terisolasi persis http://127.0.0.1:18099/send/image|message
//    (PAYLIST_WA_STUB_URL / NOTIF2_WA_URL lama harness, atau
//    PAYLIST_WA_GATEWAY_URL), identitas listener wajib terbukti; atau
//  - gateway live persis https://wa.netter.my.id/send/image|message
//    HANYA lewat PAYLIST_WA_GATEWAY_URL (konfigurasi produksi).
// Env hilang/invalid/host lain = null, pemanggil wajib melewati
// kirim WA tanpa curl. Nama fungsi kontak_wa_stub_endpoint
// dipertahankan karena pemanggil kandidat (effect_outbox,
// qris_match alert) memakainya; semantiknya kini resolver gateway
// eksplisit di atas, bukan stub saja.
function kontak_wa_gateway_endpoint(string $jenis = 'image'): ?string
{
    $stub = ['http://127.0.0.1:18099/send/image', 'http://127.0.0.1:18099/send/message'];
    $live = ['https://wa.netter.my.id/send/image', 'https://wa.netter.my.id/send/message'];
    $url = null;
    $gw = getenv('PAYLIST_WA_GATEWAY_URL');
    if (is_string($gw) && trim($gw) !== '') {
        $gw = trim($gw);
        if (in_array($gw, $stub, true) || in_array($gw, $live, true)) $url = $gw;
        else return null; // env terisi tapi tidak dikenal: fail-closed
    } else {
        foreach (['PAYLIST_WA_STUB_URL', 'NOTIF2_WA_URL'] as $k) {
            $v = getenv($k);
            if (is_string($v) && trim($v) !== '') {
                $v = trim($v);
                if (!in_array($v, $stub, true)) return null;
                $url = $v;
                break;
            }
        }
    }
    if ($url === null) return null;
    if ($jenis === 'message') {
        $url = str_replace('/send/image', '/send/message', $url);
    } elseif ($jenis === 'image') {
        $url = str_replace('/send/message', '/send/image', $url);
    } else {
        return null;
    }
    return $url;
}

function kontak_wa_endpoint(): ?string
{
    return kontak_wa_gateway_endpoint('image');
}

function kontak_wa_stub_endpoint(string $jenis = 'image'): ?string
{
    return kontak_wa_gateway_endpoint($jenis);
}

// Identitas listener hanya relevan untuk stub terisolasi: GET
// /identity wajib menjawab penanda persis. Untuk gateway live
// persis dari env produksi tidak ada probe loopback. Endpoint
// null/invalid = false, pemanggil wajib TIDAK mengirim payload.
function kontak_wa_stub_identity_ok(): bool
{
    $url = kontak_wa_gateway_endpoint('image');
    if ($url === null) return false;
    if (strpos($url, 'https://wa.netter.my.id/') === 0) return true;
    $c = curl_init('http://127.0.0.1:18099/identity');
    if ($c === false) return false;
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3]);
    $body = curl_exec($c);
    return is_string($body) && trim($body) === 'PAYLIST-WA-STUB-IDENTITY-v1';
}

}
