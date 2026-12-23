<?php
// Harness Audit56 D36 staging warganet — fixture sintetis saja.
// Tanpa secret: fungsi matcher/apply/alokator dipanggil langsung.
// Clock D36 dibekukan lewat env PAYLIST_D36_NOW_UTC (harness saja).
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { fwrite(STDERR, "db unavailable\n"); exit(2); }
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/paylist_apply.php';

$mode = $argv[1] ?? 'main';
$T0 = gmmktime(3, 0, 0, 12, 14, 2026); // 2026-12-14 03:00:00 UTC
if (in_array($mode, ['worker-sweep','worker-apply','worker-dup','worker-alloc'], true)) {
    $now = (int)($argv[2] ?? $T0);
    putenv('PAYLIST_D36_NOW_UTC=' . $now);
    usleep(random_int(0, 40000));
    if ($mode === 'worker-sweep') {
        $r = paylist_d36_retire_sweep($db, $now);
        echo json_encode(['worker' => 'sweep'] + $r) . "\n";
    } elseif ($mode === 'worker-apply') {
        $r = paylist_apply_payment($db, (int)$argv[3]);
        echo json_encode(['worker' => 'apply', 'applied' => !empty($r['applied']), 'note' => $r['note'] ?? '']) . "\n";
    } elseif ($mode === 'worker-dup') {
        $r = paylist_duplicate_notification($db, (string)$argv[3], (int)$argv[4], 'payment');
        echo json_encode(['worker' => 'dup'] + $r) . "\n";
    } else {
        $r = warganet_alokasi_kode_unik($db, (int)$argv[3], (int)$argv[4]);
        echo json_encode(['worker' => 'alloc', 'kode' => $r]) . "\n";
    }
    exit(0);
}
if ($mode === 'check-state') {
    $payId = (int)$argv[2]; $nominal = (int)$argv[3];
    $st = $db->prepare("SELECT status,kode_unik,expired_at,code_retired_at FROM payment WHERE id=?");
    $st->bind_param('i', $payId); $st->execute(); $p = $st->get_result()->fetch_assoc(); $st->close();
    $st = $db->prepare("SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=? AND expected_nominal=?");
    $st->bind_param('ii', $payId, $nominal); $st->execute(); $t = (int)$st->get_result()->fetch_assoc()['n']; $st->close();
    $st = $db->prepare("SELECT COUNT(*) n FROM paylist_legacy_tombstone_total WHERE total=?");
    $st->bind_param('i', $nominal); $st->execute(); $lt = (int)$st->get_result()->fetch_assoc()['n']; $st->close();
    echo json_encode(['payment' => $p, 'tombstone' => $t, 'legacy_tombstone' => $lt]) . "\n";
    exit(0);
}
if ($mode === 'cleanup') {
    // cleanup <pelIds> <payIds> <logIds> <trxs> <nominals> <merchant>
    $in = function ($s) { $a = array_filter(array_map('intval', explode(',', (string)$s))); return $a ? implode(',', $a) : '0'; };
    $pel = $in($argv[2] ?? ''); $pay = $in($argv[3] ?? ''); $log = $in($argv[4] ?? '');
    $nom = $in($argv[6] ?? ''); $merchant = (string)($argv[7] ?? '');
    foreach (['paylist_effect_outbox','paylist_alert_outbox','paylist_mikrotik_provisioning','paylist_receipt_claims','paylist_legacy_quarantine_claims','paylist_manual_releases','paylist_evidence_bindings','paylist_evidence_watch'] as $t)
        $db->query("DELETE FROM $t WHERE log_id IN ($log)");
    $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN ($log) OR payment_id IN ($pay)");
    $trxs = array_filter(explode(',', (string)($argv[5] ?? '')));
    if ($trxs) {
        $ph = implode(',', array_fill(0, count($trxs), '?'));
        $st = $db->prepare("DELETE FROM pemasukan WHERE idtrx IN ($ph)");
        $st->bind_param(str_repeat('s', count($trxs)), ...$trxs); $st->execute(); $st->close();
    }
    $db->query("DELETE FROM paylist_code_tombstone WHERE invoice_id IN ($pay)");
    $db->query("DELETE FROM paylist_legacy_tombstone_total WHERE total IN ($nom)");
    $st = $db->prepare("DELETE FROM paylist_retention_config WHERE merchant_key=?");
    $st->bind_param('s', $merchant); $st->execute(); $st->close();
    $db->query("DELETE FROM pemasukan WHERE id_pelanggan IN ($pel)");
    $db->query("DELETE FROM paylist_log WHERE id IN ($log)");
    $db->query("DELETE FROM payment WHERE id IN ($pay)");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN ($pel)");
    $sisa = (int)$db->query("SELECT COUNT(*) n FROM payment WHERE id IN ($pay)")->fetch_assoc()['n']
        + (int)$db->query("SELECT COUNT(*) n FROM paylist_log WHERE id IN ($log)")->fetch_assoc()['n']
        + (int)$db->query("SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN ($pel)")->fetch_assoc()['n']
        + (int)$db->query("SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id IN ($pay)")->fetch_assoc()['n'];
    $r = $db->query("SELECT id,match_status,applied_at,amount FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");
    $o = []; while ($x = $r->fetch_assoc()) $o[] = $x;
    echo "CLEANUP sisa=$sisa log918=" . json_encode($o) . "\n";
    exit($sisa ? 1 : 0);
}


