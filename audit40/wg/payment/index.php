<?php
session_start();
require_once('../db_config.php');

if (!isset($_SESSION['username'])) {
    header("Location: ../login.php");
    exit;
}

// Fetch Tripay data
$tripayQuery = "SELECT apiKey, privateKey, merchantCode FROM tripay LIMIT 1";
$tripayResult = $conn->query($tripayQuery);
$tripayData = $tripayResult->fetch_assoc();

// Fetch Midtrans data
$midtransQuery = "SELECT idMerchant, clientKey, serverKey FROM midtrans LIMIT 1";
$midtransResult = $conn->query($midtransQuery);
$midtransData = $midtransResult->fetch_assoc();

// Fetch current payment gateway status
$paymentGWQuery = "SELECT tripay, midtrans FROM paymentGW LIMIT 1";
$paymentGWResult = $conn->query($paymentGWQuery);
$paymentGWData = $paymentGWResult->fetch_assoc();

// Fetch Paylist config (secret endpoint listener; server hanya menyimpan hash)
$paylistData = null;
try {
    $paylistResult = $conn->query("SELECT secret_hash, updated_at, updated_by FROM paylist_config ORDER BY id ASC LIMIT 1");
    if ($paylistResult) {
        $paylistData = $paylistResult->fetch_assoc();
    }
} catch (Throwable $e) {
    $paylistData = null;
}
// Secret baru hasil generate hanya tampil SEKALI lewat flash sesi ini.
$paylistNewSecret = $_SESSION['paylist_new_secret'] ?? null;
unset($_SESSION['paylist_new_secret']);

// Log Paylist yang menunggu tindakan operator (tab Paylist -> endpoint
// C2 paylist/paylist_rematch.php). Token CSRF mengikuti pola sesi
// warganet (mitra/bayar_tagihan.php).
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
// Gerbang role bagian aksi C2 (audit 7309698701): hanya
// 'super administrator' / 'administrator' yang melihat dan boleh
// menjalankan aksi operator C2; endpoint menegakkan hal yang sama.
$paylistBolehAksi = false;
try {
    $stmtUiRole = $conn->prepare('SELECT role FROM users WHERE username = ? LIMIT 1');
    $uiUser = (string)($_SESSION['username'] ?? '');
    if ($stmtUiRole !== false) {
        $stmtUiRole->bind_param('s', $uiUser);
        $stmtUiRole->execute();
        $uiRoleRow = $stmtUiRole->get_result()->fetch_assoc();
        $paylistBolehAksi = in_array($uiRoleRow['role'] ?? null, ['super administrator', 'administrator'], true);
    }
} catch (Throwable $e) {
    $paylistBolehAksi = false;
}
$paylistAksiRows = [];
try {
    if (!$paylistBolehAksi) { throw new RuntimeException('role tidak berhak'); }
    require_once __DIR__ . '/../paylist/paylist_match.php';
    $lr = $conn->query("SELECT * FROM paylist_log WHERE applied_at IS NULL AND (match_status IN ('ambiguous', 'logged') OR spent_of_log_id IS NOT NULL) ORDER BY id DESC LIMIT 50");
    if ($lr) {
        while ($r = $lr->fetch_assoc()) {
            $r['kandidat'] = paylist_find_candidates($conn, (int)$r['amount']);
            $paylistAksiRows[] = $r;
        }
    }
} catch (Throwable $e) {
    $paylistAksiRows = [];
}

?>

    
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Payment | MMS</title>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
  <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11">
  <link rel="icon" href="/img/icon.icon" type="image/x-icon">
  <link rel="stylesheet" type="text/css" href="/css/style.css">
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/alpinejs@2.8.2/dist/alpine.min.js" defer></script>
  <script src="https://code.jquery.com/jquery-3.6.4.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>
</head>
<body id="topContainer" class="bg-gray-100 font-sans flex">
    
<!-- Sidebar -->
<aside class="bg-gray-800 text-white w-64 flex-shrink-0 min-h-screen">
    <div class="p-4 flex items-center">
<?php
$username = $_SESSION['username'];

$query = "SELECT id, role FROM users WHERE username = '$username'";
$result = mysqli_query($conn, $query);

if ($result) {
    $row = mysqli_fetch_assoc($result);

    if ($row) {
        $idUser = $row['id'];
        $role = $row['role'];


        $queryProfile = "SELECT poto FROM users WHERE id = $idUser";
        $resultProfile = mysqli_query($conn, $queryProfile);

        if ($resultProfile) {
            $rowProfile = mysqli_fetch_assoc($resultProfile);
            $pathGambar = $rowProfile['poto'];

            if ($pathGambar) {
                echo '<img src="' . $pathGambar . '" alt="User Icon" class="w-8 h-8 rounded-full mr-2">';
            } else {
                echo '<img src="/img/man.png" alt="Default Icon" class="w-8 h-8 rounded-full mr-2 transition-transform transform hover:scale-105">';
            }
        } else {
            echo "Error fetching user profile picture data";
        }

        echo '<div>';
        echo '<h1 class="text-2xl font-bold">';
        echo '<p>' . $username . '</p>';
        echo '</h1>';
        echo '<p class="text-sm">' . $role . '</p>';
        echo '</div>';
    } else {
        echo "User not found";
    }
} else {
    echo "Error fetching user data";
}
?>
</div>

