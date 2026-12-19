<?php
// Audit57 (PR #8 7699301415) — serialisasi callback lintas tagihan +
// kebijakan callback EXPIRED, deV2 staging.
//
// Keadaan sebelum: deV2 tidak punya handler callback hidup —
// payment/Tripay.php warisan menulis tabel `trx` di database `bs`
// (tidak ada), tanpa kredit, signature dibandingkan longgar (!=),
// dan tidak ada status-handler Midtrans. Callback tidak menanam
// klaim spent, jadi notifikasi QRIS atas uang callback yang sama
// dapat melunasi proforma lain bernominal sama; bentuk sekuensial
// ditahan penjaga ledger audit56, lomba commit belum.
//
// Perbaikan: satu jalur settlement callback bersama Tripay+Midtrans
// di berkas ini, dipanggil handler terautentikasi masing-masing:
//  1. Binding alokasi durable qris_callback_allocations, PK
//     (account, provider, hash referensi): referensi provider
//     pertama terikat immutable ke proforma/pelanggan/dasar/mata
//     uang. Referensi sama menunjuk tagihan lain = karantina.
//  2. Serialisasi nominal bersama: klaim spent qris_spent_claims
//     (PK account+hash nominal, klaim yang sama dengan QRIS apply
//     dan manual) ditanam untuk dasar + nominal harapan + nominal
//     terbayar, menaik, di transaksi settlement yang sama. Urutan
//     kunci proforma -> klaim spent -> pelanggan sama dengan QRIS
//     apply/manual; insert klaim yang bertabrakan menunggu commit
//     pemenang lalu yang kalah dikarantina (klaim jalur lain <600
//     detik) atau QRIS berikutnya tertahan klaim callback ini.
//     Pembayaran sah berbeda tidak dicampur satu event: identitas
//     alokasi per provider+referensi, klaim lama tidak menahan
//     pembayaran berulang sah.
//  3. Kebijakan EXPIRED: diterima hanya dana terkonfirmasi provider
//     terautentikasi (signature valid diverifikasi handler),
//     terikat tagihan immutable, nominal terbayar ada dalam rentang
//     dasar..harapan+10000, mata uang IDR bila dinyatakan, merchant
//     cocok bila dinyatakan, state eligible UNPAID/PENDING atau
//     EXPIRED eligible retensi D36. Selain itu karantina manual
//     durable tanpa flip status/kredit — bukan status<>'PAID' luas.
//  4. Retry transaksi utuh maks 3x untuk 1213/1205/1020.
// Kredit meniru QRIS apply/manual: proforma PAID, pemasukan INV-
// metode provider, pelanggan masa+30/jatuhTempo, poin status lama,
// efek luar diantrikan outbox source manual (log_id=proforma.id,
// semantik non-QRIS yang sama; payload menyebut kanal callback).
// Tabel alokasi dibuat migrasi audit57 sebelum kode aktif; tabel
// hilang = fail-closed tanpa kredit.
require_once __DIR__ . '/qris_match.php';
require_once __DIR__ . '/effect_outbox.php';
require_once __DIR__ . '/../functions/poin.php';
require_once __DIR__ . '/../functions/kontak.php';

