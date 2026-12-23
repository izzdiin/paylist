<?php
// Audit92 WG — UNKNOWN sesudah commit ekonomi paylist_apply.php
// (re-audit audit91 review-7841267958 butir 2). Staging iso
// laptopgrt2 saja: ack hilang commit ekonomi + baca rekonsiliasi
// tidak tersedia -> applied=null UNKNOWN; backup retry tuple
// persis tepat sekali ledger/poin/masa/outbox, nol dispatch.
// Produksi tidak disentuh, release OFF di luar iso ini.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.28.0.98'; $V2_HOST = '172.28.0.99';
$EXEC_PORT = 18517;
$ROOT = '/srv/a92w';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$secret = (string)(getenv('A92W_NOTIFY_SECRET') ?: '');
if ($secret === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT92 WG mulai waktu=" . date('c') . "\n";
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
$wg = adminConn($WG_HOST, 'a92w_admin_wg', 'A92W_ADMIN_WG_PW', 'a92w_wg_iso');
$v2 = adminConn($V2_HOST, 'a92w_admin_v2', 'A92W_ADMIN_V2_PW', 'a92w_v2_iso');
function cli($args, $envPrefix = '', $uid = 1000) { global $ROOT;
    [$rc, $out] = sh('cd ' . escapeshellarg("$ROOT/html")
        . ' && ' . $envPrefix
        . 'setpriv --reuid=' . $uid . ' --regid=1005 --clear-groups --no-new-privs php '
        . 'paylist/containment_release.php ' . $args);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc, '_raw' => $out]
        : ['ok' => false, 'applied' => false, 'note' => $out, '_rc' => $rc, '_raw' => $out];
}
function httpNotify($dedupe, $amount, $title, $text) {
    global $secret, $EXEC_PORT;
    $body = json_encode(['type' => 'payment', 'device' => 'A92W',
        'pkg' => 'com.gojek.gopaymerchant', 'dedupe_key' => $dedupe,
        'title' => $title, 'text' => $text, 'amount' => $amount,
        'notif_time' => '2026-12-18 19:00:00']);
    $req = "POST /paylist/notify.php HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        . "Content-Type: application/json\r\nX-QRIS-Secret: $secret\r\n"
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    $s = @fsockopen('127.0.0.1', $EXEC_PORT, $e, $es, 5);
    if (!$s) return [0, null];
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
    return [$code, json_decode($bodyOut, true)];
}
$pelSeq = 999992800;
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
function fixtureWg($base, $kode) {
    global $pelSeq, $wg; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A92W Test',
        'layanan' => 'A92W-Profile', 'email' => "a92w-$pel@example.invalid",
        'no_hp' => '6280000000026', 'username' => "a92w-$pel", 'tagihan' => $base,
        'password' => 'A92W-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A92W-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A92W-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A92W Test',
        'layanan' => 'A92W-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00']);
    try { $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function finWg($pel, $pid) { global $wg;
    $p = q1($wg, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($wg, "SELECT poin,masa_aktif,status_pembayaran FROM pelanggan WHERE id_pelanggan=$pel");
    $led = q1($wg, "SELECT COUNT(*) n, COALESCE(SUM(tagihan),0) s FROM pemasukan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?', 'pemasukan' => (int)$led['n'],
        'ledger_sum' => (int)$led['s'], 'poin' => (int)($c['poin'] ?? -1),
        'masa' => (int)($c['masa_aktif'] ?? -1),
        'pel_status' => $c['status_pembayaran'] ?? '?'];
}
function logRow($dedupe) { global $wg;
    $st = $wg->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_payment,applied_at,apply_note FROM paylist_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function outboxRows($logId) { global $wg; $out = [];
    $r = $wg->query("SELECT kind,status,attempts FROM paylist_effect_outbox WHERE log_id=" . (int)$logId . " ORDER BY kind");
    while ($r && ($row = $r->fetch_assoc())) $out[] = $row;
    return $out;
}
$paidAt = date('Y-m-d H:00:00', time() - 3600);
function relArgs($logId, $pid, $pel, $bukti, $actor = 'Izzudin') {
    global $paidAt;
    return '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=' . $actor . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$pel)
        . ' --provider=gopay';
}
function cfgRead() { global $CFG_PATH;
    return json_decode((string)file_get_contents($CFG_PATH), true); }
function cfgWrite($cfg) { global $CFG_PATH;
    file_put_contents($CFG_PATH, json_encode($cfg, JSON_PRETTY_PRINT) . "\n");
    chown($CFG_PATH, 1000); chgrp($CFG_PATH, 1005); chmod($CFG_PATH, 0640); }
$fmt = fn($a) => number_format($a, 0, ',', '.');
$T_WG = 'GoPay Merchant'; $X_WG = 'Rp%s di Intermedia Network Solution.';

// ---------- setup seed ----------
foreach ([$wg, $v2] as $db) {
    try { $db->query("DELETE FROM paylist_config"); } catch (Throwable $e) {}
    try { $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('" . hash('sha256', $secret) . "')"); } catch (Throwable $e) {}
    try { $db->query("INSERT INTO poin_status (status_pembayaran, poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1),('PAID',99) ON DUPLICATE KEY UPDATE poin=VALUES(poin)"); } catch (Throwable $e) {}
}
foreach ([918, 919, 920] as $id) {
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A92W','synthetic',NULL,'','',NULL,'A92W-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A92W','synthetic',NULL,'','','','A92W-SEED-$id','logged','{}')");
}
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
ck('0 setup seed 918/919/920 kedua DB iso',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3);

// ---------- 1 ingress non-otoritas WG (preserve) ----------
[$pelU, $pidU, $amtU] = fixtureWg(170000, 921);
$r = httpNotify('A92W-U1', $amtU, $T_WG, sprintf($X_WG, $fmt($amtU)));
$rowU = logRow('A92W-U1'); $fU0 = finWg($pelU, $pidU);
ck('1a ingress wg non-otoritas: ambiguous durabel nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($rowU['amount'] ?? 0) === $amtU && empty($rowU['applied_at'])
    && $fU0['status'] === 'UNPAID' && $fU0['pemasukan'] === 0 && $fU0['poin'] === 7,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowU));
$r = httpNotify('A92W-U1', $amtU, $T_WG, sprintf($X_WG, $fmt($amtU)));
ck('1b duplikat ingress wg tepat 1 baris, ekonomi tak berubah',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A92W-U1'") === 1
    && finWg($pelU, $pidU) === $fU0, json_encode($r[1]));

// ---------- 2 UNKNOWN ack hilang commit ekonomi WG + read unavailable ----------
$cfg = cfgRead(); $cfg['allow_fault_injection'] = true; $cfg['active_role'] = 'operator'; cfgWrite($cfg);
$rel = cli(relArgs((int)$rowU['id'], $pidU, $pelU, 'A92W-BUKTI-U1-9201'),
    'PAYLIST_AUDIT87_INJECT=ack_lost:2 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
$fU = finWg($pelU, $pidU);
$obU = outboxRows((int)$rowU['id']);
$obKinds = array_map(fn($x) => $x['kind'] . ':' . $x['status'], $obU); sort($obKinds);
ck('2a ack hilang sesudah commit EKONOMI wg + baca rekonsiliasi gagal: applied=null UNKNOWN',
    array_key_exists('applied', $rel) && $rel['applied'] === null
    && ($rel['commit_status'] ?? '') === 'UNKNOWN'
    && ($rel['authority_decision'] ?? '') === 'UNKNOWN_COMMIT',
    json_encode($rel));
ck('2b ekonomi ternyata commit tepat sekali: PAID ledger1x170rb poin7->17 masa5->35',
    $fU['status'] === 'PAID' && $fU['pemasukan'] === 1 && $fU['ledger_sum'] === 170000
    && $fU['poin'] === 17 && $fU['masa'] === 35,
    'fin=' . json_encode($fU));
ck('2c outbox wg wa+mikrotik pending attempts0 nol dispatch',
    $obKinds === ['mikrotik:pending', 'wa:pending']
    && array_sum(array_map(fn($x) => (int)$x['attempts'], $obU)) === 0,
    'outbox=' . json_encode($obU));

// ---------- 3 backup retry tuple persis ----------
$cfg = cfgRead(); $cfg['allow_fault_injection'] = false; $cfg['active_role'] = 'backup'; cfgWrite($cfg);
$relBad = cli(relArgs((int)$rowU['id'], $pidU, $pelU, 'A92W-BUKTI-U1-9201', 'Ridwan'), '', 1000);
ck('3a backup Ridwan uid operator BLOCK_ACTOR nol efek',
    empty($relBad['applied'])
    && ($relBad['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && finWg($pelU, $pidU) === $fU, json_encode($relBad));
$rel = cli(relArgs((int)$rowU['id'], $pidU, $pelU, 'A92W-BUKTI-U1-9201', 'Ridwan'), '', 1001);
$opU = q1($wg, "SELECT actor,state,amount FROM paylist_manual_operations WHERE payment_id=$pidU");
ck('3b takeover backup tuple identik sekali: aktor asli Izzudin, acting Ridwan, nol kredit kedua',
    !empty($rel['ok']) && !empty($rel['takeover'])
    && ($rel['original_actor'] ?? '') === 'Izzudin'
    && ($rel['acting_actor'] ?? '') === 'Ridwan'
    && finWg($pelU, $pidU) === $fU
    && outboxRows((int)$rowU['id']) === $obU
    && ($opU['actor'] ?? '') === 'Izzudin' && ($opU['state'] ?? '') === 'settled',
    json_encode($rel) . ' op=' . json_encode($opU));
$rel = cli(relArgs((int)$rowU['id'], $pidU, $pelU, 'A92W-BUKTI-LAIN-9202', 'Ridwan'), '', 1001);
ck('3c evidence berbeda sesudah UNKNOWN/takeover ditolak nol kredit kedua',
    empty($rel['applied']) && finWg($pelU, $pidU) === $fU, json_encode($rel));
$cfg = cfgRead(); $cfg['active_role'] = 'operator'; cfgWrite($cfg);

// ---------- 4 jalur normal WG tetap applied=true sekali ----------
[$pelN, $pidN, $amtN] = fixtureWg(140000, 922);
httpNotify('A92W-N1', $amtN, $T_WG, sprintf($X_WG, $fmt($amtN)));
$rowN = logRow('A92W-N1');
$rel = cli(relArgs((int)$rowN['id'], $pidN, $pelN, 'A92W-BUKTI-N1-9203'));
$fN = finWg($pelN, $pidN); $obN = outboxRows((int)$rowN['id']);
ck('4a direct wg normal: applied=true PAID ledger1x140rb poin17 masa35 outbox2 pending',
    !empty($rel['applied']) && $fN['status'] === 'PAID' && $fN['pemasukan'] === 1
    && $fN['ledger_sum'] === 140000 && $fN['poin'] === 17 && $fN['masa'] === 35
    && count($obN) === 2
    && array_sum(array_map(fn($x) => (int)$x['attempts'], $obN)) === 0,
    json_encode($rel) . ' fin=' . json_encode($fN));
$rel = cli(relArgs((int)$rowN['id'], $pidN, $pelN, 'A92W-BUKTI-N1-9203'));
ck('4b retry normal tuple identik idempoten nol kredit kedua',
    finWg($pelN, $pidN) === $fN && outboxRows((int)$rowN['id']) === $obN,
    json_encode($rel));

// ---------- 5 reconcile + invarian ----------
$rel = cli('--journal-reconcile --actor=Izzudin');
ck('5a journal-reconcile scan record asli PASS', !empty($rel['ok']), json_encode($rel));
ck('5b invarian 918/919/920 lestari + outbox wg total attempts 0 (nol dispatch)',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
    && qn($wg, "SELECT COALESCE(SUM(attempts),0) n FROM paylist_effect_outbox") === 0);
echo "AUDIT92 WG harness PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
