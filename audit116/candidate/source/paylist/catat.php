<?php
/**
 * Paylist — endpoint PENCATAT arus uang (Fase E, myBCA).
 *
 * Berbeda dari notify.php: endpoint ini MURNI MENCATAT. Ia menerima POST
 * JSON dari app Paylist untuk notifikasi aplikasi bank (myBCA), menyimpan
 * nominal + arah (masuk/keluar) + teks asli ke tabel catat_uang, dan TIDAK
 * mengubah status, profil, pembayaran, atau data apa pun di sistem ini.
 *
 * Autentikasi: header X-QRIS-Secret, dibandingkan sebagai hash SHA-256
 * dengan baris pertama tabel catat_config (secret diatur lewat skrip
 * seed_catat.php; server hanya menyimpan hash).
 *
 * Jawaban selalu menyertakan match.status = 'logged' (tercatat, tidak
 * diklaim) sesuai kontrak rantai Paylist: pencatat tidak pernah dianggap
 * pemilik pembayaran.
 */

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

require_once __DIR__ . '/../db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!$db instanceof mysqli) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'db_unavailable']);
    exit;
}

// --- Autentikasi secret (hash di catat_config) ---
$storedHash = null;
$resCfg = $db->query("SELECT secret_hash FROM catat_config ORDER BY id ASC LIMIT 1");
if ($resCfg && ($rowCfg = $resCfg->fetch_assoc())) {
    $h = (string)($rowCfg['secret_hash'] ?? '');
    if (preg_match('/^[0-9a-f]{64}$/', $h)) $storedHash = $h;
}
$given = (string)($_SERVER['HTTP_X_QRIS_SECRET'] ?? '');
if ($storedHash === null || $given === '' || !hash_equals($storedHash, hash('sha256', $given))) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

$type = (string)($data['type'] ?? '');
if (!in_array($type, ['payment', 'heartbeat', 'test'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'bad_type']);
    exit;
}

function s($v, $max) {
    if (!is_string($v)) return '';
    return mb_substr(trim($v), 0, $max);
}

$device    = s($data['device'] ?? '', 64);
$pkg       = s($data['pkg'] ?? '', 128);
$dedupeKey = s($data['dedupe_key'] ?? '', 160);
$title     = s($data['title'] ?? '', 500);
$text      = s($data['text'] ?? '', 500);
$notifTime = s($data['notif_time'] ?? '', 32);
$amount    = $data['amount'] ?? null;
if ($amount !== null && (!is_int($amount) || $amount < 0)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'bad_amount']);
    exit;
}
if ($device === '' || $dedupeKey === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'missing_fields']);
    exit;
}

// Heartbeat & tes: cukup diakui, tidak dicatat sebagai arus uang.
if ($type !== 'payment') {
    echo json_encode(['ok' => true, 'recorded' => false, 'match' => ['status' => 'logged']]);
    exit;
}

// --- Tentukan arah dari teks (heuristik; teks asli selalu disimpan) ---
$hay = mb_strtolower($title . ' ' . $text);
$outWords = ['terdebit', 'debit', 'keluar', 'pembayaran', 'bayar', 'tarik tunai', 'belanja', 'pembelian', 'transfer ke', 'kirim ke', 'pengeluaran', 'spent'];
$inWords  = ['masuk', 'diterima', 'kredit', 'setoran', 'top up', 'topup', 'refund', 'pengembalian', 'pemasukan', 'received'];
$direction = 'unknown';
foreach ($outWords as $w) { if (mb_strpos($hay, $w) !== false) { $direction = 'out'; break; } }
if ($direction === 'unknown') {
    foreach ($inWords as $w) { if (mb_strpos($hay, $w) !== false) { $direction = 'in'; break; } }
}

// Audit115-B: INSERT strict biasa (bukan INSERT IGNORE
// audit114, bukan ON DUPLICATE KEY UPDATE id=id) agar
// principal recorder cukup INSERT 8 kolom saja tanpa
// grant UPDATE/SELECT catat_uang, dan kegagalan
// persistensi nonduplikat tidak ditelan/dikoersi jadi
// sukses semu. Satu-satunya kegagalan yang diperlakukan
// idempoten: error 1062 yang pesan servernya menunjuk
// persis unique key dedupe uq_catat_dedupe (duplikat
// dedupe_key terverifikasi; principal tidak punya SELECT
// catat_uang untuk baca-balik). 1062 pada unique key
// lain dan semua error lain = 500 insert_failed, nol
// baris parsial, pengirim boleh retry data yang sama.
$stmt = $db->prepare("INSERT INTO catat_uang
        (device, source_pkg, direction, amount, raw_title, raw_text, notif_time, dedupe_key)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
if ($stmt === false) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'prepare_failed']);
    exit;
}
$stmt->bind_param('sssissss', $device, $pkg, $direction, $amount, $title, $text, $notifTime, $dedupeKey);
$inserted = false;
try {
    $okInsert = $stmt->execute();
    $errnoInsert = $okInsert ? 0 : $stmt->errno;
    $errorInsert = $okInsert ? '' : $stmt->error;
} catch (mysqli_sql_exception $e) {
    // Bila db_config menyalakan MYSQLI_REPORT_STRICT,
    // kegagalan execute melempar exception, bukan false.
    $okInsert = false;
    $errnoInsert = (int)$e->getCode();
    $errorInsert = $e->getMessage();
}
if (!$okInsert) {
    $isDedupeDup = $errnoInsert === 1062
        && preg_match("/for key '(?:[^']*\\.)?uq_catat_dedupe'\\z/", trim($errorInsert)) === 1;
    $stmt->close();
    if (!$isDedupeDup) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'insert_failed']);
        exit;
    }
    // Duplikat dedupe terverifikasi: baris asli utuh,
    // tidak ada sisipan baru, jawab idempoten sukses.
} elseif ($stmt->affected_rows !== 1) {
    $stmt->close();
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'insert_failed']);
    exit;
} else {
    $inserted = true;
    $stmt->close();
}

echo json_encode([
    'ok' => true,
    'recorded' => $inserted,
    'direction' => $direction,
    'match' => ['status' => 'logged'],
]);
