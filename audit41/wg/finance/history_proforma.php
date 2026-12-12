<?php
session_start();
ob_start();
require_once('../db_config.php');

if (!isset($_SESSION['username'])) {
    header("Location: /login.php");
    exit;
}

$username = $_SESSION['username'];
// Audit40: token CSRF sesi untuk form pembayaran manual kanonis
// (pola paylist_rematch.php: hash_equals $_SESSION['csrf_token']).
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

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
        $update_query = "UPDATE proforma SET $columnName = $newValue WHERE id = $id";
        return mysqli_query($conn, $update_query);
    }

    if (isset($_GET['id'])) {
        $customer_id = $_GET['id'];

        $customer_query = "SELECT id_pelanggan, nama_pelanggan, password FROM pelanggan WHERE id_pelanggan = $customer_id";
        $customer_result = mysqli_query($conn, $customer_query);

        if (mysqli_num_rows($customer_result) > 0) {
            $customer_data = mysqli_fetch_assoc($customer_result);

            echo "<div class='text-left mb-6'>
                <span class='font-bold'>ID Pelanggan:</span> " . $customer_data['id_pelanggan'] . "<br>
                <span class='font-bold'>Nama Pelanggan:</span> " . $customer_data['nama_pelanggan'] . "<br>
            </div>";

            $payment_query = "SELECT id, tanggal_terbit, layanan, tagihan, biaya_instalasi, diskon FROM proforma WHERE id_pelanggan = $customer_id";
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
                    $total_tagihan = $payment_data['tagihan'] + $payment_data['biaya_instalasi'] - $payment_data['diskon'];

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

                    if ($show_bayar_link && in_array($user_role, ['super administrator', 'administrator', 'finance'], true)) {
                        // Audit40 poin 1: jalur kanonis manual tunai
                        // finance/manual_in.php (POST + CSRF, klien
                        // hanya mengirim id pelanggan; nominal/nama/
                        // layanan/tanggal diturunkan server). Jalur
                        // lama finance/in.php + cust/in.php tetap 410.
                        // Audit41: invoice immutable + kunci idempotensi
                        // per render form. Payment UNPAID tertua ditunjuk
                        // eksplisit saat render; submit ulang/retry form
                        // yang sama tidak bisa beralih invoice berikutnya.
                        $pay_q = mysqli_query($conn, "SELECT id FROM payment WHERE id_pelanggan = " . (int)$customer_id . " AND status = 'UNPAID' ORDER BY waktu ASC, id ASC LIMIT 1");
                        $pay_row = $pay_q ? mysqli_fetch_assoc($pay_q) : null;
                        if ($pay_row) {
                            echo "<form method='POST' action='manual_in.php' style='display:inline'>"
                                . "<input type='hidden' name='id' value='" . (int)$customer_id . "'>"
                                . "<input type='hidden' name='payment_id' value='" . (int)$pay_row['id'] . "'>"
                                . "<input type='hidden' name='operation_key' value='" . bin2hex(random_bytes(16)) . "'>"
                                . "<input type='hidden' name='csrf_token' value='" . htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') . "'>"
                                . "<button type='submit'>Bayar manual</button></form>";
                        }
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
                                    <input type='number' name='new_tagihan' placeholder='Tagihan' class='border rounded px-3 py-2 mb-2'>
                                    <input type='number' name='new_biaya_instalasi' placeholder='Biaya Instalasi' class='border rounded px-3 py-2 mb-2'>
                                    <input type='number' name='new_diskon' placeholder='Diskon' class='border rounded px-3 py-2 mb-2'>
                                    <button type='button' class='cancel-btn bg-gray-500 text-white rounded px-4 py-2 mr-2'>Cancel</button>
                                    <button type='submit' name='edit_submit' class='bg-blue-500 text-white rounded px-4 py-2'>Save</button>
                                </form>
                            </td>
                        </tr>";
                }

                echo "</tbody></table></div>";

                echo "<div class='bg-red-500 text-white p-4 rounded mt-4'>
                        <strong>Note:</strong> Jika ingin edit, pastikan kolom tagihan, biaya instalasi, dan diskon terisi juga agar perhitungan total tagihan sesuai. 
                        Misal tagihan saat ini Rp 300.000 
                        dengan rincian tagihan bulanan Rp 150.000 dan biaya instalasi Rp 150.000, lalu kamu ingin menambah diskon Rp 50.000, 
                        maka kamu harus input ulang nominal tagihan, biaya instalasi dan juga diskon pada kolom.
                      </div>";

                if (isset($_POST['edit_submit'])) {
                    $proforma_id = $_POST['proforma_id'];
                    $new_tagihan = $_POST['new_tagihan'];
                    $new_biaya_instalasi = $_POST['new_biaya_instalasi'];
                    $new_diskon = $_POST['new_diskon'];

                    $update_tagihan = updateValue($conn, $proforma_id, 'tagihan', $new_tagihan);
                    $update_biaya_instalasi = updateValue($conn, $proforma_id, 'biaya_instalasi', $new_biaya_instalasi);
                    $update_diskon = updateValue($conn, $proforma_id, 'diskon', $new_diskon);

                    if ($update_tagihan || $update_biaya_instalasi || $update_diskon) {
                        // Tulis log setelah update berhasil
                        $log_message = "$username edit proforma $customer_data[id_pelanggan], $customer_data[nama_pelanggan]";
                        write_log($log_message);

                        header("Refresh:0");
                        ob_end_flush();
                    } else {
                        echo "Gagal memperbarui data.";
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