<?php
// Requeue manual provisioning MikroTik A34-MT (warganet staging). CLI saja.
//   php mikrotik_requeue.php --prov=<id> [--force]
//   php mikrotik_requeue.php --outbox=<id> [--force]
// --force: akui override tak dikenal untuk satu eksekusi berikutnya.
// Provisioning kembali pending (+1 requeue); baris outbox mikrotik
// terkait (failed/cancelled) kembali pending attempts=0.
// TIDAK menyentuh proforma/pelanggan/pemasukan: status bayar tetap PAID.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
require __DIR__ . '/../db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo date('c') . " db tidak tersedia\n"; exit(1); }
require_once __DIR__ . '/effect_outbox.php';

$provId = 0;
$force = false;
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--prov=(\d+)$/', $a, $m)) $provId = (int)$m[1];
    elseif (preg_match('/^--outbox=(\d+)$/', $a, $m)) {
        $oid = (int)$m[1];
        $s = $db->prepare("SELECT payload FROM paylist_effect_outbox WHERE id = ? LIMIT 1");
        $s->bind_param('i', $oid);
        $s->execute();
        $row = $s->get_result()->fetch_assoc();
        $s->close();
        if (!$row) { echo json_encode(['ok' => false, 'error' => 'outbox tidak ditemukan: ' . $oid], JSON_UNESCAPED_UNICODE) . "\n"; exit(1); }
        $pl = json_decode((string)$row['payload'], true);
        $provId = (int)($pl['provisioning_id'] ?? 0);
        if ($provId <= 0) { echo json_encode(['ok' => false, 'error' => 'outbox ' . $oid . ' tidak punya provisioning_id'], JSON_UNESCAPED_UNICODE) . "\n"; exit(1); }
    } elseif ($a === '--force') $force = true;
    else { echo "pakai: php mikrotik_requeue.php --prov=<id> [--force] | --outbox=<id> [--force]\n"; exit(2); }
}
if ($provId <= 0) { echo "pakai: php mikrotik_requeue.php --prov=<id> [--force] | --outbox=<id> [--force]\n"; exit(2); }
[$ok, $msg] = paylist_mikrotik_requeue($db, $provId, $force);
echo json_encode(['ok' => $ok, 'prov' => $provId, 'force' => $force, 'message' => $msg], JSON_UNESCAPED_UNICODE) . "\n";
exit($ok ? 0 : 1);
