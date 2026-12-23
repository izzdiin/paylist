<?php
namespace Midtrans;

// Audit60: handler tidak lagi memakai SDK Notification (yang
// memanggil api.midtrans.com sendiri dengan isProduction
// hardcode). Payload mentah dibaca, signature diverifikasi
// eksplisit, lalu status otoritatif terautentikasi WAJIB untuk
// semua transisi finansial; env UNSET/API gagal = fail-closed
// antrean retry durable + karantina, nol transisi/kredit. Fetch
// otoritatif tanpa lock DB/transaksi terbuka.
require_once('../db_config.php');
if (isset($conn) && $conn instanceof \mysqli) { $conn->query("SET @paylist_writer_version = 2"); } // Audit57 fenced rollback
ini_set('display_errors','0'); ini_set('log_errors','1');
require_once('../paylist/callback_alloc.php'); // Audit57/60: binding + otoritatif + retry
require_once('midtrans-php-master/Midtrans.php'); // hanya Config; Notification tidak dipakai
require_once('../router/routeros_api.class.php');

Config::$isProduction = \paylist_cb_midtrans_is_production();

$result = $conn->query("SELECT serverKey, idMerchant FROM midtrans LIMIT 1");
$midtransMerchantId = null;
if ($result && $result->num_rows > 0) {
    $row = $result->fetch_assoc();
    Config::$serverKey = $row['serverKey'];
    $midtransMerchantId = $row['idMerchant'] ?? null;
} else {
    die("Server key tidak ditemukan dalam database.");
}

$rawInput = php_sapi_name() === 'cli' ? stream_get_contents(STDIN) : file_get_contents('php://input');
$notif = json_decode((string)$rawInput);
if (!is_object($notif) || !isset($notif->order_id, $notif->transaction_status, $notif->status_code, $notif->gross_amount, $notif->signature_key)) {
    http_response_code(400);
    error_log("Status handler: payload tidak lengkap");
    $conn->close();
    exit;
}
$transaction = $notif->transaction_status;
$order_id = $notif->order_id;
$type = $notif->payment_type ?? '';
$gross_amount = isset($notif->gross_amount) ? (float)$notif->gross_amount : 0.0;
$gross_present = isset($notif->gross_amount) && is_numeric($notif->gross_amount);
$currency = isset($notif->currency) ? strtoupper((string)$notif->currency) : 'IDR';
$currency_present = isset($notif->currency);
$merchant_id_cb = isset($notif->merchant_id) ? (string)$notif->merchant_id : null;
$fraud_status = isset($notif->fraud_status) ? $notif->fraud_status : null;
$paid_at_ts = null;
$sig_expected = hash('sha512', (string)$order_id . (string)($notif->status_code ?? '') . (string)($notif->gross_amount ?? '') . Config::$serverKey);
if (!isset($notif->signature_key) || !hash_equals($sig_expected, (string)$notif->signature_key)) {
    http_response_code(403);
    error_log("Status handler: signature tidak valid untuk order " . $order_id);
    $conn->close();
    exit;
}
if (!paylist_cb_midtrans_status_code_ok((string)$transaction, $fraud_status, (string)($notif->status_code ?? ''))) {
    http_response_code(403);
    error_log("Status handler: status_code bertanda tangan tidak cocok transaction_status untuk order " . $order_id);
    $conn->close();
    exit;
}
$payloadSafe = [
    'order_id' => (string)$order_id,
    'status_code' => (string)$notif->status_code,
    'gross_amount' => (string)$notif->gross_amount,
    'transaction_status' => (string)$transaction,
    'fraud_status' => $fraud_status !== null ? (string)$fraud_status : null,
    'currency' => $currency_present ? $currency : null,
    'payment_type' => (string)($type ?? ''),
    'merchant_id' => (string)($merchant_id_cb ?? ''),
    'transaction_id' => isset($notif->transaction_id) ? (string)$notif->transaction_id : '',
];
// Fetch otoritatif: tidak ada transaksi/lock DB terbuka di titik ini.
$auth = paylist_cb_midtrans_authoritative((string)$order_id, (string)Config::$serverKey, (string)($midtransMerchantId ?? ''), $payloadSafe);
if ($auth['state'] !== 'ok') {
    $enqueued = !empty($auth['retryable'])
        ? paylist_cb_retry_enqueue($conn, 'midtrans', (string)$order_id, $payloadSafe, (string)$auth['reason'])
        : false;
    try { [$payQ] = paylist_cb_resolve_payment($conn, 'midtrans', (string)$order_id); } catch (\Throwable $e) { $payQ = null; }
    paylist_cb_quarantine($conn, 'midtrans', (string)$order_id,
        $payQ ? (int)$payQ['id'] : null, $payQ ? $payQ['id_pelanggan'] : null,
        $payQ ? (int)ceil((float)$payQ['tagihan']) : null, $payQ ? (int)ceil((float)$payQ['tagihan']) : null,
        $gross_present ? $gross_amount : null, $currency, (string)$auth['reason']);
    if (!empty($auth['retryable']) && !$enqueued) http_response_code(500);
    error_log("Status handler: otoritatif " . $auth['state'] . " untuk order " . $order_id . " retry=" . ($enqueued ? 'queued' : 'no'));
    $conn->close();
    exit;
}
[$txnSt, $txnWhy] = paylist_cb_bind_txn($conn, 'midtrans', (string)$order_id, (string)($auth['transaction_id'] ?? ''));
if ($txnSt === 'conflict' || $txnSt === 'error') {
    try { [$payQ] = paylist_cb_resolve_payment($conn, 'midtrans', (string)$order_id); } catch (\Throwable $e) { $payQ = null; }
    paylist_cb_quarantine($conn, 'midtrans', (string)$order_id,
        $payQ ? (int)$payQ['id'] : null, $payQ ? $payQ['id_pelanggan'] : null,
        $payQ ? (int)ceil((float)$payQ['tagihan']) : null, $payQ ? (int)ceil((float)$payQ['tagihan']) : null,
        $gross_present ? $gross_amount : null, $currency, (string)$txnWhy);
    error_log("Status handler: transaction_id conflict untuk order " . $order_id);
    $conn->close();
    exit;
}