if ($mode === 'race-prep') {
    // race-prep <round>: fixture EXPIRED tepat batas, matched pada T0-1
    $round = (int)($argv[2] ?? 1);
    $RUN = 'A56R' . $round . random_int(100,999);
    $pelIds=[];$payIds=[];$logIds=[];$idtrxs=[];$seq=0;
    // definisi fungsi fixture ada di bawah mode ini? tidak: pakai SQL langsung
    $pelId = 956400000 + $round * 100 + random_int(1,90);
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pelId");
    $nama = $RUN . ' Race';
    $st=$db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES (?,?, 'New Family 7Mbps', ?, '', '2026-01-01', 'x', 'UNPAID', '', 0, 0)");
    $email=strtolower($RUN).'@example.invalid'; $st->bind_param('iss',$pelId,$nama,$email); $st->execute(); $st->close();
    $base = 419000 + $round * 1000; $kode = 84 + $round; $amt = paylist_expected_nominal($base,$kode);
    $idtrx = $RUN . '-TRX';
    $expAt = gmdate('Y-m-d H:i:s', $T0 - 30*86400);
    $st=$db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,expired_at) VALUES (?,?, 'EXPIRED', ?, 'New Family 7Mbps', ?,?,?)");
    $st->bind_param('ssiiis',$nama,$idtrx,$pelId,$base,$kode,$expAt); $st->execute(); $payId=(int)$st->insert_id; $st->close();
    $dedupe=$RUN.'-dedupe'; $title=$RUN.' notif'; $text='Pembayaran '.$RUN.' Rp'.$amt; $nt='2026-12-14 08:00:00';
    $st=$db->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status) VALUES ('a56-harness','com.gojek.gopaymerchant',?,?,?,?,?,'logged')");
    $st->bind_param('issss',$amt,$title,$text,$nt,$dedupe); $st->execute(); $logId=(int)$st->insert_id; $st->close();
    putenv('PAYLIST_D36_NOW_UTC=' . ($T0-1));
    $m = paylist_match_notification($db,$logId);
    echo "RACEPREP pay=$payId log=$logId pel=$pelId trx=$idtrx amt=$amt match=" . ($m['status'] ?? '?') . "\n";
    exit(($m['status'] ?? '')==='matched' ? 0 : 1);
}
if ($mode === 'race-check') {
    // race-check <pay> <log> <pel> <trx> <amt>
    [$payId,$logId,$pelId,$idtrx,$amt]=[(int)$argv[2],(int)$argv[3],(int)$argv[4],(string)$argv[5],(int)$argv[6]];
    $st=$db->prepare("SELECT status,code_retired_at FROM payment WHERE id=?"); $st->bind_param('i',$payId); $st->execute(); $p=$st->get_result()->fetch_assoc(); $st->close();
    $st=$db->prepare("SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?"); $st->bind_param('s',$idtrx); $st->execute(); $masuk=(int)$st->get_result()->fetch_assoc()['n']; $st->close();
    $st=$db->prepare("SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=?"); $st->bind_param('i',$pelId); $st->execute(); $masa=(int)$st->get_result()->fetch_assoc()['masa_aktif']; $st->close();
    $st=$db->prepare("SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=?"); $st->bind_param('i',$payId); $st->execute(); $tomb=(int)$st->get_result()->fetch_assoc()['n']; $st->close();
    $settleMenang = $p['status']==='PAID' && $masuk===1 && $masa===30 && $tomb===0 && $p['code_retired_at']===null;
    $retireMenang = $p['status']==='EXPIRED' && $masuk===0 && $masa===0 && $tomb===1 && $p['code_retired_at']!==null;
    $ok = ($settleMenang xor $retireMenang);
    echo ($ok?'PASS':'FAIL') . " race tepat-satu status={$p['status']} pemasukan=$masuk masa=$masa tombstone=$tomb retired=" . ($p['code_retired_at'] ?? 'null') . "\n";
    // cleanup fixture lomba
    $db->query("DELETE FROM paylist_effect_outbox WHERE log_id=$logId");
    $db->query("DELETE FROM paylist_alert_outbox WHERE log_id=$logId");
    $db->query("DELETE FROM paylist_spent_claims WHERE log_id=$logId OR payment_id=$payId");
    $db->query("DELETE FROM paylist_receipt_claims WHERE log_id=$logId");
    $db->query("DELETE FROM paylist_code_tombstone WHERE invoice_id=$payId");
    $db->query("DELETE FROM paylist_legacy_tombstone_total WHERE total=$amt");
    $st=$db->prepare("DELETE FROM pemasukan WHERE idtrx=?"); $st->bind_param('s',$idtrx); $st->execute(); $st->close();
    $db->query("DELETE FROM paylist_log WHERE id=$logId");
    $db->query("DELETE FROM payment WHERE id=$payId");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pelId");
    exit($ok?0:1);
}

