<?php
// Audit91 CLI — staging iso laptopgrt2 saja. Regresi entry
// bayarQR hardcoded v2new (re-audit audit90 poin 1): entry RO
// eksekutor terpin WG, destination/callback dialek/writer
// scoped, RO list per tree, tanpa db_config web (db_config
// iso tidak terbaca operator/backup + host salah). Produksi
// tidak disentuh, nol dispatch live.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$WG_HOST = '172.26.0.98'; $V2_HOST = '172.26.0.99';
$ROOT = '/srv/a91';
$CFG_PATH = "$ROOT/paylist-release-authority.json";
echo "AUDIT91 CLI harness waktu=" . date('c') . "\n";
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
$wg = adminConn($WG_HOST, 'a91_admin_wg', 'A91_ADMIN_WG_PW', 'a91_wg_iso');
$v2 = adminConn($V2_HOST, 'a91_admin_v2', 'A91_ADMIN_V2_PW', 'a91_v2_iso');
function cliRaw($tree, $args, $envPrefix = '', $uid = 1000, $gid = 1005) {
    global $ROOT;
    return sh('cd ' . escapeshellarg("$ROOT/html") . ' && ' . $envPrefix
        . 'setpriv --reuid=' . $uid . ' --regid=' . $gid
        . ' --clear-groups php ' . $tree . '/containment_release.php ' . $args);
}
function cli($tree, $args, $envPrefix = '', $uid = 1000, $gid = 1005) {
    [$rc, $out] = cliRaw($tree, $args, $envPrefix, $uid, $gid);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc, '_raw' => $out]
        : ['ok' => false, 'applied' => false, 'note' => $out, '_rc' => $rc, '_raw' => $out];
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
function fixtureV2($base, $kode) {
    global $pelSeq, $v2; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A91 Test',
        'layanan' => 'A91-Profile', 'email' => "a91-$pel@example.invalid",
        'email2' => "a91b-$pel@example.invalid",
        'no_hp' => '6280000000021', 'no_hp2' => '6280000000022',
        'username' => "a91-$pel", 'tagihan' => $base,
        'password' => 'A91-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A91-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A91-$pel-$kode",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A91 Test',
        'layanan' => 'A91-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fixtureWg($base, $kode) {
    global $pelSeq, $wg; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A91 Test',
        'layanan' => 'A91-Profile', 'email' => "a91-$pel@example.invalid",
        'no_hp' => '6280000000023', 'username' => "a91-$pel", 'tagihan' => $base,
        'password' => 'A91-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A91-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A91-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A91 Test',
        'layanan' => 'A91-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00']);
    try { $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
function insertLog($billing, $dedupe, $amount, $pel = null, $pid = null, $hold = false) {
    global $wg, $v2, $fmt;
    $db = $billing === 'v2new' ? $v2 : $wg;
    $table = $billing === 'v2new' ? 'qris_notif_log' : 'paylist_log';
    $matched = $billing === 'v2new' ? 'matched_id_proforma' : 'matched_id_payment';
    $title = $billing === 'v2new' ? 'ShopeePay Merchant' : 'GoPay Merchant';
    $text = $billing === 'v2new'
        ? sprintf('Rp%s diterima di Netter.', $fmt($amount))
        : sprintf('Rp%s di Intermedia Network Solution.', $fmt($amount));
    $pkg = $billing === 'v2new' ? 'id.co.shopee.pay' : 'com.gojek.gopaymerchant';
    $note = $hold
        ? 'audit83 route-hold lintas billing: 0 kandidat eligible di billing ini; SLA review <=24 jam'
        : 'containment B: rematch otomatis dikarantina (pemicu audit91); pelepasan manual berbukti independen saja, SLA review <=24 jam';
    $st = $db->prepare("INSERT INTO $table (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,matched_id_pelanggan,$matched,apply_note,payload_json) VALUES ('A91',?,?,?,?,?,?,'ambiguous',?,?,?,'{}')");
    $nt = '2026-12-18 08:00:00';
    $st->bind_param('sisssssis', $pkg, $amount, $title, $text, $nt, $dedupe, $pel, $pid, $note);
    $st->execute(); $id = (int)$db->insert_id; $st->close();
    return $id;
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
    $c = q1($wg, "SELECT poin,masa_aktif,status_pembayaran FROM pelanggan WHERE id_pelanggan=$pel");
    $led = q1($wg, "SELECT COUNT(*) n, COALESCE(SUM(tagihan),0) s FROM pemasukan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?', 'pemasukan' => (int)$led['n'],
        'ledger_sum' => (int)$led['s'], 'poin' => (int)($c['poin'] ?? -1),
        'masa' => (int)($c['masa_aktif'] ?? -1), 'pel_status' => $c['status_pembayaran'] ?? '?'];
}
function logRow($billing, $dedupe) { global $wg, $v2;
    $db = $billing === 'v2new' ? $v2 : $wg;
    $table = $billing === 'v2new' ? 'qris_notif_log' : 'paylist_log';
    $matched = $billing === 'v2new' ? 'matched_id_proforma' : 'matched_id_payment';
    $st = $db->prepare("SELECT id,amount,match_status,matched_id_pelanggan,$matched AS matched_id,applied_at,apply_note FROM $table WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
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
function journalSeq() { global $ROOT;
    $raw = (string)@file_get_contents("$ROOT/authority/cross-audit.jsonl");
    return $raw === '' ? 0 : count(array_filter(explode("\n", trim($raw))));
}

// ---- setup seed ----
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
    try { $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('" . hash('sha256', 'a91-iso') . "')"); } catch (Throwable $e) {}
    try { $db->query("INSERT INTO poin_status (status_pembayaran, poin) VALUES ('UNPAID',10),('ISOLIR',5),('SUSPEND',1),('PAID',0) ON DUPLICATE KEY UPDATE poin=VALUES(poin)"); } catch (Throwable $e) { echo "WARN poin_status: " . $e->getMessage() . "\n"; }
    try { $db->query("DELETE FROM users WHERE username IN ('Izzudin','Ridwan')"); } catch (Throwable $e) {}
}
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
        $wg->query("INSERT INTO users (" . implode(',', $names) . ") VALUES (" . implode(',', $vals) . ")");
    }
} catch (Throwable $e) { echo "WARN users wg: " . $e->getMessage() . "\n"; }
foreach ([918, 919, 920] as $id) {
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A91','synthetic',NULL,'','',NULL,'A91-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A91','synthetic',NULL,'','','','A91-SEED-$id','logged','{}')");
}
ck('setup seed 918/919/920 kedua DB iso + 2 host server_id/hostname beda',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
    && (int)q1($wg, "SELECT @@server_id sid")['sid'] === 9001
    && (int)q1($v2, "SELECT @@server_id sid")['sid'] === 9002);
[$rcOp] = sh('setpriv --reuid=1000 --regid=1005 --clear-groups cat /srv/a91/html/db_config.php');
[$rcBk] = sh('setpriv --reuid=1001 --regid=1005 --clear-groups cat /srv/a91/html/db_config.php');
$stDb = stat('/srv/a91/html/db_config.php');
ck('setup db_config web tidak terbaca operator+backup (mode/grup web, host salah)',
    $rcOp !== 0 && $rcBk !== 0 && ($stDb['mode'] & 0777) === 0640
    && (int)$stDb['gid'] === 1006,
    'mode=' . decoct($stDb['mode'] & 0777) . ' gid=' . $stDb['gid']);
$ident = cli('bayarQR', '--journal-identity');
ck('setup journal-identity operator executor=warganet',
    !empty($ident['ok']) && ($ident['executor_billing'] ?? '') === 'warganet',
    json_encode($ident));

// ---- RO list per tree ----
[$pelL2, $pidL2, $amtL2] = fixtureV2(111000, 911);
$logL2 = insertLog('v2new', 'A91-LIST-V2', $amtL2, $pelL2, $pidL2);
[$pelLW, $pidLW, $amtLW] = fixtureWg(112000, 912);
$logLW = insertLog('warganet', 'A91-LIST-WG', $amtLW, $pelLW, $pidLW);
[, $listV2] = cliRaw('bayarQR', '--list --limit=500');
[, $listWg] = cliRaw('paylist', '--list --limit=500');
ck('list RO bayarQR hanya antrean v2 (matched_id_proforma, tanpa baris wg)',
    (strpos($listV2, '"matched_id_proforma":' . $pidL2) !== false
        || strpos($listV2, '"matched_id_proforma":"' . $pidL2 . '"') !== false)
    && strpos($listV2, '"matched_id_payment"') === false
    && strpos($listV2, 'quarantine_total=') !== false, trim(substr($listV2, -120)));
ck('list RO paylist hanya antrean wg (matched_id_payment, tanpa baris v2)',
    (strpos($listWg, '"matched_id_payment":' . $pidLW) !== false
        || strpos($listWg, '"matched_id_payment":"' . $pidLW . '"') !== false)
    && strpos($listWg, '"matched_id_proforma"') === false
    && strpos($listWg, 'quarantine_total=') !== false, trim(substr($listWg, -120)));
[, $listBk1] = cliRaw('bayarQR', '--list --limit=5', '', 1001);
[, $listBk2] = cliRaw('paylist', '--list --limit=5', '', 1001);
ck('list RO backup uid1001 kedua tree jalan tanpa db_config',
    strpos($listBk1, 'quarantine_total=') !== false
    && strpos($listBk2, 'quarantine_total=') !== false);
$badList = cli('bayarQR', '--list', '', 1003);
$webList = cli('paylist', '--list', '', 1002, 1006);
ck('list wrong UID1003 BLOCK_ACTOR + web UID1002 BLOCK (config tak terbaca web)',
    ($badList['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && strpos((string)($webList['authority_decision'] ?? ''), 'BLOCK') === 0,
    json_encode([$badList['authority_decision'] ?? null, $webList['authority_decision'] ?? null]));

// ---- direct v2 plain (regresi utama) + retry + konflik ----
$rel = cli('bayarQR', relArgs($logL2, $pidL2, $pelL2, 'A91-BUKTI-D1-9111'));
$f = finV2($pelL2, $pidL2);
ck('direct v2 plain bayarQR operator: applied, authority=warganet destination=v2new (bukan BLOCK_NON_EXECUTOR)',
    !empty($rel['ok']) && !empty($rel['applied'])
    && ($rel['authority_billing'] ?? '') === 'warganet'
    && ($rel['destination_billing'] ?? '') === 'v2new'
    && $f['status'] === 'PAID' && $f['pemasukan'] === 1 && $f['ledger_sum'] === 111000
    && $f['poin'] === 17 && $f['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($f));
$rel = cli('bayarQR', relArgs($logL2, $pidL2, $pelL2, 'A91-BUKTI-D1-9111'));
ck('direct v2 retry tuple identik idempoten tepat sekali',
    finV2($pelL2, $pidL2) === $f, json_encode($rel));
$rel = cli('bayarQR', relArgs($logL2, $pidL2, $pelL2, 'A91-BUKTI-BEDA-9112'));
ck('direct v2 evidence berbeda BLOCK_ORIGIN_CONFLICT nol kredit kedua',
    empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_ORIGIN_CONFLICT'
    && finV2($pelL2, $pidL2) === $f, json_encode($rel));

// ---- direct WG plain paylist + retry ----
$rel = cli('paylist', relArgs($logLW, $pidLW, $pelLW, 'A91-BUKTI-D2-9121', '', 'gopay'));
$fW = finWg($pelLW, $pidLW);
ck('direct wg plain paylist operator: applied destination=warganet ledger tepat sekali',
    !empty($rel['ok']) && !empty($rel['applied'])
    && ($rel['destination_billing'] ?? '') === 'warganet'
    && $fW['status'] === 'PAID' && $fW['pemasukan'] === 1 && $fW['ledger_sum'] === 112000
    && $fW['masa'] === 35,
    json_encode($rel) . ' fin=' . json_encode($fW));
$rel = cli('paylist', relArgs($logLW, $pidLW, $pelLW, 'A91-BUKTI-D2-9121', '', 'gopay'));
ck('direct wg retry idempoten tepat sekali', finWg($pelLW, $pidLW) === $fW, json_encode($rel));

// ---- direct v2 eksplisit destination ----
[$pelE, $pidE, $amtE] = fixtureV2(113000, 913);
$logE = insertLog('v2new', 'A91-DIRECT-EXP', $amtE, $pelE, $pidE);
$rel = cli('bayarQR', relArgs($logE, $pidE, $pelE, 'A91-BUKTI-D3-9131', '--destination-billing=v2new'));
ck('direct v2 eksplisit --destination-billing=v2new operator applied',
    !empty($rel['applied']) && finV2($pelE, $pidE)['pemasukan'] === 1, json_encode($rel));

// ---- dialect mismatch kedua arah, journal diam ----
[$pelM, $pidM, $amtM] = fixtureWg(114000, 914);
$logM = insertLog('warganet', 'A91-MISMATCH-WG', $amtM, $pelM, $pidM);
$seq0 = journalSeq();
$rel = cli('bayarQR', relArgs($logM, $pidM, $pelM, 'A91-BUKTI-M1-9141', '--destination-billing=warganet', 'gopay'));
ck('dialect mismatch bayarQR->warganet BLOCK_DIALECT_MISMATCH nol kredit journal diam',
    empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DIALECT_MISMATCH'
    && finWg($pelM, $pidM)['pemasukan'] === 0 && journalSeq() === $seq0,
    json_encode($rel));
[$pelM2, $pidM2, $amtM2] = fixtureV2(115000, 915);
$logM2 = insertLog('v2new', 'A91-MISMATCH-V2', $amtM2, $pelM2, $pidM2);
$rel = cli('paylist', relArgs($logM2, $pidM2, $pelM2, 'A91-BUKTI-M2-9151', '--destination-billing=v2new'));
ck('dialect mismatch paylist->v2new BLOCK_DIALECT_MISMATCH nol kredit journal diam',
    empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DIALECT_MISMATCH'
    && finV2($pelM2, $pidM2)['pemasukan'] === 0 && journalSeq() === $seq0,
    json_encode($rel));
// fixture mismatch tetap bisa dilepas tree yang benar
$rel = cli('paylist', relArgs($logM, $pidM, $pelM, 'A91-BUKTI-M1-9141', '', 'gopay'));
ck('sesudah mismatch wg dilepas tree paylist applied (tanpa reservasi yatim)',
    !empty($rel['applied']) && finWg($pelM, $pidM)['pemasukan'] === 1, json_encode($rel));

// ---- probe entry non-eksekutor lama tetap BLOCK ----
[$pelP, $pidP, $amtP] = fixtureV2(116000, 916);
$logP = insertLog('v2new', 'A91-PROBE-V2', $amtP, $pelP, $pidP);
[, $probeOut] = sh('setpriv --reuid=1000 --regid=1005 --clear-groups php /srv/a91/harness/audit91-probe-nonexecutor.php '
    . $logP . ' ' . $pidP . ' ' . $pelP . ' A91-BUKTI-P1-9161 ' . escapeshellarg($paidAt));
$probe = json_decode(trim($probeOut), true);
ck('probe entry writer v2new lama BLOCK_NON_EXECUTOR nol kredit (pin tidak dilemahkan)',
    is_array($probe) && empty($probe['applied'])
    && ($probe['authority_decision'] ?? '') === 'BLOCK_NON_EXECUTOR'
    && finV2($pelP, $pidP)['pemasukan'] === 0, $probeOut);
$rel = cli('bayarQR', relArgs($logP, $pidP, $pelP, 'A91-BUKTI-P1-9161'));
ck('sesudah probe plain bayarQR entry eksekutor applied tepat sekali',
    !empty($rel['applied']) && finV2($pelP, $pidP)['pemasukan'] === 1, json_encode($rel));

// ---- wrong UID / web / peran non-aktif ----
[$pelU, $pidU, $amtU] = fixtureV2(117000, 917);
$logU = insertLog('v2new', 'A91-WRONGUID', $amtU, $pelU, $pidU);
$rel = cli('bayarQR', relArgs($logU, $pidU, $pelU, 'A91-BUKTI-U1-9171'), '', 1003);
ck('wrong UID1003 actor operator BLOCK_ACTOR nol kredit',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && finV2($pelU, $pidU)['pemasukan'] === 0, json_encode($rel));
$rel = cli('bayarQR', relArgs($logU, $pidU, $pelU, 'A91-BUKTI-U1-9171'), '', 1002, 1006);
ck('web UID1002 direct CLI BLOCK nol kredit',
    empty($rel['applied'])
    && strpos((string)($rel['authority_decision'] ?? ''), 'BLOCK') === 0
    && finV2($pelU, $pidU)['pemasukan'] === 0, json_encode($rel));
$rel = cli('bayarQR', relArgs($logU, $pidU, $pelU, 'A91-BUKTI-U1-9171', '', 'shopeepay', 'Ridwan'), '', 1001);
ck('backup Ridwan uid benar saat active_role=operator BLOCK_ACTOR (peran non-aktif)',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && finV2($pelU, $pidU)['pemasukan'] === 0, json_encode($rel));

// ---- pin host eksekutor salah + destination disabled ----
$cfgRaw = (string)file_get_contents($CFG_PATH);
$cfg = cfgRead(); $cfg['billings']['warganet']['hostname'] = 'a91-db-v2'; cfgWrite($cfg);
$rel = cli('bayarQR', relArgs($logU, $pidU, $pelU, 'A91-BUKTI-U1-9171'));
ck('pin hostname eksekutor salah BLOCK_PIN_MISMATCH nol kredit',
    empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_PIN_MISMATCH'
    && finV2($pelU, $pidU)['pemasukan'] === 0, json_encode($rel));
file_put_contents($CFG_PATH, $cfgRaw);
chown($CFG_PATH, 1000); chgrp($CFG_PATH, 1005); chmod($CFG_PATH, 0640);
$cfg = cfgRead(); $cfg['destination_release_enabled']['v2new'] = false; cfgWrite($cfg);
$rel = cli('bayarQR', relArgs($logU, $pidU, $pelU, 'A91-BUKTI-U1-9171'));
ck('destination v2 disabled BLOCK_DESTINATION_DISABLED nol kredit',
    empty($rel['applied'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_DESTINATION_DISABLED'
    && finV2($pelU, $pidU)['pemasukan'] === 0, json_encode($rel));
$cfg = cfgRead(); $cfg['destination_release_enabled']['v2new'] = true; cfgWrite($cfg);
$rel = cli('bayarQR', relArgs($logU, $pidU, $pelU, 'A91-BUKTI-U1-9171'));
ck('pin+destination pulih plain bayarQR applied tepat sekali',
    !empty($rel['applied']) && finV2($pelU, $pidU)['pemasukan'] === 1, json_encode($rel));

// ---- backup takeover UNKNOWN direct v2 plain ----
[$pelT, $pidT, $amtT] = fixtureV2(118000, 918);
$logT = insertLog('v2new', 'A91-TAKEOVER', $amtT, $pelT, $pidT);
$cfg = cfgRead(); $cfg['allow_fault_injection'] = true; $cfg['active_role'] = 'operator'; cfgWrite($cfg);
$rel = cli('bayarQR', relArgs($logT, $pidT, $pelT, 'A91-BUKTI-T1-9181'),
    'PAYLIST_AUDIT87_INJECT=ack_lost:1 PAYLIST_AUDIT87_RECONCILE_FAIL=1 ');
$fT = finV2($pelT, $pidT);
ck('operator UNKNOWN plain bayarQR applied=null ekonomi nol',
    array_key_exists('applied', $rel) && $rel['applied'] === null
    && ($rel['commit_status'] ?? '') === 'UNKNOWN'
    && $fT['status'] === 'UNPAID' && $fT['pemasukan'] === 0,
    json_encode($rel) . ' fin=' . json_encode($fT));
$cfg = cfgRead(); $cfg['allow_fault_injection'] = false; $cfg['active_role'] = 'backup'; cfgWrite($cfg);
$rel = cli('bayarQR', relArgs($logT, $pidT, $pelT, 'A91-BUKTI-T1-9181', '', 'shopeepay', 'Ridwan'), '', 1000);
ck('backup Ridwan uid operator BLOCK_ACTOR nol efek',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && finV2($pelT, $pidT) === $fT, json_encode($rel));
$rel = cli('bayarQR', relArgs($logT, $pidT, $pelT, 'A91-BUKTI-T1-9181'), '', 1000);
ck('operator Izzudin saat active_role=backup BLOCK_ACTOR (peran non-aktif)',
    empty($rel['applied']) && ($rel['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && finV2($pelT, $pidT) === $fT, json_encode($rel));
$rel = cli('bayarQR', relArgs($logT, $pidT, $pelT, 'A91-BUKTI-T1-9181', '', 'shopeepay', 'Ridwan'), '', 1001);
$fT2 = finV2($pelT, $pidT);
$opT = q1($v2, "SELECT actor,state,amount FROM qris_release_operations WHERE payment_id=$pidT");
ck('backup takeover plain bayarQR applied tepat sekali aktor asli Izzudin',
    !empty($rel['ok']) && !empty($rel['takeover'])
    && ($rel['original_actor'] ?? '') === 'Izzudin'
    && ($rel['acting_actor'] ?? '') === 'Ridwan'
    && ($rel['destination_billing'] ?? '') === 'v2new'
    && $fT2['status'] === 'PAID' && $fT2['pemasukan'] === 1 && $fT2['ledger_sum'] === 118000
    && ($opT['actor'] ?? '') === 'Izzudin' && ($opT['state'] ?? '') === 'settled',
    json_encode($rel) . ' fin=' . json_encode($fT2) . ' op=' . json_encode($opT));
$rel = cli('bayarQR', relArgs($logT, $pidT, $pelT, 'A91-BUKTI-T1-9181', '', 'shopeepay', 'Ridwan'), '', 1001);
ck('backup retry takeover idempoten tepat sekali', finV2($pelT, $pidT) === $fT2, json_encode($rel));
$cfg = cfgRead(); $cfg['active_role'] = 'operator'; cfgWrite($cfg);

// ---- handoff wg -> v2 (bayarQR default destination) + closure takeover ----
[$pelH1, $pidH1, $amtH1] = fixtureV2(119000, 919);
$holdH1 = insertLog('warganet', 'A91-HOLD-WG', $amtH1, null, null, true);
$handoff1 = '--handoff-hold-dedupe=A91-HOLD-WG --origin-billing=warganet'
    . ' --payment=' . $pidH1 . ' --actor=Izzudin --evidence=A91-BUKTI-H1-9191'
    . ' --paid-at=' . escapeshellarg($paidAt) . ' --target=' . $pelH1 . ' --provider=gopay';
$rel = cli('bayarQR', $handoff1);
$fH1 = finV2($pelH1, $pidH1);
ck('handoff wg->v2 bayarQR default destination=v2new applied tepat sekali',
    !empty($rel['applied']) && ($rel['destination_billing'] ?? '') === 'v2new'
    && ($rel['authority_billing'] ?? '') === 'warganet'
    && $fH1['status'] === 'PAID' && $fH1['pemasukan'] === 1 && $fH1['ledger_sum'] === 119000
    && strpos((string)logRow('warganet', 'A91-HOLD-WG')['apply_note'], 'audit87 origin-pending:') === 0,
    json_encode($rel) . ' fin=' . json_encode($fH1));
$rel = cli('bayarQR', $handoff1);
ck('handoff wg->v2 retry idempoten tepat sekali', finV2($pelH1, $pidH1) === $fH1, json_encode($rel));
$cfg = cfgRead(); $cfg['active_role'] = 'backup'; cfgWrite($cfg);
// closure tree = dialek tujuan (validator tuple v2 di bayarQR);
// origin wg = eksekutor default otoritas.
$close1 = '--close-hold --log=' . $holdH1
    . ' --actor=Ridwan --evidence=A91-BUKTI-H1-9191'
    . ' --paid-at=' . escapeshellarg($paidAt) . ' --provider=gopay';
$rel = cli('bayarQR', $close1, '', 1001);
ck('closure takeover backup origin wg via bayarQR (dialek tujuan v2, origin eksekutor default) ok aktor asli Izzudin nol kredit origin',
    !empty($rel['ok']) && empty($rel['applied']) && !empty($rel['takeover'])
    && ($rel['original_actor'] ?? '') === 'Izzudin'
    && strpos((string)logRow('warganet', 'A91-HOLD-WG')['apply_note'], 'audit87 handoff-closed:') === 0
    && finV2($pelH1, $pidH1) === $fH1, json_encode($rel));
$rel = cli('bayarQR', $close1, '', 1001);
ck('closure wg retry backup idempoten', !empty($rel['ok']) && !empty($rel['idempotent'])
    && finV2($pelH1, $pidH1) === $fH1, json_encode($rel));
$cfg = cfgRead(); $cfg['active_role'] = 'operator'; cfgWrite($cfg);

// ---- handoff v2 -> wg (paylist default destination) + closure bayarQR default origin ----
[$pelH2, $pidH2, $amtH2] = fixtureWg(120000, 920);
$holdH2 = insertLog('v2new', 'A91-HOLD-V2', $amtH2, null, null, true);
$handoff2 = '--handoff-hold-dedupe=A91-HOLD-V2 --origin-billing=v2new'
    . ' --payment=' . $pidH2 . ' --actor=Izzudin --evidence=A91-BUKTI-H2-9201'
    . ' --paid-at=' . escapeshellarg($paidAt) . ' --target=' . $pelH2 . ' --provider=shopeepay';
$rel = cli('paylist', $handoff2);
$fH2 = finWg($pelH2, $pidH2);
ck('handoff v2->wg paylist default destination=warganet applied tepat sekali',
    !empty($rel['applied']) && ($rel['destination_billing'] ?? '') === 'warganet'
    && $fH2['status'] === 'PAID' && $fH2['pemasukan'] === 1 && $fH2['ledger_sum'] === 120000
    && strpos((string)logRow('v2new', 'A91-HOLD-V2')['apply_note'], 'audit87 origin-pending:') === 0,
    json_encode($rel) . ' fin=' . json_encode($fH2));
$rel = cli('paylist', $handoff2);
ck('handoff v2->wg retry idempoten tepat sekali', finWg($pelH2, $pidH2) === $fH2, json_encode($rel));
// closure tree = dialek tujuan wg (paylist), origin v2 eksplisit.
$close2 = '--close-hold --origin-billing=v2new --log=' . $holdH2
    . ' --actor=Izzudin --evidence=A91-BUKTI-H2-9201'
    . ' --paid-at=' . escapeshellarg($paidAt) . ' --provider=shopeepay';
$rel = cli('paylist', $close2);
ck('closure origin v2 paylist origin eksplisit entry eksekutor ok',
    !empty($rel['ok']) && empty($rel['applied'])
    && strpos((string)logRow('v2new', 'A91-HOLD-V2')['apply_note'], 'audit87 handoff-closed:') === 0
    && finWg($pelH2, $pidH2) === $fH2, json_encode($rel));
$rel = cli('paylist', $close2);
ck('closure v2 retry idempoten', !empty($rel['ok']) && !empty($rel['idempotent'])
    && finWg($pelH2, $pidH2) === $fH2, json_encode($rel));
$closeBad = '--close-hold --origin-billing=v2new --log=' . $holdH2
    . ' --actor=Izzudin --evidence=A91-BUKTI-BEDA-9202'
    . ' --paid-at=' . escapeshellarg($paidAt) . ' --provider=shopeepay';
$rel = cli('paylist', $closeBad);
ck('closure evidence berbeda BLOCK nol kredit kedua',
    empty($rel['ok']) && strpos((string)($rel['authority_decision'] ?? ''), 'BLOCK') === 0
    && finWg($pelH2, $pidH2) === $fH2, json_encode($rel));

// ---- final ----
$ob = q1($v2, "SELECT COUNT(*) n, COALESCE(SUM(attempts),0) a FROM qris_effect_outbox WHERE log_id=$logL2");
ck('outbox direct v2 pending attempts0 nol dispatch live',
    (int)$ob['n'] > 0 && (int)$ob['a'] === 0, json_encode($ob));
$rec = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('journal-reconcile operator final ok', !empty($rec['ok']), json_encode($rec));
$ident = cli('paylist', '--journal-identity');
ck('journal-identity final seq>0 executor warganet anchor=head',
    !empty($ident['ok']) && (int)($ident['seq'] ?? 0) > 0
    && ($ident['executor_billing'] ?? '') === 'warganet'
    && (int)($ident['anchor_seq'] ?? -1) === (int)$ident['seq'],
    json_encode($ident));
$cfgF = cfgRead();
ck('keadaan final config enabled dest kedua true active operator fault off',
    ($cfgF['release_enabled'] ?? null) === true
    && ($cfgF['destination_release_enabled']['warganet'] ?? null) === true
    && ($cfgF['destination_release_enabled']['v2new'] ?? null) === true
    && ($cfgF['active_role'] ?? '') === 'operator'
    && empty($cfgF['allow_fault_injection']));
ck('invarian 918/919/920 lestari kedua DB iso',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3);
echo "AUDIT91 CLI harness PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
