<?php
// Audit100-A topup: kandidat composed A95 (tree audit89 +
// overlay audit95 + trigger/principal audit94/95 + authority
// c88fd4d1 + sink) di iso laptopgrt2. Mode baseline = artefak
// A95 persis (reproduksi FAIL diharapkan); mode patched =
// target STRING persis. Notify HTTP asli + release CLI
// authority asli. Produksi tidak disentuh, nol dispatch.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.32.0.98'; $V2_HOST = '172.32.0.99';
$NONEXEC = '172.32.0.101';
$EXEC_PORT = 18717; $NONEXEC_PORT = 18718;
$ROOT = '/srv/a101c';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
$secret = (string)(getenv('A101C_NOTIFY_SECRET') ?: '');
if ($secret === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT100 topup harness mulai waktu=" . date('c') . "\n";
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
function postNotify($dedupe, $amount, $title, $text, $withSecret = true) {
    global $secret, $EXEC_PORT;
    $body = json_encode(['type' => 'payment', 'device' => 'A101C',
        'pkg' => 'com.gojek.gopaymerchant', 'dedupe_key' => $dedupe,
        'title' => $title, 'text' => $text, 'amount' => $amount,
        'notif_time' => '2026-12-19 12:00:00']);
    $headers = ["Content-Type: application/json\r\n"];
    if ($withSecret) $headers[] = "X-QRIS-Secret: $secret\r\n";
    return httpRaw('127.0.0.1', $EXEC_PORT, '/paylist/notify.php', $body, $headers);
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
        'email' => "$idtrx@example.invalid", 'alamat' => 'A101C', 'bank' => 'A101C',
        'no_rek' => 'A101C', 'saldo' => $saldo, 'refcode' => $idtrx]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => $idtrx,
        'id_pelanggan' => $noHp, 'nama_pelanggan' => $nama,
        'layanan' => 'TopUp-Saldo', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00', 'nama_mitra' => $nama]);
    $amount = $amtOf($base, $kode);
    $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')");
    return [$mid, $pid, $amount];
}
function fixtureCustomer($pel, $base, $kode, $idtrx) {
    global $wg, $amtOf;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel,
        'nama_pelanggan' => 'A101C Test', 'layanan' => 'A101C-Profile',
        'email' => "a101c-$pel@example.invalid", 'no_hp' => '6280000000026',
        'username' => "a101c-$pel", 'tagihan' => $base,
        'password' => 'A101C-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A101C-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => $idtrx,
        'id_pelanggan' => (string)$pel, 'nama_pelanggan' => 'A101C Test',
        'layanan' => 'A101C-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00']);
    $amount = $amtOf($base, $kode);
    $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')");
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
function efekTopup($idtrx) { global $wg;
    return [qn($wg, "SELECT COUNT(*) n FROM saldo_history"),
            qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='" . $wg->real_escape_string($idtrx) . "'"),
            qn($wg, "SELECT COUNT(*) n FROM paylist_effect_outbox")];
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

// ---------- setup seed (pola gabungan A95) ----------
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

// S0 tipe kolom target: STRING persis varchar(20) = payment.id_pelanggan.
$col = q1($wg, "SELECT COLUMN_TYPE,COLLATION_NAME,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_log' AND COLUMN_NAME='matched_id_pelanggan'");
$payCol = q1($wg, "SELECT COLUMN_TYPE,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment' AND COLUMN_NAME='id_pelanggan'");
$uniq = qn($wg, "SELECT COUNT(*) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mitra' AND INDEX_NAME='no_hp' AND NON_UNIQUE=0");
ck('S0 matched_id_pelanggan varchar(20) nullable = payment.id_pelanggan; mitra.no_hp unik di skema staging',
    ($col['COLUMN_TYPE'] ?? '') === 'varchar(20)' && ($col['IS_NULLABLE'] ?? '') === 'YES'
    && ($col['COLUMN_TYPE'] ?? '') === ($payCol['COLUMN_TYPE'] ?? '?') && $uniq === 1,
    json_encode($col) . ' payment=' . json_encode($payCol) . " uniq=$uniq");

// ===== T: topup utama 08... (>32-bit) notify ACK + duplicate =====
[$mitra1, $pid1, $amt1] = fixtureTopup('089900000001', 'Mitra A101C-1', 7000, 50000, 101, 'A101C-T1');
$r = postNotify('A101C-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)), false);
ck('T0 ingress tanpa secret 401 nol baris nol kredit',
    $r[0] === 401 && logRow('A101C-E1') === null && saldoMitra($mitra1) === 7000,
    'http=' . $r[0]);
$r = postNotify('A101C-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
$row1 = logRow('A101C-E1');
ck('T1 notify topup 089900000001 composed principal: HTTP 200 ACK ambiguous durabel candidates=1 karantina terikat payment/pelanggan persis, nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && ($r[1]['match']['quarantined'] ?? null) === true
    && ($row1['matched_id_pelanggan'] ?? null) === '089900000001'
    && (int)($row1['matched_id_payment'] ?? 0) === $pid1
    && ($row1['match_status'] ?? '') === 'ambiguous'
    && empty($row1['applied_at']) && saldoMitra($mitra1) === 7000
    && q1($wg, "SELECT status FROM payment WHERE id=$pid1")['status'] === 'UNPAID'
    && efekTopup('A101C-T1') === [0, 0, 0],
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($row1));
$r = postNotify('A101C-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('T2 duplikat persis notify: HTTP 200 ACK, tepat 1 baris, nol kredit',
    $r[0] === 200 && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A101C-E1'") === 1
    && saldoMitra($mitra1) === 7000 && efekTopup('A101C-T1') === [0, 0, 0],
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postNotify('A101C-E1', $amt1 + 1, $T_WG, 'Rp beda di Intermedia Network Solution.');
ck('T3 duplikat payload beda: HTTP 500 park, nol kredit',
    $r[0] === 500 && saldoMitra($mitra1) === 7000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$log1 = (int)($row1['id'] ?? 0);

// ===== C/G: tabrakan + pelanggan legacy (kontrol negatif/positif) =====
[$mitra2, $pid2, $amt2] = fixtureTopup('089900000002', 'Mitra A101C-2', 3000, 75000, 102, 'A101C-T2');
[$pidC2, $amtC2] = fixtureCustomer(999900002, 75000, 102, 'A101C-C2');
$r = postNotify('A101C-E2', $amt2, $T_WG, sprintf($X_WG, $fmt($amt2)));
$row2 = logRow('A101C-E2');
ck('C1 tabrakan nominal topup/pelanggan: 200 ambiguous tak terikat, keduanya UNPAID nol kredit',
    $r[0] === 200 && ($row2['match_status'] ?? '') === 'ambiguous'
    && ($row2['matched_id_payment'] ?? null) === null
    && ($row2['matched_id_pelanggan'] ?? null) === null
    && saldoMitra($mitra2) === 3000
    && q1($wg, "SELECT status FROM payment WHERE id=$pid2")['status'] === 'UNPAID'
    && q1($wg, "SELECT status FROM payment WHERE id=$pidC2")['status'] === 'UNPAID',
    'http=' . $r[0] . ' row=' . json_encode($row2));
[$pidC1, $amtC1] = fixtureCustomer(999900001, 100000, 103, 'A101C-C1');
$r = postNotify('A101C-E3', $amtC1, $T_WG, sprintf($X_WG, $fmt($amtC1)));
$rowC1 = logRow('A101C-E3');
ck('G1 pelanggan legacy 999900001 composed principal: 200 ACK ambiguous durabel candidates=1 karantina terikat payment/pelanggan persis, nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && ($r[1]['match']['quarantined'] ?? null) === true
    && ($rowC1['matched_id_pelanggan'] ?? null) === '999900001'
    && (int)($rowC1['matched_id_payment'] ?? 0) === $pidC1
    && ($rowC1['match_status'] ?? '') === 'ambiguous'
    && empty($rowC1['applied_at']),
    'http=' . $r[0] . ' row=' . json_encode($rowC1));

// ===== D: 08... vs 8... distinct (nilai numerik sama) =====
[$mitraD1, $pidD1, $amtD1] = fixtureTopup('089900000003', 'Mitra A101C-D1', 1000, 60000, 104, 'A101C-D1');
[$mitraD2, $pidD2, $amtD2] = fixtureTopup('89900000003', 'Mitra A101C-D2', 2000, 65000, 105, 'A101C-D2');
$rD1 = postNotify('A101C-ED1', $amtD1, $T_WG, sprintf($X_WG, $fmt($amtD1)));
$rD2 = postNotify('A101C-ED2', $amtD2, $T_WG, sprintf($X_WG, $fmt($amtD2)));
$rowD1 = logRow('A101C-ED1'); $rowD2 = logRow('A101C-ED2');
ck('D1 target 089900000003 vs 89900000003 distinct: dua notify ACK 200 durabel, nol kredit (ikatan persis dibuktikan B/D2)',
    $rD1[0] === 200 && $rD2[0] === 200
    && saldoMitra($mitraD1) === 1000 && saldoMitra($mitraD2) === 2000,
    'http=' . $rD1[0] . '/' . $rD2[0] . ' d1=' . json_encode($rowD1) . ' d2=' . json_encode($rowD2));
// Release D1 normal: hanya mitra D1 yang terkredit.
$relD = cli(relArgs((int)($rowD1['id'] ?? 0), $pidD1, '089900000003', 'A101C-BUKTI-D1-1001'));
ck('D2 release topup 08... tepat sekali: PAID, saldo D1 1000->61000, D2 tetap 2000, ledger tepat 1',
    !empty($relD['ok']) && !empty($relD['applied'])
    && q1($wg, "SELECT status FROM payment WHERE id=$pidD1")['status'] === 'PAID'
    && q1($wg, "SELECT status FROM payment WHERE id=$pidD2")['status'] === 'UNPAID'
    && saldoMitra($mitraD1) === 61000 && saldoMitra($mitraD2) === 2000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A101C-D1'") === 1
    && qn($wg, "SELECT COUNT(*) n FROM saldo_history WHERE username='Mitra A101C-D1'") === 1,
    json_encode($relD) . ' saldoD1=' . saldoMitra($mitraD1) . ' saldoD2=' . saldoMitra($mitraD2));
$relD2 = cli(relArgs((int)($rowD1['id'] ?? 0), $pidD1, '089900000003', 'A101C-BUKTI-D1-1001'));
ck('D3 retry release tuple identik: idempoten nol efek kedua',
    saldoMitra($mitraD1) === 61000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A101C-D1'") === 1
    && qn($wg, "SELECT COUNT(*) n FROM saldo_history WHERE username='Mitra A101C-D1'") === 1,
    json_encode($relD2));


// ===== B: ikatan karantina STRING persis via fungsi matcher
// langsung koneksi admin iso (label jujur: BUKAN principal
// notify; principal composed route-hold karena grant SELECT
// tombstone/generasi absen — residual terpisah). Ini B1/B2/B4
// audit99 di tree/skema composed A95 vs patched.
[$mitraB, $pidB, $amtB] = fixtureTopup('089900000007', 'Mitra A101C-B', 5000, 70000, 107, 'A101C-B1');
require_once "$ROOT/html/paylist/paylist_match.php";
$payloadB = json_encode(['type' => 'payment', 'device' => 'A101C',
    'pkg' => 'com.gojek.gopaymerchant', 'title' => $T_WG,
    'text' => sprintf($X_WG, $fmt($amtB)), 'amount' => $amtB,
    'notif_time' => '2026-12-19 12:00:00']);
$stB = $wg->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A101C','com.gojek.gopaymerchant',?,?,?,?,?,'logged',?)");
$ntB = '2026-12-19 12:00:00'; $txtB = sprintf($X_WG, $fmt($amtB)); $keyB = 'A101C-EB';
$stB->bind_param('isssss', $amtB, $T_WG, $txtB, $ntB, $keyB, $payloadB);
$stB->execute(); $logB = (int)$stB->insert_id; $stB->close();
$mB = paylist_match_notification($wg, $logB);
$rowB = logRow('A101C-EB');
ck('B1 matcher langsung topup tunggal: ambiguous candidates=1 durable karantina terikat STRING persis 089900000007 nol kredit',
    ($mB['status'] ?? '') === 'ambiguous' && ($mB['candidates'] ?? -1) === 1
    && !empty($mB['durable']) && !empty($mB['quarantined'])
    && (int)($rowB['matched_id_payment'] ?? 0) === $pidB
    && ($rowB['matched_id_pelanggan'] ?? null) === '089900000007'
    && empty($rowB['applied_at']) && saldoMitra($mitraB) === 5000,
    json_encode($mB) . ' row=' . json_encode($rowB));
$dupB = paylist_duplicate_notification($wg, 'A101C-EB', $amtB, 'payment',
    ['type' => 'payment', 'device' => 'A101C', 'pkg' => 'com.gojek.gopaymerchant',
     'title' => $T_WG, 'text' => $txtB, 'amount' => $amtB,
     'notif_time' => '2026-12-19 12:00:00']);
ck('B2 duplikat persis matcher: ambiguous durable ikatan persis lestari tepat 1 baris nol kredit',
    ($dupB['status'] ?? '') === 'ambiguous' && !empty($dupB['durable'])
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A101C-EB'") === 1
    && (logRow('A101C-EB')['matched_id_pelanggan'] ?? null) === '089900000007'
    && saldoMitra($mitraB) === 5000,
    json_encode($dupB));

// ===== R: release utama — negatif dulu, lalu UNKNOWN tepat sekali =====
$relBad = cli(relArgs($log1, $pid1, '89900000001', 'A101C-BUKTI-T1-1001'));
ck('R1 release target tanpa nol depan (89900000001) ditolak nol efek',
    empty($relBad['applied']) && saldoMitra($mitra1) === 7000
    && q1($wg, "SELECT status FROM payment WHERE id=$pid1")['status'] === 'UNPAID',
    json_encode($relBad));
$relBad = cli(relArgs($log1, $pidC1, '089900000001', 'A101C-BUKTI-T1-1001'));
ck('R2 release payment pelanggan lain ditolak nol efek',
    empty($relBad['applied']) && saldoMitra($mitra1) === 7000
    && q1($wg, "SELECT status FROM payment WHERE id=$pid1")['status'] === 'UNPAID',
    json_encode($relBad));
$relBad = cli(relArgs($log1, $pid1, '089900000001', 'A101C-BUKTI-T1-1001', 'Ridwan'), '', 1000);
ck('R3 aktor backup uid operator ditolak nol efek',
    empty($relBad['applied']) && saldoMitra($mitra1) === 7000,
    json_encode($relBad));
setRole('operator', true);
$relU = cli(relArgs($log1, $pid1, '089900000001', 'A101C-BUKTI-T1-1001'),
    'PAYLIST_AUDIT87_INJECT=ack_lost:2 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
setRole('operator', false);
$op1 = q1($wg, "SELECT actor,state,id_pelanggan,result_json FROM paylist_manual_operations WHERE payment_id=$pid1");
$opDoc = json_decode((string)($op1['result_json'] ?? ''), true);
$ob1 = qn($wg, "SELECT COUNT(*) n FROM paylist_effect_outbox WHERE log_id=$log1");
ck('R4 UNKNOWN sesudah commit ekonomi topup: applied=null UNKNOWN, ekonomi tepat sekali',
    array_key_exists('applied', $relU) && $relU['applied'] === null
    && ($relU['commit_status'] ?? '') === 'UNKNOWN'
    && q1($wg, "SELECT status FROM payment WHERE id=$pid1")['status'] === 'PAID'
    && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A101C-T1'") === 1
    && qn($wg, "SELECT COUNT(*) n FROM saldo_history WHERE username='Mitra A101C-1'") === 1,
    json_encode($relU) . ' saldo=' . saldoMitra($mitra1) . " outbox_log=$ob1");
ck('R5 tuple/journal target STRING persis; proyeksi ops id_pelanggan=0 non-otoritatif konsisten',
    ($opDoc['tuple']['target'] ?? null) === '089900000001'
    && (int)($op1['id_pelanggan'] ?? -1) === 0
    && ($op1['state'] ?? '') === 'settled'
    && (logRow('A101C-E1')['matched_id_pelanggan'] ?? null) === '089900000001',
    'op=' . json_encode($op1));
$relRetry = cli(relArgs($log1, $pid1, '089900000001', 'A101C-BUKTI-T1-1001'));
ck('R6 retry sesudah UNKNOWN tuple identik: nol kredit/ledger kedua',
    saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A101C-T1'") === 1
    && qn($wg, "SELECT COUNT(*) n FROM saldo_history WHERE username='Mitra A101C-1'") === 1,
    json_encode($relRetry));
$relBad = cli(relArgs($log1, $pid1, '089900000001', 'A101C-BUKTI-LAIN-1002'));
ck('R7 evidence berbeda sesudah UNKNOWN ditolak nol efek kedua',
    empty($relBad['applied']) && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A101C-T1'") === 1,
    json_encode($relBad));
$r = postNotify('A101C-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8 duplikat notify sesudah settlement: ACK 200 tepat 1 baris nol kredit kedua',
    $r[0] === 200 && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A101C-E1'") === 1
    && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== U: recipient duplikat/ambigu tidak kredit multi =====
// Skema staging punya UNIQUE no_hp; fixture iso melepas indeks
// itu untuk membuktikan pertahanan kardinalitas kode sendiri
// (jangan inferensi unik dari skema produksi).
[$mitraU1, $pidU, $amtU] = fixtureTopup('089900000009', 'Mitra A101C-U1', 4000, 55000, 106, 'A101C-U1');
$r = postNotify('A101C-EU', $amtU, $T_WG, sprintf($X_WG, $fmt($amtU)));
$rowU = logRow('A101C-EU');
$wg->query("ALTER TABLE mitra DROP INDEX no_hp");
$mitraU2 = insertGeneric($wg, 'mitra', ['nama_mitra' => 'Mitra A101C-U2',
    'no_hp' => '089900000009', 'email' => 'a101c-u2@example.invalid',
    'alamat' => 'A101C', 'bank' => 'A101C', 'no_rek' => 'A101C',
    'saldo' => 9000, 'refcode' => 'A101C-U2']);
$relDup = cli(relArgs((int)($rowU['id'] ?? 0), $pidU, '089900000009', 'A101C-BUKTI-U1-1001'));
ck('U1 recipient no_hp duplikat (indeks unik dilepas di iso): release ditolak, kedua saldo utuh, UNPAID',
    $r[0] === 200 && empty($relDup['applied'])
    && saldoMitra($mitraU1) === 4000 && saldoMitra($mitraU2) === 9000
    && q1($wg, "SELECT status FROM payment WHERE id=$pidU")['status'] === 'UNPAID'
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A101C-U1'") === 0,
    'http=' . $r[0] . ' rel=' . json_encode($relDup));

// ===== M: trigger marker byte-exact atas matched_id_pelanggan =====
function sslConn($host, $user, $passEnv, $db, $ca) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = mysqli_init();
    $c->ssl_set(null, null, $ca, null, null);
    $ok = $c->real_connect($host, $user, (string)getenv($passEnv), $db, 3306, null,
        MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
    return $ok ? $c : null;
}
$wr = sslConn($WG_HOST, 'a101c_writer_wg', 'A101C_WR_WG_PW', 'a101c_wg_iso', "$ROOT/authority/ca-wg.pem");
$nc = sslConn($WG_HOST, 'paylist_notify_wg', 'A101C_NOTIFY_WG_PW', 'a101c_wg_iso', "$ROOT/authority/ca-wg.pem");
$markerHash = hash('sha256', 'audit100-marker-topup-sintetis');
$insOk = $wr && $wr->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('A101C','synthetic',50451,'','','2026-12-19 12:00:00','audit85-handoff:$markerHash','ambiguous','089900000001',$pid1,'{}')");
$noopOk = $nc && $nc->query("UPDATE paylist_log SET id=id WHERE dedupe_key='audit85-handoff:$markerHash'");
$noopErr = $nc ? $nc->error : 'koneksi notify gagal';
$odkuOk = $nc && $nc->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A101C','com.gojek.gopaymerchant',$amt1,'$T_WG','" . $wg->real_escape_string(sprintf($X_WG, $fmt($amt1))) . "','2026-12-19 12:00:00','A101C-E1','logged','{}') ON DUPLICATE KEY UPDATE id=id");
$odkuErr = $nc ? $nc->error : 'koneksi notify gagal';
$spaceOk = $nc && $nc->query("UPDATE paylist_log SET matched_id_pelanggan='089900000001 ' WHERE dedupe_key='audit85-handoff:$markerHash'");
$spaceErr = $nc ? $nc->error : 'koneksi notify gagal';
$stripOk = $nc && $nc->query("UPDATE paylist_log SET matched_id_pelanggan='89900000001' WHERE dedupe_key='audit85-handoff:$markerHash'");
$stripErr = $nc ? $nc->error : 'koneksi notify gagal';
$markerRow = logRow("audit85-handoff:$markerHash");
ck('M1 trigger marker: no-op + ODKU id=id lolos; mutasi spasi-ekor/nol-depan matched ditolak byte-exact',
    $insOk === true && $noopOk === true && $odkuOk === true
    && $spaceOk === false && $stripOk === false
    && ($markerRow['matched_id_pelanggan'] ?? null) === '089900000001',
    "ins=" . var_export($insOk, true) . " noop=" . var_export($noopOk, true)
    . " odku=" . var_export($odkuOk, true) . " noopErr=$noopErr odkuErr=$odkuErr spaceErr=$spaceErr stripErr=$stripErr row=" . json_encode($markerRow));
$wg->query("DELETE FROM paylist_log WHERE dedupe_key='audit85-handoff:$markerHash'");
if ($wr) $wr->close();
if ($nc) $nc->close();

// ===== J: journal-reconcile scan composed =====
$relJ = cli('--journal-reconcile --actor=Izzudin');
ck('J1 journal-reconcile scan PASS sesudah settlement topup (tuple string persis)',
    !empty($relJ['ok']), json_encode($relJ));
ck('J2 invarian 918/919/920 lestari + outbox attempts 0 nol dispatch',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
    && qn($wg, "SELECT COALESCE(SUM(attempts),0) n FROM paylist_effect_outbox") === 0
    && qn($v2, "SELECT COALESCE(SUM(attempts),0) n FROM qris_effect_outbox") === 0);
echo "AUDIT100 topup harness PASS=$pass FAIL=$fail waktu=" . date('c') . "\n";
exit($fail === 0 ? 0 : 1);
