<?php
// Audit55 harness staging warganet — fixture sintetis saja.
// Mode: repro | full | worker-dup <dedupe> <amount> | worker-callback <paymentId>
// Tanpa secret: fungsi matcher/apply/duplikat dipanggil langsung (jalur
// HTTP notify diuji smoke terpisah: GET 405, POST tanpa secret 401).
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { fwrite(STDERR, "db unavailable\n"); exit(2); }
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';

$mode = $argv[1] ?? 'full';

if ($mode === 'worker-dup') {
    $dedupe = (string)($argv[2] ?? ''); $amount = (int)($argv[3] ?? 0);
    // jitter kecil agar dua worker benar-benar tumpang tindih
    usleep(random_int(0, 30000));
    $r = paylist_duplicate_notification($db, $dedupe, $amount, 'payment');
    echo json_encode($r) . "\n"; exit(0);
}
if ($mode === 'worker-callback') {
    // Simulasi klaim callback Midtrans settlement persis predikat
    // status-handler.php audit54: kunci payment FOR UPDATE, PAID =
    // duplikat, klaim status<>'PAID', kredit satu transaksi.
    // Bukan handler asli (Notification asli memanggil API Midtrans);
    // dinyatakan apa adanya di bukti.
    $payId = (int)($argv[2] ?? 0);
    $delayMs = (int)($argv[3] ?? 0);
    usleep($delayMs > 0 ? $delayMs * 1000 : random_int(0, 30000));
    for ($try = 1; $try <= 3; $try++) {
        try {
            $db->begin_transaction();
            $st = $db->prepare("SELECT id,idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status FROM payment WHERE id=? FOR UPDATE");
            $st->bind_param('i', $payId); $st->execute();
            $p = $st->get_result()->fetch_assoc(); $st->close();
            if (!$p || $p['status'] === 'PAID') { $db->rollback(); echo json_encode(['result'=>'duplicate']) . "\n"; exit(0); }
            $st = $db->prepare("SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?");
            $st->bind_param('s', $p['idtrx']); $st->execute();
            $n = (int)$st->get_result()->fetch_assoc()['n']; $st->close();
            if ($n > 0) { $db->rollback(); echo json_encode(['result'=>'duplicate-pemasukan']) . "\n"; exit(0); }
            $st = $db->prepare("UPDATE payment SET status='PAID', metode='bank_transfer' WHERE id=? AND status<>'PAID'");
            $st->bind_param('i', $payId); $st->execute(); $claimed = $st->affected_rows; $st->close();
            if ($claimed !== 1) { $db->rollback(); echo json_encode(['result'=>'lost-claim']) . "\n"; exit(0); }
            $st = $db->prepare("UPDATE pelanggan SET status_pembayaran='PAID', masa_aktif=masa_aktif+30, poin=poin+10 WHERE id_pelanggan=?");
            $st->bind_param('s', $p['id_pelanggan']); $st->execute(); $st->close();
            $tgl = date('Y-m-d H:i:s'); $tipe = 'midtrans-sim';
            $st = $db->prepare("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES (?,?,?,?,?,?,?)");
            $st->bind_param('sssssss', $p['idtrx'], $p['id_pelanggan'], $p['nama_pelanggan'], $p['layanan'], $p['tagihan'], $tgl, $tipe);
            $st->execute(); $st->close();
            $db->commit();
            echo json_encode(['result'=>'settled']) . "\n"; exit(0);
        } catch (Throwable $e) {
            try { $db->rollback(); } catch (Throwable $x) {}
            if (in_array((int)$e->getCode(), [1213,1205], true) && $try < 3) { usleep(80000 * $try); continue; }
            echo json_encode(['result'=>'error','note'=>get_class($e)]) . "\n"; exit(0);
        }
    }
    exit(0);
}

