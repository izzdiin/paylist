<?php
// Audit50 (staging warganet): perbaikan P1 konkurensi OTP Audit49.
// - Challenge member di tabel khusus member_otp_challenge (tabel otp lama
//   milik mitra tidak disentuh): OTP hanya disimpan sebagai HMAC-SHA256
//   ber-pepper env, tidak pernah plaintext di DB/respons/log/report.
// - Kirim & verifikasi diserialkan per penerima: transaksi + baris
//   challenge SELECT ... FOR UPDATE; cek jeda/kuota, penggantian hash,
//   increment attempts, dan konsumsi terjadi di dalam lock yang sama.
// - Konsumsi atomik tepat satu: UPDATE bersyarat status+hash dan
//   affected_rows wajib tepat 1, kalau tidak login ditolak generik.
// - Attempts (maks 5) dan kuota kirim (maks 3/15 menit, jeda 60 detik)
//   persisten per nomor di baris challenge, mengikat semua sesi.
// - Sesi diregenerasi saat pending diikat dan saat login sukses.
// - Respons kirim/verifikasi generik (tidak membedakan nomor tak
//   terdaftar, jeda, kuota habis, gateway gagal, kode salah/kedaluwarsa).
// - TANPA fallback gateway live: hanya stub loopback eksplisit dari env
//   yang identitasnya terverifikasi; env absen/salah = fail-closed.
//   Penerima juga terpaku allowlist fixture env; di luar itu tidak ada
//   challenge dibuat dan tidak ada kiriman keluar.
$a50SessDir = getenv('A50_SESSION_SAVE_PATH');
if (is_string($a50SessDir)
    && preg_match('#^/tmp/a50-sess-[a-z0-9]{8,32}$#', $a50SessDir)
    && is_dir($a50SessDir)) {
    session_save_path($a50SessDir);
}
session_start(array(
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
));
require_once('../db_config.php');

define('A50_MSG_KIRIM', 'Jika nomor terdaftar, kode OTP akan dikirim ke WhatsApp nomor tersebut.');
define('A50_MSG_GAGAL', 'Kode OTP tidak valid atau sudah kedaluwarsa. Minta kode baru.');
define('A50_OTP_TTL', 300);
define('A50_JEDA_KIRIM', 60);
define('A50_MAKS_KIRIM', 3);
define('A50_JENDELA_KIRIM', 900);
define('A50_MAKS_GAGAL', 5);
define('A50_STUB_IDENTITY', 'PAYLIST-WA-STUB-IDENTITY-v1');

function a50_pepper() {
    $p = getenv('A50_OTP_PEPPER');
    return (is_string($p) && strlen($p) >= 32) ? $p : null;
}

function a50_hash_otp($nomor, $otp, $pepper) {
    return hash_hmac('sha256', $nomor . ':' . $otp, $pepper);
}

// Hanya stub loopback eksplisit; URL live/lain ditolak (null = fail-closed).
function a50_stub_url() {
    $env = getenv('A50_WA_GATEWAY_URL');
    if (is_string($env)
        && preg_match('#^http://127\.0\.0\.1:(\d{2,5})/send/message$#', $env, $m)
        && (int)$m[1] >= 1024 && (int)$m[1] <= 65535) {
        return $env;
    }
    return null;
}

function a50_nomor_diizinkan($nomor) {
    $env = getenv('A50_OTP_ALLOWED_NUMBERS');
    if (!is_string($env) || trim($env) === '') {
        return false;
    }
    foreach (explode(',', $env) as $n) {
        if (hash_equals(trim($n), $nomor)) {
            return true;
        }
    }
    return false;
}

// Identitas stub wajib cocok sebelum POST apa pun.
function a50_stub_identity_ok($stubUrl) {
    $parts = parse_url($stubUrl);
    $identityUrl = 'http://127.0.0.1:' . $parts['port'] . '/identity';
    $curl = curl_init($identityUrl);
    curl_setopt_array($curl, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 3,
    ));
    $body = curl_exec($curl);
    $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return $code === 200 && is_string($body)
        && hash_equals(A50_STUB_IDENTITY, trim($body));
}

