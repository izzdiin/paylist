<?php
/**
 * Paylist notification endpoint — warganet (Fase B).
 *
 * Menerima POST JSON dari app Paylist (pembaca notifikasi pembayaran),
 * mencatat ke tabel paylist_log, mencocokkan nominal ke baris payment
 * yang UNPAID/PENDING/EXPIRED berkode unik (nominal = tagihan + fee
 * 0,7% + kode unik; PENDING = VA Midtrans terbuat Audit54, EXPIRED
 * berkode unik Audit55),
 * Audit82/83: first-delivery QRIS tak terverifikasi provider
 * TIDAK dilunasi otomatis — event yang akan cocok dikarantina
 * durabel (ambiguous terikat kandidat, nol auto-apply) dan
 * dijawab ambiguous agar rantai rute berhenti; pelepasan
 * hanya manual berbukti provider independen. Event 0
 * kandidat di-route-hold durabel di billing ini (B4: tidak
 * diteruskan ke billing berikutnya yang belum terbukti
 * fail-closed, termasuk rute v2New-first/legacy). Keadaan
 * tak dikenal/DB gagal dijawab 5xx park rute sama.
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
require_once __DIR__ . '/first_delivery_guard.php'; // Audit82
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
// Audit82 residual 11a: mysqli berjalan mode exception, jadi
// kegagalan INSERT (mis. trigger/koneksi/DB error) MELEMPAR
// mysqli_sql_exception — bukan mengembalikan false. Tanpa
// try/catch, exception itu jadi fatal error HTML dengan HTTP
// 200 (false-success di aplikasi: event dianggap terkirim,
// tidak di-retry, bisa hilang). Bungkus prepare/bind/execute:
// gagal apa pun = HTTP 500 JSON agar aplikasi mencoba lagi ke
// rute yang sama; nol ack sukses sebelum baris log durabel.
try {
    $stmt = $db->prepare($sql);
    if ($stmt === false) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'prepare_failed']);
        exit;
    }
    $stmt->bind_param('ssisssss', $device, $pkg, $amount, $title, $text, $notifTime, $dedupeKey, $payloadJson);
    if (!$stmt->execute()) {
        $stmt->close();
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'insert_failed_retry']);
        exit;
    }
    $logId = (int)$stmt->insert_id;
    $inserted = $stmt->affected_rows > 0;
    $stmt->close();
} catch (Throwable $e) {
    a30_trace('insert', $a30t0, 'status=insert_failed');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'insert_failed_retry']);
    exit;
}

// --- Audit84 C4: jeda legacy durabel (LEGACY_PAUSE) ---
// Selama penanda jeda aktif, event pembayaran TIDAK masuk
// matcher: baris yang baru tercatat ditahan ambiguous tak
// terikat (catatan jeda legacy), duplikat baris tertahan
// dijawab ambiguous tanpa mengubah ikatan/catatan yang ada,
// dan tidak ada yang diteruskan ke billing berikutnya.
// Antrean aplikasi terkuras ke antrean operator server yang
// durabel (ack hanya sesudah transisi terbukti); pencabutan
// jeda tidak melunasi/replay apa pun. Pencairan dana tetap
// diklasifikasi non-pembayaran (logged + catatan audit80,
// ack ambiguous, tanpa pelepasan finansial). Heartbeat/test
// tidak dijeda agar liveness rute tetap terlihat.
$match = null;
if (paylist_legacy_pause_active() && $type === 'payment') {
    try {
        require_once __DIR__ . '/disburse_guard.php';
        $selPause = $db->prepare("SELECT id, device, source_pkg, amount, raw_title, raw_text, notif_time, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, apply_note, payload_json FROM paylist_log WHERE dedupe_key = ?");
        $selPause->bind_param('s', $dedupeKey);
        $selPause->execute();
        $rowPause = $selPause->get_result()->fetch_assoc();
        $selPause->close();
        if (!$rowPause) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
            exit;
        }
        if (!$inserted) {
            // Integrasi C2+C4: ack jeda atas duplikat hanya bila
            // payload persis tersimpan; payload beda = 500 park
            // rute sama, tidak ack bersih/tidak forward.
            require_once __DIR__ . '/paylist_match.php';
            [$exactPause] = paylist_duplicate_payload_exact($rowPause, [
                'type' => $type, 'device' => $device, 'pkg' => $pkg,
                'title' => $title, 'text' => $text, 'amount' => $amount,
                'notif_time' => $notifTime,
            ]);
            if (!$exactPause) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
                exit;
            }
        }
        if (!empty($rowPause['applied_at'])) {
            // Sudah diterapkan sebelum jeda: idempoten, nol kredit baru.
            $match = ['status' => 'matched', 'candidates' => 0,
                'quarantined' => false, 'legacy_pause' => true];
        } elseif (paylist_is_disbursement_notification($title, $text)
            && in_array($rowPause['match_status'], ['logged', 'matched'], true)) {
            $notePayout = 'notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan (audit80)';
            $holdOk = ((string)($rowPause['apply_note'] ?? '') === $notePayout
                    && $rowPause['match_status'] === 'logged'
                    && $rowPause['matched_id_payment'] === null)
                || paylist_fd_hold_logged($db, $rowPause, $notePayout,
                    !empty($rowPause['spent_of_log_id']) ? (int)$rowPause['spent_of_log_id'] : null);
            if (!$holdOk) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
                exit;
            }
            $match = ['status' => 'ambiguous', 'candidates' => 0,
                'quarantined' => true, 'legacy_pause' => true,
                'disbursement' => true];
        } elseif (in_array($rowPause['match_status'], ['ambiguous', 'matched'], true)) {
            // Karantina/ikatan yang sudah ada dipertahankan persis.
            $match = ['status' => 'ambiguous', 'candidates' => 0,
                'quarantined' => true, 'route_hold' => true,
                'legacy_pause' => true];
        } elseif ($rowPause['match_status'] === 'logged') {
            $qOk = paylist_fd_quarantine($db, (int)$rowPause['id'], null, null, 0,
                paylist_fd_legacy_pause_note($amount === null || $amount <= 0 ? 'tanpa nominal' : ''));
            if (!$qOk) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
                exit;
            }
            $match = ['status' => 'ambiguous', 'candidates' => 0,
                'quarantined' => true, 'route_hold' => true,
                'legacy_pause' => true];
        } else {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
            exit;
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
        exit;
    }
    a30_trace('legacy_pause', $a30t0, 'log_id=' . $logId . ' status=' . (string)($match['status'] ?? '?'));
}

// --- Pencocokan otomatis (C2: matcher bersama paylist_match.php) ---
// Matcher yang sama dipakai endpoint operator (paylist_rematch.php) dan
// hook kode-birth di payment/checkout.php: kandidat dari tabel payment,
// penjaga repost, dan transisi status dijaga — perilaku insert baru
// setara blok inline sebelumnya, ditambah penjaga repost + alert ambigu.
if ($match === null && $inserted && $type === 'payment' && ($amount === null || $amount <= 0)) {
    // Audit83 B4: pembayaran tanpa nominal tidak diteruskan
    // rantai; route-hold durabel, ack ambiguous, gagal = 500.
    try {
        $qOk = paylist_fd_quarantine($db, $logId, null, null, 0,
            paylist_fd_route_hold_note('tanpa nominal'),
            ['match_status' => 'logged', 'apply_note' => null]);
    } catch (Throwable $e) { $qOk = false; }
    if (!$qOk) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
        exit;
    }
    $match = ['status' => 'ambiguous', 'candidates' => 0,
        'quarantined' => true, 'route_hold' => true];
}
if ($match === null && $inserted && $type === 'payment' && $amount !== null && $amount > 0) {
    // Audit82: first-delivery QRIS tak terverifikasi tidak
    // pernah auto-apply. Matcher mengarantina durabel event
    // yang akan cocok (1 kandidat) / ambigu; keputusan tahan
    // dijawab ambiguous agar rantai rute berhenti (logged =
    // lanjut billing berikutnya). Ack hanya sesudah karantina
    // durabel terbukti; gagal karantina/exception = 500 agar
    // aplikasi mencoba lagi ke rute yang sama (dedupe_key
    // durabel), bukan meneruskan event ke billing lain.
    try {
        require_once __DIR__ . '/paylist_match.php';
        $mres = paylist_match_notification($db, $logId);
    } catch (Throwable $e) {
        a30_trace('match', $a30t0, 'log_id=' . $logId . ' status=quarantine_failed');
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
        exit;
    }
    a30_trace('match', $a30t0, 'log_id=' . $logId . ' status=' . (string)($mres['status'] ?? '?'));
    if (!is_array($mres) || !array_key_exists('durable', $mres)
        || empty($mres['durable'])) {
        // Audit83 B5: ack hanya atas keputusan durabel persis;
        // tak dikenal/DB gagal = 500 park rute sama.
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
        exit;
    }
    $respStatus = paylist_fd_response_status($mres);
    if ($respStatus === 'matched') {
        // Pertahanan berlapis: matcher audit82 tidak menghasilkan
        // matched; bila kode lama/campuran melakukannya, karantina
        // di sini dan jangan apply / jangan jawab matched.
        try {
            $qOk = paylist_fd_quarantine($db, $logId,
                $mres['id_pelanggan'] ?? null, $mres['payment'] ?? null, 1);
        } catch (Throwable $e) {
            $qOk = false;
        }
        if (!$qOk) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
            exit;
        }
        $match = ['status' => 'ambiguous', 'candidates' => 1, 'quarantined' => true];
    } elseif ($respStatus === 'ambiguous') {
        $match = ['status' => 'ambiguous',
            'candidates' => (int)($mres['candidates'] ?? 0),
            'quarantined' => true];
        if (!empty($mres['route_hold'])) { $match['route_hold'] = true; }
    } else {
        // Audit83 B4: logged polos pembayaran tidak pernah
        // di-ack/diteruskan; kode campuran/tak dikenal park
        // rute sama dengan 500 (dedupe menilai ulang).
        a30_trace('match', $a30t0, 'log_id=' . $logId . ' status=unexpected_logged');
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
        exit;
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
    try {
        require_once __DIR__ . '/paylist_match.php';
        // Audit84 C2: payload lengkap wajib persis tersimpan;
        // mismatch nominal/judul/teks/device/pkg/waktu/type
        // bukan replay bersih (500 park rute sama, tak forward).
        $match = paylist_duplicate_notification($db, $dedupeKey, $amount, $type, [
            'type' => $type, 'device' => $device, 'pkg' => $pkg,
            'title' => $title, 'text' => $text, 'amount' => $amount,
            'notif_time' => $notifTime,
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
        exit;
    }
    if (!is_array($match) || !array_key_exists('durable', $match)
        || empty($match['durable'])
        || (($match['status'] ?? '') === 'logged' && $type === 'payment')) {
        // Audit83 B5/B4: duplikat tak ditemukan/DB gagal/status
        // tak dikenal/logged pembayaran = 500 park rute sama,
        // tidak pernah ack sukses atau forward.
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']);
        exit;
    }
    a30_trace('duplicate', $a30t0, 'status=' . (string)($match['status'] ?? '?')
        . ' rematch=' . (!empty($match['rematch']) ? '1' : '0'));
}

// Audit84 C4: heartbeat/test yang baru tercatat dijawab
// logged durabel (baris sudah commit sebelum ack), termasuk
// selama jeda legacy; bukan match null yang ambigu bagi app.
if ($match === null && $inserted && $type !== 'payment') {
    $match = ['status' => 'logged'];
}
a30_trace('response', $a30t0, 'log_id=' . $logId . ' duplicate=' . ($inserted ? '0' : '1'));
echo json_encode(['ok' => true, 'duplicate' => !$inserted, 'mode' => 'observasi', 'match' => $match]);
