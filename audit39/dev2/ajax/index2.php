<?php
session_start();
require_once("../db_config.php"); // Pastikan koneksi DB tersedia

if (!isset($_SESSION['username'])) {
    header("Location: /login.php");
    exit;
}

require_once('../functions/router_scope.php');
require_once('../csrf.php'); // Audit39 P0
// Guard per-request (13 Nov 2026): wajib login + sesi router harus
// masih diizinkan untuk user ini (menutup sesi basi).
rs_requireSessionRouter($conn);

$role = $_SESSION['role'] ?? '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Dashboard Monitoring</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>

    <!-- CSS Daterangepicker & FontAwesome -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.css" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">

    <!-- SweetAlert2 CSS & JS -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <!-- CSS Flatpickr -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">

    <!-- JS Dependencies -->
    <script src="https://cdn.jsdelivr.net/npm/jquery/dist/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/moment/min/moment.min.js"></script>
    
    <!-- JS Flatpickr & Daterangepicker -->
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <script src="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.min.js"></script>
<style>
.card{
    @apply bg-white rounded-xl shadow p-5;
}
</style>
</head>
<body class="bg-gray-100">
<div class="max-w-7xl mx-auto p-4">

<!-- SUMMARY HEADER -->
<div class="flex items-center justify-between mb-3">

    <div>
        <h2 class="text-lg font-bold text-gray-700">
            Financial Summary
        </h2>

        <p class="text-sm text-gray-500">
            Income, Expense & Cash
        </p>
    </div>
    <button
        id="toggleFinance" class="w-10 h-10 rounded-xl bg-white/70 backdrop-blur border border-white/60 shadow hover:shadow-lg transition">
        <i id="financeIcon" class="fa-solid fa-chevron-down"></i>
    </button>
</div>

<!-- FINANCE CONTAINER (Disembunyikan secara default) -->
<div id="financeCards" class="hidden space-y-5 mb-5 transition-all duration-300">

    <!-- 1. CARDS SUMMARY -->
    <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
        <!-- Income -->
        <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-5">
            <i class="fa-solid fa-arrow-trend-up absolute -bottom-4 -right-4 text-8xl text-green-400 opacity-10 pointer-events-none"></i>
            <div class="flex items-center justify-between relative z-10">
                <div>
                    <div class="text-xs uppercase tracking-widest text-gray-500">Income</div>
                    <div id="income" class="text-2xl font-bold text-green-400 mt-2">Rp 0</div>
                </div>
                <div class="w-12 h-12 rounded-xl bg-green-100 flex items-center justify-center">
                    <i class="fa-solid fa-arrow-trend-up text-green-400 text-xl"></i>
                </div>
            </div>
        </div>

        <!-- Expense -->
        <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-5">
            <i class="fa-solid fa-arrow-trend-down absolute -bottom-4 -right-4 text-8xl text-red-600 opacity-10 pointer-events-none"></i>
            <div class="flex items-center justify-between relative z-10">
                <div>
                    <div class="text-xs uppercase tracking-widest text-gray-500">Expense</div>
                    <div id="expense" class="text-2xl font-bold text-red-600 mt-2">Rp 0</div>
                </div>
                <div class="w-12 h-12 rounded-xl bg-red-100 flex items-center justify-center">
                    <i class="fa-solid fa-arrow-trend-down text-red-600 text-xl"></i>
                </div>
            </div>
        </div>

        <!-- Net Income -->
        <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-5">
            <i class="fa-solid fa-chart-line absolute -bottom-4 -right-4 text-8xl text-emerald-600 opacity-10 pointer-events-none"></i>
            <div class="flex items-center justify-between relative z-10">
                <div>
                    <div class="text-xs uppercase tracking-widest text-gray-500">Net Income</div>
                    <div id="net_income" class="text-2xl font-bold text-emerald-600 mt-2">Rp 0</div>
                </div>
                <div class="w-12 h-12 rounded-xl bg-emerald-100 flex items-center justify-center">
                    <i class="fa-solid fa-chart-line text-emerald-600 text-xl"></i>
                </div>
            </div>
        </div>

        <!-- Cash -->
        <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-5">
            <i class="fa-solid fa-wallet absolute -bottom-4 -right-4 text-8xl text-blue-600 opacity-10 pointer-events-none"></i>
            <div class="flex items-center justify-between relative z-10">
                <div>
                    <div class="text-xs uppercase tracking-widest text-gray-500">Cash</div>
                    <div id="cash_end" class="text-2xl font-bold text-blue-600 mt-2">Rp 0</div>
                </div>
                <div class="w-12 h-12 rounded-xl bg-blue-100 flex items-center justify-center">
                    <i class="fa-solid fa-wallet text-blue-600 text-xl"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- 2. TABEL PENDING PAYMENT -->
    <div class="rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-5 overflow-x-auto overflow-y-auto" style="max-height: 430px;">
        <h2 class="text-lg font-bold text-gray-700 mb-3">Pending Payment</h2>
        <table class="table-auto w-full text-left text-sm">
            <thead>
                <tr class="border-b border-gray-200 text-gray-600 font-semibold">
                    <th class="px-4 py-2">Customer</th>
                    <th class="px-4 py-2">Service</th>
                    <th class="px-4 py-2">Bill</th>
                    <th class="px-4 py-2">Status</th>
                    <th class="px-4 py-2">Issue Date</th>
                    <th class="px-4 py-2 text-center">Option</th>
                </tr>
            </thead>
            <tbody>
