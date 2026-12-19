<?php
// Audit90-A harness staging iso: OS CLI-only + journal scan
// tuntas/restore freshness. Berjalan sebagai root container
// iso HANYA sebagai orkestrator; semua asersi identitas
// dijalankan sebagai uid web1002/operator1000/backup1001
// via setpriv. Secret hanya dari env, tidak dicetak.
error_reporting(E_ALL & ~E_DEPRECATED);
$PASS = 0; $FAIL = 0;
function ck($label, $cond, $extra = '') {
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "PASS $label\n"; }
    else { $FAIL++; echo "FAIL $label" . ($extra !== '' ? " :: $extra" : '') . "\n"; }
}
function runAs($uid, $gid, $cmd) {
    $full = 'setpriv --reuid=' . (int)$uid . ' --regid=' . (int)$gid
        . ' --clear-groups --no-new-privs ' . $cmd . ' 2>&1';
    $out = []; $rc = 0;
    exec($full, $out, $rc);
    return [$rc, implode("\n", $out)];
}
function runRoot($cmd) {
    $out = []; $rc = 0;
    exec($cmd . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
}
$WEB = [1002, 1006]; $OP = [1000, 1005]; $BK = [1001, 1005];
$AUTH = '/srv/a90/authority';
$JOURNAL = $AUTH . '/cross-audit.jsonl';
$ANCHOR = $JOURNAL . '.head-anchor.json';
$LOCKF = $AUTH . '/release.lock';
$CONFIG = '/srv/a90/paylist-release-authority.json';
$CONTAIN = 'php /srv/a90/html/bayarQR/containment_release.php';
function jhash($p) { return is_file($p) ? hash_file('sha256', $p) : 'absent'; }
function anchor() {
    global $ANCHOR;
    $a = json_decode((string)@file_get_contents($ANCHOR), true);
    return is_array($a) ? $a : null;
}
function reconcileAs($who, $actor) {
    global $CONTAIN;
    [$rc, $out] = runAs($who[0], $who[1], "$CONTAIN --journal-reconcile --actor=$actor");
    $d = json_decode(trim($out), true);
    return [$rc, is_array($d) ? $d : ['ok' => false, 'note' => $out]];
}
function setConfig($mutate) {
    global $CONFIG;
    $raw = file_get_contents($CONFIG);
    $cfg = json_decode($raw, true);
    $mutate($cfg);
    file_put_contents($CONFIG, json_encode($cfg, JSON_PRETTY_PRINT) . "\n");
    chown($CONFIG, 1000); chgrp($CONFIG, 1005); chmod($CONFIG, 0640);
    return $raw;
}
function restoreConfigRaw($raw) {
    global $CONFIG;
    file_put_contents($CONFIG, $raw);
    chown($CONFIG, 1000); chgrp($CONFIG, 1005); chmod($CONFIG, 0640);
}
// Admin DB iso (seeding/assert, bukan jalur aplikasi)
$admin = new mysqli('172.25.0.90', 'a90_admin', getenv('A90_ADMIN_PW'), 'a90_v2_iso', 3306);
if ($admin->connect_error) { echo "FAIL admin DB connect\n"; exit(2); }
function q1($sql) {
    global $admin;
    $r = $admin->query($sql);
    if (!$r) return null;
    $row = $r->fetch_assoc(); $r->close();
    return $row;
}
function qx($sql) {
    global $admin;
    $ok = $admin->query($sql);
    if (!$ok) echo "SQL-ERR " . $admin->error . " :: $sql\n";
    return $ok;
}
function httpNotify($payload, $secret) {
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'timeout' => 10,
        'header' => "Content-Type: application/json\r\nX-QRIS-Secret: $secret\r\n",
        'content' => json_encode($payload),
    ]]);
    $body = @file_get_contents('http://127.0.0.1:18495/bayarQR/notify.php', false, $ctx);
    $code = 0;
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $code = (int)$m[1];
    }
    return [$code, json_decode((string)$body, true), (string)$body];
}

echo "== OS identitas ==\n";
[$rc, $out] = runAs($WEB[0], $WEB[1], 'id');
ck('web uid1002 gid1006 grup hanya 1006 (di luar authority 1005)',
    $rc === 0 && strpos($out, 'uid=1002') !== false
    && strpos($out, 'gid=1006') !== false
    && strpos($out, '1005') === false, $out);
[$rc, $out] = runAs($OP[0], $OP[1], 'id');
ck('operator uid1000 grup authority 1005',
    strpos($out, 'uid=1000') !== false && strpos($out, '1005') !== false, $out);
[$rc, $out] = runAs($BK[0], $BK[1], 'id');
ck('backup uid1001 grup authority 1005 terpisah operator',
    strpos($out, 'uid=1001') !== false && strpos($out, '1005') !== false, $out);
