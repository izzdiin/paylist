<?php
// Audit87 terintegrasi fase RO/TLS/restore/register — harness
// laptopgrt2. Instance MariaDB iso sendiri (port 3306 netns bersama, CA
// fixture SAN IP 172.21.0.87) + DB a87_*_iso + restore dump
// aktual warganet_staging ke a87_restore_iso. Produksi tidak
// disentuh; fixture sintetis saja selain dump staging yang
// hanya diimpor ke iso lalu dihapus runner.
//   php audit87-ro-harness.php [src] [audit86Tree] [audit80Dir] [dumpFile] [countsFile]
error_reporting(E_ALL & ~E_DEPRECATED);
$src = $argv[1] ?? '/tmp/a87-fix-html';
$a86Tree = $argv[2] ?? '/tmp/a87-audit86-final';
$a80Dir = $argv[3] ?? '/tmp/a87-audit80';
$dumpFile = $argv[4] ?? '/tmp/a87-restore-dump.sql';
$countsFile = $argv[5] ?? '/tmp/a87-restore-counts.txt';
echo "AUDIT87-RO src=$src waktu=" . date('c') . "\n";
require $src . '/db_config.php';
foreach (['DB_HOST','DB_USERNAME','DB_PASSWORD','DB_NAME'] as $c)
    if (!defined($c)) { echo "ABORT konstanta $c\n"; exit(2); }
if (stripos(DB_NAME, 'staging') === false
    && !(DB_NAME === 'a87_restore_iso' && DB_HOST === '172.21.0.87')) {
    echo "ABORT sumber bukan staging/iso restore\n"; exit(2); }
$staging = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);
if ($staging->connect_error) { echo "ABORT koneksi staging\n"; exit(2); }
$isoHost = '172.21.0.87'; $isoPort = 3306;
$adminUser = 'a87_admin'; $adminPass = 'REDACTED';
$admin = new mysqli($isoHost, $adminUser, $adminPass, null, $isoPort);
if ($admin->connect_error) { echo "ABORT koneksi admin iso\n"; exit(2); }
$admin->query("SET @paylist_writer_version = 2");
$pass = 0; $fail = 0; $procs = [];
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }

