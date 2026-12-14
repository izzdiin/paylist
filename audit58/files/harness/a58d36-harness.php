<?php
// Audit58 B harness — merchant identity + fence, staging saja.
// Fixture namespace A58B, dibersihkan; registry identity append-only
// (baris fixture registry tertinggal, tercatat). 918/919/920 dilestarikan.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php'; $db = $conn;
$isWg = false;
$r = $db->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment' AND COLUMN_NAME='nama_mitra'");
$isWg = (int)$r->fetch_assoc()['n'] > 0;
$P = $isWg ? 'paylist' : 'qris';
$INV = $isWg ? 'payment' : 'proforma';
$NAMECOL = $isWg ? 'nama_mitra' : 'router';
$LOG = $isWg ? 'paylist_log' : 'qris_notif_log';
if ($isWg) { require_once '/var/www/html/paylist/paylist_match.php'; require_once '/var/www/html/paylist/paylist_apply.php'; }
else { require_once '/var/www/html/bayarQR/qris_match.php'; require_once '/var/www/html/bayarQR/qris_apply.php'; }
$mode = $argv[1] ?? 'main';
$T0 = gmmktime(3, 0, 0, 12, 15, 2026);
$envName = $isWg ? 'PAYLIST_D36_NOW_UTC' : 'QRIS_D36_NOW_UTC';
if (strpos($mode, 'worker-') === 0) {
    putenv($envName . '=' . $T0);
    usleep(random_int(0, 30000));
    $fn = function($n) use ($P) { return $P . '_d36_' . $n; };
    if ($mode === 'worker-resolve') {
        echo json_encode(['id' => $fn('resolve_merchant_id')($db, (string)$argv[2], 'a58b-conc')]) . "\n";
    } elseif ($mode === 'worker-config') {
        $c = $fn('set_retention')($db, (string)$argv[2], (int)$argv[3], 'a58b');
        echo json_encode(['ok' => !empty($c['ok']), 'mid' => $c['merchant_id'] ?? null]) . "\n";
    } elseif ($mode === 'worker-retire') {
        $db->begin_transaction();
        try { $done = $fn('retire_one')($db, (int)$argv[2], $T0); $db->commit(); }
        catch (Throwable $e) { $db->rollback(); $done = false; }
        echo json_encode(['retired' => $done]) . "\n";
    } elseif ($mode === 'worker-allocate') {
        if ($isWg) { $kode = warganet_alokasi_kode_unik($db, (int)$argv[2], (int)$argv[3]); echo json_encode(['kode' => $kode]) . "\n"; }
        else { $res = qris_alokasi_kode_unik($db, (int)$argv[2]); echo json_encode(['kode' => $res['kode'] ?? null]) . "\n"; }
    }
    exit(0);
}
putenv($envName . '=' . $T0);
$RUN = 'A58B' . date('His') . random_int(100, 999);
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
function trySql($db, $sql) {
    try { $ok = $db->query($sql); return [$ok !== false, $ok === false ? $db->error : '']; }
    catch (Throwable $e) { return [false, $e->getMessage()]; }
}
$F = function($n) use ($P) { return $P . '_d36_' . $n; };
$snap918 = function() use ($db, $LOG) {
    $r = $db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM $LOG WHERE id IN (918,919,920) ORDER BY id");
    $o = []; while ($x = $r->fetch_assoc()) $o[] = $x; return json_encode($o);
};
$snap0 = $snap918();
$effectTbl = $isWg ? 'paylist_effect_outbox' : 'qris_effect_outbox';
$alertTbl = $isWg ? 'paylist_alert_outbox' : 'qris_alert_outbox';
$effect0 = (int)q1($db, "SELECT COUNT(*) n FROM $effectTbl")['n'];
$alert0 = (int)q1($db, "SELECT COUNT(*) n FROM $alertTbl")['n'];
$reg0 = (int)q1($db, "SELECT COUNT(*) n FROM paylist_merchant_registry")['n'];
$pelIds = []; $payIds = []; $logIds = []; $configMids = []; $seq = 0;
$utc = function($ts) { return gmdate('Y-m-d H:i:s', $ts); };
function buatPel($db, $RUN, $isWg, &$seq, &$pelIds) {
    $seq++; $id = ($isWg ? 957200000 : 999999600) + (crc32($RUN) % ($isWg ? 700000 : 250)) + $seq * 17;
    while ((int)q1($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=?", 'i', $id)['n'] > 0) $id++;
    $nama = $RUN . ' Pel ' . $seq;
    if ($isWg) {
        $st = $db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES (?,?, 'New Family 7Mbps', ?, '', '2026-01-01', 'x', 'UNPAID', '', 0, 0)");
        $email = strtolower($RUN) . $seq . '@example.invalid'; $st->bind_param('iss', $id, $nama, $email);
    } else {
        $st = $db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES (?,?, 'A58-Profile', '', '', ?, 100000, CURDATE(), 'x', 0, 'UNPAID', 0, 'A58-NONE', '0', NULL)");
        $user = 'a58-' . $id; $st->bind_param('iss', $id, $nama, $user);
    }
    $st->execute(); $st->close(); $pelIds[] = $id; return [$id, $nama];
}
function buatPay($db, $RUN, $isWg, $pelId, $nama, $status, $base, $kode, $expiredAt, $merchant, &$seq, &$payIds) {
    $seq++;
    if ($isWg) {
        $idtrx = $RUN . '-TRX-' . $seq;
        $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,expired_at,nama_mitra,waktu) VALUES (?,?,?,?, 'New Family 7Mbps', ?,?,?,?, '2026-12-01 00:00:00')");
        $st->bind_param('ssssiiss', $nama, $idtrx, $status, $pelId, $base, $kode, $expiredAt, $merchant);
        $st->execute(); $id = (int)$st->insert_id; $st->close();
    } else {
        $idtrx = 'PRO-' . $RUN . '-' . $seq;
        $router = $merchant ?? 'A58-NONE';
        $st = $db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik,expired_at) VALUES (?,?,?,?, 'A58-Profile', ?, '2026-12-01', ?,?,?,?)");
        $st->bind_param('ssisiisis', $idtrx, $router, $pelId, $nama, $base, $base, $status, $kode, $expiredAt);
        $st->execute(); $id = (int)$st->insert_id; $st->close();
        $inv = 'INV-' . $RUN . '-' . $seq;
        $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES (?,?,'A58-REF',?,?, 'A58-Profile', ?, '2026-12-01 00:00:00', 'Midtrans')");
        $st->bind_param('sssii', $nama, $inv, $status, $pelId, $base);
        $st->execute(); $st->close();
    }
    if ($kode === null) $db->query("UPDATE " . ($isWg ? 'payment' : 'proforma') . " SET kode_unik=NULL WHERE id=$id");
    $payIds[] = $id; return $id;
}
function spawnWorkers($cmds) {
    $parts = [];
    foreach ($cmds as $i => $c) $parts[] = '(' . $c . ' > /tmp/a58bw-' . getmypid() . '-' . $i . '.log 2>&1) &';
    shell_exec(implode(' ', $parts) . ' wait');
    $out = [];
    foreach ($cmds as $i => $c) { $out[] = trim((string)@file_get_contents('/tmp/a58bw-' . getmypid() . '-' . $i . '.log')); @unlink('/tmp/a58bw-' . getmypid() . '-' . $i . '.log'); }
    return $out;
}
$self = __FILE__;
$fenceRaised = false;
try {
echo "RUN $RUN billing=" . ($isWg ? 'warganet' : 'deV2') . " effect=$effect0 alert=$alert0 registry=$reg0\n";
cek('awal 918/919/920 logged/null', strpos($snap0, '"logged"') !== false && strpos($snap0, '"applied_at":null') !== false);

// --- Sentinel / literal default / case / truncasi ---
$sentinelDays0 = $F('retention_days')($db, '__default__');
$idEmpty = $F('resolve_merchant_id')($db, '', 'a58b');
$idNull = $F('resolve_merchant_id')($db, null, 'a58b');
$idDefaultLit = $F('resolve_merchant_id')($db, 'default', 'a58b');
$configMids[] = $idDefaultLit;
cek('sentinel eksplisit terbedakan dari literal default',
    $idEmpty === '__default__' && $idNull === '__default__' && preg_match('/^mid_[0-9a-f]{32}$/', (string)$idDefaultLit) === 1,
    "empty=$idEmpty literal=$idDefaultLit");
$c = $F('set_retention')($db, 'default', 9, 'a58b');
cek('config literal default tidak mengubah sentinel',
    !empty($c['ok']) && $F('retention_days')($db, '__default__') === $sentinelDays0 && $F('retention_days')($db, $idDefaultLit) === 9);
cek('set_retention kosong ditolak, >512 ditolak',
    empty($F('set_retention')($db, '', 7, 'a58b')['ok']) && empty($F('set_retention')($db, str_repeat('y', 513), 7, 'a58b')['ok']));
$mCase = $RUN . '-CaseKey'; $mCaseLow = strtolower($mCase);
$idCase = $F('resolve_merchant_id')($db, $mCase, 'a58b');
$idCaseLow = $F('resolve_merchant_id')($db, $mCaseLow, 'a58b');
$configMids[] = $idCase; $configMids[] = $idCaseLow;
$F('set_retention')($db, $mCase, 7, 'a58b');
cek('case-variant merchant berbeda, konfigurasi tidak berbagi',
    $idCase !== $idCaseLow && $F('retention_days')($db, $idCase) === 7 && $F('retention_days')($db, $idCaseLow) !== 7,
    "case=$idCase lower=$idCaseLow");
$pad = str_repeat('x', 210);
$mLong1 = $RUN . '-' . $pad . '-AAAA'; $mLong2 = $RUN . '-' . $pad . '-BBBB';
$idL1 = $F('resolve_merchant_id')($db, $mLong1, 'a58b');
$idL2 = $F('resolve_merchant_id')($db, $mLong2, 'a58b');
$configMids[] = $idL1; $configMids[] = $idL2;
$F('set_retention')($db, $mLong1, 7, 'a58b');
cek('nama >191 tidak tabrakan truncasi',
    $idL1 !== $idL2 && $F('retention_days')($db, $idL1) === 7 && $F('retention_days')($db, $idL2) !== 7);
cek('resolve nama sama stabil (id sama)', $F('resolve_merchant_id')($db, $mCase, 'a58b') === $idCase);

// --- Rename invoice sesudah snapshot ---
$mShort = $RUN . '-SHORT'; $mLong = $RUN . '-LONG';
$idShort = $F('resolve_merchant_id')($db, $mShort, 'a58b');
$idLong = $F('resolve_merchant_id')($db, $mLong, 'a58b');
$configMids[] = $idShort; $configMids[] = $idLong;
$F('set_retention')($db, $mShort, 7, 'a58b');
$F('set_retention')($db, $mLong, 90, 'a58b');
[$pelA, $namaA] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$payA = buatPay($db, $RUN, $isWg, $pelA, $namaA, 'EXPIRED', 631000, 81, $utc($T0 - 10 * 86400), $mShort, $seq, $payIds);
$snapA = $F('snapshot_merchant')($db, $payA, 'a58b-test');
$rowA = q1($db, "SELECT id,status,kode_unik,expired_at,code_retired_at,$NAMECOL,merchant_id_snapshot FROM $INV WHERE id=?", 'i', $payA);
$eligA = $F('row_eligible')($db, $rowA, $T0);
$db->query("UPDATE $INV SET $NAMECOL='' WHERE id=$payA");
$rowA2 = q1($db, "SELECT id,status,kode_unik,expired_at,code_retired_at,$NAMECOL FROM $INV WHERE id=?", 'i', $payA);
$eligA2 = $F('row_eligible')($db, $rowA2, $T0);
$db->query("UPDATE $INV SET $NAMECOL='" . $db->real_escape_string($mLong) . "' WHERE id=$payA");
$eligA3 = $F('row_eligible')($db, $rowA2, $T0);
cek('rename invoice tidak menghidupkan eligibilitas (snapshot ret7)',
    $snapA === $idShort && $eligA === false && $eligA2 === false && $eligA3 === false,
    "snap=$snapA elig=" . var_export([$eligA, $eligA2, $eligA3], true));
[$pelB, $namaB] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$payB = buatPay($db, $RUN, $isWg, $pelB, $namaB, 'EXPIRED', 632000, 82, $utc($T0 - 10 * 86400), $mLong, $seq, $payIds);
$F('snapshot_merchant')($db, $payB, 'a58b-test');
$rowB = q1($db, "SELECT id,status,kode_unik,expired_at,code_retired_at,$NAMECOL FROM $INV WHERE id=?", 'i', $payB);
$eligB = $F('row_eligible')($db, $rowB, $T0);
$db->query("UPDATE $INV SET $NAMECOL='" . $db->real_escape_string($mShort) . "' WHERE id=$payB");
$eligB2 = $F('row_eligible')($db, $rowB, $T0);
$db->begin_transaction(); $retB = $F('retire_one')($db, $payB, $T0); $db->commit();
cek('rename invoice tidak memensiunkan prematur (snapshot ret90)',
    $eligB === true && $eligB2 === true && $retB === false);
// Snapshot immutable trigger
[$okUpd, $errUpd] = trySql($db, "UPDATE $INV SET merchant_id_snapshot='$idLong' WHERE id=$payA");
$snapAfter = q1($db, "SELECT merchant_id_snapshot s FROM $INV WHERE id=?", 'i', $payA)['s'];
cek('snapshot immutable ditolak DB', !$okUpd && strpos($errUpd, 'MERCHANT-SNAPSHOT-IMMUTABLE') !== false && $snapAfter === $idShort, substr($errUpd, 0, 80));
// Registry rename mempertahankan ID + config
$renamed = $F('rename_merchant')($db, $idShort, $RUN . '-SHORT-RENAMED');
cek('rename merchant di registry mempertahankan ID+retensi',
    $renamed && $F('retention_days')($db, $idShort) === 7 && $F('resolve_merchant_id')($db, $mShort, 'a58b') === $idShort);
// Tanpa snapshot fail-closed lalu snapshot operator
[$pelC, $namaC] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$payC = buatPay($db, $RUN, $isWg, $pelC, $namaC, 'EXPIRED', 633000, 83, $utc($T0 - 10 * 86400), $mLong, $seq, $payIds);
$rowC = q1($db, "SELECT id,status,kode_unik,expired_at,code_retired_at,$NAMECOL FROM $INV WHERE id=?", 'i', $payC);
$db->begin_transaction(); $retC = $F('retire_one')($db, $payC, $T0 + 365 * 86400); $db->commit();
cek('tanpa snapshot: tidak eligible, held, tidak di-retire',
    $F('row_eligible')($db, $rowC, $T0) === false && $F('row_held')($db, $rowC, $T0) === true && $retC === false);
$F('snapshot_merchant')($db, $payC, 'operator-a58');
cek('sesudah snapshot operator eligible per retensi merchant',
    $F('row_eligible')($db, $rowC, $T0) === true);
// mark_expired mensnapshot
[$pelD, $namaD] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$payD = buatPay($db, $RUN, $isWg, $pelD, $namaD, 'UNPAID', 634000, 84, null, $mShort, $seq, $payIds);
$marked = $F('mark_expired')($db, $payD);
$db->query("UPDATE $INV SET expired_at='" . $utc($T0 - 10 * 86400) . "', $NAMECOL='' WHERE id=$payD");
$rowD = q1($db, "SELECT id,status,kode_unik,expired_at,code_retired_at,$NAMECOL,merchant_id_snapshot,merchant_snapshot_source FROM $INV WHERE id=?", 'i', $payD);
cek('mark_expired mensnapshot; rename sesudahnya tidak menghidupkan',
    $marked && $rowD['merchant_id_snapshot'] === $idShort && $rowD['merchant_snapshot_source'] === 'expired-transition'
    && $F('row_eligible')($db, $rowD, $T0) === false);

// --- Concurrency ---
$mConc = $RUN . '-CONC';
$outs = spawnWorkers(array_fill(0, 4, "php $self worker-resolve " . escapeshellarg($mConc)));
$ids = array_map(function($o) { $j = json_decode($o, true); return $j['id'] ?? null; }, $outs);
$nReg = (int)q1($db, "SELECT COUNT(*) n FROM paylist_merchant_registry WHERE name_hash=?", 's', $F('merchant_name_hash')($mConc))['n'];
$configMids[] = $ids[0];
cek('resolve konkuren nama sama: satu ID, satu baris registry',
    count(array_unique($ids)) === 1 && preg_match('/^mid_/', (string)$ids[0]) === 1 && $nReg === 1, json_encode($ids));
// config vs retire: ret90 -> config 7 lomba retire umur 10 hari
[$pelE, $namaE] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$mRace = $RUN . '-RACE';
$idRace = $F('resolve_merchant_id')($db, $mRace, 'a58b'); $configMids[] = $idRace;
$F('set_retention')($db, $mRace, 90, 'a58b');
$payE = buatPay($db, $RUN, $isWg, $pelE, $namaE, 'EXPIRED', 635000, 85, $utc($T0 - 10 * 86400), $mRace, $seq, $payIds);
$F('snapshot_merchant')($db, $payE, 'a58b-test');
$outs = spawnWorkers([
    "php $self worker-config " . escapeshellarg($mRace) . " 7",
    "php $self worker-retire $payE",
]);
$rowE = q1($db, "SELECT status,code_retired_at FROM $INV WHERE id=?", 'i', $payE);
$tombE = (int)q1($db, "SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=?", 'i', $payE)['n'];
$coherent = ($rowE['code_retired_at'] !== null && $tombE === 1) || ($rowE['code_retired_at'] === null && $tombE === 0);
cek('config vs retire konkuren: tepat satu keadaan koheren, tombstone <=1',
    $coherent && $F('retention_days')($db, $idRace) === 7, json_encode($outs) . " tomb=$tombE");
// config vs allocate
[$pelF, $namaF] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$mAlloc = $RUN . '-ALLOC';
$idAlloc = $F('resolve_merchant_id')($db, $mAlloc, 'a58b'); $configMids[] = $idAlloc;
$F('set_retention')($db, $mAlloc, 90, 'a58b');
if ($isWg) {
    $payF = buatPay($db, $RUN, $isWg, $pelF, $namaF, 'UNPAID', 636000, null, null, $mAlloc, $seq, $payIds);
    $outs = spawnWorkers([
        "php $self worker-config " . escapeshellarg($mAlloc) . " 7",
        "php $self worker-allocate $payF 636000",
    ]);
    $rowF = q1($db, "SELECT kode_unik,merchant_id_snapshot FROM payment WHERE id=?", 'i', $payF);
    // Deny-list basi: alokasi lahir fail-closed (NOT RUN alloc-lahir),
    // config tetap terpasang dan tidak ada kode/snapshot parsial.
    echo "NOT RUN config-vs-allocate-lahir warganet: deny-list basi, hasil allocate=" . json_encode($outs) . "\n";
    cek('config vs allocate (deny basi): fail-closed tanpa kode parsial',
        $rowF['kode_unik'] === null && $F('retention_days')($db, $idAlloc) === 7);
} else {
    $payF = buatPay($db, $RUN, $isWg, $pelF, $namaF, 'UNPAID', 636000, 86, null, $mAlloc, $seq, $payIds);
    $outs = spawnWorkers([
        "php $self worker-config " . escapeshellarg($mAlloc) . " 7",
        "php $self worker-allocate $payF",
    ]);
    $rowF = q1($db, "SELECT kode_unik,merchant_id_snapshot FROM proforma WHERE id=?", 'i', $payF);
    cek('config vs allocate kode tersimpan: kode sama, snapshot merchant, config terpasang',
        (int)$rowF['kode_unik'] === 86 && $rowF['merchant_id_snapshot'] === $idAlloc && $F('retention_days')($db, $idAlloc) === 7,
        json_encode($outs));
    echo "NOT RUN config-vs-allocate-lahir deV2: deny-list basi (jalur kode tersimpan yang teruji)\n";
}

// --- Fence: naikkan min=2 sesaat, writer lama ditolak, pulihkan ---
[$pelG, $namaG] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$payG = buatPay($db, $RUN, $isWg, $pelG, $namaG, 'UNPAID', 637000, 87, null, $mLong, $seq, $payIds);
$F('snapshot_merchant')($db, $payG, 'a58b-test');
// fixture log + generation untuk uji fence
if ($isWg) {
    $st = $db->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,received_at) VALUES ('a58-harness','x',637000,?,?, '2026-12-15 08:00:00',?,'logged','2026-12-15 08:00:00')");
    $t = $RUN . ' fence'; $x = $RUN . ' fence text'; $dk = $RUN . '-fence';
    $st->bind_param('sss', $t, $x, $dk); $st->execute(); $logG = (int)$st->insert_id; $st->close();
    $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($payG,87,641000,'observed','2026-12-01 00:00:00')");
} else {
    $st = $db->prepare("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json,received_at) VALUES ('a58-harness','x',637000,?,?, '2026-12-15 08:00:00',?,'logged','{}','2026-12-15 08:00:00')");
    $t = $RUN . ' fence'; $x = $RUN . ' fence text'; $dk = $RUN . '-fence';
    $st->bind_param('sss', $t, $x, $dk); $st->execute(); $logG = (int)$st->insert_id; $st->close();
    $db->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($payG,87,641000,'observed','2026-12-01 00:00:00')");
}
$logIds[] = $logG;
$genTbl = $isWg ? 'paylist_allocation_generations' : 'qris_allocation_generations';
$genCol = $isWg ? 'payment_id' : 'proforma_id';
$claimTbl = $P . '_event_claims'; $spentTbl = $P . '_spent_claims'; $cbTbl = $P . '_callback_allocations';
$db->query("SET @paylist_writer_version = 2");
$db->query("UPDATE paylist_writer_fence SET min_writer_version=2, fence_epoch=fence_epoch+1, updated_at_utc=UTC_TIMESTAMP(), updated_by='audit58-test' WHERE id=1");
$fenceRaised = true;
$db->query("SET @paylist_writer_version = NULL"); // sesi writer lama
$pemIns = function($tag) use ($isWg, $RUN, $pelG) {
    return $isWg
      ? "INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('$RUN-$tag',$pelG,'a58','x',1000,CURDATE(),'a58')"
      : "INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('$RUN-$tag',$pelG,'a58','x',1000,CURDATE(),'a58','a58')";
};
$oldTests = [
    'INSERT pemasukan' => $pemIns('FENCE'),
    'UPDATE invoice ->PAID' => "UPDATE $INV SET status='PAID' WHERE id=$payG",
    'UPDATE invoice kode_unik' => "UPDATE $INV SET kode_unik=88 WHERE id=$payG",
    'UPDATE invoice tagihan' => "UPDATE $INV SET tagihan=1 WHERE id=$payG",
    "UPDATE invoice $NAMECOL" => "UPDATE $INV SET $NAMECOL='lain' WHERE id=$payG",
    'DELETE invoice' => "DELETE FROM $INV WHERE id=$payG",
    'INSERT event claim' => "INSERT INTO $claimTbl (account,event_key,amount) VALUES ('a58','" . str_repeat('a', 64) . "',1000)",
    'INSERT spent claim' => $isWg
        ? "INSERT INTO $spentTbl (account,amount,identity_key) VALUES ('a58',1000,'$RUN')"
        : "INSERT INTO $spentTbl (account,claim_key,amount) VALUES ('a58','" . str_repeat('b', 64) . "',1000)",
    'INSERT callback allocation' => "INSERT INTO $cbTbl (account,provider,provider_ref) VALUES ('a58','x','$RUN')",
    'INSERT allocation generation' => "INSERT INTO $genTbl ($genCol,kode_unik,expected_nominal,kind,allocated_at) VALUES ($payG,87,641000,'alloc',NOW())",
    'UPDATE allocation generation' => "UPDATE $genTbl SET kode_unik=99 WHERE $genCol=$payG",
    'DELETE allocation generation' => "DELETE FROM $genTbl WHERE $genCol=$payG",
    'INSERT tombstone' => "INSERT INTO paylist_code_tombstone (invoice_id,merchant_key,kode_unik,expected_nominal) VALUES ($payG,'x',87,641000)",
    'UPDATE log matched' => "UPDATE $LOG SET match_status='matched' WHERE id=$logG",
    'DELETE log' => "DELETE FROM $LOG WHERE id=$logG",
    'INSERT log matched' => $isWg
        ? "INSERT INTO paylist_log (device,amount,match_status,dedupe_key) VALUES ('a58',1000,'matched','$RUN-m')"
        : "INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,dedupe_key,match_status,payload_json) VALUES ('a58','x',1000,'t','x','$RUN-m','matched','{}')",
    'INSERT retention config' => "INSERT INTO paylist_retention_config (merchant_id,merchant_key,retention_days) VALUES ('mid_" . str_repeat('0', 32) . "','x',7)",
    'UPDATE retention config' => "UPDATE paylist_retention_config SET retention_days=1 WHERE merchant_id='$idShort'",
    'INSERT merchant registry' => "INSERT INTO paylist_merchant_registry (merchant_id,name_hash) VALUES ('mid_" . str_repeat('1', 32) . "','" . str_repeat('c', 64) . "')",
    'UPDATE pelanggan masa_aktif' => "UPDATE pelanggan SET masa_aktif=999 WHERE id_pelanggan=$pelG",
    'DELETE pelanggan' => "DELETE FROM pelanggan WHERE id_pelanggan=$pelG",
    'menurunkan fence' => "UPDATE paylist_writer_fence SET min_writer_version=1 WHERE id=1",
];
foreach ($oldTests as $label => $sql) {
    [$ok, $err] = trySql($db, $sql);
    cek("fence writer lama ditolak: $label", !$ok && strpos($err, 'FENCED-ROLLBACK') !== false, substr($err, 0, 70));
}
$rowG = q1($db, "SELECT status,kode_unik,tagihan FROM $INV WHERE id=?", 'i', $payG);
cek('state invoice utuh sesudah writer lama ditolak',
    $rowG['status'] === 'UNPAID' && (int)$rowG['kode_unik'] === 87 && (int)$rowG['tagihan'] === 637000);
