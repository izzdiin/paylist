<?php
// Audit86 — harness HTTP SAPI asli TERISOLASI laptopgrt2.
// Terarah re-audit85: origin reservation, executor terpusat,
// konkurensi sesi/proses independen + lock_wait, unknown
// commit ack hilang, audit/config durabel, RO SELECT-only
// TLS, drill restore sintetis + rollback hold segar.
//   php audit86-harness.php [srcHtml] [audit85Tree]
// Isolasi: 2 tree + DB a86_*_iso + a86_restore_iso,
// php -S 127.0.0.1:18386/7 sesi terpisah per instance.
// Produksi tidak disentuh, fixture sintetis saja.
error_reporting(E_ALL & ~E_DEPRECATED);
$src = $argv[1] ?? '/tmp/a86-fix-html';
$a85Tree = $argv[2] ?? '/tmp/a86-audit85-final';
echo "AUDIT86 src=$src audit85=$a85Tree waktu=" . date('c') . "\n";
require $src . '/db_config.php';
foreach (['DB_HOST','DB_USERNAME','DB_PASSWORD','DB_NAME'] as $c)
    if (!defined($c)) { echo "ABORT konstanta $c\n"; exit(2); }
if (stripos(DB_NAME, 'staging') === false) { echo "ABORT sumber bukan staging\n"; exit(2); }
$admin = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD);
if ($admin->connect_error) { echo "ABORT koneksi admin\n"; exit(2); }
$admin->query("SET @paylist_writer_version = 2");
$pass = 0; $fail = 0; $procs = [];
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }

$isoRoot = '/tmp/a86-iso';
$roUser = 'a86_ro';
$roPass = 'RO_PASSWORD_FIXTURE_REDACTED';
sh('rm -rf ' . escapeshellarg($isoRoot));
sh('mkdir -p ' . escapeshellarg($isoRoot));
$secret = 'NOTIFY_SECRET_FIXTURE_REDACTED';
$instances = [
  'wg' => ['db' => 'a86_wg_iso', 'port' => 18386],
  'v2' => ['db' => 'a86_v2_iso', 'port' => 18387],
];
$tables = [];
$r = $admin->query("SHOW TABLES FROM `" . DB_NAME . "`");
while ($row = $r->fetch_array()) $tables[] = $row[0];
echo "tabel skema staging=" . count($tables) . "\n";
function cloneSchema($admin, $dbn, $tables) {
    try { $admin->query("CREATE DATABASE IF NOT EXISTS `$dbn`"); } catch (Throwable $e) {}
    if (!$admin->select_db($dbn)) { echo "ABORT DB iso $dbn (runner dulu)\n"; exit(2); }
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
}
foreach ($instances as $name => $cfg) {
    $dbn = $cfg['db'];
    cloneSchema($admin, $dbn, $tables);
    $tree = "$isoRoot/$name";
    sh('mkdir -p ' . escapeshellarg($tree) . ' ' . escapeshellarg("$isoRoot/$name-sess"));
    sh('cp -a ' . escapeshellarg("$src/.") . ' ' . escapeshellarg("$tree/"));
    sh('rm -f ' . escapeshellarg("$tree/paylist/C2_FENCE") . ' '
        . escapeshellarg("$tree/paylist/LEGACY_PAUSE"));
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
    $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('"
        . hash('sha256', $secret) . "')");
    foreach ([918, 919, 920] as $id)
        $db->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'AUDIT86','synthetic',NULL,'','',NULL,'AUDIT86-SEED-$id','logged','{}')");
    $instances[$name]['conn'] = $db;
    $instances[$name]['tree'] = $tree;
    echo "iso $name db=$dbn tree=$tree\n";
}
$serverId = (int)$admin->query('SELECT @@server_id AS sid')->fetch_assoc()['sid'];
$hostname = (string)$admin->query('SELECT @@hostname AS hn')->fetch_assoc()['hn'];
echo "server_id=$serverId hostname=$hostname\n";
function writeCfg($executor = 'wg', $mutate = null) {
    global $isoRoot, $serverId, $hostname, $roUser, $roPass;
    $ro = ['host' => DB_HOST, 'port' => 3306, 'user' => $roUser,
        'password' => $roPass, 'connect_timeout_seconds' => 3,
        'require_tls' => true, 'ssl_ca' => ''];
    $cfg = ['version' => 2, 'release_enabled' => true,
        'shared_filesystem' => true, 'allow_fault_injection' => true,
        'trusted_owner_uid' => 0, 'executor_billing' => $executor,
        'lock_path' => "$isoRoot/release.lock",
        'audit_log_path' => "$isoRoot/cross-audit.jsonl",
        'lock_timeout_seconds' => 10,
        'actors' => ['operator' => 'audit86-operator',
                     'backup' => 'audit86-backup'],
        'cli_actor_uids' => ['audit86-operator' => [0],
                             'audit86-backup' => [0]],
        'active_role' => 'operator',
        'billings' => [
            'wg' => ['schema' => 'a86_wg_iso', 'server_id' => $serverId,
                'hostname' => $hostname, 'other' => 'v2', 'ro' => $ro],
            'v2' => ['schema' => 'a86_v2_iso', 'server_id' => $serverId,
                'hostname' => $hostname, 'other' => 'wg', 'ro' => $ro],
        ]];
    if ($mutate) $cfg = $mutate($cfg);
    file_put_contents("$isoRoot/paylist-release-authority.json", json_encode($cfg));
    chmod("$isoRoot/paylist-release-authority.json", 0600);
    return $cfg;
}
function startServer($name) {
    global $instances, $isoRoot, $procs;
    $log = "$isoRoot/$name-server.log";
    $env = getenv();
    $env['PHP_CLI_SERVER_WORKERS'] = '4';
    $p = proc_open(['php', '-d', 'session.save_path=' . "$isoRoot/$name-sess",
        '-d', 'opcache.enable=0',
        '-S', '127.0.0.1:' . $instances[$name]['port'],
        '-t', $instances[$name]['tree']],
        [['pipe','r'], ['file',$log,'a'], ['file',$log,'a']], $pipes, null, $env);
    $procs[$name] = $p;
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $instances[$name]['port'], $e, $es, 0.2);
        if ($s) { fclose($s); return true; } usleep(100000);
    }
    return false;
}
function stopServer($name) {
    global $procs, $instances;
    if (isset($procs[$name])) { proc_terminate($procs[$name]); proc_close($procs[$name]); unset($procs[$name]); }
    sh('pkill -f ' . escapeshellarg('127.0.0.1:' . $instances[$name]['port']) . ' || true');
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $instances[$name]['port'], $e, $es, 0.2);
        if (!$s) break;
        fclose($s); usleep(200000);
    }
}
foreach (['wg','v2'] as $n) ck("server SAPI $n hidup sesi terpisah", startServer($n));

