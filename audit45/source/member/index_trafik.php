<?php
session_start();
require_once('../db_config.php');

// Fungsi untuk memeriksa apakah pengguna sudah login
function isUserLoggedIn() {
    return isset($_SESSION['nomor_whatsapp']);
}

if (!isUserLoggedIn()) {
    // Pengguna belum login, arahkan ke halaman login
    header("Location: login.php");
    exit;
}

$conn = mysqli_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);

if(!$conn){
    die("Koneksi database gagal: " . mysqli_connect_error());
}

// Mengambil nomor WhatsApp dari sesi
$nomor_whatsapp = $_SESSION['nomor_whatsapp'];

// Query untuk mengambil data pelanggan sesuai nomor WhatsApp
$query = "SELECT status_pembayaran, poin, nama_pelanggan, layanan, pajak, id_pelanggan, password, tagihan, tanggal_pemasangan, alamat, status_pembayaran, email, no_hp, masa_aktif FROM pelanggan WHERE no_hp = '$nomor_whatsapp'";
$result = mysqli_query($conn, $query);

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $nama_pelanggan = $row['nama_pelanggan'];
        $layanan = $row['layanan'];
        $poin = $row['poin'];
        $pajak = $row['pajak'];
        $id_pelanggan = $row['id_pelanggan'];
        $password = $row['password'];
        $tagihan = $row['tagihan'];
        $tanggal_pemasangan = $row['tanggal_pemasangan'];
        $alamat = $row['alamat'];
        $status_pembayaran = $row['status_pembayaran'];
        $email = $row['email'];
        $no_hp = $row['no_hp'];
        $masa_aktif = $row['masa_aktif'];

        // Kalkulasi tanggal aktif sampai
        $current_date = date("Y-m-d");
        $aktif_sampai = date("d-m-Y", strtotime($current_date . " + $masa_aktif days"));
    }
    mysqli_free_result($result);
}

mysqli_close($conn);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Member | WARGANET</title>
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>
    <style>
    .promo-link {
        color: blue;
    }
    </style>
</head>
<body class="font-sans bg-gray-100">

    <!-- Header Section -->
    <header class="bg-gray-800 text-white p-4 relative">
        <h1 class="text-lg font-bold">Hai, <?php echo $nama_pelanggan; ?></h1>
        <p class="text-sm "><i class="fas fa-coins text-yellow-400"></i> Poin: <?php echo $poin; ?></p>
        <a href="notif.php" data-toggle="tooltip" title="notifikasi" class="absolute top-0 right-0 mr-4 mt-4 text-l text-yellow-500 hover:text-yellow-800">
        <i class="fas fa-bell"></i>
        </a>
    </header>

<!-- Banner Promo Section -->

<!-- Main Content Section -->
<main class="container mx-auto mt-2 p-4">
    <div class="rounded-md bg-gray-200 mb-2 p-2">
    <img src="banner.png" alt="Banner Image" class="mx-auto w-300 h-130 cursor-pointer" onclick="openModal()">
    </div>
    <div class="grid grid-cols-2 gap-4">
        <a href="history_pembayaran.php" class="text-center border border-gray-300 p-4 rounded-md hover:bg-gray-300">
            <i class="fas fa-history text-3xl text-gray-600 mb-2"></i>
            <p class="text-sm">History Pembayaran</p>
        </a>
        <a href="change_package.php" class="text-center border border-gray-300 p-4 rounded-md hover:bg-gray-300">
            <i class="fas fa-exchange-alt text-3xl text-gray-600 mb-2"></i>
            <p class="text-sm">Rubah Layanan</p>
        </a>
    </div>
