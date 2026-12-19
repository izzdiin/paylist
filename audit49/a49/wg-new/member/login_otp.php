<?php
// Audit49 (staging): alihan Audit48 produksi ke gateway internal wawarga
// (pola OTP mitra/tarik_saldo.php). Perbaikan invariant OTP:
// - sesi login TIDAK diberikan saat minta OTP (kunci pending terpisah);
// - OTP terikat nomor pending di sesi, berlaku 300 detik, sekali pakai
//   (baris dihapus sesudah sukses/kedaluwarsa/batas percobaan);
// - rate limit: jeda kirim 60 detik per nomor, maks 3 kirim/15 menit
//   per sesi, maks 5 verifikasi gagal lalu OTP dibatalkan;
// - OTP tidak ditulis ke respons, log, atau tabel report.
session_start();
require_once('../db_config.php');

function a49_wa_gateway_url() {
    $env = getenv('A49_WA_GATEWAY_URL');
    if (is_string($env) && preg_match('#^http://127\.0\.0\.1:\d+/send/message$#', $env)) {
        return $env;
    }
    return 'https://wawarga.netter.my.id/send/message';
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
    $stmt = $conn->prepare("SELECT id_pelanggan FROM pelanggan WHERE no_hp = ? LIMIT 1");
    $stmt->bind_param("s", $nomor);
    $stmt->execute();
    $ada = $stmt->get_result()->num_rows > 0;
    if (!$ada) {
        $pesan = 'Nomor HP tidak terdaftar sebagai pelanggan.';
    } else {
        $kirim = $_SESSION['otp_kirim'] ?? array();
        $kirim = array_values(array_filter($kirim, function ($t) { return $t > time() - 900; }));
        $stmt = $conn->prepare("SELECT waktu FROM otp WHERE nomor = ? ORDER BY waktu DESC LIMIT 1");
        $stmt->bind_param("s", $nomor);
        $stmt->execute();
        $rowOtp = $stmt->get_result()->fetch_assoc();
        if (count($kirim) >= 3) {
            $pesan = 'Terlalu banyak permintaan OTP. Coba lagi nanti.';
        } elseif ($rowOtp && (time() - (int)$rowOtp['waktu']) < 60) {
            $pesan = 'Tunggu 60 detik sebelum meminta OTP lagi.';
        } else {
            $otp = random_int(10000, 99999);
            $waktu = time();
            $stmt = $conn->prepare("DELETE FROM otp WHERE nomor = ?");
            $stmt->bind_param("s", $nomor);
            $stmt->execute();
            $stmt = $conn->prepare("INSERT INTO otp (nomor, otp, waktu) VALUES (?, ?, ?)");
            $stmt->bind_param("sii", $nomor, $otp, $waktu);
            $stmt->execute();
            $_SESSION['otp_pending_nomor'] = $nomor;
            $_SESSION['otp_gagal'] = 0;
            $kirim[] = time();
            $_SESSION['otp_kirim'] = $kirim;

            $curl = curl_init();
            curl_setopt_array($curl, array(
                CURLOPT_URL => a49_wa_gateway_url(),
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
            if ($httpCode === 200 && is_array($res) && ($res['code'] ?? '') === 'SUCCESS') {
                $pesan = 'Berhasil mengirim kode OTP.';
            } else {
                // OTP tetap berlaku untuk retry kirim sesudah jeda; tidak
                // diekspos di respons.
                $pesan = 'Gagal mengirim OTP.';
            }
        }
    }
} elseif (isset($_POST['submit-login'])) {
    $otpInput = preg_replace('/[^0-9]/', '', (string)($_POST['otp'] ?? ''));
    $nomor = $_SESSION['otp_pending_nomor'] ?? '';
    if ($nomor === '') {
        $pesan = 'Minta kode OTP terlebih dahulu.';
    } else {
        $stmt = $conn->prepare("SELECT otp, waktu FROM otp WHERE nomor = ? LIMIT 1");
        $stmt->bind_param("s", $nomor);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) {
            $pesan = 'OTP salah.';
        } elseif (time() - (int)$row['waktu'] > 300) {
            $stmt = $conn->prepare("DELETE FROM otp WHERE nomor = ?");
            $stmt->bind_param("s", $nomor);
            $stmt->execute();
            unset($_SESSION['otp_pending_nomor']);
            $pesan = 'OTP Expired.';
        } elseif (hash_equals((string)$row['otp'], $otpInput)) {
            $stmt = $conn->prepare("DELETE FROM otp WHERE nomor = ?");
            $stmt->bind_param("s", $nomor);
            $stmt->execute();
            unset($_SESSION['otp_pending_nomor'], $_SESSION['otp_gagal'], $_SESSION['otp_kirim']);
            $_SESSION['nomor_whatsapp'] = $nomor;
            header("Location: index.php");
            exit;
        } else {
            $_SESSION['otp_gagal'] = (int)($_SESSION['otp_gagal'] ?? 0) + 1;
            if ($_SESSION['otp_gagal'] >= 5) {
                $stmt = $conn->prepare("DELETE FROM otp WHERE nomor = ?");
                $stmt->bind_param("s", $nomor);
                $stmt->execute();
                unset($_SESSION['otp_pending_nomor'], $_SESSION['otp_gagal']);
                $pesan = 'Terlalu banyak percobaan. Minta kode OTP baru.';
            } else {
                $pesan = 'OTP salah.';
            }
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