foreach (['/etc/passwd'] as $f) {
    $lines = file($f);
    foreach ($lines as $l) {
        if (preg_match('/^(a90web|a90op|a90backup):/', $l)) echo "passwd: " . trim($l) . "\n";
    }
}
[$rc, $out] = runAs($WEB[0], $WEB[1], 'setpriv --reuid=1000 --regid=1005 --clear-groups id');
ck('web tidak bisa setpriv/run-as operator', $rc !== 0, "rc=$rc $out");
[$rc, $out] = runAs($WEB[0], $WEB[1], 'sudo -n id');
ck('web tidak punya sudo (absen/ditolak)', $rc !== 0, "rc=$rc $out");
[$rc, $out] = runRoot('grep -R "a90web" /etc/sudoers /etc/sudoers.d 2>/dev/null; echo done');
ck('tidak ada entri sudoers untuk web', strpos($out, 'a90web') === false, $out);
// Proses web server aktual
$webProc = null;
foreach (glob('/proc/[0-9]*/cmdline') as $cf) {
    $cmd = str_replace("\0", ' ', (string)@file_get_contents($cf));
    if (strpos($cmd, '18495') !== false && strpos($cmd, 'php') !== false) {
        $pid = basename(dirname($cf));
        $status = (string)@file_get_contents("/proc/$pid/status");
        if (preg_match('/^Uid:\s+(\d+)/m', $status, $m) && (int)$m[1] === 1002) {
            $webProc = [$pid, $status, $cmd];
            break;
        }
    }
}
ck('proses web SAPI aktual uid1002', $webProc !== null);
if ($webProc) {
    [$pid, $status, $cmd] = $webProc;
    preg_match('/^Gid:\s+(\d+)/m', $status, $mg);
    preg_match('/^Groups:\s*(.*)$/m', $status, $mgr);
    preg_match('/^CapEff:\s*(\S+)/m', $status, $mc);
    preg_match('/^NoNewPrivs:\s*(\d+)/m', $status, $mn);
    echo "web-proc pid=$pid gid=" . ($mg[1] ?? '?') . " groups=" . trim($mgr[1] ?? '')
        . " CapEff=" . ($mc[1] ?? '?') . " NoNewPrivs=" . ($mn[1] ?? '?') . "\n";
    ck('web proc gid1006 tanpa grup 1005, CapEff nol, NoNewPrivs=1',
        ($mg[1] ?? '') === '1006'
        && strpos(trim($mgr[1] ?? ''), '1005') === false
        && preg_match('/^0+$/', $mc[1] ?? 'x') === 1
        && ($mn[1] ?? '') === '1');
}
echo "stat provisi (mode uid gid path):\n";
[$rc, $out] = runRoot("stat -c '%a %u %g %n' /srv/a90 /srv/a90/html $CONFIG $AUTH $JOURNAL $LOCKF $ANCHOR $AUTH/ca.pem /srv/a90/html/db_config.php /srv/a90/html/bayarQR/release_authority.php /srv/a90/html/bayarQR/containment_release.php /srv/a90/html/bayarQR/notify.php");
echo $out . "\n";

echo "== OS negatif web: path terlindungi ==\n";
$protected = [$CONFIG, $JOURNAL, $LOCKF, $ANCHOR, $AUTH . '/ca.pem'];
foreach ($protected as $p) {
    [$rc, $out] = runAs($WEB[0], $WEB[1], 'cat ' . escapeshellarg($p) . ' >/dev/null');
    ck("web tidak bisa baca $p", $rc !== 0, "rc=$rc");
    [$rc, $out] = runAs($WEB[0], $WEB[1],
        'php -r ' . escapeshellarg('exit(@file_get_contents($argv[1]) === false ? 0 : 1);')
        . ' ' . escapeshellarg($p));
    ck("web php file_get_contents ditolak $p", $rc === 0, "rc=$rc $out");
}
[$rc, $out] = runAs($WEB[0], $WEB[1], 'ls ' . escapeshellarg($AUTH));
ck('web tidak bisa list direktori authority', $rc !== 0, "rc=$rc $out");
[$rc, $out] = runAs($WEB[0], $WEB[1], 'touch ' . escapeshellarg($AUTH . '/web-write-test'));
ck('web tidak bisa buat berkas di authority', $rc !== 0 && !file_exists($AUTH . '/web-write-test'));
foreach (['/srv/a90/html/bayarQR/release_authority.php',
          '/srv/a90/html/paylist/release_authority.php',
          '/srv/a90/html/bayarQR/containment_release.php',
          '/srv/a90/html/bayarQR/notify.php',
          '/srv/a90/html/db_config.php', $CONFIG, $JOURNAL] as $p) {
    [$rc, $out] = runAs($WEB[0], $WEB[1],
        'php -r ' . escapeshellarg('exit(is_writable($argv[1]) ? 1 : 0);')
        . ' ' . escapeshellarg($p));
    ck("web tidak writable $p", $rc === 0, "rc=$rc");
}
[$rc, $out] = runAs($WEB[0], $WEB[1], 'touch /srv/a90/html/bayarQR/web-write-test');
ck('web tidak bisa buat berkas di webroot tree otoritas',
    $rc !== 0 && !file_exists('/srv/a90/html/bayarQR/web-write-test'));
// db_config web hanya kredensial primer, tanpa user writer/RO
$dbCfg = (string)file_get_contents('/srv/a90/html/db_config.php');
ck('db_config web tanpa user writer/RO authority',
    strpos($dbCfg, 'a90_writer') === false && strpos($dbCfg, 'a90_ro_') === false
    && strpos($dbCfg, 'a90_web_v2') !== false);

