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
// finance). Operator dan role lain ditolak fail-closed.
$finUser = rs_getUser($conn, (string)$_SESSION['username']);
if (!$finUser || !in_array($finUser['role'] ?? null, ['super administrator', 'administrator', 'finance'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'forbidden_finance_role']);
    exit;
}

// Kredensial sesi admin (setelah connect router). TIDAK lagi dipakai
// langkah MikroTik di bawah — sejak perbaikan lintas-router 12 Nov 2026
// kredensial selalu diambil dari tabel router per pelanggan.
$API_HOST     = $_SESSION['api_host'] ?? '';
$API_USERNAME = $_SESSION['api_username'] ?? '';
$API_PASSWORD = $_SESSION['api_password'] ?? '';

// Audit39 P0: klien HANYA menunjuk pelanggan. Nama, layanan,
// nominal, dan tanggal pembayaran DITURUNKAN SERVER dari baris
// proforma/pelanggan terkunci + tanggal server — nilai kiriman
// klien (termasuk backdate) diabaikan, sehingga nominal ledger
// tidak bisa dimanipulasi dan jendela ledger 7 hari tidak bisa
// dilewati dengan tanggal mundur.
$idPelangganRaw = $_POST['id'] ?? null;
if ((!is_string($idPelangganRaw) && !is_int($idPelangganRaw))
    || !preg_match('/^\d+$/', (string)$idPelangganRaw)
    || (int)$idPelangganRaw <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Data tidak lengkap.']);
    exit;
}
$idPelanggan       = (int)$idPelangganRaw;
// Audit40 poin 2: tanggal pencatatan manual = tanggal server zona
// Asia/Jakarta eksplisit (DateTimeZone), bukan timezone container/
// DB/default PHP. Catat terlambat tercatat tanggal pencatatan.
$tanggalPembayaran = qris_tanggal_wib();
$metode            = "Manual";
$user              = $_SESSION['username'];

// Pembatasan router/tenant (12 Nov 2026): pembayaran hanya boleh
// dicatat untuk pelanggan di router yang diizinkan bagi user ini;
// lintas router = 404 (tidak bisa dibedakan dari id tidak ada).
$routerScope = rs_requireCustomerAccess($conn, $_SESSION['username'], $idPelanggan, true);

// Audit31 finance/in.php (11 Des 2026): seluruh tulis uang langkah 1-9b
// berjalan dalam SATU transaksi dengan kunci baris. Sebelumnya tanpa
// transaksi/kunci, dua panggilan paralel atas pelanggan yang sama
// sama-sama berhasil melunasi SATU proforma (pemasukan ganda, masa +60
// dengan jatuhTempo +30, poin ganda — terbukti uji konkuren A31FIN R1).
// Kirim email/WA dipindah ke SESUDAH commit dan memakai jatuhTempo yang
// dibaca ulang sesudah commit, supaya tanggal yang terkirim = nilai akhir.
$conn->begin_transaction();

