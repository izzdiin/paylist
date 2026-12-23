<?php
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/c2_fence.php';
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
if ($inserted && $type === 'payment' && $amount !== null && $amount > 0) {
    require_once __DIR__ . '/qris_match.php';
    $mres = qris_match_notification($db, $logId);
    if ($mres['status'] === 'matched') {
        $match = ['status' => 'matched', 'id_pelanggan' => $mres['id_pelanggan'], 'proforma' => $mres['proforma']];
        // Tahap 2: penanda lunas (ada gerbang uji di dalam qris_apply.php).
        // Kegagalan di sini TIDAK boleh menggagalkan pencatatan notifikasi.
        if ($logId > 0) {
            try {
                require_once __DIR__ . '/qris_apply.php';
                $applyRes = qris_apply_payment($db, $logId);
                $match['apply'] = $applyRes['applied'] ? 'ok' : 'skip';
                if (empty($applyRes['applied'])) {
                    // C3 bentuk A: bila kalah klaim (proforma sudah PAID),
                    // tandai kekalahan di baris log ini (best-effort).
                    try { qris_maybe_mark_loser($db, $logId); } catch (Throwable $e) { /* abaikan */ }
                }
            } catch (Throwable $e) {
                $match['apply'] = 'error';
                // C3 bentuk A: klaim atomik yang kalah MELEMPAR (bukan
                // mengembalikan applied=false) — tandai kekalahan di jalur
                // ini juga; helper diam bila proforma belum PAID.
                try { qris_maybe_mark_loser($db, $logId); } catch (Throwable $e2) { /* abaikan */ }
            }
        }
    } elseif ($mres['status'] === 'ambiguous') {
        $match = ['status' => 'ambiguous', 'candidates' => $mres['candidates']];
    } else {
        $match = ['status' => 'logged'];
    }
}
if ($match !== null) $a30trace('match status=' . ($match['status'] ?? '?') . ' apply=' . ($match['apply'] ?? 'none'));

// Audit44 D21: TIDAK flush alert inline di web (tanpa boundary
// job/cgroup). Alert ambigu terantri; alert_worker di job
// container terkelola host yang mengirim (cron alert deV2 =
// keputusan owner, belum diaktifkan tahap ini).

// Jawaban duplikat (notifikasi yang sama dikirim ulang: dua app mendengar
// bersamaan saat transisi, atau flush terputus lalu dicoba lagi):
// Audit55 — duplikat atas baris `logged` di-RE-MATCH dulu (kandidat
// bisa baru eligible sejak insert pertama, mis. proforma EXPIRED
// berkode unik); duplikat matched/ambiguous/spent/sudah diterapkan
// idempoten mengembalikan status tersimpan. Sertakan status akhir
// supaya pemanggil berantai (Paylist) tahu pembayaran ini sudah
// diputuskan di sini dan tidak meneruskannya ke endpoint berikutnya.
if (!$inserted && $match === null && $type === 'payment') {
    require_once __DIR__ . '/qris_match.php';
    try {
        $dup = qris_duplicate_rematch($db, $dedupeKey);
        if ($dup !== null) {
            $match = $dup;
            if (($match['status'] ?? '') === 'matched' && ($match['apply'] ?? '') === 'skip') {
                $selD = $db->prepare("SELECT id FROM qris_notif_log WHERE dedupe_key = ?");
                if ($selD) {
                    $selD->bind_param('s', $dedupeKey);
                    $selD->execute();
                    $rowD = $selD->get_result()->fetch_assoc();
                    $selD->close();
                    if ($rowD) {
                        try { qris_maybe_mark_loser($db, (int)$rowD['id']); } catch (Throwable $e) { /* abaikan */ }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Audit55 rematch duplikat gagal: ' . get_class($e));
        $match = null;
    }
}
if (!$inserted && $match === null) {
    $sel = $db->prepare("SELECT match_status, matched_id_pelanggan, matched_id_proforma FROM qris_notif_log WHERE dedupe_key = ?");
    if ($sel) {
        $sel->bind_param('s', $dedupeKey);
        $sel->execute();
        $rowM = $sel->get_result()->fetch_assoc();
        $sel->close();
        if ($rowM) {
            $match = ['status' => $rowM['match_status']];
            if ($rowM['match_status'] === 'matched') {
                $match['id_pelanggan'] = (int)$rowM['matched_id_pelanggan'];
                $match['proforma'] = (int)$rowM['matched_id_proforma'];
            }
        }
    }
}

$a30trace('respons duplicate=' . (!$inserted ? 'ya' : 'tidak'));
echo json_encode(['ok' => true, 'duplicate' => !$inserted, 'mode' => 'observasi', 'match' => $match]);
