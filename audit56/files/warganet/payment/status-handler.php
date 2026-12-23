<?php
namespace Midtrans;

require_once('../db_config.php');
require_once('midtrans-php-master/Midtrans.php');
require_once('../router/routeros_api.class.php'); // Include the Mikrotik API library

Config::$isProduction = true;

$result = $conn->query("SELECT serverKey FROM midtrans LIMIT 1");
if ($result && $result->num_rows > 0) {
    $row = $result->fetch_assoc();
    Config::$serverKey = $row['serverKey'];
} else {
    die("Server key tidak ditemukan dalam database.");
}

try {
    $notif = new Notification();
} catch (\Exception $e) {
    exit($e->getMessage());
}

$notif = $notif->getResponse();
$transaction = $notif->transaction_status;
$order_id = $notif->order_id;
$type = $notif->payment_type;
$gross_amount = isset($notif->gross_amount) ? (float)$notif->gross_amount : 0.0;
$fraud_status = isset($notif->fraud_status) ? $notif->fraud_status : null;

// Petakan status Midtrans ke status internal.
// 'capture' (kartu kredit) hanya dianggap lunas bila fraud_status = accept;
// 'challenge' menunggu peninjauan sehingga dicatat PENDING.
if ($transaction === 'settlement') {
    $status = 'PAID';
} elseif ($transaction === 'capture') {
    if ($fraud_status === 'accept') {
        $status = 'PAID';
    } elseif ($fraud_status === 'deny') {
        $status = 'DENY';
    } else {
        $status = 'PENDING';
    }
} elseif ($transaction === 'pending') {
    $status = 'PENDING';
} elseif ($transaction === 'deny') {
    $status = 'DENY';
} elseif ($transaction === 'expire') {
    $status = 'EXPIRED';
} elseif ($transaction === 'cancel') {
    $status = 'CANCEL';
} else {
    $status = 'Unknown';
}

// Muat baris transaksi terbaru untuk order ini (idtrx lama bisa ganda di database)
$stmt = $conn->prepare("SELECT id, id_pelanggan, nama_pelanggan, layanan, tagihan, nama_mitra FROM payment WHERE idtrx = ? ORDER BY waktu DESC LIMIT 1");
$stmt->bind_param("s", $order_id);
$stmt->execute();
$pay = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pay) {
    error_log("Status handler: order tidak ditemukan: " . $order_id);
    exit;
}

if ($status !== 'PAID') {
    // Status non-lunas: perbarui status saja dari UNPAID/PENDING;
    // jangan pernah menurunkan PAID/EXPIRED/CANCEL/DENY (callback
    // pending yang tiba terlambat tidak menghidupkan baris final).
    // PENDING berkode unik tetap kandidat QRIS Paylist (Audit54).
    // Audit56 D36: transisi EXPIRED menulis expired_at UTC eksplisit
    // dalam UPDATE yang sama (retensi dihitung dari stempel ini,
    // bukan updated_at/waktu lokal DB).
    $stmt = $conn->prepare("UPDATE payment SET status = ?, metode = ?, expired_at = CASE WHEN ? = 'EXPIRED' THEN UTC_TIMESTAMP() ELSE expired_at END WHERE id = ? AND status IN ('UNPAID','PENDING')");
    $stmt->bind_param("sssi", $status, $type, $status, $pay['id']);
    $stmt->execute();
    $stmt->close();
    $conn->close();
    exit;
}

// --- Jalur lunas (PAID) ---

