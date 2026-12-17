<?php
// Audit84 C1-C3 harness HTTP/CLI terisolasi (staging/sintetis).
// Oracle yang sama dijalankan atas tree Audit83 (before: FAIL
// diharapkan pada asersi C1-C3) dan tree Audit84 (after: PASS).
// DB iso a85_wg_iso skema klon staging tanpa data; tree salinan
// /tmp/a85-c13-iso; php -S multiworker. Produksi tidak disentuh.
error_reporting(E_ALL & ~E_DEPRECATED);
$mode = $argv[1] ?? '';
$src = $argv[2] ?? '/tmp/a84-fix-html';
if (!in_array($mode, ['before', 'after'], true)) { fwrite(STDERR, "pakai: php audit84-harness.php before|after [srcHtml]\n"); exit(2); }
echo "AUDIT84-C13 mode=$mode src=$src waktu=" . date('c') . "\n";
require $src . '/db_config.php';
foreach (['DB_HOST','DB_USERNAME','DB_PASSWORD','DB_NAME'] as $c) if (!defined($c)) { echo "ABORT konstanta $c tidak ada\n"; exit(2); }
if (stripos(DB_NAME, 'staging') === false) { echo "ABORT DB sumber bukan staging\n"; exit(2); }
$admin = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD);
if ($admin->connect_error) { echo "ABORT koneksi admin\n"; exit(2); }
$admin->query("SET @paylist_writer_version = 2");
$pass = 0; $fail = 0; $procs = [];
function ck($l, $c, $extra = '') { global $pass, $fail; if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }
function esc($db, $v) { return $db->real_escape_string((string)$v); }

$isoRoot = '/tmp/a85-c13-iso'; $dbn = 'a85_wg_iso'; $port = 18284;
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
 'actors'=>['operator'=>'a84-operator','backup'=>'audit85-backup'],'active_role'=>'operator',
 'billings'=>[
  'wg'=>['schema'=>'a85_wg_iso','server_id'=>$a85sid,'hostname'=>$a85hn,'other'=>'v2',
    'ro'=>['host'=>DB_HOST,'port'=>3306,'user'=>DB_USERNAME,'password'=>DB_PASSWORD]],
  'v2'=>['schema'=>'a85_v2_iso','server_id'=>$a85sid,'hostname'=>$a85hn,'other'=>'wg',
    'ro'=>['host'=>DB_HOST,'port'=>3306,'user'=>DB_USERNAME,'password'=>DB_PASSWORD]]]];
file_put_contents($isoRoot.'/paylist-release-authority.json', json_encode($a85cfg));
chmod($isoRoot.'/paylist-release-authority.json', 0600);
$secret = 'AUDIT84-fixture-secret';
$tables = [];
$r = $admin->query("SHOW TABLES FROM `" . DB_NAME . "`");
while ($row = $r->fetch_array()) $tables[] = $row[0];
try { $admin->query("CREATE DATABASE IF NOT EXISTS `$dbn`"); } catch (Throwable $e) {}
if (!$admin->select_db($dbn)) { echo "ABORT DB iso $dbn tidak ada/tidak tergrant (jalankan via runner)\n"; exit(2); }
$admin->query("SET FOREIGN_KEY_CHECKS=0");
$ex = $admin->query("SHOW TABLES");
while ($ex && ($row = $ex->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row[0]}`");
foreach ($tables as $t) {
    $cr = $admin->query("SHOW CREATE TABLE `" . DB_NAME . "`.`$t`");
    $row = $cr ? $cr->fetch_assoc() : null;
    $ddl = $row['Create Table'] ?? ($row['Create View'] ?? null);
    if ($ddl === null) continue;
    $ddl = preg_replace('/^CREATE TABLE/', 'CREATE TABLE IF NOT EXISTS', $ddl);
    if (!$admin->query($ddl)) echo "WARN ddl $t: " . $admin->error . "\n";
}
$admin->query("SET FOREIGN_KEY_CHECKS=1");
// Audit84 integrasi: DB billing lain iso (kosong, skema klon)
// agar gerbang cross-db C4 pada releaseCli teruji apa adanya.
try { $admin->query("CREATE DATABASE IF NOT EXISTS `a85_v2_iso`"); } catch (Throwable $e) {}
if ($admin->select_db('a85_v2_iso')) {
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    $ex2 = $admin->query("SHOW TABLES");
    while ($ex2 && ($row2 = $ex2->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row2[0]}`");
    foreach ($tables as $t) {
        $cr2 = $admin->query("SHOW CREATE TABLE `" . DB_NAME . "`.`$t`");
        $row2 = $cr2 ? $cr2->fetch_assoc() : null;
        $ddl2 = $row2['Create Table'] ?? ($row2['Create View'] ?? null);
        if ($ddl2 === null) continue;
        $ddl2 = preg_replace('/^CREATE TABLE/', 'CREATE TABLE IF NOT EXISTS', $ddl2);
        $admin->query($ddl2);
    }
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
    $admin->select_db($dbn);
}
$tree = "$isoRoot/wg";
sh('mkdir -p ' . escapeshellarg($tree));
sh('cp -a ' . escapeshellarg("$src/paylist") . ' ' . escapeshellarg("$tree/"));
sh('cp -a ' . escapeshellarg("$src/payment") . ' ' . escapeshellarg("$tree/"));
sh('mkdir -p ' . escapeshellarg("$tree/finance"));
sh('cp -a ' . escapeshellarg("$src/finance/manual_in.php") . ' ' . escapeshellarg("$tree/finance/manual_in.php"));
sh('rm -f ' . escapeshellarg("$tree/paylist/C2_FENCE"));
$cfgPhp = "<?php\ndate_default_timezone_set('Asia/Jakarta');\n"
    . "define('DB_HOST', " . var_export(DB_HOST, true) . ");\n"
    . "define('DB_USERNAME', " . var_export(DB_USERNAME, true) . ");\n"
    . "define('DB_PASSWORD', " . var_export(DB_PASSWORD, true) . ");\n"
    . "define('DB_NAME', " . var_export($dbn, true) . ");\n"
    . "\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);\n"
    . "if (\$conn->connect_error) { die('db iso gagal'); }\n";
file_put_contents("$tree/db_config.php", $cfgPhp); chmod("$tree/db_config.php", 0600);
file_put_contents("$tree/a84-session.php", "<?php session_start(); \$_SESSION['username']='a84-operator'; \$_SESSION['csrf_token']='a84-csrf-token'; echo json_encode(['ok'=>true]);");
// Helper iso saja: containment quarantine + apply-lock exact.
file_put_contents("$tree/a84-helper.php", <<<'PHP'
<?php
require __DIR__ . '/db_config.php';
require __DIR__ . '/paylist/paylist_match.php';
require __DIR__ . '/paylist/containment_b.php';
require __DIR__ . '/paylist/paylist_apply.php';
$cmd = $argv[1] ?? '';
if ($cmd === 'quarantine') {
    $ok = paylist_containment_b_quarantine($conn, (int)$argv[2], 'audit84-harness');
    echo json_encode(['ok' => $ok]) . "\n"; exit($ok ? 0 : 1);
}
if ($cmd === 'lock-exact') {
    $conn->begin_transaction();
    try {
        $row = paylist_apply_lock_log_exact($conn, (int)$argv[2], (int)$argv[3], (string)$argv[4]);
        $conn->rollback();
        echo json_encode(['ok' => true, 'row' => $row]) . "\n"; exit(0);
    } catch (Throwable $e) {
        $conn->rollback();
        echo json_encode(['ok' => false, 'note' => $e->getMessage()]) . "\n"; exit(1);
    }
}
echo json_encode(['ok' => false, 'note' => 'cmd tidak dikenal']) . "\n"; exit(2);
PHP);
$db = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, $dbn);
$db->query("SET @paylist_writer_version = 2");
$db->query("INSERT INTO paylist_config (secret_hash) VALUES ('" . hash('sha256', $secret) . "')");
foreach ([918, 919, 920] as $id)
    $db->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'AUDIT84','synthetic',NULL,'','',NULL,'AUDIT84-SEED-$id','logged','{}')");
