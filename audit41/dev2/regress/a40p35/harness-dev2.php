<?php
// Harness audit40 deV2: replay ledger legacy >7 hari sesudah backfill.
// Mode: state|setup|replay|cleanup. Fixture A40, pelanggan 999999840..835.
// Drive menjalankan backfill-dev2.php di antara setup dan replay.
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
function expNom($b, $k) { return qris_expected_nominal($b, $k); }
function hasil($m) { global $pass, $fail; echo "HASIL $m: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0); }
$PELS = range(999999840, 999999835);
$AMTS = [916611, 920000, 926682, 930000, 936753, 940000, 946824];
function cleanAll($db) {
    global $PELS, $AMTS;
    $ids = []; $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A40-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    if ($ids) { $il = implode(',', $ids);
        foreach (['qris_spent_claims','qris_effect_failed_log','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
    }
    // klaim fixture: hanya nominal fixture unik A40 (diassert belum ada saat setup)
    $db->query("DELETE FROM qris_spent_claims WHERE amount IN (" . implode(',', $AMTS) . ")");
    $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A40%' OR payload LIKE '%99999984%' OR payload LIKE '%99999983%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE router LIKE 'A40-%' OR id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM qris_legacy_quarantine_claims WHERE id_pelanggan IN (" . implode(',', $PELS) . ")"); // Audit41
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A40-%'");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A40-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A40-%'");
    $db->query("DELETE FROM audit_log WHERE detail LIKE 'INV-A40-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A40-%'");
}
function mkPel($db, $pel) {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pel,'A40 Test','A40-Profile','','','a40-" . substr((string)$pel, -3) . "',100000,CURDATE(),'A40-fixture',0,'UNPAID',0,'A40-FAKE','0',NULL)");
}
function mkProf($db, $pel, $suf, $base, $kode, $status = 'UNPAID') {
    $kodeSql = $kode === null ? 'NULL' : (int)$kode;
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A40-$suf','A40-FAKE',$pel,'A40 Test','A40-Profile',$base,CURDATE(),$base,'$status',$kodeSql)");
    return (int)$db->insert_id;
}
function mkLedger($db, $pel, $suf, $tagihan, $daysAgo) {
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A40-$suf',$pel,'A40 Test','A40-Profile','$tagihan',DATE_SUB(CURDATE(),INTERVAL $daysAgo DAY),'Manual','a40-legacy')");
    return (int)$db->insert_id;
}
function mkLog($db, $suf, $amount) {
    $text = $db->real_escape_string('Rp ' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.');
    $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A40','com.gojek.gopaymerchant',$amount,'Pembayaran QRIS statis diterima','$text',NOW(),'A40-LOG$suf','logged','{}')");
    $id = (int)$db->insert_id; echo "log $suf id=$id amount=$amount\n"; return $id;
}
function profStatus($db, $id) { $r = q1($db, "SELECT status FROM proforma WHERE id=" . (int)$id); return $r ? $r['status'] : null; }
function profId($db, $suf) { $r = q1($db, "SELECT id FROM proforma WHERE idtrx='PRO-A40-$suf'"); return $r ? (int)$r['id'] : 0; }
$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P998=" . json_encode(q1($db, "SELECT status_pembayaran,masa_aktif,poin,jatuhTempo FROM pelanggan WHERE id_pelanggan=999999998")) . "\n";
    echo "918logged=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'")
       . " outbox=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox")
       . " klaim=" . qn($db, "SELECT COUNT(*) n FROM qris_spent_claims") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    foreach ($AMTS as $a) ck("setup nominal fixture $a belum terklaim", qris_spent_claim_lookup($db, qris_spent_account(), $a) === null);
    $db->query("INSERT INTO router (router,host,user,password,port) VALUES ('A40-FAKE','127.0.0.1','a40','a40',7128)");
    foreach ($PELS as $p) mkPel($db, $p);
    // B: ledger legacy tagihan=nominal event persis, -8 hari, tanpa join kandidat
    mkProf($db, $PELS[0], 'B1', 910000, 241);
    mkProf($db, $PELS[0], 'B2', 910000, 241);
    mkLedger($db, $PELS[0], 'BX', expNom(910000, 241), 8);
    // K: ledger tagihan=dasar, proforma manual PAID berkode (join INV->PRO K1)
    mkProf($db, $PELS[1], 'K1', 920000, 242, 'PAID');
    mkProf($db, $PELS[1], 'K2', 920000, 242);
    mkLedger($db, $PELS[1], 'K1', 920000, 8);
    // E: kode-NULL/dasar saja, -8 hari (residual identitas)
    mkProf($db, $PELS[2], 'E1', 930000, 243);
    mkLedger($db, $PELS[2], 'EX', 930000, 8);
    // W: ledger hari ini dasar saja (lapis jendela 7 hari)
    mkProf($db, $PELS[3], 'W1', 940000, 244);
    mkLedger($db, $PELS[3], 'WX', 940000, 0);
    ck('setup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    hasil('SETUP');
}
if ($mode === 'replay') {
    // B tertahan klaim backfill, rematch tetap tertahan, lepas berbukti lunas,
    // replay kedua sesudah lepas tetap tertahan (tidak lunas ganda).
    $amtB = expNom(910000, 241); $pB1 = profId($db, 'B1'); $pB2 = profId($db, 'B2');
    $cl = qris_spent_claim_lookup($db, qris_spent_account(), $amtB);
    ck('replay B klaim backfill tertanam (manual-ledger-backfill)', $cl && $cl['claim_kind'] === 'manual-ledger-backfill');
    $logB = mkLog($db, 'B1', $amtB);
    $m = qris_match_notification($db, $logB); echo json_encode($m) . "\n";
    ck('replay B legacy>7hari tertahan karantina, kandidat UNPAID', ($m['via'] ?? '') === 'spent-claim' && profStatus($db, $pB1) === 'UNPAID');
    $rm = qris_rematch_log($db, $logB, 'a40-operator');
    ck('replay B rematch otomatis tetap tertahan', empty($rm['applied']) && profStatus($db, $pB1) === 'UNPAID');
    $lr = q1($db, "SELECT match_status, applied_at, spent_of_log_id FROM qris_notif_log WHERE id=$logB");
    ck('replay B bukti tertahan terjaga (logged, belum applied)', $lr['match_status'] === 'logged' && $lr['applied_at'] === null);
    $f = qris_force_match($db, $logB, 'a40-operator', 'A40BUKTIB0000001', $pB1, 'lainnya');
    echo json_encode($f) . "\n";
    ck('replay B pembayaran asli berbeda lepas berbukti lunas', !empty($f['applied']) && profStatus($db, $pB1) === 'PAID');
    ck('replay B ikatan bukti tercatat', qn($db, "SELECT COUNT(*) n FROM qris_evidence_bindings WHERE log_id=$logB") >= 1);
    $logB2 = mkLog($db, 'B2', $amtB);
    $m2 = qris_match_notification($db, $logB2); echo json_encode($m2) . "\n";
    ck('replay B kedua sesudah lepas tetap tertahan, B2 UNPAID (tidak lunas ganda)',
        ($m2['status'] ?? '') === 'logged' && (!empty($m2['spent']) || ($m2['via'] ?? '') === 'spent-claim')
        && profStatus($db, $pB2) === 'UNPAID');
    // K: nominal harapan dari kode proforma manual tertahan
    $amtK = expNom(920000, 242); $pK2 = profId($db, 'K2');
    $clK = qris_spent_claim_lookup($db, qris_spent_account(), $amtK);
    ck('replay K klaim nominal-harapan tertanam', $clK && $clK['claim_kind'] === 'manual-ledger-backfill');
    $logK = mkLog($db, 'K2', $amtK);
    $mk = qris_match_notification($db, $logK); echo json_encode($mk) . "\n";
    ck('replay K legacy kode-ada >7hari tertahan, kandidat UNPAID', ($mk['via'] ?? '') === 'spent-claim' && profStatus($db, $pK2) === 'UNPAID');
    $fk = qris_force_match($db, $logK, 'a40-operator', 'A40BUKTIK0000001', $pK2, 'lainnya');
    ck('replay K lepas berbukti lunas', !empty($fk['applied']) && profStatus($db, $pK2) === 'PAID');
    // E: kode-NULL dasar saja — Audit41 karantina pelanggan+dasar
    // permanen (audit40 residual terbukti lunas, kini tertahan).
    $amtE = expNom(930000, 243); $pE1 = profId($db, 'E1');
    $clE = qris_spent_claim_lookup($db, qris_spent_account(), 930000);
    ck('residual E klaim tagihan-dasar tertanam', $clE && $clE['claim_kind'] === 'manual-ledger-backfill');
    $logE = mkLog($db, 'E1', $amtE);
    $me = qris_match_notification($db, $logE); echo json_encode($me) . "\n";
    $ae = ($me['status'] ?? '') === 'matched' ? qris_apply_payment($db, $logE) : ['applied' => false];
    echo "KARANTINA-E hasil match=" . json_encode($me) . " applied=" . json_encode($ae) . " proforma=" . profStatus($db, $pE1) . "\n";
    ck('KARANTINA-E Audit41 kode-NULL dasar>7hari event nominal-harapan tertahan',
        ($me['via'] ?? '') === 'manual-ledger' && profStatus($db, $pE1) === 'UNPAID');
    // W: jendela 7 hari lapis kedua tetap menahan identitas pelanggan+dasar
    $amtW = expNom(940000, 244); $pW1 = profId($db, 'W1');
    $logW = mkLog($db, 'W1', $amtW);
    $mw = qris_match_notification($db, $logW); echo json_encode($mw) . "\n";
    ck('jendela7hari W ledger hari ini dasar saja tertahan manual-ledger, kandidat UNPAID',
        ($mw['via'] ?? '') === 'manual-ledger' && profStatus($db, $pW1) === 'UNPAID');
    hasil('REPLAY');
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture proforma/log/pemasukan/pelanggan 0',
        qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A40-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A40-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A40-%'") === 0
        && qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0);
    ck('cleanup klaim fixture 0', qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE amount IN (" . implode(',', $AMTS) . ")") === 0);
    ck('cleanup outbox 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0);
    ck('cleanup 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    hasil('CLEANUP');
}
echo "mode tidak dikenal\n"; exit(2);