// Petakan status Midtrans ke status internal.
// 'capture' (kartu kredit) hanya dianggap lunas bila fraud_status = accept;
// 'challenge' menunggu peninjauan sehingga dicatat PENDING.
if ($transaction === 'settlement') {
    $status = 'PAID';
} elseif ($transaction === 'capture') {
    if ($fraud_status === 'accept') {
        $status = 'PAID';
    } elseif ($fraud_status === 'deny') {
        $status = 'DENY';
    } else {
        $status = 'PENDING';
    }
} elseif ($transaction === 'pending') {
    $status = 'PENDING';
} elseif ($transaction === 'deny') {
    $status = 'DENY';
} elseif ($transaction === 'expire') {
    $status = 'EXPIRED';
} elseif ($transaction === 'cancel') {
    $status = 'CANCEL';
} else {
    $status = 'Unknown';
}

// Muat baris transaksi terbaru untuk order ini (idtrx lama bisa ganda di database)
try { [$pay, $cbResolveWhy] = paylist_cb_resolve_payment($conn, 'midtrans', $order_id); }
catch (Throwable $e) { $pay = null; $cbResolveWhy = 'tabel alokasi callback tidak tersedia — karantina manual'; }

if (!$pay) {
    if ($status === 'PAID') {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, null, null, null, null, $gross_present ? $gross_amount : null, $currency, (string)($cbResolveWhy ?? 'order tidak ditemukan — karantina manual'));
    }
    error_log("Status handler: order tidak ditemukan: " . $order_id);
    exit;
}
if ($status === 'PAID') {
    // Audit57: akun/merchant + mata uang wajib cocok bila dinyatakan;
    // selain itu karantina manual durable, tanpa kredit/flip status.
    if ($currency !== 'IDR') {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), (int)ceil((float)$pay['tagihan']), $gross_present ? $gross_amount : null, $currency, 'mata uang callback bukan IDR — karantina manual');
        $conn->close(); exit;
    }
    // Audit60: otoritatif sudah wajib lolos di kepala handler
    // untuk semua transisi; di sini hanya hasilnya dipakai.
    $authVerified = true;
    $authPaidAtTs = $auth['paid_at_ts'];
    // Audit58 exact: binding checkout + nominal persis + akun.
    $exactOpts = [
        'provider' => 'midtrans',
        'merchant_account' => (string)($midtransMerchantId ?? ''),
        'merchant_field_ok' => $merchant_id_cb === null
            || ($midtransMerchantId !== null && (string)$midtransMerchantId !== '' && $merchant_id_cb === (string)$midtransMerchantId),
        'currency_present' => $currency_present,
        'currency_required' => true,
        'payment_type' => $authVerified && ($auth['payment_type'] ?? '') !== '' ? (string)$auth['payment_type'] : (string)($type ?? ''),
        'authoritative_verified' => $authVerified,
        'authoritative_paid_at_ts' => $authPaidAtTs,
    ];
    try { $alloc0 = paylist_cb_alloc_lookup($conn, 'midtrans', $order_id); }
    catch (Throwable $e) { $alloc0 = null; }
    [$exactOk, $exactWhy] = paylist_cb_exact_check($pay, $gross_present ? $gross_amount : null, $alloc0, $exactOpts);
    if (!$exactOk) {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), (int)ceil((float)$pay['tagihan']), $gross_present ? $gross_amount : null, $currency, (string)$exactWhy);
        error_log("Status handler: exact-check gagal untuk order " . $order_id);
        $conn->close(); exit;
    }
}

