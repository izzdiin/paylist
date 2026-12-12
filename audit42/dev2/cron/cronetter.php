<?php
// Cron billing hanya boleh dijalankan via CLI (crontab). Tolak akses HTTP.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
header("Content-Type: text/plain");
date_default_timezone_set('Asia/Jakarta');
require_once(__DIR__ . '/../db_config.php');
require_once(__DIR__ . '/../routeros_api.class.php');
require_once(__DIR__ . '/../functions/kontak.php');

// ATURAN OWNER (diubah 2026-10-25): pelanggan 'Partner%'/'Free%' dengan tagihan <> 0
// diperlakukan seperti pelanggan biasa (proforma, notifikasi WA/email, isolir, suspend).
// Owner dengan tagihan = 0: TIDAK dibuatkan proforma dan TIDAK dinotifikasi,
// tetapi TETAP diisolir (masa_aktif=0) dan disuspend HANYA bila masa_aktif sudah 0 (>3 bulan tanpa bayar).
// Masa aktif semua owner TETAP berkurang seperti pelanggan biasa.

// Badan cron hanya jalan bila file ini script utama (crontab host /
// container). Harness uji meng-include file ini untuk memanggil fungsi
// kirim saja tanpa menjalankan cron penuh.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    updateMasaAktif($conn);
    updateStatusPembayaran($conn);
    updateSuspend($conn);
    insertProformaUnpaid($conn);
    sendNotifikasi($conn);

    $smtpQuery = $conn->query("SELECT * FROM setting_smtp LIMIT 1");
    $smtpConfig = ($smtpQuery && $smtpQuery->num_rows > 0) ? $smtpQuery->fetch_assoc() : null;

    sendEmailUnpaid($conn, $smtpConfig);
    sendEmailIsolir($conn, $smtpConfig);
    sendEmailSuspend($conn, $smtpConfig);

    isolirMikrotik($conn);

    $conn->close();
}

function updateMasaAktif($conn) {
    $conn->query("UPDATE pelanggan SET masa_aktif = masa_aktif - 1 WHERE masa_aktif > 0 AND status_pembayaran NOT IN ('SUSPEND','UNSUBSCRIBE')");
}

