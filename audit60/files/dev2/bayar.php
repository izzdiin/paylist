<?php
namespace Midtrans;
require_once('db_config.php');
require_once('payment/midtrans-php-master/Midtrans.php');
require_once('bayarQR/qris.php');
require_once('payment/phpqrcode/qrlib.php');

// Sesi untuk token CSRF (perbaikan M-6 pada laman publik, 24 Okt 2026):
// laman ini publik, sesi hanya mengikat token formulir ke peramban pengunjung.
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
]);
session_start();
require_once('csrf.php');

// Gerbang CSRF fail-fast untuk satu-satunya aksi POST laman ini: ditolak
// sebelum pengolahan data apa pun berjalan.
if (isset($_POST['action']) && $_POST['action'] === 'insert_payment' && !csrf_token_valid()) {
    http_response_code(403);
    echo json_encode(['error' => 'Token keamanan tidak valid']);
    exit;
}

// Cek status proforma via AJAX (31 Okt 2026): modal QRIS menanyakan status
// ini berkala; begitu PAID, laman menampilkan sukses lalu memuat ulang.
// Hanya membaca status proforma yang id-nya memang sudah tampil di laman ini.
if (isset($_GET['cek_status'])) {
    header('Content-Type: application/json');
    $cekProformaId  = (int)($_GET['proforma'] ?? 0);
    $cekIdPelanggan = trim((string)($_GET['id_pelanggan'] ?? ''));
    $cekStatus = 'UNKNOWN';
    if ($cekProformaId > 0 && $cekIdPelanggan !== '') {
        $cekStmt = $conn->prepare("SELECT status FROM proforma WHERE id = ? AND id_pelanggan = ?");
        if ($cekStmt) {
            $cekStmt->bind_param('is', $cekProformaId, $cekIdPelanggan);
            $cekStmt->execute();
            $cekRow = $cekStmt->get_result()->fetch_assoc();
            if ($cekRow) {
                $cekStatus = (string)$cekRow['status'];
            }
            $cekStmt->close();
        }
    }
    echo json_encode(['status' => $cekStatus, 'paid' => $cekStatus === 'PAID']);
    exit;
}

if (isset($_GET['transaction_status']) && isset($_GET['order_id'])) {

    $transaction_status = $_GET['transaction_status'];
    $order_id           = $_GET['order_id'];
    $status_code        = $_GET['status_code'] ?? '';

    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Status Pembayaran</title>
        <script src="https://cdn.tailwindcss.com"></script>
    </head>
    <body class="bg-gray-100 flex items-center justify-center min-h-screen">

        <div class="bg-white p-8 rounded shadow max-w-md text-center">
            <h1 class="text-yellow-600 text-2xl font-bold mb-4">⏳ Menunggu Pembayaran</h1>

            <?php if ($transaction_status === 'pending'): ?>
                <p class="mt-2 text-gray-600">
                    Silakan selesaikan pembayaran kamu.
                </p>

            <?php else: ?>
                <div class="text-gray-600">
                    Status: <?= htmlspecialchars($transaction_status); ?>
                </div>
            <?php endif; ?>

            <div class="mt-4 text-sm text-gray-500">
                <?= htmlspecialchars($order_id); ?>
            </div>
            <button
                onclick="history.back()"
                class="mt-6 inline-block bg-gray-600 text-white px-4 py-2 rounded hover:bg-gray-700">
                Kembali
            </button>
        </div>

    </body>
    </html>
    <?php
    exit;
}

$input = null;
if (isset($_GET['no_hp'])) {
    $input = $_GET['no_hp'];
} elseif (isset($_GET['id_pelanggan'])) {
    $input = $_GET['id_pelanggan'];
}

if (!$input) {
    die('Parameter no_hp atau id_pelanggan wajib diisi');
}

$data_pelanggan    = null;
$addon_nama        = null; // dari pelanggan
$layanan           = null;
$addon_nilai       = 0;    // dari proforma
$tagihan           = 0;
$status_pembayaran = null;
$biaya_instalasi   = 0;
$pajak             = 0;
$diskon            = 0;
$total_tagihan     = 0;
$total_tagihan_pajak = 0;
$biaya_admin       = 0;
$idtrx             = null;

$query = "SELECT id_pelanggan, nama_pelanggan, email, no_hp, addon
          FROM pelanggan
          WHERE id_pelanggan = ? OR no_hp = ?";

$stmt = $conn->prepare($query);
if (!$stmt) die('Prepare query pelanggan gagal: ' . $conn->error);

$stmt->bind_param('ss', $input, $input);
if (!$stmt->execute()) die('Execute query pelanggan gagal: ' . $stmt->error);

$result = $stmt->get_result();
if ($result->num_rows === 0) die('Data pelanggan tidak ditemukan');

$data_pelanggan = $result->fetch_assoc();
$addon_nama = $data_pelanggan['addon'];
$stmt->close();

$proformaQuery = "
    SELECT id, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, status, idtrx, total_tagihan, kode_unik
    FROM proforma
    WHERE id_pelanggan = ?
    ORDER BY tanggal_terbit DESC
    LIMIT 1
";

$proformaStmt = $conn->prepare($proformaQuery);
$proformaStmt->bind_param('s', $data_pelanggan['id_pelanggan']);
$proformaStmt->execute();

