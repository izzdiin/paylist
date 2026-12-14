<?php
// Audit58 B — cleanup (adaptasi audit57, retention berkunci merchant_id; registry identitas TIDAK allowlist/append-only)
// Audit57 D36 — cleanup fixture berbasis manifest allowlist eksplisit.
// Aturan: (1) hanya tabel allowlist; (2) log 918/919/920 tidak pernah;
// (3) klaim event-backfill tidak pernah di-purge alat ini; (4) digest
// per baris (semua kolom, kanonis) harus cocok persis saat purge;
// (5) provenance wajib 'harness-manifest:<namespace>' dan namespace
// manifest harus sama — log+target hilang SAJA bukan provenance;
// (6) purge dalam satu transaksi, urutan entri manifest apa adanya
// (harness menyusun anak sebelum induk); gagal satu = rollback semua.
// Mode: digest <billing> <table> <id,id,...> | verify|purge <billing> <manifest.json>
error_reporting(E_ALL & ~E_DEPRECATED);
$mode = $argv[1] ?? ''; $billing = $argv[2] ?? '';
if (!in_array($billing, ['wg', 'dev2'], true)) { fwrite(STDERR, "billing wg|dev2\n"); exit(2); }
require '/var/www/html/db_config.php'; $db = $conn;
$allow = $billing === 'wg' ? [
    'paylist_event_claims' => null, // PK komposit: id = event_key
    'paylist_spent_claims' => 'log_id', 'paylist_receipt_claims' => 'log_id',
    'paylist_effect_outbox' => 'id', 'paylist_alert_outbox' => 'id',
    'paylist_legacy_quarantine_claims' => 'log_id', 'paylist_manual_releases' => 'id',
    'paylist_evidence_bindings' => 'log_id', 'paylist_evidence_watch' => 'log_id',
    'paylist_mikrotik_provisioning' => 'id',
    'paylist_code_tombstone' => 'id', 'paylist_legacy_tombstone_total' => 'total',
    'paylist_retention_config' => 'merchant_id', 'paylist_allocation_generations' => 'id',
    'pemasukan' => 'id_pembayaran', 'paylist_log' => 'id', 'payment' => 'id',
    'pelanggan' => 'id_pelanggan',
] : [
    'qris_event_claims' => null,
    'qris_spent_claims' => 'log_id', 'qris_receipt_claims' => 'log_id',
    'qris_effect_outbox' => 'id', 'qris_alert_outbox' => 'id',
    'qris_legacy_quarantine_claims' => 'log_id',
    'qris_evidence_bindings' => 'log_id', 'qris_evidence_watch' => 'log_id',
    'paylist_code_tombstone' => 'id', 'paylist_legacy_tombstone_total' => 'total',
    'paylist_retention_config' => 'merchant_id', 'qris_allocation_generations' => 'id',
    'pemasukan' => 'id_pembayaran', 'qris_notif_log' => 'id', 'proforma' => 'id', 'payment' => 'id',
    'pelanggan' => 'id_pelanggan',
];
function rowDigest($row) {
    ksort($row);
    $canon = [];
    foreach ($row as $k => $v) $canon[$k] = $v === null ? null : (string)$v;
    return hash('sha256', json_encode($canon));
}
function fetchRow($db, $allow, $table, $id) {
    if (!array_key_exists($table, $allow)) return [null, 'tabel tidak allowlist'];
    if ($allow[$table] === null) { // event claims by event_key
        $st = $db->prepare("SELECT * FROM `$table` WHERE event_key = ?");
        $st->bind_param('s', $id);
    } elseif (is_numeric($id)) {
        $st = $db->prepare("SELECT * FROM `$table` WHERE `{$allow[$table]}` = ?");
        $i = (int)$id; $st->bind_param('i', $i);
    } else {
        $st = $db->prepare("SELECT * FROM `$table` WHERE `{$allow[$table]}` = ?");
        $st->bind_param('s', $id);
    }
    $st->execute(); $row = $st->get_result()->fetch_assoc(); $st->close();
    return [$row, $row ? null : 'baris tidak ada'];
}
if ($mode === 'digest') {
    $table = $argv[3] ?? ''; $ids = array_filter(explode(',', $argv[4] ?? ''), 'strlen');
    $out = [];
    foreach ($ids as $id) {
        [$row, $err] = fetchRow($db, $allow, $table, $id);
        $out[] = ['table' => $table, 'id' => is_numeric($id) ? (int)$id : $id,
            'digest' => $row ? rowDigest($row) : null, 'error' => $err,
            'claim_kind' => $row['claim_kind'] ?? null];
    }
    echo json_encode($out, JSON_PRETTY_PRINT) . "\n";
    exit(0);
}
if (!in_array($mode, ['verify', 'purge'], true)) { fwrite(STDERR, "mode digest|verify|purge\n"); exit(2); }
$manifest = json_decode(file_get_contents($argv[3] ?? ''), true);
if (!$manifest || empty($manifest['namespace']) || !isset($manifest['entries'])) { echo "REFUSED manifest tidak sah\n"; exit(2); }
$ns = (string)$manifest['namespace'];
if (!preg_match('/^A[0-9]{2}[A-Za-z0-9-]*$/', $ns)) { echo "REFUSED namespace bukan A<nn> harness: $ns\n"; exit(2); }
$logT = $billing === 'wg' ? 'paylist_log' : 'qris_notif_log';
$problems = []; $checked = [];
foreach ($manifest['entries'] as $e) {
    $table = (string)($e['table'] ?? ''); $id = $e['id'] ?? null;
    $label = "$table:" . (is_scalar($id) ? $id : '?');
    if (($e['provenance'] ?? '') !== 'harness-manifest:' . $ns) { $problems[] = "$label provenance tidak cocok"; continue; }
    if ($table === $logT && in_array((int)$id, [918, 919, 920], true)) { $problems[] = "$label log 918/919/920 dilindungi"; continue; }
    [$row, $err] = fetchRow($db, $allow, $table, $id);
    if ($err) { $problems[] = "$label $err"; continue; }
    if (isset($row['claim_kind']) && $row['claim_kind'] === 'event-backfill') { $problems[] = "$label klaim event-backfill tidak boleh purge"; continue; }
    if (!hash_equals((string)($e['digest'] ?? ''), rowDigest($row))) { $problems[] = "$label digest tidak cocok"; continue; }
    $checked[] = [$table, $id];
}
echo "namespace=$ns entries=" . count($manifest['entries']) . " ok=" . count($checked) . " problems=" . count($problems) . "\n";
foreach ($problems as $p) echo "REFUSED $p\n";
if ($problems) exit(2);
if ($mode === 'verify') { echo "VERIFY-OK\n"; exit(0); }
$db->begin_transaction();
try {
    $deleted = 0;
    foreach ($checked as [$table, $id]) {
        if ($allow[$table] === null) {
            $st = $db->prepare("DELETE FROM `$table` WHERE event_key = ?"); $st->bind_param('s', $id);
        } elseif (is_numeric($id)) {
            $st = $db->prepare("DELETE FROM `$table` WHERE `{$allow[$table]}` = ?"); $i = (int)$id; $st->bind_param('i', $i);
        } else {
            $st = $db->prepare("DELETE FROM `$table` WHERE `{$allow[$table]}` = ?"); $st->bind_param('s', $id);
        }
        $st->execute();
        if ($st->affected_rows !== 1) { $st->close(); throw new RuntimeException("delete $table:$id affected!=1"); }
        $st->close(); $deleted++;
    }
    $db->commit();
    echo "PURGE-OK deleted=$deleted\n";
} catch (Throwable $ex) {
    $db->rollback();
    echo "PURGE-REFUSED rollback: " . $ex->getMessage() . "\n";
    exit(2);
}
