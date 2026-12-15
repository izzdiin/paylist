<?php
// Audit71 worker concurrency (klon staging saja).
// argv: config alloc cloneDb profile mode args...
// mode refresh <snapshot.json> | alloc-wg <paymentId> <amount> | alloc-v2 <proformaId>
error_reporting(E_ALL & ~E_DEPRECATED);
require_once __DIR__ . '/deny_bootstrap.php';
list(, $config, $alloc, $cloneDb, $profileName, $mode) = $argv;
chdir(dirname($config));
require $config;
$db = $conn;
require_once $alloc;
$db->select_db($cloneDb);
$db->query("SET @paylist_writer_version=2");
$profile = a71_profile($profileName);
if ($mode === 'refresh') {
    $snap = json_decode(file_get_contents($argv[6]), true);
    $r = a71_deny_refresh($db, $profile, $snap, $snap['source_billing'] . '-audit71',
        'refresh concurrency audit71', $snap['source_billing']);
    echo json_encode(['ok' => !empty($r['ok']), 'noop' => !empty($r['noop']),
        'generation' => $r['generation'] ?? null, 'error' => $r['error'] ?? null]) . "\n";
    exit(!empty($r['ok']) ? 0 : 2);
}
if ($mode === 'alloc-wg') {
    $k = warganet_alokasi_kode_unik($db, (int)$argv[6], (float)$argv[7]);
    echo json_encode(['kode' => $k]) . "\n";
    exit($k === null ? 2 : 0);
}
if ($mode === 'alloc-v2') {
    $r = qris_alokasi_kode_unik($db, (int)$argv[6]);
    $row = $db->query("SELECT kode_unik FROM proforma WHERE id=" . (int)$argv[6])->fetch_assoc();
    echo json_encode(['kode' => $row['kode_unik'] === null ? null : (int)$row['kode_unik']]) . "\n";
    exit($row['kode_unik'] === null ? 2 : 0);
}
fwrite(STDERR, "mode tidak dikenal\n");
exit(2);
