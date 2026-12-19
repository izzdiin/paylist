#!/usr/bin/env python3
# Patch Audit59 Pekerja A — staging saja. Midtrans authoritative +
# temporal provenance. Tripay tidak diubah perilakunya.
import pathlib, sys
ROOT = pathlib.Path(__file__).parent / 'patched'

def patch(path, pairs):
    p = ROOT / path
    s = p.read_bytes().decode('utf-8', 'surrogateescape')
    orig = s
    for old, new in pairs:
        n = s.count(old)
        if n != 1:
            print(f'ANCHOR FAIL {path} count={n}: {old[:120]!r}')
            sys.exit(1)
        s = s.replace(old, new)
    p.write_bytes(s.encode('utf-8', 'surrogateescape'))
    print(f'patched {path} ({len(orig)}->{len(s)})')

AUTH_TMPL = r'''
// ===== Audit59 P0 callback Midtrans (review 7717923114/7717963009) =====
// Signature Midtrans hanya mengautentikasi order_id+status_code+
// gross_amount. transaction_status, fraud_status, currency,
// payment_type, merchant_id, settlement_time/transaction_time
// (paid_at) TIDAK bertanda tangan: field itu tidak pernah menjadi
// bukti sendiri. Aturan audit59:
//  (1) status_code bertanda tangan wajib cocok kelas status yang
//      diklaim (settlement/capture-accept/challenge=200,
//      pending=201, expire/cancel/deny/capture-deny=202);
//      klaim status yang diubah dengan signature lama ditolak.
//  (2) paid_at callback diabaikan total untuk Midtrans. Ia hanya
//      boleh melewati klaim spent lintas kanal bila berasal dari
//      Status API server terautentikasi (Basic server key) yang
//      responsnya cocok order/gross/currency/merchant/status/
//      payment_type dan signature responsnya valid.
//  (3) capture (fraud_status tak bertanda tangan) wajib
//      verifikasi otoritatif; tanpa sumber otoritatif = karantina.
//  (4) settlement: bila sumber otoritatif terkonfigurasi, wajib
//      cocok; mismatch/gagal ambil = karantina. Bila belum
//      terkonfigurasi, settlement hanya bertumpu inti bertanda
//      tangan + binding checkout persis dan paid_at tidak dipakai
//      (klaim lintas kanal tetap karantina) — residual tercatat,
//      bukan bukti otoritatif.
//  (5) nominal Midtrans persis amount_expected binding checkout.
//      Alternatif gross-up fee menurut payment_type tak bertanda
//      tangan DIHAPUS untuk Midtrans (fee/kanal terikat persis
//      saat checkout: gross Snap = nominal binding, fee provider
//      bukan tambahan nominal pelanggan).
// Konfigurasi sumber otoritatif (env, bukan DB pelanggan):
// PAYLIST_MIDTRANS_STATUS_API_BASE = basis Status API sandbox/
// produksi Midtrans (https) atau mock staging http://127.0.0.1:port;
// PAYLIST_MIDTRANS_STATUS_API_KEY opsional = server key sandbox
// untuk API itu (tanpa env ini dipakai server key konfigurasi
// merchant yang memverifikasi signature callback). Basis http
// selain loopback ditolak. Tanpa basis = 'unconfigured'.
function PREFIX_cb_midtrans_status_code_ok($transaction, $fraud, $statusCode) {
    $code = (string)$statusCode;
    switch ((string)$transaction) {
        case 'settlement': return $code === '200';
        case 'capture': return ((string)$fraud === 'deny') ? $code === '202' : $code === '200';
        case 'pending': return $code === '201';
        case 'expire': case 'cancel': case 'deny': return $code === '202';
        case 'refund': case 'partial_refund': return $code === '200';
        default: return false;
    }
}
function PREFIX_cb_midtrans_authoritative($orderId, $serverKey, $merchantAccount, array $cb) {
    $base = trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_BASE') ?: ''));
    if ($base === '') return ['state' => 'unconfigured', 'reason' => 'sumber status otoritatif Midtrans belum terkonfigurasi (PAYLIST_MIDTRANS_STATUS_API_BASE kosong)', 'paid_at_ts' => null];
    $parts = parse_url($base);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)($parts['host'] ?? ''));
    if (!(($scheme === 'https' && $host !== '') || ($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true)))) {
        return ['state' => 'unavailable', 'reason' => 'basis Status API Midtrans tidak aman/tidak valid — karantina manual', 'paid_at_ts' => null];
    }
    $apiKey = trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_KEY') ?: ''));
    if ($apiKey === '') $apiKey = (string)$serverKey;
    if ($apiKey === '' || (string)$merchantAccount === '') {
        return ['state' => 'unavailable', 'reason' => 'kunci/akun merchant Status API Midtrans tidak terbukti — karantina manual', 'paid_at_ts' => null];
    }
    $url = rtrim($base, '/') . '/v2/' . rawurlencode((string)$orderId) . '/status';
    $ch = curl_init($url);
    if ($ch === false) return ['state' => 'unavailable', 'reason' => 'Status API Midtrans tidak dapat disiapkan — karantina manual', 'paid_at_ts' => null];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Basic ' . base64_encode($apiKey . ':')],
    ]);
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false || $http !== 200) {
        return ['state' => 'unavailable', 'reason' => 'Status API Midtrans tidak menjawab 200 (HTTP ' . $http . ') — karantina manual', 'paid_at_ts' => null];
    }
    $a = json_decode((string)$body);
    if (!is_object($a)) return ['state' => 'mismatch', 'reason' => 'respons Status API Midtrans bukan JSON objek — karantina manual', 'paid_at_ts' => null];
    $mismatch = function ($why) { return ['state' => 'mismatch', 'reason' => 'status otoritatif Midtrans tidak cocok: ' . $why . ' — karantina manual', 'paid_at_ts' => null]; };
    if ((string)($a->order_id ?? '') !== (string)$orderId) return $mismatch('order_id beda');
    if ((string)($a->status_code ?? '') !== '200') return $mismatch('status_code otoritatif bukan 200');
    if (!isset($a->gross_amount) || !is_numeric($a->gross_amount) || !isset($cb['gross_amount']) || !is_numeric($cb['gross_amount'])
        || abs((float)$a->gross_amount - (float)$cb['gross_amount']) > 0.001) return $mismatch('gross_amount beda');
    if (strtoupper((string)($a->currency ?? '')) !== 'IDR') return $mismatch('currency otoritatif bukan IDR');
    if (isset($a->merchant_id) && (string)$a->merchant_id !== (string)$merchantAccount) return $mismatch('merchant_id otoritatif beda akun binding');
    $aStatus = (string)($a->transaction_status ?? '');
    $aFraud = isset($a->fraud_status) ? (string)$a->fraud_status : null;
    $aPaid = ($aStatus === 'settlement') || ($aStatus === 'capture' && $aFraud === 'accept');
    if (!$aPaid) return $mismatch('transaction_status otoritatif bukan settlement/capture-accept');
    if (isset($cb['transaction_status']) && (string)$cb['transaction_status'] !== $aStatus) return $mismatch('transaction_status callback beda dari otoritatif (field tak bertanda tangan diubah)');
    if (isset($cb['currency']) && strtoupper((string)$cb['currency']) !== 'IDR') return $mismatch('currency callback bukan IDR');
    if (!empty($cb['payment_type']) && isset($a->payment_type) && (string)$a->payment_type !== (string)$cb['payment_type']) return $mismatch('payment_type callback beda dari otoritatif');
    if (!empty($cb['merchant_id']) && (string)$cb['merchant_id'] !== (string)$merchantAccount) return $mismatch('merchant_id callback beda akun binding');
    if (!isset($a->signature_key)) return $mismatch('signature_key respons otoritatif hilang');
    $sig = hash('sha512', (string)$a->order_id . (string)$a->status_code . (string)$a->gross_amount . $apiKey);
    if (!hash_equals($sig, (string)$a->signature_key)) return $mismatch('signature_key respons otoritatif tidak valid');
    $paidAtTs = null;
    foreach (['settlement_time', 'transaction_time'] as $tf) {
        if (isset($a->$tf) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$a->$tf)) {
            $paidAtTs = (new DateTimeImmutable((string)$a->$tf, new DateTimeZone('Asia/Jakarta')))->getTimestamp();
            break;
        }
    }
    return ['state' => 'ok', 'reason' => null, 'paid_at_ts' => $paidAtTs,
            'transaction_status' => $aStatus, 'payment_type' => isset($a->payment_type) ? (string)$a->payment_type : ''];
}
'''