if ($status === 'Unknown') {
    paylist_cb_quarantine($conn, 'midtrans', (string)$order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), (int)ceil((float)$pay['tagihan']), $gross_present ? $gross_amount : null, $currency, 'transaction_status ' . (string)$transaction . ' di luar kebijakan otomatis — karantina manual');
    $conn->close();
    exit;
}
if ($status !== 'PAID') {
    // Status non-lunas: perbarui status saja dari UNPAID/PENDING;
    // jangan pernah menurunkan PAID/EXPIRED/CANCEL/DENY (callback
    // pending yang tiba terlambat tidak menghidupkan baris final).
    // PENDING berkode unik tetap kandidat QRIS Paylist (Audit54).
    // Audit56 D36: transisi EXPIRED menulis expired_at UTC eksplisit
    // dalam UPDATE yang sama (retensi dihitung dari stempel ini,
    // bukan updated_at/waktu lokal DB).
    $stmt = $conn->prepare("UPDATE payment SET status = ?, metode = ?, expired_at = CASE WHEN ? = 'EXPIRED' THEN UTC_TIMESTAMP() ELSE expired_at END WHERE id = ? AND status IN ('UNPAID','PENDING')");
    $stmt->bind_param("sssi", $status, $type, $status, $pay['id']);
    $stmt->execute();
    $stmt->close();
    paylist_cb_retry_finish($conn, 'midtrans', (string)$order_id, 'done', 'transisi non-lunas otoritatif');
    $conn->close();
    exit;
}

// --- Jalur lunas (PAID) ---

// Audit54 — klaim lintas kanal SATU transaksi: kunci baris payment,
// baca ulang ikatan + validasi nominal dari baris tersimpan terkunci,
// klaim transisi PAID, dan seluruh kredit DB commit/rollback bersama.
// Sebelumnya klaim PAID autocommit terpisah dari transaksi kredit:
// kredit gagal = payment PAID tanpa kredit dan replay terblokir;
// ikatan/nominal juga dari baca pra-kunci yang bisa basi. QRIS
// Paylist yang menang lebih dulu terlihat sebagai status PAID di
// bawah kunci ini (atau klaim affected_rows=0) — tepat satu kredit.
// Yang terbayar tidak boleh KURANG dari tagihan tersimpan (pola
// "bayar kecil, kredit penuh"); gross boleh lebih besar (biaya kanal
// Midtrans, mis. QRIS 40.282 untuk tagihan 40.000, 21 Okt 2026).
$routerPelanggan = null;
// Audit57: transaksi settlement diulang utuh maks 3x untuk deadlock
// 1213/lock-wait 1205/1020 (sebelumnya rollback + 500, pemulihan
// hanya retry provider). Urutan kunci: nominal bersama (dasar +
// harapan + terbayar, menaik) -> pelanggan/mitra -> payment, sama
// dengan QRIS apply/manual; lomba callback tagihan A vs QRIS tagihan
// B bernominal sama serial di kunci nominal dan yang kalah
// dikarantina klaim spent/alokasi, bukan kredit kedua.
$cbAmounts = paylist_cb_amounts($pay, $gross_amount);
$cbAttempt = 0;
while (true) {
$cbAttempt++;
$conn->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
$conn->begin_transaction();
try {
paylist_cb_lock_amounts($conn, $cbAmounts);
if ((string)$pay['layanan'] === 'TopUp-Saldo') {
    $stmt = $conn->prepare("SELECT id_mitra FROM mitra WHERE no_hp = ? FOR UPDATE");
    $stmt->bind_param("s", $pay['id_pelanggan']);
    $stmt->execute();
    $cbMitra = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$cbMitra) {
        $conn->rollback();
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), paylist_cb_expected($pay), $gross_amount, $currency, 'mitra topup tidak ditemukan — karantina manual');
        $conn->close(); exit;
    }
} else {
    $stmt = $conn->prepare("SELECT id_pelanggan FROM pelanggan WHERE id_pelanggan = ? FOR UPDATE");
    $stmt->bind_param("s", $pay['id_pelanggan']);
    $stmt->execute();
    $cbPel = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$cbPel) {
        $conn->rollback();
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), paylist_cb_expected($pay), $gross_amount, $currency, 'pelanggan tagihan tidak ditemukan — karantina manual');
        $conn->close(); exit;
    }
}
$stmt = $conn->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, nama_mitra, kode_unik, status, expired_at, code_retired_at FROM payment WHERE id = ? FOR UPDATE");
$stmt->bind_param("i", $pay['id']);
$stmt->execute();
$payLocked = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$payLocked || (string)$payLocked['idtrx'] !== (string)$order_id
    || (string)$payLocked['id_pelanggan'] !== (string)$pay['id_pelanggan']
    || (string)$payLocked['layanan'] !== (string)$pay['layanan']
    || (int)ceil((float)$payLocked['tagihan']) !== (int)ceil((float)$pay['tagihan'])
    || ($payLocked['kode_unik'] === null) !== ($pay['kode_unik'] === null)
    || ($payLocked['kode_unik'] !== null && (int)$payLocked['kode_unik'] !== (int)$pay['kode_unik'])) {
    $conn->rollback();
    paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$pay['id'], $pay['id_pelanggan'], (int)ceil((float)$pay['tagihan']), paylist_cb_expected($pay), $gross_amount, $currency, 'ikatan tagihan berubah sejak baca awal — karantina manual, tidak retarget');
    error_log("Status handler: baris terkunci tidak cocok order " . $order_id);
    $conn->close();
    exit;
}
if ((string)$payLocked['status'] === 'PAID') {
    // Sudah dilunasi kanal lain / callback sebelumnya: tepat satu
    // kredit. Alokasi settled milik referensi ini = duplikat sah;
    // selain itu karantina terlihat (uang provider kedua/twin).
    $conn->rollback();
    [$cbSt, $cbWhy] = paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$payLocked['id'], $payLocked['id_pelanggan'], (int)ceil((float)$payLocked['tagihan']), (int)ceil((float)$payLocked['tagihan']), $gross_amount, $currency, 'tagihan sudah PAID sebelum callback ini — tanpa kredit kedua, karantina manual bila dana memang masuk dua kali');
    $conn->close();
    exit;
}
if (!paylist_cb_eligible($conn, $payLocked)) {
    // Audit57 kebijakan EXPIRED: EXPIRED di luar retensi D36/retired/
    // tanpa kode/expired_at tidak terbukti, dan CANCEL/DENY/FAILED/
    // REFUND/Unknown tidak diterima otomatis — karantina manual.
    $conn->rollback();
    paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$payLocked['id'], $payLocked['id_pelanggan'], (int)ceil((float)$payLocked['tagihan']), (int)ceil((float)$payLocked['tagihan']), $gross_amount, $currency, 'state tagihan ' . (string)$payLocked['status'] . ' tidak eligible settlement callback otomatis — karantina manual');
    $conn->close();
    exit;
}
[$exactOk2, $exactWhy2] = paylist_cb_exact_check($payLocked, $gross_amount, $alloc0, $exactOpts);
if (!$exactOk2) {    $conn->rollback();
    paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$payLocked['id'], $payLocked['id_pelanggan'], (int)ceil((float)$payLocked['tagihan']), (int)ceil((float)$payLocked['tagihan']), $gross_amount, $currency, (string)$exactWhy2);
    $conn->close();
    exit;
}
$isTopupCb = ((string)$payLocked['layanan'] === 'TopUp-Saldo');
$stmt = $conn->prepare($isTopupCb
    ? "SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?"
    : "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?");
