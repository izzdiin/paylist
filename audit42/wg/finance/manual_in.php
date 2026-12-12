<?php
// Audit40 poin 1/2/4 + Audit41 P0/P1: jalur KANONIS pembayaran
// manual tunai warganet.
//
// Jalur lama finance/in.php + cust/in.php TETAP stub 410. Rute ini:
//   POST saja (405) -> sesi (401) -> CSRF (403) -> izin finance
//   eksplisit dari DB (403) -> scope registry router (404).
// Audit41 anti-retargeting: klien WAJIB mengirim payment_id
// (invoice immutable yang ditunjuk eksplisit) + operation_key
// (kunci idempotensi operasi/bukti, dibuat klien per niat bayar,
// mis. per render form). Operasi diikat SEKALI ke payment itu di
// paylist_manual_operations SEBELUM retry transaksi apa pun;
// retry/double-submit/response-loss dengan operation_key sama
// TIDAK PERNAH memilih invoice berikutnya — ia mengembalikan hasil
// sebelumnya (settled/rejected) atau melanjutkan payment yang sama.
// operation_key sama untuk payment/aktor berbeda ditolak 409.
// Audit42-A P1 (audit 7652400232): kunci operasi disimpan sebagai
// HASH SHA-256 saja (operation_key_hash, PK hash tunggal lintas
// akun; kunci mentah tidak pernah ditulis ke DB termasuk
// result_json). Binding immutable (account, aktor, payment,
// id_pelanggan tersimpan) ditegakkan pada lookup awal, lookup
// terkunci di transaksi, dan UPDATE hasil: replay sesudah invoice
// dialihkan ke pelanggan lain (reassignment) atau sesudah ganti
// akun ditolak 409, tidak pernah mengembalikan hasil lama apalagi
// melunasi pelanggan/akun baru.
// Target basi (payment sudah PAID jalur lain, kode/dasar berubah)
// ditolak 409 tanpa retarget. Nominal/nama/layanan/tanggal selalu
// turunan server dari baris terkunci; tanggal Asia/Jakarta eksplisit
// (paylist_tanggal_wib). Field nominal/backdate/override/force
// kiriman klien tidak dibaca sama sekali: manual sesudah auto
// <600 detik ditolak 409 TANPA override (keputusan owner poin 4);
// pembayaran sah kedua lewat rekonsiliasi manual berbukti atau
// operasi baru sesudah memeriksa ledger (>600 detik).
// Scope (Audit41 P1): peran finance bersifat INSTALLATION-WIDE
// secara eksplisit — users warganet tidak punya penugasan router
// per pengguna, jadi hanya super administrator/administrator/
// finance yang boleh, untuk pelanggan router mana pun yang
// terdaftar di registry instalasi ini; operator/role lain 403,
// router di luar registry 404. ACL per-router butuh skema baru.
// Urutan lock seragam manual+auto (Audit41 P1): nominal ->
// operasi -> pelanggan -> payment -> mitra. Klaim spent
// manual-ledger + settlement + hasil operasi commit atomik satu
// transaksi; efek luar outbox source='manual'.
session_start();
require_once __DIR__ . '/../db_config.php';
require_once __DIR__ . '/../paylist/paylist_match.php';
require_once __DIR__ . '/../paylist/effect_outbox.php';

header('Content-Type: application/json');

function a41_out($code, array $body) {
    http_response_code($code);
    echo json_encode($body);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    a41_out(405, ['success' => false, 'message' => 'Method not allowed: pembayaran manual hanya via POST.']);
}
if (!isset($_SESSION['username']) || (string)$_SESSION['username'] === '') {
    a41_out(401, ['success' => false, 'message' => 'Unauthorized']);
}
if (empty($_SESSION['csrf_token']) || !isset($_POST['csrf_token'])
    || !is_string($_POST['csrf_token'])
    || !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
    a41_out(403, ['success' => false, 'message' => 'csrf_invalid']);
}
$db = $conn ?? null;
if (!($db instanceof mysqli)) {
    a41_out(500, ['success' => false, 'message' => 'db_unavailable']);
}
// Izin finance installation-wide eksplisit dari DB (bukan sesi).
$stmtRole = $db->prepare('SELECT role FROM users WHERE username = ? LIMIT 1');
$sessionUser = (string)$_SESSION['username'];
$stmtRole->bind_param('s', $sessionUser);
$stmtRole->execute();
$rowRole = $stmtRole->get_result()->fetch_assoc();
$stmtRole->close();
if (!$rowRole || !in_array($rowRole['role'] ?? null, ['super administrator', 'administrator', 'finance'], true)) {
    a41_out(403, ['success' => false, 'message' => 'forbidden_finance_role']);
}

