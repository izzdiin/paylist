<?php
date_default_timezone_set('Asia/Jakarta');
session_start();
require_once("../db_config.php");
require_once("../functions/router_scope.php");
require_once("../router/routeros_api.class.php");
require_once("send_email.php");
require_once(__DIR__ . "/../bayarQR/effect_outbox.php"); // A34-MT: enqueue outbox
require_once(__DIR__ . "/../wa/wa_config.php");
require_once("email_template.php");
require_once("../functions/poin.php");
require_once(__DIR__ . "/../functions/kontak.php");
require_once(__DIR__ . "/../bayarQR/qris_match.php"); // Audit38: klaim manual-ledger
require_once(__DIR__ . "/../csrf.php"); // Audit39 P0: CSRF wajib

header('Content-Type: application/json');

// Audit39 P0 (audit 7648648274): mutasi uang manual HANYA POST +
// sesi + CSRF + izin finance eksplisit + scope router/tenant.
// Sesi username dan cek akses pelanggan saja BUKAN izin finance.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'message' => 'Method not allowed: pembayaran manual hanya via POST.']);
    exit;
}
if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
if (!csrf_token_valid()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'csrf_invalid']);
    exit;
}
// Izin finance eksplisit dari DB (bukan dari sesi): kosakata role
// yang sama dengan menu Finance (super administrator/administrator/
// finance). Operator dan role lain ditolak fail-closed. Scope
// router per-pengguna (users.router, ACL scoped Audit41 P1):
// finance hanya atas router yang ditugaskan padanya; 'All' hanya
// bila ditugaskan eksplisit di DB, bukan installation-wide diam-diam.
$finUser = rs_getUser($conn, (string)$_SESSION['username']);
if (!$finUser || !in_array($finUser['role'] ?? null, ['super administrator', 'administrator', 'finance'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'forbidden_finance_role']);
    exit;
}

// Audit41 P0 retargeting manual (audit 7650376007 + 7650906932):
// klien WAJIB menunjuk invoice immutable eksplisit (proforma_id)
// + kunci idempotensi operasi (operation_key). Endpoint lama
// memilih proforma UNPAID tertua per pelanggan di tiap percobaan,
// sehingga POST ulang / retry sesudah commit bersamaan dapat
// melunasi invoice BERIKUTNYA (retargeting). Sekarang:
//  - operation_key diikat SEKALI ke (proforma_id, pelanggan, user)
//    di qris_manual_operations dan commit SEBELUM settlement;
//    Audit42-A P1 (audit 7652400232): binding immutable juga
//    mencakup ACCOUNT (qris_spent_account) — lookup hash saja
//    tidak cukup; baris akun lain dengan hash sama ditolak 409
//    pada lookup awal, lookup double-submit, lookup terkunci
//    settlement, dan UPDATE rejected/settled (WHERE hash+account),
//    sehingga replay sesudah ganti akun tidak mengembalikan hasil
//    lama dan tidak melunasi di akun baru.
//    retry kunci sama ke invoice lain = 409 konflik, tidak pernah
//    berpindah target.
//  - settlement mengunci operation -> proforma -> klaim -> pelanggan
//    (urutan sama dengan apply otomatis: log -> proforma -> klaim
//    -> pelanggan), memvalidasi target masih UNPAID + eligibel
//    tanggal WIB; target basi (sudah PAID jalur lain, berapa pun
//    umurnya termasuk >601 detik) ditolak 409 dan dicatat rejected.
//  - replay kunci yang sudah settled mengembalikan hasil
//    sebelumnya persis (idtrx sama), tanpa tulis uang baru —
//    termasuk sesudah response loss (simulasi klien staging).
//  - nominal/nama/layanan/tanggal turunan server dari baris
//    terkunci; field klien selain id/proforma_id/operation_key/
//    csrf diabaikan. Tidak ada override/force.
$idPelangganRaw = $_POST['id'] ?? null;
$proformaIdRaw  = $_POST['proforma_id'] ?? null;
$operationKey   = $_POST['operation_key'] ?? null;
if ((!is_string($idPelangganRaw) && !is_int($idPelangganRaw))
    || !preg_match('/^\d+$/', (string)$idPelangganRaw)
    || (int)$idPelangganRaw <= 0
    || (!is_string($proformaIdRaw) && !is_int($proformaIdRaw))
    || !preg_match('/^\d+$/', (string)$proformaIdRaw)
    || (int)$proformaIdRaw <= 0
    || !is_string($operationKey)
    || !preg_match('/^[A-Za-z0-9._-]{16,128}$/', $operationKey)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Data tidak lengkap: id, proforma_id, dan operation_key wajib.']);
    exit;
}
$idPelanggan       = (int)$idPelangganRaw;
$proformaIdTarget  = (int)$proformaIdRaw;
$operationKeyHash  = hash('sha256', $operationKey);
// Audit40 poin 2 + Audit41 P1: tanggal pencatatan/eligibilitas =
// tanggal server Asia/Jakarta eksplisit terikat parameter, bukan
// CURDATE() zona DB (UTC) / timezone container. Invoice terbit
// hari ini WIB eligibel sejak 00:01 WIB.
$tanggalPembayaran = qris_tanggal_wib();
$metode            = "Manual";
$user              = (string)$_SESSION['username'];