// Writer generasi 2 lolos
$db->query("SET @paylist_writer_version = 2");
[$okGen2, $errGen2] = trySql($db, $pemIns('GEN2'));
$gen2Id = $okGen2 ? (int)$db->insert_id : 0;
cek('fence writer generasi 2 lolos INSERT pemasukan', $okGen2, substr($errGen2, 0, 70));
if ($gen2Id) $db->query("DELETE FROM pemasukan WHERE id_pembayaran=$gen2Id");
// Session version BUKAN security boundary: sesi mana pun bisa menyetelnya
$db->query("SET @paylist_writer_version = NULL");
[$okOld] = trySql($db, $pemIns('OLD2'));
$db->query("SET @paylist_writer_version = 2");
[$okSpoof, $errSpoof] = trySql($db, $pemIns('SPOOF'));
$spoofId = $okSpoof ? (int)$db->insert_id : 0;
cek('session version bukan security boundary (terbukti bisa disetel sesi mana pun)',
    !$okOld && $okSpoof, 'batas nyata = privilege DB terpisah, NOT RUN');
if ($spoofId) $db->query("DELETE FROM pemasukan WHERE id_pembayaran=$spoofId");
// Pulihkan fence min=1 (aktivasi steady-state NOT RUN)
$db->query("SET @paylist_writer_version = 2");
$db->query("UPDATE paylist_writer_fence SET min_writer_version=1, updated_at_utc=UTC_TIMESTAMP(), updated_by='audit58-test-restore' WHERE id=1");
$fenceRaised = false;
$f = q1($db, "SELECT min_writer_version,fence_epoch FROM paylist_writer_fence WHERE id=1");
cek('fence dipulihkan min=1 (aktivasi min=2 NOT RUN)', (int)$f['min_writer_version'] === 1, "epoch={$f['fence_epoch']}");
echo "NOT RUN aktivasi fence steady-state min=2: inventaris writer belum gen-2 semua\n";
} catch (Throwable $e) {
    echo "HARNESS EXCEPTION " . get_class($e) . ": " . substr($e->getMessage(), 0, 200) . "\n";
    $fail++;
} finally {
    if ($fenceRaised) {
        try { $db->query("SET @paylist_writer_version = 2"); $db->query("UPDATE paylist_writer_fence SET min_writer_version=1, updated_by='audit58-test-restore-finally' WHERE id=1"); } catch (Throwable $ignored) {}
    }
    // Cleanup fixture sendiri (manifest namespace RUN; registry append-only tertinggal)
    $db->query("SET @paylist_writer_version = 2");
    try {
        foreach ($payIds as $id) {
            $db->query("DELETE FROM " . ($isWg ? 'paylist_allocation_generations WHERE payment_id' : 'qris_allocation_generations WHERE proforma_id') . "=$id");
            $db->query("DELETE FROM paylist_code_tombstone WHERE invoice_id=$id");
            $db->query("DELETE FROM paylist_legacy_tombstone_total WHERE note LIKE '% " . $id . "'");
            $db->query("DELETE FROM $INV WHERE id=$id");
        }
        if (!$isWg) $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-$RUN-%'");
        foreach ($logIds as $id) $db->query("DELETE FROM $LOG WHERE id=$id");
        foreach (array_unique(array_filter($configMids)) as $mid) {
            if ($mid !== '__default__') $db->query("DELETE FROM paylist_retention_config WHERE merchant_id='" . $db->real_escape_string($mid) . "'");
        }
        foreach ($pelIds as $id) $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
        $db->query("DELETE FROM pemasukan WHERE idtrx LIKE '$RUN-%'");
    } catch (Throwable $e) { echo "CLEANUP ERR " . substr($e->getMessage(), 0, 160) . "\n"; }
}
$snap1 = $snap918();
$effect1 = (int)q1($db, "SELECT COUNT(*) n FROM $effectTbl")['n'];
$alert1 = (int)q1($db, "SELECT COUNT(*) n FROM $alertTbl")['n'];
$reg1 = (int)q1($db, "SELECT COUNT(*) n FROM paylist_merchant_registry")['n'];
cek('918/919/920 identik awal-akhir', $snap0 === $snap1);
echo "antrean effect $effect0->$effect1 alert $alert0->$alert1 (pekerja ini tidak flush; pergerakan = pekerja paralel bila ada)\n";
echo "registry $reg0->$reg1 (fixture identity append-only tertinggal " . ($reg1 - $reg0) . ")\n";
echo "HASIL " . ($isWg ? 'warganet' : 'deV2') . " $pass PASS / $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