// Invoice immutable + kunci idempotensi wajib. id pelanggan opsional
// hanya sebagai cek silang; tanpa payment_id tidak ada tebakan
// "UNPAID tertua" lagi (akar retargeting Audit41 P0).
$payRaw = $_POST['payment_id'] ?? null;
if ((!is_string($payRaw) && !is_int($payRaw)) || !preg_match('/^\d+$/', (string)$payRaw) || (int)$payRaw <= 0) {
    a41_out(400, ['success' => false, 'message' => 'payment_id wajib: tunjuk invoice eksplisit.']);
}
$paymentId = (int)$payRaw;
$opRaw = $_POST['operation_key'] ?? null;
if (!is_string($opRaw) || !preg_match('/^[A-Za-z0-9._-]{8,128}$/', $opRaw)) {
    a41_out(400, ['success' => false, 'message' => 'operation_key wajib (8-128 karakter A-Za-z0-9._-).']);
}
$operationKey = $opRaw;
$operationKeyHash = hash('sha256', $operationKey);
$idRaw = $_POST['id'] ?? null;
$idPelangganKlien = null;
if ($idRaw !== null && $idRaw !== '') {
    if ((!is_string($idRaw) && !is_int($idRaw)) || !preg_match('/^\d+$/', (string)$idRaw) || (int)$idRaw <= 0) {
        a41_out(400, ['success' => false, 'message' => 'Data tidak lengkap.']);
    }
    $idPelangganKlien = (int)$idRaw;
}
$tanggalPembayaran = paylist_tanggal_wib();
$account = paylist_evidence_account();

// Baca awal autocommit (tanpa snapshot transaksi) untuk scope +
// ikatan operasi. Keadaan divalidasi ulang terkunci di transaksi.
$sel0 = $db->prepare('SELECT p.id, p.idtrx, p.id_pelanggan, p.tagihan, p.kode_unik, p.status, c.router FROM payment p LEFT JOIN pelanggan c ON c.id_pelanggan = p.id_pelanggan WHERE p.id = ? LIMIT 1');
$sel0->bind_param('i', $paymentId);
$sel0->execute();
$pay0 = $sel0->get_result()->fetch_assoc();
$sel0->close();
if (!$pay0 || ($idPelangganKlien !== null && (int)$pay0['id_pelanggan'] !== $idPelangganKlien)) {
    a41_out(404, ['success' => false, 'message' => 'Invoice tidak ditemukan untuk pelanggan ini.']);
}
$idPelanggan = (int)$pay0['id_pelanggan'];
$selR0 = $db->prepare('SELECT router FROM router WHERE router = ? LIMIT 1');
$router0 = (string)($pay0['router'] ?? '');
$selR0->bind_param('s', $router0);
$selR0->execute();
$rowR0 = $selR0->get_result()->fetch_assoc();
$selR0->close();
if (!$rowR0) {
    a41_out(404, ['success' => false, 'message' => 'Pelanggan tidak ditemukan']);
}

