<?php
// Audit40 poin 1/2/4 (keputusan owner 12 Des 2026 17:12 WIB):
// jalur KANONIS pembayaran manual tunai warganet.
//
// Jalur lama finance/in.php + cust/in.php TETAP stub 410 (GET,
// nominal dari klien, tanpa CSRF/izin/scope/klaim). Berkas ini rute
// baru yang jelas, porting pola deV2 finance/in.php yang sudah aman:
//   POST saja (405) -> sesi (401) -> CSRF (403) -> izin finance
//   eksplisit dari DB (403) -> scope tenant/router (404).
// Klien HANYA mengirim id pelanggan (+ csrf_token). Nama, layanan,
// nominal, dan tanggal pembayaran DITURUNKAN SERVER dari baris
// payment/pelanggan terkunci; tanggal = tanggal server zona
// Asia/Jakarta eksplisit (paylist_tanggal_wib, bukan timezone
// container/DB). Nilai kiriman klien lain — termasuk backdate,
// nominal, dan field override/force — TIDAK dibaca sama sekali:
// manual sesudah auto <10 menit ditolak 409 TANPA override
// (keputusan owner poin 4); pembayaran sah kedua dipulihkan lewat
// rekonsiliasi manual berbukti (paylist_manual_release).
// Klaim spent manual-ledger ditanam atomik di transaksi yang sama
// (paylist_manual_claim_plant) agar event Paylist atas pembayaran
// yang sama tertahan review, bukan melunasi payment berikutnya.
// Efek luar (WA + MikroTik) diantrikan ke outbox source='manual'
// dalam transaksi yang sama; worker yang mengeksekusi.
session_start();
require_once __DIR__ . '/../db_config.php';
require_once __DIR__ . '/../paylist/paylist_match.php';
require_once __DIR__ . '/../paylist/effect_outbox.php';

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'message' => 'Method not allowed: pembayaran manual hanya via POST.']);
    exit;
}
if (!isset($_SESSION['username']) || (string)$_SESSION['username'] === '') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
if (empty($_SESSION['csrf_token']) || !isset($_POST['csrf_token'])
    || !is_string($_POST['csrf_token'])
    || !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'csrf_invalid']);
    exit;
}
$db = $conn ?? null;
if (!($db instanceof mysqli)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'db_unavailable']);
    exit;
}
// Izin finance eksplisit dari DB (bukan dari sesi): kosakata role
// yang sama dengan menu Finance warganet/deV2. Operator dan role
// lain ditolak fail-closed.
$stmtRole = $db->prepare('SELECT role FROM users WHERE username = ? LIMIT 1');
$sessionUser = (string)$_SESSION['username'];
$stmtRole->bind_param('s', $sessionUser);
$stmtRole->execute();
$rowRole = $stmtRole->get_result()->fetch_assoc();
$stmtRole->close();
if (!$rowRole || !in_array($rowRole['role'] ?? null, ['super administrator', 'administrator', 'finance'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'forbidden_finance_role']);
    exit;
}

// Klien hanya menunjuk pelanggan.
$idRaw = $_POST['id'] ?? null;
if ((!is_string($idRaw) && !is_int($idRaw))
    || !preg_match('/^\d+$/', (string)$idRaw)
    || (int)$idRaw <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Data tidak lengkap.']);
    exit;
}
$idPelanggan = (int)$idRaw;
// Audit40 poin 2: tanggal pencatatan manual WIB eksplisit. Catat
// terlambat tercatat tanggal pencatatan, bukan tanggal terima.
$tanggalPembayaran = paylist_tanggal_wib();

