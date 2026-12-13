<?php
// Audit51 (staging warganet): perbaikan temuan Audit50 (PR #8 7674414024).
// Di atas fondasi Audit50 (lock per penerima, konsumsi atomik tepat satu,
// attempts/kuota persisten, HMAC ber-pepper, respons generik, tanpa
// fallback gateway live) berkas ini menambah:
// 1. Admisi staging eksplisit saat VERIFIKASI juga (pepper + allowlist +
//    stub terpaku + skema valid), bukan hanya saat kirim. Challenge
//    menyimpan sidik epoch konfigurasi saat di-reserve; epoch berubah
//    (allowlist/stub/pepper/rahasia stub berubah atau dicabut) membuat
//    challenge basi: ditolak generik dan diinvalidasi (status 'stale',
//    hash dihapus) walau kodenya benar.
// 2. State challenge eksplisit: reserved -> sent | failed | unknown.
//    Hanya 'sent' yang bisa diverifikasi. Finalisasi terikat generasi
//    (generation + status reserved + hash); finalisasi yang kalah
//    generasi tidak mengubah state dan tercatat sebagai metrik.
//    Timeout/exception/hasil gateway tak terbukti = 'unknown' (hash
//    dihapus, bukan 'active' diam-diam); reserved yang ditinggal crash
//    disapu menjadi 'unknown' sesudah 45 detik pada sentuhan berikutnya,
//    dan shutdown handler mencoba finalisasi unknown bila request mati
//    di tengah kirim. Metrik teredaksi: tanpa nilai OTP, tanpa pepper/
//    rahasia stub, nomor hanya sebagai hash pendek.
// 3. CSRF token terikat sesi pada kedua aksi POST, cek Origin/Referer
//    bila hadir, cookie HttpOnly + SameSite=Lax + Secure pada HTTPS,
//    session use_strict_mode + use_only_cookies, regenerasi sesi saat
//    pending diikat dan saat login sukses (anti fiksasi).
// 4. Stub terpaku port 18097 + identitas + bukti HMAC rahasia stub
//    (nonce per request, terikat generasi pada POST); proxy curl
//    dimatikan eksplisit (CURLOPT_PROXY '' + NOPROXY '*') sehingga env
//    proxy sintetis tidak bisa membelokkan kiriman loopback.
// 5. Validasi skema member_otp_challenge sebelum admisi kirim maupun
//    verifikasi; skema tidak cocok = fail-closed generik tanpa tulis DB.
//    Migrasi aditif dijalankan sebelum deploy berkas ini; rollback
//    memulihkan berkas lama dan menormalkan status tanpa DROP tabel
//    (lihat migration.sql / rollback.sql audit51).
$a51SessDir = getenv('A50_SESSION_SAVE_PATH');
if (is_string($a51SessDir)
    && preg_match('#^/tmp/a5[01]-sess-[a-z0-9]{8,32}$#', $a51SessDir)
    && is_dir($a51SessDir)) {
    session_save_path($a51SessDir);
}
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
$a51Https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
session_start(array(
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => $a51Https,
));
require_once('../db_config.php');

define('A51_MSG_KIRIM', 'Jika nomor terdaftar, kode OTP akan dikirim ke WhatsApp nomor tersebut.');
define('A51_MSG_GAGAL', 'Kode OTP tidak valid atau sudah kedaluwarsa. Minta kode baru.');
define('A51_OTP_TTL', 300);
define('A51_JEDA_KIRIM', 60);
define('A51_MAKS_KIRIM', 3);
define('A51_JENDELA_KIRIM', 900);
define('A51_MAKS_GAGAL', 5);
define('A51_STUB_IDENTITY', 'PAYLIST-WA-STUB-IDENTITY-v1');
define('A51_STUB_PORT', 18097);
define('A51_STUB_URL', 'http://127.0.0.1:18097/send/message');
define('A51_RESERVED_STALE_DETIK', 45);

