<?php
require_once __DIR__ . '/c2_fence.php';
c2_fence_guard_http();
/**
 * Endpoint admin re-match operator (perbaikan C2, desain 08 §4b).
 *
 * POST saja, sesi admin + token CSRF (pola csrf.php yang sama dengan
 * login.php/promo). Satu baris log per panggilan (log_id). BUKAN endpoint
 * perangkat: secret perangkat (X-QRIS-Secret) TIDAK PERNAH diterima di
 * sini — domain autentikasi terpisah dari notify.php.
 *
 * Respons JSON: {ok, log_id, before, after, applied, note, ...}
 * (bentuk lengkap dari qris_rematch_log()).
 *
 * action=resolve (log_id + proforma_id + bukti): resolve tertaut
 * baris spent lewat qris_resolve_spent() (§13.13 butir 6).
 */
session_start();
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

// Guard sesi — pola yang sama dengan payment/index.php dan
// update_paylist.php (JSON 401, bukan redirect, karena ini endpoint API).
if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

require_once __DIR__ . '/../csrf.php';
if (!csrf_token_valid()) {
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

// Audit89 CLI-only (keputusan owner): semua aksi release/
// rematch web diblok walau sesi admin+CSRF+role lulus;
// notify.php karantina tetap jalan, pelepasan hanya CLI
// containment_release host eksekutor.
http_response_code(403);
echo json_encode(['ok' => false, 'applied' => false, 'error' => 'cli_only',
    'authority_decision' => 'BLOCK_CLI_ONLY',
    'message' => 'release/rematch web disabled CLI-only; event tetap karantina, gunakan CLI host eksekutor (audit89)']);
exit;
require_once __DIR__ . '/first_delivery_guard.php'; // Audit88
if (paylist_legacy_pause_active()) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'legacy_pause',
        'message' => 'jeda legacy aktif: aksi web dibekukan, gunakan CLI containment lewat otoritas release (audit88)']);
    exit;
}
$selNote88 = $db->prepare('SELECT apply_note, applied_at FROM qris_notif_log WHERE id = ? LIMIT 1');
$rowNote88 = null;
if ($selNote88 !== false) {
    $selNote88->bind_param('i', $logId);
    $selNote88->execute();
    $rowNote88 = $selNote88->get_result()->fetch_assoc();
    $selNote88->close();
}
if ($rowNote88 && empty($rowNote88['applied_at'])
    && paylist_fd_is_handoff_closed_note($rowNote88['apply_note'] ?? '')) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'handoff_closed',
        'message' => 'hold asal sudah ditutup handoff tanpa replay — aksi web ditolak (audit88)']);
    exit;
}
require_once __DIR__ . '/qris_match.php';
try {
    $action = (string)($_POST['action'] ?? 'rematch');
    if ($action === 'resolve') {
        // Resolve tertaut baris spent (§13.13 butir 6): proforma tujuan
        // + referensi bukti wajib; penolakan rinci ada di fungsi.
        $proformaId = (int)($_POST['proforma_id'] ?? 0);
        $bukti = trim((string)($_POST['bukti'] ?? ''));
        if ($proformaId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bad_proforma_id']);
            exit;
        }
        if ($bukti === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bukti_required']);
            exit;
        }
        $res = qris_resolve_spent($db, $logId, (string)$_SESSION['username'], $bukti, $proformaId, trim((string)($_POST['provider'] ?? '')), trim((string)($_POST['paid_at'] ?? '')));
    } elseif ($action === 'forcematch') {
        // Force-match sempit (keputusan (d)): proforma tujuan + bukti wajib.
        $proformaId = (int)($_POST['proforma_id'] ?? 0);
        $bukti = trim((string)($_POST['bukti'] ?? ''));
        if ($proformaId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bad_proforma_id']);
            exit;
        }
        if ($bukti === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bukti_required']);
            exit;
        }
        $res = qris_force_match($db, $logId, (string)$_SESSION['username'], $bukti, $proformaId, trim((string)($_POST['provider'] ?? '')), trim((string)($_POST['paid_at'] ?? '')));
    } elseif ($action === 'manual-release') {
        // Audit88: pelepasan manual karantina lewat otoritas
        // release eksekutor (non-eksekutor ditolak nol kredit).
        $proformaId = (int)($_POST['proforma_id'] ?? $_POST['payment_id'] ?? 0);
        $bukti = trim((string)($_POST['bukti'] ?? ''));
        if ($proformaId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bad_proforma_id']);
            exit;
        }
        if ($bukti === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bukti_required']);
            exit;
        }
        $provider88 = strtolower(trim((string)($_POST['provider'] ?? '')));
        if (!in_array($provider88, ['shopeepay', 'gopay', 'lainnya'], true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'provider_required']);
            exit;
        }
        $paidAt88 = trim((string)($_POST['paid_at'] ?? ''));
        if ($paidAt88 === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'paid_at_required']);
            exit;
        }
        $res = qris_manual_release($db, $logId, (string)$_SESSION['username'],
            $bukti, $proformaId, $provider88, $paidAt88);
    } else {
        $res = qris_rematch_log($db, $logId, (string)$_SESSION['username']);
    }
} catch (Throwable $e) {
    error_log('C2 rematch gagal (log ' . $logId . '): ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'rematch_failed']);
    exit;
}

// Audit44 D21: TIDAK flush alert inline di web (tanpa boundary
// job/cgroup). Alert terantri; alert_worker di job container
// terkelola host yang mengirim (cron alert deV2 = keputusan
// owner, belum diaktifkan tahap ini).

echo json_encode($res);
