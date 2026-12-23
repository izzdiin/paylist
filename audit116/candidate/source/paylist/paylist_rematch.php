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

// Audit85: jeda legacy membekukan aksi web (release baris
// tertahan selama jeda hanya CLI otoritas). Di luar jeda,
// baris route-hold/jeda BOLEH dilepas web HANYA lewat satu
// otoritas release eksklusif yang sama dengan CLI (lock
// check-through-commit + pin DB + aktor terdaftar bertugas
// = session username + audit fsync sebelum kredit); bypass
// web own-billing audit84 mati. Hold yang sudah ditutup
// handoff tanpa replay tidak pernah diaksi web lagi.
// Audit89 CLI-only (keputusan owner): semua aksi release/
// rematch web diblok walau sesi admin+CSRF+role lulus;
// notify karantina tetap jalan, pelepasan hanya CLI
// containment_release host eksekutor.
http_response_code(403);
echo json_encode(['ok' => false, 'applied' => false, 'error' => 'cli_only',
    'authority_decision' => 'BLOCK_CLI_ONLY',
    'message' => 'release/rematch web disabled CLI-only; event tetap karantina, gunakan CLI host eksekutor (audit89)']);
exit;
require_once __DIR__ . '/first_delivery_guard.php';
if (paylist_legacy_pause_active()) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'legacy_pause',
        'message' => 'jeda legacy aktif: aksi web dibekukan, gunakan CLI containment lewat otoritas release (audit85)']);
    exit;
}
$selNote84 = $db->prepare('SELECT apply_note, applied_at FROM paylist_log WHERE id = ? LIMIT 1');
$rowNote84 = null;
if ($selNote84 !== false) {
    $selNote84->bind_param('i', $logId);
    $selNote84->execute();
    $rowNote84 = $selNote84->get_result()->fetch_assoc();
    $selNote84->close();
}
if ($rowNote84 && empty($rowNote84['applied_at'])
    && paylist_fd_is_handoff_closed_note($rowNote84['apply_note'] ?? '')) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'handoff_closed',
        'message' => 'hold asal sudah ditutup handoff tanpa replay — aksi web ditolak (audit85)']);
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
        // Audit83 B1: provider eksplisit + paid_at wajib di server
        // (UI required saja tidak cukup); fungsi release menilai
        // ulang tuple lengkap sebelum ikatan apa pun.
        $provider83 = strtolower(trim((string)($_POST['provider'] ?? '')));
        if (!in_array($provider83, ['shopeepay', 'gopay', 'lainnya'], true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'provider_required']);
            exit;
        }
        $paidAt83 = trim((string)($_POST['paid_at'] ?? ''));
        if ($paidAt83 === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'paid_at_required']);
            exit;
        }
        $res = $action === 'resolve'
            ? paylist_resolve_spent($db, $logId, (string)$_SESSION['username'], $bukti, $paymentId, $provider83, $paidAt83)
            : ($action === 'manual-release'
                ? paylist_manual_release($db, $logId, (string)$_SESSION['username'], $bukti, $paymentId, $provider83, $paidAt83)
                : paylist_force_match($db, $logId, (string)$_SESSION['username'], $bukti, $paymentId, $provider83, $paidAt83));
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
