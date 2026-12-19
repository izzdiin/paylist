<?php
session_start();
require_once '../db_config.php';
require_once '../functions/router_scope.php';
require_once '../functions/audit.php';

function generateRandomPassword($length) {
    $characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $password = '';
    
    for ($i = 0; $i < $length; $i++) {
        $password .= $characters[mt_rand(0, strlen($characters)-1)];
    }

    return $password;
}

// Kode bayar sudah tidak dipakai (dihapus 24 Okt 2026): perhitungan kode bayar lama dibuang.

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Audit73: endpoint publik ini sebelumnya tanpa captcha dan
    // tanpa caller UI. Kini gerbang yang sama dengan
    // regist/index.php: sesi terautentikasi atau reCAPTCHA valid
    // (field g-recaptcha-response). Signup publik lewat index.php
    // tidak berubah.
    $regGate = rs_registrationCaptchaOrSession(
        $conn, $_SESSION['username'] ?? null, $_POST['g-recaptcha-response'] ?? null);
    if (!$regGate['ok']) {
        http_response_code(422);
        echo $regGate['error'];
        $conn->close();
        exit();
    }

    // Ambil nilai dari formulir
    $nama = $_POST["nama"] ?? '';
    $alamat = $_POST["alamat"] ?? '';
    $email = $_POST["email"] ?? '';
    $no_hp = rs_registrationNormalizePhone($_POST["no_hp"] ?? null);
    if ($no_hp === null) {
        http_response_code(422);
        echo "Nomor HP tidak valid.";
        $conn->close();
        exit();
    }
    $layanan = $_POST["layanan"] ?? null;
    $password = generateRandomPassword(5);
    // Audit73: ID tidak lagi acak di luar transaksi; dialokasikan
    // MAX+1 FOR UPDATE di dalam lock+transaksi di bawah.

    // Audit71 item 3: router/tenant terverifikasi dari sesi/pelanggan
    // lewat helper bersama kedua caller registrasi. Unknown/ambigu
    // ditolak sebelum INSERT; tidak ada fallback '__default__' atau
    // merchant lain secara diam-diam, dan baris lama tidak di-backfill.
    $regRouterCheck = rs_verifiedRegistrationRouter(
        $conn, $regGate['authenticated'] ? ($_SESSION['username'] ?? null) : null,
        $_SESSION['router_name'] ?? null, $_POST["router"] ?? null);
    if (!$regRouterCheck['ok']) {
        http_response_code(422);
        echo $regRouterCheck['error'];
        $conn->close();
        exit();
    }
    $router = $regRouterCheck['router'];

    // Audit73: paket/harga terotorisasi server-side, sama persis
    // regist/index.php. Tampered/unknown/negatif ditolak 422
    // sebelum INSERT; nilai DB adalah nilai server, bukan POST.
    $regPlan = rs_registrationPlanPrice(
        $conn, $layanan, $regRouterCheck['scope'],
        $_POST["tagihan"] ?? null, $_POST["biaya_instalasi"] ?? null);
    if (!$regPlan['ok']) {
        http_response_code(422);
        echo $regPlan['error'];
        $conn->close();
        exit();
    }
    $layanan = $regPlan['layanan'];
    $tagihan = $regPlan['tagihan'];
    $biaya_instalasi = $regPlan['biaya_instalasi'];

    $sqlPelanggan = "INSERT INTO pelanggan (id_pelanggan, password, nama_pelanggan, alamat, email, no_hp, layanan, tanggal_pemasangan, tagihan, poin, masa_aktif, router)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, 0, 0, ?)";
    // Proforma mewarisi router terverifikasi yang sama dengan
    // pelanggan, agar snapshot merchant alokasi invoice adalah tenant
    // registrasi ini — bukan NULL yang jatuh ke '__default__'.
    $sqlProforma = "INSERT INTO proforma (id_pelanggan, nama_pelanggan, layanan, tagihan, biaya_instalasi, tanggal_terbit, router)
            VALUES (?, ?, ?, ?, ?, NOW(), ?)";

    // Audit72: insert pelanggan+proforma atomik. Setiap langkah
    // diperiksa eksplisit (begin/prepare/bind/execute/affected/commit)
    // karena mysqli mode non-strict mengembalikan false tanpa
    // exception; kegagalan di tengah wajib rollback keduanya, tidak
    // boleh ter-commit pelanggan tanpa proforma atau sebaliknya.
    $proformaBaruId = 0;
    $id_pelanggan = null;
    $regLockHeld = false;
    try {
        if (!rs_registrationAcquireLock($conn)) {
            throw new RuntimeException('Registrasi sedang diproses, coba lagi sesaat lagi.');
        }
        $regLockHeld = true;
        if ($conn->begin_transaction() === false) {
            throw new RuntimeException('begin_transaction gagal: ' . $conn->error);
        }
        if (rs_registrationPhoneExists($conn, $no_hp)) {
            throw new DomainException('Nomor hp yang coba anda masukkan sudah terdaftar');
        }
        $id_pelanggan = rs_registrationNextCustomerId($conn);
        rs_stmt_insert_or_throw($conn, $sqlPelanggan, 'sssssssss',
            [$id_pelanggan, $password, $nama, $alamat, $email, $no_hp, $layanan, $tagihan, $router],
            'pelanggan');
        $proformaBaruId = rs_stmt_insert_or_throw($conn, $sqlProforma, 'ssssss',
            [$id_pelanggan, $nama, $layanan, $tagihan, $biaya_instalasi, $router],
            'proforma');
        if ($proformaBaruId <= 0) {
            throw new RuntimeException('Insert proforma tanpa id baru');
        }
        if ($conn->commit() === false) {
            throw new RuntimeException('commit gagal: ' . $conn->error);
        }
    } catch (DomainException $e) {
        $conn->rollback();
        http_response_code(422);
        echo $e->getMessage();
        $conn->close();
        exit();
    } catch (Throwable $e) {
        $conn->rollback();
        http_response_code(500);
        echo "Error: " . $e->getMessage();
        $conn->close();
        exit();
    } finally {
        if ($regLockHeld) {
            rs_registrationReleaseLock($conn);
        }
    }

    // Sesudah commit: alokasi kode + audit best-effort. Kegagalannya
    // tidak menggagalkan registrasi yang sudah ter-commit dan tidak
    // memicu rollback semu atas data yang sudah sah.
    // Lahir saat terbit (perbaikan alokasi kode unik opsi D,
    // 29 Nov 2026): pesan kode unik untuk proforma yang baru
    // dibuat. Dijalankan SESUDAH commit agar hook kode-birth
    // (yang membuka transaksinya sendiri) tidak mengganggu
    // transaksi registrasi. Best-effort — kegagalan alokasi tidak
    // menggagalkan registrasi; kode bisa lahir belakangan lewat
    // jaring pengaman di halaman bayar.
    if (!empty($proformaBaruId)) {
        try {
            require_once(__DIR__ . '/../bayarQR/qris_match.php');
            $alokasiKode = qris_alokasi_kode_unik($conn, (int)$proformaBaruId);
            if (!empty($alokasiKode['lahir']) && !empty($alokasiKode['kode'])) {
                try {
                    qris_kode_birth_rematch($conn, (int)$proformaBaruId, (int)$alokasiKode['kode']);
                } catch (Throwable $e) {
                    error_log('C2 kode-birth hook gagal (proforma ' . $proformaBaruId . '): ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            error_log('Alokasi kode unik gagal (proforma ' . $proformaBaruId . '): ' . $e->getMessage());
        }
    }

    try {
        audit_event($conn, 'registrasi_pelanggan', 'pelanggan', $id_pelanggan, [
            'nama_pelanggan' => $nama, 'layanan' => $layanan, 'router' => $router,
            'email' => $email, 'no_hp' => $no_hp, 'tagihan' => $tagihan,
            'proforma_id' => !empty($proformaBaruId) ? (int)$proformaBaruId : null,
            'scope' => $regRouterCheck['scope'] ?? null,
            'gerbang' => $regGate['authenticated'] ? 'sesi' : 'captcha',
        ], ['username' => $regGate['authenticated'] ? $_SESSION['username'] : 'publik',
            'role' => $regGate['authenticated'] ? null : 'publik',
            'router' => $router, 'detail' => $nama,
            'source' => $regGate['authenticated'] ? 'web' : 'publik']);
    } catch (Throwable $e) {
        error_log('Audit registrasi gagal: ' . $e->getMessage());
    }

    echo "Registrasi berhasil!";

    // Tutup koneksi ke database
    $conn->close();
}
?>