function httpRaw($port, $path, $body, $headers, $method = 'POST') {
    $req = "$method $path HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        . implode('', $headers)
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    $s = @fsockopen('127.0.0.1', $port, $e, $es, 5);
    if (!$s) return [0, null, 'connect gagal'];
    fwrite($s, $req);
    stream_set_timeout($s, 20);
    $raw = '';
    while (!feof($s)) { $c = fread($s, 8192); if ($c === false || $c === '') break; $raw .= $c; }
    fclose($s);
    $code = 0; if (preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m)) $code = (int)$m[1];
    $pos = strpos($raw, "\r\n\r\n");
    $bodyOut = $pos === false ? '' : substr($raw, $pos + 4);
    return [$code, json_decode($bodyOut, true), substr($bodyOut, 0, 800)];
}
function post($inst, $dedupe, $amount, $title, $text, $type = 'payment') {
    global $instances, $secret;
    return httpRaw($instances[$inst]['port'], '/paylist/notify.php',
        json_encode(['type' => $type, 'device' => 'AUDIT86',
            'pkg' => 'com.gojek.gopaymerchant', 'dedupe_key' => $dedupe,
            'title' => $title, 'text' => $text, 'amount' => $amount,
            'notif_time' => '2026-12-18 01:00:00']),
        ["Content-Type: application/json\r\n", "X-QRIS-Secret: $secret\r\n"]);
}
$pelSeq = 999999860;
function fixture($inst, $base, $kode, $status = 'UNPAID') {
    global $instances, $pelSeq;
    $db = $instances[$inst]['conn']; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT86 Test','AUDIT86-Profile','audit86-$pel@example.invalid','6280000000003','audit86-$pel',$base,CURDATE(),'FIXTURE_REDACTED',0,'UNPAID',7,'AUDIT86-FAKE','5')");
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('AUDIT86-$pel',$pel,'AUDIT86 Test','AUDIT86-Profile',$base,'$status',$kode,'2026-11-01 00:00:00')");
    $pid = (int)$db->insert_id;
    try { $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fin($inst, $pel, $pid) {
    global $instances; $db = $instances[$inst]['conn'];
    $p = q1($db, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($db, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    return ['pay_status' => $p['status'] ?? '?',
        'pemasukan' => qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function zeroFin($inst, $pel, $pid) {
    $f = fin($inst, $pel, $pid);
    return $f['pay_status'] === 'UNPAID' && $f['pemasukan'] === 0
        && $f['poin'] === 7 && $f['masa'] === 5;
}
function logRow($inst, $dedupe) {
    global $instances; $db = $instances[$inst]['conn'];
    $st = $db->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_payment,applied_at,apply_note,payload_json,dedupe_key FROM paylist_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
$paidAtFixed = date('Y-m-d H:00:00', time() - 3600);
function cli($inst, $args, $envPrefix = '') {
    global $instances;
    [$rc, $out] = sh('cd ' . escapeshellarg($instances[$inst]['tree'])
        . ' && ' . $envPrefix . 'php paylist/containment_release.php ' . $args);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc] : ['ok' => false, 'applied' => false, 'note' => $out, '_rc' => $rc];
}
function releaseCli($inst, $logId, $pid, $pel, $bukti, $actor = 'audit86-operator', $envPrefix = '') {
    global $paidAtFixed;
    return cli($inst, '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=' . escapeshellarg($actor)
        . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAtFixed)
        . ' --target=' . escapeshellarg((string)$pel)
        . ' --provider=gopay', $envPrefix);
}
function checkerCli($inst, $bukti, $amount, $actor = 'audit86-operator') {
    global $instances, $paidAtFixed;
    [$rc, $out] = sh('cd ' . escapeshellarg($instances[$inst]['tree'])
        . ' && php paylist/cross_receipt_check.php --actor=' . escapeshellarg($actor)
        . ' --evidence=' . escapeshellarg($bukti) . ' --provider=gopay'
        . ' --paid-at=' . escapeshellarg($paidAtFixed) . ' --amount=' . (int)$amount);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc] : ['decision' => '?', 'note' => $out, '_rc' => $rc];
}
foreach (['wg','v2'] as $inst) {
    $db = $instances[$inst]['conn'];
    $cols = []; $rr = $db->query("SHOW COLUMNS FROM users");
    while ($rr && ($cc = $rr->fetch_assoc())) $cols[] = $cc;
    foreach (['audit86-operator', 'audit86-admin-lain'] as $uname) {
        $names = []; $vals = [];
        foreach ($cols as $cc) {
            if (stripos((string)$cc['Extra'], 'auto_increment') !== false) continue;
            $names[] = '`' . $cc['Field'] . '`';
            if ($cc['Field'] === 'username') $vals[] = "'" . $uname . "'";
            elseif ($cc['Field'] === 'role') $vals[] = "'super administrator'";
            elseif (preg_match("/^enum\('([^']*)'/", (string)$cc['Type'], $em)) $vals[] = "'" . $db->real_escape_string($em[1]) . "'";
            elseif (preg_match('/int|decimal|float|double/', (string)$cc['Type'])) $vals[] = '0';
            elseif (preg_match('/date|time/', (string)$cc['Type'])) $vals[] = "'2026-01-01 00:00:00'";
            else $vals[] = "''";
        }
        $db->query("DELETE FROM users WHERE username='$uname'");
        $db->query("INSERT INTO users (" . implode(',', $names) . ") VALUES (" . implode(',', $vals) . ")");
    }
    foreach ([['a86sessA', 'audit86-operator'], ['a86sessB', 'audit86-operator'],
              ['a86sess-lain', 'audit86-admin-lain']] as [$sid, $uname]) {
        $f = $instances[$inst]['tree'] . '/a86-sess.php';
        file_put_contents($f, "<?php\nsession_save_path(" . var_export("$isoRoot/$inst-sess", true)
            . ");\nsession_id('$sid');\nsession_start();\n"
            . "\$_SESSION['username']='$uname';\n\$_SESSION['csrf_token']='a86-csrf';\n"
            . "session_write_close();\necho 'ok';\n");
        sh('php ' . escapeshellarg($f)); @unlink($f);
    }
}
function webRelease($inst, $logId, $pid, $bukti, $sid = 'a86sessA', $action = 'manual-release') {
    global $instances, $paidAtFixed;
    $body = http_build_query(['log_id' => $logId, 'action' => $action,
        'payment_id' => $pid, 'bukti' => $bukti, 'provider' => 'gopay',
        'paid_at' => $paidAtFixed, 'csrf_token' => 'a86-csrf']);
    return httpRaw($instances[$inst]['port'], '/paylist/paylist_rematch.php', $body,
        ["Content-Type: application/x-www-form-urlencoded\r\n",
         "Cookie: PHPSESSID=$sid\r\n"]);
}
function auditRecords() {
    global $isoRoot;
    $out = [];
    foreach (explode("\n", (string)@file_get_contents("$isoRoot/cross-audit.jsonl")) as $line) {
        $rec = json_decode(trim($line), true);
        if (is_array($rec)) $out[] = $rec;
    }
    return $out;
}
function auditRewrite($filter) {
    global $isoRoot;
    $lines = [];
    foreach (auditRecords() as $rec) if ($filter($rec)) $lines[] = json_encode($rec);
    file_put_contents("$isoRoot/cross-audit.jsonl",
        $lines ? implode("\n", $lines) . "\n" : '');
    chmod("$isoRoot/cross-audit.jsonl", 0600);
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
$VALID_T = 'GoPay Merchant';
$VALID_X = 'Rp%s di Intermedia Network Solution.';

// 0. tree + heartbeat + pencairan
[$rcMan, $manOut] = sh('cd ' . escapeshellarg($instances['wg']['tree'])
    . ' && find . -type f -name "*.php" | grep -v db_config | sort | wc -l');
ck('0a tree kandidat 33 berkas php', (int)trim($manOut) === 33, trim($manOut));
$r = post('wg', 'AUDIT86-HB', null, '', '', 'heartbeat');
ck('0b heartbeat logged', $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged');
[$pel0, $pid0, $amt0] = fixture('wg', 124000, 861);
$r = post('wg', 'AUDIT86-PAYOUT', $amt0, 'Pencairan dana berhasil',
    'Proses pencairan dana sebesar Rp' . $fmt($amt0) . ' telah selesai.');
ck('0c pencairan nol finansial', ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && zeroFin('wg', $pel0, $pid0), json_encode($r[1]));

// 1. tanpa config disabled semua jalur
@unlink("$isoRoot/paylist-release-authority.json");
[$pel1, $pid1, $amt1] = fixture('wg', 135000, 862);
$r = post('wg', 'AUDIT86-A', $amt1, $VALID_T, sprintf($VALID_X, $fmt($amt1)));
$rowA = logRow('wg', 'AUDIT86-A');
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('1a tanpa config CLI disabled nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED'
    && zeroFin('wg', $pel1, $pid1), json_encode($rel));
[$c, $j] = webRelease('wg', (int)$rowA['id'], $pid1, 'AUDIT86-BUKTI-A');
ck('1b tanpa config web disabled nol kredit',
    empty($j['applied']) && ($j['authority_decision'] ?? '') === 'BLOCK_DISABLED'
    && zeroFin('wg', $pel1, $pid1), "http=$c " . json_encode($j));

// 2. config/executor/aktor/uid/path/RO
writeCfg('wg');
$cntBefore = qn($instances['wg']['conn'], "SELECT COUNT(*) n FROM paylist_log")
    + qn($instances['wg']['conn'], "SELECT COUNT(*) n FROM payment");
[$rcInv, $invOut] = sh('cd ' . escapeshellarg($instances['wg']['tree'])
    . ' && php paylist/route_inventory.php --label=audit86-wg-iso');
$inv = json_decode(trim($invOut), true);
$cntAfter = qn($instances['wg']['conn'], "SELECT COUNT(*) n FROM paylist_log")
    + qn($instances['wg']['conn'], "SELECT COUNT(*) n FROM payment");
ck('2a inventaris read-only: executor wg, digest, rute aktual UNKNOWN, nol tulis/secret',
    $rcInv === 0 && ($inv['release_authority_config']['executor_billing'] ?? '') === 'wg'
    && ($inv['release_authority_config']['version'] ?? 0) === 2
    && strlen((string)($inv['release_authority_config']['config_digest'] ?? '')) === 64
    && ($inv['actual_route_proven'] ?? true) === false
    && $cntBefore === $cntAfter
    && strpos($invOut, DB_PASSWORD) === false && strpos($invOut, $roPass) === false);
// non-executor v2
[$pelV, $pidV, $amtV] = fixture('v2', 146000, 863);
$r = post('v2', 'AUDIT86-V2HOLD', $amtV, $VALID_T, sprintf($VALID_X, $fmt($amtV)));
$rowV = logRow('v2', 'AUDIT86-V2HOLD');
$rel = releaseCli('v2', (int)$rowV['id'], $pidV, $pelV, 'AUDIT86-BUKTI-V2');
ck('2b release billing non-executor ditolak keras nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_NON_EXECUTOR'
    && zeroFin('v2', $pelV, $pidV), json_encode($rel));
[$c, $j] = webRelease('v2', (int)$rowV['id'], $pidV, 'AUDIT86-BUKTI-V2');
ck('2b2 web non-executor ditolak keras nol kredit',
    empty($j['applied']) && ($j['authority_decision'] ?? '') === 'BLOCK_NON_EXECUTOR'
    && zeroFin('v2', $pelV, $pidV), "http=$c " . json_encode($j));
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A', 'orang-asing');
ck('2c aktor tak terdaftar ditolak', empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_ACTOR' && zeroFin('wg', $pel1, $pid1));
writeCfg('wg', function ($cfg) { $cfg['cli_actor_uids']['audit86-operator'] = [999999]; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2d uid CLI di luar allowlist ditolak', empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_ACTOR' && zeroFin('wg', $pel1, $pid1),
    json_encode($rel));
writeCfg('wg', function ($cfg) { $cfg['actors']['backup'] = $cfg['actors']['operator']; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2e operator=backup config disabled', empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED' && zeroFin('wg', $pel1, $pid1));
writeCfg('wg', function ($cfg) { $cfg['actors']['backup'] = 'NAMA_CADANGAN_TERDAFTAR_OWNER'; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2f backup placeholder config disabled', empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED' && zeroFin('wg', $pel1, $pid1));
writeCfg('wg', function ($cfg) { $cfg['audit_log_path'] = $cfg['lock_path']; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2g path lock=audit config disabled', empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED' && zeroFin('wg', $pel1, $pid1));
// audit symlink + mode longgar + parent world-writable
@unlink("$isoRoot/audit-link.jsonl");
symlink("$isoRoot/cross-audit.jsonl", "$isoRoot/audit-link.jsonl");
writeCfg('wg', function ($cfg) use ($isoRoot) { $cfg['audit_log_path'] = "$isoRoot/audit-link.jsonl"; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2h audit symlink config disabled', empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED' && zeroFin('wg', $pel1, $pid1));
file_put_contents("$isoRoot/audit-loose.jsonl", '');
chmod("$isoRoot/audit-loose.jsonl", 0666);
writeCfg('wg', function ($cfg) use ($isoRoot) { $cfg['audit_log_path'] = "$isoRoot/audit-loose.jsonl"; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2i audit mode longgar config disabled', empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED' && zeroFin('wg', $pel1, $pid1));
sh('mkdir -p ' . escapeshellarg("$isoRoot/loose-dir"));
chmod("$isoRoot/loose-dir", 0777);
writeCfg('wg', function ($cfg) use ($isoRoot) { $cfg['audit_log_path'] = "$isoRoot/loose-dir/a.jsonl"; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2j parent audit world-writable config disabled', empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED' && zeroFin('wg', $pel1, $pid1));
writeCfg('wg');
chmod("$isoRoot/paylist-release-authority.json", 0666);
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2k config mode longgar disabled', empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED' && zeroFin('wg', $pel1, $pid1));
writeCfg('wg');
// RO wajib/TLS/hostname/grant
writeCfg('wg', function ($cfg) { unset($cfg['billings']['v2']['ro']); return $cfg; });
$chk = checkerCli('wg', 'AUDIT86-BUKTI-A', $amt1);
ck('2l blok ro billing lain hilang = disabled (no fallback primer)',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE' && ($chk['_rc'] ?? 0) === 3,
    json_encode($chk));
writeCfg('wg', function ($cfg) { $cfg['billings']['v2']['ro']['require_tls'] = false; return $cfg; });
$chk = checkerCli('wg', 'AUDIT86-BUKTI-A', $amt1);
ck('2m require_tls=false host remote = disabled',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE', json_encode($chk));
writeCfg('wg', function ($cfg) { $cfg['billings']['v2']['hostname'] = ''; return $cfg; });
$chk = checkerCli('wg', 'AUDIT86-BUKTI-A', $amt1);
ck('2n pin hostname kosong = disabled',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE', json_encode($chk));
writeCfg('wg', function ($cfg) {
    $cfg['billings']['v2']['ro']['user'] = DB_USERNAME;
    $cfg['billings']['v2']['ro']['password'] = DB_PASSWORD;
    return $cfg; });
$chk = checkerCli('wg', 'AUDIT86-BUKTI-A', $amt1);
ck('2o RO user grant ALL ditolak least-privilege',
    ($chk['decision'] ?? '') === 'BLOCK_PIN_MISMATCH'
    && strpos((string)($chk['note'] ?? ''), 'SELECT-only') !== false,
    json_encode($chk));
writeCfg('wg', function ($cfg) { $cfg['billings']['v2']['ro']['password'] = 'salah-fixture'; return $cfg; });
$chk = checkerCli('wg', 'AUDIT86-BUKTI-A', $amt1);
ck('2p RO password salah BLOCK fail-closed',
    ($chk['decision'] ?? '') === 'BLOCK_PIN_MISMATCH', json_encode($chk));
writeCfg('wg', function ($cfg) {
    $cfg['billings']['v2']['ro']['host'] = '127.0.0.1';
    $cfg['billings']['v2']['ro']['require_tls'] = false;
    return $cfg; });
$chk = checkerCli('wg', 'AUDIT86-BUKTI-A', $amt1);
ck('2q require_tls=false hanya localhost: config lolos, koneksi BLOCK',
    ($chk['decision'] ?? '') === 'BLOCK_PIN_MISMATCH'
    && strpos((string)($chk['note'] ?? ''), 'koneksi RO') !== false,
    json_encode($chk));
writeCfg('wg');
$chk = checkerCli('wg', 'AUDIT86-BUKTI-A', $amt1);
ck('2r checker RO SELECT-only TLS ALLOW + digest/executor/lock_wait di audit',
    ($chk['decision'] ?? '') === 'ALLOW_OPERATOR_SINGLE'
    && !empty($chk['audit_written'])
    && strlen((string)($chk['config_digest'] ?? '')) === 64
    && ($chk['executor_billing'] ?? '') === 'wg'
    && isset($chk['lock_wait_ms']), json_encode($chk));
// release sah + reservasi sebelum outcome
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2s release eksekutor sah tepat sekali',
    !empty($rel['applied']) && fin('wg', $pel1, $pid1)['pemasukan'] === 1
    && !empty($rel['origin_hash']), json_encode($rel));
$originA = $rel['origin_hash'] ?? '';
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT86-BUKTI-A');
ck('2t retry tuple identik idempoten nol ganda',
    !empty($rel['applied']) && fin('wg', $pel1, $pid1)['pemasukan'] === 1);
$recs = auditRecords();
$kindsA = [];
foreach ($recs as $rec)
    if (($rec['origin_hash'] ?? '') === $originA) $kindsA[] = $rec['kind'];
ck('2u reservasi origin durabel sebelum decision+outcome, tuple immutable tercatat',
    ($kindsA[0] ?? '') === 'origin_reservation'
    && in_array('release_decision', $kindsA, true)
    && in_array('release_outcome', $kindsA, true), implode(',', $kindsA));
$auditBody = (string)file_get_contents("$isoRoot/cross-audit.jsonl");
ck('2v audit hash saja tanpa bukti mentah/secret/RO password',
    strpos($auditBody, 'AUDIT86-BUKTI') === false
    && strpos($auditBody, DB_PASSWORD) === false
    && strpos($auditBody, $roPass) === false);
// origin conflict pending: payment PAID gagal inner, reservasi tetap
[$pel2, $pid2, $amt2] = fixture('wg', 157000, 864, 'PAID');
$r = post('wg', 'AUDIT86-CONFLICT', $amt2, $VALID_T, sprintf($VALID_X, $fmt($amt2)));
$rowC = logRow('wg', 'AUDIT86-CONFLICT');
$rel = releaseCli('wg', (int)$rowC['id'], $pid2, $pel2, 'AUDIT86-BUKTI-C1');
ck('2w attempt payment tak eligible: reservasi pending, nol kredit',
    empty($rel['applied']) && fin('wg', $pel2, $pid2)['pemasukan'] === 0
    && !empty($rel['origin_hash']), json_encode($rel));
$rel = releaseCli('wg', (int)$rowC['id'], $pid2, $pel2, 'AUDIT86-BUKTI-C2-BEDA');
ck('2x tuple berbeda atas origin pending BLOCK_ORIGIN_CONFLICT',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ORIGIN_CONFLICT'
    && fin('wg', $pel2, $pid2)['pemasukan'] === 0, json_encode($rel));
$instances['wg']['conn']->query("UPDATE payment SET status='UNPAID' WHERE id=$pid2");
$rel = releaseCli('wg', (int)$rowC['id'], $pid2, $pel2, 'AUDIT86-BUKTI-C1');
ck('2y retry tuple identik sesudah pending lunas tepat sekali',
    !empty($rel['applied']) && fin('wg', $pel2, $pid2)['pemasukan'] === 1,
    json_encode($rel));

// 3. konkurensi proses independen + lock_wait overlap
[$pel3, $pid3, $amt3] = fixture('wg', 168000, 865);
$r = post('wg', 'AUDIT86-CONC', $amt3, $VALID_T, sprintf($VALID_X, $fmt($amt3)));
$rowConc = logRow('wg', 'AUDIT86-CONC');
// Tahan row lock payment: proses A memegang lock otoritas
// lalu menunggu FOR UPDATE; proses B menunggu flock.
$lockConn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, 'a86_wg_iso');
$lockConn->query("SET @paylist_writer_version = 2");
$lockConn->begin_transaction();
$lockConn->query("SELECT id FROM payment WHERE id=$pid3 FOR UPDATE");
function cliProc($inst, $logId, $pid, $pel, $bukti) {
    global $instances, $paidAtFixed;
    $cmd = ['php', 'paylist/containment_release.php',
        '--log=' . (int)$logId, '--payment=' . (int)$pid,
        '--actor=audit86-operator', '--evidence=' . $bukti,
        '--paid-at=' . $paidAtFixed, '--target=' . $pel, '--provider=gopay'];
    $p = proc_open($cmd, [['pipe','r'], ['pipe','w'], ['pipe','w']],
        $pipes, $instances[$inst]['tree']);
    return [$p, $pipes];
}
[$pA, $pipesA] = cliProc('wg', (int)$rowConc['id'], $pid3, $pel3, 'AUDIT86-BUKTI-CONC');
usleep(700000);
[$pB, $pipesB] = cliProc('wg', (int)$rowConc['id'], $pid3, $pel3, 'AUDIT86-BUKTI-CONC');
usleep(1200000);
$lockConn->commit(); $lockConn->close();
$outA = stream_get_contents($pipesA[1]); fclose($pipesA[1]); fclose($pipesA[2]); fclose($pipesA[0]);
$rcA = proc_close($pA);
$outB = stream_get_contents($pipesB[1]); fclose($pipesB[1]); fclose($pipesB[2]); fclose($pipesB[0]);
$rcB = proc_close($pB);
$jA = json_decode(trim((string)$outA), true);
$jB = json_decode(trim((string)$outB), true);
ck('3a dua proses CLI independen tepat satu kredit',
    fin('wg', $pel3, $pid3)['pemasukan'] === 1
    && (!empty($jA['applied']) || !empty($jB['applied'])),
    "A=$outA B=$outB");
$waitB = (int)($jB['authority_lock_wait_ms'] ?? 0);
$waitA = (int)($jA['authority_lock_wait_ms'] ?? 0);
ck('3b instrumentasi lock_wait overlap terbukti (penunggu >=500ms)',
    max($waitA, $waitB) >= 500, "waitA=$waitA waitB=$waitB");
$recs = auditRecords(); $waits = [];
foreach ($recs as $rec)
    if (($rec['origin_hash'] ?? '') === ($jA['origin_hash'] ?? 'x')
        && isset($rec['lock_wait_ms'])) $waits[] = (int)$rec['lock_wait_ms'];
ck('3c lock_wait tercatat di audit bersama', count($waits) >= 2 && max($waits) >= 500,
    implode(',', $waits));
// sesi web independen A/B konkuren log sama tuple sama
[$pel3w, $pid3w, $amt3w] = fixture('wg', 179000, 866);
$r = post('wg', 'AUDIT86-WEBCONC', $amt3w, $VALID_T, sprintf($VALID_X, $fmt($amt3w)));
$rowW = logRow('wg', 'AUDIT86-WEBCONC');
function webReqRaw($logId, $pid, $bukti, $sid) {
    global $paidAtFixed;
    $body = http_build_query(['log_id' => $logId, 'action' => 'manual-release',
        'payment_id' => $pid, 'bukti' => $bukti, 'provider' => 'gopay',
        'paid_at' => $paidAtFixed, 'csrf_token' => 'a86-csrf']);
    return "POST /paylist/paylist_rematch.php HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        . "Content-Type: application/x-www-form-urlencoded\r\n"
        . "Cookie: PHPSESSID=$sid\r\n"
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
}
$sA = fsockopen('127.0.0.1', 18386, $e, $es, 5);
$sB = fsockopen('127.0.0.1', 18386, $e, $es, 5);
fwrite($sA, webReqRaw((int)$rowW['id'], $pid3w, 'AUDIT86-BUKTI-WEBCONC', 'a86sessA'));
fwrite($sB, webReqRaw((int)$rowW['id'], $pid3w, 'AUDIT86-BUKTI-WEBCONC', 'a86sessB'));
$raws = ['A' => '', 'B' => '']; $streams = ['A' => $sA, 'B' => $sB];
foreach ($streams as $s) stream_set_blocking($s, false);
$deadline = microtime(true) + 25;
while (!empty($streams) && microtime(true) < $deadline) {
    $read = array_values($streams); $wr = null; $ex = null;
    if (stream_select($read, $wr, $ex, 5) === false) break;
    foreach ($read as $s) {
        $key = array_search($s, $streams, true);
        if ($key === false) continue;
        $chunk = fread($s, 8192);
        if (is_string($chunk) && $chunk !== '') $raws[$key] .= $chunk;
        if (feof($s)) { fclose($s); unset($streams[$key]); }
    }
}
foreach ($streams as $s) fclose($s);
$respW = [];
foreach ($raws as $k => $raw) {
    $pos = strpos($raw, "\r\n\r\n");
    $respW[$k] = json_decode($pos === false ? '' : substr($raw, $pos + 4), true);
}
ck('3d dua sesi web independen konkuren tepat satu kredit',
    fin('wg', $pel3w, $pid3w)['pemasukan'] === 1
    && (!empty($respW['A']['applied']) || !empty($respW['B']['applied'])),
    'A=' . json_encode($respW['A']) . ' B=' . json_encode($respW['B']));
// reentransi hanya tuple identik (unit di tree iso)
[$pel3r, $pid3r, $amt3r] = fixture('wg', 190000, 867);
$r = post('wg', 'AUDIT86-REENT', $amt3r, $VALID_T, sprintf($VALID_X, $fmt($amt3r)));
$rowR = logRow('wg', 'AUDIT86-REENT');
$unit = $instances['wg']['tree'] . '/paylist/a86-reent-unit.php';
file_put_contents($unit, "<?php\n"
    . "require_once __DIR__ . '/../db_config.php';\n"
    . "require_once __DIR__ . '/containment_b.php';\n"
    . "\$db = \$conn;\n"
    . "\$ctx = ['actor'=>'audit86-operator','evidence'=>'AUDIT86-BUKTI-REENT',"
    . "'provider'=>'gopay','paid_at'=>\$argv[3],'log_id'=>(int)\$argv[1],"
    . "'payment_id'=>(int)\$argv[2],'target'=>\$argv[4],'action'=>'unit',"
    . "'result_base'=>['ok'=>false,'applied'=>false,'note'=>'']];\n"
    . "\$res = paylist_release_authority_run(\$db, \$ctx, function() use (\$db, \$ctx) {\n"
    . "  \$beda = \$ctx; \$beda['evidence'] = 'AUDIT86-BUKTI-BEDA';\n"
    . "  \$r1 = paylist_release_authority_run(\$db, \$beda, function(){ return ['ok'=>true,'applied'=>true,'note'=>'nested-beda-jalan']; });\n"
    . "  \$r2 = paylist_release_authority_run(\$db, \$ctx, function(){ return ['ok'=>true,'applied'=>false,'note'=>'nested-identik-jalan']; });\n"
    . "  return ['ok'=>true,'applied'=>false,'note'=>'outer','nested_beda'=>\$r1,'nested_identik'=>\$r2];\n"
    . "});\n"
    . "echo json_encode(\$res) . \"\\n\";\n");
[$rcU, $outU] = sh('cd ' . escapeshellarg($instances['wg']['tree'])
    . ' && php paylist/a86-reent-unit.php ' . (int)$rowR['id'] . ' ' . $pid3r
    . ' ' . escapeshellarg($paidAtFixed) . ' ' . escapeshellarg((string)$pel3r));
@unlink($unit);
$jU = json_decode(trim($outU), true);
ck('3e reentransi tuple berbeda BLOCK, tuple identik jalan, nol kredit unit',
    ($jU['nested_beda']['authority_decision'] ?? '') === 'BLOCK_REENTRANCY'
    && ($jU['nested_identik']['note'] ?? '') === 'nested-identik-jalan'
    && zeroFin('wg', $pel3r, $pid3r), $outU);

// 4. unknown commit ack hilang
[$pel4, $pid4, $amt4] = fixture('wg', 201000, 868);
$r = post('wg', 'AUDIT86-UNKNOWN1', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
$rowU = logRow('wg', 'AUDIT86-UNKNOWN1');
$rel = releaseCli('wg', (int)$rowU['id'], $pid4, $pel4, 'AUDIT86-BUKTI-U1',
    'audit86-operator', 'PAYLIST_AUDIT86_INJECT_COMMIT_N=1 ');
ck('4a ack commit reservasi hilang: UNKNOWN applied=null eksplisit',
    array_key_exists('applied', $rel) && $rel['applied'] === null
    && ($rel['commit_status'] ?? '') === 'UNKNOWN'
    && ($rel['authority_decision'] ?? '') === 'UNKNOWN_COMMIT',
    json_encode($rel));
$recs = auditRecords(); $unknownOutcome = false;
foreach ($recs as $rec)
    if (($rec['kind'] ?? '') === 'release_outcome'
        && ($rec['origin_hash'] ?? '') === ($rel['origin_hash'] ?? '')
        && array_key_exists('applied', $rec) && $rec['applied'] === null) $unknownOutcome = true;
ck('4b outcome audit UNKNOWN applied=null tercatat', $unknownOutcome);
$rel2 = releaseCli('wg', (int)$rowU['id'], $pid4, $pel4, 'AUDIT86-BUKTI-U1-BEDA');
ck('4c sesudah UNKNOWN tuple berbeda BLOCK_ORIGIN_CONFLICT',
    empty($rel2['applied']) && ($rel2['authority_decision'] ?? '') === 'BLOCK_ORIGIN_CONFLICT',
    json_encode($rel2));
$rel = releaseCli('wg', (int)$rowU['id'], $pid4, $pel4, 'AUDIT86-BUKTI-U1');
ck('4d retry tuple identik sesudah UNKNOWN tepat sekali',
    !empty($rel['applied']) && fin('wg', $pel4, $pid4)['pemasukan'] === 1,
    json_encode($rel));
[$pel4b, $pid4b, $amt4b] = fixture('wg', 212000, 869);
$r = post('wg', 'AUDIT86-UNKNOWN2', $amt4b, $VALID_T, sprintf($VALID_X, $fmt($amt4b)));
$rowU2 = logRow('wg', 'AUDIT86-UNKNOWN2');
$rel = releaseCli('wg', (int)$rowU2['id'], $pid4b, $pel4b, 'AUDIT86-BUKTI-U2',
    'audit86-operator', 'PAYLIST_AUDIT86_INJECT_COMMIT_N=2 ');
ck('4e ack commit apply hilang direkonsiliasi tepat sekali',
    !empty($rel['applied']) && !empty($rel['commit_unknown_injected'])
    && fin('wg', $pel4b, $pid4b)['pemasukan'] === 1, json_encode($rel));
$rel = releaseCli('wg', (int)$rowU2['id'], $pid4b, $pel4b, 'AUDIT86-BUKTI-U2');
ck('4f retry sesudah unknown apply idempoten nol ganda',
    !empty($rel['applied']) && fin('wg', $pel4b, $pid4b)['pemasukan'] === 1);

// 5. handoff origin stabil + crash closure idempoten
writeCfg('v2');
$amt5 = 223000 + (int)ceil(223000 * 0.007) + 870;
$r = post('wg', 'AUDIT86-HANDOFF-HOLD', $amt5, $VALID_T, sprintf($VALID_X, $fmt($amt5)));
$holdW = logRow('wg', 'AUDIT86-HANDOFF-HOLD');
ck('5a hold origin wg route-hold belum ada baris v2',
    !empty($r[1]['match']['route_hold']) && logRow('v2', 'AUDIT86-HANDOFF-HOLD') === null,
    json_encode($r[1]));
[$pel5v, $pid5v] = fixture('v2', 223000, 870, 'PAID');
$handoffArgs = function ($bukti) use ($pid5v, $pel5v, $paidAtFixed) {
    return '--handoff-hold-dedupe=AUDIT86-HANDOFF-HOLD'
        . ' --payment=' . $pid5v . ' --actor=audit86-operator'
        . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAtFixed)
        . ' --target=' . $pel5v . ' --provider=gopay';
};
$rel = cli('v2', $handoffArgs('AUDIT86-BUKTI-HANDOFF'));
$originHash5 = hash('sha256', 'wg|' . (int)$holdW['id'] . '|AUDIT86-HANDOFF-HOLD');
$localRow = logRow('v2', 'audit86-handoff:' . $originHash5);
ck('5b handoff pending: dedupe lokal audit86-handoff:<origin_hash> stabil',
    empty($rel['applied']) && $localRow !== null
    && ($rel['origin_hash'] ?? '') === $originHash5
    && fin('v2', $pel5v, $pid5v)['pemasukan'] === 0, json_encode($rel));
$rel = cli('v2', $handoffArgs('AUDIT86-BUKTI-HANDOFF-BEDA'));
ck('5c handoff tuple berbeda atas origin pending BLOCK_ORIGIN_CONFLICT',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ORIGIN_CONFLICT'
    && fin('v2', $pel5v, $pid5v)['pemasukan'] === 0, json_encode($rel));
// release lokal origin dengan tuple berbeda juga konflik
writeCfg('wg');
[$pel5w, $pid5w] = fixture('wg', 223000, 870);
$rel = releaseCli('wg', (int)$holdW['id'], $pid5w, $pel5w, 'AUDIT86-BUKTI-LOKAL-BEDA');
ck('5d release lokal origin tereservasi tuple berbeda BLOCK konflik',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ORIGIN_CONFLICT'
    && zeroFin('wg', $pel5w, $pid5w), json_encode($rel));
writeCfg('v2');
$instances['v2']['conn']->query("UPDATE payment SET status='UNPAID' WHERE id=$pid5v");
$rel = cli('v2', $handoffArgs('AUDIT86-BUKTI-HANDOFF'));
ck('5e handoff tuple identik lunas tepat sekali tanpa posting event',
    !empty($rel['applied']) && fin('v2', $pel5v, $pid5v)['pemasukan'] === 1
    && logRow('v2', 'AUDIT86-HANDOFF-HOLD') === null, json_encode($rel));
// crash: outcome audit hilang sebelum closure
auditRewrite(function ($rec) use ($originHash5) {
    return !(($rec['kind'] ?? '') === 'release_outcome'
        && ($rec['origin_hash'] ?? '') === $originHash5);
});
$closeArgs = '--close-hold --log=' . (int)$holdW['id']
    . ' --actor=audit86-operator --evidence=AUDIT86-BUKTI-HANDOFF'
    . ' --paid-at=' . escapeshellarg($paidAtFixed) . ' --provider=gopay';
$rel = cli('wg', $closeArgs);
$holdW2 = logRow('wg', 'AUDIT86-HANDOFF-HOLD');
ck('5f closure sesudah outcome hilang direkonsiliasi reservasi+ledger RO',
    !empty($rel['ok']) && empty($rel['applied'])
    && strpos((string)$holdW2['apply_note'], 'audit86 handoff-closed:') === 0
    && strpos((string)$holdW2['apply_note'], $originHash5) !== false
    && $holdW2['applied_at'] === null
    && fin('v2', $pel5v, $pid5v)['pemasukan'] === 1, json_encode($rel));
$recs = auditRecords(); $reconOutcome = false;
foreach ($recs as $rec)
    if (($rec['kind'] ?? '') === 'release_outcome'
        && ($rec['origin_hash'] ?? '') === $originHash5
        && ($rec['commit_status'] ?? '') === 'RECONCILED_COMMITTED') $reconOutcome = true;
ck('5g outcome rekonsiliasi crash tercatat durabel', $reconOutcome);
$rel = cli('wg', $closeArgs);
ck('5h closure ulang idempoten nol efek kedua',
    !empty($rel['ok']) && !empty($rel['idempotent'])
    && fin('v2', $pel5v, $pid5v)['pemasukan'] === 1, json_encode($rel));
// crash sesudah CAS closure, audit closure hilang
auditRewrite(function ($rec) use ($originHash5) {
    return !(($rec['kind'] ?? '') === 'handoff_hold_closed'
        && ($rec['origin_hash'] ?? '') === $originHash5);
});
$rel = cli('wg', $closeArgs);
$recs = auditRecords(); $closureRecs = 0;
foreach ($recs as $rec)
    if (($rec['kind'] ?? '') === 'handoff_hold_closed'
        && ($rec['origin_hash'] ?? '') === $originHash5) $closureRecs++;
ck('5i closure crash audit hilang dilengkapi tepat satu, tetap idempoten',
    !empty($rel['ok']) && !empty($rel['idempotent']) && $closureRecs === 1
    && fin('v2', $pel5v, $pid5v)['pemasukan'] === 1, json_encode($rel));
[$c, $j] = webRelease('wg', (int)$holdW['id'], $pid5w, 'AUDIT86-BUKTI-HANDOFF');
ck('5j web atas hold tertutup 409 nol kredit',
    $c === 409 && ($j['error'] ?? '') === 'handoff_closed'
    && zeroFin('wg', $pel5w, $pid5w), "http=$c " . json_encode($j));
$rel = cli('v2', $handoffArgs('AUDIT86-BUKTI-HANDOFF'));
ck('5k handoff ulang sesudah closure idempoten tepat sekali',
    !empty($rel['applied']) && fin('v2', $pel5v, $pid5v)['pemasukan'] === 1,
    json_encode($rel));

// 6. drill restore sintetis terisolasi aktual mekanisme
writeCfg('wg');
$queueBefore = [];
$qr = $instances['wg']['conn']->query(
    "SELECT id FROM paylist_log WHERE applied_at IS NULL "
    . "AND (match_status IN ('ambiguous','logged','matched') OR spent_of_log_id IS NOT NULL) ORDER BY id");
while ($qr && ($row = $qr->fetch_assoc())) $queueBefore[] = (int)$row['id'];
$dumpFile = "$isoRoot/a86-wg-dump.sql";
$fh = fopen($dumpFile, 'w');
fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n");
foreach ($tables as $t) {
    $cr = $instances['wg']['conn']->query("SHOW CREATE TABLE `$t`");
    $row = $cr ? $cr->fetch_assoc() : null;
    $ddl = $row['Create Table'] ?? null;
    if ($ddl === null) continue;
    fwrite($fh, "DROP TABLE IF EXISTS `$t`;\n$ddl;\n");
    $sel = $instances['wg']['conn']->query("SELECT * FROM `$t`");
    while ($sel && ($data = $sel->fetch_assoc())) {
        $cols = []; $vals = [];
        foreach ($data as $k => $v) {
            $cols[] = "`$k`";
            $vals[] = $v === null ? 'NULL'
                : "'" . $instances['wg']['conn']->real_escape_string((string)$v) . "'";
        }
        fwrite($fh, "INSERT INTO `$t` (" . implode(',', $cols) . ") VALUES ("
            . implode(',', $vals) . ");\n");
    }
}
fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
fclose($fh);
chmod($dumpFile, 0600);
$restore = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, 'a86_restore_iso');
$restore->query("SET @paylist_writer_version = 2");
$dumpSql = (string)file_get_contents($dumpFile);
$restoreOk = $restore->multi_query($dumpSql);
while ($restore->more_results() && $restore->next_result()) {}
$restoreErr = $restore->error;
ck('6a restore dump sintetis ke DB iso terpisah berhasil mekanisme aktual',
    $restoreOk && $restoreErr === '', $restoreErr);
$srcLog = qn($instances['wg']['conn'], "SELECT COUNT(*) n FROM paylist_log");
$dstLog = qn($restore, "SELECT COUNT(*) n FROM paylist_log");
$srcMasuk = qn($instances['wg']['conn'], "SELECT COUNT(*) n FROM pemasukan");
$dstMasuk = qn($restore, "SELECT COUNT(*) n FROM pemasukan");
$queueAfter = [];
$qr = $restore->query(
    "SELECT id FROM paylist_log WHERE applied_at IS NULL "
    . "AND (match_status IN ('ambiguous','logged','matched') OR spent_of_log_id IS NOT NULL) ORDER BY id");
while ($qr && ($row = $qr->fetch_assoc())) $queueAfter[] = (int)$row['id'];
ck('6b restore: log/pemasukan/antrean/918-920 lestari persis',
    $srcLog === $dstLog && $srcMasuk === $dstMasuk
    && $queueBefore === $queueAfter
    && qn($restore, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3,
    "log $srcLog/$dstLog masuk $srcMasuk/$dstMasuk antrean " . count($queueBefore));
// inventaris rute read-only atas tree restore
$restoreTree = "$isoRoot/restore-tree";
sh('mkdir -p ' . escapeshellarg($restoreTree));
sh('cp -a ' . escapeshellarg($instances['wg']['tree'] . '/.') . ' ' . escapeshellarg("$restoreTree/"));
$cfgPhp = "<?php\ndate_default_timezone_set('Asia/Jakarta');\n"
    . "define('DB_HOST', " . var_export(DB_HOST, true) . ");\n"
    . "define('DB_USERNAME', " . var_export(DB_USERNAME, true) . ");\n"
    . "define('DB_PASSWORD', " . var_export(DB_PASSWORD, true) . ");\n"
    . "define('DB_NAME', 'a86_restore_iso');\n"
    . "\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);\n";
file_put_contents("$restoreTree/db_config.php", $cfgPhp);
chmod("$restoreTree/db_config.php", 0600);
$cntB = qn($restore, "SELECT COUNT(*) n FROM paylist_log");
[$rcInv2, $invOut2] = sh('cd ' . escapeshellarg($restoreTree)
    . ' && php paylist/route_inventory.php --label=audit86-restore-iso');
$inv2 = json_decode(trim($invOut2), true);
ck('6c inventaris rute restore read-only, aktual UNKNOWN jujur',
    $rcInv2 === 0 && ($inv2['db']['database'] ?? '') === 'a86_restore_iso'
    && ($inv2['actual_route_proven'] ?? true) === false
    && $cntB === qn($restore, "SELECT COUNT(*) n FROM paylist_log")
    && strpos($invOut2, DB_PASSWORD) === false);
$restore->close();
@unlink($dumpFile);

// 7. rollback hold segar eligible (bukan fixture sudah lunas)
[$pel7, $pid7, $amt7] = fixture('wg', 234000, 871);
file_put_contents("$isoRoot/hold-router.php",
    "<?php http_response_code(503); header('Content-Type: application/json');"
    . " echo json_encode(['ok'=>false,'error'=>'ingress_hold_external']);");
stopServer('wg');
$stub = proc_open(['php', '-S', '127.0.0.1:18386', "$isoRoot/hold-router.php"],
    [['pipe','r'], ['file',"$isoRoot/stub.log",'a'], ['file',"$isoRoot/stub.log",'a']], $pipes);
$stubOk = false;
for ($i = 0; $i < 50; $i++) {
    [$pc] = httpRaw(18386, '/hold-probe', '', [], 'GET');
    if ($pc === 503) { $stubOk = true; break; }
    usleep(200000);
}
ck('7a stub ingress eksternal 503 terpasang', $stubOk);
$r = post('wg', 'AUDIT86-RB-FRESH', $amt7, $VALID_T, sprintf($VALID_X, $fmt($amt7)));
ck('7b hold segar saat ingress ditahan: antrean klien nol baris/kredit',
    $r[0] === 503 && logRow('wg', 'AUDIT86-RB-FRESH') === null
    && zeroFin('wg', $pel7, $pid7), "http={$r[0]}");
// swap penuh ke tree audit85 selagi ingress ditahan
$dbCfgSave = (string)file_get_contents($instances['wg']['tree'] . '/db_config.php');
sh('cp -a ' . escapeshellarg("$a85Tree/.") . ' ' . escapeshellarg($instances['wg']['tree'] . '/'));
file_put_contents($instances['wg']['tree'] . '/db_config.php', $dbCfgSave);
chmod($instances['wg']['tree'] . '/db_config.php', 0600);
file_put_contents($instances['wg']['tree'] . '/paylist/LEGACY_PAUSE', "rollback\n");
proc_terminate($stub); proc_close($stub); usleep(300000);
sh('pkill -f ' . escapeshellarg('127.0.0.1:18386') . ' || true');
usleep(500000);
ck('7c server rollback audit85 hidup', startServer('wg'));
$r = post('wg', 'AUDIT86-RB-FRESH', $amt7, $VALID_T, sprintf($VALID_X, $fmt($amt7)));
$rowRb = logRow('wg', 'AUDIT86-RB-FRESH');
ck('7d retry hold segar eligible saat rollback+jeda ditahan durabel nol kredit',
    $r[0] === 200 && !empty($r[1]['match']['legacy_pause'])
    && $rowRb && $rowRb['applied_at'] === null && zeroFin('wg', $pel7, $pid7),
    json_encode($r[1]));
$rowRbId = (int)$rowRb['id'];
$rel = releaseCli('wg', $rowRbId, $pid7, $pel7, 'AUDIT86-BUKTI-RB');
ck('7e rollback audit85 config v2 tidak dikenal: release disabled nol kredit',
    empty($rel['applied']) && zeroFin('wg', $pel7, $pid7), json_encode($rel));
[$c, $j] = webRelease('wg', $rowRbId, $pid7, 'AUDIT86-BUKTI-RB');
ck('7f rollback+jeda web beku 409 nol kredit', $c === 409 && zeroFin('wg', $pel7, $pid7),
    "http=$c " . json_encode($j));
// pulihkan audit86, antrean lestari, release tepat sekali
stopServer('wg');
sh('cp -a ' . escapeshellarg("$src/.") . ' ' . escapeshellarg($instances['wg']['tree'] . '/'));
file_put_contents($instances['wg']['tree'] . '/db_config.php', $dbCfgSave);
chmod($instances['wg']['tree'] . '/db_config.php', 0600);
@unlink($instances['wg']['tree'] . '/paylist/LEGACY_PAUSE');
ck('7g kandidat audit86 dipulihkan + server hidup', startServer('wg'));
$rowRb2 = logRow('wg', 'AUDIT86-RB-FRESH');
ck('7h antrean hold segar lestari id sama sesudah rollback/pulih',
    $rowRb2 && (int)$rowRb2['id'] === $rowRbId && $rowRb2['applied_at'] === null
    && zeroFin('wg', $pel7, $pid7));
$r = post('wg', 'AUDIT86-RB-FRESH', $amt7, $VALID_T, sprintf($VALID_X, $fmt($amt7)));
$rowRb3 = logRow('wg', 'AUDIT86-RB-FRESH');
ck('7i duplikat sesudah pulih terikat kandidat nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $rowRb3 && (int)$rowRb3['matched_id_payment'] === $pid7
    && zeroFin('wg', $pel7, $pid7), json_encode($r[1]));
$rel = releaseCli('wg', $rowRbId, $pid7, $pel7, 'AUDIT86-BUKTI-RB');
ck('7j release hold segar sesudah rollback/pulih tepat sekali',
    !empty($rel['applied']) && fin('wg', $pel7, $pid7)['pemasukan'] === 1,
    json_encode($rel));

foreach (['wg','v2'] as $n)
    ck("Z $n 918/919/920 lestari",
        qn($instances[$n]['conn'], "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);

foreach (array_keys($procs) as $n) stopServer($n);
foreach (['a86_wg_iso','a86_v2_iso','a86_restore_iso'] as $dbn) {
    $admin->select_db($dbn);
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    $ex = $admin->query("SHOW TABLES");
    while ($ex && ($row = $ex->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row[0]}`");
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
    ck("cleanup tabel DB iso $dbn kosong",
        qn($admin, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='$dbn'") === 0);
}
sh('rm -rf ' . escapeshellarg($isoRoot));
ck('cleanup tree iso terhapus', !file_exists($isoRoot));
echo "TOTAL AUDIT86 PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
