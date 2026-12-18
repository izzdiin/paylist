<?php
// Audit89-A harness gabungan lintas-host STAGING terisolasi.
// Jalan di container eksekutor laptopgrt2 (FS terpisah), 2 host DB
// MariaDB TLS terpisah (wg 172.23.0.98, v2 172.23.0.99), host
// non-eksekutor 172.23.0.101 tanpa provisi otoritas. Fixture
// sintetis saja; produksi/deV2 live tidak disentuh. Secret fixture
// dari env runner, tidak dicetak.
// Fase: setup | main | outage-prep | outage | outage-recover | final
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$phase = $argv[1] ?? '';
$WG_HOST = '172.23.0.98'; $V2_HOST = '172.23.0.99';
$NONEXEC = '172.23.0.101';
$EXEC_PORT = 18493; $NONEXEC_PORT = 18494;
$ROOT = '/srv/a89';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$STATE_PATH = "$ROOT/harness/state.json";
$secret = (string)(getenv('A89_NOTIFY_SECRET') ?: '');
if ($secret === '' || $phase === '') { echo "ABORT env/fase\n"; exit(2); }
echo "AUDIT89-A fase=$phase waktu=" . date('c') . "\n";
$pass = 0; $fail = 0;
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }
function stateLoad() { global $STATE_PATH;
    $s = @file_get_contents($STATE_PATH);
    $d = $s ? json_decode($s, true) : null;
    return is_array($d) ? $d : []; }
function stateSave($d) { global $STATE_PATH;
    file_put_contents($STATE_PATH, json_encode($d, JSON_PRETTY_PRINT)); }
$state = stateLoad();

function adminConn($host, $user, $passEnv, $db) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    return new mysqli($host, $user, (string)getenv($passEnv), $db, 3306);
}
$wg = null; $v2 = null;
function wgDb() { global $wg, $WG_HOST;
    if (!$wg) $wg = adminConn($WG_HOST, 'a89_admin_wg', 'A89_ADMIN_WG_PW', 'a89_wg_iso');
    return $wg; }
function v2Db() { global $v2, $V2_HOST;
    if (!$v2) $v2 = adminConn($V2_HOST, 'a89_admin_v2', 'A89_ADMIN_V2_PW', 'a89_v2_iso');
    return $v2; }