<?php
$queryPending = "SELECT 
                    p.idtrx,
                    p.router, 
                    p.id_pelanggan, 
                    p.nama_pelanggan, 
                    p.layanan, 
                    p.total_tagihan, 
                    p.tanggal_terbit,
                    pel.no_hp,
                    pel.status_pembayaran
                 FROM proforma p
                 LEFT JOIN pelanggan pel ON p.id_pelanggan = pel.id_pelanggan
                 WHERE p.status = 'UNPAID'
                 ORDER BY p.tanggal_terbit ASC";

$resultPending = $conn->query($queryPending);
$baseUrl = "https://" . $_SERVER['HTTP_HOST'];

if ($resultPending && $resultPending->num_rows > 0) :
    while ($row = $resultPending->fetch_assoc()) :
        $namaPelanggan    = htmlspecialchars($row['nama_pelanggan'], ENT_QUOTES, 'UTF-8');
        $layanan          = htmlspecialchars($row['layanan'], ENT_QUOTES, 'UTF-8');
        $status           = htmlspecialchars($row['status_pembayaran'] ?? 'UNPAID', ENT_QUOTES, 'UTF-8');
        $noHp             = htmlspecialchars($row['no_hp'] ?? '', ENT_QUOTES, 'UTF-8');
        $tglTerbit        = htmlspecialchars($row['tanggal_terbit'], ENT_QUOTES, 'UTF-8');
        
        $tagihan          = $row['total_tagihan'];
        $tagihanFormatted = "Rp " . number_format($tagihan, 0, ',', '.');

        $namaSafe         = addslashes($row['nama_pelanggan']);
        $layananSafe      = addslashes($row['layanan']);

        $messageText = "*Pelanggan Yth*,\n\nTerimakasih telah bergabung menjadi bagian dari Netter, saat ini tagihan kamu telah terbit dengan detail berikut:\n\n"
                     . "Nama Pelanggan: {$row['nama_pelanggan']}\n"
                     . "ID Pelanggan: {$row['id_pelanggan']}\n"
                     . "Layanan: {$row['layanan']}\n"
                     . "Tagihan: {$tagihanFormatted}\n"
                     . "Tanggal Terbit: {$row['tanggal_terbit']}\n\n"
                     . "Klik tautan berikut untuk melakukan pembayaran {$baseUrl}/bayar/{$row['id_pelanggan']}\n\n"
                     . "_Pesan ini otomatis dikirimkan melalui sistem, harap abaikan jika telah melakukan pembayaran._\n\nSalam";
                     
        $whatsappMessage = urlencode($messageText);
