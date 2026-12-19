<?php
// Audit93 ingress hold — staging iso laptopgrt2 saja.
// Durable pause (LEGACY_PAUSE in-tree + PAYLIST_INGRESS_HOLD
// luar webroot) kedua billing kandidat audit89 final,
// rollback notify legacy audit80 + hold eksternal stub 503,
// resume tanpa auto-apply, route custody rantai antrean
// (semantik Sender.kt: 5xx park rute sama, ambiguous
// terminal pemilik, logged saja yang maju).
// Produksi/device tidak disentuh; fixture sintetis iso saja;
// antrean device nyata tidak di-replay/dibersihkan.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$secret = (string)(getenv('A93_NOTIFY_SECRET') ?: '');
$adminPw = (string)(getenv('A93_ADMIN_PASS') ?: '');
if ($secret === '' || $adminPw === '') { echo "ABORT env\n"; exit(2); }
echo "AUDIT93 INGRESS mulai waktu=" . date('c') . "\n";
$pass = 0; $fail = 0;
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$dbHost = (string)(getenv('A93_DB_HOST') ?: '172.29.0.98');
$wg = new mysqli($dbHost, 'a93_admin', $adminPw, 'a93_wg_iso', 3306);
$v2 = new mysqli($dbHost, 'a93_admin', $adminPw, 'a93_v2_iso', 3306);
$WG_TREE = '/srv/a93/wg/html'; $V2_TREE = '/srv/a93/v2/html';
$WG_PORT = 18601; $V2_PORT = 18602; $STUB_PORT = 18603;