// --- probe otoritas (uid operator, bootstrap REPORT_OFF) ---
function writeProbe() { global $ROOT;
    $code = <<<'PHP'
<?php
// Probe audit89: bootstrap aplikasi REPORT_OFF, jalur otoritas
// wajib menegakkan exception lokal + memulihkan mode pemanggil.
mysqli_report(MYSQLI_REPORT_OFF);
require_once '/srv/a89/html/db_config.php';
require_once '/srv/a89/html/paylist/release_authority.php';
$modeBefore = (int)(new mysqli_driver())->report_mode;
$out = ['mode_before' => $modeBefore, 'uid' => function_exists('posix_geteuid') ? posix_geteuid() : -1];
[$cfg, $err] = paylist_release_authority_config();
$out['config_ok'] = $cfg !== null;
$out['config_err'] = $err;
if ($cfg !== null) {
    $out['executor'] = $cfg['executor_billing'];
    $out['dialect'] = ['warganet' => $cfg['billings']['warganet']['dialect'] ?? null,
        'v2new' => $cfg['billings']['v2new']['dialect'] ?? null];
    $out['account'] = ['warganet' => $cfg['billings']['warganet']['account'] ?? null,
        'v2new' => $cfg['billings']['v2new']['account'] ?? null];
    [$records, $jerr] = paylist_release_authority_audit_read($cfg);
    $out['journal_ok'] = $jerr === null;
    $out['journal_records'] = $records ? count($records) : 0;
    $mode = $argv[1] ?? 'config';
    if ($mode === 'conn') {
        [$bconn, $schema, $cerr] = paylist_release_authority_billing_conn(
            $cfg, $argv[2], $argv[3]);
        $out['conn_ok'] = $bconn !== null;
        $out['conn_err'] = $cerr;
        if ($bconn) {
            $r = $bconn->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
            $row = $r ? $r->fetch_assoc() : null;
            $out['cipher'] = $row['Value'] ?? '';
            $r = $bconn->query('SELECT CURRENT_USER() AS cu, @@hostname AS hn, @@server_id AS sid');
            $row = $r ? $r->fetch_assoc() : null;
            $out['current_user'] = $row['cu'] ?? '';
            $out['hostname'] = $row['hn'] ?? '';
            $out['server_id'] = (int)($row['sid'] ?? 0);
            if ($argv[3] === 'ro') {
                try { $w = $bconn->query("INSERT INTO paylist_config (secret_hash) VALUES ('x')");
                    $out['ro_write_blocked'] = $w === false;
                } catch (Throwable $e) { $out['ro_write_blocked'] = true; }
            } else {
                try { $w = $bconn->query('CREATE TABLE a89_writer_ddl_probe (id INT)');
                    $out['writer_ddl_blocked'] = $w === false;
                } catch (Throwable $e) { $out['writer_ddl_blocked'] = true; }
            }
            $bconn->close();
        }
    }
    if ($mode === 'plain') {
        // koneksi plain kredensial writer/RO wajib ditolak REQUIRE SSL;
        // kredensial billing ini ke host DB billing lain juga ditolak
        $blk = $cfg['billings'][$argv[2]][$argv[3]];
        $otherHost = $argv[2] === 'warganet' ? '172.23.0.99' : '172.23.0.98';
        foreach (['plain' => $blk['host'], 'cross' => $otherHost] as $k => $h) {
            $c = mysqli_init();
            $c->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
            $ok = @$c->real_connect($h, $blk['user'], $blk['password'],
                $cfg['billings'][$argv[2]]['schema'], 3306);
            $out[$k . '_connected'] = (bool)$ok && !$c->connect_error;
            if ($c) $c->close();
        }
    }
}
$out['mode_after'] = (int)(new mysqli_driver())->report_mode;
// mode pemanggil pulih: query buruk = false, bukan exception
try {
    $bad = $conn->query('SELECT * FROM tabel_tidak_ada_a89_probe');
    $out['bad_query_false'] = $bad === false;
} catch (Throwable $e) { $out['bad_query_false'] = false; }
echo json_encode($out) . "\n";
PHP;
    file_put_contents("$ROOT/harness/probe.php", $code);
    chmod("$ROOT/harness/probe.php", 0644);
}
function probe($args = 'config', $uid = 1000) { global $ROOT;
    [$rc, $out] = sh('setpriv --reuid=' . $uid . ' --regid=1005 --clear-groups php '
        . escapeshellarg("$ROOT/harness/probe.php") . ' ' . $args);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc, '_raw' => $out]
        : ['config_ok' => false, '_rc' => $rc, '_raw' => $out];
}
function cli($tree, $args, $envPrefix = '', $uid = 1000) { global $ROOT;
    [$rc, $out] = sh('cd ' . escapeshellarg("$ROOT/html")
        . ' && ' . $envPrefix
        . 'setpriv --reuid=' . $uid . ' --regid=1005 --clear-groups php '
        . $tree . '/containment_release.php ' . $args);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc, '_raw' => $out]
        : ['ok' => false, 'applied' => false, 'note' => $out, '_rc' => $rc, '_raw' => $out];
}
function httpRaw($host, $port, $path, $body, $headers) {
    $req = "POST $path HTTP/1.1\r\nHost: $host\r\n" . implode('', $headers)
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    $s = @fsockopen($host, $port, $e, $es, 5);
    if (!$s) return [0, null, 'connect gagal'];
    fwrite($s, $req); stream_set_timeout($s, 25);
    $raw = '';
    while (!feof($s)) { $c = fread($s, 8192); if ($c === false || $c === '') break; $raw .= $c; }
    fclose($s);
    $code = 0; if (preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m)) $code = (int)$m[1];
    $pos = strpos($raw, "\r\n\r\n");
    $bodyOut = $pos === false ? '' : substr($raw, $pos + 4);
    // chunked transfer sederhana
    if (preg_match('/^[0-9a-fA-F]+\r\n/', $bodyOut)) {
        $dec = ''; $rest = $bodyOut;
        while (preg_match('/^([0-9a-fA-F]+)\r\n/', $rest, $m)) {
            $len = hexdec($m[1]); if ($len === 0) break;
            $dec .= substr($rest, strlen($m[0]), $len);
            $rest = substr($rest, strlen($m[0]) + $len + 2);
        }
        if ($dec !== '') $bodyOut = $dec;
    }
    return [$code, json_decode($bodyOut, true), substr($bodyOut, 0, 1000)];
}
function postNotify($billing, $dedupe, $amount, $title, $text, $type = 'payment') {
    global $secret, $EXEC_PORT, $NONEXEC, $NONEXEC_PORT;
    $pkg = $billing === 'v2new' ? 'id.co.shopee.pay' : 'com.gojek.gopaymerchant';
    $body = json_encode(['type' => $type, 'device' => 'A89', 'pkg' => $pkg,
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
        'amount' => $amount, 'notif_time' => '2026-12-18 08:00:00']);
    $headers = ["Content-Type: application/json\r\n", "X-QRIS-Secret: $secret\r\n"];
    if ($billing === 'v2new') {
        return httpRaw($NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php', $body, $headers);
    }
    return httpRaw('127.0.0.1', $EXEC_PORT, '/paylist/notify.php', $body, $headers);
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
    global $pelSeq; $v2 = v2Db(); $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A89 Test',
        'layanan' => 'A89-Profile', 'email' => "a89-$pel@example.invalid",
        'no_hp' => '6280000000004', 'username' => "a89-$pel", 'tagihan' => $base,
        'password' => 'A89-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A89-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A89-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A89 Test',
        'layanan' => 'A89-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fixtureWg($base, $kode) {
    global $pelSeq; $wg = wgDb(); $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A89 Test',
        'layanan' => 'A89-Profile', 'email' => "a89-$pel@example.invalid",
        'no_hp' => '6280000000005', 'username' => "a89-$pel", 'tagihan' => $base,
        'password' => 'A89-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A89-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A89-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A89 Test',
        'layanan' => 'A89-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00']);
    try { $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function finV2($pel, $pid) {
    $v2 = v2Db();
    $p = q1($v2, "SELECT status FROM proforma WHERE id=$pid");
    $c = q1($v2, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    $led = q1($v2, "SELECT COUNT(*) n, COALESCE(SUM(tagihan),0) s FROM pemasukan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?', 'pemasukan' => (int)$led['n'],
        'ledger_sum' => (int)$led['s'],
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function finWg($pel, $pid) {
    $wg = wgDb();
    $p = q1($wg, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($wg, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    $led = q1($wg, "SELECT COUNT(*) n, COALESCE(SUM(tagihan),0) s FROM pemasukan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?', 'pemasukan' => (int)$led['n'],
        'ledger_sum' => (int)$led['s'],
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function zeroFin($f) { return $f['status'] === 'UNPAID' && $f['pemasukan'] === 0
    && $f['poin'] === 7 && $f['masa'] === 5; }
function paidFin($f, $base) { return $f['status'] === 'PAID' && $f['pemasukan'] === 1
    && $f['ledger_sum'] === $base && $f['poin'] === 9 && $f['masa'] === 35; }
// wg: poin dari poin_status UNPAID=10 (seed setup), 7 -> 17.
function paidFinWg($f, $base) { return $f['status'] === 'PAID' && $f['pemasukan'] === 1
    && $f['ledger_sum'] === $base && $f['poin'] === 17 && $f['masa'] === 35; }
function logRow($billing, $dedupe) {
    $db = $billing === 'v2new' ? v2Db() : wgDb();
    $table = $billing === 'v2new' ? 'qris_notif_log' : 'paylist_log';
    $matched = $billing === 'v2new' ? 'matched_id_proforma' : 'matched_id_payment';
    $st = $db->prepare("SELECT id,amount,match_status,matched_id_pelanggan,$matched AS matched_id,applied_at,apply_note FROM $table WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
$paidAt = date('Y-m-d H:00:00', time() - 3600);
function relArgs($logId, $pid, $pel, $bukti, $extra = '', $provider = 'shopeepay') {
    global $paidAt;
    return '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=Izzudin --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$pel)
        . ' --provider=' . $provider . ' ' . $extra;
}
function cfgRead() { global $CFG_PATH;
    return json_decode((string)file_get_contents($CFG_PATH), true); }
function cfgWrite($cfg) { global $CFG_PATH;
    file_put_contents($CFG_PATH, json_encode($cfg, JSON_PRETTY_PRINT) . "\n");
    chown($CFG_PATH, 1000); chgrp($CFG_PATH, 1005); chmod($CFG_PATH, 0640); }
$fmt = fn($a) => number_format($a, 0, ',', '.');

if ($phase === 'setup') {
    writeProbe();
    $wg = wgDb(); $v2 = v2Db();
    foreach ([
        "CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64))",
        "CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64))",
        "CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64))",
        "CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT)",
        "CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT)",
    ] as $ddl) $v2->query($ddl);
    foreach ([$wg, $v2] as $db) {
        try { $db->query("DELETE FROM paylist_config"); } catch (Throwable $e) {}
        $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('" . hash('sha256', $secret) . "')");
    }
    foreach ([918, 919, 920] as $id) {
        $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A89','synthetic',NULL,'','',NULL,'A89-SEED-$id','logged','{}')");
        $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A89','synthetic',NULL,'','','','A89-SEED-$id','logged','{}')");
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
    $wg->query("INSERT INTO poin_status (status_pembayaran, poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1) ON DUPLICATE KEY UPDATE poin=VALUES(poin)");
    ck('setup seed 918/919/920 kedua DB iso',
        qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
        && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3);
    $idW = q1($wg, "SELECT @@server_id sid, @@hostname hn");
    $idV = q1($v2, "SELECT @@server_id sid, @@hostname hn");
    ck('setup 2 host DB terpisah server_id/hostname beda',
        (int)$idW['sid'] === 8901 && (int)$idV['sid'] === 8902
        && $idW['hn'] === 'a89-db-wg' && $idV['hn'] === 'a89-db-v2',
        json_encode([$idW, $idV]));
    stateSave(['pel_seq' => $pelSeq]);
    echo "AUDIT89-A fase=setup PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === 'main') {
    writeProbe();
    $T_V2 = 'ShopeePay Merchant'; $X_V2 = 'Rp%s diterima di Netter.';
    $T_WG = 'GoPay Merchant'; $X_WG = 'Rp%s di Intermedia Network Solution.';

    // 1 config v3 + REPORT_OFF bootstrap lokal exception
    $p = probe('config');
    ck('1a config v3 valid operator uid1000 dialect/account per billing',
        !empty($p['config_ok']) && !empty($p['journal_ok'])
        && ($p['executor'] ?? '') === 'warganet'
        && ($p['dialect'] ?? null) === ['warganet' => 'paylist', 'v2new' => 'qris']
        && ($p['account'] ?? null) === ['warganet' => 'warganet', 'v2new' => 'netter-shopeepay'],
        json_encode($p));
    ck('1b bootstrap REPORT_OFF: mode pemanggil pulih persis, query buruk false bukan exception',
        ($p['mode_before'] ?? -1) === MYSQLI_REPORT_OFF
        && ($p['mode_after'] ?? -1) === MYSQLI_REPORT_OFF
        && !empty($p['bad_query_false']), json_encode($p));
    $p2 = probe('config', 1001);
    ck('1c config+journal terbaca backup uid1001 via grup authority',
        !empty($p2['config_ok']) && !empty($p2['journal_ok']), json_encode($p2));

    // 2 koneksi RO/writer TLS scoped kedua host DB
    foreach ([['warganet', 'ro', 'a89_ro_wg', 'a89-db-wg', 8901],
              ['warganet', 'writer', 'a89_writer_wg', 'a89-db-wg', 8901],
              ['v2new', 'ro', 'a89_ro_v2', 'a89-db-v2', 8902],
              ['v2new', 'writer', 'a89_writer_v2', 'a89-db-v2', 8902]] as $spec) {
        $c = probe("conn {$spec[0]} {$spec[1]}");
        $scoped = $spec[1] === 'ro' ? !empty($c['ro_write_blocked'])
            : !empty($c['writer_ddl_blocked']);
        ck("2 koneksi {$spec[0]}/{$spec[1]} TLS+pin+grant scoped (REPORT_OFF bootstrap)",
            !empty($c['conn_ok']) && ($c['cipher'] ?? '') !== ''
            && strpos((string)($c['current_user'] ?? ''), $spec[2] . '@') === 0
            && ($c['hostname'] ?? '') === $spec[3]
            && ($c['server_id'] ?? 0) === $spec[4] && $scoped
            && ($c['mode_after'] ?? -1) === MYSQLI_REPORT_OFF,
            json_encode($c));
    }
    foreach ([['warganet', 'writer'], ['v2new', 'ro']] as $spec) {
        $c = probe("plain {$spec[0]} {$spec[1]}");
        ck("3 plain tanpa TLS + kredensial lintas host DB {$spec[0]}/{$spec[1]} ditolak",
            empty($c['plain_connected']) && empty($c['cross_connected']),
            json_encode($c));
    }

    // 4 notify non-eksekutor karantina + duplikat + pencairan
    $r = postNotify('v2new', 'A89-HB', null, '', '', 'heartbeat');
    ck('4a heartbeat bayarQR non-eksekutor logged (notify tetap jalan CLI-only)',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged', json_encode($r[1]));
    [$pel1, $pid1, $amt1] = fixtureV2(150000, 891);
    $r = postNotify('v2new', 'A89-A', $amt1, $T_V2, sprintf($X_V2, $fmt($amt1)));
    $rowA = logRow('v2new', 'A89-A');
    ck('4b payment 1 kandidat karantina terikat nol auto-apply ekonomi nol',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && (int)($rowA['matched_id'] ?? 0) === $pid1
        && empty($rowA['applied_at']) && zeroFin(finV2($pel1, $pid1)),
        json_encode($r[1]));
    $r = postNotify('v2new', 'A89-A', $amt1, $T_V2, sprintf($X_V2, $fmt($amt1)));
    ck('4c duplikat pending tepat 1 baris nol kredit',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && qn(v2Db(), "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A89-A'") === 1
        && zeroFin(finV2($pel1, $pid1)), json_encode($r[1]));
    $r = postNotify('v2new', 'A89-DISB', $amt1, 'Pencairan dana',
        'Pencairan dana Rp' . $fmt($amt1) . ' ke rekening.');
    ck('4d pencairan dana nominal sama nol kredit',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && zeroFin(finV2($pel1, $pid1)), json_encode($r[1]));

    // 5 destination disabled lalu enabled
    $cfg = cfgRead(); $cfg['destination_release_enabled']['v2new'] = false; cfgWrite($cfg);
    $rel = cli('bayarQR', relArgs((int)$rowA['id'], $pid1, $pel1, 'A89-BUKTI-A-8901',
        '--destination-billing=v2new'));
    ck('5a destination v2new disabled BLOCK_DESTINATION_DISABLED karantina aman',
        empty($rel['applied'])
        && ($rel['authority_decision'] ?? '') === 'BLOCK_DESTINATION_DISABLED'
        && zeroFin(finV2($pel1, $pid1)), json_encode($rel));
    $cfg = cfgRead(); $cfg['destination_release_enabled']['v2new'] = true; cfgWrite($cfg);
    $p = probe('config');
    ck('5b destination v2new enabled iso config valid lagi', !empty($p['config_ok']));

    // 6 release direct tujuan v2 dari eksekutor tepat sekali
    $rel = cli('bayarQR', relArgs((int)$rowA['id'], $pid1, $pel1, 'A89-BUKTI-A-8901',
        '--destination-billing=v2new'));
    $f1 = finV2($pel1, $pid1);
    ck('6a settlement ekonomi penuh tujuan v2 PAID ledger/poin/masa tepat sekali',
        !empty($rel['applied']) && paidFin($f1, 150000),
        json_encode($rel) . ' fin=' . json_encode($f1));
    $rel = cli('bayarQR', relArgs((int)$rowA['id'], $pid1, $pel1, 'A89-BUKTI-A-8901',
        '--destination-billing=v2new'));
    ck('6b retry tuple sama idempoten ok nol kredit kedua',
        !empty($rel['ok']) && finV2($pel1, $pid1) === $f1, json_encode($rel));
    $rel = cli('bayarQR', relArgs((int)$rowA['id'], $pid1, $pel1, 'A89-BUKTI-LAIN-8902',
        '--destination-billing=v2new'));
    ck('6c conflict evidence berbeda log sama ditolak nol kredit kedua',
        empty($rel['applied']) && finV2($pel1, $pid1) === $f1, json_encode($rel));
    $r = postNotify('v2new', 'A89-A', $amt1, $T_V2, sprintf($X_V2, $fmt($amt1)));
    ck('6d duplikat sesudah applied matched idempoten',
        ($r[1]['match']['status'] ?? '') === 'matched'
        && finV2($pel1, $pid1) === $f1, json_encode($r[1]));

    // 7 web release CLI-only kedua host + direct apply guard
    [$pel2, $pid2, $amt2] = fixtureV2(160000, 892);
    postNotify('v2new', 'A89-B2', $amt2, $T_V2, sprintf($X_V2, $fmt($amt2)));
    $rowB2 = logRow('v2new', 'A89-B2');
    $body = http_build_query(['log_id' => $rowB2['id'], 'action' => 'manual-release',
        'proforma_id' => $pid2, 'bukti' => 'A89-BUKTI-B2-8903',
        'provider' => 'shopeepay', 'paid_at' => $paidAt, 'csrf_token' => 'a89-csrf']);
    $headers = ["Content-Type: application/x-www-form-urlencoded\r\n",
        "Cookie: PHPSESSID=a89sessIzzudin\r\n"];
    $r = httpRaw('127.0.0.1', $EXEC_PORT, '/bayarQR/qris_rematch.php', $body, $headers);
    ck('7a web manual-release host eksekutor BLOCK_CLI_ONLY nol kredit',
        ($r[1]['authority_decision'] ?? '') === 'BLOCK_CLI_ONLY'
        && zeroFin(finV2($pel2, $pid2)), json_encode($r[1]) . ' http=' . $r[0]);
    $r = httpRaw($NONEXEC, $NONEXEC_PORT, '/bayarQR/qris_rematch.php', $body, $headers);
    ck('7b web manual-release host non-eksekutor BLOCK_CLI_ONLY nol kredit',
        ($r[1]['authority_decision'] ?? '') === 'BLOCK_CLI_ONLY'
        && zeroFin(finV2($pel2, $pid2)), json_encode($r[1]) . ' http=' . $r[0]);
    $applyProbe = "$ROOT/harness/apply-probe.php";
    file_put_contents($applyProbe, "<?php\nmysqli_report(MYSQLI_REPORT_OFF);\n"
        . "require_once '/srv/a89/html/db_config.php';\n"
        . "require_once '/srv/a89/html/bayarQR/qris_apply.php';\n"
        . "\$c = new mysqli('172.23.0.99', getenv('A89_PRIM_V2_USER'), getenv('A89_PRIM_V2_PW'), 'a89_v2_iso');\n"
        . "\$res = qris_apply_payment(\$c, (int)\$argv[1]);\n"
        . "echo json_encode(\$res) . \"\\n\";\n");
    [$rcA, $outA] = sh('php ' . escapeshellarg($applyProbe) . ' ' . (int)$rowB2['id']);
    $jA = json_decode(trim($outA), true);
    ck('7c direct apply baris karantina ditolak nol kredit (legacy guard)',
        is_array($jA) && empty($jA['applied']) && zeroFin(finV2($pel2, $pid2)),
        $outA);

    // 8 handoff origin v2 -> settlement wg + pending duplicate + closure
    [$pelW, $pidW, $amtW] = fixtureWg(170000, 893);
    $r = postNotify('v2new', 'A89-H1', $amtW, $T_V2, sprintf($X_V2, $fmt($amtW)));
    $rowH1 = logRow('v2new', 'A89-H1');
    ck('8a origin v2 route-hold durabel nol kredit wg',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && zeroFin(finWg($pelW, $pidW)), json_encode($r[1]));
    $r = postNotify('v2new', 'A89-H1', $amtW, $T_V2, sprintf($X_V2, $fmt($amtW)));
    ck('8b duplikat pending origin sebelum settlement 1 baris nol kredit',
        qn(v2Db(), "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A89-H1'") === 1
        && zeroFin(finWg($pelW, $pidW)), json_encode($r[1]));
    $handoffArgs = '--handoff-hold-dedupe=A89-H1 --origin-billing=v2new'
        . ' --destination-billing=warganet --payment=' . $pidW
        . ' --actor=Izzudin --evidence=' . escapeshellarg('A89-BUKTI-H1-8904')
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$pelW) . ' --provider=gopay';
    $rel = cli('paylist', $handoffArgs);
    $fW = finWg($pelW, $pidW);
    ck('8c handoff v2->wg settlement ekonomi penuh tepat sekali',
        !empty($rel['applied']) && paidFinWg($fW, 170000),
        json_encode($rel) . ' fin=' . json_encode($fW));
    $rel = cli('paylist', $handoffArgs);
    ck('8d retry handoff tuple sama idempoten', finWg($pelW, $pidW) === $fW,
        json_encode($rel));
    $r = postNotify('v2new', 'A89-H1', $amtW, $T_V2, sprintf($X_V2, $fmt($amtW)));
    ck('8e duplikat pending origin sesudah settlement sebelum closure nol kredit',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && finWg($pelW, $pidW) === $fW, json_encode($r[1]));
    $closeArgs = '--close-hold --log=' . (int)$rowH1['id']
        . ' --origin-billing=v2new --actor=Izzudin'
        . ' --evidence=' . escapeshellarg('A89-BUKTI-H1-8904')
        . ' --paid-at=' . escapeshellarg($paidAt) . ' --provider=gopay';
    $rel = cli('paylist', $closeArgs);
    $rowH1b = logRow('v2new', 'A89-H1');
    ck('8f closure origin v2 tanpa replay applied_at origin tetap null',
        !empty($rel['ok']) && empty($rowH1b['applied_at'])
        && finWg($pelW, $pidW) === $fW, json_encode($rel));
    $rel = cli('paylist', $closeArgs);
    ck('8g retry closure idempoten nol efek kedua',
        !empty($rel['ok']) && finWg($pelW, $pidW) === $fW, json_encode($rel));
    $r = postNotify('v2new', 'A89-H1', $amtW, $T_V2, sprintf($X_V2, $fmt($amtW)));
    ck('8h duplikat origin sesudah closure ambiguous nol kredit',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && finWg($pelW, $pidW) === $fW, json_encode($r[1]));

    // 9 handoff origin wg -> settlement v2 + closure
    [$pel3, $pid3, $amt3] = fixtureV2(180000, 894);
    $r = postNotify('warganet', 'A89-H2', $amt3, $T_WG, sprintf($X_WG, $fmt($amt3)));
    $rowH2 = logRow('warganet', 'A89-H2');
    ck('9a origin wg route-hold durabel nol kredit v2',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && zeroFin(finV2($pel3, $pid3)), json_encode($r[1]));
    $handoff2 = '--handoff-hold-dedupe=A89-H2 --origin-billing=warganet'
        . ' --destination-billing=v2new --proforma=' . $pid3
        . ' --actor=Izzudin --evidence=' . escapeshellarg('A89-BUKTI-H2-8905')
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$pel3) . ' --provider=shopeepay';
    $rel = cli('bayarQR', $handoff2);
    $f3 = finV2($pel3, $pid3);
    ck('9b handoff wg->v2 settlement ekonomi penuh tepat sekali',
        !empty($rel['applied']) && paidFin($f3, 180000),
        json_encode($rel) . ' fin=' . json_encode($f3));
    $rel = cli('bayarQR', $handoff2);
    ck('9c retry handoff wg->v2 idempoten', finV2($pel3, $pid3) === $f3,
        json_encode($rel));
    $close2 = '--close-hold --log=' . (int)$rowH2['id']
        . ' --origin-billing=warganet --actor=Izzudin'
        . ' --evidence=' . escapeshellarg('A89-BUKTI-H2-8905')
        . ' --paid-at=' . escapeshellarg($paidAt) . ' --provider=shopeepay';
    $rel = cli('bayarQR', $close2);
    $rowH2b = logRow('warganet', 'A89-H2');
    $diag = q1(v2Db(), "SELECT account,actor,payment_id,id_pelanggan,state,result_code,amount,idtrx FROM qris_release_operations ORDER BY created_at DESC LIMIT 1");
    ck('9d closure origin wg tanpa replay applied_at origin tetap null',
        !empty($rel['ok']) && empty($rowH2b['applied_at'])
        && finV2($pel3, $pid3) === $f3,
        json_encode($rel) . ' op=' . json_encode($diag) . " pel3=$pel3 pid3=$pid3 amt3=$amt3");
    $r = postNotify('warganet', 'A89-H2', $amt3, $T_WG, sprintf($X_WG, $fmt($amt3)));
    ck('9e duplikat origin wg sesudah closure ambiguous nol kredit',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && finV2($pel3, $pid3) === $f3, json_encode($r[1]));

    // 10 settlement lokal wg tepat sekali + retry/conflict
    [$pel4, $pid4, $amt4] = fixtureWg(190000, 895);
    postNotify('warganet', 'A89-L1', $amt4, $T_WG, sprintf($X_WG, $fmt($amt4)));
    $rowL1 = logRow('warganet', 'A89-L1');
    $rel = cli('paylist', relArgs((int)$rowL1['id'], $pid4, $pel4,
        'A89-BUKTI-L1-8906', '', 'gopay'));
    $f4 = finWg($pel4, $pid4);
    ck('10a settlement lokal wg ekonomi penuh tepat sekali',
        !empty($rel['applied']) && paidFinWg($f4, 190000),
        json_encode($rel) . ' fin=' . json_encode($f4));
    $rel = cli('paylist', relArgs((int)$rowL1['id'], $pid4, $pel4,
        'A89-BUKTI-L1-8906', '', 'gopay'));
    ck('10b retry lokal wg idempoten', finWg($pel4, $pid4) === $f4, json_encode($rel));
    $rel = cli('paylist', relArgs((int)$rowL1['id'], $pid4, $pel4,
        'A89-BUKTI-LAIN-8907', '', 'gopay'));
    ck('10c conflict evidence berbeda lokal wg ditolak',
        empty($rel['applied']) && finWg($pel4, $pid4) === $f4, json_encode($rel));

    // 11 unknown commit: ack hilang sesudah commit apply
    $cfg = cfgRead(); $cfg['allow_fault_injection'] = true; cfgWrite($cfg);
    [$pel5, $pid5, $amt5] = fixtureV2(200000, 896);
    postNotify('v2new', 'A89-U1', $amt5, $T_V2, sprintf($X_V2, $fmt($amt5)));
    $rowU1 = logRow('v2new', 'A89-U1');
    $rel = cli('bayarQR', relArgs((int)$rowU1['id'], $pid5, $pel5,
        'A89-BUKTI-U1-8908', '--destination-billing=v2new'),
        'PAYLIST_AUDIT87_INJECT=ack_lost:2 ');
    $f5 = finV2($pel5, $pid5);
    ck('11a unknown commit ack hilang direkonsiliasi tepat sekali',
        paidFin($f5, 200000)
        && (!empty($rel['applied']) || ($rel['applied'] ?? null) === null),
        json_encode($rel) . ' fin=' . json_encode($f5));
    $rel = cli('bayarQR', relArgs((int)$rowU1['id'], $pid5, $pel5,
        'A89-BUKTI-U1-8908', '--destination-billing=v2new'));
    ck('11b retry sesudah unknown tuple sama idempoten sekali',
        finV2($pel5, $pid5) === $f5 && $f5['pemasukan'] === 1, json_encode($rel));

    // 12 unknown commit: koneksi putus sebelum commit reservasi
    [$pel6, $pid6, $amt6] = fixtureWg(210000, 897);
    postNotify('warganet', 'A89-U2', $amt6, $T_WG, sprintf($X_WG, $fmt($amt6)));
    $rowU2 = logRow('warganet', 'A89-U2');
    $rel = cli('paylist', relArgs((int)$rowU2['id'], $pid6, $pel6,
        'A89-BUKTI-U2-8909', '', 'gopay'),
        'PAYLIST_AUDIT87_INJECT=kill_before_commit:1 ');
    ck('12a kill sebelum commit direkonsiliasi belum settled ekonomi nol',
        array_key_exists('applied', $rel) && $rel['applied'] === false
        && zeroFin(finWg($pel6, $pid6)), json_encode($rel));
    $cfg = cfgRead(); $cfg['allow_fault_injection'] = false; cfgWrite($cfg);
    $rel = cli('paylist', relArgs((int)$rowU2['id'], $pid6, $pel6,
        'A89-BUKTI-U2-8909', '', 'gopay'));
    $f6 = finWg($pel6, $pid6);
    ck('12b retry tuple identik sesudah unknown lunas tepat sekali',
        !empty($rel['applied']) && paidFinWg($f6, 210000),
        json_encode($rel) . ' fin=' . json_encode($f6));

    $state['main_done'] = true;
    $state['pel_seq'] = $pelSeq;
    stateSave($state);
    echo "AUDIT89-A fase=main PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === 'legacy') {
    $pelSeq = (int)($state['pel_seq'] ?? $pelSeq);
    [$pel, $pid, $amt] = fixtureV2(220000, 898);
    $r = postNotify('v2new', 'A89-PAUSE', $amt, 'ShopeePay Merchant',
        sprintf('Rp%s diterima di Netter.', $fmt($amt)));
    $row = logRow('v2new', 'A89-PAUSE');
    ck('legacy pause notify durabel ambiguous nol kredit (guard legacy)',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && !empty($r[1]['match']['legacy_pause'])
        && ($row['match_status'] ?? '') === 'ambiguous'
        && zeroFin(finV2($pel, $pid)), json_encode($r[1]));
    $state['pel_seq'] = $pelSeq; stateSave($state);
    echo "AUDIT89-A fase=legacy PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === 'outage-prep') {
    $pelSeq = (int)($state['pel_seq'] ?? $pelSeq);
    [$pel, $pid, $amt] = fixtureV2(230000, 899);
    postNotify('v2new', 'A89-OUT', $amt, 'ShopeePay Merchant',
        sprintf('Rp%s diterima di Netter.', $fmt($amt)));
    $row = logRow('v2new', 'A89-OUT');
    $p = probe('config');
    ck('outage-prep karantina v2 siap journal terbaca',
        !empty($row['id']) && zeroFin(finV2($pel, $pid)) && !empty($p['journal_ok']),
        json_encode($row));
    $state['outage'] = ['pel' => $pel, 'pid' => $pid, 'amt' => $amt,
        'log' => (int)$row['id'], 'journal_records' => (int)$p['journal_records']];
    $state['pel_seq'] = $pelSeq; stateSave($state);
    echo "AUDIT89-A fase=outage-prep PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === 'outage') {
    $o = $state['outage'];
    $c = probe('conn v2new ro');
    ck('outage DB v2 mati koneksi RO BLOCK fail-closed',
        empty($c['conn_ok']), json_encode($c));
    $c = probe('conn warganet ro');
    ck('outage DB wg tetap hidup RO ok', !empty($c['conn_ok']), json_encode($c));
    $rel = cli('bayarQR', relArgs($o['log'], $o['pid'], $o['pel'],
        'A89-BUKTI-OUT-8910', '--destination-billing=v2new'));
    ck('outage release tujuan v2 BLOCK sebelum settlement nol kredit',
        empty($rel['applied'])
        && strpos((string)($rel['authority_decision'] ?? ''), 'BLOCK') === 0,
        json_encode($rel));
    $p = probe('config');
    ck('outage journal tidak bergerak saat BLOCK DB mati',
        !empty($p['journal_ok'])
        && (int)$p['journal_records'] === (int)$o['journal_records'],
        json_encode($p));
    echo "AUDIT89-A fase=outage PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === 'outage-recover') {
    $o = $state['outage'];
    ck('outage-recover ekonomi v2 masih nol sebelum retry',
        zeroFin(finV2($o['pel'], $o['pid'])));
    $rel = cli('bayarQR', relArgs($o['log'], $o['pid'], $o['pel'],
        'A89-BUKTI-OUT-8910', '--destination-billing=v2new'));
    $f = finV2($o['pel'], $o['pid']);
    ck('outage-recover retry tuple sama sesudah DB hidup lunas tepat sekali',
        !empty($rel['applied']) && paidFin($f, 230000),
        json_encode($rel) . ' fin=' . json_encode($f));
    $rel = cli('bayarQR', relArgs($o['log'], $o['pid'], $o['pel'],
        'A89-BUKTI-OUT-8910', '--destination-billing=v2new'));
    ck('outage-recover retry kedua idempoten', finV2($o['pel'], $o['pid']) === $f,
        json_encode($rel));
    echo "AUDIT89-A fase=outage-recover PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === 'final') {
    writeProbe();
    // DDL exact kedua dialek + negatif bentuk salah
    foreach ([['172.23.0.98', 'a89_admin_wg', 'A89_ADMIN_WG_PW', 'a89_wg_iso', 'paylist'],
              ['172.23.0.99', 'a89_admin_v2', 'A89_ADMIN_V2_PW', 'a89_v2_iso', 'qris']] as $spec) {
        [$rc, $out] = sh('A89_DDL_PW="$' . $spec[2] . '" php '
            . escapeshellarg("$ROOT/harness/audit89-ddl-verify.php")
            . " {$spec[0]} {$spec[1]} {$spec[3]} {$spec[4]}");
        $j = json_decode(trim($out), true);
        ck("DDL exact schema/index/engine/charset {$spec[4]} {$spec[3]}",
            $rc === 0 && !empty($j['ok']), $out);
    }
    $v2 = v2Db();
    $v2->query('DROP DATABASE IF EXISTS a89_ddl_neg');
    $v2->query('CREATE DATABASE a89_ddl_neg');
    $v2->query("CREATE TABLE a89_ddl_neg.qris_release_operations (
        account VARCHAR(64) NOT NULL, operation_key_hash CHAR(64) NOT NULL,
        actor VARCHAR(64) NOT NULL, payment_id INT NOT NULL,
        id_pelanggan INT NOT NULL,
        state ENUM('bound','settled','rejected') NOT NULL DEFAULT 'bound',
        result_code INT DEFAULT NULL, result_json TEXT DEFAULT NULL,
        idtrx VARCHAR(255) DEFAULT NULL, amount VARCHAR(32) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (operation_key_hash)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $ddl = (string)file_get_contents("$ROOT/harness/qris-release-ddl.sql");
    $neg = adminConn('172.23.0.99', 'a89_admin_v2', 'A89_ADMIN_V2_PW', 'a89_ddl_neg');
    $neg->multi_query($ddl);
    while ($neg->more_results() && $neg->next_result()) {}
    $neg->close();
    [$rc, $out] = sh('A89_DDL_PW="$A89_ADMIN_V2_PW" php '
        . escapeshellarg("$ROOT/harness/audit89-ddl-verify.php")
        . ' 172.23.0.99 a89_admin_v2 a89_ddl_neg qris');
    $j = json_decode(trim($out), true);
    ck('DDL negatif: IF NOT EXISTS atas tabel salah bentuk terdeteksi verifier (MyISAM/amount/index)',
        $rc === 1 && empty($j['ok']) && count($j['problems'] ?? []) >= 3, $out);
    $v2->query('DROP DATABASE IF EXISTS a89_ddl_neg');

    // contoh config sanitized: bentuk persis + disabled default
    $exRaw = (string)file_get_contents("$ROOT/harness/release-authority-config.example.json");
    $ex = json_decode($exRaw, true);
    $wantKeys = ['active_role','actors','allow_fault_injection','audit_log_path',
        'authority_id','billings','cli_actor_uids','destination_release_enabled',
        'environment','executor_billing','journal_identity','lock_identity',
        'lock_path','lock_timeout_seconds','release_enabled','shared_filesystem',
        'trusted_group_gid','trusted_owner_uid','version'];
    $gotKeys = array_keys($ex); sort($gotKeys);
    $flat = [];
    foreach (['operator','backup_operator','journal_path','db_host','tls_ca'] as $k)
        if (isset($ex[$k])) $flat[] = $k;
    ck('config contoh sanitized bentuk persis validator v3 disabled default dialect/account',
        $gotKeys === $wantKeys && $flat === []
        && $ex['release_enabled'] === false
        && ($ex['destination_release_enabled']['warganet'] ?? null) === false && ($ex['destination_release_enabled']['v2new'] ?? null) === false
        && $ex['allow_fault_injection'] === false
        && $ex['billings']['warganet']['dialect'] === 'paylist'
        && $ex['billings']['warganet']['account'] === 'warganet'
        && $ex['billings']['v2new']['dialect'] === 'qris'
        && $ex['billings']['v2new']['account'] === 'netter-shopeepay'
        && strpos($exRaw, 'REPLACE_FROM_SECRET_STORE') !== false);
    $cfgOrig = (string)file_get_contents($CFG_PATH);
    $digestOrig = hash('sha256', $cfgOrig);
    file_put_contents($CFG_PATH, $exRaw);
    chown($CFG_PATH, 1000); chgrp($CFG_PATH, 1005); chmod($CFG_PATH, 0640);
    $p = probe('config');
    ck('config contoh disabled dipasang parser aktual BLOCK fail-closed',
        empty($p['config_ok']), json_encode($p));
    file_put_contents($CFG_PATH, $cfgOrig);
    chown($CFG_PATH, 1000); chgrp($CFG_PATH, 1005); chmod($CFG_PATH, 0640);
    ck('config enabled iso pulih persis digest sesudah uji contoh',
        hash_file('sha256', $CFG_PATH) === $digestOrig && !empty(probe('config')['config_ok']));

    // mutasi negatif config/conn semua BLOCK + pulih persis
    $mutations = [
        'version bukan 3' => function (&$c) { $c['version'] = 2; },
        'release_enabled false' => function (&$c) { $c['release_enabled'] = false; },
        'shared_filesystem false' => function (&$c) { $c['shared_filesystem'] = false; },
        'production+fault' => function (&$c) { $c['environment'] = 'production'; $c['allow_fault_injection'] = true; },
        'journal inode salah' => function (&$c) { $c['journal_identity']['inode']++; },
        'lock inode salah' => function (&$c) { $c['lock_identity']['inode']++; },
        'genesis salah' => function (&$c) { $c['journal_identity']['genesis_sha256'] = str_repeat('0', 64); },
        'trusted_group_gid salah' => function (&$c) { $c['trusted_group_gid'] = 9999; },
        'backup sama operator' => function (&$c) { $c['actors']['backup'] = 'Izzudin'; },
        'cli uid overlap' => function (&$c) { $c['cli_actor_uids']['Ridwan'] = [1000]; },
        'dialect invalid' => function (&$c) { $c['billings']['v2new']['dialect'] = 'lain'; },
        'account kosong' => function (&$c) { $c['billings']['v2new']['account'] = ''; },
        'require_tls false remote' => function (&$c) { $c['billings']['v2new']['writer']['require_tls'] = false; },
        'ssl_verify_host salah' => function (&$c) { $c['billings']['v2new']['writer']['ssl_verify_host'] = '172.23.0.98'; },
        'destination hilang' => function (&$c) { unset($c['destination_release_enabled']['v2new']); },
    ];
    $blocked = 0;
    foreach ($mutations as $name => $mut) {
        $cfg = json_decode($cfgOrig, true); $mut($cfg); cfgWrite($cfg);
        $p = probe('config');
        if (empty($p['config_ok']) || empty($p['journal_ok'])) $blocked++;
        else echo "WARN mutasi lolos: $name " . json_encode($p) . "\n";
    }
    file_put_contents($CFG_PATH, $cfgOrig);
    chown($CFG_PATH, 1000); chgrp($CFG_PATH, 1005); chmod($CFG_PATH, 0640);
    ck('mutasi config negatif semua BLOCK parser aktual + pulih persis',
        $blocked === count($mutations)
        && hash_file('sha256', $CFG_PATH) === $digestOrig
        && !empty(probe('config')['config_ok']),
        "blocked=$blocked/" . count($mutations));
    $connMutations = [
        'server_id pin salah' => function (&$c) { $c['billings']['v2new']['server_id'] = 9999; },
        'hostname pin salah' => function (&$c) { $c['billings']['v2new']['hostname'] = 'salah'; },
        'RO memakai user writer' => function (&$c) { $c['billings']['v2new']['ro']['user'] = 'a89_writer_v2'; $c['billings']['v2new']['ro']['password'] = $c['billings']['v2new']['writer']['password']; },
        'writer memakai user RO' => function (&$c) { $c['billings']['v2new']['writer']['user'] = 'a89_ro_v2'; $c['billings']['v2new']['writer']['password'] = $c['billings']['v2new']['ro']['password']; },
        'password writer salah' => function (&$c) { $c['billings']['v2new']['writer']['password'] = 'salah-total'; },
        'CA ditukar antar-host' => function (&$c) { $c['billings']['v2new']['writer']['ssl_ca'] = '/srv/a89/authority/ca-wg.pem'; },
    ];
    $blocked = 0;
    foreach ($connMutations as $name => $mut) {
        $cfg = json_decode($cfgOrig, true); $mut($cfg); cfgWrite($cfg);
        $kind = strpos($name, 'RO memakai') === 0 ? 'ro' : 'writer';
        $p = probe("conn v2new $kind");
        if (empty($p['conn_ok'])) $blocked++;
        else echo "WARN mutasi conn lolos: $name " . json_encode($p) . "\n";
    }
    file_put_contents($CFG_PATH, $cfgOrig);
    chown($CFG_PATH, 1000); chgrp($CFG_PATH, 1005); chmod($CFG_PATH, 0640);
    ck('mutasi pin/grant/password koneksi semua BLOCK + pulih persis',
        $blocked === count($connMutations)
        && hash_file('sha256', $CFG_PATH) === $digestOrig,
        "blocked=$blocked/" . count($connMutations));

    // berkas hilang / mode longgar fail-closed, tidak dibuat ulang
    $journal = "$ROOT/authority/cross-audit.jsonl";
    $lock = "$ROOT/authority/release.lock";
    rename($journal, $journal . '.bak89');
    $p = probe('config');
    ck('journal hilang BLOCK tidak dibuat ulang',
        empty($p['config_ok']) && !file_exists($journal), json_encode($p));
    rename($journal . '.bak89', $journal);
    rename($lock, $lock . '.bak89');
    $p = probe('config');
    ck('lockfile hilang BLOCK tidak dibuat ulang',
        empty($p['config_ok']) && !file_exists($lock), json_encode($p));
    rename($lock . '.bak89', $lock);
    chmod($CFG_PATH, 0666);
    $p = probe('config');
    ck('config mode 0666 BLOCK', empty($p['config_ok']), json_encode($p));
    chmod($CFG_PATH, 0640);
    ck('provisi pulih persis sesudah negatif berkas',
        !empty(probe('config')['config_ok']));

    // rollback absent-file + alert_status lestari + finansial utuh
    $rb = "$ROOT/rollback-test";
    sh('rm -rf ' . escapeshellarg($rb));
    mkdir("$rb/dst", 0755, true); mkdir("$rb/backup", 0755, true);
    file_put_contents("$rb/dst/alert_status.php", "<?php // alert_status lama sentinel audit89\n");
    file_put_contents("$rb/dst/qris_match.php", "<?php // qris_match lama sentinel audit89\n");
    $alertHash = hash_file('sha256', "$rb/dst/alert_status.php");
    $finBefore = qn(wgDb(), "SELECT COUNT(*) n FROM pemasukan")
        + qn(v2Db(), "SELECT COUNT(*) n FROM pemasukan");
    [$rc, $out] = sh('php ' . escapeshellarg("$ROOT/harness/audit89-rollback-absent.php")
        . ' install ' . escapeshellarg("$ROOT/html/bayarQR")
        . ' ' . escapeshellarg("$rb/dst") . ' ' . escapeshellarg("$rb/backup")
        . ' ' . escapeshellarg("$rb/manifest.json"));
    $j = json_decode(trim($out), true);
    ck('rollback-test install manifest absent/existed tercatat alert_status utuh',
        $rc === 0 && ($j['absent_before'] ?? 0) >= 20
        && ($j['existed_before'] ?? 0) === 1
        && hash_file('sha256', "$rb/dst/alert_status.php") === $alertHash, $out);
    [$rc, $out] = sh('php ' . escapeshellarg("$ROOT/harness/audit89-rollback-absent.php")
        . ' rollback ' . escapeshellarg("$rb/dst") . ' ' . escapeshellarg("$rb/backup")
        . ' ' . escapeshellarg("$rb/manifest.json"));
    $j = json_decode(trim($out), true);
    [$rc2, $out2] = sh('php ' . escapeshellarg("$ROOT/harness/audit89-rollback-absent.php")
        . ' verify-absent ' . escapeshellarg("$rb/dst")
        . ' ' . escapeshellarg("$rb/manifest.json"));
    $finAfter = qn(wgDb(), "SELECT COUNT(*) n FROM pemasukan")
        + qn(v2Db(), "SELECT COUNT(*) n FROM pemasukan");
    ck('rollback absent-file: absent dihapus existed pulih alert_status lestari finansial utuh',
        $rc === 0 && $rc2 === 0
        && hash_file('sha256', "$rb/dst/alert_status.php") === $alertHash
        && strpos((string)file_get_contents("$rb/dst/qris_match.php"), 'sentinel') !== false
        && $finAfter === $finBefore,
        "$out $out2 pemasukan=$finBefore->$finAfter");
    [$rcG, $outG] = sh('grep -rn alert_status ' . escapeshellarg("$ROOT/html/bayarQR") . ' || true');
    ck('alert_status absent di bayarQR tanpa dependensi terpengaruh',
        trim($outG) === '', $outG);

    // route inventory + invarian akhir
    [$rc, $out] = sh('setpriv --reuid=1000 --regid=1005 --clear-groups php '
        . escapeshellarg("$ROOT/html/bayarQR/route_inventory.php"));
    $inv = json_decode(trim($out), true);
    ck('route inventory executor dialect qris rute aktual UNKNOWN jujur',
        is_array($inv) && empty($inv['actual_route_proven'])
        && (($inv['release_authority_config']['dialect']['v2new'] ?? '') === 'qris'),
        substr($out, 0, 500));
    ck('918/919/920 lestari kedua DB akhir',
        qn(wgDb(), "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND applied_at IS NULL") === 3
        && qn(v2Db(), "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND applied_at IS NULL") === 3);
    $p = probe('config');
    ck('journal rantai utuh akhir records>0',
        !empty($p['journal_ok']) && (int)$p['journal_records'] > 10, json_encode($p));
    echo "AUDIT89-A fase=final PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

echo "ABORT fase tidak dikenal: $phase\n";
exit(2);