$proformaResult = $proformaStmt->get_result();

if ($proformaResult->num_rows === 0) {
    die('Belum ada tagihan');
}

$proformaData = $proformaResult->fetch_assoc();
$status_pembayaran = $proformaData['status'];


function statusBadge($status) {
    switch ($status) {
        case 'UNPAID':
            return [
                'label' => 'UNPAID',
                'class' => 'bg-yellow-100 text-yellow-800 border-yellow-300',
                'icon'  => '⏳'
            ];

        case 'PAID':
            return [
                'label' => 'PAID',
                'class' => 'bg-green-100 text-green-800 border-green-300',
                'icon'  => '✅'
            ];

        default:
            return [
                'label' => $status,
                'class' => 'bg-gray-100 text-gray-700 border-gray-300',
                'icon'  => 'ℹ️'
            ];
    }
}

$badge = statusBadge($proformaData['status']);


$layanan           = !empty($proformaData['layanan']) ? $proformaData['layanan'] : die("Error: layanan proforma kosong");
$tagihan           = (int)$proformaData['tagihan'];
$addon_nilai       = (int)$proformaData['addon'];
$biaya_instalasi   = (int)$proformaData['biaya_instalasi'];
$pajak             = (float)$proformaData['pajak'];
$diskon            = (int)$proformaData['diskon'];
$status_pembayaran = $proformaData['status'];

$idtrxRaw = !empty($proformaData['idtrx']) ? $proformaData['idtrx'] : 'PRO-' . $proformaData['id'];
$idtrx = str_replace('PRO-', 'INV-', $idtrxRaw);
$idtrx_clean = preg_replace('/[^a-zA-Z0-9.\-_~]/', '-', $idtrx);
$total_tagihan = $tagihan + $addon_nilai + $biaya_instalasi - $diskon;
$total_tagihan_pajak = $total_tagihan + $pajak;
$biaya_admin = 0;
// Total final: pakai total_tagihan yang tersimpan di proforma (ditulis
// cronetter dari komponen yang sama persis); fallback ke hitung ulang
// bila total tersimpan kosong/nol (baris lama atau dari penulis lain).
$total_tagihan_keseluruhan = !empty($proformaData['total_tagihan'])
    ? (float)$proformaData['total_tagihan']
    : $total_tagihan_pajak + $biaya_admin;

function formatRupiah($nominal) {
    return "Rp " . number_format($nominal, 0, ',', '.');
}

// Midtrans (dikembalikan 29 Okt 2026 sebagai opsi di modal pilih metode).
// Transaksi Snap dirakit dari nilai server (bukan POST) seperti bayar.php;
// token Snap dibuat HANYA di dalam handler POST saat tombol Midtrans diklik,
// bukan tiap render, agar kunjungan halaman tidak memanggil API Midtrans.
$midtransReff = $idtrx_clean . '-MidRef' . time();

$customer_name  = $data_pelanggan['nama_pelanggan'];
$customer_email = $data_pelanggan['email'];
$customer_phone = $data_pelanggan['no_hp'];

$transaction_details = array(
    'order_id' => $midtransReff,
    'gross_amount' => ceil($total_tagihan_keseluruhan),
);

$item_details = [];

if ($layanan && $tagihan > 0) {
    $item_details[] = [
        'id'       => 'service_layanan',
        'price'    => ceil($tagihan),
        'quantity' => 1,
        'name'     => $layanan
    ];
}

if ($addon_nilai > 0) {
    $item_details[] = [
        'id'       => 'service_addon',
        'price'    => ceil($addon_nilai),
        'quantity' => 1,
        'name'     => 'Addon (' . $addon_nama . ')'
    ];
}

if ($biaya_instalasi > 0) {
    $item_details[] = [
        'id'       => 'service_instalasi',
        'price'    => ceil($biaya_instalasi),
        'quantity' => 1,
        'name'     => 'Biaya Pasang'
    ];
}

if ($pajak > 0) {
    $item_details[] = [
        'id'       => 'service_pajak',
        'price'    => ceil($pajak),
        'quantity' => 1,
        'name'     => 'PPn 11%'
    ];
}

if ($diskon > 0) {
    $item_details[] = [
        'id'       => 'service_diskon',
        'price'    => -ceil($diskon),
        'quantity' => 1,
        'name'     => 'Diskon'
    ];
}

$customer_details = array(
    'first_name' => $customer_name,
    'email'      => $customer_email,
    'phone'      => $customer_phone,
);

$transaction = array(
    'transaction_details' => $transaction_details,
    'customer_details'    => $customer_details,
    'item_details'        => $item_details,
);

