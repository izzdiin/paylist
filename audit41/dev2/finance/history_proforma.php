<?php
session_start();
ob_start();
require_once('../db_config.php');
require_once('../functions/router_scope.php');
require_once('../csrf.php'); // Audit39 P0

if (!isset($_SESSION['username'])) {
    header("Location: /login.php");
    exit;
}

$username = $_SESSION['username'];

date_default_timezone_set('Asia/Jakarta');

// Fungsi untuk menulis log ke file
function write_log($message) {
    $log_file = __DIR__ . "/../log/activity_log.txt";
    $current_time = date("Y-m-d H:i:s");
    $log_message = "$current_time - $message" . PHP_EOL;
    file_put_contents($log_file, $log_message, FILE_APPEND);
}

$query = "SELECT id, role FROM users WHERE username = '$username'";
$result = mysqli_query($conn, $query);
$user_data = mysqli_fetch_assoc($result);
$user_role = $user_data['role'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>History Penagihan | MMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <link rel="icon" href="/img/icon.icon" type="image/x-icon">
    <style>
        .dropdown {
            position: relative;
            display: inline-block;
        }

        .dropdown-content {
            display: none;
            position: absolute;
            background-color: white;
            min-width: 160px;
            box-shadow: 0px 8px 16px 0px rgba(0,0,0,0.2);
            z-index: 1;
        }

        .dropdown-content a, .dropdown-content button {
            color: black;
            padding: 12px 16px;
            text-decoration: none;
            display: block;
            width: 100%;
            text-align: left;
        }

        .dropdown-content a:hover, .dropdown-content button:hover {
            background-color: #f1f1f1;
        }

        .dropdown:hover .dropdown-content {
            display: block;
        }
    </style>
</head>
<body class="bg-gray-100 text-gray-900">

<div class="container mx-auto px-4 py-8">
    <h1 class="text-3xl font-bold mb-4">History Penagihan</h1>

    <?php
    function updateValue($conn, $id, $columnName, $newValue) {
        // Perbaikan 31 Okt 2026: dulu nilai ditempel mentah ke SQL, jadi kolom
        // yang kosong menghasilkan "SET tagihan =  WHERE ..." -> syntax error
        // yang tampil sebagai fatal (mysqli mode exception). Sekarang:
        // prepared statement + daftar putih kolom + nilai wajib angka.
        $allowed = ['tagihan', 'biaya_instalasi', 'diskon'];
        if (!in_array($columnName, $allowed, true)) {
            return false;
        }
        if ($newValue === '' || $newValue === null || !is_numeric($newValue)) {
            return false;
        }
        $stmt = $conn->prepare("UPDATE proforma SET $columnName = ? WHERE id = ?");
        if (!$stmt) {
            return false;
        }
        $val = (float)$newValue;
        $pid = (int)$id;
        $stmt->bind_param('di', $val, $pid);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    if (isset($_GET['id'])) {
        $customer_id = $_GET['id'];

        $customer_id = (int)$customer_id;
        $customer_query = "SELECT id_pelanggan, nama_pelanggan, password, router FROM pelanggan WHERE id_pelanggan = $customer_id";
        $customer_result = mysqli_query($conn, $customer_query);

        if (mysqli_num_rows($customer_result) > 0) {
            $customer_data = mysqli_fetch_assoc($customer_result);

            // Pembatasan router: riwayat + edit proforma pelanggan ini
            // hanya untuk user yang diizinkan di routernya.
            rs_requireRouterAccess($conn, $_SESSION['username'], $customer_data['router']);

            echo "<div class='text-left mb-6'>
                <span class='font-bold'>ID Pelanggan:</span> " . $customer_data['id_pelanggan'] . "<br>
                <span class='font-bold'>Nama Pelanggan:</span> " . $customer_data['nama_pelanggan'] . "<br>
            </div>";

            $payment_query = "SELECT id, tanggal_terbit, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, status FROM proforma WHERE id_pelanggan = $customer_id";
            $payment_result = mysqli_query($conn, $payment_query);

            if (mysqli_num_rows($payment_result) > 0) {
                echo "<div class='overflow-x-auto'><table class='w-full mb-8'>
                        <thead>
                            <tr class='text-left'>
                                <th class='border-b-2 px-4 py-2'>ID/NO</th>
                                <th class='border-b-2 px-4 py-2'>Layanan</th>
                                <th class='border-b-2 px-4 py-2'>Total Tagihan</th>
                                <th class='border-b-2 px-4 py-2'>Tanggal Terbit</th>
                                <th class='border-b-2 px-4 py-2'>Option</th>
                            </tr>
                        </thead>
                        <tbody>";

                while ($payment_data = mysqli_fetch_assoc($payment_result)) {
                    // Selaras dengan total_tagihan tersimpan & halaman pembayaran:
                    // tagihan + addon + biaya instalasi + pajak - diskon.
                    $total_tagihan = $payment_data['tagihan'] + $payment_data['addon'] + $payment_data['biaya_instalasi'] + $payment_data['pajak'] - $payment_data['diskon'];

                    // Pengecekan pembayaran
                    $tanggal_terbit = $payment_data['tanggal_terbit'];
                    $bulan_terbit = date('Y-m', strtotime($tanggal_terbit));
                    $payment_check_query = "SELECT COUNT(*) AS count FROM pemasukan WHERE id_pelanggan = $customer_id AND DATE_FORMAT(tanggal_pembayaran, '%Y-%m') = '$bulan_terbit'";
                    $payment_check_result = mysqli_query($conn, $payment_check_query);
                    $payment_check_data = mysqli_fetch_assoc($payment_check_result);

                    $show_bayar_link = ($payment_check_data['count'] == 0);

                    echo "<tr class='hover:bg-gray-300'>
                            <td class='border-b px-4 py-2'>" . $payment_data['id'] . "</td>
                            <td class='border-b px-4 py-2'>" . $payment_data['layanan'] . "</td>
                            <td class='border-b px-4 py-2'>Rp " . number_format($total_tagihan, 0, ',', '.') . "</td>
                            <td class='border-b px-4 py-2'>" . $payment_data['tanggal_terbit'] . "</td>
                            <td class='border-b px-4 py-2'>
                            <div class='dropdown'>
                                <button class='text-black px-4 py-2 rounded'><i class='fas fa-ellipsis-h'></i></button>
                                <div class='dropdown-content'>";

                    if ($show_bayar_link && $user_role == 'super administrator'
                        && ($payment_data['status'] ?? '') === 'UNPAID') {
                        // Audit39 P0 + Audit41 P0: POST + CSRF, invoice
                        // immutable eksplisit (proforma_id baris ini)
                        // + operation_key acak per render form.
                        // Double-submit form yang sama memakai kunci
                        // yang sama (replay hasil, bukan invoice
                        // berikutnya); render ulang = kunci baru tetapi
                        // target tetap proforma_id yang ditunjuk.
                        // Nominal/nama/layanan/tanggal turunan server
                        // di finance/in.php. Password TIDAK di URL.
                        echo "<form method='POST' action='in.php' target='_blank' style='display:inline'>"
                            . csrf_field()
                            . "<input type='hidden' name='id' value='" . (int)$customer_data['id_pelanggan'] . "'>"
                            . "<input type='hidden' name='proforma_id' value='" . (int)$payment_data['id'] . "'>"
                            . "<input type='hidden' name='operation_key' value='" . bin2hex(random_bytes(16)) . "'>"
                            . "<button type='submit' class='no-underline text-green-500' title='Klik saat pelanggan sudah bayar!'><i class='fas fa-solid fa-money-bill-wave'></i> Bayar</button></form>";
                    }

                    echo "<a href='view_proforma.php?id=" . $payment_data['id'] . "' target='_blank'><i class='fas fa-eye'></i> Lihat</a>";

                    if ($user_role == 'super administrator') {
                        echo "<button class='edit-btn'><i class='fas fa-edit'></i> Edit</button>";
                    }

                    echo "</div>
                            </div>
                            </td>
                        </tr>";

                    echo "<tr class='text-center edit-form-row' style='display: none;'>
                            <td colspan='6'>
                                <form method='POST' action='' class='edit-form'>
                                    <input type='hidden' name='proforma_id' value='" . $payment_data['id'] . "'>
                                    <input type='number' name='new_tagihan' placeholder='Tagihan (sekarang Rp " . number_format($payment_data['tagihan'], 0, ',', '.') . ")' class='border rounded px-3 py-2 mb-2'>
                                    <input type='number' name='new_biaya_instalasi' placeholder='Biaya Instalasi (sekarang Rp " . number_format($payment_data['biaya_instalasi'], 0, ',', '.') . ")' class='border rounded px-3 py-2 mb-2'>
                                    <input type='number' name='new_diskon' placeholder='Diskon (sekarang Rp " . number_format($payment_data['diskon'], 0, ',', '.') . ")' class='border rounded px-3 py-2 mb-2'>
                                    <button type='button' class='cancel-btn bg-gray-500 text-white rounded px-4 py-2 mr-2'>Cancel</button>
                                    <button type='submit' name='edit_submit' class='bg-blue-500 text-white rounded px-4 py-2'>Save</button>
                                </form>
                            </td>
                        </tr>";
                }

                echo "</tbody></table></div>";

                echo "<div class='bg-red-500 text-white p-4 rounded mt-4'>
                        <strong>Note:</strong> Isi hanya kolom yang ingin diubah; kolom yang dikosongkan tetap memakai nilai yang tersimpan saat ini. 
                        Misal kamu hanya ingin menambah diskon Rp 50.000, cukup isi kolom Diskon saja, 
                        total tagihan akan berkurang Rp 50.000 dan kolom lainnya tidak berubah.
                      </div>";

                if (isset($_POST['edit_submit'])) {
                    $proforma_id = $_POST['proforma_id'];
                    // Logika parsial (31 Okt 2026, permintaan user): kolom yang
                    // dikosongkan berarti TIDAK diubah (tetap nilai lama); hanya
                    // kolom terisi yang ditulis. Yang terisi wajib angka >= 0.
                    $fields = [
                        'tagihan' => trim((string)($_POST['new_tagihan'] ?? '')),
                        'biaya_instalasi' => trim((string)($_POST['new_biaya_instalasi'] ?? '')),
                        'diskon' => trim((string)($_POST['new_diskon'] ?? '')),
                    ];
                    $filled = [];
                    $invalid = false;
                    foreach ($fields as $col => $val) {
                        if ($val === '') {
                            continue;
                        }
                        if (!is_numeric($val) || (float)$val < 0) {
                            $invalid = true;
                            break;
                        }
                        $filled[$col] = $val;
                    }

                    if ($invalid) {
                        echo "<p class='text-red-600 font-bold mt-4'>Gagal: nilai yang diisi harus berupa angka 0 atau lebih. Tidak ada perubahan yang disimpan.</p>";
                    } elseif (!$filled) {
                        echo "<p class='text-yellow-600 font-bold mt-4'>Tidak ada kolom yang diisi, jadi tidak ada perubahan.</p>";
                    } else {
                    $okAll = true;
                    foreach ($filled as $col => $val) {
                        if (!updateValue($conn, $proforma_id, $col, $val)) {
                            $okAll = false;
                        }
                    }

                    // Halaman pembayaran memakai total_tagihan TERSIMPAN, jadi
                    // hitung ulang dari komponen setiap kali edit berhasil.
                    $stmtTot = $conn->prepare("UPDATE proforma SET total_tagihan = tagihan + addon + biaya_instalasi + pajak - diskon WHERE id = ?");
                    $pidTot = (int)$proforma_id;
                    $stmtTot->bind_param('i', $pidTot);
                    $stmtTot->execute();
                    $stmtTot->close();

                    if ($okAll) {
                        // Tulis log setelah update berhasil
                        $log_message = "$username edit proforma $customer_data[id_pelanggan], $customer_data[nama_pelanggan]";
                        write_log($log_message);
                        rs_audit($conn, $username, 'edit_proforma', $customer_data['router'], $proforma_id, $customer_data['nama_pelanggan']);

                        header("Refresh:0");
                        ob_end_flush();
                    } else {
                        echo "Gagal memperbarui data.";
                    }
                    }
                }
            } else {
                echo "<p>Data tagihan tidak ditemukan untuk pelanggan ini.</p>";
            }
        } else {
            echo "<p>Pelanggan tidak ditemukan.</p>";
        }
    }
    ?>
</div>

<script>
    document.querySelectorAll('.edit-btn').forEach(item => {
        item.addEventListener('click', event => {
            const editFormRow = event.target.closest('tr').nextElementSibling;
            editFormRow.style.display = 'table-row';
        });
    });

    document.querySelectorAll('.cancel-btn').forEach(item => {
        item.addEventListener('click', event => {
            const editFormRow = event.target.closest('tr');
            editFormRow.style.display = 'none';
        });
    });

    function write_log(log_message) {
        fetch('write_log.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ log_message: log_message })
        });
    }
</script>

</body>
</html>