<nav>    
    <a href="/" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-home"></i> Dashboard</a> 
    <?php if ($role == 'super administrator' || $role == 'administrator' || $role == 'operator' || $role == 'finance') : ?>
    <a href="javascript:void(0);" data-dropdown="Customer" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('Customer')">
      <i class="fas fa-users"></i> Customer
    </a>
    <div id="Customer" class="hidden bg-gray-700 pl-7">
      <a href="/cust/add_cust.php" class="block py-2 px-4"><i class="fas fa-plus"></i> Add</a>
      <a href="/cust/install.php" class="block py-2 px-4"><i class="fas fa-wrench"></i> Installation</a>
      <a href="/cust/data_cust.php" class="block py-2 px-4"><i class="fas fa-database"></i> Data</a>
    </div>
    <?php endif; ?>
    
    <?php if ($role == 'super administrator' || $role == 'administrator' || $role == 'operator') : ?>
    <a href="javascript:void(0);" data-dropdown="PPPoE" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('PPPoE')">
    	<i class="fas fa-network-wired"></i> PPPoE
    </a>
    <div id="PPPoE" class="hidden bg-gray-700 pl-7">
    	<a href="/router/createPPPoE.php" class="block py-2 px-4"><i class="fas fa-users-cog"></i> Setups</a>
    	<a href="/router/status.php" class="block py-2 px-4"><i class="fas fa-signal"></i> Status</a>
    	<a href="/router/profil.php" class="block py-2 px-4"><i class="fas fa-user-circle"></i> Profile</a>
    </div>
    <?php endif; ?>
    
    <?php if ($role == 'super administrator' || $role == 'administrator' || $role == 'mitra' || $role == 'operator') : ?>
    <a href="javascript:void(0);" data-dropdown="Hotspot" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('Hotspot')">
    	<i class="fas fa-wifi"></i> Hotspot
    </a>
    <div id="Hotspot" class="hidden bg-gray-700 pl-7">
        <?php if ($role == 'super administrator') : ?>
        <a href="/voucher/user.php" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700"><i class="fas fa-user-plus"></i> User</a>
        <a href="/voucher/profil.php" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700"><i class="fas fa-user-tag"></i> Profile</a>
    	<?php endif; ?>
        <a href="/voucher/history.php" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700"><i class="fas fa-history"></i> History</a>
    </div>
    <?php endif; ?>

    <a href="/odp" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-project-diagram"></i> Dist Point</a> 

    <a href="/asset" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-th-list"></i> Inventory</a> 

    <a href="/map" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-map-marked-alt"></i> Map</a> 

    <a href="/task" class="block py-2 px-4 transition-transform transform hover:scale-105 active"><i class="fas fa-tasks"></i> Task</a> 

    <a href="javascript:void(0);" data-dropdown="WhatsApp" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('WhatsApp')">
        <i class="fab fa-whatsapp"></i> WhatsApp
    </a>
    <div id="WhatsApp" class="hidden bg-gray-700 pl-7">
        <?php if ($role == 'super administrator') : ?>
        <a href="javascript:void(0);" onclick="showQRPopover()" class="block py-2 px-4"><i class="fas fa-qrcode"></i> Scan QR</a>
        <?php endif; ?>
        <?php if ($role == 'super administrator' || $role == 'administrator' || $role == 'operator') : ?>
        <a href="/wa" class="block py-2 px-4"><i class="fas fa-bell"></i> Notification</a>
        <a href="/wa/history.php" class="block py-2 px-4"><i class="fas fa-history"></i> History</a>
        <?php endif; ?>
        <?php if ($role == 'super administrator') : ?>
        <a href="javascript:void(0);" onclick="showDisconnectPopup()" class="block py-2 px-4"><i class="fas fa-unlink"></i> Disconnect</a>
        <?php endif; ?>
    </div>

<div id="QR" class="border border-gray-300 text-gray-600 hidden fixed top-1/2 left-1/2 transform -translate-x-1/2 -translate-y-1/2 p-8 rounded-md shadow-md z-50 bg-opacity-90 backdrop-filter backdrop-blur-sm">
    <span onclick="closeQR()" class="close text-gray-600 absolute top-2 right-2 text-xl text-gray-600 cursor-pointer">&times;</span>
    <div id="QRContent"></div>
</div>

<div id="DisconnectPopup" class="border border-gray-300 text-gray-600 hidden fixed top-1/2 left-1/2 transform -translate-x-1/2 -translate-y-1/2 p-8 rounded-md shadow-md z-50 bg-opacity-90 backdrop-filter backdrop-blur-sm">
    <span onclick="closeDisconnectPopup()" class="close text-gray-600 absolute top-2 right-2 text-xl text-gray-600 cursor-pointer">&times;</span>
    <div id="DisconnectContent">
        <!-- Content from disconnect.php will be loaded here -->
    </div>
</div>

