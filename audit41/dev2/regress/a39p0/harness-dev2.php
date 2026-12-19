<?php
// Harness Audit39 deV2 staging P0. Fixture A39, pelanggan 999999870..859.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($b, $k) { $b = (int)ceil((float)$b); return $b + (int)ceil($b * 0.007) + (int)$k; }
function hasil($m) { global $pass, $fail; echo "HASIL $m: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0); }
$PELS = range(999999870, 999999859);
function cleanAll($db) {
    global $PELS;
    $ids = []; $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A39-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    $db->query("DELETE c FROM qris_spent_claims c JOIN proforma p ON p.id=c.proforma_id WHERE p.idtrx LIKE 'PRO-A39-%'");
    $db->query("DELETE FROM qris_spent_claims WHERE amount IN (614501,624572,634643,644714,654785,664856,674927,684998)");
    if ($ids) { $il = implode(',', $ids);
        foreach (['qris_spent_claims','qris_effect_failed_log','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
    }
    $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A39%' OR payload LIKE '%99999987%' OR payload LIKE '%99999986%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE router LIKE 'A39-%' OR id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A39-%'");
    $db->query("DELETE FROM qris_manual_operations WHERE id_pelanggan IN (" . implode(',', $PELS) . ")"); // Audit41 fixture
    $db->query("DELETE FROM qris_legacy_quarantine_claims WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A39-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A39-%'");
    $db->query("DELETE FROM audit_log WHERE detail LIKE 'INV-A39-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A39-%'");
    $db->query("DELETE FROM users WHERE username LIKE 'a39-%'");
}
function mkPel($db, $pel, $router = 'A39-FAKE') {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pel,'A39 Test','A39-Profile','','','a39-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A39-fixture',0,'UNPAID',0,'$router','0',NULL)");
}
function mkProf($db, $pel, $suf, $base, $kode, $terbit = 'CURDATE()', $router = 'A39-FAKE') {
    $kodeSql = $kode === null ? 'NULL' : (int)$kode;
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A39-$suf','$router',$pel,'A39 Test','A39-Profile',$base,$terbit,$base,'UNPAID',$kodeSql)");
    return (int)$db->insert_id;
}
function mkLog($db, $suf, $amount, $o = []) {
    $title = $db->real_escape_string($o['title'] ?? 'Pembayaran QRIS statis diterima');
    $text = $db->real_escape_string($o['text'] ?? ('Rp ' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.'));
    $nt = $db->real_escape_string($o['notif_time'] ?? date('Y-m-d H:i:s'));
    $status = $o['status'] ?? 'logged';
    $mpel = isset($o['mpel']) ? (int)$o['mpel'] : 'NULL';
    $mprof = isset($o['mprof']) ? (int)$o['mprof'] : 'NULL';
    $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_proforma,payload_json) VALUES ('A39','com.gojek.gopaymerchant',$amount,'$title','$text','$nt','A39-LOG$suf','$status',$mpel,$mprof,'{}')");
    $id = (int)$db->insert_id; echo "log $suf id=$id amount=$amount status=$status\n"; return $id;
}
function profStatus($db, $id) { $r = q1($db, "SELECT status FROM proforma WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function logRow($db, $id) { return q1($db, "SELECT * FROM qris_notif_log WHERE id=" . (int)$id); }
function finance($method, $user, $csrf, $pel) {
    $cmd = 'php /tmp/a39-runner-dev2.php ' . escapeshellarg($method) . ' ' . escapeshellarg($user)
         . ' ' . escapeshellarg($csrf) . ' ' . escapeshellarg((string)$pel) . ' 2>/dev/null';
    $out = shell_exec($cmd);
    preg_match('/CODE=(\d+)/', (string)$out, $m);
    echo "finance $method $user csrf=$csrf pel=$pel => " . trim(preg_replace('/\s+/', ' ', (string)$out)) . "\n";
    return [(int)($m[1] ?? 0), (string)$out];
}
function snap($db, $prof, $pel) {
    return [profStatus($db, $prof),
        qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A39-%'"),
        qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE payload LIKE '%A39%'"),
        q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel")['masa_aktif']];
}
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P998=" . json_encode(q1($db, "SELECT status_pembayaran,masa_aktif,poin,jatuhTempo FROM pelanggan WHERE id_pelanggan=999999998")) . "\n";
    echo "918logged=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'")
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox")
       . " prov=" . qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning") . "\n";
    echo "fixture prof=" . qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A39-%'")
       . " log=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A39-%'")
       . " pemasukan=" . qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A39-%'")
       . " pelanggan=" . qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")")
       . " users=" . qn($db, "SELECT COUNT(*) n FROM users WHERE username LIKE 'a39-%'") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    $db->query("INSERT INTO router (router,host,user,password,port) VALUES ('A39-FAKE','127.0.0.1','a39','a39',7128),('A39-OTHER','127.0.0.1','a39','a39',7128)");
    foreach ($PELS as $p) mkPel($db, $p);
    $db->query("INSERT INTO users (username,password,role,router) VALUES ('a39-finance','x','finance','A39-FAKE'),('a39-finance-other','x','finance','A39-OTHER'),('a39-operator','x','operator','All')");
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    ck('setup outbox total 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0);
    hasil('SETUP');
}
if ($mode === 'auth') {
    $pel = $PELS[0];
    $pA = mkProf($db, $pel, 'AUTH1', 610000, 231, "DATE_SUB(CURDATE(),INTERVAL 2 DAY)");
    $pB = mkProf($db, $pel, 'AUTH2', 610000, 231, "DATE_SUB(CURDATE(),INTERVAL 1 DAY)");
    $amt = expNom(610000, 231);
    $neg = [
        ['GET', 'a39-finance', 'valid', 405, 'GET mutasi ditolak 405'],
        ['POST', '-', 'valid', 401, 'POST tanpa sesi 401'],
        ['POST', 'a39-finance', 'missing', 403, 'POST CSRF hilang 403'],
        ['POST', 'a39-finance', 'invalid', 403, 'POST CSRF invalid 403'],
        ['POST', 'a39-operator', 'valid', 403, 'privilege rendah operator(All) 403 izin finance'],
        ['POST', 'a39-finance-other', 'valid', 404, 'cross-tenant finance router lain 404'],
        ['POST', 'admin', 'valid', 404, 'cross-router administrator zdin 404'],
    ];
    foreach ($neg as [$m, $u, $c, $want, $label]) {
        $before = snap($db, $pA, $pel);
        [$code] = finance($m, $u, $c, $pel);
        ck("auth $label", $code === $want);
        ck("auth $label tanpa perubahan ledger/outbox/masa", snap($db, $pA, $pel) === $before);
    }
    // Sukses: field klien di-hack (nama/layanan/tagihan=1/tanggal 2000)
    [$code, $out] = finance('POST', 'a39-finance', 'valid', $pel);
    ck('auth finance sah POST+CSRF+role+scope 200', $code === 200 && strpos($out, '"success":true') !== false);
    ck('auth manual_claim planted', strpos($out, 'planted') !== false);
    $row = q1($db, "SELECT * FROM pemasukan WHERE idtrx='INV-A39-AUTH1'");
    ck('server-derived pemasukan nominal dasar 610000 (bukan 1)', $row && $row['tagihan'] === '610000');
    ck('server-derived nama/layanan dari proforma', $row && $row['nama_pelanggan'] === 'A39 Test' && $row['layanan'] === 'A39-Profile');
    ck('server-derived tanggal hari ini (bukan backdate 2000)', $row && $row['tanggal_pembayaran'] === date('Y-m-d'));
    ck('ledger metode Manual + user finance tercatat', $row && $row['metode'] === 'Manual' && $row['user'] === 'a39-finance');
    ck('proforma A PAID masa 30', profStatus($db, $pA) === 'PAID'
        && q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel")['masa_aktif'] === '30');
    $cl = qris_spent_claim_lookup($db, qris_spent_account(), $amt);
    ck('klaim manual-ledger tertanam', $cl && $cl['claim_kind'] === 'manual-ledger' && (int)$cl['proforma_id'] === $pA);
    // Event sesudah manual: tertahan, bukti terjaga, lepas berbukti
    $log = mkLog($db, 'AUTH3', $amt);
    $rawBefore = logRow($db, $log)['raw_text'];
    $m = qris_match_notification($db, $log); echo json_encode($m) . "\n";
    ck('event sesudah manual tertahan spent-claim B UNPAID', ($m['via'] ?? '') === 'spent-claim' && profStatus($db, $pB) === 'UNPAID');
    $rm = qris_rematch_log($db, $log, 'a39-operator');
    ck('rematch otomatis tetap tertahan', empty($rm['applied']) && profStatus($db, $pB) === 'UNPAID');
    $lr = logRow($db, $log);
    ck('bukti tertahan terjaga (logged, raw utuh, spent_of NULL, catatan manual)',
        $lr['match_status'] === 'logged' && $lr['raw_text'] === $rawBefore && $lr['spent_of_log_id'] === null
        && stripos((string)$lr['apply_note'], 'settlement manual') !== false && $lr['applied_at'] === null);
    $f = qris_force_match($db, $log, 'a39-operator', 'A39BUKTIAUTH001', $pB, 'lainnya');
    ck('operator lepas berbukti lunas B', !empty($f['applied']) && profStatus($db, $pB) === 'PAID');
    ck('ikatan bukti tercatat', qn($db, "SELECT COUNT(*) n FROM qris_evidence_bindings WHERE log_id=$log") >= 1);
    hasil('AUTH');
}
if ($mode === 'window') {
    // A manual-first, klaim+ledger menua 8 hari, notifikasi tertunda
    $pel = $PELS[1];
    $p1 = mkProf($db, $pel, 'W1', 620000, 232, "DATE_SUB(CURDATE(),INTERVAL 2 DAY)");
    $p2 = mkProf($db, $pel, 'W2', 620000, 232, "DATE_SUB(CURDATE(),INTERVAL 1 DAY)");
    $amt = expNom(620000, 232);
    [$code] = finance('POST', 'a39-finance', 'valid', $pel);
    ck('window A manual-first 200', $code === 200 && profStatus($db, $p1) === 'PAID');
    $db->query("UPDATE qris_spent_claims SET created_at=DATE_SUB(NOW(),INTERVAL 8 DAY) WHERE amount=$amt");
    $db->query("UPDATE pemasukan SET tanggal_pembayaran=DATE_SUB(CURDATE(),INTERVAL 8 DAY) WHERE idtrx='INV-A39-W1'");
    $log = mkLog($db, 'W1L', $amt, ['notif_time' => date('Y-m-d H:i:s', time() - 8 * 86400)]);
    $m = qris_match_notification($db, $log);
    ck('window A manual-first melintasi 7 hari: klaim permanen tetap menahan notif tertunda',
        ($m['via'] ?? '') === 'spent-claim' && profStatus($db, $p2) === 'UNPAID');
    // B ledger legacy backdate 8 hari tanpa klaim: Audit41 karantina
    // permanen nominal-persis (sebelumnya residual lunas di audit39)
    $pel = $PELS[2];
    $p3 = mkProf($db, $pel, 'W3', 630000, 233);
    $amt3 = expNom(630000, 233);
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A39-W3X',$pel,'A39 Test','A39-Profile','$amt3',DATE_SUB(CURDATE(),INTERVAL 8 DAY),'Manual','a39-legacy')");
    $log3 = mkLog($db, 'W3L', $amt3);
    $m3 = qris_match_notification($db, $log3);
    ck('window B ledger legacy backdate >7 hari karantina permanen Audit41',
        ($m3['via'] ?? '') === 'manual-ledger' && profStatus($db, $p3) === 'UNPAID');
    // C ledger legacy hari ini, notif_time 8 hari lalu tiba sekarang: tertahan
    $pel = $PELS[3];
    $p4 = mkProf($db, $pel, 'W4', 640000, 234);
    $amt4 = expNom(640000, 234);
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A39-W4X',$pel,'A39 Test','A39-Profile','$amt4',CURDATE(),'Manual','a39-legacy')");
    $log4 = mkLog($db, 'W4L', $amt4, ['notif_time' => date('Y-m-d H:i:s', time() - 8 * 86400)]);
    $m4 = qris_match_notification($db, $log4);
    ck('window C notifikasi tertunda (notif_time -8 hari, tiba kini) tertahan ledger',
        ($m4['via'] ?? '') === 'manual-ledger' && profStatus($db, $p4) === 'UNPAID');
    $note4 = (string)logRow($db, $log4)['apply_note'];
    ck('window C catatan menyebut idtrx manual (bukti tertahan)', strpos($note4, 'INV-A39-W4X') !== false);
    $f4 = qris_force_match($db, $log4, 'a39-operator', 'A39BUKTIWIN0001', $p4, 'lainnya');
    ck('window C lepas berbukti lunas + jejak', !empty($f4['applied'])
        && stripos((string)logRow($db, $log4)['apply_note'], 'lepas-tahan-manual-ledger') !== false);
    // D kode NULL + backdate attempt via finance: tanggal server menutup bypass
    $pel = $PELS[4];
    $p5 = mkProf($db, $pel, 'W5', 650000, null, "DATE_SUB(CURDATE(),INTERVAL 2 DAY)");
    $p6 = mkProf($db, $pel, 'W6', 650000, 235, "DATE_SUB(CURDATE(),INTERVAL 1 DAY)");
    $amt6 = expNom(650000, 235);
    [$code, $out] = finance('POST', 'a39-finance', 'valid', $pel);
    $row5 = q1($db, "SELECT tanggal_pembayaran FROM pemasukan WHERE idtrx='INV-A39-W5'");
    ck('window D kode NULL manual 200 kode-unik-null tanggal server',
        $code === 200 && strpos($out, 'kode-unik-null') !== false && $row5 && $row5['tanggal_pembayaran'] === date('Y-m-d'));
    $log6 = mkLog($db, 'W6L', $amt6);
    $m6 = qris_match_notification($db, $log6);
    ck('window D kode NULL event tertahan identitas ledger 7 hari',
        ($m6['via'] ?? '') === 'manual-ledger' && profStatus($db, $p6) === 'UNPAID');
    // E kode NULL legacy >7 hari: Audit41 karantina pelanggan+dasar
    // permanen (sebelumnya residual lunas di audit39/40 kasus E)
    $pel = $PELS[5];
    $p7 = mkProf($db, $pel, 'W7', 660000, 236);
    $amt7 = expNom(660000, 236);
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A39-W7X',$pel,'A39 Test','A39-Profile','660000',DATE_SUB(CURDATE(),INTERVAL 8 DAY),'Manual','a39-legacy')");
    $log7 = mkLog($db, 'W7L', $amt7);
    $m7 = qris_match_notification($db, $log7);
    ck('window E kode NULL legacy >7 hari karantina permanen Audit41',
        ($m7['via'] ?? '') === 'manual-ledger' && profStatus($db, $p7) === 'UNPAID');
    // F auto-first: manual <10 menit 409, sesudah 601 dtk boleh
    $pel = $PELS[6];
    $p8 = mkProf($db, $pel, 'W8', 670000, 237, "DATE_SUB(CURDATE(),INTERVAL 2 DAY)");
    $p9 = mkProf($db, $pel, 'W9', 670000, 237, "DATE_SUB(CURDATE(),INTERVAL 1 DAY)");
    $amt9 = expNom(670000, 237);
    $log9 = mkLog($db, 'W9L', $amt9, ['status' => 'matched', 'mpel' => $pel, 'mprof' => $p9]);
    ck('window F auto-first lunas', !empty(qris_apply_payment($db, $log9)['applied']) && profStatus($db, $p9) === 'PAID');
    [$code] = finance('POST', 'a39-finance', 'valid', $pel);
    ck('window F manual <10 menit sesudah auto 409 tanpa ledger baru',
        $code === 409 && profStatus($db, $p8) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A39-W8'") === 0);
    $db->query("UPDATE qris_spent_claims SET created_at=DATE_SUB(NOW(),INTERVAL 601 SECOND) WHERE amount=$amt9");
    [$code, $out] = finance('POST', 'a39-finance', 'valid', $pel);
    ck('window F manual sesudah 601 dtk boleh exists-old',
        $code === 200 && strpos($out, 'exists-old') !== false && profStatus($db, $p8) === 'PAID');
    // G batas 590 dtk masih 409
    $pel = $PELS[7];
    $p10 = mkProf($db, $pel, 'W10', 680000, 238, "DATE_SUB(CURDATE(),INTERVAL 2 DAY)");
    $p11 = mkProf($db, $pel, 'W11', 680000, 238, "DATE_SUB(CURDATE(),INTERVAL 1 DAY)");
    $amt11 = expNom(680000, 238);
    $log11 = mkLog($db, 'W11L', $amt11, ['status' => 'matched', 'mpel' => $pel, 'mprof' => $p11]);
    ck('window G auto-first lunas', !empty(qris_apply_payment($db, $log11)['applied']));
    $db->query("UPDATE qris_spent_claims SET created_at=DATE_SUB(NOW(),INTERVAL 590 SECOND) WHERE amount=$amt11");
    [$code] = finance('POST', 'a39-finance', 'valid', $pel);
    ck('window G manual pada umur klaim 590 dtk 409', $code === 409 && profStatus($db, $p10) === 'UNPAID');
    $db->query("UPDATE qris_spent_claims SET created_at=DATE_SUB(NOW(),INTERVAL 601 SECOND) WHERE amount=$amt11");
    [$code] = finance('POST', 'a39-finance', 'valid', $pel);
    ck('window G manual pada umur klaim 601 dtk 200', $code === 200 && profStatus($db, $p10) === 'PAID');
    hasil('WINDOW');
}
if ($mode === 'explain') {
    $r = $db->query("SHOW INDEX FROM pemasukan");
    while ($row = $r->fetch_assoc()) echo "index {$row['Key_name']}({$row['Column_name']})\n";
    echo "pemasukan total=" . qn($db, "SELECT COUNT(*) n FROM pemasukan")
       . " manual7d=" . qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE metode='Manual' AND tanggal_pembayaran BETWEEN DATE_SUB(CURDATE(),INTERVAL 7 DAY) AND DATE_ADD(CURDATE(),INTERVAL 1 DAY)") . "\n";
    $sql = "EXPLAIN SELECT m.id_pembayaran, m.idtrx FROM pemasukan m LEFT JOIN proforma p ON p.idtrx = REPLACE(m.idtrx, 'INV-', 'PRO-') WHERE m.metode = 'Manual' AND m.tanggal_pembayaran BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND DATE_ADD(CURDATE(), INTERVAL 1 DAY) AND (CAST(m.tagihan AS DECIMAL(14,2)) = 614501 OR CAST(m.tagihan AS DECIMAL(14,2)) = 610000 OR m.id_pelanggan = 999999870 OR p.kode_unik IS NOT NULL)";
    $r = $db->query($sql);
    while ($row = $r->fetch_assoc()) echo "EXPLAIN " . json_encode($row) . "\n";
    ck('explain query ledger 7 hari berjalan', true);
    hasil('EXPLAIN');
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture proforma 0', qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A39-%'") === 0);
    ck('cleanup fixture log 0', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A39-%'") === 0);
    ck('cleanup fixture pemasukan 0', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A39-%'") === 0);
    ck('cleanup fixture pelanggan/users 0',
        qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0
        && qn($db, "SELECT COUNT(*) n FROM users WHERE username LIKE 'a39-%'") === 0);
    ck('cleanup outbox 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0);
    ck('cleanup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    hasil('CLEANUP');
}
echo "mode tidak dikenal\n"; exit(2);
