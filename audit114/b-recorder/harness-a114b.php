<?php
// Audit114 leg B: delta grant recorder least-privilege iso.
// Basis audit113 C1-C4: pra-delta catat.php 401 grant-gap,
// grant test tabel-utuh bukan kandidat. Di sini delta
// terverioning recorder-grant-delta.sql (11 grant kolom)
// diterapkan/dicabut di iso disposable; buktikan recorder
// simpan tepat sekali, duplikat aman, settlement ditolak,
// state absent/exact/drift + fingerprint grant/skema,
// rollback kembali absent + re-apply idempoten.
// Fixture sintetis, nol dispatch, produksi tidak disentuh.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$DB_HOST = '172.31.0.11'; $SCHEMA = 'a114_wg_iso';
$secret = (string)(getenv('A114B_SECRET') ?: '');
if ($secret === '') { echo "ABORT env secret\n"; exit(2); }
$pass = 0; $fail = 0;
function ck($l, $c, $extra = '') { global $pass, $fail;
  if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
  else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function conn($user, $pwEnv) { global $DB_HOST, $SCHEMA;
  mysqli_report(MYSQLI_REPORT_OFF);
  $c = mysqli_init();
  $c->ssl_set(null, null, '/srv/a114/ca.pem', null, null);
  $ok = $c->real_connect($DB_HOST, $user, (string)getenv($pwEnv),
    $SCHEMA, 3306, null,
    MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
  if (!$ok) { echo "ABORT connect $user: " . $c->connect_error . "\n"; exit(2); }
  return $c; }
$root = conn('root', 'A114B_ROOT_PW');
$notify = conn('paylist_notify_wg', 'A114B_NOTIFY_PW');
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function rows($db, $s) { $out = []; $r = $db->query($s);
  while ($r && ($x = $r->fetch_assoc())) $out[] = array_values($x)[0];
  return $out; }
function denied($db, $sql) { // true bila ditolak privilege
  $ok = $db->query($sql);
  return $ok === false && in_array($db->errno, [1142, 1143], true)
    ? $db->errno : 0; }

// --- State/fingerprint grant recorder (recorder-state-check) ---
$EXPECTED = ['catat_config|id|select', 'catat_config|secret_hash|select',
  'catat_uang|amount|insert', 'catat_uang|dedupe_key|insert',
  'catat_uang|device|insert', 'catat_uang|direction|insert',
  'catat_uang|notif_time|insert',
  'catat_uang|raw_text|insert', 'catat_uang|raw_title|insert',
  'catat_uang|source_pkg|insert'];
sort($EXPECTED);
function grantRows($root) { global $SCHEMA;
  $col = rows($root, "SELECT CONCAT(Table_name,'|',Column_name,'|',LOWER(Column_priv)) r
    FROM mysql.columns_priv WHERE User='paylist_notify_wg' AND Host='172.%'
    AND Db='$SCHEMA' AND Table_name IN ('catat_config','catat_uang') ORDER BY r");
  $tab = rows($root, "SELECT CONCAT(Table_name,'||',LOWER(Table_priv)) r
    FROM mysql.tables_priv WHERE User='paylist_notify_wg' AND Host='172.%'
    AND Db='$SCHEMA' AND Table_name IN ('catat_config','catat_uang')
    AND Table_priv<>'' ORDER BY r");
  $all = array_merge($col, $tab); sort($all); return $all; }
function stateOf($root) { global $EXPECTED;
  $g = grantRows($root);
  if ($g === []) return ['absent', hash('sha256', ''), $g];
  if ($g === $EXPECTED) return ['exact', hash('sha256', implode("\n", $g)), $g];
  return ['drift', hash('sha256', implode("\n", $g)), $g]; }
function schemaFp($root) { global $SCHEMA;
  $c = rows($root, "SELECT CONCAT(TABLE_NAME,'|',COLUMN_NAME,'|',COLUMN_TYPE,'|',IS_NULLABLE) r
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$SCHEMA'
    AND TABLE_NAME IN ('catat_config','catat_uang') ORDER BY r");
  $i = rows($root, "SELECT CONCAT(TABLE_NAME,'|',INDEX_NAME,'|',NON_UNIQUE,'|',COLUMN_NAME) r
    FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='$SCHEMA'
    AND TABLE_NAME IN ('catat_config','catat_uang') ORDER BY r");
  return hash('sha256', implode("\n", array_merge($c, $i))); }
function applySqlFile($root, $path) {
  $sql = file_get_contents($path);
  // buang komentar baris, jalankan per statement
  $lines = array_filter(explode("\n", $sql),
    fn($l) => strpos(ltrim($l), '--') !== 0);
  foreach (explode(';', implode("\n", $lines)) as $st) {
    if (trim($st) === '') continue;
    if (!$root->query($st)) return $root->error;
  }
  return ''; }

// --- HTTP catat.php (web uid terpisah, db_config notify) ---
function postCatat($dedupe, $amount, $title, $text, $sec = null, $type = 'payment', $path = '/paylist/catat.php') {
  global $secret;
  $body = json_encode(['type' => $type, 'device' => 'A114B',
    'pkg' => 'com.bca.mybca.omni.android', 'dedupe_key' => $dedupe,
    'title' => $title, 'text' => $text, 'amount' => $amount,
    'notif_time' => date('Y-m-d H:i:s')]);
  $req = "POST $path HTTP/1.1\r\nHost: 127.0.0.1\r\n"
    . "Content-Type: application/json\r\n"
    . "X-QRIS-Secret: " . ($sec ?? $secret) . "\r\n"
    . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
  $s = @fsockopen('127.0.0.1', 18767, $e, $es, 5);
  if (!$s) return [0, null];
  fwrite($s, $req); stream_set_timeout($s, 15); $raw = '';
  while (!feof($s)) { $c = fread($s, 8192); if ($c === false || $c === '') break; $raw .= $c; }
  fclose($s);
  $code = preg_match('#^HTTP/1\.[01] (\d+)#', $raw, $m) ? (int)$m[1] : 0;
  $pos = strpos($raw, "\r\n\r\n"); $out = $pos === false ? '' : substr($raw, $pos + 4);
  if (preg_match('/^[0-9a-fA-F]+\r\n/', $out)) {
    $dec = ''; $rest = $out;
    while (preg_match('/^([0-9a-fA-F]+)\r\n/', $rest, $m)) {
      $len = hexdec($m[1]); if ($len === 0) break;
      $dec .= substr($rest, strlen($m[0]), $len);
      $rest = substr($rest, strlen($m[0]) + $len + 2); }
    if ($dec !== '') $out = $dec; }
  return [$code, json_decode($out, true), substr($raw, 0, 400)]; }
$amt = 80674; // collision sengaja dgn payment fixture runner
$txt = 'Rp80.674 masuk ke rekening Anda.';
function settleState($root) {
  return [(q1($root, "SELECT status FROM payment WHERE id=1")['status'] ?? '?'),
    qn($root, "SELECT COUNT(*) n FROM pemasukan"),
    qn($root, "SELECT COUNT(*) n FROM paylist_log"),
    (int)(q1($root, "SELECT poin FROM pelanggan WHERE id_pelanggan=999114001")['poin'] ?? -1),
    (int)(q1($root, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=999114001")['masa_aktif'] ?? -1)]; }

// ===== S0-S1: pra-delta absent, gap 401 reproduksi =====
[$st0, $fp0, $g0] = stateOf($root); $sfp0 = schemaFp($root);
echo "state pra-delta=$st0 grant_fp=$fp0 schema_fp=$sfp0\n";
ck('S0 state pra-delta absent (nol grant catat_* principal kandidat)',
  $st0 === 'absent' && $g0 === []);
$r = postCatat('A114B-MYBCA-1', $amt, 'myBCA', $txt);
ck('S1 pra-delta recorder fail-closed 401 nol catatan nol settlement (reproduksi grant-gap audit113 C1)',
  $r[0] === 401 && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 0
  && settleState($root) === ['UNPAID', 0, 0, 7, 5],
  'http=' . $r[0] . ' resp=' . json_encode($r[1]) . ' raw=' . json_encode($r[2] ?? ''));

// ===== S2: apply delta terverioning =====
$err = applySqlFile($root, '/srv/a114/recorder-grant-delta.rendered.sql');
[$st1, $fp1, $g1] = stateOf($root);
echo "state sesudah delta=$st1 grant_fp=$fp1 rows=" . count($g1) . "\n";
ck('S2 apply delta v1: state exact 10 grant kolom append-only, nol tabel-utuh, fingerprint berubah, skema utuh',
  $err === '' && $st1 === 'exact' && count($g1) === 10 && $fp1 !== $fp0
  && schemaFp($root) === $sfp0, $err);

$r = postCatat('A114B-MYBCA-1', $amt, 'myBCA', $txt, null, 'payment',
  '/paylist/catat-orig.php');
ck('S2b kopling negatif: catat.php lama (ON DUPLICATE) di bawah grant sempit v1 prepare_failed 500 nol catatan nol settlement (kode wajib dulu)',
  $r[0] === 500 && ($r[1]['error'] ?? '') === 'prepare_failed'
  && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 0
  && settleState($root) === ['UNPAID', 0, 0, 7, 5],
  'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== S3-S5: simpan tepat sekali + duplikat aman =====
$r = postCatat('A114B-MYBCA-1', $amt, 'myBCA', $txt);
$row = q1($root, "SELECT device,source_pkg,direction,amount,raw_title,dedupe_key
  FROM catat_uang WHERE dedupe_key='A114B-MYBCA-1'");
ck('S3 recorder sah sesudah delta: 200 recorded=true direction=in tepat1 baris persis, nol settlement walau collision payment',
  $r[0] === 200 && ($r[1]['recorded'] ?? null) === true
  && ($r[1]['direction'] ?? '') === 'in'
  && ($r[1]['match']['status'] ?? '') === 'logged'
  && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 1
  && (int)$row['amount'] === $amt && $row['direction'] === 'in'
  && settleState($root) === ['UNPAID', 0, 0, 7, 5],
  'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$r = postCatat('A114B-MYBCA-1', $amt, 'myBCA', $txt);
ck('S4 duplikat persis: 200 recorded=false tetap tepat1 nol settlement',
  $r[0] === 200 && ($r[1]['recorded'] ?? null) === false
  && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 1
  && settleState($root) === ['UNPAID', 0, 0, 7, 5],
  'resp=' . json_encode($r[1]));
$r = postCatat('A114B-MYBCA-1', 999999, 'myBCA', 'Rp999.999 masuk diubah.');
$row2 = q1($root, "SELECT amount,raw_text FROM catat_uang WHERE dedupe_key='A114B-MYBCA-1'");
ck('S5 duplikat dedupe sama nominal/teks beda: recorded=false baris asli utuh (amount/teks tidak tertimpa)',
  $r[0] === 200 && ($r[1]['recorded'] ?? null) === false
  && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 1
  && (int)$row2['amount'] === $amt && $row2['raw_text'] === $txt,
  'resp=' . json_encode($r[1]));
$r = postCatat('A114B-MYBCA-2', $amt, 'myBCA', $txt, 'salah-secret-a114');
$r2 = postCatat('A114B-HB-1', null, '', '', null, 'heartbeat');
ck('S6 secret salah 401 nol baris; heartbeat 200 recorded=false nol baris arus uang',
  $r[0] === 401 && $r2[0] === 200 && ($r2[1]['recorded'] ?? null) === false
  && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 1);
$r = postCatat('A114B-MYBCA-OUT', 50000, 'myBCA', 'Rp50.000 terdebit pembayaran.');
ck('S7 arah keluar tercatat direction=out baris kedua, settlement tetap nol',
  $r[0] === 200 && ($r[1]['recorded'] ?? null) === true
  && ($r[1]['direction'] ?? '') === 'out'
  && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 2
  && settleState($root) === ['UNPAID', 0, 0, 7, 5]);

// ===== S8: akses settlement + baca-balik ditolak principal =====
$deny = [
  'UPDATE payment SET status=\'PAID\' WHERE id=1',
  'INSERT INTO pemasukan (id_pelanggan,amount) VALUES (999114001,80674)',
  'UPDATE pelanggan SET poin=99,masa_aktif=99 WHERE id_pelanggan=999114001',
  'UPDATE paylist_log SET applied_at=NOW() WHERE id=1',
  'SELECT * FROM catat_uang',
  'SELECT amount,raw_text FROM catat_uang',
  'UPDATE catat_uang SET amount=1 WHERE dedupe_key=\'A114B-MYBCA-1\'',
  'DELETE FROM catat_uang WHERE dedupe_key=\'A114B-MYBCA-1\'',
  'SELECT updated_by FROM catat_config',
  'UPDATE catat_config SET secret_hash=REPEAT(\'0\',64)',
  'INSERT INTO catat_config (secret_hash) VALUES (REPEAT(\'0\',64))',
  'DELETE FROM catat_config',
  'UPDATE catat_uang SET amount=1',
  'SELECT id FROM catat_uang',
];
$codes = [];
foreach ($deny as $sql) $codes[] = denied($notify, $sql);
ck('S8 principal notify ditolak settlement+baca-balik+tulis config/isi catatan (14/14 errno 1142/1143, termasuk blind mass-UPDATE + SELECT id)',
  !in_array(0, $codes, true) && settleState($root) === ['UNPAID', 0, 0, 7, 5]
  && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 2,
  'errno=' . implode(',', $codes));
// kontrol positif sempit: SELECT config kolom tergrant jalan,
// kolom lain tidak (bukti grant kolom, bukan tabel-utuh).
$okSel = $notify->query("SELECT id,secret_hash FROM catat_config ORDER BY id LIMIT 1");
ck('S9 kontrol positif: SELECT (id,secret_hash) catat_config principal jalan (grant kolom persis query catat.php)',
  $okSel !== false && $okSel->num_rows === 1);

// ===== S10: idempoten + drift terdeteksi =====
$err = applySqlFile($root, '/srv/a114/recorder-grant-delta.rendered.sql');
[$st2, $fp2] = stateOf($root);
ck('S10 re-apply delta idempoten: state exact fingerprint sama',
  $err === '' && $st2 === 'exact' && $fp2 === $fp1, $err);
$root->query("GRANT SELECT ON $SCHEMA.catat_uang TO 'paylist_notify_wg'@'172.%'");
[$stD, $fpD, $gD] = stateOf($root);
ck('S11 grant lebar sisa test (SELECT tabel-utuh catat_uang) terdeteksi drift=BLOCK',
  $stD === 'drift' && $fpD !== $fp1, 'rows=' . count($gD));
$root->query("REVOKE SELECT ON $SCHEMA.catat_uang FROM 'paylist_notify_wg'@'172.%'");
[$st3, $fp3] = stateOf($root);
ck('S12 drift dibersihkan: kembali exact fingerprint delta persis',
  $st3 === 'exact' && $fp3 === $fp1);

// ===== S13-S15: rollback + re-apply =====
$err = applySqlFile($root, '/srv/a114/recorder-grant-rollback.rendered.sql');
[$st4, $fp4, $g4] = stateOf($root);
$r = postCatat('A114B-MYBCA-3', $amt, 'myBCA', $txt);
ck('S13 rollback: state absent fingerprint==pra-delta, rute kembali 401, 2 baris lama utuh, nol settlement',
  $err === '' && $st4 === 'absent' && $fp4 === $fp0 && $g4 === []
  && $r[0] === 401 && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 2
  && settleState($root) === ['UNPAID', 0, 0, 7, 5]
  && schemaFp($root) === $sfp0, $err . ' http=' . $r[0]);
$err = applySqlFile($root, '/srv/a114/recorder-grant-delta.rendered.sql');
[$st5, $fp5] = stateOf($root);
$r = postCatat('A114B-MYBCA-3', $amt, 'myBCA', $txt);
ck('S14 re-apply sesudah rollback: exact fingerprint sama, recorder simpan lagi tepat1 baris baru (total3)',
  $err === '' && $st5 === 'exact' && $fp5 === $fp1
  && $r[0] === 200 && ($r[1]['recorded'] ?? null) === true
  && qn($root, "SELECT COUNT(*) n FROM catat_uang") === 3
  && settleState($root) === ['UNPAID', 0, 0, 7, 5], $err);
echo "grant_fp absent=$fp0 exact=$fp1 schema_fp=$sfp0\n";
echo "RESULT harness-a114b PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