echo "== Notify karantina web + direct CLI web ditolak ==\n";
$secret = getenv('A90_NOTIFY_SECRET');
[$code, $resp] = httpNotify(['type' => 'heartbeat', 'device' => 'a90-iso',
    'pkg' => 'com.a90.iso', 'dedupe_key' => 'a90-heartbeat-1',
    'title' => 'heartbeat', 'text' => 'ok', 'amount' => null,
    'notif_time' => '2026-12-18 14:00:00'], $secret);
ck('heartbeat terautentikasi web ok logged',
    $code === 200 && ($resp['ok'] ?? false) === true
    && ($resp['match']['status'] ?? '') === 'logged', "code=$code " . json_encode($resp));
[$code, $resp] = httpNotify(['type' => 'payment', 'device' => 'a90-iso',
    'pkg' => 'com.a90.iso', 'dedupe_key' => 'a90-notify-1',
    'title' => 'Pembayaran diterima', 'text' => 'tanpa nominal iso',
    'amount' => null, 'notif_time' => '2026-12-18 14:00:01'], $secret);
ck('notify payment web dikarantina ambiguous route-hold',
    $code === 200 && ($resp['match']['status'] ?? '') === 'ambiguous'
    && ($resp['match']['quarantined'] ?? false) === true,
    "code=$code " . json_encode($resp));
$row = q1("SELECT id, match_status, applied_at, apply_note FROM a90_v2_iso.qris_notif_log WHERE dedupe_key='a90-notify-1'");
ck('karantina notify durabel di DB nol applied',
    $row && $row['match_status'] === 'ambiguous' && $row['applied_at'] === null
    && strpos((string)$row['apply_note'], 'route-hold') !== false
    || ($row && $row['match_status'] === 'ambiguous' && $row['applied_at'] === null),
    json_encode($row));
$notifyId = $row ? (int)$row['id'] : 0;
[$code, $resp] = httpNotify(['type' => 'payment', 'device' => 'a90-iso',
    'pkg' => 'com.a90.iso', 'dedupe_key' => 'a90-notify-1',
    'title' => 'Pembayaran diterima', 'text' => 'tanpa nominal iso',
    'amount' => null, 'notif_time' => '2026-12-18 14:00:01'], $secret);
ck('duplikat notify idempoten karantina nol kredit kedua',
    $code === 200 && ($resp['duplicate'] ?? false) === true
    && ($resp['match']['status'] ?? '') === 'ambiguous', "code=$code");
[$code, $resp] = httpNotify(['type' => 'heartbeat', 'device' => 'a90-iso',
    'pkg' => 'x', 'dedupe_key' => 'a90-unauth-1', 'title' => '', 'text' => '',
    'amount' => null, 'notif_time' => ''], 'salah');
ck('notify tanpa secret sah 401', $code === 401, "code=$code");
$jBefore = jhash($JOURNAL);
$opsBefore = (int)(q1("SELECT COUNT(*) n FROM a90_v2_iso.qris_release_operations")['n'] ?? -1);
[$rc, $out] = runAs($WEB[0], $WEB[1],
    "$CONTAIN --log=$notifyId --proforma=20001 --actor=Izzudin"
    . " --evidence=a90-evidence-1 --paid-at='2026-12-18 10:00:00'"
    . " --target=30001 --provider=shopeepay");
$d = json_decode(trim($out), true);
ck('direct CLI release uid web ditolak nol kredit',
    $rc !== 0 && is_array($d) && ($d['ok'] ?? true) === false
    && jhash($JOURNAL) === $jBefore
    && (int)(q1("SELECT COUNT(*) n FROM a90_v2_iso.qris_release_operations")['n'] ?? -2) === $opsBefore,
    "rc=$rc $out");
foreach (['--list', '--journal-identity',
          '--journal-reconcile --actor=Izzudin',
          '--journal-backup=/srv/a90/authority/backups/web.jsonl --actor=Izzudin',
          '--journal-restore=/srv/a90/authority/backups/web.jsonl --actor=Izzudin',
          '--init-journal --actor=Izzudin'] as $mode) {
    [$rc, $out] = runAs($WEB[0], $WEB[1], "$CONTAIN $mode");
    ck("direct CLI web ditolak: $mode",
        $rc !== 0 && strpos($out, 'quarantine_total') === false
        && strpos($out, '"ok":true') === false, "rc=$rc $out");
}
ck('journal tidak bergerak sesudah semua direct CLI web',
    jhash($JOURNAL) === $jBefore);
[$rc, $out] = runAs($OP[0], $OP[1], "$CONTAIN --list --limit=5");
ck('operator CLI --list jalan antrean karantina',
    $rc === 0 && strpos($out, 'quarantine_total=') !== false, "rc=$rc $out");
[$rc, $out] = runAs($BK[0], $BK[1], "$CONTAIN --list --limit=5");
ck('backup CLI --list jalan', $rc === 0 && strpos($out, 'quarantine_total=') !== false);
[$rc, $out] = runAs($BK[0], $BK[1], 'cat /srv/a90/html/db_config.php >/dev/null');
ck('backup tidak bisa baca db_config primer web (CLI otoritas tanpa db_config)', $rc !== 0);
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('operator journal-reconcile awal PASS', $rc === 0 && ($d['ok'] ?? false) === true,
    json_encode($d));