function qris_cb_amounts(array $row, $paid) {
    $base = (int)ceil(qris_base_from_proforma_row($row));
    $amounts = [];
    if ($base > 0) $amounts[] = $base;
    if (($row['kode_unik'] ?? null) !== null) {
        $amounts[] = qris_expected_nominal(qris_base_from_proforma_row($row), (int)$row['kode_unik']);
    }
    if ($paid !== null && is_numeric($paid) && (float)$paid > 0) $amounts[] = (int)round((float)$paid);
    $amounts = array_values(array_unique(array_filter($amounts, function ($a) { return $a > 0; })));
    sort($amounts, SORT_NUMERIC);
    return $amounts;
}
function qris_cb_expected(array $row) {
    if (($row['kode_unik'] ?? null) === null) return null;
    return qris_expected_nominal(qris_base_from_proforma_row($row), (int)$row['kode_unik']);
}
// Audit58: rentang lebar dasar..harapan+10000 DIHAPUS dari jalur
// settlement. Fungsi ini hanya sisa kompatibilitas pemanggil lama
// dan sekarang berarti persis dasar tagihan; settlement wajib
// qris_cb_exact_check terhadap binding checkout.
function qris_cb_amount_ok(array $row, $paid) {
    if ($paid === null || !is_numeric($paid)) return false;
    return (int)round((float)$paid) === (int)ceil(qris_base_from_proforma_row($row))
        && abs((float)$paid - round((float)$paid)) <= 0.001;
}
function qris_cb_eligible(mysqli $db, array $row) {
    $status = (string)($row['status'] ?? '');
    if ($status === 'UNPAID' || $status === 'PENDING') return true;
    if ($status !== 'EXPIRED') return false;
    return qris_d36_row_eligible($db, $row);
}
function qris_cb_alloc_key($account, $provider, $ref) {
    return hash('sha256', 'a57-cb-alloc' . "\0" . (string)$account . "\0" . (string)$provider . "\0" . (string)$ref);
}
function qris_cb_alloc_bind(mysqli $db, $provider, $ref, $targetId, $idPelanggan, $base, $expected, $paid, $currency, $state, $reason) {
    $account = qris_spent_account();
    $key = qris_cb_alloc_key($account, $provider, $ref);
    $refStr = mb_substr((string)$ref, 0, 191);
    $targetI = $targetId !== null ? (int)$targetId : null;
    $pelStr = $idPelanggan !== null ? (string)$idPelanggan : null;
    $baseI = $base !== null ? (int)$base : null;
    $expI = $expected !== null ? (int)$expected : null;
    $paidI = $paid !== null && is_numeric($paid) ? (int)round((float)$paid) : null;
    $curStr = $currency !== null && (string)$currency !== '' ? strtoupper((string)$currency) : 'IDR';
    $reasonStr = mb_substr((string)$reason, 0, 255);
    $ins = $db->prepare("INSERT INTO qris_callback_allocations (account, provider, provider_ref, provider_ref_hash, target_id, id_pelanggan, amount_base, amount_expected, amount_paid, currency, state, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    if ($ins === false) throw new RuntimeException('tabel alokasi callback tidak tersedia');
    $ins->bind_param('ssssisiiisss', $account, $provider, $refStr, $key, $targetI, $pelStr, $baseI, $expI, $paidI, $curStr, $state, $reasonStr);
    $ok = false; $errno = 0;
    try { $ok = $ins->execute(); if (!$ok) $errno = (int)$ins->errno; }
    catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else { $ins->close(); throw $e; }
    }
    $ins->close();
    if ($ok) return ['bound', null];
    if ($errno !== 1062) throw new RuntimeException('ikat alokasi callback gagal (errno ' . $errno . ')');
    $sel = $db->prepare("SELECT target_id, id_pelanggan, amount_base, currency, state FROM qris_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? FOR UPDATE");
    $sel->bind_param('sss', $account, $provider, $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$row) throw new RuntimeException('alokasi callback duplikat tetapi baris pemilik tidak terbaca');
    if ($row['target_id'] !== null && $targetI !== null && (int)$row['target_id'] !== $targetI) {
        return ['conflict', 'referensi provider sudah terikat proforma ' . (int)$row['target_id'] . ', bukan proforma ' . $targetI . ' — retarget ditolak, dikarantina'];
    }
    if ($row['id_pelanggan'] !== null && $pelStr !== null && (string)$row['id_pelanggan'] !== $pelStr) {
        return ['conflict', 'referensi provider sudah terikat pelanggan lain — retarget ditolak, dikarantina'];
    }
    if ($row['amount_base'] !== null && $baseI !== null && (int)$row['amount_base'] !== $baseI) {
        return ['conflict', 'referensi provider sudah terikat dasar Rp ' . (int)$row['amount_base'] . ', bukan Rp ' . $baseI . ' — nominal beda dikarantina'];
    }
    if ((string)$row['currency'] !== $curStr) {
        return ['conflict', 'mata uang callback beda dari ikatan alokasi — dikarantina'];
    }
    if ((string)$row['state'] === 'settled') return ['duplicate', 'alokasi callback sudah settled untuk proforma ini'];
    $upd = $db->prepare("UPDATE qris_callback_allocations SET target_id = COALESCE(target_id, ?), id_pelanggan = COALESCE(id_pelanggan, ?), amount_base = COALESCE(amount_base, ?), amount_expected = COALESCE(amount_expected, ?), amount_paid = ?, state = ?, reason = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ? AND state <> 'settled'");
    $upd->bind_param('isiissssss', $targetI, $pelStr, $baseI, $expI, $paidI, $state, $reasonStr, $account, $provider, $key);
    $upd->execute();
    $upd->close();
    return ['bound', null];
}
function qris_cb_quarantine(mysqli $db, $provider, $ref, $targetId, $idPelanggan, $base, $expected, $paid, $currency, $reason) {
    try {
        $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $db->begin_transaction();
        [$st, $why] = qris_cb_alloc_bind($db, $provider, $ref, $targetId, $idPelanggan, $base, $expected, $paid, $currency, 'quarantined', $reason);
        $db->commit();
        return [$st, $why];
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        error_log('karantina callback gagal dicatat: ' . get_class($e));
        return ['error', get_class($e)];
    }
}
// ===== Audit58 P0 callback (PR #8 7716184073) =====
// 600 detik BUKAN bukti uang berbeda: pembayaran yang sama dapat
// tiba lintas kanal >600 detik kemudian dan referensi provider
// dapat berubah. Settlement callback otomatis sekarang wajib:
//  (1) binding alokasi immutable yang dibuat SAAT CHECKOUT
//      (origin='checkout'), bukan pada callback pertama;
//  (2) nominal terbayar PERSIS nominal checkout terikat
//      (amount_expected), atau persis gross-up fee QRIS 0,7%
//      ceil(expected/0,993) untuk kanal QRIS provider, atau
//      aritmetika provider persis yang diverifikasi handler
//      (Tripay total-fee_customer=dasar &
//      amount_received=total-total_fee). Rentang lebar
//      dasar..harapan+10000 audit57 DIHAPUS;
//  (3) mata uang IDR terikat di binding; field mata uang callback
//      bila dinyatakan wajib IDR, dan untuk Midtrans wajib
//      dinyatakan (payload Midtrans memuat currency);
//  (4) akun merchant terikat di binding (merchant_account =
//      idMerchant/merchantCode terkonfigurasi) dan sama dengan
//      akun kunci signature yang memverifikasi callback ini;
//      konfigurasi merchant kosong = karantina (field opsional
//      tanpa konteks akun tepercaya tidak cukup), field merchant
//      callback bila dinyatakan wajib sama persis;
//  (5) klaim spent nominal sama milik target lain, BERAPA PUN
//      umurnya, mengkarantina kecuali waktu bayar provider
//      tepercaya (paid_at/settlement_time dalam payload
//      bersignature) terbukti SESUDAH klaim itu dibuat — uang
//      yang bergerak sesudah settlement lain tercatat tidak
//      mungkin uang yang sama; tanpa paid_at tepercaya atau
//      paid_at sebelum klaim = dugaan uang sama, karantina.
//      paid_at di masa depan / sebelum binding checkout dibuat
//      juga karantina. EXPIRED: kebijakan tetap pending owner,
//      tidak diubah di sini (eligibility D36 audit57 dipertahankan
//      apa adanya sebagai keadaan staging, bukan keputusan baru).
function qris_cb_checkout_bind(mysqli $db, $provider, $ref, $targetId, $idPelanggan, $base, $exactPaid, $currency, $merchantAccount) {
    $account = qris_spent_account();
    $key = qris_cb_alloc_key($account, $provider, $ref);
    $refStr = mb_substr((string)$ref, 0, 191);
    $targetI = (int)$targetId; $pelStr = (string)$idPelanggan;
    $baseI = (int)$base; $expI = (int)$exactPaid;
    $curStr = strtoupper((string)$currency);
    $merchStr = mb_substr((string)$merchantAccount, 0, 191);
    if ($targetI <= 0 || $baseI <= 0 || $expI <= 0 || $curStr !== 'IDR' || $merchStr === '') {
        return ['conflict', 'binding checkout tidak lengkap (target/dasar/nominal persis/IDR/akun merchant wajib)'];
    }
    $ins = $db->prepare("INSERT INTO qris_callback_allocations (account, provider, provider_ref, provider_ref_hash, target_id, id_pelanggan, amount_base, amount_expected, amount_paid, currency, merchant_account, origin, state, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, 'checkout', 'checkout', 'binding checkout immutable')");
    if ($ins === false) throw new RuntimeException('tabel alokasi callback tidak tersedia');
    $ins->bind_param('ssssisiiss', $account, $provider, $refStr, $key, $targetI, $pelStr, $baseI, $expI, $curStr, $merchStr);
    $ok = false; $errno = 0;
    try { $ok = $ins->execute(); if (!$ok) $errno = (int)$ins->errno; }
    catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else { $ins->close(); throw $e; }
    }
    $ins->close();
    if ($ok) return ['bound', null];
    if ($errno !== 1062) throw new RuntimeException('ikat binding checkout gagal (errno ' . $errno . ')');
    $row = qris_cb_alloc_lookup($db, $provider, $ref);
    if (!$row) throw new RuntimeException('binding checkout duplikat tetapi baris tidak terbaca');
    if ((string)($row['origin'] ?? '') !== 'checkout') return ['conflict', 'referensi provider sudah terikat bukan dari checkout — tidak dapat diangkat menjadi binding checkout'];
    if ((int)$row['target_id'] !== $targetI || (string)$row['id_pelanggan'] !== $pelStr
        || (int)$row['amount_base'] !== $baseI || (int)$row['amount_expected'] !== $expI
        || (string)$row['currency'] !== $curStr || (string)($row['merchant_account'] ?? '') !== $merchStr) {
        return ['conflict', 'binding checkout lama beda target/pelanggan/dasar/nominal/mata uang/akun — retarget ditolak'];
    }
    if ((string)$row['state'] === 'settled') return ['duplicate', 'binding checkout sudah settled'];
    return ['bound', null];
}
function qris_cb_alloc_lookup(mysqli $db, $provider, $ref) {
    $account = qris_spent_account();
    $key = qris_cb_alloc_key($account, $provider, $ref);
    $sel = $db->prepare("SELECT target_id, id_pelanggan, amount_base, amount_expected, amount_paid, currency, merchant_account, origin, state, UNIX_TIMESTAMP(created_at) AS created_ts FROM qris_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
    if ($sel === false) throw new RuntimeException('tabel alokasi callback tidak tersedia');
    $sel->bind_param('sss', $account, $provider, $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
// Verifikasi persis terhadap binding checkout. $opts:
// merchant_account (akun kunci signature), currency_present,
// merchant_field_ok (bool; handler), exact_arithmetic_ok (bool;
// aritmetika provider persis), payment_type, paid_at_ts.
// Kembali [true,null] atau [false,alasan karantina].
function qris_cb_exact_check(array $row, $paid, $alloc, array $opts) {
    if (!$alloc) return [false, 'tidak ada binding alokasi checkout untuk referensi provider ini — callback pertama tidak menciptakan binding; karantina manual (referensi berubah/tidak dikenal)'];
    if ((string)($alloc['origin'] ?? '') !== 'checkout') return [false, 'binding alokasi bukan dari checkout (origin=' . (string)($alloc['origin'] ?? '?') . ') — karantina manual'];
    if ((int)$alloc['target_id'] !== (int)$row['id']) return [false, 'binding checkout terikat target lain — retarget ditolak, karantina manual'];
    $base = (int)ceil(qris_base_from_proforma_row($row));
    if ((int)$alloc['amount_base'] !== $base) return [false, 'dasar binding checkout beda dari tagihan terikat — karantina manual'];
    if ((string)$alloc['currency'] !== 'IDR') return [false, 'mata uang binding checkout bukan IDR — karantina manual'];
    $merchAcct = isset($opts['merchant_account']) ? (string)$opts['merchant_account'] : '';
    if ($merchAcct === '') return [false, 'akun merchant terkonfigurasi kosong: konteks akun tepercaya tidak terbukti — karantina manual'];
    if ((string)($alloc['merchant_account'] ?? '') !== $merchAcct) return [false, 'akun merchant binding checkout beda dari akun kunci signature callback — karantina manual'];
    if (isset($opts['merchant_field_ok']) && $opts['merchant_field_ok'] !== true) return [false, 'field merchant callback beda dari akun merchant terdaftar — karantina manual'];
    if (!empty($opts['currency_required']) && empty($opts['currency_present'])) return [false, 'field mata uang callback hilang — karantina manual'];
    if ($paid === null || !is_numeric($paid) || (float)$paid <= 0 || abs((float)$paid - round((float)$paid)) > 0.001) {
        return [false, 'nominal terbayar hilang/bukan bilangan bulat rupiah — karantina manual'];
    }
    $paidI = (int)round((float)$paid);
    $expected = (int)($alloc['amount_expected'] ?? 0);
    if ($expected <= 0) return [false, 'nominal persis binding checkout tidak terbukti — karantina manual'];
    $grossUp = (int)ceil($expected / 0.993);
    $type = strtolower((string)($opts['payment_type'] ?? ''));
    // Audit59: Midtrans persis expected saja; gross-up/aritmetika
    // alternatif hanya jalur non-Midtrans lama (Tripay deferred,
    // perilakunya tidak diubah di sini).
    $isMidtrans = strtolower((string)($opts['provider'] ?? '')) === 'midtrans';
    $exact = ($paidI === $expected)
        || (!$isMidtrans && !empty($opts['exact_arithmetic_ok']) && isset($opts['exact_base_amount'])
            && (int)$opts['exact_base_amount'] === $expected && $paidI <= $expected)
        || (!$isMidtrans && in_array($type, ['qris', 'gopay', 'shopeepay'], true) && $paidI === $grossUp);
    if (!$exact) return [false, 'nominal terbayar Rp ' . $paidI . ' tidak persis nominal checkout terikat Rp ' . $expected . ' — karantina manual'];
    // Audit59: paid_at Midtrans dari payload tak bertanda tangan
    // diabaikan; hanya paid_at otoritatif yang diperiksa.
    $paidAt = $isMidtrans
        ? (!empty($opts['authoritative_verified']) && isset($opts['authoritative_paid_at_ts']) && $opts['authoritative_paid_at_ts'] !== null ? (int)$opts['authoritative_paid_at_ts'] : null)
        : (isset($opts['paid_at_ts']) && $opts['paid_at_ts'] !== null ? (int)$opts['paid_at_ts'] : null);
    if ($paidAt !== null) {
        if ($paidAt > time()) return [false, 'waktu bayar provider di masa depan — karantina manual'];
        if (isset($alloc['created_ts']) && $paidAt < (int)$alloc['created_ts']) return [false, 'waktu bayar provider sebelum binding checkout dibuat — karantina manual'];
    }
    return [true, null];
}
// Tanam klaim spent callback per nominal. Insert PK yang sama dengan
// QRIS apply/manual menyerikan lomba: insert menunggu transaksi
// pemenang commit/rollback. Klaim jalur lain <600 detik milik
// proforma lain = karantina; klaim lama = berulang sah boleh jalan
// (klaim dasar lama tetap menahan QRIS berikutnya).
function qris_cb_plant_claims(mysqli $db, array $amounts, $provider, $proformaId, $paidAtTs = null) {
    $account = qris_spent_account();
    foreach ($amounts as $amount) {
        $amount = (int)$amount;
        $key = qris_spent_claim_key($account, $amount);
        $fp = hash('sha256', 'a57-callback-ledger' . "\0" . $account . "\0" . $amount . "\0" . $provider . "\0" . (int)$proformaId);
        $ins = $db->prepare("INSERT INTO qris_spent_claims (account, claim_key, amount, log_id, proforma_id, fingerprint_hash, receipt_ref, claim_kind, evidence_key_hash) VALUES (?, ?, ?, 0, ?, ?, NULL, 'callback-ledger', NULL)");
        if ($ins === false) throw new RuntimeException('klaim spent callback tidak dapat disiapkan');
        $profI = (int)$proformaId;
        $ins->bind_param('ssiis', $account, $key, $amount, $profI, $fp);
        $ok = false; $errno = 0;
        try { $ok = $ins->execute(); if (!$ok) $errno = (int)$ins->errno; }
        catch (Throwable $e) {
            if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
            else { $ins->close(); throw $e; }
        }
        $ins->close();
        if ($ok) continue;
        if ($errno !== 1062) throw new RuntimeException('tanam klaim callback gagal (errno ' . $errno . ')');
        $sel = $db->prepare("SELECT log_id, proforma_id, claim_kind, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds, UNIX_TIMESTAMP(created_at) AS claim_ts FROM qris_spent_claims WHERE account = ? AND claim_key = ? LIMIT 1");
        $sel->bind_param('ss', $account, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$row) throw new RuntimeException('klaim callback duplikat tetapi baris pemilik tidak terbaca');
        if ($row['proforma_id'] !== null && (int)$row['proforma_id'] === (int)$proformaId) continue;
        // Audit58: umur klaim berapa pun (termasuk >600 dtk) bukan
        // bukti uang berbeda. Hanya paid_at provider tepercaya
        // sesudah klaim dibuat yang membuktikan uang berbeda.
        if ($paidAtTs === null || (int)$paidAtTs <= (int)$row['claim_ts']) {
            return [false, 'klaim nominal Rp ' . $amount . ' sudah dilunasi jalur lain ('
                . (string)$row['claim_kind'] . ', umur ' . (int)$row['age_seconds']
                . ' dtk) dan waktu bayar provider tidak terbukti sesudah klaim itu — dugaan uang yang sama lintas kanal, dikarantina untuk tinjauan operator'];
        }
    }
    return [true, null];
}
// Resolusi referensi provider -> tepat satu proforma. Tripay
// merchant_ref = idtrx payment (INV-) / proforma (PRO-) / tripayRef;
// Midtrans order_id = payment.midtransReff. Ambigu/tidak ditemukan
// = null + alasan (karantina, tidak menebak baris terbaru).
function qris_cb_resolve(mysqli $db, $ref) {
    $ids = [];
    $sel = $db->prepare("SELECT id FROM proforma WHERE idtrx = ? OR tripayRef = ? OR idtrx = REPLACE(?, 'INV-', 'PRO-')");
    $sel->bind_param('sss', $ref, $ref, $ref);
    $sel->execute();
    $res = $sel->get_result();
    while ($r = $res->fetch_assoc()) $ids[(int)$r['id']] = true;
    $sel->close();
    $sel = $db->prepare("SELECT idtrx FROM payment WHERE idtrx = ? OR midtransReff = ?");
    $sel->bind_param('ss', $ref, $ref);
    $sel->execute();
    $res = $sel->get_result();
    $payIdtrxs = [];
    while ($r = $res->fetch_assoc()) $payIdtrxs[] = (string)$r['idtrx'];
    $sel->close();
    foreach (array_unique($payIdtrxs) as $idtrx) {
        $pro = str_replace('INV-', 'PRO-', $idtrx);
        $sel = $db->prepare("SELECT id FROM proforma WHERE idtrx = ?");
        $sel->bind_param('s', $pro);
        $sel->execute();
        $res = $sel->get_result();
        while ($r = $res->fetch_assoc()) $ids[(int)$r['id']] = true;
        $sel->close();
    }
    $ids = array_keys($ids);
    if (count($ids) === 1) return [$ids[0], null];
    if (count($ids) === 0) return [null, 'referensi provider tidak ditemukan — dana terkonfirmasi provider tanpa tagihan terikat, karantina manual'];
    return [null, 'referensi provider ambigu menunjuk ' . count($ids) . ' proforma — karantina manual, tidak menebak'];
}
// Settlement callback bersama. $opts: currency, merchant_ok (bool),
// metode (label pemasukan). Kembali
// ['outcome' => settled|duplicate|quarantined|error, 'reason' => ...]
function qris_cb_settle(mysqli $db, $provider, $ref, $paid, array $opts = []) {
    $db->query("SET @paylist_writer_version = 2"); // Audit57 fenced rollback
    $currency = isset($opts['currency']) && (string)$opts['currency'] !== '' ? strtoupper((string)$opts['currency']) : 'IDR';
    $merchantOk = !isset($opts['merchant_ok']) || $opts['merchant_ok'] === true;
    $exactOpts = [
        'provider' => (string)$provider,
        'merchant_account' => isset($opts['merchant_account']) ? (string)$opts['merchant_account'] : '',
        'merchant_field_ok' => $merchantOk,
        'currency_present' => !empty($opts['currency_present']),
        'currency_required' => !empty($opts['currency_required']),
        'exact_arithmetic_ok' => !empty($opts['exact_arithmetic_ok']),
        'exact_base_amount' => isset($opts['exact_base_amount']) ? $opts['exact_base_amount'] : null,
        'payment_type' => isset($opts['payment_type']) ? (string)$opts['payment_type'] : '',
        'paid_at_ts' => isset($opts['paid_at_ts']) ? $opts['paid_at_ts'] : null,
        'authoritative_verified' => !empty($opts['authoritative_verified']),
        'authoritative_paid_at_ts' => isset($opts['authoritative_paid_at_ts']) ? $opts['authoritative_paid_at_ts'] : null,
    ];
    // Audit59: handler Midtrans yang gagal verifikasi otoritatif
    // menitipkan alasan tolak; settlement mengkarantina durable.
    $authoritativeReject = isset($opts['authoritative_reject_reason']) && (string)$opts['authoritative_reject_reason'] !== ''
        ? (string)$opts['authoritative_reject_reason'] : null;
    $metode = isset($opts['metode']) && (string)$opts['metode'] !== '' ? (string)$opts['metode'] : (string)$provider;
    [$proformaId, $resolveWhy] = qris_cb_resolve($db, (string)$ref);
    if ($proformaId === null) {
        qris_cb_quarantine($db, $provider, $ref, null, null, null, null, $paid, $currency, (string)$resolveWhy);
        return ['outcome' => 'quarantined', 'reason' => (string)$resolveWhy];
    }
    $sel = $db->prepare("SELECT id, idtrx, router, id_pelanggan, nama_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, expired_at, code_retired_at FROM proforma WHERE id = ?");
    $sel->bind_param('i', $proformaId);
    $sel->execute();
    $prof0 = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$prof0) {
        qris_cb_quarantine($db, $provider, $ref, $proformaId, null, null, null, $paid, $currency, 'proforma terikat tidak ditemukan — karantina manual');
        return ['outcome' => 'quarantined', 'reason' => 'proforma tidak ditemukan'];
    }
    $quarantine = function ($reason) use ($db, $provider, $ref, $prof0, $paid, $currency) {
        qris_cb_quarantine($db, $provider, $ref, (int)$prof0['id'], $prof0['id_pelanggan'], (int)ceil(qris_base_from_proforma_row($prof0)), (int)ceil(qris_base_from_proforma_row($prof0)), $paid, $currency, $reason);
        return ['outcome' => 'quarantined', 'reason' => $reason];
    };
    if ($currency !== 'IDR') return $quarantine('mata uang callback bukan IDR — karantina manual');
    if ($authoritativeReject !== null) return $quarantine($authoritativeReject);
    // Audit60: settlement Midtrans tanpa verifikasi otoritatif
    // tidak boleh settle berapa pun bersihnya inti bertanda tangan
    // (env UNSET = fail-closed retry/karantina di handler).
    if (strtolower((string)$provider) === 'midtrans' && empty($exactOpts['authoritative_verified'])) {
        return $quarantine('settlement Midtrans tanpa status otoritatif terautentikasi — karantina/retry durable, nol kredit');
    }
    try { $alloc0 = qris_cb_alloc_lookup($db, $provider, $ref); }
    catch (Throwable $e) { return $quarantine('tabel alokasi callback tidak tersedia — karantina manual'); }
    [$exactOk, $exactWhy] = qris_cb_exact_check($prof0, $paid, $alloc0, $exactOpts);
    if (!$exactOk) return $quarantine((string)$exactWhy);
    $amounts = qris_cb_amounts($prof0, $paid);
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        try {
            $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
            $db->begin_transaction();
            c2_fence_check_commit();
            $sel = $db->prepare("SELECT id, idtrx, router, id_pelanggan, nama_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, expired_at, code_retired_at FROM proforma WHERE id = ? FOR UPDATE");
            $sel->bind_param('i', $proformaId);
            $sel->execute();
            $prof = $sel->get_result()->fetch_assoc();
            $sel->close();
            if (!$prof || (string)$prof['idtrx'] !== (string)$prof0['idtrx']
                || (int)$prof['id_pelanggan'] !== (int)$prof0['id_pelanggan']
                || (int)ceil(qris_base_from_proforma_row($prof)) !== (int)ceil(qris_base_from_proforma_row($prof0))
                || ($prof['kode_unik'] === null) !== ($prof0['kode_unik'] === null)
                || ($prof['kode_unik'] !== null && (int)$prof['kode_unik'] !== (int)$prof0['kode_unik'])) {
                $db->rollback();
                return $quarantine('ikatan tagihan berubah sejak baca awal — karantina manual, tidak retarget');
            }
            if ((string)$prof['status'] === 'PAID') {
                $db->rollback();
                qris_cb_quarantine($db, $provider, $ref, (int)$prof['id'], $prof['id_pelanggan'], (int)ceil(qris_base_from_proforma_row($prof)), (int)ceil(qris_base_from_proforma_row($prof)), $paid, $currency, 'tagihan sudah PAID sebelum callback ini — tanpa kredit kedua, karantina manual bila dana memang masuk dua kali');
                return ['outcome' => 'duplicate', 'reason' => 'sudah PAID'];
            }
            if (!qris_cb_eligible($db, $prof)) {
                $db->rollback();
                return $quarantine('state tagihan ' . (string)$prof['status'] . ' tidak eligible settlement callback otomatis — karantina manual');
            }
            [$exactOk2, $exactWhy2] = qris_cb_exact_check($prof, $paid, $alloc0, $exactOpts);
            if (!$exactOk2) {
                $db->rollback();
                return $quarantine((string)$exactWhy2);
            }
            $idtrxInv = str_replace('PRO-', 'INV-', (string)$prof['idtrx']);
            $cek = $db->prepare("SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?");
            $cek->bind_param('s', $idtrxInv);
            $cek->execute();
            $nMasuk = (int)$cek->get_result()->fetch_assoc()['n'];
            $cek->close();
            if ($nMasuk > 0) {
                $db->rollback();
                qris_cb_quarantine($db, $provider, $ref, (int)$prof['id'], $prof['id_pelanggan'], (int)ceil(qris_base_from_proforma_row($prof)), (int)ceil(qris_base_from_proforma_row($prof)), $paid, $currency, 'ledger pemasukan idtrx ini sudah ada — tanpa kredit kedua, karantina manual');
                return ['outcome' => 'duplicate', 'reason' => 'ledger sudah ada'];
            }
            [$bind, $bindWhy] = qris_cb_alloc_bind($db, $provider, $ref, (int)$prof['id'], $prof['id_pelanggan'], (int)ceil(qris_base_from_proforma_row($prof)), (int)$alloc0['amount_expected'], $paid, $currency, 'settled', 'settlement ' . $provider . ' terverifikasi');
            if ($bind !== 'bound') {
                $db->rollback();
                if ($bind === 'conflict') return $quarantine((string)$bindWhy);
                return ['outcome' => 'duplicate', 'reason' => (string)$bindWhy];
            }
            // Audit59: bypass klaim lintas kanal Midtrans hanya
            // paid_at otoritatif; paid_at payload diabaikan.
            $claimPaidAt = strtolower((string)$provider) === 'midtrans'
                ? (!empty($exactOpts['authoritative_verified']) ? $exactOpts['authoritative_paid_at_ts'] : null)
                : $exactOpts['paid_at_ts'];
            [$claimOk, $claimWhy] = qris_cb_plant_claims($db, $amounts, $provider, (int)$prof['id'], $claimPaidAt);
            if (!$claimOk) {
                $db->rollback();
                return $quarantine((string)$claimWhy);
            }
            $sel = $db->prepare("SELECT nama_pelanggan, no_hp, no_hp2, email, email2, masa_aktif, username, status_pembayaran, router FROM pelanggan WHERE id_pelanggan = ? FOR UPDATE");
            $idPel = (int)$prof['id_pelanggan'];
            $sel->bind_param('i', $idPel);
            $sel->execute();
            $pel = $sel->get_result()->fetch_assoc();
            $sel->close();
            if (!$pel) {
                $db->rollback();
                return $quarantine('pelanggan tagihan tidak ditemukan — karantina manual');
            }
            $upd = $db->prepare("UPDATE proforma SET status = 'PAID', tanggal_bayar = NOW() WHERE id = ? AND status IN ('UNPAID','PENDING','EXPIRED')");
            $upd->bind_param('i', $proformaId);
            $upd->execute();
            $claimed = $upd->affected_rows;
            $upd->close();
            if ($claimed !== 1) {
                $db->rollback();
                return ['outcome' => 'duplicate', 'reason' => 'proforma berubah status oleh proses lain'];
            }
            $total = qris_base_from_proforma_row($prof);
            $tagihanStr = number_format($total, 2, '.', '');
            $tanggalBayar = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
            $ins = $db->prepare("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, metode, user, biaya_instalasi, diskon) VALUES (?, ?, ?, ?, ?, ?, ?, 'admin', ?, ?)");
            $ins->bind_param('sisssssss', $idtrxInv, $idPel, $prof['nama_pelanggan'], $prof['layanan'], $tagihanStr, $tanggalBayar, $metode, $prof['biaya_instalasi'], $prof['diskon']);
            $ins->execute();
            $ins->close();
            $masaBaru = (int)$pel['masa_aktif'] + 30;
            $tanggalExpired = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->modify('+' . $masaBaru . ' days')->format('Y-m-d');
            $updP = $db->prepare("UPDATE pelanggan SET status_pembayaran = 'PAID', jatuhTempo = ?, masa_aktif = COALESCE(masa_aktif, 0) + 30, wa = NULL, wa2 = NULL, email_flag = NULL, email_flag2 = NULL WHERE id_pelanggan = ?");
            $updP->bind_param('si', $tanggalExpired, $idPel);
            $updP->execute();
            $updP->close();
            beriPoinPembayaran($db, $idPel, (string)$pel['status_pembayaran']);
            // Efek luar diantrikan transaksi yang sama (source manual:
            // log_id = proforma.id; payload menyebut kanal callback).
            $routerRow = null;
            if (!empty($pel['router'])) {
                $rq = $db->prepare("SELECT host, user, password FROM router WHERE router = ? LIMIT 1");
                $rq->bind_param('s', $pel['router']);
                $rq->execute();
                $routerRow = $rq->get_result()->fetch_assoc();
                $rq->close();
            }
            if ($routerRow && !empty($routerRow['host'])) {
                [$provId, $provGen] = qris_mikrotik_prov_create($db, (int)$prof['id'], $idPel, (string)$pel['username'], (string)$prof['layanan'], (string)$pel['router'], 'manual');
                qris_effect_enqueue($db, (int)$prof['id'], 'mikrotik', [
                    'username' => (string)$pel['username'],
                    'id_pelanggan' => $idPel,
                    'nama_pelanggan' => (string)$prof['nama_pelanggan'],
                    'layanan' => (string)$prof['layanan'],
                    'router' => (string)$pel['router'],
                    'status_lama' => (string)$pel['status_pembayaran'],
                    'provisioning_id' => $provId,
                    'generation' => $provGen,
                    'channel' => 'callback-' . $provider,
                ], 'manual');
            }
            foreach (kontak_daftar_email($pel) as $penerimaEmail) {
                qris_effect_enqueue($db, (int)$prof['id'], 'email', [
                    'email' => $penerimaEmail['target'],
                    'id_pelanggan' => $idPel,
                    'nama_pelanggan' => (string)$prof['nama_pelanggan'],
                    'layanan' => (string)$prof['layanan'],
                    'total' => $total,
                    'expired' => $tanggalExpired,
                    'idtrx' => $idtrxInv,
                    'channel' => 'callback-' . $provider,
                ], 'manual');
            }
            if (!empty(kontak_daftar_wa($pel))) {
                $message = "*Pelanggan Yth*,\n\nPembayaran tagihan kamu sudah kami terima, berikut detail layanan kamu saat ini:\n\n*ID:* $idPel\n*Nama:* " . $prof['nama_pelanggan'] . "\n*Layanan:* " . $prof['layanan'] . "\n*Berlaku Sampai:* $tanggalExpired\n\nDemikian informasi yang dapat kami sampaikan.\n\nSalam.";
                foreach (kontak_daftar_wa($pel) as $penerimaWa) {
                    qris_effect_enqueue($db, (int)$prof['id'], 'wa', [
                        'phone' => $penerimaWa['target'],
                        'message' => $message,
                        'id_pelanggan' => $idPel,
                        'channel' => 'callback-' . $provider,
                    ], 'manual');
                }
            }
            c2_fence_check_commit();
            $db->commit();
            return ['outcome' => 'settled', 'reason' => 'proforma ' . $proformaId . ' PAID via callback ' . $provider];
        } catch (Throwable $e) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
            $errno = (int)$e->getCode();
            if (in_array($errno, [1213, 1205, 1020], true) && $attempt < 3) {
                usleep((int)(50000 * $attempt + random_int(0, 50000)));
                continue;
            }
            error_log('settlement callback deV2 gagal: ' . get_class($e) . ' ' . mb_substr($e->getMessage(), 0, 160));
            return ['outcome' => 'error', 'reason' => get_class($e)];
        }
    }
    return ['outcome' => 'error', 'reason' => 'retry habis'];
}

