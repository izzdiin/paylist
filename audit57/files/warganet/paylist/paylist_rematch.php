<?php
// Endpoint operator C2 warganet (port dari bayarQR/qris_rematch.php v2New):
// re-match / resolve tertaut / force-match sempit atas baris paylist_log.
// Pola keamanan meniru endpoint operator warganet yang ada: sesi admin
// ($_SESSION['username']) + token CSRF sesi (hash_equals, pola
// mitra/bayar_tagihan.php).
session_start();
require_once __DIR__ . '/c2_fence.php';
c2_fence_guard_http();
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}
if (empty($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}
if (empty($_SESSION['csrf_token']) || !isset($_POST['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'csrf_invalid']);
    exit;
}
$logId = (int)($_POST['log_id'] ?? 0);
if ($logId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'bad_log_id']);
    exit;
}

require_once __DIR__ . '/../db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'db_unavailable']);
    exit;
}

// Cek role operator C2 (audit 7309698701): sesi username saja tidak
// cukup — role dibaca dari tabel users, dan hanya 'super administrator'
// / 'administrator' yang boleh menjalankan aksi operator C2 (kosakata
// role produksi; pola lookup yang sama dengan map/index.php).
// Tidak ditemukan / role lain = fail-closed 403.
$stmtRole = $db->prepare('SELECT role FROM users WHERE username = ? LIMIT 1');
$sessionUser = (string)$_SESSION['username'];
$rowRole = null;
if ($stmtRole !== false) {
    $stmtRole->bind_param('s', $sessionUser);
    $stmtRole->execute();
    $rowRole = $stmtRole->get_result()->fetch_assoc();
}
$roleUser = $rowRole['role'] ?? null;
if (!in_array($roleUser, ['super administrator', 'administrator'], true)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden_role']);
    exit;
}

require_once __DIR__ . '/paylist_match.php';
try {
    $action = (string)($_POST['action'] ?? 'rematch');
    if ($action === 'resolve' || $action === 'forcematch' || $action === 'manual-release') {
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        $bukti = trim((string)($_POST['bukti'] ?? ''));
        if ($paymentId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bad_payment_id']);
            exit;
        }
        if ($bukti === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bukti_required']);
            exit;
        }
        $res = $action === 'resolve'
            ? paylist_resolve_spent($db, $logId, (string)$_SESSION['username'], $bukti, $paymentId, trim((string)($_POST['provider'] ?? '')))
            : ($action === 'manual-release'
                ? paylist_manual_release($db, $logId, (string)$_SESSION['username'], $bukti, $paymentId, trim((string)($_POST['provider'] ?? '')))
                : paylist_force_match($db, $logId, (string)$_SESSION['username'], $bukti, $paymentId, trim((string)($_POST['provider'] ?? ''))));
    } else {
        $res = paylist_rematch_log($db, $logId, (string)$_SESSION['username']);
    }
} catch (Throwable $e) {
    error_log('C2 rematch warganet gagal (log ' . $logId . '): ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'rematch_failed']);
    exit;
}

// Audit44 D21: TIDAK flush alert inline di web (tanpa boundary
// job/cgroup). Alert terantri; alert_worker terjadwal di job
// container terkelola host yang mengirim.

echo json_encode($res);