// Pembatasan router/tenant: hanya pelanggan di router yang
// diizinkan bagi user ini; lintas router = 404.
$routerScope = rs_requireCustomerAccess($conn, $user, $idPelanggan, true);

function a41_manual_prior(array $op): array {
    $payload = json_decode((string)($op['result_json'] ?? ''), true);
    if (!is_array($payload)) {
        $payload = ['success' => (($op['status'] ?? '') === 'settled'),
                    'message' => 'Hasil operasi manual sebelumnya.'];
    }
    $payload['replay'] = true;
    $payload['operation_status'] = (string)($op['status'] ?? '');
    $payload['proforma_id'] = (int)($op['proforma_id'] ?? 0);
    if (!empty($op['idtrx'])) $payload['idtrx'] = (string)$op['idtrx'];
    return [(int)($op['http_code'] ?: 200), $payload];
}
function a41_manual_op_lookup(mysqli $conn, string $hash): ?array {
    $stmt = $conn->prepare("SELECT operation_key_hash, account, proforma_id, id_pelanggan, username, status, http_code, result_json, idtrx FROM qris_manual_operations WHERE operation_key_hash = ? LIMIT 1");
    if ($stmt === false) throw new RuntimeException('tabel operasi manual tidak tersedia (fail-closed)');
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}
// Penolakan deterministik: rollback settlement, lalu catat rejected
// dalam transaksi terpisah berkunci operation. Replay kunci ini
// mengembalikan hasil yang sama; invoice lain tidak pernah dicoba.
function a41_manual_reject(mysqli $conn, string $hash, int $proformaId, int $code, string $msg): array {
    try { $conn->rollback(); } catch (Throwable $e) { /* abaikan */ }
    $payload = ['success' => false, 'message' => $msg, 'proforma_id' => $proformaId];
    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare("SELECT account, status, http_code, result_json, idtrx, proforma_id FROM qris_manual_operations WHERE operation_key_hash = ? FOR UPDATE");
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $op = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($op && (string)($op['account'] ?? '') !== qris_spent_account()) {
            $conn->rollback();
            return [409, ['success' => false, 'message' => 'operation_key sudah terikat ke akun lain — retargeting ditolak.'], false];
        }
        if ($op && ($op['status'] === 'settled' || $op['status'] === 'rejected')) {
            $conn->rollback();
            [$c, $p] = a41_manual_prior($op);
            return [$c, $p, false];
        }
        $json = json_encode($payload);
        $upd = $conn->prepare("UPDATE qris_manual_operations SET status = 'rejected', http_code = ?, result_json = ? WHERE operation_key_hash = ? AND account = ? AND status = 'bound'");
        $accountReject = qris_spent_account();
        $upd->bind_param('isss', $code, $json, $hash, $accountReject);
        $upd->execute();
        $upd->close();
        $conn->commit();
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $e2) { /* abaikan */ }
        $errno = (int)$e->getCode() ?: (int)$conn->errno;
        if (in_array($errno, [1213, 1205, 1020], true)) {
            return [503, ['success' => false, 'message' => 'Konflik kunci sementara (errno ' . $errno . '), operasi tetap terikat invoice yang sama.'], true];
        }
        return [500, ['success' => false, 'message' => 'Gagal mencatat penolakan operasi manual (fail-closed): ' . $e->getMessage()], false];
    }
    $payload['operation_status'] = 'rejected';
    $payload['replay'] = false;
    return [$code, $payload, false];
}