function insertDynamic($db, $table, $vals) {
    $cols = []; $cr = $db->query("SHOW COLUMNS FROM `$table`");
    while ($cr && ($row = $cr->fetch_assoc())) $cols[] = $row;
    $known = array_column($cols, 'Field');
    $vals = array_intersect_key($vals, array_flip($known));
    foreach ($cols as $c) {
        if (isset($vals[$c['Field']]) || $c['Null'] === 'YES' || $c['Default'] !== null || stripos((string)$c['Extra'], 'auto_increment') !== false) continue;
        $vals[$c['Field']] = preg_match('/int|decimal|float|double/', (string)$c['Type']) ? 0 : '';
    }
    $names = implode(',', array_keys($vals));
    $ph = implode(',', array_fill(0, count($vals), '?'));
    try { $st = $db->prepare("INSERT INTO `$table` ($names) VALUES ($ph)"); }
    catch (Throwable $e) { echo "WARN insertDynamic $table: " . $e->getMessage() . "\n"; return false; }
    $types = ''; $args = [];
    foreach ($vals as $v) { $types .= is_int($v) ? 'i' : 's'; $args[] = $v; }
    $st->bind_param($types, ...$args); $ok = $st->execute(); $err = $st->error; $st->close();
    if (!$ok) echo "WARN insertDynamic $table: $err\n";
    return $ok;
}
insertDynamic($db, 'users', ['username' => 'a84-operator', 'role' => 'administrator']);
insertDynamic($db, 'router', ['router' => 'AUDIT84-FAKE', 'nama_router' => 'AUDIT84-FAKE']);
try { $db->query("INSERT INTO poin_status (status_pembayaran,poin) VALUES ('UNPAID',10),('PAID',0),('ISOLIR',5)"); } catch (Throwable $e) {}
echo "iso db=$dbn tree=$tree tabel=" . qn($db, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='$dbn'") . "\n";
[$rc, $man] = sh('cd ' . escapeshellarg($tree) . ' && sha256sum paylist/containment_b.php paylist/containment_release.php paylist/first_delivery_guard.php paylist/notify.php paylist/paylist_apply.php paylist/paylist_match.php paylist/paylist_rematch.php finance/manual_in.php');
echo "manifest-iso:\n$man\n";

// Server multiworker nyata.
$log = "$isoRoot/server.log";
$p = proc_open('PHP_CLI_SERVER_WORKERS=8 exec php -d session.save_path=' . escapeshellarg($isoRoot)
    . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($tree),
    [['pipe','r'],['file',$log,'a'],['file',$log,'a']], $pipes);
$procs[] = $p;
$ok = false;
for ($i = 0; $i < 50; $i++) { $s = @fsockopen('127.0.0.1', $port, $e, $es, 0.2); if ($s) { fclose($s); $ok = true; break; } usleep(100000); }
ck("server SAPI multiworker :$port hidup", $ok);

function httpStart($path, $body, $headers, $method = 'POST') {
    global $port;
    $req = "$method $path HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n";
    foreach ($headers as $h) $req .= $h . "\r\n";
    $req .= "\r\n" . $body;
    $s = fsockopen('127.0.0.1', $port, $e, $es, 5);
    if (!$s) return null;
    fwrite($s, $req);
    stream_set_blocking($s, false);
    return $s;
}
function httpPoll($s) {
    if (!$s) return [true, ''];
    $chunk = fread($s, 8192);
    return [feof($s), $chunk === false ? '' : $chunk];
}
function httpFinish($s, $prefix = '') {
    if (!$s) return [0, null, 'connect gagal', ''];
    stream_set_blocking($s, true); stream_set_timeout($s, 20);
    $raw = $prefix;
    while (!feof($s)) { $chunk = fread($s, 8192); if ($chunk === false || $chunk === '') break; $raw .= $chunk; }
    fclose($s);
    $code = 0; if (preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m)) $code = (int)$m[1];
    $pos = strpos($raw, "\r\n\r\n");
    $head = $pos === false ? '' : substr($raw, 0, $pos);
    $b = $pos === false ? '' : substr($raw, $pos + 4);
    // php -S bisa chunked untuk sebagian endpoint; kupas chunk bila perlu.
    if (stripos($head, 'transfer-encoding: chunked') !== false) {
        $out = ''; $rest = $b;
        while (preg_match('/^([0-9a-fA-F]+)\r\n/', $rest, $m)) {
            $len = hexdec($m[1]); if ($len === 0) break;
            $out .= substr($rest, strlen($m[0]), $len);
            $rest = substr($rest, strlen($m[0]) + $len + 2);
        }
        if ($out !== '') $b = $out;
    }
    return [$code, json_decode($b, true), substr($b, 0, 600), $head];
}
function httpRaw($path, $body, $headers, $method = 'POST', $drop = false) {
    $s = httpStart($path, $body, $headers, $method);
    if (!$s) return [0, null, 'connect gagal', ''];
    if ($drop) { usleep(1500000); fclose($s); return [0, null, 'response-loss', '']; }
    return httpFinish($s);
}
$notifTime = date('Y-m-d H:i:s', time() - 60);
function notifyPayload($dedupe, $amount, $title, $text, $over = []) {
    global $notifTime;
    return array_merge(['type' => 'payment', 'device' => 'AUDIT84', 'pkg' => 'com.gojek.gopaymerchant',
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
        'amount' => $amount, 'notif_time' => $notifTime], $over);
}
function notifyPost($dedupe, $amount, $title, $text, $over = [], $drop = false) {
    global $secret;
    return httpRaw('/paylist/notify.php', json_encode(notifyPayload($dedupe, $amount, $title, $text, $over)),
        ['Content-Type: application/json', "X-QRIS-Secret: $secret"], 'POST', $drop);
}
function notifyStart($dedupe, $amount, $title, $text) {
    global $secret;
    return httpStart('/paylist/notify.php', json_encode(notifyPayload($dedupe, $amount, $title, $text)),
        ['Content-Type: application/json', "X-QRIS-Secret: $secret"]);
}
$r = httpRaw('/a84-session.php', '', [], 'GET');
preg_match('/PHPSESSID=([^;]+)/', $r[3], $mm);
$cookie = 'PHPSESSID=' . ($mm[1] ?? '');
ck('sesi operator HTTP terbentuk', ($mm[1] ?? '') !== '', 'http=' . $r[0]);
function releaseFields($action, $logId, $pid, $bukti, $provider, $paidAt) {
    $fields = ['action' => $action, 'log_id' => $logId, 'payment_id' => $pid, 'bukti' => $bukti, 'csrf_token' => 'a84-csrf-token'];
    if ($provider !== null) $fields['provider'] = $provider;
    if ($paidAt !== null) $fields['paid_at'] = $paidAt;
    return $fields;
}
function releaseHttp($action, $logId, $pid, $bukti, $provider, $paidAt, $drop = false) {
    global $cookie;
    return httpRaw('/paylist/paylist_rematch.php', http_build_query(releaseFields($action, $logId, $pid, $bukti, $provider, $paidAt)),
        ['Content-Type: application/x-www-form-urlencoded', "Cookie: $cookie"], 'POST', $drop);
}
function releaseStart($action, $logId, $pid, $bukti, $provider, $paidAt) {
    global $cookie;
    return httpStart('/paylist/paylist_rematch.php', http_build_query(releaseFields($action, $logId, $pid, $bukti, $provider, $paidAt)),
        ['Content-Type: application/x-www-form-urlencoded', "Cookie: $cookie"]);
}
function cliCmd($logId, $pid, $actor, $bukti, $paidAt, $pel, $provider) {
    global $tree;
    $cmd = 'php ' . escapeshellarg("$tree/paylist/containment_release.php")
        . ' --log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=' . escapeshellarg($actor) . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAt) . ' --target=' . escapeshellarg((string)$pel);
    if ($provider !== null) $cmd .= ' --provider=' . escapeshellarg($provider);
    return $cmd;
}
function releaseCli($logId, $pid, $actor, $bukti, $paidAt, $pel, $provider) {
    [$rc, $out] = sh(cliCmd($logId, $pid, $actor, $bukti, $paidAt, $pel, $provider));
    $j = json_decode(trim($out), true);
    return [$rc, is_array($j) ? $j : ['ok' => false, 'applied' => false, 'note' => 'cli rc=' . $rc . ' out=' . substr($out, 0, 300)]];
}
function cliStart($logId, $pid, $actor, $bukti, $paidAt, $pel, $provider) {
    $p = proc_open(cliCmd($logId, $pid, $actor, $bukti, $paidAt, $pel, $provider),
        [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    return [$p, $pipes];
}
function cliFinish($h) {
    [$p, $pipes] = $h;
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
    $rc = proc_close($p);
    $j = json_decode(trim($out), true);
    return [$rc, is_array($j) ? $j : ['ok' => false, 'applied' => false, 'note' => trim($out . ' ' . $err)]];
}
function manualHttp($pid, $opKey) {
    global $cookie;
    return httpRaw('/finance/manual_in.php', http_build_query(['payment_id' => $pid, 'operation_key' => $opKey, 'csrf_token' => 'a84-csrf-token']),
        ['Content-Type: application/x-www-form-urlencoded', "Cookie: $cookie"]);
}
$pelSeq = 999999840; $baseSeq = 120000;
function fixture($kode = 781, $status = 'UNPAID', $base = null, $waktu = '2026-12-01 00:00:00') {
    global $db, $pelSeq, $baseSeq;
    $pel = ++$pelSeq;
    if ($base === null) { $baseSeq += 1000; $base = $baseSeq; }
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT84 Test','AUDIT84-Profile','audit84-$pel@example.invalid','6280000000004','audit84-$pel',$base,CURDATE(),'AUDIT84-fixture',0,'UNPAID',7,'AUDIT84-FAKE','5')");
    $idtrx = 'AUDIT84-' . $pel;
    $exp = $status === 'EXPIRED' ? "'" . gmdate('Y-m-d H:i:s', time() - 86400) . "'" : 'NULL';
    $deadline = $status === 'EXPIRED' ? "'" . gmdate('Y-m-d H:i:s', time() + 29 * 86400) . "'" : 'NULL';
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu,expired_at,merchant_id_snapshot,retention_deadline_utc) VALUES ('$idtrx',$pel,'AUDIT84 Test','AUDIT84-Profile',$base,'$status',$kode,'$waktu',$exp,'__default__',$deadline)");
    $pid = (int)$db->insert_id;
    try { $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','$waktu')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount, $base, $idtrx];
}
function paymentFor($pel, $base, $kode = 781, $status = 'UNPAID', $waktu = '2026-12-02 00:00:00') {
    global $db;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    $idtrx = 'AUDIT84-' . $pel . '-' . bin2hex(random_bytes(3));
    $exp = $status === 'EXPIRED' ? "'" . gmdate('Y-m-d H:i:s', time() - 86400) . "'" : 'NULL';
    $deadline = $status === 'EXPIRED' ? "'" . gmdate('Y-m-d H:i:s', time() + 29 * 86400) . "'" : 'NULL';
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu,expired_at,merchant_id_snapshot,retention_deadline_utc) VALUES ('$idtrx',$pel,'AUDIT84 Test','AUDIT84-Profile',$base,'$status',$kode,'$waktu',$exp,'__default__',$deadline)");
    $pid = (int)$db->insert_id;
    try { $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','$waktu')"); } catch (Throwable $e) {}
    return [$pid, $amount, $idtrx];
}
function fin($pel, $pid) {
    global $db;
    $p = q1($db, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($db, "SELECT poin,masa_aktif,status_pembayaran FROM pelanggan WHERE id_pelanggan=$pel");
    $out = 0;
    foreach (['paylist_effect_outbox','paylist_alert_outbox'] as $t) $out += qn($db, "SELECT COUNT(*) n FROM $t");
    return ['pay_status' => $p['status'] ?? '?', 'pemasukan' => qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1), 'outbox' => $out];
}
function logRow($dedupe) {
    global $db;
    $st = $db->prepare("SELECT id,amount,match_status,matched_id_payment,matched_id_pelanggan,applied_at,spent_of_log_id,apply_note FROM paylist_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function bindCounts($logId) {
    global $db; $logId = (int)$logId;
    return ['evidence' => qn($db, "SELECT COUNT(*) n FROM paylist_evidence_bindings WHERE log_id=$logId"),
        'release' => qn($db, "SELECT COUNT(*) n FROM paylist_manual_releases WHERE log_id=$logId"),
        'ops' => qn($db, "SELECT COUNT(*) n FROM paylist_manual_operations WHERE payment_id IN (SELECT matched_id_payment FROM paylist_log WHERE id=$logId) AND result_json LIKE '%paylist-release84%'"),
        'spent' => qn($db, "SELECT COUNT(*) n FROM paylist_spent_claims WHERE log_id=$logId"),
        'event' => qn($db, "SELECT COUNT(*) n FROM paylist_event_claims WHERE log_id=$logId")];
}
function quarantineNotify($dedupe, $amt) {
    $r = notifyPost($dedupe, $amt, 'GoPay Merchant', 'Rp' . number_format($amt, 0, ',', '.') . ' di Intermedia Network Solution.');
    return [$r, logRow($dedupe)];
}
function failTriggerOn($idtrx) {
    global $db;
    $db->query("DROP TRIGGER IF EXISTS a84_fail_pemasukan");
    $db->query("DROP TRIGGER IF EXISTS a84_fail_hotspot");
    $it = esc($db, $idtrx);
    $db->query("CREATE TRIGGER a84_fail_pemasukan BEFORE INSERT ON pemasukan FOR EACH ROW BEGIN IF NEW.idtrx = '$it' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit84 injected pemasukan failure'; END IF; END");
    $db->query("CREATE TRIGGER a84_fail_hotspot BEFORE INSERT ON pemasukan_hotspot FOR EACH ROW BEGIN IF NEW.idtrx = '$it' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit84 injected hotspot failure'; END IF; END");
}
function dropFailTriggers() { global $db; $db->query("DROP TRIGGER IF EXISTS a84_fail_pemasukan"); $db->query("DROP TRIGGER IF EXISTS a84_fail_hotspot"); }
$paidAt = date('Y-m-d H:i:s', time() - 180);
$paidAt2 = date('Y-m-d H:i:s', time() - 120);

// ================= C2 nominal null =================
$r = notifyPost('A84-C2-NULL', null, 'GoPay Merchant', 'tanpa nominal audit84', [], true);
usleep(300000);
$row = logRow('A84-C2-NULL');
$r2 = notifyPost('A84-C2-NULL', null, 'GoPay Merchant', 'tanpa nominal audit84');
$row2 = logRow('A84-C2-NULL');
ck('C2 nominal null response-loss retry stabil 200 ambiguous route_hold persis',
    $r2[0] === 200 && ($r2[1]['match']['status'] ?? '') === 'ambiguous' && !empty($r2[1]['match']['route_hold'])
    && $row2 && $row2['match_status'] === 'ambiguous' && $row2['amount'] === null
    && $row2['matched_id_payment'] === null && $row2['matched_id_pelanggan'] === null
    && strpos((string)$row2['apply_note'], 'audit83 route-hold') === 0, json_encode($r2[1]));
foreach ([
    ['nominal 0', ['amount' => 0]], ['nominal positif', ['amount' => 123456]],
    ['title beda', ['title' => 'Lain']], ['text beda', ['text' => 'lain']],
    ['device beda', ['device' => 'LAIN']], ['pkg beda', ['pkg' => 'com.lain']],
    ['notif_time beda', ['notif_time' => date('Y-m-d H:i:s', time() - 3600)]],
    ['type beda', ['type' => 'heartbeat']],
] as [$label, $over]) {
    $rr = notifyPost('A84-C2-NULL', $over['amount'] ?? null, $over['title'] ?? 'GoPay Merchant', $over['text'] ?? 'tanpa nominal audit84', $over);
    $rw = logRow('A84-C2-NULL');
    ck("C2 duplikat mismatch $label 500 state utuh tidak forward",
        $rr[0] === 500 && $rw['match_status'] === 'ambiguous' && $rw['amount'] === null
        && $rw['apply_note'] === $row2['apply_note'], 'http=' . $rr[0] . ' ' . $rr[2]);
}
$r3 = notifyPost('A84-C2-NULL', null, 'GoPay Merchant', 'tanpa nominal audit84');
ck('C2 retry persis sesudah mismatch tetap 200 ambiguous', $r3[0] === 200 && ($r3[1]['match']['status'] ?? '') === 'ambiguous');

// ================= C1 no-rebind semua jalur =================
[$pelA, $pidA, $amt, $baseA, $idtrxA] = fixture();
[$r, $row] = quarantineNotify('A84-C1-MAIN', $amt);
$lid = (int)$row['id'];
ck('C1 fixture karantina terikat A', $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)$row['matched_id_payment'] === $pidA && (string)$row['matched_id_pelanggan'] === (string)$pelA, json_encode($row));
// Kandidat B nominal sama lahir kemudian (pelanggan lain).
[$pelB, $pidB] = [++$pelSeq, 0];
$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pelB,'AUDIT84 B','AUDIT84-Profile','audit84-$pelB@example.invalid','6280000000005','audit84-$pelB',$baseA,CURDATE(),'AUDIT84-fixture',0,'UNPAID',7,'AUDIT84-FAKE','5')");
[$pidB, $amtB, $idtrxB] = paymentFor($pelB, $baseA, 781, 'UNPAID', '2026-12-03 00:00:00');
$fA0 = fin($pelA, $pidA); $fB0 = fin($pelB, $pidB); $bc0 = bindCounts($lid);
foreach (['manual-release', 'forcematch'] as $action) {
    $rr = releaseHttp($action, $lid, $pidB, 'A84-C1-B-' . strtoupper($action), 'gopay', $paidAt);
    $rw = logRow('A84-C1-MAIN');
    ck("C1 HTTP $action ke B ditolak no-rebind nol efek",
        empty($rr[1]['ok']) && empty($rr[1]['applied']) && (int)$rw['matched_id_payment'] === $pidA
        && (string)$rw['matched_id_pelanggan'] === (string)$pelA && fin($pelA, $pidA) === $fA0 && fin($pelB, $pidB) === $fB0
        && bindCounts($lid) === $bc0, $rr[2]);
}
[$rc, $j] = releaseCli($lid, $pidB, 'a84-operator', 'A84-C1-B-CLI', $paidAt, $pelB, 'gopay');
$rw = logRow('A84-C1-MAIN');
ck('C1 CLI containment ke B ditolak no-rebind nol efek', $rc === 1 && empty($j['ok'])
    && (int)$rw['matched_id_payment'] === $pidA && fin($pelB, $pidB) === $fB0 && bindCounts($lid) === $bc0, json_encode($j));
// Reservasi A dengan injeksi gagal pemasukan: tuple reserved,
// containment quarantine tidak menimpa, duplikat ack ambiguous.
failTriggerOn($idtrxA);
$rr = releaseHttp('manual-release', $lid, $pidA, 'A84-C1-A-REF', 'gopay', $paidAt);
$rowR = logRow('A84-C1-MAIN');
ck('C3 injeksi gagal pemasukan: reservasi tuple A tanpa kredit',
    empty($rr[1]['applied']) && $rowR['match_status'] === 'matched' && (int)$rowR['matched_id_payment'] === $pidA
    && strpos((string)$rowR['apply_note'], 'release84 ') === 0 && fin($pelA, $pidA)['pemasukan'] === 0, $rr[2] . ' note=' . $rowR['apply_note']);
[$rc, $out] = sh('php ' . escapeshellarg("$tree/a84-helper.php") . ' quarantine ' . $lid);
$rowQ = logRow('A84-C1-MAIN');
ck('C1 containment quarantine tidak menimpa tuple reserved',
    $rowQ['apply_note'] === $rowR['apply_note'] && (int)$rowQ['matched_id_payment'] === $pidA
    && $rowQ['match_status'] === 'matched', "rc=$rc out=$out");
$rd = notifyPost('A84-C1-MAIN', $amt, 'GoPay Merchant', 'Rp' . number_format($amt, 0, ',', '.') . ' di Intermedia Network Solution.');
ck('C2 duplikat persis operator reserved ack ambiguous body persis',
    $rd[0] === 200 && ($rd[1]['match']['status'] ?? '') === 'ambiguous' && fin($pelA, $pidA)['pemasukan'] === 0, json_encode($rd[1]));
// Apply-lock customer mismatch.
[$rc, $out] = sh('php ' . escapeshellarg("$tree/a84-helper.php") . ' lock-exact ' . $lid . ' ' . $pidA . ' ' . $pelB);
ck('C1 apply lock customer mismatch ditolak', $rc === 1 && strpos($out, '"ok":false') !== false, $out);
dropFailTriggers();
$rr = releaseHttp('manual-release', $lid, $pidA, 'A84-C1-A-REF', 'gopay', $paidAt);
$fA = fin($pelA, $pidA); $rowA = logRow('A84-C1-MAIN');
ck('C1/C3 release A tuple sama recovery tepat sekali catatan tuple persis',
    !empty($rr[1]['ok']) && !empty($rr[1]['applied']) && $fA['pay_status'] === 'PAID' && $fA['pemasukan'] === 1
    && $fA['masa'] === 35 && $fA['poin'] === 17 && $rowA['apply_note'] === $rowR['apply_note'], $rr[2]);
$rr = releaseHttp('manual-release', $lid, $pidB, 'A84-C1-A-REF', 'gopay', $paidAt);
ck('C1 retry applied ke B ditolak nol kredit kedua', empty($rr[1]['ok']) && fin($pelB, $pidB)['pemasukan'] === 0 && fin($pelB, $pidB)['pay_status'] === 'UNPAID' && fin($pelA, $pidA)['pemasukan'] === 1, $rr[2]);
$rd = notifyPost('A84-C1-MAIN', $amt, 'GoPay Merchant', 'Rp' . number_format($amt, 0, ',', '.') . ' di Intermedia Network Solution.');
ck('C2 duplikat persis applied settled ack matched body persis',
    $rd[0] === 200 && ($rd[1]['match']['status'] ?? '') === 'matched' && fin($pelA, $pidA)['pemasukan'] === 1, json_encode($rd[1]));
// Manual sesudah QRIS settled: invoice sama + invoice lain nominal sama.
$rm = manualHttp($pidA, 'a84-manual-after-qris-same');
ck('C3 manual_in invoice sama sesudah QRIS 409 nol kredit kedua', $rm[0] === 409 && fin($pelA, $pidA)['pemasukan'] === 1, $rm[2]);
[$pidA2] = paymentFor($pelA, $baseA, 781, 'UNPAID', '2026-12-04 00:00:00');
$rm = manualHttp($pidA2, 'a84-manual-after-qris-other');
ck('C3 manual_in invoice lain nominal sama segera 409', $rm[0] === 409 && fin($pelA, $pidA)['pemasukan'] === 1, $rm[2]);

// Resolve spent terikat A, B ditolak, A tepat sekali.
[$pelS, $pidS, $amtS, $baseS] = fixture();
$payloadS = json_encode(notifyPayload('A84-C1-RESOLVE', $amtS, 'GoPay Merchant', 'Rp' . number_format($amtS, 0, ',', '.') . ' di Intermedia Network Solution.'));
$db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,spent_of_log_id,apply_note,payload_json) VALUES ('AUDIT84','com.gojek.gopaymerchant',$amtS,'GoPay Merchant','Rp" . number_format($amtS, 0, ',', '.') . " di Intermedia Network Solution.','$notifTime','A84-C1-RESOLVE','ambiguous',$pelS,$pidS,918,'audit82 karantina first-delivery: 1 kandidat eligible tereservasi payment $pidS — pelepasan manual berbukti independen saja','" . esc($db, $payloadS) . "')");
$lidS = (int)$db->insert_id;
$pelSB = ++$pelSeq;
$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pelSB,'AUDIT84 SB','AUDIT84-Profile','audit84-$pelSB@example.invalid','6280000000006','audit84-$pelSB',$baseS,CURDATE(),'AUDIT84-fixture',0,'UNPAID',7,'AUDIT84-FAKE','5')");
[$pidSB] = paymentFor($pelSB, $baseS);
$rr = releaseHttp('resolve', $lidS, $pidSB, 'A84-RESOLVE-B', 'gopay', $paidAt);
$rw = logRow('A84-C1-RESOLVE');
ck('C1 HTTP resolve spent ke B ditolak no-rebind', empty($rr[1]['ok']) && (int)$rw['matched_id_payment'] === $pidS
    && fin($pelSB, $pidSB)['pemasukan'] === 0, $rr[2]);