[$rc, $d] = reconcileAs($BK, 'Ridwan');
ck('backup journal-reconcile PASS', $rc === 0 && ($d['ok'] ?? false) === true,
    json_encode($d));
// Grant DB user web primer least-privilege
$webDb = @new mysqli('172.25.0.90', 'a90_web_v2', getenv('A90_WEB_PW'), 'a90_v2_iso', 3306);
ck('koneksi DB primer web (db_config) jalan', !$webDb->connect_error);
if (!$webDb->connect_error) {
    $grants = [];
    $r = $webDb->query('SHOW GRANTS FOR CURRENT_USER()');
    while ($r && ($row = $r->fetch_array())) $grants[] = $row[0];
    echo "grant web primer: " . preg_replace("/IDENTIFIED BY PASSWORD '[^\']*'/", "IDENTIFIED BY PASSWORD '<redacted>'", implode(' | ', $grants)) . "\n";
    $gtext = implode("\n", $grants);
    ck('grant web hanya tabel notify/config, tanpa skema wg/ops/proforma',
        strpos($gtext, 'qris_notif_log') !== false
        && strpos($gtext, 'a90_wg_iso') === false
        && strpos($gtext, 'qris_release_operations') === false
        && strpos($gtext, 'proforma') === false
        && strpos($gtext, 'ALL PRIVILEGES') === false);
    try { $okIns = $webDb->query("INSERT INTO a90_v2_iso.qris_release_operations (operation_key_hash,account,actor,payment_id,id_pelanggan) VALUES ('" . str_repeat('a', 64) . "','x','x',1,1)"); }
    catch (Throwable $e) { $okIns = false; }
    ck('web primer ditolak tulis ops tuple', $okIns === false);
    try { $okSel = $webDb->query("SELECT COUNT(*) FROM a90_wg_iso.paylist_log"); }
    catch (Throwable $e) { $okSel = false; }
    ck('web primer ditolak baca skema billing lain', $okSel === false);
    $webDb->close();
}

echo "== Journal scan tuntas >500 histori ==\n";
$N = 520;
$seed = [];
for ($i = 1; $i <= $N; $i++) {
    $seed[] = [
        'origin_billing' => 'warganet', 'origin_log_id' => 10000 + $i,
        'origin_dedupe_key' => "a90-wg-$i", 'meta_log_id' => 40000 + $i,
        'tuple' => [
            'evidence_sha256' => hash('sha256', "a90-evidence-$i"),
            'provider' => 'shopeepay', 'paid_at' => '2026-12-18 10:00:00',
            'amount' => 100000 + $i, 'destination_billing' => 'v2new',
            'destination_payment_id' => 20000 + $i,
            'destination_target' => (string)(30000 + $i),
        ],
    ];
}
$seedPath = $AUTH . '/backups/seed90.json';
file_put_contents($seedPath, json_encode($seed));
chown($seedPath, 1000); chgrp($seedPath, 1005); chmod($seedPath, 0660);
[$rc, $out] = runAs($OP[0], $OP[1],
    'php /srv/a90/harness/audit90-seed.php ' . escapeshellarg($seedPath));
ck("seed $N reservasi journal operator CLI", $rc === 0
    && strpos($out, '"seeded":' . $N) !== false, "rc=$rc $out");
// Baris DB valid: origin-pending wg + tuple ops v2
$vals = [];
for ($i = 1; $i <= $N; $i++) {
    $h = hash('sha256', "warganet|" . (10000 + $i) . "|a90-wg-$i");
    $note = "audit87 origin-pending: origin_hash=$h destination=v2new payment="
        . (20000 + $i) . '; nol rebind/kredit origin; SLA<=24j';
    $vals[] = "(" . (10000 + $i) . ",'a90-iso','com.a90.iso'," . (100000 + $i)
        . ",'t','x','2026-12-18 10:00:00','a90-wg-$i','ambiguous','"
        . $admin->real_escape_string($note) . "',NULL)";
    if (count($vals) >= 100) {
        qx("INSERT INTO a90_wg_iso.paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,apply_note,payload_json) VALUES "
            . implode(',', $vals));
        $vals = [];
    }
}
if ($vals) qx("INSERT INTO a90_wg_iso.paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,apply_note,payload_json) VALUES " . implode(',', $vals));
$vals = [];
for ($i = 1; $i <= $N; $i++) {
    $h = hash('sha256', "warganet|" . (10000 + $i) . "|a90-wg-$i");
    $tuple = ['v' => 84, 'log_id' => 40000 + $i, 'payment_id' => 20000 + $i,
        'target' => (string)(30000 + $i), 'amount' => 100000 + $i,
        'actor' => 'Izzudin', 'provider' => 'shopeepay',
        'evidence_key' => "a90-evidence-$i",
        'evidence_sha256' => hash('sha256', "a90-evidence-$i"),
        'paid_at' => '2026-12-18 10:00:00', 'paid_at_tz' => 'Asia/Jakarta',
        'action' => 'manual-release', 'candidates' => [],
        'ledger_snapshot_ids' => []];
    $doc = ['kind' => 'paylist-release84', 'tuple' => $tuple,
        'tuple_sha256' => hash('sha256', json_encode($tuple, JSON_UNESCAPED_SLASHES)),
        'settlement' => ['idtrx' => "INV-A90-$i"], 'origin_hash' => $h];
    $key = hash('sha256', "paylist-release84\0netter-shopeepay\0" . (40000 + $i));
    $vals[] = "('netter-shopeepay','$key','Izzudin'," . (20000 + $i) . ','
        . (30000 + $i) . ",'settled',200,'"
        . $admin->real_escape_string(json_encode($doc, JSON_UNESCAPED_SLASHES))
        . "','INV-A90-$i'," . (100000 + $i) . ')';
    if (count($vals) >= 100) {
        qx("INSERT INTO a90_v2_iso.qris_release_operations (account,operation_key_hash,actor,payment_id,id_pelanggan,state,result_code,result_json,idtrx,amount) VALUES "
            . implode(',', $vals));
        $vals = [];
    }
}
if ($vals) qx("INSERT INTO a90_v2_iso.qris_release_operations (account,operation_key_hash,actor,payment_id,id_pelanggan,state,result_code,result_json,idtrx,amount) VALUES " . implode(',', $vals));
[$rc, $d] = reconcileAs($OP, 'Izzudin');
$scan = $d['journal_scan'] ?? [];
ck('reconcile PASS scan tuntas >500 log+ops berkorespondensi',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($scan['reservations'] ?? 0) >= $N
    && ($scan['scanned_log'] ?? 0) >= $N
    && ($scan['scanned_ops'] ?? 0) >= $N,
    json_encode($d));
