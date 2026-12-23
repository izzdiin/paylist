<?php
// Audit88 paritas bayarQR staging (port audit87 terintegrasi,
// dialek qris_notif_log/proforma). Produksi tidak disentuh;
// release tetap disabled tanpa config otoritas terprovisi.
// Audit84 C4: inventaris rute/device/endpoint — CLI SAJA,
// READ-ONLY. Tidak menulis DB/berkas, tidak mencetak secret,
// hash secret, teks notifikasi, atau data pelanggan.
//
// Pakai: php route_inventory.php [--label=warganet]
// Keluaran JSON satu baris: hash berkas endpoint kandidat +
// legacy, penanda C2_FENCE/LEGACY_PAUSE, penanda fail-closed
// di kode notify, agregat device/source_pkg (jumlah + terakhir
// terlihat + status), backlog antrean operator (jumlah, umur
// tertua, >24 jam), heartbeat terakhir, baris 918/919/920,
// keberadaan tabel receipt/karantina, jumlah trigger skema.
//
// Klasifikasi jujur: endpoint_fail_closed_candidate hanya
// menilai berkas di server ini. actual_route_proven selalu
// false dari server saja — urutan rute + versi APK terpasang
// di setiap device hanya terbukti dari inventaris device
// (g57/ZTE/Aquos) oleh operator; tanpa itu rute aktual =
// UNKNOWN dan jendela tidak dibuka atas dasar berkas saja.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "forbidden\n";
    exit;
}
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$opts = getopt('', ['label:']);
$label = mb_substr(trim((string)($opts['label'] ?? 'billing')), 0, 64);
$root = dirname(__DIR__);

$paths = [
    'bayarQR/notify.php', 'bayarQR/containment_b.php',
    'bayarQR/containment_release.php', 'bayarQR/qris_match.php',
    'bayarQR/qris_apply.php', 'bayarQR/qris_rematch.php',
    'bayarQR/first_delivery_guard.php', 'bayarQR/disburse_guard.php',
    'bayarQR/c2_fence.php', 'bayarQR/cross_receipt_guard.php',
    'bayarQR/cross_receipt_check.php', 'bayarQR/route_inventory.php',
    'bayarQR/release_authority.php', 'bayarQR/paylist_fence.php',
    'paylist/notify.php', 'paylist/release_authority.php',
    'payment/index.php',
];
$files = [];
foreach ($paths as $rel) {
    $full = $root . '/' . $rel;
    $files[$rel] = is_file($full) ? hash_file('sha256', $full) : 'ABSENT';
}
$markers = [];
foreach (['paylist/C2_FENCE', 'paylist/LEGACY_PAUSE',
          'bayarQR/C2_FENCE', 'bayarQR/LEGACY_PAUSE'] as $rel) {
    $markers[$rel] = file_exists($root . '/' . $rel) ? 'PRESENT' : 'ABSENT';
}
// Audit85: penanda/config otoritas di luar webroot hanya
// keberadaannya (isi config/secret tidak pernah dicetak).
$markers['../PAYLIST_INGRESS_HOLD'] =
    file_exists(dirname($root) . '/PAYLIST_INGRESS_HOLD') ? 'PRESENT' : 'ABSENT';
$markers['../paylist-release-authority.json'] =
    is_file(dirname($root) . '/paylist-release-authority.json') ? 'PRESENT' : 'ABSENT';