$rr = releaseHttp('resolve', $lidS, $pidS, 'A84-RESOLVE-A', 'gopay', $paidAt);
ck('C1 HTTP resolve spent ke A tepat sekali', !empty($rr[1]['ok']) && !empty($rr[1]['applied'])
    && fin($pelS, $pidS)['pemasukan'] === 1, $rr[2]);

// ================= C2 keputusan rusak/tamper =================
[$pelT, $pidT, $amtT] = fixture();
[, $rowT] = quarantineNotify('A84-C2-TAMPER-BOUND', $amtT);
$db->query("UPDATE paylist_log SET apply_note='rusak-tamper' WHERE id=" . (int)$rowT['id']);
$rd1 = notifyPost('A84-C2-TAMPER-BOUND', $amtT, 'GoPay Merchant', 'Rp' . number_format($amtT, 0, ',', '.') . ' di Intermedia Network Solution.');
$rw1 = logRow('A84-C2-TAMPER-BOUND');
$rd2 = notifyPost('A84-C2-TAMPER-BOUND', $amtT, 'GoPay Merchant', 'Rp' . number_format($amtT, 0, ',', '.') . ' di Intermedia Network Solution.');
$rw2 = logRow('A84-C2-TAMPER-BOUND');
ck('C2 ambiguous bound note tamper diperbaiki persis sebelum ack 200',
    ($rd1[0] === 500 || ($rd1[0] === 200 && strpos((string)$rw1['apply_note'], 'audit82 karantina') === 0))
    && $rd2[0] === 200 && ($rd2[1]['match']['status'] ?? '') === 'ambiguous'
    && strpos((string)$rw2['apply_note'], 'audit82 karantina') === 0
    && (int)$rw2['matched_id_payment'] === $pidT && fin($pelT, $pidT)['pemasukan'] === 0,
    'http1=' . $rd1[0] . ' http2=' . $rd2[0] . ' note=' . $rw2['apply_note']);
