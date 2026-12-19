<?php
// Harness Audit39 warganet staging P0: deadlock retry/hold/recovery.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_apply.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($b, $k) { $b = (int)ceil((float)$b); return $b + (int)ceil($b * 0.007) + (int)$k; }
function hasil($m) { global $pass, $fail; echo "HASIL $m: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0); }
$PELS = range(999999870, 999999863);
function cleanAll($db) {
    global $PELS;
    $ids = []; $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A39-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A39-%' OR account='a39-race'");
    $db->query("DELETE FROM paylist_spent_amount_locks WHERE account='a39-race'");
    foreach ([[710000,241],[720000,242],[730000,243]] as $bk) {
        $ba = expNom($bk[0], $bk[1]);
        $db->query("DELETE FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=$ba");
    }
    if ($ids) { $il = implode(',', $ids);
        foreach (['paylist_effect_failed_log','paylist_effect_outbox','paylist_receipt_claims','paylist_evidence_watch','paylist_evidence_bindings','paylist_spent_claims','paylist_manual_releases'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
    }
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A39%'");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE router LIKE 'A39-%' OR id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A39-%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A39-%'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A39-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A39-%'");
}
function mkPel($db, $pel) {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A39 Test','A39-Profile','','','a39-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A39-fixture',0,'UNPAID',0,'A39-FAKE','0')");
}
function mkFix($db, $pel, $suf, $base, $kode, $o = []) {
    $amount = expNom($base, $kode);
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A39-$suf','$pel','A39 Test','A39-Profile',$base,'UNPAID',$kode,NOW())");
    $payId = (int)$db->insert_id;
    $pkg = $db->real_escape_string($o['pkg'] ?? 'com.gopay.merchant');
    $title = $db->real_escape_string($o['title'] ?? 'GoPay Merchant');
    $text = $db->real_escape_string($o['text'] ?? ('Rp' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.'));
    $status = $o['status'] ?? 'logged';
    $mpel = $status === 'matched' ? (string)$pel : 'NULL';
    $mpay = $status === 'matched' ? (string)$payId : 'NULL';
    $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('A39','$pkg',$amount,'$title','$text',NOW(),'A39-LOG$suf','$status',$mpel,$mpay,'{}')");
    $logId = (int)$db->insert_id;
    echo "fixture $suf pel=$pel payment=$payId log=$logId amount=$amount\n";
    return [$payId, $logId, $amount];
}
function logRow($db, $id) { return q1($db, "SELECT * FROM paylist_log WHERE id=" . (int)$id); }
function payStatus($db, $id) { $r = q1($db, "SELECT status FROM payment WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function holder($amount, $sleep) {
    $proc = proc_open(['php', '/tmp/a39-holder-wg.php', (string)$amount, (string)$sleep],
        [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes);
    $line = fgets($pipes[1]);
    echo "holder: " . trim((string)$line) . "\n";
    return [$proc, $pipes];
}
function holderDone($h) {
    [$proc, $pipes] = $h;
    $out = stream_get_contents($pipes[1]);
    foreach ($pipes as $p) fclose($p);
    proc_close($proc);
    echo "holder selesai: " . trim((string)$out) . "\n";
}
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P997=" . json_encode(q1($db, "SELECT status_pembayaran,masa_aktif,poin FROM pelanggan WHERE id_pelanggan=999999997")) . "\n";
    echo "918logged=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox")
       . " prov=" . qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_provisioning") . "\n";
    echo "fixture payment=" . qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A39-%'")
       . " log=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A39-%'")
       . " pemasukan=" . qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A39-%'") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    $db->query("INSERT INTO router (router,host,user,password) VALUES ('A39-FAKE','127.0.0.1','a39','a39')");
    foreach ($PELS as $p) mkPel($db, $p);
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    ck('setup outbox 0', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") === 0);
    hasil('SETUP');
}
if ($mode === 'deadlock') {
    // 1) Retry terbatas memulihkan: kunci ditahan 2,5 dtk, timeout sesi
    //    1 dtk -> percobaan 1-2 kena 1205, percobaan 3 lunas tepat sekali.
    [$pay, $log, $amt] = mkFix($db, $PELS[0], 'DL1', 710000, 241, ['status' => 'matched']);
    $h = holder($amt, 2.5);
    $db->query("SET SESSION innodb_lock_wait_timeout=1");
    $t0 = microtime(true);
    $r = paylist_apply_payment($db, $log);
    $elapsed = microtime(true) - $t0;
    $db->query("SET SESSION innodb_lock_wait_timeout=50");
    holderDone($h);
    echo "retry hasil=" . json_encode($r) . " elapsed=" . round($elapsed, 2) . "\n";
    ck('deadlock retry terbatas lunas (attempts 2..3)', !empty($r['applied']) && ($r['attempts'] ?? 0) >= 2 && ($r['attempts'] ?? 0) <= 3);
    ck('deadlock retry tepat satu settlement', payStatus($db, $pay) === 'PAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A39-DL1'") === 1
        && qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt") === 1
        && q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan={$PELS[0]}")['masa_aktif'] === '30');
    $r2 = paylist_apply_payment($db, $log);
    ck('deadlock retry idempoten: apply ulang tanpa settlement kedua',
        empty($r2['applied']) && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A39-DL1'") === 1);
    // 2) Hold durable+terlihat: kunci ditahan melewati 3 percobaan.
    [$pay2, $log2, $amt2] = mkFix($db, $PELS[1], 'DL2', 720000, 242, ['status' => 'matched']);
    $h = holder($amt2, 7);
    $db->query("SET SESSION innodb_lock_wait_timeout=1");
    $r = paylist_apply_payment($db, $log2);
    $db->query("SET SESSION innodb_lock_wait_timeout=50");
    echo "hold hasil=" . json_encode($r) . "\n";
    ck('deadlock hold sesudah 3 percobaan (held=true, belum applied)',
        empty($r['applied']) && !empty($r['held']) && ($r['attempts'] ?? 0) === 3);
    $lr = logRow($db, $log2);
    ck('deadlock hold durable: logged + catatan tertahan + belum applied',
        $lr['match_status'] === 'logged' && $lr['applied_at'] === null
        && strpos((string)$lr['apply_note'], 'tertahan deadlock') === 0
        && strpos((string)$lr['apply_note'], 'TIDAK hilang') !== false);
    ck('deadlock hold tanpa settlement/outbox/klaim',
        payStatus($db, $pay2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A39-DL2'") === 0
        && qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=$log2") === 0
        && qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt2") === 0);
    // Query antrean Perlu Tindakan yang sama dengan payment/index.php
    ck('deadlock hold terlihat di antrean Perlu Tindakan',
        qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id=$log2 AND applied_at IS NULL AND (match_status IN ('ambiguous','logged') OR spent_of_log_id IS NOT NULL)") === 1);
    holderDone($h);
    // 3) Pemulihan operator: Re-match melunasi tepat sekali.
    $rm = paylist_rematch_log($db, $log2, 'a39-operator');
    echo "rematch=" . json_encode($rm) . "\n";
    ck('deadlock pemulihan Re-match lunas tepat sekali',
        !empty($rm['applied']) && payStatus($db, $pay2) === 'PAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A39-DL2'") === 1
        && qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt2") === 1
        && q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan={$PELS[1]}")['masa_aktif'] === '30');
    hasil('DEADLOCK');
}
if ($mode === 'race-prep') {
    [$p1, $l1, $amt] = mkFix($db, $PELS[2], 'RC1', 730000, 243,
        ['status' => 'matched', 'pkg' => 'id.co.shopeepay.merchant', 'title' => 'ShopeePay Merchant',
         'text' => 'Pembayaran diterima transaksi 1021571685507777']);
    [$p2, $l2] = mkFix($db, $PELS[3], 'RC2', 730000, 243,
        ['status' => 'matched', 'pkg' => 'id.co.shopeepay.merchant', 'title' => 'ShopeePay Merchant',
         'text' => 'Pembayaran diterima transaksi 1021571685508888']);
    echo "RC-PAY1=$p1 RC-LOG1=$l1 RC-PAY2=$p2 RC-LOG2=$l2 RC-AMOUNT=$amt\n";
    hasil('RACE-PREP');
}
if ($mode === 'race-check') {
    [$p1, $l1, $p2, $l2, $amt] = [(int)$argv[2], (int)$argv[3], (int)$argv[4], (int)$argv[5], (int)$argv[6]];
    ck('race ref berbeda nominal sama bersamaan: keduanya PAID (retry deadlock bila ada)',
        payStatus($db, $p1) === 'PAID' && payStatus($db, $p2) === 'PAID');
    ck('race pemasukan tepat 2 klaim tepat 2',
        qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A39-RC1','A39-RC2')") === 2
        && qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt") === 2);
    hasil('RACE-CHECK');
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture payment/log/pemasukan 0',
        qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A39-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A39-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A39-%'") === 0);
    ck('cleanup klaim/kunci race 0',
        qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE account='a39-race'") === 0
        && qn($db, "SELECT COUNT(*) n FROM paylist_spent_amount_locks WHERE account='a39-race'") === 0);
    ck('cleanup outbox 0', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") === 0);
    ck('cleanup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    hasil('CLEANUP');
}
echo "mode tidak dikenal\n"; exit(2);