// Audit86: hanya keberadaan + versi/executor config (tanpa
// secret/path audit/RO): executor terpusat terbukti dari
// config, rute device aktual tetap UNKNOWN dari server.
$authCfgOut = ['present' => $markers['../paylist-release-authority.json'] === 'PRESENT'];
if ($authCfgOut['present']) {
    $authRaw = @file_get_contents(dirname($root) . '/paylist-release-authority.json');
    $authCfg = is_string($authRaw) ? json_decode($authRaw, true) : null;
    if (is_array($authCfg)) {
        $authCfgOut['version'] = (int)($authCfg['version'] ?? 0);
        $authCfgOut['executor_billing'] = (string)($authCfg['executor_billing'] ?? '');
        $authCfgOut['release_enabled'] = ($authCfg['release_enabled'] ?? null) === true;
        $authCfgOut['authority_id'] = (string)($authCfg['authority_id'] ?? '');
        $authCfgOut['destination_release_enabled'] =
            is_array($authCfg['destination_release_enabled'] ?? null)
            ? $authCfg['destination_release_enabled'] : null;
        // Audit87 RO: ringkasan keamanan config tanpa secret/
        // path/nama aktor.
        $authCfgOut['environment'] = (string)($authCfg['environment'] ?? 'production');
        $authCfgOut['allow_fault_injection'] = ($authCfg['allow_fault_injection'] ?? false) === true;
        $authCfgOut['active_role'] = (string)($authCfg['active_role'] ?? '');
        $sslCa = []; $writerSslCa = []; $accountPin = [];
        foreach ((array)($authCfg['billings'] ?? []) as $bn => $bv) {
            $sslCa[(string)$bn] = trim((string)($bv['ro']['ssl_ca'] ?? '')) !== ''
                && trim((string)($bv['ro']['ssl_verify_host'] ?? '')) !== '';
            $writerSslCa[(string)$bn] = trim((string)($bv['writer']['ssl_ca'] ?? '')) !== ''
                && trim((string)($bv['writer']['ssl_verify_host'] ?? '')) !== '';
            $accountPin[(string)$bn] = trim((string)($bv['account'] ?? '')) !== '';
        }
        $authCfgOut['ro_ssl_ca_present'] = $sslCa;
        $authCfgOut['writer_ssl_ca_present'] = $writerSslCa;
        $authCfgOut['account_pin_present'] = $accountPin;
        $dialectPin = [];
        foreach ((array)($authCfg['billings'] ?? []) as $bn => $bv) {
            $dialectPin[(string)$bn] = trim((string)($bv['dialect'] ?? 'paylist'));
        }
        $authCfgOut['dialect'] = $dialectPin;
        $uidSets = array_values((array)($authCfg['cli_actor_uids'] ?? []));
        $authCfgOut['cli_uid_disjoint'] = count($uidSets) === 2
            && count(array_intersect((array)$uidSets[0], (array)$uidSets[1])) === 0;
        $authCfgOut['trusted_group_gid_present'] = is_int($authCfg['trusted_group_gid'] ?? null);
        $authCfgOut['config_digest'] = hash('sha256', (string)$authRaw);
    }
}
function a84_marker_count($root, $rel, $needle) {
    $full = $root . '/' . $rel;
    if (!is_file($full)) return null;
    $body = (string)file_get_contents($full);
    return substr_count(strtolower($body), strtolower($needle));
}
$notifyRel = is_file($root . '/bayarQR/notify.php')
    ? 'bayarQR/notify.php' : 'paylist/notify.php';
$codeMarkers = [];
foreach (['route-hold', 'jeda legacy', 'first_delivery',
          'pencairan', 'containment', 'ambiguous'] as $needle) {
    $codeMarkers[$needle] = a84_marker_count($root, $notifyRel, $needle);
}
$failClosedCandidate = ($codeMarkers['route-hold'] ?? 0) > 0
    && ($codeMarkers['jeda legacy'] ?? 0) > 0
    && ($codeMarkers['first_delivery'] ?? 0) > 0
    && $files['bayarQR/first_delivery_guard.php'] !== 'ABSENT'
    && $files['bayarQR/cross_receipt_guard.php'] !== 'ABSENT'
    && $files['bayarQR/release_authority.php'] !== 'ABSENT'
    && $files['bayarQR/containment_b.php'] !== 'ABSENT'
    && $files['bayarQR/containment_release.php'] !== 'ABSENT'
    && $files['bayarQR/disburse_guard.php'] !== 'ABSENT';

$out = [
    'label' => $label,
    'checked_at' => date('Y-m-d H:i:s'),
    'notify_endpoint' => $notifyRel,
    'files' => $files,
    'markers' => $markers,
    'release_authority_config' => $authCfgOut,
    'code_markers' => $codeMarkers,
    'endpoint_fail_closed_candidate' => $failClosedCandidate,
    'actual_route_proven' => false,
    'actual_route_note' => 'urutan rute/APK device tidak terbukti dari server; '
        . 'inventaris device operator wajib sebelum GO (audit84 C4)',
    'db' => null,
];