if (isset($_POST['action']) && $_POST['action'] === 'insert_payment') {

    $nama_pelanggan_post = $_POST['nama_pelanggan'];
    $idtrx_post          = $_POST['idtrx'];
    $midtransReff_post   = $_POST['midtransReff'];
    $id_pelanggan_post   = $_POST['id_pelanggan'];
    $layanan_post        = $_POST['layanan'];
    $tagihan_post        = $_POST['tagihan'];

    $sql = "INSERT INTO payment
        (nama_pelanggan, idtrx, midtransReff, status, id_pelanggan, layanan, tagihan, waktu)
        VALUES (?, ?, ?, 'UNPAID', ?, ?, ?, NOW())";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['error' => 'Prepare gagal']);
        exit;
    }

    $stmt->bind_param(
        "sssssi",
        $nama_pelanggan_post,
        $idtrx_post,
        $midtransReff_post,
        $id_pelanggan_post,
        $layanan_post,
        $tagihan_post
    );

    if (!$stmt->execute()) {
        http_response_code(500);
        echo json_encode(['error' => 'Insert gagal']);
        exit;
    }

    $keyRow = $conn->query("SELECT clientKey, serverKey, idMerchant FROM midtrans LIMIT 1");
    if (!$keyRow || $keyRow->num_rows === 0) {
        http_response_code(500);
        echo json_encode(['error' => 'Kunci Midtrans tidak ditemukan di database.']);
        exit;
    }
    $keyData = $keyRow->fetch_assoc();


    // Audit58: binding alokasi checkout immutable SEBELUM token
    // Snap dibuat. Nilai target/nominal/akun dari server (proforma
    // + konfigurasi merchant), bukan POST; POST hanya membawa
    // referensi order yang wajib berawalan idtrx server ini.
    // Binding gagal/konflik = token tidak dibuat (fail-closed),
    // karena callback tanpa binding checkout akan dikarantina.
    if ((string)$idtrx_post !== (string)$idtrx
        || (string)$id_pelanggan_post !== (string)$data_pelanggan['id_pelanggan']
        || (int)$tagihan_post !== (int)ceil($total_tagihan_keseluruhan)
        || !preg_match('/^' . preg_quote($idtrx_clean, '/') . '-MidRef\d+$/', (string)$midtransReff_post)) {
        http_response_code(400);
        echo json_encode(['error' => 'Data checkout tidak cocok tagihan']);
        exit;
    }
    require_once __DIR__ . '/bayarQR/callback_alloc.php';
    try {
        [$bindSt, $bindWhy] = \qris_cb_checkout_bind($conn, 'midtrans', (string)$midtransReff_post,
            (int)$proformaData['id'], (string)$data_pelanggan['id_pelanggan'],
            (int)ceil($total_tagihan_keseluruhan), (int)ceil($total_tagihan_keseluruhan),
            'IDR', (string)($keyData['idMerchant'] ?? ''));
    } catch (\Throwable $e) { $bindSt = 'conflict'; $bindWhy = 'binding checkout gagal dicatat'; }
    if ($bindSt !== 'bound') {
        http_response_code(409);
        echo json_encode(['error' => 'Checkout ditahan: ' . (string)$bindWhy]);
        exit;
    }
    Config::$serverKey = $keyData['serverKey'];
    Config::$clientKey = $keyData['clientKey'];
    Config::$isProduction = \qris_cb_midtrans_is_production(); // Audit60: environment checkout=callback=status
    Config::$isSanitized = Config::$is3ds = true;

    try {
        $snap_token = Snap::getSnapToken($transaction);
    } catch (\Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Gagal membuat token Midtrans']);
        exit;
    }

    echo json_encode(['success' => true, 'snap_token' => $snap_token]);
    exit;
}

// Kunci publik untuk tag snap.js (baca DB saja, tanpa panggilan API).
// Bila kosong, halaman tetap jalan untuk QRIS; klik Midtrans akan gagal
// lewat handler di atas dengan pesan yang jelas.
require_once __DIR__ . '/bayarQR/callback_alloc.php';
$clientKey = '';
$ckRow = $conn->query("SELECT clientKey FROM midtrans LIMIT 1");
if ($ckRow && $ckRow->num_rows > 0) {
    $clientKey = $ckRow->fetch_assoc()['clientKey'];
}