?>
                <tr class="hover:bg-gray-50/80 transition-colors border-b border-gray-100">
                    <td class="px-4 py-2 font-medium text-gray-800"><?= $namaPelanggan ?></td>
                    <td class="px-4 py-2 text-gray-600"><?= $layanan ?></td>
                    <td class="px-4 py-2 text-gray-800 font-semibold"><?= $tagihanFormatted ?></td>
                    <td class="px-4 py-2"><span class="px-2 py-1 text-xs rounded-full bg-yellow-100 text-yellow-700 font-medium"><?= $status ?></span></td>
                    <td class="px-4 py-2 text-gray-500"><?= $tglTerbit ?></td>
                    <td class="px-4 py-2 text-center">
                        <a href="javascript:void(0);" 
                           onclick="sendWhatsapp('<?= $noHp ?>', '<?= $whatsappMessage ?>')" 
                           class="text-yellow-600 hover:text-yellow-700 mr-2" 
                           title="Klik untuk reminder tagihan">
                            <i class="fa-solid fa-envelope"></i>
                        </a>
                        |
                        <a href="javascript:void(0);" 
                           onclick="prosesBayarAjax('<?= $row['id_pelanggan'] ?>', '<?= $namaSafe ?>', '<?= $layananSafe ?>', '<?= $tagihan ?>', this)" 
                           class="text-green-600 hover:text-green-700 ml-2" 
                           title="Klik saat pelanggan sudah bayar!">
                            <i class="fas fa-money-bill-wave"></i>
                        </a>
                    </td>
                </tr>
<?php 
    endwhile;
else : 
?>
                <tr>
                    <td colspan="6" class="px-4 py-4 text-center text-gray-400">Tidak ada pending payment.</td>
                </tr>
<?php endif; ?>
            </tbody>
        </table>
    </div>

</div>

<!-- CLIENT STATUS -->
<div class="grid grid-cols-1 lg:grid-cols-2 gap-5 mb-6">

    <!-- PPPoE -->
    <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-4">
        <i class="fa-solid fa-users absolute -right-6 text-[12rem] text-blue-500 opacity-[0.07] pointer-events-none select-none"></i>
        <div class="relative z-10 flex justify-between items-start">
            <div>
                <h2 class="uppercase text-sm tracking-widest text-gray-500">
                    PPPoE
                </h2>
            </div>
        </div>
        <div class="relative z-10 grid grid-cols-2 gap-2 mt-6">
            <div>
                <div class="flex items-end gap-2">
                    <span id="pppoe_active" class="text-5xl font-black">0</span>
                    <span class="mb-2 text-gray-500">Online</span>
                </div>
            </div>
            <div class="border-l pl-6">
                <div class="flex items-end gap-2">
                    <span id="offlinePppoe" class="text-5xl font-black text-red-500">0</span>
                    <span class="mb-2 text-gray-500">Offline</span>
                </div>
            </div>
        </div>

        <div class="relative z-10 mt-6 flex justify-between items-end">
            <div>
                <div class="text-gray-500 font-semibold mb-2">
                    Current Offline
                </div>
                <div id="latestPppoeOffline" class="flex flex-wrap gap-2"></div>
            </div>

            <button id="btnViewOfflinePppoe" class="rounded-xl bg-white shadow px-4 py-2 hover:shadow-lg transition">
                View All
                <i class="fa-solid fa-chevron-right ml-2"></i>
            </button>
        </div>

    </div>

    <!-- STATIC -->
    <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-4">

        <i class="fa-solid fa-network-wired absolute -right-8 text-[12rem] text-green-500 opacity-[0.07] pointer-events-none select-none"></i>

        <div class="relative z-10 flex justify-between items-start">
            <h2 class="uppercase text-sm tracking-widest text-gray-500">
                Static
            </h2>
        </div>

        <div class="relative z-10 grid grid-cols-2 gap-2 mt-6">
            <div>
                <div class="flex items-end gap-2">
                    <span id="static_online" class="text-5xl font-black">0</span>
                    <span class="mb-2 text-gray-500">Online</span>
                </div>
            </div>

            <div class="border-l pl-6">
                <div class="flex items-end gap-2">
                    <span id="static_offline" class="text-5xl font-black text-red-500">0</span>
                    <span class="mb-2 text-gray-500">Offline</span>
                </div>
            </div>
        </div>

        <div class="relative z-10 mt-6 flex justify-between items-end">
            <div>
                <div class="text-gray-500 font-semibold mb-2">
                    Current Offline
                </div>
                <div id="latestStaticOffline" class="flex flex-wrap gap-2"></div>
            </div>

            <button id="btnViewOffline" class="rounded-xl bg-white shadow px-4 py-2 hover:shadow-lg transition">
                View All
                <i class="fa-solid fa-chevron-right ml-2"></i>
            </button>
        </div>
    </div>
