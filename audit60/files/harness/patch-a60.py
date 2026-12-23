#!/usr/bin/env python3
# Patch Audit60 worker A: Midtrans otoritatif wajib + retry durable +
# containment B gate (default OFF) + EXPIRED binding. Staging saja.
import pathlib, re, shutil, sys
ROOT = pathlib.Path(__file__).parent

def load(p): return (ROOT/p).read_text()
def save(p,s):
    q=ROOT/'patched'/p; q.parent.mkdir(parents=True,exist_ok=True); q.write_text(s)
def rep(s,old,new,label):
    if old not in s: sys.exit(f'PATCH GAGAL {label}: pola tidak ditemukan')
    return s.replace(old,new,1)

AUTH = r'''
// ===== Audit60 P0 Midtrans otoritatif wajib (review 7719329178/7719960275) =====
// Keputusan owner: status otoritatif terautentikasi WAJIB untuk semua
// transisi finansial Midtrans (settlement/capture/pending/expire/
// cancel/deny). Env UNSET/invalid TIDAK boleh settle/transisi:
// fail-closed ke antrean retry durable + karantina terlihat.
// Konfigurasi aman (env container di luar webroot, diisi owner,
// jangan lewat chat/log):
//   PAYLIST_MIDTRANS_ENV=sandbox|production   (wajib eksplisit)
//   PAYLIST_MIDTRANS_SERVER_KEY=<server key merchant yang sama
//     dengan checkout+callback; bila kosong dipakai serverKey DB.
//     Bila diisi dan beda dari serverKey DB = konfigurasi beda
//     merchant/environment, ditolak (kecuali mode uji mock).>
//   PAYLIST_MIDTRANS_STATUS_API_BASE=<opsional; bila diisi wajib
//     persis basis resmi environment itu, selain itu ditolak>
//   PAYLIST_MIDTRANS_TEST_MODE=1 + PAYLIST_MIDTRANS_STATUS_API_BASE=
//     http://127.0.0.1:<port>  (mock loopback HANYA mode uji
//     eksplisit + env=sandbox; bukan bukti sandbox nyata)
// Basis resmi allowlist persis: sandbox
// https://api.sandbox.midtrans.com, production
// https://api.midtrans.com. TLS peer+hostname verify eksplisit,
// tanpa redirect, proxy dimatikan (tidak ada proxy leak), order_id
// URL-encode. Skema respons sandbox nyata BELUM terverifikasi
// (key sandbox owner belum terkonfigurasi): field currency/
// merchant_id/signature_key/transaction_id TIDAK diwajibkan hadir
// (tidak mengarang field wajib), tetapi bila hadir wajib cocok.
// Yang wajib cocok: order_id persis, gross_amount persis desimal,
// transaction_status persis klaim callback, status_code persis
// status_code bertanda tangan callback, fraud_status persis bila
// salah satu pihak menyatakannya.
function PREFIX_cb_midtrans_env() {
    $e = strtolower(trim((string)(getenv('PAYLIST_MIDTRANS_ENV') ?: '')));
    return in_array($e, ['sandbox', 'production'], true) ? $e : null;
}
function PREFIX_cb_midtrans_test_mode() {
    return (string)(getenv('PAYLIST_MIDTRANS_TEST_MODE') ?: '') === '1';
}
function PREFIX_cb_midtrans_is_production() {
    // Checkout/callback/status memakai environment yang sama.
    // UNSET mempertahankan perilaku checkout lama (production),
    // tetapi settlement/transisi tetap fail-closed karena
    // verifikasi otoritatif unconfigured (lihat authoritative()).
    return PREFIX_cb_midtrans_env() !== 'sandbox';
}
function PREFIX_cb_midtrans_snap_js_url() {
    return PREFIX_cb_midtrans_env() === 'sandbox'
        ? 'https://app.sandbox.midtrans.com/snap/snap.js'
        : 'https://app.midtrans.com/snap/snap.js';
}
function PREFIX_cb_decimal_cents($v) {
    if ($v === null || !is_numeric($v)) return null;
    $s = trim((string)$v);
    if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $s, $m)) return null;
    return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
}
function PREFIX_cb_midtrans_authoritative($orderId, $serverKey, $merchantAccount, array $cb) {
    $unconf = function ($why) { return ['state' => 'unconfigured', 'reason' => $why . ' — transisi finansial ditahan, retry durable + karantina', 'paid_at_ts' => null, 'retryable' => true]; };
    $unavail = function ($why, $http = 0) { return ['state' => 'unavailable', 'reason' => $why . ' — transisi finansial ditahan, retry durable + karantina', 'paid_at_ts' => null, 'retryable' => true, 'http' => $http]; };
    $env = PREFIX_cb_midtrans_env();
    if ($env === null) return $unconf('PAYLIST_MIDTRANS_ENV belum terkonfigurasi eksplisit (sandbox|production)');
    $testMode = PREFIX_cb_midtrans_test_mode();
    $official = $env === 'sandbox' ? 'https://api.sandbox.midtrans.com' : 'https://api.midtrans.com';
    $baseEnv = trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_BASE') ?: ''));
    if ($testMode) {
        if ($env !== 'sandbox') return $unavail('mode uji mock hanya boleh env=sandbox');
        $parts = parse_url($baseEnv);
        $host = strtolower((string)($parts['host'] ?? ''));
        if (strtolower((string)($parts['scheme'] ?? '')) !== 'http'
            || !in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array((string)($parts['path'] ?? ''), ['', '/'], true)) {
            return $unavail('basis mock mode uji wajib http loopback tanpa path/query/kredensial');
        }
        $base = rtrim($baseEnv, '/');
    } else {
        if ($baseEnv !== '' && rtrim($baseEnv, '/') !== $official) {
            return $unavail('basis Status API di luar allowlist host resmi environment ' . $env);
        }
        $base = $official;
    }
    $apiKey = trim((string)(getenv('PAYLIST_MIDTRANS_SERVER_KEY') ?: ''));
    if ($apiKey === '') $apiKey = trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_KEY') ?: ''));
    if ($apiKey !== '' && !$testMode && !hash_equals((string)$serverKey, $apiKey)) {
        return $unavail('kunci Status API beda dari kunci callback/checkout (merchant/environment tidak sama)');
    }
    if ($apiKey === '') $apiKey = (string)$serverKey;
    if ($apiKey === '' || (string)$merchantAccount === '') {
        return $unavail('kunci/akun merchant Status API Midtrans tidak terbukti');
    }
    if (!$testMode) {
        $isSandboxKey = strpos($apiKey, 'SB-Mid-server-') === 0;
        $isProdKey = strpos($apiKey, 'Mid-server-') === 0;
        if (($env === 'sandbox' && !$isSandboxKey) || ($env === 'production' && !$isProdKey)) {
            return $unavail('kelas kunci server tidak cocok environment ' . $env . ' (merchant/environment checkout-callback-status harus sama)');
        }
    }
    $url = $base . '/v2/' . rawurlencode((string)$orderId) . '/status';
    $ch = curl_init($url);
    if ($ch === false) return $unavail('Status API Midtrans tidak dapat disiapkan');
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROXY => '',
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Basic ' . base64_encode($apiKey . ':')],
    ];
    if (defined('CURLOPT_PROTOCOLS')) $opts[CURLOPT_PROTOCOLS] = $testMode ? CURLPROTO_HTTP : CURLPROTO_HTTPS;
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlErr = curl_errno($ch);
    curl_close($ch);
    if ($body === false || $curlErr !== 0) {
        return $unavail('Status API Midtrans gagal dihubungi (curl ' . $curlErr . ', timeout/jaringan)', $http);
    }
    if ($http !== 200) {
        // 429/5xx/404/401/403 semua fail-closed retry durable;
        // antrean membatasi percobaan lalu karantina manual.
        return $unavail('Status API Midtrans menjawab HTTP ' . $http, $http);
    }
    $a = json_decode((string)$body);
    if (!is_object($a)) return ['state' => 'mismatch', 'reason' => 'respons Status API Midtrans bukan JSON objek — karantina manual', 'paid_at_ts' => null, 'retryable' => false];
    $mismatch = function ($why) { return ['state' => 'mismatch', 'reason' => 'status otoritatif Midtrans tidak cocok: ' . $why . ' — karantina manual', 'paid_at_ts' => null, 'retryable' => false]; };
    if ((string)($a->order_id ?? '') !== (string)$orderId) return $mismatch('order_id beda');
    if (!isset($a->status_code) || (string)$a->status_code !== (string)($cb['status_code'] ?? '')) return $mismatch('status_code otoritatif beda status_code bertanda tangan callback');
    $aCents = PREFIX_cb_decimal_cents($a->gross_amount ?? null);
    $cbCents = PREFIX_cb_decimal_cents($cb['gross_amount'] ?? null);
    if ($aCents === null || $cbCents === null || $aCents !== $cbCents) return $mismatch('gross_amount otoritatif beda persis desimal dari callback');
    if (isset($a->currency) && strtoupper((string)$a->currency) !== 'IDR') return $mismatch('currency otoritatif bukan IDR');
    if (isset($cb['currency']) && $cb['currency'] !== null && strtoupper((string)$cb['currency']) !== 'IDR') return $mismatch('currency callback bukan IDR');
    if (isset($a->merchant_id) && (string)$a->merchant_id !== (string)$merchantAccount) return $mismatch('merchant_id otoritatif beda akun binding');
    if (!empty($cb['merchant_id']) && (string)$cb['merchant_id'] !== (string)$merchantAccount) return $mismatch('merchant_id callback beda akun binding');
    $aStatus = (string)($a->transaction_status ?? '');
    if ($aStatus === '' || $aStatus !== (string)($cb['transaction_status'] ?? '')) return $mismatch('transaction_status otoritatif beda klaim callback');
    $aFraud = isset($a->fraud_status) ? (string)$a->fraud_status : null;
    $cbFraud = isset($cb['fraud_status']) && $cb['fraud_status'] !== null ? (string)$cb['fraud_status'] : null;
    if (($aFraud !== null || $cbFraud !== null) && $aFraud !== $cbFraud) return $mismatch('fraud_status otoritatif beda klaim callback');
    if (!empty($cb['payment_type']) && isset($a->payment_type) && (string)$a->payment_type !== (string)$cb['payment_type']) return $mismatch('payment_type callback beda dari otoritatif');
    $aTxn = isset($a->transaction_id) ? (string)$a->transaction_id : '';
    if (!empty($cb['transaction_id']) && $aTxn !== '' && $aTxn !== (string)$cb['transaction_id']) return $mismatch('transaction_id callback beda dari otoritatif (referensi berubah)');
    if (isset($a->signature_key)) {
        $sig = hash('sha512', (string)$a->order_id . (string)$a->status_code . (string)$a->gross_amount . $apiKey);
        if (!hash_equals($sig, (string)$a->signature_key)) return $mismatch('signature_key respons otoritatif tidak valid');
    }
    $isPaid = ($aStatus === 'settlement') || ($aStatus === 'capture' && $aFraud === 'accept');
    $parseTs = function ($v) {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) return null;
        return (new DateTimeImmutable($v, new DateTimeZone('Asia/Jakarta')))->getTimestamp();
    };
    $settlementTs = $parseTs($a->settlement_time ?? null);
    $transactionTs = $parseTs($a->transaction_time ?? null);
    return ['state' => 'ok', 'reason' => null,
            // Bypass klaim lintas kanal hanya settlement_time
            // otoritatif; transaction_time dicatat terpisah dan
            // timestamp lebih lambat saja bukan bukti uang berbeda.
            'paid_at_ts' => $settlementTs,
            'settlement_time_ts' => $settlementTs,
            'transaction_time_ts' => $transactionTs,
            'transaction_status' => $aStatus,
            'fraud_status' => $aFraud,
            'is_paid' => $isPaid,
            'transaction_id' => $aTxn,
            'payment_type' => isset($a->payment_type) ? (string)$a->payment_type : '',
            'retryable' => false];
}
// Binding transaction_id otoritatif ke alokasi checkout yang sudah
// ada (tidak menciptakan binding dari callback). Referensi sama
// dengan transaction_id berubah = conflict karantina.
function PREFIX_cb_bind_txn(mysqli $db, $provider, $ref, $txnId) {
    $txnId = trim((string)$txnId);
    if ($txnId === '') return ['bound', null];
    $account = ACCOUNT_FN();
    $key = PREFIX_cb_alloc_key($account, $provider, $ref);
    try {
        $sel = $db->prepare("SELECT authoritative_txn_id, state FROM ALLOC_TABLE WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
        if ($sel === false) return ['error', 'kolom transaction_id otoritatif belum termigrasi'];
        $sel->bind_param('sss', $account, $provider, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
    } catch (Throwable $e) { return ['error', 'binding transaction_id tidak terbaca']; }
    if (!$row) return ['noalloc', null];
    $old = (string)($row['authoritative_txn_id'] ?? '');
    if ($old !== '' && $old !== $txnId) {
        return ['conflict', 'transaction_id otoritatif berubah untuk referensi sama — karantina manual, tidak retarget'];
    }
    if ($old === $txnId) return ['bound', null];
    $upd = $db->prepare("UPDATE ALLOC_TABLE SET authoritative_txn_id = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ? AND (authoritative_txn_id IS NULL OR authoritative_txn_id = '')");
    $upd->bind_param('ssss', $txnId, $account, $provider, $key);
    $upd->execute();
    $n = $upd->affected_rows;
    $upd->close();
    if ($n === 1) return ['bound', null];
    // Lomba duplikat konkuren: pemenang menulis transaction_id
    // yang sama; baca ulang sebelum menyatakan conflict.
    $sel = $db->prepare("SELECT authoritative_txn_id FROM ALLOC_TABLE WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
    $sel->bind_param('sss', $account, $provider, $key);
    $sel->execute();
    $row2 = $sel->get_result()->fetch_assoc();
    $sel->close();
    if ($row2 && (string)($row2['authoritative_txn_id'] ?? '') === $txnId) return ['bound', null];
    return ['conflict', 'transaction_id otoritatif berubah bersamaan — karantina manual'];
}
// Antrean retry durable callback. Payload tanpa signature_key dan
// tanpa secret: signature callback sudah diverifikasi sebelum
// enqueue (signature_verified=1), worker memverifikasi ulang ke
// Status API otoritatif sebelum transisi apa pun.
function PREFIX_cb_retry_enqueue(mysqli $db, $provider, $ref, array $payload, $reason) {
    $account = ACCOUNT_FN();
    $key = PREFIX_cb_alloc_key($account, $provider, $ref);
    $safe = [];
    foreach (['order_id','status_code','gross_amount','transaction_status','fraud_status','currency','payment_type','merchant_id','transaction_id'] as $f) {
        if (isset($payload[$f]) && $payload[$f] !== null) $safe[$f] = (string)$payload[$f];
    }
    $json = json_encode($safe);
    $refStr = mb_substr((string)$ref, 0, 191);
    $reasonStr = mb_substr((string)$reason, 0, 255);
    $baseEnv = getenv('PAYLIST_CB_RETRY_BACKOFF_BASE_SEC');
    $baseSec = ($baseEnv === false || $baseEnv === '') ? 60 : (int)$baseEnv;
    if ($baseSec < 0) $baseSec = 60;
    try {
        $sel = $db->prepare("SELECT attempts, state FROM RETRY_TABLE WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
        if ($sel === false) return false;
        $sel->bind_param('sss', $account, $provider, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if ($row && (string)$row['state'] === 'done') return true;
        $attempts = $row ? (int)$row['attempts'] : 0;
        $delay = $baseSec === 0 ? 0 : min(3600, $baseSec * (1 << min(6, $attempts)));
        $next = gmdate('Y-m-d H:i:s', time() + $delay);
        $state = $attempts >= 12 ? 'quarantined' : 'pending';
        if ($row) {
            $upd = $db->prepare("UPDATE RETRY_TABLE SET payload_json = ?, signature_verified = 1, state = ?, next_attempt_at = ?, last_reason = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ? AND state <> 'done'");
            $upd->bind_param('sssssss', $json, $state, $next, $reasonStr, $account, $provider, $key);
            $ok = $upd->execute(); $upd->close(); return (bool)$ok;
        }
        $ins = $db->prepare("INSERT INTO RETRY_TABLE (account, provider, provider_ref, provider_ref_hash, payload_json, signature_verified, attempts, state, next_attempt_at, last_reason) VALUES (?, ?, ?, ?, ?, 1, 0, ?, ?, ?)");
        if ($ins === false) return false;
        $ins->bind_param('ssssssss', $account, $provider, $refStr, $key, $json, $state, $next, $reasonStr);
        $ok = $ins->execute(); $ins->close(); return (bool)$ok;
    } catch (Throwable $e) {
        error_log('enqueue retry callback gagal: ' . get_class($e));
        return false;
    }
}
function PREFIX_cb_retry_finish(mysqli $db, $provider, $ref, $state, $reason) {
    if (!in_array($state, ['done', 'quarantined', 'pending'], true)) return false;
    $account = ACCOUNT_FN();
    $key = PREFIX_cb_alloc_key($account, $provider, $ref);
    $reasonStr = mb_substr((string)$reason, 0, 255);
    try {
        $upd = $db->prepare("UPDATE RETRY_TABLE SET state = ?, last_reason = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ?");
        if ($upd === false) return false;
        $upd->bind_param('sssss', $state, $reasonStr, $account, $provider, $key);
        $ok = $upd->execute(); $upd->close(); return (bool)$ok;
    } catch (Throwable $e) { return false; }
}
'''

