<?php
// Audit87 terintegrasi fase executor — harness HTTP+CLI
// terisolasi laptopgrt2 (container MariaDB iso TLS CA).
// Executor tetap warganet -> tujuan v2new, journal kontinuitas,
// origin-pending duplikat, UNKNOWN tri-state + takeover Ridwan
// uid CLI berbeda (1001) via grup authority terpin.
error_reporting(E_ALL & ~E_DEPRECATED);
$src = $argv[1] ?? '/tmp/a87x-fix-html';
echo "AUDIT87X src=$src waktu=" . date('c') . "\n";
require $src . '/db_config.php';
foreach (['DB_HOST','DB_USERNAME','DB_PASSWORD','DB_NAME'] as $c)
    if (!defined($c)) { echo "ABORT konstanta $c\n"; exit(2); }
if (stripos(DB_NAME, 'staging') === false
    && !(DB_NAME === 'a87_restore_iso' && DB_HOST === '172.21.0.87')) {
    echo "ABORT sumber bukan staging/iso restore\n"; exit(2); }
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

$isoRoot = '/tmp/a87x-iso';
$roUsers = ['warganet' => 'a87x_ro_wg', 'v2new' => 'a87x_ro_v2'];
$roPass = 'REDACTED';
$writers = ['warganet' => ['a87x_wg_writer', 'REDACTED'],
            'v2new' => ['a87x_v2_writer', 'REDACTED']];
