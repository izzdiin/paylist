<?php
/**
 * Paylist notification endpoint — warganet (Fase B).
 *
 * Menerima POST JSON dari app Paylist (pembaca notifikasi pembayaran),
 * mencatat ke tabel paylist_log, mencocokkan nominal ke baris payment
 * yang UNPAID/PENDING/EXPIRED berkode unik (nominal = tagihan + fee
 * 0,7% + kode unik; PENDING = VA Midtrans terbuat Audit54, EXPIRED
 * berkode unik Audit55),
 * dan melunasi lewat paylist_apply.php (gerbang uji di dalamnya).
 * Duplikat dedupe_key atas baris logged menjalankan re-match
 * (Audit55, paylist_duplicate_notification); duplikat matched yang
 * sudah diterapkan idempoten tanpa kredit kedua.
 *
 * Secret: server hanya menyimpan hash SHA-256 di tabel paylist_config
 * (diatur dari payment/index.php tab Paylist). Selama tabel itu kosong,
 * endpoint terkunci (semua permintaan 401) sampai admin generate secret.
 */

define('PAYLIST_SECRET_HASH_PLACEHOLDER', '0000000000000000000000000000000000000000000000000000000000000000');

header('Content-Type: application/json; charset=utf-8');
// A30-OUTBOX butir 5: trace timing HTTP matched (tanpa data pelanggan:
// tanpa amount, judul/teks notifikasi, nomor, atau secret — hanya tahap,
// elapsed, log_id numerik, dan status).
$a30t0 = microtime(true);
function a30_trace($stage, $t0, $detail = '') {
    $ms = (microtime(true) - $t0) * 1000;
    error_log(sprintf('[A30-OUTBOX] %s %.1fms %s', $stage, $ms, $detail));
}
a30_trace('ingress', $a30t0, 'method=' . ($_SERVER['REQUEST_METHOD'] ?? ''));
require_once __DIR__ . '/c2_fence.php';
c2_fence_guard_http();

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

// Hash secret efektif dari tabel paylist_config (satu-satunya sumber).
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
$effectiveHash = $paylistHash ?? PAYLIST_SECRET_HASH_PLACEHOLDER;

// Autentikasi: header X-QRIS-Secret, dibandingkan sebagai hash (timing-safe).
$secret = $_SERVER['HTTP_X_QRIS_SECRET'] ?? '';
if ($secret === '' || !hash_equals($effectiveHash, hash('sha256', $secret))) {
    a30_trace('auth', $a30t0, 'result=fail');
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}
a30_trace('auth', $a30t0, 'result=ok');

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
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'db_unavailable']);
    exit;
}

$payloadJson = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
// INSERT idempotent: notifikasi yang sama (dedupe_key) tidak tercatat dua kali.
$sql = "INSERT INTO paylist_log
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

// --- Pencocokan otomatis (C2: matcher bersama paylist_match.php) ---
// Matcher yang sama dipakai endpoint operator (paylist_rematch.php) dan
// hook kode-birth di payment/checkout.php: kandidat dari tabel payment,
// penjaga repost, dan transisi status dijaga — perilaku insert baru
// setara blok inline sebelumnya, ditambah penjaga repost + alert ambigu.
$match = null;
if ($inserted && $type === 'payment' && $amount !== null && $amount > 0) {
    require_once __DIR__ . '/paylist_match.php';
    $mres = paylist_match_notification($db, $logId);
    a30_trace('match', $a30t0, 'log_id=' . $logId . ' status=' . (string)($mres['status'] ?? '?'));
    if ($mres['status'] === 'matched') {
        $match = ['status' => 'matched', 'id_pelanggan' => $mres['id_pelanggan'], 'payment' => $mres['payment']];
        // Pelunasan (ada gerbang uji di dalam paylist_apply.php).
        // Kegagalan di sini TIDAK boleh menggagalkan pencatatan notifikasi.
        if ($logId > 0) {
            try {
                require_once __DIR__ . '/paylist_apply.php';
                $applyRes = paylist_apply_payment($db, $logId);
                a30_trace('apply', $a30t0, 'log_id=' . $logId . ' applied=' . (!empty($applyRes['applied']) ? '1' : '0'));
                $match['apply'] = $applyRes['applied'] ? 'ok' : 'skip';
                if (empty($applyRes['applied'])) {
                    // C3 bentuk A: kalah klaim — tandai kekalahan (best-effort).
                    try { paylist_maybe_mark_loser($db, $logId); } catch (Throwable $e) { /* abaikan */ }
                }
            } catch (Throwable $e) {
                $match['apply'] = 'error';
                try { paylist_maybe_mark_loser($db, $logId); } catch (Throwable $e2) { /* abaikan */ }
            }
        }
    } elseif ($mres['status'] === 'ambiguous') {
        $match = ['status' => 'ambiguous', 'candidates' => $mres['candidates']];
    } else {
        $match = ['status' => 'logged'];
        if (!empty($mres['spent'])) { $match['spent'] = true; }
    }
}

// Alert ambigu (keputusan (f)) + efek luar apply: TIDAK dikirim dari
// jalur notify (D16). Alert diantrikan matcher ke paylist_alert_outbox
// dan dikirim alert_worker.php terjadwal; efek WA/MikroTik diantrikan
// apply ke paylist_effect_outbox dan dikirim effect_worker.php.

// Jawaban duplikat (Audit55): duplikat dedupe_key TIDAK lagi ditelan.
// Baris logged yang belum diterapkan di-re-match (pindai ulang
// notifikasi yang sama sesudah payment berubah status, mis.
// PENDING -> EXPIRED, kini bisa cocok + lunas sekali); baris matched
// yang sudah diterapkan idempoten tanpa kredit kedua; ambigu/spent
// tetap keputusan operator. Status akhir disertakan supaya pemanggil
// berantai (app Paylist) tahu pembayaran ini sudah diputuskan di
// sini dan tidak meneruskannya ke endpoint sistem billing berikutnya.
if (!$inserted && $match === null) {
    require_once __DIR__ . '/paylist_match.php';
    $match = paylist_duplicate_notification($db, $dedupeKey, $amount, $type);
    a30_trace('duplicate', $a30t0, 'status=' . (string)($match['status'] ?? '?')
        . ' rematch=' . (!empty($match['rematch']) ? '1' : '0'));
}

a30_trace('response', $a30t0, 'log_id=' . $logId . ' duplicate=' . ($inserted ? '0' : '1'));
echo json_encode(['ok' => true, 'duplicate' => !$inserted, 'mode' => 'observasi', 'match' => $match]);
