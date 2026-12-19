<?php
// Audit59 B harness D36 merchant ID otoritatif + config/deadline +
// deny segar nyata + config-vs-alloc. Staging saja, fixture RUN,
// registry/alias fixture tertinggal append-only (tercatat), 918 utuh.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php'; $db = $conn;
$db->query("SET @paylist_writer_version = 2");
$r = $db->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment' AND COLUMN_NAME='nama_mitra'");
$isWg = (int)$r->fetch_assoc()['n'] > 0;
$P = $isWg ? 'paylist' : 'qris';
$INV = $isWg ? 'payment' : 'proforma';
$LOG = $isWg ? 'paylist_log' : 'qris_notif_log';
if ($isWg) { require_once '/var/www/html/paylist/paylist_match.php'; require_once '/var/www/html/paylist/paylist_apply.php'; }
else { require_once '/var/www/html/bayarQR/qris_match.php'; require_once '/var/www/html/bayarQR/qris_apply.php'; }
$F = function($n) use ($P) { return $P . '_d36_' . $n; };
$mode = $argv[1] ?? 'main';
if (strpos($mode, 'worker-') === 0) {
    usleep(random_int(0, 40000));
    if ($mode === 'worker-resolve') {
        echo json_encode(['id' => $F('resolve_merchant_id')($db, (string)$argv[2], 'a59-conc')]) . "\n";
    } elseif ($mode === 'worker-rename') {
        echo json_encode(['ok' => $F('rename_merchant')($db, (string)$argv[2], (string)$argv[3])]) . "\n";
    } elseif ($mode === 'worker-config') {
        $c = $F('set_retention')($db, (string)$argv[2], (int)$argv[3], 'a59');
        echo json_encode(['ok' => !empty($c['ok']), 'version' => $c['config_version'] ?? null]) . "\n";
    } elseif ($mode === 'worker-allocate') {
        if ($isWg) { $kode = warganet_alokasi_kode_unik($db, (int)$argv[2], (int)$argv[3]); echo json_encode(['kode' => $kode]) . "\n"; }
        else { $res = qris_alokasi_kode_unik($db, (int)$argv[2]); echo json_encode(['kode' => $res['kode'] ?? null, 'err' => $res['error'] ?? null]) . "\n"; }
    }
    exit(0);
}
$RUN = 'A59B' . date('His') . random_int(100, 999);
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
$pelIds = []; $payIds = []; $configMids = []; $seq = 0;
function buatPel($db, $RUN, $isWg, &$seq, &$pelIds) {
    $seq++; $id = ($isWg ? 958200000 : 999999300) + (crc32($RUN) % ($isWg ? 700000 : 200)) + $seq * 17;
    while ((int)q1($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=?", 'i', $id)['n'] > 0) $id++;
    $nama = $RUN . ' Pel ' . $seq;
    if ($isWg) {
        $st = $db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES (?,?, 'New Family 7Mbps', ?, '', '2026-01-01', 'x', 'UNPAID', '', 0, 0)");
        $email = strtolower($RUN) . $seq . '@example.invalid'; $st->bind_param('iss', $id, $nama, $email);
    } else {
        $st = $db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES (?,?, 'A59-Profile', '', '', ?, 100000, CURDATE(), 'x', 0, 'UNPAID', 0, 'A59-NONE', '0', NULL)");
        $user = 'a59-' . $id; $st->bind_param('iss', $id, $nama, $user);
    }
    $st->execute(); $st->close(); $pelIds[] = $id; return [$id, $nama];
}
function buatPay($db, $RUN, $isWg, $pelId, $nama, $status, $base, $kode, $merchant, &$seq, &$payIds) {
    $seq++;
    if ($isWg) {
        $idtrx = $RUN . '-TRX-' . $seq;
        $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,nama_mitra,waktu) VALUES (?,?,?,?, 'New Family 7Mbps', ?,?,?, '2026-12-01 00:00:00')");
        $st->bind_param('ssssiis', $nama, $idtrx, $status, $pelId, $base, $kode, $merchant);
        $st->execute(); $id = (int)$st->insert_id; $st->close();
    } else {
        $idtrx = 'PRO-' . $RUN . '-' . $seq;
        $router = $merchant ?? 'A59-NONE';
        $st = $db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES (?,?,?,?, 'A59-Profile', ?, '2026-12-01', ?,?,?)");
        $st->bind_param('ssisiisi', $idtrx, $router, $pelId, $nama, $base, $base, $status, $kode);
        $st->execute(); $id = (int)$st->insert_id; $st->close();
        $inv = 'INV-' . $RUN . '-' . $seq;
        $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES (?,?,'A59-REF',?,?, 'A59-Profile', ?, '2026-12-01 00:00:00', 'Midtrans')");
        $st->bind_param('sssii', $nama, $inv, $status, $pelId, $base);
        $st->execute(); $st->close();
    }
    if ($kode === null) $db->query("UPDATE " . ($isWg ? 'payment' : 'proforma') . " SET kode_unik=NULL WHERE id=$id");
    $payIds[] = $id; return $id;
}
function spawnWorkers($cmds) {
    $parts = [];
    foreach ($cmds as $i => $c) $parts[] = '(' . $c . ' > /tmp/a59bw-' . getmypid() . '-' . $i . '.log 2>&1) &';
    shell_exec(implode(' ', $parts) . ' wait');
    $out = [];
    foreach ($cmds as $i => $c) { $out[] = trim((string)@file_get_contents('/tmp/a59bw-' . getmypid() . '-' . $i . '.log')); @unlink('/tmp/a59bw-' . getmypid() . '-' . $i . '.log'); }
    return $out;
}
$self = __FILE__;
try {
echo "RUN $RUN billing=" . ($isWg ? 'warganet' : 'deV2') . " effect=$effect0 alert=$alert0 registry=$reg0\n";
cek('awal 918/919/920 logged/null', strpos($snap0, '"logged"') !== false && strpos($snap0, '"applied_at":null') !== false);

// --- Create eksplisit, tanpa auto-create dari nama ---
$nameA = $RUN . '-MERCHANT-A'; $nameA2 = $RUN . '-MERCHANT-A2';
$idA = $F('create_merchant')($db, $nameA, 'a59-harness');
cek('create merchant eksplisit opaque', is_string($idA) && preg_match('/^mid_[0-9a-f]{32}$/', $idA), (string)$idA);
cek('resolve nama aktif = ID sama', $F('resolve_merchant_id')($db, $nameA) === $idA);
cek('create nama aktif duplikat ditolak', $F('create_merchant')($db, $nameA, 'a59-harness') === null);
$regBefore = (int)q1($db, "SELECT COUNT(*) n FROM paylist_merchant_registry")['n'];
cek('resolve nama tak dikenal fail-closed', $F('resolve_merchant_id')($db, $RUN . '-TIDAK-ADA') === null);
cek('resolve tak dikenal tidak auto-create ID', (int)q1($db, "SELECT COUNT(*) n FROM paylist_merchant_registry")['n'] === $regBefore);
cek('set_retention nama tak dikenal ditolak', empty($F('set_retention')($db, $RUN . '-TIDAK-ADA', 7, 'a59')['ok']));

// --- Config version/effective ---
$c1 = $F('set_retention')($db, $idA, 7, 'a59'); $configMids[] = $idA;
$c2 = $F('set_retention')($db, $idA, 9, 'a59');
cek('config version naik monoton + effective', !empty($c1['ok']) && !empty($c2['ok']) && $c2['config_version'] === $c1['config_version'] + 1 && !empty($c2['effective_from_utc']),
    "v{$c1['config_version']}->v{$c2['config_version']} eff={$c2['effective_from_utc']}");

// --- Invoice sebelum rename (by-id), rename, invoice baru sesudah rename ---
[$pel1, $nama1] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$inv1 = buatPay($db, $RUN, $isWg, $pel1, $nama1, 'UNPAID', 610000, 611, $nameA, $seq, $payIds);
cek('snapshot by-id otoritatif', $F('snapshot_merchant_by_id')($db, $inv1, $idA, 'a59') === $idA);
cek('snapshot by-id tak terdaftar ditolak', $F('snapshot_merchant_by_id')($db, $inv1, 'mid_' . str_repeat('0', 32), 'a59') === null);
cek('rename merchant', $F('rename_merchant')($db, $idA, $nameA2) === true);
cek('resolve nama baru = ID sama', $F('resolve_merchant_id')($db, $nameA2) === $idA);
cek('resolve nama lama tertutup fail-closed', $F('resolve_merchant_id')($db, $nameA) === null);
$row1 = q1($db, "SELECT merchant_id_snapshot FROM $INV WHERE id=?", 'i', $inv1);
cek('snapshot invoice lama tetap ID sama sesudah rename', $row1['merchant_id_snapshot'] === $idA);
[$pel2, $nama2] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$inv2 = buatPay($db, $RUN, $isWg, $pel2, $nama2, 'UNPAID', 620000, 612, $nameA2, $seq, $payIds);
cek('tagihan baru sesudah rename snapshot nama baru = ID sama', $F('snapshot_merchant')($db, $inv2, 'a59') === $idA);

// --- Reuse nama lama oleh merchant lain ---
$idB = $F('create_merchant')($db, $nameA, 'a59-harness-reuse');
cek('reuse nama lama create eksplisit ID berbeda', is_string($idB) && $idB !== $idA, (string)$idB);
cek('resolve nama reuse ambigu historis fail-closed', $F('resolve_merchant_id')($db, $nameA) === null);
[$pel3, $nama3] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$inv3 = buatPay($db, $RUN, $isWg, $pel3, $nama3, 'UNPAID', 630000, 613, $nameA, $seq, $payIds);
cek('invoice reuse snapshot by-id = merchant baru', $F('snapshot_merchant_by_id')($db, $inv3, $idB, 'a59') === $idB);
[$pel4, $nama4] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$inv4 = buatPay($db, $RUN, $isWg, $pel4, $nama4, 'UNPAID', 640000, 614, $nameA, $seq, $payIds);
cek('invoice nama ambigu tanpa by-id fail-closed', $F('snapshot_merchant')($db, $inv4, 'a59') === null);
cek('invoice merchant lama by-id sesudah reuse tetap ID lama', $F('snapshot_merchant_by_id')($db, $inv4, $idA, 'a59') === $idA);

// --- Alias ---
$alias = $RUN . '-ALIAS-A';
cek('add alias', $F('add_alias')($db, $idA, $alias, 'a59') === true);
cek('resolve alias = ID sama', $F('resolve_merchant_id')($db, $alias) === $idA);
cek('alias merchant lain ditolak', $F('add_alias')($db, $idB, $alias, 'a59') === false);
$idC = $F('create_merchant')($db, $RUN . '-MERCHANT-C', 'a59-harness');
cek('rename ke alias merchant lain ditolak', $idC !== null && $F('rename_merchant')($db, $idC, $alias) === false);
cek('resolve alias tetap ID asal sesudah percobaan tabrakan', $F('resolve_merchant_id')($db, $alias) === $idA);

// --- Konkuren rename/resolve ---
$nameD = $RUN . '-MERCHANT-D'; $nameD2 = $RUN . '-MERCHANT-D2';
$idD = $F('create_merchant')($db, $nameD, 'a59-harness');
$cmds = ["php $self worker-rename " . escapeshellarg($idD) . ' ' . escapeshellarg($nameD2)];
for ($i = 0; $i < 3; $i++) $cmds[] = "php $self worker-resolve " . escapeshellarg($nameD);
$outs = spawnWorkers($cmds);
$renameOk = strpos($outs[0], '"ok":true') !== false;
$coherent = true; $seen = [];
foreach (array_slice($outs, 1) as $o) { $j = json_decode($o, true); if (!is_array($j) || !array_key_exists('id', $j)) { $coherent = false; $seen[] = 'parse-gagal'; continue; } $seen[] = $j['id']; if (!($j['id'] === $idD || $j['id'] === null)) $coherent = false; }
cek('konkuren rename/resolve koheren (ID sama atau fail-closed, tak ada ID baru)', $renameOk && $coherent, implode(',', array_map(function($x){return $x===null?'null':substr((string)$x,0,12);}, $seen)));
cek('sesudah konkuren resolve nama baru = ID sama, lama tertutup',
    $F('resolve_merchant_id')($db, $nameD2) === $idD && $F('resolve_merchant_id')($db, $nameD) === null);

// --- Deadline snapshot: config sesudah expiry tidak menggeser ---
$nameE = $RUN . '-MERCHANT-E'; $idE = $F('create_merchant')($db, $nameE, 'a59-harness'); $configMids[] = $idE;
$ce = $F('set_retention')($db, $idE, 7, 'a59');
[$pel5, $nama5] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$inv5 = buatPay($db, $RUN, $isWg, $pel5, $nama5, 'UNPAID', 650000, 615, $nameE, $seq, $payIds);
$F('snapshot_merchant_by_id')($db, $inv5, $idE, 'a59');
cek('mark_expired kanonis', $F('mark_expired')($db, $inv5) === true);
$row5 = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,merchant_id_snapshot,retention_days_snapshot,retention_config_version_snapshot,retention_deadline_utc FROM $INV WHERE id=?", 'i', $inv5);
$expTs = strtotime($row5['expired_at'] . ' UTC'); $dlTs = strtotime($row5['retention_deadline_utc'] . ' UTC');
cek('deadline snapshot = expired+7 versi config saat expiry',
    $row5['retention_days_snapshot'] == 7 && $row5['retention_config_version_snapshot'] == $ce['config_version'] && $dlTs === $expTs + 7 * 86400,
    "days={$row5['retention_days_snapshot']} v={$row5['retention_config_version_snapshot']}");
$ce2 = $F('set_retention')($db, $idE, 90, 'a59');
$row5b = array_merge($row5, ['id' => $inv5]);
cek('config 7->90 sesudah expiry tidak memanjangkan deadline (eligible +10d false)',
    !empty($ce2['ok']) && $F('row_eligible')($db, $row5b, $expTs + 10 * 86400) === false);
cek('held +10d false sesudah deadline snapshot', $F('row_held')($db, $row5b, $expTs + 10 * 86400) === false);
cek('eligible sebelum deadline true', $F('row_eligible')($db, $row5b, $expTs + 3 * 86400) === true);
// deadline immutable
$immut = false;
try { $db->query("UPDATE $INV SET retention_deadline_utc = DATE_ADD(retention_deadline_utc, INTERVAL 1 DAY) WHERE id = $inv5"); }
catch (Throwable $e) { $immut = strpos($e->getMessage(), 'RETENTION-DEADLINE-IMMUTABLE') !== false; }
cek('ubah deadline snapshot ditolak DB', $immut);
// retire memakai days snapshot
$db->begin_transaction();
try { $retired = $F('retire_one')($db, $inv5, $expTs + 10 * 86400); $db->commit(); }
catch (Throwable $e) { $db->rollback(); $retired = false; echo "retire err " . get_class($e) . "\n"; }
$tomb = q1($db, "SELECT retention_days,merchant_id FROM paylist_code_tombstone WHERE invoice_id=?", 'i', $inv5);
cek('retire sesudah deadline snapshot + tombstone days snapshot',
    $retired === true && $tomb && $tomb['retention_days'] == 7 && $tomb['merchant_id'] === $idE);

// arah sebaliknya: 90 saat expiry, config dipendekkan sesudahnya
$nameF = $RUN . '-MERCHANT-F'; $idF = $F('create_merchant')($db, $nameF, 'a59-harness'); $configMids[] = $idF;
$F('set_retention')($db, $idF, 90, 'a59');
[$pel6, $nama6] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$inv6 = buatPay($db, $RUN, $isWg, $pel6, $nama6, 'UNPAID', 660000, 616, $nameF, $seq, $payIds);
$F('snapshot_merchant_by_id')($db, $inv6, $idF, 'a59');
$F('mark_expired')($db, $inv6);
$row6 = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,merchant_id_snapshot,retention_days_snapshot,retention_deadline_utc FROM $INV WHERE id=?", 'i', $inv6);
$exp6 = strtotime($row6['expired_at'] . ' UTC');
$F('set_retention')($db, $idF, 7, 'a59');
cek('config 90->7 sesudah expiry tidak memendekkan deadline (eligible +10d true)',
    $F('row_eligible')($db, array_merge($row6, ['id' => $inv6]), $exp6 + 10 * 86400) === true);

// EXPIRED insert langsung tanpa snapshot/deadline fail-closed
[$pel7, $nama7] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$inv7 = buatPay($db, $RUN, $isWg, $pel7, $nama7, 'EXPIRED', 670000, 617, $nameF, $seq, $payIds);
$db->query("UPDATE $INV SET expired_at = UTC_TIMESTAMP() WHERE id = $inv7");
$row7 = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,merchant_id_snapshot,retention_deadline_utc FROM $INV WHERE id=?", 'i', $inv7);
cek('EXPIRED langsung tanpa snapshot/deadline fail-closed held',
    $F('row_eligible')($db, array_merge($row7, ['id' => $inv7])) === false && $F('row_held')($db, array_merge($row7, ['id' => $inv7])) === true);

// --- Deny-list segar nyata via sync resmi (isi sama, epoch+1) ---
$meta0 = q1($db, "SELECT version,generation,digest,total_count,source_epoch,TIMESTAMPDIFF(SECOND,synced_at,NOW()) age_s FROM paylist_legacy_deny_meta WHERE id=1");
$totals = []; $res = $db->query("SELECT total FROM paylist_legacy_deny_total ORDER BY total ASC");
while ($x = $res->fetch_assoc()) $totals[] = (int)$x['total'];
$syncFn = $isWg ? 'warganet_legacy_deny_sync' : 'qris_legacy_deny_sync';
$sync = $syncFn($db, $totals, 'audit59-fixture', 'audit59 deny segar isi sama ' . $RUN, (int)$meta0['generation'], (int)$meta0['source_epoch'] + 1);
$meta1 = q1($db, "SELECT version,generation,digest,total_count,source_epoch,TIMESTAMPDIFF(SECOND,synced_at,NOW()) age_s FROM paylist_legacy_deny_meta WHERE id=1");
cek('deny sync resmi segar (bukan bump synced_at manual)',
    !empty($sync['ok']) && $meta1['digest'] === $meta0['digest'] && (int)$meta1['generation'] === (int)$meta0['generation'] + 1 && (int)$meta1['age_s'] < 3600,
    "gen {$meta0['generation']}->{$meta1['generation']} epoch {$meta0['source_epoch']}->{$meta1['source_epoch']} age {$meta0['age_s']}->{$meta1['age_s']} digest-sama=" . ($meta1['digest'] === $meta0['digest'] ? 'ya' : 'tidak'));

// --- Config-vs-allocate-lahir konkuren dengan deny segar ---
$nameG = $RUN . '-MERCHANT-G'; $idG = $F('create_merchant')($db, $nameG, 'a59-harness'); $configMids[] = $idG;
$cg0 = $F('set_retention')($db, $idG, 30, 'a59');
[$pel8, $nama8] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$base8 = 680000 + (crc32($RUN) % 9000);
$inv8 = buatPay($db, $RUN, $isWg, $pel8, $nama8, 'UNPAID', $base8, null, $nameG, $seq, $payIds);
$F('snapshot_merchant_by_id')($db, $inv8, $idG, 'a59');
$allocCmd = "php $self worker-allocate $inv8 $base8";
$configCmd = "php $self worker-config " . escapeshellarg($idG) . " 45";
$outs = spawnWorkers([$allocCmd, $configCmd]);
$aj = json_decode($outs[0], true); $cj = json_decode($outs[1], true);
$row8 = q1($db, "SELECT kode_unik,merchant_id_snapshot,status FROM $INV WHERE id=?", 'i', $inv8);
$cfgG = $F('retention_config_for')($db, $idG);
cek('config-vs-allocate-lahir: kode lahir + snapshot utuh + config naik tepat 1 versi',
    !empty($aj['kode']) && (int)$row8['kode_unik'] === (int)$aj['kode'] && $row8['merchant_id_snapshot'] === $idG
    && !empty($cj['ok']) && $cfgG['days'] === 45 && $cfgG['version'] === $cg0['config_version'] + 1,
    "kode=" . ($aj['kode'] ?? 'null') . " cfg v{$cg0['config_version']}->v{$cfgG['version']} days={$cfgG['days']}");

cek('akhir 918/919/920 tidak berubah', $snap918() === $snap0);
} catch (Throwable $e) {
    $fail++; echo "FAIL exception " . get_class($e) . ": " . substr($e->getMessage(), 0, 240) . "\n";
} finally {
    // Cleanup fixture: invoice/pelanggan/config/tombstone fixture.
    // Registry+alias fixture tertinggal append-only (tercatat di bukti).
    try {
        $db->query("SET @paylist_writer_version = 2");
        foreach ($payIds as $pid) {
            $db->query("DELETE FROM paylist_code_tombstone WHERE invoice_id = " . (int)$pid);
            $db->query("DELETE FROM $INV WHERE id = " . (int)$pid);
            if (!$isWg) $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-$RUN-%'");
        }
        foreach ($pelIds as $pid) $db->query("DELETE FROM pelanggan WHERE id_pelanggan = " . (int)$pid);
        foreach (array_unique($configMids) as $mid) {
            $st = $db->prepare("DELETE FROM paylist_retention_config WHERE merchant_id = ?");
            $st->bind_param('s', $mid); $st->execute(); $st->close();
        }
        echo "cleanup fixture selesai pay=" . count($payIds) . " pel=" . count($pelIds) . "\n";
    } catch (Throwable $e) { echo "cleanup err " . get_class($e) . "\n"; }
}
$effect1 = (int)q1($db, "SELECT COUNT(*) n FROM $effectTbl")['n'];
$alert1 = (int)q1($db, "SELECT COUNT(*) n FROM $alertTbl")['n'];
$reg1 = (int)q1($db, "SELECT COUNT(*) n FROM paylist_merchant_registry")['n'];
echo "effect $effect0->$effect1 alert $alert0->$alert1 registry $reg0->$reg1\n";
echo "HASIL $pass PASS / $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
