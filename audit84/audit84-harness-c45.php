<?php
// Audit84 C4-C5 — harness HTTP POST/SAPI asli TERISOLASI.
// C4: inventaris rute read-only, jeda legacy durabel tanpa
// kehilangan antrean, receipt lintas DB nol kredit ganda
// (kontrol operator, registry ditunda). C5: manifest final
// 32 berkas, rollback baseline audit80 (antrean lestari,
// ingress baru tidak aman = tetap jeda), regresi pencairan
// audit80 + EXPIRED + 918/919/920.
// Jalankan DI DALAM container warganet-staging (laptopgrt2):
//   php audit84-harness-c45.php [srcHtml] [rollbackDir]
// Isolasi: 2 tree salinan + 2 DB sintetis a84c45_*_iso
// (skema klon staging tanpa data), php -S 127.0.0.1:18284/5.
// Produksi tidak disentuh; fixture sintetis saja.
error_reporting(E_ALL & ~E_DEPRECATED);
$src = $argv[1] ?? '/tmp/a84c45-fix-html';
$rollbackDir = $argv[2] ?? '/tmp/a84-rollback';
echo "AUDIT84-C45 src=$src rollback=$rollbackDir waktu=" . date('c') . "\n";
require $src . '/db_config.php';
foreach (['DB_HOST','DB_USERNAME','DB_PASSWORD','DB_NAME'] as $c)
    if (!defined($c)) { echo "ABORT konstanta $c\n"; exit(2); }
if (stripos(DB_NAME, 'staging') === false) { echo "ABORT sumber bukan staging\n"; exit(2); }
$admin = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD);
if ($admin->connect_error) { echo "ABORT koneksi admin\n"; exit(2); }
$admin->query("SET @paylist_writer_version = 2");
$pass = 0; $fail = 0; $procs = [];
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }

