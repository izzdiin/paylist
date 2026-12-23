<?php
namespace Midtrans;

session_start();
require_once('../db_config.php');
require_once('midtrans-php-master/Midtrans.php');
require_once(__DIR__ . '/kode_unik_alloc.php');

// Hanya idtrx yang diambil dari URL; seluruh data tagihan dimuat dari database.
$idtrx = isset($_GET['idtrx']) ? trim($_GET['idtrx']) : '';
if ($idtrx === '') {
    die("ID transaksi tidak ditemukan.");
}

$stmt = $conn->prepare("SELECT id, kode_unik, nama_pelanggan, id_pelanggan, layanan, tagihan, status FROM payment WHERE idtrx = ? ORDER BY waktu DESC");
$stmt->bind_param("s", $idtrx);
$stmt->execute();
$trx = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$trx) {
    die("Transaksi tidak ditemukan.");
}

if (isset($_GET['cek_status'])) {
    header('Content-Type: application/json');
    echo json_encode(['status' => $trx['status'], 'paid' => $trx['status'] === 'PAID']);
    $conn->close();
    exit;
}

if ($trx['status'] !== 'UNPAID') {
    die("Transaksi ini sudah diproses (status: " . htmlspecialchars($trx['status'], ENT_QUOTES, 'UTF-8') . ").");
}

$customer_name = $trx['nama_pelanggan'];
$customer_phone = $trx['id_pelanggan'];
$layanan = $trx['layanan'];
$amount = (int)$trx['tagihan'];

if ($amount <= 0) {
    die("Nominal transaksi tidak valid.");
}

if ($layanan === 'TopUp-Saldo') {
    // Topup saldo: wajib login sebagai mitra pemilik transaksi ini
    if (!isset($_SESSION['no_hp']) || $_SESSION['no_hp'] !== $customer_phone) {
        header("Location: /mitra/login.php");
        exit;
    }
    $stmt = $conn->prepare("SELECT email FROM mitra WHERE no_hp = ?");
    $stmt->bind_param("s", $customer_phone);
    $stmt->execute();
    $mitraRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $customer_email = $mitraRow ? $mitraRow['email'] : '';
} else {
    // Pembayaran tagihan: email hanya untuk kuitansi Midtrans
    $customer_email = isset($_GET['customer_email']) ? $_GET['customer_email'] : '';
}

$sql = "SELECT clientKey, serverKey, idMerchant FROM midtrans LIMIT 1";
$result = $conn->query($sql);

if ($result->num_rows > 0) {
    $row = $result->fetch_assoc();
    $clientKey = $row['clientKey'];
    $serverKey = $row['serverKey'];
    $midtransMerchantId = $row['idMerchant'] ?? null;
} else {
    die("Kunci Midtrans tidak ditemukan di database.");
}