function httpRaw($port, $path, $body) {
    global $secret;
    $req = "POST $path HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        . "Content-Type: application/json\r\nX-QRIS-Secret: $secret\r\n"
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    $s = @fsockopen('127.0.0.1', $port, $e, $es, 5);
    if (!$s) return [0, null, 'conn_fail'];
    fwrite($s, $req); stream_set_timeout($s, 25);
    $raw = '';
    while (!feof($s)) { $c = fread($s, 8192); if ($c === false || $c === '') break; $raw .= $c; }
    fclose($s);
    $code = 0; if (preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m)) $code = (int)$m[1];
    $pos = strpos($raw, "\r\n\r\n");
    $out = $pos === false ? '' : substr($raw, $pos + 4);
    if (preg_match('/^[0-9a-fA-F]+\r\n/', $out)) {
        $dec = ''; $rest = $out;
        while (preg_match('/^([0-9a-fA-F]+)\r\n/', $rest, $m)) {
            $len = hexdec($m[1]); if ($len === 0) break;
            $dec .= substr($rest, strlen($m[0]), $len);
            $rest = substr($rest, strlen($m[0]) + $len + 2);
        }
        if ($dec !== '') $out = $dec;
    }
    return [$code, json_decode($out, true), substr($out, 0, 800)];
}
function payload($dedupe, $amount, $title, $text, $type = 'payment', $pkg = 'com.gojek.gopaymerchant') {
    return json_encode(['type' => $type, 'device' => 'A93-ISO', 'pkg' => $pkg,
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
        'amount' => $amount, 'notif_time' => '2026-12-18 21:00:00']);
}
function postWg($d, $a, $t, $x, $type = 'payment') {
    global $WG_PORT; return httpRaw($WG_PORT, '/paylist/notify.php', payload($d, $a, $t, $x, $type));
}
function postV2($d, $a, $t, $x, $type = 'payment') {
    global $V2_PORT;
    return httpRaw($V2_PORT, '/bayarQR/notify.php',
        payload($d, $a, $t, $x, $type, 'id.co.shopee.pay'));
}
$pelSeq = 999993800;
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
    insertGeneric($wg, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A93 Test',
        'layanan' => 'A93-Profile', 'email' => "a93-$pel@example.invalid",
        'no_hp' => '6280000000093', 'username' => "a93-$pel", 'tagihan' => $base,
        'password' => 'A93-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A93-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($wg, 'payment', ['idtrx' => "A93-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A93 Test',
        'layanan' => 'A93-Profile', 'tagihan' => $base, 'status' => 'UNPAID',
        'kode_unik' => $kode, 'waktu' => '2026-11-01 00:00:00']);
    try { $wg->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fixtureV2($base, $kode) {
    global $pelSeq, $v2; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    insertGeneric($v2, 'pelanggan', ['id_pelanggan' => $pel, 'nama_pelanggan' => 'A93 Test',
        'layanan' => 'A93-Profile', 'email' => "a93-$pel@example.invalid",
        'no_hp' => '6280000000093', 'username' => "a93-$pel", 'tagihan' => $base,
        'password' => 'A93-fixture', 'status_pembayaran' => 'UNPAID',
        'poin' => 7, 'router' => 'A93-FAKE', 'masa_aktif' => 5]);
    $pid = insertGeneric($v2, 'proforma', ['idtrx' => "PRO-A93-$pel",
        'id_pelanggan' => $pel, 'nama_pelanggan' => 'A93 Test',
        'layanan' => 'A93-Profile', 'tagihan' => $base, 'total_tagihan' => $base,
        'status' => 'UNPAID', 'kode_unik' => $kode,
        'tanggal_terbit' => '2026-11-01 00:00:00']);
    try { $v2->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function finWg($pel, $pid) { global $wg;
    $p = q1($wg, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($wg, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?',
        'pemasukan' => qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function finV2($pel, $pid) { global $v2;
    $p = q1($v2, "SELECT status FROM proforma WHERE id=$pid");
    $c = q1($v2, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    return ['status' => $p['status'] ?? '?',
        'pemasukan' => qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function zeroFin($f) { return $f['status'] === 'UNPAID' && $f['pemasukan'] === 0
    && $f['poin'] === 7 && $f['masa'] === 5; }
function logWg($d) { global $wg;
    $st = $wg->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_payment,applied_at,apply_note FROM paylist_log WHERE dedupe_key=?");
    $st->bind_param('s', $d); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function logV2($d) { global $v2;
    $st = $v2->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_proforma,applied_at,apply_note FROM qris_notif_log WHERE dedupe_key=?");
    $st->bind_param('s', $d); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
$T_WG = 'GoPay Merchant'; $X_WG = 'Rp%s di Intermedia Network Solution.';
$T_V2 = 'ShopeePay Merchant'; $X_V2 = 'Rp%s diterima di Netter.';

// ---------- seed ----------
$v2->query("CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64), role VARCHAR(64))");
$v2->query("CREATE TABLE IF NOT EXISTS paylist_config (id INT AUTO_INCREMENT PRIMARY KEY, secret_hash VARCHAR(64))");
$v2->query("CREATE TABLE IF NOT EXISTS router (id INT AUTO_INCREMENT PRIMARY KEY, router VARCHAR(64), host VARCHAR(64), user VARCHAR(64), password VARCHAR(64))");
$v2->query("CREATE TABLE IF NOT EXISTS pemasukan_hotspot (id INT AUTO_INCREMENT PRIMARY KEY, idtrx VARCHAR(64), id_pelanggan INT, tagihan BIGINT)");
$v2->query("CREATE TABLE IF NOT EXISTS report (id INT AUTO_INCREMENT PRIMARY KEY, keterangan TEXT)");
foreach ([$wg, $v2] as $db) {
    try { $db->query("DELETE FROM paylist_config"); } catch (Throwable $e) {}
    $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('" . hash('sha256', $secret) . "')");
}
foreach ([918, 919, 920] as $id) {
    $wg->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A93','synthetic',NULL,'','',NULL,'A93-SEED-$id','logged','{}')");
    $v2->query("INSERT INTO qris_notif_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'A93','synthetic',NULL,'','','','A93-SEED-$id','logged','{}')");
}
ck('0 seed 918/919/920 kedua DB iso + marker awal ABSENT',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920)") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920)") === 3
    && !file_exists("$WG_TREE/paylist/LEGACY_PAUSE")
    && !file_exists('/srv/a93/wg/PAYLIST_INGRESS_HOLD')
    && !file_exists("$V2_TREE/bayarQR/LEGACY_PAUSE")
    && !file_exists('/srv/a93/v2/PAYLIST_INGRESS_HOLD'));

// ---------- 1 pause WG in-tree LEGACY_PAUSE ----------
file_put_contents("$WG_TREE/paylist/LEGACY_PAUSE", "audit93 iso\n");
[$pel1, $pid1, $amt1] = fixtureWg(131000, 931);
$r = postWg('A93-PAUSE-WG', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
$row1 = logWg('A93-PAUSE-WG');
ck('1a pause WG LEGACY_PAUSE: ambiguous durabel tak terikat nol kredit (kandidat persis tidak di-bind)',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['legacy_pause'])
    && ($row1['match_status'] ?? '') === 'ambiguous'
    && ($row1['matched_id_payment'] ?? null) === null
    && empty($row1['applied_at'])
    && strpos((string)($row1['apply_note'] ?? ''), 'jeda legacy') !== false
    && zeroFin(finWg($pel1, $pid1)),
    'resp=' . json_encode($r[1]) . ' row=' . json_encode($row1));
$r = postWg('A93-PAUSE-WG', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('1b duplikat persis selama pause: ack ambiguous tepat 1 baris nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-PAUSE-WG'") === 1
    && zeroFin(finWg($pel1, $pid1)), json_encode($r[1]));
$r = postWg('A93-PAUSE-WG', $amt1 + 1, $T_WG, sprintf($X_WG, $fmt($amt1 + 1)));
ck('1c duplikat payload beda selama pause: HTTP 500 park rute sama, baris utuh',
    $r[0] === 500
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-PAUSE-WG'") === 1
    && (int)(logWg('A93-PAUSE-WG')['amount'] ?? 0) === $amt1
    && zeroFin(finWg($pel1, $pid1)), 'http=' . $r[0] . ' ' . $r[2]);
$r = postWg('hb-a93-wg-1', null, '', '', 'heartbeat');
ck('1d heartbeat selama pause tetap logged (liveness)',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged', json_encode($r[1]));
$r = postWg('A93-PAUSE-DISB', $amt1, 'GoPay Merchant',
    'Pencairan dana Rp' . $fmt($amt1) . ' berhasil');
$rowD = logWg('A93-PAUSE-DISB');
ck('1e pencairan selama pause: ack ambiguous, logged non-pembayaran, nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($rowD['match_status'] ?? '') === 'logged'
    && empty($rowD['applied_at']) && zeroFin(finWg($pel1, $pid1)),
    'resp=' . json_encode($r[1]) . ' row=' . json_encode($rowD));

// ---------- 2 pause v2New marker eksternal luar webroot ----------
file_put_contents('/srv/a93/v2/PAYLIST_INGRESS_HOLD', "audit93 iso\n");
[$pel2, $pid2, $amt2] = fixtureV2(132000, 932);
$r = postV2('A93-PAUSE-V2', $amt2, $T_V2, sprintf($X_V2, $fmt($amt2)));
$row2 = logV2('A93-PAUSE-V2');
ck('2a pause v2 PAYLIST_INGRESS_HOLD luar webroot: ambiguous durabel tak terikat nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['legacy_pause'])
    && ($row2['match_status'] ?? '') === 'ambiguous'
    && ($row2['matched_id_proforma'] ?? null) === null
    && empty($row2['applied_at'])
    && strpos((string)($row2['apply_note'] ?? ''), 'jeda legacy') !== false
    && zeroFin(finV2($pel2, $pid2)),
    'resp=' . json_encode($r[1]) . ' row=' . json_encode($row2));
$r = postV2('A93-PAUSE-V2', $amt2, $T_V2, sprintf($X_V2, $fmt($amt2)));
ck('2b duplikat persis pause v2: ack ambiguous 1 baris',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A93-PAUSE-V2'") === 1
    && zeroFin(finV2($pel2, $pid2)), json_encode($r[1]));
$r = postV2('hb-a93-v2-1', null, '', '', 'heartbeat');
ck('2c heartbeat v2 selama pause tetap logged',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged', json_encode($r[1]));

// route_inventory selama pause (CLI read-only)
foreach ([['wg', $WG_TREE, 'paylist'], ['v2', $V2_TREE, 'bayarQR']] as [$nm, $tree, $dir]) {
    $out = shell_exec('cd ' . escapeshellarg($tree) . ' && php ' . $dir
        . '/route_inventory.php --label=a93-' . $nm . ' 2>&1');
    $inv = json_decode(trim((string)$out), true);
    $markers = is_array($inv) ? ($inv['markers'] ?? []) : [];
    $present = in_array('PRESENT', array_values($markers), true);
    ck("2d route_inventory $nm: marker pause PRESENT terbaca, actual_route_proven=false",
        is_array($inv) && $present && empty($inv['actual_route_proven']),
        'markers=' . json_encode($markers));
}

// ---------- 3 route custody: rantai berhenti di billing pause ----------
ck('3a custody: event pause WG tidak ada di v2, event pause v2 tidak ada di WG (nol forward)',
    qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A93-PAUSE-WG'") === 0
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-PAUSE-V2'") === 0);

// ---------- 4 resume: cabut marker, nol auto-apply ----------
unlink("$WG_TREE/paylist/LEGACY_PAUSE");
unlink('/srv/a93/v2/PAYLIST_INGRESS_HOLD');
$r = postWg('A93-PAUSE-WG', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
$row1b = logWg('A93-PAUSE-WG');
ck('4a resume WG duplikat persis: dinilai ulang karantina (terikat kandidat) tetap ambiguous nol auto-apply',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($row1b['match_status'] ?? '') === 'ambiguous'
    && empty($row1b['applied_at']) && zeroFin(finWg($pel1, $pid1))
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-PAUSE-WG'") === 1,
    'resp=' . json_encode($r[1]) . ' row=' . json_encode($row1b));
$r = postV2('A93-PAUSE-V2', $amt2, $T_V2, sprintf($X_V2, $fmt($amt2)));
$row2b = logV2('A93-PAUSE-V2');
ck('4b resume v2 duplikat persis: tetap ambiguous durabel nol auto-apply 1 baris',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($row2b['match_status'] ?? '') === 'ambiguous'
    && empty($row2b['applied_at']) && zeroFin(finV2($pel2, $pid2))
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A93-PAUSE-V2'") === 1,
    'resp=' . json_encode($r[1]) . ' row=' . json_encode($row2b));
[$pel3, $pid3, $amt3] = fixtureWg(133000, 933);
$r = postWg('A93-RESUME-NEW-WG', $amt3, $T_WG, sprintf($X_WG, $fmt($amt3)));
$row3 = logWg('A93-RESUME-NEW-WG');
ck('4c event baru sesudah resume WG: first-delivery karantina terikat nol auto-apply',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($row3['matched_id_payment'] ?? 0) === $pid3
    && empty($row3['applied_at']) && zeroFin(finWg($pel3, $pid3)),
    'resp=' . json_encode($r[1]) . ' row=' . json_encode($row3));
$r = postWg('A93-ZERO-WG', 987654, $T_WG, sprintf($X_WG, $fmt(987654)));
$rowZ = logWg('A93-ZERO-WG');
ck('4d 0 kandidat WG tanpa pause: route-hold ambiguous tak terikat, rantai berhenti (v2 nol baris)',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($rowZ['match_status'] ?? '') === 'ambiguous'
    && ($rowZ['matched_id_payment'] ?? null) === null
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A93-ZERO-WG'") === 0,
    'resp=' . json_encode($r[1]) . ' row=' . json_encode($rowZ));

// ---------- 5 antrean klien durabel + hold eksternal stub 503 ----------
// Simulator semantik Sender.kt (bukan device nyata): item
// chain tersimpan berkas fsync; 503 = park rute sama
// attempts naik, next utuh, tidak maju, tidak dihapus;
// restart = baca ulang berkas; resume rute sama ke endpoint
// kandidat = ambiguous terminal, antrean terkuras, catatan
// terminal durabel, billing berikut nol baris.
$queueFile = '/srv/a93/queue-a93.json';
$termFile = '/srv/a93/terminal-a93.json';
[$pel4, $pid4, $amt4] = fixtureWg(134000, 934);
$item = ['dedupe_key' => 'A93-QUEUE-1', 'amount' => $amt4, 'next' => 0,
    'attempts' => 0, 'routes' => ['wg', 'v2']];
function queueSave($f, $item) {
    $fh = fopen($f, 'c+'); flock($fh, LOCK_EX); ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($item)); fflush($fh); fsync($fh); flock($fh, LOCK_UN); fclose($fh);
}
function queueLoad($f) { return json_decode((string)file_get_contents($f), true); }
queueSave($queueFile, $item);
$bodyQ = payload('A93-QUEUE-1', $amt4, $T_WG, sprintf($X_WG, $fmt($amt4)));
for ($try = 1; $try <= 2; $try++) {
    $it = queueLoad($queueFile); // restart simulasi: baca disk
    $r = httpRaw($STUB_PORT, '/paylist/notify.php', $bodyQ);
    if ($r[0] >= 500 || $r[0] === 0) { $it['attempts']++; queueSave($queueFile, $it); }
}
$it = queueLoad($queueFile);
ck('5a hold eksternal stub 503 x2: antrean lestari di disk attempts=2 next=0, nol baris WG/v2, nol kredit',
    ($it['attempts'] ?? -1) === 2 && ($it['next'] ?? -1) === 0
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-QUEUE-1'") === 0
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A93-QUEUE-1'") === 0
    && zeroFin(finWg($pel4, $pid4)), 'queue=' . json_encode($it));
// resume: rute sama kini endpoint kandidat WG (pause aktif lagi)
file_put_contents('/srv/a93/wg/PAYLIST_INGRESS_HOLD', "audit93 iso\n");
$r = httpRaw($WG_PORT, '/paylist/notify.php', $bodyQ);
$rowQ = logWg('A93-QUEUE-1');
$terminal = null;
if ($r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous') {
    $terminal = ['dedupe_key' => 'A93-QUEUE-1', 'outcome' => 'ambiguous', 'route' => 'wg'];
    file_put_contents($termFile, json_encode($terminal));
    unlink($queueFile); // terkuras hanya sesudah terminal durabel
}
ck('5b resume rute sama ke kandidat berjeda: ambiguous terminal, antrean terkuras, 1 baris hold WG, v2 nol, nol kredit',
    $terminal !== null && !file_exists($queueFile) && file_exists($termFile)
    && ($rowQ['match_status'] ?? '') === 'ambiguous'
    && ($rowQ['matched_id_payment'] ?? null) === null
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-QUEUE-1'") === 1
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key='A93-QUEUE-1'") === 0
    && zeroFin(finWg($pel4, $pid4)),
    'resp=' . json_encode($r[1]) . ' row=' . json_encode($rowQ));
unlink('/srv/a93/wg/PAYLIST_INGRESS_HOLD');

// ---------- 6 rollback notify legacy audit80 ----------
// 6a statis: legacy tidak mengenal marker.
$legacyWg = (string)file_get_contents('/srv/a93/legacy-wg-notify.php');
$legacyV2 = (string)file_get_contents('/srv/a93/legacy-v2-notify.php');
ck('6a notify legacy audit80 persis hash tidak memuat LEGACY_PAUSE/PAYLIST_INGRESS_HOLD',
    hash('sha256', $legacyWg) === '6e4682a853098f232309e1759f2be409fbf2dd77e763d79bf9476fdfe2eacebf'
    && hash('sha256', $legacyV2) === '7569ac53d0f440e20f6711cf1dd5a2a7c07ae3c556ddda762d5873ae23b0813f'
    && strpos($legacyWg, 'LEGACY_PAUSE') === false
    && strpos($legacyWg, 'PAYLIST_INGRESS_HOLD') === false
    && strpos($legacyV2, 'LEGACY_PAUSE') === false
    && strpos($legacyV2, 'PAYLIST_INGRESS_HOLD') === false);
// 6b rollback selagi hold eksternal stub: event tidak sampai legacy.
[$pel5, $pid5, $amt5] = fixtureWg(135000, 935);
copy('/srv/a93/legacy-wg-notify.php', "$WG_TREE/paylist/notify.php");
file_put_contents("$WG_TREE/paylist/LEGACY_PAUSE", "audit93 iso\n");
file_put_contents('/srv/a93/wg/PAYLIST_INGRESS_HOLD', "audit93 iso\n");
$bodyR = payload('A93-ROLLBACK-1', $amt5, $T_WG, sprintf($X_WG, $fmt($amt5)));
$r = httpRaw($STUB_PORT, '/paylist/notify.php', $bodyR);
ck('6b rollback + hold eksternal 503: event ditolak, nol baris, nol kredit, antrean klien utuh (simulasi 5a)',
    $r[0] === 503
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-ROLLBACK-1'") === 0
    && zeroFin(finWg($pel5, $pid5)), 'http=' . $r[0]);
// 6c marker saja TANPA hold eksternal ke notify legacy:
// FAIL yang diharapkan terbukti: tidak ada hold jeda durabel.
$r = httpRaw($WG_PORT, '/paylist/notify.php', $bodyR);
$rowR = logWg('A93-ROLLBACK-1');
$heldByMarker = ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['legacy_pause'])
    && ($rowR['matched_id_payment'] ?? null) === null
    && strpos((string)($rowR['apply_note'] ?? ''), 'jeda legacy') !== false;
ck('6c FAIL-terbukti marker-saja rollback: notify legacy MENGABAIKAN marker (bukan hold jeda tak terikat)',
    !$heldByMarker,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' row=' . json_encode($rowR)
    . ' fin=' . json_encode(finWg($pel5, $pid5)));
// pulihkan kandidat + cabut marker; baris rollback lestari apa adanya
copy('/srv/a93/candidate-wg-notify.php', "$WG_TREE/paylist/notify.php");
unlink("$WG_TREE/paylist/LEGACY_PAUSE");
unlink('/srv/a93/wg/PAYLIST_INGRESS_HOLD');
ck('6d kandidat notify dipulihkan hash persis, marker dicabut, baris rollback tidak dihapus/di-replay',
    hash_file('sha256', "$WG_TREE/paylist/notify.php")
        === 'bf686ae9f7e848c8960da95fa2bd7fe34d9791b237efc3f46fe5282af62504e1'
    && !file_exists("$WG_TREE/paylist/LEGACY_PAUSE")
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A93-ROLLBACK-1'") === 1);

// ---------- 7 invarian akhir ----------
ck('7a 918/919/920 lestari logged amount/applied NULL kedua DB',
    qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3
    && qn($v2, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);
ck('7b nol pemasukan fixture audit93 kedua DB (kecuali kemungkinan apply legacy 6c dicatat terpisah)',
    qn($wg, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan IN ($pel1,$pel3,$pel4)") === 0
    && qn($v2, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel2") === 0,
    'finRollback=' . json_encode(finWg($pel5, $pid5)));
echo "AUDIT93-INGRESS PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