</div>

<div class="flex flex-col lg:flex-row gap-5 items-stretch w-full overflow-hidden pb-6">
    
    <!-- SYSTEM INFO CONTAINER -->
    <div id="systemInfoCol" class="w-full lg:w-1/3 transition-all duration-500 ease-in-out origin-left flex flex-col shrink-0">
        <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-4 flex flex-col h-full">
            
            <div class="flex items-center justify-between mb-5">
                <h2 class="uppercase text-sm tracking-widest text-gray-500 font-bold">
                    System Info
                </h2>
                <button id="btnHideSystem" class="w-8 h-8 rounded-lg bg-gray-100/80 hover:bg-gray-200 flex items-center justify-center transition shadow-sm text-gray-500">
                    <i class="fa-solid fa-chevron-left"></i>
                </button>
            </div>
            
            <div id="systemInfoContent" class="flex flex-col flex-grow transition-opacity duration-300 opacity-100">
                <table class="w-full text-sm mb-5">
                    <tr>
                        <td class="font-semibold py-2">Model</td>
                        <td>
                            <span id="router_model">-</span>
                            <span id="model" class="text-gray-500">-</span>
                        </td>
                    </tr>
                    <tr>
                        <td class="font-semibold py-2">Processor</td>
                        <td>
                            <span id="cpu_count">-</span> Core
                            <span id="cpu_name" class="text-gray-500">-</span>
                        </td>
                    </tr>
                    <tr>
                        <td class="font-semibold py-2">Version</td>
                        <td id="version">-</td>
                    </tr>
                    <tr>
                        <td class="font-semibold py-2">Uptime</td>
                        <td id="uptime">-</td>
                    </tr>
                </table>

                <div class="space-y-3.5">
                    <div>
                        <div class="flex justify-between text-sm mb-1">
                            <span class="text-gray-600">CPU Load</span>
                            <span id="cpu_text" class="font-semibold">0%</span>
                        </div>
                        <div class="bg-gray-200 rounded-full h-2.5">
                            <div id="cpu_bar" class="h-2.5 rounded-full bg-green-500" style="width:6%"></div>
                        </div>
                    </div>
                    <div>
                        <div class="flex justify-between text-sm mb-1">
                            <span class="text-gray-600">Memory Usage</span>
                            <span id="memory_text" class="font-semibold">0%</span>
                        </div>
                        <div class="bg-gray-200 rounded-full h-2.5">
                            <div id="memory_bar" class="h-2.5 rounded-full bg-green-500" style="width:20%"></div>
                        </div>
                    </div>
                    <div>
                        <div class="flex justify-between text-sm mb-1">
                            <span class="text-gray-600">Storage Usage</span>
                            <span id="storage_text" class="font-semibold">0%</span>
                        </div>
                        <div class="bg-gray-200 rounded-full h-2.5">
                            <div id="storage_bar" class="h-2.5 rounded-full bg-green-500" style="width:22%"></div>
                        </div>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3 mt-auto pt-6">
                    <div id="voltage" class="bg-blue-50 border border-blue-100 rounded-xl p-3">
                        <div class="text-xs text-gray-500 mb-1">Voltage</div>
                        <div class="font-bold text-blue-700">⚡ -</div>
                    </div>
                    <div id="cpu_temp" class="bg-orange-50 border border-orange-100 rounded-xl p-3">
                        <div class="text-xs text-gray-500 mb-1">CPU Temp</div>
                        <div class="font-bold text-orange-700">🌡️ -</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- TRAFFIC GRAPHING CONTAINER -->
    <div id="trafficGraphCol" class="w-full flex-grow transition-all duration-500 ease-in-out flex flex-col">
        <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-4 flex flex-col h-full">
            <div class="flex flex-col md:flex-row md:justify-between md:items-center gap-4 mb-5">
                <div class="flex items-center gap-3">
                    <button id="btnShowSystem" class="hidden w-8 h-8 rounded-lg bg-gray-100/80 hover:bg-gray-200 flex items-center justify-center transition shadow-sm text-gray-500">
                        <i class="fa-solid fa-chevron-right"></i>
                    </button>
                    <h2 class="uppercase text-sm tracking-widest text-gray-500 font-bold">
                        Traffic Graphing :
                        <span id="currentInterface" class="font-semibold">-</span>
                    </h2>
                </div>
                <div>
                    <select id="interfaceSelect" class="border rounded-lg px-3 py-2 focus:outline-none focus:ring focus:ring-blue-200">
                        <option>Loading...</option>
                    </select>
                    <select id="periodSelect" class="border rounded-lg px-3 py-2 focus:outline-none focus:ring focus:ring-blue-200">
                        <option value="1h">1 Hour</option>
                        <option value="1d" selected>1 Day</option>
                        <option value="1w">1 Week</option>
                        <option value="1m">1 Mounth</option>
                        <option value="1y">1 Year</option>
                    </select>
                </div>
            </div>
            
            <div id="trafficChart" class="flex-grow min-h-[350px]"></div>
            
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mt-4">
                <div class="bg-blue-50 border border-blue-100 rounded-xl p-4">
                    <div class="text-xs text-gray-500 mb-1">Download</div>
                    <div id="rx_rate" class="font-bold text-blue-600 mt-1">0 Mbps</div>
                </div>
                <div class="bg-green-50 border border-green-100 rounded-xl p-4">
                    <div class="text-xs text-gray-500 mb-1">Upload</div>
                    <div id="tx_rate" class="font-bold text-green-600 mt-1">0 Mbps</div>
                </div>
                <div class="bg-sky-50 border border-sky-100 rounded-xl p-4">
                    <div class="text-xs text-gray-500 mb-1">Total RX</div>
                    <div id="rx_bytes" class="font-bold text-sky-700 mt-1">0 B</div>
                </div>
                <div class="bg-emerald-50 border border-emerald-100 rounded-xl p-4">
                    <div class="text-xs text-gray-500 mb-1">Total TX</div>
                    <div id="tx_bytes" class="font-bold text-emerald-700 mt-1">0 B</div>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="offlineModal" class="fixed inset-0 z-50 hidden">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm"></div>
    <div class="relative flex items-center justify-center min-h-screen p-4">
        <div class="bg-white rounded-2xl sm:rounded-2xl shadow-2xl w-full max-w-md max-h-[85vh] flex flex-col overflow-hidden">
            <div class="flex justify-between items-center border-b border-gray-100 p-4">
                <h2 id="offlineModalTitle" class="text-xl font-bold flex items-center text-gray-800">
                    <i class="fa-solid fa-triangle-exclamation text-red-500 mr-2"></i>
                    Offline Client
                </h2>
                <button id="btnCloseOffline" class="text-gray-400 hover:text-red-500 transition-colors p-1">
                    <i class="fa-solid fa-xmark text-xl"></i>
                </button>
            </div>
            <div id="offlineList" class="p-4 overflow-y-auto max-h-[70vh] space-y-2.5 text-sm text-gray-600">
            </div>
        </div>
    </div>
