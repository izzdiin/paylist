<?php
// Audit101-A principal notify HTTP aktual: kandidat composed
// A95 + patch topup string audit100 + patch duplicate
// view-proyeksi + delta grant sempit, iso laptopgrt2.
// Karantina terikat via HTTP principal notify asli (web
// uid1002, db_config principal saja), release CLI authority
// asli operator uid1000, duplikat sesudah settlement ACK
// 200 idempoten durabel topup + pelanggan biasa (R8).
// Produksi/staging live tidak disentuh, release OFF di luar
// iso, nol dispatch (outbox attempts 0).
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.37.0.1'; $V2_HOST = '172.37.0.99';
$NONEXEC = '172.37.0.101';
$EXEC_PORT = 18737; $NONEXEC_PORT = 18738;
$ROOT = '/srv/a104';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$secret = (string)(getenv('A104_NOTIFY_SECRET') ?: '');
if ($secret === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT104-A target-version harness mulai waktu=" . date('c') . "\n";
$pass = 0; $fail = 0;
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }
function adminConn($host, $user, $passEnv, $db) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    return new mysqli($host, $user, (string)getenv($passEnv), $db, $host === '172.37.0.1' ? 13306 : 3306);
}
$wg = adminConn($WG_HOST, 'a104_admin_wg', 'A104_ADMIN_WG_PW', 'a104_wg_iso');
$v2 = adminConn($V2_HOST, 'a104_admin_v2', 'A104_ADMIN_V2_PW', 'a104_v2_iso');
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
    $body = json_encode(['type' => 'payment', 'device' => 'A104',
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
        'email' => "$idtrx@example.invalid", 'alamat' => 'A104', 'bank' => 'A104',
        'no_rek' => 'A104', 'saldo' => $saldo, 'refcode' => $idtrx]);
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
        'nama_pelanggan' => 'A104 Test', 'layanan' => 'A104-Profile',
        'email' => "a104-$pel@example.invalid", 'no_hp' => '6280000000026',
        'username' => "a104-$pel", 'tagihan' => $base,
        'password' => 'A104-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A104-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', array_merge(['idtrx' => $idtrx,
        'id_pelanggan' => (string)$pel, 'nama_pelanggan' => 'A104 Test',
        'layanan' => 'A104-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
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
    $ok = $c->real_connect($host, $user, (string)getenv($passEnv), $db, $host === '172.37.0.1' ? 13306 : 3306, null,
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
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A104','synthetic',NULL,'','',NULL,'A104-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A104','synthetic',NULL,'','','','A104-SEED-$id','logged','{}')");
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
$nc = sslConn($WG_HOST, 'paylist_notify_wg', 'A104_NOTIFY_WG_PW', 'a104_wg_iso', "$ROOT/authority/ca-wg.pem");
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
    "CREATE TABLE a104_jahat (x INT)",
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
[$mitra1, $pid1, $amt1] = fixtureTopup('089900000101', 'Mitra A104-1', 7000, 50000, 111, 'A104-T1');
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)), false);
ck('T0 ingress tanpa secret 401 nol baris nol kredit',
    $r[0] === 401 && logRow('A104-E1') === null && saldoMitra($mitra1) === 7000,
    'http=' . $r[0]);
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
$row1 = logRow('A104-E1');
ck('T1 notify HTTP principal topup tunggal: 200 ambiguous candidates=1 karantina TERIKAT 089900000101/payment persis, nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && ($row1['match_status'] ?? '') === 'ambiguous'
    && ($row1['matched_id_pelanggan'] ?? null) === '089900000101'
    && (int)($row1['matched_id_payment'] ?? 0) === $pid1
    && empty($row1['applied_at']) && saldoMitra($mitra1) === 7000
    && payStatus($pid1) === 'UNPAID'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-T1'") === 0
    && qn($wg, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=" . (int)$row1['id']) === 0,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($row1));
$log1 = (int)($row1['id'] ?? 0);
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
$row1b = logRow('A104-E1');
ck('T2 duplikat sebelum release: 200 ambiguous ikatan lestari tepat 1 baris nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A104-E1'") === 1
    && ($row1b['matched_id_pelanggan'] ?? null) === '089900000101'
    && (int)($row1b['matched_id_payment'] ?? 0) === $pid1
    && saldoMitra($mitra1) === 7000 && payStatus($pid1) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('A104-E1', $amt1 + 1, $T_WG, 'Rp beda di Intermedia Network Solution.');
ck('T3 duplikat payload beda sebelum release: 500 park nol kredit ikatan utuh',
    $r[0] === 500 && saldoMitra($mitra1) === 7000
    && (logRow('A104-E1')['matched_id_pelanggan'] ?? null) === '089900000101',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$relBad = cli(relArgs($log1, $pid1, '89900000101', 'A104-BUKTI-T1-1101'));
ck('T4 release target tanpa nol depan ditolak nol efek',
    empty($relBad['applied']) && saldoMitra($mitra1) === 7000 && payStatus($pid1) === 'UNPAID',
    json_encode($relBad));
$rel = cli(relArgs($log1, $pid1, '089900000101', 'A104-BUKTI-T1-1101'));
ck('T5 release operator topup tepat sekali: PAID saldo 7000->57000 ledger tepat 1+1',
    !empty($rel['ok']) && !empty($rel['applied']) && payStatus($pid1) === 'PAID'
    && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-T1'") === 1
    && qn($wg, "SELECT COUNT(*) n FROM saldo_history WHERE username='Mitra A104-1'") === 1,
    json_encode($rel) . ' saldo=' . saldoMitra($mitra1));
$rel2 = cli(relArgs($log1, $pid1, '089900000101', 'A104-BUKTI-T1-1101'));
ck('T6 retry release tuple identik idempoten nol efek kedua',
    saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-T1'") === 1
    && qn($wg, "SELECT COUNT(*) n FROM saldo_history WHERE username='Mitra A104-1'") === 1,
    json_encode($rel2));
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8 duplikat notify sesudah settlement topup: ACK 200 matched id_pelanggan STRING persis, 1 baris, nol kredit kedua',
    $r[0] === 200 && ($r[1]['duplicate'] ?? null) === true
    && ($r[1]['match']['status'] ?? '') === 'matched'
    && ($r[1]['match']['id_pelanggan'] ?? null) === '089900000101'
    && (int)($r[1]['match']['payment'] ?? 0) === $pid1
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A104-E1'") === 1
    && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-T1'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8b duplikat kedua sesudah settlement tetap ACK 200 idempoten durabel',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('A104-E1', $amt1, $T_WG, 'Rp ' . $fmt($amt1) . ' di Merchant Lain.');
ck('R8c duplikat payload tamper sesudah settlement: 500 park nol efek (bukan ACK palsu)',
    $r[0] === 500 && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-T1'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
// Duplikat konkuren sesudah settlement: 4 proses paralel.
$concBody = json_encode(['type' => 'payment', 'device' => 'A104',
    'pkg' => 'com.gojek.gopaymerchant', 'dedupe_key' => 'A104-E1',
    'title' => $T_WG, 'text' => sprintf($X_WG, $fmt($amt1)), 'amount' => $amt1,
    'notif_time' => '2026-12-19 12:00:00']);
$concCode = '$b=getenv("A104_CONC_BODY");$s=fsockopen("127.0.0.1",' . $EXEC_PORT . ');'
    . 'fwrite($s,"POST /paylist/notify.php HTTP/1.1\r\nHost: x\r\nContent-Type: application/json\r\nX-QRIS-Secret: ".getenv("A104_NOTIFY_SECRET")."\r\nContent-Length: ".strlen($b)."\r\nConnection: close\r\n\r\n".$b);'
    . '$r="";while(!feof($s)){$c=fread($s,8192);if($c===""||$c===false)break;$r.=$c;}'
    . 'preg_match("#^HTTP/1.[01] (\\d+)#",$r,$m);echo ($m[1]??"0");';
$procs = [];
for ($i = 0; $i < 4; $i++) {
    $env = ['A104_CONC_BODY' => $concBody, 'A104_NOTIFY_SECRET' => $secret,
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
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A104-E1'") === 1
    && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-T1'") === 1,
    'codes=' . implode(',', $codes));

// Tamper tuple tersimpan: proyeksi tidak boleh ACK palsu.
$opOrig = q1($wg, "SELECT result_json FROM paylist_manual_operations WHERE payment_id=$pid1");
$opTamper = str_replace('089900000101', '089900000199', (string)$opOrig['result_json']);
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $opTamper, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8e tuple target ditamper admin iso: duplikat 500 park nol efek (proyeksi silang-periksa, bukan ACK palsu)',
    $r[0] === 500 && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$origJson = (string)$opOrig['result_json'];
$stT->bind_param('si', $origJson, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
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
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8g mutasi candidates saja hash tersimpan utuh: duplikat 500 park nol efek (hash kanonis penuh R1)',
    $r[0] === 500 && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-T1'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$opDoc = json_decode((string)$opOrig['result_json'], true);
$opDoc['tuple']['ledger_snapshot_ids'] = [424243];
$opMut = json_encode($opDoc, JSON_UNESCAPED_SLASHES);
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $opMut, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8h mutasi ledger_snapshot_ids saja hash tersimpan utuh: duplikat 500 park nol efek',
    $r[0] === 500 && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $origJson, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A104-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8i tuple dipulihkan sesudah mutasi candidates/snapshot: ACK 200 lagi',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== C: pelanggan biasa WG =====
[$pidC, $amtC] = fixtureCustomer(999910101, 100000, 112, 'A104-C1');
$r = postNotify('A104-EC1', $amtC, $T_WG, sprintf($X_WG, $fmt($amtC)));
$rowC = logRow('A104-EC1');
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
$r = postNotify('A104-EC1', $amtC, $T_WG, sprintf($X_WG, $fmt($amtC)));
ck('C2 duplikat pelanggan sebelum release: 200 ambiguous ikatan lestari nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (logRow('A104-EC1')['matched_id_pelanggan'] ?? null) === '999910101'
    && payStatus($pidC) === 'UNPAID'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910101") === 0,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$rel = cli(relArgs($logC, $pidC, '999910101', 'A104-BUKTI-C1-1101'));
$pelC = q1($wg, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=999910101");
ck('C3 release pelanggan tepat sekali: PAID ledger 1 poin 7->17 masa 5->35',
    !empty($rel['ok']) && !empty($rel['applied']) && payStatus($pidC) === 'PAID'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910101") === 1
    && (int)$pelC['poin'] === 17 && (int)$pelC['masa_aktif'] === 35,
    json_encode($rel) . ' pel=' . json_encode($pelC));
$r = postNotify('A104-EC1', $amtC, $T_WG, sprintf($X_WG, $fmt($amtC)));
$pelC2 = q1($wg, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=999910101");
ck('C4 duplikat notify sesudah settlement pelanggan: ACK 200 matched, ledger/poin/masa nol efek kedua',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && ($r[1]['match']['id_pelanggan'] ?? null) === '999910101'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910101") === 1
    && (int)$pelC2['poin'] === 17 && (int)$pelC2['masa_aktif'] === 35,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('A104-EC1', $amtC + 5, $T_WG, sprintf($X_WG, $fmt($amtC + 5)));
ck('C5 duplikat tamper sesudah settlement pelanggan: 500 park nol efek',
    $r[0] === 500
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910101") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== K: tabrakan topup/pelanggan nominal sama =====
[$mitraK, $pidK, $amtK] = fixtureTopup('089900000102', 'Mitra A104-K', 3000, 75000, 113, 'A104-K1');
[$pidKC, $amtKC] = fixtureCustomer(999910102, 75000, 113, 'A104-K2');
$r = postNotify('A104-EK', $amtK, $T_WG, sprintf($X_WG, $fmt($amtK)));
$rowK = logRow('A104-EK');
ck('K1 tabrakan nominal: 200 ambiguous candidates=2 tak terikat, keduanya UNPAID nol kredit',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 2
    && ($rowK['matched_id_payment'] ?? null) === null
    && ($rowK['matched_id_pelanggan'] ?? null) === null
    && saldoMitra($mitraK) === 3000 && payStatus($pidK) === 'UNPAID'
    && payStatus($pidKC) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowK));
$r = postNotify('A104-EK', $amtK, $T_WG, sprintf($X_WG, $fmt($amtK)));
ck('K2 duplikat tabrakan: 200 ambiguous tetap tak terikat nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (logRow('A104-EK')['matched_id_payment'] ?? null) === null
    && saldoMitra($mitraK) === 3000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== D: 08... vs 8... terikat persis =====
[$mitraD1, $pidD1, $amtD1] = fixtureTopup('089900000103', 'Mitra A104-D1', 1000, 60000, 114, 'A104-D1');
[$mitraD2, $pidD2, $amtD2] = fixtureTopup('89900000103', 'Mitra A104-D2', 2000, 65000, 115, 'A104-D2');
$rD1 = postNotify('A104-ED1', $amtD1, $T_WG, sprintf($X_WG, $fmt($amtD1)));
$rD2 = postNotify('A104-ED2', $amtD2, $T_WG, sprintf($X_WG, $fmt($amtD2)));
ck('D1 08... vs 8... karantina terikat STRING masing-masing persis, nol kredit',
    $rD1[0] === 200 && $rD2[0] === 200
    && (logRow('A104-ED1')['matched_id_pelanggan'] ?? null) === '089900000103'
    && (logRow('A104-ED2')['matched_id_pelanggan'] ?? null) === '89900000103'
    && saldoMitra($mitraD1) === 1000 && saldoMitra($mitraD2) === 2000,
    'http=' . $rD1[0] . '/' . $rD2[0]);
$rel = cli(relArgs((int)logRow('A104-ED1')['id'], $pidD1, '089900000103', 'A104-BUKTI-D1-1101'));
$r = postNotify('A104-ED1', $amtD1, $T_WG, sprintf($X_WG, $fmt($amtD1)));
ck('D2 release 08... saja + duplikat ACK 200: D1 terkredit tepat sekali, D2 utuh UNPAID',
    !empty($rel['applied']) && $r[0] === 200
    && ($r[1]['match']['id_pelanggan'] ?? null) === '089900000103'
    && saldoMitra($mitraD1) === 61000 && saldoMitra($mitraD2) === 2000
    && payStatus($pidD2) === 'UNPAID',
    json_encode($rel) . ' dup=' . json_encode($r[1]));

// ===== U: UNKNOWN commit ekonomi topup =====
[$mitraU, $pidU, $amtU] = fixtureTopup('089900000104', 'Mitra A104-U', 4000, 55000, 116, 'A104-U1');
$r = postNotify('A104-EU', $amtU, $T_WG, sprintf($X_WG, $fmt($amtU)));
$rowU = logRow('A104-EU');
ck('U1 karantina terikat topup UNKNOWN-fixture via HTTP principal',
    $r[0] === 200 && ($rowU['matched_id_pelanggan'] ?? null) === '089900000104'
    && saldoMitra($mitraU) === 4000,
    'http=' . $r[0] . ' row=' . json_encode($rowU));
setRole('operator', true);
$relU = cli(relArgs((int)$rowU['id'], $pidU, '089900000104', 'A104-BUKTI-U1-1101'),
    'PAYLIST_AUDIT87_INJECT=ack_lost:2 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
setRole('operator', false);
ck('U2 UNKNOWN sesudah commit ekonomi: applied=null, ekonomi tepat sekali',
    array_key_exists('applied', $relU) && $relU['applied'] === null
    && ($relU['commit_status'] ?? '') === 'UNKNOWN'
    && payStatus($pidU) === 'PAID' && saldoMitra($mitraU) === 59000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-U1'") === 1,
    json_encode($relU) . ' saldo=' . saldoMitra($mitraU));
$r = postNotify('A104-EU', $amtU, $T_WG, sprintf($X_WG, $fmt($amtU)));
ck('U3 duplikat notify sesudah UNKNOWN settlement: ACK 200 matched nol kredit kedua',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && ($r[1]['match']['id_pelanggan'] ?? null) === '089900000104'
    && saldoMitra($mitraU) === 59000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-U1'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$relU2 = cli(relArgs((int)$rowU['id'], $pidU, '089900000104', 'A104-BUKTI-U1-1101'));
ck('U4 retry release sesudah UNKNOWN tuple identik nol efek kedua',
    saldoMitra($mitraU) === 59000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A104-U1'") === 1,
    json_encode($relU2));

// ===== S: Shopee receipt watch anchor via principal =====
[$pidS, $amtS] = fixtureCustomer(999910106, 80000, 117, 'A104-S1');
$txtS = 'Rp' . $fmt($amtS) . ' diterima. transaksi 998877665544';
$r = postNotify('A104-ES', $amtS, 'ShopeePay Merchant', $txtS, true, 'com.shopeepay.merchant-sintetis');
$rowS = logRow('A104-ES');
$watchS = q1($wg, "SELECT provider,log_id FROM paylist_evidence_watch WHERE digits='998877665544'");
ck('S1 notify Shopee principal: karantina terikat candidates=1 + watch anchor auto tertanam, nol kredit',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && (int)($rowS['matched_id_payment'] ?? 0) === $pidS
    && ($watchS['provider'] ?? '') === 'auto'
    && (int)($watchS['log_id'] ?? 0) === (int)$rowS['id']
    && payStatus($pidS) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' watch=' . json_encode($watchS));
$r = postNotify('A104-ES', $amtS, 'ShopeePay Merchant', $txtS, true, 'com.shopeepay.merchant-sintetis');
ck('S2 duplikat Shopee sebelum release: 200 ambiguous ikatan lestari',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && payStatus($pidS) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$rel = cli(relArgs((int)$rowS['id'], $pidS, '999910106', '998877665544', 'Izzudin', 'shopeepay'));
$r = postNotify('A104-ES', $amtS, 'ShopeePay Merchant', $txtS, true, 'com.shopeepay.merchant-sintetis');
ck('S3 release Shopee berbukti digit sama + duplikat ACK 200 matched ledger tepat 1',
    !empty($rel['applied']) && payStatus($pidS) === 'PAID'
    && $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=999910106") === 1,
    json_encode($rel) . ' dup=' . json_encode($r[1]));

// ===== Audit104-A: writer receipt claim + R2 langsung =====
$claimS = q1($wg, "SELECT log_id, account FROM paylist_receipt_claims WHERE receipt_ref='shopee:998877665544'");
ck('S4 writer receipt claim tepat 1 milik log Shopee sah (klaim atomik writer)',
    $claimS !== null && (int)$claimS['log_id'] === (int)$rowS['id']
    && qn($wg, "SELECT COUNT(*) n FROM paylist_receipt_claims WHERE receipt_ref='shopee:998877665544'") === 1,
    json_encode($claimS));
$ncR2 = sslConn($WG_HOST, 'paylist_notify_wg', 'A104_NOTIFY_WG_PW', 'a104_wg_iso', "$ROOT/authority/ca-wg.pem");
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
[$pidE, $amtE] = fixtureCustomer(999910107, 90000, 118, 'A104-E1X',
    ['status' => 'EXPIRED', 'expired_at' => $expOk, 'code_retired_at' => null,
     'merchant_id_snapshot' => '__default__', 'retention_deadline_utc' => $dlOk]);
$r = postNotify('A104-EE', $amtE, $T_WG, sprintf($X_WG, $fmt($amtE)));
ck('E1 EXPIRED dalam retensi (snapshot deadline): karantina terikat candidates=1 tanpa grant retention_config',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && (int)(logRow('A104-EE')['matched_id_payment'] ?? 0) === $pidE
    && payStatus($pidE) === 'EXPIRED',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$dlPast = gmdate('Y-m-d H:i:s', time() - 3600);
[$pidE2, $amtE2] = fixtureCustomer(999910108, 95000, 119, 'A104-E2X',
    ['status' => 'EXPIRED', 'expired_at' => $expOk, 'code_retired_at' => null,
     'merchant_id_snapshot' => '__default__', 'retention_deadline_utc' => $dlPast]);
$r = postNotify('A104-EE2', $amtE2, $T_WG, sprintf($X_WG, $fmt($amtE2)));
ck('E2 EXPIRED lewat deadline: route-hold candidates=0 tak terikat nol kredit',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 0
    && (logRow('A104-EE2')['matched_id_payment'] ?? null) === null
    && payStatus($pidE2) === 'EXPIRED',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== G: tombstone + generasi (grant terbaca, bukan bypass) =====
[$pidG1, $amtG1] = fixtureCustomer(999910109, 70000, 120, 'A104-G1');
insertGeneric($wg, 'paylist_legacy_tombstone_total',
    ['total' => $amtG1, 'mod' => $amtG1 % 1000, 'origin' => 'a104-iso',
     'retired_at' => '2026-12-01 00:00:00', 'note' => 'a104']);
$r = postNotify('A104-EG1', $amtG1, $T_WG, sprintf($X_WG, $fmt($amtG1)));
ck('G1 nominal legacy-tombstone: route-hold candidates=0 tak terikat (tombstone SELECT principal bekerja)',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 0
    && (logRow('A104-EG1')['matched_id_payment'] ?? null) === null
    && payStatus($pidG1) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
[$pidG2, $amtG2] = fixtureCustomer(999910110, 72000, 121, 'A104-G2');
insertGeneric($wg, 'paylist_code_tombstone',
    ['invoice_id' => 999999, 'expected_nominal' => $amtG2]);
$r = postNotify('A104-EG2', $amtG2, $T_WG, sprintf($X_WG, $fmt($amtG2)));
ck('G2 nominal code-tombstone milik invoice lain: route-hold candidates=0 tak terikat',
    $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 0
    && (logRow('A104-EG2')['matched_id_payment'] ?? null) === null
    && payStatus($pidG2) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
[$pidG3, $amtG3] = fixtureCustomer(999910111, 68000, 122, 'A104-G3', [], false);
$r = postNotify('A104-EG3', $amtG3, $T_WG, sprintf($X_WG, $fmt($amtG3)));
$rowG3 = logRow('A104-EG3');
ck('G3 kandidat tanpa generasi alokasi: tahan temporal ambiguous tak terikat nol kredit (generasi SELECT bekerja)',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($rowG3['matched_id_payment'] ?? null) === null
    && payStatus($pidG3) === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowG3));

// ===== V: v2 normal customer karantina terikat HTTP =====
$pelV = 999910201; $baseV = 100000; $kodeV = 211;
$amtV = $amtOf($baseV, $kodeV);
insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pelV,
    'nama_pelanggan' => 'A104 Test', 'layanan' => 'A104-Profile',
    'email' => "a104-$pelV@example.invalid",
    'email2' => "a1042-$pelV@example.invalid",
    'no_hp' => '6280000000024', 'no_hp2' => '6280000000025',
    'username' => "a104-$pelV", 'tagihan' => $baseV,
    'password' => 'A104-fixture', 'status_pembayaran' => 'UNPAID',
    'poin' => 7, 'router' => 'A104-FAKE', 'masa_aktif' => 5]);
$pidV = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A104-$pelV-$kodeV",
    'id_pelanggan' => $pelV, 'nama_pelanggan' => 'A104 Test',
    'layanan' => 'A104-Profile', 'tagihan' => $baseV, 'total_tagihan' => $baseV,
    'status' => 'UNPAID', 'kode_unik' => $kodeV,
    'tanggal_terbit' => '2026-11-01 00:00:00']);
try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pidV,$kodeV,$amtV,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) { echo "WARN gen v2: " . $e->getMessage() . "\n"; }
$r = postNotify('A104-EV', $amtV, 'ShopeePay Merchant',
    'Rp' . $fmt($amtV) . ' diterima di Netter.', true, 'id.co.shopee.pay',
    $NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php');
$rowV = q1($v2, "SELECT id,match_status,matched_id_pelanggan,matched_id_proforma,applied_at FROM qris_notif_log WHERE dedupe_key='A104-EV'");
ck('V1 notify HTTP principal v2 pelanggan tunggal: 200 ambiguous karantina terikat proforma persis, nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($rowV['matched_id_proforma'] ?? 0) === $pidV
    && (int)($rowV['matched_id_pelanggan'] ?? 0) === $pelV
    && empty($rowV['applied_at'])
    && (q1($v2, "SELECT status FROM proforma WHERE id=$pidV")['status'] ?? '') === 'UNPAID'
    && qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pelV") === 0,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowV));
$r = postNotify('A104-EV', $amtV, 'ShopeePay Merchant',
    'Rp' . $fmt($amtV) . ' diterima di Netter.', true, 'id.co.shopee.pay',
    $NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php');
ck('V2 duplikat v2 sebelum release: 200 ambiguous ikatan lestari 1 baris nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A104-EV'") === 1
    && (q1($v2, "SELECT status FROM proforma WHERE id=$pidV")['status'] ?? '') === 'UNPAID',
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$nc2 = sslConn($V2_HOST, 'qris_notify_v2', 'A104_NOTIFY_V2_PW', 'a104_v2_iso', "$ROOT/authority/ca-v2.pem");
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

// ===== M/J: marker + journal + invarian =====
$wr = sslConn($WG_HOST, 'a104_writer_wg', 'A104_WR_WG_PW', 'a104_wg_iso', "$ROOT/authority/ca-wg.pem");
$nc = sslConn($WG_HOST, 'paylist_notify_wg', 'A104_NOTIFY_WG_PW', 'a104_wg_iso', "$ROOT/authority/ca-wg.pem");
$markerHash = hash('sha256', 'audit104-marker-principal-sintetis');
$insOk = $wr && $wr->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('A104','synthetic',$amt1,'','','2026-12-19 12:00:00','audit85-handoff:$markerHash','ambiguous','089900000101',$pid1,'{}')");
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
echo "AUDIT104-A target-version harness PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
