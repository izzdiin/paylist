<?php
// Audit106-A composed restricted roles HTTP aktual: kandidat
// A102 manifest 68f0ea0a, fresh provisioning restricted
// (notify hold/alert/read tanpa tulis ekonomi langsung,
// writer otoritas CLI executor-host-only, worker claim,
// web baca+nama, definer terkunci), iso laptopgrt2 WG
// 11.8.9 + v2 10.5.28 skema nyata schema-only. Karantina
// terikat via HTTP principal notify asli (web uid1002,
// db_config notify saja), release CLI authority operator
// uid1000, duplikat ACK durabel, R1/R2, receipt claim,
// topup, UNKNOWN, negatif finansial notify/web, definer
// login ditolak, nol dispatch (outbox attempts 0).
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.39.0.1'; $V2_HOST = '172.39.0.99';
$NONEXEC = '172.39.0.101';
$EXEC_PORT = 18757; $NONEXEC_PORT = 18758;
$ROOT = '/srv/a106';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$secret = (string)(getenv('A106_NOTIFY_SECRET') ?: '');
if ($secret === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT106 composed harness mulai waktu=" . date('c') . "\n";
$pass = 0; $fail = 0;
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }
function adminConn($host, $user, $passEnv, $db) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    return new mysqli($host, $user, (string)getenv($passEnv), $db, $host === '172.39.0.1' ? 13307 : 3306);
}
$wg = adminConn($WG_HOST, 'a106_admin_wg', 'A106_ADMIN_WG_PW', 'a106_wg_iso');
$v2 = adminConn($V2_HOST, 'a106_admin_v2', 'A106_ADMIN_V2_PW', 'a106_v2_iso');
function cliV2($args, $envPrefix = '') { global $ROOT;
    [$rc, $out] = sh('cd ' . escapeshellarg("$ROOT/html")
        . ' && ' . $envPrefix
        . 'setpriv --reuid=1000 --regid=1005 --clear-groups --no-new-privs php '
        . 'bayarQR/containment_release.php ' . $args);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc, '_raw' => $out]
        : ['ok' => false, 'applied' => false, 'note' => $out, '_rc' => $rc, '_raw' => $out];
}
function cli($args, $envPrefix = '', $uid = 1000) { global $ROOT;
    [$rc, $out] = sh('cd ' . escapeshellarg("$ROOT/html")
        . ' && ' . $envPrefix
        . 'setpriv --reuid=' . $uid . ' --regid=1005 --clear-groups --no-new-privs php '
        . 'paylist/containment_release.php ' . $args);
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
function postNotify($dedupe, $amount, $title, $text, $withSecret = true,
                    $pkg = 'com.gojek.gopaymerchant', $host = '127.0.0.1',
                    $port = null, $path = '/paylist/notify.php') {
    global $secret, $EXEC_PORT;
    $body = json_encode(['type' => 'payment', 'device' => 'A106',
        'pkg' => $pkg, 'dedupe_key' => $dedupe,
        'title' => $title, 'text' => $text, 'amount' => $amount,
        'notif_time' => '2026-12-19 12:00:00']);
    $headers = ["Content-Type: application/json\r\n"];
    if ($withSecret) $headers[] = "X-QRIS-Secret: $secret\r\n";
    return httpRaw($host, $port ?? $EXEC_PORT, $path, $body, $headers);
}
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
$amtOf = fn($base, $kode) => $base + (int)ceil($base * 0.007) + $kode;
function fixtureTopup($noHp, $nama, $saldo, $base, $kode, $idtrx) {
    global $wg, $amtOf;
    $mid = insertGeneric($wg, 'mitra', ['nama_mitra' => $nama, 'no_hp' => $noHp,
        'email' => "$idtrx@example.invalid", 'alamat' => 'A106', 'bank' => 'A106',
        'no_rek' => 'A106', 'saldo' => $saldo, 'refcode' => $idtrx]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => $idtrx,
        'id_pelanggan' => $noHp, 'nama_pelanggan' => $nama,
        'layanan' => 'TopUp-Saldo', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00', 'nama_mitra' => $nama]);
    $amount = $amtOf($base, $kode);
    $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')");
    return [$mid, $pid, $amount];
}
function fixtureCustomer($pel, $base, $kode, $idtrx, $over = [], $gen = true) {
    global $wg, $amtOf;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel,
        'nama_pelanggan' => 'A106 Test', 'layanan' => 'A106-Profile',
        'email' => "a106-$pel@example.invalid", 'no_hp' => '6280000000026',
        'username' => "a106-$pel", 'tagihan' => $base,
        'password' => 'A106-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A106-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', array_merge(['idtrx' => $idtrx,
        'id_pelanggan' => (string)$pel, 'nama_pelanggan' => 'A106 Test',
        'layanan' => 'A106-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00'], $over));
    $amount = $amtOf($base, $kode);
    if ($gen) $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')");
    return [$pid, $amount];
}
function logRow($dedupe) { global $wg;
    $st = $wg->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_payment,applied_at,apply_note FROM paylist_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function saldoMitra($mid) { global $wg;
    $r = q1($wg, "SELECT saldo FROM mitra WHERE id_mitra=" . (int)$mid);
    return $r ? (int)round((float)$r['saldo']) : -1;
}
function payStatus($pid) { global $wg;
    $r = q1($wg, "SELECT status FROM payment WHERE id=" . (int)$pid);
    return $r['status'] ?? '?';
}
function sslConn($host, $user, $passEnv, $db, $ca) {
    global $ROOT;
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = mysqli_init();
    $c->ssl_set(null, null, $ca, null, null);
    $ok = $c->real_connect($host, $user, (string)getenv($passEnv), $db, $host === '172.39.0.1' ? 13307 : 3306, null,
        MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
    return $ok ? $c : null;
}
$paidAt = date('Y-m-d H:00:00', time() - 3600);
function relArgs($logId, $pid, $target, $bukti, $actor = 'Izzudin', $provider = 'gopay') {
    global $paidAt;
    return '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=' . $actor . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$target)
        . ' --provider=' . $provider;
}
function cfgRead() { global $CFG_PATH;
    return json_decode((string)file_get_contents($CFG_PATH), true); }
function cfgWrite($cfg) { global $CFG_PATH;
    file_put_contents($CFG_PATH, json_encode($cfg, JSON_PRETTY_PRINT) . "\n");
    chown($CFG_PATH, 1000); chgrp($CFG_PATH, 1005); chmod($CFG_PATH, 0640); }
function setRole($role, $fault = false) {
    $cfg = cfgRead(); $cfg['active_role'] = $role;
    $cfg['allow_fault_injection'] = $fault; cfgWrite($cfg);
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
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
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A106','synthetic',NULL,'','',NULL,'A106-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A106','synthetic',NULL,'','','','A106-SEED-$id','logged','{}')");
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

// ===== P: privilege principal notify WG (negatif/positif) =====
$nc = sslConn($WG_HOST, 'paylist_notify_wg', 'A106_NOTIFY_WG_PW', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
$posOk = $nc
    && $nc->query("SELECT total FROM paylist_legacy_tombstone_total LIMIT 1") !== false
    && $nc->query("SELECT expected_nominal, invoice_id FROM paylist_code_tombstone LIMIT 1") !== false
    && $nc->query("SELECT id, payment_id, kode_unik, expected_nominal, kind, allocated_at FROM paylist_allocation_generations LIMIT 1") !== false
    && $nc->query("SELECT state, tuple_evidence_sha256 FROM paylist_notify_tuple_status LIMIT 1") !== false
    && $nc->query("SELECT evidence_sha256 FROM paylist_notify_binding_status LIMIT 1") !== false
    && $nc->query("SELECT evidence_sha256 FROM paylist_notify_release_status LIMIT 1") !== false
    && $nc->query("SELECT digits_sha256 FROM paylist_notify_watch_status LIMIT 1") !== false;
ck('P1 principal WG SELECT kolom matcher + view hash terbaca', $posOk === true,
    $nc ? $nc->error : 'koneksi gagal');
$negSql = [
    "SELECT result_json FROM paylist_manual_operations LIMIT 1",
    "SELECT evidence_key FROM paylist_evidence_bindings LIMIT 1",
    "SELECT evidence_key FROM paylist_manual_releases LIMIT 1",
    "SELECT digits FROM paylist_evidence_watch LIMIT 1",
    "SELECT receipt_ref FROM paylist_receipt_claims LIMIT 1",
    "SELECT note FROM paylist_legacy_tombstone_total LIMIT 1",
    "INSERT INTO paylist_manual_operations (operation_key_hash) VALUES ('x')",
    "UPDATE paylist_manual_operations SET state='bound'",
    "INSERT INTO paylist_evidence_bindings (evidence_key,log_id,target_id,action,bound_by) VALUES ('x',1,1,'a','b')",
    "UPDATE paylist_manual_releases SET consumed_at=NULL",
    "DELETE FROM paylist_log WHERE id=918",
    "INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES (1,1,1,'alloc',NOW())",
    "INSERT INTO paylist_legacy_tombstone_total (total) VALUES (1)",
    "SELECT retention_days FROM paylist_retention_config LIMIT 1",
    "CREATE TABLE a106_jahat (x INT)",
];
$negAll = $nc !== null; $negDetail = [];
foreach ($negSql as $sql) {
    $r = $nc ? $nc->query($sql) : false;
    if ($r !== false) { $negAll = false; $negDetail[] = "LOLOS: $sql"; }
}
ck('P2 principal WG ditolak: mentah ops/bindings/releases/watch/receipt, tulis ops/bindings/releases/generasi/tombstone, DELETE log, retention, DDL',
    $negAll, implode('; ', $negDetail));
if ($nc) $nc->close();

// ===== T: topup karantina terikat HTTP -> release -> R8 =====
[$mitra1, $pid1, $amt1] = fixtureTopup('089900000101', 'Mitra A106-1', 7000, 50000, 111, 'A106-T1');
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)), false);
ck('T0 ingress tanpa secret 401 nol baris nol kredit',
    $r[0] === 401 && logRow('A106-E1') === null && saldoMitra($mitra1) === 7000,
    'http=' . $r[0]);
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
$row1 = logRow('A106-E1');
ck('T1 notify HTTP principal topup tunggal: 200 ambiguous candidates=1 karantina TERIKAT 089900000101/payment persis, nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && ($row1['match_status'] ?? '') === 'ambiguous'
    && ($row1['matched_id_pelanggan'] ?? null) === '089900000101'
    && (int)($row1['matched_id_payment'] ?? 0) === $pid1
    && empty($row1['applied_at']) && saldoMitra($mitra1) === 7000
    && payStatus($pid1) === 'UNPAID'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-T1'") === 0
    && qn($wg, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=" . (int)$row1['id']) === 0,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($row1));
$log1 = (int)($row1['id'] ?? 0);
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
$row1b = logRow('A106-E1');
ck('T2 duplikat sebelum release: 200 ambiguous ikatan lestari tepat 1 baris nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A106-E1'") === 1
    && ($row1b['matched_id_pelanggan'] ?? null) === '089900000101'
    && (int)($row1b['matched_id_payment'] ?? 0) === $pid1
    && saldoMitra($mitra1) === 7000 && payStatus($pid1) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('A106-E1', $amt1 + 1, $T_WG, 'Rp beda di Intermedia Network Solution.');
ck('T3 duplikat payload beda sebelum release: 500 park nol kredit ikatan utuh',
    $r[0] === 500 && saldoMitra($mitra1) === 7000
    && (logRow('A106-E1')['matched_id_pelanggan'] ?? null) === '089900000101',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$relBad = cli(relArgs($log1, $pid1, '89900000101', 'A106-BUKTI-T1-1101'));
ck('T4 release target tanpa nol depan ditolak nol efek',
    empty($relBad['applied']) && saldoMitra($mitra1) === 7000 && payStatus($pid1) === 'UNPAID',
    json_encode($relBad));
$rel = cli(relArgs($log1, $pid1, '089900000101', 'A106-BUKTI-T1-1101'));
ck('T5 release operator topup tepat sekali: PAID saldo 7000->57000 ledger tepat 1+1',
    !empty($rel['ok']) && !empty($rel['applied']) && payStatus($pid1) === 'PAID'
    && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-T1'") === 1
    && qn($wg, "SELECT COUNT(*) n FROM saldo_history WHERE username='Mitra A106-1'") === 1,
    json_encode($rel) . ' saldo=' . saldoMitra($mitra1));
$rel2 = cli(relArgs($log1, $pid1, '089900000101', 'A106-BUKTI-T1-1101'));
ck('T6 retry release tuple identik idempoten nol efek kedua',
    saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-T1'") === 1
    && qn($wg, "SELECT COUNT(*) n FROM saldo_history WHERE username='Mitra A106-1'") === 1,
    json_encode($rel2));
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8 duplikat notify sesudah settlement topup: ACK 200 matched id_pelanggan STRING persis, 1 baris, nol kredit kedua',
    $r[0] === 200 && ($r[1]['duplicate'] ?? null) === true
    && ($r[1]['match']['status'] ?? '') === 'matched'
    && ($r[1]['match']['id_pelanggan'] ?? null) === '089900000101'
    && (int)($r[1]['match']['payment'] ?? 0) === $pid1
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A106-E1'") === 1
    && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-T1'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8b duplikat kedua sesudah settlement tetap ACK 200 idempoten durabel',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('A106-E1', $amt1, $T_WG, 'Rp ' . $fmt($amt1) . ' di Merchant Lain.');
ck('R8c duplikat payload tamper sesudah settlement: 500 park nol efek (bukan ACK palsu)',
    $r[0] === 500 && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-T1'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
// Duplikat konkuren sesudah settlement: 4 proses paralel.
$concBody = json_encode(['type' => 'payment', 'device' => 'A106',
    'pkg' => 'com.gojek.gopaymerchant', 'dedupe_key' => 'A106-E1',
    'title' => $T_WG, 'text' => sprintf($X_WG, $fmt($amt1)), 'amount' => $amt1,
    'notif_time' => '2026-12-19 12:00:00']);
$concCode = '$b=getenv("A106_CONC_BODY");$s=fsockopen("127.0.0.1",' . $EXEC_PORT . ');'
    . 'fwrite($s,"POST /paylist/notify.php HTTP/1.1\r\nHost: x\r\nContent-Type: application/json\r\nX-QRIS-Secret: ".getenv("A106_NOTIFY_SECRET")."\r\nContent-Length: ".strlen($b)."\r\nConnection: close\r\n\r\n".$b);'
    . '$r="";while(!feof($s)){$c=fread($s,8192);if($c===""||$c===false)break;$r.=$c;}'
    . 'preg_match("#^HTTP/1.[01] (\\d+)#",$r,$m);echo ($m[1]??"0");';
$procs = [];
for ($i = 0; $i < 4; $i++) {
    $env = ['A106_CONC_BODY' => $concBody, 'A106_NOTIFY_SECRET' => $secret,
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
    $procs[] = proc_open(['php', '-r', $concCode],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $procPipes[] = $pipes;
}
$codes = [];
foreach ($procs as $i => $pr) {
    $codes[] = trim((string)stream_get_contents($procPipes[$i][1]));
    fclose($procPipes[$i][1]); fclose($procPipes[$i][2]);
    proc_close($pr);
}
sort($codes);
ck('R8d 4 duplikat konkuren sesudah settlement: semua ACK 200, 1 baris, nol kredit kedua',
    $codes === ['200', '200', '200', '200']
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A106-E1'") === 1
    && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-T1'") === 1,
    'codes=' . implode(',', $codes));

// Tamper tuple tersimpan: proyeksi tidak boleh ACK palsu.
$opOrig = q1($wg, "SELECT result_json FROM paylist_manual_operations WHERE payment_id=$pid1");
$opTamper = str_replace('089900000101', '089900000199', (string)$opOrig['result_json']);
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $opTamper, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8e tuple target ditamper admin iso: duplikat 500 park nol efek (proyeksi silang-periksa, bukan ACK palsu)',
    $r[0] === 500 && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$origJson = (string)$opOrig['result_json'];
$stT->bind_param('si', $origJson, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8f tuple dipulihkan persis: duplikat ACK 200 lagi idempoten',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// Audit102 integrasi R1 composed: mutasi candidates saja
// (hash tersimpan utuh) wajib 500 park, pulih ACK 200.
$opDoc = json_decode((string)$opOrig['result_json'], true);
$opDoc['tuple']['candidates'] = [424242];
$opMut = json_encode($opDoc, JSON_UNESCAPED_SLASHES);
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $opMut, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8g mutasi candidates saja hash tersimpan utuh: duplikat 500 park nol efek (hash kanonis penuh R1)',
    $r[0] === 500 && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-T1'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$opDoc = json_decode((string)$opOrig['result_json'], true);
$opDoc['tuple']['ledger_snapshot_ids'] = [424243];
$opMut = json_encode($opDoc, JSON_UNESCAPED_SLASHES);
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $opMut, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8h mutasi ledger_snapshot_ids saja hash tersimpan utuh: duplikat 500 park nol efek',
    $r[0] === 500 && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $origJson, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A106-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8i tuple dipulihkan sesudah mutasi candidates/snapshot: ACK 200 lagi',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== C: pelanggan biasa WG =====
[$pidC, $amtC] = fixtureCustomer(999910101, 100000, 112, 'A106-C1');
$r = postNotify('A106-EC1', $amtC, $T_WG, sprintf($X_WG, $fmt($amtC)));
$rowC = logRow('A106-EC1');
$pelC0 = q1($wg, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=999910101");
ck('C1 notify HTTP principal pelanggan tunggal: 200 ambiguous candidates=1 karantina terikat, UNPAID poin/masa/ledger utuh',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && ($rowC['matched_id_pelanggan'] ?? null) === '999910101'
    && (int)($rowC['matched_id_payment'] ?? 0) === $pidC
    && empty($rowC['applied_at']) && payStatus($pidC) === 'UNPAID'
    && (int)$pelC0['poin'] === 7 && (int)$pelC0['masa_aktif'] === 5
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910101") === 0,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowC));
$logC = (int)($rowC['id'] ?? 0);
$r = postNotify('A106-EC1', $amtC, $T_WG, sprintf($X_WG, $fmt($amtC)));
ck('C2 duplikat pelanggan sebelum release: 200 ambiguous ikatan lestari nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (logRow('A106-EC1')['matched_id_pelanggan'] ?? null) === '999910101'
    && payStatus($pidC) === 'UNPAID'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910101") === 0,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$rel = cli(relArgs($logC, $pidC, '999910101', 'A106-BUKTI-C1-1101'));
$pelC = q1($wg, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=999910101");
ck('C3 release pelanggan tepat sekali: PAID ledger 1 poin 7->17 masa 5->35',
    !empty($rel['ok']) && !empty($rel['applied']) && payStatus($pidC) === 'PAID'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910101") === 1
    && (int)$pelC['poin'] === 17 && (int)$pelC['masa_aktif'] === 35,
    json_encode($rel) . ' pel=' . json_encode($pelC));
$r = postNotify('A106-EC1', $amtC, $T_WG, sprintf($X_WG, $fmt($amtC)));
$pelC2 = q1($wg, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=999910101");
ck('C4 duplikat notify sesudah settlement pelanggan: ACK 200 matched, ledger/poin/masa nol efek kedua',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && ($r[1]['match']['id_pelanggan'] ?? null) === '999910101'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910101") === 1
    && (int)$pelC2['poin'] === 17 && (int)$pelC2['masa_aktif'] === 35,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('A106-EC1', $amtC + 5, $T_WG, sprintf($X_WG, $fmt($amtC + 5)));
ck('C5 duplikat tamper sesudah settlement pelanggan: 500 park nol efek',
    $r[0] === 500
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910101") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== K: tabrakan topup/pelanggan nominal sama =====
[$mitraK, $pidK, $amtK] = fixtureTopup('089900000102', 'Mitra A106-K', 3000, 75000, 113, 'A106-K1');
[$pidKC, $amtKC] = fixtureCustomer(999910102, 75000, 113, 'A106-K2');
$r = postNotify('A106-EK', $amtK, $T_WG, sprintf($X_WG, $fmt($amtK)));
$rowK = logRow('A106-EK');
ck('K1 tabrakan nominal: 200 ambiguous candidates=2 tak terikat, keduanya UNPAID nol kredit',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 2
    && ($rowK['matched_id_payment'] ?? null) === null
    && ($rowK['matched_id_pelanggan'] ?? null) === null
    && saldoMitra($mitraK) === 3000 && payStatus($pidK) === 'UNPAID'
    && payStatus($pidKC) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowK));
$r = postNotify('A106-EK', $amtK, $T_WG, sprintf($X_WG, $fmt($amtK)));
ck('K2 duplikat tabrakan: 200 ambiguous tetap tak terikat nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (logRow('A106-EK')['matched_id_payment'] ?? null) === null
    && saldoMitra($mitraK) === 3000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== D: 08... vs 8... terikat persis =====
[$mitraD1, $pidD1, $amtD1] = fixtureTopup('089900000103', 'Mitra A106-D1', 1000, 60000, 114, 'A106-D1');
[$mitraD2, $pidD2, $amtD2] = fixtureTopup('89900000103', 'Mitra A106-D2', 2000, 65000, 115, 'A106-D2');
$rD1 = postNotify('A106-ED1', $amtD1, $T_WG, sprintf($X_WG, $fmt($amtD1)));
$rD2 = postNotify('A106-ED2', $amtD2, $T_WG, sprintf($X_WG, $fmt($amtD2)));
ck('D1 08... vs 8... karantina terikat STRING masing-masing persis, nol kredit',
    $rD1[0] === 200 && $rD2[0] === 200
    && (logRow('A106-ED1')['matched_id_pelanggan'] ?? null) === '089900000103'
    && (logRow('A106-ED2')['matched_id_pelanggan'] ?? null) === '89900000103'
    && saldoMitra($mitraD1) === 1000 && saldoMitra($mitraD2) === 2000,
    'http=' . $rD1[0] . '/' . $rD2[0]);
$rel = cli(relArgs((int)logRow('A106-ED1')['id'], $pidD1, '089900000103', 'A106-BUKTI-D1-1101'));
$r = postNotify('A106-ED1', $amtD1, $T_WG, sprintf($X_WG, $fmt($amtD1)));
ck('D2 release 08... saja + duplikat ACK 200: D1 terkredit tepat sekali, D2 utuh UNPAID',
    !empty($rel['applied']) && $r[0] === 200
    && ($r[1]['match']['id_pelanggan'] ?? null) === '089900000103'
    && saldoMitra($mitraD1) === 61000 && saldoMitra($mitraD2) === 2000
    && payStatus($pidD2) === 'UNPAID',
    json_encode($rel) . ' dup=' . json_encode($r[1]));

// ===== U: UNKNOWN commit ekonomi topup =====
[$mitraU, $pidU, $amtU] = fixtureTopup('089900000104', 'Mitra A106-U', 4000, 55000, 116, 'A106-U1');
$r = postNotify('A106-EU', $amtU, $T_WG, sprintf($X_WG, $fmt($amtU)));
$rowU = logRow('A106-EU');
ck('U1 karantina terikat topup UNKNOWN-fixture via HTTP principal',
    $r[0] === 200 && ($rowU['matched_id_pelanggan'] ?? null) === '089900000104'
    && saldoMitra($mitraU) === 4000,
    'http=' . $r[0] . ' row=' . json_encode($rowU));
setRole('operator', true);
$relU = cli(relArgs((int)$rowU['id'], $pidU, '089900000104', 'A106-BUKTI-U1-1101'),
    'PAYLIST_AUDIT87_INJECT=ack_lost:2 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
setRole('operator', false);
ck('U2 UNKNOWN sesudah commit ekonomi: applied=null, ekonomi tepat sekali',
    array_key_exists('applied', $relU) && $relU['applied'] === null
    && ($relU['commit_status'] ?? '') === 'UNKNOWN'
    && payStatus($pidU) === 'PAID' && saldoMitra($mitraU) === 59000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-U1'") === 1,
    json_encode($relU) . ' saldo=' . saldoMitra($mitraU));
$r = postNotify('A106-EU', $amtU, $T_WG, sprintf($X_WG, $fmt($amtU)));
ck('U3 duplikat notify sesudah UNKNOWN settlement: ACK 200 matched nol kredit kedua',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && ($r[1]['match']['id_pelanggan'] ?? null) === '089900000104'
    && saldoMitra($mitraU) === 59000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-U1'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$relU2 = cli(relArgs((int)$rowU['id'], $pidU, '089900000104', 'A106-BUKTI-U1-1101'));
ck('U4 retry release sesudah UNKNOWN tuple identik nol efek kedua',
    saldoMitra($mitraU) === 59000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-U1'") === 1,
    json_encode($relU2));

// ===== S: Shopee receipt watch anchor via principal =====
[$pidS, $amtS] = fixtureCustomer(999910106, 80000, 117, 'A106-S1');
$txtS = 'Rp' . $fmt($amtS) . ' diterima. transaksi 998877665544';
$r = postNotify('A106-ES', $amtS, 'ShopeePay Merchant', $txtS, true, 'com.shopeepay.merchant-sintetis');
$rowS = logRow('A106-ES');
$watchS = q1($wg, "SELECT provider,log_id FROM paylist_evidence_watch WHERE digits='998877665544'");
ck('S1 notify Shopee principal: karantina terikat candidates=1 + watch anchor auto tertanam, nol kredit',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && (int)($rowS['matched_id_payment'] ?? 0) === $pidS
    && ($watchS['provider'] ?? '') === 'auto'
    && (int)($watchS['log_id'] ?? 0) === (int)$rowS['id']
    && payStatus($pidS) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' watch=' . json_encode($watchS));
$r = postNotify('A106-ES', $amtS, 'ShopeePay Merchant', $txtS, true, 'com.shopeepay.merchant-sintetis');
ck('S2 duplikat Shopee sebelum release: 200 ambiguous ikatan lestari',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && payStatus($pidS) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$rel = cli(relArgs((int)$rowS['id'], $pidS, '999910106', '998877665544', 'Izzudin', 'shopeepay'));
$r = postNotify('A106-ES', $amtS, 'ShopeePay Merchant', $txtS, true, 'com.shopeepay.merchant-sintetis');
ck('S3 release Shopee berbukti digit sama + duplikat ACK 200 matched ledger tepat 1',
    !empty($rel['applied']) && payStatus($pidS) === 'PAID'
    && $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910106") === 1,
    json_encode($rel) . ' dup=' . json_encode($r[1]));

// ===== Audit106-A: writer receipt claim + R2 langsung =====
$claimS = q1($wg, "SELECT log_id, account FROM paylist_receipt_claims WHERE receipt_ref='shopee:998877665544'");
ck('S4 writer receipt claim tepat 1 milik log Shopee sah (klaim atomik writer)',
    $claimS !== null && (int)$claimS['log_id'] === (int)$rowS['id']
    && qn($wg, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:998877665544'") === 1,
    json_encode($claimS));
$ncR2 = sslConn($WG_HOST, 'paylist_notify_wg', 'A106_NOTIFY_WG_PW', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
$r2ok = $ncR2 !== null;
if ($ncR2) {
    if ($ncR2->query("INSERT INTO paylist_evidence_watch (digits,account,provider,log_id,target_id) VALUES ('998877665540','warganet','gopay',424242,777)") !== false) $r2ok = false;
    if ($ncR2->query("INSERT INTO paylist_receipt_claims (receipt_ref,log_id,account) VALUES ('shopee:111111111111',1,'warganet')") !== false) $r2ok = false;
    $ncR2->close();
}
ck('S5 R2 notify INSERT watch langsung + INSERT receipt claim langsung ditolak efektif', $r2ok);

// ===== E: EXPIRED eligible / lewat retensi =====
$expOk = gmdate('Y-m-d H:i:s', time() - 86400);
$dlOk = gmdate('Y-m-d H:i:s', time() + 29 * 86400);
[$pidE, $amtE] = fixtureCustomer(999910107, 90000, 118, 'A106-E1X',
    ['status' => 'EXPIRED', 'expired_at' => $expOk, 'code_retired_at' => null,
     'merchant_id_snapshot' => '__default__', 'retention_deadline_utc' => $dlOk]);
$r = postNotify('A106-EE', $amtE, $T_WG, sprintf($X_WG, $fmt($amtE)));
ck('E1 EXPIRED dalam retensi (snapshot deadline): karantina terikat candidates=1 tanpa grant retention_config',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && (int)(logRow('A106-EE')['matched_id_payment'] ?? 0) === $pidE
    && payStatus($pidE) === 'EXPIRED',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$dlPast = gmdate('Y-m-d H:i:s', time() - 3600);
[$pidE2, $amtE2] = fixtureCustomer(999910108, 95000, 119, 'A106-E2X',
    ['status' => 'EXPIRED', 'expired_at' => $expOk, 'code_retired_at' => null,
     'merchant_id_snapshot' => '__default__', 'retention_deadline_utc' => $dlPast]);
$r = postNotify('A106-EE2', $amtE2, $T_WG, sprintf($X_WG, $fmt($amtE2)));
ck('E2 EXPIRED lewat deadline: route-hold candidates=0 tak terikat nol kredit',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 0
    && (logRow('A106-EE2')['matched_id_payment'] ?? null) === null
    && payStatus($pidE2) === 'EXPIRED',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== G: tombstone + generasi (grant terbaca, bukan bypass) =====
[$pidG1, $amtG1] = fixtureCustomer(999910109, 70000, 120, 'A106-G1');
insertGeneric($wg, 'paylist_legacy_tombstone_total',
    ['total' => $amtG1, 'mod' => $amtG1 % 1000, 'origin' => 'a106-iso',
     'retired_at' => '2026-12-01 00:00:00', 'note' => 'a106']);
$r = postNotify('A106-EG1', $amtG1, $T_WG, sprintf($X_WG, $fmt($amtG1)));
ck('G1 nominal legacy-tombstone: route-hold candidates=0 tak terikat (tombstone SELECT principal bekerja)',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 0
    && (logRow('A106-EG1')['matched_id_payment'] ?? null) === null
    && payStatus($pidG1) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
[$pidG2, $amtG2] = fixtureCustomer(999910110, 72000, 121, 'A106-G2');
insertGeneric($wg, 'paylist_code_tombstone',
    ['invoice_id' => 999999, 'expected_nominal' => $amtG2]);
$r = postNotify('A106-EG2', $amtG2, $T_WG, sprintf($X_WG, $fmt($amtG2)));
ck('G2 nominal code-tombstone milik invoice lain: route-hold candidates=0 tak terikat',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 0
    && (logRow('A106-EG2')['matched_id_payment'] ?? null) === null
    && payStatus($pidG2) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
[$pidG3, $amtG3] = fixtureCustomer(999910111, 68000, 122, 'A106-G3', [], false);
$r = postNotify('A106-EG3', $amtG3, $T_WG, sprintf($X_WG, $fmt($amtG3)));
$rowG3 = logRow('A106-EG3');
ck('G3 kandidat tanpa generasi alokasi: tahan temporal ambiguous tak terikat nol kredit (generasi SELECT bekerja)',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($rowG3['matched_id_payment'] ?? null) === null
    && payStatus($pidG3) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowG3));

// ===== V: v2 normal customer karantina terikat HTTP =====
$pelV = 999910201; $baseV = 100000; $kodeV = 211;
$amtV = $amtOf($baseV, $kodeV);
insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pelV,
    'nama_pelanggan' => 'A106 Test', 'layanan' => 'A106-Profile',
    'email' => "a106-$pelV@example.invalid",
    'email2' => "a1062-$pelV@example.invalid",
    'no_hp' => '6280000000024', 'no_hp2' => '6280000000025',
    'username' => "a106-$pelV", 'tagihan' => $baseV,
    'password' => 'A106-fixture', 'status_pembayaran' => 'UNPAID',
    'poin' => 7, 'router' => 'A106-FAKE', 'masa_aktif' => 5]);
$pidV = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A106-$pelV-$kodeV",
    'id_pelanggan' => $pelV, 'nama_pelanggan' => 'A106 Test',
    'layanan' => 'A106-Profile', 'tagihan' => $baseV, 'total_tagihan' => $baseV,
    'status' => 'UNPAID', 'kode_unik' => $kodeV,
    'tanggal_terbit' => '2026-11-01 00:00:00']);
try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidV,$kodeV,$amtV,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) { echo "WARN gen v2: " . $e->getMessage() . "\n"; }
$r = postNotify('A106-EV', $amtV, 'ShopeePay Merchant',
    'Rp' . $fmt($amtV) . ' diterima di Netter.', true, 'id.co.shopee.pay',
    $NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php');
$rowV = q1($v2, "SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at FROM qris_notif_log WHERE dedupe_key='A106-EV'");
ck('V1 notify HTTP principal v2 pelanggan tunggal: 200 ambiguous karantina terikat proforma persis, nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($rowV['matched_id_proforma'] ?? 0) === $pidV
    && (int)($rowV['matched_id_pelanggan'] ?? 0) === $pelV
    && empty($rowV['applied_at'])
    && (q1($v2, "SELECT status FROM proforma WHERE id=$pidV")['status'] ?? '') === 'UNPAID'
    && qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV") === 0,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowV));
$r = postNotify('A106-EV', $amtV, 'ShopeePay Merchant',
    'Rp' . $fmt($amtV) . ' diterima di Netter.', true, 'id.co.shopee.pay',
    $NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php');
ck('V2 duplikat v2 sebelum release: 200 ambiguous ikatan lestari 1 baris nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A106-EV'") === 1
    && (q1($v2, "SELECT status FROM proforma WHERE id=$pidV")['status'] ?? '') === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$nc2 = sslConn($V2_HOST, 'qris_notify_v2', 'A106_NOTIFY_V2_PW', 'a106_v2_iso', "$ROOT/authority/ca-v2.pem");
$negV = $nc2 !== null;
foreach (["SELECT result_json FROM qris_release_operations LIMIT 1",
          "UPDATE qris_manual_releases SET consumed_at=NULL",
          "DELETE FROM qris_notif_log WHERE id=918"] as $sql) {
    if (!$nc2 || $nc2->query($sql) !== false) $negV = false;
}
$posV = $nc2
    && $nc2->query("SELECT total FROM paylist_legacy_tombstone_total LIMIT 1") !== false
    && $nc2->query("SELECT state, tuple_evidence_sha256 FROM qris_notify_tuple_status LIMIT 1") !== false;
ck('V3 principal v2: legacy tombstone+view terbaca; ops mentah/tulis releases/DELETE log ditolak',
    $posV === true && $negV, $nc2 ? $nc2->error : 'koneksi gagal');
if ($nc2) $nc2->close();


// ===== X: composed restricted roles (audit106) =====
function denyAll($conn, $sqls) {
    if (!$conn) return [false, 'koneksi gagal'];
    $bad = [];
    foreach ($sqls as $sql) {
        $r = $conn->query($sql);
        $errno = $conn->errno;
        if ($r !== false) $bad[] = "LOLOS: $sql";
        elseif (!in_array($errno, [1142, 1143], true))
            $bad[] = "errno=$errno bukan privilege-denial: $sql (" . $conn->error . ")";
    }
    return [$bad === [], implode('; ', $bad)];
}
$ncX = sslConn($WG_HOST, 'paylist_notify_wg', 'A106_NOTIFY_WG_PW', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
[$okX, $detX] = denyAll($ncX, [
    "UPDATE payment SET status='PAID' WHERE id=$pid1",
    "UPDATE pelanggan SET masa_aktif=99 WHERE id_pelanggan=999910101",
    "UPDATE pelanggan SET poin=99 WHERE id_pelanggan=999910101",
    "UPDATE mitra SET saldo=saldo+1000 WHERE id_mitra=$mitra1",
    "INSERT INTO pemasukan (id_pelanggan) VALUES (999910101)",
    "INSERT INTO pemasukan_hotspot (idtrx,id_pelanggan,tagihan) VALUES ('A106-JAHAT',999910101,1)",
    "INSERT INTO saldo_history (username) VALUES ('A106-JAHAT')",
    "INSERT INTO paylist_effect_outbox (log_id,source,kind,payload) VALUES ($log1,'a106','wa','x')",
    "UPDATE paylist_log SET applied_at=NOW() WHERE id=$log1",
    "INSERT INTO paylist_manual_operations (operation_key_hash) VALUES ('a106jahat')",
    "UPDATE paylist_manual_releases SET consumed_at=NULL",
    "INSERT INTO paylist_evidence_bindings (evidence_key,log_id,target_id,action,bound_by) VALUES ('x',1,1,'a','b')",
    "UPDATE paylist_alert_outbox SET status='sent'",
    "INSERT INTO report (keterangan) VALUES ('a106-jahat')",
    "DELETE FROM payment WHERE id=$pid1",
]);
ck('X1 notify WG tulis finansial langsung ditolak privilege (settlement/masa/poin/saldo/ledger/effect/applied_at/ops/releases/bindings/alert-claim/report/DELETE)',
    $okX && saldoMitra($mitra1) === 57000, $detX);
$posX = $ncX
    && $ncX->query("SELECT status FROM payment WHERE id=$pid1") !== false
    && $ncX->query("SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=999910101") !== false
    && $ncX->query("SELECT saldo FROM mitra WHERE id_mitra=$mitra1") !== false;
ck('X2 notify WG baca matcher payment/pelanggan/mitra tetap jalan (read-only)', $posX === true,
    $ncX ? $ncX->error : 'koneksi gagal');
if ($ncX) $ncX->close();
$ncX2 = sslConn($V2_HOST, 'qris_notify_v2', 'A106_NOTIFY_V2_PW', 'a106_v2_iso', "$ROOT/authority/ca-v2.pem");
[$okX, $detX] = denyAll($ncX2, [
    "UPDATE proforma SET status='PAID' WHERE id=$pidV",
    "UPDATE pelanggan SET masa_aktif=99 WHERE id_pelanggan=$pelV",
    "UPDATE pelanggan SET poin=99 WHERE id_pelanggan=$pelV",
    "INSERT INTO pemasukan (id_pelanggan) VALUES ($pelV)",
    "INSERT INTO qris_effect_outbox (log_id,source,kind,payload) VALUES (1,'a106','wa','x')",
    "UPDATE qris_notif_log SET applied_at=NOW() WHERE dedupe_key='A106-EV'",
    "INSERT INTO qris_release_operations (operation_key_hash,account,actor,payment_id,id_pelanggan) VALUES ('a106jahat','x','x',1,1)",
    "UPDATE qris_manual_releases SET consumed_at=NULL",
    "INSERT INTO qris_evidence_bindings (evidence_key,log_id,target_id,action,bound_by) VALUES ('x',1,1,'a','b')",
    "UPDATE qris_alert_outbox SET status='sent'",
    "INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidV,211,$amtV,'alloc',NOW())",
    "INSERT INTO paylist_code_tombstone (expected_nominal,invoice_id) VALUES (1,1)",
    "DELETE FROM proforma WHERE id=$pidV",
]);
ck('X3 notify v2 tulis finansial langsung ditolak privilege (proforma/masa/poin/ledger/effect/applied_at/ops/releases/bindings/alert-claim/generasi/tombstone/DELETE)',
    $okX, $detX);
if ($ncX2) $ncX2->close();
// Web umum: baca + nama saja, nol tulis finansial.
$webWg = sslConn($WG_HOST, 'a106_web_wg', 'A106_WEB_WG_PW', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
[$okX, $detX] = denyAll($webWg, [
    "UPDATE payment SET status='PAID' WHERE id=$pid1",
    "UPDATE pelanggan SET masa_aktif=99 WHERE id_pelanggan=999910101",
    "UPDATE mitra SET saldo=999999 WHERE id_mitra=$mitra1",
    "INSERT INTO pemasukan (id_pelanggan) VALUES (999910101)",
    "INSERT INTO paylist_effect_outbox (log_id,source,kind,payload) VALUES ($log1,'a106','wa','x')",
    "INSERT INTO paylist_log (dedupe_key) VALUES ('A106-WEB-JAHAT')",
    "SELECT result_json FROM paylist_manual_operations LIMIT 1",
]);
$webPos = $webWg
    && $webWg->query("SELECT status FROM payment WHERE id=$pid1") !== false
    && $webWg->query("UPDATE pelanggan SET nama_pelanggan='A106 Test' WHERE id_pelanggan=999910101") !== false;
ck('X4 web WG: tulis finansial/log/ops ditolak, baca settle + UPDATE nama_pelanggan saja jalan',
    $okX && $webPos === true, $detX);
if ($webWg) $webWg->close();
$webV2 = sslConn($V2_HOST, 'a106_web_v2', 'A106_WEB_V2_PW', 'a106_v2_iso', "$ROOT/authority/ca-v2.pem");
[$okX, $detX] = denyAll($webV2, [
    "UPDATE proforma SET status='PAID' WHERE id=$pidV",
    "UPDATE pelanggan SET masa_aktif=99 WHERE id_pelanggan=$pelV",
    "INSERT INTO pemasukan (id_pelanggan) VALUES ($pelV)",
    "INSERT INTO qris_effect_outbox (log_id,source,kind,payload) VALUES (1,'a106','wa','x')",
    "INSERT INTO qris_notif_log (dedupe_key) VALUES ('A106-WEB-JAHAT')",
    "SELECT result_json FROM qris_release_operations LIMIT 1",
]);
$webPos = $webV2
    && $webV2->query("SELECT status FROM proforma WHERE id=$pidV") !== false
    && $webV2->query("UPDATE pelanggan SET nama_pelanggan='A106 Test' WHERE id_pelanggan=$pelV") !== false;
ck('X5 web v2: tulis finansial/log/ops ditolak, baca proforma + UPDATE nama_pelanggan saja jalan',
    $okX && $webPos === true, $detX);
if ($webV2) $webV2->close();
// Worker: claim effect/alert sintetis saja, nol settlement.
$effWg = insertGeneric($wg, 'paylist_effect_outbox',
    ['log_id' => 918, 'source' => 'manual', 'kind' => 'email', 'payload' => '{}', 'status' => 'pending']);
$alWg = insertGeneric($wg, 'paylist_alert_outbox',
    ['log_id' => 918, 'wa_number' => '6280000000000', 'message' => 'a106 worker test', 'status' => 'pending']);
$wkWg = sslConn($WG_HOST, 'a106_worker_wg', 'A106_WORKER_WG_PW', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
$claimOk = false;
if ($wkWg) {
    $r1 = $wkWg->query("UPDATE paylist_effect_outbox SET status='sending',claimed_at=NOW(),claim_token='a106tok',attempts=attempts+1 WHERE id=$effWg AND status='pending'");
    $a1 = $wkWg->affected_rows;
    $r2 = $wkWg->query("UPDATE paylist_alert_outbox SET status='sending',claimed_at=NOW(),claim_token='a106tok',attempts=attempts+1 WHERE id=$alWg AND status='pending'");
    $a2 = $wkWg->affected_rows;
    $claimOk = $r1 !== false && $a1 === 1 && $r2 !== false && $a2 === 1;
}
[$okX, $detX] = denyAll($wkWg, [
    "UPDATE payment SET status='PAID' WHERE id=$pid1",
    "INSERT INTO pemasukan (id_pelanggan) VALUES (999910101)",
    "UPDATE mitra SET saldo=0 WHERE id_mitra=$mitra1",
    "INSERT INTO paylist_effect_outbox (log_id,source,kind,payload) VALUES ($log1,'a106','wa','x')",
    "INSERT INTO paylist_log (dedupe_key) VALUES ('A106-WORKER-JAHAT')",
    "UPDATE paylist_effect_outbox SET payload='x' WHERE id=$effWg",
]);
ck('X6 worker WG claim effect+alert sintetis tepat 1+1, tulis settlement/ledger/saldo/enqueue/log/payload ditolak',
    $claimOk && $okX, $detX);
if ($wkWg) $wkWg->close();
$wg->query("DELETE FROM paylist_effect_outbox WHERE id=$effWg");
$wg->query("DELETE FROM paylist_alert_outbox WHERE id=$alWg");
$effV2 = insertGeneric($v2, 'qris_effect_outbox',
    ['log_id' => 918, 'source' => 'manual', 'kind' => 'email', 'payload' => '{}', 'status' => 'pending']);
$alV2 = insertGeneric($v2, 'qris_alert_outbox',
    ['log_id' => 919, 'wa_number' => '6280000000000', 'message' => 'a106 worker test', 'status' => 'pending']);
$wkV2 = sslConn($V2_HOST, 'a106_worker_v2', 'A106_WORKER_V2_PW', 'a106_v2_iso', "$ROOT/authority/ca-v2.pem");
$claimOk = false;
if ($wkV2) {
    $r1 = $wkV2->query("UPDATE qris_effect_outbox SET status='sending',claimed_at=NOW(),claim_token='a106tok',attempts=attempts+1 WHERE id=$effV2 AND status='pending'");
    $a1 = $wkV2->affected_rows;
    $r2 = $wkV2->query("UPDATE qris_alert_outbox SET status='sending',claimed_at=NOW(),claim_token='a106tok',attempts=attempts+1 WHERE id=$alV2 AND status='pending'");
    $a2 = $wkV2->affected_rows;
    $claimOk = $r1 !== false && $a1 === 1 && $r2 !== false && $a2 === 1;
}
[$okX, $detX] = denyAll($wkV2, [
    "UPDATE proforma SET status='PAID' WHERE id=$pidV",
    "INSERT INTO pemasukan (id_pelanggan) VALUES ($pelV)",
    "INSERT INTO qris_effect_outbox (log_id,source,kind,payload) VALUES (1,'a106','wa','x')",
    "INSERT INTO qris_notif_log (dedupe_key) VALUES ('A106-WORKER-JAHAT')",
    "UPDATE qris_effect_outbox SET payload='x' WHERE id=$effV2",
]);
ck('X7 worker v2 claim effect+alert sintetis tepat 1+1, tulis settlement/ledger/enqueue/log/payload ditolak',
    $claimOk && $okX, $detX);
if ($wkV2) $wkV2->close();
$v2->query("DELETE FROM qris_effect_outbox WHERE id=$effV2");
$v2->query("DELETE FROM qris_alert_outbox WHERE id=$alV2");
// Definer login ditolak (kata sandi benar, dari jaringan iso
// host 172.% cocok) + kontrol kata sandi salah notify.
function loginProbe($host, $user, $pw, $db, $ca) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = mysqli_init();
    $c->ssl_set(null, null, $ca, null, null);
    $ok = $c->real_connect($host, $user, $pw, $db,
        $host === '172.39.0.1' ? 13307 : 3306, null,
        MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
    return [$ok === true, $c->connect_errno, $c->connect_error];
}
[$defOkWg, $defErrWg, $defMsgWg] = loginProbe($WG_HOST, 'a106_definer_wg',
    (string)getenv('A106_DEF_WG_PW'), 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
[$defOkV2, $defErrV2, $defMsgV2] = loginProbe($V2_HOST, 'a106_definer_v2',
    (string)getenv('A106_DEF_V2_PW'), 'a106_v2_iso', "$ROOT/authority/ca-v2.pem");
[$badOk, $badErr] = loginProbe($WG_HOST, 'paylist_notify_wg',
    'kata-sandi-salah-a106', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
ck('X8 definer login ditolak kedua billing kata sandi benar (locked), kontrol notify kata sandi salah juga ditolak',
    $defOkWg === false && $defOkV2 === false && $badOk === false,
    "wg errno=$defErrWg $defMsgWg | v2 errno=$defErrV2 $defMsgV2 | kontrol errno=$badErr");
// Kredensial writer tidak terjangkau web uid1002.
[$rcCfg, $outCfg] = sh('setpriv --reuid=1002 --regid=1006 --clear-groups --no-new-privs cat '
    . escapeshellarg($CFG_PATH));
$dbCfg = (string)@file_get_contents("$ROOT/html/db_config.php");
ck('X9 web uid1002 tidak bisa membaca config otoritas (kredensial writer/ro), db_config hanya principal notify',
    $rcCfg !== 0 && strpos($dbCfg, 'paylist_notify_wg') !== false
    && strpos($dbCfg, 'a106_writer') === false
    && strpos($dbCfg, 'a106_ro') === false,
    "rc=$rcCfg");

// ===== Audit106 item1: writer v2 aktual via executor CLI =====
$logV = (int)($rowV['id'] ?? 0);
$relV = cliV2(relArgs($logV, $pidV, (string)$pelV,
    'A106-BUKTI-V1-1101'));
$pelVRow = q1($v2, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
$rowV2 = q1($v2, "SELECT match_status,applied_at,receipt_ref FROM qris_notif_log WHERE dedupe_key='A106-EV'");
ck('V4 writer v2 aktual: release CLI executor settlement proforma PAID ledger1 poin7->17 masa5->35 applied_at terisi',
    !empty($relV['ok']) && !empty($relV['applied'])
    && (q1($v2, "SELECT status FROM proforma WHERE id=$pidV")['status'] ?? '') === 'PAID'
    && qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV") === 1
    && (int)$pelVRow['poin'] === 17 && (int)$pelVRow['masa_aktif'] === 35
    && !empty($rowV2['applied_at']),
    json_encode($relV) . ' row=' . json_encode($rowV2));
$r = postNotify('A106-EV', $amtV, 'ShopeePay Merchant',
    'Rp' . $fmt($amtV) . ' diterima di Netter.', true, 'id.co.shopee.pay',
    $NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php');
ck('V5 duplikat v2 SESUDAH release: ACK 200 matched nol kredit kedua',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV") === 1
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A106-EV'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$relV2 = cliV2(relArgs($logV, $pidV, (string)$pelV,
    'A106-BUKTI-V1-1101'));
$pelVRow2 = q1($v2, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pelV");
ck('V6 retry release v2 tuple identik idempoten: ledger/poin/masa tepat sekali',
    qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV") === 1
    && (int)$pelVRow2['poin'] === 17 && (int)$pelVRow2['masa_aktif'] === 35,
    json_encode($relV2));
// UNKNOWN v2: fixture kedua + fault injection sama pola U.
$pelV2 = 999910202; $baseV2 = 90000; $kodeV2 = 212;
$amtV2 = $amtOf($baseV2, $kodeV2);
insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pelV2,
    'nama_pelanggan' => 'A106 Test', 'layanan' => 'A106-Profile',
    'email' => "a106-$pelV2@example.invalid",
    'email2' => "a1062-$pelV2@example.invalid",
    'no_hp' => '6280000000027', 'no_hp2' => '6280000000028',
    'username' => "a106-$pelV2", 'tagihan' => $baseV2,
    'password' => 'A106-fixture', 'status_pembayaran' => 'UNPAID',
    'poin' => 7, 'router' => 'A106-FAKE', 'masa_aktif' => 5]);
$pidV2 = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A106-$pelV2-$kodeV2",
    'id_pelanggan' => $pelV2, 'nama_pelanggan' => 'A106 Test',
    'layanan' => 'A106-Profile', 'tagihan' => $baseV2,
    'total_tagihan' => $baseV2, 'status' => 'UNPAID',
    'kode_unik' => $kodeV2, 'tanggal_terbit' => '2026-11-01 00:00:00']);
try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidV2,$kodeV2,$amtV2,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) { echo "WARN gen v2b: " . $e->getMessage() . "\n"; }
$r = postNotify('A106-EV2', $amtV2, 'ShopeePay Merchant',
    'Rp' . $fmt($amtV2) . ' diterima di Netter.', true, 'id.co.shopee.pay',
    $NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php');
$rowVU = q1($v2, "SELECT id,matched_id_proforma FROM qris_notif_log WHERE dedupe_key='A106-EV2'");
ck('V7 karantina v2 fixture UNKNOWN terikat proforma nol kredit',
    $r[0] === 200 && (int)($rowVU['matched_id_proforma'] ?? 0) === $pidV2
    && qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV2") === 0,
    'http=' . $r[0] . ' row=' . json_encode($rowVU));
setRole('operator', true);
$relVU = cliV2(relArgs((int)$rowVU['id'], $pidV2, (string)$pelV2,
    'A106-BUKTI-V2-1101'),
    'PAYLIST_AUDIT87_INJECT=ack_lost:2 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
setRole('operator', false);
ck('V8 UNKNOWN v2 sesudah commit: applied=null ekonomi tepat sekali ledger1',
    array_key_exists('applied', $relVU) && $relVU['applied'] === null
    && ($relVU['commit_status'] ?? '') === 'UNKNOWN'
    && (q1($v2, "SELECT status FROM proforma WHERE id=$pidV2")['status'] ?? '') === 'PAID'
    && qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV2") === 1,
    json_encode($relVU));
$r = postNotify('A106-EV2', $amtV2, 'ShopeePay Merchant',
    'Rp' . $fmt($amtV2) . ' diterima di Netter.', true, 'id.co.shopee.pay',
    $NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php');
$relVU2 = cliV2(relArgs((int)$rowVU['id'], $pidV2, (string)$pelV2,
    'A106-BUKTI-V2-1101'));
ck('V9 duplikat+retry sesudah UNKNOWN v2: ACK matched, nol efek kedua',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV2") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1])
    . ' retry=' . json_encode($relVU2));

// ===== Audit106 item1 cabang matcher terjangkau =====
$r = postNotify('A106-EDIS', $amt1, 'GoPay Merchant',
    'Proses pencairan dana sebesar Rp' . $fmt($amt1) . ' telah selesai');
ck('B1 cabang pencairan/disbursement: tertahan bukan settlement, saldo/ledger utuh',
    $r[0] === 200 && (($r[1]['match']['status'] ?? '') !== 'matched'),
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$disRow = logRow('A106-EDIS');
ck('B1b pencairan nominal sama topup lunas: nol kredit kedua, bukan matched-applied',
    saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-T1'") === 1
    && empty($disRow['applied_at']),
    'row=' . json_encode($disRow));
$r = postNotify('A106-ESPENT', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
$spRow = logRow('A106-ESPENT');
ck('B2 cabang spent nominal sudah lunas dedupe baru: hold/ambiguous nol kredit kedua',
    saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A106-T1'") === 1
    && empty($spRow['applied_at']),
    'http=' . $r[0] . ' resp=' . json_encode($r[1])
    . ' row=' . json_encode($spRow));

// Legacy-pause: penanda jeda -> hold durabel tak terikat.
sh('touch ' . escapeshellarg("$ROOT/html/paylist/LEGACY_PAUSE"));
$r = postNotify('A106-EPAUSE', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
sh('rm -f ' . escapeshellarg("$ROOT/html/paylist/LEGACY_PAUSE"));
$pauseRow = logRow('A106-EPAUSE');
ck('B3 cabang legacy-pause: hold ambiguous tak terikat nol kredit, penanda dibersihkan',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($pauseRow['matched_id_payment'] ?? null) === null
    && empty($pauseRow['applied_at']) && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1])
    . ' row=' . json_encode($pauseRow));


// ===== Audit106 item4: INSERT fabrication column-level =====
$ncI = sslConn($WG_HOST, 'paylist_notify_wg', 'A106_NOTIFY_WG_PW', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
[$okI, $detI] = denyAll($ncI, [
    "INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json,applied_at) VALUES ('A106','x',1,'','','2026-12-19 12:00:00','A106-JAHAT-APPLIED','matched','{}',NOW())",
    "INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json,matched_id_payment,matched_id_pelanggan) VALUES ('A106','x',1,'','','2026-12-19 12:00:00','A106-JAHAT-BIND','matched','{}',$pid1,'089900000101')",
    "INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES (918,'A106','x',1,'','','2026-12-19 12:00:00','A106-JAHAT-ID','matched','{}')",
    "INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json,receipt_ref) VALUES ('A106','x',1,'','','2026-12-19 12:00:00','A106-JAHAT-RCPT','matched','{}','shopee:111')",
    "INSERT INTO paylist_alert_outbox (log_id,wa_number,message,status) VALUES ($log1,'628','x','sent')",
    "INSERT INTO paylist_alert_outbox (log_id,wa_number,message,sent_at) VALUES ($log1,'628','x',NOW())",
    "INSERT INTO paylist_alert_outbox (log_id,wa_number,message,claimed_at,claim_token) VALUES ($log1,'628','x',NOW(),'tok')",
]);
ck('X10 notify WG INSERT fabrikasi applied/ikatan/id/receipt/alert-sent ditolak column-level',
    $okI, $detI);
// Payload sah tetap bisa INSERT (hold durabel) + ODKU id=id.
$insHold = $ncI && $ncI->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A106','synthetic',12345,'','','2026-12-19 12:00:00','A106-HOLD-INS','logged','{}') ON DUPLICATE KEY UPDATE id=id");
$insHold2 = $ncI && $ncI->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A106','synthetic',12345,'','','2026-12-19 12:00:00','A106-HOLD-INS','logged','{}') ON DUPLICATE KEY UPDATE id=id");
$insAlert = $ncI && $ncI->query("INSERT IGNORE INTO paylist_alert_outbox (log_id,wa_number,message) VALUES ($log1,'6280000000000','a106-alert-sah')");
$alertRow = q1($wg, "SELECT status,sent_at FROM paylist_alert_outbox WHERE message='a106-alert-sah'");
ck('X11 INSERT payload sah log+alert column-level jalan, ODKU id=id, alert lahir belum terkirim',
    $insHold === true && $insHold2 === true && $insAlert === true
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A106-HOLD-INS' AND applied_at IS NULL") === 1
    && ($alertRow['status'] ?? '') !== 'sent'
    && empty($alertRow['sent_at']),
    'alert=' . json_encode($alertRow) . ' err=' . ($ncI ? $ncI->error : 'conn'));
if ($ncI) $ncI->close();
$ncI2 = sslConn($V2_HOST, 'qris_notify_v2', 'A106_NOTIFY_V2_PW', 'a106_v2_iso', "$ROOT/authority/ca-v2.pem");
[$okI, $detI] = denyAll($ncI2, [
    "INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json,applied_at) VALUES ('A106','x',1,'','','2026-12-19 12:00:00','A106-JAHAT-V2-APPLIED','matched','{}',NOW())",
    "INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json,matched_id_proforma,matched_id_pelanggan) VALUES ('A106','x',1,'','','2026-12-19 12:00:00','A106-JAHAT-V2-BIND','matched','{}',$pidV,$pelV)",
    "INSERT INTO qris_alert_outbox (log_id,wa_number,message,status,sent_at) VALUES (1,'628','x','sent',NOW())",
]);
ck('X12 notify v2 INSERT fabrikasi applied/ikatan/alert-sent ditolak column-level',
    $okI, $detI);
if ($ncI2) $ncI2->close();
// Fabrikasi match_status saja (kolom payload) bukan ACK terminal:
$ncI3 = sslConn($WG_HOST, 'paylist_notify_wg', 'A106_NOTIFY_WG_PW', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
$fab = $ncI3 && $ncI3->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A106','com.gojek.gopaymerchant',$amt1,'GoPay Merchant','Rp" . $fmt($amt1) . " di Intermedia Network Solution.','2026-12-19 12:00:00','A106-FAB-STATUS','matched','{}')");
if ($ncI3) $ncI3->close();
$r = postNotify('A106-FAB-STATUS', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('X13 match_status fabrikasi tanpa applied/ikatan bukan ACK matched terminal, nol kredit',
    $fab === true
    && !(($r[1]['match']['status'] ?? '') === 'matched')
    && saldoMitra($mitra1) === 57000
    && empty(logRow('A106-FAB-STATUS')['applied_at']),
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));


// ===== M/J: marker + journal + invarian =====
$wr = sslConn($WG_HOST, 'a106_writer_wg', 'A106_WR_WG_PW', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
$nc = sslConn($WG_HOST, 'paylist_notify_wg', 'A106_NOTIFY_WG_PW', 'a106_wg_iso', "$ROOT/authority/ca-wg.pem");
$markerHash = hash('sha256', 'audit106-marker-principal-sintetis');
$insOk = $wr && $wr->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('A106','synthetic',$amt1,'','','2026-12-19 12:00:00','audit85-handoff:$markerHash','ambiguous','089900000101',$pid1,'{}')");
$noopOk = $nc && $nc->query("UPDATE paylist_log SET id=id WHERE dedupe_key='audit85-handoff:$markerHash'");
$spaceOk = $nc && $nc->query("UPDATE paylist_log SET matched_id_pelanggan='089900000101 ' WHERE dedupe_key='audit85-handoff:$markerHash'");
$stripOk = $nc && $nc->query("UPDATE paylist_log SET matched_id_pelanggan='89900000101' WHERE dedupe_key='audit85-handoff:$markerHash'");
$markerRow = logRow("audit85-handoff:$markerHash");
ck('M1 trigger marker: no-op principal lolos; mutasi spasi-ekor/nol-depan ditolak byte-exact',
    $insOk === true && $noopOk === true && $spaceOk === false && $stripOk === false
    && ($markerRow['matched_id_pelanggan'] ?? null) === '089900000101',
    "ins=" . var_export($insOk, true) . " noop=" . var_export($noopOk, true)
    . " row=" . json_encode($markerRow));
$wg->query("DELETE FROM paylist_log WHERE dedupe_key='audit85-handoff:$markerHash'");
if ($wr) $wr->close();
if ($nc) $nc->close();
$relJ = cli('--journal-reconcile --actor=Izzudin');
ck('J1 journal-reconcile scan PASS sesudah settlement principal',
    !empty($relJ['ok']), json_encode($relJ));
ck('J2 invarian 918/919/920 lestari + outbox attempts 0 nol dispatch',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
    && qn($wg, "SELECT COALESCE(SUM(attempts),0) n FROM paylist_effect_outbox") === 0
    && qn($v2, "SELECT COALESCE(SUM(attempts),0) n FROM qris_effect_outbox") === 0);
echo "AUDIT106 composed harness PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