<script>
    function showQRPopover() {
        var qrPopover = document.getElementById('QR');
        qrPopover.style.display = 'block';

        // Fetch and load content from qr.php into the QRContent div
        fetch('/wa/qr.php')
            .then(response => response.text())
            .then(data => {
                // Assuming qr.php returns HTML content
                document.getElementById('QRContent').innerHTML = data;
            })
            .catch(error => {
                console.error('Error fetching content:', error);
            });
    }

    function showDisconnectPopup() {
        var disconnectPopup = document.getElementById('DisconnectPopup');
        disconnectPopup.style.display = 'block';

        // Fetch and load content from disconnect.php into the DisconnectContent div
        fetch('/wa/disconnect.php')
            .then(response => response.text())
            .then(data => {
                // Assuming disconnect.php returns HTML content
                document.getElementById('DisconnectContent').innerHTML = data;
            })
            .catch(error => {
                console.error('Error fetching content:', error);
            });
    }

    function closeQR() {
        document.getElementById('QR').style.display = 'none';
    }

    function closeDisconnectPopup() {
        document.getElementById('DisconnectPopup').style.display = 'none';
    }
</script>
    
    <?php if ($role == 'super administrator' || $role == 'administrator' || $role == 'finance') : ?>
    <a href="javascript:void(0);" data-dropdown="Finance" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('Finance')">
        <i class="fas fa-money-bill"></i> Finance
    </a>
    <div id="Finance" class="hidden bg-gray-700 pl-7">
        <a href="/finance/kas.php" class="block py-2 px-4"><i class="fas fa-coins"></i> Cash</a>
        <a href="/finance/income.php" class="block py-2 px-4"><i class="fas fa-money-bill-wave"></i> Income</a>
        <a href="/finance/out.php" class="block py-2 px-4"><i class="fas fa-shopping-cart"></i> Expense</a>
        <a href="/finance/proforma.php" class="block py-2 px-4"><i class="fas fa-file-invoice"></i> Proforma</a>
        <a href="/payroll" class="block py-2 px-4"><i class="fa-solid fa-file-invoice-dollar"></i> Payroll</a>
    <?php endif; ?>
    </div>

    <?php if ($role == 'super administrator') : ?>
    <a href="javascript:void(0);" data-dropdown="User" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('User')">
        <i class="fas fa-user-cog mr-2"></i> User
    </a>
    <div id="User" class="hidden bg-gray-700 pl-7">
    <a href="javascript:void(0);" class="block py-2 px-4"
       onclick="openPopup()">
        <i class="fas fa-shield-alt"></i> Role
    </a>
    <?php endif; ?>
    <?php if ($role == 'super administrator' || $role == 'administrator') : ?>
        <a href="/user/daftar.php" class="block py-2 px-4"><i class="fas fa-user-plus"></i> Create</a>
    <?php endif; ?>
        <a href="/user" class="block py-2 px-4"><i class="fas fa-user-edit"></i> Profile</a>    
    </div>
    
    <?php if ($role == 'super administrator' || $role == 'administrator') : ?>
    <a href="javascript:void(0);" data-dropdown="Setting" class="block py-2 px-4 transition-transform transform hover:scale-105 active:bg-gray-700 dropdown-toggle" onclick="toggleDropdown('Setting')">
    	<i class="fas fa-cogs"></i> Setting
    </a>
    <div id="Setting" class="hidden bg-gray-700 pl-7">
    	<a href="/router" class="block py-2 px-4"><i class="fas fa-server"></i> Router</a>
    	<a href="/payment" class="block py-2 px-4"><i class="fas fa-credit-card"></i> Payment</a>
    	<a href="/profile" class="block py-2 px-4"><i class="fas fa-building"></i> Profile</a>
    	<a href="/addons" class="block py-2 px-4"><i class="fa-solid fa-puzzle-piece"></i> Addons</a>
    </div>
    <?php endif; ?>
<?php
// Ambil data username dari tabel "users"
$usernames = [];
$result = $conn->query("SELECT username FROM users");

if ($result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $usernames[] = $row["username"];
    }
}

// Ambil data role dari tabel "users"
$roles = [];
$result = $conn->query("SELECT role FROM users");