// QRIS dinamis PERCOBAAN (29 Okt 2026): diturunkan dari payload QRIS statis
// GoPay merchant "Intermedia Network Soluti" yang tersimpan di qris_statis
// (tag 01 11->12, suntik tag 54 nominal, hitung ulang CRC; port tervalidasi).
// QR disiapkan untuk tagihan UNPAID dan tampil di modal saat tombol Bayar
// diklik. QR ini ASLI dan bisa dibayar; pembayaran TIDAK mengubah status
// tagihan otomatis (belum ada rekonsiliasi). Referensi pencocokan dibawa
// oleh nominal itu sendiri: total + fee 0,7% + kode unik per proforma
// (lihat blok kode unik di bawah).
$isUnpaid = ($status_pembayaran === 'UNPAID');
$qrisShow = $isUnpaid;
$qrisPngUri = '';
$qrisNominal = 0;
$qrisFee = 0;
$kodeUnik = 0;
$qrisError = '';
if ($qrisShow) {
    // Fee admin QRIS 0,7% (30 Okt 2026, perintah user): nominal QRIS =
    // total tagihan + 0,7%. Fee dihitung dari total yang sudah dibulatkan
    // ke atas, dan fee-nya sendiri dibulatkan ke atas ke rupiah penuh.
    // Fee ini khusus QRIS; jalur Midtrans tidak berubah.
    $qrisBase = (int)ceil($total_tagihan_keseluruhan);
    $qrisFee = (int)ceil($qrisBase * 0.007);

    // Kode unik QRIS: lahir saat proforma terbit (perbaikan opsi D,
    // 29 Nov 2026) lewat alokator terpusat qris_alokasi_kode_unik() di
    // bayarQR/qris_match.php — unik di antara SEMUA proforma UNPAID
    // supaya nominal QRIS menunjuk tepat satu tagihan saat dicocokkan
    // dengan notifikasi pembayaran masuk. Blok di bawah ini jaring
    // pengaman untuk proforma lama yang terbit sebelum aturan itu
    // (kodenya masih NULL), sekaligus tempat regenerasi legacy
    // duplikat: yang terbit lebih muda melepas kode bila proforma
    // UNPAID yang terbit lebih dulu memegang kode yang sama.
    // Perilaku birth-fix 24 Nov 2026 (himpunan terpakai = semua UNPAID
    // berkode, kandidat ditolak bila nominal akhirnya bentrok, klaim
    // atomik "kode_unik IS NULL" + baca ulang) hidup di dalam alokator.
    $kodeUnik = (int)($proformaData['kode_unik'] ?? 0);
    // Hook kode-birth C2 (§4c): benar hanya bila kode diklaim request ini.
    $kodeBaruLahir = false;
    try {
        require_once __DIR__ . '/bayarQR/qris_match.php';
        $alokasiKode = qris_alokasi_kode_unik($conn, (int)$proformaData['id']);
        if ($alokasiKode['kode'] !== null) {
            $kodeUnik = (int)$alokasiKode['kode'];
        } else {
            // Audit27/29: alokasi gagal/ditolak — jangan pakai kode
            // tersimpan lama (bisa sudah dilepas) dan jangan bangun QR.
            $kodeUnik = 0;
        }
        $kodeBaruLahir = !empty($alokasiKode['lahir']);
    } catch (Throwable $e) {
        $kodeUnik = 0;
        error_log('Alokasi kode unik gagal (proforma ' . $proformaData['id'] . '): ' . $e->getMessage());
    }
    // Audit30 (11 Des 2026, staging): hook kode-birth C2 (§4c) DINONAKTIFKAN
    // di jalur checkout — checkout tidak boleh me-rematch log lama. Log stale
    // yang nominalnya sama dengan nominal baru akan melunasi proforma ini
    // (pemasukan + masa_aktif +30 + efek luar) bila hook berjalan (insiden
    // audit29). Re-match tetap tersedia lewat operator di qris_rematch.php;
    // pemanggilan hook di jalur penerbitan tidak diubah.
    if ($kodeBaruLahir && $kodeUnik > 0) {
        // Baca ulang status: aktor lain bisa melunasi proforma ini
        // melunasi proforma ini di request yang sama. Bila sudah
        // tidak UNPAID, jangan bangun QR yang masih bisa dibayar —
        // muat ulang halaman agar keadaan terbarunya dirender lewat
        // jalur normal (blok QR hanya berjalan untuk UNPAID). exit
        // menjamin tidak ada QR terbangun walau header gagal.
        $reStmt = $conn->prepare("SELECT status FROM proforma WHERE id = ?");
        $reStmt->bind_param('i', $proformaData['id']);
        $reStmt->execute();
        $reRow = $reStmt->get_result()->fetch_assoc();
        $reStmt->close();
        if ($reRow && $reRow['status'] !== 'UNPAID') {
            if (!headers_sent()) {
                header('Location: ' . $_SERVER['REQUEST_URI']);
            }
            exit;
        }
    }
    if ($kodeUnik <= 0) {
        // Audit27/29: checkout gagal alokasi = tanpa QR (nominal tanpa
        // kode unik tidak bisa dicocokkan dan bisa bentrok).
        $qrisError = 'Kode unik pembayaran belum tersedia. Coba lagi nanti.';
        $qrisNominal = 0;
    } else {
    $qrisNominal = $qrisBase + $qrisFee + $kodeUnik;
    // QRIS ganda (1 Des 2026, perintah user): default payload ShopeePay
    // (merchant 'Netter'); tautan penukar di modal mengganti QR ke payload
    // GoPay (merchant 'Intermedia') bila pelanggan gagal memindai QR
    // ShopeePay. Nominal kedua payload identik, jadi pencocokan notifikasi
    // tidak berubah. Fail-safe: payload utama yang hilang/rusak digantikan
    // payload cadangan sebagai default.
    $qrisNama = ['shopeepay' => 'ShopeePay', 'gopay' => 'GoPay'];
    $qrisPayloads = [];
    $qrRows = $conn->query("SELECT merchant_name, payload FROM qris_statis WHERE merchant_name = 'Netter' OR merchant_name LIKE 'Intermedia%'");
    if ($qrRows) {
        while ($qrR = $qrRows->fetch_assoc()) {
            if ($qrR['merchant_name'] === 'Netter') $qrisPayloads['shopeepay'] = $qrR['payload'];
            if (stripos($qrR['merchant_name'], 'Intermedia') === 0) $qrisPayloads['gopay'] = $qrR['payload'];
        }
    }
    $qrisUtama = isset($qrisPayloads['shopeepay']) ? 'shopeepay' : 'gopay';
    $qrisAlt = $qrisUtama === 'shopeepay' ? 'gopay' : 'shopeepay';
    $buatQrPng = function ($payload) use ($qrisNominal) {
        $dyn = qris_static_to_dynamic($payload, $qrisNominal);
        if ($dyn === false) return '';
        $tmp = tempnam(sys_get_temp_dir(), 'qris');
        \QRcode::png($dyn, $tmp, \QR_ECLEVEL_L, 6, 2);
        $png = file_get_contents($tmp);
        unlink($tmp);
        return $png === false ? '' : 'data:image/png;base64,' . base64_encode($png);
    };
    $qrisPngUriAlt = '';
    if (isset($qrisPayloads[$qrisUtama])) $qrisPngUri = $buatQrPng($qrisPayloads[$qrisUtama]);
    if ($qrisPngUri === '' && isset($qrisPayloads[$qrisAlt])) {
        $cadangan = $buatQrPng($qrisPayloads[$qrisAlt]);
        if ($cadangan !== '') {
            $qrisPngUri = $cadangan;
            $tukar = $qrisUtama; $qrisUtama = $qrisAlt; $qrisAlt = $tukar;
        }
    }
    if ($qrisPngUri !== '' && isset($qrisPayloads[$qrisAlt])) {
        $qrisPngUriAlt = $buatQrPng($qrisPayloads[$qrisAlt]);
    }
    if ($qrisPngUri === '') {
        $qrisError = 'Payload QRIS tidak ditemukan atau tidak valid.';
    }
    }
}

