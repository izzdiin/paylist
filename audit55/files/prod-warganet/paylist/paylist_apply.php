<?php
// Pelunasan otomatis Paylist untuk warganet (Fase B).
//
// Meniru cabang TAGIHAN pada payment/status-handler.php (mesin pelunasan
// notifikasi Midtrans), dengan penyesuaian yang disengaja:
//  - Pemicunya baris paylist_log yang 'matched', bukan notifikasi Midtrans.
//  - Baris payment yang dilunasi adalah baris yang ditunjuk matcher
//    (berdasarkan nominal tagihan + fee 0,7% + kode unik), dan metode
//    dicatat sebagai 'qris' dengan tipe_payment pemasukan 'qris'.
//  - Penulisan DB (klaim payment + pelanggan + pemasukan + penanda log)
//    dibungkus SATU transaksi; status-handler asli tidak memakainya.
//  - Efek luar (WhatsApp + MikroTik) tetap sesudah commit, best-effort.
//
// Gerbang rollout: selama PAYLIST_APPLY_TEST_ONLY true, hanya pelanggan
// dalam PAYLIST_APPLY_TEST_CUSTOMERS yang dilunasi. Aktivasi umum =
// ubah konstanta itu menjadi false.

define('PAYLIST_APPLY_TEST_ONLY', false);
define('PAYLIST_APPLY_TEST_CUSTOMERS', array(999999997));