// 1. Cek Proforma UNPAID
$stmtProforma = $conn->prepare("
    SELECT id, idtrx, router, nama_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik
    FROM proforma
    WHERE id_pelanggan = ?
      AND status = 'UNPAID'
      AND tanggal_terbit <= CURDATE()
    ORDER BY tanggal_terbit ASC
    LIMIT 1
    FOR UPDATE
");

$stmtProforma->bind_param("i", $idPelanggan);
$stmtProforma->execute();
$resProforma  = $stmtProforma->get_result();
$dataProforma = $resProforma->fetch_assoc();
$stmtProforma->close();

if (!$dataProforma) {
    $conn->rollback();
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Tidak ditemukan tagihan (proforma UNPAID) untuk pelanggan ini.']);
    exit;
}

// Scope tenant baris proforma: router proforma (bila terisi) wajib
// sama dengan router pelanggan yang sudah lolos cek akses.
if (!empty($dataProforma['router']) && (string)$dataProforma['router'] !== (string)$routerScope) {
    $conn->rollback();
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Pelanggan tidak ditemukan']);
    exit;
}
$proformaIdMan   = (int)$dataProforma['id'];
$idtrxProforma   = $dataProforma['idtrx'];
$tagihanProforma = $dataProforma['tagihan'];
$biaya_instalasi = $dataProforma['biaya_instalasi'];
$diskon          = $dataProforma['diskon'];
// Nominal ledger turunan server: dasar proforma (total_tagihan /
// komponen), bukan tagihan kiriman klien.
$namaPelanggan   = (string)($dataProforma['nama_pelanggan'] ?? '');
$layanan         = (string)($dataProforma['layanan'] ?? '');
$tagihanInput    = (string)(int)ceil(qris_base_from_proforma_row($dataProforma));

// 2. Update Status Proforma -> PAID (hanya bila masih UNPAID — penjaga
// pembayaran ganda; lihat catatan transaksi di atas).
$stmtUpdateProforma = $conn->prepare("UPDATE proforma SET status = 'PAID', tanggal_bayar = NOW() WHERE idtrx = ? AND status = 'UNPAID'");
$stmtUpdateProforma->bind_param("s", $idtrxProforma);
if (!$stmtUpdateProforma->execute()) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Gagal update proforma: ' . $stmtUpdateProforma->error]);
    exit;
}
// Penulis kedua yang lolos SELECT sebelum commit penulis pertama akan
// mendapati 0 baris (sudah PAID) — tolak sebagai konflik, bukan melunasi
// proforma yang sama dua kali.
if ($stmtUpdateProforma->affected_rows !== 1) {
    $stmtUpdateProforma->close();
    $conn->rollback();
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'Tagihan sudah diproses (kemungkinan pembayaran ganda).']);
    exit;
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
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Gagal mencatat pemasukan: ' . $errPemasukan]);
    exit;
}
$stmt->close();

// Audit38: tanam klaim spent manual-ledger DI DALAM transaksi ini
// atas nominal harapan QRIS proforma manual (dasar + fee + kode
// unik), agar event Paylist atas pembayaran yang sama tertahan
// review dan tidak melunasi proforma berikutnya otomatis. Klaim
// pemenang yang baru lahir <10 menit (lomba manual vs otomatis /
// pencatatan ganda) = rollback + 409, tepat satu settlement.
// Kode unik NULL: nominal QRIS tidak diketahui, tidak ada klaim
// yang ditanam; rekonsiliasi ledger 7 hari (pelanggan+dasar) di
// matcher/apply yang menahan event-nya.
$manualClaimStatus = 'kode-unik-null';
if (($dataProforma['kode_unik'] ?? null) !== null) {
    try {
        $expectedManual = qris_expected_nominal(qris_base_from_proforma_row($dataProforma), (int)$dataProforma['kode_unik']);
        [$manualClaimStatus, $manualClaimInfo] = qris_manual_claim_plant($conn, $expectedManual, $proformaIdMan);
    } catch (Throwable $e) {
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Gagal menanam klaim ledger manual (fail-closed, pembayaran manual dibatalkan): ' . $e->getMessage()]);
        exit;
    }
    if ($manualClaimStatus === 'exists-recent') {
        $conn->rollback();
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Nominal Rp ' . $expectedManual . ' baru saja dilunasi jalur lain (klaim ' . ($manualClaimInfo['claim_kind'] ?? '') . ', umur ' . (int)($manualClaimInfo['age_seconds'] ?? 0) . ' dtk) — diduga pencatatan ganda pembayaran yang sama; periksa ledger/log sebelum mencatat manual lagi.']);
        exit;
    }
}

// 4. Ambil Data Pelanggan
$stmtPelanggan = $conn->prepare("SELECT no_hp, email, masa_aktif, username, status_pembayaran, router FROM pelanggan WHERE id_pelanggan = ? FOR UPDATE");
$stmtPelanggan->bind_param('i', $idPelanggan);
$stmtPelanggan->execute();
$dataPelanggan = $stmtPelanggan->get_result()->fetch_assoc();
$stmtPelanggan->close();