$conn->close();
?>


<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Netter | Bayar Tagihan Internet</title>
     <meta name="description" content="Aplikasi pembayaran online by Netter">
    <link rel="icon" href="/netter_icon.png" type="image/x-icon">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
</head>
<body class="bg-gray-100">
    <div class="max-w-4xl mx-auto py-10">
        <div class="bg-white p-6 rounded-lg shadow-lg">

            <div class="text-center">
                <img src="/img/logo/logo.png" alt="Logo" class="mx-auto h-auto">
            </div>
            
            <?php if ($data_pelanggan): ?>
            <div class="mt-6 p-4 bg-gray-100 text-gray-800 rounded-md">
                <table class="w-full mt-4">
                    <tr>
                        <th class="text-left p-2">ID Pelanggan</th>
                        <td class="p-2"><?= htmlspecialchars($data_pelanggan['id_pelanggan']); ?></td>
                    </tr>
                    <tr>
                        <th class="text-left p-2">Nama Pelanggan</th>
                        <td class="p-2"><?= htmlspecialchars($data_pelanggan['nama_pelanggan']); ?></td>
                    </tr>
                    
                    <tr>
                        <th class="text-left p-2">Email</th>
                        <td class="p-2">
                            <span class="masked"
                                  data-type="email"
                                  data-value="<?= htmlspecialchars($data_pelanggan['email']); ?>">
                            </span>
                        </td>
                    </tr>
                    
                    <tr>
                        <th class="text-left p-2">No. HP</th>
                        <td class="p-2">
                            <span class="masked"
                                  data-type="phone"
                                  data-value="<?= htmlspecialchars($data_pelanggan['no_hp']); ?>">
                            </span>
                        </td>
                    </tr>
            
                    <tr>
                        <th class="text-left p-2">Status</th>
                        <td class="p-2">
                            <span class="inline-flex items-center gap-2 px-3 py-1
                                text-sm font-semibold border rounded-full
                                <?= $badge['class']; ?>">
                                <span><?= $badge['icon']; ?></span>
                                <?= $badge['label']; ?>
                            </span>
                        </td>
                    </tr>
            
                    <tr>
                        <th class="text-left p-2">Layanan</th>
                        <td class="p-2"><?= htmlspecialchars($layanan); ?></td>
                    </tr>
            
                    <?php if ($addon_nilai != 0): ?>
                    <tr>
                        <th class="text-left p-2">
                            Addon 
                            <span class="text-xs text-gray-400 italic">(<?= htmlspecialchars($data_pelanggan['addon']); ?>)</span>
                        </th>
                        <td class="p-2"><?= formatRupiah($addon_nilai); ?></td>
                    </tr>
                    <?php endif; ?>
            
                    <tr>
                        <th class="text-left p-2">Tagihan</th>
                        <td class="p-2"><?= formatRupiah($tagihan); ?></td>
                    </tr>
            
                    <?php if ($biaya_instalasi != 0): ?>
                    <tr>
                        <th class="text-left p-2">Biaya Pasang</th>
                        <td class="p-2"><?= formatRupiah($biaya_instalasi); ?></td>
                    </tr>
                    <?php endif; ?>
            
                    <?php if ($pajak != 0): ?>
                    <tr>
                        <th class="text-left p-2">PPn 11%</th>
                        <td class="p-2"><?= formatRupiah($pajak); ?></td>
                    </tr>
                    <?php endif; ?>
            
                    <?php if ($diskon != 0): ?>
                    <tr>
                        <th class="text-left p-2">Diskon</th>
                        <td class="p-2">-<?= formatRupiah($diskon); ?></td>
                    </tr>
                    <?php endif; ?>
            
                    <tr class="hidden">
                        <th class="text-left p-2">Admin</th>
                        <td class="p-2"><?= formatRupiah($biaya_admin); ?></td>
                    </tr>
            
                    <tr>
                        <th class="text-left p-2 font-bold">Total Tagihan</th>
                        <td class="p-2 font-bold"><?= formatRupiah($total_tagihan_keseluruhan); ?></td>
                    </tr>
                </table>
            </div>

            <?php elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && !$data_pelanggan): ?>
                <div class="mt-6 p-4 bg-red-100 text-red-800 rounded-md">
                    <p>ID Pelanggan atau No. HP tidak ditemukan.</p>
                </div>
            <?php endif; ?>
        </div>
        <button
            id="pay-button"
            class="mt-2 w-full bg-gray-500 text-white font-bold py-2 px-4 rounded
                <?= $isUnpaid ? 'hover:bg-gray-700' : 'opacity-50 cursor-not-allowed' ?>"
            <?= $isUnpaid ? '' : 'disabled' ?>>
            <?= $isUnpaid ? 'Bayar' : 'Sudah Dibayar' ?>
        </button>
    </div>
    <?php if ($isUnpaid): ?>
    <div id="metode-modal" class="fixed inset-0 bg-black/60 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white p-6 rounded-2xl shadow-2xl max-w-sm w-full text-center relative">
            <button id="metode-modal-close" class="absolute top-3 right-3 w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:text-gray-700 hover:bg-gray-100 transition" aria-label="Tutup"><i class="fa-solid fa-xmark"></i></button>
            <h2 class="font-bold text-xl text-gray-800 text-left">Pilih Metode Pembayaran</h2>
            <div class="mt-5 space-y-3 text-left">
                <button id="btn-metode-qris" class="w-full flex items-center gap-3 bg-white hover:bg-gray-50 text-gray-800 border border-gray-300 rounded-lg px-4 py-3 mb-3 text-left">
                    <span class="w-10 h-10 shrink-0 flex items-center justify-center rounded-lg bg-gray-100 text-gray-500"><i class="fa-solid fa-qrcode text-lg"></i></span>
                    <span class="flex-1">
                        <span class="block font-bold leading-tight">QRIS</span>
                        <span class="block text-xs text-gray-500">Semua e-wallet &amp; m-banking</span>
                    </span>
                    <span class="text-sm font-semibold text-gray-600">+ 0,7% (<?= formatRupiah($qrisFee); ?>)</span>
                </button>
                <button id="btn-metode-midtrans" class="w-full flex items-center gap-3 bg-white hover:bg-gray-50 text-gray-800 border border-gray-300 rounded-lg px-4 py-3 text-left">
                    <span class="w-10 h-10 shrink-0 flex items-center justify-center rounded-lg bg-gray-100 text-gray-500"><i class="fa-solid fa-credit-card text-lg"></i></span>
                    <span class="flex-1">
	                <span class="block font-bold">Virtual Account</span>
	                <span class="block text-xs text-gray-500">BRI, BNI, Mandiri, CIMB Niaga, Permata, Other</span>
                    </span>
                    <span class="text-sm font-semibold text-gray-600">+ Rp 4.440</span>
                </button>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($isUnpaid): ?>
    <div id="qris-modal" class="fixed inset-0 bg-black/60 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white p-6 rounded-2xl shadow-2xl w-full max-w-md text-center overflow-y-auto">
            <button id="qris-modal-close" class="absolute top-3 right-3 w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:text-gray-700 hover:bg-gray-100 transition" aria-label="Tutup"><i class="fa-solid fa-xmark"></i></button>
            <h2 class="font-bold text-xl text-gray-800 mt-2"><?= htmlspecialchars($data_pelanggan['nama_pelanggan']); ?> - <?= htmlspecialchars($data_pelanggan['id_pelanggan']); ?></h2>
            <?php if ($qrisError): ?>
            <p class="text-sm text-red-700 bg-red-50 border border-red-100 rounded-lg px-3 py-2 mt-4"><?= htmlspecialchars($qrisError); ?></p>
            <?php else: ?>
            <div id="qris-qr-wrap" class="mt-4 inline-block bg-white border border-gray-200 rounded-2xl p-3 shadow-sm">
                <img id="qris-img" src="<?= $qrisPngUri; ?>" alt="QRIS dinamis" class="block" style="width:240px;height:240px;">
            </div>
            <?php if (!empty($qrisPngUriAlt)): ?>
            <button type="button" id="qris-switch" class="mt-3 text-sm font-medium text-teal-700 underline">Reload, jika gagal scan QRIS</button>
            <?php endif; ?>
            
            <?php endif; ?>
            <div id="qris-rincian" class="mt-5 bg-gray-50 rounded-xl px-4 py-2.5">
                <table class="w-full text-sm text-left">
                    <tr class="border-b border-gray-200/70"><th class="py-2 text-gray-500 font-medium">Layanan</th><td class="py-2 text-right font-semibold text-gray-800"><?= htmlspecialchars($layanan); ?></td></tr>
                    <tr class="border-b border-gray-200/70"><th class="py-2 text-gray-500 font-medium">Tagihan</th><td class="py-2 text-right font-semibold text-gray-800"><?= formatRupiah($tagihan); ?></td></tr>
                    <?php if ($addon_nilai != 0): ?>
                    <tr class="border-b border-gray-200/70"><th class="py-2 text-gray-500 font-medium">Addon (<?= htmlspecialchars($data_pelanggan['addon']); ?>)</th><td class="py-2 text-right font-semibold text-gray-800"><?= formatRupiah($addon_nilai); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($biaya_instalasi != 0): ?>
                    <tr class="border-b border-gray-200/70"><th class="py-2 text-gray-500 font-medium">Biaya Pasang</th><td class="py-2 text-right font-semibold text-gray-800"><?= formatRupiah($biaya_instalasi); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($pajak != 0): ?>
                    <tr class="border-b border-gray-200/70"><th class="py-2 text-gray-500 font-medium">PPn 11%</th><td class="py-2 text-right font-semibold text-gray-800"><?= formatRupiah($pajak); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($diskon != 0): ?>
                    <tr class="border-b border-gray-200/70"><th class="py-2 text-gray-500 font-medium">Diskon</th><td class="py-2 text-right font-semibold text-gray-800">-<?= formatRupiah($diskon); ?></td></tr>
                    <?php endif; ?>
                    <tr class="border-b border-gray-200/70"><th class="py-2 text-gray-500 font-medium">Biaya Admin (0,7%)</th><td class="py-2 text-right font-semibold text-gray-800"><?= formatRupiah($qrisFee); ?></td></tr>
                    <?php if ($kodeUnik > 0): ?>
                    <tr class="border-b border-gray-200/70"><th class="py-2 text-gray-500 font-medium">Kode Unik</th><td class="py-2 text-right font-semibold text-gray-800"><?= formatRupiah($kodeUnik); ?></td></tr>
                    <?php endif; ?>
                    <tr><th class="py-2 font-bold text-gray-500">Total Tagihan</th><td class="py-2 text-right font-extrabold text-gray-800"><?= formatRupiah($qrisNominal); ?></td></tr>
                </table>
            </div>
            <?php if (!$qrisError): ?>
            <p id="qris-note" class="text-xs text-gray-400 mt-3 flex items-start gap-1.5 text-left"><i class="fa-solid fa-circle-info mt-0.5 shrink-0"></i><span>Jangan tutup halaman ini: status diperiksa otomatis dan konfirmasi tampil begitu pembayaran terverifikasi.</span></p>
            <?php endif; ?>
            <div id="qris-actions" class="mt-4 flex gap-2">
                <button id="qris-modal-kembali" class="flex-1 flex items-center justify-center gap-2 bg-white border border-gray-300 text-gray-600 font-bold py-2 px-4 rounded-xl hover:bg-gray-50 transition"><i class="fa-solid fa-arrow-left"></i>Kembali</button>
		<a id="qris-download" href="<?= $qrisPngUri; ?>" download="qris-<?= htmlspecialchars($data_pelanggan['id_pelanggan']); ?>.png" class="flex-1 bg-gray-600 hover:bg-gray-700 transition text-white font-bold py-2 px-4 rounded-xl"><i class="fa-solid fa-download"> </i>Download QRIS</a>
            </div>
            <div id="qris-sukses" class="hidden mt-5">
                <div class="w-16 h-16 mx-auto flex items-center justify-center rounded-full bg-teal-50 text-teal-600">
                    <i class="fa-solid fa-circle-check text-4xl"></i>
                </div>
                <h3 class="font-bold text-lg text-gray-800 mt-3">Pembayaran Berhasil!</h3>
                <p class="text-sm text-gray-500 mt-1">Tagihan Anda sudah LUNAS. Halaman akan dimuat ulang dalam <span id="qris-hitungan">5</span> detik…</p>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <script src="<?php echo \qris_cb_midtrans_snap_js_url(); ?>" data-client-key="<?= htmlspecialchars($clientKey); ?>"></script>
    <script type="text/javascript">

    function maskEmail(email) {
        if (!email.includes('@')) return email;
        const [name, domain] = email.split('@');
    
        if (name.length <= 3) {
            return name[0] + '**@' + domain;
        }
    
        return name.slice(0, 3) + '*'.repeat(name.length - 3) + '@' + domain;
    }
    
    function maskPhone(phone) {
        if (phone.length < 6) return phone;
        return phone.slice(0, 2)
            + '*'.repeat(phone.length - 6)
            + phone.slice(-4);
    }
    
    document.querySelectorAll('.masked').forEach(el => {
        const type  = el.dataset.type;
        const value = el.dataset.value;
    
        if (type === 'email') {
            el.textContent = maskEmail(value);
        } else if (type === 'phone') {
            el.textContent = maskPhone(value);
        }
    });

    function bukaModal(id) {
        var m = document.getElementById(id);
        if (m) { m.classList.remove('hidden'); m.classList.add('flex'); }
    }

    function tutupModal(id) {
        var m = document.getElementById(id);
        if (m) { m.classList.add('hidden'); m.classList.remove('flex'); }
        if (id === 'qris-modal') {
            berhentiCekStatusQris();
            if (qrisCountdownTimer) { clearInterval(qrisCountdownTimer); qrisCountdownTimer = null; }
        }
    }

    var payBtn = document.getElementById('pay-button');
    if (payBtn) {
        payBtn.onclick = function () {
            bukaModal('metode-modal');
        };
    }

    var metodeQrisBtn = document.getElementById('btn-metode-qris');
    if (metodeQrisBtn) {
        metodeQrisBtn.onclick = function () {
            tutupModal('metode-modal');
            bukaModal('qris-modal');
            mulaiCekStatusQris();
        };
    }

    var metodeMidtransBtn = document.getElementById('btn-metode-midtrans');
    if (metodeMidtransBtn) {
        metodeMidtransBtn.onclick = function () {
            tutupModal('metode-modal');
            bayarMidtrans();
        };
    }

    var metodeCloseBtn = document.getElementById('metode-modal-close');
    if (metodeCloseBtn) metodeCloseBtn.onclick = function () { tutupModal('metode-modal'); };
    var qrisCloseBtn = document.getElementById('qris-modal-close');
    if (qrisCloseBtn) qrisCloseBtn.onclick = function () { tutupModal('qris-modal'); };
    var qrisTutupBtn = document.getElementById('qris-modal-tutup');
    if (qrisTutupBtn) qrisTutupBtn.onclick = function () { tutupModal('qris-modal'); };
    var qrisKembaliBtn = document.getElementById('qris-modal-kembali');
    if (qrisKembaliBtn) qrisKembaliBtn.onclick = function () { tutupModal('qris-modal'); bukaModal('metode-modal'); };

    var metodeModal = document.getElementById('metode-modal');
    if (metodeModal) {
        metodeModal.onclick = function (e) {
            if (e.target === this) tutupModal('metode-modal');
        };
    }
    var qrisModal = document.getElementById('qris-modal');
    if (qrisModal) {
        qrisModal.onclick = function (e) {
            if (e.target === this) tutupModal('qris-modal');
        };
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { tutupModal('metode-modal'); tutupModal('qris-modal'); }
    });

    function bayarMidtrans() {
        const data = new FormData();
        data.append('action', 'insert_payment');
        data.append('csrf_token', '<?= csrf_token(); ?>');
        data.append('nama_pelanggan', '<?= addslashes($customer_name); ?>');
        data.append('idtrx', '<?= $idtrx; ?>');
        data.append('midtransReff', '<?= $midtransReff; ?>');
        data.append('id_pelanggan', '<?= $data_pelanggan['id_pelanggan']; ?>');
        data.append('layanan', '<?= addslashes($layanan); ?>');
        data.append('tagihan', '<?= ceil($total_tagihan_keseluruhan); ?>');

        fetch(window.location.href, {
            method: 'POST',
            body: data
        })
        .then(res => res.json())
        .then(res => {
            if (res.success && res.snap_token) {
                snap.pay(res.snap_token);
            } else {
                alert(res.error || 'Gagal menyimpan data pembayaran');
            }
        })
        .catch(err => {
            console.error(err);
            alert('Terjadi kesalahan');
        });
    }

    // Pengecekan status pembayaran QRIS via AJAX (31 Okt 2026): selama modal
    // QRIS terbuka, status proforma ditanyakan tiap 4 detik. Begitu PAID,
    // tampilkan sukses dan muat ulang halaman 5 detik kemudian.
    var qrisPollTimer = null;
    var qrisCountdownTimer = null;

    function mulaiCekStatusQris() {
        var img = document.getElementById('qris-img');
        if (!img || qrisPollTimer) return;
        qrisPollTimer = setInterval(cekStatusQris, 4000);
    }

    function berhentiCekStatusQris() {
        if (qrisPollTimer) { clearInterval(qrisPollTimer); qrisPollTimer = null; }
    }

    function cekStatusQris() {
        var url = window.location.pathname + '?cek_status=1&proforma=<?= (int)($proformaData['id'] ?? 0); ?>&id_pelanggan=<?= urlencode((string)($data_pelanggan['id_pelanggan'] ?? '')); ?>';
        fetch(url, { headers: { 'Accept': 'application/json' } })
        .then(function (res) { return res.json(); })
        .then(function (res) {
            if (res && res.paid) {
                berhentiCekStatusQris();
                tampilSuksesQris();
            }
        })
        .catch(function () { /* abaikan, dicoba lagi pada interval berikutnya */ });
    }

    function tampilSuksesQris() {
        ['qris-qr-wrap', 'qris-download', 'qris-rincian', 'qris-note', 'qris-actions'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.classList.add('hidden');
        });
        var sukses = document.getElementById('qris-sukses');
        if (sukses) sukses.classList.remove('hidden');
        var sisa = 5;
        var hitung = document.getElementById('qris-hitungan');
        if (hitung) hitung.textContent = sisa;
        qrisCountdownTimer = setInterval(function () {
            sisa--;
            if (hitung) hitung.textContent = Math.max(sisa, 0);
            if (sisa <= 0) {
                clearInterval(qrisCountdownTimer);
                window.location.reload();
            }
        }, 1000);
    }
</script>

<script>
(function () {
    var btn = document.getElementById('qris-switch');
    if (!btn) return;
    var img = document.getElementById('qris-img');
    var dl = document.getElementById('qris-download');
    var uriUtama = <?= json_encode($qrisPngUri ?? '') ?>;
    var uriAlt = <?= json_encode($qrisPngUriAlt ?? '') ?>;
    var pakaiAlt = false;
    btn.addEventListener('click', function () {
        pakaiAlt = !pakaiAlt;
        img.src = pakaiAlt ? uriAlt : uriUtama;
        if (dl) dl.href = pakaiAlt ? uriAlt : uriUtama;
    });
})();
</script>
</body>
</html>