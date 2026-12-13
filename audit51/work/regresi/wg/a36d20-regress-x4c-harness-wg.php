<?php
// Harness Audit35 butir (6) — warganet staging (PR #8 7618377944).
// Cross-invoice concurrent apply, namespace resi, late repost >72 jam,
// regresi final cross-channel — DI ATAS perbaikan P1 Audit 35 yang sudah
// live (effect_outbox.php e9bd744e...). TIDAK mengubah kode perbaikan.
// Dijalankan di container: docker exec warganet-staging php /tmp/a35x-harness-wg.php <mode>
// Mode: setup | x1a | x1b | x1c | x2 | x3a | x3b | x3c | x3d | x4a | x4b
//       | x4c | x4d | x5 | cleanup | state
// Fake MikroTik (a35x-fake-mt.php, 127.0.0.1:7128) dikendalikan drive.
// Cron worker + watchdog DITAHAN drive (flock host) selama uji.
// Fixture: pelanggan 999999980..999999965, prefix A35X, router A35X-FAKE.
// TIDAK menyentuh: pelanggan 999999997, log 918/919/920, antrean lama,
// produksi, deV2. Tidak ada kiriman WA/email sungguhan (kontak fixture
// palsu; gateway staging gagal — hanya percobaan, attempts tercatat).
// Catatan warganet: apply TIDAK mengantre email (struk email belum
// diaktifkan di jalur ini) — kanal email diuji via baris sintetis
// (pola A34 7.6). Legacy MT tanpa provisioning_id di warganet = SENT
// terverifikasi read-back (desain wg, bukan TERMINAL-LEGACY seperti deV2).
// x4c adalah UJI PERBAIKAN (keputusan owner 11 Des 2026 19:58 WIB):
// repost GoPay >72 jam yang notif_time-nya sama persis dengan
// pemenang bersidik sama DITAHAN sebagai dugaan (x4c-notiftime),
// bukan lagi melunasi invoice baru. x4d = kontrol negatif
// (pembayaran sah bernominal sama, notif_time berbeda, tetap lunas).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_apply.php';
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/effect_outbox.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0; $temuan = 0;
function ck($label, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS $label\n"; } else { $fail++; echo "FAIL $label\n"; } }
// Audit46: flush lewat job effect kanonis dari drive host (gate fence
// audit44 menolak flush langsung); mode x5 dipecah prep/mid/check,
// stats worker diteruskan base64 JSON. Assertion ck() persis sama.
function a46Save($k, $v) { file_put_contents("/tmp/a46-$k.json", json_encode($v)); }
function a46Load($k) { $v = json_decode(@file_get_contents("/tmp/a46-$k.json"), true); return is_array($v) ? $v : []; }
function a46Stats($argv, $i = 2) { $v = json_decode(base64_decode((string)($argv[$i] ?? '')), true); return is_array($v) ? $v : []; }
function q1($db, $sql) { $r = $db->query($sql); return $r ? $r->fetch_assoc() : null; }
function qn($db, $sql) { $r = $db->query($sql); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($base, $kode) { $b = (int)ceil((float)$base); return $b + (int)ceil($b * 0.007) + (int)$kode; }
function outboxRow($db, $logId, $kind) {
    $s = $db->prepare("SELECT * FROM paylist_effect_outbox WHERE log_id = ? AND kind = ? LIMIT 1");
    $s->bind_param('is', $logId, $kind);
    $s->execute(); $r = $s->get_result()->fetch_assoc(); $s->close(); return $r;
}
function outboxById($db, $oid) { return q1($db, "SELECT * FROM paylist_effect_outbox WHERE id=" . (int)$oid); }
function provRows($db, $pel) {
    $s = $db->prepare("SELECT * FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? ORDER BY generation ASC");
    $s->bind_param('i', $pel); $s->execute(); $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close(); return $rows;
}
function pelState($db, $pel) {
    return q1($db, "SELECT id_pelanggan,status_pembayaran,masa_aktif,poin,router,layanan FROM pelanggan WHERE id_pelanggan=$pel");
}
function logRow($db, $logId) { return q1($db, "SELECT * FROM paylist_log WHERE id=" . (int)$logId); }
function fakeState($path) { $s = @json_decode(@file_get_contents($path), true); return is_array($s) ? $s : null; }
function fakeWrite($dir, $state) { file_put_contents($dir . '/mt-state.json', json_encode($state)); }
function fakeSetSecret($dir, $pel, $profile) {
    $fs = fakeState($dir . '/mt-state.json') ?: ['secrets' => [], 'profiles' => []];
    // .id HARUS dipertahankan: fake mencocokkan /ppp/secret/set lewat .id;
    // menimpa seluruh entri dengan '.id'=>'*1' membuat set mendarat ke
    // secret pertama (terbukti x5: set ke 999999965 malah mengubah
    // 999999980, verifikasi gagal).
    if (!isset($fs['secrets'][(string)$pel])) $fs['secrets'][(string)$pel] = ['.id' => '*9' . substr((string)$pel, -2), 'profile' => $profile, 'comment' => 'A35X Test'];
    else $fs['secrets'][(string)$pel]['profile'] = $profile;
    fakeWrite($dir, $fs);
}
function fakeLogSets($db, $path, $sinceTs, $profile = null) {
    $n = 0; $profiles = [];
    foreach (@file($path) ?: [] as $l) {
        $j = json_decode(trim($l), true);
        if (!is_array($j) || ($j['ts'] ?? 0) <= $sinceTs) continue;
        $cmd = $j['cmd'][0] ?? '';
        if ($cmd === '/ppp/secret/set') {
            foreach ($j['cmd'] as $w) if (strpos($w, '=profile=') === 0) { $n++; $profiles[] = substr($w, 9); }
        }
    }
    if ($profile !== null) { $n = 0; foreach ($profiles as $p) if ($p === $profile) $n++; return $n; }
    return [$n, $profiles];
}
// Audit46: flushMT/flushWE langsung dihapus — flush hanya job effect kanonis.
$FAKE_DIR = '/tmp/a35xfake';
$PELS = [999999980,999999979,999999978,999999977,999999976,999999975,999999974,999999973,999999972,999999971,999999970,999999969,999999968,999999967,999999966,999999965];
function mkPelanggan($db, $pel) {
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A35X Test','A35X-Profile','a35x-test@example.invalid','6280000000000','$pel',100000,CURDATE(),'A35X-fixture-tidak-dipakai',0,'UNPAID',0,'A35X-FAKE','0')");
}
function mkFixture($db, $pel, $suf, $base, $kode, $log = null) {
    $amount = expNom($base, $kode);
    $db->query("DELETE FROM pemasukan WHERE idtrx='A35X-$suf'");
    $db->query("DELETE FROM payment WHERE idtrx='A35X-$suf'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key='A35X-LOG$suf'");
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A35X-$suf','$pel','A35X Test','A35X-Profile',$base,'UNPAID',$kode,NOW())");
    $payId = (int)$db->insert_id;
    $logId = 0;
    if ($log !== null) {
        $pkg = $log['pkg']; $title = $db->real_escape_string($log['title']); $text = $db->real_escape_string($log['text']);
        $nt = $db->real_escape_string($log['notif_time'] ?? '2026-12-11 17:00:00');
        $recv = $log['recv'] ?? null; $recvSql = $recv === null ? 'DEFAULT' : $recv;
        $status = $log['status']; $mpay = $status === 'matched' ? (string)$payId : 'NULL'; $mpel = $status === 'matched' ? "'$pel'" : 'NULL';
        $db->query("INSERT INTO paylist_log (device, source_pkg, amount, raw_title, raw_text, notif_time, received_at, dedupe_key, match_status, matched_id_payment, matched_id_pelanggan, payload_json) VALUES ('A35X','$pkg',$amount,'$title','$text','$nt',$recvSql,'A35X-LOG$suf','$status',$mpay,$mpel,'{}')");
        $logId = (int)$db->insert_id;
    }
    echo "fixture $suf: pel=$pel pay=$payId log=$logId amount=$amount\n";
    return [$payId, $logId, $amount];
}
function mkLogOnly($db, $pel, $suf, $amount, $pkg, $title, $text, $status = 'logged', $recv = null) {
    $db->query("DELETE FROM paylist_log WHERE dedupe_key='A35X-LOG$suf'");
    $t = $db->real_escape_string($title); $x = $db->real_escape_string($text);
    $recvSql = $recv === null ? 'DEFAULT' : $recv;
    $db->query("INSERT INTO paylist_log (device, source_pkg, amount, raw_title, raw_text, notif_time, received_at, dedupe_key, match_status, payload_json) VALUES ('A35X','$pkg',$amount,'$t','$x','2026-12-11 17:00:00',$recvSql,'A35X-LOG$suf','$status','{}')");
    $logId = (int)$db->insert_id;
    echo "log-only $suf: pel=$pel log=$logId amount=$amount\n";
    return $logId;
}
function cleanTest($db, $sufs, $pels) {
    $ids = [];
    $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A35X-LOG%' AND (" . implode(' OR ', array_map(function ($s) use ($db) { return "dedupe_key='A35X-LOG" . $db->real_escape_string($s) . "'"; }, $sufs)) . ")");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    foreach ($sufs as $suf) {
        $db->query("DELETE FROM pemasukan WHERE idtrx='A35X-$suf'");
        $db->query("DELETE FROM payment WHERE idtrx='A35X-$suf'");
        $db->query("DELETE FROM paylist_log WHERE dedupe_key='A35X-LOG$suf'");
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
function runBg($cmd, $tag) {
    $pid = (int)trim(shell_exec($cmd . " > /tmp/a35x$tag.log 2>&1; echo \$? > /tmp/a35x$tag.rc & echo \$!"));
    return $pid;
}
function waitRcFile($tag, $timeoutSec = 60) {
    $t0 = microtime(true);
    while (microtime(true) - $t0 < $timeoutSec) {
        if (file_exists("/tmp/a35x$tag.rc")) return (int)trim((string)@file_get_contents("/tmp/a35x$tag.rc"));
        usleep(100000);
    }
    return -1;
}
function readBgJson($tag) {
    $txt = trim((string)@file_get_contents("/tmp/a35x$tag.log"));
    $j = json_decode($txt, true);
    return is_array($j) ? $j : ['_raw' => $txt];
}
function applyConcurrent($logA, $logB) {
    @unlink('/tmp/a35xca.rc'); @unlink('/tmp/a35xcb.rc');
    @unlink('/tmp/a35xca.log'); @unlink('/tmp/a35xcb.log');
    $p1 = runBg("php /tmp/a35x-apply-wg.php $logA", 'ca');
    $p2 = runBg("php /tmp/a35x-apply-wg.php $logB", 'cb');
    $r1 = waitRcFile('ca'); $r2 = waitRcFile('cb');
    echo "apply-konkuren: pid=$p1/$p2 rc=$r1/$r2\n";
    echo "  A: " . trim((string)@file_get_contents('/tmp/a35xca.log')) . "\n";
    echo "  B: " . trim((string)@file_get_contents('/tmp/a35xcb.log')) . "\n";
    return [readBgJson('ca'), readBgJson('cb')];
}
function matchConcurrent($logA, $logB) {
    @unlink('/tmp/a35xma.rc'); @unlink('/tmp/a35xmb.rc');
    @unlink('/tmp/a35xma.log'); @unlink('/tmp/a35xmb.log');
    $p1 = runBg("php /tmp/a35x-match-wg.php $logA", 'ma');
    $p2 = runBg("php /tmp/a35x-match-wg.php $logB", 'mb');
    $r1 = waitRcFile('ma'); $r2 = waitRcFile('mb');
    echo "match-konkuren: pid=$p1/$p2 rc=$r1/$r2\n";
    echo "  A: " . trim((string)@file_get_contents('/tmp/a35xma.log')) . "\n";
    echo "  B: " . trim((string)@file_get_contents('/tmp/a35xmb.log')) . "\n";
    return [readBgJson('ma'), readBgJson('mb')];
}

$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P997=" . json_encode(pelState($db, 999999997)) . " (harus ISOLIR/0/0)\n";
    echo "outbox total=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") . " prov total=" . qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_provisioning") . "\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") . "\n";
    echo "klaim A35X=" . qn($db, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref LIKE 'shopee:10215716855%'") . " watch A35X=" . qn($db, "SELECT COUNT(*) n FROM paylist_evidence_watch WHERE digits LIKE '10215716855%'") . "\n";
    echo "fake=" . json_encode(fakeState($FAKE_DIR . '/mt-state.json')) . "\n";
    exit(0);
}
if ($mode === 'setup') {
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A35X-%'" );
    $db->query("DELETE FROM paylist_manual_releases WHERE evidence_key LIKE '%a35x%' OR bound_by LIKE '%a35x%'" );
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A35X%'" );
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A35X-%'");
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A35X%'");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A35X-%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A35X-%'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A35X-%'");
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A35X-%'");
    $db->query("DELETE FROM paylist_effect_outbox WHERE log_id BETWEEN 9000090 AND 9000099");
    $db->query("DELETE FROM paylist_receipt_claims WHERE receipt_ref LIKE 'shopee:10215716855%'");
    $db->query("DELETE FROM paylist_evidence_watch WHERE digits LIKE '10215716855%'");
    $db->query("DELETE FROM paylist_evidence_bindings WHERE evidence_key LIKE '%10215716855%'");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM router WHERE router LIKE 'A35X%'");
    $db->query("INSERT INTO router (router,host,user,password) VALUES ('A35X-FAKE','127.0.0.1','a35x','a35x')");
    foreach ($PELS as $p) mkPelanggan($db, $p);
    @mkdir($FAKE_DIR, 0777, true);
    $secrets = [];
    $i = 1;
    // .id HARUS unik per secret: fake mencocokkan /ppp/secret/set lewat
    // .id (bila duplikat, set mendarat ke secret pertama — verifikasi gagal).
    foreach ($PELS as $p) $secrets[(string)$p] = ['.id' => '*' . ($i++), 'profile' => 'A35X-Profile', 'comment' => 'A35X Test'];
    file_put_contents($FAKE_DIR . '/mt-state.json', json_encode(['secrets' => $secrets, 'profiles' => ['A35X-Profile', 'A35X-Profile2', 'A35X-OLD', 'ISOLIR']]));
    @unlink($FAKE_DIR . '/mt-lie'); @unlink($FAKE_DIR . '/mt-override'); @unlink($FAKE_DIR . '/mt-delay-print');
    file_put_contents($FAKE_DIR . '/mt-log.jsonl', '');
    echo "outbox=" . qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") . " (harap 0)\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") . " (harap 3)\n";
    echo "HASIL SETUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'x1a') {
    // (6.1) Apply konkuren lintas-invoice, SATU pelanggan, SATU resi ShopeePay.
    $D = '1021571685500101';
    $txt = "Pembayaran Rp101.001 telah diterima pada transaksi $D.";
    [$pA, $lA] = mkFixture($db, 999999980, 'X1A1', 100000, 301, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'status' => 'matched']);
    [$pB, $lB] = mkFixture($db, 999999980, 'X1A2', 100100, 200, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'status' => 'matched']);
    [$rA, $rB] = applyConcurrent($lA, $lB);
    $nApplied = (int)(!empty($rA['applied']) + !empty($rB['applied']));
    ck('x1a tepat satu apply berhasil', $nApplied === 1);
    $sA = q1($db, "SELECT status FROM payment WHERE id=$pA")['status'];
    $sB = q1($db, "SELECT status FROM payment WHERE id=$pB")['status'];
    ck('x1a tepat satu payment PAID', ($sA === 'PAID') xor ($sB === 'PAID'));
    ck('x1a tepat satu pemasukan', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A35X-X1A1','A35X-X1A2')") === 1);
    $cl = q1($db, "SELECT log_id FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D'");
    ck('x1a klaim resi tepat satu, milik pemenang', $cl && ((int)$cl['log_id'] === $lA || (int)$cl['log_id'] === $lB));
    $wLog = (int)$cl['log_id']; $lLog = $wLog === $lA ? $lB : $lA;
    $lRow = logRow($db, $lLog); $wRow = logRow($db, $wLog);
    ck('x1a log pemenang applied_at terisi', $wRow['applied_at'] !== null);
    ck('x1a log kalah applied_at NULL', $lRow['applied_at'] === null);
    echo "x1a catatan log kalah: " . (string)$lRow['apply_note'] . "\n";
    ck('x1a log kalah ditolak tanpa efek', stripos((string)$lRow['apply_note'], 'sudah diklaim') !== false || stripos((string)$lRow['apply_note'], 'sudah pernah diterapkan') !== false || stripos((string)$lRow['apply_note'], 'sudah diproses') !== false);
    ck('x1a payment kalah tetap UNPAID', q1($db, "SELECT status FROM payment WHERE id=" . ($lLog === $lA ? $pA : $pB))['status'] === 'UNPAID');
    cleanTest($db, ['X1A1', 'X1A2'], [999999980]);
    echo "HASIL X1A: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x1b') {
    // (6.1) Apply konkuren lintas-invoice, DUA pelanggan berbeda, SATU resi.
    $D = '1021571685500102';
    $txt = "Pembayaran Rp102.009 telah diterima pada transaksi $D.";
    [$pA, $lA] = mkFixture($db, 999999979, 'X1B1', 101000, 302, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'status' => 'matched']);
    [$pB, $lB] = mkFixture($db, 999999978, 'X1B2', 101100, 201, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'status' => 'matched']);
    [$rA, $rB] = applyConcurrent($lA, $lB);
    $nApplied = (int)(!empty($rA['applied']) + !empty($rB['applied']));
    ck('x1b tepat satu apply berhasil', $nApplied === 1);
    $sA = q1($db, "SELECT status FROM payment WHERE id=$pA")['status'];
    $sB = q1($db, "SELECT status FROM payment WHERE id=$pB")['status'];
    ck('x1b tepat satu payment PAID', ($sA === 'PAID') xor ($sB === 'PAID'));
    ck('x1b tepat satu pemasukan', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A35X-X1B1','A35X-X1B2')") === 1);
    $cl = q1($db, "SELECT log_id FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D'");
    ck('x1b klaim resi tepat satu', $cl && ((int)$cl['log_id'] === $lA || (int)$cl['log_id'] === $lB));
    $wLog = (int)$cl['log_id']; $lLog = $wLog === $lA ? $lB : $lA;
    $lRow = logRow($db, $lLog);
    ck('x1b log kalah applied_at NULL', $lRow['applied_at'] === null);
    echo "x1b catatan log kalah: " . (string)$lRow['apply_note'] . "\n";
    ck('x1b log kalah ditolak tanpa efek', stripos((string)$lRow['apply_note'], 'sudah diklaim') !== false || stripos((string)$lRow['apply_note'], 'sudah pernah diterapkan') !== false || stripos((string)$lRow['apply_note'], 'sudah diproses') !== false);
    cleanTest($db, ['X1B1', 'X1B2'], [999999979, 999999978]);
    echo "HASIL X1B: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x1c') {
    // (6.1) Primitif klaim atomik warganet.
    $D = '1021571685500103';
    $lA = mkLogOnly($db, 999999977, 'X1C1', 103017, 'com.shopeepay.merchant', 'ShopeePay Merchant', "Pembayaran Rp103.017 telah diterima pada transaksi $D.");
    $lB = mkLogOnly($db, 999999977, 'X1C2', 103017, 'com.shopeepay.merchant', 'ShopeePay Merchant', "Pembayaran Rp103.017 telah diterima pada transaksi $D.");
    $db->begin_transaction();
    [$ok1, $err1] = paylist_claim_receipt_ref($db, "shopee:$D", $lA);
    ck('x1c klaim pertama berhasil', $ok1 === true);
    [$ok2, $err2] = paylist_claim_receipt_ref($db, "shopee:$D", $lB);
    echo "x1c klaim kedua: ok=" . var_export($ok2, true) . " err=$err2\n";
    ck('x1c klaim kedua ditolak', $ok2 === false);
    ck('x1c pesan penolakan menyebut log pemilik', stripos((string)$err2, 'sudah diklaim log #' . $lA) !== false);
    [$ok3] = paylist_claim_receipt_ref($db, "shopee:$D", $lA);
    ck('x1c klaim ulang pemilik sama idempoten', $ok3 === true);
    $db->rollback();
    ck('x1c rollback melepaskan klaim (0 baris)', qn($db, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D'") === 0);
    cleanTest($db, ['X1C1', 'X1C2'], [999999977]);
    echo "HASIL X1C: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x1d') {
    // (6.1) TEMUAN PERBAIKAN — apply TANPA match.php dimuat pemanggil:
    // runner nomatch (hanya paylist_apply.php). SEBELUM perbaikan,
    // klaim-resi dilewati diam-diam (fail-open): dua apply konkuren
    // ber-resi sama SAMA-SAMA lunas, 0 klaim (terbukti di run wg pertama:
    // x1a/x1b 0/8 dan 0/6). SESUDAH perbaikan, apply memuat match.php
    // sendiri sehingga klaim tetap ditegakkan: tepat satu lunas.
    $D = '1021571685500104';
    $txt = "Pembayaran Rp101.001 telah diterima pada transaksi $D.";
    [$pA, $lA] = mkFixture($db, 999999980, 'X1D1', 100000, 301, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'status' => 'matched']);
    [$pB, $lB] = mkFixture($db, 999999979, 'X1D2', 100100, 200, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'status' => 'matched']);
    @unlink('/tmp/a35xda.rc'); @unlink('/tmp/a35xdb.rc');
    @unlink('/tmp/a35xda.log'); @unlink('/tmp/a35xdb.log');
    $p1 = runBg("php /tmp/a35x-apply-wg-nomatch.php $lA", 'da');
    $p2 = runBg("php /tmp/a35x-apply-wg-nomatch.php $lB", 'db');
    $r1 = waitRcFile('da'); $r2 = waitRcFile('db');
    echo "apply-konkuren-nomatch: pid=$p1/$p2 rc=$r1/$r2\n";
    echo "  A: " . trim((string)@file_get_contents('/tmp/a35xda.log')) . "\n";
    echo "  B: " . trim((string)@file_get_contents('/tmp/a35xdb.log')) . "\n";
    $rA = readBgJson('da'); $rB = readBgJson('db');
    $nApplied = (int)(!empty($rA['applied']) + !empty($rB['applied']));
    ck('x1d tepat satu apply berhasil (tanpa match.php di pemanggil)', $nApplied === 1);
    $sA = q1($db, "SELECT status FROM payment WHERE id=$pA")['status'];
    $sB = q1($db, "SELECT status FROM payment WHERE id=$pB")['status'];
    ck('x1d tepat satu payment PAID', ($sA === 'PAID') xor ($sB === 'PAID'));
    ck('x1d tepat satu pemasukan', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A35X-X1D1','A35X-X1D2')") === 1);
    $cl = q1($db, "SELECT log_id FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D'");
    ck('x1d klaim resi tepat satu (auto-load bekerja)', $cl && ((int)$cl['log_id'] === $lA || (int)$cl['log_id'] === $lB));
    cleanTest($db, ['X1D1', 'X1D2'], [999999980, 999999979]);
    echo "HASIL X1D: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x2') {
    // (6.1) Apply konkuren lintas-invoice, resi BERBEDA: keduanya lunas.
    $D1 = '1021571685500201'; $D2 = '1021571685500202';
    [$pA, $lA] = mkFixture($db, 999999976, 'X2A', 102000, 303, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => "Pembayaran Rp103.017 telah diterima pada transaksi $D1.", 'status' => 'matched']);
    [$pB, $lB] = mkFixture($db, 999999975, 'X2B', 103000, 304, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => "Pembayaran Rp104.025 telah diterima pada transaksi $D2.", 'status' => 'matched']);
    [$rA, $rB] = applyConcurrent($lA, $lB);
    ck('x2 kedua apply berhasil', !empty($rA['applied']) && !empty($rB['applied']));
    ck('x2 kedua payment PAID', q1($db, "SELECT status FROM payment WHERE id=$pA")['status'] === 'PAID' && q1($db, "SELECT status FROM payment WHERE id=$pB")['status'] === 'PAID');
    ck('x2 dua pemasukan', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A35X-X2A','A35X-X2B')") === 2);
    ck('x2 dua klaim berbeda', qn($db, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref IN ('shopee:$D1','shopee:$D2')") === 2);
    cleanTest($db, ['X2A', 'X2B'], [999999976, 999999975]);
    echo "HASIL X2: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x3a') {
    // (6.2) Namespace: digit sama di teks GoPay TIDAK melahirkan referensi.
    $D = '1021571685500301';
    [$pG, $lG] = mkFixture($db, 999999974, 'X3AG', 104000, 305, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => "Rp105.033 di Intermedia Network Solution. Ref transaksi $D.", 'status' => 'matched']);
    [$pS, $lS] = mkFixture($db, 999999973, 'X3AS', 105000, 306, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => "Pembayaran Rp106.041 telah diterima pada transaksi $D.", 'status' => 'matched']);
    ck('x3a GoPay: receipt_ref NULL (pkg-gated)', paylist_receipt_ref('com.gopay.merchant', 'GoPay Merchant', "Ref transaksi $D.") === null);
    ck('x3a ShopeePay: receipt_ref shopee:<digit>', paylist_receipt_ref('com.shopeepay.merchant', 'ShopeePay Merchant', "telah diterima pada transaksi $D.") === "shopee:$D");
    ck('x3a touch GoPay tetap NULL', paylist_touch_receipt_ref($db, $lG) === null);
    ck('x3a touch ShopeePay kanonis', paylist_touch_receipt_ref($db, $lS) === "shopee:$D");
    $rG = paylist_apply_payment($db, $lG);
    $rS = paylist_apply_payment($db, $lS);
    ck('x3a apply GoPay berhasil', !empty($rG['applied']));
    ck('x3a apply ShopeePay berhasil', !empty($rS['applied']));
    ck('x3a kedua payment PAID', q1($db, "SELECT status FROM payment WHERE id=$pG")['status'] === 'PAID' && q1($db, "SELECT status FROM payment WHERE id=$pS")['status'] === 'PAID');
    ck('x3a klaim shopee tepat satu (milik log ShopeePay)', qn($db, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:$D' AND log_id=$lS") === 1);
    ck('x3a log GoPay receipt_ref tetap NULL sesudah apply', logRow($db, $lG)['receipt_ref'] === null);
    cleanTest($db, ['X3AG', 'X3AS'], [999999974, 999999973]);
    echo "HASIL X3A: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x3b') {
    // (6.2) Kanonisasi kunci bukti warganet.
    $D = '1021571685500301';
    ck('x3b key shopeepay kanonis', paylist_evidence_key("transaksi $D", 'shopeepay') === "shopee:$D");
    $kG = paylist_evidence_key("transaksi $D", 'gopay');
    ck('x3b key gopay BUKAN kanonis shopee', $kG !== '' && strpos($kG, 'shopee:') !== 0);
    ck('x3b key tanpa provider BUKAN kanonis shopee', strpos(paylist_evidence_key("transaksi $D", ''), 'shopee:') !== 0);
    ck('x3b dua deretan digit = ambigu kosong', paylist_evidence_key("transaksi $D dan transaksi 1021571685500302", 'shopeepay') === '');
    ck('x3b ambiguous terdeteksi', paylist_evidence_ambiguous("transaksi $D dan transaksi 1021571685500302") === true);
    ck('x3b satu deretan tidak ambigu', paylist_evidence_ambiguous("transaksi $D") === false);
    echo "HASIL X3B: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x3c') {
    // (6.2) Watch lintas-provider warganet.
    $D = '1021571685500302';
    [$pM, $lM] = mkFixture($db, 999999972, 'X3CM', 106000, 307, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => 'Rp107.049 di Intermedia Network Solution.', 'status' => 'logged']);
    [$wOk, $wOwner] = paylist_evidence_watch_add($db, $D, 'gopay', $lM, $pM);
    ck('x3c watch gopay tertanam', $wOk === true);
    [$pS, $lS] = mkFixture($db, 999999971, 'X3CS', 107000, 308, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => "Pembayaran Rp108.057 telah diterima pada transaksi $D.", 'status' => 'logged']);
    $m = paylist_match_notification($db, $lS);
    echo "x3c match ShopeePay: " . json_encode($m) . "\n";
    ck('x3c struk ShopeePay ditahan sebagai dugaan (watch)', ($m['status'] ?? '') === 'logged' && !empty($m['suspected']) && ($m['via'] ?? '') === 'watch');
    $row = logRow($db, $lS);
    ck('x3c log tetap logged + belum diterapkan', $row['match_status'] === 'logged' && $row['applied_at'] === null);
    ck('x3c log BUKAN spent (spent_of NULL)', $row['spent_of_log_id'] === null);
    ck('x3c catatan menyebut provider gopay + log manual', stripos((string)$row['apply_note'], 'gopay') !== false && stripos((string)$row['apply_note'], 'log #' . $lM) !== false);
    ck('x3c payment ShopeePay tetap UNPAID', q1($db, "SELECT status FROM payment WHERE id=$pS")['status'] === 'UNPAID');
    $rS = paylist_apply_payment($db, $lS);
    ck('x3c apply atas log tertahan ditolak', empty($rS['applied']));
    cleanTest($db, ['X3CM', 'X3CS'], [999999972, 999999971]);
    echo "HASIL X3C: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x3d') {
    // (6.2) Jangkar serialisasi matcher warganet (konkuren).
    $D = '1021571685500303';
    [$pP, $lP] = mkFixture($db, 999999970, 'X3DP', 108000, 309, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => "Pembayaran Rp109.065 telah diterima pada transaksi $D.", 'status' => 'logged']);
    $lB = mkLogOnly($db, 999999970, 'X3DB', 109065, 'com.shopeepay.merchant', 'ShopeePay Merchant', "Pembayaran Rp109.065 telah diterima pada transaksi $D.");
    [$mA, $mB] = matchConcurrent($lP, $lB);
    $nMatched = (int)(($mA['status'] ?? '') === 'matched') + (int)(($mB['status'] ?? '') === 'matched');
    ck('x3d tepat satu log matched', $nMatched === 1);
    $loser = ($mA['status'] ?? '') === 'matched' ? $mB : $mA;
    $loserLog = ($mA['status'] ?? '') === 'matched' ? $lB : $lP;
    ck('x3d log kalah tertahan sebagai dugaan', ($loser['status'] ?? '') === 'logged' && !empty($loser['suspected']) && in_array($loser['via'] ?? '', ['watch', 'watch-race'], true));
    $lRow = logRow($db, $loserLog);
    ck('x3d log kalah tetap logged + belum diterapkan', $lRow['match_status'] === 'logged' && $lRow['applied_at'] === null);
    $wRow = q1($db, "SELECT * FROM paylist_evidence_watch WHERE digits='$D'");
    ck('x3d jangkar watch tepat satu (provider auto)', $wRow && $wRow['provider'] === 'auto');
    cleanTest($db, ['X3DP', 'X3DB'], [999999970]);
    echo "HASIL X3D: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

