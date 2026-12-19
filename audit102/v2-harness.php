<?php
// Audit102 paritas v2 duplicate-ACK: harness composed iso
// laptopgrt2, DB v2 MariaDB 10.5.28, notify HTTP principal
// qris_notify_v2 aktual (non-executor), release operator CLI
// authority destination v2new. Fase1 = grant lama
// bindings/releases masih ada (preserve); runner lalu revoke
// raw-key persis; fase2 = jalur view sesudah revoke.
// Produksi/staging live tidak disentuh, release OFF di luar
// iso, nol dispatch.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.34.0.98'; $V2_HOST = '172.34.0.99';
$NONEXEC = '172.34.0.101'; $NONEXEC_PORT = 18738;
$ROOT = '/srv/a102v2';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$PHASE = (string)(getenv('A102V2_PHASE') ?: '1');
$secret = (string)(getenv('A102V2_NOTIFY_SECRET') ?: '');
if ($secret === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT102 v2 harness fase=$PHASE mulai waktu=" . date('c') . "\n";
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
$wg = adminConn($WG_HOST, 'audit102v2_admin_wg', 'A102V2_ADMIN_WG_PW', 'audit102v2_wg_iso');
$v2 = adminConn($V2_HOST, 'audit102v2_admin_v2', 'A102V2_ADMIN_V2_PW', 'audit102v2_v2_iso');
function cli($args, $envPrefix = '', $uid = 1000) { global $ROOT;
    [$rc, $out] = sh('cd ' . escapeshellarg("$ROOT/html")
        . ' && ' . $envPrefix
        . 'setpriv --reuid=' . $uid . ' --regid=1005 --clear-groups --no-new-privs php '
        . 'bayarQR/containment_release.php ' . $args);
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
                    $pkg = 'id.co.shopee.pay') {
    global $secret, $NONEXEC, $NONEXEC_PORT;
    $body = json_encode(['type' => 'payment', 'device' => 'A102V2',
        'pkg' => $pkg, 'dedupe_key' => $dedupe,
        'title' => $title, 'text' => $text, 'amount' => $amount,
        'notif_time' => '2026-12-19 12:00:00']);
    $headers = ["Content-Type: application/json\r\n"];
    if ($withSecret) $headers[] = "X-QRIS-Secret: $secret\r\n";
    return httpRaw($NONEXEC, $NONEXEC_PORT, '/bayarQR/notify.php', $body, $headers);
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
function fixtureV2($pel, $base, $kode) {
    global $v2, $amtOf;
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel,
        'nama_pelanggan' => 'A102V2 Test', 'layanan' => 'A102V2-Profile',
        'email' => "a102v2-$pel@example.invalid",
        'email2' => "a102v22-$pel@example.invalid",
        'no_hp' => '6280000000024', 'no_hp2' => '6280000000025',
        'username' => "a102v2-$pel", 'tagihan' => $base,
        'password' => 'A102V2-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A102V2-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A102V2-$pel-$kode",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A102V2 Test',
        'layanan' => 'A102V2-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    $amount = $amtOf($base, $kode);
    $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')");
    return [$pid, $amount];
}
function logRow($dedupe) { global $v2;
    $st = $v2->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,apply_note,receipt_ref FROM qris_notif_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function fin($pel, $pid) { global $v2;
    $p = q1($v2, "SELECT status FROM proforma WHERE id=$pid");
    $c = q1($v2, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?',
        'ledger' => qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function sslConn($host, $user, $passEnv, $db, $ca) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = mysqli_init();
    $c->ssl_set(null, null, $ca, null, null);
    $ok = $c->real_connect($host, $user, (string)getenv($passEnv), $db, 3306, null,
        MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
    return $ok ? $c : null;
}
$paidAt = date('Y-m-d H:00:00', time() - 3600);
function relArgs($logId, $pid, $target, $bukti, $provider = 'shopeepay') {
    global $paidAt;
    return '--log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --destination-billing=v2new --actor=Izzudin'
        . ' --evidence=' . escapeshellarg($bukti)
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
$T = 'ShopeePay Merchant';
$X = fn($a) => 'Rp' . $fmt($a) . ' diterima di Netter.';

if ($PHASE === '1') {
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
        $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A102V2','synthetic',NULL,'','',NULL,'A102V2-SEED-$id','logged','{}')");
        $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A102V2','synthetic',NULL,'','','','A102V2-SEED-$id','logged','{}')");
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
    $ver = q1($v2, "SELECT VERSION() v")['v'] ?? '?';
    ck('S0 DB v2 iso MariaDB 10.5.28', strpos((string)$ver, '10.5.28') === 0, "version=$ver");

    // ===== P1: grant lama dipertahankan + view terbaca, ops mentah tidak =====
    $nc = sslConn($V2_HOST, 'qris_notify_v2', 'A102V2_NOTIFY_V2_PW', 'audit102v2_v2_iso', "$ROOT/authority/ca-v2.pem");
    $pos = $nc
        && $nc->query("SELECT evidence_key FROM qris_evidence_bindings LIMIT 1") !== false
        && $nc->query("SELECT evidence_key FROM qris_manual_releases LIMIT 1") !== false
        && $nc->query("SELECT state, tuple_evidence_sha256 FROM qris_notify_tuple_status LIMIT 1") !== false
        && $nc->query("SELECT total FROM paylist_legacy_tombstone_total LIMIT 1") !== false;
    $opsDenied = $nc && $nc->query("SELECT result_json FROM qris_release_operations LIMIT 1") === false;
    ck('P1 pra-revoke: grant lama bindings/releases SELECT lestari + view hash terbaca, ops mentah ditolak',
        $pos === true && $opsDenied === true, $nc ? $nc->error : 'koneksi gagal');
    if ($nc) $nc->close();

    // ===== N: normal pelanggan v2 =====
    $pel = 999910301; [$pid, $amt] = fixtureV2($pel, 100000, 211);
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt), false);
    ck('N0 ingress tanpa secret 401 nol baris nol kredit',
        $r[0] === 401 && logRow('A102V2-E1') === null && fin($pel, $pid)['ledger'] === 0,
        'http=' . $r[0]);
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    $row = logRow('A102V2-E1');
    ck('N1 notify HTTP principal v2 normal: 200 ambiguous candidates=1 karantina terikat proforma/pelanggan persis, nol kredit',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && (int)($r[1]['match']['candidates'] ?? -1) === 1
        && (int)($row['matched_id_proforma'] ?? 0) === $pid
        && (int)($row['matched_id_pelanggan'] ?? 0) === $pel
        && empty($row['applied_at']) && fin($pel, $pid) === ['status' => 'UNPAID', 'ledger' => 0, 'poin' => 7, 'masa' => 5],
        'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($row));
    $logId = (int)($row['id'] ?? 0);
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N2 duplikat sebelum settle: 200 ambiguous candidates=1 ikatan lestari 1 baris nol kredit',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && (int)($r[1]['match']['candidates'] ?? -1) === 1
        && (int)($r[1]['match']['proforma'] ?? 0) === $pid
        && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A102V2-E1'") === 1
        && fin($pel, $pid)['ledger'] === 0,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $r = postNotify('A102V2-E1', $amt + 1, $T, 'Rp beda diterima di Netter.');
    ck('N3 duplikat payload tamper sebelum settle: 500 park ikatan utuh nol kredit',
        $r[0] === 500 && (int)(logRow('A102V2-E1')['matched_id_proforma'] ?? 0) === $pid
        && fin($pel, $pid)['ledger'] === 0,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    // konkuren sebelum settle
    $concBody = json_encode(['type' => 'payment', 'device' => 'A102V2',
        'pkg' => 'id.co.shopee.pay', 'dedupe_key' => 'A102V2-E1',
        'title' => $T, 'text' => $X($amt), 'amount' => $amt,
        'notif_time' => '2026-12-19 12:00:00']);
    $concCode = '$b=getenv("A102V2_CONC_BODY");$s=fsockopen("172.34.0.101",18738);'
        . 'fwrite($s,"POST /bayarQR/notify.php HTTP/1.1\r\nHost: x\r\nContent-Type: application/json\r\nX-QRIS-Secret: ".getenv("A102V2_NOTIFY_SECRET")."\r\nContent-Length: ".strlen($b)."\r\nConnection: close\r\n\r\n".$b);'
        . '$r="";while(!feof($s)){$c=fread($s,8192);if($c===""||$c===false)break;$r.=$c;}'
        . 'preg_match("#^HTTP/1.[01] (\d+)#",$r,$m);echo ($m[1]??"0");';
    $procs = []; $procPipes = [];
    for ($i = 0; $i < 4; $i++) {
        $env = ['A102V2_CONC_BODY' => $concBody, 'A102V2_NOTIFY_SECRET' => $secret,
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
    ck('N4 4 duplikat konkuren sebelum settle: semua 200 ambiguous, 1 baris, nol kredit',
        $codes === ['200', '200', '200', '200']
        && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A102V2-E1'") === 1
        && fin($pel, $pid)['ledger'] === 0,
        'codes=' . implode(',', $codes));

    $rel = cli(relArgs($logId, $pid, $pel, 'A102V2-BUKTI-N1-2101', 'gopay'));
    ck('N5 release operator destination v2new tepat sekali: PAID ledger1 poin7->17 masa5->35',
        !empty($rel['ok']) && !empty($rel['applied'])
        && fin($pel, $pid) === ['status' => 'PAID', 'ledger' => 1, 'poin' => 17, 'masa' => 35],
        json_encode($rel) . ' fin=' . json_encode(fin($pel, $pid)));
    $rel2 = cli(relArgs($logId, $pid, $pel, 'A102V2-BUKTI-N1-2101', 'gopay'));
    ck('N6 retry release tuple identik idempoten nol efek kedua',
        fin($pel, $pid) === ['status' => 'PAID', 'ledger' => 1, 'poin' => 17, 'masa' => 35],
        json_encode($rel2));
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N7 duplikat sesudah settle: ACK 200 matched tuple terverifikasi, proforma/pelanggan persis, 1 baris, nol efek kedua',
        $r[0] === 200 && ($r[1]['duplicate'] ?? null) === true
        && ($r[1]['match']['status'] ?? '') === 'matched'
        && (int)($r[1]['match']['proforma'] ?? 0) === $pid
        && (int)($r[1]['match']['id_pelanggan'] ?? 0) === $pel
        && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A102V2-E1'") === 1
        && fin($pel, $pid) === ['status' => 'PAID', 'ledger' => 1, 'poin' => 17, 'masa' => 35],
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $r = postNotify('A102V2-E1', $amt, $T, 'Rp' . $fmt($amt) . ' diterima di Merchant Lain.');
    ck('N8 duplikat payload tamper sesudah settle: 500 park nol efek (bukan ACK palsu)',
        $r[0] === 500 && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    // tamper tuple target (hash tersimpan tidak diubah) -> proyeksi silang-periksa
    $opOrig = q1($v2, "SELECT result_json FROM qris_release_operations WHERE payment_id=$pid");
    $opTamper = str_replace((string)$pel, '999910399', (string)$opOrig['result_json']);
    $stT = $v2->prepare("UPDATE qris_release_operations SET result_json=? WHERE payment_id=?");
    $stT->bind_param('si', $opTamper, $pid); $stT->execute(); $stT->close();
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N9 tuple target ditamper admin iso sesudah settle: duplikat 500 park nol efek (bukan applied_at saja)',
        $r[0] === 500 && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $stT = $v2->prepare("UPDATE qris_release_operations SET result_json=? WHERE payment_id=?");
    $origJson = (string)$opOrig['result_json'];
    $stT->bind_param('si', $origJson, $pid); $stT->execute(); $stT->close();
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N10 tuple dipulihkan persis: duplikat ACK 200 matched lagi idempoten',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
        && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    // applied_at saja tidak cukup: catatan operator dirusak admin
    $noteOrig = (string)logRow('A102V2-E1')['apply_note'];
    $v2->query("UPDATE qris_notif_log SET apply_note='release84 manual-release: catatan rusak' WHERE dedupe_key='A102V2-E1'");
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N11 applied_at utuh tapi catatan tuple rusak: duplikat 500 park (ACK bukan applied_at saja)',
        $r[0] === 500 && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $stN = $v2->prepare("UPDATE qris_notif_log SET apply_note=? WHERE dedupe_key='A102V2-E1'");
    $stN->bind_param('s', $noteOrig); $stN->execute(); $stN->close();
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N12 catatan dipulihkan persis: ACK 200 lagi',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched',
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));

    // Audit102 integrasi cermin R1 v2: mutasi candidates/
    // snapshot saja (hash tersimpan utuh) wajib 500 park.
    $opDoc = json_decode((string)$opOrig['result_json'], true);
    $opDoc['tuple']['candidates'] = [424242];
    $opMut = json_encode($opDoc, JSON_UNESCAPED_SLASHES);
    $stT = $v2->prepare("UPDATE qris_release_operations SET result_json=? WHERE payment_id=?");
    $stT->bind_param('si', $opMut, $pid); $stT->execute(); $stT->close();
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N13 mutasi candidates saja hash tersimpan utuh v2: duplikat 500 park nol efek (hash kanonis penuh)',
        $r[0] === 500 && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $opDoc = json_decode((string)$opOrig['result_json'], true);
    $opDoc['tuple']['ledger_snapshot_ids'] = [424243];
    $opMut = json_encode($opDoc, JSON_UNESCAPED_SLASHES);
    $stT = $v2->prepare("UPDATE qris_release_operations SET result_json=? WHERE payment_id=?");
    $stT->bind_param('si', $opMut, $pid); $stT->execute(); $stT->close();
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N14 mutasi ledger_snapshot_ids saja hash tersimpan utuh v2: duplikat 500 park nol efek',
        $r[0] === 500 && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $stT = $v2->prepare("UPDATE qris_release_operations SET result_json=? WHERE payment_id=?");
    $stT->bind_param('si', $origJson, $pid); $stT->execute(); $stT->close();
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N15 tuple dipulihkan sesudah mutasi candidates/snapshot v2: ACK 200 lagi',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
        && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));

    // ===== U: UNKNOWN commit ekonomi v2 =====
    $pelU = 999910302; [$pidU, $amtU] = fixtureV2($pelU, 55000, 212);
    $r = postNotify('A102V2-EU', $amtU, $T, $X($amtU));
    $rowU = logRow('A102V2-EU');
    ck('U1 karantina terikat fixture UNKNOWN via HTTP principal v2',
        $r[0] === 200 && (int)($rowU['matched_id_proforma'] ?? 0) === $pidU
        && fin($pelU, $pidU)['ledger'] === 0,
        'http=' . $r[0] . ' row=' . json_encode($rowU));
    setRole('operator', true);
    $relU = cli(relArgs((int)$rowU['id'], $pidU, $pelU, 'A102V2-BUKTI-U1-2101', 'gopay'),
        'PAYLIST_AUDIT87_INJECT=ack_lost:2 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
    setRole('operator', false);
    ck('U2 UNKNOWN sesudah commit ekonomi v2: applied=null, ekonomi tepat sekali',
        array_key_exists('applied', $relU) && $relU['applied'] === null
        && ($relU['commit_status'] ?? '') === 'UNKNOWN'
        && fin($pelU, $pidU) === ['status' => 'PAID', 'ledger' => 1, 'poin' => 17, 'masa' => 35],
        json_encode($relU) . ' fin=' . json_encode(fin($pelU, $pidU)));
    $r = postNotify('A102V2-EU', $amtU, $T, $X($amtU));
    ck('U3 duplikat sesudah UNKNOWN settlement: ACK 200 matched tuple terverifikasi nol efek kedua',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
        && (int)($r[1]['match']['proforma'] ?? 0) === $pidU
        && fin($pelU, $pidU)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $relU2 = cli(relArgs((int)$rowU['id'], $pidU, $pelU, 'A102V2-BUKTI-U1-2101', 'gopay'));
    ck('U4 retry release sesudah UNKNOWN tuple identik nol efek kedua',
        fin($pelU, $pidU)['ledger'] === 1, json_encode($relU2));

    // ===== S: Shopee sintetis (pkg mengandung shopeepay) watch anchor =====
    $pelS = 999910303; [$pidS, $amtS] = fixtureV2($pelS, 80000, 213);
    $txtS = 'Rp' . $fmt($amtS) . ' diterima. transaksi 998877665544';
    $r = postNotify('A102V2-ES', $amtS, $T, $txtS, true, 'com.shopeepay.merchant-sintetis');
    $rowS = logRow('A102V2-ES');
    $watchS = q1($v2, "SELECT provider,log_id FROM qris_evidence_watch WHERE digits='998877665544'");
    ck('S1 notify pkg SINTETIS mengandung shopeepay: karantina terikat candidates=1 + receipt_ref + watch anchor auto, nol kredit (bukan bukti pkg aktual g57)',
        $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 1
        && (int)($rowS['matched_id_proforma'] ?? 0) === $pidS
        && ($rowS['receipt_ref'] ?? '') === 'shopee:998877665544'
        && ($watchS['provider'] ?? '') === 'auto'
        && (int)($watchS['log_id'] ?? 0) === (int)$rowS['id']
        && fin($pelS, $pidS)['ledger'] === 0,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' watch=' . json_encode($watchS));
    $r = postNotify('A102V2-ES', $amtS, $T, $txtS, true, 'com.shopeepay.merchant-sintetis');
    ck('S2 duplikat Shopee sintetis sebelum settle: 200 ambiguous ikatan lestari',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && fin($pelS, $pidS)['ledger'] === 0,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $rel = cli(relArgs((int)$rowS['id'], $pidS, $pelS, '998877665544', 'shopeepay'));
    $r = postNotify('A102V2-ES', $amtS, $T, $txtS, true, 'com.shopeepay.merchant-sintetis');
    ck('S3 release berbukti digit sama + duplikat ACK 200 matched ledger tepat 1',
        !empty($rel['applied']) && $r[0] === 200
        && ($r[1]['match']['status'] ?? '') === 'matched'
        && fin($pelS, $pidS)['ledger'] === 1,
        json_encode($rel) . ' dup=' . json_encode($r[1]));

    // ===== G: pkg bentuk id.co.shopee.pay — receipt TIDAK lahir (apa adanya) =====
    $pelG = 999910304; [$pidG, $amtG] = fixtureV2($pelG, 60000, 214);
    $txtG = 'Rp' . $fmt($amtG) . ' diterima. transaksi 887766554433';
    $r = postNotify('A102V2-EG', $amtG, $T, $txtG, true, 'id.co.shopee.pay');
    $rowG = logRow('A102V2-EG');
    ck('G1 pkg id.co.shopee.pay berdigit transaksi: karantina terikat TAPI receipt_ref null + tanpa watch (perlindungan receipt tidak menyala; pkg aktual g57 tetap UNKNOWN)',
        $r[0] === 200 && (int)($rowG['matched_id_proforma'] ?? 0) === $pidG
        && ($rowG['receipt_ref'] ?? null) === null
        && qn($v2, "SELECT COUNT(*) n FROM qris_evidence_watch WHERE digits='887766554433'") === 0
        && fin($pelG, $pidG)['ledger'] === 0,
        'http=' . $r[0] . ' row=' . json_encode($rowG));
    $r = postNotify('A102V2-EG', $amtG, $T, $txtG, true, 'id.co.shopee.pay');
    ck('G2 duplikat pkg id.co.shopee.pay sebelum settle: 200 ambiguous candidates=1 ikatan lestari',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && (int)($r[1]['match']['candidates'] ?? -1) === 1
        && fin($pelG, $pidG)['ledger'] === 0,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
} else {
    // ===== Fase2 sesudah revoke raw-key persis =====
    $pel = 999910301;
    $amt = $amtOf(100000, 211);
    $row = logRow('A102V2-E1');
    $pid = (int)($row['matched_id_proforma'] ?? 0);
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('R1 pasca-revoke duplikat sesudah settle fase1: ACK 200 matched via view, nol efek kedua',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
        && (int)($r[1]['match']['proforma'] ?? 0) === $pid
        && fin($pel, $pid) === ['status' => 'PAID', 'ledger' => 1, 'poin' => 17, 'masa' => 35],
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $nc = sslConn($V2_HOST, 'qris_notify_v2', 'A102V2_NOTIFY_V2_PW', 'audit102v2_v2_iso', "$ROOT/authority/ca-v2.pem");
    $negSql = [
        "SELECT evidence_key FROM qris_evidence_bindings LIMIT 1",
        "SELECT evidence_key FROM qris_manual_releases LIMIT 1",
        "SELECT result_json FROM qris_release_operations LIMIT 1",
        "SELECT digits FROM qris_evidence_watch LIMIT 1",
        "SELECT receipt_ref FROM qris_receipt_claims LIMIT 1",
        "UPDATE qris_evidence_watch SET provider='x'",
        "DELETE FROM qris_evidence_watch",
        "UPDATE qris_manual_releases SET consumed_at=NULL",
        "DELETE FROM qris_notif_log WHERE id=918",
        "CREATE TABLE a102v2_jahat (x INT)",
    ];
    $negAll = $nc !== null; $negDetail = [];
    foreach ($negSql as $sql) {
        $res = $nc ? $nc->query($sql) : false;
        if ($res !== false) { $negAll = false; $negDetail[] = "LOLOS: $sql"; }
    }
    $pos = $nc
        && $nc->query("SELECT state, tuple_evidence_sha256 FROM qris_notify_tuple_status LIMIT 1") !== false
        && $nc->query("SELECT evidence_sha256 FROM qris_notify_binding_status LIMIT 1") !== false
        && $nc->query("SELECT evidence_sha256 FROM qris_notify_release_status LIMIT 1") !== false
        && $nc->query("SELECT digits_sha256 FROM qris_notify_watch_status LIMIT 1") !== false
        && $nc->query("SELECT receipt_sha256 FROM qris_notify_receipt_claim_status LIMIT 1") !== false;
    ck('R2 pasca-revoke principal v2: view hash terbaca; mentah bindings/releases/ops/watch/receipt + tulis watch/releases + DELETE/DDL ditolak',
        $pos === true && $negAll, implode('; ', $negDetail));
    if ($nc) $nc->close();
    // normal baru utuh pasca-revoke
    $pel2 = 999910305; [$pid2, $amt2] = fixtureV2($pel2, 90000, 215);
    $txt2 = 'Rp' . $fmt($amt2) . ' diterima. transaksi 776655443322';
    $r = postNotify('A102V2-E2', $amt2, $T, $txt2, true, 'com.shopeepay.merchant-sintetis');
    $row2 = logRow('A102V2-E2');
    ck('R3 pasca-revoke notify normal baru (pkg sintetis): karantina terikat + watch anchor via INSERT kolom sempit, nol kredit',
        $r[0] === 200 && (int)($r[1]['match']['candidates'] ?? -1) === 1
        && (int)($row2['matched_id_proforma'] ?? 0) === $pid2
        && qn($v2, "SELECT COUNT(*) n FROM qris_evidence_watch WHERE digits='776655443322' AND provider='auto'") === 1
        && fin($pel2, $pid2)['ledger'] === 0,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($row2));
    $r = postNotify('A102V2-E2', $amt2, $T, $txt2, true, 'com.shopeepay.merchant-sintetis');
    ck('R4 pasca-revoke duplikat sebelum settle: 200 ambiguous candidates=1',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && (int)($r[1]['match']['candidates'] ?? -1) === 1
        && fin($pel2, $pid2)['ledger'] === 0,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $rel = cli(relArgs((int)$row2['id'], $pid2, $pel2, '776655443322', 'shopeepay'));
    $r = postNotify('A102V2-E2', $amt2, $T, $txt2, true, 'com.shopeepay.merchant-sintetis');
    ck('R5 pasca-revoke release + duplikat ACK 200 matched via view ledger tepat 1 poin/masa sekali',
        !empty($rel['applied']) && $r[0] === 200
        && ($r[1]['match']['status'] ?? '') === 'matched'
        && fin($pel2, $pid2) === ['status' => 'PAID', 'ledger' => 1, 'poin' => 17, 'masa' => 35],
        json_encode($rel) . ' dup=' . json_encode($r[1]));
    $r = postNotify('A102V2-E2', $amt2, $T, 'Rp' . $fmt($amt2) . ' diterima. transaksi 776655443399', true, 'com.shopeepay.merchant-sintetis');
    ck('R6 pasca-revoke duplikat payload tamper sesudah settle: 500 park nol efek',
        $r[0] === 500 && fin($pel2, $pid2)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $relJ = cli('--journal-reconcile --actor=Izzudin');
    ck('J1 journal-reconcile scan PASS sesudah settlement v2',
        !empty($relJ['ok']), json_encode($relJ));
    ck('J2 invarian 918/919/920 lestari kedua DB + outbox attempts 0 nol dispatch',
        qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
        && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
        && qn($wg, "SELECT COALESCE(SUM(attempts),0) n FROM paylist_effect_outbox") === 0
        && qn($v2, "SELECT COALESCE(SUM(attempts),0) n FROM qris_effect_outbox") === 0);
}
echo "AUDIT102 v2 harness fase=$PHASE PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
