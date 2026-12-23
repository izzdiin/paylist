<?php
// Audit57: kunci Tripay TIDAK lagi dibaca/diteruskan sebagai argumen
// konstruktor di berkas ini (argumen muncul di stack trace fatal —
// vektor bocor audit54). Tripay::__construct membaca kunci dari DB
// sendiri. display_errors mati; galat dicatat teredaksi (kelas +
// kode saja, tanpa pesan mentah yang bisa memuat rahasia).
ini_set('display_errors', '0');
ini_set('log_errors', '1');
require '../db_config.php';
require 'Tripay.php';
try {
    $tripay = new Tripay();
    echo $tripay->callBack();
} catch (Throwable $e) {
    error_log('Tripay callback gagal: ' . get_class($e) . ' kode=' . (int)$e->getCode());
    http_response_code(500);
    echo json_encode(['success' => false]);
}
if (isset($conn) && $conn instanceof mysqli) { $conn->close(); }
