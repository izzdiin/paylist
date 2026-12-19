<?php
// Audit91 composed final singkat — staging iso laptopgrt2 saja.
// Re-audit audit90 poin 3: crash handoff sebelum reservasi
// recoverable reserve-before-handoff, UNKNOWN sesudah commit
// ekonomi + read failure + takeover sekali, helper asli deV2
// poin/masa/ledger/outbox nol dispatch, ingress positif kedua
// billing nominal valid + web pool disjoint least-privilege.
// Produksi tidak disentuh, nol dispatch/pembayaran live.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.27.0.98'; $V2_HOST = '172.27.0.99';
$NONEXEC = '172.27.0.101';
$EXEC_PORT = 18497; $NONEXEC_PORT = 18498;
$ROOT = '/srv/a91c';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$secret = (string)(getenv('A91C_NOTIFY_SECRET') ?: '');
if ($secret === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT91 composed mulai waktu=" . date('c') . "\n";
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
$wg = adminConn($WG_HOST, 'a91c_admin_wg', 'A91C_ADMIN_WG_PW', 'a91c_wg_iso');
$v2 = adminConn($V2_HOST, 'a91c_admin_v2', 'A91C_ADMIN_V2_PW', 'a91c_v2_iso');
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
    $body = json_encode(['type' => $type, 'device' => 'A91C', 'pkg' => $pkg,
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
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A91C Test',
        'layanan' => 'A91C-Profile', 'email' => "a91c-$pel@example.invalid",
        'email2' => "a91c2-$pel@example.invalid",
        'no_hp' => '6280000000024', 'no_hp2' => '6280000000025',
        'username' => "a91c-$pel", 'tagihan' => $base,
        'password' => 'A91C-fixture', 'status_pembayaran' => $status,
        'poin' => 7, 'router' => 'A91C-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A91C-$pel-$kode",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A91C Test',
        'layanan' => 'A91C-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fixtureWg($base, $kode) {
    global $pelSeq, $wg; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A91C Test',
        'layanan' => 'A91C-Profile', 'email' => "a91c-$pel@example.invalid",
        'no_hp' => '6280000000026', 'username' => "a91c-$pel", 'tagihan' => $base,
        'password' => 'A91C-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A91C-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A91C-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A91C Test',
        'layanan' => 'A91C-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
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
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A91C','synthetic',NULL,'','',NULL,'A91C-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A91C','synthetic',NULL,'','','','A91C-SEED-$id','logged','{}')");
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

// ---------- 1 ingress positif kedua billing (web uid disjoint) ----------
[$pelW1, $pidW1, $amtW1] = fixtureWg(140000, 911);
$r = postNotify('warganet', 'A91C-WG1', $amtW1, $T_WG, sprintf($X_WG, $fmt($amtW1)));
$rowW1 = logRow('warganet', 'A91C-WG1'); $fW1 = finWg($pelW1, $pidW1);
ck('1a ingress wg nominal positif valid: ambiguous durabel nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($rowW1['amount'] ?? 0) === $amtW1 && empty($rowW1['applied_at'])
    && $fW1['status'] === 'UNPAID' && $fW1['pemasukan'] === 0,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowW1));
$r = postNotify('warganet', 'A91C-WG1', $amtW1, $T_WG, sprintf($X_WG, $fmt($amtW1)));
ck('1b duplikat ingress wg tepat 1 baris antrean',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A91C-WG1'") === 1
    && finWg($pelW1, $pidW1) === $fW1, json_encode($r[1]));
[$pelV1, $pidV1, $amtV1] = fixtureV2(145000, 912, 'UNPAID');
$r = postNotify('v2new', 'A91C-V21', $amtV1, $T_V2, sprintf($X_V2, $fmt($amtV1)));
$rowV1 = logRow('v2new', 'A91C-V21'); $fV1 = finV2($pelV1, $pidV1);
ck('1c ingress v2 nominal positif valid: ambiguous durabel nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($rowV1['amount'] ?? 0) === $amtV1 && empty($rowV1['applied_at'])
    && $fV1['status'] === 'UNPAID' && $fV1['pemasukan'] === 0 && $fV1['poin'] === 7,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('v2new', 'A91C-V21', $amtV1, $T_V2, sprintf($X_V2, $fmt($amtV1)));
ck('1d duplikat ingress v2 tepat 1 baris antrean',
    qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A91C-V21'") === 1
    && finV2($pelV1, $pidV1) === $fV1, json_encode($r[1]));
$r1 = postNotify('warganet', 'A91C-HB-WG', null, '', '', 'heartbeat');
$r2 = postNotify('v2new', 'A91C-HB-V2', null, '', '', 'heartbeat');
ck('1e heartbeat kedua billing logged',
    $r1[0] === 200 && ($r1[1]['match']['status'] ?? '') === 'logged'
    && $r2[0] === 200 && ($r2[1]['match']['status'] ?? '') === 'logged',
    json_encode([$r1[1], $r2[1]]));
$r = postNotify('v2new', 'A91C-NOSECRET', $amtV1, $T_V2, sprintf($X_V2, $fmt($amtV1)), 'payment', false);
ck('1f ingress tanpa secret ditolak 401 nol baris baru',
    $r[0] === 401 && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A91C-NOSECRET'") === 0,
    'http=' . $r[0] . ' ' . $r[2]);

// ---------- 2 web pool disjoint + least privilege ----------
[$rcW, $outW] = sh('setpriv --reuid=1002 --regid=1006 --clear-groups --no-new-privs sh -c '
    . escapeshellarg('cat ' . $CFG_PATH . ' ' . $ROOT . '/authority/cross-audit.jsonl '
        . $ROOT . '/authority/release.lock ' . $ROOT . '/authority/ca-v2.pem 2>&1; '
        . 'ls ' . $ROOT . '/authority 2>&1; '
        . 'touch ' . $ROOT . '/html/paylist/probe-web-write 2>&1; '
        . 'id'));
ck('2a uid web tidak bisa baca config/journal/lock/CA, list authority, tulis source',
    strpos($outW, 'uid=1002') !== false
    && substr_count(strtolower($outW), 'permission denied') >= 3
    && !file_exists("$ROOT/html/paylist/probe-web-write"), $outW);
$relWeb = cli('bayarQR', relArgs((int)$rowV1['id'], $pidV1, $pelV1,
    'A91C-BUKTI-WEB-9101', '--destination-billing=v2new'), '', 1002);
ck('2b CLI release dari uid web ditolak nol kredit',
    empty($relWeb['applied']) && finV2($pelV1, $pidV1) === $fV1,
    json_encode($relWeb));
mysqli_report(MYSQLI_REPORT_OFF);
$webV2 = new mysqli($V2_HOST, 'a91c_web_v2', (string)getenv('A91C_WEB_V2_PW'), 'a91c_v2_iso');
$webWg = new mysqli($WG_HOST, 'a91c_web_wg', (string)getenv('A91C_WEB_WG_PW'), 'a91c_wg_iso');
$crossOk = false; $opsOk = false;
if (!$webV2->connect_error) {
    $crossOk = $webV2->query("SELECT COUNT(*) FROM a91c_wg_iso.paylist_log") === false;
    $opsOk = $webV2->query("INSERT INTO qris_release_operations (account,operation_key_hash,actor,payment_id,id_pelanggan) VALUES ('x','" . str_repeat('a', 64) . "','x',1,1)") === false;
}
$grants = '';
if (!$webV2->connect_error) {
    $gr = $webV2->query('SHOW GRANTS FOR CURRENT_USER()');
    while ($gr && ($g = $gr->fetch_array())) $grants .= $g[0] . '; ';
}
ck('2c user DB web v2: tanpa akses skema wg, tanpa tulis tabel operasi release, tanpa DELETE/ALL',
    !$webV2->connect_error && $crossOk && $opsOk
    && stripos($grants, 'DELETE') === false && stripos($grants, 'ALL PRIVILEGES') === false
    && stripos($grants, 'a91c_writer') === false, $grants);
ck('2d user DB web wg terhubung skema sendiri saja',
    !$webWg->connect_error
    && $webWg->query("SELECT COUNT(*) FROM a91c_v2_iso.qris_notif_log") === false);

// ---------- 3 handoff crash reserve-before-handoff + helper asli ----------
[$pelH, $pidH, $amtH] = fixtureV2(150000, 913, 'ISOLIR');
$r = postNotify('warganet', 'A91C-H1', $amtH, $T_WG, sprintf($X_WG, $fmt($amtH)));
$rowH = logRow('warganet', 'A91C-H1'); $fH0 = finV2($pelH, $pidH);
$originHashH = hash('sha256', 'warganet|' . (int)$rowH['id'] . '|A91C-H1');
$handoffArgs = '--handoff-hold-dedupe=A91C-H1 --origin-billing=warganet'
    . ' --destination-billing=v2new --payment=' . $pidH
    . ' --actor=Izzudin --evidence=' . escapeshellarg('A91C-BUKTI-H1-9102')
    . ' --paid-at=' . escapeshellarg($paidAt)
    . ' --target=' . escapeshellarg((string)$pelH) . ' --provider=shopeepay';
ck('3a origin wg route-hold nominal v2 durabel nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && !empty($rowH['id'])
    && $fH0['status'] === 'UNPAID' && $fH0['pemasukan'] === 0, json_encode($r[1]) . ' row=' . json_encode($rowH));
$cfg = cfgRead(); $cfg['allow_fault_injection'] = true; cfgWrite($cfg);
$rel = cli('bayarQR', $handoffArgs, 'PAYLIST_AUDIT91_CRASH=before_reservation ');
ck('3b crash SIGKILL sebelum reservasi: nol log tujuan, nol reservasi, nol kredit',
    ($rel['_rc'] ?? 0) === 137
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='audit87-handoff:$originHashH'") === 0
    && journalCount('origin_reservation', $originHashH) === 0
    && finV2($pelH, $pidH) === $fH0, 'rc=' . ($rel['_rc'] ?? '?') . ' ' . $rel['_raw']);
$rel = cli('bayarQR', $handoffArgs, 'PAYLIST_AUDIT91_CRASH=after_reservation_before_handoff ');
ck('3c crash SIGKILL sesudah reservasi sebelum insert: reservasi 1, log tujuan 0, nol kredit',
    ($rel['_rc'] ?? 0) === 137
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='audit87-handoff:$originHashH'") === 0
    && journalCount('origin_reservation', $originHashH) === 1
    && finV2($pelH, $pidH) === $fH0, 'rc=' . ($rel['_rc'] ?? '?') . ' ' . $rel['_raw']);
$cfg = cfgRead(); $cfg['allow_fault_injection'] = false; cfgWrite($cfg);
$rel = cli('bayarQR', $handoffArgs);
$fH = finV2($pelH, $pidH);
$rowDestH = logRow('v2new', 'audit87-handoff:' . $originHashH);
$obH = $rowDestH ? outboxRows((int)$rowDestH['id']) : [];
$obKinds = array_map(fn($x) => $x['kind'] . ':' . $x['target'] . ':' . $x['status'], $obH);
sort($obKinds);
ck('3d retry tuple identik recoverable: applied tepat sekali PAID ledger1x150rb masa5->35',
    !empty($rel['applied']) && $fH['status'] === 'PAID' && $fH['pemasukan'] === 1
    && $fH['ledger_sum'] === 150000 && $fH['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($fH));
ck('3e poin helper asli ISOLIR +5 (7->12, bukan stub) + outbox kontak asli 4 pending nol dispatch',
    $fH['poin'] === 12 && count($obH) === 4
    && in_array("email:a91c-$pelH@example.invalid:pending", $obKinds, true)
    && in_array("email:a91c2-$pelH@example.invalid:pending", $obKinds, true)
    && in_array('wa:6280000000024:pending', $obKinds, true)
    && in_array('wa:6280000000025:pending', $obKinds, true)
    && array_sum(array_map(fn($x) => (int)$x['attempts'], $obH)) === 0,
    'poin=' . $fH['poin'] . ' outbox=' . json_encode($obKinds));
$rel = cli('bayarQR', $handoffArgs);
ck('3f retry handoff sesudah settle idempoten nol kredit kedua',
    finV2($pelH, $pidH) === $fH
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='audit87-handoff:$originHashH'") === 1,
    json_encode($rel));
$closeArgs = '--close-hold --log=' . (int)$rowH['id']
    . ' --origin-billing=warganet --actor=Izzudin'
    . ' --evidence=' . escapeshellarg('A91C-BUKTI-H1-9102')
    . ' --paid-at=' . escapeshellarg($paidAt) . ' --provider=shopeepay';
$rel = cli('bayarQR', $closeArgs);
$rowHb = logRow('warganet', 'A91C-H1');
ck('3g closure origin wg tanpa replay, applied_at origin tetap null',
    !empty($rel['ok']) && empty($rowHb['applied_at'])
    && strpos((string)$rowHb['apply_note'], 'handoff-closed') !== false
    && finV2($pelH, $pidH) === $fH, json_encode($rel));

// ---------- 4 UNKNOWN sesudah commit ekonomi + takeover sekali ----------
[$pelU, $pidU, $amtU] = fixtureV2(180000, 914, 'UNPAID');
postNotify('v2new', 'A91C-U1', $amtU, $T_V2, sprintf($X_V2, $fmt($amtU)));
$rowU = logRow('v2new', 'A91C-U1');
$cfg = cfgRead(); $cfg['allow_fault_injection'] = true; $cfg['active_role'] = 'operator'; cfgWrite($cfg);
$rel = cli('bayarQR', relArgs((int)$rowU['id'], $pidU, $pelU,
    'A91C-BUKTI-U1-9103', '--destination-billing=v2new'),
    'PAYLIST_AUDIT87_INJECT=ack_lost:2 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
$fU = finV2($pelU, $pidU);
$obU = outboxRows((int)$rowU['id']);
ck('4a ack hilang sesudah commit EKONOMI + baca rekonsiliasi gagal: applied=null UNKNOWN',
    array_key_exists('applied', $rel) && $rel['applied'] === null
    && ($rel['commit_status'] ?? '') === 'UNKNOWN', json_encode($rel));
ck('4b ekonomi ternyata commit tepat sekali: PAID ledger1x180rb poin UNPAID+10 masa35 outbox4 pending',
    $fU['status'] === 'PAID' && $fU['pemasukan'] === 1 && $fU['ledger_sum'] === 180000
    && $fU['poin'] === 17 && $fU['masa'] === 35 && count($obU) === 4
    && array_sum(array_map(fn($x) => (int)$x['attempts'], $obU)) === 0,
    'fin=' . json_encode($fU) . ' outbox=' . count($obU));
$cfg = cfgRead(); $cfg['allow_fault_injection'] = false; $cfg['active_role'] = 'backup'; cfgWrite($cfg);
$relBad = cli('bayarQR', relArgs((int)$rowU['id'], $pidU, $pelU,
    'A91C-BUKTI-U1-9103', '--destination-billing=v2new', 'shopeepay', 'Ridwan'), '', 1000);
ck('4c backup Ridwan uid operator BLOCK_ACTOR nol efek',
    empty($relBad['applied'])
    && ($relBad['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && finV2($pelU, $pidU) === $fU, json_encode($relBad));
$rel = cli('bayarQR', relArgs((int)$rowU['id'], $pidU, $pelU,
    'A91C-BUKTI-U1-9103', '--destination-billing=v2new', 'shopeepay', 'Ridwan'), '', 1001);
$opU = q1($v2, "SELECT actor,state,amount FROM qris_release_operations WHERE payment_id=$pidU");
ck('4d takeover backup tuple identik sekali: aktor asli Izzudin, acting Ridwan, nol kredit kedua',
    !empty($rel['ok']) && !empty($rel['takeover'])
    && ($rel['original_actor'] ?? '') === 'Izzudin'
    && ($rel['acting_actor'] ?? '') === 'Ridwan'
    && finV2($pelU, $pidU) === $fU
    && ($opU['actor'] ?? '') === 'Izzudin' && ($opU['state'] ?? '') === 'settled',
    json_encode($rel) . ' op=' . json_encode($opU));
$rel = cli('bayarQR', relArgs((int)$rowU['id'], $pidU, $pelU,
    'A91C-BUKTI-LAIN-9104', '--destination-billing=v2new', 'shopeepay', 'Ridwan'), '', 1001);
ck('4e evidence berbeda sesudah UNKNOWN/takeover ditolak nol kredit kedua',
    empty($rel['applied']) && finV2($pelU, $pidU) === $fU, json_encode($rel));
$cfg = cfgRead(); $cfg['active_role'] = 'operator'; cfgWrite($cfg);

// ---------- 5 direct kedua tree + handoff arah sebaliknya ----------
$rel = cli('bayarQR', relArgs((int)$rowV1['id'], $pidV1, $pelV1,
    'A91C-BUKTI-V21-9105', '--destination-billing=v2new'));
$fV1b = finV2($pelV1, $pidV1);
ck('5a direct v2 via CLI bayarQR di eksekutor wg: PAID ledger1 poin+10 masa35',
    !empty($rel['applied']) && $fV1b['status'] === 'PAID' && $fV1b['pemasukan'] === 1
    && $fV1b['ledger_sum'] === 145000 && $fV1b['poin'] === 17 && $fV1b['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($fV1b));
$rel = cli('paylist', relArgs((int)$rowW1['id'], $pidW1, $pelW1,
    'A91C-BUKTI-WG1-9106', '', 'gopay'));
$fW1b = finWg($pelW1, $pidW1);
ck('5b direct wg via CLI paylist: PAID ledger1 masa35 tepat sekali',
    !empty($rel['applied']) && $fW1b['status'] === 'PAID' && $fW1b['pemasukan'] === 1
    && $fW1b['ledger_sum'] === 140000 && $fW1b['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($fW1b));
[$pelH2, $pidH2, $amtH2] = fixtureWg(160000, 915);
$r = postNotify('v2new', 'A91C-H2', $amtH2, $T_V2, sprintf($X_V2, $fmt($amtH2)));
$rowH2 = logRow('v2new', 'A91C-H2');
$handoff2 = '--handoff-hold-dedupe=A91C-H2 --origin-billing=v2new'
    . ' --destination-billing=warganet --payment=' . $pidH2
    . ' --actor=Izzudin --evidence=' . escapeshellarg('A91C-BUKTI-H2-9107')
    . ' --paid-at=' . escapeshellarg($paidAt)
    . ' --target=' . escapeshellarg((string)$pelH2) . ' --provider=gopay';
$rel = cli('paylist', $handoff2);
$fH2 = finWg($pelH2, $pidH2);
ck('5c handoff v2->wg via CLI paylist settle tepat sekali',
    !empty($rel['applied']) && $fH2['status'] === 'PAID' && $fH2['pemasukan'] === 1
    && $fH2['ledger_sum'] === 160000 && $fH2['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($fH2));
$close2 = '--close-hold --log=' . (int)$rowH2['id']
    . ' --origin-billing=v2new --actor=Izzudin'
    . ' --evidence=' . escapeshellarg('A91C-BUKTI-H2-9107')
    . ' --paid-at=' . escapeshellarg($paidAt) . ' --provider=gopay';
$rel = cli('paylist', $close2);
ck('5d closure origin v2 tanpa replay',
    !empty($rel['ok']) && empty(logRow('v2new', 'A91C-H2')['applied_at'])
    && finWg($pelH2, $pidH2) === $fH2, json_encode($rel));

// ---------- 6 scan/reconcile record asli + invarian ----------
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('6a journal-reconcile scan record asli kedua billing PASS',
    !empty($rel['ok']), json_encode($rel));
ck('6b invarian 918/919/920 lestari + outbox total attempts 0 (nol dispatch)',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COALESCE(SUM(attempts),0) n FROM qris_effect_outbox") === 0);
echo "AUDIT91 composed harness PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
