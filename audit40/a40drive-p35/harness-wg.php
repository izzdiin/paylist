<?php
// Harness audit40 warganet: replay ledger manual legacy >7 hari sesudah
// backfill. Mode: state|setup|replay|cleanup. Fixture A40 pel 999999840..835.
// Drive menjalankan backfill-wg.php di antara setup dan replay.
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
function hasil($m) { global $pass, $fail; echo "HASIL $m: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0); }
$PELS = range(999999840, 999999835);
$AMTS = [916511, 930000, 936653, 956794];
function cleanAll($db) {
    global $PELS, $AMTS;
    $ids = []; $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A40-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    if ($ids) { $il = implode(',', $ids);
        foreach (['paylist_effect_failed_log','paylist_effect_outbox','paylist_receipt_claims','paylist_evidence_watch','paylist_evidence_bindings','paylist_spent_claims','paylist_manual_releases'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
    }
    $db->query("DELETE FROM paylist_spent_claims WHERE amount IN (" . implode(',', $AMTS) . ")");
    $db->query("DELETE FROM paylist_spent_amount_locks WHERE account='warganet' AND amount IN (" . implode(',', $AMTS) . ")");
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A40%'");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE router LIKE 'A40-%' OR id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A40-%' OR idtrx LIKE 'A40-%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A40-%'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A40-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A40-%'");
}
function mkPel($db, $pel) {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A40 Test','A40-Profile','','','a40-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A40-fixture',0,'UNPAID',0,'A40-FAKE','0')");
}
function mkPay($db, $pel, $suf, $base, $kode) {
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A40-$suf','$pel','A40 Test','A40-Profile',$base,'UNPAID',$kode,NOW())");
    return (int)$db->insert_id;
}
function mkLedger($db, $pel, $suf, $tagihan, $daysAgo) {
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('INV-A40-$suf',$pel,'A40 Test','A40-Profile','$tagihan',DATE_SUB(CURDATE(),INTERVAL $daysAgo DAY),'manual')");
    return (int)$db->insert_id;
}
function mkLog($db, $suf, $amount) {
    $text = $db->real_escape_string('Rp' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.');
    $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A40','com.gopay.merchant',$amount,'GoPay Merchant','$text',NOW(),'A40-LOG$suf','logged','{}')");
    $id = (int)$db->insert_id; echo "log $suf id=$id amount=$amount\n"; return $id;
}
function payStatus($db, $id) { $r = q1($db, "SELECT status FROM payment WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function payId($db, $suf) { $r = q1($db, "SELECT id FROM payment WHERE idtrx='A40-$suf'"); return $r ? (int)$r['id'] : 0; }
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P997=" . json_encode(q1($db, "SELECT status_pembayaran,masa_aktif,poin FROM pelanggan WHERE id_pelanggan=999999997")) . "\n";
    echo "918logged=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox")
       . " klaim=" . qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    foreach ($AMTS as $a) ck("setup nominal fixture $a belum terklaim",
        qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE account='warganet' AND amount=$a") === 0);
    $db->query("INSERT INTO router (router,host,user,password) VALUES ('A40-FAKE','127.0.0.1','a40','a40')");
    foreach ($PELS as $p) mkPel($db, $p);
    // B: ledger manual tagihan=nominal event persis -8 hari
    mkPay($db, $PELS[0], 'B1', 910000, 141);
    mkPay($db, $PELS[0], 'B2', 910000, 141);
    mkLedger($db, $PELS[0], 'BX', paylist_expected_nominal(910000, 141), 8);
    // E: ledger dasar saja -8 hari (residual: nominal harapan tak terturunkan)
    mkPay($db, $PELS[1], 'E1', 930000, 143);
    mkLedger($db, $PELS[1], 'EX', 930000, 8);
    // L: pembayaran sah nominal berbeda tanpa klaim
    mkPay($db, $PELS[2], 'L1', 950000, 144);
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    hasil('SETUP');
}
if ($mode === 'replay') {
    $amtB = paylist_expected_nominal(910000, 141); $pB1 = payId($db, 'B1'); $pB2 = payId($db, 'B2');
    ck('replay B klaim backfill tertanam',
        qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE account='warganet' AND amount=$amtB AND identity_key LIKE 'manual-ledger-backfill:%'") === 1);
    $logB = mkLog($db, 'B1', $amtB);
    $m = paylist_match_notification($db, $logB); echo json_encode($m) . "\n";
    ck('replay B legacy>7hari tertahan karantina, kandidat UNPAID',
        ($m['status'] ?? '') === 'logged' && !empty($m['suspected']) && payStatus($db, $pB1) === 'UNPAID');
    $rm = paylist_rematch_log($db, $logB, 'a40-operator'); echo json_encode($rm) . "\n";
    ck('replay B rematch otomatis tetap tertahan', empty($rm['applied']) && payStatus($db, $pB1) === 'UNPAID');
    $rel = paylist_manual_release($db, $logB, 'a40-operator', 'BUKTI-A40-B-00000001', $pB1, 'gopay');
    echo json_encode($rel) . "\n";
    ck('replay B pembayaran asli berbeda lepas berbukti lunas', !empty($rel['applied']) && payStatus($db, $pB1) === 'PAID');
    $logB2 = mkLog($db, 'B2', $amtB);
    $m2 = paylist_match_notification($db, $logB2); echo json_encode($m2) . "\n";
    ck('replay B kedua sesudah lepas tetap tertahan, B2 UNPAID (tidak lunas ganda)',
        ($m2['status'] ?? '') === 'logged' && payStatus($db, $pB2) === 'UNPAID');
    // E residual
    $amtE = paylist_expected_nominal(930000, 143); $pE1 = payId($db, 'E1');
    ck('residual E klaim tagihan-dasar tertanam',
        qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE account='warganet' AND amount=930000 AND identity_key LIKE 'manual-ledger-backfill:%'") === 1);
    $logE = mkLog($db, 'E1', $amtE);
    $me = paylist_match_notification($db, $logE); echo json_encode($me) . "\n";
    $ae = ($me['status'] ?? '') === 'matched' ? paylist_apply_payment($db, $logE) : ['applied' => false];
    echo "RESIDUAL-E hasil match=" . json_encode($me) . " applied=" . json_encode($ae) . " payment=" . payStatus($db, $pE1) . "\n";
    ck('RESIDUAL-E-TERBUKTI dasar-saja>7hari event nominal-harapan lunas (wg tanpa pindai identitas ledger)',
        payStatus($db, $pE1) === 'PAID');
    // L sah berbeda tetap lunas normal
    $amtL = paylist_expected_nominal(950000, 144); $pL1 = payId($db, 'L1');
    $logL = mkLog($db, 'L1', $amtL);
    $ml = paylist_match_notification($db, $logL); echo json_encode($ml) . "\n";
    $al = ($ml['status'] ?? '') === 'matched' ? paylist_apply_payment($db, $logL) : ['applied' => false];
    ck('sah L nominal berbeda tanpa klaim lunas normal', !empty($al['applied']) && payStatus($db, $pL1) === 'PAID');
    hasil('REPLAY');
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture payment/log/pemasukan/pelanggan 0',
        qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A40-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A40-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A40-%' OR idtrx LIKE 'A40-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0);
    ck('cleanup klaim fixture 0', qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount IN (" . implode(',', $AMTS) . ")") === 0);
    ck('cleanup outbox 0', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") === 0);
    ck('cleanup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    hasil('CLEANUP');
}
echo "mode tidak dikenal\n"; exit(2);