// --- Fase A: ikat operation_key sekali, commit sebelum settlement ---
try {
    $opAda = a41_manual_op_lookup($conn, $operationKeyHash);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Gagal memeriksa operasi manual (fail-closed): ' . $e->getMessage()]);
    exit;
}
if ($opAda !== null) {
    if ((string)($opAda['account'] ?? '') !== qris_spent_account()
        || (int)$opAda['proforma_id'] !== $proformaIdTarget
        || (int)$opAda['id_pelanggan'] !== $idPelanggan
        || (string)$opAda['username'] !== $user) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'operation_key sudah terikat ke akun/invoice/pelanggan/user lain — retargeting ditolak.']);
        exit;
    }
    if ($opAda['status'] === 'settled' || $opAda['status'] === 'rejected') {
        [$codePrior, $payloadPrior] = a41_manual_prior($opAda);
        http_response_code($codePrior);
        echo json_encode($payloadPrior);
        exit;
    }
    // bound: percobaan sebelumnya belum final (crash/response loss
    // sebelum commit settlement) — lanjutkan target yang sama.
} else {
    $stmtCek = $conn->prepare("SELECT id, id_pelanggan FROM proforma WHERE id = ? LIMIT 1");
    $stmtCek->bind_param('i', $proformaIdTarget);
    $stmtCek->execute();
    $profCek = $stmtCek->get_result()->fetch_assoc();
    $stmtCek->close();
    if (!$profCek || (int)$profCek['id_pelanggan'] !== $idPelanggan) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Pelanggan tidak ditemukan']);
        exit;
    }
    try {
        $accountOp = qris_spent_account();
        $insOp = $conn->prepare("INSERT INTO qris_manual_operations (operation_key_hash, account, proforma_id, id_pelanggan, username, status) VALUES (?, ?, ?, ?, ?, 'bound')");
        if ($insOp === false) throw new RuntimeException('tabel operasi manual tidak tersedia (fail-closed)');
        $insOp->bind_param('ssiis', $operationKeyHash, $accountOp, $proformaIdTarget, $idPelanggan, $user);
        $insOp->execute();
        $insOp->close();
    } catch (Throwable $e) {
        if ((int)$e->getCode() !== 1062 && (int)$conn->errno !== 1062) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal mengikat operasi manual (fail-closed): ' . $e->getMessage()]);
            exit;
        }
        // Double-submit konkuren: pemenang sudah mengikat; ikatan
        // wajib sama persis, lalu settlement berkunci operation
        // menyerikan (yang kalah replay hasil pemenang).
        try { $opAda = a41_manual_op_lookup($conn, $operationKeyHash); }
        catch (Throwable $e2) { $opAda = null; }
        if ($opAda === null
            || (string)($opAda['account'] ?? '') !== qris_spent_account()
            || (int)$opAda['proforma_id'] !== $proformaIdTarget
            || (int)$opAda['id_pelanggan'] !== $idPelanggan
            || (string)$opAda['username'] !== $user) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'operation_key sudah terikat ke akun/invoice/pelanggan/user lain — retargeting ditolak.']);
            exit;
        }
        if ($opAda['status'] === 'settled' || $opAda['status'] === 'rejected') {
            [$codePrior, $payloadPrior] = a41_manual_prior($opAda);
            http_response_code($codePrior);
            echo json_encode($payloadPrior);
            exit;
        }
    }
}

