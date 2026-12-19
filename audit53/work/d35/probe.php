<?php
// D35 probe read-only: config alert + integritas antrean (digest, tanpa isi sensitif).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!$db) { fwrite(STDERR, "db null\n"); exit(1); }
$out = ['ts' => date('c')];
$cfg = [];
$res = $db->query("SELECT * FROM paylist_alert_config ORDER BY id ASC");
while ($r = $res->fetch_assoc()) {
    $cfg[] = ['id' => (int)$r['id'], 'enabled' => (int)$r['enabled'],
              'wa_len' => strlen((string)($r['wa_number'] ?? '')),
              'wa_sha256' => hash('sha256', (string)($r['wa_number'] ?? ''))];
}
$out['config'] = $cfg;
$cols = [];
$res = $db->query("SHOW COLUMNS FROM paylist_alert_outbox");
while ($r = $res->fetch_assoc()) $cols[] = $r['Field'];
$out['outbox_columns'] = $cols;
$counts = []; $total = 0; $maxId = 0;
$res = $db->query("SELECT status, COUNT(*) n, MAX(id) mx FROM paylist_alert_outbox GROUP BY status ORDER BY status");
while ($r = $res->fetch_assoc()) { $counts[$r['status']] = (int)$r['n']; $total += (int)$r['n']; $maxId = max($maxId, (int)$r['mx']); }
$out['outbox_counts'] = $counts; $out['outbox_total'] = $total; $out['outbox_max_id'] = $maxId;
$h = hash_init('sha256'); $perRow = [];
$res = $db->query("SELECT * FROM paylist_alert_outbox ORDER BY id ASC");
while ($r = $res->fetch_assoc()) {
    $line = json_encode($r, JSON_UNESCAPED_SLASHES);
    hash_update($h, $line . "\n");
    $perRow[] = ['id' => (int)$r['id'], 'log_id' => (int)$r['log_id'], 'status' => $r['status'],
                 'attempts' => (int)$r['attempts'], 'sha256' => hash('sha256', $line)];
}
$out['outbox_digest_all'] = hash_final($h);
$out['outbox_per_row'] = $perRow;
$logs = [];
$res = $db->query("SELECT * FROM paylist_log WHERE id IN (918,919,920) ORDER BY id ASC");
while ($r = $res->fetch_assoc()) {
    $logs[] = ['id' => (int)$r['id'], 'match_status' => $r['match_status'],
               'applied_at' => $r['applied_at'], 'sha256' => hash('sha256', json_encode($r, JSON_UNESCAPED_SLASHES))];
}
$out['log_918_919_920'] = $logs;
$res = $db->query("SELECT COUNT(*) n FROM paylist_alert_outbox WHERE log_id IN (918,919,920)");
$out['alert_rows_for_918_919_920'] = (int)$res->fetch_assoc()['n'];
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
