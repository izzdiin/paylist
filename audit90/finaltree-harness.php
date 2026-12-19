<?php
// Audit90 bagian B finaltree — staging iso laptopgrt2 saja.
// Poin 3-4 review-7832932714: helper QRIS asli (poin/kontak deV2,
// bukan stub +2), CAS qris_apply jalur otomatis containment ON,
// backup takeover UNKNOWN tuple asli, WG-only fail-closed skema
// v2 legacy tanpa tabel dialek, release manual global OFF,
// ingress/queue aman. Produksi tidak disentuh, nol dispatch live
// (outbox hanya diantrikan pending di DB iso).
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$phase = $argv[1] ?? '';
$WG_HOST = '172.24.0.98'; $V2_HOST = '172.24.0.99';
$NONEXEC = '172.24.0.101';
$EXEC_PORT = 18495; $NONEXEC_PORT = 18496;
$ROOT = '/srv/a90ft';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$STATE_PATH = "$ROOT/harness/state.json";
$secret = (string)(getenv('A90FT_NOTIFY_SECRET') ?: '');
if ($secret === '' || $phase === '') { echo "ABORT env/fase\n"; exit(2); }
echo "AUDIT90-B finaltree fase=$phase waktu=" . date('c') . "\n";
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
    if (!$wg) $wg = adminConn($WG_HOST, 'a90ft_admin_wg', 'A90FT_ADMIN_WG_PW', 'a90ft_wg_iso');
    return $wg; }
