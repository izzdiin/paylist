<?php
// Harness Audit37 deV2 staging — P0 klaim spent durable independen,
// P1 fixture outbox, P2 scan sidik. Dijalankan di container di bawah
// flock singlewriter host (drive menahan cron worker/watchdog/alert).
// Fixture: pelanggan 999999910..999999899, prefix A37, router A37-FAKE.
// Tidak menyentuh log 918/919/920, antrean lama, produksi, warganet.
// Kontak fixture palsu; tidak ada kiriman WA/email sungguhan (flush
// hanya lewat fake gateway/MT di drive P1).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
require_once '/var/www/html/bayarQR/effect_outbox.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($label, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS $label\n"; } else { $fail++; echo "FAIL $label\n"; } }
function q1($db, $sql) { $r = $db->query($sql); return $r ? $r->fetch_assoc() : null; }
function qn($db, $sql) { $r = $db->query($sql); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($base, $kode) { $b = (int)ceil((float)$base); return $b + (int)ceil($b * 0.007) + (int)$kode; }
function pelState($db, $pel) { return q1($db, "SELECT id_pelanggan,status_pembayaran,masa_aktif,poin,jatuhTempo,router,layanan,username FROM pelanggan WHERE id_pelanggan=$pel"); }
function logRow($db, $logId) { return q1($db, "SELECT * FROM qris_notif_log WHERE id=" . (int)$logId); }
$PELS = [999999910,999999909,999999908,999999907,999999906,999999905,999999904,999999903,999999902,999999901,999999900,999999899];
function userOf($pel) { return 'a37-' . substr((string)$pel, -3); }
function mkPelanggan($db, $pel, $layanan = 'A37-Profile', $kontak = true) {
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pel,'A37 Test','$layanan','" . ($kontak ? 'a37-test@example.invalid' : '') . "','" . ($kontak ? '6280000000000' : '') . "','" . userOf($pel) . "',100000,CURDATE(),'A37-fixture-tidak-dipakai',0,'UNPAID',0,'A37-FAKE','0',NULL)");
}
function mkFixture($db, $pel, $suf, $base, $kode, $log = null) {
    $amount = expNom($base, $kode);
    $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A37-$suf'");
    $db->query("DELETE FROM proforma WHERE idtrx='PRO-A37-$suf'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A37-LOG$suf'");
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A37-$suf','A37-FAKE',$pel,'A37 Test','A37-Profile', $base, CURDATE(), $base, 'UNPAID', $kode)");
    $profId = (int)$db->insert_id;
    $logId = 0;
    if ($log !== null) {
        $pkg = $log['pkg']; $title = $db->real_escape_string($log['title']); $text = $db->real_escape_string($log['text']);
        $nt = $db->real_escape_string($log['notif_time'] ?? '2026-12-12 10:00:00');
        $recv = $log['recv'] ?? null; $recvSql = $recv === null ? 'DEFAULT' : $recv;
        $status = $log['status'] ?? 'logged'; $mpel = $status === 'matched' ? (string)$pel : 'NULL'; $mprof = $status === 'matched' ? (string)$profId : 'NULL';
        $db->query("INSERT INTO qris_notif_log (device, source_pkg, amount, raw_title, raw_text, notif_time, received_at, dedupe_key, match_status, matched_id_pelanggan, matched_id_proforma, payload_json) VALUES ('A37','$pkg',$amount,'$title','$text','$nt',$recvSql,'A37-LOG$suf','$status',$mpel,$mprof,'{}')");
        $logId = (int)$db->insert_id;
    }
    echo "fixture $suf: pel=$pel proforma=$profId log=$logId amount=$amount\n";
    return [$profId, $logId, $amount];
}
function mkLogOnly($db, $suf, $amount, $pkg, $title, $text, $notifTime = '2026-12-12 10:00:00', $recv = null, $status = 'logged', $mpel = null, $mprof = null) {
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A37-LOG$suf'");
    $t = $db->real_escape_string($title); $x = $db->real_escape_string($text); $nt = $db->real_escape_string($notifTime);
    $recvSql = $recv === null ? 'DEFAULT' : $recv;
    $mpelSql = $mpel === null ? 'NULL' : (int)$mpel; $mprofSql = $mprof === null ? 'NULL' : (int)$mprof;
    $db->query("INSERT INTO qris_notif_log (device, source_pkg, amount, raw_title, raw_text, notif_time, received_at, dedupe_key, match_status, matched_id_pelanggan, matched_id_proforma, payload_json) VALUES ('A37','$pkg',$amount,'$t','$x','$nt',$recvSql,'A37-LOG$suf','$status',$mpelSql,$mprofSql,'{}')");
    $logId = (int)$db->insert_id;
    echo "log-only $suf: log=$logId amount=$amount status=$status\n";
    return $logId;
}
function cleanTest($db, $sufs, $pels) {
    $ids = [];
    $cond = implode(' OR ', array_map(function ($s) use ($db) { return "dedupe_key='A37-LOG" . $db->real_escape_string($s) . "'"; }, $sufs));
    $r = $db->query("SELECT id FROM qris_notif_log WHERE $cond");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    if ($ids) {
        $il = implode(',', $ids);
        // Klaim spent fixture dihapus eksplisit SEBELUM log-nya:
        // klaim memang dirancang hidup sesudah log terhapus.
        $db->query("DELETE FROM qris_spent_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_effect_failed_log WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_effect_outbox WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_receipt_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_watch WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_bindings WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_alert_outbox WHERE log_id IN ($il)");
        $db->query("DELETE FROM report WHERE target='6280000000000'");
    }
    foreach ($sufs as $suf) {
        $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A37-$suf'");
        $db->query("DELETE FROM proforma WHERE idtrx='PRO-A37-$suf'");
        $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A37-LOG$suf'");
    }
    foreach ($pels as $p) {
        $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan=" . (int)$p);
        $db->query("UPDATE pelanggan SET status_pembayaran='UNPAID', masa_aktif='0', poin=0, jatuhTempo=NULL WHERE id_pelanggan=" . (int)$p);
    }
}
function claimRow($db, $amount, $account = null) {
    return qris_spent_claim_lookup($db, $account ?? qris_spent_account(), (int)$amount);
}
function gopayText($amount) { return 'Rp ' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.'; }

$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P998=" . json_encode(pelState($db, 999999998)) . " (harus PAID/330/10/2027-11-06)\n";
    echo "outbox total=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") . " prov total=" . qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning") . "\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") . "\n";
    echo "fixture A37 proforma=" . qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A37-%'") . " log=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A37-%'") . " pelanggan=" . qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") . "\n";
    echo "klaim spent total=" . qn($db, "SELECT COUNT(*) n FROM qris_spent_claims") . " backfill=" . qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE claim_kind='backfill'") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    // Bersihkan sisa fixture A37 saja (klaim fixture via log-nya).
    $ids = [];
    $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A37-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    if ($ids) {
        $il = implode(',', $ids);
        $db->query("DELETE FROM qris_spent_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_effect_outbox WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_receipt_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_watch WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_bindings WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_alert_outbox WHERE log_id IN ($il)");
    }
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A37-%'");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A37-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A37-%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A37-%'");
    $db->query("INSERT INTO router (router,host,user,password,port) VALUES ('A37-FAKE','127.0.0.1','a37','a37',7128)");
    foreach ($PELS as $p) mkPelanggan($db, $p);
    echo "outbox=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") . " (harap 0)\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") . " (harap 3)\n";
    echo "klaim backfill=" . qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE claim_kind='backfill'") . "\n";
    echo "HASIL SETUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