// Audit54 — klaim lintas kanal SATU transaksi: kunci baris payment,
// baca ulang ikatan + validasi nominal dari baris tersimpan terkunci,
// klaim transisi PAID, dan seluruh kredit DB commit/rollback bersama.
// Sebelumnya klaim PAID autocommit terpisah dari transaksi kredit:
// kredit gagal = payment PAID tanpa kredit dan replay terblokir;
// ikatan/nominal juga dari baca pra-kunci yang bisa basi. QRIS
// Paylist yang menang lebih dulu terlihat sebagai status PAID di
// bawah kunci ini (atau klaim affected_rows=0) — tepat satu kredit.
// Yang terbayar tidak boleh KURANG dari tagihan tersimpan (pola
// "bayar kecil, kredit penuh"); gross boleh lebih besar (biaya kanal
// Midtrans, mis. QRIS 40.282 untuk tagihan 40.000, 21 Okt 2026).
$routerPelanggan = null;
$conn->begin_transaction();
try {
$stmt = $conn->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, nama_mitra, status FROM payment WHERE id = ? FOR UPDATE");
$stmt->bind_param("i", $pay['id']);
$stmt->execute();
$payLocked = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$payLocked || (string)$payLocked['idtrx'] !== (string)$order_id) {
    $conn->rollback();
    error_log("Status handler: baris terkunci tidak cocok order " . $order_id);
    $conn->close();
    exit;
}
if ((string)$payLocked['status'] === 'PAID') {
    // Sudah dilunasi kanal lain (QRIS Paylist/callback sebelumnya).
    $conn->rollback();
    $conn->close();
    exit;
}
if ($gross_amount < (float)$payLocked['tagihan'] - 0.01) {
    $conn->rollback();
    error_log("Status handler: nominal kurang untuk order " . $order_id . " (dibayar " . $gross_amount . ", tagihan " . $payLocked['tagihan'] . ")");
    $conn->close();
    exit;
}
$stmt = $conn->prepare("SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?");
$stmt->bind_param("s", $order_id);
$stmt->execute();
$nMasuk = (int)$stmt->get_result()->fetch_assoc()['n'];
$stmt->close();
if ($nMasuk > 0 && $payLocked['layanan'] !== 'TopUp-Saldo') {
    $conn->rollback();
    $conn->close();
    exit;
}
$stmt = $conn->prepare("UPDATE payment SET status = 'PAID', metode = ? WHERE id = ? AND status <> 'PAID'");
$stmt->bind_param("si", $type, $payLocked['id']);
$stmt->execute();
$claimed = $stmt->affected_rows;
$stmt->close();
if ($claimed !== 1) {
    $conn->rollback();
    $conn->close();
    exit;
}
$id_pelanggan = $payLocked['id_pelanggan'];
$nama_pelanggan = $payLocked['nama_pelanggan'];
$layanan = $payLocked['layanan'];
$tagihan = $payLocked['tagihan'];
$nama_mitra = $payLocked['nama_mitra'];
$tanggal_bayar = date('Y-m-d H:i:s'); // waktu lunas (bukan waktu order dibuat)