function v2Db() { global $v2, $V2_HOST;
    if (!$v2) $v2 = adminConn($V2_HOST, 'a90ft_admin_v2', 'A90FT_ADMIN_V2_PW', 'a90ft_v2_iso');
    return $v2; }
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
    $body = json_encode(['type' => $type, 'device' => 'A90FT', 'pkg' => $pkg,
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
        'amount' => $amount, 'notif_time' => '2026-12-18 08:00:00']);
    $headers = ["Content-Type: application/json\r\n", "X-QRIS-Secret: $secret\r\n"];
    if ($billing === 'v2new') {
        return httpRaw($NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php', $body, $headers);
    }
    return httpRaw('127.0.0.1', $EXEC_PORT, '/paylist/notify.php', $body, $headers);
}
$pelSeq = 999990800;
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
function fixtureV2($base, $kode, $status = 'UNPAID', $pelExisting = null) {
    global $pelSeq; $v2 = v2Db();
    $pel = $pelExisting !== null ? (int)$pelExisting : ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    if ($pelExisting === null) {
        insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A90FT Test',
            'layanan' => 'A90FT-Profile', 'email' => "a90ft-$pel@example.invalid",
            'email2' => "a90ft2-$pel@example.invalid",
            'no_hp' => '6280000000014', 'no_hp2' => '6280000000015',
            'username' => "a90ft-$pel", 'tagihan' => $base,
            'password' => 'A90FT-fixture', 'status_pembayaran' => $status,
            'poin' => 7, 'router' => 'A90FT-FAKE', 'masa_aktif' => 5]);
    }
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A90FT-$pel-$kode",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A90FT Test',
        'layanan' => 'A90FT-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fixtureWg($base, $kode) {
    global $pelSeq; $wg = wgDb(); $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A90FT Test',
        'layanan' => 'A90FT-Profile', 'email' => "a90ft-$pel@example.invalid",
        'no_hp' => '6280000000016', 'username' => "a90ft-$pel", 'tagihan' => $base,
        'password' => 'A90FT-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A90FT-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A90FT-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A90FT Test',
        'layanan' => 'A90FT-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00']);
    try { $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function finV2($pel, $pid) {
    $v2 = v2Db();
    $p = q1($v2, "SELECT status FROM proforma WHERE id=$pid");
    $c = q1($v2, "SELECT poin,masa_aktif,status_pembayaran FROM pelanggan WHERE id_pelanggan=$pel");
    $led = q1($v2, "SELECT COUNT(*) n, COALESCE(SUM(tagihan),0) s FROM pemasukan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?', 'pemasukan' => (int)$led['n'],
        'ledger_sum' => (int)$led['s'],
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1),
        'pel_status' => $c['status_pembayaran'] ?? '?'];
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
function logRow($billing, $dedupe) {
    $db = $billing === 'v2new' ? v2Db() : wgDb();
    $table = $billing === 'v2new' ? 'qris_notif_log' : 'paylist_log';
    $matched = $billing === 'v2new' ? 'matched_id_proforma' : 'matched_id_payment';
    $st = $db->prepare("SELECT id,amount,match_status,matched_id_pelanggan,$matched AS matched_id,applied_at,apply_note FROM $table WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function outboxRows($logId) {
    $v2 = v2Db(); $out = [];
    $r = $v2->query("SELECT kind,target,status,attempts FROM qris_effect_outbox WHERE source='qris' AND log_id=" . (int)$logId . " ORDER BY kind,target");
    while ($r && ($row = $r->fetch_assoc())) $out[] = $row;
    return $out;
}
$paidAt = date('Y-m-d H:00:00', time() - 3600);
function relArgs($logId, $pid, $pel, $bukti, $extra = '', $provider = 'shopeepay', $actor = 'Izzudin') {
    global $paidAt;
    return '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=' . $actor . ' --evidence=' . escapeshellarg($bukti)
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
function writeApplyProbe() { global $ROOT;
    $code = <<<'PHP'
<?php
mysqli_report(MYSQLI_REPORT_OFF);
require_once '/srv/a90ft/html/db_config.php';
require_once '/srv/a90ft/html/bayarQR/containment_b.php';
require_once '/srv/a90ft/html/bayarQR/qris_apply.php';
$c = new mysqli('172.24.0.99', getenv('A90FT_PRIM_V2_USER'), getenv('A90FT_PRIM_V2_PW'), 'a90ft_v2_iso');
$res = qris_apply_payment($c, (int)$argv[1]);
$res['_containment_b'] = defined('PAYLIST_CONTAINMENT_B_ACTIVE') ? PAYLIST_CONTAINMENT_B_ACTIVE : null;
$res['_poin_helper'] = (new ReflectionFunction('beriPoinPembayaran'))->getFileName();
echo json_encode($res) . "\n";
PHP;
    file_put_contents("$ROOT/harness/apply-probe.php", $code);
    chmod("$ROOT/harness/apply-probe.php", 0644);
}
function applyProbe($logId) { global $ROOT;
    [$rc, $out] = sh('php ' . escapeshellarg("$ROOT/harness/apply-probe.php") . ' ' . (int)$logId);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j : ['applied' => false, '_raw' => $out, '_rc' => $rc];
}

if ($phase === 'setup') {
    writeApplyProbe();
    $wg = wgDb(); $v2 = v2Db();
    foreach ([
        "CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64))",
        "CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64))",
        "CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64))",
        "CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT)",
        "CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT)",
        "CREATE TABLE IF NOT EXISTS poin_status (status_pembayaran VARCHAR(64) PRIMARY KEY, poin INT NOT NULL)",
    ] as $ddl) $v2->query($ddl);
    foreach ([$wg, $v2] as $db) {
        try { $db->query("DELETE FROM paylist_config"); } catch (Throwable $e) {}
        $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('" . hash('sha256', $secret) . "')");
        $db->query("INSERT INTO poin_status (status_pembayaran, poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1),('PAID',99) ON DUPLICATE KEY UPDATE poin=VALUES(poin)");
    }
    foreach ([918, 919, 920] as $id) {
        $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A90FT','synthetic',NULL,'','',NULL,'A90FT-SEED-$id','logged','{}')");
        $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A90FT','synthetic',NULL,'','','','A90FT-SEED-$id','logged','{}')");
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
    ck('setup seed 918/919/920 + poin_status UNPAID10/ISOLIR5/SUSPEND1 kedua DB iso',
        qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
        && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
        && qn($v2, "SELECT COUNT(*) n FROM poin_status WHERE (status_pembayaran='UNPAID' AND poin=10) OR (status_pembayaran='ISOLIR' AND poin=5) OR (status_pembayaran='SUSPEND' AND poin=1)") === 3);
    $idW = q1($wg, "SELECT @@server_id sid, @@hostname hn");
    $idV = q1($v2, "SELECT @@server_id sid, @@hostname hn");
    ck('setup 2 host DB terpisah server_id/hostname beda',
        (int)$idW['sid'] === 9001 && (int)$idV['sid'] === 9002
        && $idW['hn'] === 'a90ft-db-wg' && $idV['hn'] === 'a90ft-db-v2',
        json_encode([$idW, $idV]));
    stateSave(['pel_seq' => $pelSeq]);
    echo "AUDIT90-B finaltree fase=setup PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === 'main') {
    writeApplyProbe();
    $T_V2 = 'ShopeePay Merchant'; $X_V2 = 'Rp%s diterima di Netter.';

    // 1. Helper asli + CAS jalur otomatis: pelanggan ISOLIR poin7
    // masa5 -> poin +5 (poin_status ISOLIR, BUKAN stub +2, bukan
    // UNPAID +10), masa 35, ledger base, outbox email2+wa2 pending
    // (kontak asli 2 penerima), nol dispatch live.
    [$pel1, $pid1, $amt1] = fixtureV2(150000, 901, 'ISOLIR');
    $v2 = v2Db();
    $st = $v2->prepare("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_proforma,payload_json) VALUES ('A90FT','id.co.shopee.pay',?,?,?,?,?, 'matched',?,?, '{}')");
    $title = $T_V2; $text = sprintf($X_V2, $fmt($amt1));
    $nt = '2026-12-18 08:00:00'; $dk = 'A90FT-ORD1';
    $st->bind_param('issssii', $amt1, $title, $text, $nt, $dk, $pel1, $pid1);
    $st->execute(); $log1 = (int)$v2->insert_id; $st->close();
    $res = applyProbe($log1);
    $f1 = finV2($pel1, $pid1);
    $ob1 = outboxRows($log1);
    $obKinds = array_map(fn($r) => $r['kind'] . ':' . $r['target'] . ':' . $r['status'], $ob1);
    sort($obKinds);
    ck('1a apply otomatis sintetis matched: PAID ledger1 base masa5->35',
        !empty($res['applied']) && $f1['status'] === 'PAID' && $f1['pemasukan'] === 1
        && $f1['ledger_sum'] === 150000 && $f1['masa'] === 35 && $f1['pel_status'] === 'PAID',
        json_encode($res) . ' fin=' . json_encode($f1));
    ck('1b poin helper asli ISOLIR +5 (7->12, bukan stub +2=9) containment ON',
        $f1['poin'] === 12 && ($res['_containment_b'] ?? null) === true
        && strpos((string)($res['_poin_helper'] ?? ''), 'functions/poin.php') !== false,
        'poin=' . $f1['poin'] . ' helper=' . ($res['_poin_helper'] ?? '?'));
    ck('1c outbox kontak asli 2 email + 2 WA pending nol dispatch (attempts0, tanpa mikrotik router absen)',
        count($ob1) === 4
        && in_array("email:a90ft-$pel1@example.invalid:pending", $obKinds, true)
        && in_array("email:a90ft2-$pel1@example.invalid:pending", $obKinds, true)
        && in_array('wa:6280000000014:pending', $obKinds, true)
        && in_array('wa:6280000000015:pending', $obKinds, true)
        && array_sum(array_map(fn($r) => (int)$r['attempts'], $ob1)) === 0,
        json_encode($obKinds));
    $row1 = logRow('v2new', 'A90FT-ORD1');
    ck('1d penanda applied CAS terisi catatan generik jalur otomatis',
        !empty($row1['applied_at'])
        && strpos((string)$row1['apply_note'], 'ok: proforma ' . $pid1 . ' PAID') === 0,
        json_encode($row1));

    // 2. Duplikat apply log sama: ditolak, ekonomi/outbox utuh.
    $res = applyProbe($log1);
    ck('2 duplikat apply otomatis ditolak nol kredit/poin/masa/outbox kedua',
        empty($res['applied']) && finV2($pel1, $pid1) === $f1
        && count(outboxRows($log1)) === 4, json_encode($res));

    // 3. Konkuren 2 apply proforma kedua (status lama PAID):
    // tepat satu menang CAS/kunci, poin +0 (helper asli PAID,
    // walau poin_status PAID=99), masa +30 sekali, ledger kedua.
    [$pel1b, $pid2, $amt2] = fixtureV2(160000, 902, 'PAID', $pel1);
    $st = $v2->prepare("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_proforma,payload_json) VALUES ('A90FT','id.co.shopee.pay',?,?,?,?,?, 'matched',?,?, '{}')");
    $text2 = sprintf($X_V2, $fmt($amt2)); $dk2 = 'A90FT-ORD2';
    $st->bind_param('issssii', $amt2, $title, $text2, $nt, $dk2, $pel1, $pid2);
    $st->execute(); $log2 = (int)$v2->insert_id; $st->close();
    [$rc, $out] = sh('php ' . escapeshellarg("$ROOT/harness/apply-probe.php") . ' ' . $log2
        . ' > ' . escapeshellarg("$ROOT/harness/par1.json") . ' 2>&1 & '
        . 'php ' . escapeshellarg("$ROOT/harness/apply-probe.php") . ' ' . $log2
        . ' > ' . escapeshellarg("$ROOT/harness/par2.json") . ' 2>&1 & wait');
    $p1 = json_decode(trim((string)@file_get_contents("$ROOT/harness/par1.json")), true);
    $p2 = json_decode(trim((string)@file_get_contents("$ROOT/harness/par2.json")), true);
    $wins = (int)!empty($p1['applied']) + (int)!empty($p2['applied']);
    $f2 = finV2($pel1, $pid2);
    ck('3a konkuren 2 apply otomatis tepat satu menang',
        $wins === 1, 'par1=' . json_encode($p1) . ' par2=' . json_encode($p2));
    ck('3b status lama PAID poin +0 helper asli, masa35->65, ledger total2, outbox log2=4',
        $f2['status'] === 'PAID' && $f2['poin'] === 12 && $f2['masa'] === 65
        && $f2['pemasukan'] === 2 && $f2['ledger_sum'] === 310000
        && count(outboxRows($log2)) === 4,
        'fin=' . json_encode($f2));

    // 4. Containment ON: notify kandidat karantina, direct apply
    // baris karantina ditolak nol kredit.
    [$pel3, $pid3, $amt3] = fixtureV2(170000, 903, 'UNPAID');
    $r = postNotify('v2new', 'A90FT-Q1', $amt3, $T_V2, sprintf($X_V2, $fmt($amt3)));
    $rowQ = logRow('v2new', 'A90FT-Q1');
    $f3 = finV2($pel3, $pid3);
    ck('4a notify kandidat karantina ambiguous nol auto-apply containment ON',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && (int)($rowQ['matched_id'] ?? 0) === $pid3 && empty($rowQ['applied_at'])
        && $f3['status'] === 'UNPAID' && $f3['pemasukan'] === 0 && $f3['poin'] === 7 && $f3['masa'] === 5,
        json_encode($r[1]) . ' fin=' . json_encode($f3));
    $res = applyProbe((int)$rowQ['id']);
    ck('4b direct apply baris karantina ditolak nol kredit',
        empty($res['applied']) && finV2($pel3, $pid3) === $f3
        && ($res['_containment_b'] ?? null) === true, json_encode($res));

    // 5. Backup takeover UNKNOWN tuple asli: operator ack hilang
    // sesudah commit + rekonsiliasi baca gagal (simulasi read
    // outage) -> applied=null UNKNOWN; backup Ridwan uid1001
    // active_role=backup retry tuple identik -> takeover
    // teraudit, aktor asli Izzudin dipertahankan, tepat sekali.
    [$pel4, $pid4, $amt4] = fixtureV2(180000, 904, 'UNPAID');
    postNotify('v2new', 'A90FT-U1', $amt4, $T_V2, sprintf($X_V2, $fmt($amt4)));
    $rowU = logRow('v2new', 'A90FT-U1');
    $cfg = cfgRead(); $cfg['allow_fault_injection'] = true; $cfg['active_role'] = 'operator'; cfgWrite($cfg);
    $rel = cli('bayarQR', relArgs((int)$rowU['id'], $pid4, $pel4,
        'A90FT-BUKTI-U1-9001', '--destination-billing=v2new'),
        'PAYLIST_AUDIT87_INJECT=ack_lost:1 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
    $fU = finV2($pel4, $pid4);
    ck('5a operator UNKNOWN applied=null commit_status UNKNOWN (ack commit ikatan hilang + reconcile baca gagal, ekonomi nol)',
        array_key_exists('applied', $rel) && $rel['applied'] === null
        && ($rel['commit_status'] ?? '') === 'UNKNOWN'
        && $fU['status'] === 'UNPAID' && $fU['pemasukan'] === 0 && $fU['poin'] === 7 && $fU['masa'] === 5,
        json_encode($rel) . ' fin=' . json_encode($fU));
    echo "INFO 5a ekonomi sesudah UNKNOWN (ikatan commit, belum kredit): " . json_encode($fU) . "\n";
    $opU = q1($v2, "SELECT account,actor,payment_id,id_pelanggan,state,result_code,amount,idtrx FROM qris_release_operations WHERE payment_id=$pid4");
    echo "INFO 5a tuple DB sesudah UNKNOWN: " . json_encode($opU) . "\n";
    $cfg = cfgRead(); $cfg['allow_fault_injection'] = false; $cfg['active_role'] = 'backup'; cfgWrite($cfg);
    // uid salah untuk aktor backup wajib BLOCK_ACTOR nol efek
    $relBad = cli('bayarQR', relArgs((int)$rowU['id'], $pid4, $pel4,
        'A90FT-BUKTI-U1-9001', '--destination-billing=v2new', 'shopeepay', 'Ridwan'),
        '', 1000);
    ck('5b backup Ridwan uid operator (1000) BLOCK_ACTOR nol efek kedua',
        empty($relBad['applied'])
        && ($relBad['authority_decision'] ?? '') === 'BLOCK_ACTOR'
        && finV2($pel4, $pid4) === $fU, json_encode($relBad));
    $rel = cli('bayarQR', relArgs((int)$rowU['id'], $pid4, $pel4,
        'A90FT-BUKTI-U1-9001', '--destination-billing=v2new', 'shopeepay', 'Ridwan'),
        '', 1001);
    $fU2 = finV2($pel4, $pid4);
    $opU2 = q1($v2, "SELECT account,actor,payment_id,id_pelanggan,state,result_code,amount,idtrx FROM qris_release_operations WHERE payment_id=$pid4");
    ck('5c backup takeover tuple identik: ok, takeover, aktor asli Izzudin, acting Ridwan',
        !empty($rel['ok']) && !empty($rel['takeover'])
        && ($rel['original_actor'] ?? '') === 'Izzudin'
        && ($rel['acting_actor'] ?? '') === 'Ridwan',
        json_encode($rel));
    ck('5d takeover tepat sekali: PAID ledger1 poin UNPAID+10 (7->17) masa35, tuple DB aktor asli settled',
        $fU2['status'] === 'PAID' && $fU2['pemasukan'] === 1
        && $fU2['ledger_sum'] === 180000 && $fU2['poin'] === 17 && $fU2['masa'] === 35
        && ($opU2['actor'] ?? '') === 'Izzudin' && ($opU2['state'] ?? '') === 'settled'
        && (int)($opU2['amount'] ?? 0) === $amt4,
        'fin=' . json_encode($fU2) . ' op=' . json_encode($opU2));
    $rel = cli('bayarQR', relArgs((int)$rowU['id'], $pid4, $pel4,
        'A90FT-BUKTI-U1-9001', '--destination-billing=v2new', 'shopeepay', 'Ridwan'),
        '', 1001);
    ck('5e retry backup tuple sama idempoten nol kredit kedua',
        finV2($pel4, $pid4) === $fU2, json_encode($rel));
    $rel = cli('bayarQR', relArgs((int)$rowU['id'], $pid4, $pel4,
        'A90FT-BUKTI-LAIN-9002', '--destination-billing=v2new', 'shopeepay', 'Ridwan'),
        '', 1001);
    ck('5f backup evidence berbeda ditolak nol kredit kedua',
        empty($rel['applied']) && finV2($pel4, $pid4) === $fU2, json_encode($rel));
    $cfg = cfgRead(); $cfg['active_role'] = 'operator'; cfgWrite($cfg);
    $state['pel_seq'] = $pelSeq; stateSave($state);
    echo "AUDIT90-B finaltree fase=main PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === 'legacy') {
    // Poin 4: skema v2 legacy tanpa tabel dialek tuple/evidence.
    // Release manual global OFF; WG-only (dest wg on, v2 off)
    // tetap fail-closed karena cek divergensi membaca kedua
    // billing; ingress/queue kedua billing aman durabel.
    $pelSeq = (int)($state['pel_seq'] ?? $pelSeq);
    $v2 = v2Db(); $wg = wgDb();
    foreach (['qris_release_operations', 'qris_manual_releases', 'qris_evidence_bindings'] as $t) {
        $v2->query("DROP TABLE IF EXISTS `$t`");
    }
    $absent = qn($v2, "SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('qris_release_operations','qris_manual_releases','qris_evidence_bindings')");
    ck('6a tabel dialek v2 absen di skema legacy iso (ops/manual/evidence)', $absent === 0,
        "absent_check_count=$absent");

    [$pelW, $pidW, $amtW] = fixtureWg(190000, 905);
    $r = postNotify('warganet', 'A90FT-WG1', $amtW, 'GoPay Merchant',
        sprintf('Rp%s di Intermedia Network Solution.', $fmt($amtW)));
    $rowW = logRow('warganet', 'A90FT-WG1');
    $fW = finWg($pelW, $pidW);
    ck('6b ingress WG kandidat durabel karantina nol kredit (v2 legacy absen)',
        ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && !empty($rowW['id']) && empty($rowW['applied_at'])
        && $fW['status'] === 'UNPAID' && $fW['pemasukan'] === 0 && $fW['poin'] === 7 && $fW['masa'] === 5,
        json_encode($r[1]) . ' fin=' . json_encode($fW));
    $r = postNotify('warganet', 'A90FT-WG1', $amtW, 'GoPay Merchant',
        sprintf('Rp%s di Intermedia Network Solution.', $fmt($amtW)));
    ck('6c duplikat ingress WG tepat 1 baris antrean nol kredit',
        qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A90FT-WG1'") === 1
        && finWg($pelW, $pidW) === $fW, json_encode($r[1]));
    $r = postNotify('warganet', 'A90FT-HB-WG', null, '', '', 'heartbeat');
    ck('6d heartbeat WG logged ingress hidup',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged', json_encode($r[1]));

    // Global OFF: release manual WG ditolak.
    $cfg = cfgRead();
    $cfg['release_enabled'] = false;
    $cfg['destination_release_enabled'] = ['warganet' => false, 'v2new' => false];
    $cfg['active_role'] = 'operator'; $cfg['allow_fault_injection'] = false;
    cfgWrite($cfg);
    $rel = cli('paylist', relArgs((int)$rowW['id'], $pidW, $pelW,
        'A90FT-BUKTI-WG-9003', '', 'gopay'));
    ck('6e release manual global OFF: CLI WG BLOCK nol kredit antrean utuh',
        empty($rel['applied'])
        && strpos((string)($rel['authority_decision'] ?? ''), 'BLOCK') === 0
        && finWg($pelW, $pidW) === $fW
        && empty(logRow('warganet', 'A90FT-WG1')['applied_at']),
        json_encode($rel));

    // WG-only enabled tapi v2 legacy tanpa tabel dialek:
    // wajib fail-closed, tanpa fallback/cross-check dilemahkan.
    $cfg = cfgRead();
    $cfg['release_enabled'] = true;
    $cfg['destination_release_enabled'] = ['warganet' => true, 'v2new' => false];
    cfgWrite($cfg);
    $rel = cli('paylist', relArgs((int)$rowW['id'], $pidW, $pelW,
        'A90FT-BUKTI-WG-9003', '', 'gopay'));
    ck('6f WG-only dest wg on/v2 off + tabel dialek v2 absen: fail-closed BLOCK nol kredit',
        empty($rel['applied'])
        && strpos((string)($rel['authority_decision'] ?? ''), 'BLOCK') === 0
        && finWg($pelW, $pidW) === $fW
        && empty(logRow('warganet', 'A90FT-WG1')['applied_at']),
        json_encode($rel));
    // Kembalikan global OFF sebagai keadaan final.
    $cfg = cfgRead();
    $cfg['release_enabled'] = false;
    $cfg['destination_release_enabled'] = ['warganet' => false, 'v2new' => false];
    cfgWrite($cfg);
    $cfgF = cfgRead();
    ck('6g keadaan final release manual global OFF kedua destination OFF',
        ($cfgF['release_enabled'] ?? null) === false
        && ($cfgF['destination_release_enabled']['warganet'] ?? null) === false
        && ($cfgF['destination_release_enabled']['v2new'] ?? null) === false);

    // Ingress v2 legacy tanpa tabel dialek: antrean durabel aman.
    [$pelV, $pidV, $amtV] = fixtureV2(200000, 906, 'UNPAID');
    $r = postNotify('v2new', 'A90FT-V2LEG', $amtV, 'ShopeePay Merchant',
        sprintf('Rp%s diterima di Netter.', $fmt($amtV)));
    $rowV = logRow('v2new', 'A90FT-V2LEG');
    $fV = finV2($pelV, $pidV);
    ck('6h ingress v2 legacy tanpa tabel dialek: baris antrean durabel nol kredit',
        !empty($rowV['id']) && empty($rowV['applied_at'])
        && in_array((string)($rowV['match_status'] ?? ''), ['ambiguous', 'logged'], true)
        && $fV['status'] === 'UNPAID' && $fV['pemasukan'] === 0 && $fV['poin'] === 7 && $fV['masa'] === 5,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowV));
    $r = postNotify('v2new', 'A90FT-HB-V2', null, '', '', 'heartbeat');
    ck('6i heartbeat v2 legacy logged ingress hidup',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged', json_encode($r[1]));
    ck('6j invarian 918/919/920 lestari kedua DB iso',
        qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
        && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3);
    $state['pel_seq'] = $pelSeq; stateSave($state);
    echo "AUDIT90-B finaltree fase=legacy PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

echo "ABORT fase tidak dikenal\n"; exit(2);
