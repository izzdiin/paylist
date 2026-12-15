<?php
namespace Midtrans;
// Halaman pembayaran member — ALUR SAMA dengan bayar.php (publik):
// QRIS dinamis + Midtrans Snap (Virtual Account). Bedanya: halaman ini
// memakai data pelanggan dari SESI LOGIN member (tanpa parameter GET),
// dan tampil dalam template dashboard member baru.
// Backend yang dipakai ulang: tabel proforma + qris_statis + midtrans,
// fungsi qris_static_to_dynamic() (bayarQR/qris.php), phpqrcode,
// Snap token Midtrans, dan INSERT INTO payment yang sama dengan bayar.php.
// Halaman ini TIDAK mengubah alur bayar.php.
session_start();
require_once('../db_config.php');
require_once('../payment/midtrans-php-master/Midtrans.php');
require_once('../bayarQR/qris.php');
require_once('../payment/phpqrcode/qrlib.php');
require_once('../csrf.php');

function isUserLoggedIn() {
    return isset($_SESSION['nomor_whatsapp']);
}

if (!isUserLoggedIn()) {
    header("Location: login.php");
    exit;
}

function h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
// Format waktu notifikasi: "04 Nov 2026, 10:24".
function notif_waktu($ts) {
    $t = strtotime((string)$ts);
    if (!$t) {
        return (string)$ts;
    }
    $bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    return date('d', $t) . ' ' . $bulan[(int)date('n', $t)] . ' ' . date('Y, H:i', $t);
}


function formatRupiah($nominal) {
    return "Rp " . number_format($nominal, 0, ',', '.');
}