if ($mode === 'x4a') {
    // (6.3) Repost >72 jam, resi BEREFERENSI (ShopeePay): dedupe eksak permanen.
    $D = '1021571685500401';
    $txt = "Pembayaran Rp109.065 telah diterima pada transaksi $D.";
    [$pW, $lW] = mkFixture($db, 999999969, 'X4A1', 108000, 309, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => $txt, 'notif_time' => '2026-12-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW = paylist_apply_payment($db, $lW);
    ck('x4a apply pemenang berhasil', !empty($rW['applied']));
    $lR = mkLogOnly($db, 999999969, 'X4A2', 109065, 'com.shopeepay.merchant', 'ShopeePay Merchant', $txt);
    $db->query("UPDATE paylist_log SET notif_time='2026-12-07 10:00:00' WHERE id=$lR");
    $m = paylist_match_notification($db, $lR);
    echo "x4a match repost: " . json_encode($m) . "\n";
    ck('x4a repost ditahan spent via receipt_ref', ($m['status'] ?? '') === 'logged' && !empty($m['spent']) && ($m['via'] ?? '') === 'receipt_ref' && (int)($m['spent_of'] ?? 0) === $lW);
    $row = logRow($db, $lR);
    ck('x4a repost spent_of = log pemenang', (int)$row['spent_of_log_id'] === $lW);
    ck('x4a repost matched_* dilepas + belum diterapkan', $row['matched_id_payment'] === null && $row['applied_at'] === null);
    // Apply hanya dipanggil bila matcher menahan (logged); bila matcher
    // menyimpang dan me-match, JANGAN apply — cegah pelunasan payment liar.
    if (($m['status'] ?? '') === 'logged') {
        $rR = paylist_apply_payment($db, $lR);
        ck('x4a apply repost ditolak', empty($rR['applied']));
    } else {
        ck('x4a apply repost ditolak (dilewati: matcher tidak menahan)', false);
    }
    ck('x4a re-match repost tetap ditolak (spent)', ($m2 = paylist_match_notification($db, $lR)) && !empty($m2['spent']) && (int)($m2['spent_of'] ?? 0) === $lW);
    ck('x4a pemasukan pemenang tetap 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A35X-X4A1'") === 1);
    cleanTest($db, ['X4A1', 'X4A2'], [999999969]);
    echo "HASIL X4A: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x4b') {
    // (6.3) Repost >72 jam, TANPA referensi (GoPay), invoice sama sudah PAID,
    // tanpa invoice baru bernominal sama: TIDAK ada settlement.
    // SESUDAH perbaikan x4c (keputusan owner 11 Des 2026 19:58 WIB) repost
    // ini dikenali sebagai repost (notif_time sama persis dengan pemenang)
    // dan ditahan penjaga x4c sebagai dugaan — bukan lagi lolos ke cabang
    // 0-kandidat + catatan loser. Harapan: status logged + suspected via
    // x4c-notiftime, 0 kandidat, BUKAN spent, catatan menyebut pemenang.
    [$pW, $lW] = mkFixture($db, 999999968, 'X4B1', 109000, 310, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => 'Rp110.073 di Intermedia Network Solution.', 'notif_time' => '2026-12-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW = paylist_apply_payment($db, $lW);
    ck('x4b apply pemenang berhasil', !empty($rW['applied']));
    $lR = mkLogOnly($db, 999999968, 'X4B2', 110073, 'com.gopay.merchant', 'GoPay Merchant', 'Rp110.073 di Intermedia Network Solution.');
    $db->query("UPDATE paylist_log SET notif_time='2026-12-07 10:00:00' WHERE id=$lR");
    $m = paylist_match_notification($db, $lR);
    echo "x4b match repost: " . json_encode($m) . "\n";
    ck('x4b repost 0 kandidat (invoice sudah PAID)', ($m['status'] ?? '') === 'logged' && (int)($m['candidates'] ?? -1) === 0);
    ck('x4b repost ditahan dugaan x4c (notif_time sama)', ($m['status'] ?? '') === 'logged' && !empty($m['suspected']) && ($m['via'] ?? '') === 'x4c-notiftime');
    $row = logRow($db, $lR);
    ck('x4b repost tetap logged + belum diterapkan', $row['match_status'] === 'logged' && $row['applied_at'] === null);
    ck('x4b repost BUKAN spent (di luar jendela 72 jam)', $row['spent_of_log_id'] === null);
    ck('x4b catatan menyebut log pemenang', stripos((string)$row['apply_note'], 'log #' . $lW) !== false);
    if (($m['status'] ?? '') === 'logged') {
        $rR = paylist_apply_payment($db, $lR);
        ck('x4b apply repost ditolak', empty($rR['applied']));
    } else {
        ck('x4b apply repost ditolak (dilewati: matcher tidak menahan)', false);
    }
    ck('x4b pemasukan pemenang tetap 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A35X-X4B1'") === 1);
    cleanTest($db, ['X4B1', 'X4B2'], [999999968]);
    echo "HASIL X4B: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x4c') {
    // (6.3) PERBAIKAN x4c (keputusan owner 11 Des 2026 19:58 WIB):
    // repost GoPay >72 jam, TANPA referensi, ADA invoice BARU bernominal
    // sama — SEBELUM perbaikan melunasi invoice baru (satu pembayaran,
    // dua settlement; TEMUAN Audit35, terkonfirmasi 3x warganet).
    // SESUDAH perbaikan, matcher MENAHAN sebagai dugaan (logged +
    // suspected via x4c-notiftime, tanpa apply/pemasukan/masa/poin);
    // re-match menahan kembali; force-match ditolak. 3 varian
    // independen: (V1) pelanggan lain, (V2) pelanggan sama invoice
    // baru, (V3) dua repost atas sidik yang sama.
    // ---- V1: pelanggan lain (cermin temuan awal) ----
    [$pW, $lW] = mkFixture($db, 999999967, 'X4C1W', 110000, 311, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => 'Rp111.081 di Intermedia Network Solution.', 'notif_time' => '2026-12-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW = paylist_apply_payment($db, $lW);
    ck('x4c-V1 apply pemenang berhasil', !empty($rW['applied']));
    [$pN, $lN, $aN] = mkFixture($db, 999999966, 'X4C1N', 109900, 411, null);
    ck('x4c-V1 invoice baru nominal sama + UNPAID', $aN === 111081 && q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'UNPAID');
    $lR = mkLogOnly($db, 999999967, 'X4C1R', 111081, 'com.gopay.merchant', 'GoPay Merchant', 'Rp111.081 di Intermedia Network Solution.');
    $db->query("UPDATE paylist_log SET notif_time='2026-12-07 10:00:00' WHERE id=$lR");
    $m = paylist_match_notification($db, $lR);
    echo "x4c-V1 match repost: " . json_encode($m) . "\n";
    ck('x4c-V1 repost ditahan dugaan x4c-notiftime', ($m['status'] ?? '') === 'logged' && !empty($m['suspected']) && ($m['via'] ?? '') === 'x4c-notiftime' && (int)($m['candidates'] ?? -1) === 0);
    $row = logRow($db, $lR);
    ck('x4c-V1 log tetap logged + belum diterapkan + bukan spent', $row['match_status'] === 'logged' && $row['applied_at'] === null && $row['spent_of_log_id'] === null && $row['matched_id_payment'] === null);
    ck('x4c-V1 catatan menyebut log pemenang + notif_time', stripos((string)$row['apply_note'], 'log #' . $lW) !== false && stripos((string)$row['apply_note'], 'notif_time') !== false);
    $rR = paylist_apply_payment($db, $lR);
    ck('x4c-V1 apply repost ditolak', empty($rR['applied']));
    $rm = paylist_rematch_log($db, $lR, 'A35X4C-TEST');
    echo "x4c-V1 rematch repost: " . json_encode($rm) . "\n";
    ck('x4c-V1 re-match menahan kembali (logged, tanpa apply)', ($rm['after'] ?? '') === 'logged' && empty($rm['applied']));
    $fm = paylist_force_match($db, $lR, 'A35X4C-TEST', '123456789012', $pN, 'gopay');
    echo "x4c-V1 force-match repost: " . json_encode($fm) . "\n";
    ck('x4c-V1 force-match ditolak (tanpa jalan pintas)', empty($fm['applied']) && ($fm['ok'] ?? true) === false && stripos((string)($fm['note'] ?? ''), 'force-match ditolak') !== false);
    ck('x4c-V1 invoice baru tetap UNPAID', q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'UNPAID');
    ck('x4c-V1 pemasukan tetap 1 (pemenang saja)', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A35X-X4C1W','A35X-X4C1N')") === 1);
    $stW = pelState($db, 999999967);
    ck('x4c-V1 masa/poin pemenang tidak berubah (30/10)', (int)$stW['masa_aktif'] === 30 && (int)$stW['poin'] === 10);
    cleanTest($db, ['X4C1W', 'X4C1N', 'X4C1R'], [999999967, 999999966]);
    // ---- V2: pelanggan sama, invoice baru (kode terlepas lalu terpakai lagi) ----
    [$pW2, $lW2] = mkFixture($db, 999999968, 'X4C2W', 111000, 312, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => 'Rp112.089 di Intermedia Network Solution.', 'notif_time' => '2026-12-06 08:30:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW2 = paylist_apply_payment($db, $lW2);
    ck('x4c-V2 apply pemenang berhasil', !empty($rW2['applied']));
    [$pN2, $lN2, $aN2] = mkFixture($db, 999999968, 'X4C2N', 111000, 312, null);
    ck('x4c-V2 invoice baru pelanggan sama, nominal sama + UNPAID', $aN2 === 112089 && q1($db, "SELECT status FROM payment WHERE id=$pN2")['status'] === 'UNPAID');
    $lR2 = mkLogOnly($db, 999999968, 'X4C2R', 112089, 'com.gopay.merchant', 'GoPay Merchant', 'Rp112.089 di Intermedia Network Solution.');
    $db->query("UPDATE paylist_log SET notif_time='2026-12-06 08:30:00' WHERE id=$lR2");
    $m2 = paylist_match_notification($db, $lR2);
    echo "x4c-V2 match repost: " . json_encode($m2) . "\n";
    ck('x4c-V2 repost ditahan dugaan x4c-notiftime', ($m2['status'] ?? '') === 'logged' && !empty($m2['suspected']) && ($m2['via'] ?? '') === 'x4c-notiftime');
    $row2 = logRow($db, $lR2);
    ck('x4c-V2 catatan menyebut log pemenang', stripos((string)$row2['apply_note'], 'log #' . $lW2) !== false);
    $rR2 = paylist_apply_payment($db, $lR2);
    ck('x4c-V2 apply repost ditolak', empty($rR2['applied']));
    $rm2 = paylist_rematch_log($db, $lR2, 'A35X4C-TEST');
    ck('x4c-V2 re-match menahan kembali (logged, tanpa apply)', ($rm2['after'] ?? '') === 'logged' && empty($rm2['applied']));
    $fm2 = paylist_force_match($db, $lR2, 'A35X4C-TEST', '123456789012', $pN2, 'gopay');
    ck('x4c-V2 force-match ditolak (tanpa jalan pintas)', empty($fm2['applied']) && ($fm2['ok'] ?? true) === false && stripos((string)($fm2['note'] ?? ''), 'force-match ditolak') !== false);
    ck('x4c-V2 invoice baru tetap UNPAID + pemasukan tetap 1', q1($db, "SELECT status FROM payment WHERE id=$pN2")['status'] === 'UNPAID' && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A35X-X4C2W','A35X-X4C2N')") === 1);
    cleanTest($db, ['X4C2W', 'X4C2N', 'X4C2R'], [999999968]);
    // ---- V3: dua repost atas sidik yang sama (struk tanpa referensi lain) ----
    [$pW3, $lW3] = mkFixture($db, 999999969, 'X4C3W', 112000, 313, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => 'Rp113.097 di Intermedia Network Solution.', 'notif_time' => '2026-12-05 14:15:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW3 = paylist_apply_payment($db, $lW3);
    ck('x4c-V3 apply pemenang berhasil', !empty($rW3['applied']));
    [$pN3, $lN3, $aN3] = mkFixture($db, 999999970, 'X4C3N', 111900, 413, null);
    ck('x4c-V3 invoice baru nominal sama + UNPAID', $aN3 === 113097 && q1($db, "SELECT status FROM payment WHERE id=$pN3")['status'] === 'UNPAID');
    $lR3a = mkLogOnly($db, 999999969, 'X4C3R1', 113097, 'com.gopay.merchant', 'GoPay Merchant', 'Rp113.097 di Intermedia Network Solution.');
    $db->query("UPDATE paylist_log SET notif_time='2026-12-05 14:15:00' WHERE id=$lR3a");
    $m3a = paylist_match_notification($db, $lR3a);
    echo "x4c-V3 match repost-1: " . json_encode($m3a) . "\n";
    ck('x4c-V3 repost-1 ditahan dugaan x4c-notiftime', ($m3a['status'] ?? '') === 'logged' && !empty($m3a['suspected']) && ($m3a['via'] ?? '') === 'x4c-notiftime');
    $lR3b = mkLogOnly($db, 999999969, 'X4C3R2', 113097, 'com.gopay.merchant', 'GoPay Merchant', 'Rp113.097 di Intermedia Network Solution.');
    $db->query("UPDATE paylist_log SET notif_time='2026-12-05 14:15:00' WHERE id=$lR3b");
    $m3b = paylist_match_notification($db, $lR3b);
    echo "x4c-V3 match repost-2: " . json_encode($m3b) . "\n";
    ck('x4c-V3 repost-2 (sidik sama) juga ditahan x4c-notiftime', ($m3b['status'] ?? '') === 'logged' && !empty($m3b['suspected']) && ($m3b['via'] ?? '') === 'x4c-notiftime');
    $row3b = logRow($db, $lR3b);
    ck('x4c-V3 catatan repost-2 menyebut log pemenang ASLI', stripos((string)$row3b['apply_note'], 'log #' . $lW3) !== false);
    $rR3b = paylist_apply_payment($db, $lR3b);
    ck('x4c-V3 apply repost-2 ditolak', empty($rR3b['applied']));
    $rm3b = paylist_rematch_log($db, $lR3b, 'A35X4C-TEST');
    ck('x4c-V3 re-match repost-2 menahan kembali', ($rm3b['after'] ?? '') === 'logged' && empty($rm3b['applied']));
    $fm3b = paylist_force_match($db, $lR3b, 'A35X4C-TEST', '123456789012', $pN3, 'gopay');
    ck('x4c-V3 force-match repost-2 ditolak', empty($fm3b['applied']) && ($fm3b['ok'] ?? true) === false && stripos((string)($fm3b['note'] ?? ''), 'force-match ditolak') !== false);
    ck('x4c-V3 invoice baru tetap UNPAID + pemasukan tetap 1', q1($db, "SELECT status FROM payment WHERE id=$pN3")['status'] === 'UNPAID' && qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A35X-X4C3W','A35X-X4C3N')") === 1);
    cleanTest($db, ['X4C3W', 'X4C3N', 'X4C3R1', 'X4C3R2'], [999999969, 999999970]);
    echo "HASIL X4C: $pass PASS, $fail FAIL, TEMUAN=0\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x4d') {
    // (6.3) Kontrol negatif x4c — PERUBAHAN PERILAKU D20 (disengaja):
    // pembayaran bulanan SAH bernominal sama (sidik sama, notif_time
    // BERBEDA) kini DITAHAN klaim durable untuk tinjauan operator,
    // bukan lunas otomatis; dipulihkan lewat pelunasan manual finance.
    [$pW, $lW] = mkFixture($db, 999999971, 'X4D1W', 113000, 314, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => 'Rp114.105 di Intermedia Network Solution.', 'notif_time' => '2026-12-07 10:00:00', 'recv' => '(NOW() - INTERVAL 100 HOUR)', 'status' => 'matched']);
    $rW = paylist_apply_payment($db, $lW);
    ck('x4d apply pemenang berhasil', !empty($rW['applied']));
    [$pN, $lN] = mkFixture($db, 999999972, 'X4D1N', 112900, 414, ['pkg' => 'com.gopay.merchant', 'title' => 'GoPay Merchant', 'text' => 'Rp114.105 di Intermedia Network Solution.', 'notif_time' => '2026-12-11 09:00:00', 'status' => 'logged']);
    $m = paylist_match_notification($db, $lN);
    echo "x4d match pembayaran sah: " . json_encode($m) . "\n";
    ck('x4d (D20) pembayaran sah DITAHAN d20-durable, bukan matched', ($m['status'] ?? '') === 'logged' && !empty($m['suspected']) && ($m['via'] ?? '') === 'd20-durable' && (int)($m['suspected_of'] ?? 0) === $lW);
    $rN = paylist_apply_payment($db, $lN);
    ck('x4d (D20) pembayaran sah BELUM lunas sebelum pelepasan', empty($rN['applied']) && q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'UNPAID');
    $fm = paylist_force_match($db, $lN, 'A35X4C-TEST', 'transaksi 1021571685500998', $pN, 'gopay');
    echo "x4d force-match berbukti: " . json_encode($fm) . "\n";
    ck('x4d (D20) force-match DITOLAK (baris D20, warganet)', empty($fm['ok']) && empty($fm['applied']) && stripos((string)($fm['note'] ?? ''), 'force-match ditolak') !== false);
    // Pemulihan: pelunasan manual di finance (simulasi operator).
    $db->query("UPDATE payment SET status='PAID' WHERE id=" . (int)$pN);
    $db->query("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES ('A35X-X4D1N', 999999972, 'A35X Test', 'A35X-Profile', 112900, NOW(), 'qris')");
    $db->query("UPDATE pelanggan SET status_pembayaran='PAID', masa_aktif=masa_aktif+30, poin=poin+10 WHERE id_pelanggan=999999972");
    ck('x4d (D20) pelepasan manual finance: payment baru PAID', q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'PAID');
    ck('x4d kedua payment PAID', q1($db, "SELECT status FROM payment WHERE id=$pW")['status'] === 'PAID' && q1($db, "SELECT status FROM payment WHERE id=$pN")['status'] === 'PAID');
    ck('x4d dua pemasukan (satu per pembayaran)', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A35X-X4D1W','A35X-X4D1N')") === 2);
    ck('x4d baris tetap menunjukkan identitas pemenang (D20)', stripos((string)logRow($db, $lN)['apply_note'], 'log #' . $lW) !== false && stripos((string)logRow($db, $lN)['apply_note'], 'diduga pembayaran ganda (D20)') !== false);
    $stN = pelState($db, 999999972);
    ck('x4d pelanggan baru PAID masa 30 poin 10', $stN['status_pembayaran'] === 'PAID' && (int)$stN['masa_aktif'] === 30 && (int)$stN['poin'] === 10);
    cleanTest($db, ['X4D1W', 'X4D1N'], [999999971, 999999972]);
    echo "HASIL X4D: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'x5-prep') {
    // (6.4) Regresi final cross-channel warganet sesudah P1: satu apply
    // normal -> outbox tepat 1 mikrotik + 1 wa + 0 email (apply wg tidak
    // mengantre email); flush MT via fake (sent + prov active + tepat
    // 1 set + live == desired); flush WA (percobaan saja, attempts
    // tercatat, tanpa kiriman sungguhan); anggaran email via 2 baris
    // sintetis (budget 1: tepat 1 dicoba, 1 utuh); spot-check P1:
    // legacy MT tanpa prov -> SENT terverifikasi read-back (desain wg),
    // prov hilang -> TERMINAL-PROV-MISSING.
    $D = '1021571685500501';
    $tsMark = microtime(true);
    // Aturan P1 A35 (wg): expected_prior_profile adalah SNAPSHOT saat
    // prov_create (di apply) dari layanan pelanggan tercatat. Jadi
    // layanan pelanggan HARUS diubah ke A35X-OLD SEBELUM apply (bukan
    // sesudah) — live gen1 harus sama dengan prior otoritatif agar
    // executor men-set, bukan menandai override. Desired tetap
    // A35X-Profile (dari payment). Pelanggan 999999964 (legacy) juga,
    // agar kondisi legacy sama dengan A35 t1 (live == layanan tercatat).
    $db->query("UPDATE pelanggan SET layanan='A35X-OLD' WHERE id_pelanggan IN (999999965,999999964)");
    [$pF, $lF] = mkFixture($db, 999999965, 'X5A', 711000, 312, ['pkg' => 'com.shopeepay.merchant', 'title' => 'ShopeePay Merchant', 'text' => "Pembayaran Rp716.289 telah diterima pada transaksi $D.", 'status' => 'matched']);
    $rF = paylist_apply_payment($db, $lF);
    ck('x5 apply berhasil', !empty($rF['applied']));
    $mt = outboxRow($db, $lF, 'mikrotik'); $wa = outboxRow($db, $lF, 'wa'); $em = outboxRow($db, $lF, 'email');
    ck('x5 outbox mikrotik pending tepat 1', $mt && $mt['status'] === 'pending');
    ck('x5 outbox wa pending tepat 1', $wa && $wa['status'] === 'pending');
    ck('x5 TIDAK ada baris email (apply wg tidak mengantre email)', $em === null);
    ck('x5 outbox total untuk log ini = 2', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=$lF") === 2);
    // Live di fake sengaja dibuat BEDA dari desired (A35X-OLD) agar
    // executor benar-benar men-set (bila live sudah = desired, executor
    // mengonvergensi dengan 0 set — itu sah, tapi bukan bukti set).
    fakeSetSecret($FAKE_DIR, 999999965, 'A35X-OLD');
    a46Save('x5', ['lF' => $lF, 'tsMark' => $tsMark]);
    echo "HASIL X5-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 'x5-mid1') {
    $s46 = a46Load('x5'); $lF = (int)$s46['lF']; $tsMark = (float)$s46['tsMark'];
    $st = a46Stats($argv);
    echo "x5 flush-mt=" . json_encode($st) . "\n";
    $mt = outboxRow($db, $lF, 'mikrotik');
    ck('x5 MT sent', $mt['status'] === 'sent');
    $prov = provRows($db, 999999965);
    ck('x5 prov gen1 active live=A35X-Profile', count($prov) === 1 && $prov[0]['status'] === 'active' && (string)$prov[0]['live_profile'] === 'A35X-Profile');
    $fs = fakeState($FAKE_DIR . '/mt-state.json');
    ck('x5 live fake = A35X-Profile', ($fs['secrets']['999999965']['profile'] ?? '') === 'A35X-Profile');
    ck('x5 tepat 1 set A35X-Profile', fakeLogSets($db, $FAKE_DIR . '/mt-log.jsonl', $tsMark, 'A35X-Profile') === 1);
    a46Save('x5', ['lF' => $lF, 'tsMark' => $tsMark]);
    echo "HASIL X5-MID1: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 'x5-mid2') {
    $s46 = a46Load('x5'); $lF = (int)$s46['lF']; $tsMark = (float)$s46['tsMark'];
    $st2 = a46Stats($argv);
    echo "x5 flush-wa=" . json_encode($st2) . "\n";
    $wa = outboxRow($db, $lF, 'wa');
    ck('x5 WA dicoba tepat 1x (tanpa kiriman sungguhan)', (int)$wa['attempts'] === 1);
    echo "x5 status WA=" . $wa['status'] . " (staging: pending = gateway gagal, diharapkan)\n";
    ck('x5 WA tetap pending di staging', $wa['status'] === 'pending');
    // Anggaran email (sintetis, pola A34 7.6): 2 baris, budget 1.
    paylist_effect_enqueue($db, 9000092, 'email', ['id_pelanggan' => 999999965, 'nama_pelanggan' => 'A35X Test', 'layanan' => 'A35X-Profile', 'idtrx' => 'A35X-EMAIL-9000092', 'tagihan' => 100000, 'note' => 'A35X email budget']);
    paylist_effect_enqueue($db, 9000093, 'email', ['id_pelanggan' => 999999965, 'nama_pelanggan' => 'A35X Test', 'layanan' => 'A35X-Profile', 'idtrx' => 'A35X-EMAIL-9000093', 'tagihan' => 100000, 'note' => 'A35X email budget']);
    a46Save('x5', ['lF' => $lF, 'tsMark' => $tsMark]);
    echo "HASIL X5-MID2: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 'x5-mid3') {
    $s46 = a46Load('x5'); $lF = (int)$s46['lF']; $tsMark = (float)$s46['tsMark'];
    $st3 = a46Stats($argv);
    echo "x5 flush-email=" . json_encode($st3) . "\n";
    $emAtt = qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE kind='email' AND attempts>=1 AND log_id IN (9000092,9000093)");
    $emUnt = qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE kind='email' AND attempts=0 AND status='pending' AND log_id IN (9000092,9000093)");
    ck('x5 anggaran email: tepat 1 dicoba, 1 utuh', $emAtt === 1 && $emUnt === 1);
    ck('x5 by_kind email=1', (int)($st3['by_kind']['email'] ?? -1) === 1);
    // Spot-check P1 wg: legacy (tanpa prov) SENT terverifikasi; prov hilang TERMINAL.
    fakeSetSecret($FAKE_DIR, 999999964, 'A35X-OLD');
    paylist_effect_enqueue($db, 9000094, 'mikrotik', ['id_pelanggan' => 999999964, 'nama_pelanggan' => 'A35X Test', 'layanan' => 'A35X-Profile', 'router' => 'A35X-FAKE']);
    paylist_effect_enqueue($db, 9000095, 'mikrotik', ['id_pelanggan' => 999999965, 'nama_pelanggan' => 'A35X Test', 'layanan' => 'A35X-Profile', 'router' => 'A35X-FAKE', 'provisioning_id' => 999999999]);
    $tsL = microtime(true);
    a46Save('x5', ['lF' => $lF, 'tsMark' => $tsMark, 'tsL' => $tsL]);
    echo "HASIL X5-MID3: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 'x5-poll') {
    $rl = outboxRow($db, 9000094, 'mikrotik'); $rp = outboxRow($db, 9000095, 'mikrotik');
    echo "X5-STATUS=" . ($rl['status'] ?? '?') . "," . ($rp['status'] ?? '?') . "\n"; exit(0);
}
if ($mode === 'x5-check') {
    $s46 = a46Load('x5'); $lF = (int)$s46['lF']; $tsMark = (float)$s46['tsMark']; $tsL = (float)$s46['tsL'];
    $stL = a46Stats($argv);
    echo "x5 flush-p1=" . json_encode($stL) . "\n";
    $rl = outboxRow($db, 9000094, 'mikrotik');
    ck('x5 P1 legacy sent terverifikasi read-back (desain wg)', $rl && $rl['status'] === 'sent');
    ck('x5 P1 legacy: TIDAK ada prov tercipta', count(provRows($db, 999999964)) === 0);
    ck('x5 P1 legacy: tepat 1 set A35X-Profile', fakeLogSets($db, $FAKE_DIR . '/mt-log.jsonl', $tsL, 'A35X-Profile') === 1);
    $rp = outboxRow($db, 9000095, 'mikrotik');
    ck('x5 P1 prov hilang cancelled TERMINAL-PROV-MISSING', $rp && $rp['status'] === 'cancelled' && strpos((string)$rp['last_error'], 'TERMINAL-PROV-MISSING') === 0);
    $db->query("DELETE FROM paylist_effect_failed_log WHERE log_id IN (9000092,9000093,9000094,9000095)");
    $db->query("DELETE FROM paylist_effect_outbox WHERE log_id IN (9000092,9000093,9000094,9000095)");
    cleanTest($db, ['X5A'], [999999965, 999999964]);
    fakeSetSecret($FAKE_DIR, 999999964, 'A35X-Profile');
    echo "HASIL X5: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 'cleanup') {
    $ids = [];
    $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A35X-%'");
    while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    foreach (range(9000090, 9000099) as $x) $ids[] = $x;
    $idList = implode(',', $ids);
    $db->query("DELETE FROM paylist_effect_failed_log WHERE log_id IN ($idList)");
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A35X-%'");
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A35X%'");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A35X-%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A35X-%'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A35X-%'");
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A35X%'");
    $db->query("DELETE FROM paylist_effect_outbox WHERE log_id BETWEEN 9000090 AND 9000099");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM paylist_receipt_claims WHERE receipt_ref LIKE 'shopee:10215716855%' OR log_id IN ($idList)");
    $db->query("DELETE FROM paylist_evidence_watch WHERE digits LIKE '10215716855%' OR log_id IN ($idList)");
    $db->query("DELETE FROM paylist_evidence_bindings WHERE evidence_key LIKE '%10215716855%' OR log_id IN ($idList)");
    $db->query("DELETE FROM report WHERE message LIKE '%A35X%'");
    $db->query("DELETE FROM router WHERE router LIKE 'A35X%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . implode(',', $PELS) . ")");
    $db->query("DELETE FROM paylist_mikrotik_requeue_audit WHERE prov_id NOT IN (SELECT id FROM paylist_mikrotik_provisioning)");
    $db->query("DELETE FROM paylist_effect_failed_log WHERE outbox_id NOT IN (SELECT id FROM paylist_effect_outbox) AND log_id IN ($idList)");
    ck('outbox kembali baseline 0', qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox") === 0);
    ck('prov kembali baseline 0', qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_provisioning") === 0);
    ck('payment A35X 0', qn($db, "SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A35X-%'") === 0);
    ck('log A35X 0', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A35X-%'") === 0);
    ck('pemasukan A35X 0', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A35X-%'") === 0);
    ck('klaim A35X 0', qn($db, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref LIKE 'shopee:10215716855%'") === 0);
    ck('watch A35X 0', qn($db, "SELECT COUNT(*) n FROM paylist_evidence_watch WHERE digits LIKE '10215716855%'") === 0);
    ck('audit requeue yatim 0', qn($db, "SELECT COUNT(*) n FROM paylist_mikrotik_requeue_audit WHERE prov_id NOT IN (SELECT id FROM paylist_mikrotik_provisioning)") === 0);
    ck('P997 utuh ISOLIR/0/0', pelState($db, 999999997)['status_pembayaran'] === 'ISOLIR' && (int)pelState($db, 999999997)['masa_aktif'] === 0);
    ck('log918/919/920 tetap logged', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    echo "HASIL CLEANUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
echo "mode tidak dikenal: $mode\n";
exit(2);
