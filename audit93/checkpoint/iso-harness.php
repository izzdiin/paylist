<?php
// Audit93 checkpoint integrasi — staging iso laptopgrt2 saja.
// Basis composed harness audit91 (fixture/ingress/setup sama),
// butir terarah saja. Produksi tidak disentuh, nol dispatch.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.31.0.98'; $V2_HOST = '172.31.0.99';
$NONEXEC = '172.31.0.101';
$EXEC_PORT = 18693; $NONEXEC_PORT = 18694;
$ROOT = '/srv/a93';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$secret = (string)(getenv('A93_NOTIFY_SECRET') ?: '');
if ($secret === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT93 checkpoint mulai waktu=" . date('c') . "\n";
$pass = 0; $fail = 0;
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }
function adminConn($host, $user, $passEnv, $db) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    return new mysqli($host, $user, (string)getenv($passEnv), $db, 3306);
}
$wg = adminConn($WG_HOST, 'a93_admin_wg', 'A93_ADMIN_WG_PW', 'a93_wg_iso');
$v2 = adminConn($V2_HOST, 'a93_admin_v2', 'A93_ADMIN_V2_PW', 'a93_v2_iso');
function cli($tree, $args, $envPrefix = '', $uid = 1000) { global $ROOT;
    [$rc, $out] = sh('cd ' . escapeshellarg("$ROOT/html")
        . ' && ' . $envPrefix
        . 'setpriv --reuid=' . $uid . ' --regid=1005 --clear-groups --no-new-privs php '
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
function postNotify($billing, $dedupe, $amount, $title, $text, $type = 'payment', $withSecret = true) {
    global $secret, $EXEC_PORT, $NONEXEC, $NONEXEC_PORT;
    $pkg = $billing === 'v2new' ? 'id.co.shopee.pay' : 'com.gojek.gopaymerchant';
    $body = json_encode(['type' => $type, 'device' => 'A93', 'pkg' => $pkg,
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
        'amount' => $amount, 'notif_time' => '2026-12-18 18:00:00']);
    $headers = ["Content-Type: application/json\r\n"];
    if ($withSecret) $headers[] = "X-QRIS-Secret: $secret\r\n";
    if ($billing === 'v2new') {
        return httpRaw($NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php', $body, $headers);
    }
    return httpRaw('127.0.0.1', $EXEC_PORT, '/paylist/notify.php', $body, $headers);
}
$pelSeq = 999991800;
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
function fixtureV2($base, $kode, $status = 'UNPAID') {
    global $pelSeq, $v2; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A93 Test',
        'layanan' => 'A93-Profile', 'email' => "a93-$pel@example.invalid",
        'email2' => "a932-$pel@example.invalid",
        'no_hp' => '6280000000024', 'no_hp2' => '6280000000025',
        'username' => "a93-$pel", 'tagihan' => $base,
        'password' => 'A93-fixture', 'status_pembayaran' => $status,
        'poin' => 7, 'router' => 'A93-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A93-$pel-$kode",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A93 Test',
        'layanan' => 'A93-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fixtureWg($base, $kode) {
    global $pelSeq, $wg; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A93 Test',
        'layanan' => 'A93-Profile', 'email' => "a93-$pel@example.invalid",
        'no_hp' => '6280000000026', 'username' => "a93-$pel", 'tagihan' => $base,
        'password' => 'A93-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A93-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A93-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A93 Test',
        'layanan' => 'A93-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00']);
    try { $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function finV2($pel, $pid) { global $v2;
    $p = q1($v2, "SELECT status FROM proforma WHERE id=$pid");
    $c = q1($v2, "SELECT poin,masa_aktif,status_pembayaran FROM pelanggan WHERE id_pelanggan=$pel");
    $led = q1($v2, "SELECT COUNT(*) n, COALESCE(SUM(tagihan),0) s FROM pemasukan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?', 'pemasukan' => (int)$led['n'],
        'ledger_sum' => (int)$led['s'], 'poin' => (int)($c['poin'] ?? -1),
        'masa' => (int)($c['masa_aktif'] ?? -1), 'pel_status' => $c['status_pembayaran'] ?? '?'];
}
function finWg($pel, $pid) { global $wg;
    $p = q1($wg, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($wg, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    $led = q1($wg, "SELECT COUNT(*) n, COALESCE(SUM(tagihan),0) s FROM pemasukan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?', 'pemasukan' => (int)$led['n'],
        'ledger_sum' => (int)$led['s'], 'poin' => (int)($c['poin'] ?? -1),
        'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function logRow($billing, $dedupe) { global $wg, $v2;
    $db = $billing === 'v2new' ? $v2 : $wg;
    $table = $billing === 'v2new' ? 'qris_notif_log' : 'paylist_log';
    $matched = $billing === 'v2new' ? 'matched_id_proforma' : 'matched_id_payment';
    $st = $db->prepare("SELECT id,amount,match_status,matched_id_pelanggan,$matched AS matched_id,applied_at,apply_note,payload_json FROM $table WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function outboxRows($logId) { global $v2; $out = [];
    $r = $v2->query("SELECT kind,target,status,attempts FROM qris_effect_outbox WHERE source='qris' AND log_id=" . (int)$logId . " ORDER BY kind,target");
    while ($r && ($row = $r->fetch_assoc())) $out[] = $row;
    return $out;
}
function journalCount($kind, $originHash) { global $ROOT;
    $n = 0;
    foreach (file("$ROOT/authority/cross-audit.jsonl") ?: [] as $line) {
        $d = json_decode($line, true);
        if (is_array($d) && ($d['kind'] ?? '') === $kind
            && ($d['origin_hash'] ?? '') === $originHash) $n++;
    }
    return $n;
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
$T_V2 = 'ShopeePay Merchant'; $X_V2 = 'Rp%s diterima di Netter.';
$T_WG = 'GoPay Merchant'; $X_WG = 'Rp%s di Intermedia Network Solution.';

// ---------- setup seed ----------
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
    try { $db->query("INSERT INTO poin_status (status_pembayaran, poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1),('PAID',99) ON DUPLICATE KEY UPDATE poin=VALUES(poin)"); } catch (Throwable $e) {}
}
foreach ([918, 919, 920] as $id) {
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A93','synthetic',NULL,'','',NULL,'A93-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A93','synthetic',NULL,'','','','A93-SEED-$id','logged','{}')");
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
ck('0 setup seed 918/919/920 + poin_status kedua DB iso',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3);


// ---------- audit93 checkpoint integrasi ----------
function journalTail() { global $ROOT;
    $lines = file("$ROOT/authority/cross-audit.jsonl") ?: [];
    $d = json_decode(trim(end($lines)), true);
    return is_array($d) ? $d : [];
}
function journalKinds() { global $ROOT;
    $k = [];
    foreach (file("$ROOT/authority/cross-audit.jsonl") ?: [] as $line) {
        $d = json_decode($line, true);
        if (is_array($d)) $k[] = (string)($d['kind'] ?? '');
    }
    return $k;
}
function reconcile() { return cli('paylist', '--journal-reconcile --actor=Izzudin'); }
function setCfg($fn) { $cfg = cfgRead(); $fn($cfg); cfgWrite($cfg); }
function canon93($v) {
    if (is_array($v)) {
        $isList = array_keys($v) === range(0, count($v) - 1);
        if (!$isList) ksort($v);
        foreach ($v as $k => $x) $v[$k] = canon93($x);
    }
    return $v;
}
// Simulasi crash sesudah journal fsync (+/- anchor) sebelum ack
// sink: append record sah berantai langsung ke journal.
function manualAppend($kind, $withAnchor) { global $ROOT;
    $path = "$ROOT/authority/cross-audit.jsonl";
    $tail = journalTail();
    $cfg = cfgRead();
    $rec = ['kind' => $kind, 'checked_at' => date('Y-m-d H:i:s'),
        'actor' => 'Izzudin', 'actor_role' => 'operator',
        'authority_id' => (string)$cfg['authority_id'],
        'seq' => (int)$tail['seq'] + 1,
        'prev_sha256' => (string)$tail['record_sha256'],
        'note' => 'simulasi crash sebelum ack sink audit93'];
    $rec['record_sha256'] = hash('sha256', $rec['prev_sha256'] . '|'
        . json_encode(canon93($rec), JSON_UNESCAPED_SLASHES));
    file_put_contents($path,
        json_encode($rec, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
    if ($withAnchor) {
        $anchorPath = $path . '.head-anchor.json';
        $a = json_decode((string)file_get_contents($anchorPath), true);
        $a['seq'] = $rec['seq'];
        $a['head_sha256'] = $rec['record_sha256'];
        $a['records'] = $rec['seq'] + 1;
        $a['updated_at'] = date('Y-m-d H:i:s');
        file_put_contents($anchorPath, json_encode($a) . "\n");
        chown($anchorPath, 1000); chgrp($anchorPath, 1005);
        chmod($anchorPath, 0660);
    }
    return $rec;
}

// ===== 1: receipt_check lalu release normal =====
$diagConn = notifyConn($WG_HOST, 'paylist_notify_wg', 'A93_NOTIFY_WG_PW',
    'a93_wg_iso', "$ROOT/authority/ca-wg.pem");
$diagStmt = $diagConn ? $diagConn->prepare("INSERT INTO paylist_log (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status, payload_json) VALUES (?, ?, ?, ?, ?, ?, ?, 'logged', ?) ON DUPLICATE KEY UPDATE id = id") : false;
echo "DIAG prepare notify insert: " . ($diagStmt ? 'ok' : 'gagal')
    . " err=" . ($diagConn ? $diagConn->error : 'conn gagal') . "\n";
if ($diagStmt) $diagStmt->close();
if ($diagConn) $diagConn->close();
[$pel, $pid, $amt] = fixtureV2(150000, 931, 'ISOLIR');
$r = postNotify('warganet', 'A93-H1', $amt, $T_WG, sprintf($X_WG, $fmt($amt)));
$rowH = logRow('warganet', 'A93-H1');
echo 'DIAG rowH=' . json_encode($rowH) . "\n";
ck('1a ingress notify principal wg route-hold durabel nol kredit',
    ($r[0] ?? 0) === 200 && !empty($rowH['id'])
    && finV2($pel, $pid)['pemasukan'] === 0, json_encode($r[1]));
$r2 = postNotify('warganet', 'A93-H1', $amt, $T_WG, sprintf($X_WG, $fmt($amt)));
ck('1b duplikat notify tepat satu baris log',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-H1'") === 1);
$r3 = postNotify('warganet', 'A93-NOSECRET', $amt, $T_WG,
    sprintf($X_WG, $fmt($amt)), 'payment', false);
ck('1c notify tanpa secret 401 nol baris',
    ($r3[0] ?? 0) === 401
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-NOSECRET'") === 0);
$seqBefore = (int)journalTail()['seq'];
[$rc, $out] = sh('cd ' . escapeshellarg("$ROOT/html")
    . ' && setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php paylist/cross_receipt_check.php'
    . ' --actor=Izzudin --evidence=' . escapeshellarg('A93-BUKTI-H1-9301')
    . ' --provider=shopeepay --paid-at=' . escapeshellarg($paidAt)
    . ' --amount=' . $amt . ' --destination-billing=v2new');
$chk = json_decode(trim($out), true);
$tail = journalTail();
ck('1d receipt_check tercheckpoint (tail journal receipt_check seq+1)',
    is_array($chk) && !empty($chk['audit_written'])
    && ($tail['kind'] ?? '') === 'receipt_check'
    && (int)$tail['seq'] === $seqBefore + 1, $out);
$rec = reconcile();
ck('1e reconcile exact tail sink sesudah receipt_check',
    !empty($rec['ok']) && (int)($rec['checkpoint_seq'] ?? -1) === (int)$tail['seq'],
    json_encode($rec));
$ev = 'A93-BUKTI-H1-9301';
$rel = cli('bayarQR', '--handoff-hold-dedupe=A93-H1 --origin-billing=warganet'
    . ' --destination-billing=v2new --payment=' . $pid
    . ' --actor=Izzudin --evidence=' . escapeshellarg($ev)
    . ' --paid-at=' . escapeshellarg($paidAt)
    . ' --target=' . $pel . ' --provider=shopeepay');
$fin = finV2($pel, $pid);
ck('1f release normal sesudah receipt_check applied tepat sekali',
    !empty($rel['applied']) && $fin['status'] === 'PAID'
    && $fin['pemasukan'] === 1 && $fin['ledger_sum'] === 150000
    && $fin['poin'] === 12 && $fin['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($fin));
$rel = cli('bayarQR', '--close-hold --log=' . (int)$rowH['id']
    . ' --origin-billing=warganet --actor=Izzudin --evidence='
    . escapeshellarg($ev) . ' --paid-at=' . escapeshellarg($paidAt)
    . ' --provider=shopeepay');
ck('1g closure hold writer marker sah + tercheckpoint',
    !empty($rel['ok'])
    && strpos((string)logRow('warganet', 'A93-H1')['apply_note'],
        'handoff-closed') !== false, json_encode($rel));
$rec = reconcile();
ck('1h reconcile scan snapshot + checkpoint exact sesudah closure',
    !empty($rec['ok'])
    && (int)($rec['checkpoint_seq'] ?? -1) === (int)journalTail()['seq'],
    json_encode($rec));

// ===== 2: sink mati pre-gate nol append nol kredit =====
[$pel2, $pid2, $amt2] = fixtureV2(160000, 932, 'ISOLIR');
postNotify('warganet', 'A93-H2', $amt2, $T_WG, sprintf($X_WG, $fmt($amt2)));
$seqBefore = (int)journalTail()['seq'];
setCfg(function (&$c) { $c['checkpoint']['url'] = 'http://172.31.0.1:18799'; });
$rel = cli('bayarQR', '--handoff-hold-dedupe=A93-H2 --origin-billing=warganet'
    . ' --destination-billing=v2new --payment=' . $pid2
    . ' --actor=Izzudin --evidence=' . escapeshellarg('A93-BUKTI-H2-9302')
    . ' --paid-at=' . escapeshellarg($paidAt)
    . ' --target=' . $pel2 . ' --provider=shopeepay');
ck('2a sink tak terjangkau BLOCK sebelum reservasi nol kredit journal diam',
    empty($rel['applied']) && finV2($pel2, $pid2)['pemasukan'] === 0
    && (int)journalTail()['seq'] === $seqBefore, json_encode($rel));
setCfg(function (&$c) { $c['checkpoint']['url'] = 'http://172.31.0.1:18793'; });
$rel = cli('bayarQR', '--handoff-hold-dedupe=A93-H2 --origin-billing=warganet'
    . ' --destination-billing=v2new --payment=' . $pid2
    . ' --actor=Izzudin --evidence=' . escapeshellarg('A93-BUKTI-H2-9302')
    . ' --paid-at=' . escapeshellarg($paidAt)
    . ' --target=' . $pel2 . ' --provider=shopeepay');
ck('2b sink pulih release sama applied tepat sekali',
    !empty($rel['applied']) && finV2($pel2, $pid2)['pemasukan'] === 1
    && finV2($pel2, $pid2)['ledger_sum'] === 160000, json_encode($rel));

// ===== 3: suffix tertunda (journal+anchor, sink tertinggal) =====
$finBefore = finV2($pel2, $pid2);
$pend = manualAppend('release_outcome', true);
$rec = reconcile();
ck('3a suffix outcome tertunda reconcile BLOCK checkpoint',
    empty($rec['ok'])
    && ($rec['authority_decision'] ?? '') === 'BLOCK_CHECKPOINT',
    json_encode($rec));
$rel = cli('paylist', '--checkpoint-recover --actor=Izzudin');
ck('3b checkpoint-recover saat enabled ditolak',
    empty($rel['ok']), json_encode($rel));
setCfg(function (&$c) { $c['release_enabled'] = false; });
$rel = cli('paylist', '--checkpoint-recover --actor=Izzudin');
ck('3c recovery disabled dorong suffix outcome pushed1 nol kredit baru',
    !empty($rel['ok']) && (int)($rel['checkpoint_pushed'] ?? -1) === 1
    && finV2($pel2, $pid2) === $finBefore, json_encode($rel));
setCfg(function (&$c) { $c['release_enabled'] = true; });
$rec = reconcile();
ck('3d reconcile exact sesudah recovery suffix',
    !empty($rec['ok'])
    && (int)($rec['checkpoint_seq'] ?? -1) === (int)$pend['seq'],
    json_encode($rec));

// ===== 4: suffix + anchor tertinggal (crash sebelum anchor) =====
$pend2 = manualAppend('receipt_check', false);
$rec = reconcile();
ck('4a anchor+sink tertinggal reconcile BLOCK',
    empty($rec['ok']), json_encode($rec));
setCfg(function (&$c) { $c['release_enabled'] = false; });
$rel = cli('paylist', '--checkpoint-recover --actor=Izzudin');
ck('4b recovery dorong suffix + perbaiki anchor exact',
    !empty($rel['ok']) && (int)($rel['checkpoint_pushed'] ?? -1) === 1
    && ($rel['anchor_status'] ?? '') === 'exact', json_encode($rel));
setCfg(function (&$c) { $c['release_enabled'] = true; });
$rec = reconcile();
ck('4c reconcile exact sesudah anchor repair recovery',
    !empty($rec['ok'])
    && (int)($rec['checkpoint_seq'] ?? -1) === (int)$pend2['seq'],
    json_encode($rec));

// ===== 5: scan legacy 85 + principal/trigger negatif =====
// Baris legacy pra-eksis disimulasikan lewat writer otoritas
// (trigger menolak admin/notify menyisipkan marker).
$wrConn = notifyConn($WG_HOST, 'a93_writer_wg', 'A93_WR_WG_PW',
    'a93_wg_iso', "$ROOT/authority/ca-wg.pem");
$wrConn->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,dedupe_key,match_status,payload_json) VALUES ('A93','synthetic',1000,'','','audit85-handoff:" . str_repeat('a', 64) . "','logged','{}')");
$legacyId = (int)$wrConn->insert_id;
$legacyErr = $wrConn->error;
$wrConn->close();
$rec = reconcile();
ck('5a dedupe audit85-handoff terlihat scan BLOCK legacy (id=' . $legacyId . ' err=' . $legacyErr . ')',
    empty($rec['ok'])
    && strpos((string)($rec['note'] ?? ''), 'legacy 85/86') !== false,
    json_encode($rec));
$wg->query("DELETE FROM paylist_log WHERE id=$legacyId");
$rec = reconcile();
ck('5b inventaris bersih reconcile PASS lagi', !empty($rec['ok']),
    json_encode($rec));

function notifyConn($host, $user, $passEnv, $db, $ca) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = mysqli_init();
    $c->ssl_set(null, null, $ca, null, null);
    $ok = @$c->real_connect($host, $user, (string)getenv($passEnv),
        $db, 3306, null,
        MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
    return $ok ? $c : null;
}
$nc = notifyConn($WG_HOST, 'paylist_notify_wg', 'A93_NOTIFY_WG_PW',
    'a93_wg_iso', "$ROOT/authority/ca-wg.pem");
ck('5c koneksi principal notify wg TLS CURRENT_USER persis',
    $nc !== null
    && (string)(q1($nc, "SELECT CURRENT_USER() cu")['cu'] ?? '')
        !== ''
    && strpos((string)q1($nc, "SELECT CURRENT_USER() cu")['cu'],
        'paylist_notify_wg@') === 0);
$neg = function ($sql) use ($nc) {
    if ($nc === null) return false;
    $ok = @$nc->query($sql);
    return $ok === false;
};
$markerRow = logRow('warganet', 'A93-H1');
ck('5d notify UPDATE amount ditolak grant',
    $neg("UPDATE paylist_log SET amount=1 WHERE id=" . (int)$markerRow['id']));
ck('5e notify DELETE log ditolak grant',
    $neg("DELETE FROM paylist_log WHERE id=" . (int)$markerRow['id']));
ck('5f notify INSERT ops ditolak grant',
    $neg("INSERT INTO paylist_manual_operations (operation_key_hash,account,actor,payment_id,id_pelanggan,state,amount) VALUES ('" . str_repeat('b', 64) . "','warganet','x',1,1,'bound',1)"));
ck('5g notify INSERT marker palsu ditolak trigger',
    $neg("INSERT INTO paylist_log (device,source_pkg,amount,dedupe_key,match_status,payload_json) VALUES ('A93','synthetic',1000,'audit87-handoff:" . str_repeat('c', 64) . "','logged','{}')"));
ck('5h notify ubah apply_note marker sah ditolak trigger',
    $neg("UPDATE paylist_log SET apply_note='diubah' WHERE id=" . (int)$markerRow['id']));
ck('5i notify DDL ditolak',
    $neg("CREATE TABLE a93_evil (id INT)"));
ck('5j notify skema lain ditolak',
    $neg("SELECT COUNT(*) FROM a93_v2_iso.qris_notif_log"));
if ($nc) $nc->close();
$nc2 = notifyConn($V2_HOST, 'qris_notify_v2', 'A93_NOTIFY_V2_PW',
    'a93_v2_iso', "$ROOT/authority/ca-v2.pem");
$neg2 = function ($sql) use ($nc2) {
    if ($nc2 === null) return false;
    return @$nc2->query($sql) === false;
};
ck('5k notify v2 INSERT ops/bindings ditolak grant',
    $nc2 !== null
    && $neg2("INSERT INTO qris_release_operations (operation_key_hash,account,actor,payment_id,id_pelanggan,state,amount) VALUES ('" . str_repeat('d', 64) . "','netter-shopeepay','x',1,1,'bound',1)")
    && $neg2("INSERT INTO qris_evidence_bindings (evidence_key,log_id,target_id,action,bound_by) VALUES ('x',1,'1','resolve','x')"));
if ($nc2) $nc2->close();

// ===== 6: invarian =====
ck('6a invarian 918/919/920 lestari + outbox attempts0',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COALESCE(SUM(attempts),0) n FROM qris_effect_outbox") === 0);
$kinds = journalKinds();
ck('6b seluruh kind journal tercheckpoint berurutan (genesis..receipt_check)',
    ($kinds[0] ?? '') === 'authority_genesis'
    && in_array('receipt_check', $kinds, true)
    && in_array('origin_reservation', $kinds, true)
    && in_array('release_outcome', $kinds, true)
    && in_array('handoff_hold_closed', $kinds, true),
    implode(',', $kinds));
echo "AUDIT93 checkpoint harness PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
