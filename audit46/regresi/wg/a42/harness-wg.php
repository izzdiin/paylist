<?php
// Harness Audit42-A warganet staging. Fixture A42 saja; cleanup
// kepemilikan eksplisit + assert klaim nonfixture, klaim lama
// paylist_legacy_ambiguity nonfixture, dan log 918/919/920 utuh.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_apply.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db = $conn ?? null;
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($b, $k) { $b = (int)ceil((float)$b); return $b + (int)ceil($b * 0.007) + (int)$k; }
function hasil($m) { global $pass, $fail; echo "HASIL $m: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0); }
$PELS = range(999999760, 999999741);
$BASES = [];
for ($i = 0; $i < 30; $i++) $BASES[] = 2310000 + $i * 10000;
function nonfixtureState($db) {
    $r = q1($db, "SELECT COUNT(*) n, COALESCE(SUM(CRC32(CONCAT(account,':',amount,':',identity_key,':',log_id))),0) crc FROM paylist_spent_claims WHERE (idtrx IS NULL OR idtrx NOT LIKE 'A42-%')");
    $old = q1($db, "SELECT COUNT(*) n, COALESCE(SUM(CRC32(CONCAT(account,':',ledger_key,':',state,':',COALESCE(released_log_id,0)))),0) crc FROM paylist_legacy_ambiguity WHERE (ledger_idtrx IS NULL OR ledger_idtrx NOT LIKE 'A42-%')");
    $log = $db->query("SELECT id,match_status,applied_at,amount,spent_of_log_id FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");
    return ['spent' => [(int)$r['n'], (string)$r['crc']],
            'old_amb' => [(int)$old['n'], (string)$old['crc']],
            'log918' => hash('sha256', json_encode($log ? $log->fetch_all(MYSQLI_ASSOC) : []))];
}
function cleanAll($db) {
    global $PELS, $BASES;
    $pelList = implode(',', $PELS);
    $ids = []; $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A42-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A42-%'");
    if ($ids) { $il = implode(',', $ids);
        $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN ($il)");
        foreach (['paylist_effect_failed_log','paylist_receipt_claims','paylist_evidence_watch','paylist_evidence_bindings','paylist_manual_releases','paylist_legacy_quarantine_claims'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_effect_outbox WHERE source='qris' AND log_id IN ($il)");
    }
    $db->query("DELETE FROM paylist_legacy_quarantine_claims WHERE id_pelanggan IN ($pelList)");
    $db->query("DELETE FROM paylist_manual_releases WHERE evidence_key LIKE '%a42%' OR payment_id IN (SELECT id FROM payment WHERE idtrx LIKE 'A42-%')");
    $db->query("DELETE FROM paylist_legacy_ambiguity WHERE ledger_idtrx LIKE 'A42-%'");
    $db->query("DELETE FROM paylist_manual_operations WHERE id_pelanggan IN ($pelList) OR payment_id IN (SELECT id FROM payment WHERE idtrx LIKE 'A42-%')");
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A42%' OR log_id IN (SELECT id FROM payment WHERE idtrx LIKE 'A42-%')");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE router LIKE 'A42-%' OR id_pelanggan IN ($pelList)");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A42-%'");
    $db->query("DELETE FROM pemasukan_hotspot WHERE idtrx LIKE 'A42-%'");
    $db->query("DELETE FROM saldo_history WHERE username LIKE 'A42%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A42-%'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A42-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN ($pelList)");
    $db->query("DELETE FROM mitra WHERE nama_mitra LIKE 'A42%'");
    $db->query("DELETE FROM router WHERE router LIKE 'A42-%'");
    $db->query("DELETE FROM users WHERE username LIKE 'a42-%'");
    $db->query("DELETE FROM paylist_spent_amount_locks WHERE amount BETWEEN 2300000 AND 2700000");
}
function mkPel($db, $pel, $router = 'A42-R1') {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A42 Test','A42-Profile','','','a42-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A42-fixture',0,'UNPAID',0,'$router','0')");
    if ($db->error) echo "mkPel err {$db->error}\n";
}
function mkPay($db, $pel, $suf, $base, $kode, $status = 'UNPAID') {
    $kodeSql = $kode === null ? 'NULL' : (int)$kode;
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A42-$suf','$pel','A42 Test','A42-Profile',$base,'$status',$kodeSql,NOW())");
    if ($db->error) echo "mkPay err {$db->error}\n";
    return (int)$db->insert_id;
}
function mkLedgerManual($db, $pel, $suf, $base, $daysAgo) {
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('A42-$suf',$pel,'A42 Test','A42-Profile','$base',DATE_SUB(CURDATE(),INTERVAL $daysAgo DAY),'manual')");
    if ($db->error) echo "mkLedger err {$db->error}\n";
    return (int)$db->insert_id;
}
function mkLog($db, $suf, $amount, $o = []) {
    $status = $o['status'] ?? 'logged';
    $mpel = isset($o['mpel']) ? (int)$o['mpel'] : 'NULL';
    $mpay = isset($o['mpay']) ? (int)$o['mpay'] : 'NULL';
    $text = $db->real_escape_string($o['text'] ?? ('Rp' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution. A42' . $suf));
    $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('A42','com.gopay.merchant',$amount,'GoPay Merchant','$text',NOW(),'A42-LOG$suf','$status',$mpel,$mpay,'{}')");
    if ($db->error) echo "mkLog err {$db->error}\n";
    $id = (int)$db->insert_id; echo "log $suf id=$id amount=$amount\n"; return $id;
}
function payStatus($db, $id) { $r = q1($db, "SELECT status FROM payment WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function logRow($db, $id) { return q1($db, "SELECT * FROM paylist_log WHERE id=" . (int)$id); }
function manual($user, $pel, $payId, $opKey) {
    $cmd = 'php /tmp/a42-runner-wg.php POST ' . escapeshellarg($user)
         . ' valid ' . escapeshellarg((string)$pel)
         . ' ' . escapeshellarg((string)$payId) . ' ' . escapeshellarg((string)$opKey) . ' 2>/dev/null';
    $out = shell_exec($cmd);
    preg_match('/CODE=(\d+)/', (string)$out, $m);
    echo "manual $user pel=$pel pay=$payId op=$opKey => " . trim(preg_replace('/\s+/', ' ', (string)$out)) . "\n";
    return [(int)($m[1] ?? 0), (string)$out];
}
function spawnBg($cmd) {
    $p = proc_open($cmd, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    return [$p, $pipes];
}
function waitBg($h) {
    [$p, $pipes] = $h;
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $rc = proc_close($p);
    return [$rc, $out . $err];
}
function claimState($db, $logId) {
    $r = $db->query("SELECT status,payment_id,evidence_key_hash,ambiguity_class,legacy_pemasukan_id FROM paylist_legacy_quarantine_claims WHERE log_id=" . (int)$logId . " ORDER BY legacy_pemasukan_id");
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "918logged=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox")
       . " prov=" . qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_provisioning")
       . " nonfixture=" . json_encode(nonfixtureState($db)) . "\n";
    echo "fixture payment=" . qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A42-%'")
       . " log=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A42-%'")
       . " pelanggan=" . qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")")
       . " quarantine=" . qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") . "\n";
    // Pengukuran historis nyata (tanpa data pribadi, fixture dikecualikan).
    foreach ([['>7hari', "m.tanggal_pembayaran < DATE_SUB(CURDATE(), INTERVAL 7 DAY)"],
              ['<=7hari', "m.tanggal_pembayaran >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)"],
              ['semua', "1=1"]] as [$label, $cond]) {
        $r = q1($db, "SELECT COUNT(*) total, SUM(p.id IS NOT NULL AND p.kode_unik IS NOT NULL) berkode, SUM(p.id IS NOT NULL AND p.kode_unik IS NULL) kode_null, SUM(p.id IS NULL) tanpa_join FROM pemasukan m LEFT JOIN payment p ON p.idtrx=m.idtrx WHERE m.tipe_payment='manual' AND $cond AND m.idtrx NOT LIKE 'A42-%'");
        echo "legacy_nyata $label total={$r['total']} terjoin-berkode={$r['berkode']} terjoin-kodeNULL={$r['kode_null']} tanpa-join={$r['tanpa_join']}\n";
    }
    $cols = $db->query("SHOW COLUMNS FROM paylist_manual_operations")->fetch_all(MYSQLI_ASSOC);
    echo "ops cols=" . implode(',', array_column($cols, 'Field')) . "\n";
    $pk = q1($db, "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_manual_operations' AND INDEX_NAME='PRIMARY'");
    $pkq = q1($db, "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_legacy_quarantine_claims' AND INDEX_NAME='PRIMARY'");
    echo "ops pk={$pk['c']} quarantine pk={$pkq['c']} quarantine rows=" . qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims")
       . " old_amb rows=" . qn($db, "SELECT COUNT(*) n FROM paylist_legacy_ambiguity") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    $db->query("INSERT INTO router (router,host,user,password) VALUES ('A42-R1','127.0.0.1','a42','a42')");
    foreach ($PELS as $p) mkPel($db, $p);
    $db->query("INSERT INTO users (username,password,role,saldo) VALUES ('a42-finance','x','finance',0),('a42-operator','x','operator',0),('a42-admin','x','administrator',0)");
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    ck('setup tabel karantina per-event ada + PK account,log,ledger',
        qn($db, "SELECT COUNT(*) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_legacy_quarantine_claims' AND INDEX_NAME='PRIMARY'") === 3);
    ck('setup operasi hash saja (kolom mentah tidak ada)',
        qn($db, "SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_manual_operations' AND COLUMN_NAME='operation_key'") === 0
        && qn($db, "SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_manual_operations' AND COLUMN_NAME='operation_key_hash'") === 1);
    $claimed = 0;
    foreach ($BASES as $b) foreach ([251,252,253,254,111] as $k) {
        $a = expNom($b, $k);
        $claimed += qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$a AND (idtrx IS NULL OR idtrx NOT LIKE 'A42-%')");
    }
    ck('setup nominal fixture belum terklaim nonfixture', $claimed === 0);
    file_put_contents('/tmp/a42-nonfixture.json', json_encode(nonfixtureState($db)));
    echo "nonfixture awal " . json_encode(nonfixtureState($db)) . "\n";
    hasil('SETUP');
}
if ($mode === 'quarantine') {
    // 1) Tiga event berurutan pelanggan+dasar sama, nominal/log beda.
    $pel = $PELS[0]; $base = $BASES[0];
    mkLedgerManual($db, $pel, 'Q1UNJOINED', $base, 40);
    $cand1 = mkPay($db, $pel, 'Q1CAND1', $base, 251);
    $log1 = mkLog($db, 'Q1A', expNom($base, 251));
    $m1 = paylist_match_notification($db, $log1);
    echo "match Q1A " . json_encode($m1) . "\n";
    ck('Q1 event1 karantina per-event', ($m1['via'] ?? '') === 'manual-ledger' && payStatus($db, $cand1) === 'UNPAID'
        && count(claimState($db, $log1)) === 1 && claimState($db, $log1)[0]['status'] === 'quarantined'
        && claimState($db, $log1)[0]['ambiguity_class'] === 'pelanggan+dasar-tanpa-join');
    $ev1 = 'bukti a42 88004200000001';
    $rel1 = paylist_manual_release($db, $log1, 'a42-admin', $ev1, $cand1, 'lainnya');
    echo "release Q1A " . json_encode($rel1) . "\n";
    $c1 = claimState($db, $log1);
    ck('Q1 lepas event1 berbukti lunas, klaim log1 released terikat invoice+bukti',
        !empty($rel1['applied']) && payStatus($db, $cand1) === 'PAID' && count($c1) === 1
        && $c1[0]['status'] === 'released' && (int)$c1[0]['payment_id'] === $cand1
        && $c1[0]['evidence_key_hash'] === hash('sha256', paylist_evidence_key($ev1, 'lainnya')));
    $cand2 = mkPay($db, $pel, 'Q1CAND2', $base, 252);
    $cand3 = mkPay($db, $pel, 'Q1CAND3', $base, 253);
    $log2 = mkLog($db, 'Q1B', expNom($base, 252));
    $log3 = mkLog($db, 'Q1C', expNom($base, 253));
    $m2 = paylist_match_notification($db, $log2);
    $m3 = paylist_match_notification($db, $log3);
    echo "match Q1B " . json_encode($m2) . " Q1C " . json_encode($m3) . "\n";
    ck('Q1 event2+3 tetap karantina sesudah lepas event1 (tanpa bukti independen)',
        ($m2['via'] ?? '') === 'manual-ledger' && ($m3['via'] ?? '') === 'manual-ledger'
        && payStatus($db, $cand2) === 'UNPAID' && payStatus($db, $cand3) === 'UNPAID'
        && claimState($db, $log2)[0]['status'] === 'quarantined'
        && claimState($db, $log3)[0]['status'] === 'quarantined');
    $ev2 = 'bukti a42 88004200000002';
    $rel2 = paylist_manual_release($db, $log2, 'a42-admin', $ev2, $cand2, 'lainnya');
    $m3b = paylist_match_notification($db, $log3);
    ck('Q1 lepas event2, event3 tetap tertahan',
        !empty($rel2['applied']) && payStatus($db, $cand2) === 'PAID'
        && ($m3b['via'] ?? '') === 'manual-ledger' && payStatus($db, $cand3) === 'UNPAID'
        && claimState($db, $log3)[0]['status'] === 'quarantined');
    $relReuse = paylist_manual_release($db, $log3, 'a42-admin', $ev2, $cand3, 'lainnya');
    echo "release reuse " . json_encode($relReuse) . "\n";
    ck('Q1 bukti event2 dipakai ulang untuk event3 ditolak',
        empty($relReuse['applied']) && payStatus($db, $cand3) === 'UNPAID'
        && claimState($db, $log3)[0]['status'] === 'quarantined');
    $ev3 = 'bukti a42 88004200000003';
    $rel3 = paylist_manual_release($db, $log3, 'a42-admin', $ev3, $cand3, 'lainnya');
    ck('Q1 lepas event3 bukti baru lunas tepat sekali',
        !empty($rel3['applied']) && payStatus($db, $cand3) === 'PAID'
        && claimState($db, $log3)[0]['status'] === 'released'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A42-Q1CAND%' AND tipe_payment='qris'") === 3);

    // 2) Banyak baris ledger historis + klaim lama released tidak membersihkan.
    $pelB = $PELS[1]; $baseB = $BASES[1];
    $ledB1 = mkLedgerManual($db, $pelB, 'Q2UNJOINED1', $baseB, 90);
    mkPay($db, $pelB, 'Q2OLDNULL', $baseB, null, 'PAID');
    mkLedgerManual($db, $pelB, 'Q2OLDNULL', $baseB, 60);
    mkLedgerManual($db, $pelB, 'Q2UNJOINED2', $baseB, 30);
    $oldKey = hash('sha256', 'warganet' . "\0" . $ledB1 . "\0" . 'A42-Q2UNJOINED1');
    $db->query("INSERT INTO paylist_legacy_ambiguity (account,ledger_key,id_pembayaran,ledger_idtrx,id_pelanggan,base_amount,state,first_log_id,evidence_key,released_log_id,released_at) VALUES ('warganet','$oldKey',$ledB1,'A42-Q2UNJOINED1',$pelB,$baseB,'released',999999,'a42-bukti-lama',999999,NOW())");
    $candB1 = mkPay($db, $pelB, 'Q2CAND1', $baseB, 251);
    $logB1 = mkLog($db, 'Q2A', expNom($baseB, 251));
    $mB1 = paylist_match_notification($db, $logB1);
    $claimsB1 = claimState($db, $logB1);
    echo "match Q2A " . json_encode($mB1) . " claims=" . json_encode($claimsB1) . "\n";
    ck('Q2 tiga ledger historis: klaim per-event x 3 ledger, release lama global diabaikan',
        ($mB1['via'] ?? '') === 'manual-ledger' && payStatus($db, $candB1) === 'UNPAID'
        && count($claimsB1) === 3
        && count(array_filter($claimsB1, function ($c) { return $c['status'] === 'quarantined'; })) === 3);
    $oldRow = q1($db, "SELECT state,released_log_id,evidence_key FROM paylist_legacy_ambiguity WHERE ledger_idtrx='A42-Q2UNJOINED1'");
    ck('Q2 klaim lama asli terjaga tidak berubah',
        $oldRow['state'] === 'released' && (int)$oldRow['released_log_id'] === 999999 && $oldRow['evidence_key'] === 'a42-bukti-lama');
    $relB1 = paylist_manual_release($db, $logB1, 'a42-admin', 'bukti a42 88004200000011', $candB1, 'lainnya');
    $candB2 = mkPay($db, $pelB, 'Q2CAND2', $baseB, 252);
    $logB2 = mkLog($db, 'Q2B', expNom($baseB, 252));
    $mB2 = paylist_match_notification($db, $logB2);
    ck('Q2 sesudah lepas event pertama, event berikut 3 klaim baru tertahan',
        !empty($relB1['applied']) && payStatus($db, $candB1) === 'PAID'
        && count(array_filter(claimState($db, $logB1), function ($c) use ($candB1) { return $c['status'] === 'released' && (int)$c['payment_id'] === $candB1; })) === 3
        && ($mB2['via'] ?? '') === 'manual-ledger' && payStatus($db, $candB2) === 'UNPAID'
        && count(claimState($db, $logB2)) === 3
        && count(array_filter(claimState($db, $logB2), function ($c) { return $c['status'] === 'quarantined'; })) === 3);

    // 3) Berkode dikenal: harapan berbeda tidak false-hold; harapan sama menahan.
    $pelC = $PELS[2]; $baseC = $BASES[2];
    mkPay($db, $pelC, 'Q3OLD', $baseC, 111, 'PAID');
    mkLedgerManual($db, $pelC, 'Q3OLD', $baseC, 45);
    $candC = mkPay($db, $pelC, 'Q3CAND', $baseC, 253);
    $logC = mkLog($db, 'Q3A', expNom($baseC, 253));
    $mC = paylist_match_notification($db, $logC);
    $apC = ($mC['status'] ?? '') === 'matched' ? paylist_apply_payment($db, $logC) : ['applied' => false];
    echo "known-code diff " . json_encode($mC) . " " . json_encode($apC) . "\n";
    ck('Q3 berkode dikenal harapan berbeda: tidak false-hold, lunas, tanpa klaim karantina',
        !empty($apC['applied']) && payStatus($db, $candC) === 'PAID' && count(claimState($db, $logC)) === 0);
    $pelD = $PELS[3]; $baseD = $BASES[3];
    mkPay($db, $pelD, 'Q4OLD', $baseD, 251, 'PAID');
    mkLedgerManual($db, $pelD, 'Q4OLD', $baseD, 45);
    $candD = mkPay($db, $pelD, 'Q4CAND', $baseD, 251);
    $logD = mkLog($db, 'Q4A', expNom($baseD, 251));
    $mD = paylist_match_notification($db, $logD);
    ck('Q4 berkode dikenal harapan sama persis: karantina nominal-harapan permanen',
        ($mD['via'] ?? '') === 'manual-ledger' && payStatus($db, $candD) === 'UNPAID'
        && count(claimState($db, $logD)) === 1
        && claimState($db, $logD)[0]['ambiguity_class'] === 'nominal-harapan-payment-manual');

    // 4) Apply langsung (matcher dilewati): penegak apply menahan + klaim.
    $pelE = $PELS[4]; $baseE = $BASES[4];
    mkLedgerManual($db, $pelE, 'Q5UNJOINED', $baseE, 20);
    $candE = mkPay($db, $pelE, 'Q5CAND', $baseE, 251);
    $logE = mkLog($db, 'Q5A', expNom($baseE, 251), ['status' => 'matched', 'mpel' => $pelE, 'mpay' => $candE]);
    $apE = paylist_apply_payment($db, $logE);
    echo "apply bypass " . json_encode($apE) . "\n";
    ck('Q5 apply langsung tertahan karantina + klaim durable sesudah rollback',
        empty($apE['applied']) && payStatus($db, $candE) === 'UNPAID'
        && count(claimState($db, $logE)) === 1 && claimState($db, $logE)[0]['status'] === 'quarantined');
    $relE = paylist_manual_release($db, $logE, 'a42-admin', 'bukti a42 88004200000021', $candE, 'lainnya');
    ck('Q5 lepas berbukti sesudah apply tertahan lunas',
        !empty($relE['applied']) && payStatus($db, $candE) === 'PAID'
        && claimState($db, $logE)[0]['status'] === 'released');

    // 5) Ambigu dua kandidat: karantina pelanggan+dasar, force-match kandidat sah.
    $pelF = $PELS[5]; $pelG = $PELS[6]; $baseF = $BASES[5];
    mkLedgerManual($db, $pelF, 'Q6UNJOINED', $baseF, 35);
    $candF = mkPay($db, $pelF, 'Q6CANDF', $baseF, 251);
    $candG = mkPay($db, $pelG, 'Q6CANDG', $baseF, 251);
    $logF = mkLog($db, 'Q6A', expNom($baseF, 251));
    $mF = paylist_match_notification($db, $logF);
    echo "ambiguous Q6 " . json_encode($mF) . "\n";
    ck('Q6 ambigu dua kandidat dikarantina per-log, nol settlement',
        ($mF['via'] ?? '') === 'manual-ledger' && (int)($mF['candidates'] ?? 0) === 2
        && payStatus($db, $candF) === 'UNPAID' && payStatus($db, $candG) === 'UNPAID'
        && count(claimState($db, $logF)) === 1);
    $fm = paylist_force_match($db, $logF, 'a42-admin', 'bukti a42 88004200000031', $candG, 'lainnya');
    echo "force-match Q6G " . json_encode($fm) . "\n";
    ck('Q6 force-match kandidat sah persis lunas, klaim released terikat invoice itu',
        !empty($fm['applied']) && payStatus($db, $candG) === 'PAID' && payStatus($db, $candF) === 'UNPAID'
        && claimState($db, $logF)[0]['status'] === 'released'
        && (int)claimState($db, $logF)[0]['payment_id'] === $candG);

    // 6) Release konkuren vs match baru.
    $pelH = $PELS[7]; $baseH = $BASES[6];
    mkLedgerManual($db, $pelH, 'Q7UNJOINED', $baseH, 50);
    $candH1 = mkPay($db, $pelH, 'Q7CAND1', $baseH, 251);
    $logH1 = mkLog($db, 'Q7A', expNom($baseH, 251));
    paylist_match_notification($db, $logH1);
    $candH2 = mkPay($db, $pelH, 'Q7CAND2', $baseH, 252);
    $logH2 = mkLog($db, 'Q7B', expNom($baseH, 252));
    file_put_contents('/tmp/a42-release.php', "<?php\nrequire '/var/www/html/db_config.php';\nrequire_once '/var/www/html/paylist/paylist_apply.php';\nrequire_once '/var/www/html/paylist/paylist_match.php';\n\$r=paylist_manual_release(\$conn,(int)\$argv[1],'a42-admin',\$argv[3],(int)\$argv[2],'lainnya');\necho json_encode(\$r).\"\\n\";\n");
    file_put_contents('/tmp/a42-match.php', "<?php\nrequire '/var/www/html/db_config.php';\nrequire_once '/var/www/html/paylist/paylist_apply.php';\nrequire_once '/var/www/html/paylist/paylist_match.php';\n\$r=paylist_match_notification(\$conn,(int)\$argv[1]);\necho json_encode(\$r).\"\\n\";\nif((\$r['status']??'')==='matched'){ \$a=paylist_apply_payment(\$conn,(int)\$argv[1]); echo json_encode(\$a).\"\\n\"; }\n");
    $h1 = spawnBg('php /tmp/a42-release.php ' . $logH1 . ' ' . $candH1 . ' ' . escapeshellarg('bukti a42 88004200000041'));
    $h2 = spawnBg('php /tmp/a42-match.php ' . $logH2);
    [$rc1, $o1] = waitBg($h1); [$rc2, $o2] = waitBg($h2);
    echo "conc release $o1 conc match $o2\n";
    ck('Q7 release konkuren vs match baru: pertama lunas sekali, baru tetap tertahan',
        payStatus($db, $candH1) === 'PAID' && payStatus($db, $candH2) === 'UNPAID'
        && logRow($db, $logH2)['match_status'] === 'logged' && empty(logRow($db, $logH2)['applied_at'])
        && claimState($db, $logH1)[0]['status'] === 'released'
        && claimState($db, $logH2)[0]['status'] === 'quarantined'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A42-Q7CAND%'") === 1);
    hasil('QUARANTINE');
}
if ($mode === 'operation') {
    $pel = $PELS[8]; $pelOther = $PELS[9]; $base = $BASES[7];
    $p1 = mkPay($db, $pel, 'OP1', $base, 251);
    $p2 = mkPay($db, $pel, 'OP2', $base, 252);
    [$c1] = manual('a42-finance', $pel, $p1, 'a42-op-0001');
    $hash1 = hash('sha256', 'a42-op-0001');
    $opRow = q1($db, "SELECT * FROM paylist_manual_operations WHERE operation_key_hash='$hash1'");
    echo "op row " . json_encode($opRow) . "\n";
    ck('OP settle + hash tersimpan, kunci mentah tidak ada di baris/result_json',
        $c1 === 200 && payStatus($db, $p1) === 'PAID' && $opRow
        && $opRow['operation_key_hash'] === $hash1 && !isset($opRow['operation_key'])
        && strpos(json_encode($opRow), 'a42-op-0001') === false
        && (string)$opRow['account'] === 'warganet' && (int)$opRow['id_pelanggan'] === $pel);
    [$c2, $o2] = manual('a42-finance', $pel, $p1, 'a42-op-0001');
    ck('OP replay sah hasil lama, invoice berikut utuh',
        $c2 === 200 && strpos($o2, '"replay":true') !== false && payStatus($db, $p2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A42-OP%'") === 1);
    // Reassignment sesudah settled: invoice dipindah pelanggan lain.
    $db->query("UPDATE payment SET id_pelanggan=$pelOther WHERE id=$p1");
    [$c3, $o3] = manual('a42-finance', $pelOther, $p1, 'a42-op-0001');
    ck('OP replay sesudah invoice reassignment ditolak 409 (bukan hasil lama)',
        $c3 === 409 && strpos($o3, '"replay":true') === false
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A42-OP%'") === 1
        && q1($db, "SELECT state FROM paylist_manual_operations WHERE operation_key_hash='$hash1'")['state'] === 'settled');
    $db->query("UPDATE payment SET id_pelanggan=$pel WHERE id=$p1");
    [$c4] = manual('a42-finance', $pel, $p2, 'a42-op-0001');
    ck('OP kunci sama invoice lain 409', $c4 === 409 && payStatus($db, $p2) === 'UNPAID');
    // Bound + reassignment sebelum settlement.
    $pelB = $PELS[10]; $baseB = $BASES[8];
    $p3 = mkPay($db, $pelB, 'OP3', $baseB, 251);
    $hashB = hash('sha256', 'a42-op-bound1');
    $db->query("INSERT INTO paylist_manual_operations (operation_key_hash,account,actor,payment_id,id_pelanggan,state) VALUES ('$hashB','warganet','a42-finance',$p3,$pelB,'bound')");
    $db->query("UPDATE payment SET id_pelanggan=$pelOther WHERE id=$p3");
    [$c5] = manual('a42-finance', $pelOther, $p3, 'a42-op-bound1');
    ck('OP bound reassignment sebelum settle 409, invoice utuh, binding utuh',
        $c5 === 409 && payStatus($db, $p3) === 'UNPAID'
        && q1($db, "SELECT state FROM paylist_manual_operations WHERE operation_key_hash='$hashB'")['state'] === 'bound'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A42-OP3'") === 0);
    $db->query("UPDATE payment SET id_pelanggan=$pelB WHERE id=$p3");
    [$c6] = manual('a42-finance', $pelB, $p3, 'a42-op-bound1');
    ck('OP bound pelanggan asal kembali: settle invoice terikat',
        $c6 === 200 && payStatus($db, $p3) === 'PAID');
    // Ganti akun: bound + settled akun lain.
    $pelC = $PELS[11]; $baseC = $BASES[9];
    $p4 = mkPay($db, $pelC, 'OP4', $baseC, 251);
    $hashC = hash('sha256', 'a42-op-acct1');
    $db->query("INSERT INTO paylist_manual_operations (operation_key_hash,account,actor,payment_id,id_pelanggan,state) VALUES ('$hashC','a42-akun-lain','a42-finance',$p4,$pelC,'bound')");
    [$c7] = manual('a42-finance', $pelC, $p4, 'a42-op-acct1');
    ck('OP bound akun lain 409, tidak ada binding kedua, invoice utuh',
        $c7 === 409 && payStatus($db, $p4) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM paylist_manual_operations WHERE operation_key_hash='$hashC'") === 1
        && q1($db, "SELECT account FROM paylist_manual_operations WHERE operation_key_hash='$hashC'")['account'] === 'a42-akun-lain');
    $p5 = mkPay($db, $pelC, 'OP5', $baseC, 252);
    $hashD = hash('sha256', 'a42-op-acct2');
    $db->query("INSERT INTO paylist_manual_operations (operation_key_hash,account,actor,payment_id,id_pelanggan,state,result_code,result_json) VALUES ('$hashD','a42-akun-lain','a42-finance',$p5,$pelC,'settled',200,'{\"success\":true}')");
    [$c8, $o8] = manual('a42-finance', $pelC, $p5, 'a42-op-acct2');
    ck('OP settled akun lain replay ditolak 409 (bukan sukses lama)',
        $c8 === 409 && strpos($o8, '"replay":true') === false && payStatus($db, $p5) === 'UNPAID');
    hasil('OPERATION');
}
if ($mode === 'nulllock') {
    file_put_contents('/tmp/a42-apply.php', "<?php\nrequire '/var/www/html/db_config.php';\nrequire_once '/var/www/html/paylist/paylist_apply.php';\nrequire_once '/var/www/html/paylist/paylist_match.php';\n\$a=paylist_apply_payment(\$conn,(int)\$argv[1]);\necho json_encode(\$a).\"\\n\";\n");
    // Manual-first sekuensial lintas nominal.
    $pel = $PELS[12]; $base = $BASES[10];
    $payNull = mkPay($db, $pel, 'NL1NULL', $base, null);
    $candAuto = mkPay($db, $pel, 'NL1AUTO', $base, 251);
    [$c1] = manual('a42-finance', $pel, $payNull, 'a42-nl-0001');
    $log1 = mkLog($db, 'NL1', expNom($base, 251));
    $m1 = paylist_match_notification($db, $log1);
    ck('NL manual-first NULL: event nominal berbeda tertahan, invoice auto utuh',
        $c1 === 200 && payStatus($db, $payNull) === 'PAID'
        && ($m1['via'] ?? '') === 'manual-ledger' && payStatus($db, $candAuto) === 'UNPAID');
    $log1b = mkLog($db, 'NL1B', expNom($base, 251), ['status' => 'matched', 'mpel' => $pel, 'mpay' => $candAuto]);
    $ap1b = paylist_apply_payment($db, $log1b);
    ck('NL manual-first apply langsung nominal berbeda tertahan',
        empty($ap1b['applied']) && payStatus($db, $candAuto) === 'UNPAID'
        && count(claimState($db, $log1b)) >= 1);
    // Auto-first sekuensial lintas nominal.
    $pelB = $PELS[13]; $baseB = $BASES[11];
    $candB = mkPay($db, $pelB, 'NL2AUTO', $baseB, 251);
    $logB = mkLog($db, 'NL2', expNom($baseB, 251));
    paylist_match_notification($db, $logB);
    $apB = paylist_apply_payment($db, $logB);
    $payNullB = mkPay($db, $pelB, 'NL2NULL', $baseB, null);
    [$cB] = manual('a42-finance', $pelB, $payNullB, 'a42-nl-0002');
    [$cB2, $oB2] = manual('a42-finance', $pelB, $payNullB, 'a42-nl-0002');
    ck('NL auto-first: manual NULL nominal berbeda 409 + replay tolak, satu ledger',
        !empty($apB['applied']) && $cB === 409 && $cB2 === 409
        && strpos($oB2, '"replay":true') !== false && payStatus($db, $payNullB) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelB AND CAST(tagihan AS DECIMAL)=$baseB") === 1
        && (int)q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pelB")['masa_aktif'] === 30);
    // Konkuren manual NULL vs apply auto nominal berbeda.
    $pelC = $PELS[14]; $baseC = $BASES[12];
    $payNullC = mkPay($db, $pelC, 'NL3NULL', $baseC, null);
    $candC = mkPay($db, $pelC, 'NL3AUTO', $baseC, 252);
    $logC = mkLog($db, 'NL3', expNom($baseC, 252));
    $mC = paylist_match_notification($db, $logC);
    echo "NL3 match " . json_encode($mC) . "\n";
    $hM = spawnBg('php /tmp/a42-runner-wg.php POST a42-finance valid ' . $pelC . ' ' . $payNullC . ' a42-nl-0003');
    $hA = spawnBg('php /tmp/a42-apply.php ' . $logC);
    [$rcM, $oM] = waitBg($hM); [$rcA, $oA] = waitBg($hA);
    echo "NL3 manual $oM auto $oA\n";
    $paidC = (payStatus($db, $payNullC) === 'PAID' ? 1 : 0) + (payStatus($db, $candC) === 'PAID' ? 1 : 0);
    $opC = q1($db, "SELECT state FROM paylist_manual_operations WHERE operation_key_hash='" . hash('sha256', 'a42-nl-0003') . "'");
    ck('NL konkuren lintas nominal: tepat satu settlement, kalah tercatat durable',
        $paidC === 1
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelC AND CAST(tagihan AS DECIMAL)=$baseC") === 1
        && (int)q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pelC")['masa_aktif'] === 30
        && in_array($opC['state'] ?? '', ['settled', 'rejected'], true));
    // Holder manual commit selagi apply menunggu kunci pelanggan.
    $pelD = $PELS[15]; $baseD = $BASES[13];
    $payNullD = mkPay($db, $pelD, 'NL4NULL', $baseD, null);
    $candD = mkPay($db, $pelD, 'NL4AUTO', $baseD, 251);
    $logD = mkLog($db, 'NL4', expNom($baseD, 251));
    paylist_match_notification($db, $logD);
    file_put_contents('/tmp/a42-holder-manual.php', "<?php\nrequire '/var/www/html/db_config.php';\n\$db=\$conn; [\$pel,\$pay,\$base]=[(int)\$argv[1],(int)\$argv[2],(int)\$argv[3]]; \$idtrx=\$argv[4] ?? 'A42-NL4NULL';\n\$db->begin_transaction();\n\$s=\$db->prepare('SELECT id_pelanggan FROM pelanggan WHERE id_pelanggan=? FOR UPDATE'); \$s->bind_param('i',\$pel); \$s->execute(); \$s->get_result()->fetch_assoc(); \$s->close();\n\$db->query(\"UPDATE payment SET status='PAID', metode='manual' WHERE id=\$pay\");\n\$db->query(\"INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('\$idtrx',\$pel,'A42 Test','A42-Profile','\$base',CURDATE(),'manual')\");\necho \"HOLDER-MANUAL-LOCKED\\n\"; sleep(2); \$db->commit(); echo \"HOLDER-MANUAL-COMMIT\\n\";\n");
    $hH = spawnBg('php /tmp/a42-holder-manual.php ' . $pelD . ' ' . $payNullD . ' ' . $baseD);
    usleep(500000);
    $t0 = microtime(true);
    $apD = paylist_apply_payment($db, $logD);
    $dtD = microtime(true) - $t0;
    [$rcH, $oH] = waitBg($hH);
    echo "holder $oH apply " . json_encode($apD) . " dt=$dtD\n";
    ck('NL holder manual-first: apply menunggu kunci pelanggan lalu baca segar menahan',
        empty($apD['applied']) && payStatus($db, $candD) === 'UNPAID' && $dtD >= 1.0
        && qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=" . expNom($baseD, 251) . " AND idtrx='A42-NL4AUTO'") === 0
        && count(claimState($db, $logD)) >= 1
        && strpos((string)logRow($db, $logD)['apply_note'], 'baca segar sesudah kunci pelanggan') !== false);
    // Holder auto commit selagi manual menunggu kunci pelanggan.
    $pelE = $PELS[16]; $baseE = $BASES[14];
    $candE = mkPay($db, $pelE, 'NL5AUTO', $baseE, 251);
    $payNullE = mkPay($db, $pelE, 'NL5NULL', $baseE, null);
    file_put_contents('/tmp/a42-holder-auto.php', "<?php\nrequire '/var/www/html/db_config.php';\n\$db=\$conn; [\$pel,\$pay,\$base,\$amt]=[(int)\$argv[1],(int)\$argv[2],(int)\$argv[3],(int)\$argv[4]];\n\$db->begin_transaction();\n\$s=\$db->prepare('SELECT id_pelanggan FROM pelanggan WHERE id_pelanggan=? FOR UPDATE'); \$s->bind_param('i',\$pel); \$s->execute(); \$s->get_result()->fetch_assoc(); \$s->close();\n\$db->query(\"UPDATE payment SET status='PAID', metode='qris' WHERE id=\$pay\");\n\$db->query(\"INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('A42-NL5AUTO',\$pel,'A42 Test','A42-Profile','\$base',NOW(),'qris')\");\n\$fp=hash('sha256','a42-holder-auto');\n\$db->query(\"INSERT INTO paylist_spent_claims (account,amount,identity_key,receipt_ref,fingerprint_hash,log_id,payment_id,idtrx) VALUES ('warganet',\$amt,'ref:a42-holder-e','a42-holder-e','\$fp',0,\$pay,'A42-NL5AUTO')\");\necho \"HOLDER-AUTO-LOCKED\\n\"; sleep(2); \$db->commit(); echo \"HOLDER-AUTO-COMMIT\\n\";\n");
    $hH2 = spawnBg('php /tmp/a42-holder-auto.php ' . $pelE . ' ' . $candE . ' ' . $baseE . ' ' . expNom($baseE, 251));
    usleep(500000);
    $hMan = spawnBg('php /tmp/a42-runner-wg.php POST a42-finance valid ' . $pelE . ' ' . $payNullE . ' a42-nl-0005');
    [$rcH2, $oH2] = waitBg($hH2);
    [$rcMan, $oMan] = waitBg($hMan);
    echo "holder auto $oH2 manual $oMan\n";
    preg_match('/CODE=(\d+)/', $oMan, $mm);
    ck('NL holder auto-first: manual menunggu kunci pelanggan lalu cek segar 409',
        (int)($mm[1] ?? 0) === 409 && payStatus($db, $payNullE) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelE AND CAST(tagihan AS DECIMAL)=$baseE") === 1
        && q1($db, "SELECT state FROM paylist_manual_operations WHERE operation_key_hash='" . hash('sha256', 'a42-nl-0005') . "'")['state'] === 'rejected');
    // Unit baca segar vs snapshot: snapshot transaksi dibuka
    // SEBELUM holder manual commit; pindai biasa (snapshot) tidak
    // melihat ledger baru, locking read sesudah kunci pelanggan
    // melihatnya. Ini bukti mekanisme fresh-read itu sendiri.
    $pelG = $PELS[18]; $baseG = $BASES[16];
    $payNullG = mkPay($db, $pelG, 'NL7NULL', $baseG, null);
    $candG = mkPay($db, $pelG, 'NL7AUTO', $baseG, 251);
    $logG = mkLog($db, 'NL7', expNom($baseG, 251));
    $hH3 = spawnBg('php /tmp/a42-holder-manual.php ' . $pelG . ' ' . $payNullG . ' ' . $baseG . ' A42-NL7NULL');
    usleep(500000);
    $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $db->begin_transaction();
    $snapCount = qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelG AND tipe_payment='manual'");
    $plainHold = paylist_manual_ledger_hold($db, expNom($baseG, 251), $pelG, $baseG, 'A42-NL7AUTO', $logG);
    $t0G = microtime(true);
    $selPelG = $db->prepare('SELECT id_pelanggan FROM pelanggan WHERE id_pelanggan=? FOR UPDATE');
    $selPelG->bind_param('i', $pelG); $selPelG->execute(); $selPelG->get_result()->fetch_assoc(); $selPelG->close();
    $dtG = microtime(true) - $t0G;
    $freshHold = paylist_legacy_fresh_hold($db, expNom($baseG, 251), $pelG, $baseG, 'A42-NL7AUTO', $logG);
    $db->rollback();
    [$rcH3, $oH3] = waitBg($hH3);
    echo "fresh-unit snapshot=$snapCount plain=" . json_encode($plainHold) . " fresh=" . json_encode($freshHold) . " dt=$dtG holder=$oH3\n";
    ck('NL unit fresh-read: snapshot buta, locking read sesudah kunci pelanggan melihat ledger manual baru',
        $snapCount === 0 && $plainHold === null && $freshHold !== null
        && ($freshHold['match_kind'] ?? '') === 'pelanggan+dasar-kode-null' && $dtG >= 1.0
        && payStatus($db, $candG) === 'UNPAID');
    // Klaim karantina unit ikut rollback transaksi uji.
    // Nominal sama sanity (jalur lama tetap).
    $pelF = $PELS[17]; $baseF = $BASES[15];
    $payF = mkPay($db, $pelF, 'NL6MAN', $baseF, 251);
    $candF = mkPay($db, $pelF, 'NL6AUTO', $baseF, 251);
    [$cF] = manual('a42-finance', $pelF, $payF, 'a42-nl-0006');
    $logF = mkLog($db, 'NL6', expNom($baseF, 251));
    $mF = paylist_match_notification($db, $logF);
    ck('NL nominal sama manual-first event tetap tertahan',
        $cF === 200 && !empty($mF['suspected']) && payStatus($db, $candF) === 'UNPAID');
    hasil('NULLLOCK');
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture payment 0', qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A42-%'") === 0);
    ck('cleanup fixture log 0', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A42-%'") === 0);
    ck('cleanup fixture pelanggan 0', qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0);
    ck('cleanup karantina/operasi fixture 0',
        qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0
        && qn($db, "SELECT COUNT(*) n FROM paylist_manual_operations WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0
        && qn($db, "SELECT COUNT(*) n FROM paylist_legacy_ambiguity WHERE ledger_idtrx LIKE 'A42-%'") === 0);
    ck('cleanup outbox fixture 0', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE payload LIKE '%A42%'") === 0);
    ck('918/919/920 tetap logged', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL") === 3);
    $awal = json_decode((string)@file_get_contents('/tmp/a42-nonfixture.json'), true);
    $akhir = nonfixtureState($db);
    echo "nonfixture awal=" . json_encode($awal) . " akhir=" . json_encode($akhir) . "\n";
    ck('klaim nonfixture + klaim lama + 918 tidak berubah (hash)', $awal === $akhir);
    hasil('CLEANUP');
}
echo "mode tidak dikenal: $mode\n"; exit(2);
