<?php
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/c2_fence.php';
require_once __DIR__ . '/first_delivery_guard.php'; // Audit88
require_once __DIR__ . '/disburse_guard.php'; // Audit88
c2_fence_guard_http();

// Audit30 (butir 5): jejak waktu per tahap ke error_log, tanpa data
// pelanggan (hanya id log internal + status + durasi ms).
$a30t0 = microtime(true);
$a30trace = function ($tahap) use ($a30t0) {
    error_log(sprintf('[A30-OUTBOX] %s ms=%.1f', $tahap, (microtime(true) - $a30t0) * 1000));
};
$a30trace('ingress');

/**
 * QRIS notification listener endpoint — MODE OBSERVASI.
 *
 * Menerima POST JSON dari app Android pembaca notifikasi (buatan sendiri)
 * dan HANYA mencatat ke tabel qris_notif_log. File ini TIDAK mengubah
 * status tagihan, proforma, atau pelanggan apa pun. Pencocokan otomatis
 * adalah persetujuan terpisah setelah parsing terbukti akurat.
 *
 * Deploy (dilakukan main agent, bukan dari draf ini):
 *  1. Salin file ini ke direktori bayarQR/ di v2New, dengan backup .bak dulu.
 *  2. Buat tabel dari schema.sql di database v2.
 *  3. Buat satu secret acak panjang per perangkat, simpan hash SHA-256-nya
 *     di QRIS_NOTIF_SECRET_HASH di bawah; secret aslinya HANYA di app HP,
 *     jangan pernah ditulis di file server ini.
 *  4. Sesuaikan nama variabel koneksi ($conn / $mysqli) dengan db_config.php
 *     live di direktori bayarQR — draf ini mencoba keduanya, dan 500 bila
 *     tidak ada yang tersedia, supaya gagalnya ketahuan, bukan diam-diam.
 *  5. Uji dengan test-curl.sh (payload test + heartbeat + payment contoh).
 */

// GANTI saat deploy: hash SHA-256 dari secret perangkat (64 heksadesimal).
// Nilai placeholder ini sengaja tidak valid sebagai hash secret mana pun.
define('QRIS_NOTIF_SECRET_HASH', 'b627ee97183add5108ec4357067552fc86062474b6f6f2fda37037598265b6d4');

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 8192) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'bad_body']);
    exit;
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'bad_json']);
    exit;
}

// Hash secret efektif: utamakan konfigurasi Paylist di DB (diatur dari
// payment/index.php tab Paylist), jatuh kembali ke konstanta bawaan bila
// tabel belum ada / kosong / gagal dibaca, supaya endpoint tidak pernah
// terkunci hanya karena konfigurasi DB bermasalah.
$paylistHash = null;
try {
    require_once __DIR__ . '/../db_config.php';
    $dbEarly = $conn ?? ($mysqli ?? null);
    if ($dbEarly instanceof mysqli) {
        $resCfg = $dbEarly->query("SELECT secret_hash FROM paylist_config ORDER BY id ASC LIMIT 1");
        if ($resCfg && ($rowCfg = $resCfg->fetch_assoc())) {
            $h = trim((string)($rowCfg['secret_hash'] ?? ''));
            if (preg_match('/^[0-9a-f]{64}$/', $h)) {
                $paylistHash = $h;
            }
        }
    }
} catch (Throwable $e) {
    $paylistHash = null;
}
$effectiveHash = $paylistHash ?? QRIS_NOTIF_SECRET_HASH;

// Autentikasi: header X-QRIS-Secret, dibandingkan sebagai hash (timing-safe).
$secret = $_SERVER['HTTP_X_QRIS_SECRET'] ?? '';
if ($secret === '' || !hash_equals($effectiveHash, hash('sha256', $secret))) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

$a30trace('auth_ok');
$type = $data['type'] ?? '';
if (!in_array($type, ['payment', 'heartbeat', 'test'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'bad_type']);
    exit;
}

function s($v, $max) {
    if (!is_string($v)) return '';
    $v = trim($v);
    return mb_substr($v, 0, $max);
}

$device     = s($data['device'] ?? '', 64);
$pkg        = s($data['pkg'] ?? '', 128);
$dedupeKey  = s($data['dedupe_key'] ?? '', 128);
$title      = s($data['title'] ?? '', 500);
$text       = s($data['text'] ?? '', 500);
$amount     = $data['amount'] ?? null;
if ($amount !== null && (!is_int($amount) || $amount < 0)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'bad_amount']);
    exit;
}
$notifTime = s($data['notif_time'] ?? '', 32);
if ($device === '' || $dedupeKey === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'missing_fields']);
    exit;
}

require_once __DIR__ . '/../db_config.php';
// db_config.php live menentukan nama variabel koneksinya; dukung keduanya.
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'db_unavailable']);
    exit;
}

