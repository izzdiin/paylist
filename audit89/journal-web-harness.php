<?php
// Audit89-B harness journal+web STAGING terisolasi laptopgrt2.
// Basis final/ audit89 (audit88 + A mysqli-strict + B
// CLI-only/journal backup-restore). Fixture sintetis; produksi
// + deV2 live tidak disentuh. Secret fixture via env runner.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$wgSrc = $argv[1] ?? '/tmp/a89j-wg-src';
$v2Src = $argv[2] ?? '/tmp/a89j-v2-src';
$dbHost = getenv('A89J_DB_HOST') ?: '172.21.0.89';
$adminUser = getenv('A89J_ADMIN_USER') ?: 'a89j_admin';
$adminPass = getenv('A89J_ADMIN_PASS') ?: '';
$secret = getenv('A89J_NOTIFY_SECRET') ?: '';
if ($adminPass === '' || $secret === '') { echo "ABORT env fixture\n"; exit(2); }
echo "AUDIT89-JOURNAL-WEB waktu=" . date('c') . "\n";
$admin = new mysqli($dbHost, $adminUser, $adminPass);
if ($admin->connect_error) { echo "ABORT admin\n"; exit(2); }
$pass = 0; $fail = 0; $procs = [];
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }

$iso = '/tmp/a89j-iso';
sh('rm -rf ' . escapeshellarg($iso));
sh('mkdir -p ' . escapeshellarg($iso) . ' ' . escapeshellarg("$iso/backups"));
sh('cp /tmp/a89j-ca/ca.pem ' . escapeshellarg("$iso/ca.pem"));
chmod("$iso/ca.pem", 0644);
sh('chgrp 1001 ' . escapeshellarg($iso) . ' ' . escapeshellarg("$iso/backups"));
chmod($iso, 0750); chmod("$iso/backups", 0750);

