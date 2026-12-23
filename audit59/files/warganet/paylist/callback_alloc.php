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
function paylist_cb_plant_claims(mysqli $db, array $amounts, $provider, $paymentId, $idtrx, $paidAtTs = null) {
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
            // Audit58: umur berapa pun bukan bukti uang berbeda;
            // hanya paid_at provider sesudah klaim yang membuktikan.
            if ($paidAtTs === null || (int)$paidAtTs <= (int)$r['claim_ts']) {
                return [false, 'klaim nominal Rp ' . $amount . ' sudah dilunasi jalur lain ('
                    . (string)$r['identity_key'] . ', umur ' . (int)$r['age_seconds']
                    . ' dtk) dan waktu bayar provider tidak terbukti sesudah klaim itu — dugaan uang yang sama lintas kanal, dikarantina untuk tinjauan operator'];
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

// ===== Audit59 P0 callback Midtrans (review 7717923114/7717963009) =====
// Signature Midtrans hanya mengautentikasi order_id+status_code+
// gross_amount. transaction_status, fraud_status, currency,
// payment_type, merchant_id, settlement_time/transaction_time
// (paid_at) TIDAK bertanda tangan: field itu tidak pernah menjadi
// bukti sendiri. Aturan audit59:
//  (1) status_code bertanda tangan wajib cocok kelas status yang
//      diklaim (settlement/capture-accept/challenge=200,
//      pending=201, expire/cancel/deny/capture-deny=202);
//      klaim status yang diubah dengan signature lama ditolak.
//  (2) paid_at callback diabaikan total untuk Midtrans. Ia hanya
//      boleh melewati klaim spent lintas kanal bila berasal dari
//      Status API server terautentikasi (Basic server key) yang
//      responsnya cocok order/gross/currency/merchant/status/
//      payment_type dan signature responsnya valid.
//  (3) capture (fraud_status tak bertanda tangan) wajib
//      verifikasi otoritatif; tanpa sumber otoritatif = karantina.
//  (4) settlement: bila sumber otoritatif terkonfigurasi, wajib
//      cocok; mismatch/gagal ambil = karantina. Bila belum
//      terkonfigurasi, settlement hanya bertumpu inti bertanda
//      tangan + binding checkout persis dan paid_at tidak dipakai
//      (klaim lintas kanal tetap karantina) — residual tercatat,
//      bukan bukti otoritatif.
//  (5) nominal Midtrans persis amount_expected binding checkout.
//      Alternatif gross-up fee menurut payment_type tak bertanda
//      tangan DIHAPUS untuk Midtrans (fee/kanal terikat persis
//      saat checkout: gross Snap = nominal binding, fee provider
//      bukan tambahan nominal pelanggan).
// Konfigurasi sumber otoritatif (env, bukan DB pelanggan):
// PAYLIST_MIDTRANS_STATUS_API_BASE = basis Status API sandbox/
// produksi Midtrans (https) atau mock staging http://127.0.0.1:port;
// PAYLIST_MIDTRANS_STATUS_API_KEY opsional = server key sandbox
// untuk API itu (tanpa env ini dipakai server key konfigurasi
// merchant yang memverifikasi signature callback). Basis http
// selain loopback ditolak. Tanpa basis = 'unconfigured'.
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
function paylist_cb_midtrans_authoritative($orderId, $serverKey, $merchantAccount, array $cb) {
    $base = trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_BASE') ?: ''));
    if ($base === '') return ['state' => 'unconfigured', 'reason' => 'sumber status otoritatif Midtrans belum terkonfigurasi (PAYLIST_MIDTRANS_STATUS_API_BASE kosong)', 'paid_at_ts' => null];
    $parts = parse_url($base);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)($parts['host'] ?? ''));
    if (!(($scheme === 'https' && $host !== '') || ($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true)))) {
        return ['state' => 'unavailable', 'reason' => 'basis Status API Midtrans tidak aman/tidak valid — karantina manual', 'paid_at_ts' => null];
    }
    $apiKey = trim((string)(getenv('PAYLIST_MIDTRANS_STATUS_API_KEY') ?: ''));
    if ($apiKey === '') $apiKey = (string)$serverKey;
    if ($apiKey === '' || (string)$merchantAccount === '') {
        return ['state' => 'unavailable', 'reason' => 'kunci/akun merchant Status API Midtrans tidak terbukti — karantina manual', 'paid_at_ts' => null];
    }
    $url = rtrim($base, '/') . '/v2/' . rawurlencode((string)$orderId) . '/status';
    $ch = curl_init($url);
    if ($ch === false) return ['state' => 'unavailable', 'reason' => 'Status API Midtrans tidak dapat disiapkan — karantina manual', 'paid_at_ts' => null];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Basic ' . base64_encode($apiKey . ':')],
    ]);
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false || $http !== 200) {
        return ['state' => 'unavailable', 'reason' => 'Status API Midtrans tidak menjawab 200 (HTTP ' . $http . ') — karantina manual', 'paid_at_ts' => null];
    }
    $a = json_decode((string)$body);
    if (!is_object($a)) return ['state' => 'mismatch', 'reason' => 'respons Status API Midtrans bukan JSON objek — karantina manual', 'paid_at_ts' => null];
    $mismatch = function ($why) { return ['state' => 'mismatch', 'reason' => 'status otoritatif Midtrans tidak cocok: ' . $why . ' — karantina manual', 'paid_at_ts' => null]; };
    if ((string)($a->order_id ?? '') !== (string)$orderId) return $mismatch('order_id beda');
    if ((string)($a->status_code ?? '') !== '200') return $mismatch('status_code otoritatif bukan 200');
    if (!isset($a->gross_amount) || !is_numeric($a->gross_amount) || !isset($cb['gross_amount']) || !is_numeric($cb['gross_amount'])
        || abs((float)$a->gross_amount - (float)$cb['gross_amount']) > 0.001) return $mismatch('gross_amount beda');
    if (strtoupper((string)($a->currency ?? '')) !== 'IDR') return $mismatch('currency otoritatif bukan IDR');
    if (isset($a->merchant_id) && (string)$a->merchant_id !== (string)$merchantAccount) return $mismatch('merchant_id otoritatif beda akun binding');
    $aStatus = (string)($a->transaction_status ?? '');
    $aFraud = isset($a->fraud_status) ? (string)$a->fraud_status : null;
    $aPaid = ($aStatus === 'settlement') || ($aStatus === 'capture' && $aFraud === 'accept');
    if (!$aPaid) return $mismatch('transaction_status otoritatif bukan settlement/capture-accept');
    if (isset($cb['transaction_status']) && (string)$cb['transaction_status'] !== $aStatus) return $mismatch('transaction_status callback beda dari otoritatif (field tak bertanda tangan diubah)');
    if (isset($cb['currency']) && strtoupper((string)$cb['currency']) !== 'IDR') return $mismatch('currency callback bukan IDR');
    if (!empty($cb['payment_type']) && isset($a->payment_type) && (string)$a->payment_type !== (string)$cb['payment_type']) return $mismatch('payment_type callback beda dari otoritatif');
    if (!empty($cb['merchant_id']) && (string)$cb['merchant_id'] !== (string)$merchantAccount) return $mismatch('merchant_id callback beda akun binding');
    if (!isset($a->signature_key)) return $mismatch('signature_key respons otoritatif hilang');
    $sig = hash('sha512', (string)$a->order_id . (string)$a->status_code . (string)$a->gross_amount . $apiKey);
    if (!hash_equals($sig, (string)$a->signature_key)) return $mismatch('signature_key respons otoritatif tidak valid');
    $paidAtTs = null;
    foreach (['settlement_time', 'transaction_time'] as $tf) {
        if (isset($a->$tf) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$a->$tf)) {
            $paidAtTs = (new DateTimeImmutable((string)$a->$tf, new DateTimeZone('Asia/Jakarta')))->getTimestamp();
            break;
        }
    }
    return ['state' => 'ok', 'reason' => null, 'paid_at_ts' => $paidAtTs,
            'transaction_status' => $aStatus, 'payment_type' => isset($a->payment_type) ? (string)$a->payment_type : ''];
}

