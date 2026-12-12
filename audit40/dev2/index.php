<?php
session_start();
require('router/routeros_api.class.php');
require_once('db_config.php');
require_once('csrf.php'); // Audit39 P0

if (!isset($_SESSION['username'])) {
    header("Location: /login.php");
    exit;
}

$username = $_SESSION['username'];

if (!isset($_SESSION['api_host']) || !isset($_SESSION['api_username']) || !isset($_SESSION['api_password'])) {
    $conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);

    if ($conn->connect_error) {
        die("Koneksi database gagal: " . $conn->connect_error);
    }

    $query = $conn->prepare("SELECT host, user, password FROM router WHERE username = ?");
    $query->bind_param("s", $username);
    $query->execute();
    $result = $query->get_result();

    if ($result->num_rows > 0) {
        $router = $result->fetch_assoc();

        $_SESSION['api_host'] = $router['host'];
        $_SESSION['api_username'] = $router['user'];
        $_SESSION['api_password'] = $router['password'];
    } else {
        die("Router tidak ditemukan untuk username: " . $username);
    }

    $query->close();
}

$stmtUser = $conn->prepare("SELECT id, role, poto FROM users WHERE username = ?");
$stmtUser->bind_param("s", $username);
$stmtUser->execute();
$resUser = $stmtUser->get_result();

$idUser = null;
$role = '';
$pathGambar = null;