function a40_manual_attempt(mysqli $db, $idPelanggan, $tanggalPembayaran, $sessionUser) {
    // Baca awal (tanpa kunci) untuk menentukan payment tujuan;
    // divalidasi ulang di dalam transaksi dengan kunci baris.
    $sel = $db->prepare("SELECT p.id, p.idtrx, p.nama_pelanggan, p.layanan, p.tagihan, p.kode_unik, p.nama_mitra
        FROM payment p
        WHERE p.id_pelanggan = ? AND p.status = 'UNPAID'
        ORDER BY p.waktu ASC, p.id ASC LIMIT 1");
    $idStr = (string)$idPelanggan;
    $sel->bind_param('s', $idStr);
    $sel->execute();
    $pay0 = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$pay0) {
        return [404, ['success' => false, 'message' => 'Tidak ditemukan tagihan (payment UNPAID) untuk pelanggan ini.']];
    }
    $paymentId = (int)$pay0['id'];

    $db->begin_transaction();
    try {
        c2_fence_check_commit();
        // Kunci pelanggan + scope tenant/router: router pelanggan
        // wajib terdaftar di tabel router instalasi ini. Tabel users
        // warganet tidak punya penugasan router per pengguna, jadi
        // scope tenant = registry router instalasi; pelanggan di
        // luar registry (lintas tenant) dijawab 404, tidak bisa
        // dibedakan dari id tidak ada.
        $selPel = $db->prepare('SELECT id_pelanggan, nama_pelanggan, layanan, no_hp, status_pembayaran, router, masa_aktif, poin FROM pelanggan WHERE id_pelanggan = ? FOR UPDATE');
        $selPel->bind_param('i', $idPelanggan);
        $selPel->execute();
        $pel = $selPel->get_result()->fetch_assoc();
        $selPel->close();
        if (!$pel) {
            $db->rollback();
            return [404, ['success' => false, 'message' => 'Pelanggan tidak ditemukan']];
        }
        $selRouter = $db->prepare('SELECT router FROM router WHERE router = ? LIMIT 1');
        $routerPel = (string)($pel['router'] ?? '');
        $selRouter->bind_param('s', $routerPel);
        $selRouter->execute();
        $rowRouter = $selRouter->get_result()->fetch_assoc();
        $selRouter->close();
        if (!$rowRouter) {
            $db->rollback();
            return [404, ['success' => false, 'message' => 'Pelanggan tidak ditemukan']];
        }
        // Kunci baris payment + validasi ulang keadaan segar.
        $selPay = $db->prepare('SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, kode_unik, nama_mitra, status FROM payment WHERE id = ? FOR UPDATE');
        $selPay->bind_param('i', $paymentId);
        $selPay->execute();
        $pay = $selPay->get_result()->fetch_assoc();
        $selPay->close();
        if (!$pay || (int)$pay['id_pelanggan'] !== $idPelanggan || (string)$pay['status'] !== 'UNPAID') {
            $db->rollback();
            return [409, ['success' => false, 'message' => 'Tagihan sudah diproses (kemungkinan pembayaran ganda).']];
        }
        // Nilai turunan server.
        $namaPelanggan = (string)($pay['nama_pelanggan'] ?? '');
        $layanan = (string)($pay['layanan'] ?? '');
        $base = paylist_base_from_payment_row($pay);
        $tagihanLedger = (string)(int)ceil($base);
        $idtrx = (string)$pay['idtrx'];

        // Klaim spent manual-ledger atomik (kode unik ada). Klaim
        // jalur lain yang baru lahir <10 menit = rollback + 409
        // tanpa override (poin 4). Kode unik NULL: nominal harapan
        // tidak diketahui, tidak ada klaim; ledger 7 hari menahan.
        $manualClaimStatus = 'kode-unik-null';
        if (($pay['kode_unik'] ?? null) !== null) {
            $expectedManual = paylist_expected_nominal($base, (int)$pay['kode_unik']);
            [$manualClaimStatus, $manualClaimInfo] = paylist_manual_claim_plant($db, $expectedManual, $paymentId, $idtrx);
            if ($manualClaimStatus === 'exists-recent') {
                $db->rollback();
                return [409, ['success' => false, 'message' =>
                    'Nominal Rp ' . $expectedManual . ' baru saja dilunasi jalur lain (klaim '
                    . ($manualClaimInfo['identity_key'] ?? '') . ', umur '
                    . (int)($manualClaimInfo['age_seconds'] ?? 0)
                    . ' dtk) — diduga pencatatan ganda pembayaran yang sama; tidak ada override. '
                    . 'Pembayaran sah kedua dipulihkan lewat rekonsiliasi manual berbukti.']];
            }
        }
        // Cegah pemasukan ganda untuk idtrx yang sama.
        $selDup = $db->prepare('SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?');
        $selDup->bind_param('s', $idtrx);
        $selDup->execute();
        $nDup = (int)$selDup->get_result()->fetch_assoc()['n'];
        $selDup->close();
        if ($nDup > 0) {
            $db->rollback();
            return [409, ['success' => false, 'message' => 'Pemasukan untuk idtrx ini sudah ada.']];
        }
        // Klaim payment atomik: hanya bila masih UNPAID.
        $updPay = $db->prepare("UPDATE payment SET status = 'PAID', metode = 'manual' WHERE id = ? AND status = 'UNPAID'");
        $updPay->bind_param('i', $paymentId);
        $updPay->execute();
        $claimed = $updPay->affected_rows;
        $updPay->close();
        if ($claimed !== 1) {
            $db->rollback();
            return [409, ['success' => false, 'message' => 'Tagihan sudah diproses (kemungkinan pembayaran ganda).']];
        }
        // Ledger pemasukan manual, tanggal WIB turunan server.
        $ins = $db->prepare("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?, 'manual')");
        $ins->bind_param('sissss', $idtrx, $idPelanggan, $namaPelanggan, $layanan, $tagihanLedger, $tanggalPembayaran);
        $ins->execute();
        $ins->close();
        // Masa aktif dari pppoe menurut layanan (pola apply), poin
        // dari poin_status menurut status lama (dibaca terkunci).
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
        // Bonus mitra: pola sama dengan paylist_apply (hanya bila
        // payment diarahkan mitra terdaftar di saldo_mitra).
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
        // Efek luar diantrikan source='manual', log_id = payment.id
        // (kunci unik (source, log_id, kind) mencegah tabrakan
        // dengan baris log QRIS). Pelanggan sudah terkunci, jadi
        // generation provisioning serial terhadap settlement lain.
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
        c2_fence_check_commit();
        $db->commit();
        return [200, ['success' => true,
            'message' => 'Pembayaran manual berhasil diproses. Struk ' . $idtrx
                . ' tercatat tanggal ' . $tanggalPembayaran
                . ' (Asia/Jakarta); notifikasi + aktivasi layanan diantrikan (outbox manual, provisioning pending).',
            'manual_claim' => $manualClaimStatus,
            'tanggal_pembayaran' => $tanggalPembayaran,
            'idtrx' => $idtrx]];
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $errno = (int)$e->getCode();
        if ($errno === 1213 || $errno === 1205 || $errno === 1020) {
            return [0, ['success' => false, 'message' => 'deadlock-' . $errno]];
        }
        return [500, ['success' => false, 'message' => 'Gagal memproses pembayaran manual (fail-closed): ' . $e->getMessage()]];
    }
}

// Retry transaksi utuh terbatas untuk deadlock/lock-wait (pola
// paylist_apply_payment Audit39); percobaan gagal rollback penuh.
$hasil = null;
for ($percobaan = 1; $percobaan <= 3; $percobaan++) {
    $hasil = a40_manual_attempt($db, $idPelanggan, $tanggalPembayaran, $sessionUser);
    if ($hasil[0] !== 0) break;
    if ($percobaan < 3) usleep((int)(50000 * $percobaan + random_int(0, 50000)));
}
if ($hasil[0] === 0) {
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'Pembayaran manual tertahan deadlock sesudah 3 percobaan — tidak ada settlement; ulangi sesudah memeriksa ledger.']);
    exit;
}
http_response_code($hasil[0]);
echo json_encode($hasil[1]);
