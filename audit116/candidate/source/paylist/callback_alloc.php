<?php
// Audit57 (PR #8 7699301415) — serialisasi callback lintas tagihan +
// kebijakan callback EXPIRED, warganet staging.
//
// Masalah: callback Midtrans/Tripay mengunci payment->pelanggan dan
// tidak menanam klaim spent; QRIS apply mengunci nominal->pelanggan->
// payment. Callback atas tagihan A yang belum commit tidak terlihat
// penjaga ledger QRIS, sehingga notifikasi QRIS atas uang yang sama
// dapat melunasi tagihan B bernominal sama (kredit kedua), dan
// sebaliknya. Klaim callback lama juga status<>'PAID' luas: settlement
// atas EXPIRED/CANCEL/DENY semua diterima tanpa ikatan nominal/akun.
//
// Perbaikan bersama kedua handler callback:
//  1. Kunci nominal bersama paylist_spent_amount_locks (kunci yang
//     sama dengan QRIS apply + manual) atas SEMUA nominal yang dapat
//     menjadi nominal notifikasi uang ini: dasar tagihan, nominal
//     harapan (dasar+fee+kode bila berkode), dan nominal terbayar
//     provider. Urutan naik global, lalu pelanggan/mitra, lalu
//     payment — urutan yang sama dengan apply/manual, jadi lomba
//     lintas tagihan serial di kunci nominal, bukan deadlock urutan.
//  2. Klaim spent durable callback-ledger per nominal di transaksi
//     settlement yang sama. QRIS berikutnya atas nominal itu
//     tertahan klaim spent (karantina operator, bukan kredit kedua);
//     callback yang tiba sesudah klaim jalur lain <600 detik atas
//     nominal sama untuk payment lain dikarantina (dugaan uang yang
//     sama), klaim lama = pembayaran berulang sah boleh jalan.
//     Pembayaran sah berbeda tidak dicampur menjadi satu event:
//     identitas klaim per provider+payment, binding alokasi per
//     provider+referensi; yang ambigu hanya dikarantina terlihat.
//  3. Binding alokasi durable paylist_callback_allocations, PK
//     (account, provider, hash referensi): referensi provider pertama
//     terikat immutable ke payment/pelanggan/dasar/mata uang itu.
//     Referensi sama yang kemudian menunjuk tagihan/pelanggan/dasar
//     lain (baris idtrx ganda yang lebih baru, retarget) ditolak
//     karantina tanpa kredit. Duplikat persis idempoten.
//  4. Kebijakan EXPIRED: settlement diterima hanya bila signature
//     valid (diverifikasi handler), dana terkonfirmasi provider
//     (settlement/capture-accept Midtrans, PAID Tripay), terikat
//     tagihan immutable di atas, nominal terbayar ada dan dalam
//     rentang dasar..harapan+10000, mata uang IDR bila dinyatakan,
//     merchant/akun cocok bila dinyatakan, dan state eligible:
//     UNPAID/PENDING, atau EXPIRED yang eligible retensi D36
//     (berkode, expired_at UTC valid, belum retired, dalam retensi).
//     Selain itu karantina manual durable (state quarantined +
//     alasan), tanpa flip status dan tanpa kredit — bukan
//     status<>'PAID' luas.
// Tabel alokasi dibuat migrasi audit57 sebelum kode aktif; tabel
// hilang = fail-closed (handler menolak tanpa kredit).
require_once __DIR__ . '/paylist_match.php';