$stmt->bind_param("s", $order_id);
$stmt->execute();
$nMasuk = (int)$stmt->get_result()->fetch_assoc()['n'];
$stmt->close();
if ($nMasuk > 0) {
    $conn->rollback();
    paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$payLocked['id'], $payLocked['id_pelanggan'], (int)ceil((float)$payLocked['tagihan']), (int)ceil((float)$payLocked['tagihan']), $gross_amount, $currency, 'ledger pemasukan idtrx ini sudah ada — tanpa kredit kedua, karantina manual');
    $conn->close();
    exit;
}
[$cbBind, $cbBindWhy] = paylist_cb_alloc_bind($conn, 'midtrans', $order_id, (int)$payLocked['id'], $payLocked['id_pelanggan'], (int)ceil((float)$payLocked['tagihan']), (int)$alloc0['amount_expected'], $gross_amount, $currency, 'settled', 'settlement Midtrans terverifikasi');
if ($cbBind !== 'bound') {
    $conn->rollback();
    if ($cbBind === 'conflict') {
        paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$payLocked['id'], $payLocked['id_pelanggan'], (int)ceil((float)$payLocked['tagihan']), paylist_cb_expected($payLocked), $gross_amount, $currency, (string)$cbBindWhy);
    }
    $conn->close();
    exit;
}
[$cbClaimOk, $cbClaimWhy] = paylist_cb_plant_claims($conn, $cbAmounts, 'midtrans', (int)$payLocked['id'], $order_id, $authPaidAtTs ?? null);
if (!$cbClaimOk) {
    $conn->rollback();
    paylist_cb_quarantine($conn, 'midtrans', $order_id, (int)$payLocked['id'], $payLocked['id_pelanggan'], (int)ceil((float)$payLocked['tagihan']), paylist_cb_expected($payLocked), $gross_amount, $currency, (string)$cbClaimWhy);
    $conn->close();
    exit;
}
$stmt = $conn->prepare("UPDATE payment SET status = 'PAID', metode = ? WHERE id = ? AND status IN ('UNPAID','PENDING','EXPIRED')");
$stmt->bind_param("si", $type, $payLocked['id']);
$stmt->execute();
$claimed = $stmt->affected_rows;
$stmt->close();
if ($claimed !== 1) {
    $conn->rollback();
    $conn->close();
    exit;
}
$id_pelanggan = $payLocked['id_pelanggan'];
$nama_pelanggan = $payLocked['nama_pelanggan'];
$layanan = $payLocked['layanan'];
$tagihan = $payLocked['tagihan'];
$nama_mitra = $payLocked['nama_mitra'];
$tanggal_bayar = date('Y-m-d H:i:s'); // waktu lunas (bukan waktu order dibuat)