function a51_pepper() {
    $p = getenv('A50_OTP_PEPPER');
    return (is_string($p) && strlen($p) >= 32) ? $p : null;
}

function a51_stub_secret() {
    $s = getenv('A51_STUB_SECRET');
    return (is_string($s) && strlen($s) >= 32) ? $s : null;
}

function a51_hash_otp($nomor, $otp, $pepper) {
    return hash_hmac('sha256', $nomor . ':' . $otp, $pepper);
}

// Metrik teredaksi: event + hash pendek nomor + generasi + outcome.
// Tidak pernah memuat nilai OTP, pepper, rahasia stub, atau nomor utuh.
function a51_metric($event, $nomor, $generation, $outcome) {
    $line = '[A51-OTP-METRIC] event=' . $event
        . ' nomor_hash=' . substr(hash('sha256', (string)$nomor), 0, 12)
        . ' generation=' . (int)$generation
        . ' outcome=' . $outcome;
    $path = getenv('A51_METRIC_LOG');
    if (is_string($path)
        && preg_match('#^/tmp/a51-metrics-[a-z0-9]{8,32}\.log$#', $path)) {
        @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);
        @chmod($path, 0600);
    } else {
        error_log($line);
    }
}

function a51_allowlist() {
    $env = getenv('A50_OTP_ALLOWED_NUMBERS');
    if (!is_string($env) || trim($env) === '') {
        return null;
    }
    $list = array();
    foreach (explode(',', $env) as $n) {
        $n = trim($n);
        if ($n !== '') {
            $list[] = $n;
        }
    }
    return $list === array() ? null : $list;
}

function a51_nomor_diizinkan($nomor, $allowlist) {
    if ($allowlist === null) {
        return false;
    }
    foreach ($allowlist as $n) {
        if (hash_equals($n, $nomor)) {
            return true;
        }
    }
    return false;
}

// Hanya stub loopback terpaku persis; port/URL lain ditolak.
function a51_stub_url() {
    $env = getenv('A50_WA_GATEWAY_URL');
    return (is_string($env) && hash_equals(A51_STUB_URL, $env))
        ? $env : null;
}

// Validasi skema sebelum admisi: tabel InnoDB + kolom + tipe persis
// yang diharapkan kode ini. Hasil di-cache per request saja.
function a51_skema_valid($conn) {
    static $hasil = null;
    if ($hasil !== null) {
        return $hasil;
    }
    $harap = array(
        'nomor' => 'varchar', 'otp_hash' => 'char', 'status' => 'varchar',
        'created_at' => 'int', 'expires_at' => 'int', 'attempts' => 'int',
        'last_sent_at' => 'int', 'send_window_start' => 'int',
        'send_count' => 'int', 'generation' => 'bigint',
        'config_epoch' => 'char', 'reserved_at' => 'int',
        'finalized_at' => 'int',
    );
    try {
        $stmt = $conn->prepare(
            "SELECT ENGINE FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'member_otp_challenge'");
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || strcasecmp((string)$row['ENGINE'], 'InnoDB') !== 0) {
            return $hasil = false;
        }
        $stmt = $conn->prepare(
            "SELECT COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'member_otp_challenge'");
        $stmt->execute();
        $res = $stmt->get_result();
        $ada = array();
        while ($r = $res->fetch_assoc()) {
            $ada[$r['COLUMN_NAME']] = strtolower((string)$r['DATA_TYPE']);
        }
        $stmt->close();
        foreach ($harap as $kolom => $tipe) {
            if (!isset($ada[$kolom]) || $ada[$kolom] !== $tipe) {
                return $hasil = false;
            }
        }
        return $hasil = true;
    } catch (Throwable $e) {
        return $hasil = false;
    }
}