def patch_callback(path, prefix, alloc, retry, account):
    s = load(path)
    # ganti fungsi authoritative lama (audit59) dengan blok audit60:
    # dari penanda komentar audit59 sampai sebelum fungsi sesudahnya.
    start = s.index('// ===== Audit59 P0 callback Midtrans')
    # akhir fungsi authoritative: cari '\n}\n' terakhir sebelum penanda berikut
    if prefix == 'qris':
        end_marker = '\n// Transisi non-lunas callback'
        end = s.index(end_marker)
        tail = s[end:]
    else:
        tail = '\n'
        end = len(s.rstrip())  # authoritative adalah fungsi terakhir
        # pastikan tidak ada kode sesudahnya selain penutup fungsi
    block = AUTH.replace('PREFIX', prefix).replace('ALLOC_TABLE', alloc).replace('RETRY_TABLE', retry).replace('ACCOUNT_FN', account)
    # pertahankan status_code_ok dari audit59 (masih dipakai handler)
    m = re.search(r'function ' + prefix + r'_cb_midtrans_status_code_ok.*?\n\}\n', s, re.S)
    assert m, 'status_code_ok tidak ditemukan'
    s = s[:start] + m.group(0) + block + tail
    return s

# deV2 callback_alloc: settle Midtrans wajib authoritative_verified
s = patch_callback('dev2/bayarQR/callback_alloc.php','qris','qris_callback_allocations','qris_callback_retry_queue','qris_spent_account')
s = rep(s, """    if ($authoritativeReject !== null) return $quarantine($authoritativeReject);""",
"""    if ($authoritativeReject !== null) return $quarantine($authoritativeReject);
    // Audit60: settlement Midtrans tanpa verifikasi otoritatif
    // tidak boleh settle berapa pun bersihnya inti bertanda tangan
    // (env UNSET = fail-closed retry/karantina di handler).
    if (strtolower((string)$provider) === 'midtrans' && empty($exactOpts['authoritative_verified'])) {
        return $quarantine('settlement Midtrans tanpa status otoritatif terautentikasi — karantina/retry durable, nol kredit');
    }""", 'dev2 settle wajib otoritatif')