// --- Fase B: settlement satu transaksi, retry terbatas ---
// Audit41 P1 lock order + fix1020: kunci operation -> proforma ->
// klaim spent -> pelanggan, selaras apply otomatis (log ->
// proforma -> klaim -> pelanggan). Deadlock/lock-wait/1020 =
// rollback eksplisit lalu retry transaksi utuh maks 3; ikatan
// operation sudah commit fase A, retry tidak berpindah invoice.
// Pemulihan durable terbatas: sesudah 3 gagal operation tetap
// bound; retry kunci sama kelak melanjutkan target yang sama.
// Seluruh tulis uang satu transaksi (Audit31), efek luar outbox
// dalam transaksi yang sama (A34-MT).
function a41_manual_settle_once(mysqli $conn, array $ctx): array {
    $idPelanggan = $ctx['id_pelanggan'];
    $proformaIdTarget = $ctx['proforma_id'];
    $operationKeyHash = $ctx['op_hash'];
    $tanggalPembayaran = $ctx['tanggal'];
    $routerScope = $ctx['router_scope'];
    $user = $ctx['user'];
    $metode = 'Manual';
    $conn->begin_transaction();
    try {
        $stmtOp = $conn->prepare("SELECT account, proforma_id, id_pelanggan, username, status, http_code, result_json, idtrx FROM qris_manual_operations WHERE operation_key_hash = ? FOR UPDATE");
        $stmtOp->bind_param('s', $operationKeyHash);
        $stmtOp->execute();
        $op = $stmtOp->get_result()->fetch_assoc();
        $stmtOp->close();
        if (!$op || (string)($op['account'] ?? '') !== qris_spent_account()
            || (int)$op['proforma_id'] !== $proformaIdTarget
            || (int)$op['id_pelanggan'] !== $idPelanggan
            || (string)$op['username'] !== $user) {
            $conn->rollback();
            return [409, ['success' => false, 'message' => 'operation_key sudah terikat ke akun/invoice/pelanggan/user lain — retargeting ditolak.'], false];
        }
        if ($op['status'] === 'settled' || $op['status'] === 'rejected') {
            $conn->rollback();
            [$c, $p] = a41_manual_prior($op);
            return [$c, $p, false];
        }
        // 1. Kunci invoice target eksplisit (bukan UNPAID tertua;
        //    eligibilitas tanggal WIB diperiksa dari baris terkunci,
        //    bukan CURDATE() zona DB).
        $stmtProforma = $conn->prepare("
            SELECT id, idtrx, router, nama_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit
            FROM proforma
            WHERE id = ? AND id_pelanggan = ?
            FOR UPDATE
        ");
        $stmtProforma->bind_param("ii", $proformaIdTarget, $idPelanggan);
        $stmtProforma->execute();
        $dataProforma = $stmtProforma->get_result()->fetch_assoc();
        $stmtProforma->close();
        if (!$dataProforma) {
            return a41_manual_reject($conn, $operationKeyHash, $proformaIdTarget, 404, 'Pelanggan tidak ditemukan');
        }
        if (!empty($dataProforma['router']) && (string)$dataProforma['router'] !== (string)$routerScope) {
            return a41_manual_reject($conn, $operationKeyHash, $proformaIdTarget, 404, 'Pelanggan tidak ditemukan');
        }
        if ((string)$dataProforma['status'] !== 'UNPAID') {
            return a41_manual_reject($conn, $operationKeyHash, $proformaIdTarget, 409, 'Tagihan target sudah ' . (string)$dataProforma['status'] . ' (target basi) — pencatatan manual ditolak, tidak berpindah ke invoice lain.');
        }
        if ((string)$dataProforma['tanggal_terbit'] > $tanggalPembayaran) {
            return a41_manual_reject($conn, $operationKeyHash, $proformaIdTarget, 404, 'Tidak ditemukan tagihan (proforma UNPAID) untuk pelanggan ini.');
        }
        $proformaIdMan   = (int)$dataProforma['id'];
        $idtrxProforma   = $dataProforma['idtrx'];
        $tagihanProforma = $dataProforma['tagihan'];
        $biaya_instalasi = $dataProforma['biaya_instalasi'];
        $diskon          = $dataProforma['diskon'];
        $namaPelanggan   = (string)($dataProforma['nama_pelanggan'] ?? '');
        $layanan         = (string)($dataProforma['layanan'] ?? '');
        $tagihanInput    = (string)(int)ceil(qris_base_from_proforma_row($dataProforma));

// 2. Update Status Proforma -> PAID (hanya bila masih UNPAID — penjaga
// pembayaran ganda; lihat catatan transaksi di atas).
$stmtUpdateProforma = $conn->prepare("UPDATE proforma SET status = 'PAID', tanggal_bayar = NOW() WHERE id = ? AND status = 'UNPAID'");
$stmtUpdateProforma->bind_param("i", $proformaIdMan);
if (!$stmtUpdateProforma->execute()) {
    $errUpd = $stmtUpdateProforma->error;
    $stmtUpdateProforma->close();
    throw new RuntimeException('Gagal update proforma: ' . $errUpd);
}
// Penulis kedua yang lolos SELECT sebelum commit penulis pertama akan
// mendapati 0 baris (sudah PAID) — tolak sebagai konflik, bukan melunasi
// proforma yang sama dua kali.
if ($stmtUpdateProforma->affected_rows !== 1) {
    $stmtUpdateProforma->close();
    return a41_manual_reject($conn, $operationKeyHash, $proformaIdTarget, 409, 'Tagihan sudah diproses (kemungkinan pembayaran ganda).');
}
$stmtUpdateProforma->close();

// 3. Insert ke Pemasukan
$idtrx = str_replace('PRO-', 'INV-', $idtrxProforma);
$stmt  = $conn->prepare("
    INSERT INTO pemasukan 
    (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, metode, user, biaya_instalasi, diskon) 
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");
$stmt->bind_param('sissssssss', $idtrx, $idPelanggan, $namaPelanggan, $layanan, $tagihanInput, $tanggalPembayaran, $metode, $user, $biaya_instalasi, $diskon);
if (!$stmt->execute()) {
    $errPemasukan = $stmt->error;
    $stmt->close();
    throw new RuntimeException('Gagal mencatat pemasukan: ' . $errPemasukan);
}
$stmt->close();

// Klaim spent manual-ledger (Audit38/40/41): kode ada -> tanam
// klaim nominal harapan; klaim jalur lain <10 menit = 409 tanpa
// override (operation dicatat rejected; operator memeriksa lalu
// memakai operation_key BARU sesudah jendela/review — pola
// audit40 601 detik untuk invoice yang masih UNPAID; invoice
// yang sudah PAID tetap target basi berapa pun umurnya).
// Kode NULL: nominal harapan tidak diketahui, periksa klaim
// jalur lain baru (<600 dtk) atas pelanggan+dasar sama dalam
// rentang nominal harapan; ada = 409 dugaan pencatatan ganda
// (manual-first/auto-first simetris karantina legacy matcher).
$manualClaimStatus = 'kode-unik-null';
if (($dataProforma['kode_unik'] ?? null) !== null) {
    $expectedManual = qris_expected_nominal(qris_base_from_proforma_row($dataProforma), (int)$dataProforma['kode_unik']);
    [$manualClaimStatus, $manualClaimInfo] = qris_manual_claim_plant($conn, $expectedManual, $proformaIdMan);
    if ($manualClaimStatus === 'exists-recent') {
        return a41_manual_reject($conn, $operationKeyHash, $proformaIdTarget, 409,
            'Nominal Rp ' . $expectedManual . ' baru saja dilunasi jalur lain (klaim ' . ($manualClaimInfo['claim_kind'] ?? '') . ', umur ' . (int)($manualClaimInfo['age_seconds'] ?? 0) . ' dtk) — diduga pencatatan ganda pembayaran yang sama; periksa ledger/log sebelum mencatat manual lagi.');
    }
} else {
    $baseIntMan = (int)ceil(qris_base_from_proforma_row($dataProforma));
    $loMan = $baseIntMan + (int)ceil($baseIntMan * 0.007) + 1;
    $hiMan = $baseIntMan + (int)ceil($baseIntMan * 0.007) + 9999;
    $stmtRecent = $conn->prepare("SELECT c.amount, c.claim_kind, TIMESTAMPDIFF(SECOND, c.created_at, NOW()) AS age_seconds FROM qris_spent_claims c JOIN proforma p ON p.id = c.proforma_id WHERE p.id_pelanggan = ? AND c.amount BETWEEN ? AND ? AND c.created_at >= DATE_SUB(NOW(), INTERVAL 600 SECOND) AND c.proforma_id <> ? ORDER BY c.created_at DESC LIMIT 1");
    $stmtRecent->bind_param('iiii', $idPelanggan, $loMan, $hiMan, $proformaIdMan);
    $stmtRecent->execute();
    $recent = $stmtRecent->get_result()->fetch_assoc();
    $stmtRecent->close();
    if ($recent) {
        return a41_manual_reject($conn, $operationKeyHash, $proformaIdTarget, 409,
            'Nominal pelanggan+dasar ini baru saja dilunasi jalur lain (klaim ' . (string)$recent['claim_kind'] . ' Rp ' . (int)$recent['amount'] . ', umur ' . (int)$recent['age_seconds'] . ' dtk, kode unik NULL) — diduga pencatatan ganda pembayaran yang sama; periksa ledger/log sebelum mencatat manual lagi.');
    }
}

// 4. Ambil Data Pelanggan
$stmtPelanggan = $conn->prepare("SELECT no_hp, no_hp2, email, email2, masa_aktif, username, status_pembayaran, router FROM pelanggan WHERE id_pelanggan = ? FOR UPDATE");
$stmtPelanggan->bind_param('i', $idPelanggan);
$stmtPelanggan->execute();
$dataPelanggan = $stmtPelanggan->get_result()->fetch_assoc();
$stmtPelanggan->close();

if (!$dataPelanggan) {
    return a41_manual_reject($conn, $operationKeyHash, $proformaIdTarget, 404, 'Pelanggan tidak ditemukan.');
}

$masaAktifLama  = (int)$dataPelanggan['masa_aktif'];
$usernameppoe   = $dataPelanggan['username'];
$statusLama     = $dataPelanggan['status_pembayaran'];
$routerPelanggan = $dataPelanggan['router'];

// 5. (Dulu: kick sesi PPPoE di sini.) Perbaikan 12 Nov 2026: kick
// dipindah ke langkah 10, SESUDAH profile diubah — supaya reconnect
// pelanggan langsung memakai profile layanan yang baru.

// 6. Hitung Tanggal Expired Baru
$masaAktifBaru  = $masaAktifLama + 30;
$dt             = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
$dt->modify("+{$masaAktifBaru} days");
$tanggalExpired = $dt->format('Y-m-d');
$jatuhTempoBaru = $tanggalExpired;

// 9. Update Status Pelanggan -> PAID
// COALESCE 12 Nov 2026: pelanggan baru masa_aktif-nya NULL (registrasi
// tidak mengisinya); tanpa COALESCE, NULL + 30 tetap NULL selamanya.
$stmtUpdate = $conn->prepare("
    UPDATE pelanggan 
    SET status_pembayaran = 'PAID',
        jatuhTempo = ?,
        masa_aktif = COALESCE(masa_aktif, 0) + 30,
        wa = NULL,
        wa2 = NULL,
        email_flag = NULL,
        email_flag2 = NULL
    WHERE id_pelanggan = ?
");
$stmtUpdate->bind_param("si", $jatuhTempoBaru, $idPelanggan);
if (!$stmtUpdate->execute()) {
    $errPelanggan = $stmtUpdate->error;
    $stmtUpdate->close();
    throw new RuntimeException('Gagal update pelanggan: ' . $errPelanggan);
}
$stmtUpdate->close();

// 9b. Poin pembayaran (aturan tabel poin_status, berdasar status lama).
// Hanya memberi poin bila status lama bukan PAID (anti-ganda).
beriPoinPembayaran($conn, (int)$idPelanggan, $statusLama);

// A34-MT: efek luar (MikroTik + WA + email) DIANTRIKAN ke outbox dalam
// transaksi yang sama dengan pelunasan — bukan dikirim langsung.
// Struk (pemasukan INV-...) tercatat saat commit; klaim "layanan aktif"
// hanya sah sesudah worker memverifikasi profil di router (read-back).
// Pembayaran tetap PAID walau provisioning gagal (7.3). Baris manual
// memakai source='manual', log_id = proforma.id (kunci unik
// (source, log_id, kind) mencegah tabrakan dengan baris QRIS).
// Pelanggan sudah dikunci FOR UPDATE (langkah 4), jadi generation
// provisioning terhitung serial terhadap settlement lain.
$rowRouterMan = null;
    $stmtRouterMan = $conn->prepare("SELECT host, user, password FROM router WHERE router = ? LIMIT 1");
    $stmtRouterMan->bind_param("s", $routerPelanggan);
    $stmtRouterMan->execute();
    $rowRouterMan = $stmtRouterMan->get_result()->fetch_assoc();
    $stmtRouterMan->close();
    if ($rowRouterMan && !empty($rowRouterMan['host'])) {
        [$provIdMan, $provGenMan] = qris_mikrotik_prov_create($conn, $proformaIdMan, (int)$idPelanggan, (string)$usernameppoe, $layanan, (string)$routerPelanggan, 'manual');
        qris_effect_enqueue($conn, $proformaIdMan, 'mikrotik', [
            'username' => (string)$usernameppoe,
            'id_pelanggan' => (int)$idPelanggan,
            'nama_pelanggan' => $namaPelanggan,
            'layanan' => $layanan,
            'router' => (string)$routerPelanggan,
            'status_lama' => (string)$statusLama,
            'provisioning_id' => $provIdMan,
            'generation' => $provGenMan,
        ], 'manual');
    }
    foreach (kontak_daftar_email($dataPelanggan) as $penerimaEmail) {
        qris_effect_enqueue($conn, $proformaIdMan, 'email', [
            'email' => $penerimaEmail['target'],
            'id_pelanggan' => (int)$idPelanggan,
            'nama_pelanggan' => $namaPelanggan,
            'layanan' => $layanan,
            'total' => (float)$tagihanProforma,
            'expired' => $tanggalExpired,
            'idtrx' => $idtrx,
        ], 'manual');
    }
    if (!empty(kontak_daftar_wa($dataPelanggan))) {
        $messageMan = "*Pelanggan Yth*,\n\n"
            . "Pembayaran tagihan kamu sudah kami terima, berikut detail layanan kamu saat ini:\n\n"
            . "*ID:* $idPelanggan\n"
            . "*Nama:* $namaPelanggan\n"
            . "*Layanan:* $layanan\n"
            . "*Berlaku Sampai:* $tanggalExpired\n\n"
            . "Demikian informasi yang dapat kami sampaikan.\n\n"
            . "Salam";
        foreach (kontak_daftar_wa($dataPelanggan) as $penerimaWa) {
            qris_effect_enqueue($conn, $proformaIdMan, 'wa', [
                'phone' => $penerimaWa['target'],
                'message' => $messageMan,
                'id_pelanggan' => (int)$idPelanggan,
            ], 'manual');
        }
    }


// Hasil operasi settled DI DALAM transaksi yang sama: replay
// sesudah response loss mengembalikan hasil ini persis, tanpa
// tulis uang baru dan tanpa berpindah invoice.
$pesanHasil = 'Pembayaran manual berhasil diproses dan dikonfirmasi! Struk ' . $idtrx . ' tercatat; notifikasi + aktivasi layanan diantrikan (outbox, provisioning pending).';
$payload = [
    'success' => true,
    'message' => $pesanHasil,
    'manual_claim' => $manualClaimStatus ?? 'tidak-diketahui',
    'proforma_id' => $proformaIdMan,
    'idtrx' => $idtrx,
    'amount_base' => (int)$tagihanInput,
];
$jsonHasil = json_encode($payload);
$code200 = 200;
$amountBaseI = (int)$tagihanInput;
$updOp = $conn->prepare("UPDATE qris_manual_operations SET status = 'settled', http_code = ?, result_json = ?, idtrx = ?, amount_base = ?, settled_at = NOW() WHERE operation_key_hash = ? AND account = ? AND status = 'bound'");
$accountSettle = qris_spent_account();
$updOp->bind_param('ississ', $code200, $jsonHasil, $idtrx, $amountBaseI, $operationKeyHash, $accountSettle);
$updOp->execute();
if ($updOp->affected_rows !== 1) {
    $updOp->close();
    throw new RuntimeException('status operasi manual berubah oleh proses lain');
}
$updOp->close();
$conn->commit();
$payload['operation_status'] = 'settled';
$payload['replay'] = false;
return [200, $payload, false];
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $e2) { /* abaikan */ }
        $errno = (int)$e->getCode();
        if ($errno === 0) $errno = (int)$conn->errno;
        if (in_array($errno, [1213, 1205, 1020], true)) {
            return [503, ['success' => false, 'message' => 'Konflik kunci sementara (errno ' . $errno . '), operasi tetap terikat invoice yang sama.'], true];
        }
        return [500, ['success' => false, 'message' => 'Gagal memproses pembayaran manual (fail-closed, operasi tetap terikat invoice yang sama): ' . $e->getMessage()], false];
    }
}

$ctxManual = [
    'id_pelanggan' => $idPelanggan,
    'proforma_id' => $proformaIdTarget,
    'op_hash' => $operationKeyHash,
    'tanggal' => $tanggalPembayaran,
    'router_scope' => $routerScope,
    'user' => $user,
];
$hasilManual = null;
for ($percobaan = 1; $percobaan <= 3; $percobaan++) {
    $hasilManual = a41_manual_settle_once($conn, $ctxManual);
    if (empty($hasilManual[2])) break;
    if ($percobaan < 3) usleep(50000 * $percobaan);
}
[$codeManual, $payloadManual] = [$hasilManual[0], $hasilManual[1]];
if (!empty($payloadManual['success']) && empty($payloadManual['replay'])) {
    rs_audit($conn, $user, 'catat_pembayaran', rs_customerRouter($conn, (int)$idPelanggan), (int)$idPelanggan, (string)($payloadManual['idtrx'] ?? ''));
}
mysqli_close($conn);
http_response_code($codeManual);
echo json_encode($payloadManual);