</div>

<script>
const financeCards = document.getElementById("financeCards");
const financeIcon = document.getElementById("financeIcon");

document.getElementById("toggleFinance").addEventListener("click", function () {
    financeCards.classList.toggle("hidden");
    financeIcon.className = financeCards.classList.contains("hidden")
        ? "fa-solid fa-chevron-down"
        : "fa-solid fa-chevron-up";
});

// Fungsi Pengiriman WhatsApp
function sendWhatsapp(phone, message) {
    const decodedMessage = decodeURIComponent(message).replace(/\+/g, ' ');

    Swal.fire({
        title: 'Mengirim WhatsApp...',
        text: 'Harap tunggu...',
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    fetch('/wa/send.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ phone: phone, caption: decodedMessage })
    })
    .then(response => {
        if (!response.ok) throw new Error('Response error');
        return response.json();
    })
    .then(data => {
        Swal.fire({
            icon: 'success',
            title: 'Berhasil',
            text: 'Reminder WhatsApp berhasil dikirim!',
            timer: 2000,
            showConfirmButton: false
        });
    })
    .catch(error => {
        console.error('Error:', error);
        Swal.fire({
            icon: 'error',
            title: 'Gagal',
            text: 'Gagal mengirim pesan WhatsApp.'
        });
    });
}

// Fungsi Proses Pembayaran AJAX
function prosesBayarAjax(id, nama, layanan, tagihan, btnElement) {
    const today = new Date();
    const yyyy = today.getFullYear();
    const mm = String(today.getMonth() + 1).padStart(2, '0');
    const dd = String(today.getDate()).padStart(2, '0');
    const tglSekarang = `${yyyy}-${mm}-${dd}`;

    Swal.fire({
        title: 'Konfirmasi Pembayaran',
        html: `Apakah Anda yakin ingin memproses pembayaran manual untuk <b>${nama}</b> sebesar <b>Rp ${Number(tagihan).toLocaleString('id-ID')}</b>?`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#16a34a',
        cancelButtonColor: '#d33',
        confirmButtonText: 'Ya, Lunaskan!',
        cancelButtonText: 'Batal'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({
                title: 'Memproses Pembayaran...',
                text: 'Harap tunggu, sedang memperbarui status MikroTik & sistem.',
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            $.ajax({
                url: '/finance/in.php',
                type: 'POST',
                data: {
                    id: id,
                    nama: nama,
                    layanan: layanan,
                    tagihan: tagihan,
                    tanggal_pembayaran: tglSekarang,
                    csrf_token: <?= json_encode(csrf_token()) ?>
                },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: 'Berhasil!',
                            text: response.message,
                            timer: 2000,
                            showConfirmButton: false
                        });

                        $(btnElement).closest('tr').fadeOut(500, function() {
                            $(this).remove();
                        });
                    } else {
                        Swal.fire('Gagal!', response.message, 'error');
                    }
                },
                error: function(xhr) {
                    let errorMsg = 'Terjadi kesalahan sistem.';
                    if (xhr.responseJSON && xhr.responseJSON.message) {
                        errorMsg = xhr.responseJSON.message;
                    }
                    Swal.fire('Error!', errorMsg, 'error');
                }
            });
        }
    });
}