require_once $root . '/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if ($db instanceof mysqli) {
    $dbOut = ['reachable' => true];
    try {
        $r = $db->query('SELECT DATABASE() AS d, @@server_id AS sid, @@hostname AS hn');
        $idRow = $r ? $r->fetch_assoc() : null;
        $dbOut['database'] = (string)($idRow['d'] ?? '');
        $dbOut['server_id'] = (int)($idRow['sid'] ?? 0);
        $dbOut['hostname'] = (string)($idRow['hn'] ?? '');
        // Tabel log: paylist_log (WG) atau qris_notif_log (v2New).
        $logTable = null;
        foreach (['paylist_log', 'qris_notif_log'] as $t) {
            $q = $db->query("SELECT COUNT(*) AS n FROM information_schema.tables "
                . "WHERE table_schema = DATABASE() AND table_name = '$t'");
            if ($q && (int)$q->fetch_assoc()['n'] === 1) { $logTable = $t; break; }
        }
        $dbOut['log_table'] = $logTable;
        if ($logTable !== null) {
            $devices = [];
            $q = $db->query(
                "SELECT device, source_pkg, match_status, COUNT(*) AS n, "
                . "MAX(received_at) AS last_seen FROM `$logTable` "
                . "GROUP BY device, source_pkg, match_status "
                . "ORDER BY last_seen DESC LIMIT 100");
            while ($q && ($row = $q->fetch_assoc())) {
                $devices[] = [
                    'device' => mb_substr((string)$row['device'], 0, 64),
                    'source_pkg' => mb_substr((string)$row['source_pkg'], 0, 128),
                    'match_status' => (string)$row['match_status'],
                    'n' => (int)$row['n'],
                    'last_seen' => $row['last_seen'],
                ];
            }
            $dbOut['device_aggregates'] = $devices;
            $q = $db->query(
                "SELECT COUNT(*) AS backlog, MIN(received_at) AS oldest, "
                . "SUM(received_at < NOW() - INTERVAL 24 HOUR) AS over_24h "
                . "FROM `$logTable` WHERE applied_at IS NULL "
                . "AND (match_status IN ('ambiguous','logged','matched') "
                . "OR spent_of_log_id IS NOT NULL)");
            $dbOut['queue'] = $q ? $q->fetch_assoc() : null;
            if (is_array($dbOut['queue'])) {
                $dbOut['queue']['backlog'] = (int)$dbOut['queue']['backlog'];
                $dbOut['queue']['over_24h'] = (int)($dbOut['queue']['over_24h'] ?? 0);
            }
            $q = $db->query(
                "SELECT MAX(received_at) AS last_heartbeat FROM `$logTable` "
                . "WHERE amount IS NULL AND dedupe_key LIKE 'hb-%'");
            $dbOut['last_heartbeat'] = $q
                ? ($q->fetch_assoc()['last_heartbeat'] ?? null) : null;
            $seed = [];
            $q = $db->query(
                "SELECT id, match_status, amount, applied_at FROM `$logTable` "
                . "WHERE id IN (918,919,920) ORDER BY id");
            while ($q && ($row = $q->fetch_assoc())) {
                $seed[] = ['id' => (int)$row['id'],
                    'match_status' => (string)$row['match_status'],
                    'amount' => $row['amount'] === null ? null : (int)$row['amount'],
                    'applied_at' => $row['applied_at']];
            }
            $dbOut['rows_918_920'] = $seed;
        }
        $tables = [];
        foreach (['qris_evidence_bindings', 'qris_manual_releases',
                  'qris_release_operations', 'qris_receipt_claims',
                  'qris_evidence_watch', 'paylist_config'] as $t) {
            $q = $db->query("SELECT COUNT(*) AS n FROM information_schema.tables "
                . "WHERE table_schema = DATABASE() AND table_name = '$t'");
            $tables[$t] = $q && (int)$q->fetch_assoc()['n'] === 1;
        }
        $dbOut['receipt_tables'] = $tables;
        $q = $db->query('SELECT COUNT(*) AS n FROM information_schema.triggers '
            . 'WHERE trigger_schema = DATABASE()');
        $dbOut['trigger_count'] = $q ? (int)$q->fetch_assoc()['n'] : null;
        $q = $db->query('SELECT COUNT(*) AS n FROM information_schema.tables '
            . 'WHERE table_schema = DATABASE()');
        $dbOut['table_count'] = $q ? (int)$q->fetch_assoc()['n'] : null;
    } catch (Throwable $e) {
        $dbOut['error'] = 'inventaris DB gagal sebagian (read-only)';
    }
    $out['db'] = $dbOut;
}
echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
exit(0);