// Ambigu >1 kandidat + route-hold positif 0 kandidat.
[$pelM1, $pidM1, $amtM, $baseM] = fixture();
$pelM2 = ++$pelSeq;
$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pelM2,'AUDIT84 M2','AUDIT84-Profile','audit84-$pelM2@example.invalid','6280000000007','audit84-$pelM2',$baseM,CURDATE(),'AUDIT84-fixture',0,'UNPAID',7,'AUDIT84-FAKE','5')");
paymentFor($pelM2, $baseM);
[$r, $rowM] = quarantineNotify('A84-C2-AMBIG2', $amtM);
$rd = notifyPost('A84-C2-AMBIG2', $amtM, 'GoPay Merchant', 'Rp' . number_format($amtM, 0, ',', '.') . ' di Intermedia Network Solution.');
ck('C2 duplikat ambigu >1 ack ambiguous body persis nol kredit',
    $rd[0] === 200 && ($rd[1]['match']['status'] ?? '') === 'ambiguous'
    && fin($pelM1, $pidM1)['pemasukan'] === 0, json_encode($rd[1]) . ' row=' . json_encode($rowM));
$amt0 = 987654;
$r = notifyPost('A84-C2-ROUTE0', $amt0, 'GoPay Merchant', 'Rp987.654 di Intermedia Network Solution.');
$row0 = logRow('A84-C2-ROUTE0');
$db->query("UPDATE paylist_log SET apply_note='rusak-unbound' WHERE id=" . (int)$row0['id']);
$rd1 = notifyPost('A84-C2-ROUTE0', $amt0, 'GoPay Merchant', 'Rp987.654 di Intermedia Network Solution.');
$rd2 = notifyPost('A84-C2-ROUTE0', $amt0, 'GoPay Merchant', 'Rp987.654 di Intermedia Network Solution.');
$rw0 = logRow('A84-C2-ROUTE0');
ck('C2 route-hold positif unbound note tamper direkonstruksi persis',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($rd1[0] === 500 || $rd1[0] === 200) && $rd2[0] === 200
    && ($rd2[1]['match']['status'] ?? '') === 'ambiguous' && $rw0['apply_note'] !== 'rusak-unbound'
    && $rw0['matched_id_payment'] === null, 'note=' . $rw0['apply_note']);