// --- Opsi QRIS Paylist (hanya tagihan pelanggan, bukan top-up saldo) ---
$qrisData = null;
if (isset($_GET['qris'])) {
    try {
        require_once(__DIR__ . '/../paylist/qris_helper.php');
        require_once('phpqrcode/qrlib.php');
        $rowId = (int)$trx['id'];
        $kodeUnik = ($trx['kode_unik'] !== null) ? (int)$trx['kode_unik'] : null;
        // Legacy duplikat (perbaikan kode unik tahap 3, desain §3): bila
        // kode baris ini juga dipegang payment UNPAID lain yang LEBIH TUA,
        // baris inilah yang lebih muda — lepas kodenya dan lahir ulang
        // lewat blok alokasi di bawah, persis perlakuan kelahiran baru.
        // Umur ditentukan id (auto-increment, monoton terhadap urutan
        // pembuatan); kolom waktu bisa seri pada detik yang sama. Bila
        // baris ini yang lebih tua atau tidak ada duplikat, tidak berubah.
        if ($kodeUnik !== null) {
            // Audit54: duplikat dihitung atas UNPAID+PENDING (kandidat matcher).
            // Audit55: EXPIRED berkode unik juga kandidat — kode yang
            // dipegang baris EXPIRED lebih tua tidak dipakai ulang.
            // Audit56 D36: pemegang EXPIRED yang sudah retired / batas
            // retensi terlampaui tidak lagi memegang kode; yang datanya
            // tidak terbukti tetap memegang (held fail-closed).
            $dupStmt = $conn->prepare("SELECT id, status, kode_unik, expired_at, code_retired_at, nama_mitra FROM payment WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik = ? AND id < ?");
            $dupStmt->bind_param('ii', $kodeUnik, $rowId);
            $dupStmt->execute();
            $adaYangLebihTua = false;
            $dupRes = $dupStmt->get_result();
            while ($dupRow = $dupRes->fetch_assoc()) {
                if (paylist_d36_row_held($conn, $dupRow)) { $adaYangLebihTua = true; break; }
            }
            $dupStmt->close();
            if ($adaYangLebihTua) {
                $lepasStmt = $conn->prepare("UPDATE payment SET kode_unik = NULL WHERE id = ? AND kode_unik = ?");
                $lepasStmt->bind_param('ii', $rowId, $kodeUnik);
                $lepasStmt->execute();
                $lepasStmt->close();
                error_log('Kode unik legacy duplikat: payment ' . $rowId . ' melepas kode ' . $kodeUnik . ' (dipegang payment UNPAID lebih tua), lahir ulang.');
                $kodeUnik = null;
            }
        }
        if ($kodeUnik === null) {
            // Kode unik rentang warganet 059-199 (keputusan owner 9 Des 2026; v2New 200-999): terkecil yang tidak sedang
            // dipakai baris UNPAID lain; penetapan malas yang aman-lomba,
            // meniru pola bayarQris.php v2New.
            $kodeUnik = warganet_alokasi_kode_unik($conn, $rowId, $amount);
        }
        if ($kodeUnik !== null) {
            $qrisFee = (int)ceil($amount * 0.007);
            $qrisNominal = $amount + $qrisFee + $kodeUnik;
            $staticPayload = null;
            $qres = $conn->query("SELECT payload FROM qris_statis ORDER BY id ASC LIMIT 1");
            if ($qres && ($qrow = $qres->fetch_assoc())) { $staticPayload = $qrow['payload']; }
            if ($staticPayload) {
                $dynPayload = qris_static_to_dynamic($staticPayload, $qrisNominal);
                $qrTmp = tempnam(sys_get_temp_dir(), 'qris');
                \QRcode::png($dynPayload, $qrTmp, \QR_ECLEVEL_L, 6, 2);
                $pngBytes = file_get_contents($qrTmp);
                @unlink($qrTmp);
                $qrisData = [
                    'kode' => $kodeUnik,
                    'fee' => $qrisFee,
                    'nominal' => $qrisNominal,
                    'img' => 'data:image/png;base64,' . base64_encode($pngBytes),
                ];
            }
        }
    } catch (\Throwable $e) {
        $qrisData = null;
    }
}

// Audit58: binding alokasi checkout immutable sebelum token Snap
// dibuat (order_id = idtrx, nominal persis = tagihan server,
// akun = idMerchant terkonfigurasi). Idempoten untuk render
// ulang checkout yang sama; konflik = checkout ditahan
// fail-closed karena callback tanpa binding akan dikarantina.
try {
    require_once __DIR__ . '/../paylist/callback_alloc.php';
    [$bindSt, $bindWhy] = \paylist_cb_checkout_bind($conn, 'midtrans', (string)$idtrx,
        (int)$trx['id'], (string)$trx['id_pelanggan'], (int)$amount, (int)$amount,
        'IDR', (string)($midtransMerchantId ?? ''));
} catch (\Throwable $e) { $bindSt = 'conflict'; $bindWhy = 'binding checkout gagal dicatat'; }
if ($bindSt !== 'bound' && $bindSt !== 'duplicate') {
    die("Checkout ditahan: " . htmlspecialchars((string)$bindWhy, ENT_QUOTES, 'UTF-8'));
}

// Tutup koneksi
$conn->close();

// Set Your server key
Config::$serverKey = $serverKey;
Config::$clientKey = $clientKey;

// Uncomment for production environment
Config::$isProduction = \paylist_cb_midtrans_is_production(); // Audit60: environment checkout=callback=status
Config::$isSanitized = Config::$is3ds = true;

// Admin fee
$admin_fee = 0;
$total_amount = $amount + $admin_fee;

// Required
$transaction_details = array(
    'order_id' => $idtrx,
    'gross_amount' => $total_amount, // Total amount includes admin fee
);

// Optional
$item_details = array(
    array(
        'id' => 'service1',
        'price' => $total_amount,
        'quantity' => 1,
        'name' => $layanan
    ),
);