$payloadJson = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
// INSERT idempotent: notifikasi yang sama (dedupe_key) tidak tercatat dua kali.
$sql = "INSERT INTO qris_notif_log
        (device, source_pkg, amount, raw_title, raw_text, notif_time,
         dedupe_key, match_status, payload_json)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'logged', ?)
        ON DUPLICATE KEY UPDATE id = id";
$stmt = $db->prepare($sql);
if ($stmt === false) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'prepare_failed']);
    exit;
}
$stmt->bind_param('ssisssss', $device, $pkg, $amount, $title, $text, $notifTime, $dedupeKey, $payloadJson);
if (!$stmt->execute()) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'insert_failed']);
    exit;
}
$logId = (int)$stmt->insert_id;
$inserted = $stmt->affected_rows > 0;
$stmt->close();
$a30trace('logged log_id=' . $logId);

// --- Tahap 1: pencocokan otomatis (disetujui user 31 Okt 2026) ---
// Hanya menandai baris log ini (match_status + proforma/pelanggan yang cocok).
// TIDAK mengubah status proforma, pelanggan, atau pemasukan apa pun; penanda
// lunas adalah tahap 2 dengan persetujuan terpisah.
// Matcher bersama (bayarQR/qris_match.php, perbaikan C2): kandidat dan rumus
// nominal sama persis dengan sebelumnya — ekstraksi ini tidak mengubah
// perilaku insert baru. Re-match baris lama ditangani qris_rematch.php
// (operator), hook kode-birth, dan duplikat dedupe atas baris `logged`
// (Audit55, di bawah).
$match = null;
// Audit88 paritas: first-delivery tak terverifikasi TIDAK
// auto-apply di bayarQR (sama audit82-84 warganet). Event
// cocok/ambigu/0-kandidat route-hold/tanpa nominal/jeda legacy
// dikarantina durabel + dijawab ambiguous agar rantai rute
// berhenti; pelepasan hanya manual berbukti lewat otoritas
// release eksekutor. Pencairan/spent/dugaan tetap tertahan.
if ($type === 'payment' && paylist_legacy_pause_active()) {
    $selP = $db->prepare("SELECT id, device, source_pkg, amount, raw_title, raw_text, notif_time, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id, apply_note, payload_json FROM qris_notif_log WHERE dedupe_key = ?");
    $selP->bind_param('s', $dedupeKey); $selP->execute();
    $rowP = $selP->get_result()->fetch_assoc(); $selP->close();
    if (!$rowP) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
    if (!$inserted) {
        $storedP = json_decode((string)($rowP['payload_json'] ?? ''), true);
        $exactP = is_array($storedP)
            && (string)($storedP['type'] ?? '') === $type
            && (string)($storedP['device'] ?? '') === $device
            && (string)($storedP['pkg'] ?? '') === $pkg
            && (string)($storedP['title'] ?? '') === $title
            && (string)($storedP['text'] ?? '') === $text
            && (($storedP['amount'] ?? null) === $amount)
            && (string)($storedP['notif_time'] ?? '') === $notifTime;
        if (!$exactP) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
    }
    if (!empty($rowP['applied_at'])) {
        // Audit102 paritas v2: ACK matched jeda legacy hanya
        // atas keputusan duplikat terverifikasi (tuple fase
        // applied / proforma PAID+ledger tepat satu), bukan
        // applied_at saja. Gagal = 500 park rute sama.
        try {
            require_once __DIR__ . '/qris_match.php';
            $decP = qris_duplicate_decision($db, $rowP);
        } catch (Throwable $e) { $decP = null; }
        if (!is_array($decP) || empty($decP['valid'])
            || ($decP['action'] ?? '') !== 'ack'
            || ($decP['status'] ?? '') !== 'matched') {
            http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
        }
        $match = ['status' => 'matched', 'candidates' => 1, 'quarantined' => false,
            'legacy_pause' => true,
            'id_pelanggan' => (int)$rowP['matched_id_pelanggan'],
            'proforma' => (int)$rowP['matched_id_proforma'], 'apply' => 'ok'];
    } elseif (qris_is_disbursement_notification($title, $text)
        && in_array($rowP['match_status'], ['logged', 'matched'], true)
        && $rowP['matched_id_proforma'] === null) {
        $noteP = 'notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan (audit80)';
        $holdOk = ((string)($rowP['apply_note'] ?? '') === $noteP && $rowP['match_status'] === 'logged')
            || paylist_fd_hold_logged($db, $rowP, $noteP,
                !empty($rowP['spent_of_log_id']) ? (int)$rowP['spent_of_log_id'] : null);
        if (!$holdOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'legacy_pause' => true, 'disbursement' => true];
    } elseif (in_array($rowP['match_status'], ['ambiguous', 'matched'], true)) {
        // Audit102: ikatan/karantina yang ada dinilai persis;
        // tuple operator rusak = 500, bukan ACK ambiguous
        // generik. Keputusan matcher ditahan jeda (route-hold).
        try {
            require_once __DIR__ . '/qris_match.php';
            $decP2 = qris_duplicate_decision($db, $rowP);
        } catch (Throwable $e) { $decP2 = null; }
        if (is_array($decP2) && !empty($decP2['valid']) && ($decP2['action'] ?? '') === 'ack') {
            $match = ['status' => 'ambiguous',
                'candidates' => (int)$decP2['candidates'], 'quarantined' => true,
                'route_hold' => !empty($decP2['route_hold']), 'legacy_pause' => true];
            if (($decP2['payment'] ?? null) !== null) {
                $match['payment'] = (int)$decP2['payment'];
                $match['proforma'] = (int)$decP2['payment'];
            }
        } elseif (is_array($decP2) && ($decP2['action'] ?? '') === 'matcher') {
            $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
                'route_hold' => true, 'legacy_pause' => true];
        } else {
            http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
        }
    } elseif ($rowP['match_status'] === 'logged') {
        $qOk = paylist_fd_quarantine($db, (int)$rowP['id'], null, null, 0,
            paylist_fd_legacy_pause_note($amount === null || $amount <= 0 ? 'tanpa nominal' : ''));
        if (!$qOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'route_hold' => true, 'legacy_pause' => true];
    } else {
        http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
    }
}
if ($match === null && $inserted && $type === 'payment' && ($amount === null || $amount <= 0)) {
    try {
        $qOk = paylist_fd_quarantine($db, $logId, null, null, 0,
            paylist_fd_route_hold_note('tanpa nominal'),
            ['match_status' => 'logged', 'apply_note' => null]);
    } catch (Throwable $e) { $qOk = false; }
    if (!$qOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
    $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true, 'route_hold' => true];
}
if ($match === null && $inserted && $type === 'payment' && $amount !== null && $amount > 0) {
    try {
        require_once __DIR__ . '/qris_match.php';
        $mres = qris_match_notification($db, $logId);
    } catch (Throwable $e) {
        http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
    }
    $st88 = (string)($mres['status'] ?? '');
    if ($st88 === 'matched') {
        // Karantina terikat kandidat, nol auto-apply.
        try {
            $qOk = paylist_fd_quarantine($db, $logId,
                $mres['id_pelanggan'] ?? null, $mres['proforma'] ?? null, 1);
        } catch (Throwable $e) { $qOk = false; }
        if (!$qOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
        try { paylist_fd_alert($db, $logId, $amount, 1, (int)($mres['proforma'] ?? 0)); } catch (Throwable $e) {}
        $match = ['status' => 'ambiguous', 'candidates' => 1, 'quarantined' => true];
    } elseif ($st88 === 'ambiguous') {
        $match = ['status' => 'ambiguous', 'candidates' => (int)($mres['candidates'] ?? 0),
            'quarantined' => true];
    } elseif ($st88 === 'logged' && (!empty($mres['disbursement']) || !empty($mres['spent'])
        || !empty($mres['suspected']))) {
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'disbursement' => !empty($mres['disbursement'])];
    } elseif ($st88 === 'logged') {
        try {
            $qOk = paylist_fd_quarantine($db, $logId, null, null, 0,
                paylist_fd_route_hold_note(''));
        } catch (Throwable $e) { $qOk = false; }
        if (!$qOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true, 'route_hold' => true];
    } else {
        http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
    }
}
if ($match === null && !$inserted && $type === 'payment') {
    // Audit102 paritas v2 duplicate-ACK: payload persis +
    // keputusan tersimpan valid persis (tuple terverifikasi
    // sesudah settlement, karantina terikat sebelum release)
    // atau rekonstruksi matcher+karantina CAS. applied_at
    // saja tidak pernah ACK; tak dikenal/rusak = 500 park
    // rute sama, tidak forward, nol kredit kedua.
    try {
        require_once __DIR__ . '/qris_match.php';
        $match = qris_duplicate_notification($db, $dedupeKey, $amount, $type, [
            'type' => $type, 'device' => $device, 'pkg' => $pkg,
            'title' => $title, 'text' => $text, 'amount' => $amount,
            'notif_time' => $notifTime,
        ]);
    } catch (Throwable $e) {
        http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
    }
    if (!is_array($match) || empty($match['durable'])
        || (($match['status'] ?? '') === 'logged')) {
        http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
    }
}
if ($match === null && $inserted && $type !== 'payment') {
    $match = ['status' => 'logged'];
}
$a30trace('respons duplicate=' . (!$inserted ? 'ya' : 'tidak'));
echo json_encode(['ok' => true, 'duplicate' => !$inserted, 'mode' => 'observasi', 'match' => $match]);