echo 'scan=' . json_encode($scan) . "\n";
// Orphan di luar halaman pertama (id terbesar / key terbesar)
$orphanH = hash('sha256', 'a90-orphan-log');
qx("INSERT INTO a90_wg_iso.paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,apply_note,payload_json) VALUES (99999,'a90-iso','x',100001,'t','x','','a90-orphan-log','ambiguous','audit87 origin-pending: origin_hash=$orphanH destination=v2new payment=20001; nol rebind',NULL)");
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('orphan marker log di luar halaman pertama BLOCK diverged',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_DIVERGED'
    && strpos((string)($d['note'] ?? ''), $orphanH) !== false, json_encode($d));
qx("DELETE FROM a90_wg_iso.paylist_log WHERE id=99999");
$orphanOpsH = hash('sha256', 'a90-orphan-ops');
$orphanDoc = json_encode(['kind' => 'paylist-release84', 'tuple' => [],
    'tuple_sha256' => str_repeat('0', 64), 'settlement' => null,
    'origin_hash' => $orphanOpsH]);
qx("INSERT INTO a90_v2_iso.qris_release_operations (account,operation_key_hash,actor,payment_id,id_pelanggan,state,result_code,result_json,idtrx,amount) VALUES ('netter-shopeepay','"
    . str_repeat('f', 64) . "','Izzudin',20001,30001,'bound',NULL,'"
    . $admin->real_escape_string($orphanDoc) . "',NULL,100001)");
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('orphan tuple ops di luar halaman pertama BLOCK diverged',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_DIVERGED'
    && strpos((string)($d['note'] ?? ''), $orphanOpsH) !== false, json_encode($d));
qx("DELETE FROM a90_v2_iso.qris_release_operations WHERE operation_key_hash='" . str_repeat('f', 64) . "'");
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile PASS lagi sesudah orphan dibuang fixture',
    $rc === 0 && ($d['ok'] ?? false) === true, json_encode($d));

echo "== Marker korup + korespondensi ==\n";
$corruptCases = [
    ['note origin-pending korup',
     "INSERT INTO a90_wg_iso.paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,apply_note,payload_json) VALUES (99998,'x','x',1,'t','x','','a90-corrupt-note','ambiguous','audit87 origin-pending: origin_hash=ZZZ destination=v2new payment=1;',NULL)",
     "DELETE FROM a90_wg_iso.paylist_log WHERE id=99998"],
    ['payload handoff JSON korup',
     "INSERT INTO a90_wg_iso.paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,apply_note,payload_json) VALUES (99997,'x','x',1,'t','x','','a90-corrupt-payload','ambiguous',NULL,'{\"audit87_handoff\": rusak')",
     "DELETE FROM a90_wg_iso.paylist_log WHERE id=99997"],
    ['ops result_json korup ber-origin_hash',
     "INSERT INTO a90_v2_iso.qris_release_operations (account,operation_key_hash,actor,payment_id,id_pelanggan,state,result_json,amount) VALUES ('netter-shopeepay','"
        . str_repeat('e', 64) . "','Izzudin',1,1,'bound','{\"origin_hash\": rusak',1)",
     "DELETE FROM a90_v2_iso.qris_release_operations WHERE operation_key_hash='" . str_repeat('e', 64) . "'"],
    ['ops origin_hash kosong',
     "INSERT INTO a90_v2_iso.qris_release_operations (account,operation_key_hash,actor,payment_id,id_pelanggan,state,result_json,amount) VALUES ('netter-shopeepay','"
        . str_repeat('d', 64) . "','Izzudin',1,1,'bound','{\"kind\":\"paylist-release84\",\"tuple\":{},\"tuple_sha256\":\""
        . str_repeat('0', 64) . "\",\"origin_hash\":\"\"}',1)",
     "DELETE FROM a90_v2_iso.qris_release_operations WHERE operation_key_hash='" . str_repeat('d', 64) . "'"],
    ['handoff-closed legacy tak terparse',
     "INSERT INTO a90_wg_iso.paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,apply_note,payload_json) VALUES (99996,'x','x',1,'t','x','','a90-legacy-closed','ambiguous','audit86 handoff-closed: tanpa hash',NULL)",
     "DELETE FROM a90_wg_iso.paylist_log WHERE id=99996"],
];
foreach ($corruptCases as [$label, $ins, $del]) {
    qx($ins);
    [$rc, $d] = reconcileAs($OP, 'Izzudin');
    ck("marker korup BLOCK bukan skip: $label",
        $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_DIVERGED',
        json_encode($d));
    qx($del);
}
// Korespondensi: payment marker diubah
$origNote = q1("SELECT apply_note FROM a90_wg_iso.paylist_log WHERE id=10001")['apply_note'];
qx("UPDATE a90_wg_iso.paylist_log SET apply_note=REPLACE(apply_note,'payment=20001','payment=29999') WHERE id=10001");
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('korespondensi marker payment mismatch BLOCK',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_DIVERGED'
    && strpos((string)($d['note'] ?? ''), 'tidak berkorespondensi') !== false,
    json_encode($d));