function paylist_cb_amounts(array $row, $paid) {
    $base = (int)ceil(paylist_base_from_payment_row($row));
    $amounts = [];
    if ($base > 0) $amounts[] = $base;
    if (($row['kode_unik'] ?? null) !== null) {
        $amounts[] = paylist_expected_nominal(paylist_base_from_payment_row($row), (int)$row['kode_unik']);
    }
    if ($paid !== null && is_numeric($paid) && (float)$paid > 0) $amounts[] = (int)round((float)$paid);
    $amounts = array_values(array_unique(array_filter($amounts, function ($a) { return $a > 0; })));
    sort($amounts, SORT_NUMERIC);
    return $amounts;
}
function paylist_cb_expected(array $row) {
    if (($row['kode_unik'] ?? null) === null) return null;
    return paylist_expected_nominal(paylist_base_from_payment_row($row), (int)$row['kode_unik']);
}
// Nominal terbayar wajib ada, tidak kurang dari dasar, dan tidak
// melebihi nominal harapan (atau dasar bila tanpa kode) + 10000
// (ruang biaya kanal tetap); di luar itu nominal beda = karantina.
// Audit58: rentang lebar +10000 dihapus; settlement wajib
// paylist_cb_exact_check terhadap binding checkout. Fungsi sisa
// ini berarti persis dasar tagihan.
function paylist_cb_amount_ok(array $row, $paid) {
    if ($paid === null || !is_numeric($paid)) return false;
    return (int)round((float)$paid) === (int)ceil(paylist_base_from_payment_row($row))
        && abs((float)$paid - round((float)$paid)) <= 0.001;
}
function paylist_cb_eligible(mysqli $db, array $row) {
    $status = (string)($row['status'] ?? '');
    if ($status === 'UNPAID' || $status === 'PENDING') return true;
    if ($status !== 'EXPIRED') return false;
    return paylist_d36_row_eligible($db, $row);
}
// Kunci semua nominal menaik. WAJIB pernyataan pertama transaksi
// settlement (sesudah SET TRANSACTION READ COMMITTED + begin).
function paylist_cb_lock_amounts(mysqli $db, array $amounts) {
    foreach ($amounts as $amount) paylist_amount_lock_acquire($db, (int)$amount);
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
//  (5) Audit61 B2: klaim spent nominal sama milik target lain,
//      BERAPA PUN umurnya, mengkarantina. Timestamp otoritatif
//      (settlement_time/paid_at) yang lebih lambat BUKAN bukti dana
//      berbeda dan tidak pernah membypass klaim. Satu-satunya
//      pengecualian: linkage transaksi independen —
//      transaction_id otoritatif hadir, terikat immutable ke
//      binding checkout invoice ini, dan belum pernah terikat
//      order lain. transaction_id hilang/sama di dua order =
//      karantina. paid_at masa depan/sebelum binding tetap
//      karantina (sanity, bukan bukti beda dana).
function paylist_cb_checkout_bind(mysqli $db, $provider, $ref, $targetId, $idPelanggan, $base, $exactPaid, $currency, $merchantAccount) {
    $account = paylist_evidence_account();
    $key = paylist_cb_alloc_key($account, $provider, $ref);
    $refStr = mb_substr((string)$ref, 0, 191);
    $targetI = (int)$targetId; $pelStr = (string)$idPelanggan;
    $baseI = (int)$base; $expI = (int)$exactPaid;
    $curStr = strtoupper((string)$currency);
    $merchStr = mb_substr((string)$merchantAccount, 0, 191);
    if ($targetI <= 0 || $baseI <= 0 || $expI <= 0 || $curStr !== 'IDR' || $merchStr === '') {
        return ['conflict', 'binding checkout tidak lengkap (target/dasar/nominal persis/IDR/akun merchant wajib)'];
    }
    $ins = $db->prepare("INSERT INTO paylist_callback_allocations (account, provider, provider_ref, provider_ref_hash, target_id, id_pelanggan, amount_base, amount_expected, amount_paid, currency, merchant_account, origin, state, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, 'checkout', 'checkout', 'binding checkout immutable')");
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
    $row = paylist_cb_alloc_lookup($db, $provider, $ref);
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
function paylist_cb_alloc_lookup(mysqli $db, $provider, $ref) {
    $account = paylist_evidence_account();
    $key = paylist_cb_alloc_key($account, $provider, $ref);
    $sel = $db->prepare("SELECT target_id, id_pelanggan, amount_base, amount_expected, amount_paid, currency, merchant_account, origin, state, UNIX_TIMESTAMP(created_at) AS created_ts FROM paylist_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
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
function paylist_cb_exact_check(array $row, $paid, $alloc, array $opts) {
    if (!$alloc) return [false, 'tidak ada binding alokasi checkout untuk referensi provider ini — callback pertama tidak menciptakan binding; karantina manual (referensi berubah/tidak dikenal)'];
    if ((string)($alloc['origin'] ?? '') !== 'checkout') return [false, 'binding alokasi bukan dari checkout (origin=' . (string)($alloc['origin'] ?? '?') . ') — karantina manual'];
    if ((int)$alloc['target_id'] !== (int)$row['id']) return [false, 'binding checkout terikat target lain — retarget ditolak, karantina manual'];
    $base = (int)ceil(paylist_base_from_payment_row($row));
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
// Tanam klaim spent callback per nominal. Kembali [true,null] atau
// [false,alasan] bila klaim jalur lain <600 detik atas nominal sama
// milik payment lain (dugaan uang yang sama; karantina, bukan kredit
// kedua). Klaim lama tidak menahan pembayaran berulang sah.
// Audit61 B2: linkage transaksi independen membuktikan dana
// berbeda hanya bila transaction_id otoritatif hadir, terikat
// immutable ke binding checkout (origin=checkout, target persis)
// invoice ini, dan tidak terikat order lain mana pun. Timestamp
// tidak pernah cukup; transaction_id hilang = tidak terbukti.
function paylist_cb_linkage_proves_distinct(mysqli $db, $linkage, $targetId) {
    if (!is_array($linkage)) return false;
    $txn = trim((string)($linkage['transaction_id'] ?? ''));
    $ref = (string)($linkage['ref'] ?? '');
    $provider = (string)($linkage['provider'] ?? '');
    if ($txn === '' || $ref === '' || $provider === '') return false;
    $account = paylist_evidence_account();
    $key = paylist_cb_alloc_key($account, $provider, $ref);
    try {
        $sel = $db->prepare("SELECT authoritative_txn_id, target_id, origin FROM paylist_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
        if ($sel === false) return false;
        $sel->bind_param('sss', $account, $provider, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$row || (string)($row['authoritative_txn_id'] ?? '') !== $txn
            || (int)($row['target_id'] ?? 0) !== (int)$targetId
            || (string)($row['origin'] ?? '') !== 'checkout') return false;
        $sel = $db->prepare("SELECT COUNT(*) AS n FROM paylist_callback_allocations WHERE account = ? AND authoritative_txn_id = ? AND provider_ref_hash <> ?");
        $sel->bind_param('sss', $account, $txn, $key);
        $sel->execute();
        $n = (int)$sel->get_result()->fetch_assoc()['n'];
        $sel->close();
        return $n === 0;
    } catch (Throwable $e) { return false; }
}
function paylist_cb_plant_claims(mysqli $db, array $amounts, $provider, $paymentId, $idtrx, $paidAtTs = null, $linkage = null) {
    $account = paylist_evidence_account();
    $identityKey = 'callback-ledger:' . (string)$provider . ':' . (int)$paymentId;
    foreach ($amounts as $amount) {
        $amount = (int)$amount;
        $sel = $db->prepare("SELECT identity_key, log_id, payment_id, TIMESTAMPDIFF(SECOND, claimed_at, NOW()) AS age_seconds, UNIX_TIMESTAMP(claimed_at) AS claim_ts FROM paylist_spent_claims WHERE account = ? AND amount = ? ORDER BY claimed_at ASC");
        if ($sel === false) throw new RuntimeException('klaim spent callback tidak dapat disiapkan');
        $sel->bind_param('si', $account, $amount);
        $sel->execute();
        $res = $sel->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) $rows[] = $r;
        $sel->close();
        foreach ($rows as $r) {
            if ((string)$r['identity_key'] === $identityKey) continue;
            if ($r['payment_id'] !== null && (int)$r['payment_id'] === (int)$paymentId) continue;
            // Audit61 B2: umur klaim & settlement_time lebih
            // lambat bukan bukti uang berbeda. Hanya linkage
            // transaction_id otoritatif independen yang membuktikan.
            if (!paylist_cb_linkage_proves_distinct($db, $linkage, $paymentId)
                || $paidAtTs === null || (int)$paidAtTs <= (int)$r['claim_ts']) {
                return [false, 'klaim nominal Rp ' . $amount . ' sudah dilunasi jalur lain ('
                    . (string)$r['identity_key'] . ', umur ' . (int)$r['age_seconds']
                    . ' dtk) tanpa linkage transaction_id otoritatif independen — timestamp lebih lambat bukan bukti dana berbeda, dugaan uang yang sama lintas kanal, dikarantina untuk tinjauan operator'];
            }
        }
        $fp = hash('sha256', 'a57-callback-ledger' . "\0" . $account . "\0" . $amount . "\0" . $identityKey);
        $idtrxStr = (string)$idtrx;
        $ins = $db->prepare("INSERT IGNORE INTO paylist_spent_claims (account, amount, identity_key, receipt_ref, fingerprint_hash, log_id, payment_id, idtrx) VALUES (?, ?, ?, NULL, ?, 0, ?, ?)");
        if ($ins === false) throw new RuntimeException('tanam klaim callback gagal disiapkan');
        $payI = (int)$paymentId;
        $ins->bind_param('sissis', $account, $amount, $identityKey, $fp, $payI, $idtrxStr);
        $ins->execute();
        $ins->close();
    }
    return [true, null];
}
function paylist_cb_alloc_key($account, $provider, $ref) {
    return hash('sha256', 'a57-cb-alloc' . "\0" . (string)$account . "\0" . (string)$provider . "\0" . (string)$ref);
}
// Ikat referensi provider ke target. Di dalam transaksi settlement
// pemanggil untuk state settled; karantina dicatat paylist_cb_quarantine
// dalam transaksi tersendiri sesudah rollback kredit.
// Kembali ['bound'|'duplicate'|'conflict', alasan].
function paylist_cb_alloc_bind(mysqli $db, $provider, $ref, $targetId, $idPelanggan, $base, $expected, $paid, $currency, $state, $reason) {
    $account = paylist_evidence_account();
    $key = paylist_cb_alloc_key($account, $provider, $ref);
    $refStr = mb_substr((string)$ref, 0, 191);
    $targetI = $targetId !== null ? (int)$targetId : null;
    $pelStr = $idPelanggan !== null ? (string)$idPelanggan : null;
    $baseI = $base !== null ? (int)$base : null;
    $expI = $expected !== null ? (int)$expected : null;
    $paidI = $paid !== null && is_numeric($paid) ? (int)round((float)$paid) : null;
    $curStr = $currency !== null && (string)$currency !== '' ? strtoupper((string)$currency) : 'IDR';
    $reasonStr = mb_substr((string)$reason, 0, 255);
    $ins = $db->prepare("INSERT INTO paylist_callback_allocations (account, provider, provider_ref, provider_ref_hash, target_id, id_pelanggan, amount_base, amount_expected, amount_paid, currency, state, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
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
    $sel = $db->prepare("SELECT target_id, id_pelanggan, amount_base, currency, state FROM paylist_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? FOR UPDATE");
    $sel->bind_param('sss', $account, $provider, $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$row) throw new RuntimeException('alokasi callback duplikat tetapi baris pemilik tidak terbaca');
    // Ikatan immutable: target/pelanggan/dasar/mata uang yang sudah
    // terikat tidak pernah berpindah. Baris karantina tanpa target
    // (referensi belum dikenal) boleh terikat saat target terbukti.
    if ($row['target_id'] !== null && $targetI !== null && (int)$row['target_id'] !== $targetI) {
        return ['conflict', 'referensi provider sudah terikat payment ' . (int)$row['target_id'] . ', bukan payment ' . $targetI . ' — retarget ditolak, dikarantina'];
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
    if ((string)$row['state'] === 'settled') return ['duplicate', 'alokasi callback sudah settled untuk payment ini'];
    // Karantina -> settled hanya lewat settlement terverifikasi ini;
    // karantina -> karantina memperbarui alasan terakhir.
    $upd = $db->prepare("UPDATE paylist_callback_allocations SET target_id = COALESCE(target_id, ?), id_pelanggan = COALESCE(id_pelanggan, ?), amount_base = COALESCE(amount_base, ?), amount_expected = COALESCE(amount_expected, ?), amount_paid = ?, state = ?, reason = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ? AND state <> 'settled'");
    $upd->bind_param('isiissssss', $targetI, $pelStr, $baseI, $expI, $paidI, $state, $reasonStr, $account, $provider, $key);
    $upd->execute();
    $upd->close();
    return ['bound', null];
}
// Catat karantina durable dalam transaksi tersendiri (sesudah
// rollback kredit). Best-effort terhadap tabel hilang: pemanggil
// tetap menolak kredit; kegagalan dicatat error_log.
function paylist_cb_quarantine(mysqli $db, $provider, $ref, $targetId, $idPelanggan, $base, $expected, $paid, $currency, $reason) {
    try {
        $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $db->begin_transaction();
        [$st, $why] = paylist_cb_alloc_bind($db, $provider, $ref, $targetId, $idPelanggan, $base, $expected, $paid, $currency, 'quarantined', $reason);
        $db->commit();
        return [$st, $why];
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        error_log('karantina callback gagal dicatat: ' . get_class($e));
        return ['error', get_class($e)];
    }
}
// Resolusi referensi -> baris payment. idtrx lama bisa ganda: baris
// terbaru TIDAK ditebak bila ada >1 ikatan berbeda
// (pelanggan/dasar/layanan). Alokasi durable yang sudah terikat
// memilih target immutable itu; tanpa alokasi = ambigu karantina.
function paylist_cb_resolve_payment(mysqli $db, $provider, $ref) {
    $sel = $db->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, waktu, nama_mitra, kode_unik, status, expired_at, code_retired_at FROM payment WHERE idtrx = ? ORDER BY waktu DESC, id DESC");
    $sel->bind_param('s', $ref);
    $sel->execute();
    $res = $sel->get_result();
    $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    $sel->close();
    if (count($rows) === 0) return [null, 'referensi provider tidak ditemukan — dana terkonfirmasi provider tanpa tagihan terikat, karantina manual'];
    $distinct = [];
    foreach ($rows as $r) $distinct[(string)$r['id_pelanggan'] . '|' . (int)ceil((float)$r['tagihan']) . '|' . (string)$r['layanan']] = true;
    if (count($distinct) === 1) return [$rows[0], null];
    $alloc = paylist_cb_alloc_lookup($db, $provider, $ref);
    if ($alloc && $alloc['target_id'] !== null) {
        foreach ($rows as $r) if ((int)$r['id'] === (int)$alloc['target_id']) return [$r, null];
        return [null, 'referensi provider terikat payment ' . (int)$alloc['target_id'] . ' yang tidak lagi cocok idtrx ini — karantina manual'];
    }
    return [null, 'referensi provider ambigu menunjuk ' . count($rows) . ' baris payment berbeda — karantina manual, tidak menebak baris terbaru'];
}

function paylist_cb_midtrans_status_code_ok($transaction, $fraud, $statusCode) {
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
function paylist_cb_midtrans_env() {
    $e = strtolower(trim((string)(getenv('PAYLIST_MIDTRANS_ENV') ?: '')));
    return in_array($e, ['sandbox', 'production'], true) ? $e : null;
}
function paylist_cb_midtrans_test_mode() {
    return (string)(getenv('PAYLIST_MIDTRANS_TEST_MODE') ?: '') === '1';
}
function paylist_cb_midtrans_is_production() {
    // Audit61: hanya environment production eksplisit yang
    // production. UNSET/invalid bukan production (checkout
    // digerbang checkout_gate(), settlement/transisi fail-closed
    // karena verifikasi otoritatif unconfigured).
    return paylist_cb_midtrans_env() === 'production';
}
function paylist_cb_midtrans_snap_js_url() {
    return paylist_cb_midtrans_env() === 'production'
        ? 'https://app.midtrans.com/snap/snap.js'
        : 'https://app.sandbox.midtrans.com/snap/snap.js';
}
// Audit61 (directive owner PR#8 7723750108: Midtrans production
// disetujui tanpa sandbox, transaksi finansial tak disengaja harus
// dihindari): pembuatan token Snap checkout di staging DEFAULT OFF.
// Token hanya dibuat bila SEMUA terpenuhi: environment eksplisit
// sandbox|production, opt-in terpisah
// PAYLIST_MIDTRANS_CHECKOUT_ENABLED=1, bukan mode uji mock, dan
// kelas server/client key cocok environment itu. Mengaktifkan
// PAYLIST_MIDTRANS_ENV=production untuk Status API read-only TIDAK
// dengan sendirinya menghidupkan checkout. Status API otoritatif
// (authoritative()) tidak digerbang flag checkout ini.
function paylist_cb_midtrans_checkout_gate($serverKey = null, $clientKey = null) {
    $env = paylist_cb_midtrans_env();
    if ($env === null) return [false, 'PAYLIST_MIDTRANS_ENV belum terkonfigurasi eksplisit (sandbox|production)'];
    if (paylist_cb_midtrans_test_mode()) return [false, 'mode uji mock aktif; pembuatan token Snap ditahan'];
    if ((string)(getenv('PAYLIST_MIDTRANS_CHECKOUT_ENABLED') ?: '') !== '1') {
        return [false, 'pembuatan token Snap checkout nonaktif (PAYLIST_MIDTRANS_CHECKOUT_ENABLED bukan 1)'];
    }
    if ($serverKey !== null) {
        $sk = trim((string)$serverKey);
        $ok = $env === 'sandbox'
            ? strpos($sk, 'SB-Mid-server-') === 0
            : (strpos($sk, 'Mid-server-') === 0 && strpos($sk, 'SB-Mid-server-') !== 0);
        if (!$ok) return [false, 'kelas server key tidak cocok environment ' . $env];
    }
    if ($clientKey !== null) {
        $ck = trim((string)$clientKey);
        $ok = $env === 'sandbox'
            ? strpos($ck, 'SB-Mid-client-') === 0
            : (strpos($ck, 'Mid-client-') === 0 && strpos($ck, 'SB-Mid-client-') !== 0);
        if (!$ok) return [false, 'kelas client key tidak cocok environment ' . $env];
    }
    return [true, null];
}
// Audit62 (keputusan owner PR#8 7724819196 butir 1): fee VA
// server-derived, HANYA kanal bertarif VA. Bukti transaksi nyata
// warganet 2026-12-04: checkout mengirim gross_amount=tagihan
// Rp100.000, Status API gross_amount=104440.00 — Midtrans
// menambahkan fee VA Rp4.440 DI ATAS gross terkirim (fee-on-top
// konfigurasi merchant). Karena itu gross terkirim + item_details
// TETAP sebesar tagihan dasar (menambah fee di gross terkirim =
// fee dobel), dan yang diselaraskan adalah binding immutable:
// amount_base=tagihan, amount_expected=tagihan+fee kanal, persis
// gross otoritatif yang akan datang. Kanal non-VA fee-nya 0 di
// sini (bukan 4440 lintas kanal); kanal tak dikenal = null
// (fail-closed). Tarif dapat dioverride operator lewat env
// PAYLIST_MIDTRANS_VA_FEE_IDR (bilangan bulat >=0) bila tarif
// merchant berubah; nilai invalid = null (checkout ditahan).
// Binding historis tidak diubah; binding lama amount_expected=
// dasar yang callback-nya datang bergross dasar+fee akan
// dikarantina exact-check (fail-closed, pelepasan manual berbukti).
function paylist_cb_midtrans_va_fee() {
    $v = getenv('PAYLIST_MIDTRANS_VA_FEE_IDR');
    if ($v === false || trim((string)$v) === '') return 4440;
    $v = trim((string)$v);
    if (!preg_match('/^\d{1,7}$/', $v)) return null;
    return (int)$v;
}
function paylist_cb_midtrans_channel_fee($paymentType) {
    $t = strtolower(trim((string)$paymentType));
    if (in_array($t, ['bank_transfer', 'echannel'], true)) {
        return paylist_cb_midtrans_va_fee();
    }
    if (in_array($t, ['qris', 'gopay', 'shopeepay', 'ovo', 'dana',
        'credit_card', 'cstore', 'alfamart', 'indomaret'], true)) {
        return 0;
    }
    return null;
}
function paylist_cb_midtrans_expected_gross($base, $paymentType = 'bank_transfer') {
    $fee = paylist_cb_midtrans_channel_fee($paymentType);
    if ($fee === null || (int)$base <= 0) return null;
    return (int)$base + $fee;
}
// Checkout Midtrans MVP = Virtual Account saja (label UI kedua
// billing memang "Virtual Account +Rp4.440"). enabled_payments
// dibatasi kanal VA agar fee yang terikat di binding deterministik;
// kanal lain tidak ditawarkan Snap pada transaksi ini.
function paylist_cb_midtrans_va_enabled_payments() {
    return ['echannel', 'permata_va', 'bca_va', 'bni_va', 'bri_va',
        'cimb_va', 'other_va'];
}
function paylist_cb_midtrans_checkout_allowed($serverKey = null, $clientKey = null) {
    [$ok] = paylist_cb_midtrans_checkout_gate($serverKey, $clientKey);
    return $ok;
}


// Audit61 B3: SATU nama env kanonis kunci Status API =
// PAYLIST_MIDTRANS_SERVER_KEY (kosong = serverKey DB merchant
// yang sama). Nama lama PAYLIST_MIDTRANS_STATUS_API_KEY DITOLAK
// eksplisit (bukan diam-diam diabaikan/dipakai) agar salah
// konfigurasi terlihat, bukan mengkarantina diam-diam.
// Probe tidak pernah menampilkan nilai secret.
function paylist_cb_midtrans_config_probe() {
    $env = paylist_cb_midtrans_env();
    $legacy = trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_KEY') ?: '')) !== '';
    $lines = [
        'PAYLIST_MIDTRANS_ENV=' . ($env === null ? 'UNSET/INVALID' : $env),
        'PAYLIST_MIDTRANS_SERVER_KEY=' . (trim((string)(getenv('PAYLIST_MIDTRANS_SERVER_KEY') ?: '')) === '' ? 'UNSET (pakai serverKey DB)' : 'SET'),
        'PAYLIST_MIDTRANS_STATUS_API_BASE=' . (trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_BASE') ?: '')) === '' ? 'UNSET (basis resmi environment)' : 'SET'),
        'PAYLIST_MIDTRANS_TEST_MODE=' . (paylist_cb_midtrans_test_mode() ? '1' : '0'),
    ];
    if ($legacy) $lines[] = 'ERROR PAYLIST_MIDTRANS_STATUS_API_KEY terisi: nama lama ditolak, gunakan PAYLIST_MIDTRANS_SERVER_KEY kanonis';
    return [!$legacy, $lines];
}

function paylist_cb_decimal_cents($v) {
    if ($v === null || !is_numeric($v)) return null;
    $s = trim((string)$v);
    if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $s, $m)) return null;
    return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
}
function paylist_cb_midtrans_authoritative($orderId, $serverKey, $merchantAccount, array $cb) {
    $unconf = function ($why) { return ['state' => 'unconfigured', 'reason' => $why . ' — transisi finansial ditahan, retry durable + karantina', 'paid_at_ts' => null, 'retryable' => true]; };
    $unavail = function ($why, $http = 0) { return ['state' => 'unavailable', 'reason' => $why . ' — transisi finansial ditahan, retry durable + karantina', 'paid_at_ts' => null, 'retryable' => true, 'http' => $http]; };
    if (trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_KEY') ?: '')) !== '') {
        return $unconf('PAYLIST_MIDTRANS_STATUS_API_KEY adalah nama lama yang ditolak eksplisit; gunakan PAYLIST_MIDTRANS_SERVER_KEY kanonis');
    }
    $env = paylist_cb_midtrans_env();
    if ($env === null) return $unconf('PAYLIST_MIDTRANS_ENV belum terkonfigurasi eksplisit (sandbox|production)');
    $testMode = paylist_cb_midtrans_test_mode();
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
    $apiKey = trim((string)(getenv('PAYLIST_MIDTRANS_SERVER_KEY') ?: '')); // kanonis audit61 B3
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
    if (!isset($a->status_code)) return $mismatch('status_code otoritatif hilang');
    $aCents = paylist_cb_decimal_cents($a->gross_amount ?? null);
    $cbCents = paylist_cb_decimal_cents($cb['gross_amount'] ?? null);
    if ($aCents === null || $cbCents === null || $aCents !== $cbCents) return $mismatch('gross_amount otoritatif beda persis desimal dari callback');
    if (isset($a->currency) && strtoupper((string)$a->currency) !== 'IDR') return $mismatch('currency otoritatif bukan IDR');
    if (isset($cb['currency']) && $cb['currency'] !== null && strtoupper((string)$cb['currency']) !== 'IDR') return $mismatch('currency callback bukan IDR');
    if (isset($a->merchant_id) && (string)$a->merchant_id !== (string)$merchantAccount) return $mismatch('merchant_id otoritatif beda akun binding');
    if (!empty($cb['merchant_id']) && (string)$cb['merchant_id'] !== (string)$merchantAccount) return $mismatch('merchant_id callback beda akun binding');
    $aStatus = (string)($a->transaction_status ?? '');
    $cbStatus = (string)($cb['transaction_status'] ?? '');
    if ($aStatus === '') return $mismatch('transaction_status otoritatif hilang');
    $aFraud = isset($a->fraud_status) ? (string)$a->fraud_status : null;
    $cbFraud = isset($cb['fraud_status']) && $cb['fraud_status'] !== null ? (string)$cb['fraud_status'] : null;
    if (!paylist_cb_midtrans_status_code_ok($aStatus, $aFraud, (string)$a->status_code)) {
        return $mismatch('status_code otoritatif tidak cocok kelas transaction_status otoritatif');
    }
    // Audit61 B2 state otoritatif MONOTON: status otoritatif yang
    // lebih maju merekonsiliasi callback basi, bukan karantina
    // permanen. PAID otoritatif atas callback pending/expire/
    // cancel/deny/capture-basi = settle tepat sekali lewat jalur
    // settlement biasa. Expire/cancel/deny otoritatif atas
    // callback pending = transisi non-lunas. Sebaliknya status
    // otoritatif yang belum semaju callback (pending vs klaim
    // settlement/expire) = retry durable (belum final), bukan
    // settle dan bukan karantina permanen. Konflik terminal lain
    // (mis. expire otoritatif vs klaim settlement) = karantina
    // manual terlihat. Status mundur tidak pernah membatalkan
    // PAID: handler/worker memakai status EFEKTIF otoritatif ini.
    $aPaid = ($aStatus === 'settlement') || ($aStatus === 'capture' && $aFraud === 'accept');
    $aFinalNonPaid = in_array($aStatus, ['expire', 'cancel', 'deny'], true)
        || ($aStatus === 'capture' && $aFraud === 'deny');
    $aPending = ($aStatus === 'pending') || ($aStatus === 'capture' && !$aPaid && !$aFinalNonPaid);
    if ($aStatus === $cbStatus) {
        if ((string)$a->status_code !== (string)($cb['status_code'] ?? '')) return $mismatch('status_code otoritatif beda status_code bertanda tangan callback');
        // fraud callback absen bukan klaim: fraud otoritatif
        // diterima apa adanya. Klaim fraud callback yang hadir
        // wajib sama persis dengan otoritatif.
        if ($cbFraud !== null && $aFraud !== $cbFraud) return $mismatch('fraud_status otoritatif beda klaim callback');
    } elseif ($aPaid && in_array($cbStatus, ['pending', 'expire', 'cancel', 'deny', 'capture'], true)) {
        // callback basi, dana otoritatif sudah PAID: lanjut settle.
    } elseif ($aFinalNonPaid && in_array($cbStatus, ['pending', 'capture'], true)) {
        // callback pending basi, otoritatif sudah final non-lunas.
    } elseif ($aPending && in_array($cbStatus, ['settlement', 'capture', 'expire', 'cancel', 'deny'], true)) {
        return $unavail('status otoritatif masih ' . $aStatus . ' belum semaju klaim callback ' . $cbStatus . ' (callback basi/terlalu dini)');
    } else {
        return $mismatch('transaction_status otoritatif ' . $aStatus . ' beda klaim callback ' . $cbStatus . ' dan bukan kemajuan monoton');
    }
    if (!empty($cb['payment_type']) && isset($a->payment_type) && (string)$a->payment_type !== (string)$cb['payment_type']) return $mismatch('payment_type callback beda dari otoritatif');
    $aTxn = isset($a->transaction_id) ? (string)$a->transaction_id : '';
    if (!empty($cb['transaction_id']) && $aTxn !== '' && $aTxn !== (string)$cb['transaction_id']) return $mismatch('transaction_id callback beda dari otoritatif (referensi berubah)');
    if (isset($a->signature_key)) {
        $sig = hash('sha512', (string)$a->order_id . (string)$a->status_code . (string)$a->gross_amount . $apiKey);
        if (!hash_equals($sig, (string)$a->signature_key)) return $mismatch('signature_key respons otoritatif tidak valid');
    }
    $isPaid = $aPaid;
    $parseTs = function ($v) {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) return null;
        return (new DateTimeImmutable($v, new DateTimeZone('Asia/Jakarta')))->getTimestamp();
    };
    $settlementTs = $parseTs($a->settlement_time ?? null);
    $transactionTs = $parseTs($a->transaction_time ?? null);
    return ['state' => 'ok', 'reason' => null,
            // Audit61 B2: settlement_time hanya sanity waktu;
            // timestamp lebih lambat BUKAN bukti dana berbeda dan
            // tidak membypass klaim spent lintas kanal.
            'paid_at_ts' => $settlementTs,
            'settlement_time_ts' => $settlementTs,
            'transaction_time_ts' => $transactionTs,
            'transaction_status' => $aStatus,
            'callback_transaction_status' => $cbStatus,
            'advanced' => $aStatus !== $cbStatus,
            'fraud_status' => $aFraud,
            'is_paid' => $isPaid,
            'transaction_id' => $aTxn,
            'payment_type' => isset($a->payment_type) ? (string)$a->payment_type : '',
            'retryable' => false];
}
// Binding transaction_id otoritatif ke alokasi checkout yang sudah
// ada (tidak menciptakan binding dari callback). Referensi sama
// dengan transaction_id berubah = conflict karantina.
function paylist_cb_bind_txn(mysqli $db, $provider, $ref, $txnId) {
    $txnId = trim((string)$txnId);
    if ($txnId === '') return ['bound', null];
    $account = paylist_evidence_account();
    $key = paylist_cb_alloc_key($account, $provider, $ref);
    try {
        $sel = $db->prepare("SELECT authoritative_txn_id, state FROM paylist_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
        if ($sel === false) return ['error', 'kolom transaction_id otoritatif belum termigrasi'];
        $sel->bind_param('sss', $account, $provider, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
    } catch (Throwable $e) { return ['error', 'binding transaction_id tidak terbaca']; }
    if (!$row) return ['noalloc', null];
    // Audit61 B2: transaction_id sama di dua order = karantina,
    // berapa pun nominalnya (dana yang sama tidak melunasi dua
    // order). Indeks unik (account, authoritative_txn_id) adalah
    // penegak atomik lomba; cek ini memberi alasan terbaca.
    try {
        $selX = $db->prepare("SELECT provider_ref FROM paylist_callback_allocations WHERE account = ? AND authoritative_txn_id = ? AND provider_ref_hash <> ? LIMIT 1");
        $selX->bind_param('sss', $account, $txnId, $key);
        $selX->execute();
        $other = $selX->get_result()->fetch_assoc();
        $selX->close();
        if ($other) return ['conflict', 'transaction_id otoritatif sama sudah terikat order lain — karantina manual, dana yang sama tidak melunasi dua order'];
    } catch (Throwable $e) { return ['error', 'cek transaction_id lintas order tidak terbaca']; }
    $old = (string)($row['authoritative_txn_id'] ?? '');
    if ($old !== '' && $old !== $txnId) {
        return ['conflict', 'transaction_id otoritatif berubah untuk referensi sama — karantina manual, tidak retarget'];
    }
    if ($old === $txnId) return ['bound', null];
    $upd = $db->prepare("UPDATE paylist_callback_allocations SET authoritative_txn_id = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ? AND (authoritative_txn_id IS NULL OR authoritative_txn_id = '')");
    $upd->bind_param('ssss', $txnId, $account, $provider, $key);
    try { $upd->execute(); $n = $upd->affected_rows; }
    catch (Throwable $e) {
        $upd->close();
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) return ['conflict', 'transaction_id otoritatif sama sudah terikat order lain (indeks unik) — karantina manual'];
        throw $e;
    }
    $upd->close();
    if ($n === 1) return ['bound', null];
    // Lomba duplikat konkuren: pemenang menulis transaction_id
    // yang sama; baca ulang sebelum menyatakan conflict.
    $sel = $db->prepare("SELECT authoritative_txn_id FROM paylist_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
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
function paylist_cb_retry_enqueue(mysqli $db, $provider, $ref, array $payload, $reason) {
    $account = paylist_evidence_account();
    $key = paylist_cb_alloc_key($account, $provider, $ref);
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
        $sel = $db->prepare("SELECT attempts, state FROM paylist_callback_retry_queue WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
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
            $upd = $db->prepare("UPDATE paylist_callback_retry_queue SET payload_json = ?, signature_verified = 1, state = ?, next_attempt_at = ?, last_reason = ? WHERE account = ? AND provider = ? AND provider_ref_hash = ? AND state <> 'done'");
            $upd->bind_param('sssssss', $json, $state, $next, $reasonStr, $account, $provider, $key);
            $ok = $upd->execute(); $upd->close(); return (bool)$ok;
        }
        $ins = $db->prepare("INSERT INTO paylist_callback_retry_queue (account, provider, provider_ref, provider_ref_hash, payload_json, signature_verified, attempts, state, next_attempt_at, last_reason) VALUES (?, ?, ?, ?, ?, 1, 0, ?, ?, ?)");
        if ($ins === false) return false;
        $ins->bind_param('ssssssss', $account, $provider, $refStr, $key, $json, $state, $next, $reasonStr);
        $ok = $ins->execute(); $ins->close(); return (bool)$ok;
    } catch (Throwable $e) {
        error_log('enqueue retry callback gagal: ' . get_class($e));
        return false;
    }
}
function paylist_cb_retry_finish(mysqli $db, $provider, $ref, $state, $reason, $leaseToken = null) {
    if (!in_array($state, ['done', 'quarantined', 'pending'], true)) return false;
    $account = paylist_evidence_account();
    $key = paylist_cb_alloc_key($account, $provider, $ref);
    $reasonStr = mb_substr((string)$reason, 0, 255);
    try {
        // Audit61 B3: finish melepas lease; worker ber-token hanya
        // boleh memfinalkan baris yang lease-nya masih miliknya
        // (handler/redelivery yang sudah memfinalkan tidak ditimpa).
        $sql = "UPDATE paylist_callback_retry_queue SET state = ?, last_reason = ?, lease_owner = NULL, lease_until = NULL WHERE account = ? AND provider = ? AND provider_ref_hash = ?"
            . ($leaseToken !== null ? " AND lease_owner = ?" : "");
        $upd = $db->prepare($sql);
        if ($upd === false) return false;
        if ($leaseToken !== null) $upd->bind_param('ssssss', $state, $reasonStr, $account, $provider, $key, $leaseToken);
        else $upd->bind_param('sssss', $state, $reasonStr, $account, $provider, $key);
        $ok = $upd->execute(); $upd->close(); return (bool)$ok;
    } catch (Throwable $e) { return false; }
}

// Audit61 B3: klaim lease atomik satu UPDATE bersyarat — dua
// worker konkuren atas baris sama, tepat satu yang menang
// (affected_rows=1). Lease kedaluwarsa (worker mati di tengah)
// membuat baris dapat diklaim ulang; attempts naik per klaim.
function paylist_cb_retry_claim(mysqli $db, $id, $leaseToken, $leaseSec = 180) {
    $leaseSec = max(30, min(600, (int)$leaseSec));
    try {
        $upd = $db->prepare("UPDATE paylist_callback_retry_queue SET attempts = attempts + 1, lease_owner = ?, lease_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND) WHERE id = ? AND state = 'pending' AND next_attempt_at <= UTC_TIMESTAMP() AND (lease_until IS NULL OR lease_until < UTC_TIMESTAMP())");
        if ($upd === false) return false;
        $idI = (int)$id;
        $upd->bind_param('sii', $leaseToken, $leaseSec, $idI);
        $upd->execute();
        $n = $upd->affected_rows;
        $upd->close();
        return $n === 1;
    } catch (Throwable $e) { return false; }
}
function paylist_cb_retry_release_lease(mysqli $db, $provider, $ref, $leaseToken) {
    $account = paylist_evidence_account();
    $key = paylist_cb_alloc_key($account, $provider, $ref);
    try {
        $upd = $db->prepare("UPDATE paylist_callback_retry_queue SET lease_owner = NULL, lease_until = NULL WHERE account = ? AND provider = ? AND provider_ref_hash = ? AND lease_owner = ?");
        if ($upd === false) return false;
        $upd->bind_param('ssss', $account, $provider, $key, $leaseToken);
        $upd->execute(); $upd->close(); return true;
    } catch (Throwable $e) { return false; }
}
// Visibilitas terminal operator: hitungan per state + umur
// karantina tertua, tanpa data pelanggan/payload.
function paylist_cb_retry_summary(mysqli $db) {
    $out = ['pending' => 0, 'quarantined' => 0, 'done' => 0, 'leased' => 0, 'quarantined_oldest_age_sec' => null];
    try {
        $r = $db->query("SELECT state, COUNT(*) AS n, SUM(CASE WHEN lease_until IS NOT NULL AND lease_until >= UTC_TIMESTAMP() THEN 1 ELSE 0 END) AS leased, MAX(CASE WHEN state = 'quarantined' THEN TIMESTAMPDIFF(SECOND, updated_at, UTC_TIMESTAMP()) END) AS oldest FROM paylist_callback_retry_queue GROUP BY state");
        if ($r) while ($x = $r->fetch_assoc()) {
            if (isset($out[(string)$x['state']])) $out[(string)$x['state']] = (int)$x['n'];
            $out['leased'] += (int)($x['leased'] ?? 0);
            if ($x['oldest'] !== null) $out['quarantined_oldest_age_sec'] = (int)$x['oldest'];
        }
    } catch (Throwable $e) {}
    return $out;
}