// Ikatan operasi SEKALI sebelum retry: INSERT IGNORE lalu baca
// ikatan yang menang. Hasil akhir (settled/rejected) adalah hasil
// operasi ini selamanya; replay mengembalikannya apa adanya.
try {
    $insOp = $db->prepare("INSERT IGNORE INTO paylist_manual_operations (operation_key_hash, account, actor, payment_id, id_pelanggan, state) VALUES (?, ?, ?, ?, ?, 'bound')");
    $insOp->bind_param('sssii', $operationKeyHash, $account, $sessionUser, $paymentId, $idPelanggan);
    $insOp->execute();
    $insOp->close();
    // Lookup hash SAJA (bukan account+hash): baris akun lain dengan
    // kunci sama harus terlihat lalu ditolak, bukan terlewat lalu
    // dibuatkan binding kedua di akun ini.
    $selOp = $db->prepare('SELECT account, actor, payment_id, id_pelanggan, state, result_code, result_json FROM paylist_manual_operations WHERE operation_key_hash = ? LIMIT 1');
    $selOp->bind_param('s', $operationKeyHash);
    $selOp->execute();
    $op = $selOp->get_result()->fetch_assoc();
    $selOp->close();
} catch (Throwable $e) {
    a41_out(500, ['success' => false, 'message' => 'tabel operasi manual tidak tersedia — fail-closed, tidak ada settlement']);
}
if (!$op) {
    a41_out(500, ['success' => false, 'message' => 'ikatan operasi manual gagal — fail-closed']);
}
if ((string)$op['account'] !== $account || (int)$op['payment_id'] !== $paymentId
    || (string)$op['actor'] !== $sessionUser || (int)$op['id_pelanggan'] !== $idPelanggan) {
    a41_out(409, ['success' => false, 'message' => 'operation_key sudah terikat ke akun/invoice/aktor/pelanggan lain — ditolak, tidak ada retarget.']);
}
if ($op['state'] === 'settled' || $op['state'] === 'rejected') {
    $prior = json_decode((string)($op['result_json'] ?? ''), true);
    if (!is_array($prior)) $prior = ['success' => $op['state'] === 'settled', 'message' => 'hasil operasi sebelumnya'];
    $prior['replay'] = true;
    $prior['operation_key'] = $operationKey;
    $prior['payment_id'] = $paymentId;
    a41_out((int)($op['result_code'] ?? 200), $prior);
}