qx("UPDATE a90_wg_iso.paylist_log SET apply_note='" . $admin->real_escape_string($origNote) . "' WHERE id=10001");
// Korespondensi: tuple ops amount diubah
$opRow = q1("SELECT operation_key_hash, result_json FROM a90_v2_iso.qris_release_operations WHERE payment_id=20001");
$doc = json_decode($opRow['result_json'], true);
$doc['tuple']['amount'] += 1;
qx("UPDATE a90_v2_iso.qris_release_operations SET result_json='"
    . $admin->real_escape_string(json_encode($doc, JSON_UNESCAPED_SLASHES))
    . "' WHERE operation_key_hash='" . $opRow['operation_key_hash'] . "'");
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('korespondensi tuple ops amount mismatch BLOCK',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_DIVERGED',
    json_encode($d));
qx("UPDATE a90_v2_iso.qris_release_operations SET result_json='"
    . $admin->real_escape_string($opRow['result_json'])
    . "' WHERE operation_key_hash='" . $opRow['operation_key_hash'] . "'");
// Payload handoff: evidence salah BLOCK, benar PASS
$h1 = hash('sha256', 'warganet|10001|a90-wg-1');
$mkPayload = function ($ev) use ($h1) {
    return json_encode(['audit87_handoff' => [
        'from_billing' => 'warganet', 'hold_log_id' => 10001,
        'hold_dedupe_key' => 'a90-wg-1', 'origin_hash' => $h1,
        'evidence_sha256' => $ev, 'reconciled_by' => 'Izzudin']],
        JSON_UNESCAPED_SLASHES);
};
qx("INSERT INTO a90_v2_iso.qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('a90-iso','x',100001,'t','x','','audit87-handoff:$h1','ambiguous','"
    . $admin->real_escape_string($mkPayload(hash('sha256', 'salah'))) . "')");
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('korespondensi payload handoff evidence mismatch BLOCK',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_DIVERGED',
    json_encode($d));
qx("UPDATE a90_v2_iso.qris_notif_log SET payload_json='"
    . $admin->real_escape_string($mkPayload(hash('sha256', 'a90-evidence-1')))
    . "' WHERE dedupe_key='audit87-handoff:$h1'");
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('payload handoff berkorespondensi PASS',
    $rc === 0 && ($d['ok'] ?? false) === true, json_encode($d));
qx("DELETE FROM a90_v2_iso.qris_notif_log WHERE dedupe_key='audit87-handoff:$h1'");
// Handoff-closed sah berkorespondensi
$closedNote = "audit87 handoff-closed: origin_hash=$h1 billing=v2new payment=20001 evidence_sha256="
    . hash('sha256', 'a90-evidence-1') . ' aktor=Izzudin; nol kredit di billing origin';
qx("UPDATE a90_wg_iso.paylist_log SET apply_note='" . $admin->real_escape_string($closedNote) . "' WHERE id=10001");
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('handoff-closed berkorespondensi PASS',
    $rc === 0 && ($d['ok'] ?? false) === true, json_encode($d));
qx("UPDATE a90_wg_iso.paylist_log SET apply_note='" . $admin->real_escape_string($origNote) . "' WHERE id=10001");
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile PASS sesudah semua fixture korup/mismatch dibersihkan',
    $rc === 0 && ($d['ok'] ?? false) === true, json_encode($d));

echo "== Config web_identity negatif ==\n";
$rawCfg = setConfig(function (&$c) { $c['web_identity']['uid'] = 1000; });
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('config web uid=operator BLOCK',
    $rc !== 0 && strpos((string)($d['note'] ?? ''), 'web_identity') !== false,
    json_encode($d));
restoreConfigRaw($rawCfg);
$rawCfg = setConfig(function (&$c) { $c['web_identity']['gid'] = 1005; });
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('config web gid=grup authority BLOCK',
    $rc !== 0 && strpos((string)($d['note'] ?? ''), 'web_identity') !== false,
    json_encode($d));