putenv('PAYLIST_D36_NOW_UTC=' . $T0);
$RUN = 'A56' . date('His') . random_int(100, 999);
$pass = 0; $fail = 0;
function cek($label, $cond, $detail = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
    else { $fail++; echo "FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}
$pelIds = []; $payIds = []; $logIds = []; $idtrxs = []; $nominals = []; $seq = 0;
$merchantFix = $RUN . '-MERCHANT';
$outbox0 = (int)$db->query("SELECT COUNT(*) n FROM paylist_effect_outbox")->fetch_assoc()['n'];
$alert0 = (int)$db->query("SELECT COUNT(*) n FROM paylist_alert_outbox")->fetch_assoc()['n'];
function snap918($db) {
    $r = $db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");
    $o = []; while ($x = $r->fetch_assoc()) $o[] = $x; return json_encode($o);
}
$snap0 = snap918($db);
function q1($db, $sql, $types = '', ...$args) {
    $st = $db->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute(); $r = $st->get_result()->fetch_assoc(); $st->close(); return $r;
}
function buatPelanggan($db, $RUN, &$seq, &$pelIds) {
    $seq++;
    $id = 956100000 + (crc32($RUN) % 800000) + $seq * 7;
    while (true) {
        $n = (int)q1($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=?", 'i', $id)['n'];
        if ($n === 0) break; $id++;
    }
    $nama = $RUN . ' Pelanggan ' . $seq;
    $st = $db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES (?,?, 'New Family 7Mbps', ?, '', '2026-01-01', 'x', 'UNPAID', '', 0, 0)");
    $email = strtolower($RUN) . $seq . '@example.invalid';
    $st->bind_param('iss', $id, $nama, $email);
    $st->execute(); $st->close();
    $pelIds[] = $id;
    return [$id, $nama];
}
function buatPayment($db, $RUN, $pelId, $nama, $status, $tagihan, $kode, $expiredAt, $merchant, &$payIds, &$idtrxs, &$seq) {
    $seq++;
    $idtrx = $RUN . '-TRX-' . $seq . '-' . random_int(1000, 9999);
    $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,expired_at,nama_mitra) VALUES (?,?,?,?, 'New Family 7Mbps', ?,?,?,?)");
    $st->bind_param('ssssiiss', $nama, $idtrx, $status, $pelId, $tagihan, $kode, $expiredAt, $merchant);
    $st->execute(); $id = (int)$st->insert_id; $st->close();
    $payIds[] = $id; $idtrxs[] = $idtrx;
    return [$id, $idtrx];
}
function buatLog($db, $RUN, $amount, &$logIds, &$seq, $suffix = '') {
    $seq++;
    $dedupe = $RUN . '-dedupe-' . $seq . $suffix;
    $title = $RUN . ' notif ' . $seq;
    $text = 'Pembayaran ' . $RUN . ' seq ' . $seq . ' Rp' . $amount;
    $nt = '2026-12-14 08:00:' . str_pad((string)($seq % 60), 2, '0', STR_PAD_LEFT);
    $st = $db->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status) VALUES ('a56-harness','com.gojek.gopaymerchant',?,?,?,?,?,'logged')");
    $st->bind_param('issss', $amount, $title, $text, $nt, $dedupe);
    $st->execute(); $id = (int)$st->insert_id; $st->close();
    $logIds[] = $id;
    return [$id, $dedupe];
}
function state($db, $payId, $pelId, $idtrx) {
    $p = q1($db, "SELECT status,kode_unik,code_retired_at FROM payment WHERE id=?", 'i', $payId);
    $pel = q1($db, "SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=?", 'i', $pelId);
    $m = q1($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx=?", 's', $idtrx);
    return [$p, (int)$pel['masa_aktif'], (int)$pel['poin'], (int)$m['n']];
}
$utc = function ($ts) { return gmdate('Y-m-d H:i:s', $ts); };

try {
echo "RUN $RUN T0=" . $utc($T0) . " UTC outbox=$outbox0 alert=$alert0\n";
cek('awal 918/919/920 utuh', snap918($db) === $snap0 && strpos($snap0, '"logged"') !== false);
$exp = $T0 - 30 * 86400;
$rowB = ['status' => 'EXPIRED', 'kode_unik' => 77, 'expired_at' => $utc($exp), 'code_retired_at' => null, 'nama_mitra' => null];
cek('A batas-1detik eligible', paylist_d36_row_eligible($db, $rowB, $T0 - 1) === true);
cek('A batas persis retired (tidak eligible)', paylist_d36_row_eligible($db, $rowB, $T0) === false);
cek('A batas+1detik tidak eligible', paylist_d36_row_eligible($db, $rowB, $T0 + 1) === false);
cek('A batas-1detik held', paylist_d36_row_held($db, $rowB, $T0 - 1) === true);
cek('A batas persis tidak held', paylist_d36_row_held($db, $rowB, $T0) === false);
foreach ([29 => true, 30 => false, 31 => false, 60 => false, 90 => false] as $hari => $expElig) {
    $r = $rowB; $r['expired_at'] = $utc($T0 - $hari * 86400);
    cek("A hari $hari eligible=" . ($expElig ? 'ya' : 'tidak'), paylist_d36_row_eligible($db, $r, $T0) === $expElig);
}
foreach ([null, '', '0000-00-00 00:00:00', 'bukan-tanggal', '2026-02-30 00:00:00'] as $i => $bad) {
    $r = $rowB; $r['expired_at'] = $bad;
    cek("A expired_at invalid#$i fail-closed eligible=no held=yes",
        paylist_d36_row_eligible($db, $r, $T0) === false && paylist_d36_row_held($db, $r, $T0) === true);
}
$r = $rowB; $r['expired_at'] = $utc($T0 + 3600);
cek('A expired_at masa depan fail-closed', paylist_d36_row_eligible($db, $r, $T0) === false && paylist_d36_row_held($db, $r, $T0) === true);
$r = $rowB; $r['code_retired_at'] = $utc($T0 - 86400); $r['expired_at'] = $utc($T0 - 86400);
cek('A retired tidak eligible walau dalam retensi', paylist_d36_row_eligible($db, $r, $T0) === false && paylist_d36_row_held($db, $r, $T0) === false);
putenv('PAYLIST_D36_NOW_UTC=invalid');
cek('A clock env invalid fail-closed', paylist_d36_now_ts() === null && paylist_d36_row_eligible($db, $rowB) === false);
putenv('PAYLIST_D36_NOW_UTC=' . $T0);
cek('A retensi default 30', paylist_d36_retention_days($db, 'default') === 30);
cek('A set retensi invalid ditolak', paylist_d36_set_retention($db, $merchantFix, 0, 'a56')['ok'] === false
    && paylist_d36_set_retention($db, $merchantFix, 3651, 'a56')['ok'] === false);
cek('A set retensi merchant 7 hari', paylist_d36_set_retention($db, $merchantFix, 7, 'a56')['ok'] === true
    && paylist_d36_retention_days($db, $merchantFix) === 7);
$r = $rowB; $r['nama_mitra'] = $merchantFix; $r['expired_at'] = $utc($T0 - 8 * 86400);
cek('A merchant 7 hari: umur 8 hari tidak eligible', paylist_d36_row_eligible($db, $r, $T0) === false);
$r['nama_mitra'] = null;
cek('A default 30 hari: umur 8 hari eligible', paylist_d36_row_eligible($db, $r, $T0) === true);
$db->query("UPDATE paylist_retention_config SET retention_days=0 WHERE merchant_key='" . $db->real_escape_string($merchantFix) . "'");
$r['nama_mitra'] = $merchantFix;
cek('A konfigurasi invalid fail-closed held', paylist_d36_retention_days($db, $merchantFix) === null
    && paylist_d36_row_eligible($db, $r, $T0) === false && paylist_d36_row_held($db, $r, $T0) === true);
paylist_d36_set_retention($db, $merchantFix, 30, 'a56');

[$pel1, $nama1] = buatPelanggan($db, $RUN, $seq, $pelIds);
$base1 = 411000; $kode1 = 77; $amt1 = paylist_expected_nominal($base1, $kode1); $nominals[] = $amt1;
cek('B prakondisi nominal bebas', count(paylist_find_candidates($db, $amt1)) === 0);
[$pay1, $trx1] = buatPayment($db, $RUN, $pel1, $nama1, 'EXPIRED', $base1, $kode1, $utc($T0 - 29 * 86400), null, $payIds, $idtrxs, $seq);
[$log1, $dup1] = buatLog($db, $RUN, $amt1, $logIds, $seq);
$m1 = paylist_match_notification($db, $log1);
$a1 = ($m1['status'] ?? '') === 'matched' ? paylist_apply_payment($db, $log1) : ['applied' => false];
[$p1, $masa1, $poin1, $masuk1] = state($db, $pay1, $pel1, $trx1);
cek('B EXPIRED 29 hari match+settle sekali', ($m1['status'] ?? '') === 'matched' && !empty($a1['applied'])
    && $p1['status'] === 'PAID' && $masuk1 === 1 && $masa1 === 30, json_encode([$m1, $a1['applied'] ?? null, $p1['status'], $masuk1, $masa1]));
$d1 = paylist_duplicate_notification($db, $dup1, $amt1, 'payment');
[, $masa1b, , $masuk1b] = state($db, $pay1, $pel1, $trx1);
cek('B duplikat sesudah settle idempoten', ($d1['status'] ?? '') === 'matched' && $masuk1b === 1 && $masa1b === 30);

[$pel2, $nama2] = buatPelanggan($db, $RUN, $seq, $pelIds);
$base2 = 412000; $kode2 = 78; $amt2 = paylist_expected_nominal($base2, $kode2); $nominals[] = $amt2;
[$pay2, $trx2] = buatPayment($db, $RUN, $pel2, $nama2, 'EXPIRED', $base2, $kode2, $utc($T0 - 31 * 86400), null, $payIds, $idtrxs, $seq);
[$log2] = buatLog($db, $RUN, $amt2, $logIds, $seq);
$m2 = paylist_match_notification($db, $log2);
[$p2, $masa2, , $masuk2] = state($db, $pay2, $pel2, $trx2);
$log2r = q1($db, "SELECT match_status,applied_at FROM paylist_log WHERE id=?", 'i', $log2);
cek('C EXPIRED 31 hari 0 kandidat logged karantina', ($m2['status'] ?? '') === 'logged' && (int)($m2['candidates'] ?? -1) === 0
    && $p2['status'] === 'EXPIRED' && $masuk2 === 0 && $masa2 === 0 && $log2r['match_status'] === 'logged' && $log2r['applied_at'] === null);
$db->query("UPDATE paylist_log SET match_status='matched', matched_id_pelanggan='$pel2', matched_id_payment=$pay2 WHERE id=$log2");
$a2 = paylist_apply_payment($db, $log2);
[$p2b, , , $masuk2b] = state($db, $pay2, $pel2, $trx2);
cek('C apply otomatis binding manual ditolak D36', empty($a2['applied']) && $p2b['status'] === 'EXPIRED' && $masuk2b === 0,
    (string)($a2['note'] ?? ''));
$db->query("UPDATE paylist_log SET match_status='logged', matched_id_pelanggan=NULL, matched_id_payment=NULL WHERE id=$log2");
$bukti2 = 'A56 bukti ' . (700000000000 + (crc32($RUN) % 89999999));
$f2 = paylist_manual_release($db, $log2, 'a56-operator', $bukti2, $pay2, 'gopay');
[$p2c, $masa2c, , $masuk2c] = state($db, $pay2, $pel2, $trx2);
cek('C lepas manual operator berbukti settle tepat sekali', !empty($f2['applied']) && $p2c['status'] === 'PAID' && $masuk2c === 1 && $masa2c === 30,
    json_encode([$f2['note'] ?? '', $p2c['status'], $masuk2c]));

[$pel3, $nama3] = buatPelanggan($db, $RUN, $seq, $pelIds);
$base3 = 413000; $kode3 = 79; $amt3 = paylist_expected_nominal($base3, $kode3); $nominals[] = $amt3;
[$pay3, $trx3] = buatPayment($db, $RUN, $pel3, $nama3, 'EXPIRED', $base3, $kode3, $utc($T0 - 60 * 86400), $merchantFix, $payIds, $idtrxs, $seq);
[$log3] = buatLog($db, $RUN, $amt3, $logIds, $seq);
$spent0 = (int)$db->query("SELECT COUNT(*) n FROM paylist_spent_claims")->fetch_assoc()['n'];
$sw1 = paylist_d36_retire_sweep($db, $T0);
$p3 = q1($db, "SELECT status,kode_unik,code_retired_at FROM payment WHERE id=?", 'i', $pay3);
$t3 = q1($db, "SELECT * FROM paylist_code_tombstone WHERE invoice_id=?", 'i', $pay3);
$lt3 = q1($db, "SELECT COUNT(*) n FROM paylist_legacy_tombstone_total WHERE total=?", 'i', $amt3);
$log3r = q1($db, "SELECT match_status,amount FROM paylist_log WHERE id=?", 'i', $log3);
cek('D sweep retire EXPIRED 60 hari', $sw1['retired'] >= 1 && $p3['status'] === 'EXPIRED' && (int)$p3['kode_unik'] === $kode3
    && $p3['code_retired_at'] === $utc($T0), json_encode([$sw1, $p3]));
cek('D tombstone alokasi lengkap', $t3 && (int)$t3['expected_nominal'] === $amt3 && (int)$t3['kode_unik'] === $kode3
    && $t3['expired_at_utc'] === $utc($T0 - 60 * 86400) && $t3['retired_at_utc'] === $utc($T0) && (int)$t3['retention_days'] === 30);
cek('D tombstone total legacy tertanam', (int)$lt3['n'] === 1);
cek('D bukti log + spent claim tidak dihapus sweep', $log3r && (int)$log3r['amount'] === $amt3
    && (int)$db->query("SELECT COUNT(*) n FROM paylist_spent_claims")->fetch_assoc()['n'] >= $spent0);
$sw2 = paylist_d36_retire_sweep($db, $T0);
$t3n = (int)q1($db, "SELECT COUNT(*) n FROM paylist_code_tombstone WHERE invoice_id=?", 'i', $pay3)['n'];
cek('D sweep idempoten', $t3n === 1 && paylist_d36_retire_one($db, $pay3, $T0) === false);
paylist_d36_set_retention($db, $merchantFix, 90, 'a56');
$p3r = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,nama_mitra FROM payment WHERE id=?", 'i', $pay3);
cek('D config 90 hari tidak menghidupkan retired', paylist_d36_row_eligible($db, $p3r, $T0) === false
    && count(paylist_find_candidates($db, $amt3)) === 0);
paylist_d36_set_retention($db, $merchantFix, 30, 'a56');
[$pel4, $nama4] = buatPelanggan($db, $RUN, $seq, $pelIds);
$base4 = 414000; $kode4 = 80; $amt4 = paylist_expected_nominal($base4, $kode4); $nominals[] = $amt4;
[$pay4, $trx4] = buatPayment($db, $RUN, $pel4, $nama4, 'EXPIRED', $base4, $kode4, $utc($T0 - 10 * 86400), $merchantFix, $payIds, $idtrxs, $seq);
$p4r = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,nama_mitra FROM payment WHERE id=?", 'i', $pay4);
$eligSebelum = paylist_d36_row_eligible($db, $p4r, $T0);
paylist_d36_set_retention($db, $merchantFix, 7, 'a56');
$eligSesudah = paylist_d36_row_eligible($db, $p4r, $T0);
paylist_d36_retire_sweep($db, $T0);
$p4 = q1($db, "SELECT code_retired_at FROM payment WHERE id=?", 'i', $pay4);
cek('D config dipersingkat 30->7: eligible->retired', $eligSebelum === true && $eligSesudah === false && $p4['code_retired_at'] === $utc($T0));
paylist_d36_set_retention($db, $merchantFix, 30, 'a56');
[$pel5, $nama5] = buatPelanggan($db, $RUN, $seq, $pelIds);
$base5 = 415000; $kode5 = 81; $amt5 = paylist_expected_nominal($base5, $kode5); $nominals[] = $amt5;
[$pay5, $trx5] = buatPayment($db, $RUN, $pel5, $nama5, 'EXPIRED', $base5, $kode5, null, null, $payIds, $idtrxs, $seq);
paylist_d36_retire_sweep($db, $T0 + 90 * 86400);
$p5 = q1($db, "SELECT status,kode_unik,expired_at,code_retired_at,nama_mitra FROM payment WHERE id=?", 'i', $pay5);
cek('D expired_at hilang: held, tidak retired, 0 kandidat', $p5['code_retired_at'] === null
    && paylist_d36_row_held($db, $p5, $T0 + 90 * 86400) === true && count(paylist_find_candidates($db, $amt5)) === 0);

[$pel6, $nama6] = buatPelanggan($db, $RUN, $seq, $pelIds);
$base6 = 416000; $amt6 = paylist_expected_nominal($base6, $kode3); $nominals[] = $amt6;
[$pay6, $trx6] = buatPayment($db, $RUN, $pel6, $nama6, 'UNPAID', $base6, $kode3, null, null, $payIds, $idtrxs, $seq);
[$logOld] = buatLog($db, $RUN, $amt3, $logIds, $seq, '-changedkey');
$mOld = paylist_match_notification($db, $logOld);
[$p6, , , $masuk6] = state($db, $pay6, $pel6, $trx6);
$logOldR = q1($db, "SELECT match_status,applied_at FROM paylist_log WHERE id=?", 'i', $logOld);
cek('E notif lama changed-key tidak melunasi invoice reuse', ($mOld['status'] ?? '') === 'logged'
    && $p6['status'] === 'UNPAID' && $masuk6 === 0 && $logOldR['applied_at'] === null);
[$log6] = buatLog($db, $RUN, $amt6, $logIds, $seq);
$m6 = paylist_match_notification($db, $log6);
$a6 = ($m6['status'] ?? '') === 'matched' ? paylist_apply_payment($db, $log6) : ['applied' => false];
[$p6b, $masa6, , $masuk6b] = state($db, $pay6, $pel6, $trx6);
cek('E invoice reuse nominal beda settle sekali', !empty($a6['applied']) && $p6b['status'] === 'PAID' && $masuk6b === 1 && $masa6 === 30);
[$pel7, $nama7] = buatPelanggan($db, $RUN, $seq, $pelIds);
[$pay7, $trx7] = buatPayment($db, $RUN, $pel7, $nama7, 'UNPAID', $base3, $kode3, null, null, $payIds, $idtrxs, $seq);
[$log7] = buatLog($db, $RUN, $amt3, $logIds, $seq, '-samonominal');
$m7 = paylist_match_notification($db, $log7);
[$p7, , , $masuk7] = state($db, $pay7, $pel7, $trx7);
cek('E reuse nominal sama: karantina, tidak auto-settle', ($m7['status'] ?? '') === 'logged'
    && (int)($m7['candidates'] ?? -1) === 0 && $p7['status'] === 'UNPAID' && $masuk7 === 0);

[$pel8, $nama8] = buatPelanggan($db, $RUN, $seq, $pelIds);
[$pay8, $trx8] = buatPayment($db, $RUN, $pel8, $nama8, 'PENDING', 417000, 82, null, null, $payIds, $idtrxs, $seq);
$nominals[] = paylist_expected_nominal(417000, 82);
$okMark = paylist_d36_mark_expired($db, $pay8);
$p8 = q1($db, "SELECT status,expired_at,UTC_TIMESTAMP() utc FROM payment WHERE id=?", 'i', $pay8);
cek('F mark_expired menulis expired_at UTC', $okMark && $p8['status'] === 'EXPIRED'
    && abs(strtotime($p8['expired_at'] . ' UTC') - strtotime($p8['utc'] . ' UTC')) <= 5,
    json_encode($p8));
cek('F mark_expired ulang idempoten menolak', paylist_d36_mark_expired($db, $pay8) === false);

$db->query("CREATE TEMPORARY TABLE payment (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(255), tagihan DECIMAL(10,2), kode_unik INT NULL, status VARCHAR(50), expired_at DATETIME NULL, code_retired_at DATETIME NULL, nama_mitra VARCHAR(255) NULL)");
$db->query("CREATE TEMPORARY TABLE paylist_retention_config (merchant_key VARCHAR(191) PRIMARY KEY, retention_days INT, updated_at_utc DATETIME NULL, updated_by VARCHAR(64) NULL)");
$db->query("CREATE TEMPORARY TABLE paylist_code_tombstone (id BIGINT AUTO_INCREMENT PRIMARY KEY, invoice_id INT, idtrx VARCHAR(255) NULL, merchant_key VARCHAR(191), kode_unik INT, expected_nominal BIGINT, expired_at_utc DATETIME, retired_at_utc DATETIME, retention_days INT, reason VARCHAR(64), UNIQUE KEY uq (invoice_id,kode_unik,expired_at_utc))");
$db->query("CREATE TEMPORARY TABLE paylist_legacy_tombstone_total (total BIGINT PRIMARY KEY, `mod` INT, origin VARCHAR(64), retired_at DATETIME, note VARCHAR(255))");
$db->query("CREATE TEMPORARY TABLE paylist_legacy_deny_total (total BIGINT PRIMARY KEY, note VARCHAR(255) NULL)");
$db->query("CREATE TEMPORARY TABLE paylist_legacy_deny_meta (id INT PRIMARY KEY, version INT, generation INT, digest VARCHAR(64), total_count INT, synced_at DATETIME, source VARCHAR(128), note VARCHAR(255), source_epoch BIGINT)");
$db->query("CREATE TEMPORARY TABLE paylist_legacy_deny_sync_log (generation INT PRIMARY KEY, version INT, digest VARCHAR(64), total_count INT, synced_at DATETIME, source VARCHAR(128), note VARCHAR(255), source_epoch BIGINT)");
$digestKosong = hash('sha256', '');
$db->query("INSERT INTO paylist_legacy_deny_meta VALUES (1,1,1,'$digestKosong',0,NOW(),'a56-temp','',1)");
$db->query("INSERT INTO paylist_legacy_deny_sync_log VALUES (1,1,'$digestKosong',0,NOW(),'a56-temp','',1)");
$db->query("INSERT INTO paylist_retention_config VALUES ('default',30,UTC_TIMESTAMP(),'a56')");
$db->query("INSERT INTO payment (idtrx,tagihan,kode_unik,status,expired_at) VALUES ('A56T-OLD',200000,630,'EXPIRED','" . $utc($T0 - 31 * 86400) . "')");
$oldTempId = (int)$db->insert_id;
$sumNew = 210000 + (int)ceil(210000 * 0.007);
for ($c = 1; $c <= 999; $c++) {
    $mod = ($sumNew + $c) % 1000;
    if ($mod >= 59 && $mod <= 199 && $c !== 630)
        $db->query("INSERT INTO payment (idtrx,tagihan,kode_unik,status) VALUES ('A56T-FILL$c',1000,$c,'UNPAID')");
}
$db->query("INSERT INTO payment (idtrx,tagihan,kode_unik,status) VALUES ('A56T-NEW',210000,NULL,'UNPAID')");
$newTempId = (int)$db->insert_id;
$kodeAlloc = warganet_alokasi_kode_unik($db, $newTempId, 210000);
$oldTemp = q1($db, "SELECT code_retired_at FROM payment WHERE id=?", 'i', $oldTempId);
cek('G alokator reuse kode retired 630 nominal beda', $kodeAlloc === 630 && $oldTemp['code_retired_at'] === $utc($T0),
    'kode=' . var_export($kodeAlloc, true));
$db->query("DELETE FROM payment WHERE idtrx LIKE 'A56T-FILL%'");
$sumSame = 200000 + (int)ceil(200000 * 0.007);
for ($c = 1; $c <= 999; $c++) {
    $mod = ($sumSame + $c) % 1000;
    if ($mod >= 59 && $mod <= 199 && $c !== 630 && $c !== 700)
        $db->query("INSERT INTO payment (idtrx,tagihan,kode_unik,status) VALUES ('A56T-FILL$c',1000,$c,'UNPAID')");
}
$db->query("INSERT INTO payment (idtrx,tagihan,kode_unik,status) VALUES ('A56T-SAME',200000,NULL,'UNPAID')");
$sameTempId = (int)$db->insert_id;
$kodeSame = warganet_alokasi_kode_unik($db, $sameTempId, 200000);
cek('G alokator menolak nominal bertombstone, pilih kode lain', $kodeSame === 700, 'kode=' . var_export($kodeSame, true));
foreach (['payment','paylist_retention_config','paylist_code_tombstone','paylist_legacy_tombstone_total','paylist_legacy_deny_total','paylist_legacy_deny_meta','paylist_legacy_deny_sync_log'] as $t)
    $db->query("DROP TEMPORARY TABLE $t");
cek('G tabel asli kembali terlihat', (int)q1($db, "SELECT COUNT(*) n FROM payment WHERE id=?", 'i', $pay3)['n'] === 1);

[$pelR, $namaR] = buatPelanggan($db, $RUN, $seq, $pelIds);
$baseR = 418000; $kodeR = 83; $amtR = paylist_expected_nominal($baseR, $kodeR); $nominals[] = $amtR;
[$payR, $trxR] = buatPayment($db, $RUN, $pelR, $namaR, 'EXPIRED', $baseR, $kodeR, $utc($T0 - 30 * 86400), null, $payIds, $idtrxs, $seq);
[$logR, $dupR] = buatLog($db, $RUN, $amtR, $logIds, $seq);
putenv('PAYLIST_D36_NOW_UTC=' . ($T0 - 1));
$mR = paylist_match_notification($db, $logR);
putenv('PAYLIST_D36_NOW_UTC=' . $T0);
cek('H fixture lomba matched sebelum batas', ($mR['status'] ?? '') === 'matched');
echo "RACE pay=$payR log=$logR pel=$pelR trx=$trxR amt=$amtR dup=$dupR\n";
echo "STATE-CHECK pay=$pay3 amt=$amt3\n";
echo "CLEANUP-IDS pel=" . implode(',', $pelIds) . " pay=" . implode(',', $payIds)
    . " log=" . implode(',', $logIds) . " trx=" . implode(',', $idtrxs)
    . " nominal=" . implode(',', $nominals) . " merchant=$merchantFix\n";
} catch (Throwable $e) {
    $fail++;
    echo "FAIL exception " . get_class($e) . ': ' . $e->getMessage() . "\n";
    echo "CLEANUP-IDS pel=" . implode(',', $pelIds) . " pay=" . implode(',', $payIds)
        . " log=" . implode(',', $logIds) . " trx=" . implode(',', $idtrxs)
        . " nominal=" . implode(',', $nominals) . " merchant=$merchantFix\n";
}
$outbox1 = (int)$db->query("SELECT COUNT(*) n FROM paylist_effect_outbox")->fetch_assoc()['n'];
$alert1 = (int)$db->query("SELECT COUNT(*) n FROM paylist_alert_outbox")->fetch_assoc()['n'];
echo "OUTBOX effect $outbox0->$outbox1 alert $alert0->$alert1 (fixture settle mengantre efek, tidak di-flush)\n";
cek('akhir 918/919/920 utuh', snap918($db) === $snap0);
echo "HASIL MAIN: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