if (!$dataPelanggan) {
    $conn->rollback();
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Pelanggan tidak ditemukan.']);
    exit;
}

$noHp           = $dataPelanggan['no_hp'];
$masaAktifLama  = (int)$dataPelanggan['masa_aktif'];
$usernameppoe   = $dataPelanggan['username'];
$statusLama     = $dataPelanggan['status_pembayaran'];
$emailPelanggan = $dataPelanggan['email'];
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
        email_flag = NULL
    WHERE id_pelanggan = ?
");
$stmtUpdate->bind_param("si", $jatuhTempoBaru, $idPelanggan);
if (!$stmtUpdate->execute()) {
    $errPelanggan = $stmtUpdate->error;
    $stmtUpdate->close();
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Gagal update pelanggan: ' . $errPelanggan]);
    exit;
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
try {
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
    if (!empty($emailPelanggan)) {
        qris_effect_enqueue($conn, $proformaIdMan, 'email', [
            'email' => $emailPelanggan,
            'id_pelanggan' => (int)$idPelanggan,
            'nama_pelanggan' => $namaPelanggan,
            'layanan' => $layanan,
            'total' => (float)$tagihanProforma,
            'expired' => $tanggalExpired,
            'idtrx' => $idtrx,
        ], 'manual');
    }
    if (!empty($noHp)) {
        $messageMan = "*Pelanggan Yth*,\n\n"
            . "Pembayaran tagihan kamu sudah kami terima, berikut detail layanan kamu saat ini:\n\n"
            . "*ID:* $idPelanggan\n"
            . "*Nama:* $namaPelanggan\n"
            . "*Layanan:* $layanan\n"
            . "*Berlaku Sampai:* $tanggalExpired\n\n"
            . "Demikian informasi yang dapat kami sampaikan.\n\n"
            . "Salam";
        qris_effect_enqueue($conn, $proformaIdMan, 'wa', [
            'phone' => $noHp,
            'message' => $messageMan,
            'id_pelanggan' => (int)$idPelanggan,
        ], 'manual');
    }
} catch (Throwable $e) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Gagal mengantrikan efek: ' . $e->getMessage()]);
    exit;
}

// Commit — SEMUA tulis uang + antrean outbox sudah final. Efek luar
// diantrikan DALAM transaksi di atas, sehingga tidak ada notifikasi /
// provisioning untuk pembayaran yang akhirnya rollback (A34-MT).
$conn->commit();

// A34-MT: tidak ada kirim langsung di sini. Email/WA + MikroTik sudah
// diantrikan ke outbox sebelum commit; worker (effect_worker.php, cron
// tiap menit) yang mengeksekusi. Respons TIDAK mengklaim layanan aktif
// — aktivasi menunggu verifikasi profil MikroTik (read-back) oleh
// worker; bila provisioning gagal permanen, pembayaran tetap PAID dan
// pemulihan dilakukan operator via requeue (lihat mikrotik_requeue.php).

rs_audit($conn, $_SESSION['username'], 'catat_pembayaran', rs_customerRouter($conn, (int)$idPelanggan), (int)$idPelanggan, $idtrx);

mysqli_close($conn);

// Mengembalikan respons JSON ke JavaScript AJAX
// A34-MT: pembayaran PAID + struk tercatat; notifikasi + aktivasi
// layanan diantrikan (outbox, provisioning pending). Jangan klaim
// layanan aktif di sini — verifikasi MikroTik dilakukan worker.
$pesanHasil = 'Pembayaran manual berhasil diproses dan dikonfirmasi! Struk ' . $idtrx . ' tercatat; notifikasi + aktivasi layanan diantrikan (outbox, provisioning pending).';
echo json_encode([
    'success' => true,
    'message' => $pesanHasil,
    'manual_claim' => $manualClaimStatus ?? 'tidak-diketahui'
]);