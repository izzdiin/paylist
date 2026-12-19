<?php
// Audit83 INTEGRASI B1-B3 (tree gabungan B1-B5) — harness HTTP SAPI + CLI TERISOLASI (staging/sintetis).
// B1 provider eksplisit semua jalur release + receipt ternormalisasi
// unik + tuple atomik; B2 Dudin manual-credit/payment eligible;
// B3 injeksi kegagalan aktif saat manual release + response-loss,
// recovery tepat sekali. Jalankan DI DALAM container
// warganet-staging (laptopgrt2) via run-audit83-b13.sh:
//   php audit83-b13-harness.php [srcHtml=/tmp/a83int-fix-html]
// Isolasi: tree salinan /tmp/a85-b13-iso, DB sintetis a85_wg_iso
// (skema klon staging tanpa data), php -S 127.0.0.1:18283.
// Produksi tidak disentuh; tidak ada POST pembayaran nyata.
error_reporting(E_ALL & ~E_DEPRECATED);
$src = $argv[1] ?? '/tmp/a83int-fix-html';
echo "AUDIT83-B13 src=$src waktu=" . date('c') . "\n";
require $src . '/db_config.php';
foreach (['DB_HOST','DB_USERNAME','DB_PASSWORD','DB_NAME'] as $c) if (!defined($c)) { echo "ABORT konstanta $c tidak ada\n"; exit(2); }
if (stripos(DB_NAME, 'staging') === false) { echo "ABORT DB sumber bukan staging\n"; exit(2); }
$admin = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD);
if ($admin->connect_error) { echo "ABORT koneksi admin\n"; exit(2); }
$admin->query("SET @paylist_writer_version = 2");
$pass = 0; $fail = 0; $procs = [];
function ck($l, $c, $extra = '') { global $pass, $fail; if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function sh($cmd) { exec($cmd . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; }

// --- Iso: DB skema-klon + tree salinan ---
$isoRoot = '/tmp/a85-b13-iso'; $dbn = 'a85_wg_iso'; $port = 18283;
sh('rm -rf ' . escapeshellarg($isoRoot));

// Audit85 adaptasi: config otoritas release tetap di luar
// webroot iso (pin DB a85_*_iso + aktor terdaftar bertugas +
// lock/audit bersama). Tanpa argumen cross caller-supplied.
sh('mkdir -p ' . escapeshellarg($isoRoot));
$a85sid = (int)$admin->query('SELECT @@server_id AS sid')->fetch_assoc()['sid'];
$a85hn = (string)$admin->query('SELECT @@hostname AS hn')->fetch_assoc()['hn'];
$a85cfg = ['version'=>1,'release_enabled'=>true,'shared_filesystem'=>true,
 'lock_path'=>$isoRoot.'/release.lock','audit_log_path'=>$isoRoot.'/cross-audit.jsonl',
 'lock_timeout_seconds'=>30,
 'actors'=>['operator'=>'a83-operator','backup'=>'audit85-backup'],'active_role'=>'operator',
 'billings'=>[
  'wg'=>['schema'=>'a85_wg_iso','server_id'=>$a85sid,'hostname'=>$a85hn,'other'=>'v2',
    'ro'=>['host'=>DB_HOST,'port'=>3306,'user'=>DB_USERNAME,'password'=>DB_PASSWORD]],
  'v2'=>['schema'=>'a85_v2_iso','server_id'=>$a85sid,'hostname'=>$a85hn,'other'=>'wg',
    'ro'=>['host'=>DB_HOST,'port'=>3306,'user'=>DB_USERNAME,'password'=>DB_PASSWORD]]]];
file_put_contents($isoRoot.'/paylist-release-authority.json', json_encode($a85cfg));
chmod($isoRoot.'/paylist-release-authority.json', 0600);
$secret = 'AUDIT83-fixture-b13-secret';
$tables = [];
$r = $admin->query("SHOW TABLES FROM `" . DB_NAME . "`");
while ($row = $r->fetch_array()) $tables[] = $row[0];
try { $admin->query("CREATE DATABASE IF NOT EXISTS `$dbn`"); } catch (Throwable $e) {}
if (!$admin->select_db($dbn)) { echo "ABORT DB iso $dbn tidak ada/tidak tergrant (jalankan via run-audit83-b13.sh)\n"; exit(2); }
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
// Audit84 integrasi: DB billing lain iso (kosong, skema klon)
// agar gerbang cross-db C4 pada releaseCli teruji apa adanya.
try { $admin->query("CREATE DATABASE IF NOT EXISTS `a85_v2_iso`"); } catch (Throwable $e) {}
if ($admin->select_db('a85_v2_iso')) {
    $admin->query("SET FOREIGN_KEY_CHECKS=0");
    $ex2 = $admin->query("SHOW TABLES");
    while ($ex2 && ($row2 = $ex2->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row2[0]}`");
    foreach ($tables as $t) {
        $cr2 = $admin->query("SHOW CREATE TABLE `" . DB_NAME . "`.`$t`");
        $row2 = $cr2 ? $cr2->fetch_assoc() : null;
        $ddl2 = $row2['Create Table'] ?? ($row2['Create View'] ?? null);
        if ($ddl2 === null) continue;
        $ddl2 = preg_replace('/^CREATE TABLE/', 'CREATE TABLE IF NOT EXISTS', $ddl2);
        $admin->query($ddl2);
    }
    $admin->query("SET FOREIGN_KEY_CHECKS=1");
    $admin->select_db($dbn);
}
$tree = "$isoRoot/wg";
sh('mkdir -p ' . escapeshellarg("$tree/paylist") . ' ' . escapeshellarg("$tree/payment"));
sh('cp -a ' . escapeshellarg("$src/paylist/.") . ' ' . escapeshellarg("$tree/paylist/"));
foreach (['kode_unik_alloc.php', 'routeros_api.class.php'] as $f)
    if (file_exists("$src/payment/$f")) sh('cp -a ' . escapeshellarg("$src/payment/$f") . ' ' . escapeshellarg("$tree/payment/$f"));
sh('rm -f ' . escapeshellarg("$tree/paylist/C2_FENCE"));
$cfgPhp = "<?php\ndate_default_timezone_set('Asia/Jakarta');\n"
    . "define('DB_HOST', " . var_export(DB_HOST, true) . ");\n"
    . "define('DB_USERNAME', " . var_export(DB_USERNAME, true) . ");\n"
    . "define('DB_PASSWORD', " . var_export(DB_PASSWORD, true) . ");\n"
    . "define('DB_NAME', " . var_export($dbn, true) . ");\n"
    . "\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);\n"
    . "if (\$conn->connect_error) { die('db iso gagal'); }\n";
file_put_contents("$tree/db_config.php", $cfgPhp); chmod("$tree/db_config.php", 0600);
// Endpoint seed sesi HANYA di tree iso (bukan tree final).
file_put_contents("$tree/a83-session.php", "<?php session_start(); \$_SESSION['username']='a83-operator'; \$_SESSION['csrf_token']='a83-csrf-token'; echo json_encode(['ok'=>true]);");
$db = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, $dbn);
$db->query("SET @paylist_writer_version = 2");
$db->query("INSERT INTO paylist_config (secret_hash) VALUES ('" . hash('sha256', $secret) . "')");
foreach ([918, 919, 920] as $id)
    $db->query("INSERT INTO paylist_log (id,device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ($id,'AUDIT83','synthetic',NULL,'','',NULL,'AUDIT83-SEED-$id','logged','{}')");
// User operator iso (kolom NOT NULL tanpa default diisi generik).
$cols = []; $cr = $db->query("SHOW COLUMNS FROM users");
while ($cr && ($row = $cr->fetch_assoc())) $cols[] = $row;
$vals = ['username' => 'a83-operator', 'role' => 'administrator'];
foreach ($cols as $c) {
    if (isset($vals[$c['Field']]) || $c['Null'] === 'YES' || $c['Default'] !== null || stripos((string)$c['Extra'], 'auto_increment') !== false) continue;
    $vals[$c['Field']] = preg_match('/int|decimal|float|double/', (string)$c['Type']) ? 0 : '';
}
$names = implode(',', array_keys($vals));
$ph = implode(',', array_fill(0, count($vals), '?'));
$st = $db->prepare("INSERT INTO users ($names) VALUES ($ph)");
$types = ''; $args = [];
foreach ($vals as $v) { $types .= is_int($v) ? 'i' : 's'; $args[] = $v; }
$st->bind_param($types, ...$args); $st->execute(); $st->close();
echo "iso db=$dbn tree=$tree tabel=" . qn($db, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='$dbn'") . " user_operator=" . qn($db, "SELECT COUNT(*) n FROM users WHERE username='a83-operator' AND role='administrator'") . "\n";
try { $db->query("INSERT INTO poin_status (status_pembayaran,poin) VALUES ('UNPAID',10),('PAID',0),('ISOLIR',5)"); } catch (Throwable $e) { echo "WARN poin_status: " . $e->getMessage() . "\n"; }
[$rc, $man] = sh('cd ' . escapeshellarg($tree) . ' && sha256sum paylist/containment_b.php paylist/containment_release.php paylist/first_delivery_guard.php paylist/notify.php paylist/paylist_apply.php paylist/paylist_match.php paylist/paylist_rematch.php payment/index.php');
echo "manifest-iso:\n$man\n";
foreach (['paylist/containment_b.php','paylist/containment_release.php','paylist/first_delivery_guard.php','paylist/notify.php','paylist/paylist_apply.php','paylist/paylist_match.php','paylist/paylist_rematch.php','payment/index.php'] as $f) {
    [$lrc, $lout] = sh('php -l ' . escapeshellarg("$src/$f"));
    ck("php -l $f", $lrc === 0, trim($lout));
}

// --- Server SAPI ---
$log = "$isoRoot/server.log";
$p = proc_open(['php', '-S', '127.0.0.1:' . $port, '-t', $tree], [['pipe','r'],['file',$log,'a'],['file',$log,'a']], $pipes);
$procs[] = $p;
$ok = false;
for ($i = 0; $i < 50; $i++) { $s = @fsockopen('127.0.0.1', $port, $e, $es, 0.2); if ($s) { fclose($s); $ok = true; break; } usleep(100000); }
ck("server SAPI :$port hidup", $ok);

function httpRaw($path, $body, $headers, $method = 'POST', $drop = false) {
    global $port;
    $req = "$method $path HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n";
    foreach ($headers as $h) $req .= $h . "\r\n";
    $req .= "\r\n" . $body;
    $s = fsockopen('127.0.0.1', $port, $e, $es, 5);
    if (!$s) return [0, null, 'connect gagal', ''];
    fwrite($s, $req);
    if ($drop) { usleep(1500000); fclose($s); return [0, null, 'response-loss', '']; }
    $raw = ''; stream_set_timeout($s, 15);
    while (!feof($s)) { $chunk = fread($s, 8192); if ($chunk === false || $chunk === '') break; $raw .= $chunk; }
    fclose($s);
    $code = 0; if (preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m)) $code = (int)$m[1];
    $pos = strpos($raw, "\r\n\r\n");
    $head = $pos === false ? '' : substr($raw, 0, $pos);
    $b = $pos === false ? '' : substr($raw, $pos + 4);
    return [$code, json_decode($b, true), substr($b, 0, 400), $head];
}
function notifyPost($dedupe, $amount, $title, $text) {
    global $secret;
    return httpRaw('/paylist/notify.php', json_encode([
        'type' => 'payment', 'device' => 'AUDIT83', 'pkg' => 'com.gojek.gopaymerchant',
        'dedupe_key' => $dedupe, 'title' => $title, 'text' => $text,
        'amount' => $amount, 'notif_time' => '2026-12-17 22:00:00',
    ]), ['Content-Type: application/json', "X-QRIS-Secret: $secret"]);
}
// Sesi operator HTTP (cookie dari seed iso).
$r = httpRaw('/a83-session.php', '', [], 'GET');
preg_match('/PHPSESSID=([^;]+)/', $r[3], $mm);
$cookie = 'PHPSESSID=' . ($mm[1] ?? '');
ck('sesi operator HTTP terbentuk', ($mm[1] ?? '') !== '', 'http=' . $r[0]);
function releaseHttp($action, $logId, $pid, $bukti, $provider, $paidAt, $drop = false) {
    global $cookie;
    $fields = ['action' => $action, 'log_id' => $logId, 'payment_id' => $pid, 'bukti' => $bukti, 'csrf_token' => 'a83-csrf-token'];
    if ($provider !== null) $fields['provider'] = $provider;
    if ($paidAt !== null) $fields['paid_at'] = $paidAt;
    return httpRaw('/paylist/paylist_rematch.php', http_build_query($fields),
        ['Content-Type: application/x-www-form-urlencoded', "Cookie: $cookie"], 'POST', $drop);
}
function releaseCli($logId, $pid, $actor, $bukti, $paidAt, $pel, $provider) {
    global $tree;
    $cmd = 'php ' . escapeshellarg("$tree/paylist/containment_release.php")
        . ' --log=' . (int)$logId . ' --payment=' . (int)$pid
        . ' --actor=' . escapeshellarg($actor) . ' --evidence=' . escapeshellarg($bukti)
        . ' --paid-at=' . escapeshellarg($paidAt) . ' --target=' . escapeshellarg((string)$pel);
    if ($provider !== null) $cmd .= ' --provider=' . escapeshellarg($provider);
    [$rc, $out] = sh($cmd);
    $j = json_decode(trim($out), true);
    return [$rc, is_array($j) ? $j : ['ok' => false, 'applied' => false, 'note' => 'cli rc=' . $rc . ' out=' . substr($out, 0, 250)]];
}
$pelSeq = 999999830;
function fixture($base, $kode, $status = 'UNPAID') {
    global $db, $pelSeq;
    $pel = ++$pelSeq;
    $amount = $base + (int)ceil($base * 0.007) + $kode;
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT83 Test','AUDIT83-Profile','audit83-$pel@example.invalid','6280000000003','audit83-$pel',$base,CURDATE(),'AUDIT83-fixture',0,'UNPAID',7,'AUDIT83-FAKE','5')");
    $idtrx = 'AUDIT83-' . $pel;
    $exp = $status === 'EXPIRED' ? "'" . gmdate('Y-m-d H:i:s', time() - 86400) . "'" : 'NULL';
    $deadline = $status === 'EXPIRED' ? "'" . gmdate('Y-m-d H:i:s', time() + 29 * 86400) . "'" : 'NULL';
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu,expired_at,merchant_id_snapshot,retention_deadline_utc) VALUES ('$idtrx',$pel,'AUDIT83 Test','AUDIT83-Profile',$base,'$status',$kode,'2026-12-01 00:00:00',$exp,'__default__',$deadline)");
    $pid = (int)$db->insert_id;
    try { $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amount,'alloc','2026-12-01 00:00:00')"); } catch (Throwable $e) {}
    return [$pel, $pid, $amount];
}
function fin($pel, $pid) {
    global $db;
    $p = q1($db, "SELECT status FROM payment WHERE id=$pid");
    $c = q1($db, "SELECT poin,masa_aktif,status_pembayaran FROM pelanggan WHERE id_pelanggan=$pel");
    $out = 0;
    foreach (['paylist_effect_outbox','paylist_alert_outbox'] as $t) $out += qn($db, "SELECT COUNT(*) n FROM $t");
    return ['pay_status' => $p['status'] ?? '?', 'pemasukan' => qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE id_pelanggan=$pel"),
        'poin' => (int)($c['poin'] ?? -1), 'masa' => (int)($c['masa_aktif'] ?? -1), 'outbox' => $out];
}
function logRow($dedupe) {
    global $db;
    $st = $db->prepare("SELECT id,match_status,matched_id_payment,matched_id_pelanggan,applied_at,apply_note,amount FROM paylist_log WHERE dedupe_key=?");
    $st->bind_param('s', $dedupe); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close(); return $row;
}
function bindCount($logId) {
    global $db;
    return [qn($db, "SELECT COUNT(*) n FROM paylist_evidence_bindings WHERE log_id=" . (int)$logId),
            qn($db, "SELECT COUNT(*) n FROM paylist_manual_releases WHERE log_id=" . (int)$logId)];
}
$VALID_T = 'GoPay Merchant';
$fmt = fn($a) => number_format($a, 0, ',', '.');
$paidAt = date('Y-m-d H:i:s', time() - 180);
$paidAt2 = date('Y-m-d H:i:s', time() - 120);

// ================= B1 =================
[$pel, $pid, $amt] = fixture(124000, 781);
$r = notifyPost('A83-B1-VALID', $amt, $VALID_T, 'Rp' . $fmt($amt) . ' di Intermedia Network Solution.');
$row = logRow('A83-B1-VALID'); $f0 = fin($pel, $pid); $lid = (int)$row['id'];
echo 'B1 notify resp=' . json_encode($r[1]) . ' log=' . json_encode($row) . "\n";
ck('B1 notify 1 kandidat karantina durabel persis (HTTP+state)', $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $row['match_status'] === 'ambiguous' && (int)$row['matched_id_payment'] === $pid && $row['applied_at'] === null
    && strpos((string)$row['apply_note'], 'audit82 karantina first-delivery:') === 0
    && $f0['pay_status'] === 'UNPAID' && $f0['pemasukan'] === 0 && $f0['poin'] === 7 && $f0['masa'] === 5);
$denyCli = [
    ['tanpa provider', null, 'A83-REF-0001', $paidAt, 'a83-operator'],
    ['provider invalid', 'bank', 'A83-REF-0001', $paidAt, 'a83-operator'],
    ['bukti kosong', 'gopay', '', $paidAt, 'a83-operator'],
    ['bukti terpencar', 'gopay', '1234 5678 9012', $paidAt, 'a83-operator'],
    ['bukti ambigu 2 nomor', 'gopay', '1111222233334444 5555666677778888', $paidAt, 'a83-operator'],
    ['bukti terlalu pendek', 'gopay', 'abc12', $paidAt, 'a83-operator'],
    ['paid_at kosong', 'gopay', 'A83-REF-0001', '', 'a83-operator'],
    ['paid_at invalid', 'gopay', 'A83-REF-0001', '17-12-2026 20:00', 'a83-operator'],
    ['paid_at masa depan', 'gopay', 'A83-REF-0001', date('Y-m-d H:i:s', time() + 86400), 'a83-operator'],
    ['aktor kosong', 'gopay', 'A83-REF-0001', $paidAt, ''],
];
foreach ($denyCli as [$label, $prov, $ev, $pa, $actor]) {
    [$rc, $j] = releaseCli($lid, $pid, $actor, $ev, $pa, $pel, $prov);
    $row2 = logRow('A83-B1-VALID');
    ck("B1 CLI release $label ditolak nol efek", $rc === 1 && empty($j['ok']) && empty($j['applied'])
        && fin($pel, $pid) === $f0 && $row2['match_status'] === 'ambiguous' && $row2['applied_at'] === null
        && bindCount($lid) === [0, 0], json_encode($j));
}
$r = releaseHttp('manual-release', $lid, $pid, 'A83-REF-0001', null, $paidAt);
ck('B1 HTTP release tanpa provider 400 provider_required nol efek', $r[0] === 400 && ($r[1]['error'] ?? '') === 'provider_required' && fin($pel, $pid) === $f0 && bindCount($lid) === [0, 0], $r[2]);
$r = releaseHttp('manual-release', $lid, $pid, 'A83-REF-0001', 'gopay', null);
ck('B1 HTTP release tanpa paid_at 400 paid_at_required nol efek', $r[0] === 400 && ($r[1]['error'] ?? '') === 'paid_at_required' && fin($pel, $pid) === $f0 && bindCount($lid) === [0, 0], $r[2]);
$r = releaseHttp('forcematch', $lid, $pid, 'A83-REF-0001', 'bank', $paidAt);
ck('B1 HTTP force provider invalid 400 nol efek', $r[0] === 400 && ($r[1]['error'] ?? '') === 'provider_required' && fin($pel, $pid) === $f0, $r[2]);
// Release benar via CLI (provider huruf besar ternormalisasi).
[$rc, $j] = releaseCli($lid, $pid, 'a83-operator', 'A83-REF-0001', $paidAt, $pel, 'GoPay');
$f = fin($pel, $pid); $row = logRow('A83-B1-VALID');
$bind = q1($db, "SELECT evidence_key,log_id,target_id,bound_by FROM paylist_evidence_bindings WHERE log_id=$lid");
$rel = q1($db, "SELECT account,payment_id,evidence_key,bound_by,provider,amount,action,consumed_at,idtrx FROM paylist_manual_releases WHERE log_id=$lid");
echo 'B1 release cli=' . json_encode($j) . ' fin=' . json_encode($f) . ' bind=' . json_encode($bind) . ' rel=' . json_encode($rel) . ' note=' . $row['apply_note'] . "\n";
ck('B1 CLI release tuple lengkap tepat sekali', $rc === 0 && !empty($j['ok']) && !empty($j['applied'])
    && $f['pay_status'] === 'PAID' && $f['pemasukan'] === 1 && $f['masa'] === 35 && $f['poin'] === 17);
ck('B1 ikatan atomik invoice/nominal/paidAt/aktor/provider/receipt', $bind && $bind['evidence_key'] === 'a83ref0001'
    && (int)$bind['target_id'] === $pid && $bind['bound_by'] === 'a83-operator'
    && $rel && $rel['account'] === 'warganet' && (int)$rel['payment_id'] === $pid && $rel['evidence_key'] === 'a83ref0001'
    && $rel['bound_by'] === 'a83-operator' && $rel['provider'] === 'gopay' && (int)$rel['amount'] === $amt
    && $rel['consumed_at'] !== null && strpos((string)$row['apply_note'], 'paid_at=' . $paidAt) !== false
    && strpos((string)$row['apply_note'], 'provider=gopay') !== false
    && strpos((string)$row['apply_note'], 'bukti_sha256=' . hash('sha256', 'a83ref0001')) !== false);
[$rc, $j] = releaseCli($lid, $pid, 'a83-operator', 'A83-REF-0001', $paidAt, $pel, 'gopay');
ck('B1 retry tuple sama idempoten nol kredit kedua', $rc === 0 && !empty($j['ok']) && fin($pel, $pid)['pemasukan'] === 1, json_encode($j));
foreach ([['paid_at beda', 'a83-operator', 'A83-REF-0001', $paidAt2, 'gopay'],
          ['aktor beda', 'a83-lain', 'A83-REF-0001', $paidAt, 'gopay'],
          ['bukti beda', 'a83-operator', 'A83-REF-9999', $paidAt, 'gopay'],
          ['provider beda', 'a83-operator', 'A83-REF-0001', $paidAt, 'lainnya']] as [$label, $actor, $ev, $pa, $prov]) {
    [$rc, $j] = releaseCli($lid, $pid, $actor, $ev, $pa, $pel, $prov);
    ck("B1 retry $label ditolak nol kredit kedua", $rc === 1 && empty($j['ok']) && fin($pel, $pid)['pemasukan'] === 1, json_encode($j));
}
// Competing release receipt sama (varian tanda baca/kapital) invoice beda.
[$pel2, $pid2, $amt2] = fixture(131000, 782);
$r = notifyPost('A83-B1-COMPETE', $amt2, $VALID_T, 'Rp' . $fmt($amt2) . ' di Intermedia Network Solution.');
$row2 = logRow('A83-B1-COMPETE'); $f20 = fin($pel2, $pid2);
[$rc, $j] = releaseCli((int)$row2['id'], $pid2, 'a83-operator', 'a83 ref 0001', $paidAt, $pel2, 'lainnya');
ck('B1 competing CLI receipt sama ternormalisasi invoice beda ditolak nol kredit', $rc === 1 && empty($j['ok'])
    && fin($pel2, $pid2) === $f20 && logRow('A83-B1-COMPETE')['applied_at'] === null, json_encode($j));
$r = releaseHttp('manual-release', (int)$row2['id'], $pid2, 'A83-REF-0001', 'gopay', $paidAt);
ck('B1 competing HTTP receipt sama invoice beda ditolak nol kredit', $r[0] === 200 && empty($r[1]['ok']) && empty($r[1]['applied'])
    && fin($pel2, $pid2) === $f20, $r[2]);
// Receipt digit lintas provider: shopeepay lalu gopay digit sama.
[$pel3, $pid3, $amt3] = fixture(142000, 783);
notifyPost('A83-B1-DIGIT1', $amt3, $VALID_T, 'Rp' . $fmt($amt3) . ' di Intermedia Network Solution.');
$row3 = logRow('A83-B1-DIGIT1');
[$rc, $j] = releaseCli((int)$row3['id'], $pid3, 'a83-operator', '9999888877776666', $paidAt, $pel3, 'shopeepay');
ck('B1 release digit shopeepay tepat sekali', $rc === 0 && !empty($j['applied']) && fin($pel3, $pid3)['pemasukan'] === 1, json_encode($j));
[$pel4, $pid4, $amt4] = fixture(153000, 784);
notifyPost('A83-B1-DIGIT2', $amt4, $VALID_T, 'Rp' . $fmt($amt4) . ' di Intermedia Network Solution.');
$row4 = logRow('A83-B1-DIGIT2'); $f40 = fin($pel4, $pid4);
[$rc, $j] = releaseCli((int)$row4['id'], $pid4, 'a83-operator', '9999888877776666', $paidAt, $pel4, 'gopay');
ck('B1 receipt digit sama lintas provider ditolak nol kredit kedua', $rc === 1 && empty($j['ok']) && fin($pel4, $pid4) === $f40, json_encode($j));


// B1 jalur web force-match + resolve tuple lengkap tepat sekali.
[$pelG, $pidG, $amtG] = fixture(158000, 791);
notifyPost('A83-B1-FORCE', $amtG, $VALID_T, 'Rp' . $fmt($amtG) . ' di Intermedia Network Solution.');
$rowG = logRow('A83-B1-FORCE');
$r = releaseHttp('forcematch', (int)$rowG['id'], $pidG, 'A83-FORCE-0001', 'gopay', null);
ck('B1 HTTP force tanpa paid_at 400 nol efek', $r[0] === 400 && ($r[1]['error'] ?? '') === 'paid_at_required' && fin($pelG, $pidG)['pemasukan'] === 0, $r[2]);
$r = releaseHttp('forcematch', (int)$rowG['id'], $pidG, 'A83-FORCE-0001', 'gopay', $paidAt);
ck('B1 HTTP force-match tuple lengkap tepat sekali', $r[0] === 200 && !empty($r[1]['ok']) && !empty($r[1]['applied'])
    && fin($pelG, $pidG)['pemasukan'] === 1 && fin($pelG, $pidG)['pay_status'] === 'PAID', $r[2]);
$r = releaseHttp('forcematch', (int)$rowG['id'], $pidG, 'A83-FORCE-0001', 'gopay', $paidAt);
ck('B1 HTTP force retry tuple sama idempoten nol kredit kedua', !empty($r[1]['ok']) && fin($pelG, $pidG)['pemasukan'] === 1, $r[2]);
[$pelH, $pidH, $amtH] = fixture(159500, 792);
notifyPost('A83-B1-RESOLVE', $amtH, $VALID_T, 'Rp' . $fmt($amtH) . ' di Intermedia Network Solution.');
$rowH = logRow('A83-B1-RESOLVE');
$db->query("UPDATE paylist_log SET spent_of_log_id=918 WHERE id=" . (int)$rowH['id']);
$r = releaseHttp('resolve', (int)$rowH['id'], $pidH, 'A83-RESOLVE-001', null, $paidAt);
ck('B1 HTTP resolve tanpa provider 400 nol efek', $r[0] === 400 && ($r[1]['error'] ?? '') === 'provider_required' && fin($pelH, $pidH)['pemasukan'] === 0, $r[2]);
$r = releaseHttp('resolve', (int)$rowH['id'], $pidH, 'A83-RESOLVE-001', 'gopay', $paidAt);
ck('B1 HTTP resolve tuple lengkap tepat sekali', $r[0] === 200 && !empty($r[1]['ok']) && !empty($r[1]['applied'])
    && fin($pelH, $pidH)['pemasukan'] === 1 && fin($pelH, $pidH)['pay_status'] === 'PAID', $r[2]);
$r = releaseHttp('resolve', (int)$rowH['id'], $pidH, 'A83-RESOLVE-001', 'gopay', $paidAt2);
ck('B1 HTTP resolve retry paid_at beda ditolak nol kredit kedua', empty($r[1]['ok']) && fin($pelH, $pidH)['pemasukan'] === 1, $r[2]);

// ================= B2 Dudin =================
$baseSeq = 164000;
foreach (['UNPAID', 'PENDING', 'EXPIRED'] as $status) {
    $baseSeq += 11000;
    [$pelB, $pidB, $amtB] = fixture($baseSeq, 785, $status);
    // Kredit manual sudah ada (masa/poin sudah naik), payment
    // berkode tetap eligible — persis residual Dudin.
    $db->query("UPDATE pelanggan SET status_pembayaran='PAID', masa_aktif=35, poin=17 WHERE id_pelanggan=$pelB");
    $manIdtrx = 'A83-MANUAL-' . $status;
    $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,tipe_payment) VALUES ('$manIdtrx',$pelB,'AUDIT83 Test','AUDIT83-Profile','$baseSeq',NOW(),'manual')");
    // Linkage receipt manual (bila ada): bukti manual terikat.
    $manKey = 'a83manualreceipt' . strtolower($status);
    $db->query("INSERT INTO paylist_evidence_bindings (evidence_key,log_id,target_id,action,bound_by) VALUES ('$manKey',918,$pidB,'manual','a83-manual')");
    $fB0 = fin($pelB, $pidB);
    $r = notifyPost('A83-B2-' . $status, $amtB, $VALID_T, 'Rp' . $fmt($amtB) . ' di Intermedia Network Solution.');
    $rowB = logRow('A83-B2-' . $status); $fB = fin($pelB, $pidB);
    $claims = qn($db, "SELECT COUNT(*) n FROM paylist_legacy_quarantine_claims WHERE log_id=" . (int)$rowB['id']);
    echo "B2 $status resp=" . json_encode($r[1]) . ' log=' . json_encode($rowB) . ' fin=' . json_encode($fB) . " claims=$claims\n";
    ck("B2 $status satu kandidat karantina durabel nol kredit/poin/masa kedua", $r[0] === 200
        && ($r[1]['match']['status'] ?? '') === 'ambiguous'
        && $rowB['match_status'] === 'logged' && $rowB['applied_at'] === null
        && strpos((string)$rowB['apply_note'], 'ledger manual') !== false && $claims >= 1
        && $fB === $fB0 && $fB['pemasukan'] === 1 && $fB['masa'] === 35 && $fB['poin'] === 17
        && $fB['pay_status'] === $status);
    [$rc, $j] = releaseCli((int)$rowB['id'], $pidB, 'a83-operator', 'A83-MANUAL-RECEIPT-' . $status, $paidAt, $pelB, 'gopay');
    ck("B2 $status release receipt manual yang sama ditolak nol kredit kedua", $rc === 1 && empty($j['ok'])
        && fin($pelB, $pidB) === $fB0, json_encode($j));
    [$rc, $j] = releaseCli((int)$rowB['id'], $pidB, 'a83-operator', 'A83-B2-BEDA-' . $status, $paidAt, $pelB, 'gopay');
    ck("B2 $status release already-paid (bukti beda) ditolak rekonsiliasi dulu", $rc === 1 && empty($j['ok'])
        && strpos((string)($j['note'] ?? ''), 'kredit manual') !== false && fin($pelB, $pidB) === $fB0, json_encode($j));
    $r = releaseHttp('manual-release', (int)$rowB['id'], $pidB, 'A83-B2-HTTP-' . $status, 'gopay', $paidAt);
    ck("B2 $status HTTP release already-paid ditolak nol kredit kedua", $r[0] === 200 && empty($r[1]['ok'])
        && empty($r[1]['applied']) && fin($pelB, $pidB) === $fB0, $r[2]);
}

// ================= B3 =================
// B3a injeksi aktif di ikatan bukti (transaksi binding).
[$pelC, $pidC, $amtC] = fixture(208000, 786);
notifyPost('A83-B3-BIND', $amtC, $VALID_T, 'Rp' . $fmt($amtC) . ' di Intermedia Network Solution.');
$rowC = logRow('A83-B3-BIND'); $fC0 = fin($pelC, $pidC);
$db->query("CREATE TRIGGER a83_fail_bind BEFORE INSERT ON paylist_evidence_bindings FOR EACH ROW BEGIN IF NEW.evidence_key='a83b3bind001' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a83 injected bind'; END IF; END");
$r = releaseHttp('manual-release', (int)$rowC['id'], $pidC, 'A83-B3-BIND-001', 'gopay', $paidAt);
$rowC2 = logRow('A83-B3-BIND');
echo 'B3a http=' . $r[0] . ' body=' . $r[2] . ' log=' . json_encode($rowC2) . "\n";
ck('B3a injeksi binding aktif: HTTP ok=false persis + karantina utuh nol efek', $r[0] === 200
    && empty($r[1]['ok']) && empty($r[1]['applied'])
    && $rowC2['match_status'] === 'ambiguous' && (int)$rowC2['matched_id_payment'] === $pidC
    && $rowC2['applied_at'] === null && strpos((string)$rowC2['apply_note'], 'audit82 karantina') === 0
    && fin($pelC, $pidC) === $fC0 && bindCount((int)$rowC['id']) === [0, 0]);
$db->query("DROP TRIGGER IF EXISTS a83_fail_bind");
$r = releaseHttp('manual-release', (int)$rowC['id'], $pidC, 'A83-B3-BIND-001', 'gopay', $paidAt);
$fC = fin($pelC, $pidC);
ck('B3a recovery tuple sama sesudah injeksi dicabut tepat sekali', $r[0] === 200 && !empty($r[1]['ok'])
    && !empty($r[1]['applied']) && $fC['pemasukan'] === 1 && $fC['pay_status'] === 'PAID' && $fC['masa'] === 35, $r[2]);
$r = releaseHttp('manual-release', (int)$rowC['id'], $pidC, 'A83-B3-BIND-001', 'gopay', $paidAt);
ck('B3a retry sesudah recovery idempoten nol kredit kedua', !empty($r[1]['ok']) && fin($pelC, $pidC)['pemasukan'] === 1, $r[2]);
$r = releaseHttp('manual-release', (int)$rowC['id'], $pidC, 'A83-B3-BIND-001', 'gopay', $paidAt2);
ck('B3a retry paid_at beda ditolak nol kredit kedua', empty($r[1]['ok']) && fin($pelC, $pidC)['pemasukan'] === 1, $r[2]);

// B3b injeksi aktif di pemasukan (transaksi apply/settlement).
[$pelD, $pidD, $amtD] = fixture(219000, 787);
notifyPost('A83-B3-APPLY', $amtD, $VALID_T, 'Rp' . $fmt($amtD) . ' di Intermedia Network Solution.');
$rowD = logRow('A83-B3-APPLY'); $fD0 = fin($pelD, $pidD);
$db->query("CREATE TRIGGER a83_fail_pem BEFORE INSERT ON pemasukan FOR EACH ROW BEGIN IF NEW.id_pelanggan=$pelD THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a83 injected pemasukan'; END IF; END");
$r = releaseHttp('manual-release', (int)$rowD['id'], $pidD, 'A83-B3-APPLY-001', 'gopay', $paidAt);
$rowD2 = logRow('A83-B3-APPLY');
$relD = q1($db, "SELECT consumed_at,evidence_key FROM paylist_manual_releases WHERE log_id=" . (int)$rowD['id']);
echo 'B3b http=' . $r[0] . ' body=' . $r[2] . ' log=' . json_encode($rowD2) . ' rel=' . json_encode($relD) . "\n";
ck('B3b injeksi apply aktif: HTTP ok=false persis, nol kredit/PAID/poin/masa, tuple tereservasi', $r[0] === 200
    && empty($r[1]['ok']) && empty($r[1]['applied'])
    && $rowD2['match_status'] === 'matched' && (int)$rowD2['matched_id_payment'] === $pidD
    && $rowD2['applied_at'] === null && strpos((string)$rowD2['apply_note'], 'paid_at=' . $paidAt) !== false
    && fin($pelD, $pidD) === $fD0 && $relD && $relD['consumed_at'] === null && bindCount((int)$rowD['id']) === [1, 1]);
// Receipt tereservasi tidak bisa dipakai invoice lain selagi gagal.
[$pelD2, $pidD2, $amtD2] = fixture(230000, 788);
notifyPost('A83-B3-COMPETE', $amtD2, $VALID_T, 'Rp' . $fmt($amtD2) . ' di Intermedia Network Solution.');
$rowD3 = logRow('A83-B3-COMPETE'); $fD20 = fin($pelD2, $pidD2);
[$rc, $j] = releaseCli((int)$rowD3['id'], $pidD2, 'a83-operator', 'A83-B3-APPLY-001', $paidAt, $pelD2, 'gopay');
ck('B3b receipt tereservasi competing invoice lain ditolak nol kredit', $rc === 1 && empty($j['ok']) && fin($pelD2, $pidD2) === $fD20, json_encode($j));
$db->query("DROP TRIGGER IF EXISTS a83_fail_pem");
$r = releaseHttp('manual-release', (int)$rowD['id'], $pidD, 'A83-B3-APPLY-001', 'gopay', $paidAt);
$fD = fin($pelD, $pidD);
$relD = q1($db, "SELECT consumed_at FROM paylist_manual_releases WHERE log_id=" . (int)$rowD['id']);
ck('B3b recovery tuple sama sesudah injeksi dicabut tepat sekali', $r[0] === 200 && !empty($r[1]['ok'])
    && !empty($r[1]['applied']) && $fD['pemasukan'] === 1 && $fD['pay_status'] === 'PAID'
    && $fD['masa'] === 35 && $fD['poin'] === 17 && $relD && $relD['consumed_at'] !== null, $r[2]);

// B3c response-loss / unknown commit HTTP release.
[$pelE, $pidE, $amtE] = fixture(241000, 789);
notifyPost('A83-B3-LOSS', $amtE, $VALID_T, 'Rp' . $fmt($amtE) . ' di Intermedia Network Solution.');
$rowE = logRow('A83-B3-LOSS');
$r = releaseHttp('manual-release', (int)$rowE['id'], $pidE, 'A83-B3-LOSS-001', 'gopay', $paidAt, true);
$fE = fin($pelE, $pidE); $rowE2 = logRow('A83-B3-LOSS');
echo 'B3c loss fin=' . json_encode($fE) . ' log=' . json_encode($rowE2) . "\n";
ck('B3c response-loss: commit tepat sekali (state persis)', $fE['pemasukan'] === 1 && $fE['pay_status'] === 'PAID'
    && $fE['masa'] === 35 && $rowE2['applied_at'] !== null
    && strpos((string)$rowE2['apply_note'], 'paid_at=' . $paidAt) !== false);
$r = releaseHttp('manual-release', (int)$rowE['id'], $pidE, 'A83-B3-LOSS-001', 'gopay', $paidAt);
ck('B3c retry tuple sama sesudah response-loss idempoten nol kredit kedua', $r[0] === 200 && !empty($r[1]['ok'])
    && fin($pelE, $pidE)['pemasukan'] === 1, $r[2]);
$r = releaseHttp('manual-release', (int)$rowE['id'], $pidE, 'A83-B3-LOSS-999', 'gopay', $paidAt);
ck('B3c retry bukti beda ditolak nol kredit kedua', empty($r[1]['ok']) && fin($pelE, $pidE)['pemasukan'] === 1, $r[2]);

// B3d injeksi aktif saat CLI containment release + recovery CLI.
[$pelF, $pidF, $amtF] = fixture(252000, 790);
notifyPost('A83-B3-CLI', $amtF, $VALID_T, 'Rp' . $fmt($amtF) . ' di Intermedia Network Solution.');
$rowF = logRow('A83-B3-CLI'); $fF0 = fin($pelF, $pidF);
$db->query("CREATE TRIGGER a83_fail_pem2 BEFORE INSERT ON pemasukan FOR EACH ROW BEGIN IF NEW.id_pelanggan=$pelF THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a83 injected cli'; END IF; END");
[$rc, $j] = releaseCli((int)$rowF['id'], $pidF, 'a83-operator', 'A83-B3-CLI-001', $paidAt, $pelF, 'gopay');
$rowF2 = logRow('A83-B3-CLI');
ck('B3d injeksi aktif CLI release: exit1 ok=false nol kredit tuple tereservasi', $rc === 1 && empty($j['ok'])
    && empty($j['applied']) && fin($pelF, $pidF) === $fF0
    && $rowF2['match_status'] === 'matched' && $rowF2['applied_at'] === null
    && bindCount((int)$rowF['id']) === [1, 1], json_encode($j));
$db->query("DROP TRIGGER IF EXISTS a83_fail_pem2");
[$rc, $j] = releaseCli((int)$rowF['id'], $pidF, 'a83-operator', 'A83-B3-CLI-001', $paidAt, $pelF, 'gopay');
ck('B3d recovery CLI tuple sama tepat sekali', $rc === 0 && !empty($j['ok']) && !empty($j['applied'])
    && fin($pelF, $pidF)['pemasukan'] === 1 && fin($pelF, $pidF)['pay_status'] === 'PAID', json_encode($j));


// ================= X integrasi B1 x B4/B5 =================
// X1: tuple tereservasi (apply gagal injeksi) tidak diturunkan
// duplikat notify (nominal sama maupun tak konsisten) dan tidak
// di-apply langsung; catatan tuple persis utuh; recovery tepat 1x.
[$pelX, $pidX, $amtX] = fixture(263000, 791);
notifyPost('A83-X-DUPREL', $amtX, $VALID_T, 'Rp' . $fmt($amtX) . ' di Intermedia Network Solution.');
$rowX = logRow('A83-X-DUPREL'); $fX0 = fin($pelX, $pidX);
$db->query("CREATE TRIGGER a83_fail_pemx BEFORE INSERT ON pemasukan FOR EACH ROW BEGIN IF NEW.id_pelanggan=$pelX THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='a83 injected x'; END IF; END");
[$rc, $j] = releaseCli((int)$rowX['id'], $pidX, 'a83-operator', 'A83-X-DUP-001', $paidAt, $pelX, 'gopay');
$rowX2 = logRow('A83-X-DUPREL');
ck('X1a tuple tereservasi matched release84 sesudah apply gagal', $rc === 1 && empty($j['ok'])
    && $rowX2['match_status'] === 'matched' && (int)$rowX2['matched_id_payment'] === $pidX
    && strpos((string)$rowX2['apply_note'], 'release84 containment:') === 0
    && fin($pelX, $pidX) === $fX0 && bindCount((int)$rowX['id']) === [1, 1], json_encode($j));
$r = notifyPost('A83-X-DUPREL', $amtX, $VALID_T, 'Rp' . $fmt($amtX) . ' di Intermedia Network Solution.');
$rowX3 = logRow('A83-X-DUPREL');
ck('X1b duplikat vs release tuple: ambiguous, ikatan+catatan tuple tidak diturunkan',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && $rowX3['match_status'] === 'matched' && (int)$rowX3['matched_id_payment'] === $pidX
    && $rowX3['apply_note'] === $rowX2['apply_note'] && fin($pelX, $pidX) === $fX0, $r[2]);
$r = notifyPost('A83-X-DUPREL', $amtX + 111, $VALID_T, 'Rp' . $fmt($amtX + 111) . ' di Intermedia Network Solution.');
$rowX4 = logRow('A83-X-DUPREL');
ck('X1c duplikat nominal tak konsisten vs release tuple: 500 mismatch audit84, tuple utuh nol kredit',
    $r[0] === 500
    && $rowX4['match_status'] === 'matched' && (int)$rowX4['matched_id_payment'] === $pidX
    && $rowX4['apply_note'] === $rowX2['apply_note'] && fin($pelX, $pidX) === $fX0, $r[2]);
file_put_contents("$tree/a83-apply.php", "<?php require __DIR__ . '/db_config.php'; \$db=\$conn; \$db->query(\"SET @paylist_writer_version = 2\"); require __DIR__ . '/paylist/paylist_apply.php'; echo json_encode(paylist_apply_payment(\$db, " . (int)$rowX['id'] . "));");
[$arc, $aout] = sh('php ' . escapeshellarg("$tree/a83-apply.php"));
$aj = json_decode(trim($aout), true); @unlink("$tree/a83-apply.php");
$rowX5 = logRow('A83-X-DUPREL');
ck('X1d direct apply tanpa override atas tuple tereservasi ditolak, tuple tidak diturunkan',
    empty($aj['applied']) && $rowX5['match_status'] === 'matched'
    && $rowX5['apply_note'] === $rowX2['apply_note'] && fin($pelX, $pidX) === $fX0, $aout);
$db->query("DROP TRIGGER IF EXISTS a83_fail_pemx");
[$rc, $j] = releaseCli((int)$rowX['id'], $pidX, 'a83-operator', 'A83-X-DUP-001', $paidAt, $pelX, 'gopay');
ck('X1e recovery tuple sama sesudah duplikat tepat sekali', $rc === 0 && !empty($j['ok'])
    && !empty($j['applied']) && fin($pelX, $pidX)['pemasukan'] === 1, json_encode($j));

// X2: no-rebind B5 dengan tuple B1 valid: tujuan lain ditolak
// sebelum ikatan bukti apa pun; ikatan tereservasi tepat sekali.
[$pelY, $pidY, $amtY] = fixture(274000, 792);
notifyPost('A83-X-NOREBIND', $amtY, $VALID_T, 'Rp' . $fmt($amtY) . ' di Intermedia Network Solution.');
$rowY = logRow('A83-X-NOREBIND');
[$pelY2, $pidY2] = fixture(274000, 792);
$fY0 = fin($pelY, $pidY); $fY20 = fin($pelY2, $pidY2);
[$rc, $j] = releaseCli((int)$rowY['id'], $pidY2, 'a83-operator', 'A83-X-REBIND-001', $paidAt, $pelY2, 'gopay');
ck('X2a release tuple valid ke payment lain ditolak no-rebind nol ikatan/kredit',
    $rc === 1 && empty($j['ok']) && strpos((string)($j['note'] ?? ''), 'no rebind') !== false
    && bindCount((int)$rowY['id']) === [0, 0]
    && fin($pelY, $pidY) === $fY0 && fin($pelY2, $pidY2) === $fY20, json_encode($j));
[$rc, $j] = releaseCli((int)$rowY['id'], $pidY, 'a83-operator', 'A83-X-NOREBIND-001', $paidAt, $pelY, 'gopay');
ck('X2b release tuple ke ikatan tereservasi tepat sekali', $rc === 0 && !empty($j['applied'])
    && fin($pelY, $pidY)['pemasukan'] === 1 && fin($pelY2, $pidY2)['pemasukan'] === 0, json_encode($j));

// X3: route-hold B4 (0 kandidat) dilepas tuple B1 sesudah
// kandidat lahir, tanpa forward dan tepat sekali.
$amtZ = 285000 + (int)ceil(285000 * 0.007) + 793;
$r = notifyPost('A83-X-ROUTEHOLD', $amtZ, $VALID_T, 'Rp' . $fmt($amtZ) . ' di Intermedia Network Solution.');
$rowZ = logRow('A83-X-ROUTEHOLD');
ck('X3a 0 kandidat route-hold ambiguous tak terikat (no forward)',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && !empty($r[1]['match']['route_hold']) && $rowZ['match_status'] === 'ambiguous'
    && $rowZ['matched_id_payment'] === null
    && strpos((string)$rowZ['apply_note'], 'audit83 route-hold') === 0, $r[2]);
[$pelZ, $pidZ] = fixture(285000, 793);
[$rc, $j] = releaseCli((int)$rowZ['id'], $pidZ, 'a83-operator', 'A83-X-ROUTE-001', $paidAt, $pelZ, 'gopay');
ck('X3b release tuple route-hold ke kandidat lahir tepat sekali',
    $rc === 0 && !empty($j['ok']) && !empty($j['applied'])
    && fin($pelZ, $pidZ)['pemasukan'] === 1 && fin($pelZ, $pidZ)['pay_status'] === 'PAID', json_encode($j));
[$rc, $j] = releaseCli((int)$rowZ['id'], $pidZ, 'a83-operator', 'A83-X-ROUTE-001', $paidAt, $pelZ, 'gopay');
ck('X3c retry tuple route-hold idempoten nol kredit kedua',
    $rc === 0 && !empty($j['ok']) && fin($pelZ, $pidZ)['pemasukan'] === 1, json_encode($j));

ck('918/919/920 iso lestari', qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);

// --- Cleanup terverifikasi ---
foreach (['a83_fail_bind','a83_fail_pem','a83_fail_pem2'] as $tr) $db->query("DROP TRIGGER IF EXISTS $tr");
foreach ($procs as $p) proc_terminate($p);
foreach ($procs as $p) proc_close($p);
$admin->select_db($dbn);
$admin->query("SET FOREIGN_KEY_CHECKS=0");
$ex = $admin->query("SHOW TABLES");
while ($ex && ($row = $ex->fetch_array())) $admin->query("DROP TABLE IF EXISTS `{$row[0]}`");
$admin->query("SET FOREIGN_KEY_CHECKS=1");
ck('cleanup tabel DB iso kosong (DB di-drop runner)', qn($admin, "SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema='$dbn'") === 0);
sh('rm -rf ' . escapeshellarg($isoRoot));
ck('cleanup tree iso terhapus', !file_exists($isoRoot));
echo "TOTAL AUDIT83-INTEGRASI-B13 PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