def auth(prefix):
    return AUTH_TMPL.replace('PREFIX', prefix)

# ---------- deV2 callback_alloc ----------
patch('dev2/bayarQR/callback_alloc.php', [
    ("""    $grossUp = (int)ceil($expected / 0.993);
    $type = strtolower((string)($opts['payment_type'] ?? ''));
    $exact = ($paidI === $expected)
        || (!empty($opts['exact_arithmetic_ok']) && isset($opts['exact_base_amount'])
            && (int)$opts['exact_base_amount'] === $expected && $paidI <= $expected)
        || (in_array($type, ['qris', 'gopay', 'shopeepay'], true) && $paidI === $grossUp);
    if (!$exact) return [false, 'nominal terbayar Rp ' . $paidI . ' tidak persis nominal checkout terikat Rp ' . $expected . ' — karantina manual'];
    $paidAt = isset($opts['paid_at_ts']) && $opts['paid_at_ts'] !== null ? (int)$opts['paid_at_ts'] : null;""",
     """    $grossUp = (int)ceil($expected / 0.993);
    $type = strtolower((string)($opts['payment_type'] ?? ''));
    // Audit59: Midtrans persis expected saja; gross-up/aritmetika
    // alternatif hanya jalur non-Midtrans lama (Tripay deferred,
    // perilakunya tidak diubah di sini).
    $isMidtrans = strtolower((string)($opts['provider'] ?? '')) === 'midtrans';
    $exact = ($paidI === $expected)
        || (!$isMidtrans && !empty($opts['exact_arithmetic_ok']) && isset($opts['exact_base_amount'])
            && (int)$opts['exact_base_amount'] === $expected && $paidI <= $expected)
        || (!$isMidtrans && in_array($type, ['qris', 'gopay', 'shopeepay'], true) && $paidI === $grossUp);
    if (!$exact) return [false, 'nominal terbayar Rp ' . $paidI . ' tidak persis nominal checkout terikat Rp ' . $expected . ' — karantina manual'];
    // Audit59: paid_at Midtrans dari payload tak bertanda tangan
    // diabaikan; hanya paid_at otoritatif yang diperiksa.
    $paidAt = $isMidtrans
        ? (!empty($opts['authoritative_verified']) && isset($opts['authoritative_paid_at_ts']) && $opts['authoritative_paid_at_ts'] !== null ? (int)$opts['authoritative_paid_at_ts'] : null)
        : (isset($opts['paid_at_ts']) && $opts['paid_at_ts'] !== null ? (int)$opts['paid_at_ts'] : null);"""),
    ("""    $exactOpts = [
        'merchant_account' => isset($opts['merchant_account']) ? (string)$opts['merchant_account'] : '',
        'merchant_field_ok' => $merchantOk,
        'currency_present' => !empty($opts['currency_present']),
        'currency_required' => !empty($opts['currency_required']),
        'exact_arithmetic_ok' => !empty($opts['exact_arithmetic_ok']),
        'payment_type' => isset($opts['payment_type']) ? (string)$opts['payment_type'] : '',
        'paid_at_ts' => isset($opts['paid_at_ts']) ? $opts['paid_at_ts'] : null,
    ];""",
     """    $exactOpts = [
        'provider' => (string)$provider,
        'merchant_account' => isset($opts['merchant_account']) ? (string)$opts['merchant_account'] : '',
        'merchant_field_ok' => $merchantOk,
        'currency_present' => !empty($opts['currency_present']),
        'currency_required' => !empty($opts['currency_required']),
        'exact_arithmetic_ok' => !empty($opts['exact_arithmetic_ok']),
        'exact_base_amount' => isset($opts['exact_base_amount']) ? $opts['exact_base_amount'] : null,
        'payment_type' => isset($opts['payment_type']) ? (string)$opts['payment_type'] : '',
        'paid_at_ts' => isset($opts['paid_at_ts']) ? $opts['paid_at_ts'] : null,
        'authoritative_verified' => !empty($opts['authoritative_verified']),
        'authoritative_paid_at_ts' => isset($opts['authoritative_paid_at_ts']) ? $opts['authoritative_paid_at_ts'] : null,
    ];
    // Audit59: handler Midtrans yang gagal verifikasi otoritatif
    // menitipkan alasan tolak; settlement mengkarantina durable.
    $authoritativeReject = isset($opts['authoritative_reject_reason']) && (string)$opts['authoritative_reject_reason'] !== ''
        ? (string)$opts['authoritative_reject_reason'] : null;"""),
    ("""    if ($currency !== 'IDR') return $quarantine('mata uang callback bukan IDR — karantina manual');""",
     """    if ($currency !== 'IDR') return $quarantine('mata uang callback bukan IDR — karantina manual');
    if ($authoritativeReject !== null) return $quarantine($authoritativeReject);"""),
    ("""            [$claimOk, $claimWhy] = qris_cb_plant_claims($db, $amounts, $provider, (int)$prof['id'], $exactOpts['paid_at_ts']);""",
     """            // Audit59: bypass klaim lintas kanal Midtrans hanya
            // paid_at otoritatif; paid_at payload diabaikan.
            $claimPaidAt = strtolower((string)$provider) === 'midtrans'
                ? (!empty($exactOpts['authoritative_verified']) ? $exactOpts['authoritative_paid_at_ts'] : null)
                : $exactOpts['paid_at_ts'];
            [$claimOk, $claimWhy] = qris_cb_plant_claims($db, $amounts, $provider, (int)$prof['id'], $claimPaidAt);"""),
])

