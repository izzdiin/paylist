<?php
// Audit83 INTEGRASI B4-B5 (tree gabungan B1-B5) — harness HTTP POST/SAPI asli TERISOLASI (staging/sintetis).
// Menjawab review 7806657902 §B: oracle first-delivery non-pembayaran
// (tanpa frasa "pencairan dana") + tepat SATU kandidat eligible.
//
// Jalankan DI DALAM container warganet-staging (laptopgrt2):
//   php audit83-b45-harness.php after [srcHtml=tree-kandidat]
//   (mode after saja)
// mode=before: PASS = oracle TERBUKTI (non-pembayaran matched+apply).
// mode=after : PASS = karantina durable, nol finansial, release tepat sekali.
// Isolasi: 2 tree salinan (wg+v2) di /tmp/a85-b45-iso, 2 DB sintetis
// a85_wg_iso/a85_v2_iso (skema klon staging, tanpa data), php -S SAPI
// 127.0.0.1:18194/18195. DB staging hanya dibaca skemanya; produksi
// tidak disentuh; tidak ada POST pembayaran nyata. Cleanup: server
// dimatikan, DB iso di-DROP, tree iso dihapus (diverifikasi).
error_reporting(E_ALL & ~E_DEPRECATED);
$mode = $argv[1] ?? '';
$src  = $argv[2] ?? '/var/www/html';
if (!in_array($mode, ['before', 'after'], true)) { fwrite(STDERR, "pakai: php audit83-harness.php before|after [srcHtml]\n"); exit(2); }
$AFTER = ($mode === 'after');
echo "AUDIT83-B45 mode=$mode src=$src waktu=" . date('c') . "\n";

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
$isoRoot = '/tmp/a85-b45-iso';
sh('rm -rf ' . escapeshellarg($isoRoot));

// Audit85 adaptasi: config otoritas release tetap di luar
// webroot iso (pin DB a85_*_iso + aktor terdaftar bertugas +
// lock/audit bersama). Tanpa argumen cross caller-supplied.
sh('mkdir -p ' . escapeshellarg($isoRoot));
$a85sid = (int)$admin->query('SELECT @@server_id AS sid')->fetch_assoc()['sid'];
$a85hn = (string)$admin->query('SELECT @@hostname AS hn')->fetch_assoc()['hn'];
$a85cfg = ['version'=>1,'release_enabled'=>true,'shared_filesystem'=>true,
 'lock_path'=>$isoRoot.'/release.lock','audit_log_path'=>$isoRoot.'/cross-audit.jsonl',
 'lock_timeout_seconds'=>30,
 'actors'=>['operator'=>'audit83-operator','backup'=>'audit85-backup'],'active_role'=>'operator',
 'billings'=>[
  'wg'=>['schema'=>'a85_wg_iso','server_id'=>$a85sid,'hostname'=>$a85hn,'other'=>'v2',
    'ro'=>['host'=>DB_HOST,'port'=>3306,'user'=>DB_USERNAME,'password'=>DB_PASSWORD]],
  'v2'=>['schema'=>'a85_v2_iso','server_id'=>$a85sid,'hostname'=>$a85hn,'other'=>'wg',
    'ro'=>['host'=>DB_HOST,'port'=>3306,'user'=>DB_USERNAME,'password'=>DB_PASSWORD]]]];
file_put_contents($isoRoot.'/paylist-release-authority.json', json_encode($a85cfg));
chmod($isoRoot.'/paylist-release-authority.json', 0600);
$secret = 'AUDIT83-fixture-b45-secret';
$instances = [
  'wg' => ['db' => 'a85_wg_iso', 'port' => 18194],
  'v2' => ['db' => 'a85_v2_iso', 'port' => 18195],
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
    if (!$admin->select_db($dbn)) { echo "ABORT DB iso $dbn tidak ada/tidak tergrant (jalankan via run-audit83-b45.sh)\n"; exit(2); }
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
    foreach (['kode_unik_alloc.php', 'routeros_api.class.php', 'index.php'] as $f)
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
        $db->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'AUDIT83','synthetic',NULL,'','',NULL,'AUDIT83-SEED-$id','logged','{}')");
    $instances[$name]['conn'] = $db;
    $instances[$name]['tree'] = $tree;
    echo "iso $name db=$dbn tree=$tree tabel=" . qn($db, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='$dbn'") . "\n";
}
// Manifest tree iso (bukti paket yang diuji)
[$rc, $man] = sh('cd ' . escapeshellarg("$isoRoot/wg") . ' && sha256sum paylist/containment_b.php paylist/containment_release.php paylist/first_delivery_guard.php paylist/notify.php paylist/paylist_apply.php paylist/paylist_match.php paylist/paylist_rematch.php payment/index.php 2>/dev/null');
echo "manifest-iso-wg:\n$man\n";

