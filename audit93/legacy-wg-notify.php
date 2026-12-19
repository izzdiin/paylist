<?php
/**
 * Paylist notification endpoint — warganet (Fase B).
 *
 * Menerima POST JSON dari app Paylist (pembaca notifikasi pembayaran),
 * mencatat ke tabel paylist_log, mencocokkan nominal ke baris payment
 * yang UNPAID/PENDING/EXPIRED berkode unik (Audit54/Audit55: PENDING
 * lalu EXPIRED dari callback Midtrans tetap kandidat) (nominal =
 * tagihan + fee 0,7% + kode unik). Duplikat dedupe_key atas baris
 * logged menjalankan re-match; duplikat matched yang sudah
 * diterapkan idempoten tanpa kredit kedua (Audit55).
 * dan melunasi lewat paylist_apply.php (gerbang uji di dalamnya).
 *
 * Secret: server hanya menyimpan hash SHA-256 di tabel paylist_config
 * (diatur dari payment/index.php tab Paylist). Selama tabel itu kosong,
 * endpoint terkunci (semua permintaan 401) sampai admin generate secret.
 */

define('PAYLIST_SECRET_HASH_PLACEHOLDER', '0000000000000000000000000000000000000000000000000000000000000000');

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
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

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

// --- Pencocokan otomatis ---
// Kandidat: baris payment UNPAID/PENDING/EXPIRED yang sudah berkode
// unik (Audit55: EXPIRED tanpa kode tetap bukan kandidat), termasuk
// top-up saldo mitra (kode unik hanya lahir saat QRIS dirender di
// checkout, jadi nominalnya memang bisa terbentuk). Rumus meniru
// checkout.php persis: nominal = tagihan + ceil(tagihan * 0,7%) + kode.
$match = null;
$candSqlDup = "SELECT id, id_pelanggan, tagihan, kode_unik FROM payment
            WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL";
require_once __DIR__ . '/containment_b.php'; // Audit80: helper saringan pencairan
if ($inserted && $type === 'payment' && $amount !== null && $amount > 0
    && paylist_is_disbursement_notification($title, $text)) {
    // Audit80: pencairan dana bukan pembayaran — tercatat untuk
    // audit, tidak pernah jadi kandidat match/apply.
    $noteDisb = 'notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan (audit80)';
    $upd = $db->prepare("UPDATE paylist_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_payment = NULL, apply_note = ? WHERE id = ? AND applied_at IS NULL");
    $upd->bind_param('si', $noteDisb, $logId);
    $upd->execute();
    $upd->close();
    $match = ['status' => 'logged', 'disbursement' => true];
} elseif ($inserted && $type === 'payment' && $amount !== null && $amount > 0) {
    $candSql = "SELECT id, id_pelanggan, tagihan, kode_unik FROM payment
                WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL";
    $hits = [];
    if ($res = $db->query($candSql)) {
        while ($row = $res->fetch_assoc()) {
            $baseInt = (int)ceil((float)$row['tagihan']);
            $expected = $baseInt + (int)ceil($baseInt * 0.007) + (int)$row['kode_unik'];
            if ($expected === $amount) {
                $hits[] = $row;
            }
        }
        $res->free();
    }
    if (count($hits) === 1) {
        $upd = $db->prepare("UPDATE paylist_log SET match_status = 'matched', matched_id_pelanggan = ?, matched_id_payment = ? WHERE dedupe_key = ?");
        // id_pelanggan dipertahankan sebagai string: pada baris top-up
        // nilainya nomor HP mitra (melebihi jangkauan INT 32-bit).
        $mid = (string)$hits[0]['id_pelanggan'];
        $mpy = (int)$hits[0]['id'];
        $upd->bind_param('sis', $mid, $mpy, $dedupeKey);
        $upd->execute();
        $upd->close();
        $match = ['status' => 'matched', 'id_pelanggan' => (int)$mid, 'payment' => $mpy];
        // Pelunasan (ada gerbang uji di dalam paylist_apply.php).
        // Kegagalan di sini TIDAK boleh menggagalkan pencatatan notifikasi.
        if ($logId > 0) {
            try {
                require_once __DIR__ . '/paylist_apply.php';
                $applyRes = paylist_apply_payment($db, $logId);
                $match['apply'] = $applyRes['applied'] ? 'ok' : 'skip';
            } catch (Throwable $e) {
                $match['apply'] = 'error';
            }
        }
    } elseif (count($hits) > 1) {
        $upd = $db->prepare("UPDATE paylist_log SET match_status = 'ambiguous' WHERE dedupe_key = ?");
        $upd->bind_param('s', $dedupeKey);
        $upd->execute();
        $upd->close();
        $match = ['status' => 'ambiguous', 'candidates' => count($hits)];
    } else {
        $match = ['status' => 'logged'];
    }
}