// Format tanggal Y-m-d ke "04 Des 2026".
function tgl_id($tgl) {
    $bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $ts = strtotime($tgl);
    if ($ts === false) return '-';
    return date('d', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

$conn->set_charset('utf8mb4');

// Gerbang CSRF fail-fast untuk satu-satunya aksi POST laman ini (sama
// seperti bayar.php): ditolak sebelum pengolahan data apa pun berjalan.
if (isset($_POST['action']) && $_POST['action'] === 'insert_payment' && !csrf_token_valid()) {
    http_response_code(403);
    echo json_encode(['error' => 'Token keamanan tidak valid']);
    exit;
}

// Pelanggan dari sesi login — TIDAK dari parameter GET.
$nomor_whatsapp = $_SESSION['nomor_whatsapp'];
$data_pelanggan = null;
$stmtPel = $conn->prepare("SELECT id_pelanggan, nama_pelanggan, email, no_hp, addon FROM pelanggan WHERE no_hp = ?");
if ($stmtPel) {
    $stmtPel->bind_param('s', $nomor_whatsapp);
    $stmtPel->execute();
    $resPel = $stmtPel->get_result();
    if ($resPel) {
        $data_pelanggan = $resPel->fetch_assoc();
    }
    $stmtPel->close();
}

// Cek status proforma via AJAX (pola bayar.php): modal QRIS menanyakan
// status ini berkala; begitu PAID, laman menampilkan sukses lalu memuat
// ulang. id_pelanggan SELALU dari sesi — nilai GET tidak dipercaya.
if (isset($_GET['cek_status'])) {
    header('Content-Type: application/json');
    $cekProformaId = (int)($_GET['proforma'] ?? 0);
    $cekIdPelanggan = (string)($data_pelanggan['id_pelanggan'] ?? '');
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

// Kembali dari Midtrans (transaction_status + order_id): tampilkan kartu
// menunggu di dalam template member (bayar.php menampilkan halaman
// terpisah yang sama isinya).
$show_waiting = isset($_GET['transaction_status']) && isset($_GET['order_id']);
$transaction_status = (string)($_GET['transaction_status'] ?? '');
$order_id = (string)($_GET['order_id'] ?? '');

$addon_nama = null;
$layanan = null;
$addon_nilai = 0;
$tagihan = 0;
$status_pembayaran = null;
$biaya_instalasi = 0;
$pajak = 0;
$diskon = 0;
$total_tagihan = 0;
$total_tagihan_pajak = 0;
$biaya_admin = 0;
$idtrx = null;
$proformaData = null;

if ($data_pelanggan) {
    $addon_nama = $data_pelanggan['addon'];

    // Proforma terbaru pelanggan (query sama dengan bayar.php).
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
    if ($proformaResult && $proformaResult->num_rows > 0) {
        $proformaData = $proformaResult->fetch_assoc();
        $status_pembayaran = $proformaData['status'];
    }
    $proformaStmt->close();
}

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

$badge = $proformaData ? statusBadge($proformaData['status']) : statusBadge('');

if ($proformaData) {
    $layanan           = $proformaData['layanan'];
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
    // bila total tersimpan kosong/nol (sama seperti bayar.php).
    $total_tagihan_keseluruhan = !empty($proformaData['total_tagihan'])
        ? (float)$proformaData['total_tagihan']
        : $total_tagihan_pajak + $biaya_admin;
} else {
    $idtrx_clean = '';
    $total_tagihan_keseluruhan = 0;
}

// Midtrans (pola bayar.php): transaksi Snap dirakit dari nilai server,
// token Snap dibuat HANYA di dalam handler POST saat tombol Midtrans
// diklik, bukan tiap render, agar kunjungan halaman tidak memanggil
// API Midtrans.
$midtransReff = $idtrx_clean . '-MidRef' . time();

$customer_name  = $data_pelanggan['nama_pelanggan'] ?? '';
$customer_email = $data_pelanggan['email'] ?? '';
$customer_phone = $data_pelanggan['no_hp'] ?? '';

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
    // Nilai INSERT diambil dari server (proforma + pelanggan sesi),
    // bukan dari POST — bayar.php memakai nilai POST yang sama persis
    // karena dirender server; di sini sumbernya langsung server.
    if (!$proformaData) {
        http_response_code(404);
        echo json_encode(['error' => 'Tagihan tidak ditemukan']);
        exit;
    }

    $sql = "INSERT INTO payment
        (nama_pelanggan, idtrx, midtransReff, status, id_pelanggan, layanan, tagihan, waktu)
        VALUES (?, ?, ?, 'UNPAID', ?, ?, ?, NOW())";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['error' => 'Prepare gagal']);
        exit;
    }

    $tagihan_insert = (int)ceil($total_tagihan_keseluruhan);
    $stmt->bind_param(
        "sssssi",
        $customer_name,
        $idtrx,
        $midtransReff,
        $data_pelanggan['id_pelanggan'],
        $layanan,
        $tagihan_insert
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
    require_once __DIR__ . '/../bayarQR/callback_alloc.php';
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
require_once __DIR__ . '/../bayarQR/callback_alloc.php';
$clientKey = '';
$ckRow = $conn->query("SELECT clientKey FROM midtrans LIMIT 1");
if ($ckRow && $ckRow->num_rows > 0) {
    $clientKey = $ckRow->fetch_assoc()['clientKey'];
}

// QRIS dinamis (logika persis bayar.php): diturunkan dari payload QRIS
// statis GoPay merchant "Intermedia Network Soluti" yang tersimpan di
// qris_statis. Nominal = total + fee 0,7% + kode unik per proforma.
// Kode unik lahir saat proforma terbit (alokator terpusat
// qris_alokasi_kode_unik, perbaikan opsi D 29 Nov 2026) dan tersimpan
// permanen di proforma.kode_unik; blok QRIS di bawah adalah jaring
// pengaman untuk proforma lama + tempat regenerasi legacy duplikat.
$isUnpaid = ($status_pembayaran === 'UNPAID');
$qrisShow = $isUnpaid && !$show_waiting;
$qrisPngUri = '';
$qrisNominal = 0;
$qrisFee = 0;
$kodeUnik = 0;
$qrisError = '';
if ($qrisShow) {
    $qrisBase = (int)ceil($total_tagihan_keseluruhan);
    $qrisFee = (int)ceil($qrisBase * 0.007);

    $kodeUnik = (int)($proformaData['kode_unik'] ?? 0);
    // Hook kode-birth C2 (§4c): benar hanya bila kode diklaim request ini.
    $kodeBaruLahir = false;
    // Alokasi kode unik terpusat (perbaikan opsi D, 29 Nov 2026):
    // keputusan lahir / pertahankan / regenerasi kini satu tempat di
    // bayarQR/qris_match.php (qris_alokasi_kode_unik). Kode normalnya
    // sudah lahir saat proforma terbit; blok ini jaring pengaman untuk
    // proforma lama yang masih NULL dan tempat regenerasi legacy
    // duplikat (yang lebih muda melepas kode bila proforma UNPAID yang
    // terbit lebih dulu memegang kode yang sama). Perilaku birth-fix
    // 24 Nov 2026 dipertahankan di dalam alokator: himpunan terpakai =
    // SEMUA proforma UNPAID berkode + cek bentrok nominal akhir +
    // klaim atomik "kode_unik IS NULL" + baca ulang.
    try {
        require_once __DIR__ . '/../bayarQR/qris_match.php';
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

// Badge notifikasi + nomor WA bantuan (untuk template, sama seperti
// halaman member lain).
$notif_badge = 0;
$stmtBadge = $conn->prepare("SELECT COUNT(*) AS n FROM report WHERE target = ? AND status NOT LIKE 'FAILED%' AND timestamp >= NOW() - INTERVAL 30 DAY");
if ($stmtBadge) {
    $stmtBadge->bind_param("s", $nomor_whatsapp);
    $stmtBadge->execute();
    $resBadge = $stmtBadge->get_result();
    if ($resBadge && $rowBadge = $resBadge->fetch_assoc()) {
        $notif_badge = (int)$rowBadge['n'];
    }
    $stmtBadge->close();
}

// Notifikasi terbaru untuk dropdown bel (maks 6, terbaru dulu; filter
// sama seperti badge: 30 hari terakhir, baris FAILED disingkirkan).
$notif_list = [];
$stmtNotif = $conn->prepare("SELECT message, timestamp FROM report WHERE target = ? AND status NOT LIKE 'FAILED%' AND timestamp >= NOW() - INTERVAL 30 DAY ORDER BY timestamp DESC LIMIT 6");
if ($stmtNotif) {
    $stmtNotif->bind_param("s", $nomor_whatsapp);
    $stmtNotif->execute();
    $resNotif = $stmtNotif->get_result();
    if ($resNotif) {
        while ($rowNotif = $resNotif->fetch_assoc()) {
            $notif_list[] = $rowNotif;
        }
    }
    $stmtNotif->close();
}

// Isi dropdown bel: pratinjau pesan (maks 120 karakter, satu baris) +
// waktu. Dibangun sekali di sini, dipakai di setiap bel di halaman ini.
$notif_dropdown_html = '';
if (empty($notif_list)) {
    $notif_dropdown_html = '<div class="px-4 py-8 text-center text-sm text-gray-500"><i class="far fa-bell text-2xl text-gray-300"></i><p class="mt-2">Belum ada notifikasi</p></div>';
} else {
    foreach ($notif_list as $n) {
        $teks = preg_replace('/\s+/', ' ', (string)$n['message']);
        if (mb_strlen($teks) > 120) {
            $teks = mb_substr($teks, 0, 120) . '…';
        }
        $notif_dropdown_html .= '<div class="px-4 py-3 border-b border-gray-100 last:border-b-0">'
            . '<p class="text-sm text-gray-800 leading-snug">' . h($teks) . '</p>'
            . '<p class="text-xs text-gray-400 mt-1">' . h(notif_waktu($n['timestamp'])) . '</p></div>';
    }
}

$wa_bantuan = '';
$resProfile = $conn->query("SELECT telepon FROM profile LIMIT 1");
if ($resProfile && $rowProfile = $resProfile->fetch_assoc()) {
    $wa_bantuan = preg_replace('/[^0-9]/', '', (string)$rowProfile['telepon']);
    if (substr($wa_bantuan, 0, 1) === '0') {
        $wa_bantuan = '62' . substr($wa_bantuan, 1);
    }
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tagihan &amp; Pembayaran | Netter</title>
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" rel="stylesheet">
    <style>
        .sidebar-nav a { display: flex; align-items: center; gap: 0.75rem; padding: 0.6rem 0.9rem; border-radius: 0.6rem; color: #cbd5e1; font-size: 0.9rem; }
        .sidebar-nav a:hover { background: rgba(255,255,255,0.08); color: #fff; }
        .sidebar-nav a.active { background: #2563eb; color: #fff; font-weight: 600; }
        .sidebar-nav a i { width: 1.25rem; text-align: center; }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 0.9rem; box-shadow: 0 1px 2px rgba(0,0,0,0.04); }
    </style>
</head>
<body class="font-sans bg-gray-100 text-gray-800">

    <!-- ===== Sidebar desktop ===== -->
    <aside class="hidden lg:flex flex-col fixed inset-y-0 left-0 w-64 z-40 text-white" style="background: linear-gradient(180deg, #0d1b3e 0%, #0a1128 100%);">
        <a href="index.php" class="flex items-center gap-2 px-5 pt-6 pb-5">
            <img src="../img/logo-netter-n.png" alt="Netter" class="h-9 w-9 object-contain">
            <span class="text-xl font-bold tracking-tight">Netter</span>
        </a>
        <nav class="sidebar-nav flex-1 px-3 space-y-1 overflow-y-auto">
            <a href="index.php"><i class="fas fa-home"></i>Beranda</a>
            <a href="payment.php" class="active"><i class="fas fa-file-invoice-dollar"></i>Tagihan &amp; Pembayaran</a>
            <a href="history_pembayaran.php"><i class="fas fa-history"></i>Riwayat Transaksi</a>
            <a href="layanan.php"><i class="fas fa-layer-group"></i>Layanan Saya</a>
            <a href="index.php#promo"><i class="fas fa-tag"></i>Promo &amp; Informasi</a>
            <a href="notif.php"><i class="fas fa-bell"></i>Notifikasi<?php if ($notif_badge > 0): ?><span class="ml-auto bg-red-500 text-white text-xs font-bold px-1.5 py-0.5 rounded-full"><?php echo $notif_badge > 99 ? '99+' : $notif_badge; ?></span><?php endif; ?></a>
            <a href="profile.php"><i class="fas fa-user"></i>Profil Saya</a>
        </nav>
        <div class="px-3 pb-3">
            <div class="rounded-xl bg-white bg-opacity-10 p-4">
                <p class="font-semibold text-sm"><i class="fas fa-headset mr-1"></i> Butuh Bantuan?</p>
                <p class="text-xs text-gray-300 mt-1">Hubungi kami melalui WhatsApp</p>
                <?php if ($wa_bantuan): ?>
                <a href="https://wa.me/<?php echo h($wa_bantuan); ?>" target="_blank" rel="noopener" class="mt-3 flex items-center justify-center gap-2 bg-green-500 hover:bg-green-600 text-white text-sm font-semibold py-2 rounded-lg"><i class="fab fa-whatsapp"></i>Chat Sekarang</a>
                <?php endif; ?>
            </div>
            <a href="logout.php" class="mt-3 flex items-center gap-3 px-3 py-2 rounded-lg text-sm text-gray-300 hover:bg-white hover:bg-opacity-10 hover:text-white"><i class="fas fa-sign-out-alt w-5 text-center"></i>Keluar</a>
        </div>
    </aside>

    <!-- ===== Area utama ===== -->
    <div class="lg:ml-64 min-h-screen flex flex-col">

        <!-- Top bar mobile -->
        <div class="lg:hidden sticky top-0 z-30 bg-white border-b flex items-center justify-between px-4 py-3">
            <a href="index.php" class="flex items-center gap-2">
                <img src="../img/logo-netter-n.png" alt="Netter" class="h-8 w-8 object-contain">
                <span class="text-lg font-bold text-gray-900">Netter</span>
            </a>
            <div class="flex items-center gap-1">
                <div class="relative">
                    <button type="button" onclick="toggleDropdown('dd-notif-mobile')" class="relative p-2 text-gray-600 hover:text-blue-600" title="Notifikasi"><i class="fas fa-bell text-lg"></i><?php if ($notif_badge > 0): ?><span class="absolute top-0 right-0 bg-red-500 text-white font-bold rounded-full flex items-center justify-center" style="min-width:1.25rem;height:1.25rem;font-size:11px;"><?php echo $notif_badge > 99 ? '99+' : $notif_badge; ?></span><?php endif; ?></button>
                    <div id="dd-notif-mobile" class="hidden absolute right-0 mt-2 bg-white border rounded-xl shadow-lg z-50 overflow-hidden" style="width:min(20rem, calc(100vw - 2rem));">
                        <div class="px-4 py-3 border-b flex items-center justify-between">
                            <span class="font-bold text-sm text-gray-900">Notifikasi</span>
                            <?php if ($notif_badge > 0): ?><span class="bg-red-500 text-white text-xs font-bold px-2 py-0.5 rounded-full"><?php echo $notif_badge > 99 ? '99+' : $notif_badge; ?></span><?php endif; ?>
                        </div>
                        <div class="max-h-80 overflow-y-auto"><?php echo $notif_dropdown_html; ?></div>
                        <a href="notif.php" class="block text-center text-sm font-semibold text-blue-600 hover:bg-gray-50 border-t py-2.5">Lihat Semua</a>
                    </div>
                </div>
                <div class="relative">
                    <button onclick="toggleDropdown('dd-mobile')" class="p-2 text-gray-600 hover:text-blue-600" title="Akun"><i class="fas fa-user-circle text-xl"></i></button>
                    <div id="dd-mobile" class="hidden absolute right-0 mt-1 w-44 bg-white border rounded-lg shadow-lg py-1 z-50">
                        <a href="profile.php" class="block px-4 py-2 text-sm hover:bg-gray-100"><i class="fas fa-user mr-2 text-gray-400"></i>Profil Saya</a>
                        <a href="logout.php" class="block px-4 py-2 text-sm hover:bg-gray-100"><i class="fas fa-sign-out-alt mr-2 text-gray-400"></i>Keluar</a>
                    </div>
                </div>
            </div>
        </div>

        <main class="flex-1 px-4 lg:px-6 py-4 lg:py-6 pb-24 lg:pb-8 max-w-3xl w-full mx-auto">
            <div class="flex items-center gap-3">
                <a href="index.php" class="text-gray-600 hover:text-blue-600" title="Kembali ke Beranda"><i class="fas fa-arrow-left"></i></a>
                <h1 class="text-xl lg:text-2xl font-bold text-gray-900">Tagihan &amp; Pembayaran</h1>
            </div>

            <?php if ($show_waiting): ?>
            <!-- Kembali dari Midtrans: status menunggu (isi sama dengan bayar.php) -->
            <section class="card p-8 mt-4 text-center">
                <h2 class="text-yellow-600 text-2xl font-bold mb-4">Menunggu Pembayaran</h2>
                <?php if ($transaction_status === 'pending'): ?>
                <p class="mt-2 text-gray-600">Silakan selesaikan pembayaran kamu.</p>
                <?php else: ?>
                <div class="text-gray-600">Status: <?php echo h($transaction_status); ?></div>
                <?php endif; ?>
                <div class="mt-4 text-sm text-gray-500"><?php echo h($order_id); ?></div>
                <div class="mt-6 flex gap-2 justify-center">
                    <a href="payment.php" class="inline-block bg-blue-600 text-white px-4 py-2 rounded-lg hover:bg-blue-700 font-semibold">Kembali ke Pembayaran</a>
                    <a href="index.php" class="inline-block bg-gray-200 text-gray-700 px-4 py-2 rounded-lg hover:bg-gray-300 font-semibold">Beranda</a>
                </div>
            </section>
            <?php elseif (!$data_pelanggan): ?>
            <section class="card p-5 mt-4">
                <p class="text-sm text-red-700 bg-red-50 border border-red-200 rounded-lg px-4 py-3">Data pelanggan tidak ditemukan. Silakan login ulang.</p>
            </section>
            <?php elseif (!$proformaData): ?>
            <section class="card p-5 mt-4">
                <p class="text-sm text-gray-600">Belum ada tagihan untuk layanan Anda.</p>
            </section>
            <?php else: ?>
            <!-- Rincian tagihan (komponen sama dengan bayar.php) -->
            <section class="card p-5 mt-4">
                <h2 class="font-bold text-gray-900"><i class="far fa-file-alt text-blue-600 mr-2"></i>Tagihan Terbaru</h2>
                <dl class="mt-3 space-y-2 text-sm">
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">ID Pelanggan</dt><dd class="font-semibold text-right"><?php echo h($data_pelanggan['id_pelanggan']); ?></dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">Nama Pelanggan</dt><dd class="font-semibold text-right"><?php echo h($data_pelanggan['nama_pelanggan']); ?></dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">Email</dt><dd class="font-semibold text-right break-all"><?php echo h($data_pelanggan['email']); ?></dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">No. HP</dt><dd class="font-semibold text-right"><?php echo h($data_pelanggan['no_hp']); ?></dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">Status</dt><dd><span class="inline-flex items-center gap-2 px-3 py-1 text-xs font-semibold border rounded-full <?php echo $badge['class']; ?>"><span><?php echo $badge['icon']; ?></span><?php echo $badge['label']; ?></span></dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">Layanan</dt><dd class="font-semibold text-right"><?php echo h($layanan); ?></dd></div>
                    <?php if ($addon_nilai != 0): ?>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">Addon <span class="text-xs text-gray-400 italic">(<?php echo h($addon_nama); ?>)</span></dt><dd class="font-semibold text-right"><?php echo formatRupiah($addon_nilai); ?></dd></div>
                    <?php endif; ?>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">Tagihan</dt><dd class="font-semibold text-right"><?php echo formatRupiah($tagihan); ?></dd></div>
                    <?php if ($biaya_instalasi != 0): ?>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">Biaya Pasang</dt><dd class="font-semibold text-right"><?php echo formatRupiah($biaya_instalasi); ?></dd></div>
                    <?php endif; ?>
                    <?php if ($pajak != 0): ?>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">PPn 11%</dt><dd class="font-semibold text-right"><?php echo formatRupiah($pajak); ?></dd></div>
                    <?php endif; ?>
                    <?php if ($diskon != 0): ?>
                    <div class="flex justify-between gap-2"><dt class="text-gray-500">Diskon</dt><dd class="font-semibold text-right">-<?php echo formatRupiah($diskon); ?></dd></div>
                    <?php endif; ?>
                    <div class="flex justify-between gap-2 pt-2 border-t"><dt class="text-gray-700 font-bold">Total Tagihan</dt><dd class="text-lg font-bold text-right"><?php echo formatRupiah($total_tagihan_keseluruhan); ?></dd></div>
                </dl>
                <button
                    id="pay-button"
                    class="mt-4 w-full text-white font-bold py-2.5 px-4 rounded-lg <?php echo $isUnpaid ? 'bg-blue-600 hover:bg-blue-700' : 'bg-gray-400 opacity-60 cursor-not-allowed'; ?>"
                    <?php echo $isUnpaid ? '' : 'disabled'; ?>>
                    <?php echo $isUnpaid ? 'Bayar' : 'Sudah Dibayar'; ?>
                </button>
                <a href="history_pembayaran.php" class="mt-2 flex items-center justify-center gap-2 border hover:bg-gray-50 font-semibold py-2.5 rounded-lg"><i class="far fa-file-alt"></i>Riwayat Pembayaran</a>
            </section>
            <?php endif; ?>
        </main>

        <!-- Bottom nav mobile -->
        <nav class="lg:hidden fixed bottom-0 left-0 right-0 z-40 bg-white border-t flex justify-around py-2">
            <a href="index.php" class="flex flex-col items-center text-gray-500 hover:text-blue-600 w-16"><i class="fas fa-home text-lg"></i><span class="text-xs">Beranda</span></a>
            <a href="payment.php" class="flex flex-col items-center text-blue-600 w-16"><i class="far fa-credit-card text-lg"></i><span class="text-xs font-semibold">Tagihan</span></a>
            <a href="layanan.php" class="flex flex-col items-center text-gray-500 hover:text-blue-600 w-16"><i class="fas fa-layer-group text-lg"></i><span class="text-xs">Layanan</span></a>
            <a href="history_pembayaran.php" class="flex flex-col items-center text-gray-500 hover:text-blue-600 w-16"><i class="fas fa-history text-lg"></i><span class="text-xs">Transaksi</span></a>
            <a href="profile.php" class="flex flex-col items-center text-gray-500 hover:text-blue-600 w-16"><i class="far fa-user text-lg"></i><span class="text-xs">Profil</span></a>
        </nav>
    </div>

    <?php if ($isUnpaid && !$show_waiting): ?>
    <!-- Modal pilih metode (sama dengan bayar.php) -->
    <div id="metode-modal" class="fixed inset-0 bg-black bg-opacity-60 hidden items-center justify-center z-50 p-4">
        <div class="bg-white p-6 rounded-2xl shadow-2xl max-w-sm w-full text-center relative">
            <button id="metode-modal-close" class="absolute top-3 right-3 w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:text-gray-700 hover:bg-gray-100" aria-label="Tutup"><i class="fas fa-times"></i></button>
            <h2 class="font-bold text-xl text-gray-800 text-left">Pilih Metode Pembayaran</h2>
            <div class="mt-5 space-y-3 text-left">
                <button id="btn-metode-qris" class="w-full flex items-center gap-3 bg-white hover:bg-gray-50 text-gray-800 border border-gray-300 rounded-lg px-4 py-3 text-left">
                    <span class="w-10 h-10 shrink-0 flex items-center justify-center rounded-lg bg-gray-100 text-gray-500"><i class="fas fa-qrcode text-lg"></i></span>
                    <span class="flex-1">
                        <span class="block font-bold leading-tight">QRIS</span>
                        <span class="block text-xs text-gray-500">Semua e-wallet &amp; m-banking</span>
                    </span>
                    <span class="text-sm font-semibold text-gray-600">+ 0,7% (<?php echo formatRupiah($qrisFee); ?>)</span>
                </button>
                <button id="btn-metode-midtrans" class="w-full flex items-center gap-3 bg-white hover:bg-gray-50 text-gray-800 border border-gray-300 rounded-lg px-4 py-3 text-left">
                    <span class="w-10 h-10 shrink-0 flex items-center justify-center rounded-lg bg-gray-100 text-gray-500"><i class="fas fa-credit-card text-lg"></i></span>
                    <span class="flex-1">
                        <span class="block font-bold">Virtual Account</span>
                        <span class="block text-xs text-gray-500">BRI, BNI, Mandiri, CIMB Niaga, Permata, Other</span>
                    </span>
                    <span class="text-sm font-semibold text-gray-600">+ Rp 4.440</span>
                </button>
            </div>
        </div>
    </div>
    <!-- Modal QRIS (sama dengan bayar.php) -->
    <div id="qris-modal" class="fixed inset-0 bg-black bg-opacity-60 hidden items-center justify-center z-50 p-4">
        <div class="bg-white p-6 rounded-2xl shadow-2xl w-full max-w-md text-center overflow-y-auto relative" style="max-height: 92vh;">
            <button id="qris-modal-close" class="absolute top-3 right-3 w-8 h-8 flex items-center justify-center rounded-full text-gray-400 hover:text-gray-700 hover:bg-gray-100" aria-label="Tutup"><i class="fas fa-times"></i></button>
            <h2 class="font-bold text-xl text-gray-800 mt-2"><?php echo h($data_pelanggan['nama_pelanggan']); ?> - <?php echo h($data_pelanggan['id_pelanggan']); ?></h2>
            <?php if ($qrisError): ?>
            <p class="text-sm text-red-700 bg-red-50 border border-red-100 rounded-lg px-3 py-2 mt-4"><?php echo h($qrisError); ?></p>
            <?php else: ?>
            <div id="qris-qr-wrap" class="mt-4 inline-block bg-white border border-gray-200 rounded-2xl p-3 shadow-sm">
                <img id="qris-img" src="<?php echo $qrisPngUri; ?>" alt="QRIS dinamis" class="block" style="width:240px;height:240px;">
            </div>
            <?php if (!empty($qrisPngUriAlt)): ?>
            <button type="button" id="qris-switch" class="mt-3 text-sm font-medium text-teal-700 underline">Reload, jika gagal scan QRIS</button>
            <?php endif; ?>
            <?php endif; ?>
            <div id="qris-rincian" class="mt-5 bg-gray-50 rounded-xl px-4 py-2.5">
                <table class="w-full text-sm text-left">
                    <tr class="border-b border-gray-200"><th class="py-2 text-gray-500 font-medium">Layanan</th><td class="py-2 text-right font-semibold text-gray-800"><?php echo h($layanan); ?></td></tr>
                    <tr class="border-b border-gray-200"><th class="py-2 text-gray-500 font-medium">Tagihan</th><td class="py-2 text-right font-semibold text-gray-800"><?php echo formatRupiah($tagihan); ?></td></tr>
                    <?php if ($addon_nilai != 0): ?>
                    <tr class="border-b border-gray-200"><th class="py-2 text-gray-500 font-medium">Addon (<?php echo h($addon_nama); ?>)</th><td class="py-2 text-right font-semibold text-gray-800"><?php echo formatRupiah($addon_nilai); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($biaya_instalasi != 0): ?>
                    <tr class="border-b border-gray-200"><th class="py-2 text-gray-500 font-medium">Biaya Pasang</th><td class="py-2 text-right font-semibold text-gray-800"><?php echo formatRupiah($biaya_instalasi); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($pajak != 0): ?>
                    <tr class="border-b border-gray-200"><th class="py-2 text-gray-500 font-medium">PPn 11%</th><td class="py-2 text-right font-semibold text-gray-800"><?php echo formatRupiah($pajak); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($diskon != 0): ?>
                    <tr class="border-b border-gray-200"><th class="py-2 text-gray-500 font-medium">Diskon</th><td class="py-2 text-right font-semibold text-gray-800">-<?php echo formatRupiah($diskon); ?></td></tr>
                    <?php endif; ?>
                    <tr class="border-b border-gray-200"><th class="py-2 text-gray-500 font-medium">Biaya Admin (0,7%)</th><td class="py-2 text-right font-semibold text-gray-800"><?php echo formatRupiah($qrisFee); ?></td></tr>
                    <?php if ($kodeUnik > 0): ?>
                    <tr class="border-b border-gray-200"><th class="py-2 text-gray-500 font-medium">Kode Unik</th><td class="py-2 text-right font-semibold text-gray-800"><?php echo formatRupiah($kodeUnik); ?></td></tr>
                    <?php endif; ?>
                    <tr><th class="py-2 font-bold text-gray-500">Total Tagihan</th><td class="py-2 text-right font-extrabold text-gray-800"><?php echo formatRupiah($qrisNominal); ?></td></tr>
                </table>
            </div>
            <?php if (!$qrisError): ?>
            <p id="qris-note" class="text-xs text-gray-400 mt-3 flex items-start gap-1.5 text-left"><i class="fas fa-info-circle mt-0.5 shrink-0"></i><span>Jangan tutup halaman ini: status diperiksa otomatis dan konfirmasi tampil begitu pembayaran terverifikasi.</span></p>
            <?php endif; ?>
            <div id="qris-actions" class="mt-4 flex gap-2">
                <button id="qris-modal-kembali" class="flex-1 flex items-center justify-center gap-2 bg-white border border-gray-300 text-gray-600 font-bold py-2 px-4 rounded-xl hover:bg-gray-50"><i class="fas fa-arrow-left"></i>Kembali</button>
                <a id="qris-download" href="<?php echo $qrisPngUri; ?>" download="qris-<?php echo h($data_pelanggan['id_pelanggan']); ?>.png" class="flex-1 bg-gray-600 hover:bg-gray-700 text-white font-bold py-2 px-4 rounded-xl"><i class="fas fa-download"></i> Download QRIS</a>
            </div>
            <div id="qris-sukses" class="hidden mt-5">
                <div class="w-16 h-16 mx-auto flex items-center justify-center rounded-full bg-teal-50 text-teal-600">
                    <i class="fas fa-check-circle text-4xl"></i>
                </div>
                <h3 class="font-bold text-lg text-gray-800 mt-3">Pembayaran Berhasil!</h3>
                <p class="text-sm text-gray-500 mt-1">Tagihan Anda sudah LUNAS. Halaman akan dimuat ulang dalam <span id="qris-hitungan">5</span> detik…</p>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <script src="<?php echo \qris_cb_midtrans_snap_js_url(); ?>" data-client-key="<?php echo h($clientKey); ?>"></script>
    <script>
        // Dropdown profil mobile.
        function toggleDropdown(id) {
            document.getElementById(id).classList.toggle('hidden');
        }
        document.addEventListener('click', function (e) {
            ['dd-mobile', 'dd-notif-mobile'].forEach(function (id) {
                var el = document.getElementById(id);
                if (el && !el.classList.contains('hidden') && !el.contains(e.target) && !e.target.closest('button[onclick*="' + id + '"]')) {
                    el.classList.add('hidden');
                }
            });
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                ['dd-mobile', 'dd-notif-mobile'].forEach(function (id) {
                    var el = document.getElementById(id);
                    if (el) el.classList.add('hidden');
                });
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
            // Nilai pembayaran diambil server dari proforma + sesi (tidak
            // dikirim lewat POST) — baris payment yang tercatat sama
            // dengan bayar.php.
            var data = new FormData();
            data.append('action', 'insert_payment');
            data.append('csrf_token', '<?php echo csrf_token(); ?>');

            fetch(window.location.href, {
                method: 'POST',
                body: data
            })
            .then(function (res) { return res.json(); })
            .then(function (res) {
                if (res.success && res.snap_token) {
                    snap.pay(res.snap_token);
                } else {
                    alert(res.error || 'Gagal menyimpan data pembayaran');
                }
            })
            .catch(function (err) {
                console.error(err);
                alert('Terjadi kesalahan');
            });
        }

        // Pengecekan status pembayaran QRIS via AJAX (pola bayar.php):
        // selama modal QRIS terbuka, status proforma ditanyakan tiap
        // 4 detik. Begitu PAID, tampilkan sukses dan muat ulang halaman
        // 5 detik kemudian.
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
            var url = window.location.pathname + '?cek_status=1&proforma=<?php echo (int)($proformaData['id'] ?? 0); ?>&id_pelanggan=<?php echo urlencode((string)($data_pelanggan['id_pelanggan'] ?? '')); ?>';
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
    var uriUtama = <?php echo json_encode($qrisPngUri ?? '') ; ?>;
    var uriAlt = <?php echo json_encode($qrisPngUriAlt ?? '') ; ?>;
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
