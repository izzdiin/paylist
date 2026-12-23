<?php
// Audit74 — CLI operator deny bootstrap/refresh/status/export +
// merchant/kohort/reader-gate. PHP >= 7.4. Tidak mengirim WA/email.
//
// WAJIB di luar webroot (mis. /opt/paylist/deny_cli.php, mode 700)
// dan guard SAPI di bawah menolak eksekusi web apa pun (403)
// walau berkas tersalin ke webroot.
//   php deny_cli.php status      --profile=warganet|v2new --config=DB_CONFIG --alloc=ALLOC
//   php deny_cli.php reader-gate --profile=... --config=... --alloc=...
//   php deny_cli.php bootstrap   --profile=... --config=... --alloc=... --snapshot=FILE --hmac-key-file=KEY
//   php deny_cli.php refresh     --profile=... --config=... --alloc=... --snapshot=FILE --hmac-key-file=KEY
//   php deny_cli.php export      --from=warganet|v2new --alloc=ALLOC --ro-config=RO_CONFIG
//                                --expect-db=DB --expect-user=USER@HOST [--expect-hostname=H]
//                                [--expect-server-id=N] --out=FILE --hmac-key-file=KEY
//   php deny_cli.php export      --from=warganet|v2new --legacy=1 --ro-config=RO_CONFIG
//                                --expect-db=DB --expect-user=USER@HOST [--expect-hostname=H]
//                                [--expect-server-id=N] --out=FILE --hmac-key-file=KEY
//                                (Audit75 pra-migrasi sumber: mandiri tanpa
//                                --alloc, hanya kolom legacy; menolak bila
//                                skema baru terdeteksi di sumber)
//   php deny_cli.php merchant    --profile=... --config=... --alloc=... --labels="Ridwan,..."
//   php deny_cli.php cohort      --profile=warganet --config=... --alloc=... --ids=1,2,3 --expect-count=49
//
// ro-config: berkas PHP di luar webroot mode 600 yang mendefinisikan
// $a72_ro_conn = mysqli user read-only khusus (SELECT saja).
// Transport snapshot: HMAC-SHA256 wajib + salin via scp SSH dengan
// verifikasi host-key (lihat deny-refresh.cron). Override staging
// (label non-produksi, --db, tanpa HMAC) hanya env
// A72_ALLOW_STAGING_SOURCE=1 untuk rehearsal klon.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit;
}
error_reporting(E_ALL & ~E_DEPRECATED);
// Audit74: jangan tampilkan warning/stack trace PHP ke stderr/log
// (bisa memuat path/argumen); pesan GAGAL di bawah string tetap
// tanpa nilai secret. display_errors mati bukan menyembunyikan
// kegagalan: exit code + pesan GAGAL tetap keluar.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
require_once __DIR__ . '/deny_bootstrap.php';

$cmd = $argv[1] ?? '';
$opts = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) $opts[$m[1]] = $m[2];
}
function a72_cli_fail($msg) { fwrite(STDERR, "GAGAL $msg\n"); exit(2); }
$staging = getenv('A72_ALLOW_STAGING_SOURCE') === '1';
if (!in_array($cmd, ['status', 'reader-gate', 'bootstrap', 'refresh', 'export', 'merchant', 'cohort'], true)) {
    a72_cli_fail('perintah tidak dikenal (status|reader-gate|bootstrap|refresh|export|merchant|cohort)');
}
$legacyExport = $cmd === 'export' && (($opts['legacy'] ?? '') === '1');
if (!$legacyExport && (empty($opts['alloc']) || !is_file($opts['alloc']))) a72_cli_fail('--alloc wajib berkas ada');

if ($cmd === 'export') {
    $from = $opts['from'] ?? '';
    if ($from !== 'warganet' && $from !== 'v2new') a72_cli_fail('--from=warganet|v2new wajib');
    $label = $opts['label'] ?? ($from . '-prod');
    if ($label !== $from . '-prod' && !$staging) {
        a72_cli_fail('label non-produksi hanya rehearsal staging');
    }
    if (empty($opts['out'])) a72_cli_fail('--out wajib');
    if (empty($opts['ro-config']) || !is_file($opts['ro-config'])) {
        a72_cli_fail('--ro-config wajib (koneksi read-only khusus, tanpa fallback config utama)');
    }
    if (empty($opts['expect-db']) || empty($opts['expect-user'])) {
        a72_cli_fail('--expect-db dan --expect-user wajib (identitas DB terverifikasi)');
    }
    if (!$legacyExport) require_once $opts['alloc'];
    require $opts['ro-config'];
    if (!isset($a72_ro_conn) || !($a72_ro_conn instanceof mysqli)) {
        a72_cli_fail('ro-config tidak mendefinisikan $a72_ro_conn mysqli');
    }
    $identity = ['database' => $opts['expect-db'], 'user' => $opts['expect-user']];
    if (!empty($opts['expect-hostname'])) $identity['hostname'] = $opts['expect-hostname'];
    if (!empty($opts['expect-server-id'])) $identity['server_id'] = (int)$opts['expect-server-id'];
    try {
        $snap = $legacyExport
            ? a72_export_snapshot_legacy($a72_ro_conn, $from, $label, $identity)
            : a72_export_snapshot($a72_ro_conn, $from, $label, $identity);
        if (!empty($opts['hmac-key-file'])) {
            $snap = a72_sign_snapshot($snap, a72_read_hmac_key($opts['hmac-key-file']));
        } elseif (!$staging) {
            a72_cli_fail('--hmac-key-file wajib (transport terautentikasi)');
        }
        a72_write_file_atomic_600($opts['out'], json_encode($snap));
    } catch (Throwable $e) {
        a72_cli_fail('export gagal: ' . $e->getMessage());
    }
    printf("EXPORT source=%s epoch=%d count=%d digest12=%s hmac=%d\n",
        $snap['source_billing'], $snap['epoch'], $snap['count'],
        substr($snap['digest'], 0, 12), isset($snap['hmac']) ? 1 : 0);
    exit(0);
}

