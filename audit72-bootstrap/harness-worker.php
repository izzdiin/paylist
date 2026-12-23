<?php
// Audit72 worker concurrency: refresh/status dari proses terpisah.
// argv: config alloc db profile mode [snapshot] [epochOffset]
error_reporting(E_ALL & ~E_DEPRECATED);
$config = $argv[1]; $alloc = $argv[2]; $dbname = $argv[3];
$profileName = $argv[4]; $mode = $argv[5];
chdir(dirname($config)); require $config; $db = $conn;
require_once $alloc;
require_once __DIR__ . '/deny_bootstrap.php';
$db->select_db($dbname);
$db->query("SET @paylist_writer_version=2");
$profile = a72_profile($profileName);
if ($mode === 'refresh-file') {
    $snap = json_decode(file_get_contents($argv[6]), true);
    $src = $profileName === 'warganet' ? 'v2new-staging' : 'warganet-staging';
    $r = a72_deny_refresh($db, $profile, $snap, $src . '-audit72', 'refresh worker a72', $src);
    echo ($r['ok'] ? 'OK' : 'FAIL') . ' gen=' . ($r['generation'] ?? -1)
        . (!empty($r['noop']) ? ' noop=1' : '') . "\n";
    exit($r['ok'] ? 0 : 1);
}
if ($mode === 'refresh-loop') {
    // 8 refresh epoch naik, totals berganti; status konkuren harus
    // selalu membaca snapshot konsisten (bukan isi/log campur).
    $src = $profileName === 'warganet' ? 'v2new-staging' : 'warganet-staging';
    $base = $profileName === 'warganet' ? [151100, 152101] : [151300, 152301];
    $ok = 0;
    for ($i = 0; $i < 8; $i++) {
        $totals = $i % 2 === 0 ? $base : [$base[0]];
        $snap = ['source_billing' => $src, 'epoch' => time() + 20 + $i,
                 'count' => count($totals), 'totals' => $totals,
                 'digest' => a72_digest($totals)];
        $r = a72_deny_refresh($db, $profile, $snap, $src . '-audit72', 'refresh loop a72', $src);
        if (!empty($r['ok'])) $ok++;
        usleep(30000);
    }
    echo "LOOP ok=$ok\n";
    exit($ok === 8 ? 0 : 1);
}
fwrite(STDERR, "mode tidak dikenal\n");
exit(2);