</main>

    <div id="chart" class="mt-2 p-4 flex"></div>

    <!-- FAQ Section -->
    <section class="container mx-auto mt-2 p-4">
        <div class="rounded-md bg-gray-200 mb-4 p-4">
            <h2 class="text-sm font-bold mb-2">Tips Pengguna Internet</h2>
            <div class="border-t border-gray-300 mb-4">
                <!-- Accordion Item 1 -->
                <div class="border-b border-gray-300">
                    <input class="hidden" id="faq1" type="checkbox">
                    <label class="flex items-center justify-between cursor-pointer py-2" for="faq1">
                        <span class="text-sm font-semibold">Internet down</span>
                        <span class="fas fa-chevron-down"></span>
                    </label>
                    <div class="px-4 pb-2 hidden" id="faq1_content">
                        <ul class="text-sm list-disc list-inside">
                            <li>Pastikan tidak ada tagihan yg tertunggak atau status layananan kamu tidak ISOLIR/SUSPEND.</li>
                            <li>Pastikan lampu indikator fo converter dan router kamu menyala dan berkedip tidak ada yg mati.</li>
                            <li>Jika lampu indikator router kamu ada yg menyala merah, pastika kabel LAN/FO terpasang dgn rapi dan tidak ada yg kendur atau terlepas.</li>
                            <li>Jika tidak ada lampu indikator router kamu yg menyala merah, lakukan restart atau matikan perangkat router kamu 2-3 menit.</li>
                            <li>Apabila masih mengalami kendala setelah melakukan hal diatas, segera hubungi tim support kami untuk penanganan lebih lanjut.</li>
                        </ul>
                    </div>
                </div>
                <!-- Accordion Item 2 -->
                <div class="border-b border-gray-300">
                    <input class="hidden" id="faq2" type="checkbox">
                    <label class="flex items-center justify-between cursor-pointer py-2" for="faq2">
                        <span class="text-sm font-semibold">Internet lambat/Putus-sambung</span>
                        <span class="fas fa-chevron-down"></span>
                    </label>
                    <div class="px-4 pb-2 hidden" id="faq2_content">
                        <ul class="text-sm list-disc list-inside">
                            <li>Lakukan restart atau matikan perangkat router kamu selama 2-3 menit.</li>
                            <li>Pastikan jumlah perangkat yg terhubung tidak melebihi batas maksimal jumlah perangkat yg disarankan.</li>
                            <li>Pastikan jarak perangkat tidak terlalu jauh atau tidak ada yg menghalangi ke sisi router.</li>
                            <li>Apabila masih mengalami kendala setelah melakukan hal diatas, segera hubungi tim support kami untuk penanganan lebih lanjut.</li>
                        </ul>
                    </div>
                </div>
                <!-- Accordion Item 3 -->
                <div class="border-b border-gray-300">
                    <input class="hidden" id="faq3" type="checkbox">
                    <label class="flex items-center justify-between cursor-pointer py-2" for="faq3">
                        <span class="text-sm font-semibold">Tidak bisa akses web/app tertentu</span>
                        <span class="fas fa-chevron-down"></span>
                    </label>
                    <div class="px-4 pb-2 hidden" id="faq3_content">
                        <ul class="text-sm list-disc list-inside">
                            <li>Lakukan restart atau matikan perangkat router kamu selama 2-3 menit.</li>
                            <li>Pastikan apakah kendala tersebut dirasakan pada sebagian/seluruh perangkat.</li>
                            <li>Jika sebagian perangkat, lakukan clear cache pada browser/app yg terkendala.</li>
                            <li>Pastikan untuk menggunakan DNS otomatis/obtain DNS server automatically.</li>
                            <li>Apabila masih mengalami kendala setelah melakukan hal diatas, segera hubungi tim support kami untuk penanganan lebih lanjut.</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </section>
    
    <!-- Modal Section -->
<div id="modal" class="fixed inset-0 flex items-center justify-center bg-gray-900 bg-opacity-50 hidden">
    <div class="bg-white p-4 rounded-md shadow-lg">
        <h2 class="text-sm font-bold mb-2">🌟 Bayar tagihan, bisa dapet hadiah! 🌟</h2>

            <div class="mt-2">
                <h2 class="text-sm font-semibold">Gimana caranya?</h2>
                <ol class="text-sm list-decimal pl-4">
                    <li>Lakukan pembayaran layanan internet seperti biasa.</li>
                    <li>Kumpulkan poin dari setiap transaksi yang Anda lakukan.</li>
                    <li>Tukarkan poin yang telah terkumpul dengan berbagai hadiah menarik!</li>
                </ol>
            </div>

            <div class="mt-2">
                <h2 class="text-sm font-semibold">Ketentuan:</h2>
                <ul class="text-sm list-disc pl-4">
                    <li><span class="font-semibold">Bayar Tagihan Sebelum Jatuh Tempo:</span> Dapatkan 10 poin untuk setiap transaksi!</li>
                    <li><span class="font-semibold">Bayar Tagihan Setelah Jatuh Tempo:</span> Anda masih bisa mendapatkan 5 poin, jadi jangan lewatkan!</li>
                    <li><span class="font-semibold">Bayar Tagihan Pada Masa Tenggang:</span> Jangan khawatir, kamu tetap dapat 1 poin.</li>
                </ul>
            </div>

            <div class="bg-blue-100 border-l-4 border-blue-500 text-blue-700 p-4 mt-2">
                <h2 class="text-sm font-semibold">Hadiah yang didapat:</h2>
                <p class="text-sm">- Gratis Beras hingga 5 liter.</p>
                <p class="text-sm">- Diskon Pembayaran Tagihan hingga Rp 100.000.</p>
                <p class="text-sm">- Gratis Token Listrik PLN hingga Rp 100.000.</p>
                <p class="text-sm">- Gratis Pulsa Prabayar hingga Rp 50.000.</p>
                <p class="text-sm">- Dan berbagai hadiah menarik lainnya!.</p>
            </div>

        <button class="mt-4 bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-md" onclick="closeModal()">Close</button>
    </div>
