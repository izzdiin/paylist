<?php
// Audit71 — CLI operator deny bootstrap/refresh/status/export +
// merchant mapping. PHP >= 7.4. Tidak mengirim WA/email apa pun.
//
// Pemakaian (di host/container billing terkait):
//   php deny_cli.php status    --profile=warganet|v2new --config=DB_CONFIG --alloc=ALLOC_FILE
//   php deny_cli.php bootstrap --profile=... --config=... --alloc=... --snapshot=FILE.json [--source=LABEL] [--note=...]
//   php deny_cli.php refresh   --profile=... --config=... --alloc=... --snapshot=FILE.json [--source=LABEL] [--note=...]
//   php deny_cli.php export    --from=warganet|v2new --config=... --alloc=... --out=FILE.json [--label=v2new-prod|warganet-prod]
//   php deny_cli.php merchant  --profile=... --config=... --alloc=... --labels="Ridwan,Ilham suherman,Izzudin" [--provenance=...]
//
// Exit: status 0 FRESH / 1 WARN / 2 STALE|INVALID; perintah tulis
// 0 ok / 2 gagal tanpa tulis (atau rollback). Snapshot berkas mode
// 600, berisi total eksak — jangan diterbitkan/dicatat utuh.
// Override label sumber staging hanya bila env
// A71_ALLOW_STAGING_SOURCE=1 (rehearsal); default label produksi.

error_reporting(E_ALL & ~E_DEPRECATED);
require_once __DIR__ . '/deny_bootstrap.php';

$cmd = $argv[1] ?? '';
$opts = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) $opts[$m[1]] = $m[2];
}
function a71_cli_fail($msg) { fwrite(STDERR, "GAGAL $msg\n"); exit(2); }
if (!in_array($cmd, ['status', 'bootstrap', 'refresh', 'export', 'merchant'], true)) {
    a71_cli_fail('perintah tidak dikenal (status|bootstrap|refresh|export|merchant)');
}
foreach (['config', 'alloc'] as $req) {
    if (empty($opts[$req]) || !is_file($opts[$req])) a71_cli_fail("--$req wajib berkas ada");
}
chdir(dirname($opts['config']));
require $opts['config'];
$db = $conn;
require_once $opts['alloc'];
if (isset($opts['db']) && $opts['db'] !== '') {
    // Hanya untuk rehearsal klon staging; produksi memakai DB config.
    if (getenv('A71_ALLOW_STAGING_SOURCE') !== '1') a71_cli_fail('--db hanya rehearsal staging');
    if (!$db->select_db($opts['db'])) a71_cli_fail('select_db gagal');
    $db->query("SET @paylist_writer_version=2");
}

if ($cmd === 'export') {
    $from = $opts['from'] ?? '';
    if ($from !== 'warganet' && $from !== 'v2new') a71_cli_fail('--from=warganet|v2new wajib');
    $label = $opts['label'] ?? ($from . '-prod');
    if ($label !== $from . '-prod' && getenv('A71_ALLOW_STAGING_SOURCE') !== '1') {
        a71_cli_fail('label non-produksi hanya rehearsal staging');
    }
    if (empty($opts['out'])) a71_cli_fail('--out wajib');
    $snap = a71_export_snapshot($db, $from, $label);
    $json = json_encode($snap);
    if (file_put_contents($opts['out'], $json) === false) a71_cli_fail('tulis snapshot gagal');
    chmod($opts['out'], 0600);
    printf("EXPORT source=%s epoch=%d count=%d digest12=%s\n",
        $snap['source_billing'], $snap['epoch'], $snap['count'], substr($snap['digest'], 0, 12));
    exit(0);
}

$profile = a71_profile($opts['profile'] ?? '');
if ($profile === null) a71_cli_fail('--profile=warganet|v2new wajib');

if ($cmd === 'status') {
    $st = a71_deny_status($db, $profile);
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
    if (!$labels) a71_cli_fail('--labels wajib');
    $r = a71_merchant_ensure($db, $profile, $labels, $opts['provenance'] ?? 'owner-mapping-audit71');
    if (!$r['ok']) a71_cli_fail($r['error']);
    foreach ($r['map'] as $label => $info) {
        printf("MERCHANT label=%s created=%d alias_open=1\n", $label, $info['created'] ? 1 : 0);
    }
    exit(0);
}

// bootstrap | refresh
if (empty($opts['snapshot']) || !is_file($opts['snapshot'])) a71_cli_fail('--snapshot wajib berkas ada');
$snap = json_decode(file_get_contents($opts['snapshot']), true);
if (!is_array($snap)) a71_cli_fail('snapshot bukan JSON sah');
$expected = null;
if (($snap['source_billing'] ?? '') !== $profile['expected_source']) {
    if (getenv('A71_ALLOW_STAGING_SOURCE') !== '1') {
        a71_cli_fail('source_billing bukan ' . $profile['expected_source']);
    }
    $expected = $snap['source_billing'];
}
$source = $opts['source'] ?? ($snap['source_billing'] . '-audit71');
$note = $opts['note'] ?? ($cmd . ' snapshot otoritatif audit71');
$r = $cmd === 'bootstrap'
    ? a71_deny_bootstrap($db, $profile, $snap, $source, $note, $expected)
    : a71_deny_refresh($db, $profile, $snap, $source, $note, $expected);
if (empty($r['ok'])) a71_cli_fail((string)($r['error'] ?? 'tidak diketahui'));
printf("%s profile=%s ok=1 generation=%d version=%d digest12=%s%s\n",
    strtoupper($cmd), $profile['name'], $r['generation'], $r['version'],
    substr((string)$r['digest'], 0, 12), !empty($r['noop']) ? ' noop=1' : '');
$st = a71_deny_status($db, $profile);
printf("DENY profile=%s state=%s source_age_s=%d generation=%d count=%d\n",
    $profile['name'], $st['state'], $st['source_age_s'] ?? -1, $st['generation'] ?? -1, $st['count'] ?? -1);
exit($st['exit'] === 2 ? 2 : 0);