function a50_kirim_stub($stubUrl, $nomor, $otp) {
    if (!a50_stub_identity_ok($stubUrl)) {
        return false;
    }
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => $stubUrl,
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
        CURLOPT_POSTFIELDS => json_encode(array(
            'phone' => $nomor,
            'message' => 'Your OTP: ' . $otp,
        )),
    ));
    $result = curl_exec($curl);
    $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $res = is_string($result) ? json_decode($result, true) : null;
    return $httpCode === 200 && is_array($res)
        && ($res['code'] ?? '') === 'SUCCESS';
}

if (isset($_SESSION['nomor_whatsapp'])) {
    header("Location: index.php");
    exit;
}

$conn = mysqli_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);
if (!$conn) {
    die("Connection failed.");
}

$pesan = '';
if (isset($_POST['submit-otp'])) {
    $nomor = preg_replace('/[^0-9]/', '', (string)($_POST['nomor'] ?? ''));
    if (strpos($nomor, '0') === 0) {
        $nomor = '62' . substr($nomor, 1);
    }
    $pesan = A50_MSG_KIRIM;
    // Ikat pending ke sesi ini (diregenerasi) apa pun hasil kirimnya,
    // agar kode yang sudah terkirim sebelumnya tetap bisa dimasukkan.
    if (preg_match('/^62\d{8,13}$/', $nomor)) {
        session_regenerate_id(true);
        $_SESSION['otp_pending_nomor'] = $nomor;
    }
    $pepper = a50_pepper();
    $stubUrl = a50_stub_url();
    if ($pepper !== null && $stubUrl !== null
        && preg_match('/^62\d{8,13}$/', $nomor)
        && a50_nomor_diizinkan($nomor)) {
        try {
            $stmt = $conn->prepare(
                "SELECT id_pelanggan FROM pelanggan WHERE no_hp = ? LIMIT 1");
            $stmt->bind_param("s", $nomor);
            $stmt->execute();
            $terdaftar = $stmt->get_result()->num_rows > 0;
            $stmt->close();
            if ($terdaftar) {
                $otp = (string)random_int(100000, 999999);
                $hash = a50_hash_otp($nomor, $otp, $pepper);
                $now = time();
                $bolehKirim = false;
                $conn->begin_transaction();
                try {
                    // Pastikan baris challenge ada, lalu kunci barisnya:
                    // seluruh cek jeda/kuota + ganti hash atomik per nomor.
                    $stmt = $conn->prepare(
                        "INSERT INTO member_otp_challenge (nomor, status)
                         VALUES (?, 'none')
                         ON DUPLICATE KEY UPDATE nomor = VALUES(nomor)");
                    $stmt->bind_param("s", $nomor);
                    $stmt->execute();
                    $stmt->close();
                    $stmt = $conn->prepare(
                        "SELECT status, attempts, last_sent_at,
                                send_window_start, send_count
                         FROM member_otp_challenge WHERE nomor = ?
                         FOR UPDATE");
                    $stmt->bind_param("s", $nomor);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    $windowStart = (int)$row['send_window_start'];
                    $sendCount = (int)$row['send_count'];
                    if ($windowStart <= $now - A50_JENDELA_KIRIM) {
                        $windowStart = $now;
                        $sendCount = 0;
                    }
                    $jeda = (int)$row['last_sent_at'] > 0
                        && ($now - (int)$row['last_sent_at']) < A50_JEDA_KIRIM;
                    if (!$jeda && $sendCount < A50_MAKS_KIRIM) {
                        $expires = $now + A50_OTP_TTL;
                        $sendCount++;
                        $stmt = $conn->prepare(
                            "UPDATE member_otp_challenge
                             SET otp_hash = ?, status = 'active',
                                 created_at = ?, expires_at = ?,
                                 attempts = 0, last_sent_at = ?,
                                 send_window_start = ?, send_count = ?
                             WHERE nomor = ?");
                        $stmt->bind_param("siiiiis", $hash, $now, $expires,
                            $now, $windowStart, $sendCount, $nomor);
                        $stmt->execute();
                        $bolehKirim = $stmt->affected_rows === 1;
                        $stmt->close();
                    } else {
                        // Persist reset jendela walau kirim ditolak.
                        $stmt = $conn->prepare(
                            "UPDATE member_otp_challenge
                             SET send_window_start = ?, send_count = ?
                             WHERE nomor = ?");
                        $stmt->bind_param("iis", $windowStart, $sendCount, $nomor);
                        $stmt->execute();
                        $stmt->close();
                    }
                    $conn->commit();
                } catch (Throwable $e) {
                    $conn->rollback();
                    throw $e;
                }
                if ($bolehKirim) {
                    // Kirim di luar lock DB; challenge sudah ter-reserve
                    // atomik sehingga resend konkuren kena jeda/kuota.
                    if (!a50_kirim_stub($stubUrl, $nomor, $otp)) {
                        // Gateway gagal: batalkan challenge ini saja
                        // (bersyarat hash, tidak menyentuh challenge
                        // pengganti), jeda dilepas agar bisa retry;
                        // kuota kirim tetap terhitung.
                        $stmt = $conn->prepare(
                            "UPDATE member_otp_challenge
                             SET otp_hash = NULL, status = 'failed',
                                 last_sent_at = 0
                             WHERE nomor = ? AND status = 'active'
                               AND otp_hash = ?");
                        $stmt->bind_param("ss", $nomor, $hash);
                        $stmt->execute();
                        $stmt->close();
                    }
                }
            }
        } catch (Throwable $e) {
            // Generik: rincian error tidak diekspos ke respons.
            $pesan = A50_MSG_KIRIM;
        }
    }
} elseif (isset($_POST['submit-login'])) {
    $otpInput = preg_replace('/[^0-9]/', '', (string)($_POST['otp'] ?? ''));
    $nomor = (string)($_SESSION['otp_pending_nomor'] ?? '');
    $pesan = A50_MSG_GAGAL;
    $pepper = a50_pepper();
    if ($pepper !== null && $nomor !== '' && $otpInput !== '') {
        try {
            $now = time();
            $sukses = false;
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare(
                    "SELECT otp_hash, status, expires_at, attempts
                     FROM member_otp_challenge WHERE nomor = ?
                     FOR UPDATE");
                $stmt->bind_param("s", $nomor);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row && $row['status'] === 'active'
                    && is_string($row['otp_hash'])) {
                    if ($now > (int)$row['expires_at']) {
                        $stmt = $conn->prepare(
                            "UPDATE member_otp_challenge
                             SET otp_hash = NULL, status = 'expired'
                             WHERE nomor = ? AND status = 'active'
                               AND otp_hash = ?");
                        $stmt->bind_param("ss", $nomor, $row['otp_hash']);
                        $stmt->execute();
                        $stmt->close();
                    } elseif (hash_equals($row['otp_hash'],
                            a50_hash_otp($nomor, $otpInput, $pepper))) {
                        // Konsumsi atomik tepat satu: hanya pemenang
                        // lock yang affected_rows-nya 1.
                        $stmt = $conn->prepare(
                            "UPDATE member_otp_challenge
                             SET otp_hash = NULL, status = 'consumed'
                             WHERE nomor = ? AND status = 'active'
                               AND otp_hash = ?");
                        $stmt->bind_param("ss", $nomor, $row['otp_hash']);
                        $stmt->execute();
                        $sukses = $stmt->affected_rows === 1;
                        $stmt->close();
                    } else {
                        $attempts = (int)$row['attempts'] + 1;
                        if ($attempts >= A50_MAKS_GAGAL) {
                            $stmt = $conn->prepare(
                                "UPDATE member_otp_challenge
                                 SET otp_hash = NULL, status = 'locked',
                                     attempts = ?
                                 WHERE nomor = ? AND status = 'active'
                                   AND otp_hash = ?");
                            $stmt->bind_param("iss", $attempts, $nomor,
                                $row['otp_hash']);
                        } else {
                            $stmt = $conn->prepare(
                                "UPDATE member_otp_challenge
                                 SET attempts = ?
                                 WHERE nomor = ? AND status = 'active'
                                   AND otp_hash = ?");
                            $stmt->bind_param("iss", $attempts, $nomor,
                                $row['otp_hash']);
                        }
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
                mysqli_close($conn);
                header("Location: index.php");
                exit;
            }
        } catch (Throwable $e) {
            $pesan = A50_MSG_GAGAL;
        }
    }
}

mysqli_close($conn);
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