// --- P0 persiapan lomba: dua log berbeda, dedupe berbeda, dua invoice
// nominal sama, keduanya matched (simulasi match sebelum apply). ---
if ($mode === 'p0-race-prep') {
    [$pA, $lA, $amt] = mkFixture($db, 999999910, 'C1', 210000, 211, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText(expNom(210000, 211)), 'status' => 'matched']);
    [$pB, $lB] = mkFixture($db, 999999909, 'C2', 209900, 311, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amt), 'status' => 'matched']);
    ck('p0-race nominal kedua invoice sama', expNom(209900, 311) === $amt);
    ck('p0-race dedupe_key berbeda', logRow($db, $lA)['dedupe_key'] !== logRow($db, $lB)['dedupe_key']);
    ck('p0-race belum ada klaim spent nominal ini', claimRow($db, $amt) === null);
    echo "RACE-LOG-A=$lA RACE-PROF-A=$pA RACE-LOG-B=$lB RACE-PROF-B=$pB RACE-AMOUNT=$amt\n";
    echo "HASIL P0-RACE-PREP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p0-race-check') {
    [$lA, $pA, $lB, $pB, $amt] = [(int)$argv[2], (int)$argv[3], (int)$argv[4], (int)$argv[5], (int)$argv[6]];
    $sA = q1($db, "SELECT status FROM proforma WHERE id=$pA")['status'];
    $sB = q1($db, "SELECT status FROM proforma WHERE id=$pB")['status'];
    ck('p0-race tepat satu proforma PAID', ($sA === 'PAID') xor ($sB === 'PAID'));
    ck('p0-race tepat satu pemasukan', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A37-C1','INV-A37-C2')") === 1);
    $cl = claimRow($db, $amt);
    ck('p0-race klaim spent tepat satu milik pemenang', $cl && ((int)$cl['log_id'] === $lA || (int)$cl['log_id'] === $lB) && qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amt") === 1);
    $wLog = (int)$cl['log_id']; $lLog = $wLog === $lA ? $lB : $lA;
    $lRow = logRow($db, $lLog);
    echo "p0-race log kalah: status={$lRow['match_status']} note={$lRow['apply_note']}\n";
    ck('p0-race log kalah dikarantina logged+belum diterapkan+bukan spent', $lRow['match_status'] === 'logged' && $lRow['applied_at'] === null && $lRow['spent_of_log_id'] === null && $lRow['matched_id_proforma'] === null);
    ck('p0-race catatan kalah menyebut klaim spent + pemilik', stripos((string)$lRow['apply_note'], 'klaim spent') !== false && stripos((string)$lRow['apply_note'], 'log #' . $wLog) !== false);
    $wRow = logRow($db, $wLog);
    ck('p0-race log pemenang applied', $wRow['applied_at'] !== null);
    // Replay ketiga sesudah lomba: matcher menahan via klaim.
    $lR = mkLogOnly($db, 'C3', $amt, 'com.gojek.gopaymerchant', 'Judul berubah total', 'Teks lain sama sekali ' . $amt, '2026-12-12 11:00:00');
    $m = qris_match_notification($db, $lR);
    echo "p0-race match replay ketiga: " . json_encode($m) . "\n";
    ck('p0-race replay ketiga tertahan spent-claim', ($m['via'] ?? '') === 'spent-claim' && (int)($m['suspected_of'] ?? 0) === $wLog);
    cleanTest($db, ['C1', 'C2', 'C3'], [999999910, 999999909]);
    ck('p0-race klaim fixture bersih sesudah cleanup', claimRow($db, $amt) === null);
    echo "HASIL P0-RACE-CHECK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
// Persiapan lomba match+apply bersamaan (dua log logged).
if ($mode === 'p0-matchrace-prep') {
    [$pA, $lx, $amt] = mkFixture($db, 999999910, 'M1', 211000, 212, null);
    [$pB, $ly] = mkFixture($db, 999999909, 'M2', 210900, 312, null);
    $txt = gopayText($amt);
    $lA = mkLogOnly($db, 'M3', $amt, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', $txt, '2026-12-12 10:00:01');
    $lB = mkLogOnly($db, 'M4', $amt, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', $txt, '2026-12-12 10:00:02');
    echo "MRACE-LOG-A=$lA MRACE-PROF-A=$pA MRACE-LOG-B=$lB MRACE-PROF-B=$pB MRACE-AMOUNT=$amt\n";
    echo "HASIL P0-MATCHRACE-PREP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p0-matchrace-check') {
    [$lA, $pA, $lB, $pB, $amt] = [(int)$argv[2], (int)$argv[3], (int)$argv[4], (int)$argv[5], (int)$argv[6]];
    $paid = qn($db, "SELECT COUNT(*) n FROM proforma WHERE id IN ($pA,$pB) AND status='PAID'");
    // Dua kandidat nominal sama -> matcher ambiguous untuk keduanya
    // adalah hasil sah juga (0 settlement, tanpa silent drop); yang
    // dilarang adalah 2 settlement.
    ck('p0-matchrace maksimal satu settlement', $paid <= 1);
    ck('p0-matchrace pemasukan == proforma PAID', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A37-M1','INV-A37-M2')") === $paid);
    $rA = logRow($db, $lA); $rB = logRow($db, $lB);
    echo "p0-matchrace A: {$rA['match_status']} note={$rA['apply_note']} | B: {$rB['match_status']} note={$rB['apply_note']}\n";
    ck('p0-matchrace kedua log terlihat operator (logged/ambiguous/matched, tidak hilang)', in_array($rA['match_status'], ['logged','ambiguous','matched'], true) && in_array($rB['match_status'], ['logged','ambiguous','matched'], true));
    ck('p0-matchrace klaim spent <= 1', qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amt") <= 1);
    cleanTest($db, ['M1', 'M2', 'M3', 'M4'], [999999910, 999999909]);
    echo "HASIL P0-MATCHRACE-CHECK: $pass PASS, $fail FAIL (paid=$paid)\n";
    exit($fail ? 1 : 0);
}


if ($mode === 'p0-matchrace1-prep') {
    // Dua log logged, SATU invoice: keduanya matched ke kandidat yang
    // sama, apply berlomba — tepat satu settlement.
    [$pA, $lx, $amt] = mkFixture($db, 999999910, 'N1', 222000, 222, null);
    $txt = gopayText($amt);
    $lA = mkLogOnly($db, 'N2', $amt, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', $txt, '2026-12-12 10:00:01');
    $lB = mkLogOnly($db, 'N3', $amt, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', $txt, '2026-12-12 10:00:02');
    echo "MR1-LOG-A=$lA MR1-PROF=$pA MR1-LOG-B=$lB MR1-AMOUNT=$amt\n";
    echo "HASIL P0-MATCHRACE1-PREP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p0-matchrace1-check') {
    [$lA, $pA, $lB, $amt] = [(int)$argv[2], (int)$argv[3], (int)$argv[4], (int)$argv[5]];
    ck('p0-matchrace1 invoice PAID tepat sekali', q1($db, "SELECT status FROM proforma WHERE id=$pA")['status'] === 'PAID' && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A37-N1'") === 1);
    $cl = claimRow($db, $amt);
    ck('p0-matchrace1 klaim spent tepat satu', $cl && qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amt") === 1);
    $applied = qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN ($lA,$lB) AND applied_at IS NOT NULL");
    ck('p0-matchrace1 tepat satu log applied', $applied === 1);
    $loser = (int)$cl['log_id'] === $lA ? logRow($db, $lB) : logRow($db, $lA);
    echo "p0-matchrace1 log kalah: {$loser['match_status']} note={$loser['apply_note']}\n";
    ck('p0-matchrace1 log kalah terlihat + belum diterapkan', $loser['applied_at'] === null && in_array($loser['match_status'], ['logged','ambiguous','matched'], true) && (string)$loser['apply_note'] !== '');
    cleanTest($db, ['N1','N2','N3'], [999999910]);
    echo "HASIL P0-MATCHRACE1-CHECK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'p0-mutate') {
    // Judul/teks berubah total + notif_time berubah, di luar 72 jam.
    $amt = expNom(212000, 213);
    [$pW, $lW] = mkFixture($db, 999999910, 'T1', 212000, 213, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amt), 'notif_time' => '2026-12-01 10:00:00', 'recv' => '(NOW() - INTERVAL 200 HOUR)', 'status' => 'matched']);
    $rW = qris_apply_payment($db, $lW);
    ck('p0-mutate apply pemenang berhasil', !empty($rW['applied']));
    $cl = claimRow($db, $amt);
    ck('p0-mutate klaim spent tertanam milik pemenang', $cl && (int)$cl['log_id'] === $lW && $cl['claim_kind'] === 'amount');
    [$pN, $lx] = mkFixture($db, 999999909, 'T2', 211900, 313, null);
    $variants = [
        ['T3', 'com.gojek.gopaymerchant', 'Judul Baru Sekali', 'Pembayaran masuk sebesar ' . $amt . ' rupiah, terima kasih.', '2026-12-12 09:00:00'],
        ['T4', 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', gopayText($amt) . ' (kirim ulang)', '2026-12-12 09:01:00'],
        ['T5', '', '', '', ''],
        ['T6', 'id.dana', 'DANA', 'Pembayaran QRIS Rp' . number_format($amt, 0, ',', '.') . ' diterima', '2026-12-12 09:02:00'],
    ];
    foreach ($variants as [$suf, $pkg, $title, $text, $nt]) {
        $lR = mkLogOnly($db, $suf, $amt, $pkg, $title, $text, $nt);
        $m = qris_match_notification($db, $lR);
        echo "p0-mutate-$suf match: " . json_encode($m) . "\n";
        ck("p0-mutate-$suf tertahan dugaan (spent-claim/d20/notif-time)", ($m['status'] ?? '') === 'logged' && !empty($m['suspected']));
        $rR = qris_apply_payment($db, $lR);
        ck("p0-mutate-$suf apply ditolak", empty($rR['applied']));
    }
    ck('p0-mutate invoice baru tetap UNPAID', q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'UNPAID');
    ck('p0-mutate pemasukan tetap 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A37-T1','INV-A37-T2')") === 1);
    cleanTest($db, ['T1','T2','T3','T4','T5','T6'], [999999910, 999999909]);
    echo "HASIL P0-MUTATE: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'p0-ref') {
    // (a) Pemenang ShopeePay ber-ref; replay ref HILANG (GoPay generik).
    $D = '1021571685503701';
    $amtA = expNom(213000, 214);
    $txtS = 'Pembayaran sebesar Rp' . number_format($amtA, 0, ',', '.') . ' telah diterima pada transaksi ' . $D . '.';
    [$pW, $lW] = mkFixture($db, 999999910, 'R1', 213000, 214, ['pkg' => 'com.shopeepay.merchant.id', 'title' => 'ShopeePay Merchant', 'text' => $txtS, 'notif_time' => '2026-12-01 10:00:00', 'recv' => '(NOW() - INTERVAL 200 HOUR)', 'status' => 'matched']);
    ck('p0-ref-a apply pemenang ShopeePay berhasil', !empty(qris_apply_payment($db, $lW)['applied']));
    [$pN, $lx] = mkFixture($db, 999999909, 'R2', 212900, 314, null);
    $lR = mkLogOnly($db, 'R3', $amtA, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', gopayText($amtA), '2026-12-12 09:00:00');
    $m = qris_match_notification($db, $lR);
    echo "p0-ref-a match replay tanpa ref: " . json_encode($m) . "\n";
    ck('p0-ref-a replay tanpa ref tertahan spent-claim', ($m['via'] ?? '') === 'spent-claim' && (int)($m['suspected_of'] ?? 0) === $lW);
    // (b) Replay ref SAMA tetapi nominal/teks berubah -> spent receipt_ref.
    $lR2 = mkLogOnly($db, 'R4', $amtA + 1000, 'com.shopeepay.merchant.id', 'ShopeePay Merchant', 'Pembayaran sebesar Rp' . number_format($amtA + 1000, 0, ',', '.') . ' telah diterima pada transaksi ' . $D . '.', '2026-12-12 09:05:00');
    $m2 = qris_match_notification($db, $lR2);
    echo "p0-ref-b match replay ref sama nominal beda: " . json_encode($m2) . "\n";
    ck('p0-ref-b replay ref sama tertahan spent receipt_ref', !empty($m2['spent']) && ($m2['via'] ?? '') === 'receipt_ref');
    cleanTest($db, ['R1','R2','R3','R4'], [999999910, 999999909]);

    // (c) Pemenang GoPay tanpa ref; replay ref MUNCUL (ShopeePay ref baru,
    // pembayaran QRIS yang sama diberitahu aplikasi kedua).
    $D2 = '1021571685503702';
    $amtB = expNom(214000, 215);
    [$pW2, $lW2] = mkFixture($db, 999999908, 'R5', 214000, 215, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amtB), 'notif_time' => '2026-12-01 10:00:00', 'recv' => '(NOW() - INTERVAL 200 HOUR)', 'status' => 'matched']);
    ck('p0-ref-c apply pemenang GoPay berhasil', !empty(qris_apply_payment($db, $lW2)['applied']));
    [$pN2, $lx2] = mkFixture($db, 999999907, 'R6', 213900, 315, null);
    $txtS2 = 'Pembayaran sebesar Rp' . number_format($amtB, 0, ',', '.') . ' telah diterima pada transaksi ' . $D2 . '.';
    $lR3 = mkLogOnly($db, 'R7', $amtB, 'com.shopeepay.merchant.id', 'ShopeePay Merchant', $txtS2, '2026-12-12 09:10:00');
    $m3 = qris_match_notification($db, $lR3);
    echo "p0-ref-c match replay ref muncul: " . json_encode($m3) . "\n";
    ck('p0-ref-c replay ref muncul tertahan spent-claim', ($m3['via'] ?? '') === 'spent-claim' && (int)($m3['suspected_of'] ?? 0) === $lW2);
    ck('p0-ref-c invoice baru tetap UNPAID + pemasukan 1', q1($db, "SELECT status FROM proforma WHERE id=$pN2")['status'] === 'UNPAID' && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A37-R5','INV-A37-R6')") === 1);
    // Pemulihan: bila ternyata pembayaran asli kedua, operator melepas
    // dengan bukti = ref ShopeePay itu sendiri (provider shopeepay).
    $fm = qris_force_match($db, $lR3, 'a37-operator', 'transaksi ' . $D2, $pN2, 'shopeepay');
    echo "p0-ref-c force-match pemulihan: " . json_encode($fm) . "\n";
    ck('p0-ref-c pemulihan operator berbukti lunas', !empty($fm['applied']) && q1($db, "SELECT status FROM proforma WHERE id=$pN2")['status'] === 'PAID');
    ck('p0-ref-c klaim pelepasan tertanam', qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amtB AND claim_kind='operator-release' AND log_id=$lR3") === 1);
    // Replay ketiga tanpa bukti baru tetap tertahan klaim dasar.
    [$pN3, $lx3] = mkFixture($db, 999999906, 'R8', 213900, 315, null);
    $lR4 = mkLogOnly($db, 'R9', $amtB, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', gopayText($amtB), '2026-12-12 09:20:00');
    $m4 = qris_match_notification($db, $lR4);
    ck('p0-ref-c replay ketiga tetap tertahan', ($m4['status'] ?? '') === 'logged' && !empty($m4['suspected']));
    cleanTest($db, ['R5','R6','R7','R8','R9'], [999999908, 999999907, 999999906]);
    echo "HASIL P0-REF: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'p0-deleted') {
    // Log pemenang dihapus (retensi) / dibalik: klaim tetap menahan.
    $amt = expNom(215000, 216);
    [$pW, $lW] = mkFixture($db, 999999910, 'D1', 215000, 216, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amt), 'notif_time' => '2026-12-01 10:00:00', 'recv' => '(NOW() - INTERVAL 200 HOUR)', 'status' => 'matched']);
    ck('p0-deleted apply pemenang berhasil', !empty(qris_apply_payment($db, $lW)['applied']));
    [$pN, $lx] = mkFixture($db, 999999909, 'D2', 214900, 316, null);
    // Simulasi retensi: hapus baris log pemenang saja (klaim tanpa FK).
    $db->query("DELETE FROM qris_effect_outbox WHERE log_id=$lW");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE log_id=$lW");
    $db->query("DELETE FROM qris_notif_log WHERE id=$lW");
    ck('p0-deleted log pemenang terhapus', logRow($db, $lW) === null);
    $cl = claimRow($db, $amt);
    ck('p0-deleted klaim spent tetap ada sesudah log terhapus', $cl && (int)$cl['log_id'] === $lW);
    $lR = mkLogOnly($db, 'D3', $amt, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', gopayText($amt), '2026-12-12 09:00:00');
    $m = qris_match_notification($db, $lR);
    echo "p0-deleted match replay: " . json_encode($m) . "\n";
    ck('p0-deleted replay tertahan spent-claim (bukan d20: log pemenang sudah tidak ada)', ($m['via'] ?? '') === 'spent-claim' && (int)($m['suspected_of'] ?? 0) === $lW);
    ck('p0-deleted invoice baru UNPAID', q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'UNPAID');
    // Cleanup manual: klaim fixture + sisa.
    $db->query("DELETE FROM qris_spent_claims WHERE amount=$amt");
    cleanTest($db, ['D1','D2','D3'], [999999910, 999999909]);

    // Dibalik (reversal): applied_at dikosongkan + proforma UNPAID lagi.
    $amt2 = expNom(216000, 217);
    [$pW2, $lW2] = mkFixture($db, 999999908, 'D4', 216000, 217, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amt2), 'status' => 'matched']);
    ck('p0-reversed apply pemenang berhasil', !empty(qris_apply_payment($db, $lW2)['applied']));
    $db->query("UPDATE qris_notif_log SET applied_at=NULL, match_status='logged', matched_id_pelanggan=NULL, matched_id_proforma=NULL WHERE id=$lW2");
    $db->query("UPDATE proforma SET status='UNPAID', tanggal_bayar=NULL WHERE id=$pW2");
    $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A37-D4'");
    [$pN2, $lx2] = mkFixture($db, 999999907, 'D5', 215900, 317, null);
    $lR2 = mkLogOnly($db, 'D6', $amt2, 'com.gojek.gopaymerchant', 'Judul lain', 'Teks lain ' . $amt2, '2026-12-12 09:30:00');
    $m2 = qris_match_notification($db, $lR2);
    echo "p0-reversed match replay: " . json_encode($m2) . "\n";
    ck('p0-reversed replay tertahan spent-claim walau log dibalik', ($m2['via'] ?? '') === 'spent-claim');
    // Operator dapat memulihkan pembayaran asli ke invoice baru.
    $fm = qris_force_match($db, $lR2, 'a37-operator', 'bukti-reversal-a37-d6', $pN2, 'gopay');
    ck('p0-reversed pemulihan operator lunas invoice baru', !empty($fm['applied']));
    cleanTest($db, ['D4','D5','D6'], [999999908, 999999907]);
    echo "HASIL P0-DELETED: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'p0-namespace') {
    // Namespace account: klaim account A tidak menahan account B;
    // provider berbeda pada pool yang sama BUKAN namespace baru.
    $amt = expNom(217000, 218);
    $fp = qris_spent_fingerprint_hash($amt, 't', 'x');
    $db->begin_transaction();
    [$okA, , $ownA] = qris_claim_spent($db, 'a37-account-a', $amt, 999999801, null, $fp);
    [$okB, , $ownB] = qris_claim_spent($db, 'a37-account-b', $amt, 999999802, null, $fp);
    [$okA2, $errA2, $ownA2] = qris_claim_spent($db, 'a37-account-a', $amt, 999999803, null, $fp);
    ck('p0-namespace klaim account A berhasil', $okA === true);
    ck('p0-namespace klaim account B nominal sama berhasil (namespace terpisah)', $okB === true);
    ck('p0-namespace klaim kedua account A ditolak pemilik pertama', $okA2 === false && $ownA2 === 999999801);
    ck('p0-namespace claim_key berbeda antar-account', qris_spent_claim_key('a37-account-a', $amt) !== qris_spent_claim_key('a37-account-b', $amt));
    $db->rollback();
    ck('p0-namespace rollback melepas klaim uji', qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE account LIKE 'a37-account-%'") === 0);
    echo "HASIL P0-NAMESPACE: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'p0-genuine-inside') {
    // Pembayaran asli kedua <72 jam, sidik identik: tertahan spent,
    // dipulihkan resolve tertaut berbukti (bukan dipindah fixture).
    $amt = expNom(218000, 219);
    [$pW, $lW] = mkFixture($db, 999999910, 'G1', 218000, 219, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amt), 'notif_time' => '2026-12-12 08:00:00', 'status' => 'matched']);
    ck('p0-genuine-in apply pertama berhasil', !empty(qris_apply_payment($db, $lW)['applied']));
    [$pN, $lx] = mkFixture($db, 999999909, 'G2', 217900, 319, null);
    $lR = mkLogOnly($db, 'G3', $amt, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', gopayText($amt), '2026-12-12 09:00:00');
    $m = qris_match_notification($db, $lR);
    echo "p0-genuine-in match kedua: " . json_encode($m) . "\n";
    ck('p0-genuine-in pembayaran kedua tertahan spent <72jam', !empty($m['spent']) && (int)($m['spent_of'] ?? 0) === $lW);
    $row = logRow($db, $lR);
    ck('p0-genuine-in bukti terjaga: baris + catatan pemenang', $row !== null && stripos((string)$row['apply_note'], 'log #' . $lW) !== false);
    // Tanpa bukti: resolve ditolak, tidak ada settlement ganda.
    $rs0 = qris_resolve_spent($db, $lR, 'a37-operator', '', $pN, 'gopay');
    ck('p0-genuine-in resolve tanpa bukti ditolak', empty($rs0['applied']) && q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'UNPAID');
    // Dengan bukti independen: pulih, tepat satu settlement tambahan.
    $rs = qris_resolve_spent($db, $lR, 'a37-operator', 'bukti-merchant-a37-g3', $pN, 'gopay');
    echo "p0-genuine-in resolve berbukti: " . json_encode($rs) . "\n";
    ck('p0-genuine-in resolve berbukti lunas invoice kedua', !empty($rs['applied']) && q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'PAID');
    ck('p0-genuine-in dua pemasukan (dua pembayaran asli)', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A37-G1','INV-A37-G2')") === 2);
    ck('p0-genuine-in klaim dasar + pelepasan tercatat', qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amt") === 2);
    $row2 = logRow($db, $lR);
    ck('p0-genuine-in catatan akhir memuat bukti', stripos((string)$row2['apply_note'], 'bukti-merchant-a37-g3') !== false);
    // Bukti yang sama tidak bisa dipakai log ketiga.
    [$pN3, $lx3] = mkFixture($db, 999999908, 'G4', 217900, 319, null);
    $lR3 = mkLogOnly($db, 'G5', $amt, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', gopayText($amt), '2026-12-12 10:00:00');
    $m3 = qris_match_notification($db, $lR3);
    ck('p0-genuine-in log ketiga tertahan', ($m3['status'] ?? '') === 'logged' && (!empty($m3['spent']) || !empty($m3['suspected'])));
    if (!empty(logRow($db, $lR3)['spent_of_log_id'])) {
        $rs3 = qris_resolve_spent($db, $lR3, 'a37-operator', 'bukti-merchant-a37-g3', $pN3, 'gopay');
        ck('p0-genuine-in bukti sama untuk log ketiga ditolak', empty($rs3['applied']));
    } else {
        $fm3 = qris_force_match($db, $lR3, 'a37-operator', 'bukti-merchant-a37-g3', $pN3, 'gopay');
        ck('p0-genuine-in bukti sama untuk log ketiga ditolak', empty($fm3['applied']));
    }
    ck('p0-genuine-in invoice ketiga tetap UNPAID', q1($db, "SELECT status FROM proforma WHERE id=$pN3")['status'] === 'UNPAID');
    cleanTest($db, ['G1','G2','G3','G4','G5'], [999999910, 999999909, 999999908]);
    echo "HASIL P0-GENUINE-INSIDE: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'p0-genuine-outside') {
    // Pembayaran asli kedua >72 jam, sidik identik: tertahan dugaan
    // D20, dipulihkan force-match berbukti.
    $amt = expNom(219000, 220);
    [$pW, $lW] = mkFixture($db, 999999910, 'H1', 219000, 220, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amt), 'notif_time' => '2026-11-12 08:00:00', 'recv' => '(NOW() - INTERVAL 720 HOUR)', 'status' => 'matched']);
    ck('p0-genuine-out apply pertama berhasil', !empty(qris_apply_payment($db, $lW)['applied']));
    [$pN, $lx] = mkFixture($db, 999999909, 'H2', 218900, 320, null);
    $lR = mkLogOnly($db, 'H3', $amt, 'com.gojek.gopaymerchant', 'Pembayaran QRIS statis diterima', gopayText($amt), '2026-12-12 08:00:00');
    $m = qris_match_notification($db, $lR);
    echo "p0-genuine-out match kedua: " . json_encode($m) . "\n";
    ck('p0-genuine-out tertahan dugaan d20-durable', ($m['via'] ?? '') === 'd20-durable' && !empty($m['suspected']));
    $fm0 = qris_force_match($db, $lR, 'a37-operator', '', $pN, 'gopay');
    ck('p0-genuine-out force-match tanpa bukti ditolak', empty($fm0['applied']));
    $fm = qris_force_match($db, $lR, 'a37-operator', 'bukti-merchant-a37-h3', $pN, 'gopay');
    echo "p0-genuine-out force-match berbukti: " . json_encode($fm) . "\n";
    ck('p0-genuine-out force-match berbukti lunas', !empty($fm['applied']) && q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'PAID');
    ck('p0-genuine-out jejak lepas-tahan tercatat', stripos((string)logRow($db, $lR)['apply_note'], 'lepas-tahan') !== false);
    ck('p0-genuine-out klaim dasar + pelepasan tercatat', qn($db, "SELECT COUNT(*) n FROM qris_spent_claims WHERE amount=$amt") === 2);
    cleanTest($db, ['H1','H2','H3'], [999999910, 999999909]);
    echo "HASIL P0-GENUINE-OUTSIDE: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'p0-rollback') {
    // Klaim spent ikut rollback bila transaksi apply gagal di tengah
    // (pemasukan idtrx ganda ditanam), retry sesudahnya berhasil.
    $amt = expNom(220000, 221);
    [$pW, $lW] = mkFixture($db, 999999910, 'K1', 220000, 221, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amt), 'status' => 'matched']);
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user) VALUES ('INV-A37-K1',999999910,'A37 Test','A37-Profile','220000',CURDATE(),'QRIS','admin')");
    $r1 = qris_apply_payment($db, $lW);
    echo "p0-rollback apply pertama: " . json_encode($r1) . "\n";
    ck('p0-rollback apply gagal karena pemasukan ganda', empty($r1['applied']));
    ck('p0-rollback klaim spent ikut rollback (0 baris)', claimRow($db, $amt) === null);
    ck('p0-rollback proforma tetap UNPAID', q1($db, "SELECT status FROM proforma WHERE id=$pW")['status'] === 'UNPAID');
    $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A37-K1'");
    $r2 = qris_apply_payment($db, $lW);
    ck('p0-rollback retry berhasil + klaim tertanam', !empty($r2['applied']) && claimRow($db, $amt) !== null);
    cleanTest($db, ['K1'], [999999910]);
    echo "HASIL P0-ROLLBACK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}


// ===== P1 =====
$FAKE_DIR = '/tmp/a37fake';
function fakeStateA37($dir) { $s = @json_decode((string)@file_get_contents($dir . '/mt-state.json'), true); return is_array($s) ? $s : ['secrets'=>[],'profiles'=>[]]; }
function outboxRowA37($db, $logId, $kind) { return q1($db, "SELECT * FROM qris_effect_outbox WHERE log_id=" . (int)$logId . " AND kind='$kind'"); }
if ($mode === 'p1-setup') {
    // setup dasar lalu pelanggan layanan lama (baseline prior) +
    // state fake MT.
    $ids = [];
    $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A37-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    if ($ids) { $il = implode(',', $ids);
        $db->query("DELETE FROM qris_spent_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_effect_outbox WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_receipt_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_watch WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_bindings WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_alert_outbox WHERE log_id IN ($il)");
    }
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A37-%'");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A37-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A37-%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A37-%'");
    $db->query("INSERT INTO router (router,host,user,password,port) VALUES ('A37-FAKE','127.0.0.1','a37','a37',7128)");
    foreach ($PELS as $p) mkPelanggan($db, $p, 'A37-OLD', true);
    @mkdir($FAKE_DIR, 0777, true);
    $secrets = [];
    foreach ($PELS as $i => $p) $secrets[userOf($p)] = ['.id' => '*' . ($i + 1), 'profile' => 'A37-OLD', 'comment' => 'A37 Test'];
    file_put_contents($FAKE_DIR . '/mt-state.json', json_encode(['secrets' => $secrets, 'profiles' => ['A37-Profile', 'A37-OLD']]));
    foreach (['mt-lie','mt-override','mt-delay-print','mt-drop-after-set','wa-uncertain','email-uncertain','wa-state.json','wa.log','email.log','mt-log.jsonl'] as $f) @unlink($FAKE_DIR . '/' . $f);
    file_put_contents($FAKE_DIR . '/mt-log.jsonl', '');
    echo "p1-setup outbox=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") . "\n";
    echo "HASIL P1-SETUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p1-success-prep' || $mode === 'p1-uncertain-prep' || $mode === 'p1-long-prep') {
    $map = ['p1-success-prep' => [999999910, 'S1', 223000, 223], 'p1-uncertain-prep' => [999999909, 'U1', 224000, 224], 'p1-long-prep' => [999999908, 'L1', 225000, 225]];
    [$pel, $suf, $base, $kode] = $map[$mode];
    $amt = expNom($base, $kode);
    [$pW, $lW] = mkFixture($db, $pel, $suf, $base, $kode, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amt), 'status' => 'matched']);
    $r = qris_apply_payment($db, $lW);
    ck("$mode apply berhasil (enqueue MT/WA/email)", !empty($r['applied']));
    ck("$mode outbox MT/WA/email pending", qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE log_id=$lW AND status='pending'") === 3);
    echo "P1-LOG=$lW P1-PROF=$pW P1-PEL=$pel\n";
    echo "HASIL " . strtoupper($mode) . ": $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p1-success-check') {
    $lW = (int)$argv[2];
    foreach (['mikrotik','wa','email'] as $kind) {
        $row = outboxRowA37($db, $lW, $kind);
        ck("p1-success outbox $kind sent", $row && $row['status'] === 'sent');
    }
    $prov = q1($db, "SELECT * FROM qris_mikrotik_provisioning WHERE log_id=$lW");
    ck('p1-success prov active terverifikasi', $prov && $prov['status'] === 'active' && $prov['live_profile'] === 'A37-Profile');
    $fs = fakeStateA37($FAKE_DIR);
    ck('p1-success profil fake = A37-Profile', ($fs['secrets']['a37-910']['profile'] ?? '') === 'A37-Profile');
    $waState = @json_decode((string)@file_get_contents($FAKE_DIR . '/wa-state.json'), true);
    ck('p1-success WA gateway 1 kiriman tercatat', is_array($waState) && count($waState['sends'] ?? []) === 1);
    $emailLog = @file_get_contents($FAKE_DIR . '/email.log');
    ck('p1-success email stub 1 kiriman', $emailLog !== false && substr_count(trim($emailLog), "\n") === 0 && strpos($emailLog, 'send=1') !== false);
    cleanTest($db, ['S1'], [999999910]);
    echo "HASIL P1-SUCCESS-CHECK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p1-uncertain-check1') {
    $lW = (int)$argv[2];
    foreach (['mikrotik','wa','email'] as $kind) {
        $row = outboxRowA37($db, $lW, $kind);
        echo "p1-uncertain1 $kind: status={$row['status']} attempts={$row['attempts']} err={$row['last_error']}\n";
        ck("p1-uncertain1 outbox $kind pending requeue attempts=1 (bukan sent/failed)", $row && $row['status'] === 'pending' && (int)$row['attempts'] === 1);
    }
    $fs = fakeStateA37($FAKE_DIR);
    ck('p1-uncertain1 set MT sebenarnya sudah mendarat di fake', ($fs['secrets']['a37-909']['profile'] ?? '') === 'A37-Profile');
    $prov = q1($db, "SELECT * FROM qris_mikrotik_provisioning WHERE log_id=$lW");
    ck('p1-uncertain1 prov belum active (respons hilang)', $prov && $prov['status'] === 'pending');
    echo "HASIL P1-UNCERTAIN-CHECK1: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p1-clear-backoff') {
    $lW = (int)$argv[2];
    $db->query("UPDATE qris_effect_outbox SET next_attempt_at=NULL WHERE log_id=$lW AND status='pending'");
    echo "backoff dibersihkan rows=" . $db->affected_rows . "\n";
    exit(0);
}
if ($mode === 'p1-uncertain-check2') {
    $lW = (int)$argv[2];
    foreach (['mikrotik','wa','email'] as $kind) {
        $row = outboxRowA37($db, $lW, $kind);
        ck("p1-uncertain2 outbox $kind sent sesudah retry", $row && $row['status'] === 'sent');
    }
    $prov = q1($db, "SELECT * FROM qris_mikrotik_provisioning WHERE log_id=$lW");
    ck('p1-uncertain2 prov active (konvergensi tanpa set kedua)', $prov && $prov['status'] === 'active');
    $mtLog = (string)@file_get_contents($FAKE_DIR . '/mt-log.jsonl');
    $setN = substr_count($mtLog, 'secret\\/set');
    echo "p1-uncertain2 set profil di fake MT=$setN (set ulang idempoten saat retry diterima, profil akhir yang menentukan)\n";
    ck('p1-uncertain2 set profil terbatas (1-2, tanpa loop)', $setN >= 1 && $setN <= 2);
    $waState = @json_decode((string)@file_get_contents($FAKE_DIR . '/wa-state.json'), true);
    ck('p1-uncertain2 WA gateway: 2 hit, 1 kiriman (dedupe_key sama)', is_array($waState) && (int)($waState['hits'] ?? 0) === 2 && count($waState['sends'] ?? []) === 1);
    $emailLog = trim((string)@file_get_contents($FAKE_DIR . '/email.log'));
    $emailSends = $emailLog === '' ? 0 : count(explode("\n", $emailLog));
    echo "p1-uncertain2 email stub kiriman=$emailSends (duplikat at-least-once = residual terdokumentasi)\n";
    ck('p1-uncertain2 email tercatat (residual duplikat teramati, bukan disembunyikan)', $emailSends >= 1);
    $db->query("DELETE FROM email_report WHERE email='a37-test@example.invalid'");
    cleanTest($db, ['U1'], [999999909]);
    echo "HASIL P1-UNCERTAIN-CHECK2: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p1-backlog-prep') {
    $n = max(1, min(12, (int)($argv[2] ?? 12)));
    // Tanpa kontak: hanya baris MT yang diantrikan (cron nyata aman).
    foreach ($PELS as $p) $db->query("UPDATE pelanggan SET email='', no_hp='' WHERE id_pelanggan=$p");
    $logs = [];
    for ($i = 0; $i < $n; $i++) {
        $pel = $PELS[$i]; $suf = 'B' . ($i + 1); $base = 230000 + $i * 1000; $kode = 230 + $i;
        $amt = expNom($base, $kode);
        [$pW, $lW] = mkFixture($db, $pel, $suf, $base, $kode, ['pkg' => 'com.gojek.gopaymerchant', 'title' => 'Pembayaran QRIS statis diterima', 'text' => gopayText($amt), 'status' => 'matched']);
        $r = qris_apply_payment($db, $lW);
        if (empty($r['applied'])) echo "backlog $suf apply GAGAL " . json_encode($r) . "\n";
        $logs[] = $lW;
    }
    ck("p1-backlog $n baris MT pending", qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='mikrotik' AND status='pending'") === $n);
    ck('p1-backlog tanpa baris WA/email', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind IN ('wa','email')") === 0);
    echo "BACKLOG-LOGS=" . implode(',', $logs) . "\n";
    echo "HASIL P1-BACKLOG-PREP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p1-backlog-state') {
    $pend = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='mikrotik' AND status='pending'");
    $sent = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='mikrotik' AND status='sent'");
    $send = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='mikrotik' AND status='sending'");
    $active = qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning WHERE status='active'");
    echo "backlog MT pending=$pend sending=$send sent=$sent prov_active=$active\n";
    $err = q1($db, "SELECT last_error, attempts FROM qris_effect_outbox WHERE kind='mikrotik' AND last_error IS NOT NULL ORDER BY attempts DESC LIMIT 1");
    if ($err) echo "backlog contoh last_error attempts={$err['attempts']}: {$err['last_error']}\n";
    exit(0);
}
if ($mode === 'p1-long-check') {
    $lW = (int)$argv[2];
    $row = outboxRowA37($db, $lW, 'mikrotik');
    echo "p1-long MT status={$row['status']} attempts={$row['attempts']} claimed_at={$row['claimed_at']}\n";
    ck('p1-long baris MT tidak sent (worker dibunuh supervisor)', $row && $row['status'] !== 'sent');
    $prov = q1($db, "SELECT * FROM qris_mikrotik_provisioning WHERE log_id=$lW");
    ck('p1-long prov belum active', $prov && $prov['status'] !== 'active');
    echo "HASIL P1-LONG-CHECK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p1-age-claim') {
    $lW = (int)$argv[2];
    $db->query("UPDATE qris_effect_outbox SET claimed_at=(NOW() - INTERVAL 200 SECOND) WHERE log_id=$lW AND status='sending'");
    echo "klaim dituakan rows=" . $db->affected_rows . "\n";
    exit(0);
}
if ($mode === 'p1-reap-check') {
    $lW = (int)$argv[2];
    $row = outboxRowA37($db, $lW, 'mikrotik');
    ck('p1-reap baris kembali pending sesudah watchdog', $row && $row['status'] === 'pending' && $row['claim_token'] === null);
    echo "HASIL P1-REAP-CHECK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p1-fail-prov') {
    // Simulasikan kegagalan terminal untuk uji requeue: outbox+prov failed.
    $lW = (int)$argv[2];
    $db->query("UPDATE qris_effect_outbox SET status='failed', attempts=5, next_attempt_at=NULL, claimed_at=NULL, claim_token=NULL, last_error='a37 simulasi gagal terminal' WHERE log_id=$lW AND kind='mikrotik'");
    $db->query("UPDATE qris_mikrotik_provisioning SET status='failed', last_error='a37 simulasi gagal terminal' WHERE log_id=$lW");
    $row = outboxRowA37($db, $lW, 'mikrotik');
    echo "P1-OUTBOX=" . (int)$row['id'] . "\n";
    exit(0);
}
if ($mode === 'p1-requeue-check') {
    $lW = (int)$argv[2];
    $row = outboxRowA37($db, $lW, 'mikrotik');
    ck('p1-requeue baris MT pending attempts=0', $row && $row['status'] === 'pending' && (int)$row['attempts'] === 0);
    $prov = q1($db, "SELECT * FROM qris_mikrotik_provisioning WHERE log_id=$lW");
    ck('p1-requeue prov pending', $prov && $prov['status'] === 'pending');
    echo "HASIL P1-REQUEUE-CHECK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'p1-final-check') {
    $lW = (int)$argv[2];
    $row = outboxRowA37($db, $lW, 'mikrotik');
    ck('p1-final MT sent sesudah reap/requeue/flush', $row && $row['status'] === 'sent');
    $prov = q1($db, "SELECT * FROM qris_mikrotik_provisioning WHERE log_id=$lW");
    ck('p1-final prov active', $prov && $prov['status'] === 'active');
    cleanTest($db, ['L1'], [999999908]);
    echo "HASIL P1-FINAL-CHECK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'cleanup') {
    $ids = [];
    $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A37-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    if ($ids) {
        $il = implode(',', $ids);
        $db->query("DELETE FROM qris_spent_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_effect_failed_log WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_effect_outbox WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_receipt_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_watch WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_bindings WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_alert_outbox WHERE log_id IN ($il)");
    }
    $db->query("DELETE FROM report WHERE target='6280000000000'");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A37-%'");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A37-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A37-%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A37-%'");
    ck('cleanup fixture proforma 0', qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A37-%'") === 0);
    ck('cleanup fixture log 0', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A37-%'") === 0);
    ck('cleanup fixture pelanggan 0', qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0);
    $p998 = pelState($db, 999999998);
    ck('cleanup P998 utuh PAID/330/10', $p998['status_pembayaran'] === 'PAID' && (int)$p998['masa_aktif'] === 330 && (int)$p998['poin'] === 10);
    ck('cleanup log 918/919/920 logged 3', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    ck('cleanup outbox 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0);
    echo "HASIL CLEANUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
echo "mode tidak dikenal: $mode\n";
exit(2);
