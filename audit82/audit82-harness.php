<?php
// Audit82 Bagian B — harness HTTP POST/SAPI asli TERISOLASI (staging/sintetis).
// Menjawab review 7806657902 §B: oracle first-delivery non-pembayaran
// (tanpa frasa "pencairan dana") + tepat SATU kandidat eligible.
//
// Jalankan DI DALAM container warganet-staging (laptopgrt2):
//   php audit82-harness.php before [srcHtml=/var/www/html]
//   php audit82-harness.php after  [srcHtml=/path/ke/tree/fix]
// mode=before: PASS = oracle TERBUKTI (non-pembayaran matched+apply).
// mode=after : PASS = karantina durable, nol finansial, release tepat sekali.
// Isolasi: 2 tree salinan (wg+v2) di /tmp/a82-iso, 2 DB sintetis
// a82_wg_iso/a82_v2_iso (skema klon staging, tanpa data), php -S SAPI
// 127.0.0.1:18182/18183. DB staging hanya dibaca skemanya; produksi
// tidak disentuh; tidak ada POST pembayaran nyata. Cleanup: server
// dimatikan, DB iso di-DROP, tree iso dihapus (diverifikasi).
error_reporting(E_ALL & ~E_DEPRECATED);
$mode = $argv[1] ?? '';
$src  = $argv[2] ?? '/var/www/html';
if (!in_array($mode, ['before', 'after'], true)) { fwrite(STDERR, "pakai: php audit82-harness.php before|after [srcHtml]\n"); exit(2); }
$AFTER = ($mode === 'after');
echo "AUDIT82 mode=$mode src=$src waktu=" . date('c') . "\n";

// --- Konstanta DB staging (hanya untuk klon skema; nilai tak dicetak) ---
require $src . '/db_config.php';
foreach (['DB_HOST','DB_USERNAME','DB_PASSWORD','DB_NAME'] as $c) if (!defined($c)) { echo "ABORT konstanta $c tidak ada\n"; exit(2); }
if (stripos(DB_NAME, 'staging') === false) { echo "ABORT DB sumber bukan staging: " . DB_NAME . "\n"; exit(2); }
echo "sumber skema DB staging OK (nama mengandung 'staging')\n";
$admin = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD);
if ($admin->connect_error) { echo "ABORT koneksi admin\n"; exit(2); }
$admin->query("SET @paylist_writer_version = 2");

$pass = 0; $fail = 0; $procs = [];
function ck($l, $c, $extra = '') { global $pass, $fail; if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }

// --- Bangun iso: DB skema-klon + tree salinan + db_config sintetis ---
$isoRoot = '/tmp/a82-iso';
sh('rm -rf ' . escapeshellarg($isoRoot));
$secret = 'AUDIT82-fixture-tidak-dipakai';
$instances = [
  'wg' => ['db' => 'a82_wg_iso', 'port' => 18182],
  'v2' => ['db' => 'a82_v2_iso', 'port' => 18183],
];
$tables = [];
$r = $admin->query("SHOW TABLES FROM `" . DB_NAME . "`");
while ($row = $r->fetch_array()) $tables[] = $row[0];
echo "tabel skema staging=" . count($tables) . "\n";
foreach ($instances as $name => $cfg) {
    $dbn = $cfg['db'];
    // DB iso dibuat runner (root host) + grant ke user staging; harness
    // hanya memakai DB a82_*_iso yang sudah ada, mengosongkan tabelnya.
    try { $admin->query("CREATE DATABASE IF NOT EXISTS `$dbn`"); } catch (Throwable $e) {}
    if (!$admin->select_db($dbn)) { echo "ABORT DB iso $dbn tidak ada/tidak tergrant (jalankan via run-audit82.sh)\n"; exit(2); }
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    $ex = $admin->query("SHOW TABLES");
    while ($ex && ($row = $ex->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row[0]}`");
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    foreach ($tables as $t) {
        $cr = $admin->query("SHOW CREATE TABLE `" . DB_NAME . "`.`$t`");
        $row = $cr ? $cr->fetch_assoc() : null;
        $ddl = $row['Create Table'] ?? ($row['Create View'] ?? null);
        if ($ddl === null) continue;
        $ddl = preg_replace('/^CREATE TABLE/', 'CREATE TABLE IF NOT EXISTS', $ddl);
        if (!$admin->query($ddl)) echo "WARN ddl $t: " . $admin->error . "\n";
    }
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
    $tree = "$isoRoot/$name";
    sh('mkdir -p ' . escapeshellarg("$tree/paylist") . ' ' . escapeshellarg("$tree/payment"));
    sh('cp -a ' . escapeshellarg("$src/paylist/.") . ' ' . escapeshellarg("$tree/paylist/"));
    foreach (['kode_unik_alloc.php', 'routeros_api.class.php'] as $f)
        if (file_exists("$src/payment/$f")) sh('cp -a ' . escapeshellarg("$src/payment/$f") . ' ' . escapeshellarg("$tree/payment/$f"));
    sh('rm -f ' . escapeshellarg("$tree/paylist/C2_FENCE"));
    $cfgPhp = "<?php\ndate_default_timezone_set('Asia/Jakarta');\n"
        . "define('DB_HOST', " . var_export(DB_HOST, true) . ");\n"
        . "define('DB_USERNAME', " . var_export(DB_USERNAME, true) . ");\n"
        . "define('DB_PASSWORD', " . var_export(DB_PASSWORD, true) . ");\n"
        . "define('DB_NAME', " . var_export($dbn, true) . ");\n"
        . "\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);\n"
        . "if (\$conn->connect_error) { die('db iso gagal'); }\n";
    file_put_contents("$tree/db_config.php", $cfgPhp);
    chmod("$tree/db_config.php", 0600);
    $db = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, $dbn);
    $db->query("SET @paylist_writer_version = 2");
    $h = hash('sha256', $secret);
    $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('$h')");
    // 918/919/920 sintetis iso: logged, amount NULL, belum diterapkan.
    foreach ([918, 919, 920] as $id)
        $db->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'AUDIT82','synthetic',NULL,'','',NULL,'AUDIT82-SEED-$id','logged','{}')");
    $instances[$name]['conn'] = $db;
    $instances[$name]['tree'] = $tree;
    echo "iso $name db=$dbn tree=$tree tabel=" . qn($db, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='$dbn'") . "\n";
}
// Manifest tree iso (bukti paket yang diuji)
[$rc, $man] = sh('cd ' . escapeshellarg("$isoRoot/wg") . ' && sha256sum paylist/notify.php paylist/paylist_match.php paylist/paylist_apply.php paylist/containment_b.php paylist/disburse_guard.php 2>/dev/null');
echo "manifest-iso-wg:\n$man\n";

// --- Nyalakan php -S (SAPI asli) per instance ---
foreach ($instances as $name => $cfg) {
    $log = "$isoRoot/$name-server.log";
    $p = proc_open(['php', '-S', '127.0.0.1:' . $cfg['port'], '-t', $cfg['tree']],
        [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
    $procs[] = $p;
    $ok = false;
    for ($i = 0; $i < 50; $i++) { $s = @fsockopen('127.0.0.1', $cfg['port'], $e, $es, 0.2); if ($s) { fclose($s); $ok = true; break; } usleep(100000); }
    ck("server SAPI $name :{$cfg['port']} hidup", $ok);
}
function http($port, $path, $payload, $secretHdr = true, $method = 'POST', $dropResponse = false) {
    global $secret;
    $body = $payload === null ? '' : json_encode($payload);
    $req = "$method $path HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/json\r\n"
        . ($secretHdr ? "X-QRIS-Secret: $secret\r\n" : '')
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    $s = fsockopen('127.0.0.1', $port, $e, $es, 5);
    if (!$s) return [0, null, 'connect gagal'];
    fwrite($s, $req);
    if ($dropResponse) { usleep(900000); fclose($s); return [0, null, 'response-loss (klien tutup tanpa baca)']; }
    $raw = '';
    stream_set_timeout($s, 10);
    while (!feof($s)) { $chunk = fread($s, 8192); if ($chunk === false || $chunk === '') break; $raw .= $chunk; }
    fclose($s);
    $code = 0; if (preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m)) $code = (int)$m[1];
    $pos = strpos($raw, "\r\n\r\n");
    $json = $pos === false ? null : json_decode(substr($raw, $pos + 4), true);
    return [$code, $json, substr($raw, $pos === false ? 0 : $pos + 4, 300)];
}
function post($inst, $dedupe, $amount, $title, $text, $drop = false) {
    global $instances;
    return http($instances[$inst]['port'], '/paylist/notify.php', [
        'type' => 'payment', 'device' => 'AUDIT82', 'pkg' => 'com.gojek.gopaymerchant',
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
        'amount' => $amount, 'notif_time' => date('Y-m-d H:i:s', time() - 60),
    ], true, 'POST', $drop);
}
// Fixture: pelanggan+payment UNPAID berkode, nominal harapan unik per kasus.
$pelSeq = 999999820;
function fixture($inst, $base, $kode) {
    global $instances, $pelSeq;
    $db = $instances[$inst]['conn']; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT82 Test','AUDIT82-Profile','audit82-$pel@example.invalid','6280000000002','audit82-$pel',$base,CURDATE(),'AUDIT82-fixture',0,'UNPAID',7,'AUDIT82-FAKE','5')");
    $idtrx = 'AUDIT82-' . $pel;
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('$idtrx',$pel,'AUDIT82 Test','AUDIT82-Profile',$base,'UNPAID',$kode,'2026-11-01 00:00:00')");
    $pid = (int)$db->insert_id;
    try { $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fin($inst, $pel, $pid) { // potret finansial fixture
    global $instances; $db = $instances[$inst]['conn'];
    $p = q1($db, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($db, "SELECT poin,masa_aktif,status_pembayaran FROM pelanggan WHERE id_pelanggan=$pel");
    $out = 0;
    foreach (['paylist_effect_outbox', 'paylist_alert_outbox'] as $t) {
        $ex = qn($db, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='$t'");
        if ($ex) $out += qn($db, "SELECT COUNT(*) n FROM $t");
    }
    return ['pay_status' => $p['status'] ?? '?', 'pemasukan' => qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1), 'outbox_total' => $out];
}
function logRow($inst, $dedupe) {
    global $instances; $db = $instances[$inst]['conn'];
    $st = $db->prepare("SELECT id,match_status,matched_id_payment,applied_at,apply_note FROM paylist_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function quarantined($resp, $row) {
    $m = $resp[1]['match'] ?? [];
    return ($m['status'] ?? '') === 'quarantined' || !empty($m['quarantine']) || !empty($m['quarantined'])
        || in_array($row['match_status'] ?? '', ['quarantined', 'ambiguous'], true)
        || stripos((string)($row['apply_note'] ?? ''), 'karantina') !== false
        || stripos((string)($m['note'] ?? ''), 'karantina') !== false;
}
$NONPAY_T = 'Saldo bertambah';
$NONPAY_X = 'Transfer masuk Rp%s ke saldo merchant Anda. Saldo dapat ditarik kapan saja.';
$VALID_T  = 'GoPay Merchant';
$VALID_X  = 'Rp%s di Intermedia Network Solution.';
$fmt = fn($a) => number_format($a, 0, ',', '.');

// 0. Auth/method
[$c] = http(18182, '/paylist/notify.php', ['type' => 'test', 'device' => 'x', 'dedupe_key' => 'y'], false);
ck('0a tanpa secret 401', $c === 401, "http=$c");
[$c] = http(18182, '/paylist/notify.php', null, true, 'GET');
ck('0b GET 405', $c === 405, "http=$c");

// 1. ORACLE: non-pembayaran (tanpa frasa pencairan) + tepat 1 kandidat
[$pel, $pid, $amt] = fixture('wg', 124000, 781);
$before1 = fin('wg', $pel, $pid);
$r = post('wg', 'AUDIT82-ORACLE', $amt, $NONPAY_T, sprintf($NONPAY_X, $fmt($amt)));
$row = logRow('wg', 'AUDIT82-ORACLE'); $f = fin('wg', $pel, $pid);
echo '1 oracle resp=' . json_encode($r[1]) . ' log=' . json_encode($row) . ' fin=' . json_encode($f) . "\n";
if (!$AFTER) {
    ck('1 ORACLE terbukti: non-pembayaran 1 kandidat matched+apply', ($r[1]['match']['status'] ?? '') === 'matched' && ($r[1]['match']['apply'] ?? '') === 'ok');
    ck('1 ORACLE kredit finansial terjadi (bug)', $f['pay_status'] === 'PAID' && $f['pemasukan'] === 1 && $f['masa'] === 35, json_encode($f));
} else {
    ck('1 oracle dikarantina durable', $r[0] === 200 && $row !== null && quarantined($r, $row));
    ck('1 oracle nol finansial', $f['pay_status'] === 'UNPAID' && $f['pemasukan'] === 0 && $f['poin'] === 7 && $f['masa'] === 5 && $row['applied_at'] === null, json_encode($f));
    ck('1 oracle nol outbox baru', $f['outbox_total'] === $before1['outbox_total']);
}
// 2. Duplikat/retry oracle x2 lagi
$r2 = post('wg', 'AUDIT82-ORACLE', $amt, $NONPAY_T, sprintf($NONPAY_X, $fmt($amt)));
$r3 = post('wg', 'AUDIT82-ORACLE', $amt, $NONPAY_T, sprintf($NONPAY_X, $fmt($amt)));
$f = fin('wg', $pel, $pid);
echo '2 dup resp=' . json_encode($r2[1]) . ' / ' . json_encode($r3[1]) . "\n";
ck('2 duplikat: 1 baris log saja', qn($instances['wg']['conn'], "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='AUDIT82-ORACLE'") === 1);
ck('2 duplikat nol kredit tambahan', $f['pemasukan'] === ($AFTER ? 0 : 1), json_encode($f));

// 3. Tanpa kandidat
$r = post('wg', 'AUDIT82-NOCAND', 999999937, $VALID_T, 'Rp999.999.937 di Intermedia Network Solution.');
echo '3 nocand resp=' . json_encode($r[1]) . "\n";
ck('3 tanpa kandidat logged/karantina nol kredit', $r[0] === 200 && in_array($r[1]['match']['status'] ?? '', ['logged', 'quarantined', 'ambiguous'], true));

// 4. Ambigu: 2 kandidat nominal sama, teks sah
[$pelA, $pidA, $amtA] = fixture('wg', 131000, 782);
[$pelB, $pidB] = fixture('wg', 131000, 782);
$r = post('wg', 'AUDIT82-AMB', $amtA, $VALID_T, sprintf($VALID_X, $fmt($amtA)));
echo '4 amb resp=' . json_encode($r[1]) . "\n";
ck('4 ambigu karantina nol kredit kedua', ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && fin('wg', $pelA, $pidA)['pemasukan'] === 0 && fin('wg', $pelB, $pidB)['pemasukan'] === 0);

// 5. Pencairan dikenal + 1 kandidat
[$pel, $pid, $amt] = fixture('wg', 142000, 783);
$r = post('wg', 'AUDIT82-DISB', $amt, 'Pencairan dana berhasil', 'Proses pencairan dana sebesar Rp' . $fmt($amt) . ' telah selesai. Silakan cek akun bank Anda.');
$f = fin('wg', $pel, $pid);
echo '5 disb resp=' . json_encode($r[1]) . "\n";
ck('5 pencairan ditahan (logged/karantina) nol finansial', in_array($r[1]['match']['status'] ?? '', ['logged', 'ambiguous', 'quarantined'], true) && $f['pay_status'] === 'UNPAID' && $f['pemasukan'] === 0);

// 6. Pembayaran sah 1 kandidat (+ manual release tepat sekali bila karantina)
[$pel, $pid, $amt] = fixture('wg', 153000, 784);
$r = post('wg', 'AUDIT82-VALID', $amt, $VALID_T, sprintf($VALID_X, $fmt($amt)));
$row = logRow('wg', 'AUDIT82-VALID'); $f = fin('wg', $pel, $pid);
echo '6 valid resp=' . json_encode($r[1]) . ' log=' . json_encode($row) . ' fin=' . json_encode($f) . "\n";
if (!$AFTER) {
    ck('6 sah auto-apply tepat sekali', ($r[1]['match']['apply'] ?? '') === 'ok' && $f['pemasukan'] === 1 && $f['pay_status'] === 'PAID');
} elseif ($f['pemasukan'] === 1) {
    ck('6 sah auto-apply tepat sekali (jalur terverifikasi)', $f['pay_status'] === 'PAID');
} else {
    ck('6 sah dikarantina nol finansial sebelum release', quarantined($r, $row) && $f['pay_status'] === 'UNPAID' && $f['pemasukan'] === 0);
    // Release tanpa bukti harus ditolak; dengan bukti tepat sekali.
    $rel = releaseCli('wg', (int)$row['id'], $pid, '', '', $pel);
    ck('6 release tanpa bukti ditolak', empty($rel['applied']) && fin('wg', $pel, $pid)['pemasukan'] === 0, json_encode($rel));
    $rel = releaseCli('wg', (int)$row['id'], $pid, 'audit82-operator', 'AUDIT82-BUKTI-VALID-1', $pel);
    $f = fin('wg', $pel, $pid);
    ck('6 manual release berbukti tepat sekali', !empty($rel['applied']) && $f['pemasukan'] === 1 && $f['pay_status'] === 'PAID', json_encode($rel));
    $rel2 = releaseCli('wg', (int)$row['id'], $pid, 'audit82-operator', 'AUDIT82-BUKTI-VALID-1', $pel);
    ck('6 release kedua nol kredit', fin('wg', $pel, $pid)['pemasukan'] === 1);
}
$r = post('wg', 'AUDIT82-VALID', $amt, $VALID_T, sprintf($VALID_X, $fmt($amt)));
ck('6 retry sah sesudah lunas nol kredit kedua', fin('wg', $pel, $pid)['pemasukan'] === 1, json_encode($r[1]));

// 7. Manual-paid berkode lalu event non-pembayaran nominal sama
[$pel, $pid, $amt] = fixture('wg', 164000, 785);
$db = $instances['wg']['conn'];
$db->query("UPDATE payment SET status='PAID' WHERE id=$pid");
$db->query("INSERT INTO pemasukan (id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran) VALUES ($pel,'AUDIT82 Test','AUDIT82-Profile',164000,NOW())");
$r = post('wg', 'AUDIT82-MANUALPAID', $amt, $NONPAY_T, sprintf($NONPAY_X, $fmt($amt)));
$f = fin('wg', $pel, $pid);
echo '7 manualpaid resp=' . json_encode($r[1]) . ' fin=' . json_encode($f) . "\n";
ck('7 manual-paid + event: nol kredit kedua', $f['pemasukan'] === 1);

// 8. Matched-unapplied non-pembayaran -> direct apply (jalur operator/CLI)
[$pel, $pid, $amt] = fixture('wg', 175000, 786);
$r = post('wg', 'AUDIT82-DIRECT', $amt, $NONPAY_T, sprintf($NONPAY_X, $fmt($amt)));
$row = logRow('wg', 'AUDIT82-DIRECT');
if (fin('wg', $pel, $pid)['pemasukan'] === 0) { // paksa ikatan matched lalu direct apply
    $db->query("UPDATE paylist_log SET match_status='matched',matched_id_pelanggan='$pel',matched_id_payment=$pid WHERE id=" . (int)$row['id']);
    $a = applyCli('wg', (int)$row['id']);
    echo '8 direct-apply=' . json_encode($a) . "\n";
    if (!$AFTER) ck('8 direct apply non-pembayaran matched-unapplied MENGKREDIT (bug)', !empty($a['applied']) && fin('wg', $pel, $pid)['pemasukan'] === 1);
    else ck('8 direct apply non-pembayaran ditolak nol finansial', empty($a['applied']) && fin('wg', $pel, $pid)['pemasukan'] === 0 && fin('wg', $pel, $pid)['pay_status'] === 'UNPAID');
} else {
    echo "8 sudah terkredit di first-delivery (lihat kasus 1)\n";
    ck('8 direct-apply ' . ($AFTER ? 'tidak boleh terkredit' : 'terkredit via first-delivery (bug)'), !$AFTER);
}

// 8b. Direct apply murni: baris non-pembayaran matched-unapplied ditanam
// langsung (mis. matched sebelum fix), lalu paylist_apply_payment.
[$pel, $pid, $amt] = fixture('wg', 176500, 791);
$st = $db->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('AUDIT82','com.gojek.gopaymerchant',?,?,?,?, 'AUDIT82-DIRECT2','matched',?,?,'{}')");
$nt = date('Y-m-d H:i:s', time() - 60); $txt = sprintf($NONPAY_X, $fmt($amt)); $pelS = (string)$pel;
$st->bind_param('issssi', $amt, $NONPAY_T, $txt, $nt, $pelS, $pid); $st->execute(); $lid = (int)$db->insert_id; $st->close();
$a = applyCli('wg', $lid);
echo '8b direct-apply=' . json_encode($a) . ' fin=' . json_encode(fin('wg', $pel, $pid)) . "\n";
if (!$AFTER) ck('8b direct apply matched-unapplied non-pembayaran MENGKREDIT (bug)', !empty($a['applied']) && fin('wg', $pel, $pid)['pemasukan'] === 1);
else ck('8b direct apply matched-unapplied non-pembayaran ditolak nol finansial', empty($a['applied']) && fin('wg', $pel, $pid)['pemasukan'] === 0 && fin('wg', $pel, $pid)['pay_status'] === 'UNPAID');

// 9. Forwarding lintas billing: kandidat hanya di v2; app POST wg dulu,
//    forward hanya bila wg belum memutuskan (logged tanpa karantina).
[$pelV, $pidV, $amtV] = fixture('v2', 186000, 787);
$rW = post('wg', 'AUDIT82-XBILL', $amtV, $NONPAY_T, sprintf($NONPAY_X, $fmt($amtV)));
$rowW = logRow('wg', 'AUDIT82-XBILL');
$decided = quarantined($rW, $rowW) || in_array($rW[1]['match']['status'] ?? '', ['matched', 'ambiguous', 'quarantined'], true);
echo '9 xbill wg resp=' . json_encode($rW[1]) . ' decided=' . ($decided ? '1' : '0') . "\n";
if (!$decided) {
    $rV = post('v2', 'AUDIT82-XBILL', $amtV, $NONPAY_T, sprintf($NONPAY_X, $fmt($amtV)));
    echo '9 xbill forwarded v2 resp=' . json_encode($rV[1]) . "\n";
}
$fV = fin('v2', $pelV, $pidV);
if (!$AFTER) ck('9 forwarding: oracle mengkredit di billing kedua (bug lintas billing)', $fV['pemasukan'] === 1 && $fV['pay_status'] === 'PAID', json_encode($fV));
else {
    ck('9 forwarding nol finansial di kedua billing', $fV['pemasukan'] === 0 && $fV['pay_status'] === 'UNPAID');
    ck('9 event durable tidak hilang', logRow('wg', 'AUDIT82-XBILL') !== null || logRow('v2', 'AUDIT82-XBILL') !== null);
}

// 10. Response-loss: server commit, klien tidak lihat respons, retry dedupe sama
[$pel, $pid, $amt] = fixture('wg', 197000, 788);
$r = post('wg', 'AUDIT82-LOSS', $amt, $AFTER ? $NONPAY_T : $VALID_T, sprintf($AFTER ? $NONPAY_X : $VALID_X, $fmt($amt)), true);
$fMid = fin('wg', $pel, $pid);
$r = post('wg', 'AUDIT82-LOSS', $amt, $AFTER ? $NONPAY_T : $VALID_T, sprintf($AFTER ? $NONPAY_X : $VALID_X, $fmt($amt)));
$f = fin('wg', $pel, $pid);
echo '10 loss mid=' . json_encode($fMid) . ' retry resp=' . json_encode($r[1]) . ' fin=' . json_encode($f) . "\n";
ck('10 response-loss+retry tepat ' . ($AFTER ? 'nol (karantina)' : 'sekali'), $f['pemasukan'] === ($AFTER ? 0 : 1)
    && qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='AUDIT82-LOSS'") === 1);

// 11a. DB commit failure di INSERT log: tidak ada ack sukses, retry bersih
[$pel, $pid, $amt] = fixture('wg', 208000, 789);
$db->query("CREATE TRIGGER a82_fail_log BEFORE INSERT ON paylist_log FOR EACH ROW BEGIN IF NEW.dedupe_key='AUDIT82-DBFAIL' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a82 injected'; END IF; END");
$r = post('wg', 'AUDIT82-DBFAIL', $amt, $VALID_T, sprintf($VALID_X, $fmt($amt)));
echo '11a dbfail-insert http=' . $r[0] . ' body=' . $r[2] . "\n";
ck('11a insert gagal: bukan 2xx sukses, nol baris, nol kredit', $r[0] >= 500 && logRow('wg', 'AUDIT82-DBFAIL') === null && fin('wg', $pel, $pid)['pemasukan'] === 0);
$db->query("DROP TRIGGER IF EXISTS a82_fail_log");
$r = post('wg', 'AUDIT82-DBFAIL', $amt, $VALID_T, sprintf($VALID_X, $fmt($amt)));
$row = logRow('wg', 'AUDIT82-DBFAIL'); $f = fin('wg', $pel, $pid);
echo '11a retry resp=' . json_encode($r[1]) . ' fin=' . json_encode($f) . "\n";
if ($AFTER && $f['pemasukan'] === 0 && $row) { $rel = releaseCli('wg', (int)$row['id'], $pid, 'audit82-operator', 'AUDIT82-BUKTI-DBFAIL', $pel); $f = fin('wg', $pel, $pid); }
ck('11a retry sesudah DB pulih tepat sekali', $f['pemasukan'] === 1 && $f['pay_status'] === 'PAID');

// 11b. DB failure di tengah apply (INSERT pemasukan): no false success
[$pel, $pid, $amt] = fixture('wg', 219000, 790);
$db->query("CREATE TRIGGER a82_fail_pem BEFORE INSERT ON pemasukan FOR EACH ROW BEGIN IF NEW.id_pelanggan=$pel THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a82 injected'; END IF; END");
$r = post('wg', 'AUDIT82-APPLYFAIL', $amt, $VALID_T, sprintf($VALID_X, $fmt($amt)));
$f = fin('wg', $pel, $pid); $row = logRow('wg', 'AUDIT82-APPLYFAIL');
echo '11b applyfail resp=' . json_encode($r[1]) . ' fin=' . json_encode($f) . ' log=' . json_encode($row) . "\n";
ck('11b apply gagal: payment tetap UNPAID, nol pemasukan, log durable', $f['pay_status'] === 'UNPAID' && $f['pemasukan'] === 0 && $row !== null && $row['applied_at'] === null);
ck('11b tidak ada klaim applied sukses palsu', ($r[1]['match']['apply'] ?? '') !== 'ok');
$db->query("DROP TRIGGER IF EXISTS a82_fail_pem");
$r = post('wg', 'AUDIT82-APPLYFAIL', $amt, $VALID_T, sprintf($VALID_X, $fmt($amt))); // retry duplikat
$f = fin('wg', $pel, $pid); $row = logRow('wg', 'AUDIT82-APPLYFAIL');
if ($f['pemasukan'] === 0 && $row) { $rel = releaseCli('wg', (int)$row['id'], $pid, 'audit82-operator', 'AUDIT82-BUKTI-APPLYFAIL', $pel); $f = fin('wg', $pel, $pid); echo '11b release=' . json_encode($rel) . "\n"; }
echo '11b retry resp=' . json_encode($r[1]) . ' fin=' . json_encode($f) . "\n";
ck('11b pemulihan tepat sekali tanpa kredit ganda', $f['pemasukan'] === 1 && $f['pay_status'] === 'PAID');

// 12. 918/919/920 iso lestari
foreach (['wg', 'v2'] as $n)
    ck("12 $n 918/919/920 lestari", qn($instances[$n]['conn'], "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);

// --- Cleanup terverifikasi ---
foreach ($procs as $p) { proc_terminate($p); }
foreach ($procs as $p) { proc_close($p); }
foreach ($instances as $name => $cfg) {
    $admin->select_db($cfg['db']);
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    $ex = $admin->query("SHOW TABLES");
    while ($ex && ($row = $ex->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row[0]}`");
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
    $gone = qn($admin, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='{$cfg['db']}'") === 0;
    ck("cleanup tabel DB iso $name kosong (DB di-drop runner)", $gone);
}
sh('rm -rf ' . escapeshellarg($isoRoot));
ck('cleanup tree iso terhapus', !file_exists($isoRoot));
echo "TOTAL mode=$mode PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);

// Operator CLI terhadap tree iso (containment release / direct apply).
function cliSnippet($inst, $code) {
    global $instances;
    $tree = $instances[$inst]['tree'];
    $file = $tree . '/a82-cli.php';
    file_put_contents($file, "<?php\nerror_reporting(E_ALL & ~E_DEPRECATED);\nrequire __DIR__ . '/db_config.php';\n\$db = \$conn;\n\$db->query(\"SET @paylist_writer_version = 2\");\n" . $code . "\n");
    [$rc, $out] = sh('php ' . escapeshellarg($file));
    @unlink($file);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j : ['applied' => false, 'note' => 'cli rc=' . $rc . ' out=' . substr($out, 0, 200)];
}
function releaseCli($inst, $logId, $pid, $actor, $bukti, $pel) {
    $paidAt = date('Y-m-d H:i:s', time() - 60);
    return cliSnippet($inst, "require __DIR__ . '/paylist/containment_b.php';\n"
        . "echo json_encode(paylist_containment_b_release(\$db, $logId, $pid, " . var_export($actor, true) . ", " . var_export($bukti, true) . ", '$paidAt', '$pel'));");
}
function applyCli($inst, $logId) {
    return cliSnippet($inst, "require __DIR__ . '/paylist/paylist_apply.php';\n"
        . "echo json_encode(paylist_apply_payment(\$db, $logId));");
}
