<?php
// Audit85 — harness HTTP SAPI asli TERISOLASI laptopgrt2.
// Satu otoritas release eksklusif: lock check-through-commit
// lintas DB, pin identitas DB, aktor terdaftar bertugas,
// audit JSONL tetap fsync sebelum kredit, handoff hold tanpa
// replay + closure, ingress eksternal ditahan, rollback
// penuh semua berkas, konkurensi receipt sama dua DB via
// HTTP bersamaan tepat satu kredit.
//   php audit85-harness.php [srcHtml] [audit84Tree] [rollbackDir]
// Isolasi: 2 tree + 2 DB sintetis a85_*_iso, php -S
// 127.0.0.1:18285/6, config otoritas bersama di luar kedua
// webroot iso. Produksi tidak disentuh, fixture sintetis.
error_reporting(E_ALL & ~E_DEPRECATED);
$src = $argv[1] ?? '/tmp/a85-fix-html';
$a84Tree = $argv[2] ?? '/tmp/a85-audit84-final';
$rollbackDir = $argv[3] ?? '/tmp/a85-rollback';
echo "AUDIT85 src=$src audit84=$a84Tree waktu=" . date('c') . "\n";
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

$isoRoot = '/tmp/a85-iso';
sh('rm -rf ' . escapeshellarg($isoRoot));
sh('mkdir -p ' . escapeshellarg($isoRoot));
$secret = 'AUDIT85-fixture-secret';
$instances = [
  'wg' => ['db' => 'a85_wg_iso', 'port' => 18285],
  'v2' => ['db' => 'a85_v2_iso', 'port' => 18286],
];
$tables = [];
$r = $admin->query("SHOW TABLES FROM `" . DB_NAME . "`");
while ($row = $r->fetch_array()) $tables[] = $row[0];
echo "tabel skema staging=" . count($tables) . "\n";
foreach ($instances as $name => $cfg) {
    $dbn = $cfg['db'];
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
    $tree = "$isoRoot/$name";
    sh('mkdir -p ' . escapeshellarg($tree));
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
        $db->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'AUDIT85','synthetic',NULL,'','',NULL,'AUDIT85-SEED-$id','logged','{}')");
    $instances[$name]['conn'] = $db;
    $instances[$name]['tree'] = $tree;
    echo "iso $name db=$dbn tree=$tree\n";
}
$serverId = (int)$admin->query('SELECT @@server_id AS sid')->fetch_assoc()['sid'];
$hostname = (string)$admin->query('SELECT @@hostname AS hn')->fetch_assoc()['hn'];
echo "server_id=$serverId hostname=$hostname\n";
function writeCfg($mutate = null) {
    global $isoRoot, $serverId, $hostname;
    $cfg = ['version' => 1, 'release_enabled' => true,
        'shared_filesystem' => true,
        'lock_path' => "$isoRoot/release.lock",
        'audit_log_path' => "$isoRoot/cross-audit.jsonl",
        'lock_timeout_seconds' => 10,
        'actors' => ['operator' => 'audit85-operator',
                     'backup' => 'audit85-backup'],
        'active_role' => 'operator',
        'billings' => [
            'wg' => ['schema' => 'a85_wg_iso', 'server_id' => $serverId,
                'hostname' => $hostname, 'other' => 'v2',
                'ro' => ['host' => DB_HOST, 'port' => 3306,
                    'user' => DB_USERNAME, 'password' => DB_PASSWORD]],
            'v2' => ['schema' => 'a85_v2_iso', 'server_id' => $serverId,
                'hostname' => $hostname, 'other' => 'wg',
                'ro' => ['host' => DB_HOST, 'port' => 3306,
                    'user' => DB_USERNAME, 'password' => DB_PASSWORD]],
        ]];
    if ($mutate) $cfg = $mutate($cfg);
    file_put_contents("$isoRoot/paylist-release-authority.json", json_encode($cfg));
    chmod("$isoRoot/paylist-release-authority.json", 0600);
    return $cfg;
}
function startServer($name) {
    global $instances, $isoRoot, $procs;
    $log = "$isoRoot/$name-server.log";
    $p = proc_open(['php', '-d', 'session.save_path=' . $isoRoot,
        '-d', 'opcache.enable=0',
        '-S', '127.0.0.1:' . $instances[$name]['port'],
        '-t', $instances[$name]['tree']],
        [['pipe','r'], ['file',$log,'a'], ['file',$log,'a']], $pipes);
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
    // php -S multiworker: worker bisa bertahan sesudah master
    // mati; bunuh sisa proses port ini dan tunggu port bebas.
    sh('pkill -f ' . escapeshellarg('127.0.0.1:' . $instances[$name]['port']) . ' || true');
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $instances[$name]['port'], $e, $es, 0.2);
        if (!$s) break;
        fclose($s); usleep(200000);
    }
}
foreach (['wg','v2'] as $n) ck("server SAPI $n hidup", startServer($n));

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
    return [$code, json_decode($bodyOut, true), substr($bodyOut, 0, 500)];
}
function post($inst, $dedupe, $amount, $title, $text, $type = 'payment') {
    global $instances, $secret;
    return httpRaw($instances[$inst]['port'], '/paylist/notify.php',
        json_encode(['type' => $type, 'device' => 'AUDIT85',
            'pkg' => 'com.gojek.gopaymerchant', 'dedupe_key' => $dedupe,
            'title' => $title, 'text' => $text, 'amount' => $amount,
            'notif_time' => '2026-12-17 23:00:00']),
        ["Content-Type: application/json\r\n", "X-QRIS-Secret: $secret\r\n"]);
}
$pelSeq = 999999850;
function fixture($inst, $base, $kode, $status = 'UNPAID') {
    global $instances, $pelSeq;
    $db = $instances[$inst]['conn']; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT85 Test','AUDIT85-Profile','audit85-$pel@example.invalid','6280000000003','audit85-$pel',$base,CURDATE(),'AUDIT85-fixture',0,'UNPAID',7,'AUDIT85-FAKE','5')");
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('AUDIT85-$pel',$pel,'AUDIT85 Test','AUDIT85-Profile',$base,'$status',$kode,'2026-11-01 00:00:00')");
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
    $st = $db->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_payment,applied_at,apply_note,payload_json FROM paylist_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function cli($inst, $args) {
    global $instances;
    [$rc, $out] = sh('cd ' . escapeshellarg($instances[$inst]['tree'])
        . ' && php paylist/containment_release.php ' . $args);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc] : ['ok' => false, 'applied' => false, 'note' => $out, '_rc' => $rc];
}
function releaseCli($inst, $logId, $pid, $pel, $bukti, $actor = 'audit85-operator', $extra = '') {
    $paidAt = date('Y-m-d H:00:00', time() - 3600);
    return cli($inst, '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=' . escapeshellarg($actor)
        . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$pel)
        . ' --provider=gopay ' . $extra);
}
function checkerCli($inst, $bukti, $amount, $actor = 'audit85-operator', $extra = '') {
    global $instances;
    $paidAt = date('Y-m-d H:00:00', time() - 3600);
    [$rc, $out] = sh('cd ' . escapeshellarg($instances[$inst]['tree'])
        . ' && php paylist/cross_receipt_check.php --actor=' . escapeshellarg($actor)
        . ' --evidence=' . escapeshellarg($bukti) . ' --provider=gopay'
        . ' --paid-at=' . escapeshellarg($paidAt) . ' --amount=' . (int)$amount
        . ' ' . $extra);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc] : ['decision' => '?', 'note' => $out, '_rc' => $rc];
}
// user + sesi web kedua instance: operator terdaftar + admin lain
foreach (['wg','v2'] as $inst) {
    $db = $instances[$inst]['conn'];
    $cols = []; $rr = $db->query("SHOW COLUMNS FROM users");
    while ($rr && ($cc = $rr->fetch_assoc())) $cols[] = $cc;
    foreach (['audit85-operator', 'audit85-admin-lain'] as $uname) {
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
    foreach ([['a85sess', 'audit85-operator'], ['a85sess-lain', 'audit85-admin-lain']] as [$sid, $uname]) {
        $f = $instances[$inst]['tree'] . '/a85-sess.php';
        file_put_contents($f, "<?php\nsession_save_path(" . var_export($isoRoot, true)
            . ");\nsession_id('$sid');\nsession_start();\n"
            . "\$_SESSION['username']='$uname';\n\$_SESSION['csrf_token']='a85-csrf';\n"
            . "session_write_close();\necho 'ok';\n");
        sh('php ' . escapeshellarg($f)); @unlink($f);
    }
}
function webRelease($inst, $logId, $pid, $bukti, $sid = 'a85sess', $action = 'manual-release') {
    global $instances;
    $body = http_build_query(['log_id' => $logId, 'action' => $action,
        'payment_id' => $pid, 'bukti' => $bukti, 'provider' => 'gopay',
        'paid_at' => date('Y-m-d H:00:00', time() - 3600), 'csrf_token' => 'a85-csrf']);
    return httpRaw($instances[$inst]['port'], '/paylist/paylist_rematch.php', $body,
        ["Content-Type: application/x-www-form-urlencoded\r\n",
         "Cookie: PHPSESSID=$sid\r\n"]);
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
$VALID_T = 'GoPay Merchant';
$VALID_X = 'Rp%s di Intermedia Network Solution.';

// 0. manifest 33 + inventaris otoritas + heartbeat/pencairan
[$rcMan, $manOut] = sh('cd ' . escapeshellarg($instances['wg']['tree'])
    . ' && find . -type f -name "*.php" | grep -v db_config | sort | wc -l');
ck('0a tree kandidat 33 berkas php', (int)trim($manOut) === 33, trim($manOut));
$r = post('wg', 'AUDIT85-HB', null, '', '', 'heartbeat');
ck('0b heartbeat logged', $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged');
[$pel0, $pid0, $amt0] = fixture('wg', 124000, 851);
$r = post('wg', 'AUDIT85-PAYOUT', $amt0, 'Pencairan dana berhasil',
    'Proses pencairan dana sebesar Rp' . $fmt($amt0) . ' telah selesai.');
ck('0c pencairan audit80 nol finansial', ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && zeroFin('wg', $pel0, $pid0), json_encode($r[1]));

// 1. Config kosong/absent = release disabled semua jalur
@unlink("$isoRoot/paylist-release-authority.json");
[$pel1, $pid1, $amt1] = fixture('wg', 135000, 852);
$r = post('wg', 'AUDIT85-A', $amt1, $VALID_T, sprintf($VALID_X, $fmt($amt1)));
$rowA = logRow('wg', 'AUDIT85-A');
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A');
ck('1a tanpa config CLI release disabled nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED'
    && zeroFin('wg', $pel1, $pid1), json_encode($rel));
[$c, $j] = webRelease('wg', (int)$rowA['id'], $pid1, 'AUDIT85-BUKTI-A');
ck('1b tanpa config web release disabled nol kredit (bypass mati)',
    empty($j['applied']) && ($j['authority_decision'] ?? '') === 'BLOCK_DISABLED'
    && zeroFin('wg', $pel1, $pid1), "http=$c " . json_encode($j));
$chk = checkerCli('wg', 'AUDIT85-BUKTI-A', $amt1);
ck('1c tanpa config checker BLOCK', ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE'
    && ($chk['_rc'] ?? 0) === 3, json_encode($chk));

// 2. Config sah: aktor, caller-supplied, pin mismatch, audit gagal, lock sibuk
writeCfg();
[$rcInv, $invOut] = sh('cd ' . escapeshellarg($instances['wg']['tree'])
    . ' && php paylist/route_inventory.php --label=audit85-wg-iso');
$inv = json_decode(trim($invOut), true);
ck('2a inventaris: otoritas PRESENT, server_id pin, rute aktual UNKNOWN',
    $rcInv === 0 && ($inv['markers']['../paylist-release-authority.json'] ?? '') === 'PRESENT'
    && ($inv['files']['paylist/release_authority.php'] ?? 'ABSENT') !== 'ABSENT'
    && (int)($inv['db']['server_id'] ?? 0) === $serverId
    && ($inv['actual_route_proven'] ?? true) === false
    && strpos($invOut, DB_PASSWORD) === false);
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A', 'orang-asing');
ck('2b aktor tak terdaftar ditolak nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && zeroFin('wg', $pel1, $pid1), json_encode($rel));
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A', 'audit85-backup');
ck('2c backup tidak bertugas ditolak (mutually exclusive) nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && zeroFin('wg', $pel1, $pid1), json_encode($rel));
[$c, $j] = webRelease('wg', (int)$rowA['id'], $pid1, 'AUDIT85-BUKTI-A', 'a85sess-lain');
ck('2d web admin bukan operator terdaftar ditolak nol kredit',
    empty($j['applied']) && ($j['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && zeroFin('wg', $pel1, $pid1), "http=$c " . json_encode($j));
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A',
    'audit85-operator', '--cross-db=a85_v2_iso');
ck('2e CLI --cross-db caller-supplied ditolak nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_CALLER_SUPPLIED'
    && zeroFin('wg', $pel1, $pid1), json_encode($rel));
$chk = checkerCli('wg', 'AUDIT85-BUKTI-A', $amt1, 'audit85-operator',
    '--other-db=a85_v2_iso');
ck('2f checker --other-db caller-supplied ditolak',
    ($chk['decision'] ?? '') === 'BLOCK_CALLER_SUPPLIED' && ($chk['_rc'] ?? 0) === 3);
$chk = checkerCli('wg', 'AUDIT85-BUKTI-A', $amt1);
ck('2g checker pin config ALLOW + audit tertulis',
    ($chk['decision'] ?? '') === 'ALLOW_OPERATOR_SINGLE'
    && !empty($chk['audit_written']) && ($chk['other_db'] ?? '') === 'a85_v2_iso'
    && ($chk['_rc'] ?? 0) === 0, json_encode($chk));
// pin mismatch: server_id billing lain salah
writeCfg(function ($cfg) { $cfg['billings']['v2']['server_id'] = 999999; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A');
ck('2h pin server_id billing lain mismatch BLOCK nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_PIN_MISMATCH'
    && zeroFin('wg', $pel1, $pid1), json_encode($rel));
// pin mismatch: schema saat ini tidak ada di peta
writeCfg(function ($cfg) { $cfg['billings']['wg']['schema'] = 'a85_salah_iso'; return $cfg; });
$chk = checkerCli('wg', 'AUDIT85-BUKTI-A', $amt1);
ck('2i pin schema saat ini mismatch BLOCK',
    ($chk['decision'] ?? '') === 'BLOCK_PIN_MISMATCH' && ($chk['_rc'] ?? 0) === 3,
    json_encode($chk));
// audit path gagal (direktori): nol kredit sebelum inner
sh('mkdir -p ' . escapeshellarg("$isoRoot/audit-dir"));
writeCfg(function ($cfg) use ($isoRoot) { $cfg['audit_log_path'] = "$isoRoot/audit-dir"; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A');
ck('2j audit JSONL gagal tertulis = nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_AUDIT'
    && zeroFin('wg', $pel1, $pid1), json_encode($rel));
// audit path di dalam webroot ditolak config
writeCfg(function ($cfg) use ($isoRoot) { $cfg['audit_log_path'] = "$isoRoot/wg/cross-audit.jsonl"; return $cfg; });
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A');
ck('2k audit path dalam webroot = release disabled nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED'
    && zeroFin('wg', $pel1, $pid1), json_encode($rel));
// lock sibuk melewati timeout
writeCfg(function ($cfg) { $cfg['lock_timeout_seconds'] = 2; return $cfg; });
$lockFh = fopen("$isoRoot/release.lock", 'cb');
flock($lockFh, LOCK_EX);
$t0 = microtime(true);
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A');
$elapsed = microtime(true) - $t0;
flock($lockFh, LOCK_UN); fclose($lockFh);
ck('2l lock sibuk timeout fail-closed nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_LOCK_BUSY'
    && $elapsed >= 1.8 && zeroFin('wg', $pel1, $pid1),
    'elapsed=' . round($elapsed, 1) . ' ' . json_encode($rel));
// release sah tepat sekali + retry idempoten + audit hash saja
writeCfg();
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A');
ck('2m release otoritas sah tepat sekali',
    !empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'ALLOW_OPERATOR_SINGLE'
    && !empty($rel['authority_outcome_audited'])
    && fin('wg', $pel1, $pid1)['pemasukan'] === 1, json_encode($rel));
$rel = releaseCli('wg', (int)$rowA['id'], $pid1, $pel1, 'AUDIT85-BUKTI-A');
ck('2n retry tuple sama idempoten nol kredit kedua',
    !empty($rel['applied']) && fin('wg', $pel1, $pid1)['pemasukan'] === 1,
    json_encode($rel));
$auditBody = (string)@file_get_contents("$isoRoot/cross-audit.jsonl");
ck('2o audit JSONL decision+outcome hash saja tanpa bukti mentah/secret',
    substr_count($auditBody, '"kind":"release_decision"') >= 1
    && substr_count($auditBody, '"kind":"release_outcome"') >= 1
    && strpos($auditBody, 'AUDIT85-BUKTI') === false
    && strpos($auditBody, DB_PASSWORD) === false);

// 3. Konkurensi HTTP bersamaan receipt sama lintas dua DB
$amt3 = 157000 + (int)ceil(157000 * 0.007) + 853;
$rW = post('wg', 'AUDIT85-X-WG', $amt3, $VALID_T, sprintf($VALID_X, $fmt($amt3)));
$rV = post('v2', 'AUDIT85-X-V2', $amt3, $VALID_T, sprintf($VALID_X, $fmt($amt3)));
ck('3a route-hold kedua DB 0 kandidat nol finansial',
    !empty($rW[1]['match']['route_hold']) && !empty($rV[1]['match']['route_hold']));
[$pel3w, $pid3w] = fixture('wg', 157000, 853);
[$pel3v, $pid3v] = fixture('v2', 157000, 853);
$log3w = (int)logRow('wg', 'AUDIT85-X-WG')['id'];
$log3v = (int)logRow('v2', 'AUDIT85-X-V2')['id'];
function webReq($inst, $logId, $pid, $bukti) {
    global $instances;
    $body = http_build_query(['log_id' => $logId, 'action' => 'manual-release',
        'payment_id' => $pid, 'bukti' => $bukti, 'provider' => 'gopay',
        'paid_at' => date('Y-m-d H:00:00', time() - 3600), 'csrf_token' => 'a85-csrf']);
    return "POST /paylist/paylist_rematch.php HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        . "Content-Type: application/x-www-form-urlencoded\r\n"
        . "Cookie: PHPSESSID=a85sess\r\n"
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
}
$sW = fsockopen('127.0.0.1', 18285, $e, $es, 5);
$sV = fsockopen('127.0.0.1', 18286, $e, $es, 5);
fwrite($sW, webReq('wg', $log3w, $pid3w, 'AUDIT85-BUKTI-X-SAMA'));
fwrite($sV, webReq('v2', $log3v, $pid3v, 'AUDIT85-BUKTI-X-SAMA'));
$raws = ['wg' => '', 'v2' => ''];
$streams = ['wg' => $sW, 'v2' => $sV];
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
$resp = [];
foreach ($raws as $k => $raw) {
    $pos = strpos($raw, "\r\n\r\n");
    $resp[$k] = json_decode($pos === false ? '' : substr($raw, $pos + 4), true);
}
$appliedCount = (!empty($resp['wg']['applied']) ? 1 : 0)
    + (!empty($resp['v2']['applied']) ? 1 : 0);
$totalMasuk = fin('wg', $pel3w, $pid3w)['pemasukan']
    + fin('v2', $pel3v, $pid3v)['pemasukan'];
$loser = !empty($resp['wg']['applied']) ? $resp['v2'] : $resp['wg'];
ck('3b HTTP bersamaan receipt sama dua DB: tepat satu kredit',
    $appliedCount === 1 && $totalMasuk === 1,
    'wg=' . json_encode($resp['wg']) . ' v2=' . json_encode($resp['v2']));
ck('3c pihak kalah BLOCK_OTHER_DB nol kredit kedua',
    empty($loser['applied'])
    && ($loser['authority_decision'] ?? '') === 'BLOCK_OTHER_DB',
    json_encode($loser));
// CLI sesudahnya receipt sama di billing kalah juga BLOCK
$loserInst = !empty($resp['wg']['applied']) ? 'v2' : 'wg';
$rel = $loserInst === 'v2'
    ? releaseCli('v2', $log3v, $pid3v, $pel3v, 'AUDIT85-BUKTI-X-SAMA')
    : releaseCli('wg', $log3w, $pid3w, $pel3w, 'AUDIT85-BUKTI-X-SAMA');
ck('3d CLI receipt sama sesudah konkurensi BLOCK nol ganda',
    empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_OTHER_DB'
    && fin('wg', $pel3w, $pid3w)['pemasukan'] + fin('v2', $pel3v, $pid3v)['pemasukan'] === 1,
    json_encode($rel));

// 4. Handoff hold tanpa replay + closure hold asal
$amt4 = 168000 + (int)ceil(168000 * 0.007) + 854;
$r = post('wg', 'AUDIT85-HANDOFF-HOLD', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
ck('4a hold asal WG route-hold, belum ada baris/event di v2',
    !empty($r[1]['match']['route_hold'])
    && logRow('v2', 'AUDIT85-HANDOFF-HOLD') === null);
[$pel4v, $pid4v] = fixture('v2', 168000, 854);
$paidAt4 = date('Y-m-d H:00:00', time() - 3600);
$rel = cli('v2', '--handoff-hold-dedupe=AUDIT85-HANDOFF-HOLD'
    . ' --payment=' . $pid4v . ' --actor=audit85-operator'
    . ' --evidence=AUDIT85-BUKTI-HANDOFF --paid-at=' . escapeshellarg($paidAt4)
    . ' --target=' . $pel4v . ' --provider=gopay');
$holdW = logRow('wg', 'AUDIT85-HANDOFF-HOLD');
ck('4b handoff rekonsiliasi v2 tepat sekali tanpa posting event ke v2',
    !empty($rel['applied']) && fin('v2', $pel4v, $pid4v)['pemasukan'] === 1
    && logRow('v2', 'AUDIT85-HANDOFF-HOLD') === null
    && (int)($rel['handoff_hold_log_id'] ?? 0) === (int)$holdW['id']
    && ($rel['handoff_from_billing'] ?? '') === 'wg',
    json_encode($rel));
$auditBody = (string)file_get_contents("$isoRoot/cross-audit.jsonl");
ck('4c linkage durabel audit: outcome handoff hold asal -> v2',
    strpos($auditBody, '"handoff_hold_dedupe_key":"AUDIT85-HANDOFF-HOLD"') !== false
    && strpos($auditBody, '"closure":"handoff_settled_close_origin_hold"') !== false);
$rel = cli('wg', '--close-hold --log=' . (int)$holdW['id']
    . ' --actor=audit85-operator --evidence=AUDIT85-BUKTI-HANDOFF'
    . ' --paid-at=' . escapeshellarg($paidAt4) . ' --provider=gopay');
$holdW2 = logRow('wg', 'AUDIT85-HANDOFF-HOLD');
ck('4d closure hold asal WG tanpa replay nol kredit WG',
    !empty($rel['ok']) && empty($rel['applied'])
    && strpos((string)$holdW2['apply_note'], 'audit85 handoff-closed:') === 0
    && $holdW2['applied_at'] === null,
    json_encode($rel));
$r = post('wg', 'AUDIT85-HANDOFF-HOLD', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
ck('4e duplikat hold tertutup ack ambiguous nol kredit/forward',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous',
    json_encode($r[1]));
[$pel4w, $pid4w] = fixture('wg', 168000, 854);
[$c, $j] = webRelease('wg', (int)$holdW['id'], $pid4w, 'AUDIT85-BUKTI-HANDOFF');
ck('4f web atas hold tertutup 409 handoff_closed nol kredit',
    $c === 409 && ($j['error'] ?? '') === 'handoff_closed'
    && zeroFin('wg', $pel4w, $pid4w), "http=$c " . json_encode($j));
$rel = releaseCli('wg', (int)$holdW['id'], $pid4w, $pel4w, 'AUDIT85-BUKTI-HANDOFF');
ck('4g CLI release hold tertutup ditolak nol kredit',
    empty($rel['applied']) && zeroFin('wg', $pel4w, $pid4w)
    && fin('v2', $pel4v, $pid4v)['pemasukan'] === 1, json_encode($rel));

// 5. Jeda legacy + hold eksternal luar webroot (kandidat)
[$pel5, $pid5, $amt5] = fixture('wg', 179000, 855);
file_put_contents("$isoRoot/PAYLIST_INGRESS_HOLD", "audit85\n");
$r = post('wg', 'AUDIT85-PAUSE', $amt5, $VALID_T, sprintf($VALID_X, $fmt($amt5)));
$rowP = logRow('wg', 'AUDIT85-PAUSE');
ck('5a hold eksternal: ingress ditahan durabel ambiguous nol kredit',
    $r[0] === 200 && !empty($r[1]['match']['legacy_pause'])
    && $rowP && $rowP['matched_id_payment'] === null
    && zeroFin('wg', $pel5, $pid5), json_encode($r[1]));
[$c, $j] = webRelease('wg', (int)$rowP['id'], $pid5, 'AUDIT85-BUKTI-PAUSE');
ck('5b jeda: web beku 409 nol kredit', $c === 409
    && ($j['error'] ?? '') === 'legacy_pause' && zeroFin('wg', $pel5, $pid5));
$rel = releaseCli('wg', (int)$rowP['id'], $pid5, $pel5, 'AUDIT85-BUKTI-PAUSE');
ck('5c jeda: CLI otoritas release baris tertahan tepat sekali',
    !empty($rel['applied']) && fin('wg', $pel5, $pid5)['pemasukan'] === 1,
    json_encode($rel));
@unlink("$isoRoot/PAYLIST_INGRESS_HOLD");

// 6. Rollback penuh semua berkas, ingress eksternal ditahan
[$pel6, $pid6, $amt6] = fixture('wg', 190000, 856);
$rbNotify = "$rollbackDir/notify.php.patched";
ck('6a berkas notify legacy audit80 tersedia hash baseline',
    is_file($rbNotify)
    && hash_file('sha256', $rbNotify) === '6e4682a853098f232309e1759f2be409fbf2dd77e763d79bf9476fdfe2eacebf'
    && strpos((string)file_get_contents($rbNotify), 'LEGACY_PAUSE') === false);
// stub ingress eksternal 503 (simulasi route/WAF/proxy hold)
file_put_contents("$isoRoot/hold-router.php",
    "<?php http_response_code(503); header('Content-Type: application/json');"
    . " echo json_encode(['ok'=>false,'error'=>'ingress_hold_external']);");
stopServer('wg');
for ($i = 0; $i < 50; $i++) {
    $s = @fsockopen('127.0.0.1', 18285, $e, $es, 0.2);
    if (!$s) break;
    fclose($s); usleep(200000);
}
$stub = proc_open(['php', '-S', '127.0.0.1:18285', "$isoRoot/hold-router.php"],
    [['pipe','r'], ['file',"$isoRoot/stub.log",'a'], ['file',"$isoRoot/stub.log",'a']], $pipes);
$stubOk = false;
for ($i = 0; $i < 50; $i++) {
    [$pc] = httpRaw(18285, '/hold-probe', '', [], 'GET');
    if ($pc === 503) { $stubOk = true; break; }
    usleep(200000);
}
ck('6b0 stub ingress eksternal 503 terpasang di port wg', $stubOk);
$r = post('wg', 'AUDIT85-RB', $amt6, $VALID_T, sprintf($VALID_X, $fmt($amt6)));
ck('6b ingress eksternal ditahan 503: event antrean klien, nol baris/kredit',
    $r[0] === 503 && logRow('wg', 'AUDIT85-RB') === null
    && zeroFin('wg', $pel6, $pid6), "http={$r[0]} " . json_encode($r[1]));
// swap PENUH tree wg ke baseline audit84 selagi ingress ditahan
$dbCfgSave = (string)file_get_contents($instances['wg']['tree'] . '/db_config.php');
sh('cp -a ' . escapeshellarg("$a84Tree/.") . ' ' . escapeshellarg($instances['wg']['tree'] . '/'));
@unlink($instances['wg']['tree'] . '/paylist/release_authority.php');
file_put_contents($instances['wg']['tree'] . '/db_config.php', $dbCfgSave);
chmod($instances['wg']['tree'] . '/db_config.php', 0600);
file_put_contents($instances['wg']['tree'] . '/paylist/LEGACY_PAUSE', "rollback\n");
[$rcHash, $hashOut] = sh('cd ' . escapeshellarg($a84Tree)
    . ' && find . -type f ! -name db_config.php | sort | while read f; do sha256sum "$f"; done');
$allMatch = true; $nFiles = 0;
foreach (array_filter(explode("\n", trim($hashOut))) as $line) {
    if (!preg_match('/^([0-9a-f]{64})  (.+)$/', trim($line), $m)) continue;
    $nFiles++;
    $target = $instances['wg']['tree'] . '/' . preg_replace('#^\./#', '', $m[2]);
    if (!is_file($target) || hash_file('sha256', $target) !== $m[1]) $allMatch = false;
}
ck('6c rollback penuh: semua berkas baseline audit84 hash persis, otoritas ABSENT',
    $allMatch && $nFiles === 32
    && !is_file($instances['wg']['tree'] . '/paylist/release_authority.php'),
    "n=$nFiles");
// release disabled selama rollback: CLI audit84 tanpa cross args ditolak
$rowP2 = logRow('wg', 'AUDIT85-PAUSE');
$rel = releaseCli('wg', (int)$rowP2['id'], $pid5, $pel5, 'AUDIT85-BUKTI-RB');
ck('6d rollback: CLI release tanpa otoritas/cross ditolak nol kredit baru',
    empty($rel['applied']) && fin('wg', $pel5, $pid5)['pemasukan'] === 1,
    json_encode($rel));
proc_terminate($stub); proc_close($stub); usleep(300000);
ck('6e server rollback audit84 hidup sesudah hold dicabut terkendali',
    startServer('wg'));
$r = post('wg', 'AUDIT85-RB', $amt6, $VALID_T, sprintf($VALID_X, $fmt($amt6)));
$rowRb = logRow('wg', 'AUDIT85-RB');
ck('6f retry antrean sesudah rollback+jeda: ditahan durabel nol kredit',
    $r[0] === 200 && !empty($r[1]['match']['legacy_pause'])
    && $rowRb && $rowRb['applied_at'] === null && zeroFin('wg', $pel6, $pid6),
    json_encode($r[1]));
[$c, $j] = webRelease('wg', (int)$rowRb['id'], $pid6, 'AUDIT85-BUKTI-RB');
ck('6g rollback+jeda: web beku 409 nol kredit',
    $c === 409 && zeroFin('wg', $pel6, $pid6), "http=$c");
// pulihkan kandidat penuh, cabut jeda, retry + release tepat sekali
stopServer('wg');
sh('cp -a ' . escapeshellarg("$src/.") . ' ' . escapeshellarg($instances['wg']['tree'] . '/'));
file_put_contents($instances['wg']['tree'] . '/db_config.php', $dbCfgSave);
chmod($instances['wg']['tree'] . '/db_config.php', 0600);
@unlink($instances['wg']['tree'] . '/paylist/LEGACY_PAUSE');
ck('6h kandidat audit85 dipulihkan penuh + server hidup', startServer('wg')
    && is_file($instances['wg']['tree'] . '/paylist/release_authority.php'));
$r = post('wg', 'AUDIT85-RB', $amt6, $VALID_T, sprintf($VALID_X, $fmt($amt6)));
$rowRb2 = logRow('wg', 'AUDIT85-RB');
ck('6i duplikat sesudah pulih menilai ulang terikat kandidat nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $rowRb2 && (int)$rowRb2['matched_id_payment'] === $pid6
    && zeroFin('wg', $pel6, $pid6), json_encode($r[1]));
$rel = releaseCli('wg', (int)$rowRb2['id'], $pid6, $pel6, 'AUDIT85-BUKTI-RB');
ck('6j release otoritas sesudah rollback/pulih tepat sekali',
    !empty($rel['applied']) && fin('wg', $pel6, $pid6)['pemasukan'] === 1,
    json_encode($rel));

foreach (['wg','v2'] as $n)
    ck("Z $n 918/919/920 lestari",
        qn($instances[$n]['conn'], "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);

foreach (array_keys($procs) as $n) stopServer($n);
foreach ($instances as $name => $cfg) {
    $admin->select_db($cfg['db']);
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    $ex = $admin->query("SHOW TABLES");
    while ($ex && ($row = $ex->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row[0]}`");
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
    ck("cleanup tabel DB iso $name kosong",
        qn($admin, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='{$cfg['db']}'") === 0);
}
sh('rm -rf ' . escapeshellarg($isoRoot));
ck('cleanup tree iso terhapus', !file_exists($isoRoot));
echo "TOTAL AUDIT85 PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