restoreConfigRaw($rawCfg);
ck('config pulih persis digest', hash_file('sha256', $CONFIG) === hash('sha256', $rawCfg));
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile PASS sesudah config pulih', $rc === 0 && ($d['ok'] ?? false) === true);

echo "== Backup / tail-loss / restore freshness ==\n";
function journalBackup($who, $actor, $dest) {
    global $CONTAIN;
    [$rc, $out] = runAs($who[0], $who[1],
        "$CONTAIN --journal-backup=" . escapeshellarg($dest) . " --actor=$actor");
    $d = json_decode(trim($out), true);
    return [$rc, is_array($d) ? $d : ['ok' => false, 'note' => $out]];
}
function journalRestore($actor, $src, $who = null) {
    global $CONTAIN, $OP;
    $who = $who ?? $OP;
    [$rc, $out] = runAs($who[0], $who[1],
        "$CONTAIN --journal-restore=" . escapeshellarg($src) . " --actor=$actor");
    $d = json_decode(trim($out), true);
    return [$rc, is_array($d) ? $d : ['ok' => false, 'note' => $out]];
}
$b1 = $AUTH . '/backups/journal-b1.jsonl';
[$rc, $d] = journalBackup($OP, 'Izzudin', $b1);
ck('backup journal operator PASS manifest+anchor head persis',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['manifest']['head_sha256'] ?? '') === (anchor()['head_sha256'] ?? 'x')
    && ($d['manifest']['file_sha256'] ?? '') === jhash($b1), json_encode($d));
$bBk = $AUTH . '/backups/journal-backup-actor.jsonl';
[$rc, $d] = journalBackup($BK, 'Ridwan', $bBk);
ck('backup journal aktor backup Ridwan uid1001 PASS',
    $rc === 0 && ($d['ok'] ?? false) === true, json_encode($d));
[$rc, $d] = journalRestore('Izzudin', $b1);
ck('restore saat release_enabled=true BLOCK journal utuh',
    $rc !== 0 && ($d['ok'] ?? true) === false, json_encode($d));
// Tail journal-only: reservasi tanpa marker DB
$tailSeed = [[
    'origin_billing' => 'warganet', 'origin_log_id' => 77777,
    'origin_dedupe_key' => 'a90-tail-1', 'meta_log_id' => 47777,
    'tuple' => ['evidence_sha256' => hash('sha256', 'a90-tail-evidence'),
        'provider' => 'gopay', 'paid_at' => '2026-12-18 11:00:00',
        'amount' => 150059, 'destination_billing' => 'v2new',
        'destination_payment_id' => 27777, 'destination_target' => '37777'],
]];
$tailPath = $AUTH . '/backups/seed-tail.json';
file_put_contents($tailPath, json_encode($tailSeed));
chown($tailPath, 1000); chgrp($tailPath, 1005); chmod($tailPath, 0660);
[$rc, $out] = runAs($OP[0], $OP[1],
    'php /srv/a90/harness/audit90-seed.php ' . escapeshellarg($tailPath));
ck('tail reservasi journal-only tertulis anchor maju', $rc === 0, "rc=$rc $out");
$anchorAfterTail = anchor();
$b2 = $AUTH . '/backups/journal-b2.jsonl';
[$rc, $d] = journalBackup($OP, 'Izzudin', $b2);
ck('backup segar sesudah tail PASS head=anchor',
    $rc === 0 && ($d['manifest']['head_sha256'] ?? '') === $anchorAfterTail['head_sha256'],
    json_encode($d));
// Nonaktifkan release untuk restore
$rawEnabled = setConfig(function (&$c) {
    $c['release_enabled'] = false;
    $c['destination_release_enabled'] = ['warganet' => false, 'v2new' => false];
});
$activeHash = jhash($JOURNAL);
[$rc, $d] = journalRestore('Izzudin', $b1);
ck('restore backup stale vs journal aktif valid BLOCK_JOURNAL_STALE utuh',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && jhash($JOURNAL) === $activeHash, json_encode($d));
[$rc, $d] = journalRestore('Ridwan', $b2, $BK);
ck('restore aktor backup ditolak operator-only',
    $rc !== 0 && ($d['ok'] ?? true) === false, json_encode($d));
// Journal aktif hilang: backup lama (tail-loss) vs segar
unlink($JOURNAL);
ck('journal aktif dihapus fixture (anchor tetap ada)',
    !file_exists($JOURNAL) && anchor() !== null);
[$rc, $d] = journalRestore('Izzudin', $b1);
ck('missing active + backup lama tail-loss BLOCK freshness journal tetap absen',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && !file_exists($JOURNAL), json_encode($d));
// Manifest tamper + symlink
$bTamper = $AUTH . '/backups/journal-tamper.jsonl';
copy($b2, $bTamper); copy($b2 . '.manifest.json', $bTamper . '.manifest.json');
$man = json_decode(file_get_contents($bTamper . '.manifest.json'), true);
$man['head_sha256'] = str_repeat('0', 64);
file_put_contents($bTamper . '.manifest.json', json_encode($man) . "\n");
foreach ([$bTamper, $bTamper . '.manifest.json'] as $p) {
    chown($p, 1000); chgrp($p, 1005); chmod($p, 0660);
}
[$rc, $d] = journalRestore('Izzudin', $bTamper);
ck('restore manifest head tamper BLOCK journal tetap absen',
    $rc !== 0 && ($d['ok'] ?? true) === false && !file_exists($JOURNAL),
    json_encode($d));