if ($rowUser = $resUser->fetch_assoc()) {
    $idUser = $rowUser['id'];
    $role = $rowUser['role'];
    $pathGambar = $rowUser['poto'];
}
$stmtUser->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Dashboard | MMS</title>
  
  <link rel="icon" href="/img/icon.icon" type="image/x-icon">
  <link rel="stylesheet" type="text/css" href="/css/style.css">
  
  <!-- Tailwind CSS Play CDN -->
  <script src="https://cdn.tailwindcss.com"></script>
  
  <!-- Vendor CSS -->
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.css" />
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
  
  <!-- Vendor JS -->
  <script src="https://cdn.jsdelivr.net/npm/jquery/dist/jquery.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/moment/min/moment.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
  <script src="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.min.js"></script>

  <style>
    /* Dashboard drawer */
    @media (max-width: 767px) {
      #sidebar.sidebar-open { transform: translateX(0); }
      body.sidebar-is-open { overflow: hidden; }
    }

    /* Consistent dashboard dark theme without rewriting every Tailwind class. */
    body[data-theme="dark"] { background-color: #111827 !important; color: #f3f4f6 !important; }
    body[data-theme="dark"] .bg-white { background-color: #1f2937 !important; }
    body[data-theme="dark"] .bg-white\/70 { background-color: rgba(31, 41, 55, .78) !important; }
    body[data-theme="dark"] .bg-white\/80 { background-color: rgba(31, 41, 55, .88) !important; }
    body[data-theme="dark"] .bg-gray-100 { background-color: #111827 !important; }
    body[data-theme="dark"] .bg-gray-50 { background-color: #1f2937 !important; }
    body[data-theme="dark"] .bg-gray-200 { background-color: #374151 !important; }
    body[data-theme="dark"] .bg-gray-700 { background-color: #111827 !important; }
    body[data-theme="dark"] .text-gray-900 { color: #f9fafb !important; }
    body[data-theme="dark"] .text-gray-800 { color: #f3f4f6 !important; }
    body[data-theme="dark"] .text-gray-700 { color: #e5e7eb !important; }
    body[data-theme="dark"] .text-gray-600 { color: #d1d5db !important; }
    body[data-theme="dark"] .text-gray-500 { color: #9ca3af !important; }
    body[data-theme="dark"] .border-gray-100,
    body[data-theme="dark"] .border-gray-200 { border-color: #374151 !important; }
    body[data-theme="dark"] .border-white\/60 { border-color: rgba(75, 85, 99, .65) !important; }
    body[data-theme="dark"] .bg-blue-50 { background-color: rgba(30, 58, 138, .28) !important; }
    body[data-theme="dark"] .bg-orange-50 { background-color: rgba(124, 45, 18, .28) !important; }
    body[data-theme="dark"] .bg-green-50 { background-color: rgba(20, 83, 45, .28) !important; }
    body[data-theme="dark"] .bg-sky-50 { background-color: rgba(12, 74, 110, .28) !important; }
    body[data-theme="dark"] .bg-emerald-50 { background-color: rgba(6, 78, 59, .28) !important; }
    body[data-theme="dark"] .bg-red-100 { background-color: rgba(127, 29, 29, .35) !important; }
    body[data-theme="dark"] .bg-yellow-100 { background-color: rgba(113, 63, 18, .35) !important; }
    body[data-theme="dark"] .bg-green-100 { background-color: rgba(20, 83, 45, .35) !important; }
    body[data-theme="dark"] select,
    body[data-theme="dark"] input,
    body[data-theme="dark"] textarea { background-color: #1f2937; color: #f3f4f6; border-color: #4b5563; }
    body[data-theme="dark"] .hover\:bg-gray-50:hover { background-color: #374151 !important; }
    body[data-theme="dark"] #offlineModal > div:last-child > div { background-color: #1f2937 !important; }
    body[data-theme="dark"] #offlineModal .border-b { border-color: #374151 !important; }
    body[data-theme="dark"] #financeIcon,
    body[data-theme="dark"] #toggleFinance { color: #e5e7eb; }

    /* Avoid ApexCharts background becoming visually disconnected in dark mode. */
    body[data-theme="dark"] .apexcharts-text,
    body[data-theme="dark"] .apexcharts-xaxis-label,
    body[data-theme="dark"] .apexcharts-yaxis-label { fill: #9ca3af !important; }
    body[data-theme="dark"] .apexcharts-gridline { stroke: #374151 !important; }
  </style>
</head>
<body id="topContainer" class="bg-gray-100 text-gray-900 font-sans min-h-screen transition-colors duration-300" data-theme="light">

<!-- Mobile Sidebar Overlay -->
<div id="sidebar-overlay" class="fixed inset-0 z-40 hidden bg-black/50 backdrop-blur-sm md:hidden" aria-hidden="true"></div>

<!-- Sidebar -->
<aside id="sidebar"
       class="fixed inset-y-0 left-0 z-50 w-64 bg-gray-800 text-white min-h-screen overflow-y-auto transform -translate-x-full transition-transform duration-300 ease-in-out md:translate-x-0">
    <div class="flex items-center justify-end p-3 md:hidden">
        <button id="sidebar-close" type="button" class="w-10 h-10 rounded-lg hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-white/50" aria-label="Tutup menu">
            <i class="fa-solid fa-xmark text-xl"></i>
        </button>
    </div>

    <div class="p-4 flex items-center">
    <?php if ($idUser): ?>
        <?php if ($pathGambar): ?>
            <img src="/user/uploads/<?= htmlspecialchars($pathGambar, ENT_QUOTES, 'UTF-8') ?>" alt="User Icon" class="w-8 h-8 rounded-full mr-2 transition-transform transform hover:scale-105">
        <?php else: ?>
            <img src="/img/man.png" alt="Default Icon" class="w-8 h-8 rounded-full mr-2 transition-transform transform hover:scale-105">
        <?php endif; ?>
        <div>
            <h1 class="text-2xl font-bold">
                <p><?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?></p>
            </h1>
            <p class="text-sm"><?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    <?php else: ?>
        <p class="text-red-400">User not found</p>
    <?php endif; ?>
    </div>

<nav>    
    <a href="/" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-home"></i> Dashboard</a> 
    <?php if (in_array($role, ['super administrator', 'administrator', 'operator', 'finance'])) : ?>
    <a href="javascript:void(0);" data-dropdown="Customer" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('Customer')">
      <i class="fas fa-users"></i> Customer
    </a>
    <div id="Customer" class="hidden bg-gray-700 pl-7">
      <a href="/cust/add_cust.php" class="block py-2 px-4"><i class="fas fa-plus"></i> Add</a>
      <a href="/cust/install.php" class="block py-2 px-4"><i class="fas fa-wrench"></i> Installation</a>
      <a href="/cust/data_cust.php" class="block py-2 px-4"><i class="fas fa-database"></i> Data</a>
    </div>
    <?php endif; ?>
    
    <?php if (in_array($role, ['super administrator', 'administrator', 'operator'])) : ?>
    <a href="javascript:void(0);" data-dropdown="PPPoE" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('PPPoE')">
    	<i class="fas fa-network-wired"></i> PPPoE
    </a>
    <div id="PPPoE" class="hidden bg-gray-700 pl-7">
    	<a href="/router/createPPPoE.php" class="block py-2 px-4"><i class="fas fa-users-cog"></i> Setups</a>
    	<a href="/router/status.php" class="block py-2 px-4"><i class="fas fa-signal"></i> Status</a>
    	<a href="/router/profil.php" class="block py-2 px-4"><i class="fas fa-user-circle"></i> Profile</a>
    </div>
    <?php endif; ?>
    
    <a href="/odp" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-project-diagram"></i> Dist Point</a> 

    <a href="/asset" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-th-list"></i> Inventory</a> 

    <a href="/map" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-map-marked-alt"></i> Map</a> 

    <a href="/task" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-tasks"></i> Task</a> 

    <a href="/wa" class="block py-2 px-4 transition-transform transform hover:scale-105 active">
        <i class="fab fa-whatsapp"></i> WhatsApp
    </a>

    <?php if (in_array($role, ['super administrator', 'administrator', 'finance'])) : ?>
    <a href="javascript:void(0);" data-dropdown="Finance" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('Finance')">
        <i class="fas fa-money-bill"></i> Finance
    </a>
    <div id="Finance" class="hidden bg-gray-700 pl-7">
        <a href="/finance/kas.php" class="block py-2 px-4"><i class="fas fa-coins"></i> Cash</a>
        <a href="/finance/income.php" class="block py-2 px-4"><i class="fas fa-money-bill-wave"></i> Income</a>
        <a href="/finance/out.php" class="block py-2 px-4"><i class="fas fa-shopping-cart"></i> Expense</a>
        <a href="/finance/proforma.php" class="block py-2 px-4"><i class="fas fa-file-invoice"></i> Proforma</a>
        <a href="/payroll" class="block py-2 px-4"><i class="fa-solid fa-file-invoice-dollar"></i> Payroll</a>
    </div>
    <?php endif; ?>

    <?php if (in_array($role, ['super administrator', 'administrator'])) : ?>
    <a href="javascript:void(0);" data-dropdown="Setting" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('Setting')">
    	<i class="fas fa-cogs"></i> Setting
    </a>
    <div id="Setting" class="hidden bg-gray-700 pl-7">
    	<a href="/payment" class="block py-2 px-4"><i class="fas fa-credit-card"></i> Payment</a>
    	<a href="/user" class="block py-2 px-4"><i class="fas fa-user-edit"></i> Profile</a>
    	<a href="/addons" class="block py-2 px-4"><i class="fa-solid fa-puzzle-piece"></i> Addons</a>
	<a href="/promo" class="block py-2 px-4"><i class="fas fa-bullhorn"></i> Promo</a>
    </div>
    <?php endif; ?>

    <a href="/logout.php" class="text-left block py-2 px-4 border-t border-b border-l-4 border-white rounded-l-lg mt-4 transition-transform transform hover:scale-105 active:bg-gray-700"><i class="fas fa-sign-out-alt"></i> Logout</a>
</nav>
</aside>

<!-- Content -->
<div id="mainContent" class="min-h-screen flex flex-col overflow-hidden md:ml-64 transition-[margin] duration-300">
<!-- Navigation -->
<nav class="bg-gray-800 p-4">
    <div class="flex items-center justify-between">
        <button id="sidebar-toggle"
                type="button"
                class="text-white focus:outline-none p-2 rounded-lg hover:bg-gray-700 focus:ring-2 focus:ring-white/50"
                aria-label="Buka menu"
                aria-controls="sidebar"
                aria-expanded="false">
            <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                xmlns="http://www.w3.org/2000/svg">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M4 6h16M4 12h16m-7 6h7"></path>
            </svg>
        </button>
        <h1 class="text-xl font-bold text-white">Dashboard</h1>
        
        <!-- Night Mode Button -->
        <button id="nightModeToggle" class="flex items-center text-white focus:outline-none" onclick="toggleNightMode()">
            <i class="fas fa-moon text-xl"></i>
        </button>
    </div>
</nav>

<!-- Main Content -->
<div class="flex-1 p-4">
<!-- SUMMARY HEADER -->
<div class="flex items-center justify-between mb-3">
    <div>
        <h2 class="text-lg font-bold text-gray-700">Financial Summary</h2>
        <p class="text-sm text-gray-500">Cash flow, Net Income & Pending Payments</p>
    </div>
    <button id="toggleFinance" class="w-10 h-10 rounded-xl bg-white/70 backdrop-blur border border-white/60 shadow hover:shadow-lg transition">
        <i id="financeIcon" class="fa-solid fa-chevron-down"></i>
    </button>
</div>

<!-- FINANCE CONTAINER -->
<div id="financeCards" class="hidden space-y-5 mb-5 transition-all duration-300">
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

    <!-- TABEL PENDING PAYMENT -->
    <div class="rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-5 overflow-x-auto overflow-y-auto" style="max-height: 430px;">
        <h2 class="text-lg font-bold text-gray-700 mb-3">Pending Payment</h2>
        <table class="table-auto w-full text-left text-sm">
            <thead>
                <tr class="border-b border-gray-200 text-gray-600 font-semibold">
                    <th class="px-4 py-2">Customer</th>
                    <th class="px-4 py-2">Service</th>
                    <th class="px-4 py-2">Status</th>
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
$baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'];

if ($resultPending && $resultPending->num_rows > 0) :
    while ($row = $resultPending->fetch_assoc()) :
        $namaPelanggan    = htmlspecialchars($row['nama_pelanggan'], ENT_QUOTES, 'UTF-8');
        $layanan          = htmlspecialchars($row['layanan'], ENT_QUOTES, 'UTF-8');
        $status           = htmlspecialchars($row['status_pembayaran'] ?? 'UNPAID', ENT_QUOTES, 'UTF-8');
        $noHp             = htmlspecialchars($row['no_hp'] ?? '', ENT_QUOTES, 'UTF-8');
        $tglTerbit        = htmlspecialchars($row['tanggal_terbit'], ENT_QUOTES, 'UTF-8');
        $idPelanggan      = htmlspecialchars($row['id_pelanggan'], ENT_QUOTES, 'UTF-8');
        
        $tagihan          = (float)$row['total_tagihan'];
        $tagihanFormatted = "Rp " . number_format($tagihan, 0, ',', '.');

        $messageText = "*Pelanggan Yth*,\n\nTerimakasih telah bergabung menjadi bagian dari Netter, saat ini tagihan kamu telah terbit dengan detail berikut:\n\n"
                     . "Nama Pelanggan: {$row['nama_pelanggan']}\n"
                     . "ID Pelanggan: {$row['id_pelanggan']}\n"
                     . "Layanan: {$row['layanan']}\n"
                     . "Tagihan: {$tagihanFormatted}\n"
                     . "Tanggal Terbit: {$row['tanggal_terbit']}\n\n"
                     . "Klik tautan berikut untuk melakukan pembayaran {$baseUrl}/bayar/{$row['id_pelanggan']}\n\n"
                     . "_Pesan ini otomatis dikirimkan melalui sistem, harap abaikan jika telah melakukan pembayaran._\n\nSalam";
?>
                <tr class="hover:bg-gray-50/80 transition-colors border-b border-gray-100">
                    <td class="px-4 py-2 font-medium text-gray-800"><?= $namaPelanggan ?></td>
                    <td class="px-4 py-2 text-gray-600"><?= $layanan ?></td>
                    <td class="px-4 py-2"><span class="px-2 py-1 text-xs rounded-full bg-yellow-100 text-yellow-700 font-medium"><?= $status ?></span></td>
                    <td class="px-4 py-2 text-center">
                        <button type="button" 
                           class="btn-send-wa text-yellow-600 hover:text-yellow-700 mr-2" 
                           data-phone="<?= $noHp ?>"
                           data-message="<?= htmlspecialchars($messageText, ENT_QUOTES, 'UTF-8') ?>"
                           title="Klik untuk reminder tagihan">
                            <i class="fa-solid fa-envelope"></i>
                        </button>
                        |
                        <button type="button" 
                           class="btn-proses-bayar text-green-600 hover:text-green-700 ml-2" 
                           data-id="<?= $idPelanggan ?>"
                           data-nama="<?= $namaPelanggan ?>"
                           data-layanan="<?= $layanan ?>"
                           data-tagihan="<?= $tagihan ?>"
                           title="Klik saat pelanggan sudah bayar!">
                            <i class="fas fa-money-bill-wave"></i>
                        </button>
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
<div id="clientStatusGrid" class="grid grid-cols-1 lg:grid-cols-2 gap-5 mb-6">
    <!-- PPPoE -->
    <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-4">
        <i class="fa-solid fa-users absolute -right-6 text-[12rem] text-blue-500 opacity-[0.07] pointer-events-none select-none"></i>
        <div class="relative z-10 flex justify-between items-start">
            <div>
                <h2 class="uppercase text-sm tracking-widest text-gray-500">PPPoE</h2>
            </div>
            <button id="btnShowStatic" class="hidden items-center gap-2 h-8 px-3 rounded-lg bg-gray-100/80 hover:bg-gray-200 transition shadow-sm text-gray-500 text-xs font-semibold" title="Tampilkan kartu Static">
                <i class="fa-solid fa-eye"></i> Static
            </button>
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
                <div class="text-gray-500 font-semibold mb-2">Current Offline</div>
                <div id="latestPppoeOffline" class="flex flex-wrap gap-2"></div>
            </div>
            <button id="btnViewOfflinePppoe" class="rounded-xl bg-white shadow px-4 py-2 hover:shadow-lg transition">
                View All <i class="fa-solid fa-chevron-right ml-2"></i>
            </button>
        </div>
    </div>

    <!-- STATIC -->
    <div id="staticCard" class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-4">
        <i class="fa-solid fa-network-wired absolute -right-8 text-[12rem] text-green-500 opacity-[0.07] pointer-events-none select-none"></i>
        <div class="relative z-10 flex justify-between items-start">
            <h2 class="uppercase text-sm tracking-widest text-gray-500">Static</h2>
            <button id="btnHideStatic" class="w-8 h-8 rounded-lg bg-gray-100/80 hover:bg-gray-200 flex items-center justify-center transition shadow-sm text-gray-500" title="Sembunyikan kartu Static">
                <i class="fa-solid fa-eye-slash"></i>
            </button>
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
                <div class="text-gray-500 font-semibold mb-2">Current Offline</div>
                <div id="latestStaticOffline" class="flex flex-wrap gap-2"></div>
            </div>
            <button id="btnViewOffline" class="rounded-xl bg-white shadow px-4 py-2 hover:shadow-lg transition">
                View All <i class="fa-solid fa-chevron-right ml-2"></i>
            </button>
        </div>
    </div>
</div>

<div class="flex flex-col lg:flex-row gap-5 items-stretch w-full overflow-hidden pb-6">
    <!-- SYSTEM INFO CONTAINER -->
    <div id="systemInfoCol" class="w-full lg:w-1/3 transition-all duration-500 ease-in-out origin-left flex flex-col shrink-0">
        <div class="relative overflow-hidden rounded-2xl bg-white/70 backdrop-blur-xl border border-white/60 shadow-lg p-4 flex flex-col h-full">
            <div class="flex items-center justify-between mb-5">
                <h2 class="uppercase text-sm tracking-widest text-gray-500 font-bold">System Info</h2>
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
                            <div id="cpu_bar" class="h-2.5 rounded-full bg-green-500" style="width:0%"></div>
                        </div>
                    </div>
                    <div>
                        <div class="flex justify-between text-sm mb-1">
                            <span class="text-gray-600">Memory Usage</span>
                            <span id="memory_text" class="font-semibold">0%</span>
                        </div>
                        <div class="bg-gray-200 rounded-full h-2.5">
                            <div id="memory_bar" class="h-2.5 rounded-full bg-green-500" style="width:0%"></div>
                        </div>
                    </div>
                    <div>
                        <div class="flex justify-between text-sm mb-1">
                            <span class="text-gray-600">Storage Usage</span>
                            <span id="storage_text" class="font-semibold">0%</span>
                        </div>
                        <div class="bg-gray-200 rounded-full h-2.5">
                            <div id="storage_bar" class="h-2.5 rounded-full bg-green-500" style="width:0%"></div>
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
                        Traffic Graphing : <span id="currentInterface" class="font-semibold">-</span>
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
                        <option value="1m">1 Month</option>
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

<!-- MODAL OFFLINE -->
<div id="offlineModal" class="fixed inset-0 z-50 hidden">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm"></div>
    <div class="relative flex items-center justify-center min-h-screen p-4">
        <div class="bg-white rounded-2xl sm:rounded-2xl shadow-2xl w-full max-w-md max-h-[85vh] flex flex-col overflow-hidden">
            <div class="flex justify-between items-center border-b border-gray-100 p-4">
                <h2 id="offlineModalTitle" class="text-xl font-bold flex items-center text-gray-800">
                    <i class="fa-solid fa-triangle-exclamation text-red-500 mr-2"></i> Offline Client
                </h2>
                <button id="btnCloseOffline" class="text-gray-400 hover:text-red-500 transition-colors p-1">
                    <i class="fa-solid fa-xmark text-xl"></i>
                </button>
            </div>
            <div id="offlineList" class="p-4 overflow-y-auto max-h-[70vh] space-y-2.5 text-sm text-gray-600"></div>
        </div>
    </div>
</div>

</div> <!-- End Main Content -->
</div> <!-- End Content -->

<a href="javascript:void(0);" onclick="scrollToTop()" class="fixed bottom-4 right-4 bg-blue-500 text-white px-4 py-2 rounded shadow-md transition duration-300 ease-in-out hover:bg-blue-600 z-40">
    <i class="fas fa-arrow-up"></i>
</a>

<script>
let isRealtimeLoading = false;
let labels = [], rxSeries = [], txSeries = [];
let staticClients = [], staticOfflineClients = [], pppoeOfflineClients = [];

// Init ApexCharts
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

// Event Listener untuk Tombol WhatsApp (Event Delegation - Aman dari XSS)
$(document).on('click', '.btn-send-wa', function() {
    const phone = $(this).data('phone');
    const message = $(this).data('message');
    sendWhatsapp(phone, message);
});

// Event Listener untuk Tombol Bayar (Event Delegation - Aman dari XSS)
$(document).on('click', '.btn-proses-bayar', function() {
    const btn = $(this);
    const id = btn.data('id');
    const nama = btn.data('nama');
    const layanan = btn.data('layanan');
    const tagihan = btn.data('tagihan');
    prosesBayarAjax(id, nama, layanan, tagihan, btn);
});

function sendWhatsapp(phone, message) {
    Swal.fire({
        title: 'Mengirim WhatsApp...',
        text: 'Harap tunggu...',
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    fetch('/wa/send.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ phone: phone, caption: message })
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

function prosesBayarAjax(id, nama, layanan, tagihan, btnElement) {
    Swal.fire({
        title: 'Konfirmasi Pembayaran',
        text: `Proses pembayaran manual untuk ${nama} sebesar Rp ${Number(tagihan).toLocaleString('id-ID')}?`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#16a34a',
        cancelButtonColor: '#d33',
        confirmButtonText: 'Ya, Lunaskan!',
        cancelButtonText: 'Batal'
    }).then((result) => {
        if (!result.isConfirmed) return;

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
                tanggal_pembayaran: getJakartaDate(),
                csrf_token: <?= json_encode(csrf_token()) ?>
            },
            dataType: 'json'
        })
        .done(async function(response) {
            if (!response || !response.success) {
                Swal.fire('Gagal!', response?.message || 'Pembayaran tidak dapat diproses.', 'error');
                return;
            }

            Swal.fire({
                icon: 'success',
                title: 'Berhasil!',
                text: response.message || 'Pembayaran berhasil diproses.',
                timer: 1400,
                showConfirmButton: false
            });

            // Refresh server-rendered finance summary + pending payment tanpa reload seluruh dashboard.
            await refreshFinanceSection();
        })
        .fail(function(xhr) {
            let errorMsg = 'Terjadi kesalahan sistem.';
            if (xhr.responseJSON?.message) errorMsg = xhr.responseJSON.message;
            Swal.fire('Error!', errorMsg, 'error');
        });
    });
}

function getJakartaDate() {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Jakarta',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit'
    }).formatToParts(new Date());

    const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
    return `${values.year}-${values.month}-${values.day}`;
}

const financeCards = document.getElementById("financeCards");
const financeIcon = document.getElementById("financeIcon");
const toggleFinance = document.getElementById("toggleFinance");

function setFinanceExpanded(expanded, persist = true) {
    if (!financeCards || !financeIcon || !toggleFinance) return;

    financeCards.classList.toggle("hidden", !expanded);
    financeIcon.className = expanded
        ? "fa-solid fa-chevron-up"
        : "fa-solid fa-chevron-down";
    toggleFinance.setAttribute("aria-expanded", String(expanded));

    if (persist) localStorage.setItem("financeExpanded", expanded ? "1" : "0");
}

toggleFinance?.addEventListener("click", function () {
    setFinanceExpanded(financeCards.classList.contains("hidden"));
});

async function refreshFinanceSection() {
    if (!financeCards) return;

    try {
        const response = await fetch(window.location.href, {
            method: 'GET',
            cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });

        if (!response.ok) throw new Error(`HTTP ${response.status}`);

        const html = await response.text();
        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');
        const freshFinance = doc.getElementById('financeCards');

        if (!freshFinance) throw new Error('Finance section tidak ditemukan.');

        // Tidak menggunakan innerHTML untuk memasukkan data dinamis.
        const nodes = Array.from(freshFinance.childNodes).map(node => document.importNode(node, true));
        financeCards.replaceChildren(...nodes);

        // Event tombol pending payment tetap bekerja karena memakai event delegation.
        const expanded = localStorage.getItem("financeExpanded") !== "0";
        setFinanceExpanded(expanded, false);
    } catch (error) {
        console.error('Finance refresh error:', error);
    }
}

async function loadHistoryData() {
    try {
        const iface = document.getElementById("interfaceSelect")?.value || "ether5";
        const period = document.getElementById("periodSelect")?.value || "1d";

        const response = await fetch(`/ajax/traffic_history.php?iface=${encodeURIComponent(iface)}&period=${period}`);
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
        const response = await fetch("/ajax/interfaces.php");
        const data = await response.json();
        const select = document.getElementById("interfaceSelect");

        select.replaceChildren();
        data.forEach(iface => {
            const name = String(iface?.name ?? '');
            if (!name) return;
            const option = document.createElement('option');
            option.value = name;
            option.textContent = name;
            select.appendChild(option);
        });

        const saved = localStorage.getItem("selectedInterface");
        if (saved && [...select.options].some(o => o.value === saved)) {
            select.value = saved;
        }

        document.getElementById("currentInterface").innerText = select.value;
    } catch (error) {
        console.error("Error fetching interfaces", error);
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
    if (!bar || !text) return;

    bar.style.width = value + "%";
    text.innerText = value + "%";

    if (value < 50) {
        bar.className = "h-2.5 rounded-full bg-green-500";
    } else if (value < 80) {
        bar.className = "h-2.5 rounded-full bg-yellow-500";
    } else {
        bar.className = "h-2.5 rounded-full bg-red-500";
    }
}

function setMetricCard(id, label, value, valueClass) {
    const container = document.getElementById(id);
    if (!container) return;

    const labelEl = document.createElement('div');
    labelEl.className = 'text-xs text-gray-500 mb-1';
    labelEl.textContent = label;

    const valueEl = document.createElement('div');
    valueEl.className = `font-bold ${valueClass}`;
    valueEl.textContent = value;

    container.replaceChildren(labelEl, valueEl);
}

async function loadRealtime() {
    if (isRealtimeLoading) return;
    isRealtimeLoading = true;

    try {
        const iface = document.getElementById("interfaceSelect")?.value || "ether5";
        const response = await fetch("/ajax/realtime.php?iface=" + encodeURIComponent(iface));
        const data = await response.json();

        if (data.status) {
            document.getElementById("currentInterface").innerText = data.interface || "-";
            document.getElementById("router_model").innerText = data.router_model ?? "-";
            document.getElementById("model").innerText = data.model ?? "-";
            document.getElementById("cpu_name").innerText = data.cpu_name ?? "-";
            document.getElementById("cpu_count").innerText = data.cpu_count ?? "-";
            document.getElementById("version").innerText = data.version ?? "-";
            document.getElementById("uptime").innerText = data.uptime ?? "-";

            setMetricCard('voltage', 'Voltage', `⚡ ${data.voltage ?? '-'} V`, 'text-blue-700');
            setMetricCard('cpu_temp', 'CPU Temp', `🌡️ ${data.cpu_temp ?? '-'} °C`, 'text-orange-700');

            updateBar("cpu_bar", "cpu_text", parseInt(data.cpu_load) || 0);
            updateBar("memory_bar", "memory_text", parseInt(data.memory_percent) || 0);
            updateBar("storage_bar", "storage_text", parseInt(data.storage_percent) || 0);
        }
    } catch (error) {
        console.error("Realtime Error", error);
    } finally {
        isRealtimeLoading = false;
    }
}

async function loadStaticClients() {
    try {
        const response = await fetch("/ajax/ping.php");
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

    container.replaceChildren();

    if (!Array.isArray(clients) || clients.length === 0) {
        const empty = document.createElement('span');
        empty.className = 'px-3 py-1 rounded-full bg-green-100 text-green-700 text-xs';
        empty.textContent = 'No offline devices found';
        container.appendChild(empty);
        return;
    }

    clients.slice(0, 3).forEach(client => {
        const badge = document.createElement('span');
        badge.className = 'px-3 py-1 rounded-full bg-red-500 text-white text-xs';
        badge.textContent = String(client?.nama ?? '-');
        container.appendChild(badge);
    });
}

function createInfoLine(text, className = '') {
    const el = document.createElement('div');
    el.className = className;
    el.textContent = String(text ?? '-');
    return el;
}

function showOfflineModal(type = "STATIC") {
    const title = document.getElementById("offlineModalTitle");
    if (title) {
        title.replaceChildren();
        const icon = document.createElement('i');
        icon.className = type === "STATIC"
            ? 'fa-solid fa-network-wired text-red-500 mr-2'
            : 'fa-solid fa-users text-red-500 mr-2';
        title.appendChild(icon);
        title.appendChild(document.createTextNode(
            type === "STATIC" ? 'Offline Static Client' : 'Offline PPPoE Client'
        ));
    }

    const clients = type === "STATIC" ? staticOfflineClients : pppoeOfflineClients;
    const list = document.getElementById("offlineList");
    if (!list) return;

    list.replaceChildren();

    if (!Array.isArray(clients) || clients.length === 0) {
        const empty = document.createElement('div');
        empty.className = 'text-center py-10';

        const icon = document.createElement('i');
        icon.className = 'fa-solid fa-circle-check text-green-500 text-6xl mb-4';

        const text = document.createElement('div');
        text.className = 'text-xl font-semibold';
        text.textContent = `No offline ${type === "STATIC" ? "Static" : "PPPoE"} devices found`;

        empty.append(icon, text);
    
        list.appendChild(empty);
    } else {
        clients.forEach(client => {
            const card = document.createElement('div');
            card.className = 'rounded-xl border p-4 hover:bg-gray-50 transition';

            const row = document.createElement('div');
            row.className = 'flex justify-between gap-4';

            const left = document.createElement('div');
            const right = document.createElement('div');
            right.className = 'text-right';

            left.appendChild(createInfoLine(client?.id, 'font-bold'));

            if (type === 'STATIC') {
                left.appendChild(createInfoLine(client?.nama, 'text-gray-700'));
                left.appendChild(createInfoLine(client?.ip, 'text-sm text-gray-500'));

                const status = createInfoLine('OFFLINE', 'px-3 py-1 rounded-full bg-red-100 text-red-600 text-xs');
                const loss = createInfoLine(`Packet Loss : ${client?.packet_loss ?? '-'}`, 'text-xs text-gray-500 mt-2');
                const ping = createInfoLine(`Ping : ${client?.ping_time ?? '-'}`, 'text-xs text-gray-500');
                right.append(status, loss, ping);
            } else {
                const name = document.createElement('div');
                name.className = 'text-gray-700';
                const icon = document.createElement('i');
                icon.className = 'fa-solid fa-user mr-1';
                name.append(icon, document.createTextNode(String(client?.nama ?? '-')));
                left.appendChild(name);
                left.appendChild(createInfoLine(client?.profile, 'text-sm text-gray-500'));

                const status = createInfoLine('OFFLINE', 'px-3 py-1 rounded-full bg-red-100 text-red-600 text-xs');
                const lastLabel = createInfoLine('Last Logout', 'text-xs text-gray-500 mt-2');
                const lastValue = createInfoLine(client?.last_logged_out, 'text-sm font-medium text-gray-700');
                const reasonLabel = createInfoLine('Reason', 'text-xs text-gray-500 mt-2');
                const reasonValue = createInfoLine(client?.disconnect_reason, 'text-sm font-medium text-red-600');
                right.append(status, lastLabel, lastValue, reasonLabel, reasonValue);
            }

            row.append(left, right);
            card.appendChild(row);
            list.appendChild(card);
        });
    }

    document.getElementById("offlineModal").classList.remove("hidden");
}

document.getElementById("btnViewOffline").addEventListener("click", () => showOfflineModal("STATIC"));
document.getElementById("btnViewOfflinePppoe").addEventListener("click", () => showOfflineModal("PPPOE"));
document.getElementById("btnCloseOffline").addEventListener("click", () => document.getElementById("offlineModal").classList.add("hidden"));

document.getElementById("offlineModal").addEventListener("click", function(e) {
    if (e.target === this) this.classList.add("hidden");
});

function scrollToTop() {
    document.getElementById('topContainer').scrollIntoView({ behavior: 'smooth' });
}

function toggleDropdown(dropdownId) {
    var dropdown = document.getElementById(dropdownId);
    dropdown.classList.toggle('hidden');
    var toggleButton = document.querySelector('[data-dropdown="' + dropdownId + '"]');
    toggleButton.classList.toggle('active');
}

const sidebar = document.getElementById('sidebar');
const sidebarOverlay = document.getElementById('sidebar-overlay');
const sidebarToggle = document.getElementById('sidebar-toggle');
const sidebarClose = document.getElementById('sidebar-close');

function setSidebarOpen(open) {
    if (!sidebar || !sidebarOverlay || !sidebarToggle) return;

    sidebar.classList.toggle('sidebar-open', open);
    sidebarOverlay.classList.toggle('hidden', !open);
    document.body.classList.toggle('sidebar-is-open', open);
    sidebarToggle.setAttribute('aria-expanded', String(open));
    sidebarToggle.setAttribute('aria-label', open ? 'Tutup menu' : 'Buka menu');
}

sidebarToggle?.addEventListener('click', () => {
    if (window.innerWidth < 768) {
        setSidebarOpen(!sidebar.classList.contains('sidebar-open'));
    }
});

sidebarClose?.addEventListener('click', () => setSidebarOpen(false));
sidebarOverlay?.addEventListener('click', () => setSidebarOpen(false));

document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && window.innerWidth < 768) setSidebarOpen(false);
});

document.querySelectorAll('#sidebar a').forEach(link => {
    link.addEventListener('click', () => {
        // Toggle dropdown (Customer/PPPoE/Finance/Setting) jangan ikut menutup
        // sidebar: tugasnya membuka submenu, bukan berpindah halaman. Tanpa
        // pengecualian ini sidebar selalu tertutup setiap dropdown diklik.
        if (link.classList.contains('dropdown-toggle')) return;
        if (window.innerWidth < 768) setSidebarOpen(false);
    });
});

window.addEventListener('resize', () => {
    if (window.innerWidth >= 768) setSidebarOpen(false);
});

function toggleNightMode() {
    const isDark = document.body.dataset.theme === 'dark';
    const nextTheme = isDark ? 'light' : 'dark';
    document.body.dataset.theme = nextTheme;
    localStorage.setItem('dashboardTheme', nextTheme);
    updateThemeButton(nextTheme);

    // Re-render chart with the current theme so labels/grid remain readable.
    if (typeof trafficChart !== 'undefined' && trafficChart) {
        const dark = nextTheme === 'dark';
        trafficChart.updateOptions({
            theme: { mode: dark ? 'dark' : 'light' },
            chart: { foreColor: dark ? '#9ca3af' : '#374151' },
            grid: { borderColor: dark ? '#374151' : '#e5e7eb' }
        }, false, true);
    }
}

function updateThemeButton(theme) {
    const button = document.getElementById('nightModeToggle');
    if (!button) return;
    const icon = document.createElement('i');
    icon.className = theme === 'dark' ? 'fas fa-sun text-xl' : 'fas fa-moon text-xl';
    button.replaceChildren(icon);
    button.setAttribute('aria-label', theme === 'dark' ? 'Aktifkan mode terang' : 'Aktifkan mode gelap');
    button.title = theme === 'dark' ? 'Light mode' : 'Dark mode';
}

document.addEventListener("DOMContentLoaded", async function() {
    const savedTheme = localStorage.getItem('dashboardTheme') || 'light';
    document.body.dataset.theme = savedTheme;
    updateThemeButton(savedTheme);

    const savedFinanceState = localStorage.getItem('financeExpanded');
    setFinanceExpanded(savedFinanceState === '1', false);

    await loadInterfaces();
    loadRealtime();
    loadHistoryData();
    loadStaticClients();

    // Polling realtime 5 detik & ping static 5 menit
    setInterval(loadRealtime, 5000);
    setInterval(loadStaticClients, 300000);
});
</script>
<script>
// Hide/unhide kartu Static (Client Status). Status disimpan di localStorage,
// pola yang sama dengan financeExpanded & dashboardTheme di halaman ini.
(function () {
    const grid = document.getElementById('clientStatusGrid');
    const card = document.getElementById('staticCard');
    const btnHide = document.getElementById('btnHideStatic');
    const btnShow = document.getElementById('btnShowStatic');
    if (!grid || !card || !btnHide || !btnShow) return;

    function setStaticVisible(visible, persist = true) {
        card.classList.toggle('hidden', !visible);
        grid.classList.toggle('lg:grid-cols-2', visible);
        grid.classList.toggle('lg:grid-cols-1', !visible);
        btnShow.classList.toggle('hidden', visible);
        btnShow.classList.toggle('flex', !visible);
        if (persist) localStorage.setItem('staticCardVisible', visible ? '1' : '0');
    }

    btnHide.addEventListener('click', () => setStaticVisible(false));
    btnShow.addEventListener('click', () => setStaticVisible(true));
    setStaticVisible(localStorage.getItem('staticCardVisible') !== '0', false);
})();
</script>
<script>
// Collapse System Info. Tombol btnHideSystem/btnShowSystem sudah lama ada di
// markup tetapi tidak pernah dihubungkan ke logika mana pun (index.php maupun
// /ajax/dashboard.js tidak memuatnya) — blok ini yang menghubungkannya.
// Status disimpan di localStorage, pola sama dengan toggle lain di halaman ini.
(function () {
    const col = document.getElementById('systemInfoCol');
    const content = document.getElementById('systemInfoContent');
    const btnHide = document.getElementById('btnHideSystem');
    const btnShow = document.getElementById('btnShowSystem');
    if (!col || !content || !btnHide || !btnShow) return;

    let hideTimer = null;

    function showShowButton(show) {
        btnShow.classList.toggle('hidden', !show);
        btnShow.classList.toggle('flex', show);
    }

    function setSystemVisible(visible, persist = true, animate = true) {
        if (hideTimer) { clearTimeout(hideTimer); hideTimer = null; }

        if (visible) {
            col.classList.remove('hidden');
            // Paksa reflow agar transisi melebar berjalan dari keadaan terlipat.
            void col.offsetWidth;
            col.classList.remove('lg:w-0', 'lg:opacity-0');
            content.classList.remove('opacity-0');
            showShowButton(false);
        } else {
            showShowButton(true);
            content.classList.add('opacity-0');
            col.classList.add('lg:w-0', 'lg:opacity-0');
            if (animate) {
                hideTimer = setTimeout(() => col.classList.add('hidden'), 500);
            } else {
                col.classList.add('hidden');
            }
        }
        if (persist) localStorage.setItem('systemInfoVisible', visible ? '1' : '0');
    }

    btnHide.addEventListener('click', () => setSystemVisible(false));
    btnShow.addEventListener('click', () => setSystemVisible(true));
    setSystemVisible(localStorage.getItem('systemInfoVisible') !== '0', false, false);
})();
</script>
<script src="/ajax/dashboard.js"></script>
</body>
</html>