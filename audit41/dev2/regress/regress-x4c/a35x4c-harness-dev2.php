<?php
// Harness Audit35-x4c — deV2 staging (keputusan owner 11 Des 2026 19:58).
// Perbaikan repost GoPay >72 jam (x4c): struk tanpa referensi di luar
// jendela 72 jam dengan notif_time sama persis dengan log pemenang
// bernominal sama DITAHAN sebagai dugaan (logged + suspected,
// via=notif-time, tanpa apply/pemasukan/masa/poin); operator melepas
// lewat force-match berbukti, atau menolak (tetap logged).
// Dijalankan di container: docker exec deV2 php /tmp/a35x4c-harness-dev2.php <mode>
// Mode: setup | x4c | x4c-rematch | x4c-release | x4c-legit | x4c-shopee
//       | x4c-nocand | x4c-noref | cleanup | state
// TANPA fake MikroTik (tidak ada flush di mode mana pun); cron worker +
// watchdog DITAHAN drive (flock host) selama uji.
// Fixture: pelanggan 999999960..999999950, prefix A35X4C, router A35X4C-FAKE.
// TIDAK menyentuh: pelanggan 999999998, log 918/919/920, antrean lama,
// produksi, warganet. Tidak ada kiriman WA/email sungguhan (kontak fixture
// palsu; outbox hanya pending, dibersihkan).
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
function pelState($db, $pel) {
    return q1($db, "SELECT id_pelanggan,status_pembayaran,masa_aktif,poin,jatuhTempo,router,layanan,username FROM pelanggan WHERE id_pelanggan=$pel");
}
function logRow($db, $logId) { return q1($db, "SELECT * FROM qris_notif_log WHERE id=" . (int)$logId); }
$PELS = [999999960,999999959,999999958,999999957,999999956,999999955,999999954,999999953,999999952,999999951,999999950];
function userOf($pel) { return 'a35x4c-' . substr((string)$pel, -3); }
function mkPelanggan($db, $pel) {
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pel,'A35X4C Test','A35X4C-Profile','a35x4c-test@example.invalid','6280000000000','" . userOf($pel) . "',100000,CURDATE(),'A35X4C-fixture-tidak-dipakai',0,'UNPAID',0,'A35X4C-FAKE','0',NULL)");
}
// Proforma + (opsional) log. $log=null -> tanpa log.
function mkFixture($db, $pel, $suf, $base, $kode, $log = null) {
    $amount = expNom($base, $kode);
    $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A35X4C-$suf'");
    $db->query("DELETE FROM proforma WHERE idtrx='PRO-A35X4C-$suf'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A35X4C-LOG$suf'");
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A35X4C-$suf','A35X4C-FAKE',$pel,'A35X4C Test','A35X4C-Profile', $base, CURDATE(), $base, 'UNPAID', $kode)");
    $profId = (int)$db->insert_id;
    $logId = 0;
    if ($log !== null) {
        $pkg = $log['pkg']; $title = $db->real_escape_string($log['title']); $text = $db->real_escape_string($log['text']);
        $nt = $db->real_escape_string($log['notif_time'] ?? '2026-12-11 18:00:00');
        $recv = $log['recv'] ?? null; $recvSql = $recv === null ? 'DEFAULT' : $recv;
        $status = $log['status']; $mpel = $status === 'matched' ? (string)$pel : 'NULL'; $mprof = $status === 'matched' ? (string)$profId : 'NULL';
        $db->query("INSERT INTO qris_notif_log (device, source_pkg, amount, raw_title, raw_text, notif_time, received_at, dedupe_key, match_status, matched_id_pelanggan, matched_id_proforma, payload_json) VALUES ('A35X4C','$pkg',$amount,'$title','$text','$nt',$recvSql,'A35X4C-LOG$suf','$status',$mpel,$mprof,'{}')");
        $logId = (int)$db->insert_id;
    }
    echo "fixture $suf: pel=$pel proforma=$profId log=$logId amount=$amount\n";
    return [$profId, $logId, $amount];
}
function mkLogOnly($db, $pel, $suf, $amount, $pkg, $title, $text, $notifTime = '2026-12-11 18:00:00', $recv = null) {
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A35X4C-LOG$suf'");
    $t = $db->real_escape_string($title); $x = $db->real_escape_string($text); $nt = $db->real_escape_string($notifTime);
    $recvSql = $recv === null ? 'DEFAULT' : $recv;
    $db->query("INSERT INTO qris_notif_log (device, source_pkg, amount, raw_title, raw_text, notif_time, received_at, dedupe_key, match_status, payload_json) VALUES ('A35X4C','$pkg',$amount,'$t','$x','$nt',$recvSql,'A35X4C-LOG$suf','logged','{}')");
    $logId = (int)$db->insert_id;
    echo "log-only $suf: pel=$pel log=$logId amount=$amount notif_time=$notifTime\n";
    return $logId;
}
function cleanTest($db, $sufs, $pels) {
    $ids = [];
    $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A35X4C-LOG%' AND (" . implode(' OR ', array_map(function ($s) use ($db) { return "dedupe_key='A35X4C-LOG" . $db->real_escape_string($s) . "'"; }, $sufs)) . ")");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    foreach ($sufs as $suf) {
        $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A35X4C-$suf'");
        $db->query("DELETE FROM proforma WHERE idtrx='PRO-A35X4C-$suf'");
        $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A35X4C-LOG$suf'");
    }
    if ($ids) {
        $il = implode(',', $ids);
        $db->query("DELETE FROM qris_effect_failed_log WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_effect_outbox WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_spent_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_receipt_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_watch WHERE log_id IN ($il)");
        $db->query("DELETE FROM qris_evidence_bindings WHERE log_id IN ($il)");
    }
    foreach ($pels as $p) {
        $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan=" . (int)$p);
        $db->query("UPDATE pelanggan SET status_pembayaran='UNPAID', masa_aktif='0', poin=0, jatuhTempo=NULL WHERE id_pelanggan=" . (int)$p);
    }
}
// Skenario x4c standar: pemenang GoPay (diterima 100 jam lalu, notif_time
// $nt) sudah lunas; invoice baru bernominal sama (pelanggan lain, proforma
// saja); repost (notif_time SAMA) dibuat. Kembalikan
// [profW, logW, profN, logR, amount].
function scenarioX4c($db, $tag, $pelW, $pelN, $baseW, $kodeW, $baseN, $kodeN, $nt, $pkg = 'com.gopay.merchant', $title = 'GoPay Merchant') {
    $amount = expNom($baseW, $kodeW);
    $txt = 'Rp' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.';
    [$pW, $lW] = mkFixture($db, $pelW, $tag . '1', $baseW, $kodeW, ['pkg' => $pkg, 'title' => $title, 'text' => $txt, 'notif_time' => $nt, 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW = qris_apply_payment($db, $lW);
    if (empty($rW['applied'])) { echo "scenario $tag: apply pemenang GAGAL: " . json_encode($rW) . "\n"; }
    [$pN, $lNx] = mkFixture($db, $pelN, $tag . '2', $baseN, $kodeN, null);
    $lR = mkLogOnly($db, $pelW, $tag . '3', $amount, $pkg, $title, $txt, $nt);
    return [$pW, $lW, $pN, $lR, $amount];
}
// Periksa hasil tahan: matcher menahan repost sebagai dugaan notif-time.
function checkHeld($db, $m, $lR, $lW, $label) {
    ck("$label matcher logged + suspected via notif-time", ($m['status'] ?? '') === 'logged' && !empty($m['suspected']) && ($m['via'] ?? '') === 'notif-time' && (int)($m['suspected_of'] ?? 0) === $lW && (int)($m['candidates'] ?? -1) === 0);
    $row = logRow($db, $lR);
    ck("$label baris tetap logged + belum diterapkan", $row['match_status'] === 'logged' && $row['applied_at'] === null);
    ck("$label BUKAN spent (spent_of NULL, bisa diputuskan operator)", $row['spent_of_log_id'] === null);
    ck("$label kecocokan dilepas (matched_* NULL)", $row['matched_id_proforma'] === null && $row['matched_id_pelanggan'] === null);
    echo "$label catatan: " . (string)$row['apply_note'] . "\n";
    ck("$label catatan menyebut log pemenang + notif_time", stripos((string)$row['apply_note'], 'log #' . $lW) !== false && stripos((string)$row['apply_note'], 'notif_time') !== false);
}

$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P998=" . json_encode(pelState($db, 999999998)) . " (harus PAID/330/10/2027-11-06)\n";
    echo "outbox total=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") . " prov total=" . qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning") . "\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") . "\n";
    echo "fixture A35X4C proforma=" . qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A35X4C-%'") . " log=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A35X4C-%'") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A35X4C-%'");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A35X4C-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A35X4C-%'");
    $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A35X4C%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A35X4C-%'");
    $db->query("INSERT INTO router (router,host,user,password) VALUES ('A35X4C-FAKE','127.0.0.1','a35x4c','a35x4c')");
    foreach ($PELS as $p) mkPelanggan($db, $p);
    echo "outbox=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") . " (harap 0)\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") . " (harap 3)\n";
    echo "HASIL SETUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'x4c') {
    // Repost GoPay >72 jam ke invoice baru bernominal sama: 5x tertahan.
    $cases = [
        ['C1', 999999960, 999999959, 110000, 311, 109900, 411, '2026-12-07 10:00:01'],
        ['C2', 999999958, 999999957, 120000, 312, 119900, 412, '2026-12-07 10:00:02'],
        ['C3', 999999956, 999999955, 130000, 313, 129900, 413, '2026-12-07 10:00:03'],
        ['C4', 999999954, 999999953, 140000, 314, 139900, 414, '2026-12-07 10:00:04'],
        ['C5', 999999952, 999999951, 150000, 315, 149900, 415, '2026-12-07 10:00:05'],
    ];
    $held = 0;
    foreach ($cases as $c) {
        [$tag, $pelW, $pelN, $bW, $kW, $bN, $kN, $nt] = $c;
        [$pW, $lW, $pN, $lR, $amount] = scenarioX4c($db, $tag, $pelW, $pelN, $bW, $kW, $bN, $kN, $nt);
        ck("x4c-$tag apply pemenang berhasil", q1($db, "SELECT status FROM proforma WHERE id=$pW")['status'] === 'PAID');
        ck("x4c-$tag invoice baru nominal sama ($amount), UNPAID", q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'UNPAID');
        $m = qris_match_notification($db, $lR);
        echo "x4c-$tag match repost: " . json_encode($m) . "\n";
        checkHeld($db, $m, $lR, $lW, "x4c-$tag");
        $rR = qris_apply_payment($db, $lR);
        ck("x4c-$tag apply repost ditolak (bukan matched)", empty($rR['applied']));
        ck("x4c-$tag invoice baru tetap UNPAID", q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'UNPAID');
        ck("x4c-$tag pemasukan tetap 1 (hanya pemenang)", qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A35X4C-{$tag}1','INV-A35X4C-{$tag}2')") === 1);
        $stN = pelState($db, $pelN);
        ck("x4c-$tag pelanggan baru tanpa efek (UNPAID/0/0)", $stN['status_pembayaran'] === 'UNPAID' && (int)$stN['masa_aktif'] === 0 && (int)$stN['poin'] === 0);
        if (($m['status'] ?? '') === 'logged' && !empty($m['suspected'])) $held++;
        cleanTest($db, [$tag . '1', $tag . '2', $tag . '3'], [$pelW, $pelN]);
    }
    ck('x4c 5/5 repost tertahan sebagai dugaan', $held === 5);
    echo "HASIL X4C: $pass PASS, $fail FAIL (tertahan $held/5)\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x4c-rematch') {
    // Re-match + kode-birth + resolve TIDAK boleh meloloskan baris tertahan.
    [$pW, $lW, $pN, $lR, $amount] = scenarioX4c($db, 'R1', 999999960, 999999959, 110000, 311, 109900, 411, '2026-12-07 11:00:01');
    $m = qris_match_notification($db, $lR);
    checkHeld($db, $m, $lR, $lW, 'x4c-rematch awal');
    $rm = qris_rematch_log($db, $lR, 'A35X4C-uji');
    echo "x4c-rematch rematch: " . json_encode($rm) . "\n";
    ck('x4c-rematch re-match tetap logged + tidak lunas', ($rm['after'] ?? '') === 'logged' && empty($rm['applied']));
    ck('x4c-rematch baris tetap logged + belum diterapkan', logRow($db, $lR)['match_status'] === 'logged' && logRow($db, $lR)['applied_at'] === null);
    $kb = qris_kode_birth_rematch($db, $pN, 411);
    echo "x4c-rematch kode-birth: " . json_encode($kb) . "\n";
    ck('x4c-rematch kode-birth 0 lunas', (int)($kb['applied'] ?? -1) === 0);
    ck('x4c-rematch kode-birth baris tetap tertahan', logRow($db, $lR)['match_status'] === 'logged' && logRow($db, $lR)['applied_at'] === null);
    $rs = qris_resolve_spent($db, $lR, 'A35X4C-uji', 'transaksi 1021571685500999', $pN, 'gopay');
    echo "x4c-rematch resolve: " . json_encode($rs) . "\n";
    ck('x4c-rematch resolve ditolak (bukan baris spent)', empty($rs['ok']) && stripos((string)($rs['note'] ?? ''), 'tidak bertanda spent') !== false);
    ck('x4c-rematch invoice baru tetap UNPAID + pemasukan tetap 1', q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'UNPAID' && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A35X4C-R11','INV-A35X4C-R12')") === 1);
    cleanTest($db, ['R11', 'R12', 'R13'], [999999960, 999999959]);
    echo "HASIL X4C-REMATCH: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x4c-release') {
    // Operator melepas lewat force-match berbukti (satu-satunya jalan lepas).
    [$pW, $lW, $pN, $lR, $amount] = scenarioX4c($db, 'L1', 999999960, 999999959, 110000, 311, 109900, 411, '2026-12-07 12:00:01');
    $m = qris_match_notification($db, $lR);
    checkHeld($db, $m, $lR, $lW, 'x4c-release awal');
    $fm0 = qris_force_match($db, $lR, 'A35X4C-uji', '', $pN, 'gopay');
    ck('x4c-release force-match tanpa bukti ditolak', empty($fm0['ok']) && stripos((string)($fm0['note'] ?? ''), 'referensi bukti wajib') !== false);
    ck('x4c-release baris tetap tertahan sesudah tolak tanpa bukti', logRow($db, $lR)['match_status'] === 'logged' && logRow($db, $lR)['applied_at'] === null);
    $fm = qris_force_match($db, $lR, 'A35X4C-uji', 'transaksi 1021571685500999', $pN, 'gopay');
    echo "x4c-release force-match: " . json_encode($fm) . "\n";
    ck('x4c-release force-match berbukti berhasil + lunas', !empty($fm['ok']) && !empty($fm['applied']));
    ck('x4c-release invoice baru PAID', q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'PAID');
    ck('x4c-release pemasukan kini 2 (pemenang + lepas manual)', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A35X4C-L11','INV-A35X4C-L12')") === 2);
    $row = logRow($db, $lR);
    echo "x4c-release catatan akhir: " . (string)$row['apply_note'] . "\n";
    ck('x4c-release catatan akhir jejak lepas-tahan + log pemenang', stripos((string)$row['apply_note'], 'lepas-tahan-notif-time') !== false && stripos((string)$row['apply_note'], 'log #' . $lW) !== false);
    ck('x4c-release catatan akhir memuat bukti operator', stripos((string)$row['apply_note'], '1021571685500999') !== false);
    cleanTest($db, ['L11', 'L12', 'L13'], [999999960, 999999959]);
    echo "HASIL X4C-RELEASE: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x4c-legit') {
    // Pembayaran bulanan SAH bernominal sama (sidik sama, notif_time
    // BERBEDA) tetap lunas — penjaga tidak boleh false-positive.
    $amount = expNom(110000, 311);
    $txt = 'Rp' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.';
    [$pW, $lW] = mkFixture($db, 999999960, 'G11', 110000, 311, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => $txt, 'notif_time' => '2026-11-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW = qris_apply_payment($db, $lW);
    ck('x4c-legit apply pemenang (bulan lalu) berhasil', !empty($rW['applied']));
    [$pN, $lNx] = mkFixture($db, 999999959, 'G12', 109900, 411, null);
    $lN = mkLogOnly($db, 999999959, 'G13', $amount, 'com.gopay.merchant', 'GoPay Merchant', $txt, '2026-12-07 10:00:00');
    $m = qris_match_notification($db, $lN);
    echo "x4c-legit match pembayaran baru: " . json_encode($m) . "\n";
    // Audit37: ekspektasi lama (langsung matched) sudah berubah sejak
    // D20/A37 — pembayaran sah bernominal+sidik sama ditahan dugaan
    // (fail-closed), lalu operator melepas berbukti. Tanpa silent drop.
    ck('x4c-legit pembayaran baru tertahan dugaan d20-durable (A37)', ($m['status'] ?? '') === 'logged' && !empty($m['suspected']) && ($m['via'] ?? '') === 'd20-durable');
    $fm = qris_force_match($db, $lN, 'A37-regress', 'transaksi 1021571685500777', $pN, 'gopay');
    echo "x4c-legit force-match operator: " . json_encode($fm) . "\n";
    ck('x4c-legit pembayaran baru lunas sesudah lepas operator berbukti', !empty($fm['ok']) && !empty($fm['applied']));
    ck('x4c-legit kedua invoice PAID (2 pembayaran sah)', q1($db, "SELECT status FROM proforma WHERE id=$pW")['status'] === 'PAID' && q1($db, "SELECT status FROM proforma WHERE id=$pN")['status'] === 'PAID');
    ck('x4c-legit pemasukan 2', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A35X4C-G11','INV-A35X4C-G12')") === 2);
    cleanTest($db, ['G11', 'G12', 'G13'], [999999960, 999999959]);
    echo "HASIL X4C-LEGIT: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x4c-shopee') {
    // Regresi x4a: repost ShopeePay ber-referensi >72 jam tetap spent
    // via receipt_ref (dedupe eksak permanen mendahului penjaga baru).
    $D = '1021571685500401';
    $txt = "Pembayaran Rp109.065 telah diterima pada transaksi $D.";
    [$pW, $lW] = mkFixture($db, 999999960, 'S11', 108000, 309, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'notif_time' => '2026-12-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW = qris_apply_payment($db, $lW);
    ck('x4c-shopee apply pemenang berhasil', !empty($rW['applied']));
    $lR = mkLogOnly($db, 999999960, 'S13', 109065, 'com.shopeepay.merchant', 'ShopeePay Merchant', $txt, '2026-12-07 10:00:00');
    $m = qris_match_notification($db, $lR);
    echo "x4c-shopee match repost: " . json_encode($m) . "\n";
    ck('x4c-shopee repost spent via receipt_ref', ($m['status'] ?? '') === 'logged' && !empty($m['spent']) && ($m['via'] ?? '') === 'receipt_ref' && (int)($m['spent_of'] ?? 0) === $lW);
    ck('x4c-shopee spent_of = log pemenang', (int)logRow($db, $lR)['spent_of_log_id'] === $lW);
    $rR = qris_apply_payment($db, $lR);
    ck('x4c-shopee apply repost ditolak', empty($rR['applied']));
    ck('x4c-shopee pemasukan pemenang tetap 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A35X4C-S11'") === 1);
    cleanTest($db, ['S11', 'S13'], [999999960]);
    echo "HASIL X4C-SHOPEE: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x4c-nocand') {
    // Regresi x4b: repost GoPay >72 jam tanpa invoice baru — tetap
    // logged tanpa settlement; kini tertahan sebagai dugaan notif-time
    // (bukan sekadar catatan loser 0-kandidat).
    [$pW, $lW, $pN, $lR, $amount] = scenarioX4c($db, 'B1', 999999960, 999999959, 109000, 310, 109900, 411, '2026-12-07 10:00:00');
    // Hapus invoice baru agar 0 kandidat seperti x4b (proforma B12).
    $db->query("DELETE FROM proforma WHERE id=$pN");
    $m = qris_match_notification($db, $lR);
    echo "x4c-nocand match repost: " . json_encode($m) . "\n";
    ck('x4c-nocand repost 0 kandidat + tertahan dugaan', ($m['status'] ?? '') === 'logged' && (int)($m['candidates'] ?? -1) === 0 && !empty($m['suspected']) && ($m['via'] ?? '') === 'notif-time');
    ck('x4c-nocand catatan loser menyebut pemenang', !empty($m['loser_noted']) && stripos((string)logRow($db, $lR)['apply_note'], 'log #' . $lW) !== false);
    ck('x4c-nocand repost BUKAN spent', logRow($db, $lR)['spent_of_log_id'] === null);
    $rR = qris_apply_payment($db, $lR);
    ck('x4c-nocand apply repost ditolak', empty($rR['applied']));
    ck('x4c-nocand pemasukan pemenang tetap 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A35X4C-B11'") === 1);
    cleanTest($db, ['B11', 'B12', 'B13'], [999999960, 999999959]);
    echo "HASIL X4C-NOCAND: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x4c-noref') {
    // Struk tanpa referensi LAIN (bukan GoPay) yang memakai sidik sama:
    // penjaga tidak mengenal nama provider — hanya ref NULL + sidik +
    // notif_time sama. Pemenang + repost sama-sama dari provider lain.
    [$pW, $lW, $pN, $lR, $amount] = scenarioX4c($db, 'N1', 999999960, 999999959, 110000, 311, 109900, 411, '2026-12-07 13:00:01', 'com.dana.merchant', 'DANA Merchant');
    $m = qris_match_notification($db, $lR);
    echo "x4c-noref match repost: " . json_encode($m) . "\n";
    checkHeld($db, $m, $lR, $lW, 'x4c-noref');
    $rR = qris_apply_payment($db, $lR);
    ck('x4c-noref apply repost ditolak', empty($rR['applied']));
    ck('x4c-noref pemasukan tetap 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A35X4C-N11','INV-A35X4C-N12')") === 1);
    cleanTest($db, ['N11', 'N12', 'N13'], [999999960, 999999959]);
    echo "HASIL X4C-NOREF: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'cleanup') {
    $ids = [];
    $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A35X4C-%'");
    while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    $idList = $ids ? implode(',', $ids) : '-1'; // Audit40: log_id=0 = klaim manual/backfill, bukan fixture
    $db->query("DELETE FROM qris_effect_failed_log WHERE log_id IN ($idList)");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A35X4C-%'");
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A35X4C-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A35X4C-%'");
    $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A35X4C%' OR log_id IN ($idList)");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM qris_spent_claims WHERE log_id IN ($idList)");
    $db->query("DELETE FROM qris_receipt_claims WHERE log_id IN ($idList)");
    $db->query("DELETE FROM qris_evidence_watch WHERE log_id IN ($idList)");
    $db->query("DELETE FROM qris_evidence_bindings WHERE log_id IN ($idList)");
    $db->query("DELETE FROM report WHERE message LIKE '%A35X4C%'");
    $db->query("DELETE FROM email_report WHERE subject LIKE '%INV-A35X4C-%'");
    $db->query("DELETE FROM audit_log WHERE detail LIKE '%A35X4C%'");
    $db->query("DELETE FROM router WHERE router LIKE 'A35X4C-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    ck('outbox 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0);
    ck('prov 0', qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning") === 0);
    ck('proforma A35X4C 0', qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A35X4C-%'") === 0);
    ck('log A35X4C 0', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A35X4C-%'") === 0);
    ck('pemasukan A35X4C 0', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A35X4C-%'") === 0);
    ck('P998 utuh PAID/330/10/2027-11-06', pelState($db, 999999998)['status_pembayaran'] === 'PAID' && (int)pelState($db, 999999998)['masa_aktif'] === 330);
    ck('log918/919/920 tetap logged', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    echo "HASIL CLEANUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
echo "mode tidak dikenal: $mode\n";
exit(2);
