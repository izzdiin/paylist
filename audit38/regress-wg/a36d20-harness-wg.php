<?php
// Harness Audit36-D20 — warganet staging (keputusan owner D20, PR #8 7622735715;
// referensi audit 7622703152 P0). Durable dedupe fail-closed:
// (1) receipt_ref namespaced tepat-satu-deretan-digit; (2) klaim spent
// durable tanpa TTL sidik 72 jam; (3) event ambigu dikarantina/review
// tanpa silent drop; (4) notif_time hanya sinyal tambahan.
// Dijalankan di container: docker exec warganet-staging php /tmp/a36d20-harness-wg.php <mode>
// Mode: setup | d20-replay | d20-ref | d20-ambig | d20-release | d20-legit
//       | d20-concurrent | d20-apply | d20-race-prep | d20-race-check
//       | d20-restart | d20-restart-check | cleanup | state
// TANPA fake MikroTik (tidak ada flush di mode mana pun, kecuali
// d20-restart-check yang menjalankan SATU tick worker --mt saja, tanpa
// WA/email); cron worker + watchdog DITAHAN drive (flock host) selama uji.
// Fixture: pelanggan 999999940..999999930, prefix A36D20, router A36D20-FAKE.
// TIDAK menyentuh: pelanggan 999999997, log 918/919/920, antrean lama,
// produksi, deV2. Tidak ada kiriman WA/email sungguhan (kontak fixture
// palsu; outbox hanya pending, dibersihkan).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_apply.php';
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/effect_outbox.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($label, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS $label\n"; } else { $fail++; echo "FAIL $label\n"; } }
function q1($db, $sql) { $r = $db->query($sql); return $r ? $r->fetch_assoc() : null; }
function qn($db, $sql) { $r = $db->query($sql); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($base, $kode) { $b = (int)ceil((float)$base); return $b + (int)ceil($b * 0.007) + (int)$kode; }
function pelState($db, $pel) {
    return q1($db, "SELECT id_pelanggan,status_pembayaran,masa_aktif,poin,router,layanan,username FROM pelanggan WHERE id_pelanggan=$pel");
}
function logRow($db, $logId) { return q1($db, "SELECT * FROM paylist_log WHERE id=" . (int)$logId); }
$PELS = [999999940,999999939,999999938,999999937,999999936,999999935,999999934,999999933,999999932,999999931,999999930];
function userOf($pel) { return 'a36d20-' . substr((string)$pel, -3); }
function mkPelanggan($db, $pel) {
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A36D20 Test','A36D20-Profile','a36d20-test@example.invalid','6280000000000','" . userOf($pel) . "',100000,CURDATE(),'A36D20-fixture-tidak-dipakai',0,'UNPAID',0,'A36D20-FAKE','0')");
}
function mkFixture($db, $pel, $suf, $base, $kode, $log = null) {
    $amount = expNom($base, $kode);
    $db->query("DELETE FROM pemasukan WHERE idtrx='A36D20-$suf'");
    $db->query("DELETE FROM payment WHERE idtrx='A36D20-$suf'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key='A36D20-LOG$suf'");
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A36D20-$suf','$pel','A36D20 Test','A36D20-Profile',$base,'UNPAID',$kode,NOW())");
    $payId = (int)$db->insert_id;
    $logId = 0;
    if ($log !== null) {
        $pkg = $log['pkg']; $title = $db->real_escape_string($log['title']); $text = $db->real_escape_string($log['text']);
        $nt = $db->real_escape_string($log['notif_time'] ?? '2026-12-11 18:00:00');
        $recv = $log['recv'] ?? null; $recvSql = $recv === null ? 'DEFAULT' : $recv;
        $status = $log['status']; $mpel = $status === 'matched' ? (string)$pel : 'NULL'; $mpay = $status === 'matched' ? (string)$payId : 'NULL';
        $db->query("INSERT INTO paylist_log (device, source_pkg, amount, raw_title, raw_text, notif_time, received_at, dedupe_key, match_status, matched_id_pelanggan, matched_id_payment, payload_json) VALUES ('A36D20','$pkg',$amount,'$title','$text','$nt',$recvSql,'A36D20-LOG$suf','$status',$mpel,$mpay,'{}')");
        $logId = (int)$db->insert_id;
    }
    echo "fixture $suf: pel=$pel payment=$payId log=$logId amount=$amount
";
    return [$payId, $logId, $amount];
}
function mkLogOnly($db, $pel, $suf, $amount, $pkg, $title, $text, $notifTime = '2026-12-11 18:00:00', $recv = null) {
    $db->query("DELETE FROM paylist_log WHERE dedupe_key='A36D20-LOG$suf'");
    $t = $db->real_escape_string($title); $x = $db->real_escape_string($text); $nt = $db->real_escape_string($notifTime);
    $recvSql = $recv === null ? 'DEFAULT' : $recv;
    $db->query("INSERT INTO paylist_log (device, source_pkg, amount, raw_title, raw_text, notif_time, received_at, dedupe_key, match_status, payload_json) VALUES ('A36D20','$pkg',$amount,'$t','$x','$nt',$recvSql,'A36D20-LOG$suf','logged','{}')");
    $logId = (int)$db->insert_id;
    echo "log-only $suf: pel=$pel log=$logId amount=$amount notif_time=$notifTime\n";
    return $logId;
}
function cleanTest($db, $sufs, $pels) {
    $ids = [];
    $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A36D20-LOG%' AND (" . implode(' OR ', array_map(function ($s) use ($db) { return "dedupe_key='A36D20-LOG" . $db->real_escape_string($s) . "'"; }, $sufs)) . ")");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    foreach ($sufs as $suf) {
        $db->query("DELETE FROM pemasukan WHERE idtrx='A36D20-$suf'");
        $db->query("DELETE FROM payment WHERE idtrx='A36D20-$suf'");
        $db->query("DELETE FROM paylist_log WHERE dedupe_key='A36D20-LOG$suf'");
    }
    if ($ids) {
        $il = implode(',', $ids);
        $db->query("DELETE FROM paylist_effect_failed_log WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_effect_outbox WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_receipt_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_evidence_watch WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_evidence_bindings WHERE log_id IN ($il)");
    }
    foreach ($pels as $p) {
        $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE id_pelanggan=" . (int)$p);
        $db->query("UPDATE pelanggan SET status_pembayaran='UNPAID', masa_aktif='0', poin=0 WHERE id_pelanggan=" . (int)$p);
    }
}
// Pelunasan manual di finance (SIMULASI operator, bukan jalur kode
// matcher/apply): payment -> PAID + pemasukan + pelanggan PAID/30/10.
// Dipakai untuk memulihkan pembayaran sah yang ditahan D20 di warganet,
// karena force-match MENOLAK baris D20 di billing ini.
function manualFinance($db, $payId, $pel, $suf, $base) {
    $db->query("UPDATE payment SET status='PAID' WHERE id=" . (int)$payId);
    $db->query("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES ('A36D20-$suf', $pel, 'A36D20 Test', 'A36D20-Profile', $base, NOW(), 'qris')");
    $db->query("UPDATE pelanggan SET status_pembayaran='PAID', masa_aktif=masa_aktif+30, poin=poin+10 WHERE id_pelanggan=" . (int)$pel);
}
// Skenario D20 standar: pemenang GoPay (diterima $ageJam lalu, notif_time
// $ntW) sudah lunas; invoice baru bernominal sama; repost dibuat dengan
// notif_time $ntR (BERBEDA dari pemenang, atau '' untuk tanpa stempel).
// Kembalikan [profW, logW, profN, logR, amount].
function scenarioD20($db, $tag, $pelW, $pelN, $baseW, $kodeW, $baseN, $kodeN, $ntW, $ntR, $ageJam, $pkg = 'com.gopay.merchant', $title = 'GoPay Merchant') {
    $amount = expNom($baseW, $kodeW);
    $txt = 'Rp' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.';
    [$pW, $lW] = mkFixture($db, $pelW, $tag . '1', $baseW, $kodeW, ['pkg' => $pkg, 'title' => $title, 'text' => $txt, 'notif_time' => $ntW, 'recv' => "(NOW() - INTERVAL $ageJam HOUR)", 'status' => 'matched']);
    $rW = paylist_apply_payment($db, $lW);
    if (empty($rW['applied'])) { echo "scenario $tag: apply pemenang GAGAL: " . json_encode($rW) . "\n"; }
    [$pN, $lNx] = mkFixture($db, $pelN, $tag . '2', $baseN, $kodeN, null);
    $lR = mkLogOnly($db, $pelW, $tag . '3', $amount, $pkg, $title, $txt, $ntR);
    return [$pW, $lW, $pN, $lR, $amount];
}
// Periksa hasil tahan D20: matcher menahan repost sebagai dugaan durable.
function checkHeldD20($db, $m, $lR, $lW, $label, $ntKet = 'notif_time berbeda') {
    ck("$label matcher logged + suspected via d20-durable", ($m['status'] ?? '') === 'logged' && !empty($m['suspected']) && ($m['via'] ?? '') === 'd20-durable' && (int)($m['suspected_of'] ?? 0) === $lW && (int)($m['candidates'] ?? -1) === 0);
    $row = logRow($db, $lR);
    ck("$label baris tetap logged + belum diterapkan", $row['match_status'] === 'logged' && $row['applied_at'] === null);
    ck("$label BUKAN spent (spent_of NULL, bisa diputuskan operator)", $row['spent_of_log_id'] === null);
    ck("$label kecocokan dilepas (matched_* NULL)", $row['matched_id_payment'] === null && $row['matched_id_pelanggan'] === null);
    echo "$label catatan: " . (string)$row['apply_note'] . "\n";
    ck("$label catatan menyebut log pemenang + $ntKet", stripos((string)$row['apply_note'], 'log #' . $lW) !== false && stripos((string)$row['apply_note'], $ntKet) !== false);
}

$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P997=" . json_encode(pelState($db, 999999997)) . " (harus ISOLIR/0/0)\n";
    echo "outbox total=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") . " prov total=" . qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_provisioning") . "\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") . "\n";
    echo "fixture A36D20 payment=" . qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A36D20-%'") . " log=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A36D20-%'") . "\n";
    exit(0);
}
if ($mode === 'setup') {
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A36D20-%'" );
    $db->query("DELETE FROM paylist_manual_releases WHERE evidence_key LIKE '%a36d20%' OR bound_by LIKE '%a36d20%'" );
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A36D20%'" );
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A36D20-%'");
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A36D20%'");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A36D20-%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A36D20-%'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A36D20-%'");
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A36D20%'");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    foreach ($PELS as $p) mkPelanggan($db, $p);
    echo "outbox=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") . " (harap 0)\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") . " (harap 3)\n";
    echo "HASIL SETUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-replay') {
    // Repost GoPay dengan notif_time BERBEDA pada 73 jam / 7 hari / 30 hari
    // sesudah pemenang: klaim durable menahan semuanya (bukan hanya
    // notif_time sama seperti x4c). Plus kontrol: notif_time SAMA tetap
    // via=notif-time (x4c utuh), dan notif_time KOSONG ikut tertahan D20.
    $cases = [
        // tag, pelW, pelN, baseW, kodeW, baseN, kodeN, ntW, ntR, umurJam, viaHarap, ntKet
        ['R73', 999999940, 999999939, 110000, 311, 109900, 411, '2026-12-07 10:00:01', '2026-12-11 09:00:01', 73, 'd20-durable', 'notif_time berbeda'],
        ['R7D', 999999938, 999999937, 120000, 312, 119900, 412, '2026-12-04 10:00:02', '2026-12-11 09:00:02', 168, 'd20-durable', 'notif_time berbeda'],
        ['R30', 999999936, 999999935, 130000, 313, 129900, 413, '2026-11-11 10:00:03', '2026-12-11 09:00:03', 720, 'd20-durable', 'notif_time berbeda'],
        ['RNT', 999999934, 999999933, 140000, 314, 139900, 414, '2026-12-07 10:00:04', '2026-12-07 10:00:04', 100, 'x4c-notiftime', 'notif_time'],
        ['RKO', 999999932, 999999931, 150000, 315, 149900, 415, '2026-12-07 10:00:05', '', 100, 'd20-durable', 'notif_time kosong'],
    ];
    $held = 0;
    foreach ($cases as $c) {
        [$tag, $pelW, $pelN, $bW, $kW, $bN, $kN, $ntW, $ntR, $age, $via, $ntKet] = $c;
        [$pW, $lW, $pN, $lR, $amount] = scenarioD20($db, $tag, $pelW, $pelN, $bW, $kW, $bN, $kN, $ntW, $ntR, $age);
        ck("d20-replay-$tag apply pemenang berhasil", q1($db, "SELECT status FROM payment WHERE id=$pW")['status'] === 'PAID');
        ck("d20-replay-$tag invoice baru nominal sama ($amount), UNPAID", q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'UNPAID');
        $m = paylist_match_notification($db, $lR);
        echo "d20-replay-$tag match repost: " . json_encode($m) . "\n";
        if ($via === 'd20-durable') {
            checkHeldD20($db, $m, $lR, $lW, "d20-replay-$tag", $ntKet);
        } else {
            // Penjaga x4c warganet tidak mengembalikan suspected_of di
            // hasil match (identitas pemenang hanya di apply_note baris);
            // periksa via + catatan baris.
            ck("d20-replay-$tag matcher logged + suspected via x4c-notiftime (x4c utuh)", ($m['status'] ?? '') === 'logged' && !empty($m['suspected']) && ($m['via'] ?? '') === 'x4c-notiftime');
            $row = logRow($db, $lR);
            ck("d20-replay-$tag catatan menyebut log pemenang + notif_time", stripos((string)$row['apply_note'], 'log #' . $lW) !== false && stripos((string)$row['apply_note'], 'notif_time') !== false);
            ck("d20-replay-$tag baris tetap logged + belum diterapkan + bukan spent", $row['match_status'] === 'logged' && $row['applied_at'] === null && $row['spent_of_log_id'] === null);
        }
        $rR = paylist_apply_payment($db, $lR);
        ck("d20-replay-$tag apply repost ditolak (bukan matched)", empty($rR['applied']));
        ck("d20-replay-$tag invoice baru tetap UNPAID", q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'UNPAID');
        ck("d20-replay-$tag pemasukan tetap 1 (hanya pemenang)", qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A36D20-{$tag}1','A36D20-{$tag}2')") === 1);
        $stN = pelState($db, $pelN);
        ck("d20-replay-$tag pelanggan baru tanpa efek (UNPAID/0/0)", $stN['status_pembayaran'] === 'UNPAID' && (int)$stN['masa_aktif'] === 0 && (int)$stN['poin'] === 0);
        if (($m['status'] ?? '') === 'logged' && !empty($m['suspected'])) $held++;
        cleanTest($db, [$tag . '1', $tag . '2', $tag . '3'], [$pelW, $pelN]);
    }
    ck('d20-replay 5/5 repost tertahan sebagai dugaan', $held === 5);
    echo "HASIL D20-REPLAY: $pass PASS, $fail FAIL (tertahan $held/5)\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-ref') {
    // (1) Referensi provider dinamespacing, tepat-satu-deretan-digit.
    // a. Satu deretan: 'shopee:<digit>' kanonis; repost spent via receipt_ref.
    $D = '1021571685500401';
    $txt = "Pembayaran Rp209.765 telah diterima pada transaksi $D.";
    ck('d20-ref-a satu deretan -> shopee:digit', paylist_receipt_ref('com.shopeepay.merchant', 'ShopeePay Merchant', $txt) === 'shopee:' . $D);
    [$pW, $lW] = mkFixture($db, 999999940, 'F11', 108000, 309, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'notif_time' => '2026-12-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW = paylist_apply_payment($db, $lW);
    ck('d20-ref-a apply pemenang berhasil', !empty($rW['applied']));
    ck('d20-ref-a receipt_ref pemenang tersimpan kanonis', logRow($db, $lW)['receipt_ref'] === 'shopee:' . $D);
    $lR = mkLogOnly($db, 999999940, 'F13', 109065, 'com.shopeepay.merchant', 'ShopeePay Merchant', $txt, '2026-12-07 10:00:00');
    $m = paylist_match_notification($db, $lR);
    echo "d20-ref-a match repost: " . json_encode($m) . "\n";
    ck('d20-ref-a repost spent via receipt_ref', ($m['status'] ?? '') === 'logged' && !empty($m['spent']) && ($m['via'] ?? '') === 'receipt_ref' && (int)($m['spent_of'] ?? 0) === $lW);
    cleanTest($db, ['F11', 'F13'], [999999940]);
    // b. Dua deretan BERBEDA: TANPA referensi kanonis (null); repost yang
    // sidiknya sama dengan pemenang ditahan D20 (bukan spent receipt_ref).
    $D1 = '1021571685500401'; $D2 = '1021571685500402';
    $txt2 = "Pembayaran Rp209.765 telah diterima pada transaksi $D1 dan transaksi $D2.";
    ck('d20-ref-b dua deretan berbeda -> null', paylist_receipt_ref('com.shopeepay.merchant', 'ShopeePay Merchant', $txt2) === null);
    [$pW2, $lW2] = mkFixture($db, 999999939, 'F21', 208000, 309, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt2, 'notif_time' => '2026-12-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW2 = paylist_apply_payment($db, $lW2);
    ck('d20-ref-b apply pemenang (tanpa ref) berhasil', !empty($rW2['applied']));
    ck('d20-ref-b receipt_ref pemenang tetap NULL', logRow($db, $lW2)['receipt_ref'] === null);
    [$pN2, $lNx2] = mkFixture($db, 999999938, 'F22', 207900, 409, null);
    $lR2 = mkLogOnly($db, 999999939, 'F23', 209765, 'com.shopeepay.merchant', 'ShopeePay Merchant', $txt2, '2026-12-11 09:00:00');
    $m2 = paylist_match_notification($db, $lR2);
    echo "d20-ref-b match repost dua-deretan: " . json_encode($m2) . "\n";
    checkHeldD20($db, $m2, $lR2, $lW2, 'd20-ref-b', 'notif_time berbeda');
    ck('d20-ref-b invoice baru tetap UNPAID', q1($db, "SELECT status FROM payment WHERE id=$pN2")['status'] === 'UNPAID');
    cleanTest($db, ['F21', 'F22', 'F23'], [999999939, 999999938]);
    // c. Deretan yang SAMA di judul + teks: tetap satu identitas kanonis.
    $txt3 = "Pembayaran Rp209.765 telah diterima pada transaksi $D1.";
    ck('d20-ref-c deretan sama di judul+teks -> shopee:digit', paylist_receipt_ref('com.shopeepay.merchant', "transaksi $D1", $txt3) === 'shopee:' . $D1);
    // d. Paket GoPay + teks memuat 'transaksi <digit>': tetap null (gerbang paket).
    ck('d20-ref-d paket GoPay + transaksi digit -> null', paylist_receipt_ref('com.gopay.merchant', 'GoPay Merchant', $txt) === null);
    // e. Paket kosong + teks ShopeePay: null (tanpa sinyal provider).
    ck('d20-ref-e paket kosong -> null', paylist_receipt_ref('', 'ShopeePay Merchant', $txt) === null);
    echo "HASIL D20-REF: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-ambig') {
    // (3) Event ambigu dikarantina + tercatat, tanpa silent drop.
    // a. 0 kandidat: repost tetap logged + catatan pemenang (bukan hilang).
    [$pW, $lW, $pN, $lR, $amount] = scenarioD20($db, 'A1', 999999940, 999999939, 109000, 310, 109900, 411, '2026-12-07 10:00:00', '2026-12-11 09:00:00', 100);
    $db->query("DELETE FROM payment WHERE id=$pN");
    $m = paylist_match_notification($db, $lR);
    echo "d20-ambig-a match (0 kandidat): " . json_encode($m) . "\n";
    checkHeldD20($db, $m, $lR, $lW, 'd20-ambig-a', 'notif_time berbeda');
    ck('d20-ambig-a pemasukan tetap 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A36D20-A11'") === 1);
    cleanTest($db, ['A11', 'A12', 'A13'], [999999940, 999999939]);
    // b. 2 kandidat: penjaga D20 mendahului cabang ambiguous — baris
    // logged + dugaan (bukan 'ambiguous' tanpa pemenang).
    $amount2 = expNom(210000, 311);
    $txt2 = 'Rp' . number_format($amount2, 0, ',', '.') . ' di Intermedia Network Solution.';
    [$pW2, $lW2] = mkFixture($db, 999999938, 'A21', 210000, 311, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => $txt2, 'notif_time' => '2026-12-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW2 = paylist_apply_payment($db, $lW2);
    ck('d20-ambig-b apply pemenang berhasil', !empty($rW2['applied']));
    [$pN2a, $lx] = mkFixture($db, 999999937, 'A22', 209900, 411, null);
    [$pN2b, $lx2] = mkFixture($db, 999999936, 'A23', 209900, 411, null);
    $lR2 = mkLogOnly($db, 999999938, 'A24', $amount2, 'com.gopay.merchant', 'GoPay Merchant', $txt2, '2026-12-11 09:00:00');
    $m2 = paylist_match_notification($db, $lR2);
    echo "d20-ambig-b match (2 kandidat): " . json_encode($m2) . "\n";
    checkHeldD20($db, $m2, $lR2, $lW2, 'd20-ambig-b', 'notif_time berbeda');
    ck('d20-ambig-b kedua invoice tetap UNPAID', q1($db, "SELECT status FROM payment WHERE id=$pN2a")['status'] === 'UNPAID' && q1($db, "SELECT status FROM payment WHERE id=$pN2b")['status'] === 'UNPAID');
    cleanTest($db, ['A21', 'A22', 'A23', 'A24'], [999999938, 999999937, 999999936]);
    // c. Idempotensi tahan: matcher kedua atas baris tertahan tetap tertahan.
    [$pW3, $lW3, $pN3, $lR3, $amount3] = scenarioD20($db, 'A3', 999999935, 999999934, 111000, 311, 110900, 411, '2026-12-07 10:00:00', '2026-12-11 09:00:00', 100);
    $m3a = paylist_match_notification($db, $lR3);
    $m3b = paylist_match_notification($db, $lR3);
    echo "d20-ambig-c match ke-1: " . json_encode($m3a) . " ke-2: " . json_encode($m3b) . "\n";
    ck('d20-ambig-c matcher ke-2 tetap tertahan d20-durable', ($m3b['status'] ?? '') === 'logged' && !empty($m3b['suspected']) && ($m3b['via'] ?? '') === 'd20-durable' && (int)($m3b['suspected_of'] ?? 0) === $lW3);
    ck('d20-ambig-c catatan pemenang utuh sesudah match ke-2', stripos((string)logRow($db, $lR3)['apply_note'], 'log #' . $lW3) !== false);
    cleanTest($db, ['A31', 'A32', 'A33'], [999999935, 999999934]);
    echo "HASIL D20-AMBIG: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-release') {
    // Jalan lepas operator warganet: rematch/kode-birth/resolve/force-match
    // SEMUANYA TERTUTUP untuk baris D20 (cermin penolakan x4c). Operator
    // yang memverifikasi ini memang pembayaran berbeda melunasinya
    // MANUAL di finance (simulasi manualFinance di bawah, bukan jalur
    // kode matcher/apply); baris log tetap menunjukkan identitas pemenang.
    [$pW, $lW, $pN, $lR, $amount] = scenarioD20($db, 'L1', 999999940, 999999939, 310000, 311, 309900, 411, '2026-12-07 12:00:01', '2026-12-11 09:00:01', 100);
    $m = paylist_match_notification($db, $lR);
    checkHeldD20($db, $m, $lR, $lW, 'd20-release awal', 'notif_time berbeda');
    $rm = paylist_rematch_log($db, $lR, 'A36D20-uji');
    echo "d20-release rematch: " . json_encode($rm) . "\n";
    ck('d20-release re-match tetap logged + tidak lunas', ($rm['after'] ?? '') === 'logged' && empty($rm['applied']));
    ck('d20-release baris tetap logged + belum diterapkan', logRow($db, $lR)['match_status'] === 'logged' && logRow($db, $lR)['applied_at'] === null);
    $kb = paylist_kode_birth_rematch($db, $pN, 411);
    echo "d20-release kode-birth: " . json_encode($kb) . "\n";
    ck('d20-release kode-birth 0 lunas', (int)($kb['applied'] ?? -1) === 0);
    ck('d20-release kode-birth baris tetap tertahan', logRow($db, $lR)['match_status'] === 'logged' && logRow($db, $lR)['applied_at'] === null);
    $rs = paylist_resolve_spent($db, $lR, 'A36D20-uji', 'transaksi 1021571685500999', $pN, 'gopay');
    echo "d20-release resolve: " . json_encode($rs) . "\n";
    ck('d20-release resolve ditolak (bukan baris spent)', empty($rs['ok']) && stripos((string)($rs['note'] ?? ''), 'tidak bertanda spent') !== false);
    $fm0 = paylist_force_match($db, $lR, 'A36D20-uji', '', $pN, 'gopay');
    ck('d20-release force-match tanpa bukti ditolak', empty($fm0['ok']) && stripos((string)($fm0['note'] ?? ''), 'referensi bukti wajib') !== false);
    ck('d20-release baris tetap tertahan sesudah tolak tanpa bukti', logRow($db, $lR)['match_status'] === 'logged' && logRow($db, $lR)['applied_at'] === null);
    $fm = paylist_force_match($db, $lR, 'A36D20-uji', 'transaksi 1021571685500999', $pN, 'gopay');
    echo "d20-release force-match berbukti: " . json_encode($fm) . "\n";
    ck('d20-release force-match berbukti DITOLAK (baris D20)', empty($fm['ok']) && empty($fm['applied']) && stripos((string)($fm['note'] ?? ''), 'force-match ditolak') !== false && stripos((string)($fm['note'] ?? ''), 'lunasi manual di finance') !== false);
    ck('d20-release invoice baru tetap UNPAID sesudah tolak force-match', q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'UNPAID');
    ck('d20-release baris tetap tertahan sesudah tolak force-match berbukti', logRow($db, $lR)['match_status'] === 'logged' && logRow($db, $lR)['applied_at'] === null);
    // Pemulihan: pelunasan manual di finance (simulasi operator).
    manualFinance($db, $pN, 999999939, 'L12', 109900);
    ck('d20-release pelunasan manual finance: invoice baru PAID', q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'PAID');
    ck('d20-release pemasukan kini 2 (pemenang + manual finance)', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A36D20-L11','A36D20-L12')") === 2);
    $stN = pelState($db, 999999939);
    ck('d20-release pelanggan baru PAID/30/10 sesudah manual finance', $stN['status_pembayaran'] === 'PAID' && (int)$stN['masa_aktif'] === 30 && (int)$stN['poin'] === 10);
    $row = logRow($db, $lR);
    echo "d20-release catatan akhir: " . (string)$row['apply_note'] . "\n";
    ck('d20-release baris tetap menunjukkan identitas pemenang (bukan silent)', stripos((string)$row['apply_note'], 'log #' . $lW) !== false && stripos((string)$row['apply_note'], 'diduga pembayaran ganda (D20)') !== false);
    ck('d20-release baris tetap logged + belum diterapkan (bukan spent)', $row['match_status'] === 'logged' && $row['applied_at'] === null && $row['spent_of_log_id'] === null);
    cleanTest($db, ['L11', 'L12', 'L13'], [999999940, 999999939]);
    echo "HASIL D20-RELEASE: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-legit') {
    // Pembayaran bulanan SAH kedua (sidik sama, notif_time BERBEDA):
    // di bawah D20 ia DITAHAN untuk tinjauan (perubahan perilaku yang
    // disadari — bukan lunas otomatis), lalu DIPULIHKAN lewat pelunasan
    // manual di finance (force-match MENOLAK baris D20 di warganet).
    // Dua pembayaran sah -> dua pelunasan.
    $amount = expNom(410000, 311);
    $txt = 'Rp' . number_format($amount, 0, ',', '.') . ' di Intermedia Network Solution.';
    [$pW, $lW] = mkFixture($db, 999999940, 'G11', 410000, 311, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => $txt, 'notif_time' => '2026-11-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW = paylist_apply_payment($db, $lW);
    ck('d20-legit apply pemenang (bulan lalu) berhasil', !empty($rW['applied']));
    [$pN, $lNx] = mkFixture($db, 999999939, 'G12', 409900, 411, null);
    $lN = mkLogOnly($db, 999999939, 'G13', $amount, 'com.gopay.merchant', 'GoPay Merchant', $txt, '2026-12-07 10:00:00');
    $m = paylist_match_notification($db, $lN);
    echo "d20-legit match pembayaran baru: " . json_encode($m) . "\n";
    checkHeldD20($db, $m, $lN, $lW, 'd20-legit tahan', 'notif_time berbeda');
    ck('d20-legit pembayaran baru BELUM lunas sebelum pelepasan', q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'UNPAID');
    $fm = paylist_force_match($db, $lN, 'A36D20-uji', 'transaksi 1021571685500998', $pN, 'gopay');
    echo "d20-legit force-match berbukti: " . json_encode($fm) . "\n";
    ck('d20-legit force-match DITOLAK (baris D20, warganet)', empty($fm['ok']) && empty($fm['applied']) && stripos((string)($fm['note'] ?? ''), 'force-match ditolak') !== false);
    manualFinance($db, $pN, 999999939, 'G12', 109900);
    ck('d20-legit pelepasan manual finance berhasil + lunas', q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'PAID');
    ck('d20-legit kedua invoice PAID (2 pembayaran sah)', q1($db, "SELECT status FROM payment WHERE id=$pW")['status'] === 'PAID' && q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'PAID');
    ck('d20-legit pemasukan 2 (satu per pembayaran)', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A36D20-G11','A36D20-G12')") === 2);
    $stN = pelState($db, 999999939);
    ck('d20-legit pelanggan baru PAID/30/10 sesudah pelepasan', $stN['status_pembayaran'] === 'PAID' && (int)$stN['masa_aktif'] === 30 && (int)$stN['poin'] === 10);
    ck('d20-legit baris tetap menunjukkan identitas pemenang', stripos((string)logRow($db, $lN)['apply_note'], 'log #' . $lW) !== false && stripos((string)logRow($db, $lN)['apply_note'], 'diduga pembayaran ganda (D20)') !== false);
    cleanTest($db, ['G11', 'G12', 'G13'], [999999940, 999999939]);
    echo "HASIL D20-LEGIT: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-concurrent') {
    // A. Dua invoice konkuren bernominal sama + SATU pembayaran segar
    // (tanpa pemenang lama): ambiguous, 0 settlement; operator menunjuk
    // satu lewat force-match -> tepat satu lunas.
    $amountA = expNom(510000, 311);
    $txtA = 'Rp' . number_format($amountA, 0, ',', '.') . ' di Intermedia Network Solution.';
    [$pA1, $lx] = mkFixture($db, 999999940, 'C11', 510000, 311, null);
    [$pA2, $lx2] = mkFixture($db, 999999939, 'C12', 510000, 311, null);
    // mkFixture C11/C12 memakai base+kode SAMA -> nominal harapan sama.
    // (C12 base 110000 kode 311 memberi nominal sama dengan C11.)
    $lA = mkLogOnly($db, 999999940, 'C13', $amountA, 'com.gopay.merchant', 'GoPay Merchant', $txtA, '2026-12-11 09:00:00');
    $mA = paylist_match_notification($db, $lA);
    echo "d20-conc-A match (2 invoice, 1 bayar): " . json_encode($mA) . "\n";
    ck('d20-conc-A ambiguous 2 kandidat, 0 settlement', ($mA['status'] ?? '') === 'ambiguous' && (int)($mA['candidates'] ?? 0) === 2);
    ck('d20-conc-A kedua invoice tetap UNPAID', q1($db, "SELECT status FROM payment WHERE id=$pA1")['status'] === 'UNPAID' && q1($db, "SELECT status FROM payment WHERE id=$pA2")['status'] === 'UNPAID');
    $fmA = paylist_force_match($db, $lA, 'A36D20-uji', 'transaksi 1021571685500888', $pA1, 'gopay');
    ck('d20-conc-A force-match ke invoice-1 berhasil + lunas', !empty($fmA['ok']) && !empty($fmA['applied']));
    ck('d20-conc-A tepat satu PAID (invoice-1), invoice-2 UNPAID', q1($db, "SELECT status FROM payment WHERE id=$pA1")['status'] === 'PAID' && q1($db, "SELECT status FROM payment WHERE id=$pA2")['status'] === 'UNPAID');
    ck('d20-conc-A pemasukan tepat 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A36D20-C11','A36D20-C12')") === 1);
    cleanTest($db, ['C11', 'C12', 'C13'], [999999940, 999999939]);
    // B. Dua invoice konkuren + DUA pembayaran berbeda bernominal sama
    // (sidik sama, notif_time berbeda). Bayar-1 dibuat 100 jam lalu agar
    // penjaga sidik 72 jam TIDAK menangkap bayar-2 (yang diuji adalah
    // klaim durable D20, bukan spent 72 jam): bayar-1 ambiguous ->
    // force-match invoice-1; bayar-2 DITAHAN D20 (pemenang bayar-1) ->
    // force-match DITOLAK -> pelunasan manual finance -> invoice-2.
    // Dua invoice PAID, masing-masing satu bayar.
    $amountB = expNom(620000, 312);
    $txtB = 'Rp' . number_format($amountB, 0, ',', '.') . ' di Intermedia Network Solution.';
    [$pB1, $lx] = mkFixture($db, 999999938, 'C21', 620000, 312, null);
    [$pB2, $lx2] = mkFixture($db, 999999937, 'C22', 620000, 312, null);
    $lB1 = mkLogOnly($db, 999999938, 'C23', $amountB, 'com.gopay.merchant', 'GoPay Merchant', $txtB, '2026-12-11 09:00:01', '(NOW() - INTERVAL 100 HOUR)');
    $mB1 = paylist_match_notification($db, $lB1);
    echo "d20-conc-B match bayar-1: " . json_encode($mB1) . "\n";
    ck('d20-conc-B bayar-1 ambiguous 2 kandidat', ($mB1['status'] ?? '') === 'ambiguous' && (int)($mB1['candidates'] ?? 0) === 2);
    $fmB1 = paylist_force_match($db, $lB1, 'A36D20-uji', 'transaksi 1021571685500881', $pB1, 'gopay');
    ck('d20-conc-B bayar-1 force-match invoice-1 lunas', !empty($fmB1['ok']) && !empty($fmB1['applied']));
    $lB2 = mkLogOnly($db, 999999937, 'C24', $amountB, 'com.gopay.merchant', 'GoPay Merchant', $txtB, '2026-12-11 09:00:02');
    $mB2 = paylist_match_notification($db, $lB2);
    echo "d20-conc-B match bayar-2: " . json_encode($mB2) . "\n";
    checkHeldD20($db, $mB2, $lB2, $lB1, 'd20-conc-B bayar-2 tahan D20', 'notif_time berbeda');
    $fmB2 = paylist_force_match($db, $lB2, 'A36D20-uji', 'transaksi 1021571685500882', $pB2, 'gopay');
    echo "d20-conc-B force-match bayar-2 berbukti: " . json_encode($fmB2) . "\n";
    ck('d20-conc-B force-match bayar-2 DITOLAK (baris D20, warganet)', empty($fmB2['ok']) && empty($fmB2['applied']) && stripos((string)($fmB2['note'] ?? ''), 'force-match ditolak') !== false);
    ck('d20-conc-B invoice-2 tetap UNPAID sesudah tolak', q1($db, "SELECT status FROM payment WHERE id=$pB2")['status'] === 'UNPAID');
    manualFinance($db, $pB2, 999999937, 'C22', 120000);
    ck('d20-conc-B bayar-2 lunas lewat manual finance', q1($db, "SELECT status FROM payment WHERE id=$pB2")['status'] === 'PAID');
    ck('d20-conc-B kedua invoice PAID (satu bayar satu invoice)', q1($db, "SELECT status FROM payment WHERE id=$pB1")['status'] === 'PAID' && q1($db, "SELECT status FROM payment WHERE id=$pB2")['status'] === 'PAID');
    ck('d20-conc-B pemasukan tepat 2', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A36D20-C21','A36D20-C22')") === 2);
    ck('d20-conc-B baris bayar-2 tetap menunjukkan identitas pemenang', stripos((string)logRow($db, $lB2)['apply_note'], 'log #' . $lB1) !== false && stripos((string)logRow($db, $lB2)['apply_note'], 'diduga pembayaran ganda (D20)') !== false);
    cleanTest($db, ['C21', 'C22', 'C23', 'C24'], [999999938, 999999937]);
    echo "HASIL D20-CONCURRENT: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-apply') {
    // Klaim atomik + rollback apply warganet (paylist_apply_payment,
    // SHA cbc37a78 — verifikasi perbaikan fail-open Audit35 butir 6).
    // a. Konflik klaim-resi: referensi sudah diklaim log lain -> tolak
    //    tanpa efek; catatan penolakan tercatat; retry sesudah klaim
    //    penghalang dihapus -> lunas (tidak ada klaim parsial tersisa).
    $D = '1021571685500777';
    $txt = "Pembayaran Rp209.765 telah diterima pada transaksi $D.";
    [$pK, $lK] = mkFixture($db, 999999940, 'K11', 108000, 309, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'notif_time' => '2026-12-11 09:00:00', 'recv' => 'DEFAULT', 'status' => 'matched']);
    $db->query("INSERT INTO paylist_receipt_claims (receipt_ref, log_id, account) VALUES ('shopee:$D', 999999998, 'netter-shopeepay')");
    $rK1 = paylist_apply_payment($db, $lK);
    echo "d20-apply konflik: " . json_encode($rK1) . "\n";
    ck('d20-apply-a klaim konflik ditolak tanpa lunas', empty($rK1['applied']));
    ck('d20-apply-a balasan penolakan menyebut sudah diklaim', stripos((string)($rK1['note'] ?? ''), 'sudah diklaim') !== false);
    $rowK = logRow($db, $lK);
    echo "d20-apply-a catatan: " . (string)$rowK['apply_note'] . "\n";
    ck('d20-apply-a catatan penolakan menyebut sudah diklaim', stripos((string)$rowK['apply_note'], 'sudah diklaim') !== false);
    ck('d20-apply-a payment tetap UNPAID + pemasukan 0 + pelanggan utuh', q1($db, "SELECT status FROM payment WHERE id=$pK")['status'] === 'UNPAID' && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A36D20-K11'") === 0 && pelState($db, 999999940)['status_pembayaran'] === 'UNPAID');
    ck('d20-apply-a TIDAK ada klaim untuk log ini (hanya klaim penghalang)', qn($db, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE log_id=$lK") === 0 && qn($db, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D'") === 1);
    $db->query("DELETE FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D' AND log_id=999999998");
    $rK2 = paylist_apply_payment($db, $lK);
    ck('d20-apply-a retry sesudah penghalang dihapus -> lunas', !empty($rK2['applied']));
    ck('d20-apply-a klaim kini milik log ini', (int)(q1($db, "SELECT log_id FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D'")['log_id'] ?? 0) === $lK);
    ck('d20-apply-a pemasukan tepat 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A36D20-K11'") === 1);
    cleanTest($db, ['K11'], [999999940]);
    // b. Rollback tengah transaksi: pemasukan idtrx sudah ada -> apply
    //    melempar -> rollback penuh (klaim parsial ikut lepas); retry
    //    sesudah penghalang dihapus -> lunas.
    $D2 = '1021571685500778';
    $txt2 = "Pembayaran Rp209.765 telah diterima pada transaksi $D2.";
    [$pR, $lR] = mkFixture($db, 999999939, 'K21', 108000, 309, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt2, 'notif_time' => '2026-12-11 09:00:00', 'recv' => 'DEFAULT', 'status' => 'matched']);
    $db->query("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES ('A36D20-K21', 999999939, 'A36D20 Test', 'A36D20-Profile', 108000, NOW(), 'qris')");
    $rR1 = paylist_apply_payment($db, $lR);
    echo "d20-apply rollback: " . json_encode($rR1) . "\n";
    ck('d20-apply-b apply gagal (pemasukan sudah ada)', empty($rR1['applied']));
    ck('d20-apply-b balasan gagal menyebut sudah ada', stripos((string)($rR1['note'] ?? ''), 'sudah ada') !== false);
    ck('d20-apply-b payment tetap UNPAID', q1($db, "SELECT status FROM payment WHERE id=$pR")['status'] === 'UNPAID');
    ck('d20-apply-b pelanggan utuh (UNPAID/0/0)', pelState($db, 999999939)['status_pembayaran'] === 'UNPAID' && (int)pelState($db, 999999939)['masa_aktif'] === 0 && (int)pelState($db, 999999939)['poin'] === 0);
    ck('d20-apply-b klaim parsial ikut rollback (0 klaim untuk ref ini)', qn($db, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D2'") === 0);
    ck('d20-apply-b outbox 0 untuk log ini', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=$lR") === 0);
    ck('d20-apply-b pemasukan tetap 1 (hanya yang ditanam)', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A36D20-K21'") === 1);
    $db->query("DELETE FROM pemasukan WHERE idtrx='A36D20-K21'");
    $rR2 = paylist_apply_payment($db, $lR);
    ck('d20-apply-b retry sesudah penghalang dihapus -> lunas', !empty($rR2['applied']));
    ck('d20-apply-b pemasukan tepat 1 sesudah retry', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A36D20-K21'") === 1);
    cleanTest($db, ['K21'], [999999939]);
    echo "HASIL D20-APPLY: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-race-prep') {
    // Siapkan dua log matched untuk lomba apply paralel (drive menjalankan
    // runner a36d20-apply-wg.php 2x konkuren per log; runner HANYA
    // memuat paylist_apply.php — bukti fail-closed auto-load klaim).
    $D = '1021571685500779';
    $txt = "Pembayaran Rp162.555 telah diterima pada transaksi $D.";
    [$pS, $lS] = mkFixture($db, 999999940, 'R11', 160000, 316, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'notif_time' => '2026-12-11 09:00:00', 'recv' => 'DEFAULT', 'status' => 'matched']);
    $amountG = expNom(161000, 317);
    $txtG = 'Rp' . number_format($amountG, 0, ',', '.') . ' di Intermedia Network Solution.';
    [$pG, $lG] = mkFixture($db, 999999939, 'R21', 161000, 317, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => $txtG, 'notif_time' => '2026-12-11 09:00:00', 'recv' => 'DEFAULT', 'status' => 'matched']);
    echo "RACE-LOG-SHOPEE=$lS RACE-PROF-SHOPEE=$pS RACE-LOG-GOPAY=$lG RACE-PROF-GOPAY=$pG\n";
    echo "HASIL D20-RACE-PREP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-race-check') {
    $lS = (int)($argv[2] ?? 0); $pS = (int)($argv[3] ?? 0);
    $lG = (int)($argv[4] ?? 0); $pG = (int)($argv[5] ?? 0);
    $D = '1021571685500779';
    ck('d20-race ShopeePay payment PAID tepat sekali', q1($db, "SELECT status FROM payment WHERE id=$pS")['status'] === 'PAID');
    ck('d20-race ShopeePay pemasukan tepat 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A36D20-R11'") === 1);
    ck('d20-race ShopeePay klaim tepat 1 milik log ini', qn($db, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D' AND log_id=$lS") === 1);
    ck('d20-race ShopeePay pelanggan PAID/30/10 (sekali, bukan ganda)', pelState($db, 999999940)['status_pembayaran'] === 'PAID' && (int)pelState($db, 999999940)['masa_aktif'] === 30 && (int)pelState($db, 999999940)['poin'] === 10);
    ck('d20-race GoPay payment PAID tepat sekali', q1($db, "SELECT status FROM payment WHERE id=$pG")['status'] === 'PAID');
    ck('d20-race GoPay pemasukan tepat 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A36D20-R21'") === 1);
    ck('d20-race GoPay pelanggan PAID/30/10 (sekali, bukan ganda)', pelState($db, 999999939)['status_pembayaran'] === 'PAID' && (int)pelState($db, 999999939)['masa_aktif'] === 30 && (int)pelState($db, 999999939)['poin'] === 10);
    ck('d20-race GoPay log applied_at terisi sekali', logRow($db, $lG)['applied_at'] !== null);
    cleanTest($db, ['R11', 'R21'], [999999940, 999999939]);
    echo "HASIL D20-RACE-CHECK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-restart') {
    // Siapkan satu baris D20-tertahan; drive me-restart container warganet-staging,
    // lalu d20-restart-check memverifikasi keadaan bertahan.
    [$pW, $lW, $pN, $lR, $amount] = scenarioD20($db, 'K1', 999999940, 999999939, 610000, 311, 609900, 411, '2026-12-07 10:00:00', '2026-12-11 09:00:00', 100);
    $m = paylist_match_notification($db, $lR);
    checkHeldD20($db, $m, $lR, $lW, 'd20-restart tahan awal', 'notif_time berbeda');
    echo "RESTART-STATE logW=$lW logR=$lR profW=$pW profN=$pN pemasukan=" . qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A36D20-K11','A36D20-K12')") . " outbox=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id IN ($lW,$lR)") . "\n";
    echo "HASIL D20-RESTART: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'd20-restart-check') {
    $lW = (int)q1($db, "SELECT id FROM paylist_log WHERE dedupe_key='A36D20-LOGK11'")['id'];
    $lR = (int)q1($db, "SELECT id FROM paylist_log WHERE dedupe_key='A36D20-LOGK13'")['id'];
    $pW = (int)q1($db, "SELECT id FROM payment WHERE idtrx='A36D20-K11'")['id'];
    $pN = (int)q1($db, "SELECT id FROM payment WHERE idtrx='A36D20-K12'")['id'];
    ck('d20-restart-check pemenang tetap PAID', q1($db, "SELECT status FROM payment WHERE id=$pW")['status'] === 'PAID');
    ck('d20-restart-check invoice baru tetap UNPAID', q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'UNPAID');
    ck('d20-restart-check pemasukan tetap 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A36D20-K11','A36D20-K12')") === 1);
    $rowR = logRow($db, $lR);
    ck('d20-restart-check baris tertahan bertahan (logged + belum diterapkan)', $rowR['match_status'] === 'logged' && $rowR['applied_at'] === null && $rowR['spent_of_log_id'] === null);
    ck('d20-restart-check catatan pemenang bertahan', stripos((string)$rowR['apply_note'], 'log #' . $lW) !== false && stripos((string)$rowR['apply_note'], 'D20') !== false);
    $rm = paylist_rematch_log($db, $lR, 'A36D20-uji-restart');
    echo "d20-restart-check rematch sesudah restart: " . json_encode($rm) . "\n";
    ck('d20-restart-check re-match sesudah restart tetap tertahan', ($rm['after'] ?? '') === 'logged' && empty($rm['applied']));
    ck('d20-restart-check pemasukan tetap 1 sesudah re-match + tick worker', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A36D20-K11','A36D20-K12')") === 1);
    cleanTest($db, ['K11', 'K12', 'K13'], [999999940, 999999939]);
    echo "HASIL D20-RESTART-CHECK: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'cleanup') {
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A36D20-%'");
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A36D20%'");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A36D20-%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A36D20-%'");
    $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A36D20-%'");
    $ids = [];
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    if ($ids) {
        $il = implode(',', $ids);
        $db->query("DELETE FROM paylist_effect_failed_log WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_effect_outbox WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_receipt_claims WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_evidence_watch WHERE log_id IN ($il)");
        $db->query("DELETE FROM paylist_evidence_bindings WHERE log_id IN ($il)");
    }
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A36D20-%'");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    ck('cleanup fixture payment 0', qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A36D20-%'") === 0);
    ck('cleanup fixture log 0', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A36D20-%'") === 0);
    ck('cleanup fixture pemasukan 0', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A36D20-%'") === 0);
    ck('cleanup fixture pelanggan 0', qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")") === 0);
    ck('cleanup P997 utuh (ISOLIR/0/0)', pelState($db, 999999997)['status_pembayaran'] === 'ISOLIR' && (int)pelState($db, 999999997)['masa_aktif'] === 0 && (int)pelState($db, 999999997)['poin'] === 0);
    ck('cleanup log 918/919/920 tetap logged', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    echo "HASIL CLEANUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
echo "mode tidak dikenal: $mode\n";
exit(2);