// Spent + pencairan duplikat persis.
$amtSp = 876543;
$payloadSp = json_encode(notifyPayload('A84-C2-SPENT', $amtSp, 'GoPay Merchant', 'Rp876.543 di Intermedia Network Solution.'));
$db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,spent_of_log_id,apply_note,payload_json) VALUES ('AUDIT84','com.gojek.gopaymerchant',$amtSp,'GoPay Merchant','Rp876.543 di Intermedia Network Solution.','$notifTime','A84-C2-SPENT','ambiguous',918,'repost dari pembayaran log #918 yang sudah terpakai — ditahan; periksa manual','" . esc($db, $payloadSp) . "')");
$rd = notifyPost('A84-C2-SPENT', $amtSp, 'GoPay Merchant', 'Rp876.543 di Intermedia Network Solution.');
ck('C2 duplikat spent persis ack ambiguous', $rd[0] === 200 && ($rd[1]['match']['status'] ?? '') === 'ambiguous', json_encode($rd[1]));
[$pelD, $pidD, $amtD] = fixture();
$r = notifyPost('A84-C2-DISB', $amtD, 'Saldo bertambah', 'Transfer masuk Rp' . number_format($amtD, 0, ',', '.') . ' ke saldo merchant Anda. Saldo dapat ditarik kapan saja.');
$rd = notifyPost('A84-C2-DISB', $amtD, 'Saldo bertambah', 'Transfer masuk Rp' . number_format($amtD, 0, ',', '.') . ' ke saldo merchant Anda. Saldo dapat ditarik kapan saja.');
ck('C2 duplikat pencairan persis ack ambiguous nol kredit',
    $r[0] === 200 && $rd[0] === 200 && ($rd[1]['match']['status'] ?? '') === 'ambiguous'
    && fin($pelD, $pidD)['pemasukan'] === 0, json_encode($rd[1]));