function qris_cb_midtrans_status_code_ok($transaction, $fraud, $statusCode) {
    $code = (string)$statusCode;
    switch ((string)$transaction) {
        case 'settlement': return $code === '200';
        case 'capture': return ((string)$fraud === 'deny') ? $code === '202' : $code === '200';
        case 'pending': return $code === '201';
        case 'expire': case 'cancel': case 'deny': return $code === '202';
        case 'refund': case 'partial_refund': return $code === '200';
        default: return false;
    }
}

// ===== Audit60 P0 Midtrans otoritatif wajib (review 7719329178/7719960275) =====
// Keputusan owner: status otoritatif terautentikasi WAJIB untuk semua
// transisi finansial Midtrans (settlement/capture/pending/expire/
// cancel/deny). Env UNSET/invalid TIDAK boleh settle/transisi:
// fail-closed ke antrean retry durable + karantina terlihat.
// Konfigurasi aman (env container di luar webroot, diisi owner,
// jangan lewat chat/log):
//   PAYLIST_MIDTRANS_ENV=sandbox|production   (wajib eksplisit)
//   PAYLIST_MIDTRANS_SERVER_KEY=<server key merchant yang sama
//     dengan checkout+callback; bila kosong dipakai serverKey DB.
//     Bila diisi dan beda dari serverKey DB = konfigurasi beda
//     merchant/environment, ditolak (kecuali mode uji mock).>
//   PAYLIST_MIDTRANS_STATUS_API_BASE=<opsional; bila diisi wajib
//     persis basis resmi environment itu, selain itu ditolak>
//   PAYLIST_MIDTRANS_TEST_MODE=1 + PAYLIST_MIDTRANS_STATUS_API_BASE=
//     http://127.0.0.1:<port>  (mock loopback HANYA mode uji
//     eksplisit + env=sandbox; bukan bukti sandbox nyata)
// Basis resmi allowlist persis: sandbox
// https://api.sandbox.midtrans.com, production
// https://api.midtrans.com. TLS peer+hostname verify eksplisit,
// tanpa redirect, proxy dimatikan (tidak ada proxy leak), order_id
// URL-encode. Skema respons sandbox nyata BELUM terverifikasi
// (key sandbox owner belum terkonfigurasi): field currency/
// merchant_id/signature_key/transaction_id TIDAK diwajibkan hadir
// (tidak mengarang field wajib), tetapi bila hadir wajib cocok.
// Yang wajib cocok: order_id persis, gross_amount persis desimal,
// transaction_status persis klaim callback, status_code persis
// status_code bertanda tangan callback, fraud_status persis bila
// salah satu pihak menyatakannya.
function qris_cb_midtrans_env() {
    $e = strtolower(trim((string)(getenv('PAYLIST_MIDTRANS_ENV') ?: '')));
    return in_array($e, ['sandbox', 'production'], true) ? $e : null;
}
function qris_cb_midtrans_test_mode() {
    return (string)(getenv('PAYLIST_MIDTRANS_TEST_MODE') ?: '') === '1';
}
function qris_cb_midtrans_is_production() {
    // Checkout/callback/status memakai environment yang sama.
    // UNSET mempertahankan perilaku checkout lama (production),
    // tetapi settlement/transisi tetap fail-closed karena
    // verifikasi otoritatif unconfigured (lihat authoritative()).
    return qris_cb_midtrans_env() !== 'sandbox';
}
function qris_cb_midtrans_snap_js_url() {
    return qris_cb_midtrans_env() === 'sandbox'
        ? 'https://app.sandbox.midtrans.com/snap/snap.js'
        : 'https://app.midtrans.com/snap/snap.js';
}
function qris_cb_decimal_cents($v) {
    if ($v === null || !is_numeric($v)) return null;
    $s = trim((string)$v);
    if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $s, $m)) return null;
    return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
}
function qris_cb_midtrans_authoritative($orderId, $serverKey, $merchantAccount, array $cb) {
    $unconf = function ($why) { return ['state' => 'unconfigured', 'reason' => $why . ' — transisi finansial ditahan, retry durable + karantina', 'paid_at_ts' => null, 'retryable' => true]; };
    $unavail = function ($why, $http = 0) { return ['state' => 'unavailable', 'reason' => $why . ' — transisi finansial ditahan, retry durable + karantina', 'paid_at_ts' => null, 'retryable' => true, 'http' => $http]; };
    $env = qris_cb_midtrans_env();
    if ($env === null) return $unconf('PAYLIST_MIDTRANS_ENV belum terkonfigurasi eksplisit (sandbox|production)');
    $testMode = qris_cb_midtrans_test_mode();
    $official = $env === 'sandbox' ? 'https://api.sandbox.midtrans.com' : 'https://api.midtrans.com';
    $baseEnv = trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_BASE') ?: ''));
    if ($testMode) {
        if ($env !== 'sandbox') return $unavail('mode uji mock hanya boleh env=sandbox');
        $parts = parse_url($baseEnv);
        $host = strtolower((string)($parts['host'] ?? ''));
        if (strtolower((string)($parts['scheme'] ?? '')) !== 'http'
            || !in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array((string)($parts['path'] ?? ''), ['', '/'], true)) {
            return $unavail('basis mock mode uji wajib http loopback tanpa path/query/kredensial');
        }
        $base = rtrim($baseEnv, '/');
    } else {
        if ($baseEnv !== '' && rtrim($baseEnv, '/') !== $official) {
            return $unavail('basis Status API di luar allowlist host resmi environment ' . $env);
        }
        $base = $official;
    }
    $apiKey = trim((string)(getenv('PAYLIST_MIDTRANS_SERVER_KEY') ?: ''));
    if ($apiKey === '') $apiKey = trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_KEY') ?: ''));
    if ($apiKey !== '' && !$testMode && !hash_equals((string)$serverKey, $apiKey)) {
        return $unavail('kunci Status API beda dari kunci callback/checkout (merchant/environment tidak sama)');
    }
    if ($apiKey === '') $apiKey = (string)$serverKey;
    if ($apiKey === '' || (string)$merchantAccount === '') {
        return $unavail('kunci/akun merchant Status API Midtrans tidak terbukti');
    }
    if (!$testMode) {
        $isSandboxKey = strpos($apiKey, 'SB-Mid-server-') === 0;
        $isProdKey = strpos($apiKey, 'Mid-server-') === 0;
        if (($env === 'sandbox' && !$isSandboxKey) || ($env === 'production' && !$isProdKey)) {
            return $unavail('kelas kunci server tidak cocok environment ' . $env . ' (merchant/environment checkout-callback-status harus sama)');
        }
    }
    $url = $base . '/v2/' . rawurlencode((string)$orderId) . '/status';
    $ch = curl_init($url);
    if ($ch === false) return $unavail('Status API Midtrans tidak dapat disiapkan');
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROXY => '',
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Basic ' . base64_encode($apiKey . ':')],
    ];
    if (defined('CURLOPT_PROTOCOLS')) $opts[CURLOPT_PROTOCOLS] = $testMode ? CURLPROTO_HTTP : CURLPROTO_HTTPS;
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlErr = curl_errno($ch);
    curl_close($ch);
    if ($body === false || $curlErr !== 0) {
        return $unavail('Status API Midtrans gagal dihubungi (curl ' . $curlErr . ', timeout/jaringan)', $http);
    }
    if ($http !== 200) {
        // 429/5xx/404/401/403 semua fail-closed retry durable;
        // antrean membatasi percobaan lalu karantina manual.
        return $unavail('Status API Midtrans menjawab HTTP ' . $http, $http);
    }
    $a = json_decode((string)$body);
    if (!is_object($a)) return ['state' => 'mismatch', 'reason' => 'respons Status API Midtrans bukan JSON objek — karantina manual', 'paid_at_ts' => null, 'retryable' => false];
    $mismatch = function ($why) { return ['state' => 'mismatch', 'reason' => 'status otoritatif Midtrans tidak cocok: ' . $why . ' — karantina manual', 'paid_at_ts' => null, 'retryable' => false]; };
    if ((string)($a->order_id ?? '') !== (string)$orderId) return $mismatch('order_id beda');
    if (!isset($a->status_code) || (string)$a->status_code !== (string)($cb['status_code'] ?? '')) return $mismatch('status_code otoritatif beda status_code bertanda tangan callback');
    $aCents = qris_cb_decimal_cents($a->gross_amount ?? null);
    $cbCents = qris_cb_decimal_cents($cb['gross_amount'] ?? null);
    if ($aCents === null || $cbCents === null || $aCents !== $cbCents) return $mismatch('gross_amount otoritatif beda persis desimal dari callback');
    if (isset($a->currency) && strtoupper((string)$a->currency) !== 'IDR') return $mismatch('currency otoritatif bukan IDR');
    if (isset($cb['currency']) && $cb['currency'] !== null && strtoupper((string)$cb['currency']) !== 'IDR') return $mismatch('currency callback bukan IDR');
    if (isset($a->merchant_id) && (string)$a->merchant_id !== (string)$merchantAccount) return $mismatch('merchant_id otoritatif beda akun binding');
    if (!empty($cb['merchant_id']) && (string)$cb['merchant_id'] !== (string)$merchantAccount) return $mismatch('merchant_id callback beda akun binding');
    $aStatus = (string)($a->transaction_status ?? '');
    if ($aStatus === '' || $aStatus !== (string)($cb['transaction_status'] ?? '')) return $mismatch('transaction_status otoritatif beda klaim callback');
    $aFraud = isset($a->fraud_status) ? (string)$a->fraud_status : null;
    $cbFraud = isset($cb['fraud_status']) && $cb['fraud_status'] !== null ? (string)$cb['fraud_status'] : null;
    if (($aFraud !== null || $cbFraud !== null) && $aFraud !== $cbFraud) return $mismatch('fraud_status otoritatif beda klaim callback');
    if (!empty($cb['payment_type']) && isset($a->payment_type) && (string)$a->payment_type !== (string)$cb['payment_type']) return $mismatch('payment_type callback beda dari otoritatif');
    $aTxn = isset($a->transaction_id) ? (string)$a->transaction_id : '';
    if (!empty($cb['transaction_id']) && $aTxn !== '' && $aTxn !== (string)$cb['transaction_id']) return $mismatch('transaction_id callback beda dari otoritatif (referensi berubah)');
    if (isset($a->signature_key)) {
        $sig = hash('sha512', (string)$a->order_id . (string)$a->status_code . (string)$a->gross_amount . $apiKey);
        if (!hash_equals($sig, (string)$a->signature_key)) return $mismatch('signature_key respons otoritatif tidak valid');
    }
    $isPaid = ($aStatus === 'settlement') || ($aStatus === 'capture' && $aFraud === 'accept');
    $parseTs = function ($v) {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) return null;
        return (new DateTimeImmutable($v, new DateTimeZone('Asia/Jakarta')))->getTimestamp();
    };
    $settlementTs = $parseTs($a->settlement_time ?? null);
    $transactionTs = $parseTs($a->transaction_time ?? null);
    return ['state' => 'ok', 'reason' => null,
            // Bypass klaim lintas kanal hanya settlement_time
            // otoritatif; transaction_time dicatat terpisah dan
            // timestamp lebih lambat saja bukan bukti uang berbeda.
            'paid_at_ts' => $settlementTs,
            'settlement_time_ts' => $settlementTs,
            'transaction_time_ts' => $transactionTs,
            'transaction_status' => $aStatus,
            'fraud_status' => $aFraud,
            'is_paid' => $isPaid,
            'transaction_id' => $aTxn,
            'payment_type' => isset($a->payment_type) ? (string)$a->payment_type : '',
            'retryable' => false];
}
// Binding transaction_id otoritatif ke alokasi checkout yang sudah
// ada (tidak menciptakan binding dari callback). Referensi sama
// dengan transaction_id berubah = conflict karantina.
function qris_cb_bind_txn(mysqli $db, $provider, $ref, $txnId) {
    $txnId = trim((string)$txnId);
    if ($txnId === '') return ['bound', null];
    $account = qris_spent_account();
    $key = qris_cb_alloc_key($account, $provider, $ref);
    try {
        $sel = $db->prepare("SELECT authoritative_txn_id, state FROM qris_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
        if ($sel === false) return ['error', 'kolom transaction_id otoritatif belum termigrasi'];
        $sel->bind_param('sss', $account, $provider, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
    } catch (Throwable $e) { return ['error', 'binding transaction_id tidak terbaca']; }
    if (!$row) return ['noalloc', null];
    $old = (string)($row['authoritative_txn_id'] ?? '');
    if ($old !== '' && $old !== $txnId) {
        return ['conflict', 'transaction_id otoritatif berubah untuk referensi sama — karantina manual, tidak retarget'];
    }
    if ($old === $txnId) return ['bound', null];
    $upd = $db->prepare("UPDATE qris_callback_allocations SET authoritative_txn_id = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ? AND (authoritative_txn_id IS NULL OR authoritative_txn_id = '')");
    $upd->bind_param('ssss', $txnId, $account, $provider, $key);
    $upd->execute();
    $n = $upd->affected_rows;
    $upd->close();
    if ($n === 1) return ['bound', null];
    // Lomba duplikat konkuren: pemenang menulis transaction_id
    // yang sama; baca ulang sebelum menyatakan conflict.
    $sel = $db->prepare("SELECT authoritative_txn_id FROM qris_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
    $sel->bind_param('sss', $account, $provider, $key);
    $sel->execute();
    $row2 = $sel->get_result()->fetch_assoc();
    $sel->close();
    if ($row2 && (string)($row2['authoritative_txn_id'] ?? '') === $txnId) return ['bound', null];
    return ['conflict', 'transaction_id otoritatif berubah bersamaan — karantina manual'];
}
// Antrean retry durable callback. Payload tanpa signature_key dan
// tanpa secret: signature callback sudah diverifikasi sebelum
// enqueue (signature_verified=1), worker memverifikasi ulang ke
// Status API otoritatif sebelum transisi apa pun.
function qris_cb_retry_enqueue(mysqli $db, $provider, $ref, array $payload, $reason) {
    $account = qris_spent_account();
    $key = qris_cb_alloc_key($account, $provider, $ref);
    $safe = [];
    foreach (['order_id','status_code','gross_amount','transaction_status','fraud_status','currency','payment_type','merchant_id','transaction_id'] as $f) {
        if (isset($payload[$f]) && $payload[$f] !== null) $safe[$f] = (string)$payload[$f];
    }
    $json = json_encode($safe);
    $refStr = mb_substr((string)$ref, 0, 191);
    $reasonStr = mb_substr((string)$reason, 0, 255);
    $baseEnv = getenv('PAYLIST_CB_RETRY_BACKOFF_BASE_SEC');
    $baseSec = ($baseEnv === false || $baseEnv === '') ? 60 : (int)$baseEnv;
    if ($baseSec < 0) $baseSec = 60;
    try {
        $sel = $db->prepare("SELECT attempts, state FROM qris_callback_retry_queue WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
        if ($sel === false) return false;
        $sel->bind_param('sss', $account, $provider, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if ($row && (string)$row['state'] === 'done') return true;
        $attempts = $row ? (int)$row['attempts'] : 0;
        $delay = $baseSec === 0 ? 0 : min(3600, $baseSec * (1 << min(6, $attempts)));
        $next = gmdate('Y-m-d H:i:s', time() + $delay);
        $state = $attempts >= 12 ? 'quarantined' : 'pending';
        if ($row) {
            $upd = $db->prepare("UPDATE qris_callback_retry_queue SET payload_json = ?, signature_verified = 1, state = ?, next_attempt_at = ?, last_reason = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ? AND state <> 'done'");
            $upd->bind_param('sssssss', $json, $state, $next, $reasonStr, $account, $provider, $key);
            $ok = $upd->execute(); $upd->close(); return (bool)$ok;
        }
        $ins = $db->prepare("INSERT INTO qris_callback_retry_queue (account, provider, provider_ref, provider_ref_hash, payload_json, signature_verified, attempts, state, next_attempt_at, last_reason) VALUES (?, ?, ?, ?, ?, 1, 0, ?, ?, ?)");
        if ($ins === false) return false;
        $ins->bind_param('ssssssss', $account, $provider, $refStr, $key, $json, $state, $next, $reasonStr);
        $ok = $ins->execute(); $ins->close(); return (bool)$ok;
    } catch (Throwable $e) {
        error_log('enqueue retry callback gagal: ' . get_class($e));
        return false;
    }
}
function qris_cb_retry_finish(mysqli $db, $provider, $ref, $state, $reason) {
    if (!in_array($state, ['done', 'quarantined', 'pending'], true)) return false;
    $account = qris_spent_account();
    $key = qris_cb_alloc_key($account, $provider, $ref);
    $reasonStr = mb_substr((string)$reason, 0, 255);
    try {
        $upd = $db->prepare("UPDATE qris_callback_retry_queue SET state = ?, last_reason = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ?");
        if ($upd === false) return false;
        $upd->bind_param('sssss', $state, $reasonStr, $account, $provider, $key);
        $ok = $upd->execute(); $upd->close(); return (bool)$ok;
    } catch (Throwable $e) { return false; }
}

// Transisi non-lunas callback: hanya UNPAID/PENDING -> EXPIRED/CANCEL
// dengan expired_at UTC eksplisit; tidak menurunkan PAID/final.
function qris_cb_mark_nonpaid(mysqli $db, $ref, $status) {
    if (!in_array($status, ['EXPIRED', 'CANCEL', 'PENDING'], true)) return false;
    [$proformaId] = qris_cb_resolve($db, (string)$ref);
    if ($proformaId === null) return false;
    if ($status === 'EXPIRED') return qris_d36_mark_expired($db, $proformaId);
    $st = $db->prepare("UPDATE proforma SET status = ? WHERE id = ? AND status IN ('UNPAID','PENDING')");
    $st->bind_param('si', $status, $proformaId);
    $ok = $st->execute() && $st->affected_rows === 1;
    $st->close();
    return (bool)$ok;
}