function updateStatusPembayaran($conn) {

    $conn->query("
        UPDATE pelanggan
        SET status_pembayaran='UNPAID'
        WHERE masa_aktif=7 AND status_pembayaran NOT IN ('UNPAID','SUSPEND','UNSUBSCRIBE') AND ((layanan NOT LIKE 'Partner%' AND layanan NOT LIKE 'Free%') OR tagihan <> 0)
    ");

    $conn->query("
        UPDATE pelanggan
        SET status_pembayaran='ISOLIR'
        WHERE masa_aktif=0 AND status_pembayaran NOT IN ('ISOLIR','SUSPEND','UNSUBSCRIBE')
    ");
}

function updateSuspend($conn) {
    // SUSPEND otomatis: tidak ada pembayaran > 3 bulan sejak pembayaran terakhir
    // (atau sejak tanggal pemasangan bila belum pernah membayar sama sekali).
    $res = $conn->query("
        SELECT p.id_pelanggan
        FROM pelanggan p
        LEFT JOIN (
            SELECT id_pelanggan, MAX(tanggal_pembayaran) AS last_bayar
            FROM pemasukan
            GROUP BY id_pelanggan
        ) m ON m.id_pelanggan = p.id_pelanggan
        WHERE p.status_pembayaran IN ('UNPAID','ISOLIR')
          AND ((p.layanan NOT LIKE 'Partner%' AND p.layanan NOT LIKE 'Free%') OR p.tagihan <> 0 OR p.masa_aktif = 0)
          
          AND COALESCE(m.last_bayar, p.tanggal_pemasangan) < DATE_SUB(CURDATE(), INTERVAL 3 MONTH)
    ");
    if (!$res) return;
    while ($row = $res->fetch_assoc()) {
        $id = (int)$row['id_pelanggan'];
        $conn->query("UPDATE pelanggan SET status_pembayaran='SUSPEND' WHERE id_pelanggan=$id");
    }
}

function insertProformaUnpaid($conn) {

    $sql = "
        SELECT 
            id_pelanggan,
            nama_pelanggan,
            layanan,
            tagihan,
            pajak,
            addon
        FROM pelanggan
        WHERE status_pembayaran = 'UNPAID'
          AND ((layanan NOT LIKE 'Partner%' AND layanan NOT LIKE 'Free%') OR tagihan <> 0)
    ";

    $result = $conn->query($sql);
    if (!$result) return;

    $cekProforma = $conn->prepare("
        SELECT id 
        FROM proforma 
        WHERE id_pelanggan = ? 
          AND status = 'UNPAID'
        LIMIT 1
    ");

    $getAddonHarga = $conn->prepare("
        SELECT harga 
        FROM addons 
        WHERE nama = ?
        LIMIT 1
    ");

    $stmt = $conn->prepare("
        INSERT INTO proforma (
            idtrx,
            router,
            id_pelanggan,
            nama_pelanggan,
            layanan,
            tagihan,
            addon,
            pajak,
            biaya_instalasi,
            diskon,
            total_tagihan,
            tanggal_terbit,
            status,
            tanggal_bayar
        ) VALUES (
            ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'UNPAID', NULL
        )
    ");

    while ($row = $result->fetch_assoc()) {

        $idPelanggan = $row['id_pelanggan'];

        $cekProforma->bind_param("s", $idPelanggan);
        $cekProforma->execute();
        if ($cekProforma->get_result()->num_rows > 0) {
            continue;
        }

        $hargaAddon = 0.00;
        if (!empty($row['addon'])) {
            $getAddonHarga->bind_param("s", $row['addon']);
            $getAddonHarga->execute();
            $addonRes = $getAddonHarga->get_result();
            if ($addonRes->num_rows > 0) {
                $hargaAddon = (float) $addonRes->fetch_assoc()['harga'];
            }
        }

        $tagihanDasar   = (float)$row['tagihan'];
        $biayaInstalasi = 0.00; // nilai default awal
        $diskon         = 0.00; // nilai default awal
        $persenPajak    = ((float)$row['pajak']) / 100;

        $totalBelumPajak = $tagihanDasar + $biayaInstalasi + $hargaAddon - $diskon;
        
        $nominalPajak = $totalBelumPajak * $persenPajak;
        
        $totalTagihan = $totalBelumPajak + $nominalPajak;

        $res = $conn->query("
            SELECT MAX(CAST(SUBSTRING(idtrx, 5, 5) AS UNSIGNED)) AS maxIdtrx 
            FROM proforma
        ");
        $rowId = $res->fetch_assoc();
        $nextIdtrx = ($rowId['maxIdtrx'] === null) ? 1 : $rowId['maxIdtrx'] + 1;

        $idtrx = "PRO-" .
            str_pad($nextIdtrx, 5, '0', STR_PAD_LEFT) .
            "/$idPelanggan/" .
            date("dmY");

        $stmt->bind_param(
            "ssssdddddd",
            $idtrx,
            $idPelanggan,
            $row['nama_pelanggan'],
            $row['layanan'],
            $tagihanDasar,
            $hargaAddon,
            $nominalPajak,    // Kolom pajak sekarang berisi nominal uang
            $biayaInstalasi,
            $diskon,
            $totalTagihan     // Kolom total_tagihan terisi nilai final
        );

        $stmt->execute();

        // Lahir saat terbit (perbaikan alokasi kode unik opsi D,
        // 29 Nov 2026): kode unik dipesan sekarang, bukan menunggu
        // halaman bayar dibuka. Best-effort — kegagalan alokasi tidak
        // boleh menggagalkan penerbitan; kode masih bisa lahir
        // belakangan lewat jaring pengaman di halaman bayar.
        if ($stmt->affected_rows > 0) {
            $proformaBaruId = (int)$conn->insert_id;
            try {
                require_once(__DIR__ . '/../bayarQR/qris_match.php');
                $alokasiKode = qris_alokasi_kode_unik($conn, $proformaBaruId);
                if (!empty($alokasiKode['lahir']) && !empty($alokasiKode['kode'])) {
                    try {
                        qris_kode_birth_rematch($conn, $proformaBaruId, (int)$alokasiKode['kode']);
                    } catch (Throwable $e) {
                        error_log('C2 kode-birth hook gagal (proforma ' . $proformaBaruId . '): ' . $e->getMessage());
                    }
                }
            } catch (Throwable $e) {
                error_log('Alokasi kode unik gagal (proforma ' . $proformaBaruId . '): ' . $e->getMessage());
            }
        }
    }
}

function isolirMikrotik($conn) {

    $router = $conn->query("SELECT * FROM router LIMIT 1")->fetch_assoc();
    if (!$router) return;

    $API = new RouterosAPI();
    if (!$API->connect($router['host'], $router['user'], $router['password'])) {
        logError("Mikrotik connect failed");
        return;
    }

    $result = $conn->query("
        SELECT id_pelanggan 
        FROM pelanggan 
        WHERE status_pembayaran IN ('ISOLIR','SUSPEND','UNSUBSCRIBE')
    ");

    while ($row = $result->fetch_assoc()) {

        $secret = $API->comm("/ppp/secret/print", [
            "?name" => $row['id_pelanggan']
        ]);

        if (!$secret) continue;

        $API->comm("/ppp/secret/set", [
            ".id"     => $secret[0]['.id'],
            "profile" => "ISOLIR",
            "comment" => "ISOLIR"
        ]);

        $active = $API->comm("/ppp/active/print", [
            "?name" => $row['id_pelanggan']
        ]);

        foreach ($active as $a) {
            $API->comm("/ppp/active/remove", [
                ".id" => $a['.id']
            ]);
        }
    }

    $API->disconnect();
}

function sendNotifikasi($conn) {
    sendByStatus($conn, 'UNPAID', 'notif1', 'unpaid.txt');
    sendByStatus($conn, 'ISOLIR', 'notif2', 'isolir.txt');
    sendByStatus($conn, 'SUSPEND', 'notif3', 'suspend.txt');
}

function sendByStatus($conn, $status, $waFlag, $templateFile) {

    // 2 penerima (12 Des 2026): pelanggan terpilih bila flag utama ATAU
    // flag kedua belum terisi untuk status ini; tiap penerima dikirim
    // dan ditandai sendiri (wa / wa2) supaya kegagalan satu nomor
    // tidak menduplikat atau menghilangkan kiriman ke nomor lain.
    $stmt = $conn->prepare("
        SELECT id_pelanggan, nama_pelanggan, layanan, tagihan, no_hp, no_hp2, wa, wa2, jatuhTempo
        FROM pelanggan
        WHERE status_pembayaran=?
          AND ((wa IS NULL OR wa!=?) OR (no_hp2 IS NOT NULL AND no_hp2<>'' AND (wa2 IS NULL OR wa2!=?)))
          AND ((layanan NOT LIKE 'Partner%' AND layanan NOT LIKE 'Free%') OR tagihan <> 0)
    ");
    $stmt->bind_param("sss", $status, $waFlag, $waFlag);
    $stmt->execute();

    $result = $stmt->get_result();
    $curl   = initCurlImage();
    if ($curl === null) {
        // Audit42-B fail-closed: endpoint WA stub tidak terkonfigurasi,
        // tidak ada kirim WA dan flag penerima tidak ditandai.
        logError('WA fail-closed: endpoint stub tidak terkonfigurasi, notifikasi ' . $status . ' dilewati');
        return;
    }

    while ($row = $result->fetch_assoc()) {

        $message = buildMessage($templateFile, $row);

        foreach (kontak_daftar_wa($row) as $penerima) {
            $slotFlag = $penerima['slot'] === 2 ? ($row['wa2'] ?? null) : ($row['wa'] ?? null);
            if ($slotFlag === $waFlag) continue; // penerima ini sudah ternotifikasi

            $response = sendWhatsappImage(
                $curl,
                $penerima['target'],
                $message
            );

            if ($response !== false) {

                $res = json_decode($response, true);
                if (isset($res['results']['status'], $res['results']['message_id'])) {
                    saveReport(
                        $conn,
                        $penerima['target'],
                        $message,
                        $res['results']['status'],
                        $res['results']['message_id']
                    );
                    updateWaFlag($conn, $row['id_pelanggan'], $waFlag, $penerima['slot']);
                } else {
                    // Pengiriman gagal: catat penyebabnya di report agar tidak hilang;
                    // flag penerima ini tidak ditandai supaya dicoba lagi cron berikutnya.
                    $errWa = is_array($res)
                        ? (string)($res['message'] ?? $res['error'] ?? json_encode($res))
                        : substr((string)$response, 0, 500);
                    saveReport(
                        $conn,
                        $penerima['target'],
                        $message,
                        'FAILED: ' . substr(trim($errWa), 0, 492),
                        ''
                    );
                }
            }
        }
    }

    curl_close($curl);
}

function initCurlImage() {
    require_once(__DIR__ . '/../wa/wa_config.php');
    $endpoint = kontak_wa_endpoint();
    if ($endpoint === null) return null; // fail-closed, tanpa fallback live
    $curl = curl_init($endpoint);

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => array_merge(
            getWaHeaders(),
            ['Accept: application/json']
        )
    ]);

    return $curl;
}

function sendWhatsappImage($curl, $phone, $caption) {

    curl_setopt($curl, CURLOPT_POSTFIELDS, [
        'phone'        => $phone,
        'caption'      => $caption,
        'image_url'    => 'http://172.17.0.1:4660/img/logo/logo.png', // GANTI SESUAI KEBUTUHAN
        'view_once'    => 'false',
        'compress'     => 'false',
        'duration'     => '0', // 0 | 86400 | 604800 | 7776000
        'is_forwarded' => 'false',
    ]);

    $res = curl_exec($curl);
    if ($res === false) {
        logError(curl_error($curl));
        return false;
    }

    return $res;
}

function updateWaFlag($conn, $id, $flag, $slot = 1) {
    $kolom = $slot === 2 ? 'wa2' : 'wa';
    $stmt = $conn->prepare("UPDATE pelanggan SET $kolom=? WHERE id_pelanggan=?");
    $stmt->bind_param("ss", $flag, $id);
    $stmt->execute();
}

function saveReport($conn, $target, $message, $status, $messageId) {
    $stmt = $conn->prepare("
        INSERT INTO report(target, message, status, message_id, timestamp)
        VALUES (?, ?, ?, ?, NOW())
    ");
    $stmt->bind_param("ssss", $target, $message, $status, $messageId);
    $stmt->execute();
}

function sendEmailUnpaid($conn, $smtpConfig) {
    if (!$smtpConfig) {
        logError("SMTP ERROR: Konfigurasi SMTP tidak ditemukan di database. Proses kirim email Unpaid dibatalkan.");
        return;
    }

    $stmt = $conn->prepare("
        SELECT id_pelanggan, nama_pelanggan, layanan, tagihan, email, email2, email_flag, email_flag2, jatuhTempo
        FROM pelanggan
        WHERE status_pembayaran='UNPAID'
          AND ((layanan NOT LIKE 'Partner%' AND layanan NOT LIKE 'Free%') OR tagihan <> 0)
          AND (((email IS NOT NULL AND email<>'') AND (email_flag IS NULL OR email_flag!='unpaid_sent'))
               OR ((email2 IS NOT NULL AND email2<>'') AND (email_flag2 IS NULL OR email_flag2!='unpaid_sent')))
    ");
    $stmt->execute();

    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        sendEmail(
            $conn,
            $row,
            'unpaid.html',
            "Tagihan Internet Baru - {$row['id_pelanggan']}",
            'unpaid_sent',
            $smtpConfig
        );
    }
}

function sendEmailIsolir($conn, $smtpConfig) {
    if (!$smtpConfig) {
        logError("SMTP ERROR: Konfigurasi SMTP tidak ditemukan di database. Proses kirim email Isolir dibatalkan.");
        return;
    }

    $stmt = $conn->prepare("
        SELECT id_pelanggan, nama_pelanggan, layanan, tagihan, email, email2, email_flag, email_flag2, jatuhTempo
        FROM pelanggan
        WHERE status_pembayaran='ISOLIR'
          AND ((layanan NOT LIKE 'Partner%' AND layanan NOT LIKE 'Free%') OR tagihan <> 0)
          AND (((email IS NOT NULL AND email<>'') AND (email_flag IS NULL OR email_flag!='isolir_sent'))
               OR ((email2 IS NOT NULL AND email2<>'') AND (email_flag2 IS NULL OR email_flag2!='isolir_sent')))
    ");
    $stmt->execute();

    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        sendEmail(
            $conn,
            $row,
            'isolir.html',
            "Koneksi Internet Terhenti - {$row['id_pelanggan']}",
            'isolir_sent',
            $smtpConfig
        );
    }
}

function sendEmailSuspend($conn, $smtpConfig) {
    if (!$smtpConfig) {
        logError("SMTP ERROR: Konfigurasi SMTP tidak ditemukan di database. Proses kirim email Suspend dibatalkan.");
        return;
    }

    $stmt = $conn->prepare("
        SELECT id_pelanggan, nama_pelanggan, layanan, tagihan, email, email2, email_flag, email_flag2, jatuhTempo
        FROM pelanggan
        WHERE status_pembayaran='SUSPEND'
          AND ((layanan NOT LIKE 'Partner%' AND layanan NOT LIKE 'Free%') OR tagihan <> 0)
          AND (((email IS NOT NULL AND email<>'') AND (email_flag IS NULL OR email_flag!='suspend_sent'))
               OR ((email2 IS NOT NULL AND email2<>'') AND (email_flag2 IS NULL OR email_flag2!='suspend_sent')))
    ");
    $stmt->execute();

    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        sendEmail(
            $conn,
            $row,
            'suspend.html',
            "Layanan Internet di-SUSPEND - {$row['id_pelanggan']}",
            'suspend_sent',
            $smtpConfig
        );
    }
}

// Pemetaan balasan SMTP ke status laporan:
// success = server menerima pesan (2xx setelah DATA)
// delay   = kegagalan sementara (4xx) / tidak ada konfirmasi — cron berikutnya coba lagi
// bounce  = penolakan permanen (5xx)
function emailDeliveryStatus($rcptReply, $finalReply) {
    foreach ([$rcptReply, $finalReply] as $r) {
        if (preg_match('/^5\d\d/m', (string)$r)) return 'bounce';
    }
    if (preg_match('/^2\d\d/m', (string)$finalReply)) return 'success';
    return 'delay';
}

function sendEmail($conn, $row, $template, $subject, $flag, $smtpConfig) {
    
    $smtpHost  = $smtpConfig['smtp_host'];
    $smtpPort  = (int)$smtpConfig['smtp_port'];
    $smtpUser  = $smtpConfig['smtp_user'];
    $smtpPass  = $smtpConfig['smtp_pass'];
    $fromName  = $smtpConfig['from_name'];
    $replyTo   = $smtpConfig['reply_to'];
    
    $fromEmail = $smtpUser;
    $toName    = $row['nama_pelanggan'];

    // 2 penerima: kirim per alamat, flag email_flag/email_flag2 sendiri-sendiri.
    foreach (kontak_daftar_email($row) as $penerima) {
        $slotFlag = $penerima['slot'] === 2 ? ($row['email_flag2'] ?? null) : ($row['email_flag'] ?? null);
        if ($slotFlag === $flag) continue;
        sendEmailKeSatu($conn, $row, $penerima['target'], $penerima['slot'], $template, $subject, $flag, $smtpConfig);
    }
}

function sendEmailKeSatu($conn, $row, $toEmail, $slot, $template, $subject, $flag, $smtpConfig) {
    $smtpHost  = $smtpConfig['smtp_host'];
    $smtpPort  = (int)$smtpConfig['smtp_port'];
    $smtpUser  = $smtpConfig['smtp_user'];
    $smtpPass  = $smtpConfig['smtp_pass'];
    $fromName  = $smtpConfig['from_name'];
    $replyTo   = $smtpConfig['reply_to'];
    $fromEmail = $smtpUser;
    $toName    = $row['nama_pelanggan'];

    $htmlBody = buildMessage($template, $row);
    $boundary = md5(time());

    $headers  = "From: {$fromName} <{$fromEmail}>\r\n";
    $headers .= "Reply-To: {$replyTo}\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";

    $message  = "--{$boundary}\r\n";
    $message .= "Content-Type: text/plain; charset=UTF-8\r\n\r\n";
    $message .= strip_tags($htmlBody) . "\r\n\r\n";
    $message .= "--{$boundary}\r\n";
    $message .= "Content-Type: text/html; charset=UTF-8\r\n\r\n";
    $message .= $htmlBody . "\r\n\r\n";
    $message .= "--{$boundary}--";

    $fp = fsockopen($smtpHost, $smtpPort, $errno, $errstr, 30);
    if (!$fp) {
        logError("SMTP CONNECT ERROR: $errstr ($errno)");
        saveEmailReport($conn, $toEmail, $subject, 'delay');
        return;
    }

    smtpRead($fp);
    smtpWrite($fp, "EHLO netterhome.net");
    if (($smtpConfig['tls'] ?? true) !== false) {
        smtpWrite($fp, "STARTTLS");
        stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        smtpWrite($fp, "EHLO netterhome.net");
    }
    smtpWrite($fp, "AUTH LOGIN");
    smtpWrite($fp, base64_encode($smtpUser));
    smtpWrite($fp, base64_encode($smtpPass));

    smtpWrite($fp, "MAIL FROM:<$fromEmail>");
    $rcptReply = smtpWrite($fp, "RCPT TO:<$toEmail>");
    smtpWrite($fp, "DATA");

    $finalReply = smtpWrite($fp, "Subject: {$subject}\r\n{$headers}\r\n{$message}\r\n.");
    smtpWrite($fp, "QUIT");

    fclose($fp);

    $status = emailDeliveryStatus($rcptReply, $finalReply);
    saveEmailReport($conn, $toEmail, $subject, $status);
    // Flag hanya ditandai bila success/bounce; delay dibiarkan agar dicoba lagi cron berikutnya
    if ($status !== 'delay') {
        updateEmailFlag($conn, $row['id_pelanggan'], $flag, $slot);
    }
}

function smtpWrite($fp, $cmd) {
    fwrite($fp, $cmd . "\r\n");
    return smtpRead($fp);
}

function smtpRead($fp) {
    $data = '';
    while ($str = fgets($fp, 515)) {
        $data .= $str;
        if (substr($str, 3, 1) == ' ') break;
    }
    return $data;
}

function updateEmailFlag($conn, $id, $flag, $slot = 1) {
    $kolom = $slot === 2 ? 'email_flag2' : 'email_flag';
    $stmt = $conn->prepare("
        UPDATE pelanggan
        SET $kolom=?
        WHERE id_pelanggan=?
    ");
    $stmt->bind_param("ss", $flag, $id);
    $stmt->execute();
}

function saveEmailReport($conn, $email, $subject, $status) {
    $stmt = $conn->prepare("
        INSERT INTO email_report (email, subject, status, sent_at)
        VALUES (?, ?, ?, NOW())
    ");
    $stmt->bind_param("sss", $email, $subject, $status);
    $stmt->execute();
}

function buildMessage($file, $data) {

    $path = __DIR__ . '/templates/' . $file;

    if (!file_exists($path)) {
        logError("TEMPLATE NOT FOUND: $path");
        return '';
    }

    $tpl = file_get_contents($path);

    $today      = new DateTime();
    $jatuhTempo = new DateTime($data['jatuhTempo']);
    $sisaHari   = $today > $jatuhTempo ? 0 : $today->diff($jatuhTempo)->days;

    return str_replace(
        ['{NAMA}', '{ID}', '{LAYANAN}', '{TAGIHAN}', '{JATUH_TEMPO}', '{SISA_HARI}'],
        [
            $data['nama_pelanggan'],
            $data['id_pelanggan'],
            $data['layanan'],
            number_format($data['tagihan'], 0, ',', '.'),
            $jatuhTempo->format('d-m-Y'),
            $sisaHari
        ],
        $tpl
    );
}

function logError($msg) {
    error_log("[" . date('Y-m-d H:i:s') . "] " . $msg . PHP_EOL, 3, __DIR__ . "/../../logs/cron-error.log");
}