function paylist_apply_payment(mysqli $db, $logId) {
    $out = array('applied' => false, 'note' => '');

    $stmt = $db->prepare("SELECT amount, matched_id_payment, matched_id_pelanggan, match_status, applied_at FROM paylist_log WHERE id = ?");
    $stmt->bind_param('i', $logId);
    $stmt->execute();
    $log = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$log) { $out['note'] = 'log tidak ditemukan'; return $out; }
    if ($log['match_status'] !== 'matched' || empty($log['matched_id_payment'])) {
        $out['note'] = 'bukan matched tunggal'; return $out;
    }
    if (!empty($log['applied_at'])) { $out['note'] = 'sudah pernah diterapkan'; return $out; }

    $payId = (int)$log['matched_id_payment'];
    $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, kode_unik, nama_mitra, status FROM payment WHERE id = ?");
    $stmt->bind_param('i', $payId);
    $stmt->execute();
    $pay = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pay) { $out['note'] = 'baris payment tidak ditemukan'; return $out; }
    // Audit54/Audit55: hanya UNPAID/PENDING/EXPIRED berkode unik yang
    // boleh dilunasi (EXPIRED berkode: VA kedaluwarsa, uang QRIS sah);
    // ikatan pelanggan + nominal harapan divalidasi dari baris tersimpan
    // (dan diulang di bawah kunci baris di dalam transaksi).
    if (!in_array($pay['status'], array('UNPAID', 'PENDING', 'EXPIRED'), true)) {
        $out['note'] = 'dilewati: payment sudah ' . $pay['status']; return $out;
    }
    if ((string)$log['matched_id_pelanggan'] !== (string)$pay['id_pelanggan']) {
        $out['note'] = 'ikatan pelanggan berubah sesudah match'; return $out;
    }
    if ($pay['kode_unik'] === null) { $out['note'] = 'payment tanpa kode unik'; return $out; }
    $baseInt = (int)ceil((float)$pay['tagihan']);
    $expectedNominal = $baseInt + (int)ceil($baseInt * 0.007) + (int)$pay['kode_unik'];
    if ($log['amount'] !== null && (int)$log['amount'] !== $expectedNominal) {
        $out['note'] = 'nominal log tidak cocok nominal harapan tersimpan'; return $out;
    }
    $idPelanggan = $pay['id_pelanggan'];

    // G0: gerbang uji (satu-satunya gerbang yang dilepas saat aktivasi)
    if (PAYLIST_APPLY_TEST_ONLY && !in_array($idPelanggan, PAYLIST_APPLY_TEST_CUSTOMERS)) {
        $out['note'] = 'gerbang uji: pelanggan di luar daftar tes';
        return $out;
    }
    if ($pay['layanan'] === 'TopUp-Saldo') {
        return paylist_apply_topup($db, $logId, $pay, $log['amount']);
    }

    $idtrx = $pay['idtrx'];
    $namaPelanggan = $pay['nama_pelanggan'];
    $layanan = $pay['layanan'];
    $tagihan = $pay['tagihan'];
    $namaMitra = $pay['nama_mitra'];
    $tanggalBayar = date('Y-m-d H:i:s');

    // Nilai turunan (sama seperti status-handler): poin dari status
    // sebelumnya, masa aktif dari tabel pppoe menurut layanan.
    $stmt = $db->prepare("SELECT status_pembayaran, no_hp, router FROM pelanggan WHERE id_pelanggan = ?");
    $stmt->bind_param('s', $idPelanggan);
    $stmt->execute();
    $pel = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$pel) { $out['note'] = 'pelanggan tidak ditemukan'; return $out; }

    $poin = 0;
    $stmt = $db->prepare("SELECT poin FROM poin_status WHERE status_pembayaran = ?");
    $stmt->bind_param('s', $pel['status_pembayaran']);
    $stmt->execute();
    $pr = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($pr) $poin = (int)$pr['poin'];

    $masaPppoe = 30;
    $stmt = $db->prepare("SELECT masa_aktif FROM pppoe WHERE name = ?");
    $stmt->bind_param('s', $layanan);
    $stmt->execute();
    $mr = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($mr) $masaPppoe = (int)$mr['masa_aktif'];

    // ---- Transaksi DB tunggal ----
    $db->begin_transaction();
    try {
        // Audit54: baca ulang ikatan penuh di bawah kunci baris; kredit
        // memakai nilai terkunci, bukan baca pra-transaksi.
        $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, kode_unik, nama_mitra, status FROM payment WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $payId);
        $stmt->execute();
        $payLocked = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payLocked) { throw new Exception('baris payment hilang di bawah kunci'); }
        if (!in_array($payLocked['status'], array('UNPAID', 'PENDING', 'EXPIRED'), true)) {
            throw new Exception('baris payment sudah ' . $payLocked['status']);
        }
        if ((string)$payLocked['id_pelanggan'] !== (string)$idPelanggan
            || (string)$payLocked['layanan'] !== (string)$layanan
            || (string)$log['matched_id_pelanggan'] !== (string)$payLocked['id_pelanggan']) {
            throw new Exception('ikatan payment berubah di bawah kunci');
        }
        if ($payLocked['kode_unik'] === null) { throw new Exception('kode unik hilang di bawah kunci'); }
        $baseLocked = (int)ceil((float)$payLocked['tagihan']);
        $expectedLocked = $baseLocked + (int)ceil($baseLocked * 0.007) + (int)$payLocked['kode_unik'];
        if ($log['amount'] !== null && (int)$log['amount'] !== $expectedLocked) {
            throw new Exception('nominal tidak cocok baris terkunci');
        }
        $idtrx = $payLocked['idtrx'];
        $namaPelanggan = $payLocked['nama_pelanggan'];
        $tagihan = $payLocked['tagihan'];
        $namaMitra = $payLocked['nama_mitra'];

        // G4: cegah pemasukan ganda untuk idtrx yang sama
        $stmt = $db->prepare("SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?");
        $stmt->bind_param('s', $idtrx);
        $stmt->execute();
        $n = (int)$stmt->get_result()->fetch_assoc()['n'];
        $stmt->close();
        if ($n > 0) { throw new Exception('pemasukan untuk idtrx ini sudah ada'); }

        // G3 + klaim atomik Audit54/Audit55: hanya transisi
        // UNPAID/PENDING/EXPIRED berkode -> PAID
        $metode = 'qris';
        $stmt = $db->prepare("UPDATE payment SET status = 'PAID', metode = ? WHERE id = ? AND status IN ('UNPAID','PENDING','EXPIRED')");
        $stmt->bind_param('si', $metode, $payId);
        $stmt->execute();
        $claimed = $stmt->affected_rows;
        $stmt->close();
        if ($claimed !== 1) { throw new Exception('baris payment sudah diproses pihak lain'); }

        $stmt = $db->prepare("UPDATE pelanggan SET status_pembayaran = 'PAID', masa_aktif = masa_aktif + ?, poin = poin + ? WHERE id_pelanggan = ?");
        $stmt->bind_param('iis', $masaPppoe, $poin, $idPelanggan);
        $stmt->execute();
        $stmt->close();

        $tipe = 'qris';
        $stmt = $db->prepare("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('sssssss', $idtrx, $idPelanggan, $namaPelanggan, $layanan, $tagihan, $tanggalBayar, $tipe);
        $stmt->execute();
        $stmt->close();

        // Bonus mitra (sama seperti status-handler): hanya bila transaksi
        // ini diarahkan mitra yang terdaftar di saldo_mitra.
        if ($namaMitra !== null && $namaMitra !== '') {
            $stmt = $db->prepare("SELECT saldo_tambahan FROM saldo_mitra WHERE nama_mitra = ?");
            $stmt->bind_param('s', $namaMitra);
            $stmt->execute();
            $sr = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($sr && $sr['saldo_tambahan'] !== null) {
                $tambahan = (int)$sr['saldo_tambahan'];
                $stmt = $db->prepare("SELECT saldo FROM mitra WHERE nama_mitra = ?");
                $stmt->bind_param('s', $namaMitra);
                $stmt->execute();
                $mrow = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($mrow) {
                    $before = (int)$mrow['saldo'];
                    $stmt = $db->prepare("UPDATE mitra SET saldo = saldo + ? WHERE nama_mitra = ?");
                    $stmt->bind_param('is', $tambahan, $namaMitra);
                    $stmt->execute();
                    $stmt->close();
                    $noteBonus = 'Bonus saldo';
                    $after = $before + $tambahan;
                    $stmt = $db->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->bind_param('siisss', $namaMitra, $before, $after, $tambahan, $tanggalBayar, $noteBonus);
                    $stmt->execute();
                    $stmt->close();
                }
            }
        }

        $note = 'lunas via Paylist (payment ' . $payId . ', idtrx ' . $idtrx . ')';
        $stmt = $db->prepare("UPDATE paylist_log SET applied_at = NOW(), apply_note = ? WHERE id = ?");
        $stmt->bind_param('si', $note, $logId);
        $stmt->execute();
        $stmt->close();

        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        $out['note'] = 'gagal: ' . $e->getMessage();
        return $out;
    }

    // ---- Efek luar (best-effort, sesudah commit; meniru status-handler) ----
    // WhatsApp konfirmasi ke pelanggan + catat ke tabel report.
    try {
        $stmt = $db->prepare("SELECT masa_aktif FROM pelanggan WHERE id_pelanggan = ?");
        $stmt->bind_param('s', $idPelanggan);
        $stmt->execute();
        $mr2 = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $masaKini = $mr2 ? $mr2['masa_aktif'] : '';
        $message = "*Pelanggan Yth*,\n\nPembayaran tagihanmu sudah kami terima, berikut detail layanan kamu saat ini:\r\n\r\n*ID Pelanggan: $idPelanggan*\r\n*Nama Pelanggan: $namaPelanggan*\r\n*Layanan: $layanan*\r\n*Masa Aktif: $masaKini hari*\r\n\r\nTerimakasih atas kepercayaannya untuk tetap menggunakan layanan internet kami.\r\n\r\nSalam.\r\n\r\n_Pesan ini otomatis dikirimkan melalui sistem, tidak perlu dibalas._";
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://wawarga.netter.my.id/send/message',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
            CURLOPT_POSTFIELDS => json_encode(array('phone' => $pel['no_hp'], 'message' => $message)),
        ));
        $response = curl_exec($curl);
        $curlErr = curl_error($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $res = json_decode($response, true);
        if ($res && isset($res['code']) && $res['code'] === 'SUCCESS') {
            $stmt = $db->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param('sssss', $res['results']['message_id'], $pel['no_hp'], $message, $res['results']['status'], $tanggalBayar);
            $stmt->execute();
            $stmt->close();
        } else {
            // Kegagalan WA WAJIB tercatat (perbaikan 2026-11-11): sebelumnya
            // respons non-SUCCESS lenyap tanpa jejak, seperti kasus Cecep
            // Sumarna 89051 yang gagal di gateway (LID tidak ditemukan).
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
            try {
                $stmtF = $db->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES ('', ?, ?, ?, ?)");
                $stmtF->bind_param('ssss', $pel['no_hp'], $message, $statusGagal, $tanggalBayar);
                $stmtF->execute();
                $stmtF->close();
            } catch (Exception $eF) { /* pencatatan gagal tidak boleh mengganggu */ }
            error_log('Paylist WA gagal ke ' . $pel['no_hp'] . ': ' . $statusGagal);
        }
    } catch (Exception $e) {
        // WA gagal tidak menggagalkan pelunasan, tetapi tetap dicatat.
        try {
            $statusExc = 'FAILED: ' . substr(preg_replace('/\s+/', ' ', trim($e->getMessage())), 0, 900);
            $stmtE = $db->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES ('', ?, ?, ?, ?)");
            $stmtE->bind_param('ssss', $pel['no_hp'], $message, $statusExc, $tanggalBayar);
            $stmtE->execute();
            $stmtE->close();
        } catch (Exception $e2) { /* pencatatan gagal tidak boleh mengganggu */ }
        error_log('Paylist WA exception: ' . $e->getMessage());
    }

    // MikroTik: kembalikan profil PPP secret + putus sesi aktif (bila ada).
    try {
        $stmt = $db->prepare("SELECT host, user, password FROM router WHERE router = ?");
        $stmt->bind_param('s', $pel['router']);
        $stmt->execute();
        $rtr = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($rtr) {
            require_once(__DIR__ . '/../payment/routeros_api.class.php');
            $API = new RouterosAPI();
            if ($API->connect($rtr['host'], $rtr['user'], $rtr['password'])) {
                $API->write('/ppp/secret/print', false);
                $API->write('?name=' . $idPelanggan);
                $secrets = $API->read();
                if (count($secrets) > 0) {
                    $sid = $secrets[0]['.id'];
                    $API->write('/ppp/secret/set', false);
                    $API->write('=.id=' . $sid, false);
                    $API->write('=comment=' . $namaPelanggan);
                    $API->read();
                    $API->write('/ppp/secret/set', false);
                    $API->write('=.id=' . $sid, false);
                    $API->write('=profile=' . $layanan);
                    $API->read();
                }
                $active = $API->comm('/ppp/active/print', array('?name' => $idPelanggan));
                if (!empty($active)) {
                    foreach ($active as $a) {
                        $API->comm('/ppp/active/remove', array('numbers' => $a['.id']));
                    }
                }
                $API->disconnect();
            }
        }
    } catch (Exception $e) { /* MikroTik gagal tidak menggagalkan pelunasan */ }

    $out['applied'] = true;
    $out['note'] = $note;
    return $out;
}

