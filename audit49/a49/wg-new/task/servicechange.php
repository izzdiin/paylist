<?php
// Audit49 (staging): alihan Audit48 produksi. Gateway internal wawarga,
// commit transaksi DULU, kirim WA sesudahnya; kegagalan/timeout/respons
// malformed gateway tidak membatalkan perubahan layanan tercommit dan
// tidak melempar exception. Wajib sesi admin (pola task/index.php).
session_start();
require_once('../db_config.php');

if (!isset($_SESSION['username'])) {
    header("Location: /login.php");
    exit;
}

function a49_wa_gateway_url() {
    $env = getenv('A49_WA_GATEWAY_URL');
    if (is_string($env) && preg_match('#^http://127\.0\.0\.1:\d+/send/message$#', $env)) {
        return $env; // stub loopback harness saja
    }
    return 'https://wawarga.netter.my.id/send/message';
}

if (isset($_GET['id']) && isset($_GET['id_pelanggan']) && isset($_GET['layanan'])) {
    $id = (int)$_GET['id'];
    $id_pelanggan = (int)$_GET['id_pelanggan'];
    $layananNew = $_GET['layanan'];

    try {
        $stmt = $conn->prepare("SELECT comment FROM pppoe WHERE name = ?");
        $stmt->bind_param("s", $layananNew);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows === 0) {
            echo "Layanan tidak ditemukan.";
            exit;
        }
        $comment = $result->fetch_assoc()['comment'];

        // Idempotensi retry: task yang sudah Approved tidak diproses ulang.
        $stmt = $conn->prepare("SELECT note FROM task WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $rowTask = $stmt->get_result()->fetch_assoc();
        if (!$rowTask) {
            echo "Task tidak ditemukan.";
            exit;
        }
        if ($rowTask['note'] === 'Approved') {
            header("Location: index.php?success=1");
            exit;
        }

        $stmt = $conn->prepare("SELECT nama_pelanggan, no_hp FROM pelanggan WHERE id_pelanggan = ?");
        $stmt->bind_param("i", $id_pelanggan);
        $stmt->execute();
        $rowPelanggan = $stmt->get_result()->fetch_assoc();
        if (!$rowPelanggan) {
            throw new Exception("Pelanggan tidak ditemukan.");
        }
        $nama_pelanggan = $rowPelanggan['nama_pelanggan'];
        $no_hp = $rowPelanggan['no_hp'];

        $conn->begin_transaction();
        $stmt = $conn->prepare("UPDATE pelanggan SET layanan = ?, tagihan = ? WHERE id_pelanggan = ?");
        $stmt->bind_param("ssi", $layananNew, $comment, $id_pelanggan);
        $stmt->execute();

        $currentMonth = date('Y-m');
        $stmt = $conn->prepare("UPDATE proforma SET layanan = ?, tagihan = ? WHERE id_pelanggan = ? AND DATE_FORMAT(tanggal_terbit, '%Y-%m') = ?");
        $stmt->bind_param("ssis", $layananNew, $comment, $id_pelanggan, $currentMonth);
        $stmt->execute();

        $stmt = $conn->prepare("UPDATE task SET note = 'Approved' WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $conn->commit();
    } catch (Exception $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        echo "Error: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
        exit;
    }

    // Sesudah commit: notifikasi best-effort, kegagalan hanya dicatat.
    $message = "Halo $nama_pelanggan,\n\nPermintaan perubahan layanan kamu sudah berhasil kami proses ya.\n\nSalam,\n\nWARGANET";
    $status = 'FAILED';
    $messageId = '';
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => a49_wa_gateway_url(),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
        CURLOPT_POSTFIELDS => json_encode(array('phone' => $no_hp, 'message' => $message)),
    ));
    $response = curl_exec($curl);
    $curlErr = curl_error($curl);
    $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $res = is_string($response) ? json_decode($response, true) : null;
    if ($curlErr === '' && $httpCode === 200 && is_array($res) && ($res['code'] ?? '') === 'SUCCESS') {
        $status = (string)($res['results']['status'] ?? 'SUCCESS');
        $messageId = (string)($res['results']['message_id'] ?? '');
    } elseif ($curlErr !== '') {
        $status = 'FAILED: curl';
    } elseif (!is_array($res)) {
        $status = 'FAILED: malformed';
    } else {
        $status = 'FAILED: http ' . $httpCode;
    }
    $stmt = $conn->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES (?, ?, ?, ?, NOW())");
    if ($stmt) {
        $stmt->bind_param("ssss", $messageId, $no_hp, $message, $status);
        $stmt->execute();
    }

    header("Location: index.php?success=1");
    exit;
}

echo "Invalid parameters.";
