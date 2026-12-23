<?php
// Watchdog outbox MikroTik A34-MT (deV2 staging): cron tiap menit.
// - Reap baris 'sending' basi (>120 dtk, sama seperti reaper flush).
// - Flag pending mikrotik yang sudah jatuh tempo >15 menit (pekerja
//   tidak memproses: worker mati / anggaran habis terus).
// - Hitung provisioning overridden + failed (antrean operator).
// - Periksa heartbeat flush terakhir (stale >5 menit = worker tidak jalan).
// HANYA error_log + stdout. TIDAK mengirim WA/email. Hanya CLI.
// Keluar 0 bila sehat; 2 bila worker stale atau ada pending macet.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
// Audit38-D21: hanya boleh jalan di bawah fence persisten
// supervisor (token env cocok); langsung tanpa supervisor
// ditolak 126 agar jalur lama tidak bypass fence.
require_once __DIR__ . '/paylist_fence.php';
pf_child_gate('mikrotik_watchdog');
error_reporting(E_ALL & ~E_DEPRECATED);
require __DIR__ . '/../db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo date('c') . " db tidak tersedia\n"; exit(1); }

define('A34_WD_STUCK_MINUTES', 15);
define('A34_WD_HEARTBEAT_STALE_SECONDS', 300);

$anomaly = [];
// 1. Reap sending basi.
$db->query("UPDATE qris_effect_outbox SET status = 'pending', claimed_at = NULL, claim_token = NULL WHERE status = 'sending' AND claimed_at < (NOW() - INTERVAL 120 SECOND)");
$reaped = (int)$db->affected_rows;
if ($reaped > 0) error_log('[A34-WATCHDOG] reaped sending basi: ' . $reaped);
// 2. Pending mikrotik macet (jatuh tempo, dibuat >15 menit lalu).
$r = $db->query("SELECT COUNT(*) AS n, MIN(created_at) AS tertua FROM qris_effect_outbox WHERE kind = 'mikrotik' AND status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()) AND created_at < (NOW() - INTERVAL " . A34_WD_STUCK_MINUTES . " MINUTE)");
$stuck = $r ? $r->fetch_assoc() : ['n' => 0, 'tertua' => null];
$stuckN = (int)($stuck['n'] ?? 0);
if ($stuckN > 0) {
    $msg = 'pending mikrotik macet: ' . $stuckN . ' (tertua ' . ($stuck['tertua'] ?? '?') . ')';
    $anomaly[] = $msg;
    error_log('[A34-WATCHDOG] ' . $msg);
}
// 3. Antrean operator: overridden + failed.
$r = $db->query("SELECT status, COUNT(*) AS n FROM qris_mikrotik_provisioning WHERE status IN ('overridden','failed') GROUP BY status");
$prov = ['overridden' => 0, 'failed' => 0];
if ($r) while ($row = $r->fetch_assoc()) $prov[$row['status']] = (int)$row['n'];
if ($prov['overridden'] > 0) error_log('[A34-WATCHDOG] provisioning overridden (perlu tinjau operator): ' . $prov['overridden']);
if ($prov['failed'] > 0) error_log('[A34-WATCHDOG] provisioning failed (perlu requeue operator): ' . $prov['failed']);
// 4. Heartbeat worker.
$hbStale = true;
$hbAt = null;
$r = $db->query("SELECT last_flush_at, TIMESTAMPDIFF(SECOND, last_flush_at, NOW()) AS umur FROM qris_effect_worker_heartbeat WHERE kind = 'effect' LIMIT 1");
if ($r && ($row = $r->fetch_assoc())) {
    $hbAt = $row['last_flush_at'];
    $hbStale = ((int)$row['umur'] > A34_WD_HEARTBEAT_STALE_SECONDS);
}
if ($hbStale) {
    $msg = 'worker effect tidak jalan: heartbeat terakhir ' . ($hbAt ?? 'tidak ada');
    $anomaly[] = $msg;
    error_log('[A34-WATCHDOG] ' . $msg);
}
$out = [
    'reaped' => $reaped,
    'stuck_pending_mikrotik' => $stuckN,
    'provisioning_overridden' => $prov['overridden'],
    'provisioning_failed' => $prov['failed'],
    'heartbeat_at' => $hbAt,
    'heartbeat_stale' => $hbStale,
    'anomaly' => $anomaly,
];
echo date('c') . ' a34_watchdog ' . json_encode($out, JSON_UNESCAPED_UNICODE) . "\n";
exit($anomaly ? 2 : 0);