$isoRoot = '/tmp/a87-iso';
$secret = 'REDACTED';
sh('rm -rf ' . escapeshellarg($isoRoot));
sh('mkdir -p ' . escapeshellarg($isoRoot));
sh('cp /tmp/a87-ca/ca.pem ' . escapeshellarg("$isoRoot/ca.pem"));
sh('cp /tmp/a87-ca/wrong-ca.pem ' . escapeshellarg("$isoRoot/wrong-ca.pem"));
chmod("$isoRoot/ca.pem", 0644); chmod("$isoRoot/wrong-ca.pem", 0644);
sh('chgrp 1001 ' . escapeshellarg($isoRoot));
chmod($isoRoot, 0750);
$instances = [
  'wg' => ['db' => 'a87_wg_iso', 'port' => 18387],
  'v2' => ['db' => 'a87_v2_iso', 'port' => 18388],
];
$tables = [];
$r = $staging->query("SHOW TABLES FROM `" . DB_NAME . "`");
while ($row = $r->fetch_array()) $tables[] = $row[0];
echo "tabel skema staging=" . count($tables) . "\n";
function cloneSchema($admin, $staging, $dbn, $tables) {
    if (!$admin->select_db($dbn)) { echo "ABORT DB iso $dbn (runner dulu)\n"; exit(2); }
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    $ex = $admin->query("SHOW TABLES");
    while ($ex && ($row = $ex->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row[0]}`");
    foreach ($tables as $t) {
        $cr = $staging->query("SHOW CREATE TABLE `" . DB_NAME . "`.`$t`");
        $row = $cr ? $cr->fetch_assoc() : null;
        $ddl = $row['Create Table'] ?? ($row['Create View'] ?? null);
        if ($ddl === null) continue;
        $ddl = preg_replace('/^CREATE TABLE/', 'CREATE TABLE IF NOT EXISTS', $ddl);
        $ddl = preg_replace('/^CREATE .*VIEW/', 'CREATE VIEW', $ddl);
        if (!$admin->query($ddl)) echo "WARN ddl $t: " . $admin->error . "\n";
    }
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
}
foreach ($instances as $name => $cfg) {
    $dbn = $cfg['db'];
    cloneSchema($admin, $staging, $dbn, $tables);
    $tree = "$isoRoot/$name";
    sh('mkdir -p ' . escapeshellarg($tree) . ' ' . escapeshellarg("$isoRoot/$name-sess"));
    sh('cp -a ' . escapeshellarg("$src/.") . ' ' . escapeshellarg("$tree/"));
    sh('rm -f ' . escapeshellarg("$tree/paylist/C2_FENCE") . ' '
        . escapeshellarg("$tree/paylist/LEGACY_PAUSE"));
    $cfgPhp = "<?php\ndate_default_timezone_set('Asia/Jakarta');\n"
        . "define('DB_HOST', " . var_export($isoHost, true) . ");\n"
        . "define('DB_USERNAME', " . var_export($adminUser, true) . ");\n"
        . "define('DB_PASSWORD', " . var_export($adminPass, true) . ");\n"
        . "define('DB_NAME', " . var_export($dbn, true) . ");\n"
        . "\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, $isoPort);\n"
        . "if (\$conn->connect_error) { die('db iso gagal'); }\n";
    file_put_contents("$tree/db_config.php", $cfgPhp);
    chmod("$tree/db_config.php", 0600);
    $db = new mysqli($isoHost, $adminUser, $adminPass, $dbn, $isoPort);
    $db->query("SET @paylist_writer_version = 2");
    $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('"
        . hash('sha256', $secret) . "')");
    foreach ([918, 919, 920] as $id)
        $db->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'AUDIT87','synthetic',NULL,'','',NULL,'AUDIT87-SEED-$id','logged','{}')");
    $instances[$name]['conn'] = $db;
    $instances[$name]['tree'] = $tree;
    echo "iso $name db=$dbn tree=$tree\n";
}
$serverId = (int)$admin->query('SELECT @@server_id AS sid')->fetch_assoc()['sid'];
$hostname = (string)$admin->query('SELECT @@hostname AS hn')->fetch_assoc()['hn'];
echo "iso server_id=$serverId hostname=$hostname\n";
function roBlock($user) {
    global $isoHost, $isoPort, $isoRoot;
    return ['host' => $isoHost, 'port' => $isoPort, 'user' => $user,
        'password' => 'REDACTED', 'connect_timeout_seconds' => 3,
        'require_tls' => true, 'ssl_ca' => "$isoRoot/ca.pem",
        'ssl_verify_host' => $isoHost];
}
$journalIdentity = null; $lockIdentity = null;
function writerBlock($user) {
    global $isoHost, $isoPort, $isoRoot;
    return ['host' => $isoHost, 'port' => $isoPort, 'user' => $user,
        'password' => 'REDACTED', 'connect_timeout_seconds' => 3,
        'require_tls' => true, 'ssl_ca' => "$isoRoot/ca.pem",
        'ssl_verify_host' => $isoHost];
}
function writeCfg($executor = 'wg', $mutate = null, $enabled = true) {
    global $isoRoot, $serverId, $hostname, $journalIdentity, $lockIdentity;
    $cfg = ['version' => 3, 'environment' => 'staging',
        'authority_id' => 'audit87-ro-iso-authority',
        'release_enabled' => $enabled, 'shared_filesystem' => true,
        'allow_fault_injection' => false,
        'trusted_owner_uid' => 0, 'trusted_group_gid' => 1001,
        'executor_billing' => $executor,
        'destination_release_enabled' => ['wg' => true, 'v2' => true],
        'journal_identity' => $journalIdentity
            ?? ['device' => 0, 'inode' => 1, 'genesis_sha256' => str_repeat('0', 64)],
        'lock_identity' => $lockIdentity ?? ['device' => 0, 'inode' => 1],
        'lock_path' => "$isoRoot/release.lock",
        'audit_log_path' => "$isoRoot/cross-audit.jsonl",
        'lock_timeout_seconds' => 10,
        'actors' => ['operator' => 'audit87-operator',
                     'backup' => 'audit87-backup'],
        // disjoint: operator uid 0 (CLI harness), backup 1001
        'cli_actor_uids' => ['audit87-operator' => [0],
                             'audit87-backup' => [1001]],
        'active_role' => 'operator',
        'billings' => [
            // account pin = paylist_evidence_account() tree iso
            // ('warganet' kedua tree salinan); produksi wajib
            // diverifikasi per tree bayarQR/paylist saat provisi.
            'wg' => ['schema' => 'a87_wg_iso', 'server_id' => $serverId,
                'hostname' => $hostname, 'account' => 'warganet',
                'other' => 'v2', 'ro' => roBlock('a87_ro_wg'),
                'writer' => writerBlock('a87_wg_writer')],
            'v2' => ['schema' => 'a87_v2_iso', 'server_id' => $serverId,
                'hostname' => $hostname, 'account' => 'warganet',
                'other' => 'wg', 'ro' => roBlock('a87_ro_v2'),
                'writer' => writerBlock('a87_v2_writer')],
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
    usleep(400000);
}
foreach (['wg','v2'] as $n) ck("server SAPI $n hidup", startServer($n));
function httpRaw($port, $path, $body, $headers, $method = 'POST') {
    $req = "$method $path HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        . implode('', $headers)
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    $s = @fsockopen('127.0.0.1', $port, $e, $es, 5);
    if (!$s) return [0, null, 'connect gagal'];
    fwrite($s, $req); stream_set_timeout($s, 20); $raw = '';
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
        json_encode(['type' => $type, 'device' => 'AUDIT87',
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
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT87 Test','AUDIT87-Profile','audit87-$pel@example.invalid','6280000000003','audit87-$pel',$base,CURDATE(),'REDACTED',0,'UNPAID',7,'AUDIT87-FAKE','5')");
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('AUDIT87-$pel',$pel,'AUDIT87 Test','AUDIT87-Profile',$base,'$status',$kode,'2026-11-01 00:00:00')");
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
function cli($inst, $args) {
    global $instances;
    [$rc, $out] = sh('cd ' . escapeshellarg($instances[$inst]['tree'])
        . ' && php paylist/containment_release.php ' . $args);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc] : ['ok' => false, 'applied' => false, 'note' => $out, '_rc' => $rc];
}
function releaseCli($inst, $logId, $pid, $pel, $bukti, $actor = 'audit87-operator') {
    global $paidAtFixed;
    return cli($inst, '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=' . escapeshellarg($actor)
        . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAtFixed)
        . ' --target=' . escapeshellarg((string)$pel) . ' --provider=gopay');
}
function checkerCli($inst = 'wg', $bukti = 'AUDIT87-BUKTI-A', $amount = 100000) {
    global $instances, $paidAtFixed;
    [$rc, $out] = sh('cd ' . escapeshellarg($instances[$inst]['tree'])
        . ' && php paylist/cross_receipt_check.php --actor=audit87-operator'
        . ' --evidence=' . escapeshellarg($bukti) . ' --provider=gopay'
        . ' --paid-at=' . escapeshellarg($paidAtFixed) . ' --amount=' . (int)$amount);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc] : ['decision' => '?', 'note' => $out, '_rc' => $rc];
}
function auditRecords() {
    global $isoRoot; $out = [];
    foreach (explode("\n", (string)@file_get_contents("$isoRoot/cross-audit.jsonl")) as $line) {
        $rec = json_decode(trim($line), true);
        if (is_array($rec)) $out[] = $rec;
    }
    return $out;
}
function auditRewrite($filter) {
    global $isoRoot; $lines = [];
    foreach (auditRecords() as $rec) if ($filter($rec)) $lines[] = json_encode($rec);
    file_put_contents("$isoRoot/cross-audit.jsonl", $lines ? implode("\n", $lines) . "\n" : '');
    chmod("$isoRoot/cross-audit.jsonl", 0600);
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
$VALID_T = 'GoPay Merchant';
$VALID_X = 'Rp%s di Intermedia Network Solution.';

// A. provisi genesis + config RO/TLS/UID/fault negatives
writeCfg('wg', null, false);
$init = cli('wg', '--init-journal --actor=audit87-operator');
ck('A0 provisi genesis journal+lock grup authority terpin',
    !empty($init['ok']) && !empty($init['journal_identity']['genesis_sha256']),
    json_encode($init));
$journalIdentity = $init['journal_identity'] ?? null;
$lockIdentity = $init['lock_identity'] ?? null;
writeCfg('wg');
$chk = checkerCli();
ck('A1 checker RO TLS CA terverifikasi + SELECT scoped skema tujuan ALLOW',
    ($chk['decision'] ?? '') === 'ALLOW_OPERATOR_SINGLE', json_encode($chk));
writeCfg('wg', function ($c) { $c['billings']['v2']['ro']['ssl_ca'] = ''; return $c; });
$chk = checkerCli();
ck('A2 ssl_ca kosong = disabled (cipher saja tidak cukup)',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE'
    && strpos((string)($chk['note'] ?? ''), 'ssl_ca') !== false, json_encode($chk));
writeCfg('wg', function ($c) use ($isoRoot) { $c['billings']['v2']['ro']['ssl_ca'] = "$isoRoot/wrong-ca.pem"; return $c; });
$chk = checkerCli();
ck('A3 CA salah = koneksi RO BLOCK verifikasi sertifikat',
    ($chk['decision'] ?? '') === 'BLOCK_PIN_MISMATCH', json_encode($chk));
@unlink("$isoRoot/ca-link.pem"); symlink("$isoRoot/ca.pem", "$isoRoot/ca-link.pem");
writeCfg('wg', function ($c) use ($isoRoot) { $c['billings']['v2']['ro']['ssl_ca'] = "$isoRoot/ca-link.pem"; return $c; });
$chk = checkerCli();
ck('A4 ssl_ca symlink = disabled', ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE', json_encode($chk));
sh('cp ' . escapeshellarg("$isoRoot/ca.pem") . ' ' . escapeshellarg("$isoRoot/ca-loose.pem"));
chmod("$isoRoot/ca-loose.pem", 0666);
writeCfg('wg', function ($c) use ($isoRoot) { $c['billings']['v2']['ro']['ssl_ca'] = "$isoRoot/ca-loose.pem"; return $c; });
$chk = checkerCli();
ck('A5 ssl_ca group/world-writable = disabled', ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE', json_encode($chk));
file_put_contents("$isoRoot/not-ca.pem", "bukan sertifikat\n"); chmod("$isoRoot/not-ca.pem", 0644);
writeCfg('wg', function ($c) use ($isoRoot) { $c['billings']['v2']['ro']['ssl_ca'] = "$isoRoot/not-ca.pem"; return $c; });
$chk = checkerCli();
ck('A6 ssl_ca bukan X509 = disabled', ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE', json_encode($chk));
writeCfg('wg', function ($c) { $c['billings']['v2']['ro']['ssl_verify_host'] = 'nama-lain'; return $c; });
$chk = checkerCli();
ck('A7 ssl_verify_host tidak persis ro.host = disabled',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE'
    && strpos((string)($chk['note'] ?? ''), 'ssl_verify_host') !== false, json_encode($chk));
writeCfg('wg', function ($c) {
    $c['billings']['v2']['ro']['host'] = '127.0.0.1';
    $c['billings']['v2']['ro']['ssl_verify_host'] = '127.0.0.1';
    return $c; });
$chk = checkerCli();
ck('A8 hostname sertifikat salah (SAN tidak cocok) = BLOCK',
    ($chk['decision'] ?? '') === 'BLOCK_PIN_MISMATCH', json_encode($chk));
writeCfg('wg', function ($c) { $c['cli_actor_uids']['audit87-backup'] = [0]; return $c; });
$chk = checkerCli();
ck('A9 uid operator=backup (tidak disjoint) = disabled',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE'
    && strpos((string)($chk['note'] ?? ''), 'disjoint') !== false, json_encode($chk));
writeCfg('wg', function ($c) { $c['environment'] = 'production'; $c['allow_fault_injection'] = true; return $c; });
$chk = checkerCli();
ck('A10 fault injection true di production = disabled',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE'
    && strpos((string)($chk['note'] ?? ''), 'allow_fault_injection') !== false, json_encode($chk));
writeCfg('wg', function ($c) { unset($c['environment']); $c['allow_fault_injection'] = true; return $c; });
$chk = checkerCli();
ck('A11 fault injection true tanpa environment (absen=production) = disabled',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE', json_encode($chk));
writeCfg('wg', function ($c) { $c['allow_fault_injection'] = true; return $c; });
$chk = checkerCli();
ck('A12 fault injection true hanya staging eksplisit lolos config',
    ($chk['decision'] ?? '') === 'ALLOW_OPERATOR_SINGLE', json_encode($chk));
writeCfg('wg', function ($c) { $c['billings']['v2']['ro']['user'] = 'a87_ro_wide'; return $c; });
$chk = checkerCli();
ck('A13 RO SELECT dua skema ditolak (scoped skema tujuan saja)',
    ($chk['decision'] ?? '') === 'BLOCK_PIN_MISMATCH'
    && strpos((string)($chk['note'] ?? ''), 'SELECT-only') !== false, json_encode($chk));
writeCfg('wg', function ($c) { $c['billings']['v2']['ro']['user'] = 'a87_ro_all'; return $c; });
$chk = checkerCli();
ck('A14 RO grant ALL ditolak least-privilege',
    ($chk['decision'] ?? '') === 'BLOCK_PIN_MISMATCH', json_encode($chk));
writeCfg('wg', function ($c) { $c['billings']['v2']['ro']['password'] = 'REDACTED'; return $c; });
$chk = checkerCli();
ck('A15 RO password salah BLOCK', ($chk['decision'] ?? '') === 'BLOCK_PIN_MISMATCH', json_encode($chk));
writeCfg('wg', function ($c) { unset($c['billings']['v2']['account']); return $c; });
$chk = checkerCli();
ck('A16 account pin billing hilang = disabled',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE', json_encode($chk));
writeCfg('wg');
// backup actor CLI uid 0 tidak terikat backup (1001)
[$pelA, $pidA, $amtA] = fixture('wg', 124000, 871);
$r = post('wg', 'AUDIT87-A', $amtA, $VALID_T, sprintf($VALID_X, $fmt($amtA)));
$rowA = logRow('wg', 'AUDIT87-A');
$rel = releaseCli('wg', (int)$rowA['id'], $pidA, $pelA, 'AUDIT87-BUKTI-A', 'audit87-backup');
ck('A17 aktor backup dari uid operator ditolak (active_role+uid)',
    empty($rel['applied']) && zeroFin('wg', $pelA, $pidA), json_encode($rel));
$rel = releaseCli('wg', (int)$rowA['id'], $pidA, $pelA, 'AUDIT87-BUKTI-A');
ck('A18 release operator sah tepat sekali sesudah RO/TLS baru',
    !empty($rel['applied']) && fin('wg', $pelA, $pidA)['pemasukan'] === 1, json_encode($rel));
// route inventory ringkasan config
[$rcInv, $invOut] = sh('cd ' . escapeshellarg($instances['wg']['tree'])
    . ' && php paylist/route_inventory.php --label=audit87-wg-iso');
$inv = json_decode(trim($invOut), true);
$ac = $inv['release_authority_config'] ?? [];
ck('A19 inventaris: environment/fault/ssl_ca/uid-disjoint/active_role tanpa secret, rute aktual UNKNOWN',
    $rcInv === 0 && ($ac['environment'] ?? '') === 'staging'
    && ($ac['allow_fault_injection'] ?? true) === false
    && ($ac['active_role'] ?? '') === 'operator'
    && ($ac['ro_ssl_ca_present']['wg'] ?? false) === true
    && ($ac['ro_ssl_ca_present']['v2'] ?? false) === true
    && ($ac['cli_uid_disjoint'] ?? false) === true
    && ($inv['actual_route_proven'] ?? true) === false
    && strpos($invOut, 'REDACTED') === false
    && strpos($invOut, $adminPass) === false, json_encode($ac));

// B. closure tuple ekonomi penuh + negative oracle
writeCfg('v2');
$amtB = 135000 + (int)ceil(135000 * 0.007) + 872;
$r = post('wg', 'AUDIT87-HANDOFF-HOLD', $amtB, $VALID_T, sprintf($VALID_X, $fmt($amtB)));
$holdW = logRow('wg', 'AUDIT87-HANDOFF-HOLD');
ck('B1 hold origin wg route-hold', !empty($r[1]['match']['route_hold']) && $holdW !== null, json_encode($r[1]));
[$pelB, $pidB] = fixture('v2', 135000, 872);
$handoffArgs = '--handoff-hold-dedupe=AUDIT87-HANDOFF-HOLD'
    . ' --origin-billing=wg --destination-billing=v2 --payment=' . $pidB
    . ' --actor=audit87-operator --evidence=AUDIT87-BUKTI-HANDOFF'
    . ' --paid-at=' . escapeshellarg($paidAtFixed) . ' --target=' . $pelB . ' --provider=gopay';
$rel = cli('v2', $handoffArgs);
$originHashB = hash('sha256', 'wg|' . (int)$holdW['id'] . '|AUDIT87-HANDOFF-HOLD');
ck('B2 handoff lunas tepat sekali di tujuan',
    !empty($rel['applied']) && fin('v2', $pelB, $pidB)['pemasukan'] === 1, json_encode($rel));
// Outcome journal SENGAJA dipertahankan: closure terintegrasi
// wajib memvalidasi tuple tujuan RO walau outcome ada.
$closeArgs = '--close-hold --origin-billing=wg --log=' . (int)$holdW['id']
    . ' --actor=audit87-operator --evidence=AUDIT87-BUKTI-HANDOFF'
    . ' --paid-at=' . escapeshellarg($paidAtFixed) . ' --provider=gopay';
// B3 account pin salah
writeCfg('v2', function ($c) { $c['billings']['v2']['account'] = 'v2new'; return $c; });
$rel = cli('v2', $closeArgs);
$holdNow = logRow('wg', 'AUDIT87-HANDOFF-HOLD');
ck('B3 closure account pin tujuan salah ditolak UNKNOWN hold lestari',
    empty($rel['ok']) && array_key_exists('applied', $rel) && $rel['applied'] === null
    && strpos((string)$holdNow['apply_note'], 'handoff-closed') === false, json_encode($rel));
writeCfg('v2');
// B4 pemasukan ganda di tujuan
$v2db = $instances['v2']['conn'];
$masuk = q1($v2db, "SELECT * FROM pemasukan WHERE id_pelanggan=$pelB LIMIT 1") ?: [];
$cols = []; $vals = [];
foreach ($masuk as $k => $v) {
    if ($k === 'id_pembayaran') continue;
    $cols[] = "`$k`";
    $vals[] = $v === null ? 'NULL' : "'" . $v2db->real_escape_string((string)$v) . "'";
}
$v2db->query("INSERT INTO pemasukan (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")");
$dupId = (int)$v2db->insert_id;
$rel = cli('v2', $closeArgs);
$holdNow = logRow('wg', 'AUDIT87-HANDOFF-HOLD');
ck('B4 closure pemasukan tujuan ganda ditolak UNKNOWN hold lestari',
    empty($rel['ok']) && array_key_exists('applied', $rel) && $rel['applied'] === null
    && strpos((string)($rel['note'] ?? ''), 'tuple ekonomi') !== false
    && strpos((string)$holdNow['apply_note'], 'handoff-closed') === false, json_encode($rel));
$v2db->query("DELETE FROM pemasukan WHERE id_pembayaran=$dupId");
// B5 dokumen tuple tujuan dirusak (hash mismatch)
$localRow = logRow('v2', 'audit87-handoff:' . $originHashB);
$opKey = hash('sha256', "paylist-release84\0warganet\0" . (int)$localRow['id']);
$opRow = q1($v2db, "SELECT result_json FROM paylist_manual_operations WHERE operation_key_hash='$opKey'");
$docSave = (string)$opRow['result_json'];
$doc = json_decode($docSave, true); $doc['tuple']['amount'] = (int)$doc['tuple']['amount'] + 1;
$v2db->query("UPDATE paylist_manual_operations SET result_json='"
    . $v2db->real_escape_string(json_encode($doc)) . "' WHERE operation_key_hash='$opKey'");
$rel = cli('v2', $closeArgs);
ck('B5 closure dokumen tuple tujuan rusak ditolak UNKNOWN',
    empty($rel['ok']) && array_key_exists('applied', $rel) && $rel['applied'] === null, json_encode($rel));
$v2db->query("UPDATE paylist_manual_operations SET result_json='"
    . $v2db->real_escape_string($docSave) . "' WHERE operation_key_hash='$opKey'");
// B6 closure sah sesudah oracle dipulihkan
$rel = cli('v2', $closeArgs);
$holdNow = logRow('wg', 'AUDIT87-HANDOFF-HOLD');
ck('B6 closure eksekutor v2 tuple ekonomi penuh sah outcome ada, nol kredit asal, tepat sekali tujuan',
    !empty($rel['ok']) && empty($rel['applied'])
    && strpos((string)$holdNow['apply_note'], 'audit87 handoff-closed:') === 0
    && fin('v2', $pelB, $pidB)['pemasukan'] === 1, json_encode($rel));
$rel = cli('v2', $closeArgs);
ck('B7 closure ulang idempoten (tetap validasi RO)',
    !empty($rel['ok']) && !empty($rel['idempotent'])
    && fin('v2', $pelB, $pidB)['pemasukan'] === 1, json_encode($rel));

// C. restore drill aktual dump staging -> iso + ingress hold/antrean
writeCfg('wg');
$expected = [];
foreach (explode("\n", (string)@file_get_contents($countsFile)) as $line) {
    if (preg_match('/^([a-z0-9_]+)=(.+)$/', trim($line), $m)) $expected[$m[1]] = trim($m[2]);
}
ck('C1 dump aktual staging + hitungan sumber tersedia',
    is_file($dumpFile) && filesize($dumpFile) > 100000 && isset($expected['paylist_log']),
    'dump_bytes=' . (is_file($dumpFile) ? filesize($dumpFile) : 0));
$restore = new mysqli($isoHost, $adminUser, $adminPass, 'a87_restore_iso', $isoPort);
$restore->query("SET @paylist_writer_version = 2");
// Impor dump dilakukan runner via klien mariadb container DB
// iso (DELIMITER trigger tidak bisa multi_query PHP).
$dstTriggers = qn($restore, "SELECT COUNT(*) n FROM information_schema.triggers WHERE trigger_schema='a87_restore_iso'");
ck('C2 restore dump aktual ke DB iso terpisah berhasil (impor runner, trigger ikut)',
    $dstTriggers === (int)($expected['triggers'] ?? -1) && $dstTriggers > 0,
    "triggers=$dstTriggers exp=" . ($expected['triggers'] ?? '?'));
$dstTables = qn($restore, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='a87_restore_iso' AND table_type='BASE TABLE'");
ck('C3 restore: tabel/log/payment/pemasukan persis hitungan sumber',
    $dstTables === (int)($expected['tables'] ?? -1)
    && qn($restore, "SELECT COUNT(*) n FROM paylist_log") === (int)$expected['paylist_log']
    && qn($restore, "SELECT COUNT(*) n FROM payment") === (int)$expected['payment']
    && qn($restore, "SELECT COUNT(*) n FROM pemasukan") === (int)$expected['pemasukan'],
    "tables=$dstTables log=" . qn($restore, "SELECT COUNT(*) n FROM paylist_log")
    . " exp=" . json_encode($expected));
$queueIds = [];
$qr = $restore->query("SELECT id FROM paylist_log WHERE applied_at IS NULL AND (match_status IN ('ambiguous','logged','matched') OR spent_of_log_id IS NOT NULL) ORDER BY id");
while ($qr && ($row = $qr->fetch_assoc())) $queueIds[] = (int)$row['id'];
$queueShaDst = hash('sha256', implode(',', $queueIds));
ck('C4 restore: antrean operator + 918/919/920 lestari persis',
    count($queueIds) === (int)($expected['queue'] ?? -1)
    && ($queueShaDst === ($expected['queue_sha256'] ?? '')
        || $queueShaDst === ($expected['queue_sha256_after'] ?? ''))
    && qn($restore, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3,
    'queue=' . count($queueIds) . " sha_dst=$queueShaDst"
    . ' sha_sblm=' . ($expected['queue_sha256'] ?? '?')
    . ' sha_ssdh=' . ($expected['queue_sha256_after'] ?? '?'));
$restoreTree = "$isoRoot/restore-tree";
sh('mkdir -p ' . escapeshellarg($restoreTree));
sh('cp -a ' . escapeshellarg($instances['wg']['tree'] . '/.') . ' ' . escapeshellarg("$restoreTree/"));
$cfgPhp = "<?php\ndate_default_timezone_set('Asia/Jakarta');\n"
    . "define('DB_HOST', " . var_export($isoHost, true) . ");\n"
    . "define('DB_USERNAME', " . var_export($adminUser, true) . ");\n"
    . "define('DB_PASSWORD', " . var_export($adminPass, true) . ");\n"
    . "define('DB_NAME', 'a87_restore_iso');\n"
    . "\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, $isoPort);\n";
file_put_contents("$restoreTree/db_config.php", $cfgPhp);
chmod("$restoreTree/db_config.php", 0600);
$cntB = qn($restore, "SELECT COUNT(*) n FROM paylist_log");
[$rcInv2, $invOut2] = sh('cd ' . escapeshellarg($restoreTree)
    . ' && php paylist/route_inventory.php --label=audit87-restore-iso');
$inv2 = json_decode(trim($invOut2), true);
ck('C5 inventaris rute restore read-only, aktual UNKNOWN jujur, nol tulis/secret',
    $rcInv2 === 0 && ($inv2['db']['database'] ?? '') === 'a87_restore_iso'
    && ($inv2['actual_route_proven'] ?? true) === false
    && $cntB === qn($restore, "SELECT COUNT(*) n FROM paylist_log")
    && strpos($invOut2, $adminPass) === false);
$restore->close();
// ingress hold marker + antrean hold segar
[$pelC, $pidC, $amtC] = fixture('wg', 146000, 873);
file_put_contents("$isoRoot/PAYLIST_INGRESS_HOLD", "audit87 drill\n");
$r = post('wg', 'AUDIT87-INGRESS-HOLD', $amtC, $VALID_T, sprintf($VALID_X, $fmt($amtC)));
$rowC = logRow('wg', 'AUDIT87-INGRESS-HOLD');
ck('C6 ingress hold: event segar ditahan durabel nol kredit',
    $r[0] === 200 && !empty($r[1]['match']['legacy_pause'])
    && $rowC && $rowC['applied_at'] === null && zeroFin('wg', $pelC, $pidC),
    json_encode($r[1]));
$rowCId = (int)$rowC['id'];
@unlink("$isoRoot/PAYLIST_INGRESS_HOLD");
$r = post('wg', 'AUDIT87-INGRESS-HOLD', $amtC, $VALID_T, sprintf($VALID_X, $fmt($amtC)));
$rowC2 = logRow('wg', 'AUDIT87-INGRESS-HOLD');
ck('C7 sesudah hold dicabut antrean id sama lestari, duplikat nol kredit',
    $rowC2 && (int)$rowC2['id'] === $rowCId && zeroFin('wg', $pelC, $pidC),
    json_encode($r[1]));

// D. rollback audit80 persis berkas + absent manifest + pulih
$wgTree = $instances['wg']['tree'];
$a80Hashes = [
  'containment_b.php' => '41e2f37a63822556fbe31eb0b4e932a2ad8af31fe95fb3cb1a8c7d4227d1f305',
  'containment_b.php.patched' => 'b73d71ff2a91072a7fb3ab01de4a3a2d87675853d0200372f16c30eb0d714dc5',
  'notify.php' => '0044c922664336ad9e13b91990fb70e1fedb2e559d4d1ba0a057bac0e3eb70ad',
  'notify.php.patched' => '6e4682a853098f232309e1759f2be409fbf2dd77e763d79bf9476fdfe2eacebf',
];
$hashOk = true;
foreach ($a80Hashes as $f => $h)
    if (!is_file("$a80Dir/$f") || hash_file('sha256', "$a80Dir/$f") !== $h) $hashOk = false;
ck('D1 paket audit80 wg asli+patched hash persis manifest', $hashOk);
sh('cp ' . escapeshellarg("$a80Dir/containment_b.php.patched") . ' ' . escapeshellarg("$wgTree/paylist/containment_b.php"));
sh('cp ' . escapeshellarg("$a80Dir/notify.php.patched") . ' ' . escapeshellarg("$wgTree/paylist/notify.php"));
ck('D2 audit80 terpasang iso hash persis',
    hash_file('sha256', "$wgTree/paylist/containment_b.php") === $a80Hashes['containment_b.php.patched']
    && hash_file('sha256', "$wgTree/paylist/notify.php") === $a80Hashes['notify.php.patched']);
[$pelD, $pidD, $amtD] = fixture('wg', 157000, 874);
$r = post('wg', 'AUDIT87-PAYOUT-A80', $amtD, 'Pencairan dana berhasil',
    'Proses pencairan dana sebesar Rp' . $fmt($amtD) . ' telah selesai.');
ck('D3 saringan pencairan audit80 aktif nol finansial',
    zeroFin('wg', $pelD, $pidD), json_encode($r[1]));
// rollback penuh: berkas asli + berkas tambahan kandidat absen
stopServer('wg');
sh('cp ' . escapeshellarg("$a80Dir/containment_b.php") . ' ' . escapeshellarg("$wgTree/paylist/containment_b.php"));
sh('cp ' . escapeshellarg("$a80Dir/notify.php") . ' ' . escapeshellarg("$wgTree/paylist/notify.php"));
@unlink("$wgTree/paylist/disburse_guard.php");
@unlink("$wgTree/paylist/release_authority.php");
[$rcLint, $lintOut] = sh('php -l ' . escapeshellarg("$wgTree/paylist/containment_b.php")
    . ' && php -l ' . escapeshellarg("$wgTree/paylist/notify.php"));
$guardCount = substr_count(strtolower((string)file_get_contents("$wgTree/paylist/notify.php")), 'pencairan');
ck('D4 rollback audit80: hash asli persis, lint bersih, guard pencairan absen, berkas tambahan absen',
    hash_file('sha256', "$wgTree/paylist/containment_b.php") === $a80Hashes['containment_b.php']
    && hash_file('sha256', "$wgTree/paylist/notify.php") === $a80Hashes['notify.php']
    && $rcLint === 0 && $guardCount === 0
    && !file_exists("$wgTree/paylist/disburse_guard.php")
    && !file_exists("$wgTree/paylist/release_authority.php"),
    "guard=$guardCount");
$rowC3 = logRow('wg', 'AUDIT87-INGRESS-HOLD');
ck('D5 antrean hold segar lestari id sama selama rollback audit80',
    $rowC3 && (int)$rowC3['id'] === $rowCId && zeroFin('wg', $pelC, $pidC));
// pulihkan kandidat audit87 penuh
$dbCfgSave = (string)file_get_contents("$wgTree/db_config.php");
sh('cp -a ' . escapeshellarg("$src/.") . ' ' . escapeshellarg("$wgTree/"));
file_put_contents("$wgTree/db_config.php", $dbCfgSave);
chmod("$wgTree/db_config.php", 0600);
ck('D6 kandidat audit87 dipulihkan + server hidup',
    is_file("$wgTree/paylist/release_authority.php") && startServer('wg'));
$rel = releaseCli('wg', $rowCId, $pidC, $pelC, 'AUDIT87-BUKTI-INGRESS');
ck('D7 release hold segar sesudah rollback/pulih tepat sekali',
    !empty($rel['applied']) && fin('wg', $pelC, $pidC)['pemasukan'] === 1, json_encode($rel));

foreach (['wg','v2'] as $n)
    ck("Z $n 918/919/920 lestari",
        qn($instances[$n]['conn'], "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);
$auditBody = (string)@file_get_contents("$isoRoot/cross-audit.jsonl");
ck('Z audit hash saja tanpa bukti mentah/secret fixture',
    strpos($auditBody, 'AUDIT87-BUKTI') === false
    && strpos($auditBody, 'REDACTED') === false
    && strpos($auditBody, $adminPass) === false);
foreach (array_keys($procs) as $n) stopServer($n);
sh('rm -rf ' . escapeshellarg($isoRoot));
ck('cleanup tree iso terhapus', !file_exists($isoRoot));
echo "TOTAL AUDIT87-RO PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