$isoRoot = '/tmp/a84fin-c45-iso';
sh('rm -rf ' . escapeshellarg($isoRoot));
$secret = 'AUDIT84-fixture-c45-secret';
$instances = [
  'wg' => ['db' => 'a84fin_wg_iso', 'port' => 18284],
  'v2' => ['db' => 'a84fin_v2_iso', 'port' => 18285],
];
$tables = [];
$r = $admin->query("SHOW TABLES FROM `" . DB_NAME . "`");
while ($row = $r->fetch_array()) $tables[] = $row[0];
echo "tabel skema staging=" . count($tables) . "\n";
foreach ($instances as $name => $cfg) {
    $dbn = $cfg['db'];
    try { $admin->query("CREATE DATABASE IF NOT EXISTS `$dbn`"); } catch (Throwable $e) {}
    if (!$admin->select_db($dbn)) { echo "ABORT DB iso $dbn (runner dulu)\n"; exit(2); }
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    $ex = $admin->query("SHOW TABLES");
    while ($ex && ($row = $ex->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row[0]}`");
    foreach ($tables as $t) {
        $cr = $admin->query("SHOW CREATE TABLE `" . DB_NAME . "`.`$t`");
        $row = $cr ? $cr->fetch_assoc() : null;
        $ddl = $row['Create Table'] ?? ($row['Create View'] ?? null);
        if ($ddl === null) continue;
        $ddl = preg_replace('/^CREATE TABLE/', 'CREATE TABLE IF NOT EXISTS', $ddl);
        if (!$admin->query($ddl)) echo "WARN ddl $t: " . $admin->error . "\n";
    }
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
    $tree = "$isoRoot/$name";
    sh('mkdir -p ' . escapeshellarg($tree));
    sh('cp -a ' . escapeshellarg("$src/.") . ' ' . escapeshellarg("$tree/"));
    sh('rm -f ' . escapeshellarg("$tree/paylist/C2_FENCE") . ' '
        . escapeshellarg("$tree/paylist/LEGACY_PAUSE"));
    $cfgPhp = "<?php\ndate_default_timezone_set('Asia/Jakarta');\n"
        . "define('DB_HOST', " . var_export(DB_HOST, true) . ");\n"
        . "define('DB_USERNAME', " . var_export(DB_USERNAME, true) . ");\n"
        . "define('DB_PASSWORD', " . var_export(DB_PASSWORD, true) . ");\n"
        . "define('DB_NAME', " . var_export($dbn, true) . ");\n"
        . "\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);\n"
        . "if (\$conn->connect_error) { die('db iso gagal'); }\n";
    file_put_contents("$tree/db_config.php", $cfgPhp);
    chmod("$tree/db_config.php", 0600);
    $db = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, $dbn);
    $db->query("SET @paylist_writer_version = 2");
    $db->query("INSERT INTO paylist_config (secret_hash) VALUES ('"
        . hash('sha256', $secret) . "')");
    foreach ([918, 919, 920] as $id)
        $db->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'AUDIT84','synthetic',NULL,'','',NULL,'AUDIT84-SEED-$id','logged','{}')");
    $instances[$name]['conn'] = $db;
    $instances[$name]['tree'] = $tree;
    echo "iso $name db=$dbn tree=$tree\n";
}
foreach ($instances as $name => $cfg) {
    $log = "$isoRoot/$name-server.log";
    $p = proc_open(['php', '-d', 'session.save_path=' . $isoRoot,
        '-S', '127.0.0.1:' . $cfg['port'], '-t', $cfg['tree']],
        [['pipe','r'], ['file',$log,'a'], ['file',$log,'a']], $pipes);
    $procs[] = $p;
    $ok = false;
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $cfg['port'], $e, $es, 0.2);
        if ($s) { fclose($s); $ok = true; break; } usleep(100000);
    }
    ck("server SAPI $name :{$cfg['port']} hidup", $ok);
}
function httpRaw($port, $path, $body, $headers, $method = 'POST') {
    $req = "$method $path HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        . implode('', $headers)
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    $s = fsockopen('127.0.0.1', $port, $e, $es, 5);
    if (!$s) return [0, null, 'connect gagal'];
    fwrite($s, $req);
    stream_set_timeout($s, 15);
    $raw = '';
    while (!feof($s)) { $c = fread($s, 8192); if ($c === false || $c === '') break; $raw .= $c; }
    fclose($s);
    $code = 0; if (preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m)) $code = (int)$m[1];
    $pos = strpos($raw, "\r\n\r\n");
    $bodyOut = $pos === false ? '' : substr($raw, $pos + 4);
    return [$code, json_decode($bodyOut, true), substr($bodyOut, 0, 400)];
}
function post($inst, $dedupe, $amount, $title, $text, $type = 'payment') {
    global $instances, $secret;
    return httpRaw($instances[$inst]['port'], '/paylist/notify.php',
        json_encode(['type' => $type, 'device' => 'AUDIT84',
            'pkg' => 'com.gojek.gopaymerchant', 'dedupe_key' => $dedupe,
            'title' => $title, 'text' => $text, 'amount' => $amount,
            'notif_time' => '2026-12-17 22:00:00']),
        ["Content-Type: application/json\r\n", "X-QRIS-Secret: $secret\r\n"]);
}
$pelSeq = 999999840;
function fixture($inst, $base, $kode, $status = 'UNPAID') {
    global $instances, $pelSeq;
    $db = $instances[$inst]['conn']; $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT84 Test','AUDIT84-Profile','audit84-$pel@example.invalid','6280000000003','audit84-$pel',$base,CURDATE(),'AUDIT84-fixture',0,'UNPAID',7,'AUDIT84-FAKE','5')");
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('AUDIT84-$pel',$pel,'AUDIT84 Test','AUDIT84-Profile',$base,'$status',$kode,'2026-11-01 00:00:00')");
    $pid = (int)$db->insert_id;
    try { $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-11-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fin($inst, $pel, $pid) {
    global $instances; $db = $instances[$inst]['conn'];
    $p = q1($db, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($db, "SELECT poin,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel");
    return ['pay_status' => $p['status'] ?? '?',
        'pemasukan' => qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1)];
}
function zeroFin($inst, $pel, $pid, $status = 'UNPAID') {
    $f = fin($inst, $pel, $pid);
    return $f['pay_status'] === $status && $f['pemasukan'] === 0
        && $f['poin'] === 7 && $f['masa'] === 5;
}
function logRow($inst, $dedupe) {
    global $instances; $db = $instances[$inst]['conn'];
    $st = $db->prepare("SELECT id,amount,match_status,matched_id_pelanggan,matched_id_payment,applied_at,apply_note FROM paylist_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function releaseCli($inst, $logId, $pid, $pel, $bukti, $crossDb = '', $auditLog = '') {
    global $instances;
    $tree = $instances[$inst]['tree'];
    $paidAt = date('Y-m-d H:i:s', time() - 3600);
    $cmd = 'cd ' . escapeshellarg($tree)
        . ' && php paylist/containment_release.php'
        . ' --log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=audit84-operator --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAt)
        . ' --target=' . escapeshellarg((string)$pel) . ' --provider=gopay'
        . ($crossDb !== '' ? ' --cross-db=' . escapeshellarg($crossDb) : '')
        . ($auditLog !== '' ? ' --cross-audit-log=' . escapeshellarg($auditLog) : '');
    [$rc, $out] = sh($cmd);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc] : ['applied' => false, 'note' => $out, '_rc' => $rc];
}
function checkerCli($inst, $bukti, $amount, $otherDb, $auditLog = '') {
    global $instances;
    $tree = $instances[$inst]['tree'];
    $paidAt = date('Y-m-d H:i:s', time() - 3600);
    $cmd = 'cd ' . escapeshellarg($tree)
        . ' && php paylist/cross_receipt_check.php --actor=audit84-operator'
        . ' --evidence=' . escapeshellarg($bukti) . ' --provider=gopay'
        . ' --paid-at=' . escapeshellarg($paidAt) . ' --amount=' . (int)$amount
        . ($otherDb !== '' ? ' --other-db=' . escapeshellarg($otherDb) : '')
        . ($auditLog !== '' ? ' --audit-log=' . escapeshellarg($auditLog) : '');
    [$rc, $out] = sh($cmd);
    $j = json_decode(trim($out), true);
    return is_array($j) ? $j + ['_rc' => $rc] : ['decision' => '?', 'note' => $out, '_rc' => $rc];
}
$fmt = fn($a) => number_format($a, 0, ',', '.');
$VALID_T = 'GoPay Merchant';
$VALID_X = 'Rp%s di Intermedia Network Solution.';
$auditLog = "$isoRoot/cross-audit.jsonl";

// 0. Auth/method/heartbeat + pencairan audit80 + nonpay karantina
[$c] = httpRaw(18284, '/paylist/notify.php', '{}', ["Content-Type: application/json\r\n"]);
ck('0a tanpa secret 401', $c === 401, "http=$c");
[$c] = httpRaw(18284, '/paylist/notify.php', '', [], 'GET');
ck('0b GET 405', $c === 405, "http=$c");
$r = post('wg', 'AUDIT84-HB', null, '', '', 'heartbeat');
$r2 = post('wg', 'AUDIT84-HB', null, '', '', 'heartbeat');
ck('0c heartbeat+duplikat logged', $r[0] === 200 && $r2[0] === 200
    && ($r2[1]['match']['status'] ?? '') === 'logged');
[$pel0, $pid0, $amt0] = fixture('wg', 124000, 841);
$r = post('wg', 'AUDIT84-PAYOUT', $amt0, 'Pencairan dana berhasil',
    'Proses pencairan dana sebesar Rp' . $fmt($amt0) . ' telah selesai.');
$row = logRow('wg', 'AUDIT84-PAYOUT');
ck('0d pencairan audit80 ack ambiguous logged tak terikat nol finansial',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $row && $row['match_status'] === 'logged'
    && strpos((string)$row['apply_note'], 'notifikasi pencairan dana') === 0
    && zeroFin('wg', $pel0, $pid0), json_encode($r[1]));
$r = post('wg', 'AUDIT84-NONPAY', $amt0, 'Saldo bertambah',
    'Transfer masuk Rp' . $fmt($amt0) . ' ke saldo merchant Anda.');
$row = logRow('wg', 'AUDIT84-NONPAY');
ck('0e non-pembayaran 1 kandidat karantina terikat nol finansial',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $row && (int)$row['matched_id_payment'] === $pid0
    && zeroFin('wg', $pel0, $pid0), json_encode($r[1]));

// C5-1 manifest final 32 berkas di tree iso = sumber
$manifestPaths = [];
[$rcMan, $manOut] = sh('cd ' . escapeshellarg($instances['wg']['tree'])
    . ' && sha256sum bayar+midtrans.php cust/in.php finance/history_proforma.php'
    . ' finance/in.php finance/manual_in.php paylist/alert_status.php'
    . ' paylist/alert_worker.php paylist/c2_fence.php paylist/callback_alloc.php'
    . ' paylist/cb_release.php paylist/cb_retry_worker.php paylist/containment_b.php'
    . ' paylist/containment_release.php paylist/cross_receipt_check.php'
    . ' paylist/cross_receipt_guard.php paylist/disburse_guard.php'
    . ' paylist/effect_outbox.php paylist/effect_worker.php'
    . ' paylist/first_delivery_guard.php paylist/mikrotik_requeue.php'
    . ' paylist/mikrotik_watchdog.php paylist/notify.php paylist/paylist_apply.php'
    . ' paylist/paylist_fence.php paylist/paylist_match.php paylist/paylist_rematch.php'
    . ' paylist/route_inventory.php paylist/worker_supervisor.php'
    . ' payment/checkout.php payment/index.php payment/kode_unik_alloc.php'
    . ' payment/status-handler.php');
$manLines = array_filter(explode("\n", trim($manOut)));
ck('C5-1 manifest iso 32 berkas terhash rc=0', $rcMan === 0 && count($manLines) === 32,
    'rc=' . $rcMan . ' n=' . count($manLines));
echo "manifest-iso-wg:\n$manOut\n";

// C4-1 inventaris rute read-only
[$rcInv, $invOut] = sh('cd ' . escapeshellarg($instances['wg']['tree'])
    . ' && php paylist/route_inventory.php --label=audit84-wg-iso');
$inv = json_decode(trim($invOut), true);
ck('C4-1a inventaris fail-closed candidate true, rute aktual UNKNOWN',
    $rcInv === 0 && is_array($inv)
    && ($inv['endpoint_fail_closed_candidate'] ?? false) === true
    && ($inv['actual_route_proven'] ?? true) === false
    && ($inv['markers']['paylist/LEGACY_PAUSE'] ?? '') === 'ABSENT');
ck('C4-1b inventaris agregat device+antrean+918-920 tanpa secret',
    is_array($inv) && !empty($inv['db']['device_aggregates'])
    && ($inv['db']['queue']['backlog'] ?? 0) >= 3
    && count($inv['db']['rows_918_920'] ?? []) === 3
    && strpos($invOut, $secret) === false
    && strpos($invOut, 'secret_hash') === false,
    'backlog=' . ($inv['db']['queue']['backlog'] ?? '?'));

// C4-2 jeda legacy durabel
[$pel1, $pid1, $amt1] = fixture('wg', 135000, 842);
file_put_contents($instances['wg']['tree'] . '/paylist/LEGACY_PAUSE', "audit84\n");
$r = post('wg', 'AUDIT84-PAUSE1', $amt1, $VALID_T, sprintf($VALID_X, $fmt($amt1)));
$row = logRow('wg', 'AUDIT84-PAUSE1');
ck('C4-2a jeda: pembayaran 1 kandidat ditahan tak terikat ambiguous',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['legacy_pause'])
    && $row && $row['match_status'] === 'ambiguous'
    && $row['matched_id_payment'] === null && $row['applied_at'] === null
    && strpos((string)$row['apply_note'], 'audit84 jeda legacy') !== false
    && zeroFin('wg', $pel1, $pid1) && logRow('v2', 'AUDIT84-PAUSE1') === null,
    json_encode($r[1]));
$r = post('wg', 'AUDIT84-PAUSE1', $amt1, $VALID_T, sprintf($VALID_X, $fmt($amt1)));
$row2 = logRow('wg', 'AUDIT84-PAUSE1');
ck('C4-2b jeda: duplikat ambiguous ikatan/catatan lestari nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $row2 && $row2['matched_id_payment'] === null
    && (string)$row2['apply_note'] === (string)$row['apply_note']
    && zeroFin('wg', $pel1, $pid1));
$r = post('wg', 'AUDIT84-PAUSE1', $amt1 + 1000, $VALID_T, sprintf($VALID_X, $fmt($amt1 + 1000)));
$row2b = logRow('wg', 'AUDIT84-PAUSE1');
ck('C4-2b2 integrasi C2+C4 jeda: duplikat payload beda 500 park, baris lestari nol kredit',
    $r[0] === 500 && $row2b && (int)$row2b['amount'] === $amt1
    && $row2b['matched_id_payment'] === null
    && (string)$row2b['apply_note'] === (string)$row['apply_note']
    && zeroFin('wg', $pel1, $pid1), "http=" . $r[0]);
$r = post('wg', 'AUDIT84-HB-PAUSE', null, '', '', 'heartbeat');
ck('C4-2c jeda: heartbeat tetap logged (liveness)',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged');
[$pel1b, $pid1b, $amt1b] = fixture('wg', 146000, 843);
$r = post('wg', 'AUDIT84-PAUSE-PAYOUT', $amt1b, 'Pencairan dana berhasil',
    'Proses pencairan dana sebesar Rp' . $fmt($amt1b) . ' telah selesai.');
$rowP = logRow('wg', 'AUDIT84-PAUSE-PAYOUT');
ck('C4-2d jeda: pencairan terklasifikasi non-pembayaran nol finansial',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['disbursement'])
    && $rowP && $rowP['match_status'] === 'logged'
    && strpos((string)$rowP['apply_note'], 'notifikasi pencairan dana') === 0
    && zeroFin('wg', $pel1b, $pid1b), json_encode($r[1]));
// Sesi web operator untuk gerbang rematch
$dbW = $instances['wg']['conn'];
$cols = []; $rr = $dbW->query("SHOW COLUMNS FROM users");
while ($rr && ($cc = $rr->fetch_assoc())) $cols[] = $cc;
$names = []; $vals = [];
foreach ($cols as $cc) {
    if (stripos((string)$cc['Extra'], 'auto_increment') !== false) continue;
    $names[] = '`' . $cc['Field'] . '`';
    if ($cc['Field'] === 'username') $vals[] = "'audit84-admin'";
    elseif ($cc['Field'] === 'role') $vals[] = "'super administrator'";
    elseif (preg_match("/^enum\('([^']*)'/", (string)$cc['Type'], $em)) $vals[] = "'" . $dbW->real_escape_string($em[1]) . "'";
    elseif (preg_match('/int|decimal|float|double/', (string)$cc['Type'])) $vals[] = '0';
    elseif (preg_match('/date|time/', (string)$cc['Type'])) $vals[] = "'2026-01-01 00:00:00'";
    else $vals[] = "''";
}
$dbW->query("DELETE FROM users WHERE username='audit84-admin'");
$dbW->query("INSERT INTO users (" . implode(',', $names) . ") VALUES (" . implode(',', $vals) . ")");
$sessFile = $instances['wg']['tree'] . '/a84-sess.php';
file_put_contents($sessFile, "<?php\nsession_save_path(" . var_export($isoRoot, true)
    . ");\nsession_id('a84c45sess');\nsession_start();\n"
    . "\$_SESSION['username']='audit84-admin';\n\$_SESSION['csrf_token']='a84-csrf';\n"
    . "session_write_close();\necho 'ok';\n");
sh('php ' . escapeshellarg($sessFile)); @unlink($sessFile);
function webRematch($logId, $pid, $bukti) {
    $body = http_build_query(['log_id' => $logId, 'action' => 'manual-release',
        'payment_id' => $pid, 'bukti' => $bukti, 'provider' => 'gopay',
        'paid_at' => date('Y-m-d H:i:s', time() - 3600), 'csrf_token' => 'a84-csrf']);
    return httpRaw(18284, '/paylist/paylist_rematch.php', $body,
        ["Content-Type: application/x-www-form-urlencoded\r\n",
         "Cookie: PHPSESSID=a84c45sess\r\n"]);
}
$pauseLogId = (int)logRow('wg', 'AUDIT84-PAUSE1')['id'];
[$c, $j] = webRematch($pauseLogId, $pid1, 'AUDIT84-BUKTI-PAUSE-WEB');
ck('C4-2e jeda: aksi web dibekukan 409 nol kredit',
    $c === 409 && ($j['error'] ?? '') === 'legacy_pause'
    && zeroFin('wg', $pel1, $pid1), "http=$c " . json_encode($j));
@unlink($instances['wg']['tree'] . '/paylist/LEGACY_PAUSE');
$r = post('wg', 'AUDIT84-PAUSE1', $amt1, $VALID_T, sprintf($VALID_X, $fmt($amt1)));
$row3 = logRow('wg', 'AUDIT84-PAUSE1');
ck('C4-2f jeda dicabut: duplikat menilai ulang karantina terikat',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $row3 && (int)$row3['matched_id_payment'] === $pid1
    && zeroFin('wg', $pel1, $pid1), json_encode($r[1]));

// C4-3 receipt sama route-hold kedua DB: kredit tepat sekali
$amt3 = 157000 + (int)ceil(157000 * 0.007) + 844;
$r = post('wg', 'AUDIT84-X-WG', $amt3, $VALID_T, sprintf($VALID_X, $fmt($amt3)));
$rV = post('v2', 'AUDIT84-X-V2', $amt3, $VALID_T, sprintf($VALID_X, $fmt($amt3)));
ck('C4-3a route-hold kedua DB 0 kandidat nol finansial',
    !empty($r[1]['match']['route_hold']) && !empty($rV[1]['match']['route_hold']));
[$pel3, $pid3] = fixture('wg', 157000, 844);
$r = post('wg', 'AUDIT84-X-WG', $amt3, $VALID_T, sprintf($VALID_X, $fmt($amt3)));
$xLogW = (int)logRow('wg', 'AUDIT84-X-WG')['id'];
$rel = releaseCli('wg', $xLogW, $pid3, $pel3, 'AUDIT84-BUKTI-X-SAMA');
ck('C4-3b release route-hold tanpa cross-db ditolak nol kredit',
    empty($rel['applied']) && zeroFin('wg', $pel3, $pid3), json_encode($rel));
$rel = releaseCli('wg', $xLogW, $pid3, $pel3, 'AUDIT84-BUKTI-X-SAMA',
    'a84fin_v2_iso', $auditLog);
ck('C4-3c release route-hold cek kedua DB ALLOW tepat sekali',
    !empty($rel['applied']) && ($rel['cross_decision'] ?? '') === 'ALLOW_OPERATOR_SINGLE'
    && fin('wg', $pel3, $pid3)['pemasukan'] === 1, json_encode($rel));
[$pel3v, $pid3v] = fixture('v2', 157000, 844);
$r = post('v2', 'AUDIT84-X-V2', $amt3, $VALID_T, sprintf($VALID_X, $fmt($amt3)));
$xLogV = (int)logRow('v2', 'AUDIT84-X-V2')['id'];
$chk = checkerCli('v2', 'AUDIT84-BUKTI-X-SAMA', $amt3, 'a84fin_wg_iso', $auditLog);
ck('C4-3d checker receipt sama di billing lain BLOCK exit3',
    ($chk['decision'] ?? '') === 'BLOCK_OTHER_DB' && ($chk['_rc'] ?? 0) === 3,
    json_encode($chk));
$rel = releaseCli('v2', $xLogV, $pid3v, $pel3v, 'AUDIT84-BUKTI-X-SAMA',
    'a84fin_wg_iso', $auditLog);
ck('C4-3e release kedua receipt sama ditolak nol kredit ganda',
    empty($rel['applied']) && ($rel['cross_decision'] ?? '') === 'BLOCK_OTHER_DB'
    && zeroFin('v2', $pel3v, $pid3v)
    && fin('wg', $pel3, $pid3)['pemasukan'] === 1, json_encode($rel));
$chk = checkerCli('wg', 'AUDIT84-BUKTI-TANPA-DB', $amt3, '');
ck('C4-3f checker tanpa other-db BLOCK fail-closed',
    ($chk['decision'] ?? '') === 'BLOCK_UNVERIFIABLE' && ($chk['_rc'] ?? 0) === 3);

// C4-4 receipt sah billing lain diselesaikan tepat sekali
$amt4 = 168000 + (int)ceil(168000 * 0.007) + 845;
$r = post('wg', 'AUDIT84-Y-WG', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
[$pel4v, $pid4v] = fixture('v2', 168000, 845);
$rV = post('v2', 'AUDIT84-Y-V2', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
$yLogV = (int)logRow('v2', 'AUDIT84-Y-V2')['id'];
$rel = releaseCli('v2', $yLogV, $pid4v, $pel4v, 'AUDIT84-BUKTI-Y-SAH',
    'a84fin_wg_iso', $auditLog);
ck('C4-4a route-hold WG, kandidat v2: release v2 tepat sekali',
    !empty($r[1]['match']['route_hold']) && !empty($rel['applied'])
    && fin('v2', $pel4v, $pid4v)['pemasukan'] === 1, json_encode($rel));
[$pel4, $pid4] = fixture('wg', 168000, 845);
$r = post('wg', 'AUDIT84-Y-WG', $amt4, $VALID_T, sprintf($VALID_X, $fmt($amt4)));
$yLogW = (int)logRow('wg', 'AUDIT84-Y-WG')['id'];
$rel = releaseCli('wg', $yLogW, $pid4, $pel4, 'AUDIT84-BUKTI-Y-SAH',
    'a84fin_v2_iso', $auditLog);
ck('C4-4b sesudah v2 lunas, release WG receipt sama BLOCK nol ganda',
    empty($rel['applied']) && zeroFin('wg', $pel4, $pid4)
    && fin('v2', $pel4v, $pid4v)['pemasukan'] === 1, json_encode($rel));
$auditBody = is_file($auditLog) ? (string)file_get_contents($auditLog) : '';
ck('C4-4c audit log lintas DB tertulis hash saja tanpa bukti mentah',
    substr_count($auditBody, 'ALLOW_OPERATOR_SINGLE') >= 2
    && substr_count($auditBody, 'BLOCK_OTHER_DB') >= 2
    && strpos($auditBody, 'AUDIT84-BUKTI') === false);

// C4-5 web route-hold ditolak CLI-only
$amt5 = 179000 + (int)ceil(179000 * 0.007) + 846;
$r = post('wg', 'AUDIT84-WEB-HOLD', $amt5, $VALID_T, sprintf($VALID_X, $fmt($amt5)));
[$pel5, $pid5] = fixture('wg', 179000, 846);
$webLog = (int)logRow('wg', 'AUDIT84-WEB-HOLD')['id'];
[$c, $j] = webRematch($webLog, $pid5, 'AUDIT84-BUKTI-WEB-HOLD');
ck('C4-5 web release route-hold 409 CLI-only nol kredit',
    $c === 409 && ($j['error'] ?? '') === 'cross_billing_cli_only'
    && zeroFin('wg', $pel5, $pid5), "http=$c " . json_encode($j));

// C5-2 EXPIRED berkode karantina + release tepat sekali
[$pel6, $pid6, $amt6] = fixture('wg', 190000, 847, 'EXPIRED');
try { $dbW->query("UPDATE payment SET expired_at = UTC_TIMESTAMP() - INTERVAL 1 DAY, merchant_id_snapshot = 'AUDIT84-MERCHANT', retention_days_snapshot = 30, retention_deadline_utc = UTC_TIMESTAMP() + INTERVAL 29 DAY WHERE id=$pid6"); } catch (Throwable $e) {}
$r = post('wg', 'AUDIT84-EXPIRED', $amt6, $VALID_T, sprintf($VALID_X, $fmt($amt6)));
$row6 = logRow('wg', 'AUDIT84-EXPIRED');
$rel = $row6 ? releaseCli('wg', (int)$row6['id'], $pid6, $pel6, 'AUDIT84-BUKTI-EXP', 'a84fin_v2_iso', $auditLog) : [];
ck('C5-2 EXPIRED 1 kandidat karantina lalu release tepat sekali',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $row6 && (int)$row6['matched_id_payment'] === $pid6
    && !empty($rel['applied']) && fin('wg', $pel6, $pid6)['pemasukan'] === 1,
    json_encode($r[1]) . ' row=' . json_encode($row6));

// C5-3 rollback baseline audit80: antrean lestari, ingress
// baru TIDAK aman (tanpa route-hold) sehingga jeda wajib.
$wgTree = $instances['wg']['tree'];
$rbNotify = "$rollbackDir/notify.php.patched";
$rbContain = "$rollbackDir/containment_b.php.patched";
ck('C5-3a berkas rollback audit80 tersedia hash baseline',
    is_file($rbNotify) && is_file($rbContain)
    && hash_file('sha256', $rbNotify) === '6e4682a853098f232309e1759f2be409fbf2dd77e763d79bf9476fdfe2eacebf'
    && hash_file('sha256', $rbContain) === 'b73d71ff2a91072a7fb3ab01de4a3a2d87675853d0200372f16c30eb0d714dc5');
$rbBody = is_file($rbNotify) ? (string)file_get_contents($rbNotify) : '';
ck('C5-3b notify audit80 tanpa route-hold/jeda: ingress baru wajib tetap jeda',
    strpos($rbBody, 'route-hold') === false
    && strpos($rbBody, 'LEGACY_PAUSE') === false);
function restartWg() {
    global $procs, $instances, $isoRoot;
    proc_terminate($procs[0]); proc_close($procs[0]);
    $log = "$isoRoot/wg-server.log";
    $procs[0] = proc_open(['php', '-d', 'session.save_path=' . $isoRoot,
        '-d', 'opcache.enable=0', '-S', '127.0.0.1:18284',
        '-t', $instances['wg']['tree']],
        [['pipe','r'], ['file',$log,'a'], ['file',$log,'a']], $pipes);
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', 18284, $e, $es, 0.2);
        if ($s) { fclose($s); break; } usleep(100000);
    }
}
sh('cp ' . escapeshellarg("$wgTree/paylist/notify.php") . ' ' . escapeshellarg("$isoRoot/notify.candidate")
    . ' && cp ' . escapeshellarg("$wgTree/paylist/containment_b.php") . ' ' . escapeshellarg("$isoRoot/containment.candidate")
    . ' && cp ' . escapeshellarg($rbNotify) . ' ' . escapeshellarg("$wgTree/paylist/notify.php")
    . ' && cp ' . escapeshellarg($rbContain) . ' ' . escapeshellarg("$wgTree/paylist/containment_b.php"));
restartWg();
$r = post('wg', 'AUDIT84-WEB-HOLD', $amt5, $VALID_T, sprintf($VALID_X, $fmt($amt5)));
$rowRb = logRow('wg', 'AUDIT84-WEB-HOLD');
ck('C5-3c rollback audit80: duplikat route-hold ack ambiguous lestari nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $rowRb && $rowRb['match_status'] === 'ambiguous'
    && $rowRb['applied_at'] === null && zeroFin('wg', $pel5, $pid5),
    json_encode($r[1]));
$r = post('wg', 'AUDIT84-HB', null, '', '', 'heartbeat');
ck('C5-3d rollback audit80: heartbeat duplikat logged',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'logged');
sh('cp ' . escapeshellarg("$isoRoot/notify.candidate") . ' ' . escapeshellarg("$wgTree/paylist/notify.php")
    . ' && cp ' . escapeshellarg("$isoRoot/containment.candidate") . ' ' . escapeshellarg("$wgTree/paylist/containment_b.php"));
restartWg();
$r = post('wg', 'AUDIT84-WEB-HOLD', $amt5, $VALID_T, sprintf($VALID_X, $fmt($amt5)));
$rowBack = logRow('wg', 'AUDIT84-WEB-HOLD');
ck('C5-3e kandidat dipasang lagi: route-hold menilai ulang terikat nol kredit',
    ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $rowBack && (int)$rowBack['matched_id_payment'] === $pid5
    && zeroFin('wg', $pel5, $pid5), json_encode($r[1]));

// UI antrean label LEGACY-PAUSE/ROUTE-HOLD render SAPI
[$c, $j, $html] = httpRaw(18284, '/payment/index.php?paylist_page=1', '',
    ["Cookie: PHPSESSID=a84c45sess\r\n"], 'GET');
// httpRaw memotong body; ambil ulang penuh via file_get_contents konteks
$ctx = stream_context_create(['http' => ['header' => "Cookie: PHPSESSID=a84c45sess\r\n",
    'timeout' => 15, 'ignore_errors' => true]]);
$htmlFull = (string)@file_get_contents('http://127.0.0.1:18284/payment/index.php?paylist_page=1', false, $ctx);
ck('C5-4 UI antrean render label ROUTE-HOLD/LEGACY-PAUSE + paid_at',
    strpos($htmlFull, 'ROUTE-HOLD') !== false
    && strpos($htmlFull, 'LEGACY-PAUSE') !== false
    && strpos($htmlFull, 'paid_at') !== false,
    'len=' . strlen($htmlFull));

foreach (['wg', 'v2'] as $n)
    ck("Z $n 918/919/920 lestari",
        qn($instances[$n]['conn'], "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);

foreach ($procs as $p) proc_terminate($p);
foreach ($procs as $p) proc_close($p);
foreach ($instances as $name => $cfg) {
    $admin->select_db($cfg['db']);
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    $ex = $admin->query("SHOW TABLES");
    while ($ex && ($row = $ex->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row[0]}`");
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
    ck("cleanup tabel DB iso $name kosong",
        qn($admin, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='{$cfg['db']}'") === 0);
}
sh('rm -rf ' . escapeshellarg($isoRoot));
ck('cleanup tree iso terhapus', !file_exists($isoRoot));
echo "TOTAL AUDIT84-C45 PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