save('dev2/bayarQR/callback_alloc.php', s)

s = patch_callback('wg/paylist/callback_alloc.php','paylist','paylist_callback_allocations','paylist_callback_retry_queue','paylist_evidence_account')
save('wg/paylist/callback_alloc.php', s)

# --- containment B gate di rematch_log (titik bersama) ---
def gate(path, prefix, log_table):
    s = load(path)
    anchor = "        // Matcher bersama (transisi status ditulis di sini, masih di dalam"
    gate_code = """        // Audit60 containment B (preflight staging, default OFF):
        // PAYLIST_CONTAINMENT_B=1 menghentikan SEMUA rematch
        // otomatis (duplikat notify, kode-birth, operator) di titik
        // bersama ini: log tetap tidak diterapkan, sebab karantina
        // + pemicu tercatat terlihat operator, nol kredit.
        // Pelepasan hanya force-match berbukti independen.
        // Notify event pertama TIDAK diubah (residual first
        // delivery tertulis di paket containment B).
        if ((string)(getenv('PAYLIST_CONTAINMENT_B') ?: '') === '1') {
            $noteB = 'containment B: rematch otomatis dikarantina (pemicu ' . $oleh . ') — pelepasan manual berbukti independen saja';
            $updB = $db->prepare("UPDATE LOG_TABLE SET apply_note = ? WHERE id = ? AND applied_at IS NULL");
            $updB->bind_param('si', $noteB, $logId);
            $updB->execute();
            $updB->close();
            $db->commit();
            $out['ok'] = true;
            $out['after'] = $log['match_status'];
            $out['applied'] = false;
            $out['containment_b'] = true;
            $out['note'] = $noteB;
            return $out;
        }
""".replace('LOG_TABLE', log_table)
    return rep(s, anchor, gate_code + anchor, f'gate {prefix}')