// --- Nyalakan php -S (SAPI asli) per instance ---
foreach ($instances as $name => $cfg) {
    $log = "$isoRoot/$name-server.log";
    $p = proc_open(['php', '-d', 'session.save_path=' . $isoRoot, '-S', '127.0.0.1:' . $cfg['port'], '-t', $cfg['tree']],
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
        'type' => 'payment', 'device' => 'AUDIT83', 'pkg' => 'com.gojek.gopaymerchant',
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
        'amount' => $amount, 'notif_time' => '2026-12-17 22:00:00',
    ], true, 'POST', $drop);
}
// Fixture: pelanggan+payment UNPAID berkode, nominal harapan unik per kasus.
$pelSeq = 999999820;
function fixture($inst, $base, $kode) {
    global $instances, $pelSeq;
    $db = $instances[$inst]['conn']; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT83 Test','AUDIT83-Profile','audit83-$pel@example.invalid','6280000000002','audit83-$pel',$base,CURDATE(),'AUDIT83-fixture',0,'UNPAID',7,'AUDIT83-FAKE','5')");
    $idtrx = 'AUDIT83-' . $pel;
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('$idtrx',$pel,'AUDIT83 Test','AUDIT83-Profile',$base,'UNPAID',$kode,'2026-11-01 00:00:00')");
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
    $st = $db->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_payment,applied_at,spent_of_log_id,apply_note FROM paylist_log WHERE dedupe_key=?");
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
function postType($inst, $dedupe, $amount, $title, $text, $type) {
    global $instances;
    return http($instances[$inst]['port'], '/paylist/notify.php', [
        'type' => $type, 'device' => 'AUDIT83', 'pkg' => 'com.gojek.gopaymerchant',
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
        'amount' => $amount, 'notif_time' => '2026-12-17 22:00:00',
    ]);
}
// Simulasi rantai rute Sender.kt: ambiguous/matched = berhenti,
// logged = lanjut rute berikut, 5xx = park retry rute sama.
function routeChain($order, $dedupe, $amount, $title, $text) {
    $visited = [];
    foreach ($order as $inst) {
        $visited[] = $inst;
        $r = post($inst, $dedupe, $amount, $title, $text);
        $st = $r[1]['match']['status'] ?? null;
        if ($r[0] >= 500) return ['visited' => $visited, 'park' => $inst, 'resp' => $r];
        if (in_array($st, ['ambiguous', 'matched', 'quarantined'], true))
            return ['visited' => $visited, 'stop' => $inst, 'resp' => $r];
        if ($st !== 'logged') return ['visited' => $visited, 'unknown' => $inst, 'resp' => $r];
    }
    return ['visited' => $visited, 'exhausted' => true, 'resp' => $r];
}
function zeroFin($inst, $pel, $pid) {
    $f = fin($inst, $pel, $pid);
    return $f['pay_status'] === 'UNPAID' && $f['pemasukan'] === 0 && $f['poin'] === 7 && $f['masa'] === 5;
}
$NONPAY_T = 'Saldo bertambah';
$NONPAY_X = 'Transfer masuk Rp%s ke saldo merchant Anda. Saldo dapat ditarik kapan saja.';
$VALID_T  = 'GoPay Merchant';
$VALID_X  = 'Rp%s di Intermedia Network Solution.';
$fmt = fn($a) => number_format($a, 0, ',', '.');

// 0. Auth/method/heartbeat
[$c] = http(18194, '/paylist/notify.php', ['type' => 'test', 'device' => 'x', 'dedupe_key' => 'y'], false);
ck('0a tanpa secret 401', $c === 401, "http=$c");
[$c] = http(18194, '/paylist/notify.php', null, true, 'GET');
ck('0b GET 405', $c === 405, "http=$c");
$r = postType('wg', 'AUDIT83-HB', null, '', '', 'heartbeat');
$r2 = postType('wg', 'AUDIT83-HB', null, '', '', 'heartbeat');
ck('0c heartbeat+duplikat ack logged durabel', $r[0] === 200 && $r2[0] === 200
    && ($r2[1]['match']['status'] ?? '') === 'logged');
$r = postType('wg', 'AUDIT83-NOAMT', null, $VALID_T, 'tanpa nominal', 'payment');
$row = logRow('wg', 'AUDIT83-NOAMT');
ck('0d pembayaran tanpa nominal route-hold ambiguous', $r[0] === 200
    && ($r[1]['match']['status'] ?? '') === 'ambiguous' && !empty($r[1]['match']['route_hold'])
    && $row && $row['match_status'] === 'ambiguous' && $row['applied_at'] === null
    && strpos((string)$row['apply_note'], 'audit83 route-hold') === 0, json_encode($r[1]));

// B4-1 v2New-first, kandidat di kedua billing: berhenti di v2, WG tak disentuh
[$pelV, $pidV, $amt] = fixture('v2', 124000, 781);
[$pelW, $pidW] = fixture('wg', 124000, 781);
$outBefore = fin('v2', $pelV, $pidV)['outbox_total'];
$chain = routeChain(['v2', 'wg'], 'AUDIT83-B4-V2FIRST', $amt, $NONPAY_T, sprintf($NONPAY_X, $fmt($amt)));
$rowV = logRow('v2', 'AUDIT83-B4-V2FIRST');
ck('B4-1 v2-first 1 kandidat karantina terikat, rantai berhenti di v2',
    ($chain['stop'] ?? '') === 'v2' && $chain['visited'] === ['v2']
    && $rowV && $rowV['match_status'] === 'ambiguous' && (int)$rowV['matched_id_payment'] === $pidV
    && $rowV['applied_at'] === null && strpos((string)$rowV['apply_note'], 'audit82 karantina') === 0,
    json_encode($chain['resp'][1]));
ck('B4-1 nol finansial kedua billing, WG tanpa log event',
    zeroFin('v2', $pelV, $pidV) && zeroFin('wg', $pelW, $pidW)
    && logRow('wg', 'AUDIT83-B4-V2FIRST') === null
    && fin('v2', $pelV, $pidV)['outbox_total'] === $outBefore);

// B4-2 v2-first 0 kandidat v2, kandidat hanya WG: route-hold v2, TIDAK forward
[$pelW2, $pidW2, $amt2] = fixture('wg', 135000, 782);
$chain = routeChain(['v2', 'wg'], 'AUDIT83-B4-HOLD', $amt2, $NONPAY_T, sprintf($NONPAY_X, $fmt($amt2)));
$rowV = logRow('v2', 'AUDIT83-B4-HOLD');
ck('B4-2 v2-first 0 kandidat route-hold durabel, rantai berhenti (no forward)',
    ($chain['stop'] ?? '') === 'v2' && $chain['visited'] === ['v2']
    && !empty($chain['resp'][1]['match']['route_hold'])
    && $rowV && $rowV['match_status'] === 'ambiguous' && $rowV['matched_id_payment'] === null
    && $rowV['applied_at'] === null && strpos((string)$rowV['apply_note'], 'audit83 route-hold') === 0,
    json_encode($chain['resp'][1]));
ck('B4-2 event tidak hilang, nol finansial, WG tanpa log',
    zeroFin('wg', $pelW2, $pidW2) && logRow('wg', 'AUDIT83-B4-HOLD') === null);

// B4-3 WG-first 0 kandidat WG, kandidat hanya v2: route-hold WG
[$pelV3, $pidV3, $amt3] = fixture('v2', 146000, 783);
$chain = routeChain(['wg', 'v2'], 'AUDIT83-B4-HOLDWG', $amt3, $VALID_T, sprintf($VALID_X, $fmt($amt3)));
$rowW = logRow('wg', 'AUDIT83-B4-HOLDWG');
ck('B4-3 WG-first 0 kandidat route-hold, tidak forward ke v2',
    ($chain['stop'] ?? '') === 'wg' && $chain['visited'] === ['wg']
    && $rowW && strpos((string)$rowW['apply_note'], 'audit83 route-hold') === 0
    && zeroFin('v2', $pelV3, $pidV3) && logRow('v2', 'AUDIT83-B4-HOLDWG') === null);

// B4-4 route-hold recovery: kandidat lahir kemudian di billing sama,
// duplikat menilai ulang -> karantina terikat -> release tepat sekali
$r = post('wg', 'AUDIT83-B4-RECOV', 157000 + (int)ceil(157000 * 0.007) + 784, $VALID_T, sprintf($VALID_X, $fmt(157000 + (int)ceil(157000 * 0.007) + 784)));
$amt4 = 157000 + (int)ceil(157000 * 0.007) + 784;
$row = logRow('wg', 'AUDIT83-B4-RECOV');
ck('B4-4a route-hold sebelum kandidat lahir', ($r[1]['match']['route_hold'] ?? false) === true
    && $row && $row['matched_id_payment'] === null);
[$pel4, $pid4] = fixture('wg', 157000, 784);
$r = post('wg', 'AUDIT83-B4-RECOV', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
$row = logRow('wg', 'AUDIT83-B4-RECOV');
ck('B4-4b duplikat route-hold menilai ulang -> karantina terikat kandidat baru',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $row && (int)$row['matched_id_payment'] === $pid4 && zeroFin('wg', $pel4, $pid4),
    json_encode($r[1]) . ' row=' . json_encode($row));
$rel = releaseCli('wg', (int)$row['id'], $pid4, 'audit83-operator', 'AUDIT83-BUKTI-RECOV', $pel4);
ck('B4-4c release berbukti route-hold tepat sekali', !empty($rel['applied'])
    && fin('wg', $pel4, $pid4)['pemasukan'] === 1, json_encode($rel));
$r = post('wg', 'AUDIT83-B4-RECOV', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
ck('B4-4d duplikat sesudah applied ack matched idempoten nol kredit kedua',
    ($r[1]['match']['status'] ?? '') === 'matched' && fin('wg', $pel4, $pid4)['pemasukan'] === 1);

// B4-5 transisi/rollback state: direct apply atas route-hold (ambiguous
// tak terikat) dan matched-unapplied legacy ditolak nol kredit
[$pel5, $pid5, $amt5] = fixture('wg', 168000, 785);
$r = post('wg', 'AUDIT83-B4-DIRECT', $amt5, $NONPAY_T, sprintf($NONPAY_X, $fmt($amt5)));
$row = logRow('wg', 'AUDIT83-B4-DIRECT');
$a = applyCli('wg', (int)$row['id']);
ck('B4-5a direct apply karantina terikat ditolak nol finansial',
    empty($a['applied']) && zeroFin('wg', $pel5, $pid5), json_encode($a));
$dbW = $instances['wg']['conn'];
$payloadLegacy = json_encode(['type'=>'payment','device'=>'AUDIT83','pkg'=>'com.gojek.gopaymerchant','dedupe_key'=>'AUDIT83-B4-LEGACY','title'=>$NONPAY_T,'text'=>sprintf($NONPAY_X, $fmt($amt5)),'amount'=>$amt5,'notif_time'=>'2026-12-17 22:00:00']);
$st = $dbW->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('AUDIT83','com.gojek.gopaymerchant',?,?,?,?, 'AUDIT83-B4-LEGACY','matched',?,?,'" . $dbW->real_escape_string($payloadLegacy) . "')");
$nt = '2026-12-17 22:00:00'; $txt = sprintf($NONPAY_X, $fmt($amt5)); $pelS = (string)$pel5;
$st->bind_param('issssi', $amt5, $NONPAY_T, $txt, $nt, $pelS, $pid5); $st->execute(); $lidLegacy = (int)$dbW->insert_id; $st->close();
$a = applyCli('wg', $lidLegacy);
$rowL = logRow('wg', 'AUDIT83-B4-LEGACY');
ck('B4-5b direct apply matched-unapplied legacy -> karantina CAS nol kredit',
    empty($a['applied']) && !empty($a['durable']) && zeroFin('wg', $pel5, $pid5)
    && $rowL && $rowL['match_status'] === 'ambiguous' && (int)$rowL['matched_id_payment'] === $pid5,
    json_encode($a));
$r = post('wg', 'AUDIT83-B4-LEGACY', $amt5, $NONPAY_T, sprintf($NONPAY_X, $fmt($amt5)));
ck('B4-5c duplikat baris karantina rollback-state ack ambiguous ikatan tetap',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)logRow('wg', 'AUDIT83-B4-LEGACY')['matched_id_payment'] === $pid5
    && zeroFin('wg', $pel5, $pid5));

// B5-1 pencairan: ack ambiguous hanya atas hold durabel persis
[$pel6, $pid6, $amt6] = fixture('wg', 179000, 786);
$r = post('wg', 'AUDIT83-B5-PAYOUT', $amt6, 'Pencairan dana berhasil', 'Proses pencairan dana sebesar Rp' . $fmt($amt6) . ' telah selesai.');
$row = logRow('wg', 'AUDIT83-B5-PAYOUT');
ck('B5-1 pencairan ack ambiguous + baris logged tak terikat catatan persis nol finansial',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $row && $row['match_status'] === 'logged' && $row['matched_id_payment'] === null
    && strpos((string)$row['apply_note'], 'notifikasi pencairan dana') === 0
    && zeroFin('wg', $pel6, $pid6), json_encode($r[1]));
$r = post('wg', 'AUDIT83-B5-PAYOUT', $amt6, 'Pencairan dana berhasil', 'Proses pencairan dana sebesar Rp' . $fmt($amt6) . ' telah selesai.');
ck('B5-1b duplikat pencairan tetap ambiguous nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && zeroFin('wg', $pel6, $pid6));

// B5-2 injeksi UPDATE pencairan gagal -> 500 park rute sama, retry pulih
[$pel7, $pid7, $amt7] = fixture('wg', 190000, 787);
$dbW->query("CREATE TRIGGER a83_fail_payout BEFORE UPDATE ON paylist_log FOR EACH ROW BEGIN IF NEW.apply_note LIKE 'notifikasi pencairan dana%' AND OLD.dedupe_key='AUDIT83-B5-PAYOUTFAIL' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a83 injected'; END IF; END");
$chain = routeChain(['wg', 'v2'], 'AUDIT83-B5-PAYOUTFAIL', $amt7, 'Pencairan dana berhasil', 'Proses pencairan dana sebesar Rp' . $fmt($amt7) . ' telah selesai.');
$row = logRow('wg', 'AUDIT83-B5-PAYOUTFAIL');
ck('B5-2 UPDATE pencairan gagal -> 500 park WG, tidak forward, log durabel nol finansial',
    ($chain['park'] ?? '') === 'wg' && $chain['visited'] === ['wg'] && $row !== null
    && zeroFin('wg', $pel7, $pid7) && logRow('v2', 'AUDIT83-B5-PAYOUTFAIL') === null,
    'http=' . $chain['resp'][0] . ' body=' . $chain['resp'][2]);
$dbW->query("DROP TRIGGER IF EXISTS a83_fail_payout");
$r = post('wg', 'AUDIT83-B5-PAYOUTFAIL', $amt7, 'Pencairan dana berhasil', 'Proses pencairan dana sebesar Rp' . $fmt($amt7) . ' telah selesai.');
ck('B5-2b retry rute sama sesudah DB pulih -> ambiguous pencairan nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous' && zeroFin('wg', $pel7, $pid7));

// B5-3 injeksi UPDATE karantina gagal -> 500, retry karantina
[$pel8, $pid8, $amt8] = fixture('wg', 201000, 788);
$dbW->query("CREATE TRIGGER a83_fail_q BEFORE UPDATE ON paylist_log FOR EACH ROW BEGIN IF NEW.apply_note LIKE 'audit82 karantina%' AND OLD.dedupe_key='AUDIT83-B5-QFAIL' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a83 injected'; END IF; END");
$r = post('wg', 'AUDIT83-B5-QFAIL', $amt8, $VALID_T, sprintf($VALID_X, $fmt($amt8)));
$row = logRow('wg', 'AUDIT83-B5-QFAIL');
ck('B5-3 UPDATE karantina gagal -> 500, baris logged durabel, nol finansial',
    $r[0] >= 500 && $row && $row['match_status'] === 'logged' && zeroFin('wg', $pel8, $pid8),
    'http=' . $r[0] . ' body=' . $r[2]);
$dbW->query("DROP TRIGGER IF EXISTS a83_fail_q");
$r = post('wg', 'AUDIT83-B5-QFAIL', $amt8, $VALID_T, sprintf($VALID_X, $fmt($amt8)));
$row = logRow('wg', 'AUDIT83-B5-QFAIL');
ck('B5-3b retry dedupe sama -> karantina terikat persis nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $row && (int)$row['matched_id_payment'] === $pid8 && zeroFin('wg', $pel8, $pid8));

// B5-4 injeksi readback: trigger mengubah catatan sesudah CAS ->
// baca-ulang persis gagal -> 500 (bukan ack basi), nol kredit
[$pel9, $pid9, $amt9] = fixture('wg', 212000, 789);
$dbW->query("CREATE TRIGGER a83_tamper BEFORE UPDATE ON paylist_log FOR EACH ROW BEGIN IF NEW.apply_note LIKE 'audit82 karantina%' AND OLD.dedupe_key='AUDIT83-B5-READBACK' THEN SET NEW.apply_note='a83 tampered readback'; END IF; END");
$r = post('wg', 'AUDIT83-B5-READBACK', $amt9, $VALID_T, sprintf($VALID_X, $fmt($amt9)));
$row = logRow('wg', 'AUDIT83-B5-READBACK');
ck('B5-4 readback tidak persis -> 500 park, nol finansial',
    $r[0] >= 500 && $row && $row['apply_note'] === 'a83 tampered readback'
    && zeroFin('wg', $pel9, $pid9), 'http=' . $r[0] . ' body=' . $r[2]);
$dbW->query("DROP TRIGGER IF EXISTS a83_tamper");
$r = post('wg', 'AUDIT83-B5-READBACK', $amt9, $VALID_T, sprintf($VALID_X, $fmt($amt9)));
$row4b = logRow('wg', 'AUDIT83-B5-READBACK');
ck('B5-4b retry baris ambiguous note diperbaiki persis ack ambiguous nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && strpos((string)$row4b['apply_note'], 'audit82 karantina') === 0
    && (int)$row4b['matched_id_payment'] === $pid9 && zeroFin('wg', $pel9, $pid9));

// B5-5 keadaan duplikat tak dikenal -> 500, bukan logged/null
$dbW->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,dedupe_key,match_status,applied_at,payload_json) VALUES ('AUDIT83','synthetic',123456,'x','y','AUDIT83-B5-UNKNOWN1','logged',NOW(),'{}')");
$r = post('wg', 'AUDIT83-B5-UNKNOWN1', 123456, $VALID_T, 'Rp123.456 di Intermedia Network Solution.');
ck('B5-5a applied tanpa ikatan matched -> 500 park', $r[0] >= 500, 'http=' . $r[0] . ' body=' . $r[2]);
$dbW->query("SET SESSION sql_mode=''");
$dbW->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,dedupe_key,match_status,payload_json) VALUES ('AUDIT83','synthetic',123457,'x','y','AUDIT83-B5-UNKNOWN2','weird','{}')");
$dbW->query("SET SESSION sql_mode=DEFAULT");
$r = post('wg', 'AUDIT83-B5-UNKNOWN2', 123457, $VALID_T, 'Rp123.457 di Intermedia Network Solution.');
ck('B5-5b status tak dikenal -> 500 park', $r[0] >= 500, 'http=' . $r[0] . ' body=' . $r[2]);

// B5-6 no rebind sesudah karantina + release tujuan lain ditolak
[$pelA, $pidA, $amtA] = fixture('wg', 223000, 790);
$r = post('wg', 'AUDIT83-B5-NOREBIND', $amtA, $VALID_T, sprintf($VALID_X, $fmt($amtA)));
$row = logRow('wg', 'AUDIT83-B5-NOREBIND');
[$pelB, $pidB] = fixture('wg', 223000, 790);
$r = post('wg', 'AUDIT83-B5-NOREBIND', $amtA, $VALID_T, sprintf($VALID_X, $fmt($amtA)));
$row2 = logRow('wg', 'AUDIT83-B5-NOREBIND');
ck('B5-6a kandidat kedua lahir: duplikat tidak rebind ikatan tereservasi',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && (int)$row2['matched_id_payment'] === $pidA
    && zeroFin('wg', $pelA, $pidA) && zeroFin('wg', $pelB, $pidB));
$rel = releaseCli('wg', (int)$row['id'], $pidB, 'audit83-operator', 'AUDIT83-BUKTI-REBIND', $pelB);
ck('B5-6b release ke payment lain ditolak no-rebind nol kredit',
    empty($rel['applied']) && zeroFin('wg', $pelA, $pidA) && zeroFin('wg', $pelB, $pidB), json_encode($rel));
$rel = releaseCli('wg', (int)$row['id'], $pidA, 'audit83-operator', 'AUDIT83-BUKTI-NOREBIND', $pelA);
ck('B5-6c release ke ikatan tereservasi tepat sekali',
    !empty($rel['applied']) && fin('wg', $pelA, $pidA)['pemasukan'] === 1
    && fin('wg', $pelB, $pidB)['pemasukan'] === 0, json_encode($rel));

// B5-7 ambigu >1 durabel tak terikat, duplikat tidak mengikat diam-diam
[$pelC, $pidC, $amtC] = fixture('wg', 234000, 791);
[$pelD, $pidD] = fixture('wg', 234000, 791);
$r = post('wg', 'AUDIT83-B5-AMB', $amtC, $VALID_T, sprintf($VALID_X, $fmt($amtC)));
$row = logRow('wg', 'AUDIT83-B5-AMB');
$r2 = post('wg', 'AUDIT83-B5-AMB', $amtC, $VALID_T, sprintf($VALID_X, $fmt($amtC)));
$row2 = logRow('wg', 'AUDIT83-B5-AMB');
ck('B5-7 ambigu >1 karantina durabel tak terikat, duplikat tetap tak terikat nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && (int)($r[1]['match']['candidates'] ?? 0) === 2
    && $row && $row['match_status'] === 'ambiguous' && $row['matched_id_payment'] === null
    && strpos((string)$row['apply_note'], 'audit82 karantina') === 0
    && $row2['matched_id_payment'] === null
    && zeroFin('wg', $pelC, $pidC) && zeroFin('wg', $pelD, $pidD), json_encode($r[1]));

// B5-8 konkuren: 8 duplikat first-delivery bersamaan
[$pelE, $pidE, $amtE] = fixture('wg', 245000, 792);
$resps = parallelPosts('wg', 'AUDIT83-B5-CONC-DUP', $amtE, $VALID_T, sprintf($VALID_X, $fmt($amtE)), 8);
$row = logRow('wg', 'AUDIT83-B5-CONC-DUP');
$codes = array_map(fn($x) => $x[0], $resps);
ck('B5-8a 8 POST konkuren: 1 baris log, respons ambiguous/500 saja, karantina terikat',
    qn($dbW, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='AUDIT83-B5-CONC-DUP'") === 1
    && $row && $row['match_status'] === 'ambiguous' && (int)$row['matched_id_payment'] === $pidE
    && count(array_filter($codes, fn($c) => $c === 200 || $c >= 500)) === 8
    && count(array_filter($resps, fn($x) => $x[0] !== 200 || (($x[1]['match']['status'] ?? '') === 'ambiguous'))) === 8,
    'codes=' . implode(',', $codes));
ck('B5-8b konkuren duplikat nol kredit', zeroFin('wg', $pelE, $pidE));
// konkuren release sama target/bukti: tepat sekali
$rels = parallelReleases('wg', (int)$row['id'], $pidE, $pelE, 'AUDIT83-BUKTI-CONC', 4);
ck('B5-8c 4 release konkuren target sama: pemasukan tepat 1',
    fin('wg', $pelE, $pidE)['pemasukan'] === 1
    && fin('wg', $pelE, $pidE)['pay_status'] === 'PAID', json_encode($rels));

// B5-9 konkuren release tujuan berbeda atas ambigu >1: total tepat 1
$rowAmb = logRow('wg', 'AUDIT83-B5-AMB');
$rels = parallelReleaseTargets('wg', (int)$rowAmb['id'], [[$pidC, $pelC, 'AUDIT83-BUKTI-AMB-C'], [$pidD, $pelD, 'AUDIT83-BUKTI-AMB-D']]);
$tot = fin('wg', $pelC, $pidC)['pemasukan'] + fin('wg', $pelD, $pidD)['pemasukan'];
ck('B5-9 release konkuren tujuan berbeda: total kredit tepat 1, ikatan = pemenang',
    $tot === 1 && in_array((int)logRow('wg', 'AUDIT83-B5-AMB')['matched_id_payment'], [$pidC, $pidD], true),
    json_encode($rels) . ' total=' . $tot);

// B5-10 konkuren duplikat vs release
[$pelF, $pidF, $amtF] = fixture('wg', 256000, 793);
$r = post('wg', 'AUDIT83-B5-CONC-MIX', $amtF, $VALID_T, sprintf($VALID_X, $fmt($amtF)));
$row = logRow('wg', 'AUDIT83-B5-CONC-MIX');
$mix = parallelDupRelease('wg', 'AUDIT83-B5-CONC-MIX', $amtF, $VALID_T, sprintf($VALID_X, $fmt($amtF)), (int)$row['id'], $pidF, $pelF);
ck('B5-10 duplikat vs release konkuren: pemasukan tepat 1 ikatan tetap',
    fin('wg', $pelF, $pidF)['pemasukan'] === 1
    && (int)logRow('wg', 'AUDIT83-B5-CONC-MIX')['matched_id_payment'] === $pidF,
    json_encode($mix));

// B5-11 spent durabel + antrean operator CLI paging + UI render
$payloadSpent = json_encode(['type'=>'payment','device'=>'AUDIT83','pkg'=>'com.gojek.gopaymerchant','dedupe_key'=>'AUDIT83-B5-SPENT','title'=>$VALID_T,'text'=>'Rp999.001 di Intermedia Network Solution.','amount'=>999001,'notif_time'=>'2026-12-17 22:00:00']);
$dbW->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,spent_of_log_id,apply_note,payload_json) VALUES ('AUDIT83','com.gojek.gopaymerchant',999001,'" . $dbW->real_escape_string($VALID_T) . "','Rp999.001 di Intermedia Network Solution.','2026-12-17 22:00:00','AUDIT83-B5-SPENT','logged'," . (int)$row['id'] . ",'repost spent audit83','" . $dbW->real_escape_string($payloadSpent) . "')");
$r = post('wg', 'AUDIT83-B5-SPENT', 999001, $VALID_T, 'Rp999.001 di Intermedia Network Solution.');
ck('B5-11a duplikat spent ack ambiguous durabel', ($r[1]['match']['status'] ?? '') === 'ambiguous');
$list1 = queueListCli('wg', 2, 0);
$list2 = queueListCli('wg', 2, 2);
ck('B5-11b antrean CLI paging total+shown tertua dulu',
    preg_match('/quarantine_total=(\d+) shown=2 offset=0 limit=2/', $list1, $m1) === 1
    && preg_match('/quarantine_total=(\d+) shown=2 offset=2 limit=2/', $list2, $m2) === 1
    && $m1[1] === $m2[1] && (int)$m1[1] >= 5 && $list1 !== $list2,
    trim(substr($list1, -120)) . ' | ' . trim(substr($list2, -120)));
ck('B5-11c antrean CLI memuat route-hold/pencairan/spent',
    strpos(queueListCli('wg', 500, 0), 'audit83 route-hold') !== false
    && strpos(queueListCli('wg', 500, 0), 'notifikasi pencairan dana') !== false
    && strpos(queueListCli('wg', 500, 0), 'AUDIT83-B5-SPENT') === false
    && strpos(queueListCli('wg', 500, 0), 'repost spent audit83') !== false);
$html1 = uiRender('wg', 1);
$html2 = uiRender('wg', 2);
ck('B5-11d UI antrean render SAPI: label ROUTE-HOLD + catatan + total/paging + paid_at B1',
    strpos($html1, 'ROUTE-HOLD') !== false && strpos($html1, 'audit83 route-hold') !== false
    && strpos($html1, 'paid_at') !== false
    && strpos($html1, 'paylist_page') !== false && strlen($html2) > 500,
    'len1=' . strlen($html1) . ' len2=' . strlen($html2));

// B5-12 insert DB gagal -> 500 retry tepat sekali (regresi 11a)
[$pelG, $pidG, $amtG] = fixture('wg', 267000, 794);
$dbW->query("CREATE TRIGGER a83_fail_log BEFORE INSERT ON paylist_log FOR EACH ROW BEGIN IF NEW.dedupe_key='AUDIT83-B5-DBFAIL' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a83 injected'; END IF; END");
$r = post('wg', 'AUDIT83-B5-DBFAIL', $amtG, $VALID_T, sprintf($VALID_X, $fmt($amtG)));
ck('B5-12a insert gagal 500 nol baris nol kredit',
    $r[0] >= 500 && logRow('wg', 'AUDIT83-B5-DBFAIL') === null && zeroFin('wg', $pelG, $pidG),
    'http=' . $r[0]);
$dbW->query("DROP TRIGGER IF EXISTS a83_fail_log");
$r = post('wg', 'AUDIT83-B5-DBFAIL', $amtG, $VALID_T, sprintf($VALID_X, $fmt($amtG)));
$row = logRow('wg', 'AUDIT83-B5-DBFAIL');
$rel = $row ? releaseCli('wg', (int)$row['id'], $pidG, 'audit83-operator', 'AUDIT83-BUKTI-DBFAIL', $pelG) : [];
ck('B5-12b retry sesudah pulih karantina -> release tepat sekali',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && !empty($rel['applied'])
    && fin('wg', $pelG, $pidG)['pemasukan'] === 1);

// 918/919/920 lestari kedua instance
foreach (['wg', 'v2'] as $n)
    ck("Z $n 918/919/920 lestari", qn($instances[$n]['conn'], "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);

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
echo "TOTAL AUDIT83-INTEGRASI-B45 mode=$mode PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);

// --- Helper CLI/paralel/UI ---
function cliSnippet($inst, $code) {
    global $instances;
    $tree = $instances[$inst]['tree'];
    $file = $tree . '/a83-cli-' . uniqid('', true) . '.php';
    file_put_contents($file, "<?php\nerror_reporting(E_ALL & ~E_DEPRECATED);\nrequire __DIR__ . '/db_config.php';\n\$db = \$conn;\n\$db->query(\"SET @paylist_writer_version = 2\");\n" . $code . "\n");
    [$rc, $out] = sh('php ' . escapeshellarg($file));
    @unlink($file);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j : ['applied' => false, 'note' => 'cli rc=' . $rc . ' out=' . substr($out, 0, 300)];
}
function releaseCode($logId, $pid, $actor, $bukti, $pel, $inst = 'wg') {
    // Tuple B1: paid_at tetap (bukan per-proses) agar release
    // konkuren target/bukti sama adalah retry tuple yang sama.
    static $paidAt = null;
    if ($paidAt === null) $paidAt = date('Y-m-d H:i:s', time() - 3600);
    $otherDb = $inst === 'v2' ? 'a85_wg_iso' : 'a85_v2_iso';
    return "require __DIR__ . '/paylist/containment_b.php';\n"
        . "echo json_encode(paylist_containment_b_release(\$db, $logId, $pid, " . var_export($actor, true) . ", " . var_export($bukti, true) . ", '$paidAt', '$pel', 'gopay'));\n";
}
function releaseCli($inst, $logId, $pid, $actor, $bukti, $pel) {
    return cliSnippet($inst, releaseCode($logId, $pid, $actor, $bukti, $pel, $inst));
}
function applyCli($inst, $logId) {
    return cliSnippet($inst, "require __DIR__ . '/paylist/paylist_apply.php';\n"
        . "echo json_encode(paylist_apply_payment(\$db, $logId));");
}
function spawnPhp($inst, $code) {
    global $instances;
    $tree = $instances[$inst]['tree'];
    $file = $tree . '/a83-par-' . uniqid('', true) . '.php';
    file_put_contents($file, $code);
    $p = proc_open(['php', $file], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    return [$p, $pipes, $file];
}
function collectPhp($h) {
    [$p, $pipes, $file] = $h;
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($p); @unlink($file);
    return trim($out . $err);
}
function postCode($inst, $dedupe, $amount, $title, $text) {
    global $instances, $secret;
    $port = $instances[$inst]['port'];
    $payload = json_encode(['type' => 'payment', 'device' => 'AUDIT83', 'pkg' => 'com.gojek.gopaymerchant',
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text, 'amount' => $amount,
        'notif_time' => '2026-12-17 22:00:00']);
    return "<?php\n\$body = " . var_export($payload, true) . ";\n"
        . "\$req = \"POST /paylist/notify.php HTTP/1.1\\r\\nHost: 127.0.0.1\\r\\nContent-Type: application/json\\r\\nX-QRIS-Secret: \" . " . var_export($secret, true) . " . \"\\r\\nContent-Length: \" . strlen(\$body) . \"\\r\\nConnection: close\\r\\n\\r\\n\" . \$body;\n"
        . "\$s = fsockopen('127.0.0.1', $port, \$e, \$es, 5); fwrite(\$s, \$req); \$raw=''; stream_set_timeout(\$s, 15);\n"
        . "while (!feof(\$s)) { \$c = fread(\$s, 8192); if (\$c === false || \$c === '') break; \$raw .= \$c; } fclose(\$s);\n"
        . "preg_match('#^HTTP/1\\.[01] (\\d+)#', \$raw, \$m); echo (\$m[1] ?? '0') . ' ' . substr(\$raw, strpos(\$raw, \"\\r\\n\\r\\n\") + 4);\n";
}
function parallelPosts($inst, $dedupe, $amount, $title, $text, $n) {
    $hs = [];
    for ($i = 0; $i < $n; $i++) $hs[] = spawnPhp($inst, postCode($inst, $dedupe, $amount, $title, $text));
    $out = [];
    foreach ($hs as $h) {
        $line = collectPhp($h);
        $code = (int)substr($line, 0, 3);
        $out[] = [$code, json_decode(trim(substr($line, 4)), true), $line];
    }
    return $out;
}
function releasePhpCode($inst, $logId, $pid, $pel, $bukti) {
    return "<?php\nerror_reporting(E_ALL & ~E_DEPRECATED);\nrequire __DIR__ . '/db_config.php';\n\$db = \$conn;\n\$db->query(\"SET @paylist_writer_version = 2\");\n"
        . releaseCode($logId, $pid, 'audit83-operator', $bukti, $pel);
}
function parallelReleases($inst, $logId, $pid, $pel, $bukti, $n) {
    $hs = [];
    for ($i = 0; $i < $n; $i++) $hs[] = spawnPhp($inst, releasePhpCode($inst, $logId, $pid, $pel, $bukti));
    return array_map(fn($h) => collectPhp($h), $hs);
}
function parallelReleaseTargets($inst, $logId, $targets) {
    $hs = [];
    foreach ($targets as [$pid, $pel, $bukti]) $hs[] = spawnPhp($inst, releasePhpCode($inst, $logId, $pid, $pel, $bukti));
    return array_map(fn($h) => collectPhp($h), $hs);
}
function parallelDupRelease($inst, $dedupe, $amount, $title, $text, $logId, $pid, $pel) {
    $hs = [spawnPhp($inst, postCode($inst, $dedupe, $amount, $title, $text)),
           spawnPhp($inst, postCode($inst, $dedupe, $amount, $title, $text)),
           spawnPhp($inst, releasePhpCode($inst, $logId, $pid, $pel, 'AUDIT83-BUKTI-MIX'))];
    return array_map(fn($h) => collectPhp($h), $hs);
}
function queueListCli($inst, $limit, $offset) {
    global $instances;
    $tree = $instances[$inst]['tree'];
    [$rc, $out] = sh('cd ' . escapeshellarg($tree) . ' && php paylist/containment_release.php --list --limit=' . (int)$limit . ' --offset=' . (int)$offset);
    return $out;
}
function uiRender($inst, $page) {
    global $instances, $isoRoot;
    $db = $instances[$inst]['conn'];
    // Seed user admin sintetis iso (kolom NOT NULL tanpa default diisi generik).
    $cols = [];
    $r = $db->query("SHOW COLUMNS FROM users");
    while ($r && ($c = $r->fetch_assoc())) $cols[] = $c;
    $names = []; $vals = [];
    foreach ($cols as $c) {
        if (stripos((string)$c['Extra'], 'auto_increment') !== false) continue;
        $names[] = '`' . $c['Field'] . '`';
        if ($c['Field'] === 'username') $vals[] = "'audit83-operator'";
        elseif ($c['Field'] === 'role') $vals[] = "'super administrator'";
        elseif (preg_match("/^enum\('([^']*)'/", (string)$c['Type'], $em)) $vals[] = "'" . $db->real_escape_string($em[1]) . "'";
        elseif (preg_match('/int|decimal|float|double/', (string)$c['Type'])) $vals[] = '0';
        elseif (preg_match('/date|time/', (string)$c['Type'])) $vals[] = "'2026-01-01 00:00:00'";
        else $vals[] = "''";
    }
    $db->query("DELETE FROM users WHERE username='audit83-operator'");
    $db->query("INSERT INTO users (" . implode(',', $names) . ") VALUES (" . implode(',', $vals) . ")");
    $tree = $instances[$inst]['tree'];
    $sessFile = $tree . '/a83-sess.php';
    file_put_contents($sessFile, "<?php\nsession_save_path(" . var_export($isoRoot, true) . ");\nsession_id('a83b45sess');\nsession_start();\n\$_SESSION['username'] = 'audit83-operator';\nsession_write_close();\necho 'ok';\n");
    sh('php ' . escapeshellarg($sessFile)); @unlink($sessFile);
    $port = $instances[$inst]['port'];
    $s = fsockopen('127.0.0.1', $port, $e, $es, 5);
    if (!$s) return '';
    fwrite($s, "GET /payment/index.php?paylist_page=" . (int)$page . " HTTP/1.1\r\nHost: 127.0.0.1\r\nCookie: PHPSESSID=a83b45sess\r\nConnection: close\r\n\r\n");
    $raw = ''; stream_set_timeout($s, 15);
    while (!feof($s)) { $c = fread($s, 8192); if ($c === false || $c === '') break; $raw .= $c; }
    fclose($s);
    return $raw;
}
