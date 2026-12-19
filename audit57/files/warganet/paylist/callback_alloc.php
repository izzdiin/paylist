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
function paylist_cb_amount_ok(array $row, $paid) {
    if ($paid === null || !is_numeric($paid)) return false;
    $base = (int)ceil(paylist_base_from_payment_row($row));
    $expected = paylist_cb_expected($row);
    $cap = ($expected !== null ? $expected : $base) + 10000;
    return (float)$paid >= $base - 0.01 && (float)$paid <= $cap;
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
// Tanam klaim spent callback per nominal. Kembali [true,null] atau
// [false,alasan] bila klaim jalur lain <600 detik atas nominal sama
// milik payment lain (dugaan uang yang sama; karantina, bukan kredit
// kedua). Klaim lama tidak menahan pembayaran berulang sah.
function paylist_cb_plant_claims(mysqli $db, array $amounts, $provider, $paymentId, $idtrx) {
    $account = paylist_evidence_account();
    $identityKey = 'callback-ledger:' . (string)$provider . ':' . (int)$paymentId;
    foreach ($amounts as $amount) {
        $amount = (int)$amount;
        $sel = $db->prepare("SELECT identity_key, log_id, payment_id, TIMESTAMPDIFF(SECOND, claimed_at, NOW()) AS age_seconds FROM paylist_spent_claims WHERE account = ? AND amount = ? ORDER BY claimed_at ASC");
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
            if ((int)$r['age_seconds'] < 600) {
                return [false, 'klaim nominal Rp ' . $amount . ' baru dilunasi jalur lain ('
                    . (string)$r['identity_key'] . ', umur ' . (int)$r['age_seconds']
                    . ' dtk) — dugaan uang yang sama lintas tagihan, dikarantina untuk tinjauan operator'];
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
function paylist_cb_alloc_lookup(mysqli $db, $provider, $ref) {
    $account = paylist_evidence_account();
    $key = paylist_cb_alloc_key($account, $provider, $ref);
    $sel = $db->prepare("SELECT target_id, id_pelanggan, amount_base, currency, state FROM paylist_callback_allocations WHERE account = ? AND provider = ? AND provider_ref_hash = ? LIMIT 1");
    if ($sel === false) throw new RuntimeException('tabel alokasi callback tidak tersedia');
    $sel->bind_param('sss', $account, $provider, $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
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