save('dev2/bayarQR/qris_match.php', gate('dev2/bayarQR/qris_match.php','qris','qris_notif_log'))
save('wg/paylist/paylist_match.php', gate('wg/paylist/paylist_match.php','paylist','paylist_log'))

# --- checkout environment sama ---
for path, prefix in [('dev2/bayar.php','qris'), ('dev2/member/payment.php','qris'), ('wg/payment/checkout.php','paylist')]:
    s = load(path)
    s = rep(s, 'Config::$isProduction = true;',
            f'Config::$isProduction = \\{prefix}_cb_midtrans_is_production(); // Audit60: environment checkout=callback=status',
            f'isProduction {path}')
    s = s.replace('https://app.midtrans.com/snap/snap.js',
                  f'<?php echo \\{prefix}_cb_midtrans_snap_js_url(); ?>')
    # wg checkout: callback_alloc sudah di-require sebelum snap tag? ya (baris 151 < 368)
    # dev2 bayar/member: require hanya di cabang POST; tambah require sebelum tag snap
    if path.startswith('dev2/'):
        req = "require_once __DIR__ . '/bayarQR/callback_alloc.php';" if path=='dev2/bayar.php' else "require_once __DIR__ . '/../bayarQR/callback_alloc.php';"
        # sisipkan require di awal blok kunci publik snap (selalu jalan saat render)
        s = rep(s, "$clientKey = '';", req + "\n$clientKey = '';", f'require snap {path}')
    save(path, s)
print('patch callback/gate/checkout OK')
