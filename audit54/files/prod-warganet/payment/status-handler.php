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
$stmt = $conn->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, nama_mitra, status FROM payment WHERE idtrx = ? ORDER BY waktu DESC, id DESC LIMIT 1");
$stmt->bind_param("s", $order_id);
$stmt->execute();
$pay = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pay) {
    error_log("Status handler: order tidak ditemukan: " . $order_id);
    exit;
}

if ($status !== 'PAID') {
    // Status non-lunas (Audit54): hanya dari UNPAID/PENDING; jangan
    // menurunkan PAID/final, jangan menghidupkan EXPIRED/CANCEL/DENY.
    $stmt = $conn->prepare("UPDATE payment SET status = ?, metode = ? WHERE id = ? AND status IN ('UNPAID','PENDING')");
    $stmt->bind_param("ssi", $status, $type, $pay['id']);
    $stmt->execute();
    $stmt->close();
    $conn->close();
    exit;
}

// --- Jalur lunas (PAID) ---

// Audit54: SATU transaksi untuk kunci baris + validasi nominal dari
// baris tersimpan terkunci + cek pemasukan ganda + klaim atomik
// UNPAID/PENDING -> PAID + seluruh kredit DB. Sebelumnya klaim PAID
// autocommit terpisah: kredit gagal = PAID tanpa kredit, replay
// terblokir; dan status final (EXPIRED/CANCEL) bisa dilunasi.
// WA/MikroTik tetap sesudah commit (di bawah).
$conn->begin_transaction();
$stmt = $conn->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, nama_mitra, status FROM payment WHERE id = ? FOR UPDATE");
$stmt->bind_param("i", $pay['id']);
$stmt->execute();
$payLocked = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$payLocked) {
    $conn->rollback();
    error_log("Status handler: baris payment hilang di bawah kunci untuk order " . $order_id);
    exit;
}
if ($payLocked['status'] === 'PAID') {
    // Duplikat/replay atau kanal lain (QRIS Paylist/Tripay) menang.
    $conn->rollback();
    $conn->close();
    exit;
}
if (!in_array($payLocked['status'], array('UNPAID', 'PENDING'), true)) {
    $conn->rollback();
    error_log("Status handler: settlement untuk payment berstatus " . $payLocked['status'] . " order " . $order_id . " ditolak");
    exit;
}
// Yang terbayar tidak boleh KURANG dari tagihan tersimpan terkunci.
// gross_amount boleh lebih besar karena biaya kanal Midtrans.
if ($gross_amount < (float)$payLocked['tagihan'] - 0.01) {
    $conn->rollback();
    error_log("Status handler: nominal kurang untuk order " . $order_id . " (dibayar " . $gross_amount . ", tagihan " . $payLocked['tagihan'] . ")");
    exit;
}
$cekMasukSql = ($payLocked['layanan'] === 'TopUp-Saldo')
    ? "SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?"
    : "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?";
$stmt = $conn->prepare($cekMasukSql);
$stmt->bind_param("s", $order_id);
$stmt->execute();
$nMasuk = (int)$stmt->get_result()->fetch_assoc()['n'];
$stmt->close();
if ($nMasuk > 0) {
    $conn->rollback();
    error_log("Status handler: pemasukan untuk order " . $order_id . " sudah ada, duplikat dilewati");
    $conn->close();
    exit;
}
$stmt = $conn->prepare("UPDATE payment SET status = 'PAID', metode = ? WHERE id = ? AND status IN ('UNPAID','PENDING')");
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
    // Audit54: commit kredit topup bersama klaim PAID.
    $conn->commit();
} else {
    // ===== Pembayaran tagihan pelanggan =====

    // Mendapatkan status_pembayaran sebelumnya
    $stmt = $conn->prepare("SELECT status_pembayaran FROM pelanggan WHERE id_pelanggan=? FOR UPDATE");
    $stmt->bind_param("s", $id_pelanggan);
    $stmt->execute();
    $stmt->bind_result($status_pembayaran_sebelumnya);
    $stmt->fetch();
    $stmt->close();

    // Mengambil poin dari tabel poin_status berdasarkan status_pembayaran sebelumnya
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

    // Menambah saldo mitra berdasarkan nilai dari tabel saldo_mitra
    $stmt = $conn->prepare("SELECT saldo_tambahan FROM saldo_mitra WHERE nama_mitra = ?");
    $stmt->bind_param("s", $nama_mitra);
    $stmt->execute();
    $stmt->bind_result($saldo_tambahan);
    $stmt->fetch();
    $stmt->close();

    if ($saldo_tambahan !== null) {
        // Mendapatkan saldo sebelum diperbarui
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

        // Mendapatkan saldo setelah diperbarui
        $saldo_after = $saldo_before + $saldo_tambahan;

        // Menginput data ke tabel saldo_history
        $note = "Bonus saldo";
        $stmt = $conn->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("siisss", $nama_mitra, $saldo_before, $saldo_after, $saldo_tambahan, $tanggal_bayar, $note);
        $stmt->execute();
        $stmt->close();
    }

    // Audit54: commit klaim + kredit sebelum efek luar WA/MikroTik.
    $conn->commit();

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
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://wawarga.netter.my.id/send/message',
            CURLOPT_RETURNTRANSFER => true,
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
            $statusWa = $res['results']['status'];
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
            $statusGagal = 'FAILED: ' . substr(preg_replace('/\s+/', ' ', trim($alasan)), 0, 900);
            $currentTimestamp = date("Y-m-d H:i:s");
            $stmtF = $conn->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES ('', ?, ?, ?, ?)");
            if ($stmtF) {
                $stmtF->bind_param("ssss", $noHp, $message, $statusGagal, $currentTimestamp);
                $stmtF->execute();
                $stmtF->close();
            }
            error_log('Midtrans WA gagal ke ' . $noHp . ': ' . $statusGagal);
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
