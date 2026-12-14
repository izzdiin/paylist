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
function qris_cb_amount_ok(array $row, $paid) {
    if ($paid === null || !is_numeric($paid)) return false;
    $base = (int)ceil(qris_base_from_proforma_row($row));
    $expected = qris_cb_expected($row);
    $cap = ($expected !== null ? $expected : $base) + 10000;
    return (float)$paid >= $base - 0.01 && (float)$paid <= $cap;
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
// Tanam klaim spent callback per nominal. Insert PK yang sama dengan
// QRIS apply/manual menyerikan lomba: insert menunggu transaksi
// pemenang commit/rollback. Klaim jalur lain <600 detik milik
// proforma lain = karantina; klaim lama = berulang sah boleh jalan
// (klaim dasar lama tetap menahan QRIS berikutnya).
function qris_cb_plant_claims(mysqli $db, array $amounts, $provider, $proformaId) {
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
        $sel = $db->prepare("SELECT log_id, proforma_id, claim_kind, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds FROM qris_spent_claims WHERE account = ? AND claim_key = ? LIMIT 1");
        $sel->bind_param('ss', $account, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$row) throw new RuntimeException('klaim callback duplikat tetapi baris pemilik tidak terbaca');
        if ($row['proforma_id'] !== null && (int)$row['proforma_id'] === (int)$proformaId) continue;
        if ((int)$row['age_seconds'] < 600) {
            return [false, 'klaim nominal Rp ' . $amount . ' baru dilunasi jalur lain ('
                . (string)$row['claim_kind'] . ', umur ' . (int)$row['age_seconds']
                . ' dtk) — dugaan uang yang sama lintas tagihan, dikarantina untuk tinjauan operator'];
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
        qris_cb_quarantine($db, $provider, $ref, (int)$prof0['id'], $prof0['id_pelanggan'], (int)ceil(qris_base_from_proforma_row($prof0)), qris_cb_expected($prof0), $paid, $currency, $reason);
        return ['outcome' => 'quarantined', 'reason' => $reason];
    };
    if (!$merchantOk) return $quarantine('merchant callback beda dari akun merchant terdaftar — karantina manual');
    if ($currency !== 'IDR') return $quarantine('mata uang callback bukan IDR — karantina manual');
    if (!qris_cb_amount_ok($prof0, $paid)) return $quarantine('nominal terbayar hilang/kurang/beda jauh dari tagihan terikat — karantina manual');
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
                qris_cb_quarantine($db, $provider, $ref, (int)$prof['id'], $prof['id_pelanggan'], (int)ceil(qris_base_from_proforma_row($prof)), qris_cb_expected($prof), $paid, $currency, 'tagihan sudah PAID sebelum callback ini — tanpa kredit kedua, karantina manual bila dana memang masuk dua kali');
                return ['outcome' => 'duplicate', 'reason' => 'sudah PAID'];
            }
            if (!qris_cb_eligible($db, $prof)) {
                $db->rollback();
                return $quarantine('state tagihan ' . (string)$prof['status'] . ' tidak eligible settlement callback otomatis — karantina manual');
            }
            if (!qris_cb_amount_ok($prof, $paid)) {
                $db->rollback();
                return $quarantine('nominal terbayar beda dari tagihan terikat terkunci — karantina manual');
            }
            $idtrxInv = str_replace('PRO-', 'INV-', (string)$prof['idtrx']);
            $cek = $db->prepare("SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?");
            $cek->bind_param('s', $idtrxInv);
            $cek->execute();
            $nMasuk = (int)$cek->get_result()->fetch_assoc()['n'];
            $cek->close();
            if ($nMasuk > 0) {
                $db->rollback();
                qris_cb_quarantine($db, $provider, $ref, (int)$prof['id'], $prof['id_pelanggan'], (int)ceil(qris_base_from_proforma_row($prof)), qris_cb_expected($prof), $paid, $currency, 'ledger pemasukan idtrx ini sudah ada — tanpa kredit kedua, karantina manual');
                return ['outcome' => 'duplicate', 'reason' => 'ledger sudah ada'];
            }
            [$bind, $bindWhy] = qris_cb_alloc_bind($db, $provider, $ref, (int)$prof['id'], $prof['id_pelanggan'], (int)ceil(qris_base_from_proforma_row($prof)), qris_cb_expected($prof), $paid, $currency, 'settled', 'settlement ' . $provider . ' terverifikasi');
            if ($bind !== 'bound') {
                $db->rollback();
                if ($bind === 'conflict') return $quarantine((string)$bindWhy);
                return ['outcome' => 'duplicate', 'reason' => (string)$bindWhy];
            }
            [$claimOk, $claimWhy] = qris_cb_plant_claims($db, $amounts, $provider, (int)$prof['id']);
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