// Cabang top-up saldo mitra: meniru cabang TopUp-Saldo pada
// payment/status-handler.php (klaim baris payment, kredit saldo mitra,
// saldo_history, pemasukan_hotspot). Tanpa WhatsApp dan tanpa MikroTik,
// sama seperti aslinya. Penulisan DB dibungkus satu transaksi.
function paylist_apply_topup(mysqli $db, $logId, $pay, $logAmount = null) {
    $out = array('applied' => false, 'note' => '');
    $payId = (int)$pay['id'];
    $idtrx = $pay['idtrx'];
    $noHp = $pay['id_pelanggan']; // pada baris top-up, id_pelanggan = no_hp mitra
    $namaPelanggan = $pay['nama_pelanggan'];
    $tagihan = (int)$pay['tagihan'];
    $tanggalBayar = date('Y-m-d H:i:s');

    $db->begin_transaction();
    try {
        // Audit54: kunci + baca ulang ikatan/nominal top-up.
        $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, kode_unik, status FROM payment WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $payId);
        $stmt->execute();
        $payLocked = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payLocked) { throw new Exception('baris payment hilang di bawah kunci'); }
        if (!in_array($payLocked['status'], array('UNPAID', 'PENDING', 'EXPIRED'), true)) {
            throw new Exception('baris payment sudah ' . $payLocked['status']);
        }
        if ((string)$payLocked['id_pelanggan'] !== (string)$noHp
            || (string)$payLocked['layanan'] !== 'TopUp-Saldo') {
            throw new Exception('ikatan topup berubah di bawah kunci');
        }
        if ($payLocked['kode_unik'] === null) { throw new Exception('kode unik hilang di bawah kunci'); }
        $baseLocked = (int)ceil((float)$payLocked['tagihan']);
        $expectedLocked = $baseLocked + (int)ceil($baseLocked * 0.007) + (int)$payLocked['kode_unik'];
        if ($logAmount !== null && (int)$logAmount !== $expectedLocked) {
            throw new Exception('nominal tidak cocok baris terkunci');
        }
        $idtrx = $payLocked['idtrx'];
        $namaPelanggan = $payLocked['nama_pelanggan'];
        $tagihan = (int)$payLocked['tagihan'];
        $stmt = $db->prepare("SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?");
        $stmt->bind_param('s', $idtrx);
        $stmt->execute();
        $nHot = (int)$stmt->get_result()->fetch_assoc()['n'];
        $stmt->close();
        if ($nHot > 0) { throw new Exception('pemasukan_hotspot untuk idtrx ini sudah ada'); }
        $metode = 'qris';
        $stmt = $db->prepare("UPDATE payment SET status = 'PAID', metode = ? WHERE id = ? AND status IN ('UNPAID','PENDING','EXPIRED')");
        $stmt->bind_param('si', $metode, $payId);
        $stmt->execute();
        $claimed = $stmt->affected_rows;
        $stmt->close();
        if ($claimed !== 1) { throw new Exception('baris payment sudah diproses pihak lain'); }

        $stmt = $db->prepare("SELECT id_mitra, nama_mitra, saldo FROM mitra WHERE no_hp = ? FOR UPDATE");
        $stmt->bind_param('s', $noHp);
        $stmt->execute();
        $mitra = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$mitra) { throw new Exception('mitra tidak ditemukan'); }

        $before = (int)$mitra['saldo'];
        $stmt = $db->prepare("UPDATE mitra SET saldo = saldo + ? WHERE no_hp = ?");
        $stmt->bind_param('is', $tagihan, $noHp);
        $stmt->execute();
        $stmt->close();
        $after = $before + $tagihan;

        $noteHist = 'Topup saldo';
        $stmt = $db->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('siisss', $namaPelanggan, $before, $after, $tagihan, $tanggalBayar, $noteHist);
        $stmt->execute();
        $stmt->close();

        $tipe = 'qris';
        $stmt = $db->prepare("INSERT INTO pemasukan_hotspot (idtrx, id_mitra, nama_mitra, nominal, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('sissss', $idtrx, $mitra['id_mitra'], $mitra['nama_mitra'], $tagihan, $tanggalBayar, $tipe);
        $stmt->execute();
        $stmt->close();

        $note = 'topup via Paylist (payment ' . $payId . ', idtrx ' . $idtrx . ')';
        $stmt = $db->prepare("UPDATE paylist_log SET applied_at = NOW(), apply_note = ? WHERE id = ?");
        $stmt->bind_param('si', $note, $logId);
        $stmt->execute();
        $stmt->close();

        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        $out['note'] = 'gagal: ' . $e->getMessage();
        return $out;
    }

    $out['applied'] = true;
    $out['note'] = $note;
    return $out;
}
