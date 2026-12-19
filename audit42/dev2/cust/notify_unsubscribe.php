<?php
// Notifikasi UNSUBSCRIBE: kirim WA + email ucapan terima kasih ke pelanggan.
// Dipanggil dari update_pelanggan.php saat status berubah menjadi UNSUBSCRIBE.

function tanggalIndo($dateStr) {
    $bulan = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    $ts = strtotime($dateStr);
    if ($ts === false) return $dateStr;
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

function notifUnsubscribe($conn, $idPelanggan) {
    require_once(__DIR__ . '/../functions/kontak.php');
    $stmt = $conn->prepare("SELECT nama_pelanggan, layanan, email, email2, no_hp, no_hp2, tanggal_pemasangan FROM pelanggan WHERE id_pelanggan = ?");
    $stmt->bind_param("i", $idPelanggan);
    $stmt->execute();
    $p = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$p) return;

    $tplDir = __DIR__ . '/../cron/templates/';
    $ganti = [
        '{NAMA}'      => $p['nama_pelanggan'],
        '{ID}'        => $idPelanggan,
        '{LAYANAN}'   => $p['layanan'],
        '{TGL_MULAI}' => tanggalIndo($p['tanggal_pemasangan']),
        '{TGL_AKHIR}' => tanggalIndo(date('Y-m-d')),
    ];

    // --- WhatsApp (2 penerima) ---
    if (file_exists($tplDir . 'unsubscribe.txt')) {
        $pesan = str_replace(array_keys($ganti), array_values($ganti), file_get_contents($tplDir . 'unsubscribe.txt'));
        require_once(__DIR__ . '/../wa/wa_config.php');
        $waEndpoint = kontak_wa_endpoint();
        foreach (kontak_daftar_wa($p) as $penerima) {
        if ($waEndpoint === null) {
            // Audit42-B fail-closed: tanpa stub terisolasi tidak ada
            // kirim WA; catat FAILED agar tidak hilang tanpa jejak.
            $stmtR = $conn->prepare("INSERT INTO report(target, message, status, message_id, timestamp) VALUES (?, ?, ?, ?, NOW())");
            $waStatus = 'FAILED: endpoint WA stub tidak terkonfigurasi (fail-closed staging)';
            $waMsgId = '';
            $stmtR->bind_param("ssss", $penerima['target'], $pesan, $waStatus, $waMsgId);
            $stmtR->execute();
            $stmtR->close();
            continue;
        }
        $curl = curl_init($waEndpoint);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => getWaHeaders(),
            CURLOPT_POSTFIELDS     => [
                'phone'        => $penerima['target'],
                'caption'      => $pesan,
                'image_url'    => 'http://172.17.0.1:4660/img/logo/logo.png',
                'view_once'    => 'false',
                'compress'     => 'false',
                'duration'     => '0',
                'is_forwarded' => 'false',
            ],
        ]);
        $response = curl_exec($curl);
        curl_close($curl);
        $resWa = json_decode($response, true);
        if (isset($resWa['results']['status'], $resWa['results']['message_id'])) {
            $waStatus = $resWa['results']['status'];
            $waMsgId  = $resWa['results']['message_id'];
        } else {
            // Gagal: catat penyebabnya di report agar tidak hilang tanpa jejak
            $errWa = is_array($resWa)
                ? (string)($resWa['message'] ?? $resWa['error'] ?? json_encode($resWa))
                : substr((string)$response, 0, 500);
            $waStatus = 'FAILED: ' . substr(trim($errWa), 0, 492);
            $waMsgId  = '';
        }
        $stmtR = $conn->prepare("INSERT INTO report(target, message, status, message_id, timestamp) VALUES (?, ?, ?, ?, NOW())");
        $stmtR->bind_param("ssss", $penerima['target'], $pesan, $waStatus, $waMsgId);
        $stmtR->execute();
        $stmtR->close();
        }
    }

    // --- Email (2 penerima) ---
    if (file_exists($tplDir . 'unsubscribe.html')) {
        require_once(__DIR__ . '/../finance/send_email.php');
        $html = str_replace(array_keys($ganti), array_values($ganti), file_get_contents($tplDir . 'unsubscribe.html'));
        $subject = "Terima Kasih Telah Berlangganan - $idPelanggan";
        // Catatan: sendEmailZoho sudah mencatat status asli dari server ke email_report.
        foreach (kontak_daftar_email($p) as $penerima) {
            @sendEmailZoho($conn, $penerima['target'], $p['nama_pelanggan'], $subject, $html);
        }
    }
}
