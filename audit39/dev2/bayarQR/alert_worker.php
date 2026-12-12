<?php
// Worker alert WA terjadwal (deV2 staging): satu putaran flush terbatas
// (maks 5 kirim per putaran oleh qris_alert_flush) TANPA bergantung pada
// lalu lintas notify. Dijalankan cron host lewat docker exec.
// Hanya CLI; menghormati qris_alert_config.enabled; mencetak ringkasan
// satu baris untuk log cron (visibilitas putaran + kegagalan).
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
// Audit38-D21: hanya boleh jalan di bawah fence persisten
// supervisor (token env cocok); langsung tanpa supervisor
// ditolak 126 agar jalur lama tidak bypass fence.
require_once __DIR__ . '/paylist_fence.php';
pf_child_gate('alert_worker');
if (file_exists(__DIR__ . '/C2_FENCE')) { echo date('c') . " C2_FENCE aktif - putaran dilewati\n"; exit(0); }
error_reporting(E_ALL & ~E_DEPRECATED);
require __DIR__ . '/../db_config.php';
$db = $conn ?? ($mysqli ?? null);
require_once __DIR__ . '/qris_match.php';
$cfg = $db->query("SELECT enabled FROM qris_alert_config ORDER BY id ASC LIMIT 1")->fetch_assoc();
if (!$cfg || (int)$cfg['enabled'] !== 1) { echo date('c') . " alert nonaktif, lewati\n"; exit; }
// Audit37: deadline lunak putaran alert 40 dtk (pagar keras
// supervisor run_bounded.php di cron).
$stats = qris_alert_flush($db, microtime(true) + 40);
$failed = $db->query("SELECT COUNT(*) AS n FROM qris_alert_outbox WHERE status = 'failed'")->fetch_assoc()['n'];
echo date('c') . ' flush ' . json_encode($stats) . ' failed_total=' . $failed . "\n";