// Optional
$customer_details = array(
    'first_name'    => $customer_name,
    'email'         => $customer_email,
    'phone'         => $customer_phone,
);

// Fill transaction details
$transaction = array(
    'transaction_details' => $transaction_details,
    'customer_details' => $customer_details,
    'item_details' => $item_details,
    'expiry' => array(
        'start_time' => date('Y-m-d H:i:s O'),
        'unit' => 'hour',
        'duration' => 1,
    ),
);

$snap_token = '';
try {
    $snap_token = Snap::getSnapToken($transaction);
} catch (\Exception $e) {
    error_log('Checkout Midtrans: ' . $e->getMessage());
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/tailwindcss/2.2.19/tailwind.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
</head>
<body class="bg-gray-100">

<div class="max-w-2xl mx-auto p-5 bg-white shadow-md rounded-lg mt-10">
    <h2 class="text-2xl font-bold mb-4 text-gray-800">Checkout Details</h2>
    <div class="mb-4">
        <p class="text-gray-700"><strong>Customer Name:</strong> <?php echo htmlspecialchars($customer_name); ?></p>
    </div>
    <div class="mb-4">
        <p class="text-gray-700"><strong>Customer Email:</strong> <?php echo htmlspecialchars($customer_email); ?></p>
    </div>
    <div class="mb-4">
        <p class="text-gray-700"><strong>Customer Phone:</strong> <?php echo htmlspecialchars($customer_phone); ?></p>
    </div>
    <div class="mb-4">
        <p class="text-gray-700"><strong>Layanan:</strong> <?php echo htmlspecialchars($layanan); ?></p>
    </div>
    <div class="mb-4">
        <p class="text-gray-700"><strong>ID Transaksi:</strong> <?php echo htmlspecialchars($idtrx); ?></p>
    </div>
    <div class="mb-4">
        <p class="text-gray-700"><strong>Total Amount:</strong> Rp <?php echo number_format($total_amount, 0, ',', '.'); ?></p>
    </div>

    <button id="pay-button" class="w-full bg-blue-500 text-white font-bold py-2 px-4 rounded hover:bg-blue-700">Bayar</button>
</div>

<!-- Modal pilih metode pembayaran -->
<div id="modal-metode" class="fixed inset-0 z-50 hidden items-center justify-center bg-black bg-opacity-50 p-4">
    <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-6">
        <div class="flex items-start justify-between mb-1">
            <h3 class="text-lg font-bold text-gray-800">Pilih Metode Pembayaran</h3>
            <button type="button" onclick="tutupModalMetode()" class="text-gray-400 hover:text-gray-600 text-xl leading-none">&times;</button>
        </div>
        <button type="button" onclick="pilihQris()" class="w-full flex items-center gap-3 bg-white hover:bg-gray-50 text-gray-800 border border-gray-300 rounded-lg px-4 py-3 mb-3 text-left">
            <i class="fa-solid fa-qrcode text-2xl text-gray-500"></i>
            <span class="flex-1">
                <span class="block font-bold">QRIS</span>
                <span class="block text-xs text-gray-500">Semua e-wallet &amp; m-banking</span>
            </span>
            <span class="text-sm font-semibold text-gray-600">+ 0,7% (Rp <?php echo number_format((int)ceil($amount * 0.007), 0, ',', '.'); ?>)</span>
        </button>
        <?php if ($snap_token !== ''): ?>
        <button type="button" onclick="pilihMidtrans()" class="w-full flex items-center gap-3 bg-white hover:bg-gray-50 text-gray-800 border border-gray-300 rounded-lg px-4 py-3 text-left">
            <i class="fa-solid fa-credit-card text-2xl text-gray-500"></i>
            <span class="flex-1">
                <span class="block font-bold">Virtual Account</span>
                <span class="block text-xs text-gray-500">BRI, BNI, Mandiri, CIMB Niaga, Permata, Other</span>
            </span>
            <span class="text-sm font-semibold text-gray-600">+ Rp 4.440</span>
        </button>
        <?php else: ?>
        <p class="text-red-600 font-semibold text-sm">Midtrans sedang tidak tersedia. Silakan gunakan QRIS.</p>
        <?php endif; ?>
    </div>
</div>

<?php if ($qrisData): ?>
<!-- Modal QRIS -->
<div id="modal-qris" class="fixed inset-0 z-50 hidden items-center justify-center bg-black bg-opacity-50 p-4">
    <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-6 text-center max-h-full overflow-y-auto">
        <div class="flex items-start justify-between mb-1">
            <h3 class="text-lg font-bold text-gray-800">Bayar dengan QRIS</h3>
            <button type="button" onclick="tutupModalQris()" class="text-gray-400 hover:text-gray-600 text-xl leading-none">&times;</button>
        </div>
        <div id="qris-isi">
            <p class="text-sm text-gray-500 mb-3">Scan kode ini; status pembayaran tercek otomatis, tidak perlu konfirmasi manual.</p>
            <img src="<?php echo $qrisData['img']; ?>" alt="QRIS" class="mx-auto" style="width:240px;height:240px;">
            <p class="text-2xl font-bold text-gray-800 mt-2">Rp <?php echo number_format($qrisData['nominal'], 0, ',', '.'); ?></p>
            <div class="text-left text-sm bg-gray-50 rounded p-3 mt-3">
                <div class="flex justify-between"><span>Tagihan</span><span>Rp <?php echo number_format($amount, 0, ',', '.'); ?></span></div>
                <div class="flex justify-between"><span>Biaya admin (0,7%)</span><span>Rp <?php echo number_format($qrisData['fee'], 0, ',', '.'); ?></span></div>
                <div class="flex justify-between"><span>Kode Unik</span><span>Rp <?php echo number_format($qrisData['kode'], 0, ',', '.'); ?></span></div>
            </div>
            <a href="<?php echo $qrisData['img']; ?>" download="qris-<?php echo htmlspecialchars($idtrx, ENT_QUOTES, 'UTF-8'); ?>.png" class="inline-block mt-3 bg-gray-500 text-white px-4 py-2 rounded hover:bg-gray-700">Download QRIS</a>
        </div>
        <div id="qris-sukses" class="hidden py-6">
            <i class="fa-solid fa-circle-check text-green-500 text-5xl mb-3"></i>
            <p class="text-green-700 font-bold text-lg">Pembayaran Berhasil!<br>Tagihan Anda sudah LUNAS.</p>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
function bukaModalMetode() {
    var m = document.getElementById('modal-metode');
    m.classList.remove('hidden');
    m.classList.add('flex');
}
function tutupModalMetode() {
    var m = document.getElementById('modal-metode');
    m.classList.add('hidden');
    m.classList.remove('flex');
}
function pilihMidtrans() {
    tutupModalMetode();
    snap.pay(<?php echo json_encode($snap_token); ?>);
}
function pilihQris() {
    <?php if ($qrisData): ?>
    tutupModalMetode();
    bukaModalQris();
    <?php else: ?>
    window.location.href = 'checkout.php?idtrx=<?php echo urlencode($idtrx); ?>&qris=1<?php echo $customer_email !== '' ? '&customer_email=' . urlencode($customer_email) : ''; ?>';
    <?php endif; ?>
}
<?php if ($qrisData): ?>
var qrisTimer = null;
function bukaModalQris() {
    var m = document.getElementById('modal-qris');
    m.classList.remove('hidden');
    m.classList.add('flex');
    mulaiCekStatusQris();
}
function tutupModalQris() {
    var m = document.getElementById('modal-qris');
    m.classList.add('hidden');
    m.classList.remove('flex');
    if (qrisTimer) { clearInterval(qrisTimer); qrisTimer = null; }
}
function mulaiCekStatusQris() {
    if (qrisTimer) { return; }
    qrisTimer = setInterval(function() {
        fetch('checkout.php?cek_status=1&idtrx=<?php echo urlencode($idtrx); ?>')
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (d && d.paid) {
                    clearInterval(qrisTimer);
                    qrisTimer = null;
                    document.getElementById('qris-isi').style.display = 'none';
                    document.getElementById('qris-sukses').classList.remove('hidden');
                }
            })
            .catch(function() {});
    }, 4000);
}
window.addEventListener('load', function() { bukaModalQris(); });
<?php endif; ?>
document.getElementById('pay-button').onclick = function() { bukaModalMetode(); };
</script>
<script src="<?php echo \paylist_cb_midtrans_snap_js_url(); ?>" data-client-key="<?php echo Config::$clientKey; ?>"></script>
</body>
</html>