if ($result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $roles[] = $row["role"];
    }
}
?>

    <div id="popup" class="border border-gray-300 popup fixed top-1/2 left-1/2 transform -translate-x-1/2 -translate-y-1/2 bg-opacity-90 backdrop-filter backdrop-blur-sm p-8 rounded-md shadow-md w-96 hidden z-50">
            <span class="close text-xl text-gray-600 absolute top-2 right-2 cursor-pointer" onclick="closePopup()">&times;</span>
            <form id="userForm" method="post">
                <div class="mb-4">
                    <label for="username" class="block text-sm font-bold mb-2"></label>
                    <select id="username" name="username"
                            class="bg-transparant text-gray-600 border rounded-md px-3 py-2 w-full focus:outline-none focus:border-blue-500">
                        <?php
                        // Fetch usernames from the database
                        foreach ($usernames as $username) {
                            echo "<option value='$username'>$username</option>";
                        }
                        ?>
                    </select>
                </div>

                <div class="mb-4">
                    <label for="role" class="block text-sm font-bold mb-2"></label>
                    <select id="role" name="role"
                            class="bg-transparant text-gray-600 border rounded-md px-3 py-2 w-full focus:outline-none focus:border-blue-500">
                        <option value="super administrator">Super Administrator</option>
                        <option value="administrator">Administrator</option>
                        <option value="finance">Finance</option>
                        <option value="operator">Operator</option>
                        <option value="mitra">Mitra</option>
                        <option value="teknisi">Teknisi</option>
                    </select>
                </div>

                <button type="button"
                        class="bg-gray-500 text-white py-2 px-4 rounded-md hover:bg-gray-800 focus:outline-none"
                        onclick="updateUserRole()">
                    Submit
                </button>
            </form>
            <div id="responseMessage" class="text-gray-700 mt-4"></div>
        </div>
    </div>
</div>
<script>
function openPopup() {
    document.getElementById("popup").style.display = "block";
}

function closePopup() {
    document.getElementById("popup").style.display = "none";
}

function updateUserRole() {
    var formData = $("#userForm").serialize();

    $.ajax({
        type: "POST",
        url: "/user/role.php",
        data: formData,
        success: function (response) {
            // Tampilkan respons di dalam elemen dengan ID 'responseMessage'
            $("#responseMessage").html(response);
            closePopup(); // Tutup popup setelah berhasil
        },
        error: function (error) {
            console.log(error);
        }
    });
}
</script>
    </div>
    
        <a href="/logout.php" class="text-left block py-2 px-4 border-t border-b border-l-4 border-white rounded-l-lg mt-4 transition-transform transform hover:scale-105 active:bg-gray-700"><i class="fas fa-sign-out-alt"></i> Logout</a>
</nav>
</aside>

  <!-- Content -->
  <div class="flex-1 flex flex-col overflow-hidden">
<!-- Navigation -->
<nav class="bg-gray-800 p-4">
    <div class="flex items-center justify-between">
        <button id="sidebar-toggle" class="text-white focus:outline-none">
            <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                xmlns="http://www.w3.org/2000/svg">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M4 6h16M4 12h16m-7 6h7"></path>
            </svg>
        </button>
        <h1 class="text-xl font-bold text-white">Payment</h1>
        
        <!-- Night Mode Button with Moon Icon -->
        <button id="nightModeToggle" class="flex items-center focus:outline-none" onclick="toggleNightMode()">
            <i class="fas fa-moon text-xl"></i>
        </button>
    </div>
</nav>

    <!-- Main Content -->