</div>

    <script>
        function openModal() {
            document.getElementById('modal').classList.remove('hidden');
        }

        function closeModal() {
            document.getElementById('modal').classList.add('hidden');
        }

        // Mengambil semua input checkbox FAQ
        const faqCheckboxes = document.querySelectorAll('input[type="checkbox"]');
        
        // Iterasi semua checkbox
        faqCheckboxes.forEach(function(checkbox) {
            // Tambahkan event listener untuk setiap checkbox
            checkbox.addEventListener('change', function() {
                // Ambil id dari checkbox yang diubah
                const checkboxId = this.id;
                
                // Ambil konten FAQ yang sesuai dengan checkbox yang diubah
                const faqContent = document.getElementById(`${checkboxId}_content`);
                
                // Toggle kelas 'hidden' pada konten FAQ
                faqContent.classList.toggle('hidden');
            });
        });
    </script>

<footer class="mt-4 fixed bg-gray-800 text-white py-4 px-4 bottom-0 left-0 right-0 flex justify-around items-center">
    <a href="/member" class="bg-opacity-90 text-xl flex flex-col items-center hover:text-yellow-500">
        <i class="fas fa-home"></i>
        <span class="text-xs">Home</span>
    </a>
    <a href="profile.php" class="text-xl flex flex-col items-center hover:text-yellow-500">
        <i class="fas fa-user"></i>
        <span class="text-xs">Profile</span>
    </a>
    <a href="payment.php" class="text-xl flex flex-col items-center hover:text-yellow-500">
        <i class="fas fa-wallet"></i>
        <span class="text-xs">Payment</span>
    </a>
    <a href="logout.php" class="text-xl flex flex-col items-center hover:text-yellow-500">
        <i class="fas fa-sign-out-alt"></i>
        <span class="text-xs">Logout</span>
    </a>
</footer>
        <script>
        // Inisialisasi chart
        var options = {
            chart: {
                type: 'area',
                height: 260,
                animations: {
                    enabled: true,
                    easing: 'linear',
                    dynamicAnimation: {
                        speed: 1000
                    }
                },
            },
            series: [{
                name: 'TX',
                data: []
            }, {
                name: 'RX',
                data: []
            }],
            xaxis: {
                type: 'category',
                categories: []
            },
            yaxis: {
                labels: {
                    formatter: function (value) {
                        return value.toFixed(2) + " Mbps";
                    }
                }
            },
            title: {
                text: 'Trafik Pengguna',
                align: 'left'
            },
            markers: {
                size: 0
            },
            responsive: [{
                breakpoint: 1000,
                options: {
                    chart: {
                        height: 250,
                    }
                }
            }]
        };

        var chart = new ApexCharts(document.querySelector("#chart"), options);
        chart.render();

        // Fungsi untuk memperbarui data chart
        function updateChart() {
            // Menggunakan Ajax untuk mengambil data dari laman PHP
            var xhr = new XMLHttpRequest();
            xhr.onreadystatechange = function() {
                if (this.readyState === 4 && this.status === 200) {
                    var responseData = JSON.parse(this.responseText);

                    if (!responseData.error) {
                        // Mengambil waktu saat ini dalam format jam:menit:detik
                        var now = new Date();
                        var currentHours = now.getHours();
                        var currentMinutes = now.getMinutes();
                        var currentSeconds = now.getSeconds();
                        var currentTime = currentHours + ':' + currentMinutes + ':' + currentSeconds;

                        // Menambahkan data baru ke chart
                        options.xaxis.categories.push(currentTime);
                        options.series[0].data.push(parseFloat(responseData.tx).toFixed(2));
                        options.series[1].data.push(parseFloat(responseData.rx).toFixed(2));

                        // Menghapus data yang lebih lama dari chart
                        if (options.xaxis.categories.length > 10) {
                            options.xaxis.categories.shift();
                            options.series[0].data.shift();
                            options.series[1].data.shift();
                        }

                        // Memperbarui chart dengan data yang baru
                        chart.updateSeries([{
                            name: 'TX',
                            data: options.series[0].data
                        }, {
                            name: 'RX',
                            data: options.series[1].data
                        }]);
                    }
                }
            };

            xhr.open("GET", "trafik.php", true);
            xhr.send();
        }

        setInterval(updateChart, 5000);
    </script>
    <script>
    var promos = [
        "Dapatkan potongan 50% biaya berlangganan di bulan ketiga untuk pembayaran langsung 2 bulan, <a href='#' class='promo-link'>klik disini.</a>",
        "Ajak teman dan kerabat kamu untuk berlangganan warganet dan dapatkan saldo Rp. 25.000/pelanggan! <a href='#' class='promo-link'>Klik disini.</a>"
    ];
    var promoIndex = 0;
    var promoTextElement = document.getElementById("promoText");

    function updatePromoText() {
        promoTextElement.innerHTML = promos[promoIndex];
        promoIndex = (promoIndex + 1) % promos.length;
    }

    function closePromoBanner() {
        var banner = document.getElementById('promoBanner');
        banner.style.display = 'none'; // Menghilangkan banner promo
    }

    // Update teks promo setiap 15 detik
    setInterval(updatePromoText, 5000);

    // Menjalankan fungsi pertama kali
    updatePromoText();
    </script>

</body>
</html>