sh('rm -rf ' . escapeshellarg($isoRoot));
sh('mkdir -p ' . escapeshellarg($isoRoot));
sh('cp /tmp/a87-ca/ca.pem ' . escapeshellarg("$isoRoot/ca.pem"));
chmod("$isoRoot/ca.pem", 0644);
sh('chgrp 1001 ' . escapeshellarg($isoRoot));
chmod($isoRoot, 0750);
$secret = 'REDACTED';
$instances = [
  'warganet' => ['db' => 'a87x_wg_iso', 'port' => 18487],
  'v2new' => ['db' => 'a87x_v2_iso', 'port' => 18488],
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
    sh('chgrp 1001 ' . escapeshellarg("$tree/db_config.php"));
    chmod("$tree/db_config.php", 0640);
    sh('chmod -R a+rX ' . escapeshellarg($tree));
    $db = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, $dbn);
    $db->query("SET @paylist_writer_version = 2");
    $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('"
        . hash('sha256', $secret) . "')");
    foreach ([918, 919, 920] as $id)
        $db->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'AUDIT87X','synthetic',NULL,'','',NULL,'AUDIT87X-SEED-$id','logged','{}')");
    $instances[$name]['conn'] = $db;
    $instances[$name]['tree'] = $tree;
    echo "iso $name db=$dbn tree=$tree\n";
}
$serverId = (int)$admin->query('SELECT @@server_id AS sid')->fetch_assoc()['sid'];
$hostname = (string)$admin->query('SELECT @@hostname AS hn')->fetch_assoc()['hn'];
echo "server_id=$serverId hostname=$hostname\n";
$journalIdentity = null; $lockIdentity = null;
function writeCfg($activeRole = 'operator', $destV2 = true, $mutate = null, $enabled = true) {
    global $isoRoot, $serverId, $hostname, $roUsers, $roPass, $writers,
        $journalIdentity, $lockIdentity;
    $mk = function ($billing, $schema, $other) use ($isoRoot, $serverId, $hostname, $roUsers, $roPass, $writers) {
        return ['schema' => $schema, 'server_id' => $serverId,
            'hostname' => $hostname, 'account' => 'warganet', 'other' => $other,
            'ro' => ['host' => DB_HOST, 'port' => 3306, 'user' => $roUsers[$billing],
                'password' => $roPass, 'connect_timeout_seconds' => 3,
                'require_tls' => true, 'ssl_ca' => "$isoRoot/ca.pem",
                'ssl_verify_host' => DB_HOST],
            'writer' => ['host' => DB_HOST, 'port' => 3306,
                'user' => $writers[$billing][0], 'password' => $writers[$billing][1],
                'connect_timeout_seconds' => 3, 'require_tls' => true,
                'ssl_ca' => "$isoRoot/ca.pem", 'ssl_verify_host' => DB_HOST]];
    };
    $cfg = ['version' => 3, 'environment' => 'staging',
        'authority_id' => 'audit87-iso-authority',
        'release_enabled' => $enabled,
        'shared_filesystem' => true, 'allow_fault_injection' => true,
        'trusted_owner_uid' => 0, 'trusted_group_gid' => 1001,
        'executor_billing' => 'warganet',
        'destination_release_enabled' => ['warganet' => true, 'v2new' => $destV2],
        'lock_path' => "$isoRoot/release.lock",
        'audit_log_path' => "$isoRoot/cross-audit.jsonl",
        'journal_identity' => $journalIdentity
            ?? ['device' => 0, 'inode' => 1, 'genesis_sha256' => str_repeat('0', 64)],
        'lock_identity' => $lockIdentity ?? ['device' => 0, 'inode' => 1],
        'lock_timeout_seconds' => 10,
        'actors' => ['operator' => 'Izzudin', 'backup' => 'Ridwan'],
        'cli_actor_uids' => ['Izzudin' => [0], 'Ridwan' => [1001]],
        'active_role' => $activeRole,
        'billings' => [
            'warganet' => $mk('warganet', 'a87x_wg_iso', 'v2new'),
            'v2new' => $mk('v2new', 'a87x_v2_iso', 'warganet'),
        ]];
    if ($mutate) $cfg = $mutate($cfg);
    file_put_contents("$isoRoot/paylist-release-authority.json", json_encode($cfg));
    sh('chgrp 1001 ' . escapeshellarg("$isoRoot/paylist-release-authority.json"));
    chmod("$isoRoot/paylist-release-authority.json", 0640);
    return $cfg;
}
function startServer($name) {
    global $instances, $isoRoot, $procs;
    $log = "$isoRoot/$name-server.log";
    $env = getenv(); $env['PHP_CLI_SERVER_WORKERS'] = '4';
    $p = proc_open(['php', '-d', 'session.save_path=' . "$isoRoot/$name-sess",
        '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $instances[$name]['port'],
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
}
foreach (array_keys($instances) as $n)
    ck("server SAPI $n hidup sesi terpisah", startServer($n));

function httpRaw($port, $path, $body, $headers, $method = 'POST') {
    $req = "$method $path HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        . implode('', $headers)
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    $s = @fsockopen('127.0.0.1', $port, $e, $es, 5);
    if (!$s) return [0, null, 'connect gagal'];
    fwrite($s, $req); stream_set_timeout($s, 25);
    $raw = '';
    while (!feof($s)) { $c = fread($s, 8192); if ($c === false || $c === '') break; $raw .= $c; }
    fclose($s);
    $code = 0; if (preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m)) $code = (int)$m[1];
    $pos = strpos($raw, "\r\n\r\n");
    $bodyOut = $pos === false ? '' : substr($raw, $pos + 4);
    return [$code, json_decode($bodyOut, true), substr($bodyOut, 0, 1000)];
}
function post($inst, $dedupe, $amount, $title, $text, $type = 'payment') {
    global $instances, $secret;
    return httpRaw($instances[$inst]['port'], '/paylist/notify.php',
        json_encode(['type' => $type, 'device' => 'AUDIT87X',
            'pkg' => 'com.gojek.gopaymerchant', 'dedupe_key' => $dedupe,
            'title' => $title, 'text' => $text, 'amount' => $amount,
            'notif_time' => '2026-12-18 01:00:00']),
        ["Content-Type: application/json\r\n", "X-QRIS-Secret: $secret\r\n"]);
}
$pelSeq = 999999870;
function fixture($inst, $base, $kode, $status = 'UNPAID') {
    global $instances, $pelSeq;
    $db = $instances[$inst]['conn']; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT87X Test','AUDIT87X-Profile','audit87-$pel@example.invalid','6280000000003','audit87-$pel',$base,CURDATE(),'REDACTED',0,'UNPAID',7,'AUDIT87X-FAKE','5')");
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('AUDIT87X-$pel',$pel,'AUDIT87X Test','AUDIT87X-Profile',$base,'$status',$kode,'2026-11-01 00:00:00')");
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
function cli($inst, $args, $envPrefix = '', $asUid = null) {
    global $instances;
    $uidPrefix = $asUid === null ? ''
        : 'setpriv --reuid=' . (int)$asUid . ' --regid=1001 --clear-groups ';
    [$rc, $out] = sh('cd ' . escapeshellarg($instances[$inst]['tree'])
        . ' && ' . $envPrefix . $uidPrefix . 'php paylist/containment_release.php ' . $args);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc, '_raw' => $out]
        : ['ok' => false, 'applied' => false, 'note' => $out, '_rc' => $rc, '_raw' => $out];
}
function relArgs($logId, $pid, $pel, $bukti, $actor = 'Izzudin', $extra = '') {
    global $paidAtFixed;
    return '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=' . escapeshellarg($actor)
        . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAtFixed)
        . ' --target=' . escapeshellarg((string)$pel)
        . ' --provider=gopay ' . $extra;
}
function checkerCli($inst, $bukti, $amount, $actor = 'Izzudin', $dest = '') {
    global $instances, $paidAtFixed;
    [$rc, $out] = sh('cd ' . escapeshellarg($instances[$inst]['tree'])
        . ' && php paylist/cross_receipt_check.php --actor=' . escapeshellarg($actor)
        . ' --evidence=' . escapeshellarg($bukti) . ' --provider=gopay'
        . ' --paid-at=' . escapeshellarg($paidAtFixed) . ' --amount=' . (int)$amount
        . ($dest !== '' ? ' --destination-billing=' . escapeshellarg($dest) : ''));
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc] : ['decision' => '?', 'note' => $out, '_rc' => $rc];
}
foreach (array_keys($instances) as $inst) {
    $db = $instances[$inst]['conn'];
    $cols = []; $rr = $db->query("SHOW COLUMNS FROM users");
    while ($rr && ($cc = $rr->fetch_assoc())) $cols[] = $cc;
    foreach (['Izzudin', 'Ridwan'] as $uname) {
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
    foreach ([['a87sessIzzudin', 'Izzudin'], ['a87sessRidwan', 'Ridwan']] as [$sid, $uname]) {
        $f = $instances[$inst]['tree'] . '/a87x-sess.php';
        file_put_contents($f, "<?php\nsession_save_path(" . var_export("$isoRoot/$inst-sess", true)
            . ");\nsession_id('$sid');\nsession_start();\n"
            . "\$_SESSION['username']='$uname';\n\$_SESSION['csrf_token']='a87x-csrf';\n"
            . "session_write_close();\necho 'ok';\n");
        sh('php ' . escapeshellarg($f)); @unlink($f);
    }
}
function webRelease($inst, $logId, $pid, $bukti, $sid = 'a87sessIzzudin') {
    global $instances, $paidAtFixed;
    $body = http_build_query(['log_id' => $logId, 'action' => 'manual-release',
        'payment_id' => $pid, 'bukti' => $bukti, 'provider' => 'gopay',
        'paid_at' => $paidAtFixed, 'csrf_token' => 'a87x-csrf']);
    return httpRaw($instances[$inst]['port'], '/paylist/paylist_rematch.php', $body,
        ["Content-Type: application/x-www-form-urlencoded\r\n",
         "Cookie: PHPSESSID=$sid\r\n"]);
}
function journalRecords() {
    global $isoRoot; $out = [];
    foreach (explode("\n", (string)@file_get_contents("$isoRoot/cross-audit.jsonl")) as $line) {
        $rec = json_decode(trim($line), true);
        if (is_array($rec)) $out[] = $rec;
    }
    return $out;
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
$VALID_T = 'GoPay Merchant';
$VALID_X = 'Rp%s di Intermedia Network Solution.';

// 0-1 tanpa config + provisi genesis
$r = post('warganet', 'AUDIT87X-HB', null, '', '', 'heartbeat');
ck('0 heartbeat HTTP logged', $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged');
[$pel0, $pid0, $amt0] = fixture('warganet', 124000, 871);
$r = post('warganet', 'AUDIT87X-A', $amt0, $VALID_T, sprintf($VALID_X, $fmt($amt0)));
$rowA = logRow('warganet', 'AUDIT87X-A');
$rel = cli('warganet', relArgs((int)$rowA['id'], $pid0, $pel0, 'AUDIT87X-BUKTI-A'));
ck('1a tanpa config release disabled nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED'
    && zeroFin('warganet', $pel0, $pid0), json_encode($rel));
writeCfg('operator', false, null, false);
$init = cli('warganet', '--init-journal --actor=Izzudin');
ck('1b provisi genesis journal+lock identitas terpin',
    !empty($init['ok']) && !empty($init['journal_identity']['genesis_sha256'])
    && (int)($init['lock_identity']['inode'] ?? 0) > 0, json_encode($init));
$journalIdentity = $init['journal_identity'] ?? null;
$lockIdentity = $init['lock_identity'] ?? null;
$init2 = cli('warganet', '--init-journal --actor=Izzudin');
ck('1c init ulang journal established ditolak', empty($init2['ok']), json_encode($init2));
writeCfg('operator', false);
$ident = cli('warganet', '--journal-identity');
ck('1d journal identity rantai genesis terverifikasi',
    !empty($ident['ok']) && (int)($ident['seq'] ?? -1) === 0
    && ($ident['executor_billing'] ?? '') === 'warganet', json_encode($ident));

// 2 destination v2 disabled: karantina aman, executor tetap
[$pelV, $pidV, $amtV] = fixture('v2new', 135000, 872);
$r = post('v2new', 'AUDIT87X-V2DIS', $amtV, $VALID_T, sprintf($VALID_X, $fmt($amtV)));
$rowV = logRow('v2new', 'AUDIT87X-V2DIS');
ck('2a invoice v2 sah HTTP karantina terikat nol auto-apply',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($rowV['matched_id_payment'] ?? 0) === $pidV
    && zeroFin('v2new', $pelV, $pidV), json_encode($r[1]));
$rel = cli('warganet', relArgs((int)$rowV['id'], $pidV, $pelV, 'AUDIT87X-BUKTI-V2DIS',
    'Izzudin', '--destination-billing=v2new'));
ck('2b tujuan v2 disabled eksplisit BLOCK karantina aman',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_DESTINATION_DISABLED'
    && zeroFin('v2new', $pelV, $pidV), json_encode($rel));
$rel = cli('v2new', relArgs((int)$rowV['id'], $pidV, $pelV, 'AUDIT87X-BUKTI-V2DIS'));
ck('2c CLI non-eksekutor v2 ditolak keras',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_NON_EXECUTOR'
    && zeroFin('v2new', $pelV, $pidV), json_encode($rel));
[$c, $j] = webRelease('v2new', (int)$rowV['id'], $pidV, 'AUDIT87X-BUKTI-V2DIS');
ck('2d web non-eksekutor v2 ditolak keras HTTP',
    empty($j['applied']) && ($j['authority_decision'] ?? '') === 'BLOCK_NON_EXECUTOR'
    && zeroFin('v2new', $pelV, $pidV), "http=$c " . json_encode($j));
[$rcList, $listOut] = sh('cd ' . escapeshellarg($instances['v2new']['tree'])
    . ' && php paylist/containment_release.php --list');
ck('2e antrean karantina v2 terlihat SLA 24 jam',
    strpos($listOut, '"id":"' . (int)$rowV['id'] . '"') !== false
    && strpos($listOut, 'sla_review_max=24h') !== false, $listOut);

// 3 executor warganet proses tujuan v2 sah (tanpa toggle)
writeCfg('operator', true);
$chk = checkerCli('warganet', 'AUDIT87X-BUKTI-V2DIS', $amtV, 'Izzudin', 'v2new');
ck('3a checker eksekutor tujuan v2 ALLOW journal',
    ($chk['decision'] ?? '') === 'ALLOW_OPERATOR_SINGLE' && !empty($chk['audit_written']),
    json_encode($chk));
$rel = cli('warganet', relArgs((int)$rowV['id'], $pidV, $pelV, 'AUDIT87X-BUKTI-V2DIS',
    'Izzudin', '--destination-billing=v2new'));
ck('3b eksekutor warganet melunasi invoice v2 sah tepat sekali',
    !empty($rel['applied']) && ($rel['authority_billing'] ?? '') === 'warganet'
    && ($rel['destination_billing'] ?? '') === 'v2new'
    && fin('v2new', $pelV, $pidV)['pemasukan'] === 1, json_encode($rel));
$originV = $rel['origin_hash'] ?? '';
$rel = cli('warganet', relArgs((int)$rowV['id'], $pidV, $pelV, 'AUDIT87X-BUKTI-V2DIS',
    'Izzudin', '--destination-billing=v2new'));
ck('3c retry tujuan v2 tuple identik idempoten',
    !empty($rel['applied']) && fin('v2new', $pelV, $pidV)['pemasukan'] === 1);
$rel = cli('warganet', relArgs((int)$rowV['id'], $pidV, $pelV, 'AUDIT87X-BUKTI-BEDA',
    'Izzudin', '--destination-billing=v2new'));
ck('3d tuple berbeda origin v2 BLOCK konflik',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ORIGIN_CONFLICT'
    && fin('v2new', $pelV, $pidV)['pemasukan'] === 1, json_encode($rel));
$recs = journalRecords(); $kinds = [];
foreach ($recs as $rec) if (($rec['origin_hash'] ?? '') === $originV) $kinds[] = $rec['kind'];
ck('3e journal reservasi->decision->outcome tujuan v2',
    ($kinds[0] ?? '') === 'origin_reservation'
    && in_array('release_decision', $kinds, true)
    && in_array('release_outcome', $kinds, true), implode(',', $kinds));

// 4 handoff origin wg -> dest v2, pending duplikat
[$pel4v, $pid4v, $amt4] = fixture('v2new', 146000, 873, 'PAID');
$r = post('warganet', 'AUDIT87X-HOLD-WG', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
$holdW = logRow('warganet', 'AUDIT87X-HOLD-WG');
ck('4a hold origin wg route-hold nol kredit',
    !empty($r[1]['match']['route_hold']) && $holdW['matched_id_payment'] === null,
    json_encode($r[1]));
$handoff4 = function ($bukti, $actor = 'Izzudin') use ($pid4v, $pel4v, $paidAtFixed) {
    return '--handoff-hold-dedupe=AUDIT87X-HOLD-WG --origin-billing=warganet'
        . ' --destination-billing=v2new --payment=' . $pid4v
        . ' --actor=' . escapeshellarg($actor)
        . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAtFixed)
        . ' --target=' . $pel4v . ' --provider=gopay';
};
$rel = cli('warganet', $handoff4('AUDIT87X-BUKTI-H4'));
$origin4 = hash('sha256', 'warganet|' . (int)$holdW['id'] . '|AUDIT87X-HOLD-WG');
$holdW2 = logRow('warganet', 'AUDIT87X-HOLD-WG');
ck('4b handoff pending origin-pending ingress-visible',
    empty($rel['applied']) && ($rel['origin_hash'] ?? '') === $origin4
    && strpos((string)$holdW2['apply_note'], 'audit87 origin-pending:') === 0
    && $holdW2['matched_id_payment'] === null
    && fin('v2new', $pel4v, $pid4v)['pemasukan'] === 0, json_encode($rel));
$r = post('warganet', 'AUDIT87X-HOLD-WG', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
$holdW3 = logRow('warganet', 'AUDIT87X-HOLD-WG');
ck('4c duplikat HTTP selama pending ack ambiguous nol rebind',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['origin_pending'])
    && $holdW3['matched_id_payment'] === null
    && $holdW3['apply_note'] === $holdW2['apply_note'], json_encode($r[1]));
[$pel4w, $pid4w] = fixture('warganet', 146000, 873);
$r = post('warganet', 'AUDIT87X-HOLD-WG', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
$holdW4 = logRow('warganet', 'AUDIT87X-HOLD-WG');
ck('4d kandidat wg lahir: duplikat tetap pending nol bind/kredit wg',
    !empty($r[1]['match']['origin_pending'])
    && $holdW4['matched_id_payment'] === null
    && zeroFin('warganet', $pel4w, $pid4w), json_encode($r[1]));
$rel = cli('warganet', $handoff4('AUDIT87X-BUKTI-H4-BEDA'));
ck('4e handoff tuple berbeda pending BLOCK konflik',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ORIGIN_CONFLICT',
    json_encode($rel));
$instances['v2new']['conn']->query("UPDATE payment SET status='UNPAID' WHERE id=$pid4v");
$rel = cli('warganet', $handoff4('AUDIT87X-BUKTI-H4'));
ck('4f handoff tuple identik lunas v2 tepat sekali',
    !empty($rel['applied']) && fin('v2new', $pel4v, $pid4v)['pemasukan'] === 1
    && zeroFin('warganet', $pel4w, $pid4w), json_encode($rel));
$r = post('warganet', 'AUDIT87X-HOLD-WG', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
ck('4g duplikat sesudah tujuan commit sebelum closure tetap pending',
    !empty($r[1]['match']['origin_pending'])
    && logRow('warganet', 'AUDIT87X-HOLD-WG')['matched_id_payment'] === null
    && fin('v2new', $pel4v, $pid4v)['pemasukan'] === 1, json_encode($r[1]));
$close4 = '--close-hold --origin-billing=warganet --log=' . (int)$holdW['id']
    . ' --actor=Izzudin --evidence=AUDIT87X-BUKTI-H4'
    . ' --paid-at=' . escapeshellarg($paidAtFixed) . ' --provider=gopay';
$rel = cli('warganet', $close4);
ck('4h closure origin wg dari eksekutor tepat sekali',
    !empty($rel['ok']) && empty($rel['applied'])
    && strpos((string)logRow('warganet', 'AUDIT87X-HOLD-WG')['apply_note'],
        'audit87 handoff-closed:') === 0
    && fin('v2new', $pel4v, $pid4v)['pemasukan'] === 1, json_encode($rel));
$r = post('warganet', 'AUDIT87X-HOLD-WG', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
ck('4i duplikat sesudah closure ack handoff_closed nol kredit',
    !empty($r[1]['match']['handoff_closed'])
    && fin('v2new', $pel4v, $pid4v)['pemasukan'] === 1, json_encode($r[1]));
$rel = cli('warganet', $close4);
ck('4j closure ulang idempoten', !empty($rel['ok']) && !empty($rel['idempotent']));
$rel = cli('warganet', $handoff4('AUDIT87X-BUKTI-H4'));
ck('4k handoff ulang sesudah closure idempoten sekali',
    !empty($rel['applied']) && fin('v2new', $pel4v, $pid4v)['pemasukan'] === 1,
    json_encode($rel));

// 5 handoff origin v2 -> dest wg + closure origin v2 dari wg
[$pel5w, $pid5w, $amt5] = fixture('warganet', 157000, 874, 'PAID');
$r = post('v2new', 'AUDIT87X-HOLD-V2', $amt5, $VALID_T, sprintf($VALID_X, $fmt($amt5)));
$holdV = logRow('v2new', 'AUDIT87X-HOLD-V2');
$handoff5 = function ($bukti) use ($pid5w, $pel5w, $paidAtFixed) {
    return '--handoff-hold-dedupe=AUDIT87X-HOLD-V2 --origin-billing=v2new'
        . ' --destination-billing=warganet --payment=' . $pid5w
        . ' --actor=Izzudin --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAtFixed)
        . ' --target=' . $pel5w . ' --provider=gopay';
};
$rel = cli('warganet', $handoff5('AUDIT87X-BUKTI-H5'));
ck('5a handoff origin v2 pending terlihat di DB v2',
    empty($rel['applied'])
    && strpos((string)logRow('v2new', 'AUDIT87X-HOLD-V2')['apply_note'],
        'audit87 origin-pending:') === 0, json_encode($rel));
$r = post('v2new', 'AUDIT87X-HOLD-V2', $amt5, $VALID_T, sprintf($VALID_X, $fmt($amt5)));
ck('5b duplikat v2 pending nol rebind',
    !empty($r[1]['match']['origin_pending'])
    && logRow('v2new', 'AUDIT87X-HOLD-V2')['matched_id_payment'] === null,
    json_encode($r[1]));
$instances['warganet']['conn']->query("UPDATE payment SET status='UNPAID' WHERE id=$pid5w");
$rel = cli('warganet', $handoff5('AUDIT87X-BUKTI-H5'));
ck('5c handoff tujuan wg lunas tepat sekali',
    !empty($rel['applied']) && fin('warganet', $pel5w, $pid5w)['pemasukan'] === 1,
    json_encode($rel));
$close5 = '--close-hold --origin-billing=v2new --log=' . (int)$holdV['id']
    . ' --actor=Izzudin --evidence=AUDIT87X-BUKTI-H5'
    . ' --paid-at=' . escapeshellarg($paidAtFixed) . ' --provider=gopay';
$rel = cli('v2new', $close5);
ck('5d closure dari non-eksekutor ditolak',
    empty($rel['ok']) && ($rel['authority_decision'] ?? '') === 'BLOCK_NON_EXECUTOR',
    json_encode($rel));
$rel = cli('warganet', $close5);
ck('5e closure origin v2 dari eksekutor wg writer origin',
    !empty($rel['ok'])
    && strpos((string)logRow('v2new', 'AUDIT87X-HOLD-V2')['apply_note'],
        'audit87 handoff-closed:') === 0, json_encode($rel));

// 6 journal kontinuitas hilang/replace/truncate/rollback/lock
$journal = "$isoRoot/cross-audit.jsonl";
$journalFull = (string)file_get_contents($journal);
rename($journal, "$isoRoot/journal-saved.jsonl");
$chk = checkerCli('warganet', 'AUDIT87X-BUKTI-J1', 1000);
ck('6a journal hilang BLOCK tidak dibuat ulang kosong',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE' && !file_exists($journal),
    json_encode($chk));
rename("$isoRoot/journal-saved.jsonl", $journal);
rename($journal, "$isoRoot/journal-saved.jsonl");
file_put_contents($journal, $journalFull); chmod($journal, 0600);
$chk = checkerCli('warganet', 'AUDIT87X-BUKTI-J2', 1000);
ck('6b journal diganti inode baru BLOCK identitas',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE', json_encode($chk));
unlink($journal); rename("$isoRoot/journal-saved.jsonl", $journal);
file_put_contents($journal, substr($journalFull, 0, -20));
$chk = checkerCli('warganet', 'AUDIT87X-BUKTI-J3', 1000);
ck('6c journal terpotong rantai putus BLOCK',
    ($chk['decision'] ?? '') === 'BLOCK_JOURNAL', json_encode($chk));
file_put_contents($journal, $journalFull);
$lines = explode("\n", trim($journalFull));
file_put_contents($journal, $lines[0] . "\n");
$chk = checkerCli('warganet', 'AUDIT87X-BUKTI-J4', 1000);
ck('6d journal rollback genesis divergensi marker DB BLOCK',
    ($chk['decision'] ?? '') === 'BLOCK_JOURNAL_DIVERGED', json_encode($chk));
file_put_contents($journal, $journalFull);
rename("$isoRoot/release.lock", "$isoRoot/lock-saved");
file_put_contents("$isoRoot/release.lock", ''); chmod("$isoRoot/release.lock", 0600);
$chk = checkerCli('warganet', 'AUDIT87X-BUKTI-J5', 1000);
ck('6e lock diganti host-local BLOCK identitas bersama',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE'
    && strpos((string)($chk['note'] ?? ''), 'lock_path identitas') !== false,
    json_encode($chk));
unlink("$isoRoot/release.lock"); rename("$isoRoot/lock-saved", "$isoRoot/release.lock");
$ident = cli('warganet', '--journal-identity');
ck('6f journal pulih persis rantai terverifikasi seq>0',
    !empty($ident['ok']) && (int)$ident['seq'] > 0, json_encode($ident));

// 7 UNKNOWN tri-state + takeover Ridwan
// 7a kill koneksi sebelum commit reservasi
[$pel7, $pid7, $amt7] = fixture('warganet', 168000, 875);
post('warganet', 'AUDIT87X-U1', $amt7, $VALID_T, sprintf($VALID_X, $fmt($amt7)));
$rowU1 = logRow('warganet', 'AUDIT87X-U1');
$rel = cli('warganet', relArgs((int)$rowU1['id'], $pid7, $pel7, 'AUDIT87X-BUKTI-U1'),
    'PAYLIST_AUDIT87_INJECT=kill_before_commit:1 ');
ck('7a kill koneksi sebelum commit direkonsiliasi belum settled',
    array_key_exists('applied', $rel) && $rel['applied'] === false
    && ($rel['commit_status'] ?? '') === 'RECONCILED_NOT_SETTLED'
    && zeroFin('warganet', $pel7, $pid7)
    && strpos((string)logRow('warganet', 'AUDIT87X-U1')['apply_note'],
        'audit87 origin-pending:') === 0, json_encode($rel));
$originU1 = $rel['origin_hash'] ?? '';
$outcomeU1 = null;
foreach (journalRecords() as $rec)
    if (($rec['kind'] ?? '') === 'release_outcome'
        && ($rec['origin_hash'] ?? '') === $originU1) $outcomeU1 = $rec;
ck('7b outcome UNKNOWN->not_settled durabel journal',
    $outcomeU1 && $outcomeU1['applied'] === false
    && ($outcomeU1['commit_status'] ?? '') === 'RECONCILED_NOT_SETTLED',
    json_encode($outcomeU1));
writeCfg('backup', true);
$rel = cli('warganet', relArgs((int)$rowU1['id'], $pid7, $pel7, 'AUDIT87X-BUKTI-U1', 'Ridwan'), '', 1001);
$tupleActor = q1($instances['warganet']['conn'],
    "SELECT actor FROM paylist_manual_operations WHERE result_json LIKE '%$originU1%'");
ck('7c takeover Ridwan uid CLI 1001 disjoint retry tuple Izzudin lunas sekali aktor DB asli',
    !empty($rel['applied']) && !empty($rel['takeover'])
    && ($rel['original_actor'] ?? '') === 'Izzudin'
    && ($rel['acting_actor'] ?? '') === 'Ridwan'
    && ($tupleActor['actor'] ?? '') === 'Izzudin'
    && fin('warganet', $pel7, $pid7)['pemasukan'] === 1, json_encode($rel));
$take = false;
foreach (journalRecords() as $rec)
    if (($rec['kind'] ?? '') === 'origin_takeover'
        && ($rec['origin_hash'] ?? '') === $originU1
        && ($rec['from_actor'] ?? '') === 'Izzudin'
        && ($rec['to_actor'] ?? '') === 'Ridwan') $take = true;
ck('7d takeover Ridwan tercatat journal', $take);
writeCfg('operator', true);
// 7e kill sesudah commit apply
[$pel7b, $pid7b, $amt7b] = fixture('warganet', 179000, 876);
post('warganet', 'AUDIT87X-U2', $amt7b, $VALID_T, sprintf($VALID_X, $fmt($amt7b)));
$rowU2 = logRow('warganet', 'AUDIT87X-U2');
$rel = cli('warganet', relArgs((int)$rowU2['id'], $pid7b, $pel7b, 'AUDIT87X-BUKTI-U2'),
    'PAYLIST_AUDIT87_INJECT=kill_after_commit:2 ');
ck('7e kill koneksi sesudah commit apply direkonsiliasi sekali',
    !empty($rel['applied']) && ($rel['commit_status'] ?? '') === 'RECONCILED_COMMITTED'
    && fin('warganet', $pel7b, $pid7b)['pemasukan'] === 1, json_encode($rel));
// 7f ack hilang + baca rekonsiliasi gagal = UNKNOWN durabel
[$pel7c, $pid7c, $amt7c] = fixture('warganet', 190000, 877);
post('warganet', 'AUDIT87X-U3', $amt7c, $VALID_T, sprintf($VALID_X, $fmt($amt7c)));
$rowU3 = logRow('warganet', 'AUDIT87X-U3');
$rel = cli('warganet', relArgs((int)$rowU3['id'], $pid7c, $pel7c, 'AUDIT87X-BUKTI-U3'),
    'PAYLIST_AUDIT87_INJECT=ack_lost:2 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
$originU3 = $rel['origin_hash'] ?? '';
$outcomeU3 = null;
foreach (journalRecords() as $rec)
    if (($rec['kind'] ?? '') === 'release_outcome'
        && ($rec['origin_hash'] ?? '') === $originU3) $outcomeU3 = $rec;
ck('7f ack hilang+baca gagal UNKNOWN applied=null outcome durabel',
    array_key_exists('applied', $rel) && $rel['applied'] === null
    && ($rel['commit_status'] ?? '') === 'UNKNOWN'
    && $outcomeU3 && array_key_exists('applied', $outcomeU3)
    && $outcomeU3['applied'] === null
    && ($outcomeU3['closure'] ?? '') === 'unknown_reconcile_required',
    json_encode($rel) . ' outcome=' . json_encode($outcomeU3));
writeCfg('backup', true);
[$c, $j] = webRelease('warganet', (int)$rowU3['id'], $pid7c, 'AUDIT87X-BUKTI-U3',
    'a87sessRidwan');
ck('7g takeover Ridwan web UNKNOWN retry idempoten sekali',
    !empty($j['applied']) && !empty($j['takeover'])
    && ($j['original_actor'] ?? '') === 'Izzudin'
    && fin('warganet', $pel7c, $pid7c)['pemasukan'] === 1,
    "http=$c " . json_encode($j));
writeCfg('operator', true);
// 7h applied-null-only inner + reconcile fail
[$pel7d, $pid7d, $amt7d] = fixture('warganet', 201000, 878);
post('warganet', 'AUDIT87X-U4', $amt7d, $VALID_T, sprintf($VALID_X, $fmt($amt7d)));
$rowU4 = logRow('warganet', 'AUDIT87X-U4');
$unit = $instances['warganet']['tree'] . '/paylist/a87x-null-unit.php';
file_put_contents($unit, "<?php\n"
    . "require_once __DIR__ . '/../db_config.php';\n"
    . "require_once __DIR__ . '/containment_b.php';\n"
    . "\$ctx = ['actor'=>'Izzudin','evidence'=>'AUDIT87X-BUKTI-U4',"
    . "'provider'=>'gopay','paid_at'=>\$argv[3],'log_id'=>(int)\$argv[1],"
    . "'payment_id'=>(int)\$argv[2],'target'=>\$argv[4],'action'=>'unit-null',"
    . "'result_base'=>['ok'=>false,'applied'=>false,'note'=>'']];\n"
    . "\$res = paylist_release_authority_run(\$conn, \$ctx, function(\$dest) {"
    . " return ['ok'=>false,'applied'=>null,'note'=>'applied-null-only']; });\n"
    . "echo json_encode(\$res) . \"\\n\";\n");
[$rcU, $outU] = sh('cd ' . escapeshellarg($instances['warganet']['tree'])
    . ' && PAYLIST_AUDIT87_RECONCILE_FAIL=1 php paylist/a87x-null-unit.php '
    . (int)$rowU4['id'] . ' ' . $pid7d . ' ' . escapeshellarg($paidAtFixed)
    . ' ' . escapeshellarg((string)$pel7d));
@unlink($unit);
$jU = json_decode(trim($outU), true);
$outcomeU4 = null;
foreach (journalRecords() as $rec)
    if (($rec['kind'] ?? '') === 'release_outcome'
        && ($rec['origin_hash'] ?? '') === ($jU['origin_hash'] ?? '')) $outcomeU4 = $rec;
ck('7h applied-null-only tidak salah label not_settled',
    is_array($jU) && array_key_exists('applied', $jU) && $jU['applied'] === null
    && ($jU['commit_status'] ?? '') === 'UNKNOWN'
    && $outcomeU4 && $outcomeU4['applied'] === null
    && ($outcomeU4['closure'] ?? '') === 'unknown_reconcile_required'
    && zeroFin('warganet', $pel7d, $pid7d), $outU);

// 8 lock bersama proses independen tujuan v2
[$pel8, $pid8, $amt8] = fixture('v2new', 212000, 879);
post('v2new', 'AUDIT87X-CONC-V2', $amt8, $VALID_T, sprintf($VALID_X, $fmt($amt8)));
$row8 = logRow('v2new', 'AUDIT87X-CONC-V2');
$lockConn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, 'a87x_v2_iso');
$lockConn->query("SET @paylist_writer_version = 2");
$lockConn->begin_transaction();
$lockConn->query("SELECT id FROM payment WHERE id=$pid8 FOR UPDATE");
function cliProc($inst, $args) {
    global $instances;
    $cmd = array_merge(['php', 'paylist/containment_release.php'], $args);
    $p = proc_open($cmd, [['pipe','r'], ['pipe','w'], ['pipe','w']],
        $pipes, $instances[$inst]['tree']);
    return [$p, $pipes];
}
$args8 = ['--log=' . (int)$row8['id'], '--payment=' . $pid8, '--actor=Izzudin',
    '--evidence=AUDIT87X-BUKTI-CONC', '--paid-at=' . $paidAtFixed,
    '--target=' . $pel8, '--provider=gopay', '--destination-billing=v2new'];
[$pA, $pipesA] = cliProc('warganet', $args8);
usleep(800000);
[$pB, $pipesB] = cliProc('warganet', $args8);
[$pC, $pipesC] = cliProc('v2new', array_slice($args8, 0, 7));
usleep(1300000);
$lockConn->commit(); $lockConn->close();
$outs = [];
foreach ([['A',$pA,$pipesA],['B',$pB,$pipesB],['C',$pC,$pipesC]] as [$k,$p,$pipes]) {
    $outs[$k] = stream_get_contents($pipes[1]);
    fclose($pipes[1]); fclose($pipes[2]); fclose($pipes[0]); proc_close($p);
}
$jA = json_decode(trim((string)$outs['A']), true);
$jB = json_decode(trim((string)$outs['B']), true);
$jC = json_decode(trim((string)$outs['C']), true);
ck('8a konkurensi eksekutor tujuan v2 tepat satu kredit',
    fin('v2new', $pel8, $pid8)['pemasukan'] === 1
    && (!empty($jA['applied']) || !empty($jB['applied'])),
    'A=' . $outs['A'] . ' B=' . $outs['B']);
ck('8b lock_wait overlap journal/lock bersama terbukti',
    max((int)($jA['authority_lock_wait_ms'] ?? 0),
        (int)($jB['authority_lock_wait_ms'] ?? 0)) >= 500,
    'waitA=' . ($jA['authority_lock_wait_ms'] ?? '?')
    . ' waitB=' . ($jB['authority_lock_wait_ms'] ?? '?'));
ck('8c proses non-eksekutor konkuren tetap ditolak',
    empty($jC['applied']) && ($jC['authority_decision'] ?? '') === 'BLOCK_NON_EXECUTOR',
    (string)$outs['C']);

// 9 writer grant ALL ditolak
[$pel9, $pid9, $amt9] = fixture('v2new', 223000, 880);
post('v2new', 'AUDIT87X-GRANT', $amt9, $VALID_T, sprintf($VALID_X, $fmt($amt9)));
$row9 = logRow('v2new', 'AUDIT87X-GRANT');
writeCfg('operator', true, function ($cfg) {
    $cfg['billings']['v2new']['writer']['user'] = DB_USERNAME;
    $cfg['billings']['v2new']['writer']['password'] = DB_PASSWORD;
    return $cfg;
});
$rel = cli('warganet', relArgs((int)$row9['id'], $pid9, $pel9, 'AUDIT87X-BUKTI-GRANT',
    'Izzudin', '--destination-billing=v2new'));
ck('9 writer grant ALL ditolak least-privilege nol kredit',
    empty($rel['applied']) && zeroFin('v2new', $pel9, $pid9), json_encode($rel));
writeCfg('operator', true);

// 10 integrasi RO: uid sama + writer CA kosong ditolak
writeCfg('operator', true, function ($cfg) {
    $cfg['cli_actor_uids']['Ridwan'] = [0]; return $cfg; });
$chk = checkerCli('warganet', 'AUDIT87X-BUKTI-INT1', 1000, 'Izzudin', 'v2new');
ck('10a uid operator=backup tidak disjoint = disabled integrasi',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE'
    && strpos((string)($chk['note'] ?? ''), 'disjoint') !== false,
    json_encode($chk));
[$pel10, $pid10, $amt10] = fixture('v2new', 234000, 881);
post('v2new', 'AUDIT87X-INT-CA', $amt10, $VALID_T, sprintf($VALID_X, $fmt($amt10)));
$row10 = logRow('v2new', 'AUDIT87X-INT-CA');
writeCfg('operator', true, function ($cfg) {
    $cfg['billings']['v2new']['writer']['ssl_ca'] = ''; return $cfg; });
$rel = cli('warganet', relArgs((int)$row10['id'], $pid10, $pel10, 'AUDIT87X-BUKTI-INT2',
    'Izzudin', '--destination-billing=v2new'));
ck('10b writer ssl_ca kosong = disabled nol kredit integrasi',
    empty($rel['applied']) && zeroFin('v2new', $pel10, $pid10)
    && strpos((string)($rel['note'] ?? ''), 'writer.ssl_ca') !== false,
    json_encode($rel));
writeCfg('operator', true);
$jst = stat("$isoRoot/cross-audit.jsonl");
ck('10c journal grup authority 0660 gid terpin',
    $jst && ($jst['mode'] & 0777) === 0660 && (int)$jst['gid'] === 1001,
    json_encode($jst ? ['mode' => decoct($jst['mode'] & 0777), 'gid' => $jst['gid']] : null));

// Z inventaris + 918 + journal akhir
[$rcInv, $invOut] = sh('cd ' . escapeshellarg($instances['warganet']['tree'])
    . ' && php paylist/route_inventory.php --label=audit87-wg-iso');
$inv = json_decode(trim($invOut), true);
ck('Z1 inventaris executor tetap+tujuan enabled tanpa secret',
    $rcInv === 0 && ($inv['release_authority_config']['version'] ?? 0) === 3
    && ($inv['release_authority_config']['executor_billing'] ?? '') === 'warganet'
    && !empty($inv['release_authority_config']['destination_release_enabled']['v2new'])
    && strpos($invOut, DB_PASSWORD) === false
    && strpos($invOut, $roPass) === false
    && ($inv['release_authority_config']['cli_uid_disjoint'] ?? false) === true
    && ($inv['release_authority_config']['ro_ssl_ca_present']['v2new'] ?? false) === true
    && ($inv['release_authority_config']['writer_ssl_ca_present']['v2new'] ?? false) === true
    && ($inv['release_authority_config']['account_pin_present']['v2new'] ?? false) === true);
$ident = cli('warganet', '--journal-identity');
ck('Z2 journal akhir rantai utuh', !empty($ident['ok']) && (int)$ident['seq'] > 10,
    json_encode($ident));
foreach (array_keys($instances) as $n)
    ck("Z $n 918/919/920 lestari",
        qn($instances[$n]['conn'], "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);

foreach (array_keys($procs) as $n) stopServer($n);
foreach (['a87x_wg_iso','a87x_v2_iso'] as $dbn) {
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
echo "TOTAL AUDIT87-EXEC PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