// Bentuk rusak: applied tanpa ikatan/ledger; ikatan parsial.
foreach ([
    ['APPLIED-NOBIND', "'matched',NULL,NULL,NOW(),'lunas via Paylist'"],
    ['PARTIAL-BIND', "'ambiguous',NULL,{$pidT},NULL,'audit82 karantina first-delivery: 1 kandidat'"],
] as [$suffix, $vals]) {
    $amtX = $suffix === 'APPLIED-NOBIND' ? 765432 : 765433;
    $textX = 'Rp' . number_format($amtX, 0, ',', '.') . ' di Intermedia Network Solution.';
    $payloadX = json_encode(notifyPayload('A84-C2-' . $suffix, $amtX, 'GoPay Merchant', $textX));
    $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,applied_at,apply_note,payload_json) VALUES ('AUDIT84','com.gojek.gopaymerchant',$amtX,'GoPay Merchant','" . esc($db, $textX) . "','$notifTime','A84-C2-$suffix',$vals,'" . esc($db, $payloadX) . "')");
    $rd = notifyPost('A84-C2-' . $suffix, $amtX, 'GoPay Merchant', $textX);
    ck("C2 bentuk rusak $suffix duplikat 500 tidak ack", $rd[0] === 500, 'http=' . $rd[0] . ' ' . $rd[2]);
}

// ================= C3 paid_at immutable =================
[$pelP, $pidP, $amtP] = fixture();
[, $rowP] = quarantineNotify('A84-C3-PAIDAT', $amtP);
$lidP = (int)$rowP['id'];
foreach ([
    ['masa depan +1d', date('Y-m-d H:i:s', time() + 1)],
    ['masa depan +300d', date('Y-m-d H:i:s', time() + 300)],
    ['format invalid', date('d-m-Y H:i:s', time() - 180)],
    ['zona suffix', date('Y-m-d H:i:s', time() - 180) . '+07:00'],
] as [$label, $pa]) {
    $rr = releaseHttp('manual-release', $lidP, $pidP, 'A84-PAIDAT-REF', 'gopay', $pa);
    ck("C3 paid_at $label ditolak nol ikatan/kredit", empty($rr[1]['ok']) && fin($pelP, $pidP)['pemasukan'] === 0
        && bindCounts($lidP)['release'] === 0, $rr[2]);
}
$rr = releaseHttp('manual-release', $lidP, $pidP, 'A84-PAIDAT-REF', 'gopay', $paidAt, true);
usleep(300000);
$rr2 = releaseHttp('manual-release', $lidP, $pidP, 'A84-PAIDAT-REF', 'gopay', $paidAt);
ck('C3 response-loss release retry tuple persis tepat sekali',
    !empty($rr2[1]['ok']) && fin($pelP, $pidP)['pemasukan'] === 1, $rr2[2]);
$rr = releaseHttp('manual-release', $lidP, $pidP, 'A84-PAIDAT-REF', 'gopay', $paidAt2);
ck('C3 retry paid_at beda ditolak nol kredit kedua', empty($rr[1]['ok']) && fin($pelP, $pidP)['pemasukan'] === 1, $rr[2]);
[$rc, $j] = releaseCli($lidP, $pidP, 'a84-operator', 'A84-PAIDAT-REF', $paidAt, $pelP + 999, 'gopay');
ck('C3 CLI applied retry target salah ditolak', $rc === 1 && empty($j['ok']) && fin($pelP, $pidP)['pemasukan'] === 1, json_encode($j));
[$rc, $j] = releaseCli($lidP, $pidP, 'a84-operator', 'A84-PAIDAT-REF', $paidAt, $pelP, 'gopay');
ck('C3 CLI applied retry target benar idempoten', $rc === 0 && !empty($j['ok']) && fin($pelP, $pidP)['pemasukan'] === 1, json_encode($j));

// Tuple tamper per komponen (reservasi via injeksi gagal).
function makeReserved($tag) {
    global $paidAt;
    [$pel, $pid, $amt, $base, $idtrx] = fixture();
    [, $row] = quarantineNotify('A84-C3-' . $tag, $amt);
    failTriggerOn($idtrx);
    $rr = releaseHttp('manual-release', (int)$row['id'], $pid, 'A84-' . $tag . '-REF', 'gopay', $paidAt);
    dropFailTriggers();
    return [$pel, $pid, $amt, $base, $idtrx, (int)$row['id'], logRow('A84-C3-' . $tag), $rr];
}
foreach (['TAMPER-JSON','TAMPER-HASH','TAMPER-NOTE','TAMPER-REL','TAMPER-BIND','TAMPER-LOGBIND','TAMPER-PAYTARGET'] as $tag) {
    [$pel, $pid, $amt, $base, $idtrx, $lid, $rowR] = makeReserved($tag);
    $reserved = strpos((string)$rowR['apply_note'], 'release84 ') === 0;
    if ($tag === 'TAMPER-JSON') {
        $op = q1($db, "SELECT operation_key_hash,result_json FROM paylist_manual_operations WHERE result_json LIKE '%\"log_id\":$lid%'");
        $doc = json_decode($op['result_json'], true); $doc['tuple']['actor'] = 'penyerang';
        $db->query("UPDATE paylist_manual_operations SET result_json='" . esc($db, json_encode($doc)) . "' WHERE operation_key_hash='" . esc($db, $op['operation_key_hash']) . "'");
    } elseif ($tag === 'TAMPER-HASH') {
        $db->query("UPDATE paylist_manual_operations SET result_json=REPLACE(result_json,'\"tuple_sha256\":\"','\"tuple_sha256\":\"0') WHERE result_json LIKE '%\"log_id\":$lid%'");
    } elseif ($tag === 'TAMPER-NOTE') {
        $db->query("UPDATE paylist_log SET apply_note='release84 rusak' WHERE id=$lid");
    } elseif ($tag === 'TAMPER-REL') {
        $db->query("UPDATE paylist_manual_releases SET provider='shopeepay' WHERE log_id=$lid");
    } elseif ($tag === 'TAMPER-BIND') {
        $db->query("UPDATE paylist_evidence_bindings SET target_id=target_id+100000 WHERE log_id=$lid");
    } elseif ($tag === 'TAMPER-LOGBIND') {
        $db->query("UPDATE paylist_log SET matched_id_pelanggan=matched_id_pelanggan+100000 WHERE id=$lid");
    } elseif ($tag === 'TAMPER-PAYTARGET') {
        $other = ++$pelSeq;
        $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($other,'AUDIT84 Other','AUDIT84-Profile','audit84-$other@example.invalid','6280000000008','audit84-$other',$base,CURDATE(),'AUDIT84-fixture',0,'UNPAID',7,'AUDIT84-FAKE','5')");
        $db->query("UPDATE payment SET id_pelanggan=$other WHERE id=$pid");
    }
    $rr = releaseHttp('manual-release', $lid, $pid, 'A84-' . $tag . '-REF', 'gopay', $paidAt);
    ck("C3 tuple $tag ditolak fail-closed nol kredit",
        $reserved && empty($rr[1]['ok']) && empty($rr[1]['applied']) && fin($pel, $pid)['pemasukan'] === 0, $rr[2]);
}
// Legacy manual_release tanpa tuple.
[$pelL, $pidL, $amtL] = fixture();
[, $rowL] = quarantineNotify('A84-C3-LEGACY', $amtL);
$lidL = (int)$rowL['id'];
$acct = q1($db, "SELECT account FROM paylist_manual_releases LIMIT 1")['account'] ?? 'warganet';
$db->query("INSERT INTO paylist_evidence_bindings (evidence_key,log_id,target_id,action,bound_by) VALUES ('A84-LEGACY-REF',$lidL,$pidL,'manual-release','a84-operator')");
$db->query("INSERT INTO paylist_manual_releases (account,log_id,payment_id,evidence_key,bound_by,provider,amount,action) VALUES ('" . esc($db, $acct) . "',$lidL,$pidL,'A84-LEGACY-REF','a84-operator','gopay',$amtL,'manual-release')");
$rr = releaseHttp('manual-release', $lidL, $pidL, 'A84-LEGACY-REF', 'gopay', $paidAt);
ck('C3 legacy binding tanpa tuple ditolak rekonsiliasi eksplisit',
    empty($rr[1]['ok']) && fin($pelL, $pidL)['pemasukan'] === 0, $rr[2]);