$bLink = $AUTH . '/backups/journal-link.jsonl';
copy($b2, $bLink); chown($bLink, 1000); chgrp($bLink, 1005); chmod($bLink, 0660);
symlink($b2 . '.manifest.json', $bLink . '.manifest.json');
[$rc, $d] = journalRestore('Izzudin', $bLink);
ck('restore manifest symlink BLOCK journal tetap absen',
    $rc !== 0 && ($d['ok'] ?? true) === false && !file_exists($JOURNAL),
    json_encode($d));
// Restore segar persis anchor
$man2 = json_decode(file_get_contents($b2 . '.manifest.json'), true);
[$rc, $d] = journalRestore('Izzudin', $b2);
ck('missing active + restore segar persis anchor PASS head/hash terverifikasi',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['head_sha256'] ?? '') === $man2['head_sha256']
    && ($d['seq'] ?? -1) === $man2['seq']
    && jhash($JOURNAL) === $man2['file_sha256'], json_encode($d));
$newIdent = $d['journal_identity'] ?? null;
setConfig(function (&$c) use ($newIdent) {
    $c['journal_identity'] = $newIdent;
    $c['release_enabled'] = true;
    $c['destination_release_enabled'] = ['warganet' => true, 'v2new' => true];
});
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('re-pin inode baru + reconcile PASS sesudah restore',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['anchor_head_sha256'] ?? '') === $man2['head_sha256'], json_encode($d));
// Anchor truncation: journal dipotong ke prefix inode sama
$b3 = $AUTH . '/backups/journal-b3.jsonl';
[$rc, $d] = journalBackup($OP, 'Izzudin', $b3);
ck('backup b3 sebelum uji truncasi PASS', $rc === 0 && ($d['ok'] ?? false) === true);
$lines = is_file($JOURNAL) ? file($JOURNAL) : [];
$prefix = implode('', array_slice($lines, 0, 10));
$fh = is_file($JOURNAL) ? fopen($JOURNAL, 'r+') : false;
if ($fh) { ftruncate($fh, strlen($prefix)); fflush($fh); fsync($fh); fclose($fh); }
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('journal terpotong prefix anchor di depan BLOCK tail-loss',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE',
    json_encode($d));
setConfig(function (&$c) {
    $c['release_enabled'] = false;
    $c['destination_release_enabled'] = ['warganet' => false, 'v2new' => false];
});
[$rc, $d] = journalRestore('Izzudin', $b3);
$quar = $d['quarantine_path'] ?? null;
ck('restore b3 sesudah truncasi PASS karantina prefix dipreservasi',
    $rc === 0 && ($d['ok'] ?? false) === true
    && $quar !== null && is_file($quar)
    && file_get_contents($quar) === $prefix, json_encode($d));
$newIdent = $d['journal_identity'] ?? null;
setConfig(function (&$c) use ($newIdent) {
    $c['journal_identity'] = $newIdent;
    $c['release_enabled'] = true;
    $c['destination_release_enabled'] = ['warganet' => true, 'v2new' => true];
});
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile PASS akhir sesudah restore truncasi',
    $rc === 0 && ($d['ok'] ?? false) === true, json_encode($d));
// Blank genesis tetap ditolak
setConfig(function (&$c) { $c['release_enabled'] = false; });
$jBefore = jhash($JOURNAL);
[$rc, $out] = runAs($OP[0], $OP[1], "$CONTAIN --init-journal --actor=Izzudin");
$d = json_decode(trim($out), true);
ck('blank genesis init ditolak journal utuh',
    $rc !== 0 && is_array($d) && ($d['ok'] ?? true) === false
    && jhash($JOURNAL) === $jBefore, "rc=$rc $out");
setConfig(function (&$c) { $c['release_enabled'] = true; });

echo "== Invarian akhir ==\n";
foreach (['a90_wg_iso.paylist_log', 'a90_v2_iso.qris_notif_log'] as $t) {
    $n = (int)(q1("SELECT COUNT(*) n FROM $t WHERE id IN (918,919,920)")['n'] ?? -1);
    ck("seed 918/919/920 lestari $t", $n === 3, "n=$n");
}
[$rc, $out] = runAs($OP[0], $OP[1], "$CONTAIN --journal-identity");
$d = json_decode(trim($out), true);
ck('journal-identity operator anchor=head',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['anchor_head_sha256'] ?? '') === ($d['head_sha256'] ?? 'x')
    && ($d['anchor_seq'] ?? -1) === ($d['seq'] ?? -2), $out);
[$code, $resp] = httpNotify(['type' => 'heartbeat', 'device' => 'a90-iso',
    'pkg' => 'com.a90.iso', 'dedupe_key' => 'a90-heartbeat-2',
    'title' => 'heartbeat', 'text' => 'ok', 'amount' => null,
    'notif_time' => '2026-12-18 14:05:00'], $secret);
ck('notify heartbeat akhir web tetap jalan', $code === 200
    && ($resp['ok'] ?? false) === true, "code=$code");
echo "AUDIT90-HARNESS PASS=$PASS FAIL=$FAIL\n";
exit($FAIL === 0 ? 0 : 1);