// Admisi staging eksplisit. Mengembalikan [epoch|null, alasan].
// Epoch = sidik konfigurasi admisi; perubahan apa pun pada allowlist,
// stub, pepper, atau rahasia stub mengubah epoch dan membasikan
// challenge yang di-reserve pada epoch lama.
function a51_admisi($conn, $nomor) {
    if (!a51_skema_valid($conn)) {
        return array(null, 'schema_invalid');
    }
    $pepper = a51_pepper();
    if ($pepper === null) {
        return array(null, 'pepper_absent');
    }
    $secret = a51_stub_secret();
    if ($secret === null) {
        return array(null, 'stub_secret_absent');
    }
    $stubUrl = a51_stub_url();
    if ($stubUrl === null) {
        return array(null, 'stub_not_pinned');
    }
    $allowlist = a51_allowlist();
    if (!a51_nomor_diizinkan($nomor, $allowlist)) {
        return array(null, 'not_allowlisted');
    }
    $urut = $allowlist;
    sort($urut, SORT_STRING);
    $epoch = hash_hmac('sha256', implode('|', array(
        implode(',', $urut), $stubUrl, A51_STUB_IDENTITY,
        (string)A51_STUB_PORT, hash('sha256', $secret),
    )), $pepper);
    return array($epoch, 'ok');
}

function a51_curl_dasar($url) {
    $curl = curl_init($url);
    curl_setopt_array($curl, array(
        CURLOPT_RETURNTRANSFER => true,
        // Proxy dimatikan eksplisit: env proxy tidak boleh membelokkan
        // kiriman loopback ke listener lain.
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
    ));
    if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP')) {
        curl_setopt($curl, CURLOPT_PROTOCOLS, CURLPROTO_HTTP);
    }
    return $curl;
}

// Kirim ke stub terpaku. Hasil: 'sent' (terbukti: HTTP 200 + SUCCESS +
// bukti HMAC rahasia stub terikat nonce+generasi), 'failed' (penolakan
// pasti sebelum/saat gateway: identitas salah, koneksi ditolak, HTTP
// non-200), 'unknown' (timeout/putus/respons tak terbukti: pesan mungkin
// terkirim, tidak boleh dianggap sukses maupun gagal pasti).
function a51_kirim_stub($stubUrl, $secret, $nomor, $otp, $generation) {
    try {
        $nonce = bin2hex(random_bytes(16));
        $curl = a51_curl_dasar('http://127.0.0.1:' . A51_STUB_PORT . '/identity');
        curl_setopt_array($curl, array(
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_HTTPHEADER => array('X-A51-Nonce: ' . $nonce),
        ));
        $body = curl_exec($curl);
        $errno = curl_errno($curl);
        $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $id = is_string($body) ? json_decode($body, true) : null;
        $proof = is_array($id) ? (string)($id['proof'] ?? '') : '';
        $harap = hash_hmac('sha256', $nonce . '|' . A51_STUB_IDENTITY, $secret);
        if ($errno !== 0 || $code !== 200 || !is_array($id)
            || ($id['identity'] ?? '') !== A51_STUB_IDENTITY
            || !hash_equals($harap, $proof)) {
            // Identitas tidak terbukti: POST tidak pernah dikirim.
            return array('failed', 'identity_unproven');
        }
        $nonce2 = bin2hex(random_bytes(16));
        $curl = a51_curl_dasar($stubUrl);
        curl_setopt_array($curl, array(
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'X-A51-Nonce: ' . $nonce2,
                'X-A51-Generation: ' . (int)$generation,
            ),
            CURLOPT_POSTFIELDS => json_encode(array(
                'phone' => $nomor,
                'message' => 'Your OTP: ' . $otp,
            )),
        ));
        $result = curl_exec($curl);
        $errno = curl_errno($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($errno !== 0) {
            // 6/7 = gagal sebelum terkirim; selain itu hasil tak diketahui.
            return ($errno === 6 || $errno === 7)
                ? array('failed', 'connect_failed')
                : array('unknown', 'curl_errno_' . $errno);
        }
        if ($httpCode !== 200) {
            return array('failed', 'http_' . $httpCode);
        }
        $res = is_string($result) ? json_decode($result, true) : null;
        $proof = is_array($res) ? (string)($res['proof'] ?? '') : '';
        $harap = hash_hmac('sha256',
            $nonce2 . '|' . (int)$generation . '|SUCCESS', $secret);
        if (!is_array($res) || ($res['code'] ?? '') !== 'SUCCESS'
            || !hash_equals($harap, $proof)) {
            return array('unknown', 'success_unproven');
        }
        return array('sent', 'proven');
    } catch (Throwable $e) {
        return array('unknown', 'exception');
    }
}