// ================= C3 already-paid =================
function insertLedger($pel, $idtrx, $tagihan, $tanggal, $layanan = 'AUDIT84-Profile', $tipe = 'manual') {
    global $db;
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('" . esc($db, $idtrx) . "',$pel,'AUDIT84 Test','" . esc($db, $layanan) . "','$tagihan','$tanggal','$tipe')");
    return (int)$db->insert_id;
}
function alreadyPaidCase($tag, $kind, $expectHold) {
    global $db, $paidAt;
    [$pel, $pid, $amt, $base] = fixture();
    [, $row] = quarantineNotify('A84-C3-AP-' . $tag, $amt);
    $lid = (int)$row['id'];
    if ($kind === 'unlinked-base') insertLedger($pel, 'A84-MAN-' . $tag, $base, '2026-12-05');
    elseif ($kind === 'split') insertLedger($pel, 'A84-MAN-' . $tag, intdiv($base, 2), '2026-12-05');
    elseif ($kind === 'expected') insertLedger($pel, 'A84-MAN-' . $tag, $amt, '2026-12-05');
    elseif ($kind === 'before-birth') insertLedger($pel, 'A84-MAN-' . $tag, $base, '2026-11-01');
    else {
        $status = ['other-unpaid' => 'UNPAID', 'other-pending' => 'PENDING', 'other-expired' => 'EXPIRED', 'other-paid' => 'PAID'][$kind];
        [$pid2, $amt2, $idtrx2] = paymentFor($pel, $base, 782, $status, '2026-11-15 00:00:00');
        insertLedger($pel, $idtrx2, $base, '2026-12-05');
    }
    $before = fin($pel, $pid)['pemasukan'];
    $rr = releaseHttp('manual-release', $lid, $pid, 'A84-AP-' . $tag . '-REF', 'gopay', $paidAt);
    $after = fin($pel, $pid);
    if ($expectHold) {
        ck("C3 already-paid $tag hold nol kredit QRIS", empty($rr[1]['ok']) && $after['pemasukan'] === $before
            && $after['pay_status'] === 'UNPAID', $rr[2]);
    } else {
        ck("C3 already-paid $tag bukan hold release tepat sekali", !empty($rr[1]['ok'])
            && $after['pemasukan'] === $before + 1 && $after['pay_status'] === 'PAID', $rr[2]);
    }
}
alreadyPaidCase('UNLINKED', 'unlinked-base', true);
alreadyPaidCase('SPLIT', 'split', true);
alreadyPaidCase('EXPECTED', 'expected', true);
alreadyPaidCase('OTHER-UNPAID', 'other-unpaid', true);
alreadyPaidCase('OTHER-PENDING', 'other-pending', true);
alreadyPaidCase('OTHER-EXPIRED', 'other-expired', true);
alreadyPaidCase('OTHER-PAID', 'other-paid', false);
alreadyPaidCase('BEFORE-BIRTH', 'before-birth', false);

// Ledger race: reservasi -> kredit manual baru -> apply ditolak.
[$pel, $pid, $amt, $base, $idtrx, $lid] = makeReserved('RACE-INJECT');
insertLedger($pel, 'A84-RACE-MANUAL-INJECT', $base, date('Y-m-d'));
$rr = releaseHttp('manual-release', $lid, $pid, 'A84-RACE-INJECT-REF', 'gopay', $paidAt);
$f = fin($pel, $pid);
ck('C3 race injeksi ledger sesudah reservasi apply ditolak nol kredit kedua',
    empty($rr[1]['ok']) && $f['pemasukan'] === 1 && $f['pay_status'] === 'UNPAID' && $f['masa'] === 5 && $f['poin'] === 7, $rr[2]);
// Reservasi -> manual_in invoice lain -> QRIS ditolak.
[$pel, $pid, $amt, $base, $idtrx, $lid] = makeReserved('RACE-MANOTHER');
[$pid2] = paymentFor($pel, $base, 781, 'UNPAID', '2026-12-04 00:00:00');
$rm = manualHttp($pid2, 'a84-race-manual-other');
$rr = releaseHttp('manual-release', $lid, $pid, 'A84-RACE-MANOTHER-REF', 'gopay', $paidAt);
$f = fin($pel, $pid);
ck('C3 race manual_in invoice lain sesudah reservasi QRIS nol kredit kedua',
    $rm[0] === 200 && empty($rr[1]['ok']) && $f['pemasukan'] === 1 && $f['pay_status'] === 'UNPAID',
    'manual=' . $rm[0] . ' ' . $rm[2] . ' release=' . $rr[2]);
// Reservasi -> manual_in invoice sama -> tepat satu kredit total.
[$pel, $pid, $amt, $base, $idtrx, $lid] = makeReserved('RACE-MANSAME');
$rm = manualHttp($pid, 'a84-race-manual-same');
$rr = releaseHttp('manual-release', $lid, $pid, 'A84-RACE-MANSAME-REF', 'gopay', $paidAt);
$f = fin($pel, $pid);
ck('C3 race manual_in invoice sama sesudah reservasi tepat satu kredit',
    $rm[0] === 200 && empty($rr[1]['ok']) && $f['pemasukan'] === 1 && $f['pay_status'] === 'PAID',
    'manual=' . $rm[0] . ' release=' . $rr[2]);