if (empty($opts['config']) || !is_file($opts['config'])) a72_cli_fail('--config wajib berkas ada');
chdir(dirname($opts['config']));
require $opts['config'];
$db = $conn;
require_once $opts['alloc'];
if (isset($opts['db']) && $opts['db'] !== '') {
    if (!$staging) a72_cli_fail('--db hanya rehearsal staging');
    if (!$db->select_db($opts['db'])) a72_cli_fail('select_db gagal');
    if ($db->query("SET @paylist_writer_version=2") !== true) a72_cli_fail('set writer version gagal');
}
$profile = a72_profile($opts['profile'] ?? '');
if ($profile === null) a72_cli_fail('--profile=warganet|v2new wajib');

if ($cmd === 'status' || $cmd === 'reader-gate') {
    if ($cmd === 'reader-gate') {
        $gate = a72_reader_install_gate($db, $profile);
        $st = $gate['status'];
        printf("READER-GATE profile=%s ok=%d state=%s generation=%d digest12=%s\n",
            $profile['name'], $gate['ok'] ? 1 : 0, $st['state'],
            $st['generation'] ?? -1, $st['digest12'] ?? '-');
        exit($gate['ok'] ? 0 : 2);
    }
    $st = a72_deny_status($db, $profile);
    if ($st['state'] === 'INVALID') {
        printf("DENY profile=%s state=INVALID reason=%s\n", $profile['name'], $st['reason']);
    } else {
        printf("DENY profile=%s state=%s source_age_s=%d generation=%d version=%d source_epoch=%d count=%d source=%s synced_at=%s digest12=%s\n",
            $profile['name'], $st['state'], $st['source_age_s'], $st['generation'], $st['version'],
            $st['source_epoch'], $st['count'], $st['source'], $st['synced_at'], $st['digest12']);
    }
    exit($st['exit']);
}

if ($cmd === 'merchant') {
    $labels = array_values(array_filter(array_map('trim', explode(',', $opts['labels'] ?? '')), 'strlen'));
    if (!$labels) a72_cli_fail('--labels wajib');
    $r = a72_merchant_ensure($db, $profile, $labels, $opts['provenance'] ?? 'owner-mapping-audit72');
    if (!$r['ok']) a72_cli_fail($r['error']);
    foreach ($r['map'] as $label => $info) {
        printf("MERCHANT label=%s created=%d alias_open=1\n", $label, $info['created'] ? 1 : 0);
    }
    exit(0);
}

if ($cmd === 'cohort') {
    $ids = array_values(array_filter(array_map('trim', explode(',', $opts['ids'] ?? '')), 'strlen'));
    if (!$ids) a72_cli_fail('--ids wajib (enumerasi invoice kohort historis)');
    if (empty($opts['expect-count'])) a72_cli_fail('--expect-count wajib');
    $r = a72_cohort_snapshot_historical($db, $profile, $ids, (int)$opts['expect-count']);
    if (!$r['ok']) a72_cli_fail($r['error']);
    printf("COHORT profile=%s ok=1 done=%d snapshot=__default__ source=hist-cohort-a72\n",
        $profile['name'], $r['done']);
    exit(0);
}

// bootstrap | refresh
if (empty($opts['snapshot']) || !is_file($opts['snapshot'])) a72_cli_fail('--snapshot wajib berkas ada');
$snapRaw = file_get_contents($opts['snapshot']);
if ($snapRaw === false) a72_cli_fail('snapshot tidak terbaca');
$snap = json_decode($snapRaw, true);
if (!is_array($snap)) a72_cli_fail('snapshot bukan JSON sah');
if (!empty($opts['hmac-key-file'])) {
    try {
        $key = a72_read_hmac_key($opts['hmac-key-file']);
    } catch (Throwable $e) {
        a72_cli_fail($e->getMessage());
    }
    if (!a72_verify_snapshot_hmac($snap, $key)) {
        a72_cli_fail('HMAC snapshot tidak cocok — transport tidak terautentikasi, tanpa tulis');
    }
} elseif (!$staging) {
    a72_cli_fail('--hmac-key-file wajib (transport terautentikasi)');
}
$expected = null;
if (($snap['source_billing'] ?? '') !== $profile['expected_source']) {
    if (!$staging) a72_cli_fail('source_billing bukan ' . $profile['expected_source']);
    $expected = $snap['source_billing'];
}
$source = $opts['source'] ?? ($snap['source_billing'] . '-audit72');
$note = $opts['note'] ?? ($cmd . ' snapshot otoritatif audit72');
$r = $cmd === 'bootstrap'
    ? a72_deny_bootstrap($db, $profile, $snap, $source, $note, $expected)
    : a72_deny_refresh($db, $profile, $snap, $source, $note, $expected);
if (empty($r['ok'])) a72_cli_fail((string)($r['error'] ?? 'tidak diketahui'));
printf("%s profile=%s ok=1 generation=%d version=%d digest12=%s%s\n",
    strtoupper($cmd), $profile['name'], $r['generation'], $r['version'],
    substr((string)$r['digest'], 0, 12), !empty($r['noop']) ? ' noop=1' : '');
$st = a72_deny_status($db, $profile);
printf("DENY profile=%s state=%s source_age_s=%d generation=%d count=%d\n",
    $profile['name'], $st['state'], $st['source_age_s'] ?? -1, $st['generation'] ?? -1, $st['count'] ?? -1);
exit($st['exit'] === 2 ? 2 : 0);