document.getElementById('btnHideSystem').addEventListener('click', function() {
    const systemCol = document.getElementById('systemInfoCol');
    const systemContent = document.getElementById('systemInfoContent');
    const showBtn = document.getElementById('btnShowSystem');

    systemContent.classList.replace('opacity-100', 'opacity-0');
    
    setTimeout(() => {
        systemCol.classList.replace('lg:w-1/3', 'lg:w-0');
        systemCol.classList.add('lg:mr-5', '-translate-x-full', 'overflow-hidden');
        showBtn.classList.remove('hidden');
        
        setTimeout(() => {
            if (typeof trafficChart !== 'undefined') {
                trafficChart.updateOptions({ chart: { height: 480 } });
            }
            window.dispatchEvent(new Event('resize'));
        }, 500);
    }, 150);
});

document.getElementById('btnShowSystem').addEventListener('click', function() {
    const systemCol = document.getElementById('systemInfoCol');
    const systemContent = document.getElementById('systemInfoContent');
    const showBtn = document.getElementById('btnShowSystem');

    if (typeof trafficChart !== 'undefined') {
        trafficChart.updateOptions({ chart: { height: 350 } });
    }

    systemCol.classList.replace('lg:w-0', 'lg:w-1/3');
    systemCol.classList.remove('lg:mr-5', '-translate-x-full', 'overflow-hidden');
    showBtn.classList.add('hidden');

    setTimeout(() => {
        systemContent.classList.replace('opacity-0', 'opacity-100');
        window.dispatchEvent(new Event('resize'));
    }, 400);
});

let labels = [], rxSeries = [], txSeries = [];

let trafficChart = new ApexCharts(document.querySelector("#trafficChart"), {
    chart: { type: "area", height: 350, toolbar: { show: true } },
    series: [
        { name: "Download", data: [] },
        { name: "Upload", data: [] }
    ],
    xaxis: { categories: [] },
    yaxis: {
        labels: { formatter: val => val.toFixed(1) + " Mbps" }
    },
    tooltip: {
        y: { formatter: val => val.toFixed(2) + " Mbps" }
    },
    stroke: { curve: "smooth" },
    dataLabels: { enabled: false }
});

trafficChart.render();