function a41_manual_attempt(mysqli $db, $paymentId, $idPelanggan, $operationKey, $operationKeyHash, $sessionUser, $tanggalPembayaran, $account) {
    // Nominal kunci dari baca autocommit segar tiap percobaan;
    // divalidasi terhadap baris terkunci di dalam transaksi.
    $sel = $db->prepare('SELECT id, idtrx, id_pelanggan, tagihan, kode_unik, status FROM payment WHERE id = ? LIMIT 1');
    $sel->bind_param('i', $paymentId);
    $sel->execute();
    $pay0 = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$pay0) return [404, ['success' => false, 'message' => 'Invoice tidak ditemukan.'], true];
    $base0 = paylist_base_from_payment_row($pay0);
    $kode0 = $pay0['kode_unik'] !== null ? (int)$pay0['kode_unik'] : null;
    // Kode NULL: kunci nominal atas dasar (serialisasi manual/auto
    // atas dasar sama; klaim spent tidak ditanam, ledger menahan).
    $lockAmount = $kode0 !== null ? paylist_expected_nominal($base0, $kode0) : (int)ceil($base0);

    // Audit42-A P1: READ COMMITTED hanya transaksi ini, agar cek
    // segar kode NULL sesudah kunci pelanggan melihat klaim jalur
    // lain yang commit selagi manual menunggu kunci itu (snapshot
    // REPEATABLE-READ bisa buta/1020). Serialisasi tetap kunci
    // nominal -> operasi -> pelanggan -> invoice.
    $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $db->begin_transaction();
    try {
        c2_fence_check_commit();
        // 1) nominal (pernyataan pertama transaksi: tanpa plain
        //    SELECT snapshot basi sebelum kunci — fix1020/Audit41).
        paylist_amount_lock_acquire($db, $lockAmount);
        // 2) operasi: serialisasi double-submit operation_key sama.
        $selOp = $db->prepare('SELECT account, actor, payment_id, id_pelanggan, state, result_code, result_json FROM paylist_manual_operations WHERE operation_key_hash = ? FOR UPDATE');
        $selOp->bind_param('s', $operationKeyHash);
        $selOp->execute();
        $op = $selOp->get_result()->fetch_assoc();
        $selOp->close();
        if (!$op || (string)$op['account'] !== $account || (int)$op['payment_id'] !== $paymentId
            || (string)$op['actor'] !== $sessionUser || (int)$op['id_pelanggan'] !== $idPelanggan) {
            $db->rollback();
            return [409, ['success' => false, 'message' => 'operation_key terikat ke akun/invoice/aktor/pelanggan lain — ditolak.'], true];
        }
        if ($op['state'] === 'settled' || $op['state'] === 'rejected') {
            $db->rollback();
            $prior = json_decode((string)($op['result_json'] ?? ''), true);
            if (!is_array($prior)) $prior = ['success' => $op['state'] === 'settled', 'message' => 'hasil operasi sebelumnya'];
            $prior['replay'] = true;
            return [(int)($op['result_code'] ?? 200), $prior, true];
        }
        // 3) pelanggan + scope registry router instalasi.
        $selPel = $db->prepare('SELECT id_pelanggan, nama_pelanggan, layanan, no_hp, status_pembayaran, router, masa_aktif, poin FROM pelanggan WHERE id_pelanggan = ? FOR UPDATE');
        $selPel->bind_param('i', $idPelanggan);
        $selPel->execute();
        $pel = $selPel->get_result()->fetch_assoc();
        $selPel->close();
        if (!$pel) {
            $db->rollback();
            return [404, ['success' => false, 'message' => 'Pelanggan tidak ditemukan'], true];
        }
        $selRouter = $db->prepare('SELECT router FROM router WHERE router = ? LIMIT 1');
        $routerPel = (string)($pel['router'] ?? '');
        $selRouter->bind_param('s', $routerPel);
        $selRouter->execute();
        $rowRouter = $selRouter->get_result()->fetch_assoc();
        $selRouter->close();
        if (!$rowRouter) {
            $db->rollback();
            return [404, ['success' => false, 'message' => 'Pelanggan tidak ditemukan'], true];
        }
        // 4) payment terkunci + validasi target tidak basi.
        $selPay = $db->prepare('SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, kode_unik, nama_mitra, status FROM payment WHERE id = ? FOR UPDATE');
        $selPay->bind_param('i', $paymentId);
        $selPay->execute();
        $pay = $selPay->get_result()->fetch_assoc();
        $selPay->close();
        $reject = function ($code, $msg) use ($db, $account, $operationKeyHash) {
            // Hasil tolak dicatat durable pada operasi (replay
            // mengembalikan hasil yang sama, bukan mencoba invoice
            // lain); niat baru = operation_key baru sesudah periksa.
            $body = ['success' => false, 'message' => $msg];
            $json = json_encode($body, JSON_UNESCAPED_UNICODE);
            $upd = $db->prepare("UPDATE paylist_manual_operations SET state = 'rejected', result_code = ?, result_json = ? WHERE operation_key_hash = ? AND account = ? AND state = 'bound'");
            $upd->bind_param('isss', $code, $json, $operationKeyHash, $account);
            $upd->execute(); $upd->close();
            c2_fence_check_commit();
            $db->commit();
            return [$code, $body, true];
        };
        if (!$pay || (int)$pay['id_pelanggan'] !== $idPelanggan) {
            return $reject(404, 'Invoice tidak ditemukan untuk pelanggan ini.');
        }
        $base = paylist_base_from_payment_row($pay);
        $kode = $pay['kode_unik'] !== null ? (int)$pay['kode_unik'] : null;
        if ($kode !== $kode0 || (int)ceil($base) !== (int)ceil($base0)) {
            // Dasar/kode berubah sejak nominal kunci dipilih: ulangi
            // transaksi utuh dengan nominal kunci yang benar (tetap
            // invoice yang sama — bukan retarget).
            $db->rollback();
            return [0, ['success' => false, 'message' => 'rebind-nominal'], false];
        }
        if ((string)$pay['status'] !== 'UNPAID') {
            return $reject(409, 'Invoice target sudah diproses jalur lain (target basi) — ditolak, tidak dialihkan ke invoice berikutnya.');
        }
        $namaPelanggan = (string)($pay['nama_pelanggan'] ?? '');
        $layanan = (string)($pay['layanan'] ?? '');
        $tagihanLedger = (string)(int)ceil($base);
        $idtrx = (string)$pay['idtrx'];

        $selDup = $db->prepare('SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?');
        $selDup->bind_param('s', $idtrx);
        $selDup->execute();
        $nDup = (int)$selDup->get_result()->fetch_assoc()['n'];
        $selDup->close();
        if ($nDup > 0) {
            return $reject(409, 'Pemasukan untuk idtrx ini sudah ada.');
        }
        // Audit42-A P1 lock kode NULL, arah auto-first lintas
        // nominal berbeda: invoice kode NULL mengunci nominal
        // DASAR, sedangkan auto mengunci nominal harapan — kunci
        // nominal tidak menyerikan keduanya, kunci pelanggan
        // bersama (FOR UPDATE di atas, urutan sama dengan apply)
        // yang menyerikan. Snapshot baca transaksi ini baru
        // terbuka sesudah kunci pelanggan (sebelumnya hanya locking
        // read), jadi pindai klaim di sini SEGAR terhadap settlement
        // auto/manual pelanggan+dasar sama yang commit selagi
        // manual menunggu kunci pelanggan. Klaim jalur lain
        // <600 detik atas pelanggan+dasar sama dalam rentang
        // nominal harapan (nominal berapa pun) = 409 dugaan
        // pencatatan ganda pembayaran yang sama. Arah sebaliknya
        // (manual-first) ditahan apply lewat baca ledger segar
        // sesudah kunci pelanggan (paylist_legacy_fresh_hold).
        if ($kode === null) {
            $baseIntNull = (int)ceil($base);
            $loNull = $baseIntNull + (int)ceil($baseIntNull * 0.007) + 1;
            $hiNull = $baseIntNull + (int)ceil($baseIntNull * 0.007) + 9999;
            $selRecentNull = $db->prepare("SELECT c.amount, c.identity_key, TIMESTAMPDIFF(SECOND, c.claimed_at, NOW()) AS age_seconds FROM paylist_spent_claims c JOIN payment p ON p.id = c.payment_id WHERE p.id_pelanggan = ? AND CAST(p.tagihan AS DECIMAL(14,2)) = ? AND c.amount BETWEEN ? AND ? AND c.claimed_at >= DATE_SUB(NOW(), INTERVAL 600 SECOND) AND c.payment_id <> ? ORDER BY c.claimed_at DESC LIMIT 1");
            $selRecentNull->bind_param('iiiii', $idPelanggan, $baseIntNull, $loNull, $hiNull, $paymentId);
            $selRecentNull->execute();
            $recentNull = $selRecentNull->get_result()->fetch_assoc();
            $selRecentNull->close();
            if ($recentNull) {
                return $reject(409,
                    'Pelanggan+dasar ini baru saja dilunasi jalur lain (klaim Rp ' . (int)$recentNull['amount']
                    . ', umur ' . (int)$recentNull['age_seconds'] . ' dtk, kode unik NULL) — diduga pencatatan ganda '
                    . 'pembayaran yang sama lintas nominal; tidak ada override. Periksa ledger/log sebelum mencatat manual lagi.');
            }
        }
        // Klaim spent manual-ledger atomik (kode ada). Klaim jalur
        // lain <600 detik = 409 tanpa override. Kode NULL: tanpa
        // klaim nominal; cek segar di atas + ledger permanen
        // per-event yang menahan event berikutnya.
        $manualClaimStatus = 'kode-unik-null';
        if ($kode !== null) {
            $expectedManual = paylist_expected_nominal($base, $kode);
            [$manualClaimStatus, $manualClaimInfo] = paylist_manual_claim_plant($db, $expectedManual, $paymentId, $idtrx);
            if ($manualClaimStatus === 'exists-recent') {
                return $reject(409,
                    'Nominal Rp ' . $expectedManual . ' baru saja dilunasi jalur lain (klaim '
                    . ($manualClaimInfo['identity_key'] ?? '') . ', umur '
                    . (int)($manualClaimInfo['age_seconds'] ?? 0)
                    . ' dtk) — diduga pencatatan ganda pembayaran yang sama; tidak ada override. '
                    . 'Pembayaran sah kedua dipulihkan lewat rekonsiliasi manual berbukti.');
            }
        }
        $updPay = $db->prepare("UPDATE payment SET status = 'PAID', metode = 'manual' WHERE id = ? AND status = 'UNPAID'");
        $updPay->bind_param('i', $paymentId);
        $updPay->execute();
        $claimed = $updPay->affected_rows;
        $updPay->close();
        if ($claimed !== 1) {
            return $reject(409, 'Invoice target sudah diproses jalur lain (target basi) — ditolak.');
        }
        $ins = $db->prepare("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?, 'manual')");
        $ins->bind_param('sissss', $idtrx, $idPelanggan, $namaPelanggan, $layanan, $tagihanLedger, $tanggalPembayaran);
        $ins->execute();
        $ins->close();
        $masaPppoe = 30;
        $selMasa = $db->prepare('SELECT masa_aktif FROM pppoe WHERE name = ?');
        $selMasa->bind_param('s', $layanan);
        $selMasa->execute();
        $rowMasa = $selMasa->get_result()->fetch_assoc();
        $selMasa->close();
        if ($rowMasa) $masaPppoe = (int)$rowMasa['masa_aktif'];
        $poin = 0;
        $selPoin = $db->prepare('SELECT poin FROM poin_status WHERE status_pembayaran = ?');
        $statusLama = (string)($pel['status_pembayaran'] ?? '');
        $selPoin->bind_param('s', $statusLama);
        $selPoin->execute();
        $rowPoin = $selPoin->get_result()->fetch_assoc();
        $selPoin->close();
        if ($rowPoin) $poin = (int)$rowPoin['poin'];
        $updPel = $db->prepare("UPDATE pelanggan SET status_pembayaran = 'PAID', masa_aktif = COALESCE(masa_aktif, 0) + ?, poin = COALESCE(poin, 0) + ? WHERE id_pelanggan = ?");
        $updPel->bind_param('iii', $masaPppoe, $poin, $idPelanggan);
        $updPel->execute();
        $updPel->close();
        // 5) mitra bonus terkunci (urutan sama dengan auto).
        $namaMitra = $pay['nama_mitra'] ?? null;
        if ($namaMitra !== null && $namaMitra !== '') {
            $selBonus = $db->prepare('SELECT saldo_tambahan FROM saldo_mitra WHERE nama_mitra = ?');
            $selBonus->bind_param('s', $namaMitra);
            $selBonus->execute();
            $rowBonus = $selBonus->get_result()->fetch_assoc();
            $selBonus->close();
            if ($rowBonus && $rowBonus['saldo_tambahan'] !== null) {
                $tambahan = (int)$rowBonus['saldo_tambahan'];
                $selMitra = $db->prepare('SELECT saldo FROM mitra WHERE nama_mitra = ? FOR UPDATE');
                $selMitra->bind_param('s', $namaMitra);
                $selMitra->execute();
                $rowMitra = $selMitra->get_result()->fetch_assoc();
                $selMitra->close();
                if ($rowMitra) {
                    $before = (int)$rowMitra['saldo'];
                    $updMitra = $db->prepare('UPDATE mitra SET saldo = saldo + ? WHERE nama_mitra = ?');
                    $updMitra->bind_param('is', $tambahan, $namaMitra);
                    $updMitra->execute();
                    $updMitra->close();
                    $noteBonus = 'Bonus saldo';
                    $after = $before + $tambahan;
                    $tanggalBayarWib = $tanggalPembayaran . ' ' . (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('H:i:s');
                    $insHist = $db->prepare('INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)');
                    $insHist->bind_param('siisss', $namaMitra, $before, $after, $tambahan, $tanggalBayarWib, $noteBonus);
                    $insHist->execute();
                    $insHist->close();
                }
            }
        }
        if (!empty($pel['router'])) {
            [$provId, $provGen] = paylist_mikrotik_prov_create($db, $paymentId, $idPelanggan, (string)$idPelanggan, $layanan, (string)$pel['router'], $statusLama, 'manual');
            paylist_effect_enqueue($db, $paymentId, 'mikrotik', [
                'source' => 'manual',
                'id_pelanggan' => (string)$idPelanggan,
                'nama_pelanggan' => $namaPelanggan,
                'layanan' => $layanan,
                'router' => (string)$pel['router'],
                'provisioning_id' => $provId,
                'generation' => $provGen,
            ], 'manual');
        }
        if (!empty($pel['no_hp'])) {
            paylist_effect_enqueue($db, $paymentId, 'wa', [
                'source' => 'manual',
                'phone' => (string)$pel['no_hp'],
                'template' => 'receipt',
                'id_pelanggan' => (string)$idPelanggan,
                'nama_pelanggan' => $namaPelanggan,
                'layanan' => $layanan,
            ], 'manual');
        }
        $body = ['success' => true,
            'message' => 'Pembayaran manual berhasil diproses. Struk ' . $idtrx
                . ' tercatat tanggal ' . $tanggalPembayaran
                . ' (Asia/Jakarta); notifikasi + aktivasi layanan diantrikan (outbox manual, provisioning pending).',
            'manual_claim' => $manualClaimStatus,
            'tanggal_pembayaran' => $tanggalPembayaran,
            'idtrx' => $idtrx,
            'payment_id' => $paymentId,
            'operation_key' => $operationKey,
            'scope' => 'installation-wide-finance'];
        // Kunci mentah tidak pernah disimpan: result_json tanpa
        // operation_key (respons HTTP tetap memuatnya untuk klien).
        $bodySimpan = $body;
        unset($bodySimpan['operation_key']);
        $json = json_encode($bodySimpan, JSON_UNESCAPED_UNICODE);
        $updOp = $db->prepare("UPDATE paylist_manual_operations SET state = 'settled', result_code = 200, result_json = ?, idtrx = ?, amount = ? WHERE operation_key_hash = ? AND account = ? AND state = 'bound'");
        $amountOp = $kode !== null ? paylist_expected_nominal($base, $kode) : (int)ceil($base);
        $updOp->bind_param('ssiss', $json, $idtrx, $amountOp, $operationKeyHash, $account);
        $updOp->execute();
        $opDone = $updOp->affected_rows;
        $updOp->close();
        if ($opDone !== 1) throw new RuntimeException('hasil operasi manual gagal dicatat');
        c2_fence_check_commit();
        $db->commit();
        return [200, $body, true];
    } catch (Throwable $e) {
        // Rollback eksplisit sebelum retry (1213/1205/1020).
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $errno = (int)$e->getCode();
        if ($errno === 1213 || $errno === 1205 || $errno === 1020) {
            return [0, ['success' => false, 'message' => 'deadlock-' . $errno], false];
        }
        return [500, ['success' => false, 'message' => 'Gagal memproses pembayaran manual (fail-closed): ' . $e->getMessage()], true];
    }
}

// Retry transaksi utuh terbatas (deadlock/lock-wait/1020/rebind
// nominal); ikatan operasi+invoice TIDAK berubah antar percobaan.
$hasil = null;
for ($percobaan = 1; $percobaan <= 3; $percobaan++) {
    $hasil = a41_manual_attempt($db, $paymentId, $idPelanggan, $operationKey, $operationKeyHash, $sessionUser, $tanggalPembayaran, $account);
    if ($hasil[0] !== 0) break;
    if ($percobaan < 3) usleep((int)(50000 * $percobaan + random_int(0, 50000)));
}
if ($hasil[0] === 0) {
    // Operasi tetap 'bound' durable: klien retry operation_key yang
    // sama melanjutkan invoice yang sama, bukan invoice berikutnya.
    a41_out(409, ['success' => false, 'message' => 'Pembayaran manual tertahan deadlock sesudah 3 percobaan — tidak ada settlement; ulangi dengan operation_key yang sama untuk invoice yang sama.',
        'operation_key' => $operationKey, 'payment_id' => $paymentId]);
}
a41_out($hasil[0], $hasil[1]);