<div class="flex-1 p-4">
    <div class="container mx-auto py-8">
        <div class="flex mb-4">
            <button class="tab-buttons border-b-2 border-gray-500 text-gray-700 px-4 py-2 mx-2 transition-colors duration-300" onclick="showTab('tripay')">Tripay</button>
            <button class="tab-buttons border-transparent hover:bg-gray-100 text-gray-700 px-4 py-2 mx-2 transition-colors duration-300" onclick="showTab('midtrans')">Midtrans</button>
            <button class="tab-buttons border-transparent hover:bg-gray-100 text-gray-700 px-4 py-2 mx-2 transition-colors duration-300" onclick="showTab('paylist')">Paylist</button>
        </div>
        
        <?php
        if (isset($_GET['success']) && $_GET['success'] == 1) {
            echo "<div class='bg-green-200 text-green-800 px-4 py-2 rounded-md mb-4 flex justify-between items-center'>
                    <span>Tripay key added successfully!</span>
                    <button onclick='this.parentElement.style.display=\"none\";' class='text-green-800 font-bold'>&times;</button>
                    </div>";
        }
        
        if (isset($_GET['success']) && $_GET['success'] == 2) {
            echo "<div class='bg-green-200 text-green-800 px-4 py-2 rounded-md mb-4 flex justify-between items-center'>
                    <span>Midtrans key added successfully!</span>
                    <button onclick='this.parentElement.style.display=\"none\";' class='text-green-800 font-bold'>&times;</button>
                    </div>";
        }
        
        if (isset($_GET['success']) && $_GET['success'] == 3) {
            echo "<div class='bg-green-200 text-green-800 px-4 py-2 rounded-md mb-4 flex justify-between items-center'>
                    <span>Activated successfully!</span>
                    <button onclick='this.parentElement.style.display=\"none\";' class='text-green-800 font-bold'>&times;</button>
                    </div>";
        }
        
        if (isset($_GET['success']) && $_GET['success'] == 4) {
            echo "<div class='bg-green-200 text-green-800 px-4 py-2 rounded-md mb-4 flex justify-between items-center'>
                    <span>Paylist secret berhasil diganti! Salin secret barunya di tab Paylist (hanya tampil satu kali).</span>
                    <button onclick='this.parentElement.style.display=\"none\";' class='text-green-800 font-bold'>&times;</button>
                    </div>";
        }
        ?>
        
        <div id="tripay" class="tab p-6 bg-white rounded-md shadow-md">
            <form action="update_tripay.php" method="post">
                <div class="mb-4">
                    <input type="text" id="apiKey" name="apiKey" value="<?php echo $tripayData['apiKey']; ?>" required class="bg-transparant text-gray-600 mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm" placeholder="API Key">
                </div>
                <div class="mb-4">
                    <input type="text" id="privateKey" name="privateKey" value="<?php echo $tripayData['privateKey']; ?>" required class="bg-transparant text-gray-600 mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm" placeholder="Private Key">
                </div>
                <div class="mb-4">
                    <input type="text" id="merchantCode" name="merchantCode" value="<?php echo $tripayData['merchantCode']; ?>" required class="bg-transparant text-gray-600 mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm" placeholder="Merchant Code">
                </div>
                <input type="submit" value="Submit" class="bg-gray-500 text-white px-4 py-2 rounded-md cursor-pointer hover:bg-gray-700">
            </form>
        </div>
        <div id="midtrans" class="tab p-6 bg-white rounded-md shadow-md" style="display:none;">
            <form action="update_midtrans.php" method="post">
                <div class="mb-4">
                    <input type="text" id="idMerchant" name="idMerchant" value="<?php echo $midtransData['idMerchant']; ?>" required class="bg-transparant text-gray-600 mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm" placeholder="ID Merchant">
                </div>
                <div class="mb-4">
                    <input type="text" id="clientKey" name="clientKey" value="<?php echo $midtransData['clientKey']; ?>" required class="bg-transparant text-gray-600 mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm" placeholder="Client Key">
                </div>
                <div class="mb-4">
                    <input type="text" id="serverKey" name="serverKey" value="<?php echo $midtransData['serverKey']; ?>" required class="bg-transparant text-gray-600 mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm" placeholder="Server Key">
                </div>
                <input type="submit" value="Submit" class="bg-gray-500 text-white px-4 py-2 rounded-md cursor-pointer hover:bg-gray-700">
            </form>
        </div>
        <div id="paylist" class="tab p-6 bg-white rounded-md shadow-md" style="display:none;">
            <h2 class="text-lg font-semibold text-gray-800 mb-2">Paylist — Payment Listener</h2>
            <p class="text-sm text-gray-600 mb-4">Secret ini dipakai app <b>Paylist</b> di HP untuk mengirim notifikasi pembayaran ke endpoint listener warganet. Server hanya menyimpan hash SHA-256-nya; secret asli hanya tampil <b>satu kali</b> saat dibuat.</p>
            <div class="mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-1">Endpoint</label>
                <input type="text" readonly value="https://warga.netter.my.id/paylist/notify.php" class="bg-transparant text-gray-600 mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm sm:text-sm">
            </div>
            <p class="text-sm text-gray-600 mb-4">Status: <?php if ($paylistData): ?>secret aktif, terakhir diganti <?= htmlspecialchars((string)$paylistData['updated_at'], ENT_QUOTES, 'UTF-8') ?> oleh <?= htmlspecialchars((string)($paylistData['updated_by'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>.<?php else: ?>belum ada secret di database (endpoint masih terkunci).<?php endif; ?></p>
            <?php if (!empty($paylistNewSecret)): ?>
            <div class="mb-4 bg-yellow-100 border border-yellow-400 text-yellow-900 px-4 py-3 rounded-md">
                <p class="font-semibold mb-1">Secret baru (hanya tampil sekali, salin sekarang):</p>
                <div class="flex">
                    <input type="text" id="paylistSecretBaru" readonly value="<?= htmlspecialchars($paylistNewSecret, ENT_QUOTES, 'UTF-8') ?>" class="flex-1 px-3 py-2 border border-yellow-500 rounded-md bg-white text-gray-800">
                    <button type="button" onclick="salinSecretPaylist()" class="ml-2 bg-gray-500 text-white px-4 py-2 rounded-md hover:bg-gray-700">Salin</button>
                </div>
                <p class="text-xs mt-2">Masukkan secret ini ke app Paylist (Edit rute warganet) di semua HP yang mendengar. Secret lama sudah tidak berlaku.</p>
            </div>
            <script>
            function salinSecretPaylist() {
                var el = document.getElementById('paylistSecretBaru');
                el.select();
                if (navigator.clipboard) { navigator.clipboard.writeText(el.value); }
                else { document.execCommand('copy'); }
            }
            </script>
            <?php endif; ?>
            <?php if ($paylistBolehAksi): ?>
            <h3 class="text-md font-semibold text-gray-800 mb-2" style="margin-top:22px">Log Paylist — Perlu Tindakan</h3>
            <?php
            try {
                $acRes = $conn->query("SELECT status, COUNT(*) AS n FROM paylist_alert_outbox GROUP BY status");
                $ac = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'cancelled' => 0];
                while ($acRes && ($acRow = $acRes->fetch_assoc())) { $ac[$acRow['status']] = (int)$acRow['n']; }
                echo '<p class="text-xs text-gray-500 mb-2">Alert WA operator: pending ' . $ac['pending'] . ' · sending ' . $ac['sending'] . ' · sent ' . $ac['sent'] . ' · <span class="' . ($ac['failed'] > 0 ? 'text-red-600 font-semibold' : '') . '">failed ' . $ac['failed'] . '</span> · cancelled ' . $ac['cancelled'] . ' (detail: paylist/alert_status.php)</p>';
            } catch (Throwable $e) {}
            ?>
            <p class="text-sm text-gray-600 mb-3">Pembayaran yang tidak terlunasi otomatis: <b>AMBIGU</b> (lebih dari satu kandidat), <b>LOGGED</b> (belum ada kandidat), atau <b>SPENT</b> (tertahan sebagai repost). Resolve, force-match, dan lepas manual (baris tertahan dugaan ganda yang terverifikasi pembayaran berbeda) wajib mengisi referensi bukti (mis. nomor transaksi merchant/bank); referensi terikat atomik ke baris ini dan tidak bisa dipakai ulang untuk baris lain. Semua aksi tercatat di audit baris.</p>
            <?php if (empty($paylistAksiRows)): ?>
            <p class="text-sm text-gray-500 mb-4">Tidak ada baris yang menunggu tindakan.</p>
            <?php else: ?>
            <div style="overflow-x:auto" class="mb-4">
            <table class="min-w-full text-sm">
                <thead><tr class="text-left text-gray-500">
                    <th class="py-1 pr-3">Waktu</th><th class="py-1 pr-3">Nominal</th><th class="py-1 pr-3">Status</th><th class="py-1 pr-3">Notifikasi</th><th class="py-1">Aksi</th>
                </tr></thead>
                <tbody>
                <?php foreach ($paylistAksiRows as $r): $lid = (int)$r['id']; $spent = !empty($r['spent_of_log_id']); ?>
                    <tr class="border-t">
                        <td class="py-1 pr-3 whitespace-nowrap"><?= htmlspecialchars((string)$r['received_at'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="py-1 pr-3 whitespace-nowrap">Rp<?= number_format((int)$r['amount'], 0, ',', '.') ?></td>
                        <td class="py-1 pr-3"><?= $spent ? '<b style="color:#b45309">SPENT</b>' : ($r['match_status'] === 'ambiguous' ? '<b style="color:#b91c1c">AMBIGU</b>' : (strpos((string)($r['apply_note'] ?? ''), 'tertahan deadlock') === 0 ? '<b style="color:#b45309">TERTAHAN-DEADLOCK</b>' : '<span class="text-gray-500">LOGGED</span>')) ?></td>
                        <td class="py-1 pr-3 text-gray-600"><?= htmlspecialchars(mb_substr(trim((string)$r['raw_title'] . ' ' . (string)$r['raw_text']), 0, 90), ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="py-1 whitespace-nowrap">
                            <?php if ($spent): ?>
                                <?php if (!empty($r['kandidat'])): ?>
                                <select id="paylist-pick-<?= $lid ?>" class="px-2 py-1 border border-gray-300 rounded-md">
                                    <?php foreach ($r['kandidat'] as $k): ?><option value="<?= (int)$k['id'] ?>">#<?= (int)$k['id'] ?> <?= htmlspecialchars((string)$k['nama_pelanggan'], ENT_QUOTES, 'UTF-8') ?> (kode <?= (int)$k['kode_unik'] ?>)</option><?php endforeach; ?>
                                </select>
                                <input type="text" id="paylist-bukti-<?= $lid ?>" placeholder="Ref bukti (wajib)" class="px-2 py-1 border border-gray-300 rounded-md">
                                <select id="paylist-provider-<?= $lid ?>" class="px-2 py-1 border border-gray-300 rounded-md">
                                    <option value="">Provider bukti…</option>
                                    <option value="shopeepay">ShopeePay</option>
                                    <option value="gopay">GoPay</option>
                                    <option value="lainnya">Lainnya</option>
                                </select>
                                <button type="button" onclick="paylistAksi(this, 'resolve', <?= $lid ?>)" class="bg-gray-500 text-white px-3 py-1 rounded-md hover:bg-gray-700">Resolve</button>
                                <?php else: ?>
                                <span class="text-gray-500">Tidak ada kandidat UNPAID untuk nominal ini.</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <button type="button" onclick="paylistAksi(this, 'rematch', <?= $lid ?>)" class="bg-gray-500 text-white px-3 py-1 rounded-md hover:bg-gray-700">Re-match</button>
                                <?php if (!empty($r['kandidat'])): ?>
                                <select id="paylist-pick-<?= $lid ?>" class="px-2 py-1 border border-gray-300 rounded-md">
                                    <?php foreach ($r['kandidat'] as $k): ?><option value="<?= (int)$k['id'] ?>">#<?= (int)$k['id'] ?> <?= htmlspecialchars((string)$k['nama_pelanggan'], ENT_QUOTES, 'UTF-8') ?> (kode <?= (int)$k['kode_unik'] ?>)</option><?php endforeach; ?>
                                </select>
                                <input type="text" id="paylist-bukti-<?= $lid ?>" placeholder="Ref bukti (wajib)" class="px-2 py-1 border border-gray-300 rounded-md">
                                <select id="paylist-provider-<?= $lid ?>" class="px-2 py-1 border border-gray-300 rounded-md">
                                    <option value="">Provider bukti…</option>
                                    <option value="shopeepay">ShopeePay</option>
                                    <option value="gopay">GoPay</option>
                                    <option value="lainnya">Lainnya</option>
                                </select>
                                <button type="button" onclick="paylistAksi(this, 'forcematch', <?= $lid ?>)" class="bg-gray-500 text-white px-3 py-1 rounded-md hover:bg-gray-700">Force-match</button>
                                <button type="button" onclick="paylistAksi(this, 'manual-release', <?= $lid ?>)" class="bg-amber-600 text-white px-3 py-1 rounded-md hover:bg-amber-700" title="Untuk baris tertahan dugaan ganda yang sudah diverifikasi pembayaran berbeda; bukti unik wajib dan tercatat">Lepas manual</button>
                                <?php endif; ?>
                            <?php endif; ?>
                            <span id="paylist-note-<?= $lid ?>" class="text-xs ml-2"></span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
            <script>
            var PAYLIST_CSRF = '<?= htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>';
            function paylistAksi(btn, action, logId) {
                var note = document.getElementById('paylist-note-' + logId);
                var fd = new FormData();
                fd.append('action', action);
                fd.append('log_id', logId);
                fd.append('csrf_token', PAYLIST_CSRF);
                if (action !== 'rematch') {
                    var pick = document.getElementById('paylist-pick-' + logId);
                    var bukti = document.getElementById('paylist-bukti-' + logId);
                    if (!pick || !pick.value) { note.textContent = 'Pilih tagihan dulu.'; return; }
                    if (!bukti || !bukti.value.trim()) { note.textContent = 'Referensi bukti wajib diisi.'; return; }
                    fd.append('payment_id', pick.value);
                    fd.append('bukti', bukti.value.trim());
                    var prov = document.getElementById('paylist-provider-' + logId);
                    if (/\d{12,}/.test(bukti.value) && !(prov && prov.value)) { note.textContent = 'Bukti memuat nomor panjang — pilih provider bukti dulu.'; return; }
                    fd.append('provider', prov ? prov.value : '');
                }
                btn.disabled = true;
                note.textContent = 'Memproses...';
                fetch('../paylist/paylist_rematch.php', { method: 'POST', body: fd })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        if (j && j.ok) {
                            note.textContent = 'Berhasil. Memuat ulang...';
                            setTimeout(function () { location.reload(); }, 800);
                        } else {
                            btn.disabled = false;
                            note.textContent = 'Gagal: ' + ((j && (j.message || j.error || j.note)) || 'respons tidak dikenal');
                        }
                    })
                    .catch(function (e) {
                        btn.disabled = false;
                        note.textContent = 'Gagal jaringan: ' + e.message;
                    });
            }
            </script>
            <?php endif; ?>
                        <h3 class="text-md font-semibold text-gray-800 mb-2" style="margin-top:22px">Catatan Arus Uang myBCA (hanya mencatat)</h3>
            <p class="text-sm text-gray-600 mb-3">Endpoint pencatat: <b>https://warga.netter.my.id/paylist/catat.php</b>. Endpoint ini murni mencatat uang masuk/keluar dari notifikasi myBCA; tidak melunasi, tidak mengubah status atau data apa pun.</p>
            <?php
            $catatRows = [];
            $catatInToday = 0;
            $catatOutToday = 0;
            try {
                $cr = $conn->query("SELECT received_at, direction, amount, raw_title, raw_text FROM catat_uang ORDER BY id DESC LIMIT 30");
                if ($cr) { while ($r = $cr->fetch_assoc()) { $catatRows[] = $r; } }
                $ct = $conn->query("SELECT direction, COALESCE(SUM(amount),0) AS total FROM catat_uang WHERE DATE(received_at) = CURDATE() GROUP BY direction");
                if ($ct) { while ($r = $ct->fetch_assoc()) { if ($r['direction'] === 'in') $catatInToday = (int)$r['total']; if ($r['direction'] === 'out') $catatOutToday = (int)$r['total']; } }
            } catch (Throwable $e) { $catatRows = []; }
            ?>
            <p class="text-sm text-gray-600 mb-3">Hari ini: masuk <b>Rp<?= number_format($catatInToday, 0, ',', '.') ?></b> · keluar <b>Rp<?= number_format($catatOutToday, 0, ',', '.') ?></b></p>
            <?php if (empty($catatRows)): ?>
            <p class="text-sm text-gray-500 mb-4">Belum ada catatan. Pastikan rute myBCA di app Paylist sudah mengarah ke endpoint pencatat ini.</p>
            <?php else: ?>
            <div style="overflow-x:auto" class="mb-4">
            <table class="min-w-full text-sm">
                <thead><tr class="text-left text-gray-500">
                    <th class="py-1 pr-3">Waktu</th><th class="py-1 pr-3">Arah</th><th class="py-1 pr-3">Nominal</th><th class="py-1">Isi notifikasi</th>
                </tr></thead>
                <tbody>
                <?php foreach ($catatRows as $r): ?>
                    <tr class="border-t">
                        <td class="py-1 pr-3 whitespace-nowrap"><?= htmlspecialchars((string)$r['received_at'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="py-1 pr-3"><?= $r['direction'] === 'in' ? '<span style="color:#15803d"><b>MASUK</b></span>' : ($r['direction'] === 'out' ? '<span style="color:#b91c1c"><b>KELUAR</b></span>' : '<span class="text-gray-500">?</span>') ?></td>
                        <td class="py-1 pr-3 whitespace-nowrap"><?= $r['amount'] !== null ? 'Rp' . number_format((int)$r['amount'], 0, ',', '.') : '-' ?></td>
                        <td class="py-1 text-gray-600"><?= htmlspecialchars(trim((string)$r['raw_title'] . ' ' . (string)$r['raw_text']), ENT_QUOTES, 'UTF-8') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
<form action="update_paylist.php" method="post" onsubmit="return confirm('Generate secret baru? Secret lama LANGSUNG berhenti berlaku dan app Paylist di HP harus diisi secret baru.');">
                <input type="submit" value="Generate Secret Baru" class="bg-gray-500 text-white px-4 py-2 rounded-md cursor-pointer hover:bg-gray-700">
            </form>
        </div>
        <div class="flex justify-center mt-6">
            <form action="update_paymentGW.php" method="post">
                <label for="toggleTripay" class="inline-flex items-center cursor-pointer">
                    <input type="radio" id="toggleTripay" name="paymentGateway" value="tripay" <?php echo ($paymentGWData['tripay'] === 'aktif') ? 'checked' : ''; ?> class="form-radio h-4 w-4 text-gray-600">
                    <span class="ml-2 text-gray-700">Tripay</span>
                </label>
                <label for="toggleMidtrans" class="inline-flex items-center ml-6 cursor-pointer">
                    <input type="radio" id="toggleMidtrans" name="paymentGateway" value="midtrans" <?php echo ($paymentGWData['midtrans'] === 'aktif') ? 'checked' : ''; ?> class="form-radio h-4 w-4 text-gray-600">
                    <span class="ml-2 text-gray-700">Midtrans</span>
                </label>
                <input type="submit" value="Activate" class="bg-gray-500 text-white px-4 py-2 rounded-md ml-6 cursor-pointer hover:bg-gray-700">
            </form>
        </div>
    </div>
    <script>
        showTab('tripay'); // Show the first tab by default
    </script>
</div>

<a href="javascript:void(0);" onclick="scrollToTop()" class="fixed bottom-4 right-4 bg-blue-500 text-white px-4 py-2 rounded shadow-md transition duration-300 ease-in-out hover:bg-blue-600">
    <i class="fas fa-arrow-up"></i>
</a>
<script>
function showTab(tabId) {
        var tabs = document.getElementsByClassName('tab');
        for (var i = 0; i < tabs.length; i++) {
            tabs[i].style.display = 'none';
        }
        document.getElementById(tabId).style.display = 'block';

        // Ubah gaya button aktif
        var buttons = document.getElementsByClassName('tab-buttons');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].classList.remove('border-b-2', 'border-gray-500');
            buttons[i].classList.add('border-transparent');
        }

        // Tambahkan gaya untuk button yang diklik
        var activeButton = document.querySelector(`[onclick="showTab('${tabId}')"]`);
        activeButton.classList.remove('border-transparent');
        activeButton.classList.add('border-b-2', 'border-gray-500');
    }

    // Set tab default
    window.onload = function() {
        showTab('tripay'); // Ganti 'tripay' dengan tab lain jika ingin tab lain aktif secara default
    };

  function scrollToTop() {
        document.getElementById('topContainer').scrollIntoView({ behavior: 'smooth' });
  }

  function toggleDropdown(dropdownId) {
    var dropdown = document.getElementById(dropdownId);
    dropdown.classList.toggle('hidden');
    var toggleButton = document.querySelector('[data-dropdown="' + dropdownId + '"]');
    toggleButton.classList.toggle('active');
  }

  document.getElementById('sidebar-toggle').addEventListener('click', function () {
    document.querySelector('aside').classList.toggle('hidden');
    document.querySelector('aside').classList.toggle('w-64'); // Toggle width
  });

  function toggleNightMode() {
    var body = document.body;
    body.classList.toggle('night-mode');

    // Toggle night mode for the specific container
    var nightModeContainer = document.querySelector('.bg-white');
    nightModeContainer.classList.toggle('night-mode');

    // Toggle night mode for text color
    var nightModeText = document.querySelectorAll('.text-gray-600');
    nightModeText.forEach(function (element) {
      element.classList.toggle('night-mode');
    });

    // Toggle night mode for the system info table
    var systemInfoTable = document.getElementById('systemInfoTable');
    systemInfoTable.classList.toggle('night-mode');
  }
</script>

<?php if (!empty($paylistNewSecret) || (isset($_GET['success']) && $_GET['success'] == 4)): ?>
<script>
window.addEventListener('load', function() { showTab('paylist'); });
</script>
<?php endif; ?>
</body>
</html>