async function loadHistoryData() {
    try {
        const iface = document.getElementById("interfaceSelect")?.value || "ether5";
        const period = document.getElementById("periodSelect")?.value || "1d";

        const response = await fetch(`traffic_history.php?iface=${encodeURIComponent(iface)}&period=${period}`);
        const data = await response.json();

        if (!data.status) return;

        document.getElementById("rx_rate").innerText = data.latest.rx_rate;
        document.getElementById("tx_rate").innerText = data.latest.tx_rate;
        document.getElementById("rx_bytes").innerText = data.latest.rx_bytes; 
        document.getElementById("tx_bytes").innerText = data.latest.tx_bytes;

        trafficChart.updateOptions({ xaxis: { categories: data.labels } });
        trafficChart.updateSeries([
            { name: "Download", data: data.rx_series },
            { name: "Upload", data: data.tx_series }
        ]);
    } catch (error) {
        console.error("Error loading historical data", error);
    }
}

async function loadInterfaces() {
    try {
        const response = await fetch("interfaces.php");
        const data = await response.json();
        const select = document.getElementById("interfaceSelect");

        select.innerHTML = "";
        data.forEach(iface => {
            select.innerHTML += `<option value="${iface.name}">${iface.name}</option>`;
        });

        const saved = localStorage.getItem("selectedInterface");
        if (saved && [...select.options].some(o => o.value === saved)) {
            select.value = saved;
        }

        document.getElementById("currentInterface").innerText = select.value;
    } catch (error) {
        console.error(error);
    }
}

document.getElementById("interfaceSelect").addEventListener("change", function() {
    localStorage.setItem("selectedInterface", this.value);
    document.getElementById("currentInterface").innerText = this.value;

    labels = []; rxSeries = []; txSeries = [];
    trafficChart.updateSeries([{ name: "Download", data: [] }, { name: "Upload", data: [] }]);

    loadRealtime(); 
    loadHistoryData();  
});

document.getElementById("periodSelect")?.addEventListener("change", loadHistoryData);

function updateBar(barId, textId, value) {
    const bar = document.getElementById(barId);
    const text = document.getElementById(textId);

    bar.style.width = value + "%";
    text.innerText = value + "%";

    if (value < 50) {
        bar.className = "h-3 rounded bg-green-500";
    } else if (value < 80) {
        bar.className = "h-3 rounded bg-yellow-500";
    } else {
        bar.className = "h-3 rounded bg-red-500";
    }
}

async function loadRealtime() {
    try {
        const iface = document.getElementById("interfaceSelect")?.value || "ether5";
        const response = await fetch("realtime.php?iface=" + encodeURIComponent(iface));
        const data = await response.json();

        if (!data.status) return;

        document.getElementById("currentInterface").innerText = data.interface;
        document.getElementById("router_model").innerText = data.router_model ?? "-";
        document.getElementById("model").innerText = data.model ?? "-";
        document.getElementById("cpu_name").innerText = data.cpu_name ?? "-";
        document.getElementById("cpu_count").innerText = data.cpu_count ?? "-";
        document.getElementById("version").innerText = data.version ?? "-";
        document.getElementById("uptime").innerText = data.uptime ?? "-";

        document.getElementById("voltage").innerHTML = `
            <div class="text-xs text-gray-500 mb-1">Voltage</div>
            <div class="font-bold text-blue-700">⚡ ${data.voltage} V</div>`;

        document.getElementById("cpu_temp").innerHTML = `
            <div class="text-xs text-gray-500 mb-1">CPU Temp</div>
            <div class="font-bold text-orange-700">🌡️ ${data.cpu_temp} °C</div>`;

        updateBar("cpu_bar", "cpu_text", parseInt(data.cpu_load) || 0);
        updateBar("memory_bar", "memory_text", parseInt(data.memory_percent) || 0);
        updateBar("storage_bar", "storage_text", parseInt(data.storage_percent) || 0);
    } catch (error) {
        console.error("Realtime Error", error);
    }
}

let staticClients = [];
let staticOfflineClients = [];
let pppoeOfflineClients = [];

async function loadStaticClients() {
    try {
        const response = await fetch("ping.php");
        const data = await response.json();

        if (!data.success) return;

        staticClients = data.data;
        staticOfflineClients = data.static_offline ?? [];
        pppoeOfflineClients = data.pppoe_offline ?? [];
        
        renderCurrentOffline("latestStaticOffline", staticOfflineClients);
        renderCurrentOffline("latestPppoeOffline", pppoeOfflineClients);

        document.getElementById("static_online").innerText = data.summary.static.online;
        document.getElementById("static_offline").innerText = data.summary.static.offline;
        document.getElementById("pppoe_active").innerText = data.summary.pppoe.online;
        document.getElementById("offlinePppoe").innerText = data.summary.pppoe.offline;
    } catch (error) {
        console.error("Load Static Client Error", error);
    }
}

