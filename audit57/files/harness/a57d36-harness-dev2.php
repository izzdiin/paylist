<?php
// Audit57 D36 harness deV2 staging — fixture namespace A57D36 saja.
// Tanpa secret/kirim live: fungsi dipanggil langsung, outbox tidak di-flush.
// FAIL yang diharapkan (gap nyata) dihitung jujur, bukan disembunyikan.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php'; $db = $conn;
require_once '/var/www/html/bayarQR/qris_match.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
$mode = $argv[1] ?? 'main';
$T0 = gmmktime(3, 0, 0, 12, 14, 2026);
if (strpos($mode, 'worker-') === 0) {
    $now = (int)($argv[2] ?? $T0); putenv('QRIS_D36_NOW_UTC=' . $now);
    usleep(random_int(0, 30000));
    if ($mode === 'worker-apply') {
        $r = qris_apply_payment($db, (int)$argv[3]);
        echo json_encode(['worker' => 'apply', 'applied' => !empty($r['applied']), 'note' => substr((string)($r['note'] ?? ''), 0, 80)]) . "\n";
    } elseif ($mode === 'worker-config-retire') {
        // argv: now merchant days paymentId
        $c = qris_d36_set_retention($db, (string)$argv[3], (int)$argv[4], 'a57d36');
        $db->begin_transaction();
        try { $done = qris_d36_retire_one($db, (int)$argv[5], $now); $db->commit(); }
        catch (Throwable $e) { $db->rollback(); $done = false; }
        echo json_encode(['worker' => 'config-retire', 'config_ok' => !empty($c['ok']), 'retired' => $done]) . "\n";
    } elseif ($mode === 'worker-retire') {
        $db->begin_transaction();
        try { $done = qris_d36_retire_one($db, (int)$argv[3], $now); $db->commit(); }
        catch (Throwable $e) { $db->rollback(); $done = false; }
        echo json_encode(['worker' => 'retire', 'retired' => $done]) . "\n";
    } elseif ($mode === 'worker-alloc') {
        $r = qris_alokasi_kode_unik($db, (int)$argv[3]);
        echo json_encode(['worker' => 'alloc', 'kode' => $r['kode'] ?? null]) . "\n";
    } elseif ($mode === 'worker-config') {
        $c = qris_d36_set_retention($db, (string)$argv[3], (int)$argv[4], 'a57d36');
        echo json_encode(['worker' => 'config', 'ok' => !empty($c['ok'])]) . "\n";
    }
    exit(0);
}
putenv('QRIS_D36_NOW_UTC=' . $T0);
$RUN = 'A57D36' . date('His') . random_int(100, 999);
$pass = 0; $fail = 0;
function cek($label, $cond, $detail = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
    else { $fail++; echo "FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}
function q1($db, $sql, $types = '', ...$args) {
    $st = $db->prepare($sql); if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute(); $r = $st->get_result()->fetch_assoc(); $st->close(); return $r;
}
function snap918($db) {
    $r = $db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id");
    $o = []; while ($x = $r->fetch_assoc()) $o[] = $x; return json_encode($o);
}
$snap0 = snap918($db);
$effect0 = (int)q1($db, "SELECT COUNT(*) n FROM qris_effect_outbox")['n'];
$alert0 = (int)q1($db, "SELECT COUNT(*) n FROM qris_alert_outbox")['n'];
$pelIds = []; $payIds = []; $logIds = []; $idtrxs = []; $nominals = []; $merchants = []; $seq = 0;
$utc = function ($ts) { return gmdate('Y-m-d H:i:s', $ts); };
function buatPel($db, $RUN, &$seq, &$pelIds) {
    $seq++; $id = 999999600 + (crc32($RUN) % 300) + $seq * 3;
    while ((int)q1($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=?", 'i', $id)['n'] > 0) $id++;
    $nama = $RUN . ' Pel ' . $seq;
    $st = $db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES (?,?, 'A57-Profile', '', '', ?, 100000, CURDATE(), 'x', 0, 'UNPAID', 0, 'A57-NONE', '0', NULL)");
    $user = 'a57-' . $id; $st->bind_param('iss', $id, $nama, $user);
    $st->execute(); $st->close(); $pelIds[] = $id; return [$id, $nama];
}
function buatPay($db, $RUN, $pelId, $nama, $status, $base, $kode, $expiredAt, $merchant, &$seq, &$payIds, &$idtrxs) {
    $seq++; $idtrx = 'PRO-' . $RUN . '-' . $seq;
    $router = $merchant ?? 'A57-NONE';
    $st = $db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik,expired_at) VALUES (?,?,?,?, 'A57-Profile', ?, '2026-12-01', ?,?,?,?)");
    $st->bind_param('ssisiisis', $idtrx, $router, $pelId, $nama, $base, $base, $status, $kode, $expiredAt);
    $st->execute(); $id = (int)$st->insert_id; $st->close();
    $inv = 'INV-' . $RUN . '-' . $seq;
    $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES (?,?,'A57-REF',?,?, 'A57-Profile', ?, '2026-12-01 00:00:00', 'Midtrans')");
    $st->bind_param('sssii', $nama, $inv, $status, $pelId, $base);
    $st->execute(); $st->close();
    $chk = $db->query("SHOW TABLES LIKE 'qris_allocation_generations'");
    if ($chk && $chk->num_rows && $kode !== null) {
        $nom = qris_expected_nominal($base, $kode);
        $g = $db->prepare("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES (?,?,?,'observed','2026-12-01 00:00:00')");
        $g->bind_param('iii', $id, $kode, $nom); $g->execute(); $g->close();
    }
    if ($kode === null) $db->query("UPDATE proforma SET kode_unik=NULL WHERE id=$id");
    $payIds[] = $id; $idtrxs[] = $idtrx; return [$id, $idtrx];
}
function buatLog($db, $RUN, $amt, &$seq, &$logIds, $title = null, $text = null, $nt = null) {
    $seq++; $dedupe = $RUN . '-dedupe-' . $seq;
    $title = $title ?? ($RUN . ' notif ' . $seq);
    $text = $text ?? ('Pembayaran ' . $RUN . ' seq ' . $seq . ' Rp' . $amt);
    $nt = $nt ?? ('2026-12-14 08:00:' . str_pad((string)($seq % 60), 2, '0', STR_PAD_LEFT));
    $st = $db->prepare("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json,received_at) VALUES ('a57-harness','com.gojek.gopaymerchant',?,?,?,?,?,'logged','{}','2026-12-14 08:00:00')");
    $st->bind_param('issss', $amt, $title, $text, $nt, $dedupe);
    $st->execute(); $id = (int)$st->insert_id; $st->close(); $logIds[] = $id;
    return [$id, $title, $text, $nt];
}
function spawnWorkers($cmds) {
    $parts = [];
    foreach ($cmds as $i => $c) $parts[] = '(' . $c . ' > /tmp/a57d36w-' . getmypid() . '-' . $i . '.log 2>&1) &';
    shell_exec(implode(' ', $parts) . ' wait');
    $out = [];
    foreach ($cmds as $i => $c) { $out[] = trim((string)@file_get_contents('/tmp/a57d36w-' . getmypid() . '-' . $i . '.log')); @unlink('/tmp/a57d36w-' . getmypid() . '-' . $i . '.log'); }
    return $out;
}
$self = __FILE__;
try {
echo "RUN $RUN T0=" . $utc($T0) . " UTC effect=$effect0 alert=$alert0\n";
cek('awal 918/919/920 logged/null', strpos($snap0, '"logged"') !== false);

// --- Merchant key ---
$mShort = $RUN . '-SHORT'; $mLong = $RUN . '-LONG'; $merchants[] = $mShort; $merchants[] = $mLong;
qris_d36_set_retention($db, $mShort, 7, 'a57d36');
qris_d36_set_retention($db, $mLong, 90, 'a57d36');
cek('merchant key trim', qris_d36_merchant_key(['router' => '  ' . $mShort . '  ']) === $mShort);
cek('merchant kosong/null -> default', qris_d36_merchant_key(['router' => '']) === 'default' && qris_d36_merchant_key(['router' => null]) === 'default');
$pad = str_repeat('x', 191 - strlen($RUN) - 1);
$k1 = qris_d36_merchant_key(['router' => $RUN . '-' . $pad . '-AAAA']);
$k2 = qris_d36_merchant_key(['router' => $RUN . '-' . $pad . '-BBBB']);
cek('merchant >191 tidak tabrakan truncasi', $k1 !== $k2, 'k1==k2=' . ($k1 === $k2 ? 'ya' : 'tidak'));
$mCase = $RUN . '-CaseKey'; $merchants[] = $mCase;
qris_d36_set_retention($db, $mCase, 7, 'a57d36');
$caseLookup = qris_d36_retention_days($db, strtolower($mCase));
cek('merchant case-variant tidak berbagi konfigurasi', $caseLookup !== 7, 'lookup_lower=' . var_export($caseLookup, true));
cek('merchant literal default terbedakan dari kosong', qris_d36_merchant_key(['router' => 'default']) !== qris_d36_merchant_key(['router' => '']));
// rename flip: umur 10 hari, short7 tidak eligible -> rename ke kosong/default30 eligible
[$pelA, $namaA] = buatPel($db, $RUN, $seq, $pelIds);
[$payA] = buatPay($db, $RUN, $pelA, $namaA, 'EXPIRED', 621000, 71, $utc($T0 - 10 * 86400), $mShort, $seq, $payIds, $idtrxs);
$rowA = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,router FROM proforma WHERE id=?", 'i', $payA);
$eligShort = qris_d36_row_eligible($db, $rowA, $T0);
$db->query("UPDATE proforma SET router=NULL WHERE id=$payA");
$rowA2 = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,router FROM proforma WHERE id=?", 'i', $payA);
$eligRenamed = qris_d36_row_eligible($db, $rowA2, $T0);
cek('rename merchant tidak menghidupkan eligibilitas', $eligShort === false && $eligRenamed === false,
    "short=" . var_export($eligShort, true) . " renamed=" . var_export($eligRenamed, true));
// rename ke short: long90 eligible -> short7 tidak eligible + retire prematur
[$pelB, $namaB] = buatPel($db, $RUN, $seq, $pelIds);
[$payB] = buatPay($db, $RUN, $pelB, $namaB, 'EXPIRED', 622000, 72, $utc($T0 - 10 * 86400), $mLong, $seq, $payIds, $idtrxs);
$rowB = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,router FROM proforma WHERE id=?", 'i', $payB);
$eligLong = qris_d36_row_eligible($db, $rowB, $T0);
$db->query("UPDATE proforma SET router='" . $db->real_escape_string($mShort) . "' WHERE id=$payB");
$rowB2 = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,router FROM proforma WHERE id=?", 'i', $payB);
$eligShort2 = qris_d36_row_eligible($db, $rowB2, $T0);
cek('rename merchant tidak memensiunkan prematur', $eligLong === true && $eligShort2 === true,
    "long=" . var_export($eligLong, true) . " renamed_short=" . var_export($eligShort2, true));

// --- Timestamp hilang fail-closed ---
[$pelC, $namaC] = buatPel($db, $RUN, $seq, $pelIds);
$amtC = qris_expected_nominal(623000, 73); $nominals[] = $amtC;
[$payC] = buatPay($db, $RUN, $pelC, $namaC, 'EXPIRED', 623000, 73, null, null, $seq, $payIds, $idtrxs);
$db->begin_transaction(); $retC = qris_d36_retire_one($db, $payC, $T0 + 365 * 86400); $db->commit();
$rowC = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,router FROM proforma WHERE id=?", 'i', $payC);
cek('expired_at hilang: held, tidak retired +365d, 0 kandidat',
    $retC === false && $rowC['code_retired_at'] === null
    && qris_d36_row_held($db, $rowC, $T0 + 365 * 86400) === true
    && qris_d36_row_eligible($db, $rowC, $T0) === false
    && count(qris_find_candidates($db, $amtC)) === 0);

// --- Tombstone atomik: rollback tidak menanam, commit sebelum reuse, lomba retire x2 ---
[$pelD, $namaD] = buatPel($db, $RUN, $seq, $pelIds);
$amtD = qris_expected_nominal(624000, 74); $nominals[] = $amtD;
[$payD] = buatPay($db, $RUN, $pelD, $namaD, 'EXPIRED', 624000, 74, $utc($T0 - 40 * 86400), null, $seq, $payIds, $idtrxs);
$db->begin_transaction(); $rTx = qris_d36_retire_one($db, $payD, $T0); $db->rollback();
$tombAfterRollback = (int)q1($db, "SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=?", 'i', $payD)['n'];
cek('retire rollback: tombstone tidak tertanam', $rTx === true && $tombAfterRollback === 0);
$outs = spawnWorkers([
    "php $self worker-retire $T0 $payD",
    "php $self worker-retire $T0 $payD",
]);
$tombD = (int)q1($db, "SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=?", 'i', $payD)['n'];
$legacyD = (int)q1($db, "SELECT COUNT(*) n FROM paylist_legacy_tombstone_total WHERE total=?", 'i', $amtD)['n'];
$rowD = q1($db, "SELECT status,code_retired_at FROM proforma WHERE id=?", 'i', $payD);
cek('lomba retire x2: tepat satu tombstone + legacy + retired_at',
    $tombD === 1 && $legacyD === 1 && $rowD['code_retired_at'] === $utc($T0), implode(' | ', $outs));
// reuse kode sama nominal beda sesudah tombstone commit; nominal lama karantina
[$pelE, $namaE] = buatPel($db, $RUN, $seq, $pelIds);
$amtE = qris_expected_nominal(625000, 74); $nominals[] = $amtE;
[$payE, $trxE] = buatPay($db, $RUN, $pelE, $namaE, 'UNPAID', 625000, 74, null, null, $seq, $payIds, $idtrxs);
[$logOld] = buatLog($db, $RUN, $amtD, $seq, $logIds);
$mOld = qris_match_notification($db, $logOld);
cek('reuse sesudah tombstone: notif nominal pensiun tidak melunasi reuse',
    ($mOld['status'] ?? '') === 'logged' && q1($db, "SELECT status FROM proforma WHERE id=?", 'i', $payE)['status'] === 'UNPAID');
[$logE] = buatLog($db, $RUN, $amtE, $seq, $logIds);
$mE = qris_match_notification($db, $logE);
$aE = ($mE['status'] ?? '') === 'matched' ? qris_apply_payment($db, $logE) : ['applied' => false];
cek('reuse nominal beda settle tepat sekali', !empty($aE['applied'])
    && (int)q1($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?", 's', str_replace('PRO-', 'INV-', $trxE))['n'] === 1);

// --- Config vs apply/sweep konkuren: invariant tepat-satu ---
for ($round = 1; $round <= 4; $round++) {
    $mR = $RUN . '-RACE' . $round; $merchants[] = $mR;
    qris_d36_set_retention($db, $mR, 90, 'a57d36');
    [$pelR, $namaR] = buatPel($db, $RUN, $seq, $pelIds);
    $baseR = 626000 + $round * 1000; $kodeR = 74 + $round;
    $amtR = qris_expected_nominal($baseR, $kodeR); $nominals[] = $amtR;
    [$payR, $trxR] = buatPay($db, $RUN, $pelR, $namaR, 'EXPIRED', $baseR, $kodeR, $utc($T0 - 10 * 86400), $mR, $seq, $payIds, $idtrxs);
    [$logR] = buatLog($db, $RUN, $amtR, $seq, $logIds);
    $mRr = qris_match_notification($db, $logR);
    $outs = spawnWorkers([
        "php $self worker-apply $T0 $logR",
        "php $self worker-config-retire $T0 $mR 7 $payR",
    ]);
    $pR = q1($db, "SELECT status,code_retired_at FROM proforma WHERE id=?", 'i', $payR);
    $masukR = (int)q1($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?", 's', str_replace('PRO-', 'INV-', $trxR))['n'];
    $tombR = (int)q1($db, "SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=?", 'i', $payR)['n'];
    $settle = $pR['status'] === 'PAID' && $masukR === 1 && $tombR === 0;
    $retire = $pR['status'] === 'EXPIRED' && $masukR === 0 && $tombR === 1 && $pR['code_retired_at'] !== null;
    $held = $pR['status'] === 'EXPIRED' && $masukR === 0 && $tombR === 0;
    cek("config-vs-apply round$round tepat-satu/tahan aman matched=" . ($mRr['status'] ?? '?') . "/" . ($mRr['via'] ?? ''),
        ($settle xor $retire xor $held) && $masukR <= 1,
        "status={$pR['status']} masuk=$masukR tomb=$tombR " . implode(' | ', $outs));
}

// --- Config vs allocate konkuren (sweep di dalam alokator) ---
$mAlloc = $RUN . '-ALLOC'; $merchants[] = $mAlloc;
qris_d36_set_retention($db, $mAlloc, 30, 'a57d36');
[$pelH, $namaH] = buatPel($db, $RUN, $seq, $pelIds);
$amtH = qris_expected_nominal(632000, 80); $nominals[] = $amtH;
[$payH] = buatPay($db, $RUN, $pelH, $namaH, 'EXPIRED', 632000, 80, $utc($T0 - 40 * 86400), $mAlloc, $seq, $payIds, $idtrxs);
[$pelI, $namaI] = buatPel($db, $RUN, $seq, $pelIds);
[$payI] = buatPay($db, $RUN, $pelI, $namaI, 'UNPAID', 633000, null, null, null, $seq, $payIds, $idtrxs);
// jangan sweep global bila ada baris nonfixture yang akan ter-retire
$otherRetire = 0;
$resO = $db->query("SELECT id,status,kode_unik,expired_at,code_retired_at,router FROM proforma WHERE status='EXPIRED' AND kode_unik IS NOT NULL AND code_retired_at IS NULL AND expired_at IS NOT NULL AND id <> $payH");
while ($o = $resO->fetch_assoc()) {
    if (!qris_d36_row_held($db, $o, $T0) && !qris_d36_row_eligible($db, $o, $T0)) $otherRetire++;
}
if ($otherRetire > 0) {
    echo "INFO config-vs-allocate NOT RUN: $otherRetire baris nonfixture akan ter-retire sweep global\n";
} else {
    $outs = spawnWorkers([
        "php $self worker-alloc $T0 $payI 633000",
        "php $self worker-config $T0 $mAlloc 90",
    ]);
    $rowH = q1($db, "SELECT status,code_retired_at FROM proforma WHERE id=?", 'i', $payH);
    $tombH = (int)q1($db, "SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=?", 'i', $payH)['n'];
    $kodeI = q1($db, "SELECT kode_unik FROM proforma WHERE id=?", 'i', $payI)['kode_unik'];
    $nomI = $kodeI === null ? null : qris_expected_nominal(633000, (int)$kodeI);
    $retiredOk = ($rowH['code_retired_at'] !== null && $tombH === 1) || ($rowH['code_retired_at'] === null && $tombH === 0);
    cek('config-vs-allocate konkuren: tombstone konsisten, nominal pensiun tidak diterbitkan',
        $retiredOk && $nomI !== $amtH,
        "retired=" . var_export($rowH['code_retired_at'], true) . " tomb=$tombH kode_baru=" . var_export($kodeI, true) . ' ' . implode(' | ', $outs));
}

// --- Durable claim selamat dari penghapusan sumber + cleanup allowlist ---
[$pelF, $namaF] = buatPel($db, $RUN, $seq, $pelIds);
$amtF = qris_expected_nominal(631000, 79); $nominals[] = $amtF;
[$payF, $trxF] = buatPay($db, $RUN, $pelF, $namaF, 'UNPAID', 631000, 79, null, null, $seq, $payIds, $idtrxs);
[$logF, $titleF, $textF, $ntF] = buatLog($db, $RUN, $amtF, $seq, $logIds);
$mF = qris_match_notification($db, $logF);
$aF = ($mF['status'] ?? '') === 'matched' ? qris_apply_payment($db, $logF) : ['applied' => false];
$claimF = q1($db, "SELECT event_key,log_id,target_id,claim_kind FROM qris_event_claims WHERE log_id=?", 'i', $logF);
cek('fixture durable claim tertanam', !empty($aF['applied']) && $claimF && $claimF['claim_kind'] === 'event');
// manifest sumber (log+target+ledger) saja, klaim TIDAK di manifest ini
$manifestSrc = ['namespace' => $RUN, 'entries' => []];
$addEntry = function (&$man, $table, $id) use ($db, $RUN) {
    $out = shell_exec('php /tmp/a57d36-cleanup-allowlist.php digest dev2 ' . escapeshellarg($table) . ' ' . escapeshellarg((string)$id));
    $d = json_decode((string)$out, true);
    if ($d && $d[0]['digest']) $man['entries'][] = ['table' => $table, 'id' => $d[0]['id'], 'digest' => $d[0]['digest'], 'provenance' => 'harness-manifest:' . $RUN];
};
$ledgerF = q1($db, "SELECT id_pembayaran FROM pemasukan WHERE idtrx=?", 's', str_replace('PRO-', 'INV-', $trxF));
if ($ledgerF) $addEntry($manifestSrc, 'pemasukan', $ledgerF['id_pembayaran']);
$addEntry($manifestSrc, 'qris_notif_log', $logF);
$addEntry($manifestSrc, 'proforma', $payF);
file_put_contents('/tmp/a57d36-manifest-src.json', json_encode($manifestSrc));
$purgeSrc = shell_exec('php /tmp/a57d36-cleanup-allowlist.php purge dev2 /tmp/a57d36-manifest-src.json; echo exit:$?');
$claimAfter = q1($db, "SELECT event_key,log_id,target_id FROM qris_event_claims WHERE event_key=?", 's', $claimF['event_key']);
cek('klaim durable selamat sesudah sumber dihapus (manifest)',
    strpos((string)$purgeSrc, 'PURGE-OK') !== false && $claimAfter !== null
    && q1($db, "SELECT id FROM qris_notif_log WHERE id=?", 'i', $logF) === null
    && q1($db, "SELECT id FROM proforma WHERE id=?", 'i', $payF) === null,
    trim((string)$purgeSrc));
// event sama, target baru nominal sama: harus karantina via event-claim
[$pelG, $namaG] = buatPel($db, $RUN, $seq, $pelIds);
[$payG, $trxG] = buatPay($db, $RUN, $pelG, $namaG, 'UNPAID', 631000, 79, null, null, $seq, $payIds, $idtrxs);
[$logG] = buatLog($db, $RUN, $amtF, $seq, $logIds, $titleF, $textF, $ntF);
$mG = qris_match_notification($db, $logG);
cek('event sama sesudah sumber hilang tetap karantina, target baru tidak lunas',
    ($mG['status'] ?? '') === 'logged' && q1($db, "SELECT status FROM proforma WHERE id=?", 'i', $payG)['status'] === 'UNPAID'
    && (int)q1($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?", 's', str_replace('PRO-', 'INV-', $trxG))['n'] === 0,
    json_encode(['status' => $mG['status'] ?? null, 'via' => $mG['via'] ?? null]));
// refusal: digest tamper, klaim backfill, log 918
$tamper = ['namespace' => $RUN, 'entries' => [['table' => 'qris_event_claims', 'id' => $claimF['event_key'],
    'digest' => str_repeat('0', 64), 'provenance' => 'harness-manifest:' . $RUN]]];
file_put_contents('/tmp/a57d36-manifest-tamper.json', json_encode($tamper));
$outTamper = shell_exec('php /tmp/a57d36-cleanup-allowlist.php purge dev2 /tmp/a57d36-manifest-tamper.json; echo exit:$?');
cek('cleanup menolak digest tamper', strpos((string)$outTamper, 'REFUSED') !== false && strpos((string)$outTamper, 'exit:2') !== false, trim((string)$outTamper));
$bf = q1($db, "SELECT event_key FROM qris_event_claims WHERE claim_kind='event-backfill' ORDER BY log_id LIMIT 1");
$manBf = ['namespace' => $RUN, 'entries' => []];
$addEntry($manBf, 'qris_event_claims', $bf['event_key']);
file_put_contents('/tmp/a57d36-manifest-bf.json', json_encode($manBf));
$outBf = shell_exec('php /tmp/a57d36-cleanup-allowlist.php purge dev2 /tmp/a57d36-manifest-bf.json; echo exit:$?');
cek('cleanup menolak klaim event-backfill nonfixture', strpos((string)$outBf, 'event-backfill') !== false && strpos((string)$outBf, 'exit:2') !== false, trim((string)$outBf));
$man918 = ['namespace' => $RUN, 'entries' => []];
$addEntry($man918, 'qris_notif_log', 918);
file_put_contents('/tmp/a57d36-manifest-918.json', json_encode($man918));
$out918 = shell_exec('php /tmp/a57d36-cleanup-allowlist.php purge dev2 /tmp/a57d36-manifest-918.json; echo exit:$?');
cek('cleanup menolak log 918', strpos((string)$out918, '918') !== false && strpos((string)$out918, 'exit:2') !== false, trim((string)$out918));
$orphan = q1($db, "SELECT COUNT(*) n FROM qris_event_claims WHERE log_id NOT IN (SELECT id FROM qris_notif_log) AND target_id NOT IN (SELECT id FROM proforma)");
echo "INFO orphan_event_claims_saat_ini=" . $orphan['n'] . " (termasuk fixture durable di atas; purge hanya via manifest)\n";

// --- Manifest cleanup semua fixture tersisa ---
$man = ['namespace' => $RUN, 'entries' => []];
$logIn = implode(',', array_map('intval', $logIds)) ?: '0';
$payIn = implode(',', array_map('intval', $payIds)) ?: '0';
$pelIn = implode(',', array_map('intval', $pelIds)) ?: '0';
foreach (['qris_effect_outbox', 'qris_alert_outbox',
          'qris_receipt_claims', 'qris_legacy_quarantine_claims', 'qris_evidence_bindings',
          'qris_evidence_watch'] as $t) {
    $col = strpos($t, 'outbox') !== false ? 'id' : 'log_id';
    $r = $db->query("SELECT $col AS pk FROM $t WHERE log_id IN ($logIn)");
    if ($r) while ($x = $r->fetch_assoc()) $addEntry($man, $t, $x['pk']);
}
$r = $db->query("SELECT log_id AS pk FROM qris_spent_claims WHERE log_id IN ($logIn) OR proforma_id IN ($payIn)");
if ($r) while ($x = $r->fetch_assoc()) $addEntry($man, 'qris_spent_claims', $x['pk']);
$r = $db->query("SELECT event_key AS pk FROM qris_event_claims WHERE log_id IN ($logIn)");
if ($r) while ($x = $r->fetch_assoc()) $addEntry($man, 'qris_event_claims', $x['pk']);
$chk = $db->query("SHOW TABLES LIKE 'qris_allocation_generations'");
if ($chk && $chk->num_rows) { $r = $db->query("SELECT id AS pk FROM qris_allocation_generations WHERE proforma_id IN ($payIn)"); if ($r) while ($x = $r->fetch_assoc()) $addEntry($man, 'qris_allocation_generations', $x['pk']); }
$r = $db->query("SELECT id AS pk FROM paylist_code_tombstone WHERE invoice_id IN ($payIn)");
if ($r) while ($x = $r->fetch_assoc()) $addEntry($man, 'paylist_code_tombstone', $x['pk']);
foreach (array_unique($nominals) as $nom) {
    if (q1($db, "SELECT total FROM paylist_legacy_tombstone_total WHERE total=?", 'i', $nom)) $addEntry($man, 'paylist_legacy_tombstone_total', $nom);
}
foreach (array_unique($merchants) as $m) $addEntry($man, 'paylist_retention_config', $m);
$r = $db->query("SELECT id_pembayaran AS pk FROM pemasukan WHERE id_pelanggan IN ($pelIn)");
if ($r) while ($x = $r->fetch_assoc()) $addEntry($man, 'pemasukan', $x['pk']);
$r = $db->query("SELECT id AS pk FROM payment WHERE id_pelanggan IN ($pelIn)");
if ($r) while ($x = $r->fetch_assoc()) $addEntry($man, 'payment', $x['pk']);
foreach ($logIds as $id) if (q1($db, "SELECT id FROM qris_notif_log WHERE id=?", 'i', $id)) $addEntry($man, 'qris_notif_log', $id);
foreach ($payIds as $id) if (q1($db, "SELECT id FROM proforma WHERE id=?", 'i', $id)) $addEntry($man, 'proforma', $id);
foreach ($pelIds as $id) $addEntry($man, 'pelanggan', $id);
file_put_contents('/tmp/a57d36-manifest-' . $RUN . '.json', json_encode($man));
echo "MANIFEST entries=" . count($man['entries']) . " file=/tmp/a57d36-manifest-$RUN.json\n";
$purge = shell_exec('php /tmp/a57d36-cleanup-allowlist.php purge dev2 /tmp/a57d36-manifest-' . $RUN . '.json; echo exit:$?');
echo trim((string)$purge) . "\n";
$sisa = (int)q1($db, "SELECT COUNT(*) n FROM proforma WHERE id IN ($payIn)")['n']
    + (int)q1($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN ($logIn)")['n']
    + (int)q1($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN ($pelIn)")['n']
    + (int)q1($db, "SELECT COUNT(*) n FROM qris_event_claims WHERE log_id IN ($logIn)")['n']
    + (int)q1($db, "SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id IN ($payIn)")['n'];
cek('cleanup manifest: sisa fixture 0', $sisa === 0 && strpos((string)$purge, 'PURGE-OK') !== false, "sisa=$sisa");
} catch (Throwable $e) {
    $fail++; echo "FAIL exception " . get_class($e) . ': ' . $e->getMessage() . "\n";
    echo "CLEANUP-IDS pel=" . implode(',', $pelIds) . " pay=" . implode(',', $payIds) . " log=" . implode(',', $logIds) . "\n";
}
$effect1 = (int)q1($db, "SELECT COUNT(*) n FROM qris_effect_outbox")['n'];
$alert1 = (int)q1($db, "SELECT COUNT(*) n FROM qris_alert_outbox")['n'];
echo "OUTBOX effect $effect0->$effect1 alert $alert0->$alert1 (tidak di-flush)\n";
cek('akhir 918/919/920 utuh', snap918($db) === $snap0);
echo "HASIL MAIN DEV2: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