// ================= C3 topup tuple atomik =================
$phone = '6280000000099';
insertDynamic($db, 'mitra', ['no_hp' => $phone, 'nama_mitra' => 'AUDIT84 Mitra', 'saldo' => 10000, 'username' => 'a84-mitra']);
$baseTop = 50000; $kodeTop = 781;
$amtTop = $baseTop + (int)ceil($baseTop * 0.007) + $kodeTop;
$idtrxTop = 'AUDIT84-TOPUP-1';
$db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('$idtrxTop','$phone','AUDIT84 Mitra','TopUp-Saldo',$baseTop,'UNPAID',$kodeTop,'2026-12-01 00:00:00')");
$pidTop = (int)$db->insert_id;
try { $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidTop,$kodeTop,$amtTop,'alloc','2026-12-01 00:00:00')"); } catch (Throwable $e) {}
[, $rowTop] = quarantineNotify('A84-C3-TOPUP', $amtTop);
$lidTop = (int)$rowTop['id'];
failTriggerOn($idtrxTop);
$rr = releaseHttp('manual-release', $lidTop, $pidTop, 'A84-TOPUP-REF', 'gopay', $paidAt);
$rowTopR = logRow('A84-C3-TOPUP');
dropFailTriggers();
$rr2 = releaseHttp('manual-release', $lidTop, $pidTop, 'A84-TOPUP-REF', 'gopay', $paidAt);
$rowTopA = logRow('A84-C3-TOPUP');
$saldo = (int)q1($db, "SELECT saldo FROM mitra WHERE no_hp='$phone'")['saldo'];
$hot = qn($db, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='$idtrxTop'");
$hist = qn($db, "SELECT COUNT(*) n FROM saldo_history WHERE username='AUDIT84 Mitra'");
ck('C3 topup tuple note persis saldo/history/hotspot tepat sekali',
    strpos((string)$rowTopR['apply_note'], 'release84 ') === 0 && !empty($rr2[1]['ok'])
    && $rowTopA['apply_note'] === $rowTopR['apply_note'] && $saldo === 10000 + $baseTop && $hot === 1 && $hist === 1,
    $rr2[2] . " saldo=$saldo hot=$hot hist=$hist note=" . $rowTopA['apply_note']);
$rr = releaseHttp('manual-release', $lidTop, $pidTop, 'A84-TOPUP-REF', 'gopay', $paidAt);
$rrB = releaseHttp('manual-release', $lidTop, $pidTop, 'A84-TOPUP-REF-BEDA', 'gopay', $paidAt);
ck('C3 topup retry tuple sama idempoten tuple beda ditolak',
    !empty($rr[1]['ok']) && empty($rrB[1]['ok'])
    && (int)q1($db, "SELECT saldo FROM mitra WHERE no_hp='$phone'")['saldo'] === 10000 + $baseTop, $rrB[2]);

// ================= Konkurensi nyata barrier/multiworker =================
function lockWaits($db) {
    $n = 0; $states = [];
    try {
        $r = $db->query("SELECT COUNT(*) n FROM information_schema.innodb_lock_waits");
        if ($r) { $n += (int)$r->fetch_assoc()['n']; $states[] = 'innodb_lock_waits=' . $n; }
    } catch (Throwable $e) { $states[] = 'lock_waits_err'; }
    try {
        $r = $db->query("SELECT COUNT(*) n FROM information_schema.innodb_trx WHERE trx_state='LOCK WAIT'");
        if ($r) { $c = (int)$r->fetch_assoc()['n']; $n = max($n, $c); $states[] = 'trx_lock_wait=' . $c; }
    } catch (Throwable $e) { $states[] = 'trx_err'; }
    $r = $db->query("SHOW PROCESSLIST");
    while ($r && ($row = $r->fetch_assoc())) {
        $st = (string)($row['State'] ?? '');
        if (stripos($st, 'lock') !== false || stripos($st, 'Waiting') !== false) { $n++; $states[] = $st; }
    }
    return [$n, implode(' | ', array_slice($states, 0, 4))];
}
// Notify duplikat <-> release HTTP overlap (barrier kunci payment).
[$pel, $pid, $amt] = fixture();
[, $row] = quarantineNotify('A84-CONC-NOTIFY', $amt);
$lid = (int)$row['id'];
$db->begin_transaction();
$db->query("SELECT id FROM payment WHERE id=$pid FOR UPDATE");
$sRel = releaseStart('manual-release', $lid, $pid, 'A84-CONC-NOTIFY-REF', 'gopay', $paidAt);
usleep(500000);
$sDup = notifyStart('A84-CONC-NOTIFY', $amt, 'GoPay Merchant', 'Rp' . number_format($amt, 0, ',', '.') . ' di Intermedia Network Solution.');
usleep(800000);
$sPing = httpStart('/a84-session.php', '', [], 'GET');
usleep(500000);
[$relDone, $relPrefix] = httpPoll($sRel);
[$dupDone, $dupPrefix] = httpPoll($sDup);
[$pingDone, $pingPrefix] = httpPoll($sPing);
$pingResp = httpFinish($sPing, $pingPrefix);
[$waits, $states] = lockWaits($db);
$db->commit();
$relResp = httpFinish($sRel, $relPrefix);
$dupResp = $dupDone ? httpFinish($sDup, $dupPrefix) : httpFinish($sDup, $dupPrefix);
$f = fin($pel, $pid);
ck('C2 konkurensi nyata notify<->release overlap barrier lock-wait body 200 persis tepat satu kredit',
    !$relDone && !$dupDone && $pingDone && $pingResp[0] === 200 && $relResp[0] === 200 && !empty($relResp[1]['ok'])
    && $dupResp[0] === 200 && in_array($dupResp[1]['match']['status'] ?? '', ['ambiguous', 'matched'], true)
    && $f['pemasukan'] === 1 && $f['masa'] === 35 && $f['poin'] === 17,
    "relDone=" . ($relDone ? '1' : '0') . " pingDone=" . ($pingDone ? '1' : '0') . " dupDone=" . ($dupDone ? '1' : '0') . " waits=$waits states=$states dup=" . json_encode($dupResp[1]));
// HTTP <-> CLI tuple sama overlap.
[$pel, $pid, $amt] = fixture();
[, $row] = quarantineNotify('A84-CONC-HTTPCLI', $amt);
$lid = (int)$row['id'];
$db->begin_transaction();
$db->query("SELECT id FROM payment WHERE id=$pid FOR UPDATE");
$sRel = releaseStart('manual-release', $lid, $pid, 'A84-CONC-HTTPCLI-REF', 'gopay', $paidAt);
$cliH = cliStart($lid, $pid, 'a84-operator', 'A84-CONC-HTTPCLI-REF', $paidAt, $pel, 'gopay');
usleep(900000);
[$relDone, $relPrefix] = httpPoll($sRel);
$cliStatus = proc_get_status($cliH[0]);
[$waits, $states] = lockWaits($db);
$db->commit();
$relResp = httpFinish($sRel, $relPrefix);
[$rc, $j] = cliFinish($cliH);
$f = fin($pel, $pid);
ck('C1/C2 konkurensi nyata HTTP<->CLI tuple sama overlap tepat satu kredit',
    !$relDone && !empty($cliStatus['running'])
    && !empty($relResp[1]['ok']) && $rc === 0 && !empty($j['ok']) && $f['pemasukan'] === 1,
    "relDone=" . ($relDone ? '1' : '0') . " cliRunning=" . (!empty($cliStatus['running']) ? '1' : '0') . " waits=$waits states=$states");
// Race B HTTP vs A CLI (barrier kunci log).
[$pelA, $pidA, $amt, $baseA] = fixture();
[, $row] = quarantineNotify('A84-CONC-RACEB', $amt);
$lid = (int)$row['id'];
$pelB = ++$pelSeq;
$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pelB,'AUDIT84 RB','AUDIT84-Profile','audit84-$pelB@example.invalid','6280000000009','audit84-$pelB',$baseA,CURDATE(),'AUDIT84-fixture',0,'UNPAID',7,'AUDIT84-FAKE','5')");
[$pidB] = paymentFor($pelB, $baseA);
$db->begin_transaction();
$db->query("SELECT id FROM paylist_log WHERE id=$lid FOR UPDATE");
$sB = releaseStart('manual-release', $lid, $pidB, 'A84-CONC-RACE-B', 'gopay', $paidAt);
$cliH = cliStart($lid, $pidA, 'a84-operator', 'A84-CONC-RACE-A', $paidAt, $pelA, 'gopay');
usleep(900000);
[$bDone, $bPrefix] = httpPoll($sB);
$cliStatus = proc_get_status($cliH[0]);
[$waits, $states] = lockWaits($db);
$db->commit();
$bResp = httpFinish($sB, $bPrefix);
[$rc, $j] = cliFinish($cliH);
ck('C1 race campuran HTTP B vs CLI A: B ditolak A tepat sekali',
    !$bDone && !empty($cliStatus['running'])
    && empty($bResp[1]['ok']) && $rc === 0 && !empty($j['ok'])
    && fin($pelA, $pidA)['pemasukan'] === 1 && fin($pelB, $pidB)['pemasukan'] === 0,
    "waits=$waits states=$states b=" . $bResp[2]);

echo "NOT RUN unknown DB commit-ack sesudah reservasi/settlement: tidak disimulasikan pada batas commit-ack DB; HTTP response-loss di atas bukan bukti unknown-commit.\n";
$seeds = qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL");
ck('918/919/920 lestari di DB iso', $seeds === 3, "seeds=$seeds");
dropFailTriggers();
foreach ($procs as $p) { if (is_resource($p)) { proc_terminate($p); proc_close($p); } }
echo "AUDIT84-C13 mode=$mode PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