if ($layanan === 'TopUp-Saldo') {
    // ===== Topup saldo mitra =====
    // Audit31-fix-sekunder (2): SELURUH cabang dalam satu transaksi;
    // baca saldo di bawah kunci baris (FOR UPDATE) sebagai pernyataan
    // pertama. Sebelumnya saldo dibaca tanpa kunci dan di luar
    // transaksi: dua TopUp bersamaan sama-sama membaca saldo lama,
    // UPDATE relatif membuat saldo akhir DB benar, tetapi
    // saldo_after = saldo_before + tagihan dihitung dari baca basi
    // sehingga baris saldo_history kedua salah (terbukti 3/3 putaran
    // berjeda: dua baris 100000->150000 padahal saldo akhir 200000).
    // Kunci baris menyerikan urutan TopUp: eksekusi kedua menunggu
    // commit pertama, lalu membaca saldo segar. (Audit54: transaksi
    // luar yang sama dengan klaim payment di atas.)
    try {
        $mitra_id = null;
        $mitra_nama = null;
        $saldo_before = null;
        $stmt = $conn->prepare("SELECT id_mitra, nama_mitra, saldo FROM mitra WHERE no_hp = ? FOR UPDATE");
        $stmt->bind_param("s", $id_pelanggan);
        $stmt->execute();
        $stmt->bind_result($mitra_id, $mitra_nama, $saldo_before);
        $stmt->fetch();
        $stmt->close();

        $stmt = $conn->prepare("UPDATE mitra SET saldo = saldo + ? WHERE no_hp = ?");
        $stmt->bind_param("is", $tagihan, $id_pelanggan);
        $stmt->execute();
        $stmt->close();

        $saldo_after = $saldo_before + $tagihan;

        $note = "Topup saldo";
        $stmt = $conn->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("siisss", $nama_pelanggan, $saldo_before, $saldo_after, $tagihan, $tanggal_bayar, $note);
        $stmt->execute();
        $stmt->close();

        // Catat topup ke tabel pemasukan_hotspot
        if ($mitra_id !== null) {
            $stmt = $conn->prepare("INSERT INTO pemasukan_hotspot (idtrx, id_mitra, nama_mitra, nominal, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sissss", $order_id, $mitra_id, $mitra_nama, $tagihan, $tanggal_bayar, $type);
            $stmt->execute();
            $stmt->close();
        }

    } catch (Throwable $e) {
        error_log('Status handler: transaksi topup gagal, rollback untuk order ' . $order_id . ': ' . $e->getMessage());
        throw $e;
    }
} else {
    // ===== Pembayaran tagihan pelanggan =====

    // Audit31-preread: kredit pelanggan DALAM satu transaksi; baca
    // status + poin di bawah kunci baris (FOR UPDATE) sebagai
    // pernyataan pertama. Sebelumnya keduanya dibaca tanpa kunci
    // dan file ini tidak memakai transaksi sama sekali: dua
    // eksekusi konkuren atas pelanggan yang sama sama-sama membaca
    // status lama, dan pembayaran kedua selagi PAID menulis
    // poin = NULL (tidak ada baris PAID di poin_status, $poin null,
    // poin + NULL = NULL — terbukti: sekuensial 2 apply -> NULL,
    // konkuren 6/6 -> NULL). Kunci baris menyerikan urutan apply:
    // eksekusi kedua menunggu commit pertama, lalu membaca PAID
    // -> poin 0. Hasil konkuren = hasil sekuensial (5 dari ISOLIR).
    // $poin diinisialisasi 0 (tanpa baris poin_status berarti +0),
    // sama seperti paylist_apply.php (Audit31-poin). Audit54:
    // transaksi luar yang sama dengan klaim payment.
    try {
        // Mendapatkan status_pembayaran sebelumnya (di bawah kunci)
        $stmt = $conn->prepare("SELECT status_pembayaran FROM pelanggan WHERE id_pelanggan=? FOR UPDATE");
        $stmt->bind_param("s", $id_pelanggan);
        $stmt->execute();
        $stmt->bind_result($status_pembayaran_sebelumnya);
        $stmt->fetch();
        $stmt->close();

        // Mengambil poin dari tabel poin_status berdasarkan status_pembayaran sebelumnya
        // Tanpa baris (mis. PAID) berarti +0: $poin tetap 0.
        $poin = 0;
        $stmt = $conn->prepare("SELECT poin FROM poin_status WHERE status_pembayaran=?");
        $stmt->bind_param("s", $status_pembayaran_sebelumnya);
        $stmt->execute();
        $stmt->bind_result($poin);
        $stmt->fetch();
        $stmt->close();

        // Mengambil masa_aktif dari tabel pppoe berdasarkan $layanan
        $stmt = $conn->prepare("SELECT masa_aktif FROM pppoe WHERE name=?");
        $stmt->bind_param("s", $layanan);
        $stmt->execute();
        $stmt->bind_result($masa_aktif_pppoe);
        if ($stmt->fetch()) {
            $stmt->close();
        } else {
            // Jika tidak ditemukan, tetapkan nilai default (misalnya 30)
            $masa_aktif_pppoe = 30;
        }

        // Update status_pembayaran, masa_aktif dan poin di tabel pelanggan
        $stmt = $conn->prepare("UPDATE pelanggan SET status_pembayaran='PAID', masa_aktif=masa_aktif + ?, poin=poin + ? WHERE id_pelanggan=?");
        $stmt->bind_param("iis", $masa_aktif_pppoe, $poin, $id_pelanggan);
        $stmt->execute();
        $stmt->close();

        // Menginput data ke tabel pemasukan
        $stmt = $conn->prepare("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("sssssss", $order_id, $id_pelanggan, $nama_pelanggan, $layanan, $tagihan, $tanggal_bayar, $type);
        $stmt->execute();
        $stmt->close();

    } catch (Throwable $e) {
        error_log('Status handler: transaksi kredit gagal, rollback untuk order ' . $order_id . ': ' . $e->getMessage());
        throw $e;
    }

    // Menambah saldo mitra berdasarkan nilai dari tabel saldo_mitra
    $stmt = $conn->prepare("SELECT saldo_tambahan FROM saldo_mitra WHERE nama_mitra = ?");
    $stmt->bind_param("s", $nama_mitra);
    $stmt->execute();
    $stmt->bind_result($saldo_tambahan);
    $stmt->fetch();
    $stmt->close();

    if ($saldo_tambahan !== null) {
        // Audit31-temuan-baru (1): SELURUH blok bonus dalam satu transaksi;
        // baca saldo di bawah kunci baris (FOR UPDATE) sebagai pernyataan
        // pertama. Sebelumnya saldo dibaca tanpa kunci dan di luar
        // transaksi: dua bonus bersamaan sama-sama membaca saldo lama,
        // UPDATE relatif membuat saldo akhir DB benar, tetapi
        // saldo_after = saldo_before + saldo_tambahan dihitung dari baca
        // basi sehingga baris saldo_history kedua salah (terbukti 3/3
        // putaran berjeda: dua baris 100000->125000 padahal saldo akhir
        // 150000). Kunci baris menyerikan urutan bonus: eksekusi kedua
        // menunggu commit pertama, lalu membaca saldo segar. Pola yang
        // sama seperti cabang TopUp-Saldo (Audit31-fix-sekunder (2)).
        // Catatan: mitra dicari lewat nama_mitra (tanpa indeks unik) —
        // FOR UPDATE mengunci baris yang dipindai; tabel mitra kecil.
        // Audit54: bonus ikut transaksi klaim+kredit yang sama.
        try {
            // Mendapatkan saldo sebelum diperbarui (di bawah kunci)
            $saldo_before = null;
            $stmt = $conn->prepare("SELECT saldo FROM mitra WHERE nama_mitra = ? FOR UPDATE");
            $stmt->bind_param("s", $nama_mitra);
            $stmt->execute();
            $stmt->bind_result($saldo_before);
            $stmt->fetch();
            $stmt->close();

            // Update saldo mitra
            $stmt = $conn->prepare("UPDATE mitra SET saldo = saldo + ? WHERE nama_mitra = ?");
            $stmt->bind_param("is", $saldo_tambahan, $nama_mitra);
            $stmt->execute();
            $stmt->close();

            // Mendapatkan saldo setelah diperbarui (dari baca terkunci)
            $saldo_after = $saldo_before + $saldo_tambahan;

            // Menginput data ke tabel saldo_history
            $note = "Bonus saldo";
            $stmt = $conn->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("siisss", $nama_mitra, $saldo_before, $saldo_after, $saldo_tambahan, $tanggal_bayar, $note);
            $stmt->execute();
            $stmt->close();

        } catch (Throwable $e) {
            error_log('Status handler: transaksi bonus mitra gagal, rollback untuk order ' . $order_id . ': ' . $e->getMessage());
            throw $e;
        }
    }
    } // akhir cabang tagihan pelanggan (kredit DB)
    $conn->commit();
    paylist_cb_retry_finish($conn, 'midtrans', (string)$order_id, 'done', 'settled otoritatif');
    break;
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    $cbErrno = (int)$e->getCode();
    if (in_array($cbErrno, [1213, 1205, 1020], true) && $cbAttempt < 3) {
        usleep((int)(50000 * $cbAttempt + random_int(0, 50000)));
        continue;
    }
    error_log('Status handler: settlement gagal, rollback penuh untuk order ' . $order_id . ': ' . get_class($e) . ' ' . mb_substr($e->getMessage(),0,160));
    http_response_code(500);
    $conn->close();
    exit;
}
} // akhir retry transaksi settlement Audit57
// Efek luar SESUDAH commit (WA + MikroTik), hanya cabang pelanggan.
if ($layanan !== 'TopUp-Saldo') {

    // Mengambil no_hp dari tabel pelanggan
    $queryPelanggan = "SELECT no_hp, masa_aktif, router FROM pelanggan WHERE id_pelanggan = ?";
    $stmt = $conn->prepare($queryPelanggan);
    $stmt->bind_param("s", $id_pelanggan);
    $stmt->execute();
    $stmt->bind_result($noHp, $masaAktif, $routerPelanggan);
    if ($stmt->fetch()) {
        $stmt->close();

        // Pesan yang akan dikirimkan
        $message = "*Pelanggan Yth*,\n\nPembayaran tagihanmu sudah kami terima, berikut detail layanan kamu saat ini:\r\n\r\n*ID Pelanggan: $id_pelanggan*\r\n*Nama Pelanggan: $nama_pelanggan*\r\n*Layanan: $layanan*\r\n*Masa Aktif: $masaAktif hari*\r\n\r\nTerimakasih atas kepercayaannya untuk tetap menggunakan layanan internet kami.\r\n\r\nSalam.\r\n\r\n_Pesan ini otomatis dikirimkan melalui sistem, tidak perlu dibalas._";

        // Mengirim request CURL
        // Audit31-temuan-baru (2): batas waktu eksplisit — tanpa ini curl
        // menunggu tanpa batas praktis bila gateway menggantung (bukan
        // menolak langsung), sehingga handler ikut menggantung sesudah
        // kredit commit. Gateway normal menjawab <1 dtk; CONNECTTIMEOUT
        // 5 dtk + TIMEOUT 10 dtk memberi ruang besar bagi gateway lambat
        // namun tetap membatasi gantungan. Perilaku sukses tidak berubah.
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => (preg_match('#^http://127\.0\.0\.1:\d+/send/message$#', (string)getenv('A54_WA_GATEWAY_URL')) ? getenv('A54_WA_GATEWAY_URL') : 'https://wawarga.netter.my.id/send/message'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json'
            ),
            CURLOPT_POSTFIELDS => json_encode(array(
                'phone' => $noHp,
                'message' => $message
            ))
        ));

        $response = curl_exec($curl);
        $curlErr = curl_error($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        // Decode response JSON
        $res = json_decode($response, true);

        // Mengecek apakah response berhasil
        if ($res && $res['code'] === 'SUCCESS') {
            $message_id = $res['results']['message_id'];
            $statusWa = (string)$res['results']['status'];
            // Audit31-fix-sekunder (1): status sukses juga ditulis ke
            // kolom report.status varchar(100) — potong dengan penanda
            // yang sama bila gateway mengembalikan string panjang.
            if (function_exists('mb_strlen') && mb_strlen($statusWa, 'UTF-8') > 100) {
                $statusWa = mb_substr($statusWa, 0, 97, 'UTF-8') . '...';
            } elseif (strlen($statusWa) > 100) {
                $statusWa = substr($statusWa, 0, 97) . '...';
            }
            $currentTimestamp = date("Y-m-d H:i:s");

            // Insert ke dalam tabel report (prepared statement)
            $stmt = $conn->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("sssss", $message_id, $noHp, $message, $statusWa, $currentTimestamp);
            $stmt->execute();
            $stmt->close();
        } else {
            // Kegagalan WA WAJIB tercatat (perbaikan 2026-11-11): sebelumnya
            // respons non-SUCCESS lenyap tanpa jejak (kasus Cecep 89051 di
            // jalur Paylist; kelemahan yang sama ada di handler ini).
            $alasan = '';
            if (is_array($res) && !empty($res['message'])) {
                $alasan = (string)$res['message'];
            } elseif ($curlErr !== '') {
                $alasan = 'curl: ' . $curlErr;
            } elseif ($httpCode > 0) {
                $alasan = 'HTTP ' . $httpCode . ' dari gateway';
            } else {
                $alasan = 'gateway tidak memberi respons yang bisa dibaca';
            }
            // Audit31-fix-sekunder (1): kolom report.status varchar(100),
            // tetapi string gagal lama dipotong di 900 karakter (s.d. 908)
            // -> fatal 'Data too long' di 26/26 eksekusi uji, sesudah
            // kredit commit, sebelum blok MikroTik. Potong ke lebar
            // kolom (97 + '...' sebagai penanda) dan tulis string
            // LENGKAP ke error_log agar jejak tidak hilang. Skema
            // tidak diubah.
            $statusGagalPenuh = 'FAILED: ' . preg_replace('/\s+/', ' ', trim($alasan));
            error_log('Midtrans WA gagal ke ' . $noHp . ': ' . $statusGagalPenuh);
            $statusGagal = $statusGagalPenuh;
            if (function_exists('mb_strlen') && mb_strlen($statusGagalPenuh, 'UTF-8') > 100) {
                $statusGagal = mb_substr($statusGagalPenuh, 0, 97, 'UTF-8') . '...';
            } elseif (strlen($statusGagalPenuh) > 100) {
                $statusGagal = substr($statusGagalPenuh, 0, 97) . '...';
            }
            $currentTimestamp = date("Y-m-d H:i:s");
            $stmtF = $conn->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES ('', ?, ?, ?, ?)");
            if ($stmtF) {
                $stmtF->bind_param("ssss", $noHp, $message, $statusGagal, $currentTimestamp);
                $stmtF->execute();
                $stmtF->close();
            }
        }
    }

    // Mengambil data Mikrotik dari tabel router
    $queryRouter = "SELECT host, user, password FROM router WHERE router = ?";
    $stmtRouter = $conn->prepare($queryRouter);
    $stmtRouter->bind_param("s", $routerPelanggan);
    $stmtRouter->execute();
    $stmtRouter->bind_result($mikrotik_ip, $mikrotik_username, $mikrotik_password);
    if ($stmtRouter->fetch()) {
        $stmtRouter->close();

        // Menghapus secret PPP yang aktif
        $API = new \RouterosAPI();
        // Audit31-temuan-baru (3): batasi percobaan konek RouterOS.
        // Default kelas: 5 percobaan x jeda 3 dtk = ~15 dtk saat router
        // tak terjangkau (tiap percobaan gagal juga tidur 3 dtk, termasuk
        // yang terakhir). Handler ini pasca-commit dan best-effort: bila
        // router hidup, percobaan pertama langsung berhasil sehingga
        // jalur sukses TIDAK berubah; bila mati, hasil akhirnya sama
        // (error_log + secret tak dipindah), hanya lebih cepat: 2 x jeda
        // 1 dtk = ~2 dtk pada host yang menolak, ~8 dtk terburuk pada
        // host blackhole (2 x timeout 3 dtk + 2 x jeda 1 dtk). timeout
        // per percobaan (3 dtk) TIDAK diubah. Bukan asinkron/outbox —
        // langkah tetap sinkron (residual B4); perubahan arsitektur itu
        // menunggu keputusan owner.
        $API->attempts = 2;
        $API->delay = 1;
        if ($API->connect($mikrotik_ip, $mikrotik_username, $mikrotik_password)) {

            $API->write('/ppp/secret/print', false);
            $API->write('?name=' . $id_pelanggan);
            $secrets = $API->read();

            if (count($secrets) > 0) {
                $secret_id = $secrets[0]['.id'];
                // Update comment menjadi nama pelanggan
                $API->write('/ppp/secret/set', false);
                $API->write('=.id=' . $secret_id, false);
                $API->write('=comment=' . $nama_pelanggan);
                $API->read();

                // Update profile berdasarkan layanan dari tabel payment
                $API->write('/ppp/secret/set', false);
                $API->write('=.id=' . $secret_id, false);
                $API->write('=profile=' . $layanan); // Update profile secret
                $API->read();
            } else {
                error_log("Status handler: secret PPP tidak ditemukan untuk username " . $id_pelanggan);
            }

            $activeUsers = $API->comm("/ppp/active/print", ["?name" => $id_pelanggan]);
            if (!empty($activeUsers)) {
                foreach ($activeUsers as $activeUser) {
                    $API->comm("/ppp/active/remove", ["numbers" => $activeUser['.id']]);
                }
            }

            $API->disconnect();
        } else {
            error_log("Status handler: tidak bisa terhubung ke Mikrotik untuk order " . $order_id);
        }
    }
}

$conn->close();
?>