# append authoritative functions before mark_nonpaid
p = ROOT/'dev2/bayarQR/callback_alloc.php'
s = p.read_bytes().decode('utf-8','surrogateescape')
anchor = "// Transisi non-lunas callback:"
assert s.count(anchor)==1
s = s.replace(anchor, auth('qris') + "\n" + anchor)
p.write_bytes(s.encode('utf-8','surrogateescape'))
print('appended auth dev2')

# ---------- wg callback_alloc ----------
patch('wg/paylist/callback_alloc.php', [
    ("""    $grossUp = (int)ceil($expected / 0.993);
    $type = strtolower((string)($opts['payment_type'] ?? ''));
    $exact = ($paidI === $expected)
        || (!empty($opts['exact_arithmetic_ok']) && isset($opts['exact_base_amount'])
            && (int)$opts['exact_base_amount'] === $expected && $paidI <= $expected)
        || (in_array($type, ['qris', 'gopay', 'shopeepay'], true) && $paidI === $grossUp);
    if (!$exact) return [false, 'nominal terbayar Rp ' . $paidI . ' tidak persis nominal checkout terikat Rp ' . $expected . ' — karantina manual'];
    $paidAt = isset($opts['paid_at_ts']) && $opts['paid_at_ts'] !== null ? (int)$opts['paid_at_ts'] : null;""",
     """    $grossUp = (int)ceil($expected / 0.993);
    $type = strtolower((string)($opts['payment_type'] ?? ''));
    // Audit59: Midtrans persis expected saja; gross-up/aritmetika
    // alternatif hanya jalur non-Midtrans lama (Tripay deferred,
    // perilakunya tidak diubah di sini).
    $isMidtrans = strtolower((string)($opts['provider'] ?? '')) === 'midtrans';
    $exact = ($paidI === $expected)
        || (!$isMidtrans && !empty($opts['exact_arithmetic_ok']) && isset($opts['exact_base_amount'])
            && (int)$opts['exact_base_amount'] === $expected && $paidI <= $expected)
        || (!$isMidtrans && in_array($type, ['qris', 'gopay', 'shopeepay'], true) && $paidI === $grossUp);
    if (!$exact) return [false, 'nominal terbayar Rp ' . $paidI . ' tidak persis nominal checkout terikat Rp ' . $expected . ' — karantina manual'];
    // Audit59: paid_at Midtrans dari payload tak bertanda tangan
    // diabaikan; hanya paid_at otoritatif yang diperiksa.
    $paidAt = $isMidtrans
        ? (!empty($opts['authoritative_verified']) && isset($opts['authoritative_paid_at_ts']) && $opts['authoritative_paid_at_ts'] !== null ? (int)$opts['authoritative_paid_at_ts'] : null)
        : (isset($opts['paid_at_ts']) && $opts['paid_at_ts'] !== null ? (int)$opts['paid_at_ts'] : null);"""),
])
p = ROOT/'wg/paylist/callback_alloc.php'
s = p.read_bytes().decode('utf-8','surrogateescape')
s = s.rstrip() + "\n" + auth('paylist') + "\n"
p.write_bytes(s.encode('utf-8','surrogateescape'))
print('appended auth wg')