$inst = [
  'warganet' => ['db' => 'a89j_wg_iso', 'port' => 18493, 'dir' => 'paylist'],
  'v2new'    => ['db' => 'a89j_v2_iso', 'port' => 18494, 'dir' => 'bayarQR'],
  'execqr'   => ['db' => 'a89j_wg_iso', 'port' => 0,     'dir' => 'bayarQR'],
];
foreach ($inst as $name => $c) {
    $tree = "$iso/$name";
    sh('mkdir -p ' . escapeshellarg($tree) . ' ' . escapeshellarg("$iso/$name-sess")
        . ' ' . escapeshellarg("$tree/functions"));
    if ($name === 'warganet') {
        sh('cp -a ' . escapeshellarg("$wgSrc/.") . ' ' . escapeshellarg("$tree/"));
        // overlay SELURUH final/paylist audit89 ke tree wg audit87
        sh('cp -a ' . escapeshellarg("$v2Src/paylist/.") . ' ' . escapeshellarg("$tree/paylist/"));
        sh('rm -f ' . escapeshellarg("$tree/paylist/C2_FENCE") . ' '
            . escapeshellarg("$tree/paylist/LEGACY_PAUSE"));
    } else {
        sh('mkdir -p ' . escapeshellarg("$tree/bayarQR"));
        sh('cp -a ' . escapeshellarg("$v2Src/bayarQR/.") . ' ' . escapeshellarg("$tree/bayarQR/"));
        file_put_contents("$tree/functions/poin.php",
            "<?php\nfunction beriPoinPembayaran(\$db, \$idPelanggan, \$statusLama) {\n"
            . "  \$db->query(\"UPDATE pelanggan SET poin = poin + 2 WHERE id_pelanggan = \" . (int)\$idPelanggan);\n"
            . "  return 2;\n}\n");
        file_put_contents("$tree/functions/kontak.php",
            "<?php\nfunction kontak_daftar_email(\$pel) { return []; }\n"
            . "function kontak_daftar_wa(\$pel) { return []; }\n");
        file_put_contents("$tree/csrf.php",
            "<?php\nfunction csrf_token() { return \$_SESSION['csrf_token'] ?? ''; }\n"
            . "function csrf_token_valid() { return hash_equals((string)(\$_SESSION['csrf_token'] ?? ''), (string)(\$_POST['csrf_token'] ?? '')); }\n");
    }
    $cfgPhp = "<?php\ndate_default_timezone_set('Asia/Jakarta');\n"
        . "define('DB_HOST', " . var_export($dbHost, true) . ");\n"
        . "define('DB_USERNAME', " . var_export($adminUser, true) . ");\n"
        . "define('DB_PASSWORD', " . var_export($adminPass, true) . ");\n"
        . "define('DB_NAME', " . var_export($c['db'], true) . ");\n"
        . "\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);\n"
        . "if (\$conn->connect_error) { die('db iso gagal'); }\n";
    file_put_contents("$tree/db_config.php", $cfgPhp);
    sh('chgrp 1001 ' . escapeshellarg("$tree/db_config.php"));
    chmod("$tree/db_config.php", 0640);
    sh('chmod -R a+rX ' . escapeshellarg($tree));
    $inst[$name]['tree'] = $tree;
    $inst[$name]['conn'] = new mysqli($dbHost, $adminUser, $adminPass, $c['db']);
    echo "iso $name db={$c['db']} tree=$tree\n";
}
$wg = $inst['warganet']['conn']; $v2 = $inst['v2new']['conn'];
$v2->query("CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64))");
$v2->query("CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64))");
$v2->query("CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64))");
$v2->query("CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT)");
$v2->query("CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT)");
foreach ([$wg, $v2] as $db) {
    try { $db->query("DELETE FROM paylist_config"); } catch (Throwable $e) {}
    $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('" . hash('sha256', $secret) . "')");
}
foreach ([918, 919, 920] as $id) {
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A89J','synthetic',NULL,'','',NULL,'A89J-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A89J','synthetic',NULL,'','','','A89J-SEED-$id','logged','{}')");
}
$v2->query("DELETE FROM users");
$v2->query("INSERT INTO users (username,role) VALUES ('Izzudin','super administrator'),('Ridwan','super administrator')");
try {
    $cols = []; $rr = $wg->query("SHOW COLUMNS FROM users");
    while ($rr && ($cc = $rr->fetch_assoc())) $cols[] = $cc;
    foreach (['Izzudin', 'Ridwan'] as $uname) {
        $names = []; $vals = [];
        foreach ($cols as $cc) {
            if (stripos((string)$cc['Extra'], 'auto_increment') !== false) continue;
            $names[] = '`' . $cc['Field'] . '`';
            if ($cc['Field'] === 'username') $vals[] = "'$uname'";
            elseif ($cc['Field'] === 'role') $vals[] = "'super administrator'";
            elseif (preg_match("/^enum\('([^']*)'/", (string)$cc['Type'], $em)) $vals[] = "'" . $wg->real_escape_string($em[1]) . "'";
            elseif (preg_match('/int|decimal|float|double/', (string)$cc['Type'])) $vals[] = '0';
            elseif (preg_match('/date|time/', (string)$cc['Type'])) $vals[] = "'2026-01-01 00:00:00'";
            else $vals[] = "''";
        }
        $wg->query("DELETE FROM users WHERE username='$uname'");
        $wg->query("INSERT INTO users (" . implode(',', $names) . ") VALUES (" . implode(',', $vals) . ")");
    }
} catch (Throwable $e) { echo "WARN users wg: " . $e->getMessage() . "\n"; }
foreach (['warganet', 'v2new'] as $name) {
    $f = $inst[$name]['tree'] . '/a89j-sess.php';
    file_put_contents($f, "<?php\nsession_save_path(" . var_export("$iso/$name-sess", true)
        . ");\nsession_id('a89jsessIzzudin');\nsession_start();\n"
        . "\$_SESSION['username']='Izzudin';\n\$_SESSION['csrf_token']='a89j-csrf';\n"
        . "session_write_close();\necho 'ok';\n");
    sh('php ' . escapeshellarg($f)); @unlink($f);
}
$serverId = (int)$admin->query('SELECT @@server_id AS sid')->fetch_assoc()['sid'];
$hostname = (string)$admin->query('SELECT @@hostname AS hn')->fetch_assoc()['hn'];
$journalIdentity = null; $lockIdentity = null;
function writeCfg($enabled = true, $lockTimeout = 10) {
    global $iso, $dbHost, $serverId, $hostname, $journalIdentity, $lockIdentity;
    $roPass = getenv('A89J_RO_PASS'); $wrWg = getenv('A89J_WR_WG_PASS'); $wrV2 = getenv('A89J_WR_V2_PASS');
    $mk = function ($schema, $account, $dialect, $other, $roUser, $wrUser, $wrPass)
        use ($iso, $dbHost, $serverId, $hostname, $roPass) {
        return ['schema' => $schema, 'server_id' => $serverId, 'hostname' => $hostname,
            'account' => $account, 'dialect' => $dialect, 'other' => $other,
            'ro' => ['host' => $dbHost, 'port' => 3306, 'user' => $roUser,
                'password' => $roPass, 'connect_timeout_seconds' => 3,
                'require_tls' => true, 'ssl_ca' => "$iso/ca.pem", 'ssl_verify_host' => $dbHost],
            'writer' => ['host' => $dbHost, 'port' => 3306, 'user' => $wrUser,
                'password' => $wrPass, 'connect_timeout_seconds' => 3,
                'require_tls' => true, 'ssl_ca' => "$iso/ca.pem", 'ssl_verify_host' => $dbHost]];
    };
    $cfg = ['version' => 3, 'environment' => 'staging',
        'authority_id' => 'audit89-journal-web-iso',
        'release_enabled' => $enabled, 'shared_filesystem' => true,
        'allow_fault_injection' => false,
        'trusted_owner_uid' => 0, 'trusted_group_gid' => 1001,
        'executor_billing' => 'warganet',
        'destination_release_enabled' => ['warganet' => true, 'v2new' => true],
        'lock_path' => "$iso/release.lock",
        'audit_log_path' => "$iso/cross-audit.jsonl",
        'journal_identity' => $journalIdentity
            ?? ['device' => 0, 'inode' => 1, 'genesis_sha256' => str_repeat('0', 64)],
        'lock_identity' => $lockIdentity ?? ['device' => 0, 'inode' => 1],
        'lock_timeout_seconds' => $lockTimeout,
        'actors' => ['operator' => 'Izzudin', 'backup' => 'Ridwan'],
        'cli_actor_uids' => ['Izzudin' => [0], 'Ridwan' => [1001]],
        'active_role' => 'operator',
        'billings' => [
            'warganet' => $mk('a89j_wg_iso', 'warganet', 'paylist', 'v2new',
                'a89j_ro_wg', 'a89j_wg_writer', $wrWg),
            'v2new' => $mk('a89j_v2_iso', 'netter-shopeepay', 'qris', 'warganet',
                'a89j_ro_v2', 'a89j_v2_writer', $wrV2),
        ]];
    file_put_contents("$iso/paylist-release-authority.json", json_encode($cfg));
    sh('chgrp 1001 ' . escapeshellarg("$iso/paylist-release-authority.json"));
    chmod("$iso/paylist-release-authority.json", 0640);
}
function startServer($name) {
    global $inst, $iso, $procs;
    $env = getenv(); $env['PHP_CLI_SERVER_WORKERS'] = '4';
    $p = proc_open(['php', '-d', 'session.save_path=' . "$iso/$name-sess",
        '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $inst[$name]['port'],
        '-t', $inst[$name]['tree']],
        [['pipe','r'], ['file',"$iso/$name-server.log",'a'], ['file',"$iso/$name-server.log",'a']],
        $pipes, null, $env);
    $procs[$name] = $p;
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $inst[$name]['port'], $e, $es, 0.2);
        if ($s) { fclose($s); return true; } usleep(100000);
    }
    return false;
}
foreach (['warganet', 'v2new'] as $n) ck("server SAPI $n hidup", startServer($n));
function httpRaw($port, $path, $body, $headers) {
    $req = "POST $path HTTP/1.1\r\nHost: 127.0.0.1\r\n" . implode('', $headers)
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
function postV2($dedupe, $amount, $title, $text, $type = 'payment') {
    global $inst, $secret;
    return httpRaw($inst['v2new']['port'], '/bayarQR/notify.php',
        json_encode(['type' => $type, 'device' => 'A89J', 'pkg' => 'id.co.shopee.pay',
            'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
            'amount' => $amount, 'notif_time' => '2026-12-18 08:00:00']),
        ["Content-Type: application/json\r\n", "X-QRIS-Secret: $secret\r\n"]);
}
$pelSeq = 999997800;
function insertGeneric($db, $table, $over) {
    $cols = []; $rr = $db->query("SHOW COLUMNS FROM `$table`");
    while ($rr && ($cc = $rr->fetch_assoc())) $cols[] = $cc;
    $names = []; $vals = [];
    foreach ($cols as $cc) {
        $f = $cc['Field'];
        if (stripos((string)$cc['Extra'], 'auto_increment') !== false && !array_key_exists($f, $over)) continue;
        if (array_key_exists($f, $over)) { $v = $over[$f]; }
        elseif ($cc['Default'] !== null || $cc['Null'] === 'YES') continue;
        elseif (preg_match("/^enum\('([^']*)'/", (string)$cc['Type'], $em)) $v = $em[1];
        elseif (preg_match('/int|decimal|float|double/', (string)$cc['Type'])) $v = 0;
        elseif (preg_match('/date|time/', (string)$cc['Type'])) $v = '2026-01-01 00:00:00';
        else $v = '';
        $names[] = "`$f`";
        $vals[] = $v === null ? 'NULL'
            : (is_int($v) ? (string)$v : "'" . $db->real_escape_string((string)$v) . "'");
    }
    if (!$db->query("INSERT INTO `$table` (" . implode(',', $names) . ") VALUES (" . implode(',', $vals) . ")"))
        echo "WARN insert $table: " . $db->error . "\n";
    return (int)$db->insert_id;
}
function fixtureV2($base, $kode) {
    global $v2, $pelSeq; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A89J Test',
        'layanan' => 'A89J-Profile', 'email' => "a89j-$pel@example.invalid",
        'no_hp' => '6280000000004', 'username' => "a89j-$pel", 'tagihan' => $base,
        'password' => 'A89J-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A89J-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A89J-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A89J Test',
        'layanan' => 'A89J-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function finV2($pel, $pid) {
    global $v2;
    $p = q1($v2, "SELECT status FROM proforma WHERE id=$pid");
    $c = q1($v2, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?',
        'pemasukan' => qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function zeroFin($f) { return $f['status'] === 'UNPAID' && $f['pemasukan'] === 0
    && $f['poin'] === 7 && $f['masa'] === 5; }
function paidFin($f) { return $f['status'] === 'PAID' && $f['pemasukan'] === 1
    && $f['poin'] === 9 && $f['masa'] === 35; }
function logV2($dedupe) {
    global $v2;
    $st = $v2->prepare("SELECT id,amount,match_status,matched_id_proforma,applied_at FROM qris_notif_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
$paidAt = date('Y-m-d H:00:00', time() - 3600);
function cli($name, $args) {
    global $inst;
    [$rc, $out] = sh('cd ' . escapeshellarg($inst[$name]['tree'])
        . ' && php ' . $inst[$name]['dir'] . '/containment_release.php ' . $args);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc, '_raw' => $out]
        : ['ok' => false, 'applied' => false, 'note' => $out, '_rc' => $rc, '_raw' => $out];
}
function relArgs($logId, $pid, $pel, $bukti) {
    global $paidAt;
    return '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=Izzudin --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$pel)
        . ' --provider=shopeepay --destination-billing=v2new';
}
function webRematch($instName, $path, $fields) {
    global $inst;
    $body = http_build_query($fields + ['csrf_token' => 'a89j-csrf']);
    return httpRaw($inst[$instName]['port'], $path, $body,
        ["Content-Type: application/x-www-form-urlencoded\r\n",
         "Cookie: PHPSESSID=a89jsessIzzudin\r\n"]);
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
$T = 'ShopeePay Merchant'; $X = 'Rp%s diterima di Netter.';
$journal = "$iso/cross-audit.jsonl";
$jhash = function () use ($journal) {
    return file_exists($journal) ? hash_file('sha256', $journal) : 'ABSENT';
};
$jlines = function () use ($journal) {
    return file_exists($journal) ? count(file($journal)) : -1;
};

// 1 genesis CLI + enable; notify karantina normal
writeCfg(false);
$init = cli('warganet', '--init-journal --actor=Izzudin');
ck('1a genesis journal CLI operator', !empty($init['ok'])
    && !empty($init['journal_identity']['genesis_sha256']), json_encode($init));
$journalIdentity = $init['journal_identity'] ?? null;
$lockIdentity = $init['lock_identity'] ?? null;
writeCfg(true);
[$pel1, $pid1, $amt1] = fixtureV2(150000, 891);
$r = postV2('A89J-A', $amt1, $T, sprintf($X, $fmt($amt1)));
$rowA = logV2('A89J-A');
ck('1b notify web normal karantina ambiguous nol auto-apply',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['quarantined'])
    && empty($rowA['applied_at']) && zeroFin(finV2($pel1, $pid1)), json_encode($r[1]));

// 2 web release/rematch BLOCK_CLI_ONLY kedua tree, nol kredit
foreach ([['manual-release', '/bayarQR/qris_rematch.php', 'v2new',
            ['log_id' => $rowA['id'], 'action' => 'manual-release', 'proforma_id' => $pid1,
             'bukti' => 'A89J-BUKTI-A-8901', 'provider' => 'shopeepay', 'paid_at' => $paidAt]],
          ['forcematch', '/bayarQR/qris_rematch.php', 'v2new',
            ['log_id' => $rowA['id'], 'action' => 'forcematch', 'proforma_id' => $pid1,
             'bukti' => 'A89J-BUKTI-A-8901', 'provider' => 'shopeepay', 'paid_at' => $paidAt]],
          ['rematch', '/bayarQR/qris_rematch.php', 'v2new',
            ['log_id' => $rowA['id'], 'action' => 'rematch']],
          ['manual-release wg', '/paylist/paylist_rematch.php', 'warganet',
            ['log_id' => 918, 'action' => 'manual-release', 'payment_id' => $pid1,
             'bukti' => 'A89J-BUKTI-A-8901', 'provider' => 'shopeepay', 'paid_at' => $paidAt]],
          ['rematch wg', '/paylist/paylist_rematch.php', 'warganet',
            ['log_id' => 918, 'action' => 'rematch']]] as [$label, $path, $instName, $fields]) {
    $r = webRematch($instName, $path, $fields);
    ck("2 web $label BLOCK_CLI_ONLY 403 nol kredit",
        $r[0] === 403 && ($r[1]['authority_decision'] ?? '') === 'BLOCK_CLI_ONLY'
        && empty($r[1]['applied']) && zeroFin(finV2($pel1, $pid1)),
        json_encode($r[1]) . ' http=' . $r[0]);
}
ck('2b journal tidak bergerak oleh web BLOCK', $jlines() === 1, 'lines=' . $jlines());

// 3 CLI release1 tepat sekali + backup journal
$rel = cli('execqr', relArgs((int)$rowA['id'], $pid1, $pel1, 'A89J-BUKTI-A-8901'));
ck('3a CLI release1 tujuan v2new PAID tepat sekali',
    !empty($rel['applied']) && paidFin(finV2($pel1, $pid1)), json_encode($rel));
$bk1 = "$iso/backups/journal-1.jsonl";
$res = cli('warganet', '--journal-backup=' . escapeshellarg($bk1) . ' --actor=Izzudin');
$man1 = json_decode(trim((string)@file_get_contents($bk1 . '.manifest.json')), true);
ck('3b journal backup CLI manifest head persis mode 0660',
    !empty($res['ok']) && is_array($man1)
    && (int)$man1['seq'] === $jlines() - 1
    && ($man1['file_sha256'] ?? '') === $jhash()
    && (fileperms($bk1) & 0777) === 0660
    && (fileperms($bk1 . '.manifest.json') & 0777) === 0660,
    json_encode($res));
$res = cli('warganet', '--journal-backup=' . escapeshellarg($bk1) . ' --actor=Izzudin');
ck('3c backup menimpa backup lama ditolak',
    empty($res['ok']) && ($res['authority_decision'] ?? '') === 'BLOCK_JOURNAL_BACKUP',
    json_encode($res));
$res = cli('warganet', '--journal-reconcile --actor=Izzudin');
ck('3d journal reconcile CLI lulus seq/head',
    !empty($res['ok']) && (int)$res['seq'] === $jlines() - 1, json_encode($res));

// 4 release2 baru sesudah backup1 -> backup1 stale
[$pel2, $pid2, $amt2] = fixtureV2(160000, 892);
postV2('A89J-B', $amt2, $T, sprintf($X, $fmt($amt2)));
$rowB = logV2('A89J-B');
$rel = cli('execqr', relArgs((int)$rowB['id'], $pid2, $pel2, 'A89J-BUKTI-B-8902'));
ck('4a CLI release2 sesudah backup PAID tepat sekali',
    !empty($rel['applied']) && paidFin(finV2($pel2, $pid2)), json_encode($rel));
$hashAfter2 = $jhash(); $linesAfter2 = $jlines();
$res = cli('warganet', '--journal-restore=' . escapeshellarg($bk1) . ' --actor=Izzudin');
ck('4b restore saat release_enabled=true BLOCK journal utuh',
    empty($res['ok']) && $jhash() === $hashAfter2, json_encode($res));
writeCfg(false);
$res = cli('warganet', '--journal-restore=' . escapeshellarg($bk1) . ' --actor=Izzudin');
ck('4c restore backup stale sesudah release baru DITOLAK divergensi/stale journal aktif utuh',
    empty($res['ok'])
    && in_array($res['authority_decision'] ?? '', ['BLOCK_JOURNAL_STALE', 'BLOCK_JOURNAL_DIVERGED'], true)
    && $jhash() === $hashAfter2 && $jlines() === $linesAfter2
    && paidFin(finV2($pel2, $pid2)), json_encode($res));
ck('4d tidak ada quarantine/temp dari restore stale',
    count(glob("$iso/cross-audit.jsonl.quarantine-*") ?: []) === 0
    && count(glob("$iso/cross-audit.jsonl.restore-tmp-*") ?: []) === 0);

// 5 backup segar + bencana journal hilang + restore/re-pin/reconcile
$bk2 = "$iso/backups/journal-2.jsonl";
$res = cli('warganet', '--journal-backup=' . escapeshellarg($bk2) . ' --actor=Izzudin');
ck('5a backup segar sesudah release2 (release disabled tetap bisa backup CLI)',
    !empty($res['ok']) && (int)($res['manifest']['seq'] ?? -1) === $linesAfter2 - 1,
    json_encode($res));
$savedNew = "$iso/backups/journal-active-saved.jsonl";
rename($journal, $savedNew);
ck('5b simulasi bencana journal aktif hilang', !file_exists($journal));
// lock dipegang proses lain: restore tidak jalan bersamaan
$holder = proc_open(['php', '-r',
    '$f=fopen($argv[1],"cb"); flock($f,LOCK_EX); echo "locked\n"; sleep(6);',
    "$iso/release.lock"],
    [['pipe','r'], ['pipe','w'], ['pipe','w']], $hpipes);
$hOut = fgets($hpipes[1]);
writeCfg(false, 2);
$res = cli('warganet', '--journal-restore=' . escapeshellarg($bk2) . ' --actor=Izzudin');
ck('5c restore saat lock dipegang BLOCK_LOCK_BUSY tidak ada old/new bersamaan',
    trim((string)$hOut) === 'locked' && empty($res['ok'])
    && ($res['authority_decision'] ?? '') === 'BLOCK_LOCK_BUSY'
    && !file_exists($journal), json_encode($res));
proc_terminate($holder); proc_close($holder);
writeCfg(false, 10);
$res = cli('warganet', '--journal-restore=' . escapeshellarg($bk2) . ' --actor=Izzudin');
$newIdentity = $res['journal_identity'] ?? null;
ck('5d restore backup segar terisolasi ok inode baru genesis sama',
    !empty($res['ok']) && is_array($newIdentity)
    && (int)$newIdentity['inode'] !== (int)$journalIdentity['inode']
    && ($newIdentity['genesis_sha256'] ?? '') === ($journalIdentity['genesis_sha256'] ?? '')
    && $jhash() === $hashAfter2, json_encode($res));
// sebelum re-pin: enable pun release BLOCK pin
[$pel3, $pid3, $amt3] = fixtureV2(170000, 893);
postV2('A89J-C', $amt3, $T, sprintf($X, $fmt($amt3)));
$rowC = logV2('A89J-C');
writeCfg(true);
$rel = cli('execqr', relArgs((int)$rowC['id'], $pid3, $pel3, 'A89J-BUKTI-C-8903'));
ck('5e sebelum re-pin release BLOCK identitas nol kredit notify tetap karantina',
    empty($rel['applied']) && zeroFin(finV2($pel3, $pid3))
    && ($rowC['match_status'] ?? '') === 'ambiguous', json_encode($rel));
$journalIdentity = $newIdentity;
writeCfg(false);
$res = cli('warganet', '--journal-reconcile --actor=Izzudin');
ck('5f sesudah re-pin reconcile lulus sebelum enable',
    !empty($res['ok']) && empty($res['release_enabled'])
    && (int)$res['seq'] === $linesAfter2 - 1, json_encode($res));
writeCfg(true);
$rel = cli('execqr', relArgs((int)$rowC['id'], $pid3, $pel3, 'A89J-BUKTI-C-8903'));
ck('5g sesudah re-pin+reconcile+enable CLI release3 PAID tepat sekali',
    !empty($rel['applied']) && paidFin(finV2($pel3, $pid3)), json_encode($rel));

// 6 blank genesis dilarang + pulih dari backup segar
$bk3 = "$iso/backups/journal-3.jsonl";
$res = cli('warganet', '--journal-backup=' . escapeshellarg($bk3) . ' --actor=Izzudin');
ck('6a backup segar sesudah release3', !empty($res['ok']), json_encode($res));
$hashAfter3 = $jhash();
writeCfg(false);
rename($journal, "$iso/backups/journal-active-saved3.jsonl");
file_put_contents($journal, '');
sh('chgrp 1001 ' . escapeshellarg($journal)); chmod($journal, 0660);
$res = cli('warganet', '--init-journal --actor=Izzudin');
ck('6b init blank genesis authority established DITOLAK berkas tetap kosong',
    empty($res['ok']) && filesize($journal) === 0
    && strpos((string)($res['note'] ?? ''), 'blank') !== false, json_encode($res));
$res = cli('warganet', '--journal-restore=' . escapeshellarg($bk3) . ' --actor=Izzudin');
$newIdentity = $res['journal_identity'] ?? null;
ck('6c restore dari backup mengganti berkas kosong, lama dikarantina satu audit path',
    !empty($res['ok']) && $jhash() === $hashAfter3
    && !empty($res['quarantine_path']) && file_exists((string)$res['quarantine_path'])
    && filesize((string)$res['quarantine_path']) === 0, json_encode($res));
$journalIdentity = $newIdentity;
writeCfg(false);
$res = cli('warganet', '--journal-reconcile --actor=Izzudin');
ck('6d reconcile sesudah restore blank lulus', !empty($res['ok']), json_encode($res));
writeCfg(true);

// 7 release4 lalu stale lagi + web/notify akhir
[$pel4, $pid4, $amt4] = fixtureV2(180000, 894);
$r = postV2('A89J-D', $amt4, $T, sprintf($X, $fmt($amt4)));
$rowD = logV2('A89J-D');
ck('7a notify karantina normal sesudah restore',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && zeroFin(finV2($pel4, $pid4)),
    json_encode($r[1]));
$rel = cli('execqr', relArgs((int)$rowD['id'], $pid4, $pel4, 'A89J-BUKTI-D-8904'));
ck('7b CLI release4 PAID tepat sekali',
    !empty($rel['applied']) && paidFin(finV2($pel4, $pid4)), json_encode($rel));
$hashAfter4 = $jhash();
writeCfg(false);
$res = cli('warganet', '--journal-restore=' . escapeshellarg($bk3) . ' --actor=Izzudin');
ck('7c restore backup pra-release4 stale ditolak journal utuh',
    empty($res['ok'])
    && in_array($res['authority_decision'] ?? '', ['BLOCK_JOURNAL_STALE', 'BLOCK_JOURNAL_DIVERGED'], true)
    && $jhash() === $hashAfter4 && paidFin(finV2($pel4, $pid4)), json_encode($res));
// 7c2 journal aktif hilang + backup stale: divergensi DB menolak
writeCfg(true);
$bk4 = "$iso/backups/journal-4.jsonl";
$res = cli('warganet', '--journal-backup=' . escapeshellarg($bk4) . ' --actor=Izzudin');
ck('7c2a backup segar sesudah release4', !empty($res['ok']), json_encode($res));
writeCfg(false);
rename($journal, "$iso/backups/journal-active-saved4.jsonl");
$res = cli('warganet', '--journal-restore=' . escapeshellarg($bk3) . ' --actor=Izzudin');
ck('7c2b journal hilang + restore stale DITOLAK divergensi DB journal tetap absen',
    empty($res['ok'])
    && ($res['authority_decision'] ?? '') === 'BLOCK_JOURNAL_DIVERGED'
    && !file_exists($journal) && paidFin(finV2($pel4, $pid4)), json_encode($res));
$res = cli('warganet', '--journal-restore=' . escapeshellarg($bk4) . ' --actor=Izzudin');
ck('7c2c restore backup segar sesudah stale ditolak ok',
    !empty($res['ok']) && $jhash() === $hashAfter4, json_encode($res));
$journalIdentity = $res['journal_identity'] ?? null;
writeCfg(false);
$res = cli('warganet', '--journal-reconcile --actor=Izzudin');
ck('7c2d reconcile sesudah re-pin restore segar lulus', !empty($res['ok']), json_encode($res));
writeCfg(true);
[$pel5, $pid5, $amt5] = fixtureV2(190000, 895);
postV2('A89J-E', $amt5, $T, sprintf($X, $fmt($amt5)));
$rowE = logV2('A89J-E');
$r = webRematch('v2new', '/bayarQR/qris_rematch.php',
    ['log_id' => $rowE['id'], 'action' => 'manual-release', 'proforma_id' => $pid5,
     'bukti' => 'A89J-BUKTI-E-8905', 'provider' => 'shopeepay', 'paid_at' => $paidAt]);
ck('7d web release akhir tetap BLOCK_CLI_ONLY karantina lestari',
    $r[0] === 403 && ($r[1]['authority_decision'] ?? '') === 'BLOCK_CLI_ONLY'
    && zeroFin(finV2($pel5, $pid5)), json_encode($r[1]));
$res = cli('warganet', '--journal-identity');
ck('7e journal identity rantai terverifikasi head akhir',
    !empty($res['ok']) && (int)$res['seq'] === $jlines() - 1, json_encode($res));
ck('7f baris 918/919/920 lestari kedua DB',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3);
foreach ($procs as $p) { proc_terminate($p); proc_close($p); }
echo "AUDIT89-JOURNAL-WEB PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