function renderCurrentOffline(containerId, clients) {
    const container = document.getElementById(containerId);
    if (!container) return;

    if (clients.length === 0) {
        container.innerHTML = `<span class="px-3 py-1 rounded-full bg-green-100 text-green-700 text-xs">No offline devices found</span>`;
        return;
    }

    container.innerHTML = clients.slice(0, 3).map(client => `
        <span class="px-3 py-1 rounded-full bg-red-500 text-white text-xs">${client.nama}</span>
    `).join("");
}

function showOfflineModal(type = "STATIC") {
    const title = document.getElementById("offlineModalTitle");
    if (title) {
        title.innerHTML = type === "STATIC"
            ? `<i class="fa-solid fa-network-wired text-red-500 mr-2"></i>Offline Static Client`
            : `<i class="fa-solid fa-users text-red-500 mr-2"></i>Offline PPPoE Client`;
    }

    const clients = type === "STATIC" ? staticOfflineClients : pppoeOfflineClients;
    const list = document.getElementById("offlineList");
    if (!list) return;

    if (clients.length === 0) {
        const clientType = type === "STATIC" ? "Static" : "PPPoE";
        list.innerHTML = `
            <div class="text-center py-10">
                <i class="fa-solid fa-circle-check text-green-500 text-6xl mb-4"></i>
                <div class="text-xl font-semibold">No offline ${clientType} devices found</div>
            </div>`;
    } else {
        list.innerHTML = clients.map(client => type === "STATIC" ? `
            <div class="rounded-xl border p-4 hover:bg-gray-50 transition">
                <div class="flex justify-between">
                    <div>
                        <div class="font-bold">${client.id}</div>
                        <div class="text-gray-700">${client.nama}</div>
                        <div class="text-sm text-gray-500">${client.ip}</div>
                    </div>
                    <div class="text-right">
                        <span class="px-3 py-1 rounded-full bg-red-100 text-red-600 text-xs">OFFLINE</span>
                        <div class="text-xs text-gray-500 mt-2">Packet Loss : ${client.packet_loss}</div>
                        <div class="text-xs text-gray-500">Ping : ${client.ping_time}</div>
                    </div>
                </div>
            </div>` : `
            <div class="rounded-xl border p-4 hover:bg-gray-50 transition">
                <div class="flex justify-between">
                    <div>
                        <div class="font-bold">${client.id}</div>
                        <div class="text-gray-700"><i class="fa-solid fa-user mr-1"></i>${client.nama}</div>
                        <div class="text-sm text-gray-500">${client.profile}</div>
                    </div>
                    <div class="text-right">
                        <span class="px-3 py-1 rounded-full bg-red-100 text-red-600 text-xs">OFFLINE</span>
                        <div class="text-xs text-gray-500 mt-2">Last Logout</div>
                        <div class="text-sm font-medium text-gray-700">${client.last_logged_out}</div>
                        <div class="text-xs text-gray-500 mt-2">Reason</div>
                        <div class="text-sm font-medium text-red-600">${client.disconnect_reason}</div>
                    </div>
                </div>
            </div>`
        ).join("");
    }

    document.getElementById("offlineModal").classList.remove("hidden");
}

document.getElementById("btnViewOffline").addEventListener("click", () => showOfflineModal("STATIC"));
document.getElementById("btnViewOfflinePppoe").addEventListener("click", () => showOfflineModal("PPPOE"));
document.getElementById("btnCloseOffline").addEventListener("click", () => document.getElementById("offlineModal").classList.add("hidden"));

document.getElementById("offlineModal").addEventListener("click", function(e) {
    if (e.target === this) this.classList.add("hidden");
});

document.addEventListener("DOMContentLoaded", async function() {
    await loadInterfaces();
    loadRealtime();
    loadHistoryData();
    loadStaticClients();

    setInterval(loadRealtime, 3000);
    setInterval(loadStaticClients, 300000);
});
</script>
<script src="chart.js"></script>
</div>
</body>
</html>