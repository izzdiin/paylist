<?php
// Harness Audit41 deV2 staging. Fixture A41D, pelanggan 999999790..779.
// Log 918/919/920 + klaim nonfixture tidak disentuh; cleanup hanya
// kepemilikan fixture eksplisit (idtrx/dedupe/pelanggan/router/user/
// operation proforma fixture), assert hash klaim nonfixture utuh.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
require_once '/var/www/html/functions/kontak.php';
$db = $conn ?? null;
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($b, $k) { return qris_expected_nominal($b, $k); }
function hasil($m) { global $pass, $fail; echo "HASIL $m: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0); }
$PELS = range(999999790, 999999779);
$BASES = [951000,952000,953000,954000,955000,956000,957000,958000,959000,960000,961000,962000,963000,964000,965000,966000];
$AMTS = [];
foreach ($BASES as $b) { $AMTS[] = $b; foreach ([271,272,273,274,275,276,277,278,279,280] as $k) $AMTS[] = expNom($b, $k); }
function fixtureLogIds($db) {
    $ids = []; $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A41D-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    return $ids;
}
function nonfixtureClaimHash($db) {
    global $AMTS;
    $ids = fixtureLogIds($db);
    $il = $ids ? implode(',', $ids) : '-1';
    $r = $db->query("SELECT account,claim_key,amount,log_id,proforma_id,claim_kind FROM qris_spent_claims WHERE amount NOT IN (" . implode(',', $AMTS) . ") AND log_id NOT IN ($il) ORDER BY account,claim_key");
    $rows = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
    return hash('sha256', json_encode($rows)) . ':' . count($rows);
}
function log918Hash($db) {
    $r = $db->query("SELECT id,match_status,applied_at,amount,spent_of_log_id FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id");
    return hash('sha256', json_encode($r ? $r->fetch_all(MYSQLI_ASSOC) : []));
}
function cleanAll($db) {
    global $PELS;
    $ids = fixtureLogIds($db);
    $il = $ids ? implode(',', $ids) : '-1';
    // Kepemilikan fixture eksplisit saja. log_id=0 BUKAN fixture.
    $db->query("DELETE FROM qris_legacy_quarantine_claims WHERE log_id IN ($il) OR id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE c FROM qris_spent_claims c JOIN proforma p ON p.id=c.proforma_id WHERE p.idtrx LIKE 'PRO-A41D-%'");
    $db->query("DELETE FROM qris_spent_claims WHERE log_id IN ($il)");
    foreach (['qris_effect_failed_log','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox'] as $t)
        $db->query("DELETE FROM $t WHERE log_id IN ($il)");
    $db->query("DELETE FROM qris_effect_outbox WHERE (source='qris' AND log_id IN ($il)) OR payload LIKE '%A41D%'");
    $db->query("DELETE o FROM qris_effect_outbox o JOIN proforma p ON p.id=o.log_id WHERE o.source='manual' AND p.idtrx LIKE 'PRO-A41D-%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE router LIKE 'A41D-%' OR id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE o FROM qris_manual_operations o JOIN proforma p ON p.id=o.proforma_id WHERE p.idtrx LIKE 'PRO-A41D-%'");
    $db->query("DELETE FROM qris_manual_operations WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A41D-%'");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A41D-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A41D-%'");
    $db->query("DELETE FROM audit_log WHERE detail LIKE 'INV-A41D-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A41D-%'");
    $db->query("DELETE FROM users WHERE username LIKE 'a41d-%'");
}
function mkPel($db, $pel, $router = 'A41D-FAKE') {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pel,'A41D Test','A41D-Profile','','','a41d-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A41D-fixture',0,'UNPAID',0,'$router','0',NULL)");
}
function mkProf($db, $pel, $suf, $base, $kode, $status = 'UNPAID', $terbit = null, $router = 'A41D-FAKE') {
    $kodeSql = $kode === null ? 'NULL' : (int)$kode;
    $terbitSql = $terbit === null ? 'CURDATE()' : "'" . $db->real_escape_string($terbit) . "'";
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A41D-$suf','$router',$pel,'A41D Test','A41D-Profile',$base,$terbitSql,$base,'$status',$kodeSql)");
    return (int)$db->insert_id;
}
function mkLedger($db, $pel, $suf, $tagihan, $daysAgo) {
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A41D-$suf',$pel,'A41D Test','A41D-Profile','$tagihan',DATE_SUB(CURDATE(),INTERVAL $daysAgo DAY),'Manual','a41d-legacy')");
    return (int)$db->insert_id;
}
function mkLog($db, $suf, $amount, $textSuffix = '') {
    $text = $db->real_escape_string('Rp ' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.' . $textSuffix);
    $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A41D','com.gojek.gopaymerchant',$amount,'Pembayaran QRIS statis diterima','$text',NOW(),'A41D-LOG$suf','logged','{}')");
    $id = (int)$db->insert_id; echo "log $suf id=$id amount=$amount\n"; return $id;
}
function profStatus($db, $id) { $r = q1($db, "SELECT status FROM proforma WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function manual($method, $user, $csrf, $pel, $prof, $opkey) {
    $cmd = 'php /tmp/a41-runner-dev2.php ' . escapeshellarg($method) . ' ' . escapeshellarg($user)
         . ' ' . escapeshellarg($csrf) . ' ' . escapeshellarg((string)$pel)
         . ' ' . escapeshellarg((string)$prof) . ' ' . escapeshellarg((string)$opkey) . ' 2>/dev/null';
    $out = shell_exec($cmd);
    preg_match('/CODE=(\d+)/', (string)$out, $m);
    echo "manual $method $user pel=$pel prof=$prof op=" . substr((string)$opkey, 0, 18) . " => " . trim(preg_replace('/\s+/', ' ', (string)$out)) . "\n";
    return [(int)($m[1] ?? 0), (string)$out];
}
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P998=" . json_encode(q1($db, "SELECT status_pembayaran,masa_aktif,poin,jatuhTempo FROM pelanggan WHERE id_pelanggan=999999998")) . "\n";
    echo "918hash=" . log918Hash($db) . " nonfixtureClaims=" . nonfixtureClaimHash($db)
       . " klaimTotal=" . qn($db, "SELECT COUNT(*) n FROM qris_spent_claims")
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox")
       . " prov=" . qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning") . "\n";
    echo "fixture proforma=" . qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A41D-%'")
       . " pemasukan=" . qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A41D-%'")
       . " log=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A41D-%'")
       . " operasi=" . qn($db, "SELECT COUNT(*) n FROM qris_manual_operations WHERE id_pelanggan IN (" . implode(',', $PELS) . ")")
       . " karantina=" . qn($db, "SELECT COUNT(*) n FROM qris_legacy_quarantine_claims WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") . "\n";
    // Cakupan legacy per baris + kelas (agregat, tanpa data pribadi)
    $wib = qris_tanggal_wib();
    $r = q1($db, "SELECT COUNT(*) total, SUM(p.id IS NOT NULL AND p.kode_unik IS NOT NULL) kode_ada, SUM(p.id IS NOT NULL AND p.kode_unik IS NULL) kode_null_join, SUM(p.id IS NULL) tanpa_join FROM pemasukan m LEFT JOIN proforma p ON p.idtrx=REPLACE(m.idtrx,'INV-','PRO-') WHERE m.metode='Manual' AND m.tanggal_pembayaran < DATE_SUB('$wib',INTERVAL 7 DAY) AND m.idtrx NOT LIKE 'INV-A41D-%'");
    echo "LEGACY-COVERAGE >7hari total={$r['total']} kode-ada={$r['kode_ada']} kode-NULL-join={$r['kode_null_join']} tanpa-join={$r['tanpa_join']} residual-kodeNULL/tanpa-join=" . ((int)$r['kode_null_join'] + (int)$r['tanpa_join']) . " (kelas pelanggan+dasar permanen) kode-ada-nominal-turunan=" . $r['kode_ada'] . "\n";
    exit(0);
}
if ($mode === 'setup') {
    $h0 = nonfixtureClaimHash($db); $l0 = log918Hash($db);
    cleanAll($db);
    foreach ($AMTS as $a) {
        if (qris_spent_claim_lookup($db, qris_spent_account(), $a) !== null) { ck("setup nominal fixture $a belum terklaim", false); }
    }
    ck('setup nominal fixture belum terklaim', true);
    $db->query("INSERT INTO router (router,host,user,password,port) VALUES ('A41D-FAKE','127.0.0.1','a41d','a41d',7128),('A41D-FAKE2','127.0.0.1','a41d','a41d',7128)");
    foreach ($PELS as $p) mkPel($db, $p);
    $db->query("UPDATE pelanggan SET router='A41D-FAKE2' WHERE id_pelanggan=" . $PELS[11]);
    $db->query("INSERT INTO users (username,password,role,router) VALUES ('a41d-finance','x','finance','A41D-FAKE'),('a41d-finance2','x','finance','A41D-FAKE2'),('a41d-super','x','super administrator','All'),('a41d-operator','x','operator','All')");
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    ck('setup hash klaim nonfixture utuh', nonfixtureClaimHash($db) === $h0);
    ck('setup hash 918 utuh', log918Hash($db) === $l0);
    echo "NONFIXTURE-HASH $h0\n918-HASH $l0\n";
    hasil('SETUP');
}
if ($mode === 'legacy') {
    // L1 kode-NULL joined lama -30 hari: karantina permanen,
    // pelepasan berbukti, replay tertahan, recurring sah dilepas lagi.
    $pel = $PELS[0]; $base = 951000; $amt = expNom($base, 271);
    mkProf($db, $pel, 'L1OLD', $base, null, 'PAID');
    mkLedger($db, $pel, 'L1OLD', $base, 30);
    $p1 = mkProf($db, $pel, 'L1A', $base, 271);
    $p2 = mkProf($db, $pel, 'L1B', $base, 271);
    $log1 = mkLog($db, 'L1A', $amt);
    $m = qris_match_notification($db, $log1); echo json_encode($m) . "\n";
    ck('L1 kode-NULL>7hari karantina manual-ledger, UNPAID', ($m['via'] ?? '') === 'manual-ledger' && profStatus($db, $p1) === 'UNPAID');
    $qc = q1($db, "SELECT * FROM qris_legacy_quarantine_claims WHERE log_id=$log1");
    ck('L1 klaim karantina durable kelas kode-null account pool', $qc && $qc['status'] === 'quarantined'
        && $qc['ambiguity_class'] === 'pelanggan+dasar-kode-null' && $qc['account'] === qris_spent_account());
    $rm = qris_rematch_log($db, $log1, 'a41d-operator');
    ck('L1 rematch otomatis tetap karantina', empty($rm['applied']) && profStatus($db, $p1) === 'UNPAID');
    // Apply langsung tanpa bukti juga karantina (penegak apply)
    $db->query("UPDATE qris_notif_log SET match_status='matched', matched_id_pelanggan=$pel, matched_id_proforma=$p1 WHERE id=$log1");
    $ap = qris_apply_payment($db, $log1); echo json_encode($ap) . "\n";
    ck('L1 apply tanpa bukti karantina, UNPAID', empty($ap['applied']) && !empty($ap['quarantined']) && profStatus($db, $p1) === 'UNPAID');
    $f = qris_force_match($db, $log1, 'a41d-operator', 'A41DBUKTIL1000001', $p1, 'lainnya');
    echo json_encode($f) . "\n";
    ck('L1 pelepasan berbukti independen lunas tepat sekali', !empty($f['applied']) && profStatus($db, $p1) === 'PAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A41D-L1A'") === 1);
    $qc2 = q1($db, "SELECT * FROM qris_legacy_quarantine_claims WHERE log_id=$log1");
    ck('L1 klaim karantina released atomik terikat hash bukti', $qc2 && $qc2['status'] === 'released'
        && !empty($qc2['evidence_key_hash']) && !empty($qc2['released_at']));
    // Replay log berbeda nominal sama: tertahan, invoice berikut UNPAID
    $log2 = mkLog($db, 'L1B', $amt, ' replay');
    $m2 = qris_match_notification($db, $log2); echo json_encode($m2) . "\n";
    ck('L1 replay sesudah pelepasan tertahan, L1B UNPAID', ($m2['status'] ?? '') === 'logged' && profStatus($db, $p2) === 'UNPAID');
    // Bukti sama tidak bisa dipakai ulang untuk log2
    $f2 = qris_force_match($db, $log2, 'a41d-operator', 'A41DBUKTIL1000001', $p2, 'lainnya');
    ck('L1 bukti sama ditolak pakai ulang, L1B tetap UNPAID', empty($f2['applied']) && profStatus($db, $p2) === 'UNPAID');
    // Recurring sah bulan berikut: bukti baru melepas, tepat sekali
    $f3 = qris_force_match($db, $log2, 'a41d-operator', 'A41DBUKTIL1000002', $p2, 'lainnya');
    ck('L1 recurring sah dasar sama bukti baru lunas', !empty($f3['applied']) && profStatus($db, $p2) === 'PAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A41D-L1B'") === 1);

    // L2 tanpa join lama -45 hari
    $pel = $PELS[1]; $base = 952000; $amt = expNom($base, 272);
    mkLedger($db, $pel, 'L2X', $base, 45);
    $p = mkProf($db, $pel, 'L2A', $base, 272);
    $log = mkLog($db, 'L2A', $amt);
    $m = qris_match_notification($db, $log); echo json_encode($m) . "\n";
    $qc = q1($db, "SELECT * FROM qris_legacy_quarantine_claims WHERE log_id=$log");
    ck('L2 tanpa-join>7hari karantina kelas tanpa-join', ($m['via'] ?? '') === 'manual-ledger'
        && $qc && $qc['ambiguity_class'] === 'pelanggan+dasar-tanpa-join' && profStatus($db, $p) === 'UNPAID');
    $f = qris_force_match($db, $log, 'a41d-operator', 'A41DBUKTIL2000001', $p, 'lainnya');
    ck('L2 pelepasan berbukti lunas', !empty($f['applied']) && profStatus($db, $p) === 'PAID');

    // L3 kode berubah: legacy berkode 273, kandidat kode 274 dasar sama.
    // Nominal lama diketahui berbeda -> event kandidat bukan replay,
    // settlement otomatis jalan (bukan karantina pelanggan+dasar).
    $pel = $PELS[2]; $base = 953000;
    mkProf($db, $pel, 'L3OLD', $base, 273, 'PAID');
    mkLedger($db, $pel, 'L3OLD', $base, 30);
    $p = mkProf($db, $pel, 'L3A', $base, 274);
    $amt = expNom($base, 274);
    $log = mkLog($db, 'L3A', $amt);
    $m = qris_match_notification($db, $log); echo json_encode($m) . "\n";
    $ap = ($m['status'] ?? '') === 'matched' ? qris_apply_payment($db, $log) : ['applied' => false];
    ck('L3 kode berubah nominal lama diketahui berbeda -> lunas otomatis', !empty($ap['applied']) && profStatus($db, $p) === 'PAID');
    // Event nominal lama persis (kode 273) atas kandidat kode 273 lain:
    // nominal-harapan legacy -> karantina.
    $pB = mkProf($db, $pel, 'L3B', $base, 273);
    $logB = mkLog($db, 'L3B', expNom($base, 273), ' lama');
    $mB = qris_match_notification($db, $logB); echo json_encode($mB) . "\n";
    ck('L3 event nominal-harapan legacy berkode karantina', ($mB['status'] ?? '') === 'logged' && profStatus($db, $pB) === 'UNPAID');

    // L4 fee/dasar berubah: legacy kode-NULL dasar 954000, kandidat
    // dasar berbeda 955000 pelanggan sama -> bukan kelas ambiguitas
    // baris itu, lunas. Kandidat dasar sama 954000 -> karantina.
    $pel = $PELS[3];
    mkProf($db, $pel, 'L4OLD', 954000, null, 'PAID');
    mkLedger($db, $pel, 'L4OLD', 954000, 30);
    $p = mkProf($db, $pel, 'L4A', 955000, 275);
    $log = mkLog($db, 'L4A', expNom(955000, 275));
    $m = qris_match_notification($db, $log);
    $ap = ($m['status'] ?? '') === 'matched' ? qris_apply_payment($db, $log) : ['applied' => false];
    ck('L4 dasar berubah -> lunas otomatis', !empty($ap['applied']) && profStatus($db, $p) === 'PAID');
    $pB = mkProf($db, $pel, 'L4B', 954000, 275);
    $logB = mkLog($db, 'L4B', expNom(954000, 275), ' dasar-sama');
    $mB = qris_match_notification($db, $logB); echo json_encode($mB) . "\n";
    ck('L4 dasar sama kode-NULL karantina', ($mB['via'] ?? '') === 'manual-ledger' && profStatus($db, $pB) === 'UNPAID');

    // L5 manual-first kode NULL (finance/in.php) lalu event otomatis:
    // karantina pelanggan+dasar permanen.
    $pel = $PELS[4]; $base = 956000;
    $pM = mkProf($db, $pel, 'L5M', $base, null);
    $pN = mkProf($db, $pel, 'L5N', $base, 276);
    [$code, $out] = manual('POST', 'a41d-finance', 'valid', $pel, $pM, 'a41d-op-l5-manual-first');
    ck('L5 manual-first kode NULL 200', $code === 200 && profStatus($db, $pM) === 'PAID');
    $log = mkLog($db, 'L5N', expNom($base, 276));
    $m = qris_match_notification($db, $log); echo json_encode($m) . "\n";
    ck('L5 event sesudah manual kode-NULL karantina, berikut UNPAID', ($m['via'] ?? '') === 'manual-ledger' && profStatus($db, $pN) === 'UNPAID');

    // L6 auto-first lalu manual kode NULL invoice berikut <10 menit:
    // 409 dugaan ganda, invoice manual tetap UNPAID.
    $pel = $PELS[5]; $base = 957000; $amt = expNom($base, 277);
    $pA = mkProf($db, $pel, 'L6A', $base, 277);
    $pM = mkProf($db, $pel, 'L6M', $base, null);
    $log = mkLog($db, 'L6A', $amt);
    $m = qris_match_notification($db, $log);
    $ap = ($m['status'] ?? '') === 'matched' ? qris_apply_payment($db, $log) : ['applied' => false];
    ck('L6 auto-first lunas', !empty($ap['applied']) && profStatus($db, $pA) === 'PAID');
    [$code, $out] = manual('POST', 'a41d-finance', 'valid', $pel, $pM, 'a41d-op-l6-auto-first-1');
    ck('L6 manual kode-NULL <10mnt sesudah auto 409, UNPAID', $code === 409 && profStatus($db, $pM) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A41D-L6M'") === 0);
    // Sesudah klaim >601 detik, manual invoice berikut boleh (kunci baru)
    $db->query("UPDATE qris_spent_claims SET created_at=DATE_SUB(NOW(),INTERVAL 601 SECOND) WHERE amount=$amt");
    [$code, $out] = manual('POST', 'a41d-finance', 'valid', $pel, $pM, 'a41d-op-l6-auto-first-2');
    ck('L6 manual kode-NULL sesudah 601dtk 200', $code === 200 && profStatus($db, $pM) === 'PAID');

    // L7 konkuren dua log berbeda nominal sama + legacy kode-NULL:
    // keduanya karantina, tidak ada settlement; satu pelepasan lunas
    // tepat sekali, log lain tetap tertahan untuk invoice berikut.
    $pel = $PELS[6]; $base = 958000; $amt = expNom($base, 278);
    mkLedger($db, $pel, 'L7X', $base, 60);
    $p1 = mkProf($db, $pel, 'L7A', $base, 278);
    $p2 = mkProf($db, $pel, 'L7B', $base, 278);
    $log1 = mkLog($db, 'L7A', $amt, ' konkuren-1');
    $log2 = mkLog($db, 'L7B', $amt, ' konkuren-2');
    $cmd = "php /tmp/a41-match-one.php $log1 > /tmp/a41-l7-1.out 2>&1 & php /tmp/a41-match-one.php $log2 > /tmp/a41-l7-2.out 2>&1 & wait; cat /tmp/a41-l7-1.out /tmp/a41-l7-2.out";
    echo shell_exec($cmd) . "\n";
    ck('L7 konkuren dua log keduanya karantina, dua invoice UNPAID',
        profStatus($db, $p1) === 'UNPAID' && profStatus($db, $p2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM qris_legacy_quarantine_claims WHERE log_id IN ($log1,$log2) AND status='quarantined'") === 2);
    $f = qris_force_match($db, $log1, 'a41d-operator', 'A41DBUKTIL7000001', $p1, 'lainnya');
    ck('L7 satu pelepasan lunas tepat satu invoice', !empty($f['applied']) && profStatus($db, $p1) === 'PAID' && profStatus($db, $p2) === 'UNPAID');
    $m2 = qris_match_notification($db, $log2);
    ck('L7 log konkuren lain tetap tertahan sesudah pelepasan', ($m2['status'] ?? '') === 'logged' && profStatus($db, $p2) === 'UNPAID');
    hasil('LEGACY');
}
if ($mode === 'manual') {
    // M1 dua invoice UNPAID: target eksplisit kedua, replay kunci sama
    // (response loss simulasi klien) hasil sama, invoice pertama utuh;
    // kunci sama ke invoice lain 409; kunci baru target PAID basi 409.
    $pel = $PELS[7]; $base = 959000;
    $p1 = mkProf($db, $pel, 'M1A', $base, 279);
    $p2 = mkProf($db, $pel, 'M1B', $base, 279);
    [$code, $out] = manual('POST', 'a41d-finance', 'valid', $pel, $p2, 'a41d-op-m1-target-kedua');
    ck('M1 manual target invoice kedua 200, pertama UNPAID', $code === 200 && profStatus($db, $p2) === 'PAID' && profStatus($db, $p1) === 'UNPAID');
    $masa1 = (int)q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel")['masa_aktif'];
    [$code2, $out2] = manual('POST', 'a41d-finance', 'valid', $pel, $p2, 'a41d-op-m1-target-kedua');
    ck('M1 replay response-loss kunci sama hasil sama replay=true', $code2 === 200 && strpos($out2, '"replay":true') !== false
        && strpos($out2, 'INV-A41D-M1B') !== false && profStatus($db, $p1) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A41D-M1%'") === 1
        && (int)q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel")['masa_aktif'] === $masa1);
    [$code3] = manual('POST', 'a41d-finance', 'valid', $pel, $p1, 'a41d-op-m1-target-kedua');
    ck('M1 kunci sama retarget invoice pertama 409, tetap UNPAID', $code3 === 409 && profStatus($db, $p1) === 'UNPAID');
    [$code4] = manual('POST', 'a41d-finance', 'valid', $pel, $p2, 'a41d-op-m1-kunci-baru-basi');
    ck('M1 kunci baru target sudah PAID 409 basi, pertama UNPAID', $code4 === 409 && profStatus($db, $p1) === 'UNPAID');
    [$code5, $out5] = manual('POST', 'a41d-finance', 'valid', $pel, $p2, 'a41d-op-m1-kunci-baru-basi');
    ck('M1 replay penolakan basi hasil sama 409', $code5 === 409 && strpos($out5, '"replay":true') !== false && profStatus($db, $p1) === 'UNPAID');
    // Nominal turunan server: ledger dasar, bukan hack tagihan=1
    $row = q1($db, "SELECT * FROM pemasukan WHERE idtrx='INV-A41D-M1B'");
    ck('M1 nominal ledger dasar server + tanggal WIB', $row && $row['tagihan'] === (string)$base
        && $row['tanggal_pembayaran'] === qris_tanggal_wib() && $row['nama_pelanggan'] === 'A41D Test');

    // M2 double-submit konkuren kunci sama: tepat satu settlement.
    $pel = $PELS[8]; $base = 960000;
    $p1 = mkProf($db, $pel, 'M2A', $base, 280);
    $p2 = mkProf($db, $pel, 'M2B', $base, 280);
    $runner = 'php /tmp/a41-runner-dev2.php POST a41d-finance valid ' . $pel . ' ' . $p1 . ' a41d-op-m2-double-submit';
    echo shell_exec("$runner > /tmp/a41-m2-1.out 2>&1 & $runner > /tmp/a41-m2-2.out 2>&1 & wait; cat /tmp/a41-m2-1.out /tmp/a41-m2-2.out") . "\n";
    ck('M2 double-submit konkuren tepat satu settlement, berikut UNPAID',
        profStatus($db, $p1) === 'PAID' && profStatus($db, $p2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A41D-M2%'") === 1
        && qn($db, "SELECT COUNT(*) n FROM qris_manual_operations WHERE proforma_id=$p1 AND status='settled'") === 1);

    // M3 retry sesudah commit konkuren otomatis: manual terikat
    // invoice yang dilunasi auto -> 409 basi, tidak pindah berikut.
    // Juga 601 detik: umur klaim lama tidak menghidupkan target PAID.
    $pel = $PELS[9]; $base = 961000; $amt = expNom($base, 271);
    $p1 = mkProf($db, $pel, 'M3A', $base, 271);
    $p2 = mkProf($db, $pel, 'M3B', $base, 271);
    $log = mkLog($db, 'M3A', $amt);
    $db->query("UPDATE qris_notif_log SET match_status='matched', matched_id_pelanggan=$pel, matched_id_proforma=$p1 WHERE id=$log");
    $ap = qris_apply_payment($db, $log);
    ck('M3 auto commit invoice target', !empty($ap['applied']) && profStatus($db, $p1) === 'PAID');
    [$code] = manual('POST', 'a41d-finance', 'valid', $pel, $p1, 'a41d-op-m3-retry-sesudah-auto');
    ck('M3 manual retry target PAID 409, berikut UNPAID', $code === 409 && profStatus($db, $p2) === 'UNPAID');
    $db->query("UPDATE qris_spent_claims SET created_at=DATE_SUB(NOW(),INTERVAL 601 SECOND) WHERE amount=$amt");
    [$code] = manual('POST', 'a41d-finance', 'valid', $pel, $p1, 'a41d-op-m3-601-target-basi');
    ck('M3 601dtk target PAID tetap 409 basi (bukan retarget)', $code === 409 && profStatus($db, $p2) === 'UNPAID');
    [$code, $out] = manual('POST', 'a41d-finance', 'valid', $pel, $p2, 'a41d-op-m3-601-invoice-berikut');
    ck('M3 601dtk invoice berikut UNPAID kunci baru 200 exists-old', $code === 200 && strpos($out, 'exists-old') !== false && profStatus($db, $p2) === 'PAID');

    // M4 kode NULL dua invoice: replay tidak pindah, berikut utuh.
    $pel = $PELS[10]; $base = 962000;
    $p1 = mkProf($db, $pel, 'M4A', $base, null);
    $p2 = mkProf($db, $pel, 'M4B', $base, null);
    [$code, $out] = manual('POST', 'a41d-finance', 'valid', $pel, $p1, 'a41d-op-m4-kode-null-1');
    ck('M4 manual kode NULL 200 kode-unik-null', $code === 200 && strpos($out, 'kode-unik-null') !== false && profStatus($db, $p1) === 'PAID');
    [$code2, $out2] = manual('POST', 'a41d-finance', 'valid', $pel, $p1, 'a41d-op-m4-kode-null-1');
    ck('M4 replay kode NULL hasil sama, berikut UNPAID', $code2 === 200 && strpos($out2, '"replay":true') !== false && profStatus($db, $p2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A41D-M4%'") === 1);
    [$code3] = manual('POST', 'a41d-finance', 'valid', $pel, $p2, 'a41d-op-m4-kode-null-1');
    ck('M4 kunci sama retarget kode NULL 409', $code3 === 409 && profStatus($db, $p2) === 'UNPAID');

    // M5 negatif audit39/40 dipertahankan + field wajib baru.
    $pel = $PELS[7];
    $pSisa = q1($db, "SELECT id FROM proforma WHERE idtrx='PRO-A41D-M1A'")['id'];
    [$c] = manual('GET', 'a41d-finance', 'valid', $pel, $pSisa, 'a41d-op-m5-get-method-1');
    ck('M5 GET 405', $c === 405);
    [$c] = manual('POST', '-', 'valid', $pel, $pSisa, 'a41d-op-m5-tanpa-sesi-1');
    ck('M5 tanpa sesi 401', $c === 401);
    [$c] = manual('POST', 'a41d-finance', 'invalid', $pel, $pSisa, 'a41d-op-m5-csrf-salah-1');
    ck('M5 CSRF salah 403', $c === 403);
    [$c] = manual('POST', 'a41d-operator', 'valid', $pel, $pSisa, 'a41d-op-m5-operator-01');
    ck('M5 operator 403 finance role', $c === 403);
    [$c] = manual('POST', 'a41d-finance', 'valid', $pel, 0, 'a41d-op-m5-tanpa-invoice');
    ck('M5 tanpa proforma_id 400', $c === 400);
    [$c] = manual('POST', 'a41d-finance', 'valid', $pel, $pSisa, 'pendek');
    ck('M5 operation_key invalid 400', $c === 400);
    ck('M5 negatif semua tanpa settlement M1A', profStatus($db, (int)$pSisa) === 'UNPAID');
    hasil('MANUAL');
}
if ($mode === 'p1') {
    // P1-1 timezone: DB UTC, batas 00:01 WIB nyata pada query eligibilitas.
    $tz = q1($db, "SELECT @@session.time_zone tz, CURDATE() cur, UTC_TIMESTAMP() utc, DATE(CONVERT_TZ('2026-12-12 17:01:00','+00:00','+07:00')) wib_date, DATE('2026-12-12 17:01:00') utc_d");
    echo "TZ " . json_encode($tz) . " wib_hari_ini=" . qris_tanggal_wib() . "\n";
    $ts0001 = (new DateTimeImmutable('2026-12-13 00:01:00', new DateTimeZone('Asia/Jakarta')))->getTimestamp();
    ck('P1 tanggal 00:01 WIB = 2026-12-13', qris_tanggal_wib($ts0001) === '2026-12-13' && $tz['wib_date'] === '2026-12-13' && $tz['utc_d'] === '2026-12-12');
    // Invoice terbit 2026-12-13: query CURDATE() sesi UTC pada instanta
    // 2026-12-12 17:01 UTC mengecualikan, bound WIB memasukkan.
    $pel = $PELS[0];
    $pT = mkProf($db, $pel, 'P1T', 963000, 272, 'UNPAID', '2026-12-13');
    $bound = qris_tanggal_wib($ts0001);
    $rBound = qn($db, "SELECT COUNT(*) n FROM proforma WHERE id=$pT AND tanggal_terbit <= '$bound'");
    $rCur = qn($db, "SELECT COUNT(*) n FROM proforma WHERE id=$pT AND tanggal_terbit <= DATE('2026-12-12 17:01:00')");
    ck('P1 eligibilitas bound WIB 00:01 memasukkan, CURDATE-UTC mengecualikan', $rBound === 1 && $rCur === 0);
    // Invoice terbit besok WIB: manual hari ini 404 rejected, UNPAID.
    $besok = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
    $pF = mkProf($db, $pel, 'P1F', 964000, 273, 'UNPAID', $besok);
    [$c] = manual('POST', 'a41d-finance', 'valid', $pel, $pF, 'a41d-op-p1-terbit-besok');
    ck('P1 invoice terbit besok WIB manual 404, UNPAID', $c === 404 && profStatus($db, $pF) === 'UNPAID');
    // Invoice terbit hari ini WIB: manual 200.
    $pH = mkProf($db, $pel, 'P1H', 965000, 274, 'UNPAID', qris_tanggal_wib());
    [$c] = manual('POST', 'a41d-finance', 'valid', $pel, $pH, 'a41d-op-p1-terbit-hari-ini');
    ck('P1 invoice terbit hari ini WIB manual 200', $c === 200 && profStatus($db, $pH) === 'PAID');

    // P1-2 scope registry ACL dua router valid.
    $pelB = $PELS[11]; // router A41D-FAKE2
    $pB = mkProf($db, $pelB, 'P1B', 966000, 275, 'UNPAID', null, 'A41D-FAKE2');
    [$c] = manual('POST', 'a41d-finance', 'valid', $pelB, $pB, 'a41d-op-p1-scope-salah');
    ck('P1 finance router-A ke pelanggan router-B 404, UNPAID', $c === 404 && profStatus($db, $pB) === 'UNPAID');
    [$c] = manual('POST', 'a41d-finance2', 'valid', $pelB, $pB, 'a41d-op-p1-scope-benar');
    ck('P1 finance router-B ke pelanggan router-B 200', $c === 200 && profStatus($db, $pB) === 'PAID');
    $pelA = $PELS[1];
    $pA = mkProf($db, $pelA, 'P1A', 951000, 276);
    [$c] = manual('POST', 'a41d-finance2', 'valid', $pelA, $pA, 'a41d-op-p1-scope-salah2');
    ck('P1 finance router-B ke pelanggan router-A 404', $c === 404 && profStatus($db, $pA) === 'UNPAID');
    [$c] = manual('POST', 'a41d-super', 'valid', $pelA, $pA, 'a41d-op-p1-super-all-01');
    ck('P1 super All eksplisit 200', $c === 200 && profStatus($db, $pA) === 'PAID');

    // P1-3 WA fail-closed: env hilang/invalid/live/public = null;
    // stub loopback valid; executor tanpa env gagal tanpa kirim.
    putenv('PAYLIST_WA_STUB_URL'); putenv('NOTIF2_WA_URL');
    ck('P1 WA env hilang null fail-closed', kontak_wa_stub_endpoint('image') === null);
    putenv('PAYLIST_WA_STUB_URL=bukan-url');
    ck('P1 WA env invalid null', kontak_wa_stub_endpoint('image') === null);
    putenv('PAYLIST_WA_STUB_URL=https://wa.netter.my.id/send/image');
    ck('P1 WA env gateway live ditolak', kontak_wa_stub_endpoint('image') === null);
    putenv('PAYLIST_WA_STUB_URL=https://example.com/send/image');
    ck('P1 WA env host publik ditolak', kontak_wa_stub_endpoint('image') === null);
    putenv('PAYLIST_WA_STUB_URL=http://127.0.0.1:18099/send/image');
    ck('P1 WA stub loopback valid + sufiks message', kontak_wa_stub_endpoint('image') === 'http://127.0.0.1:18099/send/image'
        && kontak_wa_stub_endpoint('message') === 'http://127.0.0.1:18099/send/message');
    putenv('PAYLIST_WA_STUB_URL'); putenv('NOTIF2_WA_URL');
    require_once '/var/www/html/bayarQR/effect_outbox.php';
    $db->query("UPDATE pelanggan SET jatuhTempo='2027-01-31' WHERE id_pelanggan=" . $PELS[0]);
    $waPayload = ['phone' => '6281200000000', 'message' => "A41D stub test\n*Berlaku Sampai:* 2027-01-31", 'id_pelanggan' => $PELS[0]];
    [$okWa, $midWa, $errWa] = qris_effect_execute_wa($db, $waPayload, 999999001, 'manual');
    ck('P1 executor WA tanpa env gagal fail-closed tanpa kirim', $okWa === false && strpos((string)$errWa, 'fail-closed') !== false);
    [$midAlert, $errAlert] = qris_alert_send(['wa_number' => '6281200000000', 'message' => 'A41D alert test']);
    ck('P1 alert WA tanpa env gagal fail-closed', $midAlert === null && strpos((string)$errAlert, 'fail-closed') !== false);
    // Stub lokal nyata menerima executor (server php built-in sesaat).
    $stubLog = '/tmp/a41-wa-stub.log';
    @unlink($stubLog);
    $srv = shell_exec('php -S 127.0.0.1:18099 /tmp/a41-wa-stub.php > /tmp/a41-wa-srv.log 2>&1 & echo $!');
    usleep(400000);
    putenv('PAYLIST_WA_STUB_URL=http://127.0.0.1:18099/send/image');
    [$okWa2, $midWa2, $errWa2] = qris_effect_execute_wa($db, $waPayload, 999999002, 'manual');
    putenv('PAYLIST_WA_STUB_URL');
    shell_exec('kill ' . (int)trim((string)$srv) . ' 2>/dev/null');
    $stubIsi = file_exists($stubLog) ? file_get_contents($stubLog) : '';
    ck('P1 executor WA ke stub loopback sukses tercatat stub', $okWa2 === true && $midWa2 === 'a41d-stub-1' && strpos($stubIsi, 'A41D') !== false);

    // P1-4 contention campuran manual vs auto invoice sama konkuren:
    // tepat satu settlement, yang kalah 409/karantina, tanpa 500,
    // invoice berikut utuh (tanpa retarget).
    $pel = $PELS[2]; $base = 952000; $amt = expNom($base, 277);
    $p1 = mkProf($db, $pel, 'P1C1', $base, 277);
    $p2 = mkProf($db, $pel, 'P1C2', $base, 277);
    $log = mkLog($db, 'P1C1', $amt, ' contention');
    $db->query("UPDATE qris_notif_log SET match_status='matched', matched_id_pelanggan=$pel, matched_id_proforma=$p1 WHERE id=$log");
    $cmdManual = 'php /tmp/a41-runner-dev2.php POST a41d-finance valid ' . $pel . ' ' . $p1 . ' a41d-op-p1-contention-1';
    $cmdAuto = 'php /tmp/a41-apply-one.php ' . $log;
    echo shell_exec("$cmdManual > /tmp/a41-p1c-m.out 2>&1 & $cmdAuto > /tmp/a41-p1c-a.out 2>&1 & wait; cat /tmp/a41-p1c-m.out /tmp/a41-p1c-a.out") . "\n";
    $nPemasukan = qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A41D-P1C%'");
    ck('P1 contention manual/auto tepat satu settlement, berikut UNPAID',
        profStatus($db, $p1) === 'PAID' && profStatus($db, $p2) === 'UNPAID' && $nPemasukan === 1);
    // Pemulihan durable: log kalah (bila auto kalah) tetap terlihat;
    // operation manual kalah rejected/bound tidak berpindah target.
    $opRow = q1($db, "SELECT status FROM qris_manual_operations WHERE proforma_id=$p1 ORDER BY id_pelanggan LIMIT 1");
    echo "P1 contention operation=" . json_encode($opRow) . " log=" . json_encode(q1($db, "SELECT match_status,applied_at FROM qris_notif_log WHERE id=$log")) . "\n";
    hasil('P1');
}
if ($mode === 'cleanup') {
    $h0 = $argv[2] ?? '';
    cleanAll($db);
    ck('cleanup fixture proforma/pemasukan/log/pelanggan 0',
        qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A41D-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A41D-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A41D-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0);
    ck('cleanup operasi/karantina fixture 0',
        qn($db, "SELECT COUNT(*) n FROM qris_manual_operations WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0
        && qn($db, "SELECT COUNT(*) n FROM qris_legacy_quarantine_claims WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0);
    ck('cleanup outbox/prov 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0
        && qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning") === 0);
    ck('cleanup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    $h1 = nonfixtureClaimHash($db);
    echo "NONFIXTURE-HASH-AKHIR $h1 awal=$h0\n";
    if ($h0 !== '') ck('cleanup klaim nonfixture utuh (hash+count, bukan count saja)', $h1 === $h0);
    hasil('CLEANUP');
}
echo "mode tidak dikenal\n"; exit(2);