// Finalisasi terikat generasi: hanya baris reserved generasi ini dengan
// hash ini yang berubah. Kalah generasi = 0 baris + metrik, state
// pengganti tidak disentuh.
function a51_finalisasi($conn, $nomor, $generation, $hash, $status) {
    $now = time();
    if ($status === 'sent') {
        $stmt = $conn->prepare(
            "UPDATE member_otp_challenge
             SET status = 'sent', finalized_at = ?
             WHERE nomor = ? AND generation = ? AND status = 'reserved'
               AND otp_hash = ?");
        $stmt->bind_param("isis", $now, $nomor, $generation, $hash);
    } else {
        // failed/unknown: hash dihapus (kode tidak bisa dipakai), jeda
        // dilepas agar bisa minta kode baru; kuota tetap terhitung.
        $stmt = $conn->prepare(
            "UPDATE member_otp_challenge
             SET otp_hash = NULL, status = ?, finalized_at = ?,
                 last_sent_at = 0
             WHERE nomor = ? AND generation = ? AND status = 'reserved'
               AND otp_hash = ?");
        $stmt->bind_param("sisss", $status, $now, $nomor, $generation, $hash);
    }
    $stmt->execute();
    $terkena = $stmt->affected_rows;
    $stmt->close();
    if ($terkena !== 1) {
        a51_metric('finalize_conflict', $nomor, $generation, $status);
    }
    return $terkena === 1;
}

// Invalidasi challenge basi (epoch berubah / admisi dicabut). Hanya
// state belum terminal; baris dan hitungan kuota dipertahankan.
function a51_invalidasi_basi($conn, $nomor) {
    $stmt = $conn->prepare(
        "UPDATE member_otp_challenge
         SET otp_hash = NULL, status = 'stale', finalized_at = ?
         WHERE nomor = ? AND status IN ('reserved', 'sent')");
    $now = time();
    $stmt->bind_param("is", $now, $nomor);
    $stmt->execute();
    $terkena = $stmt->affected_rows;
    $stmt->close();
    return $terkena;
}

function a51_csrf_token() {
    if (empty($_SESSION['a51_csrf'])
        || !is_string($_SESSION['a51_csrf'])
        || strlen($_SESSION['a51_csrf']) < 32) {
        $_SESSION['a51_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['a51_csrf'];
}

function a51_csrf_rotasi() {
    $_SESSION['a51_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['a51_csrf'];
}

// CSRF: token terikat sesi wajib cocok; Origin/Referer bila hadir wajib
// se-host dengan Host request (pertahanan berlapis, token yang utama).
function a51_csrf_valid() {
    $token = (string)($_POST['csrf_token'] ?? '');
    if ($token === '' || empty($_SESSION['a51_csrf'])
        || !hash_equals((string)$_SESSION['a51_csrf'], $token)) {
        return false;
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    foreach (array('HTTP_ORIGIN', 'HTTP_REFERER') as $k) {
        if (!empty($_SERVER[$k])) {
            $p = parse_url((string)$_SERVER[$k]);
            $asal = ($p['host'] ?? '')
                . (isset($p['port']) ? ':' . $p['port'] : '');
            if ($asal === '' || !hash_equals($host, $asal)) {
                return false;
            }
        }
    }
    return true;
}

if (isset($_SESSION['nomor_whatsapp'])) {
    header("Location: index.php");
    exit;
}

$conn = mysqli_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);
if (!$conn) {
    die("Connection failed.");
}

// Bila request mati di tengah kirim (fatal/crash PHP), shutdown handler
// mencoba memfinalisasi reserved generasi ini menjadi unknown, bukan
// membiarkannya aktif diam-diam. Kill paksa proses tidak tertangkap di
// sini; itu ditutup sapuan reserved basi 45 detik.
$a51PendingFinalize = null;
register_shutdown_function(function () use (&$a51PendingFinalize) {
    if ($a51PendingFinalize === null) {
        return;
    }
    $p = $a51PendingFinalize;
    $a51PendingFinalize = null;
    try {
        $c = mysqli_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);
        if ($c) {
            if (a51_finalisasi($c, $p['nomor'], $p['generation'],
                    $p['hash'], 'unknown')) {
                a51_metric('gateway_outcome', $p['nomor'],
                    $p['generation'], 'unknown_shutdown');
            }
            mysqli_close($c);
        }
    } catch (Throwable $e) {
        a51_metric('gateway_outcome', $p['nomor'], $p['generation'],
            'unknown_shutdown_failed');
    }
});

$pesan = '';
if (isset($_POST['submit-otp'])) {
    $nomor = preg_replace('/[^0-9]/', '', (string)($_POST['nomor'] ?? ''));
    if (strpos($nomor, '0') === 0) {
        $nomor = '62' . substr($nomor, 1);
    }
    $pesan = A51_MSG_KIRIM;
    if (!a51_csrf_valid()) {
        a51_metric('csrf_reject', $nomor, 0, 'submit_otp');
    } else {
        // Ikat pending ke sesi ini (diregenerasi + token CSRF dirotasi)
        // apa pun hasil kirimnya, agar kode terkirim sebelumnya tetap
        // bisa dimasukkan dari form hasil render berikutnya.
        if (preg_match('/^62\d{8,13}$/', $nomor)) {
            session_regenerate_id(true);
            $_SESSION['otp_pending_nomor'] = $nomor;
            a51_csrf_rotasi();
        }
        list($epoch, $alasan) = a51_admisi($conn, $nomor);
        if ($epoch === null) {
            a51_metric('admission_denied_send', $nomor, 0, $alasan);
        } elseif (preg_match('/^62\d{8,13}$/', $nomor)) {
            $pepper = a51_pepper();
            $secret = a51_stub_secret();
            $stubUrl = a51_stub_url();
            try {
                $stmt = $conn->prepare(
                    "SELECT id_pelanggan FROM pelanggan WHERE no_hp = ? LIMIT 1");
                $stmt->bind_param("s", $nomor);
                $stmt->execute();
                $terdaftar = $stmt->get_result()->num_rows > 0;
                $stmt->close();
                if ($terdaftar) {
                    $otp = (string)random_int(100000, 999999);
                    $hash = a51_hash_otp($nomor, $otp, $pepper);
                    $now = time();
                    $generation = 0;
                    $bolehKirim = false;
                    $conn->begin_transaction();
                    try {
                        $stmt = $conn->prepare(
                            "INSERT INTO member_otp_challenge (nomor, status)
                             VALUES (?, 'none')
                             ON DUPLICATE KEY UPDATE nomor = VALUES(nomor)");
                        $stmt->bind_param("s", $nomor);
                        $stmt->execute();
                        $stmt->close();
                        $stmt = $conn->prepare(
                            "SELECT status, generation, reserved_at,
                                    last_sent_at, send_window_start, send_count
                             FROM member_otp_challenge WHERE nomor = ?
                             FOR UPDATE");
                        $stmt->bind_param("s", $nomor);
                        $stmt->execute();
                        $row = $stmt->get_result()->fetch_assoc();
                        $stmt->close();
                        if ($row['status'] === 'reserved'
                            && (int)$row['reserved_at'] > 0
                            && $now - (int)$row['reserved_at']
                                > A51_RESERVED_STALE_DETIK) {
                            a51_metric('reserved_stale_swept', $nomor,
                                (int)$row['generation'], 'superseded');
                        }
                        $windowStart = (int)$row['send_window_start'];
                        $sendCount = (int)$row['send_count'];
                        if ($windowStart <= $now - A51_JENDELA_KIRIM) {
                            $windowStart = $now;
                            $sendCount = 0;
                        }
                        $jeda = (int)$row['last_sent_at'] > 0
                            && ($now - (int)$row['last_sent_at'])
                                < A51_JEDA_KIRIM;
                        if (!$jeda && $sendCount < A51_MAKS_KIRIM) {
                            $expires = $now + A51_OTP_TTL;
                            $sendCount++;
                            $generation = (int)$row['generation'] + 1;
                            $stmt = $conn->prepare(
                                "UPDATE member_otp_challenge
                                 SET otp_hash = ?, status = 'reserved',
                                     generation = ?, config_epoch = ?,
                                     created_at = ?, expires_at = ?,
                                     attempts = 0, last_sent_at = ?,
                                     reserved_at = ?, finalized_at = 0,
                                     send_window_start = ?, send_count = ?
                                 WHERE nomor = ?");
                            $stmt->bind_param("sisiiiiiis", $hash,
                                $generation, $epoch, $now, $expires, $now,
                                $now, $windowStart, $sendCount, $nomor);
                            $stmt->execute();
                            $bolehKirim = $stmt->affected_rows === 1;
                            $stmt->close();
                        } else {
                            $stmt = $conn->prepare(
                                "UPDATE member_otp_challenge
                                 SET send_window_start = ?, send_count = ?
                                 WHERE nomor = ?");
                            $stmt->bind_param("iis", $windowStart,
                                $sendCount, $nomor);
                            $stmt->execute();
                            $stmt->close();
                            a51_metric('send_throttled', $nomor,
                                (int)$row['generation'],
                                $jeda ? 'cooldown' : 'quota');
                        }
                        $conn->commit();
                    } catch (Throwable $e) {
                        $conn->rollback();
                        throw $e;
                    }
                    if ($bolehKirim) {
                        a51_metric('reserved', $nomor, $generation, 'ok');
                        $a51PendingFinalize = array(
                            'nomor' => $nomor,
                            'generation' => $generation,
                            'hash' => $hash,
                        );
                        list($outcome, $sebab) = a51_kirim_stub(
                            $stubUrl, $secret, $nomor, $otp, $generation);
                        $final = a51_finalisasi($conn, $nomor, $generation,
                            $hash, $outcome);
                        $a51PendingFinalize = null;
                        a51_metric('gateway_outcome', $nomor, $generation,
                            $outcome . '_' . $sebab
                            . ($final ? '' : '_unfinalized'));
                    }
                }
            } catch (Throwable $e) {
                // Generik ke respons; kegagalan operasional tercatat
                // teredaksi, tidak ditelan diam-diam.
                a51_metric('send_exception', $nomor, 0,
                    get_class($e));
                $pesan = A51_MSG_KIRIM;
            }
        }
    }
} elseif (isset($_POST['submit-login'])) {
    $otpInput = preg_replace('/[^0-9]/', '', (string)($_POST['otp'] ?? ''));
    $nomor = (string)($_SESSION['otp_pending_nomor'] ?? '');
    $pesan = A51_MSG_GAGAL;
    if (!a51_csrf_valid()) {
        a51_metric('csrf_reject', $nomor, 0, 'submit_login');
    } elseif ($nomor !== '' && $otpInput !== '') {
        // Admisi staging eksplisit saat verifikasi: allowlist/stub/
        // pepper/skema dicabut atau berubah = challenge basi, walau
        // kodenya benar. Skema invalid: tanpa tulis DB sama sekali.
        list($epoch, $alasan) = a51_admisi($conn, $nomor);
        if ($epoch === null) {
            a51_metric('admission_denied_verify', $nomor, 0, $alasan);
            if ($alasan !== 'schema_invalid') {
                try {
                    if (a51_invalidasi_basi($conn, $nomor) > 0) {
                        a51_metric('challenge_stale', $nomor, 0, $alasan);
                    }
                } catch (Throwable $e) {
                    a51_metric('challenge_stale', $nomor, 0,
                        'invalidate_failed');
                }
            }
        } else {
            $pepper = a51_pepper();
            try {
                $now = time();
                $sukses = false;
                $conn->begin_transaction();
                try {
                    $stmt = $conn->prepare(
                        "SELECT otp_hash, status, generation, config_epoch,
                                expires_at, attempts, reserved_at
                         FROM member_otp_challenge WHERE nomor = ?
                         FOR UPDATE");
                    $stmt->bind_param("s", $nomor);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    if ($row && $row['status'] === 'reserved'
                        && (int)$row['reserved_at'] > 0
                        && $now - (int)$row['reserved_at']
                            > A51_RESERVED_STALE_DETIK) {
                        // Reserved ditinggal crash/timeout finalisasi:
                        // sapu menjadi unknown, jangan biarkan aktif.
                        $stmt = $conn->prepare(
                            "UPDATE member_otp_challenge
                             SET otp_hash = NULL, status = 'unknown',
                                 finalized_at = ?, last_sent_at = 0
                             WHERE nomor = ? AND generation = ?
                               AND status = 'reserved'");
                        $stmt->bind_param("isi", $now, $nomor,
                            $row['generation']);
                        $stmt->execute();
                        $stmt->close();
                        a51_metric('reserved_stale_swept', $nomor,
                            (int)$row['generation'], 'verify');
                        $row['status'] = 'unknown';
                    }
                    if ($row && $row['status'] === 'sent'
                        && is_string($row['otp_hash'])) {
                        if (!is_string($row['config_epoch'])
                            || !hash_equals($epoch, $row['config_epoch'])) {
                            $stmt = $conn->prepare(
                                "UPDATE member_otp_challenge
                                 SET otp_hash = NULL, status = 'stale',
                                     finalized_at = ?
                                 WHERE nomor = ? AND generation = ?
                                   AND status = 'sent' AND otp_hash = ?");
                            $stmt->bind_param("isis", $now, $nomor,
                                $row['generation'], $row['otp_hash']);
                            $stmt->execute();
                            $stmt->close();
                            a51_metric('challenge_stale', $nomor,
                                (int)$row['generation'], 'epoch_changed');
                        } elseif ($now > (int)$row['expires_at']) {
                            $stmt = $conn->prepare(
                                "UPDATE member_otp_challenge
                                 SET otp_hash = NULL, status = 'expired'
                                 WHERE nomor = ? AND generation = ?
                                   AND status = 'sent' AND otp_hash = ?");
                            $stmt->bind_param("sis", $nomor,
                                $row['generation'], $row['otp_hash']);
                            $stmt->execute();
                            $stmt->close();
                        } elseif (hash_equals($row['otp_hash'],
                                a51_hash_otp($nomor, $otpInput, $pepper))) {
                            // Konsumsi atomik tepat satu, terikat
                            // generasi + epoch yang baru divalidasi.
                            $stmt = $conn->prepare(
                                "UPDATE member_otp_challenge
                                 SET otp_hash = NULL, status = 'consumed',
                                     finalized_at = ?
                                 WHERE nomor = ? AND generation = ?
                                   AND status = 'sent' AND otp_hash = ?
                                   AND config_epoch = ?");
                            $stmt->bind_param("isiss", $now, $nomor,
                                $row['generation'], $row['otp_hash'],
                                $epoch);
                            $stmt->execute();
                            $sukses = $stmt->affected_rows === 1;
                            $stmt->close();
                            a51_metric('verify', $nomor,
                                (int)$row['generation'],
                                $sukses ? 'consumed' : 'consume_conflict');
                        } else {
                            $attempts = (int)$row['attempts'] + 1;
                            if ($attempts >= A51_MAKS_GAGAL) {
                                $stmt = $conn->prepare(
                                    "UPDATE member_otp_challenge
                                     SET otp_hash = NULL, status = 'locked',
                                         attempts = ?
                                     WHERE nomor = ? AND generation = ?
                                       AND status = 'sent'
                                       AND otp_hash = ?");
                            } else {
                                $stmt = $conn->prepare(
                                    "UPDATE member_otp_challenge
                                     SET attempts = ?
                                     WHERE nomor = ? AND generation = ?
                                       AND status = 'sent'
                                       AND otp_hash = ?");
                            }
                            $stmt->bind_param("isis", $attempts, $nomor,
                                $row['generation'], $row['otp_hash']);
                            $stmt->execute();
                            $stmt->close();
                        }
                    }
                    $conn->commit();
                } catch (Throwable $e) {
                    $conn->rollback();
                    throw $e;
                }
                if ($sukses) {
                    session_regenerate_id(true);
                    unset($_SESSION['otp_pending_nomor']);
                    $_SESSION['nomor_whatsapp'] = $nomor;
                    a51_csrf_rotasi();
                    mysqli_close($conn);
                    header("Location: index.php");
                    exit;
                }
            } catch (Throwable $e) {
                a51_metric('verify_exception', $nomor, 0, get_class($e));
                $pesan = A51_MSG_GAGAL;
            }
        }
    }
}

mysqli_close($conn);
$a51Csrf = a51_csrf_token();
?>
<!DOCTYPE html>
<html>
<head>
    <title>Login | WARGANET</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        body { font-family: Arial, sans-serif; background-color: #f2f2f2; text-align: center; margin: 0; padding: 0; }
        form { max-width: 400px; margin: 0 auto; padding: 20px; background-color: #fff; border-radius: 10px; box-shadow: 0 0 10px rgba(0,0,0,0.1); }
        label { display: block; margin-bottom: 10px; }
        input[type="text"] { width: calc(100% - 21px); padding: 10px; margin-bottom: 0; border: 1px solid #ccc; border-radius: 5px; }
        button[type="submit"] { display: block; width: 100%; padding: 10px; background-color: black; color: #fff; border: none; border-radius: 4px; cursor: pointer; }
        button[type="submit"]:hover { background-color: grey; }
        button[name="submit-login"] { margin-top: 10px; }
        @media (max-width: 480px) { form { padding: 10px; } }
    </style>
</head>
<body>
    <div class="container">
        <div class="logo"><img src="/img/logo.png" alt="Logo"></div>
    <?php if ($pesan !== ''): ?>
        <script>Swal.fire({icon: 'info', title: 'Info', text: <?php echo json_encode($pesan); ?>});</script>
    <?php endif; ?>
    <form method="post" action="">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($a51Csrf, ENT_QUOTES, 'UTF-8'); ?>">
        <label for="nomor"></label>
        <div style="display: flex;">
            <input type="text" name="nomor" id="nomor" required placeholder="Phone" value="<?php echo isset($_SESSION['otp_pending_nomor']) ? htmlspecialchars($_SESSION['otp_pending_nomor'], ENT_QUOTES, 'UTF-8') : ''; ?>" onblur="validatePhoneNumber()">
            <button type="submit" name="submit-otp" style="margin-left: 10px;">Request OTP</button>
        </div>
        <label for="otp"></label>
        <input type="text" name="otp" id="otp" placeholder="Kode OTP">
        <button type="submit" name="submit-login">Login</button>
    </form>
     <script>
        function validatePhoneNumber() {
            var nomorInput = document.getElementById("nomor");
            if (nomorInput.value.startsWith("0")) {
                Swal.fire({icon: 'error', title: 'Format nomor hp salah!', text: 'Contoh: 628123456789'});
                nomorInput.value = "";
                nomorInput.focus();
            }
        }
    </script>
</body>
</html>