// Jawaban duplikat (Audit55): duplikat dedupe_key TIDAK lagi ditelan.
// Baris `logged` yang belum diterapkan di-re-match dengan kandidat
// UNPAID/PENDING/EXPIRED berkode unik (pindai ulang notifikasi yang
// sama sesudah payment berubah status, mis. PENDING -> EXPIRED, kini
// bisa cocok + lunas sekali lewat klaim atomik paylist_apply.php);
// baris `matched` yang belum diterapkan dicoba lunas sekali lagi
// (klaim atomik mencegah kredit kedua); `matched` yang sudah
// diterapkan dan `ambiguous` idempoten mengembalikan status tersimpan
// (ambigu tetap keputusan operator). Hanya type=payment dengan
// nominal kiriman sama persis nominal tersimpan yang memicu rematch.
// Status akhir disertakan supaya pemanggil berantai (app Paylist)
// tahu pembayaran ini sudah diputuskan di sini dan tidak
// meneruskannya ke endpoint sistem billing berikutnya.
if (!$inserted && $match === null) {
    $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, raw_title, raw_text FROM paylist_log WHERE dedupe_key = ?");
    if ($sel) {
        $sel->bind_param('s', $dedupeKey);
        $sel->execute();
        $rowM = $sel->get_result()->fetch_assoc();
        $sel->close();
        if ($rowM) {
            $match = ['status' => $rowM['match_status']];
            if ($rowM['match_status'] === 'matched') {
                $match['id_pelanggan'] = (int)$rowM['matched_id_pelanggan'];
                $match['payment'] = (int)$rowM['matched_id_payment'];
            }
            // Audit80: duplikat baris pencairan tidak pernah di-rematch.
            $perluRematch = $type === 'payment' && $amount !== null && $amount > 0
                && !paylist_is_disbursement_notification($rowM['raw_title'] ?? '', $rowM['raw_text'] ?? '')
                && $rowM['amount'] !== null && (int)$rowM['amount'] === (int)$amount
                && empty($rowM['applied_at'])
                && in_array($rowM['match_status'], ['logged', 'matched'], true);
            if ($perluRematch) {
                $logIdDup = (int)$rowM['id'];
                // Containment B (Audit62): semua rematch dikarantina,
                // nol kredit otomatis; status tersimpan dipertahankan,
                // sebab tercatat, pelepasan manual berbukti saja.
                require_once __DIR__ . '/containment_b.php';
                if (PAYLIST_CONTAINMENT_B_ACTIVE) {
                    paylist_containment_b_quarantine($db, $logIdDup, 'notify-duplicate');
                    $match['rematch'] = false;
                    $match['containment_b'] = true;
                    $match['quarantined'] = true;
                } else {
                $match['rematch'] = true;
                if ($rowM['match_status'] === 'logged') {
                    $hits = [];
                    if ($res = $db->query($candSqlDup)) {
                        while ($row = $res->fetch_assoc()) {
                            $baseInt = (int)ceil((float)$row['tagihan']);
                            $expected = $baseInt + (int)ceil($baseInt * 0.007) + (int)$row['kode_unik'];
                            if ($expected === $amount) {
                                $hits[] = $row;
                            }
                        }
                        $res->free();
                    }
                    if (count($hits) === 1) {
                        // Berpenjaga logged+belum diterapkan: aktor
                        // konkuren yang menang lebih dulu tidak ditimpa.
                        $upd = $db->prepare("UPDATE paylist_log SET match_status = 'matched', matched_id_pelanggan = ?, matched_id_payment = ? WHERE id = ? AND match_status = 'logged' AND applied_at IS NULL");
                        $mid = (string)$hits[0]['id_pelanggan'];
                        $mpy = (int)$hits[0]['id'];
                        $upd->bind_param('sii', $mid, $mpy, $logIdDup);
                        $upd->execute();
                        $upd->close();
                    } elseif (count($hits) > 1) {
                        $upd = $db->prepare("UPDATE paylist_log SET match_status = 'ambiguous' WHERE id = ? AND match_status = 'logged' AND applied_at IS NULL");
                        $upd->bind_param('i', $logIdDup);
                        $upd->execute();
                        $upd->close();
                        $match = ['status' => 'ambiguous', 'candidates' => count($hits), 'rematch' => true];
                    } else {
                        $match = ['status' => 'logged', 'rematch' => true];
                    }
                }
                // Baca ulang keadaan akhir; bila matched + belum
                // diterapkan, lunasi sekali lewat klaim atomik apply
                // (duplikat konkuren: tepat satu kredit).
                $sel2 = $db->prepare("SELECT match_status, matched_id_pelanggan, matched_id_payment, applied_at FROM paylist_log WHERE id = ?");
                $sel2->bind_param('i', $logIdDup);
                $sel2->execute();
                $row2 = $sel2->get_result()->fetch_assoc();
                $sel2->close();
                if ($row2 && $row2['match_status'] === 'matched') {
                    $match = ['status' => 'matched', 'rematch' => true,
                              'id_pelanggan' => (int)$row2['matched_id_pelanggan'],
                              'payment' => (int)$row2['matched_id_payment']];
                    if (empty($row2['applied_at'])) {
                        try {
                            require_once __DIR__ . '/paylist_apply.php';
                            $applyRes = paylist_apply_payment($db, $logIdDup);
                            $match['apply'] = $applyRes['applied'] ? 'ok' : 'skip';
                        } catch (Throwable $e) {
                            $match['apply'] = 'error';
                        }
                    } else {
                        $match['apply'] = 'skip';
                    }
                } elseif ($row2 && $match['status'] !== 'ambiguous') {
                    $match['status'] = $row2['match_status'];
                }
                } // akhir rematch lama (tidak jalan selama containment B aktif)
            }
        }
    }
}

echo json_encode(['ok' => true, 'duplicate' => !$inserted, 'mode' => 'observasi', 'match' => $match]);