# ---------- temporal provenance: hapus pengecualian receipt_ref teks ----------
for path, fn in [('dev2/bayarQR/qris_match.php','qris'), ('wg/payment/kode_unik_alloc.php','paylist')]:
    p = ROOT/path
    s = p.read_bytes().decode('utf-8','surrogateescape')
    start = s.index(f'function {fn}_a58_provider_binding_ts')
    end = s.index('\n}\n', start) + 3
    old_fn = s[start:end]
    new_fn = f'''function {fn}_a58_provider_binding_ts(mysqli $db, array $log, $targetId, $amount) {{
    // Audit59: receipt_ref lahir dari teks notifikasi perangkat
    // yang tidak tepercaya (judul/teks/paket diklaim pengirim
    // notify). Teks itu TIDAK mengotorisasi pengecualian checkout:
    // menyebut order_id binding yang benar di teks notifikasi
    // tidak membuktikan uang provider itu yang bergerak. Tanpa
    // verifikasi provider otoritatif yang mengikat event QRIS ini
    // ke invoice itu, pengecualian audit58 dimatikan fail-closed:
    // notif_time tak terbukti = karantina operator, lepas hanya
    // force-match/manual-release berbukti independen.
    return null;
}}
'''
    s = s[:start] + new_fn + s[end:]
    p.write_bytes(s.encode('utf-8','surrogateescape'))
    print(f'provider_binding fail-closed {path} (old {len(old_fn)} chars)')
print('OK')
