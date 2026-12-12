<?php
// Harness Audit40 deV2 staging poin 2/4. Fixture A40D,
// pelanggan 999999820..813. Antrean lama 918/919/920 tidak disentuh.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn ?? null;
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($b, $k) { $b = (int)ceil((float)$b); return $b + (int)ceil($b * 0.007) + (int)$k; }
function hasil($m) { global $pass, $fail; echo "HASIL $m: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0); }
$PELS = range(999999820, 999999813);
function cleanAll($db) {
    global $PELS;
    $ids = []; $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A40D-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    $db->query("DELETE c FROM qris_spent_claims c JOIN proforma p ON p.id=c.proforma_id WHERE p.idtrx LIKE 'PRO-A40D-%'");
    foreach ([[910000,261],[920000,262]] as $bk) {
        $a = expNom($bk[0], $bk[1]);
        $db->query("DELETE FROM qris_spent_claims WHERE amount=$a");
    }
    if ($ids) { $il = implode(',', $ids);
        foreach (['qris_spent_claims','qris_effect_failed_log','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_effect_outbox WHERE source='qris' AND log_id IN ($il)");
    }
    $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A40D%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE router LIKE 'A40D-%' OR id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM qris_manual_operations WHERE id_pelanggan IN (" . implode(',', $PELS) . ")"); // Audit41
    $db->query("DELETE FROM qris_legacy_quarantine_claims WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A40D-%'");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A40D-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A40D-%'");
    $db->query("DELETE FROM audit_log WHERE detail LIKE 'INV-A40D-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A40D-%'");
    $db->query("DELETE FROM users WHERE username LIKE 'a40d-%'");
}
function mkPel($db, $pel) {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pel,'A40D Test','A40D-Profile','','','a40d-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A40D-fixture',0,'UNPAID',0,'A40D-FAKE','0',NULL)");
}
function mkProf($db, $pel, $suf, $base, $kode, $terbitOffset = 0) {
    $kodeSql = $kode === null ? 'NULL' : (int)$kode;
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A40D-$suf','A40D-FAKE',$pel,'A40D Test','A40D-Profile',$base,DATE_SUB(CURDATE(),INTERVAL $terbitOffset DAY),$base,'UNPAID',$kodeSql)");
    return (int)$db->insert_id;
}
function profStatus($db, $id) { $r = q1($db, "SELECT status FROM proforma WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function manual($method, $user, $csrf, $pel, $tz = null) {
    $env = $tz ? 'TZ=' . escapeshellarg($tz) . ' ' : '';
    $cmd = $env . 'php /tmp/a40-runner-dev2.php ' . escapeshellarg($method) . ' ' . escapeshellarg($user)
         . ' ' . escapeshellarg($csrf) . ' ' . escapeshellarg((string)$pel) . ' 2>/dev/null';
    $out = shell_exec($cmd);
    preg_match('/CODE=(\d+)/', (string)$out, $m);
    echo "manual $method $user csrf=$csrf pel=$pel tz=" . ($tz ?? '-') . " => " . trim(preg_replace('/\s+/', ' ', (string)$out)) . "\n";
    return [(int)($m[1] ?? 0), (string)$out];
}
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P998=" . json_encode(q1($db, "SELECT status_pembayaran,masa_aktif,poin,jatuhTempo FROM pelanggan WHERE id_pelanggan=999999998")) . "\n";
    echo "918logged=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'")
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox")
       . " prov=" . qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning") . "\n";
    echo "fixture proforma=" . qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A40D-%'")
       . " pemasukan=" . qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A40D-%'") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    $db->query("INSERT INTO router (router,host,user,password,port) VALUES ('A40D-FAKE','127.0.0.1','a40d','a40d',7128)");
    foreach ($PELS as $p) mkPel($db, $p);
    $db->query("INSERT INTO users (username,password,role,router) VALUES ('a40d-finance','x','finance','A40D-FAKE'),('a40d-operator','x','operator','All')");
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    ck('setup outbox total 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0);
    hasil('SETUP');
}
if ($mode === 'tanggal') {
    $ts2359 = (new DateTimeImmutable('2026-12-12 23:59:00', new DateTimeZone('Asia/Jakarta')))->getTimestamp();
    $ts0001 = (new DateTimeImmutable('2026-12-13 00:01:00', new DateTimeZone('Asia/Jakarta')))->getTimestamp();
    ck('tanggal 23:59 WIB = 2026-12-12', qris_tanggal_wib($ts2359) === '2026-12-12');
    ck('tanggal 00:01 WIB = 2026-12-13', qris_tanggal_wib($ts0001) === '2026-12-13');
    date_default_timezone_set('America/New_York');
    putenv('TZ=America/New_York');
    ck('tanggal tetap WIB walau default TZ America/New_York',
        qris_tanggal_wib($ts2359) === '2026-12-12' && qris_tanggal_wib($ts0001) === '2026-12-13');
    date_default_timezone_set('UTC');
    putenv('TZ=UTC');
    ck('tanggal tetap WIB walau default TZ UTC (container)',
        qris_tanggal_wib($ts2359) === '2026-12-12' && qris_tanggal_wib($ts0001) === '2026-12-13');
    // Manual sah di bawah TZ lain: tanggal ledger = WIB.
    $pel = $PELS[0];
    $pA = mkProf($db, $pel, 'T1', 910000, 261, 1);
    $wibBefore = qris_tanggal_wib();
    [$code, $out] = manual('POST', 'a40d-finance', 'valid', $pel, 'America/New_York');
    $wibAfter = qris_tanggal_wib();
    ck('manual sah 200 planted (TZ=America/New_York)', $code === 200 && strpos($out, 'planted') !== false);
    $row = q1($db, "SELECT * FROM pemasukan WHERE idtrx='INV-A40D-T1'");
    ck('ledger tanggal WIB (bukan backdate/TZ container)', $row && in_array($row['tanggal_pembayaran'], [$wibBefore, $wibAfter], true));
    ck('ledger nominal dasar server 910000 metode Manual', $row && $row['tagihan'] === '910000' && $row['metode'] === 'Manual');
    echo "sekarang UTC=" . gmdate('Y-m-d H:i:s') . " WIB=" . qris_tanggal_wib() . "\n";
    hasil('TANGGAL');
}
if ($mode === 'window') {
    // Auto-first: manual <10 menit 409 tanpa override; 601 dtk boleh.
    $pel = $PELS[1];
    $p1 = mkProf($db, $pel, 'W1', 920000, 262, 2);
    $p2 = mkProf($db, $pel, 'W2', 920000, 262, 1);
    $amt = expNom(920000, 262);
    $text = $db->real_escape_string('Rp ' . number_format($amt, 0, ',', '.') . ' di Intermedia Network Solution.');
    $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_proforma,payload_json) VALUES ('A40D','com.gojek.gopaymerchant',$amt,'Pembayaran QRIS statis diterima','$text',NOW(),'A40D-LOGW2','matched',$pel,$p2,'{}')");
    $log = (int)$db->insert_id;
    $r = qris_apply_payment($db, $log);
    echo "auto hasil=" . json_encode($r) . "\n";
    ck('window auto-first lunas W2', !empty($r['applied']) && profStatus($db, $p2) === 'PAID');
    [$code] = manual('POST', 'a40d-finance', 'valid', $pel);
    ck('window manual <10 menit sesudah auto 409 walau override dikirim', $code === 409
        && profStatus($db, $p1) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A40D-W1'") === 0);
    $db->query("UPDATE qris_spent_claims SET created_at=DATE_SUB(NOW(),INTERVAL 590 SECOND) WHERE amount=$amt");
    [$code] = manual('POST', 'a40d-finance', 'valid', $pel);
    ck('window manual umur klaim 590 dtk 409', $code === 409 && profStatus($db, $p1) === 'UNPAID');
    $db->query("UPDATE qris_spent_claims SET created_at=DATE_SUB(NOW(),INTERVAL 601 SECOND) WHERE amount=$amt");
    [$code, $out] = manual('POST', 'a40d-finance', 'valid', $pel);
    ck('window manual umur klaim 601 dtk 200 exists-old', $code === 200
        && strpos($out, 'exists-old') !== false && profStatus($db, $p1) === 'PAID');
    hasil('WINDOW');
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture proforma 0', qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A40D-%'") === 0);
    ck('cleanup fixture pemasukan 0', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A40D-%'") === 0);
    ck('cleanup fixture pelanggan/users 0',
        qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0
        && qn($db, "SELECT COUNT(*) n FROM users WHERE username LIKE 'a40d-%'") === 0);
    ck('cleanup outbox 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0);
    ck('cleanup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    hasil('CLEANUP');
}
echo "mode tidak dikenal\n"; exit(2);
