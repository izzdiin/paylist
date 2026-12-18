<?php
// Audit88 harness paritas bayarQR STAGING terisolasi.
// Container iso laptopgrt2: DB wg skema warganet_staging
// (schema-only), DB v2 skema deV2 + DDL tuple qris audit88.
// Fixture sintetis saja; produksi/deV2 live tidak disentuh.
// Secret fixture digenerate runner via env, tidak dicetak.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$wgSrc = $argv[1] ?? '/tmp/a88p-wg-src';       // tree paylist audit87+88
$v2Src = $argv[2] ?? '/tmp/a88p-v2-src';       // final/ (bayarQR+paylist88)
$dbHost = getenv('A88P_DB_HOST') ?: '172.21.0.88';
$adminUser = getenv('A88P_ADMIN_USER') ?: 'a88p_admin';
$adminPass = getenv('A88P_ADMIN_PASS') ?: '';
$secret = getenv('A88P_NOTIFY_SECRET') ?: '';
if ($adminPass === '' || $secret === '') { echo "ABORT env fixture\n"; exit(2); }
echo "AUDIT88-PARITY waktu=" . date('c') . "\n";
$admin = new mysqli($dbHost, $adminUser, $adminPass);
if ($admin->connect_error) { echo "ABORT admin\n"; exit(2); }
$pass = 0; $fail = 0; $procs = [];
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }

$iso = '/tmp/a88p-iso';
sh('rm -rf ' . escapeshellarg($iso));
sh('mkdir -p ' . escapeshellarg($iso));
sh('cp /tmp/a88p-ca/ca.pem ' . escapeshellarg("$iso/ca.pem"));
chmod("$iso/ca.pem", 0644);
sh('chgrp 1001 ' . escapeshellarg($iso)); chmod($iso, 0750);

