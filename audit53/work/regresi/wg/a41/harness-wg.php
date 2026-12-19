<?php
// Harness Audit41 warganet staging, disesuaikan audit43 ke skema
// audit42 (operation_key_hash SHA-256, kolom mentah di-drop;
// karantina per-event). Fixture A41 saja; cleanup
// kepemilikan eksplisit (idtrx/dedupe/operation_key A41) + assert
// klaim nonfixture & log 918/919/920 tidak berubah.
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
$PELS = range(999999820, 999999801);
$BASES = [];
for ($i = 0; $i < 30; $i++) $BASES[] = 1910000 + $i * 10000;
function nonfixtureClaims($db) {
    $r = q1($db, "SELECT COUNT(*) n, COALESCE(SUM(CRC32(CONCAT(account,':',amount,':',identity_key,':',log_id))),0) crc FROM paylist_spent_claims WHERE (idtrx IS NULL OR idtrx NOT LIKE 'A41-%') AND identity_key NOT LIKE 'manual:%a41%'");
    return [(int)$r['n'], (string)$r['crc']];
}
function cleanAll($db) {
    global $PELS, $BASES;
    $pelList = implode(',', $PELS);
    $ids = []; $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A41-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    // Klaim fixture saja: idtrx A41 / payment fixture / log fixture.
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A41-%'");
    if ($ids) { $il = implode(',', $ids);
        $db->query("DELETE FROM paylist_spent_claims WHERE log_id IN ($il)");
        foreach (['paylist_effect_failed_log','paylist_receipt_claims','paylist_evidence_watch','paylist_evidence_bindings','paylist_manual_releases'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_effect_outbox WHERE source='qris' AND log_id IN ($il)");
    }
    $db->query("DELETE FROM paylist_manual_releases WHERE evidence_key LIKE '%a41%' OR payment_id IN (SELECT id FROM payment WHERE idtrx LIKE 'A41-%')");
    $db->query("DELETE FROM paylist_legacy_ambiguity WHERE ledger_idtrx LIKE 'A41-%'");
    $db->query("DELETE FROM paylist_manual_operations WHERE actor LIKE 'a41-%'");
    $db->query("DELETE FROM paylist_legacy_quarantine_claims WHERE payment_id IN (SELECT id FROM payment WHERE idtrx LIKE 'A41-%')");
    if ($ids) { $il2 = implode(',', $ids); $db->query("DELETE FROM paylist_legacy_quarantine_claims WHERE log_id IN ($il2)"); }
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A41%' OR log_id IN (SELECT id FROM payment WHERE idtrx LIKE 'A41-%')");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE router LIKE 'A41-%' OR id_pelanggan IN ($pelList)");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A41-%'");
    $db->query("DELETE FROM pemasukan_hotspot WHERE idtrx LIKE 'A41-%'");
    $db->query("DELETE FROM saldo_history WHERE username LIKE 'A41%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A41-%'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A41-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN ($pelList)");
    $db->query("DELETE FROM mitra WHERE nama_mitra LIKE 'A41%'");
    $db->query("DELETE FROM router WHERE router LIKE 'A41-%'");
    $db->query("DELETE FROM users WHERE username LIKE 'a41-%'");
    foreach ($BASES as $b) foreach ([251,252,253,254,255,111] as $k) {
        $a = expNom($b, $k);
        $db->query("DELETE FROM paylist_spent_amount_locks WHERE amount IN ($a,$b)");
    }
    $db->query("DELETE FROM paylist_spent_amount_locks WHERE amount BETWEEN 1900000 AND 2300000");
    $db->query("DROP TABLE IF EXISTS a41_outbox_mig_test");
}
function mkPel($db, $pel, $router = 'A41-R1', $hp = '') {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A41 Test','A41-Profile','','$hp','a41-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A41-fixture',0,'UNPAID',0,'$router','0')");
    if ($db->error) echo "mkPel err {$db->error}\n";
}
function mkPay($db, $pel, $suf, $base, $kode, $status = 'UNPAID', $layanan = 'A41-Profile') {
    $kodeSql = $kode === null ? 'NULL' : (int)$kode;
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A41-$suf','$pel','A41 Test','$layanan',$base,'$status',$kodeSql,NOW())");
    if ($db->error) echo "mkPay err {$db->error}\n";
    return (int)$db->insert_id;
}
function mkLedgerManual($db, $pel, $suf, $base, $daysAgo) {
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('A41-$suf',$pel,'A41 Test','A41-Profile','$base',DATE_SUB(CURDATE(),INTERVAL $daysAgo DAY),'manual')");
    if ($db->error) echo "mkLedger err {$db->error}\n";
    return (int)$db->insert_id;
}
function mkLog($db, $suf, $amount, $o = []) {
    $status = $o['status'] ?? 'logged';
    $mpel = isset($o['mpel']) ? (int)$o['mpel'] : 'NULL';
    $mpay = isset($o['mpay']) ? (int)$o['mpay'] : 'NULL';
    $text = $db->real_escape_string($o['text'] ?? ('Rp' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution. A41' . $suf));
    $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('A41','com.gopay.merchant',$amount,'GoPay Merchant','$text',NOW(),'A41-LOG$suf','$status',$mpel,$mpay,'{}')");
    if ($db->error) echo "mkLog err {$db->error}\n";
    $id = (int)$db->insert_id; echo "log $suf id=$id amount=$amount\n"; return $id;
}
function payStatus($db, $id) { $r = q1($db, "SELECT status FROM payment WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function logRow($db, $id) { return q1($db, "SELECT * FROM paylist_log WHERE id=" . (int)$id); }
function manual($user, $pel, $payId, $opKey, $method = 'POST', $csrf = 'valid') {
    $cmd = 'php /tmp/a41-runner-wg.php ' . escapeshellarg($method) . ' ' . escapeshellarg($user)
         . ' ' . escapeshellarg($csrf) . ' ' . escapeshellarg((string)$pel)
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
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "918logged=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox")
       . " prov=" . qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_provisioning")
       . " claims=" . qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims")
       . " nonfixture=" . json_encode(nonfixtureClaims($db)) . "\n";
    echo "fixture payment=" . qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A41-%'")
       . " log=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A41-%'")
       . " pemasukan=" . qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A41-%'")
       . " pelanggan=" . qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")")
       . " ops=" . qn($db, "SELECT COUNT(*) n FROM paylist_manual_operations WHERE actor LIKE 'a41-%'")
       . " amb=" . qn($db, "SELECT COUNT(*) n FROM paylist_legacy_ambiguity WHERE ledger_idtrx LIKE 'A41-%'") . "\n";
    // Cakupan legacy nyata per kelas (tanpa data pribadi).
    $q = "SELECT COUNT(*) n FROM pemasukan m LEFT JOIN payment p ON p.idtrx=m.idtrx WHERE m.tipe_payment='manual' AND m.tanggal_pembayaran < DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND (p.id IS NULL OR p.kode_unik IS NULL) AND m.idtrx NOT LIKE 'A41-%'";
    $q2 = "SELECT COUNT(*) n FROM pemasukan m LEFT JOIN payment p ON p.idtrx=m.idtrx WHERE m.tipe_payment='manual' AND m.tanggal_pembayaran < DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND p.id IS NOT NULL AND p.kode_unik IS NOT NULL AND m.idtrx NOT LIKE 'A41-%'";
    echo "legacy_nyata_null_tanpajoin=" . qn($db, $q) . " legacy_nyata_turunan=" . qn($db, $q2) . "\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    $db->query("INSERT INTO router (router,host,user,password) VALUES ('A41-R1','127.0.0.1','a41','a41'),('A41-R2','127.0.0.1','a41','a41')");
    foreach ($PELS as $p) mkPel($db, $p);
    $db->query("UPDATE pelanggan SET router='A41-R2' WHERE id_pelanggan IN ({$PELS[1]},{$PELS[3]})");
    $db->query("UPDATE pelanggan SET router='A41-UNKNOWN' WHERE id_pelanggan={$PELS[19]}");
    $db->query("INSERT INTO users (username,password,role,saldo) VALUES ('a41-finance','x','finance',0),('a41-operator','x','operator',0),('a41-admin','x','administrator',0)");
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    ck('setup tabel audit41 ada', qn($db, "SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('paylist_legacy_ambiguity','paylist_manual_operations')") === 2);
    file_put_contents('/tmp/a41-nonfixture.json', json_encode(nonfixtureClaims($db)));
    echo "nonfixture awal " . json_encode(nonfixtureClaims($db)) . "\n";
    hasil('SETUP');
}
if ($mode === 'legacy') {
    // A: kode-NULL joined, ledger -30 hari
    $pel = $PELS[0]; $base = $BASES[0];
    mkPay($db, $pel, 'LEG1OLD', $base, null, 'PAID');
    mkLedgerManual($db, $pel, 'LEG1OLD', $base, 30);
    $cand = mkPay($db, $pel, 'LEG1CAND', $base, 251);
    $amt = expNom($base, 251);
    $log = mkLog($db, 'LEG1', $amt);
    $m = paylist_match_notification($db, $log);
    echo "match LEG1 " . json_encode($m) . "\n";
    ck('legacy NULL: karantina sebelum settlement', ($m['via'] ?? '') === 'manual-ledger' && payStatus($db, $cand) === 'UNPAID');
    ck('legacy NULL: klaim karantina per-event durable quarantined (audit42)', qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims WHERE log_id=$log AND status='quarantined' AND account='warganet'") === 1);
    $m2 = paylist_match_notification($db, $log);
    ck('legacy NULL: rematch tetap karantina', ($m2['via'] ?? '') === 'manual-ledger' && payStatus($db, $cand) === 'UNPAID');
    $rel = paylist_manual_release($db, $log, 'a41-admin', 'bukti a41 88001122334455', $cand, 'lainnya');
    echo "release LEG1 " . json_encode($rel) . "\n";
    ck('legacy NULL: lepas berbukti atomik lunas sekali', !empty($rel['applied']) && payStatus($db, $cand) === 'PAID');
    ck('legacy NULL: klaim per-event released terikat invoice + release consumed', qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims WHERE log_id=$log AND status='released' AND payment_id=$cand") === 1
        && qn($db, "SELECT COUNT(*) n FROM paylist_manual_releases WHERE log_id=$log AND consumed_at IS NOT NULL") === 1);
    // Berulang sah: semantik audit42 per-event — tetap karantina
    // sampai bukti independen baru per pembayaran, lalu lunas.
    $cand2 = mkPay($db, $pel, 'LEG1CAND2', $base, 252);
    $log2 = mkLog($db, 'LEG1B', expNom($base, 252));
    $m3 = paylist_match_notification($db, $log2);
    echo "recurring " . json_encode($m3) . "\n";
    $tertahan = ($m3['via'] ?? '') === 'manual-ledger' && payStatus($db, $cand2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims WHERE log_id=$log2 AND status='quarantined'") === 1;
    $rel2 = paylist_manual_release($db, $log2, 'a41-admin', 'bukti a41 88001122334477', $cand2, 'lainnya');
    ck('legacy: berulang sah tetap karantina per-event, lepas bukti baru lunas', $tertahan && !empty($rel2['applied']) && payStatus($db, $cand2) === 'PAID');
    // B: tanpa join
    $pelB = $PELS[2]; $baseB = $BASES[1];
    mkLedgerManual($db, $pelB, 'LEG2UNJOINED', $baseB, 45);
    $candB = mkPay($db, $pelB, 'LEG2CAND', $baseB, 251);
    $logB = mkLog($db, 'LEG2', expNom($baseB, 251));
    $mB = paylist_match_notification($db, $logB);
    ck('legacy tanpa join: karantina per-event', ($mB['via'] ?? '') === 'manual-ledger' && payStatus($db, $candB) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims WHERE log_id=$logB AND status='quarantined'") === 1);
    // C: kode berubah (ledger joined kode 111, kandidat 253)
    $pelC = $PELS[4]; $baseC = $BASES[2];
    mkPay($db, $pelC, 'LEG3OLD', $baseC, 111, 'PAID');
    mkLedgerManual($db, $pelC, 'LEG3OLD', $baseC, 20);
    $candC = mkPay($db, $pelC, 'LEG3CAND', $baseC, 253);
    $logC = mkLog($db, 'LEG3', expNom($baseC, 253));
    $mC = paylist_match_notification($db, $logC);
    // Audit42: baris ter-join berkode berharapan berbeda tidak
    // false-hold (scope konservatif eksplisit) — lunas otomatis.
    $apC = ($mC['status'] ?? '') === 'matched' ? paylist_apply_payment($db, $logC) : ['applied' => false];
    echo "kode-berubah " . json_encode($mC) . " " . json_encode($apC) . "\n";
    ck('legacy kode berubah ter-join harapan berbeda: tidak false-hold, lunas, tanpa klaim karantina',
        !empty($apC['applied']) && payStatus($db, $candC) === 'PAID'
        && qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims WHERE log_id=$logC") === 0);
    // D: fee berubah — nominal event memakai fee lama 1%, kode kandidat
    // disesuaikan agar nominal harapan kini sama; dasar sama tetap ambigu.
    $pelD = $PELS[5]; $baseD = $BASES[3];
    mkLedgerManual($db, $pelD, 'LEG4UNJOINED', $baseD, 60);
    $amtD = $baseD + (int)ceil($baseD * 0.01) + 254;
    $kodeD = $amtD - $baseD - (int)ceil($baseD * 0.007);
    $candD = mkPay($db, $pelD, 'LEG4CAND', $baseD, $kodeD);
    $logD = mkLog($db, 'LEG4', $amtD);
    $mD = paylist_match_notification($db, $logD);
    ck('legacy fee berubah: karantina', ($mD['via'] ?? '') === 'manual-ledger' && payStatus($db, $candD) === 'UNPAID');
    // E: dua log berbeda konkuren, dasar sama, pembayaran asli berbeda
    $pelE = $PELS[6]; $baseE = $BASES[4];
    mkLedgerManual($db, $pelE, 'LEG5UNJOINED', $baseE, 90);
    $candE1 = mkPay($db, $pelE, 'LEG5CAND1', $baseE, 251);
    $candE2 = mkPay($db, $pelE, 'LEG5CAND2', $baseE, 252);
    $logE1 = mkLog($db, 'LEG5A', expNom($baseE, 251));
    $logE2 = mkLog($db, 'LEG5B', expNom($baseE, 252));
    file_put_contents('/tmp/a41-match.php', "<?php\nrequire '/var/www/html/db_config.php';\nrequire_once '/var/www/html/paylist/paylist_apply.php';\nrequire_once '/var/www/html/paylist/paylist_match.php';\n\$r=paylist_match_notification(\$conn,(int)\$argv[1]);\necho json_encode(\$r).\"\\n\";\nif((\$r['status']??'')==='matched'){ \$a=paylist_apply_payment(\$conn,(int)\$argv[1]); echo json_encode(\$a).\"\\n\"; }\n");
    $h1 = spawnBg('php /tmp/a41-match.php ' . $logE1);
    $h2 = spawnBg('php /tmp/a41-match.php ' . $logE2);
    [$rc1, $o1] = waitBg($h1); [$rc2, $o2] = waitBg($h2);
    echo "conc E1 $o1 conc E2 $o2\n";
    ck('legacy konkuren dua log: keduanya karantina per-event, nol settlement',
        payStatus($db, $candE1) === 'UNPAID' && payStatus($db, $candE2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims WHERE log_id IN ($logE1,$logE2) AND status='quarantined'") === 2);
    $relE = paylist_manual_release($db, $logE1, 'a41-admin', 'bukti a41 88001122334466', $candE1, 'lainnya');
    ck('legacy konkuren: lepas satu lunas', !empty($relE['applied']) && payStatus($db, $candE1) === 'PAID');
    $mE2 = paylist_match_notification($db, $logE2);
    $tertahanE2 = ($mE2['via'] ?? '') === 'manual-ledger' && payStatus($db, $candE2) === 'UNPAID';
    $relE2 = paylist_manual_release($db, $logE2, 'a41-admin', 'bukti a41 88001122334488', $candE2, 'lainnya');
    ck('legacy konkuren: kedua tetap karantina per-event, lepas bukti baru lunas',
        $tertahanE2 && !empty($relE2['applied']) && payStatus($db, $candE2) === 'PAID');
    // F: manual-first lalu event
    $pelF = $PELS[7]; $baseF = $BASES[5];
    $payF = mkPay($db, $pelF, 'MF1', $baseF, 251);
    $payF2 = mkPay($db, $pelF, 'MF2', $baseF, 251);
    [$codeF] = manual('a41-finance', $pelF, $payF, 'a41-mf-0001');
    ck('manual-first: manual lunas', $codeF === 200 && payStatus($db, $payF) === 'PAID');
    $logF = mkLog($db, 'MF', expNom($baseF, 251));
    $mF = paylist_match_notification($db, $logF);
    ck('manual-first: event sesudah manual tertahan, invoice berikut utuh',
        ($mF['suspected'] ?? false) && payStatus($db, $payF2) === 'UNPAID');
    hasil('LEGACY');
}
if ($mode === 'manual') {
    // Dua UNPAID + replay/response-loss
    $pel = $PELS[8]; $base = $BASES[6];
    $p1 = mkPay($db, $pel, 'MAN1', $base, 251);
    $p2 = mkPay($db, $pel, 'MAN2', $base, 252);
    [$c1, $o1] = manual('a41-finance', $pel, $p1, 'a41-man-0001');
    ck('manual dua UNPAID: invoice ditunjuk lunas', $c1 === 200 && payStatus($db, $p1) === 'PAID' && payStatus($db, $p2) === 'UNPAID');
    [$c2, $o2] = manual('a41-finance', $pel, $p1, 'a41-man-0001');
    ck('manual replay/response-loss: hasil lama, bukan invoice berikut',
        $c2 === 200 && strpos($o2, '"replay":true') !== false && payStatus($db, $p2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A41-MAN%'") === 1);
    [$c3] = manual('a41-finance', $pel, $p2, 'a41-man-0001');
    ck('manual operation_key invoice lain ditolak 409', $c3 === 409 && payStatus($db, $p2) === 'UNPAID');
    [$c4] = manual('a41-finance', $pel, '-', 'a41-man-0002');
    ck('manual tanpa payment_id 400 (tanpa tebakan tertua)', $c4 === 400 && payStatus($db, $p2) === 'UNPAID');
    [$c5] = manual('a41-finance', $pel, $p2, '-');
    ck('manual tanpa operation_key 400', $c5 === 400 && payStatus($db, $p2) ===  'UNPAID');
    [$c6] = manual('a41-operator', $pel, $p2, 'a41-man-0003');
    ck('manual operator 403 izin finance', $c6 === 403 && payStatus($db, $p2) === 'UNPAID');
    [$c7] = manual('a41-finance', $pel, $p2, 'a41-man-0004', 'GET');
    ck('manual GET 405', $c7 === 405);
    [$c8] = manual('a41-finance', $pel, $p2, 'a41-man-0005', 'POST', 'invalid');
    ck('manual CSRF invalid 403', $c8 === 403 && payStatus($db, $p2) === 'UNPAID');
    // Double submit konkuren operation sama
    $pelB = $PELS[9]; $baseB = $BASES[7];
    $q1 = mkPay($db, $pelB, 'DBL1', $baseB, 251);
    $q2 = mkPay($db, $pelB, 'DBL2', $baseB, 252);
    $cmd = 'php /tmp/a41-runner-wg.php POST a41-finance valid ' . $pelB . ' ' . $q1 . ' a41-dbl-0001';
    $h1 = spawnBg($cmd); $h2 = spawnBg($cmd);
    [$r1, $oo1] = waitBg($h1); [$r2, $oo2] = waitBg($h2);
    echo "dbl1 $oo1 dbl2 $oo2\n";
    ck('manual double submit konkuren: tepat satu ledger, invoice berikut utuh',
        payStatus($db, $q1) === 'PAID' && payStatus($db, $q2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A41-DBL1'") === 1
        && (int)q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pelB")['masa_aktif'] === 30);
    // Retry sesudah commit konkuren: operasi bound, auto melunasi dulu
    $pelC = $PELS[10]; $baseC = $BASES[8];
    $r1p = mkPay($db, $pelC, 'STALE1', $baseC, 251);
    $r2p = mkPay($db, $pelC, 'STALE2', $baseC, 252);
    $db->query("INSERT INTO paylist_manual_operations (operation_key_hash,account,actor,payment_id,id_pelanggan,state) VALUES ('" . hash('sha256', 'a41-stale-0001') . "','warganet','a41-finance',$r1p,$pelC,'bound')");
    $logC = mkLog($db, 'STALE', expNom($baseC, 251));
    $mC = paylist_match_notification($db, $logC);
    $apC = paylist_apply_payment($db, $logC);
    ck('stale setup: auto melunasi invoice terikat', !empty($apC['applied']) && payStatus($db, $r1p) === 'PAID');
    [$cStale, $oStale] = manual('a41-finance', $pelC, $r1p, 'a41-stale-0001');
    ck('manual retry sesudah commit konkuren: 409 basi tanpa retarget',
        $cStale === 409 && payStatus($db, $r2p) === 'UNPAID');
    [$cStale2, $oStale2] = manual('a41-finance', $pelC, $r1p, 'a41-stale-0001');
    ck('manual replay hasil tolak lama', $cStale2 === 409 && strpos($oStale2, '"replay":true') !== false && payStatus($db, $r2p) === 'UNPAID');
    // Auto-first, 601 detik, kode NULL
    $pelD = $PELS[11]; $baseD = $BASES[9];
    $s1 = mkPay($db, $pelD, 'AF1', $baseD, 251);
    $logD = mkLog($db, 'AF', expNom($baseD, 251));
    paylist_match_notification($db, $logD);
    $apD = paylist_apply_payment($db, $logD);
    $s2 = mkPay($db, $pelD, 'AF2', $baseD, 251);
    ck('auto-first setup lunas', !empty($apD['applied']));
    [$cAf] = manual('a41-finance', $pelD, $s2, 'a41-af-0001');
    ck('auto-first manual <600dtk 409 tanpa override', $cAf === 409 && payStatus($db, $s2) === 'UNPAID');
    $amtD = expNom($baseD, 251);
    $db->query("UPDATE paylist_spent_claims SET claimed_at = DATE_SUB(NOW(), INTERVAL 601 SECOND) WHERE amount=$amtD AND idtrx='A41-AF1'");
    [$cAf2] = manual('a41-finance', $pelD, $s2, 'a41-af-0001');
    ck('auto-first replay operasi tolak tetap 409 walau 601dtk', $cAf2 === 409 && payStatus($db, $s2) === 'UNPAID');
    [$cAf3, $oAf3] = manual('a41-finance', $pelD, $s2, 'a41-af-0002');
    ck('auto-first operasi baru sesudah 601dtk lunas exists-old', $cAf3 === 200 && payStatus($db, $s2) === 'PAID');
    $pelE = $PELS[12]; $baseE = $BASES[10];
    $t1 = mkPay($db, $pelE, 'NULL1', $baseE, null);
    $t2 = mkPay($db, $pelE, 'NULL2', $baseE, null);
    [$cN, $oN] = manual('a41-finance', $pelE, $t1, 'a41-null-0001');
    ck('manual kode NULL lunas invoice ditunjuk', $cN === 200 && payStatus($db, $t1) === 'PAID' && payStatus($db, $t2) === 'UNPAID');
    [$cN2, $oN2] = manual('a41-finance', $pelE, $t1, 'a41-null-0001');
    ck('manual kode NULL replay hasil lama (bukan invoice berikut)',
        $cN2 === 200 && strpos($oN2, '"replay":true') !== false && payStatus($db, $t2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A41-NULL%'") === 1);
    $tgl = q1($db, "SELECT tanggal_pembayaran FROM pemasukan WHERE idtrx='A41-NULL1'")['tanggal_pembayaran'];
    ck('manual tanggal Asia/Jakarta server', $tgl === paylist_tanggal_wib());
    // Scope dua router valid + router tak dikenal
    $pelR2 = $PELS[1]; $baseR = $BASES[11];
    $u1 = mkPay($db, $pelR2, 'R2-1', $baseR, 251);
    [$cR2, $oR2] = manual('a41-finance', $pelR2, $u1, 'a41-r2-0001');
    ck('scope finance installation-wide: router kedua valid lunas',
        $cR2 === 200 && payStatus($db, $u1) === 'PAID' && strpos($oR2, 'installation-wide-finance') !== false);
    $pelX = $PELS[19]; $baseX = $BASES[12];
    $u2 = mkPay($db, $pelX, 'RX-1', $baseX, 251);
    [$cX] = manual('a41-finance', $pelX, $u2, 'a41-rx-0001');
    ck('scope router di luar registry 404', $cX === 404 && payStatus($db, $u2) === 'UNPAID');
    hasil('MANUAL');
}
if ($mode === 'lockorder') {
    // fix1020: baris kunci nominal lahir bersamaan (holder commit lambat)
    $pel = $PELS[13]; $base = $BASES[13];
    $p1 = mkPay($db, $pel, 'LOCK1', $base, 251);
    $amt = expNom($base, 251);
    $log = mkLog($db, 'LOCK', $amt);
    paylist_match_notification($db, $log);
    file_put_contents('/tmp/a41-holder.php', "<?php\nrequire '/var/www/html/db_config.php';\n\$db=\$conn;\n\$db->begin_transaction();\n\$s=\$db->prepare(\"INSERT IGNORE INTO paylist_spent_amount_locks (account,amount) VALUES ('warganet',?)\");\n\$a=(int)\$argv[1]; \$s->bind_param('i',\$a); \$s->execute(); \$s->close();\n\$s=\$db->prepare(\"SELECT account FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=? FOR UPDATE\");\n\$s->bind_param('i',\$a); \$s->execute(); \$s->get_result()->fetch_assoc(); \$s->close();\necho \"HOLDER-LOCKED\\n\"; sleep(2); \$db->commit(); echo \"HOLDER-COMMIT\\n\";\n");
    file_put_contents('/tmp/a41-apply.php', "<?php\nrequire '/var/www/html/db_config.php';\nrequire_once '/var/www/html/paylist/paylist_apply.php';\nrequire_once '/var/www/html/paylist/paylist_match.php';\n\$a=paylist_apply_payment(\$conn,(int)\$argv[1]);\necho json_encode(\$a).\"\\n\";\n");
    $h = spawnBg('php /tmp/a41-holder.php ' . $amt);
    usleep(400000);
    $t0 = microtime(true);
    $ap = paylist_apply_payment($db, $log);
    $dt = microtime(true) - $t0;
    [$hrc, $hout] = waitBg($h);
    echo "holder $hout apply " . json_encode($ap) . " dt=$dt\n";
    ck('fix1020 kunci nominal lahir bersamaan: apply lunas tanpa 1020 macet',
        !empty($ap['applied']) && payStatus($db, $p1) === 'PAID' && $dt < 10);
    // Contention campuran manual vs auto nominal sama
    $pelB = $PELS[14]; $baseB = $BASES[14];
    $q1 = mkPay($db, $pelB, 'MIX1', $baseB, 251);
    $amtB = expNom($baseB, 251);
    $logB = mkLog($db, 'MIX', $amtB);
    $mB = paylist_match_notification($db, $logB);
    $q2 = mkPay($db, $pelB, 'MIX2', $baseB, 251);
    echo "mix match " . json_encode($mB) . " target=" . ($mB['payment'] ?? '-') . "\n";
    // Manual menunjuk q2 (invoice lain nominal sama), auto ke q1.
    $hM = spawnBg('php /tmp/a41-runner-wg.php POST a41-finance valid ' . $pelB . ' ' . $q2 . ' a41-mix-0001');
    $hA = spawnBg('php /tmp/a41-apply.php ' . $logB);
    [$rcM, $oM] = waitBg($hM); [$rcA, $oA] = waitBg($hA);
    echo "mix manual $oM mix auto $oA\n";
    $paid = (payStatus($db, $q1) === 'PAID' ? 1 : 0) + (payStatus($db, $q2) === 'PAID' ? 1 : 0);
    ck('contention campuran manual/auto: tepat satu settlement, tanpa retarget/ganda',
        $paid === 1 && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A41-MIX1','A41-MIX2')") === 1);
    // Pemulihan durable terbatas: yang kalah tercatat (409 operasi / apply_note)
    $loserNote = (string)(logRow($db, $logB)['apply_note'] ?? '');
    $opState = q1($db, "SELECT state FROM paylist_manual_operations WHERE operation_key_hash='" . hash('sha256', 'a41-mix-0001') . "'")['state'] ?? '';
    ck('contention campuran: kalah tercatat durable (operasi/apply_note)',
        in_array($opState, ['settled','rejected'], true) && ($loserNote !== '' || $opState === 'rejected'));
    hasil('LOCKORDER');
}
if ($mode === 'topup') {
    $db->query("INSERT INTO mitra (nama_mitra,no_hp,email,alamat,bank,no_rek,saldo,refcode) VALUES ('A41 Mitra','081299990041','a41@example.invalid','A41','A41','A41',100000,'A41REF')");
    // Sekuensial persis
    $mkTopup = function ($suf, $nominal) use ($db) {
        $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A41-$suf','081299990041','A41 Mitra','TopUp-Saldo',$nominal,'UNPAID',NULL,NOW())");
        $pid = (int)$db->insert_id;
        $log = mkLog($db, $suf, $nominal, ['status' => 'matched', 'mpay' => $pid, 'mpel' => 0]);
        return [$pid, $log];
    };
    [$tp1, $tl1] = $mkTopup('TOP1', 51041);
    $a1 = paylist_apply_payment($db, $tl1);
    ck('topup sekuensial 1 lunas', !empty($a1['applied']));
    [$tp2, $tl2] = $mkTopup('TOP2', 71041);
    $a2 = paylist_apply_payment($db, $tl2);
    $hist = $db->query("SELECT saldo_before,saldo_after,transaction_amount FROM saldo_history WHERE username='A41 Mitra' ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    echo "hist sekuensial " . json_encode($hist) . "\n";
    ck('topup riwayat sekuensial persis berantai',
        !empty($a2['applied']) && count($hist) === 2
        && (int)$hist[0]['saldo_before'] === 100000 && (int)$hist[0]['saldo_after'] === 151041
        && (int)$hist[1]['saldo_before'] === 151041 && (int)$hist[1]['saldo_after'] === 222082);
    // Konkuren dua kredit berbeda
    [$tp3, $tl3] = $mkTopup('TOP3', 31041);
    [$tp4, $tl4] = $mkTopup('TOP4', 41041);
    $h1 = spawnBg('php /tmp/a41-apply.php ' . $tl3);
    $h2 = spawnBg('php /tmp/a41-apply.php ' . $tl4);
    [$r1, $o1] = waitBg($h1); [$r2, $o2] = waitBg($h2);
    echo "top conc1 $o1 conc2 $o2\n";
    $saldo = (int)q1($db, "SELECT saldo FROM mitra WHERE nama_mitra='A41 Mitra'")['saldo'];
    $hist2 = $db->query("SELECT saldo_before,saldo_after,transaction_amount FROM saldo_history WHERE username='A41 Mitra' ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    echo "hist akhir saldo=$saldo " . json_encode($hist2) . "\n";
    $chain = count($hist2) === 4;
    for ($i = 1; $i < count($hist2); $i++) {
        if ((int)$hist2[$i]['saldo_before'] !== (int)$hist2[$i-1]['saldo_after']) $chain = false;
        if ((int)$hist2[$i]['saldo_after'] - (int)$hist2[$i]['saldo_before'] !== (int)$hist2[$i]['transaction_amount']) $chain = false;
    }
    ck('topup konkuren: kedua kredit masuk, saldo + riwayat berantai persis',
        $saldo === 294164 && $chain && payStatus($db, $tp3) === 'PAID' && payStatus($db, $tp4) === 'PAID');
    hasil('TOPUP');
}
if ($mode === 'source') {
    $numId = 42424241;
    paylist_effect_enqueue($db, $numId, 'wa', ['phone' => '081200000041', 'message' => 'A41 qris', 'source' => 'qris'], 'qris');
    paylist_effect_enqueue($db, $numId, 'wa', ['phone' => '081200000041', 'message' => 'A41 manual', 'source' => 'manual'], 'manual');
    ck('source ID numerik sama manual vs QRIS hidup berdampingan',
        qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=$numId AND kind='wa'") === 2);
    $threw = false;
    try { paylist_effect_enqueue($db, $numId, 'email', ['source' => 'manual'], 'qris'); }
    catch (Throwable $e) { $threw = strpos($e->getMessage(), 'tidak cocok') !== false; }
    ck('source payload tak cocok ditolak enqueue', $threw);
    // Provisioning conflict fallback
    $pel = $PELS[15];
    [$provId, $gen] = paylist_mikrotik_prov_create($db, 777001, $pel, (string)$pel, 'A41-Profile', 'A41-R1', 'UNPAID', 'qris');
    ck('prov qris dibuat', $provId > 0 && $gen === 1);
    // Balapan generasi: A (qris, log 777002) insert gen2 belum commit;
    // B (manual, log numerik sama) snapshot lama -> insert gen2 tabrakan
    // unik -> fallback wajib menolak karena source berbeda.
    file_put_contents('/tmp/a41-prov-race.php', "<?php\nrequire '/var/www/html/db_config.php';\nrequire_once '/var/www/html/paylist/effect_outbox.php';\n\$db=\$conn; \$pel=(int)\$argv[1]; \$src=\$argv[2]; \$hold=(int)\$argv[3];\n\$db->begin_transaction();\n\$db->query(\"SELECT COUNT(*) n FROM paylist_mikrotik_provisioning WHERE id_pelanggan=\$pel\");\ntry { [\$id,\$gen]=paylist_mikrotik_prov_create(\$db,777002,\$pel,(string)\$pel,'A41-Profile','A41-R1','UNPAID',\$src); echo \"PROV-OK \$src id=\$id gen=\$gen\\n\"; }\ncatch (Throwable \$e) { echo \"PROV-ERR \$src \".\$e->getMessage().\"\\n\"; \$db->rollback(); exit(0); }\nif (\$hold) sleep(2);\n\$db->commit(); echo \"PROV-COMMIT \$src\\n\";\n");
    $hA = spawnBg('php /tmp/a41-prov-race.php ' . $pel . ' qris 1');
    usleep(600000);
    $hB = spawnBg('php /tmp/a41-prov-race.php ' . $pel . ' manual 0');
    [$rcA, $oA] = waitBg($hA); [$rcB, $oB] = waitBg($hB);
    echo "prov race A $oA prov race B $oB\n";
    $threw2 = strpos($oB, 'PROV-ERR') !== false;
    $msg2 = $oB;
    $db->query("INSERT INTO paylist_mikrotik_provisioning (id_pelanggan,log_id,source,router,username,desired_profile,generation,status) VALUES ($pel,777002,'manual','A41-R1','$pel','A41-Profile',3,'pending')");
    echo "prov conflict: $msg2\n";
    ck('prov duplicate fallback source berbeda ditolak', $threw2 && (strpos($msg2, 'source berbeda') !== false || strpos($msg2, 'source/log_id pemenang tidak terverifikasi') !== false));
    // Requeue namespace
    $db->query("UPDATE paylist_mikrotik_provisioning SET status='failed' WHERE id=$provId");
    paylist_effect_enqueue($db, 777001, 'mikrotik', ['source' => 'qris', 'provisioning_id' => $provId, 'id_pelanggan' => (string)$pel, 'router' => 'A41-R1', 'layanan' => 'A41-Profile'], 'qris');
    paylist_effect_enqueue($db, 777001, 'mikrotik', ['source' => 'manual', 'provisioning_id' => 999001, 'id_pelanggan' => (string)$pel, 'router' => 'A41-R1', 'layanan' => 'A41-Profile'], 'manual');
    $db->query("UPDATE paylist_effect_outbox SET status='failed' WHERE log_id=777001 AND kind='mikrotik'");
    [$rqOk, $rqMsg] = paylist_mikrotik_requeue($db, $provId, false, 'a41-harness', 'a41 requeue source');
    echo "requeue $rqMsg\n";
    ck('requeue hanya namespace qris direset, manual utuh',
        $rqOk && qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=777001 AND kind='mikrotik' AND source='qris' AND status='pending'") === 1
        && qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=777001 AND kind='mikrotik' AND source='manual' AND status='failed'") === 1);
    // Requeue mismatch: prov manual gen2, outbox qris payload menunjuknya
    $prov2 = (int)q1($db, "SELECT id FROM paylist_mikrotik_provisioning WHERE id_pelanggan=$pel AND generation=3")['id'];
    $db->query("UPDATE paylist_mikrotik_provisioning SET status='failed' WHERE id=$prov2");
    paylist_effect_enqueue($db, 777003, 'mikrotik', ['source' => 'qris', 'provisioning_id' => $prov2, 'id_pelanggan' => (string)$pel, 'router' => 'A41-R1', 'layanan' => 'A41-Profile'], 'qris');
    $db->query("UPDATE paylist_effect_outbox SET status='failed' WHERE log_id=777003");
    [$rq2Ok, $rq2Msg] = paylist_mikrotik_requeue($db, $prov2, false, 'a41-harness', 'a41 requeue mismatch');
    echo "requeue mismatch $rq2Msg\n";
    ck('requeue source/log tak cocok ditolak tanpa reset',
        !$rq2Ok && qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=777003 AND status='failed'") === 1);
    hasil('SOURCE');
}
if ($mode === 'wa-prep') {
    // Stub WA lokal terisolasi di dalam container.
    // Audit49: stub membuktikan identitas di /identity (tidak
    // dihitung hits payload); /send perilaku asal persis.
    file_put_contents('/tmp/a41-wa-stub.php', "<?php\nif ((\$_SERVER['REQUEST_URI'] ?? '') === '/identity') { echo 'PAYLIST-WA-STUB-IDENTITY-v1'; exit; }\nfile_put_contents('/tmp/a41-wa-hits.log', file_get_contents('php://input').\"\\n\", FILE_APPEND);\nheader('Content-Type: application/json');\necho json_encode(['code'=>'SUCCESS','results'=>['message_id'=>'a41-stub-'.bin2hex(random_bytes(4))]]);\n");
    @unlink('/tmp/a41-wa-hits.log');
    shell_exec('php -S 127.0.0.1:18099 /tmp/a41-wa-stub.php >/tmp/a41-wa-server.log 2>&1 & echo $!');
    usleep(700000);
    $hits = function () { return file_exists('/tmp/a41-wa-hits.log') ? count(file('/tmp/a41-wa-hits.log')) : 0; };
    $numId = 42424242;
    // Baris qris sudah terkirim (message_id tercatat)
    paylist_effect_enqueue($db, $numId, 'wa', ['phone' => '081200000041', 'message' => 'A41 wa qris', 'source' => 'qris'], 'qris');
    $db->query("UPDATE paylist_effect_outbox SET status='sent', message_id='a41-qris-sent' WHERE source='qris' AND log_id=$numId");
    putenv('PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send');
    [$okM, $midM, $errM] = paylist_effect_execute_wa(['phone' => '081200000041', 'message' => 'A41 wa manual', 'source' => 'manual'], $numId, $db, 'manual');
    echo "wa manual ok=" . ($okM ? 1 : 0) . " mid=$midM err=$errM hits=" . $hits() . "\n";
    ck('WA dedupe namespace: manual ID sama tidak tertahan kiriman qris', $okM && $hits() === 1 && $midM !== 'a41-qris-sent');
    paylist_effect_enqueue($db, $numId, 'wa', ['phone' => '081200000041', 'message' => 'A41 wa manual', 'source' => 'manual'], 'manual');
    $db->query("UPDATE paylist_effect_outbox SET status='sent', message_id='" . $db->real_escape_string((string)$midM) . "' WHERE source='manual' AND log_id=$numId");
    [$okM2, $midM2] = paylist_effect_execute_wa(['phone' => '081200000041', 'message' => 'A41 wa manual', 'source' => 'manual'], $numId, $db, 'manual');
    ck('WA dedupe manual sendiri menahan kirim ulang', $okM2 && $midM2 === $midM && $hits() === 1);
    [$okX, , $errX] = paylist_effect_execute_wa(['phone' => '081200000041', 'message' => 'A41 wa x', 'source' => 'qris'], $numId, $db, 'manual');
    ck('WA payload source tak cocok ditolak terminal', !$okX && strpos((string)$errX, 'TERMINAL-SOURCE-MISMATCH') === 0 && $hits() === 1);
    putenv('PAYLIST_WA_GATEWAY_URL');
    [$okF, , $errF] = paylist_effect_execute_wa(['phone' => '081200000041', 'message' => 'A41 wa failclosed', 'source' => 'manual'], 42424243, $db, 'manual');
    echo "wa env hilang err=$errF hits=" . $hits() . "\n";
    ck('WA env hilang fail-closed tanpa kirim live', !$okF && strpos((string)$errF, 'fail-closed') !== false && $hits() === 1);
    putenv('PAYLIST_WA_GATEWAY_URL=ftp://invalid');
    [$okF2, , $errF2] = paylist_effect_execute_wa(['phone' => '081200000041', 'message' => 'A41 wa invalid', 'source' => 'manual'], 42424244, $db, 'manual');
    ck('WA env invalid fail-closed tanpa kirim', !$okF2 && $hits() === 1);
    // Worker flush: payload mismatch dibatalkan, baris benar terkirim stub
    putenv('PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send');
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A41%'");
    $db->query("INSERT INTO paylist_effect_outbox (log_id,source,kind,payload) VALUES (42424245,'manual','wa','{\"phone\":\"081200000041\",\"message\":\"A41 mismatch\",\"source\":\"qris\"}')");
    paylist_effect_enqueue($db, 42424246, 'wa', ['phone' => '081200000041', 'message' => 'A41 worker ok', 'source' => 'manual'], 'manual');
    echo "HASIL WA-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 'wa-check') {
    // Audit46: flush worker dijalankan drive lewat job effect kanonis.
    // Env stub WA tidak bisa diteruskan ke job nyata (PRL_TEST_ENV
    // stub-only audit44); assertion asal dipertahankan apa adanya.
    $hits = function () { return file_exists('/tmp/a41-wa-hits.log') ? count(file('/tmp/a41-wa-hits.log')) : 0; };
    $stats = json_decode(base64_decode((string)($argv[2] ?? '')), true); if (!is_array($stats)) $stats = [];
    echo "flush " . json_encode($stats) . " hits=" . $hits() . "\n";
    ck('worker source kanonis: mismatch cancelled, benar sent via stub',
        qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=42424245 AND status='cancelled'") === 1
        && qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=42424246 AND status='sent'") === 1
        && $hits() === 2);
    shell_exec('pkill -f "php -S 127.0.0.1:18099" 2>/dev/null');
    hasil('WA');
}
if ($mode === 'migsetup') {
    $db->query("DROP TABLE IF EXISTS a41_outbox_mig_test");
    $db->query("CREATE TABLE a41_outbox_mig_test (
      id bigint unsigned NOT NULL AUTO_INCREMENT,
      log_id bigint unsigned NOT NULL,
      kind enum('mikrotik','wa','email') NOT NULL,
      payload longtext NOT NULL,
      status enum('pending','sending','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
      attempts int NOT NULL DEFAULT 0,
      next_attempt_at timestamp NULL DEFAULT NULL,
      last_error varchar(255) DEFAULT NULL,
      message_id varchar(128) DEFAULT NULL,
      created_at timestamp NOT NULL DEFAULT current_timestamp(),
      sent_at timestamp NULL DEFAULT NULL,
      claimed_at timestamp NULL DEFAULT NULL,
      claim_token varchar(64) DEFAULT NULL,
      PRIMARY KEY (id),
      UNIQUE KEY uq_effect_log_kind (log_id, kind)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("INSERT INTO a41_outbox_mig_test (log_id,kind,payload,status) VALUES (111,'wa','{\"a\":1}','pending'),(111,'mikrotik','{\"a\":2}','failed'),(222,'wa','{\"a\":3}','pending')");
    echo "migsetup rows=" . qn($db, "SELECT COUNT(*) n FROM a41_outbox_mig_test") . "\n";
    exit(0);
}
if ($mode === 'migverify') {
    $cols = $db->query("SHOW COLUMNS FROM a41_outbox_mig_test")->fetch_all(MYSQLI_ASSOC);
    $names = array_column($cols, 'Field');
    ck('migtest kolom source ada', in_array('source', $names, true));
    ck('migtest antrean tak kosong terjaga 3 baris', qn($db, "SELECT COUNT(*) n FROM a41_outbox_mig_test") === 3);
    $idx = $db->query("SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='a41_outbox_mig_test' GROUP BY INDEX_NAME, NON_UNIQUE")->fetch_all(MYSQLI_ASSOC);
    echo "migtest idx " . json_encode($idx) . "\n";
    $map = [];
    foreach ($idx as $r) $map[$r['INDEX_NAME']] = $r;
    ck('migtest unique baru (source,log_id,kind), lama hilang',
        isset($map['uq_effect_source_log_kind']) && (int)$map['uq_effect_source_log_kind']['NON_UNIQUE'] === 0
        && $map['uq_effect_source_log_kind']['c'] === 'source,log_id,kind'
        && !isset($map['uq_effect_log_kind']));
    // Kompatibilitas rollback kode lama: INSERT tanpa source + manual/qris sama log_id
    $okOld = $db->query("INSERT INTO a41_outbox_mig_test (log_id,kind,payload) VALUES (333,'wa','{\"old\":1}')");
    $okManual = $db->query("INSERT INTO a41_outbox_mig_test (log_id,source,kind,payload) VALUES (111,'manual','wa','{\"m\":1}')");
    ck('migtest rollback-compat insert lama default qris + namespace manual', $okOld && $okManual
        && qn($db, "SELECT COUNT(*) n FROM a41_outbox_mig_test WHERE log_id=333 AND source='qris'") === 1);
    $dup = true;
    try { $dup = $db->query("INSERT INTO a41_outbox_mig_test (log_id,source,kind,payload) VALUES (111,'qris','wa','{\"dup\":1}')"); }
    catch (Throwable $e) { $dup = false; }
    ck('migtest duplikat namespace sama ditolak unique', !$dup);
    hasil('MIGVERIFY');
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture payment 0', qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A41-%'") === 0);
    ck('cleanup fixture log 0', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A41-%'") === 0);
    ck('cleanup fixture pelanggan 0', qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0);
    ck('cleanup ops/amb fixture 0', qn($db, "SELECT COUNT(*) n FROM paylist_manual_operations WHERE actor LIKE 'a41-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM paylist_legacy_ambiguity WHERE ledger_idtrx LIKE 'A41-%'") === 0);
    ck('cleanup outbox fixture 0', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE payload LIKE '%A41%'") === 0);
    ck('918/919/920 tetap logged', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL") === 3);
    $awal = json_decode((string)@file_get_contents('/tmp/a41-nonfixture.json'), true);
    $akhir = nonfixtureClaims($db);
    echo "nonfixture awal=" . json_encode($awal) . " akhir=" . json_encode($akhir) . "\n";
    ck('klaim nonfixture tidak berubah (count+crc)', $awal === $akhir);
    hasil('CLEANUP');
}
echo "mode tidak dikenal: $mode\n"; exit(2);
