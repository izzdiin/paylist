<?php
// Harness Audit40 warganet staging poin 1/2/4. Fixture A40,
// pelanggan 999999840..831. Antrean lama 918/919/920 tidak disentuh.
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
$PELS = range(999999840, 999999831);
$AMTS = [];
foreach ([[810000,251],[820000,252],[830000,253],[840000,254]] as $bk) $AMTS[] = expNom($bk[0], $bk[1]);
function cleanAll($db) {
    global $PELS, $AMTS;
    $ids = []; $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A40-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A40-%' OR identity_key LIKE 'manual-ledger:%' AND payment_id IN (SELECT id FROM payment WHERE idtrx LIKE 'A40-%')");
    foreach ($AMTS as $a) {
        $db->query("DELETE FROM paylist_spent_claims WHERE amount=$a");
        $db->query("DELETE FROM paylist_spent_amount_locks WHERE amount=$a");
    }
    if ($ids) { $il = implode(',', $ids);
        foreach (['paylist_effect_failed_log','paylist_receipt_claims','paylist_evidence_watch','paylist_evidence_bindings','paylist_manual_releases'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_effect_outbox WHERE source='qris' AND log_id IN ($il)");
    }
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A40%'");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE router LIKE 'A40-%' OR id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A40-%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A40-%'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A40-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A40-%'");
    $db->query("DELETE FROM users WHERE username LIKE 'a40-%'");
}
function mkPel($db, $pel, $router = 'A40-FAKE') {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A40 Test','A40-Profile','','','a40-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A40-fixture',0,'UNPAID',0,'$router','0')");
}
function mkPay($db, $pel, $suf, $base, $kode, $waktuOffsetDays = 0) {
    $kodeSql = $kode === null ? 'NULL' : (int)$kode;
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A40-$suf','$pel','A40 Test','A40-Profile',$base,'UNPAID',$kodeSql,DATE_SUB(NOW(),INTERVAL $waktuOffsetDays DAY))");
    return (int)$db->insert_id;
}
function mkLog($db, $suf, $amount, $o = []) {
    $status = $o['status'] ?? 'logged';
    $mpel = isset($o['mpel']) ? (int)$o['mpel'] : 'NULL';
    $mpay = isset($o['mpay']) ? (int)$o['mpay'] : 'NULL';
    $text = $db->real_escape_string('Rp' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.');
    $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('A40','com.gopay.merchant',$amount,'GoPay Merchant','$text',NOW(),'A40-LOG$suf','$status',$mpel,$mpay,'{}')");
    $id = (int)$db->insert_id; echo "log $suf id=$id amount=$amount status=$status\n"; return $id;
}
function payStatus($db, $id) { $r = q1($db, "SELECT status FROM payment WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function logRow($db, $id) { return q1($db, "SELECT * FROM paylist_log WHERE id=" . (int)$id); }
function manual($method, $user, $csrf, $pel, $tz = null) {
    $env = $tz ? 'TZ=' . escapeshellarg($tz) . ' ' : '';
    $cmd = $env . 'php /tmp/a40-runner-wg.php ' . escapeshellarg($method) . ' ' . escapeshellarg($user)
         . ' ' . escapeshellarg($csrf) . ' ' . escapeshellarg((string)$pel) . ' 2>/dev/null';
    $out = shell_exec($cmd);
    preg_match('/CODE=(\d+)/', (string)$out, $m);
    echo "manual $method $user csrf=$csrf pel=$pel tz=" . ($tz ?? '-') . " => " . trim(preg_replace('/\s+/', ' ', (string)$out)) . "\n";
    return [(int)($m[1] ?? 0), (string)$out];
}
function snap($db, $pay, $pel) {
    return [payStatus($db, $pay),
        qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A40-%'"),
        qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE payload LIKE '%A40%'"),
        qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE idtrx LIKE 'A40-%'"),
        q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel")['masa_aktif']];
}
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P997=" . json_encode(q1($db, "SELECT status_pembayaran,masa_aktif,poin FROM pelanggan WHERE id_pelanggan=999999997")) . "\n";
    echo "918logged=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox")
       . " prov=" . qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_provisioning") . "\n";
    echo "fixture payment=" . qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A40-%'")
       . " log=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A40-%'")
       . " pemasukan=" . qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A40-%'")
       . " pelanggan=" . qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")")
       . " users=" . qn($db, "SELECT COUNT(*) n FROM users WHERE username LIKE 'a40-%'") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    $db->query("INSERT INTO router (router,host,user,password) VALUES ('A40-FAKE','127.0.0.1','a40','a40')");
    foreach ($PELS as $p) mkPel($db, $p);
    // Pelanggan lintas tenant: router tidak terdaftar di registry.
    $db->query("UPDATE pelanggan SET router='A40-OTHER' WHERE id_pelanggan={$PELS[9]}");
    $db->query("INSERT INTO users (username,password,role,saldo) VALUES ('a40-finance','x','finance',0),('a40-operator','x','operator',0),('a40-admin','x','administrator',0)");
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    ck('setup outbox total 0', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") === 0);
    hasil('SETUP');
}
if ($mode === 'auth') {
    $pel = $PELS[0];
    $pA = mkPay($db, $pel, 'AUTH1', 810000, 251, 2);
    $pB = mkPay($db, $pel, 'AUTH2', 810000, 251, 1);
    $amt = expNom(810000, 251);
    $neg = [
        ['GET', 'a40-finance', 'valid', $pel, 405, 'GET mutasi ditolak 405'],
        ['POST', '-', 'valid', $pel, 401, 'POST tanpa sesi 401'],
        ['POST', 'a40-finance', 'missing', $pel, 403, 'POST CSRF hilang 403'],
        ['POST', 'a40-finance', 'invalid', $pel, 403, 'POST CSRF invalid 403'],
        ['POST', 'a40-operator', 'valid', $pel, 403, 'privilege rendah operator 403 izin finance'],
    ];
    foreach ($neg as [$m, $u, $c, $p, $want, $label]) {
        $before = snap($db, $pA, $pel);
        [$code] = manual($m, $u, $c, $p);
        ck("auth $label", $code === $want);
        ck("auth $label tanpa perubahan ledger/outbox/klaim/masa", snap($db, $pA, $pel) === $before);
    }
    // Cross-tenant: pelanggan router di luar registry instalasi.
    $pelX = $PELS[9];
    $pX = mkPay($db, $pelX, 'AUTHX', 815000, 255, 1);
    $before = snap($db, $pX, $pelX);
    [$code] = manual('POST', 'a40-finance', 'valid', $pelX);
    ck('auth cross-tenant router di luar registry 404', $code === 404);
    ck('auth cross-tenant tanpa perubahan ledger/outbox/klaim/masa', snap($db, $pX, $pelX) === $before);
    // Sukses di bawah TZ container lain: tanggal tetap WIB.
    $wibBefore = paylist_tanggal_wib();
    [$code, $out] = manual('POST', 'a40-finance', 'valid', $pel, 'America/New_York');
    $wibAfter = paylist_tanggal_wib();
    ck('auth finance sah POST+CSRF+role+scope 200 (TZ=America/New_York)', $code === 200 && strpos($out, '"success":true') !== false);
    ck('auth manual_claim planted', strpos($out, 'planted') !== false);
    $row = q1($db, "SELECT * FROM pemasukan WHERE idtrx='A40-AUTH1'");
    ck('server-derived pemasukan nominal dasar 810000 (bukan 1)', $row && $row['tagihan'] === '810000');
    ck('server-derived nama/layanan dari payment', $row && $row['nama_pelanggan'] === 'A40 Test' && $row['layanan'] === 'A40-Profile');
    ck('server-derived tanggal WIB hari ini (bukan backdate 2000, bukan TZ container)',
        $row && in_array($row['tanggal_pembayaran'], [$wibBefore, $wibAfter], true));
    ck('ledger tipe_payment manual', $row && $row['tipe_payment'] === 'manual');
    $payRow = q1($db, "SELECT status, metode FROM payment WHERE id=$pA");
    ck('payment A PAID metode manual masa 30 poin 10', $payRow && $payRow['status'] === 'PAID' && $payRow['metode'] === 'manual'
        && q1($db, "SELECT masa_aktif, poin FROM pelanggan WHERE id_pelanggan=$pel")['masa_aktif'] === '30'
        && (int)q1($db, "SELECT poin FROM pelanggan WHERE id_pelanggan=$pel")['poin'] === 10);
    $cl = q1($db, "SELECT * FROM paylist_spent_claims WHERE amount=$amt");
    ck('klaim manual-ledger tertanam atomik (identity per payment, log 0)',
        $cl && $cl['identity_key'] === 'manual-ledger:' . $pA && (int)$cl['log_id'] === 0 && (int)$cl['payment_id'] === $pA);
    ck('outbox manual mikrotik terantri source=manual log_id=payment',
        qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE source='manual' AND log_id=$pA AND kind='mikrotik'") === 1);
    ck('provisioning source manual tercatat',
        qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_provisioning WHERE source='manual' AND log_id=$pA AND id_pelanggan=$pel") === 1);
    // Replay manual atas payment berikutnya nominal sama <10 menit:
    // 409 tanpa override (runner mengirim override/force=1).
    $before = snap($db, $pB, $pel);
    [$code] = manual('POST', 'a40-finance', 'valid', $pel);
    ck('replay manual <10 menit sesudah manual 409 walau override dikirim', $code === 409);
    ck('replay manual 409 tanpa perubahan ledger/outbox/masa', snap($db, $pB, $pel)[1] === $before[1]
        && snap($db, $pB, $pel)[2] === $before[2] && payStatus($db, $pB) === 'UNPAID');
    // Event Paylist sesudah manual: tertahan, B tetap UNPAID.
    $log = mkLog($db, 'AUTH3', $amt);
    $rawBefore = logRow($db, $log)['raw_text'];
    $m = paylist_match_notification($db, $log); echo json_encode($m) . "\n";
    ck('event sesudah manual tertahan (B UNPAID)', in_array($m['via'] ?? '', ['a37-spent-claim', 'manual-ledger'], true)
        && payStatus($db, $pB) === 'UNPAID');
    $rm = paylist_rematch_log($db, $log, 'a40-operator');
    ck('rematch otomatis tetap tertahan', empty($rm['applied']) && payStatus($db, $pB) === 'UNPAID');
    $lr = logRow($db, $log);
    ck('bukti tertahan terjaga (logged, raw utuh, spent_of NULL, applied_at NULL)',
        $lr['match_status'] === 'logged' && $lr['raw_text'] === $rawBefore
        && $lr['spent_of_log_id'] === null && $lr['applied_at'] === null);
    // Pembayaran sah kedua lewat rekonsiliasi manual berbukti.
    $f = paylist_manual_release($db, $log, 'a40-admin', 'A40BUKTIAUTH001', $pB, 'lainnya');
    echo json_encode($f) . "\n";
    ck('operator lepas berbukti lunas B tepat sekali', !empty($f['applied']) && payStatus($db, $pB) === 'PAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A40-AUTH2'") === 1);
    ck('ikatan bukti tercatat', qn($db, "SELECT COUNT(*) n FROM paylist_manual_releases WHERE log_id=$log AND consumed_at IS NOT NULL") === 1);
    hasil('AUTH');
}
if ($mode === 'window') {
    // Kode unik NULL: manual tanpa klaim, event tertahan identitas ledger.
    $pel = $PELS[1];
    $p1 = mkPay($db, $pel, 'W1', 820000, null, 2);
    $p2 = mkPay($db, $pel, 'W2', 820000, 252, 1);
    $amt2 = expNom(820000, 252);
    [$code, $out] = manual('POST', 'a40-finance', 'valid', $pel);
    ck('window kode NULL manual 200 kode-unik-null', $code === 200 && strpos($out, 'kode-unik-null') !== false
        && payStatus($db, $p1) === 'PAID');
    $log = mkLog($db, 'W2L', $amt2);
    $m = paylist_match_notification($db, $log); echo json_encode($m) . "\n";
    ck('window kode NULL event tertahan manual-ledger identitas', ($m['via'] ?? '') === 'manual-ledger'
        && payStatus($db, $p2) === 'UNPAID');
    $f = paylist_manual_release($db, $log, 'a40-admin', 'A40BUKTIWIN0001', $p2, 'lainnya');
    ck('window kode NULL lepas berbukti lunas', !empty($f['applied']) && payStatus($db, $p2) === 'PAID');
    // Auto-first: manual <10 menit 409 tanpa override; 601 dtk boleh.
    $pel = $PELS[2];
    $p3 = mkPay($db, $pel, 'W3', 830000, 253, 2);
    $p4 = mkPay($db, $pel, 'W4', 830000, 253, 1);
    $amt4 = expNom(830000, 253);
    // Payment tertua yang dilunasi manual adalah W3; auto melunasi W4
    // lebih dulu lewat log matched (nominal sama).
    $log4 = mkLog($db, 'W4L', $amt4, ['status' => 'matched', 'mpel' => $pel, 'mpay' => $p4]);
    $r = paylist_apply_payment($db, $log4);
    ck('window auto-first lunas W4', !empty($r['applied']) && payStatus($db, $p4) === 'PAID');
    [$code] = manual('POST', 'a40-finance', 'valid', $pel);
    ck('window manual <10 menit sesudah auto 409 walau override dikirim', $code === 409
        && payStatus($db, $p3) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A40-W3'") === 0);
    $db->query("UPDATE paylist_spent_claims SET claimed_at=DATE_SUB(NOW(),INTERVAL 590 SECOND) WHERE amount=$amt4");
    [$code] = manual('POST', 'a40-finance', 'valid', $pel);
    ck('window manual umur klaim 590 dtk 409', $code === 409 && payStatus($db, $p3) === 'UNPAID');
    $db->query("UPDATE paylist_spent_claims SET claimed_at=DATE_SUB(NOW(),INTERVAL 601 SECOND) WHERE amount=$amt4");
    [$code, $out] = manual('POST', 'a40-finance', 'valid', $pel);
    ck('window manual umur klaim 601 dtk 200 exists-old', $code === 200
        && strpos($out, 'exists-old') !== false && payStatus($db, $p3) === 'PAID');
    hasil('WINDOW');
}
if ($mode === 'tanggal') {
    // Batas tengah malam WIB: 23:59 WIB 12 Des = 16:59 UTC;
    // 00:01 WIB 13 Des = 17:01 UTC 12 Des.
    $ts2359 = (new DateTimeImmutable('2026-12-12 23:59:00', new DateTimeZone('Asia/Jakarta')))->getTimestamp();
    $ts0001 = (new DateTimeImmutable('2026-12-13 00:01:00', new DateTimeZone('Asia/Jakarta')))->getTimestamp();
    ck('tanggal 23:59 WIB = 2026-12-12', paylist_tanggal_wib($ts2359) === '2026-12-12');
    ck('tanggal 00:01 WIB = 2026-12-13', paylist_tanggal_wib($ts0001) === '2026-12-13');
    date_default_timezone_set('America/New_York');
    putenv('TZ=America/New_York');
    ck('tanggal tetap WIB walau default TZ America/New_York',
        paylist_tanggal_wib($ts2359) === '2026-12-12' && paylist_tanggal_wib($ts0001) === '2026-12-13');
    date_default_timezone_set('UTC');
    putenv('TZ=UTC');
    ck('tanggal tetap WIB walau default TZ UTC (container)',
        paylist_tanggal_wib($ts2359) === '2026-12-12' && paylist_tanggal_wib($ts0001) === '2026-12-13');
    echo "sekarang UTC=" . gmdate('Y-m-d H:i:s') . " WIB=" . paylist_tanggal_wib() . "\n";
    hasil('TANGGAL');
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture payment 0', qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A40-%'") === 0);
    ck('cleanup fixture log 0', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A40-%'") === 0);
    ck('cleanup fixture pemasukan 0', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A40-%'") === 0);
    ck('cleanup fixture pelanggan/users 0',
        qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0
        && qn($db, "SELECT COUNT(*) n FROM users WHERE username LIKE 'a40-%'") === 0);
    ck('cleanup outbox 0', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") === 0);
    ck('cleanup prov 0', qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_provisioning") === 0);
    ck('cleanup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    hasil('CLEANUP');
}
echo "mode tidak dikenal\n"; exit(2);
