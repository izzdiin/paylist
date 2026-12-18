<?php
// Audit92 takeover deferred handoff — staging iso laptopgrt2 saja.
// Basis composed harness audit91 (fixture/ingress/setup sama),
// butir terarah saja. Produksi tidak disentuh, nol dispatch.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.29.0.98'; $V2_HOST = '172.29.0.99';
$NONEXEC = '172.29.0.101';
$EXEC_PORT = 18597; $NONEXEC_PORT = 18598;
$ROOT = '/srv/a92t';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$secret = (string)(getenv('A92T_NOTIFY_SECRET') ?: '');
if ($secret === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT92 takeover mulai waktu=" . date('c') . "\n";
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
$wg = adminConn($WG_HOST, 'a92t_admin_wg', 'A92T_ADMIN_WG_PW', 'a92t_wg_iso');
$v2 = adminConn($V2_HOST, 'a92t_admin_v2', 'A92T_ADMIN_V2_PW', 'a92t_v2_iso');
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
    $body = json_encode(['type' => $type, 'device' => 'A92T', 'pkg' => $pkg,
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
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A92T Test',
        'layanan' => 'A92T-Profile', 'email' => "a92t-$pel@example.invalid",
        'email2' => "a92t2-$pel@example.invalid",
        'no_hp' => '6280000000024', 'no_hp2' => '6280000000025',
        'username' => "a92t-$pel", 'tagihan' => $base,
        'password' => 'A92T-fixture', 'status_pembayaran' => $status,
        'poin' => 7, 'router' => 'A92T-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A92T-$pel-$kode",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A92T Test',
        'layanan' => 'A92T-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fixtureWg($base, $kode) {
    global $pelSeq, $wg; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A92T Test',
        'layanan' => 'A92T-Profile', 'email' => "a92t-$pel@example.invalid",
        'no_hp' => '6280000000026', 'username' => "a92t-$pel", 'tagihan' => $base,
        'password' => 'A92T-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A92T-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A92T-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A92T Test',
        'layanan' => 'A92T-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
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
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A92T','synthetic',NULL,'','',NULL,'A92T-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A92T','synthetic',NULL,'','','','A92T-SEED-$id','logged','{}')");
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

// ===== A: wg -> v2 (tree bayarQR) =====
[$pelH, $pidH, $amtH] = fixtureV2(150000, 921, 'ISOLIR');
$r = postNotify('warganet', 'A92T-H1', $amtH, $T_WG, sprintf($X_WG, $fmt($amtH)));
$rowH = logRow('warganet', 'A92T-H1'); $fH0 = finV2($pelH, $pidH);
$originHashH = hash('sha256', 'warganet|' . (int)$rowH['id'] . '|A92T-H1');
$evH = 'A92T-BUKTI-H1-9201';
ck('A0 origin wg route-hold nominal v2 durabel nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && !empty($rowH['id'])
    && $fH0['status'] === 'UNPAID' && $fH0['pemasukan'] === 0 && $fH0['poin'] === 7 && $fH0['masa'] === 5,
    json_encode($r[1]) . ' row=' . json_encode($rowH));
setRole('operator', true);
$rel = cli('bayarQR', handoffArgs('A92T-H1', 'warganet', 'v2new', $pidH, $pelH, 'Izzudin', $evH, 'shopeepay'),
    'PAYLIST_AUDIT91_CRASH=after_reservation_before_handoff ');
ck('A1 crash SIGKILL Izzudin sesudah reservasi sebelum handoff: reservasi1 log tujuan0 nol kredit',
    ($rel['_rc'] ?? 0) === 137
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='audit87-handoff:$originHashH'") === 0
    && journalCount('origin_reservation', $originHashH) === 1
    && finV2($pelH, $pidH) === $fH0, 'rc=' . ($rel['_rc'] ?? '?') . ' ' . $rel['_raw']);
setRole('backup', false);
$rel = cli('bayarQR', handoffArgs('A92T-H1', 'warganet', 'v2new', $pidH, $pelH, 'Ridwan', $evH, 'shopeepay'), '', 1001);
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
$rel = cli('bayarQR', handoffArgs('A92T-H1', 'warganet', 'v2new', $pidH, $pelH, 'Ridwan', $evH, 'shopeepay'), '', 1001);
ck('A4 retry Ridwan handoff sudah terbuat sesudah commit ekonomi: idempoten nol kredit kedua',
    !empty($rel['ok']) && finV2($pelH, $pidH) === $fH
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='audit87-handoff:$originHashH'") === 1
    && (opRow($v2, 'qris_release_operations', $pidH)['actor'] ?? '') === 'Izzudin',
    json_encode($rel));
setRole('operator', false);
$rel = cli('bayarQR', handoffArgs('A92T-H1', 'warganet', 'v2new', $pidH, $pelH, 'Izzudin', $evH, 'shopeepay'));
ck('A5 retry arah sebaliknya Izzudin tuple identik: idempoten nol kredit kedua',
    !empty($rel['ok']) && empty($rel['takeover']) && finV2($pelH, $pidH) === $fH
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='audit87-handoff:$originHashH'") === 1,
    json_encode($rel));
setRole('backup', false);
$rel = cli('bayarQR', handoffArgs('A92T-H1', 'warganet', 'v2new', $pidH, $pelH, 'Ridwan', 'A92T-BUKTI-LAIN-9202', 'shopeepay'), '', 1001);
ck('A6 evidence berbeda Ridwan ditolak nol kredit kedua',
    empty($rel['applied']) && finV2($pelH, $pidH) === $fH, json_encode($rel));
$rel = cli('bayarQR', closeArgs((int)$rowH['id'], 'warganet', 'Ridwan', $evH, 'shopeepay'), '', 1001);
$rowHb = logRow('warganet', 'A92T-H1');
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
[$pelH2, $pidH2, $amtH2] = fixtureWg(160000, 922);
$r = postNotify('v2new', 'A92T-H2', $amtH2, $T_V2, sprintf($X_V2, $fmt($amtH2)));
$rowH2 = logRow('v2new', 'A92T-H2'); $fH20 = finWg($pelH2, $pidH2);
$originHashH2 = hash('sha256', 'v2new|' . (int)$rowH2['id'] . '|A92T-H2');
$evH2 = 'A92T-BUKTI-H2-9203';
ck('B0 origin v2 route-hold nominal wg durabel nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous' && !empty($rowH2['id'])
    && $fH20['status'] === 'UNPAID' && $fH20['pemasukan'] === 0 && $fH20['poin'] === 7 && $fH20['masa'] === 5,
    json_encode($r[1]) . ' row=' . json_encode($rowH2));
setRole('operator', true);
$rel = cli('paylist', handoffArgs('A92T-H2', 'v2new', 'warganet', $pidH2, $pelH2, 'Izzudin', $evH2, 'gopay'),
    'PAYLIST_AUDIT91_CRASH=after_reservation_before_handoff ');
ck('B1 crash SIGKILL Izzudin sesudah reservasi sebelum handoff: reservasi1 log tujuan0 nol kredit',
    ($rel['_rc'] ?? 0) === 137
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='audit87-handoff:$originHashH2'") === 0
    && journalCount('origin_reservation', $originHashH2) === 1
    && finWg($pelH2, $pidH2) === $fH20, 'rc=' . ($rel['_rc'] ?? '?') . ' ' . $rel['_raw']);
setRole('backup', false);
$rel = cli('paylist', handoffArgs('A92T-H2', 'v2new', 'warganet', $pidH2, $pelH2, 'Ridwan', $evH2, 'gopay'), '', 1001);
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
$rel = cli('paylist', handoffArgs('A92T-H2', 'v2new', 'warganet', $pidH2, $pelH2, 'Ridwan', $evH2, 'gopay'), '', 1001);
ck('B4 retry Ridwan handoff sudah terbuat sesudah commit: idempoten nol kredit kedua',
    !empty($rel['ok']) && finWg($pelH2, $pidH2) === $fH2
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='audit87-handoff:$originHashH2'") === 1,
    json_encode($rel));
setRole('operator', false);
$rel = cli('paylist', handoffArgs('A92T-H2', 'v2new', 'warganet', $pidH2, $pelH2, 'Izzudin', $evH2, 'gopay'));
ck('B5 retry arah sebaliknya Izzudin tuple identik: idempoten nol kredit kedua',
    !empty($rel['ok']) && empty($rel['takeover']) && finWg($pelH2, $pidH2) === $fH2,
    json_encode($rel));
setRole('backup', false);
$rel = cli('paylist', closeArgs((int)$rowH2['id'], 'v2new', 'Ridwan', $evH2, 'gopay'), '', 1001);
ck('B6 closure origin v2 oleh backup Ridwan tanpa replay',
    !empty($rel['ok']) && !empty($rel['takeover'])
    && empty(logRow('v2new', 'A92T-H2')['applied_at'])
    && finWg($pelH2, $pidH2) === $fH2, json_encode($rel));
setRole('operator', false);
$rel = cli('paylist', closeArgs((int)$rowH2['id'], 'v2new', 'Izzudin', $evH2, 'gopay'));
ck('B7 closure retry Izzudin idempoten nol efek kedua',
    !empty($rel['ok']) && finWg($pelH2, $pidH2) === $fH2, json_encode($rel));

// ===== C: reconcile tuntas + invarian =====
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('C1 journal-reconcile scan record asli kedua billing PASS (tuple aktor=reservasi)',
    !empty($rel['ok']), json_encode($rel));
ck('C2 invarian 918/919/920 lestari + outbox attempts0 nol dispatch',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COALESCE(SUM(attempts),0) n FROM qris_effect_outbox") === 0);
echo "AUDIT92 takeover harness PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
