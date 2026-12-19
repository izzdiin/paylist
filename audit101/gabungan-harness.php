<?php
// Audit95-D gabungan final: basis audit93 + trigger/
// principal/authority/sink audit94, + E1-E5 — staging iso laptopgrt2 saja.
// Basis composed harness audit91 (fixture/ingress/setup sama),
// butir terarah saja. Produksi tidak disentuh, nol dispatch.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.32.0.98'; $V2_HOST = '172.32.0.99';
$NONEXEC = '172.32.0.101';
$EXEC_PORT = 18717; $NONEXEC_PORT = 18718;
$ROOT = '/srv/a101c';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$secret = (string)(getenv('A101C_NOTIFY_SECRET') ?: '');
if ($secret === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT95 gabungan mulai waktu=" . date('c') . "\n";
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
$wg = adminConn($WG_HOST, 'a101c_admin_wg', 'A101C_ADMIN_WG_PW', 'a101c_wg_iso');
$v2 = adminConn($V2_HOST, 'a101c_admin_v2', 'A101C_ADMIN_V2_PW', 'a101c_v2_iso');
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
    $body = json_encode(['type' => $type, 'device' => 'A101C', 'pkg' => $pkg,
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
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A101C Test',
        'layanan' => 'A101C-Profile', 'email' => "a101c-$pel@example.invalid",
        'email2' => "a101c2-$pel@example.invalid",
        'no_hp' => '6280000000024', 'no_hp2' => '6280000000025',
        'username' => "a101c-$pel", 'tagihan' => $base,
        'password' => 'A101C-fixture', 'status_pembayaran' => $status,
        'poin' => 7, 'router' => 'A101C-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A101C-$pel-$kode",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A101C Test',
        'layanan' => 'A101C-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fixtureWg($base, $kode) {
    global $pelSeq, $wg; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A101C Test',
        'layanan' => 'A101C-Profile', 'email' => "a101c-$pel@example.invalid",
        'no_hp' => '6280000000026', 'username' => "a101c-$pel", 'tagihan' => $base,
        'password' => 'A101C-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A101C-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A101C-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A101C Test',
        'layanan' => 'A101C-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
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
function outboxRowsWg($logId) { global $wg; $out = [];
    $r = $wg->query("SELECT kind,status,attempts FROM paylist_effect_outbox WHERE log_id=" . (int)$logId . " ORDER BY kind");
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
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A101C','synthetic',NULL,'','',NULL,'A101C-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A101C','synthetic',NULL,'','','','A101C-SEED-$id','logged','{}')");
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


// ---------- audit92 takeover deferred handoff ----------
// Butir1 re-audit audit91: crash sesudah reservasi sebelum
// log handoff tujuan terbuat, switch backup Ridwan, retry
// tuple identik dua arah aktor + dua arah billing, tuple DB
// aktor asli Izzudin acting backup, tepat sekali, closure +
// journal-reconcile. Release iso saja, nol dispatch.
function setRole($role, $fault = false) {
    $cfg = cfgRead(); $cfg['active_role'] = $role;
    $cfg['allow_fault_injection'] = $fault; cfgWrite($cfg);
}
function handoffArgs($dedupe, $origin, $dest, $pid, $pel, $actor, $evidence, $provider) {
    global $paidAt;
    return '--handoff-hold-dedupe=' . $dedupe . ' --origin-billing=' . $origin
        . ' --destination-billing=' . $dest . ' --payment=' . (int)$pid
        . ' --actor=' . $actor . ' --evidence=' . escapeshellarg($evidence)
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$pel) . ' --provider=' . $provider;
}
function closeArgs($logId, $origin, $actor, $evidence, $provider) {
    global $paidAt;
    return '--close-hold --log=' . (int)$logId . ' --origin-billing=' . $origin
        . ' --actor=' . $actor . ' --evidence=' . escapeshellarg($evidence)
        . ' --paid-at=' . escapeshellarg($paidAt) . ' --provider=' . $provider;
}
function opRow($db, $table, $pid) {
    return q1($db, "SELECT actor,state,amount,result_json FROM $table WHERE payment_id=" . (int)$pid);
}
function tupleActor($op) {
    $doc = json_decode((string)($op['result_json'] ?? ''), true);
    return is_array($doc) ? (string)($doc['tuple']['actor'] ?? '') : '';
}


// ===== W: ingress valid WG + UNKNOWN commit ekonomi + backup =====
// Gabungan audit95: paylist_apply WG 23e5c561 di tree yang sama
// dengan authority takeover+scan. Kriteria re-audit 7842318680
// butir 2: WG regular UNKNOWN + backup, ingress valid.
[$pelU, $pidU, $amtU] = fixtureWg(170000, 953);
$rBad = postNotify('warganet', 'A101C-BADSECRET', $amtU, $T_WG,
    sprintf($X_WG, $fmt($amtU)), 'payment', false);
ck('W0 ingress tanpa secret 401 nol baris nol kredit',
    $rBad[0] === 401
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A101C-BADSECRET'") === 0
    && finWg($pelU, $pidU)['pemasukan'] === 0,
    'http=' . $rBad[0] . ' ' . json_encode($rBad[1]));
$r = postNotify('warganet', 'A101C-U1', $amtU, $T_WG, sprintf($X_WG, $fmt($amtU)));
$rowU = logRow('warganet', 'A101C-U1'); $fU0 = finWg($pelU, $pidU);
ck('W1 ingress wg valid: 200 ambiguous durabel nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($rowU['amount'] ?? 0) === $amtU && empty($rowU['applied_at'])
    && $fU0['status'] === 'UNPAID' && $fU0['pemasukan'] === 0 && $fU0['poin'] === 7,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('warganet', 'A101C-U1', $amtU, $T_WG, sprintf($X_WG, $fmt($amtU)));
ck('W2 duplikat ingress wg tepat 1 baris, ekonomi tak berubah',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A101C-U1'") === 1
    && finWg($pelU, $pidU) === $fU0, json_encode($r[1]));
setRole('operator', true);
$rel = cli('paylist', relArgs((int)$rowU['id'], $pidU, $pelU,
    'A101C-BUKTI-U1-9501', '', 'gopay', 'Izzudin'),
    'PAYLIST_AUDIT87_INJECT=ack_lost:2 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
$fU = finWg($pelU, $pidU); $obU = outboxRowsWg((int)$rowU['id']);
$obKinds = array_map(fn($x) => $x['kind'] . ':' . $x['status'], $obU); sort($obKinds);
ck('W3 ack hilang sesudah commit EKONOMI wg + baca rekonsiliasi gagal: applied=null UNKNOWN',
    array_key_exists('applied', $rel) && $rel['applied'] === null
    && ($rel['commit_status'] ?? '') === 'UNKNOWN'
    && ($rel['authority_decision'] ?? '') === 'UNKNOWN_COMMIT',
    json_encode($rel));
ck('W4 ekonomi commit tepat sekali: PAID ledger1x170rb poin7->17 masa5->35 outbox pending attempts0',
    $fU['status'] === 'PAID' && $fU['pemasukan'] === 1 && $fU['ledger_sum'] === 170000
    && $fU['poin'] === 17 && $fU['masa'] === 35
    && $obKinds === ['mikrotik:pending', 'wa:pending']
    && array_sum(array_map(fn($x) => (int)$x['attempts'], $obU)) === 0,
    'fin=' . json_encode($fU) . ' outbox=' . json_encode($obU));
setRole('backup', false);
$relBad = cli('paylist', relArgs((int)$rowU['id'], $pidU, $pelU,
    'A101C-BUKTI-U1-9501', '', 'gopay', 'Ridwan'), '', 1000);
ck('W5 backup Ridwan uid operator BLOCK_ACTOR nol efek',
    empty($relBad['applied'])
    && ($relBad['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && finWg($pelU, $pidU) === $fU, json_encode($relBad));
$rel = cli('paylist', relArgs((int)$rowU['id'], $pidU, $pelU,
    'A101C-BUKTI-U1-9501', '', 'gopay', 'Ridwan'), '', 1001);
$opU = opRow($wg, 'paylist_manual_operations', $pidU);
ck('W6 takeover backup tuple identik: aktor asli Izzudin acting Ridwan nol kredit kedua',
    !empty($rel['ok']) && !empty($rel['takeover'])
    && ($rel['original_actor'] ?? '') === 'Izzudin'
    && ($rel['acting_actor'] ?? '') === 'Ridwan'
    && finWg($pelU, $pidU) === $fU && outboxRowsWg((int)$rowU['id']) === $obU
    && ($opU['actor'] ?? '') === 'Izzudin' && ($opU['state'] ?? '') === 'settled',
    json_encode($rel) . ' op=' . json_encode($opU));
$rel = cli('paylist', relArgs((int)$rowU['id'], $pidU, $pelU,
    'A101C-BUKTI-LAIN-9502', '', 'gopay', 'Ridwan'), '', 1001);
ck('W7 evidence berbeda sesudah UNKNOWN/takeover ditolak nol kredit kedua',
    empty($rel['applied']) && finWg($pelU, $pidU) === $fU, json_encode($rel));
setRole('operator', false);

// ===== A: wg -> v2 (tree bayarQR) =====
[$pelH, $pidH, $amtH] = fixtureV2(150000, 951, 'ISOLIR');
$r = postNotify('warganet', 'A101C-H1', $amtH, $T_WG, sprintf($X_WG, $fmt($amtH)));
$rowH = logRow('warganet', 'A101C-H1'); $fH0 = finV2($pelH, $pidH);
$originHashH = hash('sha256', 'warganet|' . (int)$rowH['id'] . '|A101C-H1');
$evH = 'A101C-BUKTI-H1-9501';
ck('A0 origin wg route-hold nominal v2 durabel nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && !empty($rowH['id'])
    && $fH0['status'] === 'UNPAID' && $fH0['pemasukan'] === 0 && $fH0['poin'] === 7 && $fH0['masa'] === 5,
    json_encode($r[1]) . ' row=' . json_encode($rowH));
setRole('operator', true);
$rel = cli('bayarQR', handoffArgs('A101C-H1', 'warganet', 'v2new', $pidH, $pelH, 'Izzudin', $evH, 'shopeepay'),
    'PAYLIST_AUDIT91_CRASH=after_reservation_before_handoff ');
ck('A1 crash SIGKILL Izzudin sesudah reservasi sebelum handoff: reservasi1 log tujuan0 nol kredit',
    ($rel['_rc'] ?? 0) === 137
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='audit87-handoff:$originHashH'") === 0
    && journalCount('origin_reservation', $originHashH) === 1
    && finV2($pelH, $pidH) === $fH0, 'rc=' . ($rel['_rc'] ?? '?') . ' ' . $rel['_raw']);
setRole('backup', false);
$rel = cli('bayarQR', handoffArgs('A101C-H1', 'warganet', 'v2new', $pidH, $pelH, 'Ridwan', $evH, 'shopeepay'), '', 1001);
$fH = finV2($pelH, $pidH);
$rowDestH = logRow('v2new', 'audit87-handoff:' . $originHashH);
$opH = opRow($v2, 'qris_release_operations', $pidH);
$obH = $rowDestH ? outboxRows((int)$rowDestH['id']) : [];
ck('A2 switch Ridwan retry tuple identik: applied tepat sekali PAID ledger1x150rb poin7->12 masa5->35',
    !empty($rel['applied']) && !empty($rel['takeover'])
    && ($rel['original_actor'] ?? '') === 'Izzudin' && ($rel['acting_actor'] ?? '') === 'Ridwan'
    && (int)($rel['handoff_local_log_id'] ?? 0) > 0
    && (int)($rel['handoff_local_log_id'] ?? 0) === (int)($rowDestH['id'] ?? -1)
    && $fH['status'] === 'PAID' && $fH['pemasukan'] === 1 && $fH['ledger_sum'] === 150000
    && $fH['poin'] === 12 && $fH['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($fH));
ck('A3 tuple DB aktor asli Izzudin settled (bukan acting Ridwan) + outbox4 pending nol dispatch',
    ($opH['actor'] ?? '') === 'Izzudin' && tupleActor($opH) === 'Izzudin'
    && ($opH['state'] ?? '') === 'settled' && count($obH) === 4
    && array_sum(array_map(fn($x) => (int)$x['attempts'], $obH)) === 0
    && journalCount('origin_takeover', $originHashH) === 1,
    'op=' . json_encode($opH) . ' outbox=' . count($obH));
$rel = cli('bayarQR', handoffArgs('A101C-H1', 'warganet', 'v2new', $pidH, $pelH, 'Ridwan', $evH, 'shopeepay'), '', 1001);
ck('A4 retry Ridwan handoff sudah terbuat sesudah commit ekonomi: idempoten nol kredit kedua',
    !empty($rel['ok']) && finV2($pelH, $pidH) === $fH
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='audit87-handoff:$originHashH'") === 1
    && (opRow($v2, 'qris_release_operations', $pidH)['actor'] ?? '') === 'Izzudin',
    json_encode($rel));
setRole('operator', false);
$rel = cli('bayarQR', handoffArgs('A101C-H1', 'warganet', 'v2new', $pidH, $pelH, 'Izzudin', $evH, 'shopeepay'));
ck('A5 retry arah sebaliknya Izzudin tuple identik: idempoten nol kredit kedua',
    !empty($rel['ok']) && empty($rel['takeover']) && finV2($pelH, $pidH) === $fH
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='audit87-handoff:$originHashH'") === 1,
    json_encode($rel));
setRole('backup', false);
$rel = cli('bayarQR', handoffArgs('A101C-H1', 'warganet', 'v2new', $pidH, $pelH, 'Ridwan', 'A101C-BUKTI-LAIN-9502', 'shopeepay'), '', 1001);
ck('A6 evidence berbeda Ridwan ditolak nol kredit kedua',
    empty($rel['applied']) && finV2($pelH, $pidH) === $fH, json_encode($rel));
$rel = cli('bayarQR', closeArgs((int)$rowH['id'], 'warganet', 'Ridwan', $evH, 'shopeepay'), '', 1001);
$rowHb = logRow('warganet', 'A101C-H1');
ck('A7 closure origin oleh backup Ridwan tanpa replay, applied_at origin null',
    !empty($rel['ok']) && !empty($rel['takeover'])
    && ($rel['original_actor'] ?? '') === 'Izzudin' && ($rel['acting_actor'] ?? '') === 'Ridwan'
    && empty($rowHb['applied_at'])
    && strpos((string)$rowHb['apply_note'], 'handoff-closed') !== false
    && finV2($pelH, $pidH) === $fH, json_encode($rel));
setRole('operator', false);
$rel = cli('bayarQR', closeArgs((int)$rowH['id'], 'warganet', 'Izzudin', $evH, 'shopeepay'));
ck('A8 closure retry Izzudin idempoten nol efek kedua',
    !empty($rel['ok']) && finV2($pelH, $pidH) === $fH, json_encode($rel));

// ===== B: v2 -> wg (tree paylist) =====
[$pelH2, $pidH2, $amtH2] = fixtureWg(160000, 952);
$r = postNotify('v2new', 'A101C-H2', $amtH2, $T_V2, sprintf($X_V2, $fmt($amtH2)));
$rowH2 = logRow('v2new', 'A101C-H2'); $fH20 = finWg($pelH2, $pidH2);
$originHashH2 = hash('sha256', 'v2new|' . (int)$rowH2['id'] . '|A101C-H2');
$evH2 = 'A101C-BUKTI-H2-9503';
ck('B0 origin v2 route-hold nominal wg durabel nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && !empty($rowH2['id'])
    && $fH20['status'] === 'UNPAID' && $fH20['pemasukan'] === 0 && $fH20['poin'] === 7 && $fH20['masa'] === 5,
    json_encode($r[1]) . ' row=' . json_encode($rowH2));
setRole('operator', true);
$rel = cli('paylist', handoffArgs('A101C-H2', 'v2new', 'warganet', $pidH2, $pelH2, 'Izzudin', $evH2, 'gopay'),
    'PAYLIST_AUDIT91_CRASH=after_reservation_before_handoff ');
ck('B1 crash SIGKILL Izzudin sesudah reservasi sebelum handoff: reservasi1 log tujuan0 nol kredit',
    ($rel['_rc'] ?? 0) === 137
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='audit87-handoff:$originHashH2'") === 0
    && journalCount('origin_reservation', $originHashH2) === 1
    && finWg($pelH2, $pidH2) === $fH20, 'rc=' . ($rel['_rc'] ?? '?') . ' ' . $rel['_raw']);
setRole('backup', false);
$rel = cli('paylist', handoffArgs('A101C-H2', 'v2new', 'warganet', $pidH2, $pelH2, 'Ridwan', $evH2, 'gopay'), '', 1001);
$fH2 = finWg($pelH2, $pidH2);
$rowDestH2 = logRow('warganet', 'audit87-handoff:' . $originHashH2);
$opH2 = opRow($wg, 'paylist_manual_operations', $pidH2);
ck('B2 switch Ridwan retry tuple identik: applied tepat sekali PAID ledger1x160rb poin7->17 masa5->35',
    !empty($rel['applied']) && !empty($rel['takeover'])
    && ($rel['original_actor'] ?? '') === 'Izzudin' && ($rel['acting_actor'] ?? '') === 'Ridwan'
    && (int)($rel['handoff_local_log_id'] ?? 0) === (int)($rowDestH2['id'] ?? -1)
    && $fH2['status'] === 'PAID' && $fH2['pemasukan'] === 1 && $fH2['ledger_sum'] === 160000
    && $fH2['poin'] === 17 && $fH2['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($fH2));
ck('B3 tuple DB aktor asli Izzudin settled (bukan acting Ridwan)',
    ($opH2['actor'] ?? '') === 'Izzudin' && tupleActor($opH2) === 'Izzudin'
    && ($opH2['state'] ?? '') === 'settled'
    && journalCount('origin_takeover', $originHashH2) === 1,
    'op=' . json_encode($opH2));
$rel = cli('paylist', handoffArgs('A101C-H2', 'v2new', 'warganet', $pidH2, $pelH2, 'Ridwan', $evH2, 'gopay'), '', 1001);
ck('B4 retry Ridwan handoff sudah terbuat sesudah commit: idempoten nol kredit kedua',
    !empty($rel['ok']) && finWg($pelH2, $pidH2) === $fH2
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='audit87-handoff:$originHashH2'") === 1,
    json_encode($rel));
setRole('operator', false);
$rel = cli('paylist', handoffArgs('A101C-H2', 'v2new', 'warganet', $pidH2, $pelH2, 'Izzudin', $evH2, 'gopay'));
ck('B5 retry arah sebaliknya Izzudin tuple identik: idempoten nol kredit kedua',
    !empty($rel['ok']) && empty($rel['takeover']) && finWg($pelH2, $pidH2) === $fH2,
    json_encode($rel));
setRole('backup', false);
$rel = cli('paylist', closeArgs((int)$rowH2['id'], 'v2new', 'Ridwan', $evH2, 'gopay'), '', 1001);
ck('B6 closure origin v2 oleh backup Ridwan tanpa replay',
    !empty($rel['ok']) && !empty($rel['takeover'])
    && empty(logRow('v2new', 'A101C-H2')['applied_at'])
    && finWg($pelH2, $pidH2) === $fH2, json_encode($rel));
setRole('operator', false);
$rel = cli('paylist', closeArgs((int)$rowH2['id'], 'v2new', 'Izzudin', $evH2, 'gopay'));
ck('B7 closure retry Izzudin idempoten nol efek kedua',
    !empty($rel['ok']) && finWg($pelH2, $pidH2) === $fH2, json_encode($rel));

// ===== C: reconcile tuntas + invarian =====
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('C1 journal-reconcile scan record asli kedua billing PASS (tuple aktor=reservasi)',
    !empty($rel['ok']), json_encode($rel));

// ===== D: scan MariaDB runtime (snapshot RO) + marker legacy =====
// C1 di atas = scan bersih kedua DB di MariaDB nyata iso.
// D2 kriteria re-audit: dedupe audit85-handoff wajib terlihat
// scan runtime (atau enable diblokir inventaris bersih);
// D3 legacy handoff-closed 85 wajib BLOCK, bukan diberkati.
$legacyHash = hash('sha256', 'audit95-legacy-marker-sintetis');
function writerConn95() { global $WG_HOST, $ROOT;
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = mysqli_init();
    $c->ssl_set(null, null, "$ROOT/authority/ca-wg.pem", null, null);
    $ok = $c->real_connect($WG_HOST, 'a101c_writer_wg',
        (string)getenv('A101C_WR_WG_PW'), 'a101c_wg_iso', 3306, null,
        MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
    return $ok ? $c : null;
}
$wr95 = writerConn95();
$wr95->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A101C','synthetic',NULL,'','',NULL,'audit85-handoff:$legacyHash','logged','{}')");
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('D2 dedupe audit85-handoff tanpa reservasi journal: scan BLOCK (bukan tak terlihat)',
    empty($rel['ok']), json_encode($rel));
$wg->query("DELETE FROM paylist_log WHERE dedupe_key='audit85-handoff:$legacyHash'");
$wr95->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,apply_note,payload_json) VALUES ('A101C','synthetic',NULL,'','',NULL,'A101C-LEGACY85','logged','audit85 handoff-closed: origin_hash=$legacyHash;','{}')");
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('D3 legacy audit85 handoff-closed tak terparse: scan BLOCK rekonsiliasi owner',
    empty($rel['ok']), json_encode($rel));
$wg->query("DELETE FROM paylist_log WHERE dedupe_key='A101C-LEGACY85'");
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('D4 sesudah marker sintetis dibersihkan harness: scan bersih PASS lagi',
    !empty($rel['ok']), json_encode($rel));

// ===== E: komposisi audit94 di topologi yang sama =====
// E1 duplicate sah: ingress ulang origin wg yang sudah
// bermarker handoff-closed (closure A7) lewat principal
// notify+trigger audit94: tepat 1 baris, nol kredit kedua.
$fE = finV2($pelH, $pidH);
$rDup = postNotify('warganet', 'A101C-H1', $amtH, $T_WG,
    sprintf($X_WG, $fmt($amtH)));
ck('E1 duplicate sah origin bermarker closure: 1 baris nol kredit kedua',
    ($rDup[0] ?? 0) === 200
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A101C-H1'") === 1
    && finV2($pelH, $pidH) === $fE,
    'http=' . ($rDup[0] ?? '?') . ' ' . json_encode($rDup[1]));
// E2 principal notify audit94: no-op persis marker lolos,
// ubah nyata marker ditolak trigger, konsumsi manual-release
// v2 ditolak grant (dicabut audit94).
function notifyConn95($host, $user, $passEnv, $db, $ca) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = mysqli_init();
    $c->ssl_set(null, null, $ca, null, null);
    $ok = $c->real_connect($host, $user, (string)getenv($passEnv),
        $db, 3306, null,
        MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
    return $ok ? $c : null;
}
$ncWg = notifyConn95($WG_HOST, 'paylist_notify_wg',
    'A101C_NOTIFY_WG_PW', 'a101c_wg_iso', "$ROOT/authority/ca-wg.pem");
$ncV2 = notifyConn95($V2_HOST, 'qris_notify_v2',
    'A101C_NOTIFY_V2_PW', 'a101c_v2_iso', "$ROOT/authority/ca-v2.pem");
$noopOk = $ncWg && $ncWg->query(
    "UPDATE paylist_log SET id=id WHERE dedupe_key='A101C-H1'");
$mutOk = $ncWg && $ncWg->query(
    "UPDATE paylist_log SET amount=amount+1 WHERE dedupe_key='A101C-H1'");
$mutErr = $ncWg ? $ncWg->error : 'koneksi notify wg gagal';
$consOk = $ncV2 && $ncV2->query(
    "UPDATE qris_manual_releases SET consumed_at=NOW() WHERE 1=1");
$consErr = $ncV2 ? $ncV2->error : 'koneksi notify v2 gagal';
ck('E2 notify audit94: no-op marker lolos, ubah marker + konsumsi release ditolak',
    $noopOk === true && $mutOk === false && $consOk === false
    && finV2($pelH, $pidH) === $fE,
    "mutErr=$mutErr consErr=$consErr");
if ($ncWg) $ncWg->close();
if ($ncV2) $ncV2->close();
// E3-E5 suffix recovery authority/sink audit94: record sah
// berantai di journal+anchor, sink tertinggal (crash sebelum
// ack) -> reconcile BLOCK, recovery disabled dorong suffix
// tepat 1, reconcile exact, nol kredit baru.
function journalTail95() { global $ROOT;
    $lines = file("$ROOT/authority/cross-audit.jsonl") ?: [];
    $d = json_decode(trim(end($lines)), true);
    return is_array($d) ? $d : [];
}
function canon95($v) {
    if (is_array($v)) {
        $isList = array_keys($v) === range(0, count($v) - 1);
        if (!$isList) ksort($v);
        foreach ($v as $k => $x) $v[$k] = canon95($x);
    }
    return $v;
}
$tail95 = journalTail95(); $cfg95 = cfgRead();
$rec95 = ['kind' => 'release_outcome',
    'checked_at' => date('Y-m-d H:i:s'), 'actor' => 'Izzudin',
    'actor_role' => 'operator',
    'authority_id' => (string)$cfg95['authority_id'],
    'seq' => (int)$tail95['seq'] + 1,
    'prev_sha256' => (string)$tail95['record_sha256'],
    'note' => 'simulasi crash sebelum ack sink audit95'];
$rec95['record_sha256'] = hash('sha256', $rec95['prev_sha256']
    . '|' . json_encode(canon95($rec95), JSON_UNESCAPED_SLASHES));
file_put_contents("$ROOT/authority/cross-audit.jsonl",
    json_encode($rec95, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
$anchor95 = "$ROOT/authority/cross-audit.jsonl.head-anchor.json";
$a95 = json_decode((string)file_get_contents($anchor95), true);
$a95['seq'] = $rec95['seq']; $a95['head_sha256'] = $rec95['record_sha256'];
$a95['records'] = $rec95['seq'] + 1;
$a95['updated_at'] = date('Y-m-d H:i:s');
file_put_contents($anchor95, json_encode($a95) . "\n");
chown($anchor95, 1000); chgrp($anchor95, 1005); chmod($anchor95, 0660);
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('E3 suffix tertunda reconcile BLOCK checkpoint (sink audit94 tertinggal)',
    empty($rel['ok'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_CHECKPOINT',
    json_encode($rel));
$cfg95 = cfgRead(); $cfg95['release_enabled'] = false; cfgWrite($cfg95);
$rel = cli('paylist', '--checkpoint-recover --actor=Izzudin');
ck('E4 recovery disabled dorong suffix pushed1 nol kredit baru',
    !empty($rel['ok']) && (int)($rel['checkpoint_pushed'] ?? -1) === 1
    && finV2($pelH, $pidH) === $fE, json_encode($rel));
$cfg95 = cfgRead(); $cfg95['release_enabled'] = true; cfgWrite($cfg95);
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('E5 reconcile exact sesudah suffix recovery seq=' . $rec95['seq'],
    !empty($rel['ok'])
    && (int)($rel['checkpoint_seq'] ?? -1) === (int)$rec95['seq'],
    json_encode($rel));
ck('C2 invarian 918/919/920 lestari + outbox v2+wg attempts0 nol dispatch',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COALESCE(SUM(attempts),0) n FROM qris_effect_outbox") === 0
    && qn($wg, "SELECT COALESCE(SUM(attempts),0) n FROM paylist_effect_outbox") === 0);
echo "AUDIT95 gabungan harness PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