$RUN = 'A55' . date('His') . random_int(100, 999);
$pass = 0; $fail = 0;
function cek($label, $cond, $detail = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
    else { $fail++; echo "FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}
$pelIds = []; $payIds = []; $logIds = []; $idtrxs = []; $seq = 0; $mitraIds = []; $mitraNames = [];
$outbox0 = (int)$db->query("SELECT COUNT(*) n FROM paylist_effect_outbox")->fetch_assoc()['n'];
$alert0 = (int)$db->query("SELECT COUNT(*) n FROM paylist_alert_outbox")->fetch_assoc()['n'];
function snap918($db) {
    $r = $db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");
    $o = []; while ($x = $r->fetch_assoc()) $o[] = $x; return json_encode($o);
}
$snap0 = snap918($db);

function buatPelanggan($db, $RUN, &$seq, &$pelIds) {
    $seq++;
    $id = 955100000 + (crc32($RUN) % 800000) + $seq * 7;
    while (true) {
        $st = $db->prepare("SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=?");
        $st->bind_param('i', $id); $st->execute();
        $n = (int)$st->get_result()->fetch_assoc()['n']; $st->close();
        if ($n === 0) break; $id++;
    }
    $nama = $RUN . ' Pelanggan ' . $seq;
    $layanan = 'New Family 7Mbps'; $email = strtolower($RUN) . $seq . '@example.invalid';
    $nohp = ''; $tgl = '2026-01-01'; $pw = 'x'; $router = '';
    $st = $db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES (?,?,?,?,?,?,?,'UNPAID',?,0,0)");
    $st->bind_param('isssssss', $id, $nama, $layanan, $email, $nohp, $tgl, $pw, $router);
    $st->execute(); $st->close();
    $pelIds[] = $id;
    return [$id, $nama];
}
function buatPayment($db, $RUN, $pelId, $nama, $status, $tagihan, $kode, &$payIds, &$idtrxs, &$seq) {
    $seq++;
    $idtrx = $RUN . '-TRX-' . $seq . '-' . random_int(1000, 9999);
    $layanan = 'New Family 7Mbps';
    if ($kode === null) {
        $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik) VALUES (?,?,?,?,?,?,NULL)");
        $st->bind_param('sssssi', $nama, $idtrx, $status, $pelId, $layanan, $tagihan);
    } else {
        $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik) VALUES (?,?,?,?,?,?,?)");
        $st->bind_param('sssssii', $nama, $idtrx, $status, $pelId, $layanan, $tagihan, $kode);
    }
    $st->execute(); $id = (int)$st->insert_id; $st->close();
    $payIds[] = $id; $idtrxs[] = $idtrx;
    return [$id, $idtrx];
}
function buatLog($db, $RUN, $amount, &$logIds, &$seq) {
    $seq++;
    $dedupe = $RUN . '-dedupe-' . $seq;
    $title = $RUN . ' notif ' . $seq;
    $text = 'Pembayaran ' . $RUN . ' seq ' . $seq . ' Rp' . $amount;
    $st = $db->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status) VALUES ('a55-harness','com.gojek.gopaymerchant',?,?,?,?,?,'logged')");
    $nt = '2026-12-14 08:00:' . str_pad((string)($seq % 60), 2, '0', STR_PAD_LEFT);
    $st->bind_param('issss', $amount, $title, $text, $nt, $dedupe);
    $st->execute(); $id = (int)$st->insert_id; $st->close();
    $logIds[] = $id;
    return [$id, $dedupe];
}
function q1($db, $sql, $types = '', ...$args) {
    $st = $db->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute(); $r = $st->get_result()->fetch_assoc(); $st->close(); return $r;
}
function state($db, $payId, $pelId, $idtrx) {
    $p = q1($db, "SELECT status FROM payment WHERE id=?", 'i', $payId);
    $pel = q1($db, "SELECT masa_aktif,poin,status_pembayaran FROM pelanggan WHERE id_pelanggan=?", 'i', $pelId);
    $m = q1($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?", 's', $idtrx);
    return [$p['status'] ?? '?', (int)($pel['masa_aktif'] ?? -1), (int)($pel['poin'] ?? -1), (int)$m['n']];
}
function cleanup($db, $pelIds, $payIds, $logIds, $idtrxs, $mitraIds = [], $mitraNames = []) {
    $in = function ($a) { return $a ? implode(',', array_map('intval', $a)) : '0'; };
    $db->query("DELETE FROM paylist_effect_outbox WHERE log_id IN (" . $in($logIds) . ")");
    $db->query("DELETE FROM paylist_alert_outbox WHERE log_id IN (" . $in($logIds) . ")");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE log_id IN (" . $in($logIds) . ")");
    $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN (" . $in($logIds) . ") OR payment_id IN (" . $in($payIds) . ")");
    $db->query("DELETE FROM paylist_receipt_claims WHERE log_id IN (" . $in($logIds) . ")");
    $db->query("DELETE FROM paylist_legacy_quarantine_claims WHERE log_id IN (" . $in($logIds) . ")");
    $db->query("DELETE FROM paylist_manual_releases WHERE log_id IN (" . $in($logIds) . ")");
    $db->query("DELETE FROM paylist_evidence_bindings WHERE log_id IN (" . $in($logIds) . ")");
    $db->query("DELETE FROM paylist_evidence_watch WHERE log_id IN (" . $in($logIds) . ")");
    if ($idtrxs) {
        $ph = implode(',', array_fill(0, count($idtrxs), '?'));
        $st = $db->prepare("DELETE FROM pemasukan WHERE idtrx IN ($ph)");
        $st->bind_param(str_repeat('s', count($idtrxs)), ...$idtrxs); $st->execute(); $st->close();
    }
    if ($idtrxs) {
        $ph = implode(',', array_fill(0, count($idtrxs), '?'));
        $st = $db->prepare("DELETE FROM pemasukan_hotspot WHERE idtrx IN ($ph)");
        $st->bind_param(str_repeat('s', count($idtrxs)), ...$idtrxs); $st->execute(); $st->close();
    }
    if ($mitraNames) {
        $ph = implode(',', array_fill(0, count($mitraNames), '?'));
        $st = $db->prepare("DELETE FROM saldo_history WHERE username IN ($ph)");
        $st->bind_param(str_repeat('s', count($mitraNames)), ...$mitraNames); $st->execute(); $st->close();
    }
    $db->query("DELETE FROM mitra WHERE id_mitra IN (" . $in($mitraIds) . ")");
    $db->query("DELETE FROM paylist_log WHERE id IN (" . $in($logIds) . ")");
    $db->query("DELETE FROM payment WHERE id IN (" . $in($payIds) . ")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . $in($pelIds) . ")");
}

try {
if ($mode === 'repro') {
    // Insiden persis: UNPAID -> PENDING -> log logged (matcher lama
    // tidak match) -> EXPIRED -> pindai ulang duplikat ditelan.
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'UNPAID', 150000, 9, $payIds, $idtrxs, $seq);
    $db->query("UPDATE payment SET status='PENDING' WHERE id=" . (int)$pay);
    [$log, $dedupe] = buatLog($db, $RUN, 151059, $logIds, $seq);
    $db->query("UPDATE payment SET status='EXPIRED' WHERE id=" . (int)$pay);
    $hits = paylist_find_candidates($db, 151059);
    $notifySrc = file_get_contents('/var/www/html/paylist/notify.php');
    $dupSwallowed = strpos($notifySrc, "if (\$inserted && \$type === 'payment'") !== false
        && strpos($notifySrc, 'paylist_duplicate_notification') === false;
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    cek('REPRO kandidat EXPIRED berkode = 0 (celah audit54)', count($hits) === 0, 'kandidat=' . count($hits));
    cek('REPRO duplikat dedupe ditelan notify (tanpa rematch)', $dupSwallowed);
    cek('REPRO payment EXPIRED belum lunas', $stt === 'EXPIRED' && $nMasuk === 0 && $masa === 0, "status=$stt pemasukan=$nMasuk masa=$masa");
    echo "RUN $RUN repro selesai\n";
} elseif ($mode === 'full') {
    // S1 insiden persis + duplikat logged rematch settle sekali
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'UNPAID', 150000, 9, $payIds, $idtrxs, $seq);
    $db->query("UPDATE payment SET status='PENDING' WHERE id=" . (int)$pay); // callback VA pending
    [$log, $dedupe] = buatLog($db, $RUN, 151059, $logIds, $seq);            // notif QRIS tercatat logged
    $db->query("UPDATE payment SET status='EXPIRED' WHERE id=" . (int)$pay); // callback expire
    $r = paylist_duplicate_notification($db, $dedupe, 151059, 'payment');    // pindai ulang duplikat
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    $lg = q1($db, "SELECT match_status,rematch_count,rematched_by,applied_at FROM paylist_log WHERE id=?", 'i', $log);
    cek('S1 duplikat logged -> rematch matched+apply EXPIRED Rp151.059',
        ($r['status'] ?? '') === 'matched' && ($r['apply'] ?? '') === 'ok' && $stt === 'PAID' && $nMasuk === 1 && $masa === 30 && $poin === 10,
        json_encode($r) . " status=$stt pemasukan=$nMasuk masa=$masa poin=$poin");
    cek('S1 stempel rematch dedupe-duplicate', (int)$lg['rematch_count'] === 1 && $lg['rematched_by'] === 'dedupe-duplicate' && $lg['applied_at'] !== null);
    // S1b duplikat matched-applied idempoten
    $r2 = paylist_duplicate_notification($db, $dedupe, 151059, 'payment');
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    $lg2 = q1($db, "SELECT rematch_count FROM paylist_log WHERE id=?", 'i', $log);
    cek('S1b duplikat matched idempoten tanpa kredit kedua',
        ($r2['status'] ?? '') === 'matched' && $nMasuk === 1 && $masa === 30 && $poin === 10 && (int)$lg2['rematch_count'] === 1,
        json_encode($r2) . " pemasukan=$nMasuk masa=$masa poin=$poin");

    // S2 EXPIRED berkode jalur insert baru settle sekali + apply ulang noop
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    $base = 161000; $kode = 77; $amt = paylist_expected_nominal($base, $kode);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'EXPIRED', $base, $kode, $payIds, $idtrxs, $seq);
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $m = paylist_match_notification($db, $log);
    $a = ($m['status'] === 'matched') ? paylist_apply_payment($db, $log) : ['applied' => false];
    $a2 = paylist_apply_payment($db, $log);
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    cek('S2 EXPIRED berkode insert-baru lunas sekali, apply ulang noop',
        $m['status'] === 'matched' && !empty($a['applied']) && empty($a2['applied']) && $stt === 'PAID' && $nMasuk === 1 && $masa === 30 && $poin === 10,
        "match={$m['status']} pemasukan=$nMasuk masa=$masa poin=$poin");

    // S3 EXPIRED tanpa kode tidak settle (insert + duplikat)
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    $base = 162000; $amt = paylist_expected_nominal($base, 9);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'EXPIRED', $base, null, $payIds, $idtrxs, $seq);
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $m = paylist_match_notification($db, $log);
    $r = paylist_duplicate_notification($db, $dedupe, $amt, 'payment');
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    cek('S3 EXPIRED tanpa kode tidak settle',
        $m['status'] === 'logged' && ($r['status'] ?? '') === 'logged' && $stt === 'EXPIRED' && $nMasuk === 0 && $masa === 0,
        "match={$m['status']} dup=" . ($r['status'] ?? '?') . " status=$stt pemasukan=$nMasuk");

    // S4 ambigu EXPIRED+UNPAID nominal sama tidak settle; duplikat
    // tetap ambigu; force-match operator ke EXPIRED tepat satu.
    [$pelA, $namaA] = buatPelanggan($db, $RUN, $seq, $pelIds);
    [$pelB, $namaB] = buatPelanggan($db, $RUN, $seq, $pelIds);
    $base = 163000; $kode = 55; $amt = paylist_expected_nominal($base, $kode);
    [$payE, $idtrxE] = buatPayment($db, $RUN, $pelA, $namaA, 'EXPIRED', $base, $kode, $payIds, $idtrxs, $seq);
    [$payU, $idtrxU] = buatPayment($db, $RUN, $pelB, $namaB, 'UNPAID', $base, $kode, $payIds, $idtrxs, $seq);
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $m = paylist_match_notification($db, $log);
    $r = paylist_duplicate_notification($db, $dedupe, $amt, 'payment');
    [$stE, , , $nE] = state($db, $payE, $pelA, $idtrxE);
    [$stU, , , $nU] = state($db, $payU, $pelB, $idtrxU);
    cek('S4 ambigu EXPIRED+UNPAID tidak auto-settle, duplikat tetap ambigu',
        $m['status'] === 'ambiguous' && (int)$m['candidates'] === 2 && ($r['status'] ?? '') === 'ambiguous'
        && $stE === 'EXPIRED' && $stU === 'UNPAID' && $nE === 0 && $nU === 0,
        "match={$m['status']} kandidat={$m['candidates']} dup=" . ($r['status'] ?? '?'));
    $bukti = 'A55BUKTI' . str_pad((string)(crc32($RUN) % 100000000), 8, '0', STR_PAD_LEFT) . '1234';
    $fm = paylist_force_match($db, $log, 'a55-harness', $bukti, $payE, 'gopay');
    [$stE, $masaE, $poinE, $nE] = state($db, $payE, $pelA, $idtrxE);
    [$stU, , , $nU] = state($db, $payU, $pelB, $idtrxU);
    cek('S4b force-match operator ke EXPIRED lunas tepat satu',
        !empty($fm['applied']) && $stE === 'PAID' && $nE === 1 && $masaE === 30 && $stU === 'UNPAID' && $nU === 0,
        json_encode(['applied' => $fm['applied'] ?? null, 'note' => $fm['note'] ?? '']) . " E=$stE/$nE U=$stU/$nU");

    // S5 duplikat nominal beda tidak rematch; nominal benar settle
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    $base = 164000; $kode = 33; $amt = paylist_expected_nominal($base, $kode);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'EXPIRED', $base, $kode, $payIds, $idtrxs, $seq);
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $rBad = paylist_duplicate_notification($db, $dedupe, $amt + 1, 'payment');
    [$stt, , , $nMasuk] = state($db, $pay, $pel, $idtrx);
    $okBad = ($rBad['status'] ?? '') === 'logged' && $stt === 'EXPIRED' && $nMasuk === 0;
    $rOk = paylist_duplicate_notification($db, $dedupe, $amt, 'payment');
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    cek('S5 duplikat nominal beda ditolak rematch, nominal benar settle',
        $okBad && ($rOk['status'] ?? '') === 'matched' && $stt === 'PAID' && $nMasuk === 1 && $masa === 30,
        "bad=" . json_encode($rBad) . " ok=" . json_encode($rOk));

    // S6 duplikat matched-belum-applied retry settle sekali
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    $base = 165000; $kode = 44; $amt = paylist_expected_nominal($base, $kode);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'EXPIRED', $base, $kode, $payIds, $idtrxs, $seq);
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $m = paylist_match_notification($db, $log); // matched saja, apply sengaja dilewati
    $r = paylist_duplicate_notification($db, $dedupe, $amt, 'payment');
    $r2 = paylist_duplicate_notification($db, $dedupe, $amt, 'payment');
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    cek('S6 duplikat matched-belum-applied settle sekali, berikutnya idempoten',
        $m['status'] === 'matched' && ($r['apply'] ?? '') === 'ok' && ($r2['status'] ?? '') === 'matched'
        && $stt === 'PAID' && $nMasuk === 1 && $masa === 30 && $poin === 10,
        "dup=" . json_encode($r) . " pemasukan=$nMasuk masa=$masa");

    // S7 status lain berkode (CANCEL) bukan kandidat
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    $base = 166000; $kode = 66; $amt = paylist_expected_nominal($base, $kode);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'CANCEL', $base, $kode, $payIds, $idtrxs, $seq);
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $m = paylist_match_notification($db, $log);
    $r = paylist_duplicate_notification($db, $dedupe, $amt, 'payment');
    [$stt, , , $nMasuk] = state($db, $pay, $pel, $idtrx);
    cek('S7 CANCEL berkode bukan kandidat, tidak settle',
        $m['status'] === 'logged' && ($r['status'] ?? '') === 'logged' && $stt === 'CANCEL' && $nMasuk === 0);

    // S8 regresi UNPAID + PENDING normal
    foreach ([['UNPAID', 167000, 71], ['PENDING', 168000, 72]] as [$statusAwal, $base, $kode]) {
        [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
        $amt = paylist_expected_nominal($base, $kode);
        [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, $statusAwal, $base, $kode, $payIds, $idtrxs, $seq);
        [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
        $m = paylist_match_notification($db, $log);
        $a = ($m['status'] === 'matched') ? paylist_apply_payment($db, $log) : ['applied' => false];
        [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
        cek("S8 regresi $statusAwal berkode lunas sekali",
            $m['status'] === 'matched' && !empty($a['applied']) && $stt === 'PAID' && $nMasuk === 1 && $masa === 30 && $poin === 10);
    }

    // S9 statis: alokator + checkout menghitung EXPIRED terpakai
    $allocSrc = file_get_contents('/var/www/html/payment/kode_unik_alloc.php');
    $checkoutSrc = file_get_contents('/var/www/html/payment/checkout.php');
    cek('S9 alokator himpunan terpakai mencakup EXPIRED (statis)',
        strpos($allocSrc, "status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL") !== false);
    cek('S9b checkout cek duplikat kode mencakup EXPIRED (statis)',
        strpos($checkoutSrc, "status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik = ?") !== false);

    // S10 konkuren duplikat x2 atas logged EXPIRED tepat satu
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    $base = 169000; $kode = 88; $amt = paylist_expected_nominal($base, $kode);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'EXPIRED', $base, $kode, $payIds, $idtrxs, $seq);
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $self = __FILE__;
    $cmd = 'php ' . escapeshellarg($self) . ' worker-dup ' . escapeshellarg($dedupe) . ' ' . (int)$amt;
    $out = shell_exec("($cmd & $cmd & wait) 2>&1");
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    cek('S10 konkuren duplikat x2 EXPIRED tepat satu kredit',
        $stt === 'PAID' && $nMasuk === 1 && $masa === 30 && $poin === 10,
        trim((string)$out) . " pemasukan=$nMasuk masa=$masa poin=$poin");

    // S11 konkuren duplikat-QRIS vs klaim callback (simulasi predikat
    // status-handler) 3 putaran EXPIRED tepat satu
    for ($round = 1; $round <= 3; $round++) {
        [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
        $base = 170000 + $round * 1000; $kode = 90 + $round; $amt = paylist_expected_nominal($base, $kode);
        [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'EXPIRED', $base, $kode, $payIds, $idtrxs, $seq);
        [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
        $cmdD = 'php ' . escapeshellarg($self) . ' worker-dup ' . escapeshellarg($dedupe) . ' ' . (int)$amt;
        $cmdC = 'php ' . escapeshellarg($self) . ' worker-callback ' . (int)$pay;
        $out = shell_exec("($cmdD & $cmdC & wait) 2>&1");
        [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
        cek("S11 putaran $round konkuren QRIS-duplikat vs callback-klaim EXPIRED tepat satu",
            $stt === 'PAID' && $nMasuk === 1 && $masa === 30 && $poin === 10,
            trim(str_replace("\n", ' | ', (string)$out)) . " pemasukan=$nMasuk masa=$masa poin=$poin");
    }

    // S11b konkuren arah sebaliknya: callback ditunda 200ms, QRIS
    // duplikat menang, klaim callback sesudahnya duplikat.
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    $base = 174000; $kode = 94; $amt = paylist_expected_nominal($base, $kode);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'EXPIRED', $base, $kode, $payIds, $idtrxs, $seq);
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $cmdD = 'php ' . escapeshellarg($self) . ' worker-dup ' . escapeshellarg($dedupe) . ' ' . (int)$amt;
    $cmdC = 'php ' . escapeshellarg($self) . ' worker-callback ' . (int)$pay . ' 200';
    $out = shell_exec("($cmdD & $cmdC & wait) 2>&1");
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    cek('S11b konkuren QRIS-duplikat menang vs callback tertunda EXPIRED tepat satu',
        $stt === 'PAID' && $nMasuk === 1 && $masa === 30 && $poin === 10 && strpos((string)$out, '"duplicate"') !== false,
        trim(str_replace("\n", ' | ', (string)$out)) . " pemasukan=$nMasuk masa=$masa poin=$poin");

    // S12 callback settlement menyusul sesudah QRIS settle EXPIRED:
    // duplikat, tanpa kredit kedua.
    [$pel, $nama] = buatPelanggan($db, $RUN, $seq, $pelIds);
    $base = 175000; $kode = 95; $amt = paylist_expected_nominal($base, $kode);
    [$pay, $idtrx] = buatPayment($db, $RUN, $pel, $nama, 'EXPIRED', $base, $kode, $payIds, $idtrxs, $seq);
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $r = paylist_duplicate_notification($db, $dedupe, $amt, 'payment');
    $outC = shell_exec('php ' . escapeshellarg($self) . ' worker-callback ' . (int)$pay . ' 2>&1');
    [$stt, $masa, $poin, $nMasuk] = state($db, $pay, $pel, $idtrx);
    cek('S12 callback menyusul sesudah QRIS EXPIRED duplikat tanpa kredit kedua',
        ($r['apply'] ?? '') === 'ok' && strpos((string)$outC, '"duplicate"') !== false
        && $stt === 'PAID' && $nMasuk === 1 && $masa === 30 && $poin === 10,
        trim((string)$outC) . " pemasukan=$nMasuk masa=$masa poin=$poin");

    // S13 top-up EXPIRED berkode via duplikat logged settle sekali
    $seq++; $mitraNama = $RUN . ' Mitra ' . $seq; $mitraHp = '0899555' . str_pad((string)random_int(0,99999),5,'0',STR_PAD_LEFT); // numerik: matched_id_pelanggan int
    $st = $db->prepare("INSERT INTO mitra (nama_mitra,no_hp,email,alamat,bank,no_rek,saldo,refcode) VALUES (?,?,?,'-','-','-',1000,?)");
    $em = strtolower($RUN) . 'mitra@example.invalid'; $rc = 'A55' . random_int(1000,9999);
    $st->bind_param('ssss', $mitraNama, $mitraHp, $em, $rc); $st->execute();
    $mitraId = (int)$st->insert_id; $st->close(); $mitraIds[] = $mitraId; $mitraNames[] = $mitraNama;
    $base = 987000; $kode = 96; $amt = paylist_expected_nominal($base, $kode);
    $seq++; $idtrxT = $RUN . '-TRX-TOPUP-' . $seq;
    $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik) VALUES (?,?,'EXPIRED',?,'TopUp-Saldo',?,?)");
    $st->bind_param('sssii', $mitraNama, $idtrxT, $mitraHp, $base, $kode); $st->execute();
    $payT = (int)$st->insert_id; $st->close(); $payIds[] = $payT; $idtrxs[] = $idtrxT;
    [$log, $dedupe] = buatLog($db, $RUN, $amt, $logIds, $seq);
    $candT = count(paylist_find_candidates($db, $amt));
    $r = paylist_duplicate_notification($db, $dedupe, $amt, 'payment');
    $noteT = q1($db, "SELECT apply_note,match_status FROM paylist_log WHERE id=?", 'i', $log);
    $r2 = paylist_duplicate_notification($db, $dedupe, $amt, 'payment');
    $mRow = q1($db, "SELECT saldo FROM mitra WHERE id_mitra=?", 'i', $mitraId);
    $hRow = q1($db, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx=?", 's', $idtrxT);
    $pRow = q1($db, "SELECT status FROM payment WHERE id=?", 'i', $payT);
    cek('S13 top-up EXPIRED berkode duplikat logged settle sekali, duplikat berikutnya idempoten',
        ($r['apply'] ?? '') === 'ok' && ($r2['status'] ?? '') === 'matched' && $pRow['status'] === 'PAID'
        && (int)$mRow['saldo'] === 988000 && (int)$hRow['n'] === 1,
        "kandidat=$candT note=" . json_encode($noteT) . " " . json_encode($r) . " " . json_encode($r2) . " saldo=" . $mRow['saldo'] . " hotspot=" . $hRow['n'] . " status=" . $pRow['status']);
    echo "RUN $RUN full selesai\n";
} else {
    fwrite(STDERR, "mode tidak dikenal\n"); exit(2);
}
} finally {
    cleanup($db, $pelIds, $payIds, $logIds, $idtrxs, $mitraIds, $mitraNames);
    // verifikasi bersih + 918/919/920 + antrean lama tidak berubah
    $sisaPel = $pelIds ? (int)$db->query("SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', array_map('intval', $pelIds)) . ")")->fetch_assoc()['n'] : 0;
    $sisaPay = $payIds ? (int)$db->query("SELECT COUNT(*) n FROM payment WHERE id IN (" . implode(',', array_map('intval', $payIds)) . ")")->fetch_assoc()['n'] : 0;
    $sisaLog = $logIds ? (int)$db->query("SELECT COUNT(*) n FROM paylist_log WHERE id IN (" . implode(',', array_map('intval', $logIds)) . ")")->fetch_assoc()['n'] : 0;
    $outbox1 = (int)$db->query("SELECT COUNT(*) n FROM paylist_effect_outbox")->fetch_assoc()['n'];
    $alert1 = (int)$db->query("SELECT COUNT(*) n FROM paylist_alert_outbox")->fetch_assoc()['n'];
    cek('Z fixture bersih 0 sisa pelanggan/payment/log', $sisaPel === 0 && $sisaPay === 0 && $sisaLog === 0,
        "pel=$sisaPel pay=$sisaPay log=$sisaLog");
    cek('Z antrean lama tidak di-flush/diubah', $outbox1 === $outbox0 && $alert1 === $alert0,
        "effect $outbox0->$outbox1 alert $alert0->$alert1");
    cek('Z log 918/919/920 utuh', snap918($db) === $snap0);
    echo "HASIL $pass PASS, $fail FAIL (RUN $RUN mode $mode)\n";
}
exit($fail > 0 ? 1 : 0);