if ($layanan === 'TopUp-Saldo') {
    // ===== Topup saldo mitra =====
    // Audit31-fix-sekunder (2): SELURUH cabang dalam satu transaksi;
    // baca saldo di bawah kunci baris (FOR UPDATE) sebagai pernyataan
    // pertama. Sebelumnya saldo dibaca tanpa kunci dan di luar
    // transaksi: dua TopUp bersamaan sama-sama membaca saldo lama,
    // UPDATE relatif membuat saldo akhir DB benar, tetapi
    // saldo_after = saldo_before + tagihan dihitung dari baca basi
    // sehingga baris saldo_history kedua salah (terbukti 3/3 putaran
    // berjeda: dua baris 100000->150000 padahal saldo akhir 200000).
    // Kunci baris menyerikan urutan TopUp: eksekusi kedua menunggu
    // commit pertama, lalu membaca saldo segar. (Audit54: transaksi
    // luar yang sama dengan klaim payment di atas.)
    try {
        $mitra_id = null;
        $mitra_nama = null;
        $saldo_before = null;
        $stmt = $conn->prepare("SELECT id_mitra, nama_mitra, saldo FROM mitra WHERE no_hp = ? FOR UPDATE");
        $stmt->bind_param("s", $id_pelanggan);
        $stmt->execute();
        $stmt->bind_result($mitra_id, $mitra_nama, $saldo_before);
        $stmt->fetch();
        $stmt->close();

        $stmt = $conn->prepare("UPDATE mitra SET saldo = saldo + ? WHERE no_hp = ?");
        $stmt->bind_param("is", $tagihan, $id_pelanggan);
        $stmt->execute();
        $stmt->close();

        $saldo_after = $saldo_before + $tagihan;

        $note = "Topup saldo";
        $stmt = $conn->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("siisss", $nama_pelanggan, $saldo_before, $saldo_after, $tagihan, $tanggal_bayar, $note);
        $stmt->execute();
        $stmt->close();

        // Catat topup ke tabel pemasukan_hotspot
        if ($mitra_id !== null) {
            $stmt = $conn->prepare("INSERT INTO pemasukan_hotspot (idtrx, id_mitra, nama_mitra, nominal, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sissss", $order_id, $mitra_id, $mitra_nama, $tagihan, $tanggal_bayar, $type);
            $stmt->execute();
            $stmt->close();
        }

    } catch (Throwable $e) {
        error_log('Status handler: transaksi topup gagal, rollback untuk order ' . $order_id . ': ' . $e->getMessage());
        throw $e;
    }
} else {
    // ===== Pembayaran tagihan pelanggan =====

    // Audit31-preread: kredit pelanggan DALAM satu transaksi; baca
    // status + poin di bawah kunci baris (FOR UPDATE) sebagai
    // pernyataan pertama. Sebelumnya keduanya dibaca tanpa kunci
    // dan file ini tidak memakai transaksi sama sekali: dua
    // eksekusi konkuren atas pelanggan yang sama sama-sama membaca
    // status lama, dan pembayaran kedua selagi PAID menulis
    // poin = NULL (tidak ada baris PAID di poin_status, $poin null,
    // poin + NULL = NULL — terbukti: sekuensial 2 apply -> NULL,
    // konkuren 6/6 -> NULL). Kunci baris menyerikan urutan apply:
    // eksekusi kedua menunggu commit pertama, lalu membaca PAID
    // -> poin 0. Hasil konkuren = hasil sekuensial (5 dari ISOLIR).
    // $poin diinisialisasi 0 (tanpa baris poin_status berarti +0),
    // sama seperti paylist_apply.php (Audit31-poin). Audit54:
    // transaksi luar yang sama dengan klaim payment.
    try {
        // Mendapatkan status_pembayaran sebelumnya (di bawah kunci)
        $stmt = $conn->prepare("SELECT status_pembayaran FROM pelanggan WHERE id_pelanggan=? FOR UPDATE");
        $stmt->bind_param("s", $id_pelanggan);
        $stmt->execute();
        $stmt->bind_result($status_pembayaran_sebelumnya);
        $stmt->fetch();
        $stmt->close();

        // Mengambil poin dari tabel poin_status berdasarkan status_pembayaran sebelumnya
        // Tanpa baris (mis. PAID) berarti +0: $poin tetap 0.
        $poin = 0;
        $stmt = $conn->prepare("SELECT poin FROM poin_status WHERE status_pembayaran=?");
        $stmt->bind_param("s", $status_pembayaran_sebelumnya);
        $stmt->execute();
        $stmt->bind_result($poin);
        $stmt->fetch();
        $stmt->close();

        // Mengambil masa_aktif dari tabel pppoe berdasarkan $layanan
        $stmt = $conn->prepare("SELECT masa_aktif FROM pppoe WHERE name=?");
        $stmt->bind_param("s", $layanan);
        $stmt->execute();
        $stmt->bind_result($masa_aktif_pppoe);
        if ($stmt->fetch()) {
            $stmt->close();
        } else {
            // Jika tidak ditemukan, tetapkan nilai default (misalnya 30)
            $masa_aktif_pppoe = 30;
        }

        // Update status_pembayaran, masa_aktif dan poin di tabel pelanggan
        $stmt = $conn->prepare("UPDATE pelanggan SET status_pembayaran='PAID', masa_aktif=masa_aktif + ?, poin=poin + ? WHERE id_pelanggan=?");
        $stmt->bind_param("iis", $masa_aktif_pppoe, $poin, $id_pelanggan);
        $stmt->execute();
        $stmt->close();

        // Menginput data ke tabel pemasukan
        $stmt = $conn->prepare("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("sssssss", $order_id, $id_pelanggan, $nama_pelanggan, $layanan, $tagihan, $tanggal_bayar, $type);
        $stmt->execute();
        $stmt->close();

    } catch (Throwable $e) {
        error_log('Status handler: transaksi kredit gagal, rollback untuk order ' . $order_id . ': ' . $e->getMessage());
        throw $e;
    }

    // Menambah saldo mitra berdasarkan nilai dari tabel saldo_mitra
    $stmt = $conn->prepare("SELECT saldo_tambahan FROM saldo_mitra WHERE nama_mitra = ?");
    $stmt->bind_param("s", $nama_mitra);
    $stmt->execute();
    $stmt->bind_result($saldo_tambahan);
    $stmt->fetch();
    $stmt->close();

    if ($saldo_tambahan !== null) {
        // Audit31-temuan-baru (1): SELURUH blok bonus dalam satu transaksi;
        // baca saldo di bawah kunci baris (FOR UPDATE) sebagai pernyataan
        // pertama. Sebelumnya saldo dibaca tanpa kunci dan di luar
        // transaksi: dua bonus bersamaan sama-sama membaca saldo lama,
        // UPDATE relatif membuat saldo akhir DB benar, tetapi
        // saldo_after = saldo_before + saldo_tambahan dihitung dari baca
        // basi sehingga baris saldo_history kedua salah (terbukti 3/3
        // putaran berjeda: dua baris 100000->125000 padahal saldo akhir
        // 150000). Kunci baris menyerikan urutan bonus: eksekusi kedua
        // menunggu commit pertama, lalu membaca saldo segar. Pola yang
        // sama seperti cabang TopUp-Saldo (Audit31-fix-sekunder (2)).
        // Catatan: mitra dicari lewat nama_mitra (tanpa indeks unik) —
        // FOR UPDATE mengunci baris yang dipindai; tabel mitra kecil.
        // Audit54: bonus ikut transaksi klaim+kredit yang sama.
        try {
            // Mendapatkan saldo sebelum diperbarui (di bawah kunci)
            $saldo_before = null;
            $stmt = $conn->prepare("SELECT saldo FROM mitra WHERE nama_mitra = ? FOR UPDATE");
            $stmt->bind_param("s", $nama_mitra);
            $stmt->execute();
            $stmt->bind_result($saldo_before);
            $stmt->fetch();
            $stmt->close();

            // Update saldo mitra
            $stmt = $conn->prepare("UPDATE mitra SET saldo = saldo + ? WHERE nama_mitra = ?");
            $stmt->bind_param("is", $saldo_tambahan, $nama_mitra);
            $stmt->execute();
            $stmt->close();

            // Mendapatkan saldo setelah diperbarui (dari baca terkunci)
            $saldo_after = $saldo_before + $saldo_tambahan;

            // Menginput data ke tabel saldo_history
            $note = "Bonus saldo";
            $stmt = $conn->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("siisss", $nama_mitra, $saldo_before, $saldo_after, $saldo_tambahan, $tanggal_bayar, $note);
            $stmt->execute();
            $stmt->close();

        } catch (Throwable $e) {
            error_log('Status handler: transaksi bonus mitra gagal, rollback untuk order ' . $order_id . ': ' . $e->getMessage());
            throw $e;
        }
    }
    } // akhir cabang tagihan pelanggan (kredit DB)
    $conn->commit();
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log('Status handler: settlement gagal, rollback penuh untuk order ' . $order_id . ': ' . get_class($e) . ' ' . mb_substr($e->getMessage(),0,160));
    http_response_code(500);
    $conn->close();
    exit;
}
// Efek luar SESUDAH commit (WA + MikroTik), hanya cabang pelanggan.
if ($layanan !== 'TopUp-Saldo') {

    // Mengambil no_hp dari tabel pelanggan
    $queryPelanggan = "SELECT no_hp, masa_aktif, router FROM pelanggan WHERE id_pelanggan = ?";
    $stmt = $conn->prepare($queryPelanggan);
    $stmt->bind_param("s", $id_pelanggan);
    $stmt->execute();
    $stmt->bind_result($noHp, $masaAktif, $routerPelanggan);
    if ($stmt->fetch()) {
        $stmt->close();

        // Pesan yang akan dikirimkan
        $message = "*Pelanggan Yth*,\n\nPembayaran tagihanmu sudah kami terima, berikut detail layanan kamu saat ini:\r\n\r\n*ID Pelanggan: $id_pelanggan*\r\n*Nama Pelanggan: $nama_pelanggan*\r\n*Layanan: $layanan*\r\n*Masa Aktif: $masaAktif hari*\r\n\r\nTerimakasih atas kepercayaannya untuk tetap menggunakan layanan internet kami.\r\n\r\nSalam.\r\n\r\n_Pesan ini otomatis dikirimkan melalui sistem, tidak perlu dibalas._";

        // Mengirim request CURL
        // Audit31-temuan-baru (2): batas waktu eksplisit — tanpa ini curl
        // menunggu tanpa batas praktis bila gateway menggantung (bukan
        // menolak langsung), sehingga handler ikut menggantung sesudah
        // kredit commit. Gateway normal menjawab <1 dtk; CONNECTTIMEOUT
        // 5 dtk + TIMEOUT 10 dtk memberi ruang besar bagi gateway lambat
        // namun tetap membatasi gantungan. Perilaku sukses tidak berubah.
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => (preg_match('#^http://127\.0\.0\.1:\d+/send/message$#', (string)getenv('A54_WA_GATEWAY_URL')) ? getenv('A54_WA_GATEWAY_URL') : 'https://wawarga.netter.my.id/send/message'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json'
            ),
            CURLOPT_POSTFIELDS => json_encode(array(
                'phone' => $noHp,
                'message' => $message
            ))
        ));

        $response = curl_exec($curl);
        $curlErr = curl_error($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        // Decode response JSON
        $res = json_decode($response, true);

        // Mengecek apakah response berhasil
        if ($res && $res['code'] === 'SUCCESS') {
            $message_id = $res['results']['message_id'];
            $statusWa = (string)$res['results']['status'];
            // Audit31-fix-sekunder (1): status sukses juga ditulis ke
            // kolom report.status varchar(100) — potong dengan penanda
            // yang sama bila gateway mengembalikan string panjang.
            if (function_exists('mb_strlen') && mb_strlen($statusWa, 'UTF-8') > 100) {
                $statusWa = mb_substr($statusWa, 0, 97, 'UTF-8') . '...';
            } elseif (strlen($statusWa) > 100) {
                $statusWa = substr($statusWa, 0, 97) . '...';
            }
            $currentTimestamp = date("Y-m-d H:i:s");

            // Insert ke dalam tabel report (prepared statement)
            $stmt = $conn->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("sssss", $message_id, $noHp, $message, $statusWa, $currentTimestamp);
            $stmt->execute();
            $stmt->close();
        } else {
            // Kegagalan WA WAJIB tercatat (perbaikan 2026-11-11): sebelumnya
            // respons non-SUCCESS lenyap tanpa jejak (kasus Cecep 89051 di
            // jalur Paylist; kelemahan yang sama ada di handler ini).
            $alasan = '';
            if (is_array($res) && !empty($res['message'])) {
                $alasan = (string)$res['message'];
            } elseif ($curlErr !== '') {
                $alasan = 'curl: ' . $curlErr;
            } elseif ($httpCode > 0) {
                $alasan = 'HTTP ' . $httpCode . ' dari gateway';
            } else {
                $alasan = 'gateway tidak memberi respons yang bisa dibaca';
            }
            // Audit31-fix-sekunder (1): kolom report.status varchar(100),
            // tetapi string gagal lama dipotong di 900 karakter (s.d. 908)
            // -> fatal 'Data too long' di 26/26 eksekusi uji, sesudah
            // kredit commit, sebelum blok MikroTik. Potong ke lebar
            // kolom (97 + '...' sebagai penanda) dan tulis string
            // LENGKAP ke error_log agar jejak tidak hilang. Skema
            // tidak diubah.
            $statusGagalPenuh = 'FAILED: ' . preg_replace('/\s+/', ' ', trim($alasan));
            error_log('Midtrans WA gagal ke ' . $noHp . ': ' . $statusGagalPenuh);
            $statusGagal = $statusGagalPenuh;
            if (function_exists('mb_strlen') && mb_strlen($statusGagalPenuh, 'UTF-8') > 100) {
                $statusGagal = mb_substr($statusGagalPenuh, 0, 97, 'UTF-8') . '...';
            } elseif (strlen($statusGagalPenuh) > 100) {
                $statusGagal = substr($statusGagalPenuh, 0, 97) . '...';
            }
            $currentTimestamp = date("Y-m-d H:i:s");
            $stmtF = $conn->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES ('', ?, ?, ?, ?)");
            if ($stmtF) {
                $stmtF->bind_param("ssss", $noHp, $message, $statusGagal, $currentTimestamp);
                $stmtF->execute();
                $stmtF->close();
            }
        }
    }

    // Mengambil data Mikrotik dari tabel router
    $queryRouter = "SELECT host, user, password FROM router WHERE router = ?";
    $stmtRouter = $conn->prepare($queryRouter);
    $stmtRouter->bind_param("s", $routerPelanggan);
    $stmtRouter->execute();
    $stmtRouter->bind_result($mikrotik_ip, $mikrotik_username, $mikrotik_password);
    if ($stmtRouter->fetch()) {
        $stmtRouter->close();

        // Menghapus secret PPP yang aktif
        $API = new \RouterosAPI();
        // Audit31-temuan-baru (3): batasi percobaan konek RouterOS.
        // Default kelas: 5 percobaan x jeda 3 dtk = ~15 dtk saat router
        // tak terjangkau (tiap percobaan gagal juga tidur 3 dtk, termasuk
        // yang terakhir). Handler ini pasca-commit dan best-effort: bila
        // router hidup, percobaan pertama langsung berhasil sehingga
        // jalur sukses TIDAK berubah; bila mati, hasil akhirnya sama
        // (error_log + secret tak dipindah), hanya lebih cepat: 2 x jeda
        // 1 dtk = ~2 dtk pada host yang menolak, ~8 dtk terburuk pada
        // host blackhole (2 x timeout 3 dtk + 2 x jeda 1 dtk). timeout
        // per percobaan (3 dtk) TIDAK diubah. Bukan asinkron/outbox —
        // langkah tetap sinkron (residual B4); perubahan arsitektur itu
        // menunggu keputusan owner.
        $API->attempts = 2;
        $API->delay = 1;
        if ($API->connect($mikrotik_ip, $mikrotik_username, $mikrotik_password)) {

            $API->write('/ppp/secret/print', false);
            $API->write('?name=' . $id_pelanggan);
            $secrets = $API->read();

            if (count($secrets) > 0) {
                $secret_id = $secrets[0]['.id'];
                // Update comment menjadi nama pelanggan
                $API->write('/ppp/secret/set', false);
                $API->write('=.id=' . $secret_id, false);
                $API->write('=comment=' . $nama_pelanggan);
                $API->read();

                // Update profile berdasarkan layanan dari tabel payment
                $API->write('/ppp/secret/set', false);
                $API->write('=.id=' . $secret_id, false);
                $API->write('=profile=' . $layanan); // Update profile secret
                $API->read();
            } else {
                error_log("Status handler: secret PPP tidak ditemukan untuk username " . $id_pelanggan);
            }

            $activeUsers = $API->comm("/ppp/active/print", ["?name" => $id_pelanggan]);
            if (!empty($activeUsers)) {
                foreach ($activeUsers as $activeUser) {
                    $API->comm("/ppp/active/remove", ["numbers" => $activeUser['.id']]);
                }
            }

            $API->disconnect();
        } else {
            error_log("Status handler: tidak bisa terhubung ke Mikrotik untuk order " . $order_id);
        }
    }
}

$conn->close();
?>
