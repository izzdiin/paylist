<?php
// Harness Audit42-A deV2 staging: scope akun operation_key di
// finance/in.php (lookup/update/replay). Fixture A42D saja;
// cleanup kepemilikan eksplisit + assert klaim nonfixture dan
// log 918/919/920 utuh.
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
function hasil($m) { global $pass, $fail; echo "HASIL $m: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0); }
$PELS = range(999999730, 999999721);
$BASES = [971000,972000,973000,974000,975000,976000,977000,978000];
function nonfixtureState($db) {
    global $BASES;
    $amts = [];
    foreach ($BASES as $b) foreach ([271,272,273] as $k) $amts[] = qris_expected_nominal($b, $k);
    $r = $db->query("SELECT account,claim_key,amount,log_id,proforma_id,claim_kind FROM qris_spent_claims WHERE amount NOT IN (" . implode(',', $amts) . ") ORDER BY account,claim_key");
    $rows = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
    $log = $db->query("SELECT id,match_status,applied_at,amount,spent_of_log_id FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id");
    return ['claims' => hash('sha256', json_encode($rows)) . ':' . count($rows),
            'log918' => hash('sha256', json_encode($log ? $log->fetch_all(MYSQLI_ASSOC) : []))];
}
function cleanAll($db) {
    global $PELS;
    $pelList = implode(',', $PELS);
    $db->query("DELETE FROM qris_legacy_quarantine_claims WHERE id_pelanggan IN ($pelList)");
    $db->query("DELETE c FROM qris_spent_claims c JOIN proforma p ON p.id=c.proforma_id WHERE p.idtrx LIKE 'PRO-A42D-%'");
    $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A42D%'");
    $db->query("DELETE o FROM qris_effect_outbox o JOIN proforma p ON p.id=o.log_id WHERE o.source='manual' AND p.idtrx LIKE 'PRO-A42D-%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE router LIKE 'A42D-%' OR id_pelanggan IN ($pelList)");
    $db->query("DELETE o FROM qris_manual_operations o JOIN proforma p ON p.id=o.proforma_id WHERE p.idtrx LIKE 'PRO-A42D-%'");
    $db->query("DELETE FROM qris_manual_operations WHERE id_pelanggan IN ($pelList)");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A42D-%'");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A42D-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A42D-%'");
    $db->query("DELETE FROM audit_log WHERE detail LIKE 'INV-A42D-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN ($pelList)");
    $db->query("DELETE FROM router WHERE router LIKE 'A42D-%'");
    $db->query("DELETE FROM users WHERE username LIKE 'a42d-%'");
}
function mkPel($db, $pel) {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pel,'A42D Test','A42D-Profile','','','a42d-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A42D-fixture',0,'UNPAID',0,'A42D-FAKE','0',NULL)");
    if ($db->error) echo "mkPel err {$db->error}\n";
}
function mkProf($db, $pel, $suf, $base, $kode) {
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A42D-$suf','A42D-FAKE',$pel,'A42D Test','A42D-Profile',$base,CURDATE(),$base,'UNPAID',$kode)");
    if ($db->error) echo "mkProf err {$db->error}\n";
    return (int)$db->insert_id;
}
function profStatus($db, $id) { $r = q1($db, "SELECT status FROM proforma WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function manual($user, $pel, $prof, $opkey) {
    $cmd = 'php /tmp/a42-runner-dev2.php POST ' . escapeshellarg($user)
         . ' valid ' . escapeshellarg((string)$pel)
         . ' ' . escapeshellarg((string)$prof) . ' ' . escapeshellarg((string)$opkey) . ' 2>/dev/null';
    $out = shell_exec($cmd);
    preg_match('/CODE=(\d+)/', (string)$out, $m);
    echo "manual $user pel=$pel prof=$prof op=$opkey => " . trim(preg_replace('/\s+/', ' ', (string)$out)) . "\n";
    return [(int)($m[1] ?? 0), (string)$out];
}
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "nonfixture=" . json_encode(nonfixtureState($db))
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox")
       . " prov=" . qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning")
       . " account=" . qris_spent_account() . "\n";
    echo "fixture proforma=" . qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A42D-%'")
       . " operasi=" . qn($db, "SELECT COUNT(*) n FROM qris_manual_operations WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    $db->query("INSERT INTO router (router,host,user,password,port) VALUES ('A42D-FAKE','127.0.0.1','a42d','a42d',7128)");
    foreach ($PELS as $p) mkPel($db, $p);
    $db->query("INSERT INTO users (username,password,role,router) VALUES ('a42d-finance','x','finance','A42D-FAKE'),('a42d-operator','x','operator','All')");
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    file_put_contents('/tmp/a42-nonfixture-dev2.json', json_encode(nonfixtureState($db)));
    echo "nonfixture awal " . json_encode(nonfixtureState($db)) . " account=" . qris_spent_account() . "\n";
    hasil('SETUP');
}
if ($mode === 'operation') {
    $account = qris_spent_account();
    // Replay sah akun ini (kontrol positif).
    $pel = $PELS[0]; $p1 = mkProf($db, $pel, 'OP1', $BASES[0], 271);
    $p2 = mkProf($db, $pel, 'OP2', $BASES[0], 272);
    [$c1] = manual('a42d-finance', $pel, $p1, 'a42d-op-00000001');
    $hash1 = hash('sha256', 'a42d-op-00000001');
    $op1 = q1($db, "SELECT account,status FROM qris_manual_operations WHERE operation_key_hash='$hash1'");
    ck('D-OP settle akun ini + binding account tersimpan',
        $c1 === 200 && profStatus($db, $p1) === 'PAID' && $op1
        && (string)$op1['account'] === $account && $op1['status'] === 'settled');
    [$c2, $o2] = manual('a42d-finance', $pel, $p1, 'a42d-op-00000001');
    ck('D-OP replay sah akun ini hasil lama, invoice berikut utuh',
        $c2 === 200 && strpos($o2, '"replay":true') !== false && profStatus($db, $p2) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A42D-OP%'") === 1);
    // Bound akun lain.
    $pelB = $PELS[1]; $p3 = mkProf($db, $pelB, 'OP3', $BASES[1], 271);
    $hashB = hash('sha256', 'a42d-op-acctbound1');
    $db->query("INSERT INTO qris_manual_operations (operation_key_hash,account,proforma_id,id_pelanggan,username,status) VALUES ('$hashB','a42d-akun-lain',$p3,$pelB,'a42d-finance','bound')");
    [$c3, $o3] = manual('a42d-finance', $pelB, $p3, 'a42d-op-acctbound1');
    ck('D-OP bound akun lain lookup 409, invoice utuh, baris akun lain utuh',
        $c3 === 409 && profStatus($db, $p3) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM qris_manual_operations WHERE operation_key_hash='$hashB'") === 1
        && q1($db, "SELECT account,status FROM qris_manual_operations WHERE operation_key_hash='$hashB'")['status'] === 'bound'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A42D-OP3'") === 0);
    // Settled akun lain: replay tidak boleh mengembalikan sukses lama.
    $p4 = mkProf($db, $pelB, 'OP4', $BASES[1], 272);
    $hashC = hash('sha256', 'a42d-op-acctsettled1');
    $db->query("INSERT INTO qris_manual_operations (operation_key_hash,account,proforma_id,id_pelanggan,username,status,http_code,result_json,idtrx) VALUES ('$hashC','a42d-akun-lain',$p4,$pelB,'a42d-finance','settled',200,'{\"success\":true}','INV-A42D-OP4')");
    [$c4, $o4] = manual('a42d-finance', $pelB, $p4, 'a42d-op-acctsettled1');
    ck('D-OP settled akun lain replay 409 (bukan sukses lama), invoice utuh',
        $c4 === 409 && strpos($o4, '"replay":true') === false && profStatus($db, $p4) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A42D-OP4'") === 0);
    // Rejected akun lain.
    $p5 = mkProf($db, $pelB, 'OP5', $BASES[1], 273);
    $hashD = hash('sha256', 'a42d-op-acctrejected1');
    $db->query("INSERT INTO qris_manual_operations (operation_key_hash,account,proforma_id,id_pelanggan,username,status,http_code,result_json) VALUES ('$hashD','a42d-akun-lain',$p5,$pelB,'a42d-finance','rejected',409,'{\"success\":false}')");
    [$c5, $o5] = manual('a42d-finance', $pelB, $p5, 'a42d-op-acctrejected1');
    ck('D-OP rejected akun lain replay 409 binding, invoice utuh',
        $c5 === 409 && strpos($o5, 'akun') !== false && profStatus($db, $p5) === 'UNPAID');
    // Invoice reassignment (pelanggan berubah) tetap 409.
    $pelC = $PELS[2]; $pelOther = $PELS[3];
    $p6 = mkProf($db, $pelC, 'OP6', $BASES[2], 271);
    $hashE = hash('sha256', 'a42d-op-reassign01');
    $db->query("INSERT INTO qris_manual_operations (operation_key_hash,account,proforma_id,id_pelanggan,username,status) VALUES ('$hashE','$account',$p6,$pelC,'a42d-finance','bound')");
    $db->query("UPDATE proforma SET id_pelanggan=$pelOther WHERE id=$p6");
    // Pelanggan baru harus dalam scope router finance yang sama.
    [$c6] = manual('a42d-finance', $pelOther, $p6, 'a42d-op-reassign01');
    ck('D-OP bound invoice reassignment 409, invoice utuh',
        $c6 === 409 && profStatus($db, $p6) === 'UNPAID'
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A42D-OP6'") === 0);
    hasil('OPERATION');
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture proforma 0', qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A42D-%'") === 0);
    ck('cleanup fixture operasi/pelanggan 0',
        qn($db, "SELECT COUNT(*) n FROM qris_manual_operations WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0
        && qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0);
    ck('918/919/920 tetap logged', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL") === 3);
    $awal = json_decode((string)@file_get_contents('/tmp/a42-nonfixture-dev2.json'), true);
    $akhir = nonfixtureState($db);
    echo "nonfixture awal=" . json_encode($awal) . " akhir=" . json_encode($akhir) . "\n";
    ck('klaim nonfixture + 918 tidak berubah (hash)', $awal === $akhir);
    hasil('CLEANUP');
}
echo "mode tidak dikenal: $mode\n"; exit(2);