$inst = [
  'warganet' => ['db' => 'a88p_wg_iso', 'port' => 18491, 'dir' => 'paylist'],
  'v2new'    => ['db' => 'a88p_v2_iso', 'port' => 18492, 'dir' => 'bayarQR'],
  'execqr'   => ['db' => 'a88p_wg_iso', 'port' => 0,     'dir' => 'bayarQR'],
];
foreach ($inst as $name => $c) {
    $tree = "$iso/$name";
    sh('mkdir -p ' . escapeshellarg($tree) . ' ' . escapeshellarg("$iso/$name-sess")
        . ' ' . escapeshellarg("$tree/functions"));
    if ($name === 'warganet') {
        sh('cp -a ' . escapeshellarg("$wgSrc/.") . ' ' . escapeshellarg("$tree/"));
        // authority bersama + cross guard audit88 menimpa versi 87
        sh('cp ' . escapeshellarg("$v2Src/paylist/release_authority.php")
            . ' ' . escapeshellarg("$tree/paylist/release_authority.php"));
        sh('cp ' . escapeshellarg("$v2Src/paylist/cross_receipt_guard.php")
            . ' ' . escapeshellarg("$tree/paylist/cross_receipt_guard.php"));
        sh('rm -f ' . escapeshellarg("$tree/paylist/C2_FENCE") . ' '
            . escapeshellarg("$tree/paylist/LEGACY_PAUSE"));
    } else {
        sh('mkdir -p ' . escapeshellarg("$tree/bayarQR"));
        sh('cp -a ' . escapeshellarg("$v2Src/bayarQR/.") . ' ' . escapeshellarg("$tree/bayarQR/"));
        // stub iso fungsi luar tree (deV2 asli di luar bayarQR)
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
// tabel pendukung v2 yang tidak ada di skema deV2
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
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A88P','synthetic',NULL,'','',NULL,'A88P-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A88P','synthetic',NULL,'','','','A88P-SEED-$id','logged','{}')");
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
    $f = $inst[$name]['tree'] . '/a88p-sess.php';
    file_put_contents($f, "<?php\nsession_save_path(" . var_export("$iso/$name-sess", true)
        . ");\nsession_id('a88psessIzzudin');\nsession_start();\n"
        . "\$_SESSION['username']='Izzudin';\n\$_SESSION['csrf_token']='a88p-csrf';\n"
        . "session_write_close();\necho 'ok';\n");
    sh('php ' . escapeshellarg($f)); @unlink($f);
}
$serverId = (int)$admin->query('SELECT @@server_id AS sid')->fetch_assoc()['sid'];
$hostname = (string)$admin->query('SELECT @@hostname AS hn')->fetch_assoc()['hn'];
$journalIdentity = null; $lockIdentity = null;
function writeCfg($destV2 = true, $enabled = true) {
    global $iso, $dbHost, $serverId, $hostname, $journalIdentity, $lockIdentity;
    $roPass = getenv('A88P_RO_PASS'); $wrWg = getenv('A88P_WR_WG_PASS'); $wrV2 = getenv('A88P_WR_V2_PASS');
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
        'authority_id' => 'audit88-parity-iso',
        'release_enabled' => $enabled, 'shared_filesystem' => true,
        'allow_fault_injection' => false,
        'trusted_owner_uid' => 0, 'trusted_group_gid' => 1001,
        'executor_billing' => 'warganet',
        'destination_release_enabled' => ['warganet' => true, 'v2new' => $destV2],
        'lock_path' => "$iso/release.lock",
        'audit_log_path' => "$iso/cross-audit.jsonl",
        'journal_identity' => $journalIdentity
            ?? ['device' => 0, 'inode' => 1, 'genesis_sha256' => str_repeat('0', 64)],
        'lock_identity' => $lockIdentity ?? ['device' => 0, 'inode' => 1],
        'lock_timeout_seconds' => 10,
        'actors' => ['operator' => 'Izzudin', 'backup' => 'Ridwan'],
        'cli_actor_uids' => ['Izzudin' => [0], 'Ridwan' => [1001]],
        'active_role' => 'operator',
        'billings' => [
            'warganet' => $mk('a88p_wg_iso', 'warganet', 'paylist', 'v2new',
                'a88p_ro_wg', 'a88p_wg_writer', $wrWg),
            'v2new' => $mk('a88p_v2_iso', 'netter-shopeepay', 'qris', 'warganet',
                'a88p_ro_v2', 'a88p_v2_writer', $wrV2),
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
function postV2($dedupe, $amount, $title, $text, $type = 'payment', $pkg = 'id.co.shopee.pay') {
    global $inst, $secret;
    return httpRaw($inst['v2new']['port'], '/bayarQR/notify.php',
        json_encode(['type' => $type, 'device' => 'A88P', 'pkg' => $pkg,
            'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
            'amount' => $amount, 'notif_time' => '2026-12-18 08:00:00']),
        ["Content-Type: application/json\r\n", "X-QRIS-Secret: $secret\r\n"]);
}
$pelSeq = 999998800;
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
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A88P Test',
        'layanan' => 'A88P-Profile', 'email' => "a88p-$pel@example.invalid",
        'no_hp' => '6280000000004', 'username' => "a88p-$pel", 'tagihan' => $base,
        'password' => 'A88P-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A88P-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A88P-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A88P Test',
        'layanan' => 'A88P-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fixtureWg($base, $kode) {
    global $wg, $pelSeq; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A88P Test',
        'layanan' => 'A88P-Profile', 'email' => "a88p-$pel@example.invalid",
        'no_hp' => '6280000000005', 'username' => "a88p-$pel", 'tagihan' => $base,
        'password' => 'A88P-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A88P-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A88P-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A88P Test',
        'layanan' => 'A88P-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00']);
    try { $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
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
function finWg($pel, $pid) {
    global $wg;
    $p = q1($wg, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($wg, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?',
        'pemasukan' => qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function zeroFin($f) { return $f['status'] === 'UNPAID' && $f['pemasukan'] === 0
    && $f['poin'] === 7 && $f['masa'] === 5; }
function logV2($dedupe) {
    global $v2;
    $st = $v2->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,apply_note FROM qris_notif_log WHERE dedupe_key=?");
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
function relArgs($logId, $pid, $pel, $bukti, $extra = '', $provider = 'shopeepay') {
    global $paidAt;
    return '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=Izzudin --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$pel)
        . ' --provider=' . $provider . ' ' . $extra;
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
$T = 'ShopeePay Merchant'; $X = 'Rp%s diterima di Netter.';

// 1 heartbeat + karantina kandidat + duplikat
$r = postV2('A88P-HB', null, '', '', 'heartbeat');
ck('1 heartbeat bayarQR HTTP logged', $r[0] === 200
    && ($r[1]['match']['status'] ?? '') === 'logged', json_encode($r[1]));
[$pel1, $pid1, $amt1] = fixtureV2(150000, 881);
$r = postV2('A88P-A', $amt1, $T, sprintf($X, $fmt($amt1)));
$rowA = logV2('A88P-A');
ck('2 payment 1 kandidat karantina ambiguous terikat nol auto-apply',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['quarantined'])
    && (int)($rowA['matched_id_proforma'] ?? 0) === $pid1
    && empty($rowA['applied_at']) && zeroFin(finV2($pel1, $pid1)),
    json_encode($r[1]));
$r = postV2('A88P-A', $amt1, $T, sprintf($X, $fmt($amt1)));
ck('3 duplikat event sama keputusan sama tepat 1 baris nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A88P-A'") === 1
    && zeroFin(finV2($pel1, $pid1)), json_encode($r[1]));
$r = postV2('A88P-DISB', $amt1, 'Pencairan dana', 'Pencairan dana Rp' . $fmt($amt1) . ' ke rekening.');
$rowD = logV2('A88P-DISB');
ck('4 pencairan dana nominal sama non-pembayaran nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && empty($rowD['applied_at']) && zeroFin(finV2($pel1, $pid1)),
    json_encode($r[1]));
$r = postV2('A88P-ZERO', 777001, $T, sprintf($X, $fmt(777001)));
$rowZ = logV2('A88P-ZERO');
ck('5 nol kandidat route-hold ambiguous durabel',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['route_hold'])
    && ($rowZ['match_status'] ?? '') === 'ambiguous', json_encode($r[1]));
$r = postV2('A88P-NOAMT', null, $T, 'Pembayaran diterima.');
$rowN = logV2('A88P-NOAMT');
ck('6 tanpa nominal route-hold ambiguous durabel',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($rowN['match_status'] ?? '') === 'ambiguous', json_encode($r[1]));

// 7 tanpa config disabled; 8 genesis + dest disabled
$rel = cli('execqr', relArgs((int)$rowA['id'], $pid1, $pel1, 'A88P-BUKTI-A-8801',
    '--destination-billing=v2new'));
ck('7 tanpa config release BLOCK_DISABLED nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_DISABLED'
    && zeroFin(finV2($pel1, $pid1)), json_encode($rel));
writeCfg(false, false);
$init = cli('warganet', '--init-journal --actor=Izzudin');
ck('8a provisi genesis journal+lock', !empty($init['ok'])
    && !empty($init['journal_identity']['genesis_sha256']), json_encode($init));
$journalIdentity = $init['journal_identity'] ?? null;
$lockIdentity = $init['lock_identity'] ?? null;
writeCfg(false);
$rel = cli('execqr', relArgs((int)$rowA['id'], $pid1, $pel1, 'A88P-BUKTI-A-8801',
    '--destination-billing=v2new'));
ck('8b tujuan v2new disabled BLOCK_DESTINATION_DISABLED karantina aman',
    empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DESTINATION_DISABLED'
    && zeroFin(finV2($pel1, $pid1)), json_encode($rel));
writeCfg(true);
$rel = cli('v2new', relArgs((int)$rowA['id'], $pid1, $pel1, 'A88P-BUKTI-A-8801'));
ck('9 CLI host v2new non-eksekutor BLOCK_NON_EXECUTOR nol kredit',
    empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_NON_EXECUTOR'
    && zeroFin(finV2($pel1, $pid1)), json_encode($rel));

// 10 release eksekutor tree bayarQR tepat sekali + retry
$rel = cli('execqr', relArgs((int)$rowA['id'], $pid1, $pel1, 'A88P-BUKTI-A-8801',
    '--destination-billing=v2new'));
$f1 = finV2($pel1, $pid1);
ck('10 release tujuan v2new dari eksekutor PAID tepat sekali',
    !empty($rel['applied']) && $f1['status'] === 'PAID'
    && $f1['pemasukan'] === 1 && $f1['poin'] === 9 && $f1['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($f1));
$rel = cli('execqr', relArgs((int)$rowA['id'], $pid1, $pel1, 'A88P-BUKTI-A-8801',
    '--destination-billing=v2new'));
$f1b = finV2($pel1, $pid1);
ck('11 retry tuple sama idempoten nol kredit kedua',
    $f1b === $f1 && $f1b['pemasukan'] === 1, json_encode($rel));
$rel = cli('execqr', relArgs((int)$rowA['id'], $pid1, $pel1, 'A88P-BUKTI-LAIN-8802',
    '--destination-billing=v2new'));
ck('12 evidence berbeda log sama ditolak nol kredit kedua',
    empty($rel['applied']) && finV2($pel1, $pid1) === $f1, json_encode($rel));
$r = postV2('A88P-A', $amt1, $T, sprintf($X, $fmt($amt1)));
ck('13 duplikat sesudah applied idempoten matched nol kredit kedua',
    ($r[1]['match']['status'] ?? '') === 'matched'
    && finV2($pel1, $pid1) === $f1, json_encode($r[1]));

// 14 web manual-release host v2 non-eksekutor
[$pel2, $pid2, $amt2] = fixtureV2(160000, 882);
postV2('A88P-B2', $amt2, $T, sprintf($X, $fmt($amt2)));
$rowB = logV2('A88P-B2');
$body = http_build_query(['log_id' => $rowB['id'], 'action' => 'manual-release',
    'proforma_id' => $pid2, 'bukti' => 'A88P-BUKTI-B-8803',
    'provider' => 'shopeepay', 'paid_at' => $paidAt, 'csrf_token' => 'a88p-csrf']);
$r = httpRaw($inst['v2new']['port'], '/bayarQR/qris_rematch.php', $body,
    ["Content-Type: application/x-www-form-urlencoded\r\n",
     "Cookie: PHPSESSID=a88psessIzzudin\r\n"]);
ck('14 web manual-release host v2new BLOCK_NON_EXECUTOR nol kredit',
    empty($r[1]['applied'] ?? null)
    && (($r[1]['authority_decision'] ?? '') === 'BLOCK_NON_EXECUTOR'
        || strpos((string)($r[1]['note'] ?? ''), 'bukan eksekutor') !== false)
    && zeroFin(finV2($pel2, $pid2)), json_encode($r[1]) . ' http=' . $r[0]);

// 15 handoff origin v2 -> settlement warganet + closure
[$pelW, $pidW, $amtW] = fixtureWg(170000, 883);
postV2('A88P-B', $amtW, $T, sprintf($X, $fmt($amtW)));
$rowB = logV2('A88P-B');
$rel = cli('warganet', '--handoff-hold-dedupe=A88P-B --origin-billing=v2new'
    . ' --destination-billing=warganet --payment=' . $pidW
    . ' --actor=Izzudin --evidence=' . escapeshellarg('A88P-BUKTI-B-8803')
    . ' --paid-at=' . escapeshellarg($paidAt)
    . ' --target=' . escapeshellarg((string)$pelW) . ' --provider=gopay');
$fW = finWg($pelW, $pidW);
ck('15a handoff origin v2new settlement warganet tepat sekali',
    !empty($rel['applied']) && $fW['status'] === 'PAID' && $fW['pemasukan'] === 1,
    json_encode($rel) . ' fin=' . json_encode($fW));
$rel = cli('warganet', '--handoff-hold-dedupe=A88P-B --origin-billing=v2new'
    . ' --destination-billing=warganet --payment=' . $pidW
    . ' --actor=Izzudin --evidence=' . escapeshellarg('A88P-BUKTI-B-8803')
    . ' --paid-at=' . escapeshellarg($paidAt)
    . ' --target=' . escapeshellarg((string)$pelW) . ' --provider=gopay');
ck('15b duplikat handoff idempoten nol kredit kedua',
    finWg($pelW, $pidW) === $fW, json_encode($rel));
$rel = cli('warganet', '--close-hold --log=' . (int)$rowB['id']
    . ' --origin-billing=v2new --actor=Izzudin'
    . ' --evidence=' . escapeshellarg('A88P-BUKTI-B-8803')
    . ' --paid-at=' . escapeshellarg($paidAt) . ' --provider=gopay');
$rowB2 = logV2('A88P-B');
ck('15c closure origin v2new tanpa replay nol kredit origin',
    !empty($rel['ok']) && empty($rowB2['applied_at'])
    , json_encode($rel));
$r = postV2('A88P-B', $amtW, $T, sprintf($X, $fmt($amtW)));
ck('15d duplikat origin sesudah closure ambiguous nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && finWg($pelW, $pidW) === $fW,
    json_encode($r[1]));

// 16 handoff origin warganet -> settlement v2new
[$pel3, $pid3, $amt3] = fixtureV2(180000, 884);
$wg->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,apply_note,payload_json) VALUES ('A88P','com.gojek.gopaymerchant',$amt3,'GoPay Merchant','x','2026-12-18 08:00:00','A88P-WG-HOLD','ambiguous',NULL,NULL,'audit83 route-hold lintas billing: 0 kandidat eligible di billing ini; SLA review <=24 jam','{}')");
$rel = cli('execqr', '--handoff-hold-dedupe=A88P-WG-HOLD --origin-billing=warganet'
    . ' --destination-billing=v2new --proforma=' . $pid3
    . ' --actor=Izzudin --evidence=' . escapeshellarg('A88P-BUKTI-C-8804')
    . ' --paid-at=' . escapeshellarg($paidAt)
    . ' --target=' . escapeshellarg((string)$pel3) . ' --provider=shopeepay');
$f3 = finV2($pel3, $pid3);
ck('16 handoff origin warganet settlement v2new tepat sekali',
    !empty($rel['applied']) && $f3['status'] === 'PAID' && $f3['pemasukan'] === 1,
    json_encode($rel) . ' fin=' . json_encode($f3));

// 17 karantina list + route inventory + cross-receipt
[$lrc, $lout] = sh('cd ' . escapeshellarg($inst['v2new']['tree'])
    . ' && php bayarQR/containment_release.php --list --limit=50');
ck('17a karantina list bayarQR antrean SLA tampil',
    $lrc === 0 && strpos($lout, 'quarantine_total=') !== false
    && strpos($lout, 'sla_review_max=24h') !== false, substr($lout, -200));
[$rc, $out] = sh('cd ' . escapeshellarg($inst['v2new']['tree'])
    . ' && php bayarQR/route_inventory.php');
$inv = json_decode(trim($out), true);
ck('17b route inventory bayarQR berkas otoritas hadir rute aktual belum terbukti',
    is_array($inv) && !empty($inv['endpoint_fail_closed_candidate'])
    && empty($inv['actual_route_proven'])
    && ($inv['release_authority_config']['dialect']['v2new'] ?? '') === 'qris',
    substr($out, 0, 600));
[$pel4, $pid4, $amt4] = fixtureV2(190000, 885);
postV2('A88P-D', $amt4, $T, sprintf($X, $fmt($amt4)));
$rowDd = logV2('A88P-D');
$rel = cli('execqr', relArgs((int)$rowDd['id'], $pid4, $pel4, 'A88P-BUKTI-A-8801',
    '--destination-billing=v2new'));
ck('17c evidence terikat billing/log lain ditolak nol kredit',
    empty($rel['applied']) && zeroFin(finV2($pel4, $pid4)), json_encode($rel));

// 18 legacy pause: event payment durabel ambiguous nol kredit
file_put_contents($inst['v2new']['tree'] . '/bayarQR/LEGACY_PAUSE', "audit88\n");
[$pel5, $pid5, $amt5] = fixtureV2(200000, 886);
$r = postV2('A88P-PAUSE', $amt5, $T, sprintf($X, $fmt($amt5)));
$rowP = logV2('A88P-PAUSE');
ck('18 legacy pause event durabel ambiguous nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['legacy_pause'])
    && ($rowP['match_status'] ?? '') === 'ambiguous'
    && zeroFin(finV2($pel5, $pid5)), json_encode($r[1]));
@unlink($inst['v2new']['tree'] . '/bayarQR/LEGACY_PAUSE');

// 19 seed lestari
ck('19 baris 918/919/920 lestari kedua DB',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3);
foreach ($procs as $p) { proc_terminate($p); proc_close($p); }
echo "AUDIT88-PARITY PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
