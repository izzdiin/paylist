<?php
// Worker outbox efek luar QRIS (deV2 staging): satu putaran terbatas
// (maks 5 baris) tanpa bergantung lalu lintas notify.
// Dijalankan cron host lewat docker exec. Hanya CLI.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
// Audit38-D21: hanya boleh jalan di bawah fence persisten
// supervisor (token env cocok); langsung tanpa supervisor
// ditolak 126 agar jalur lama tidak bypass fence.
require_once __DIR__ . '/paylist_fence.php';
pf_child_gate('effect_worker');
if (file_exists(__DIR__ . '/C2_FENCE')) { echo date('c') . " C2_FENCE aktif - putaran dilewati\n"; exit(0); }
error_reporting(E_ALL & ~E_DEPRECATED);
require __DIR__ . '/../db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo date('c') . " db tidak tersedia\n"; exit(1); }
require_once __DIR__ . '/effect_outbox.php';
// A34-MT: anggaran terpisah per kind (default mt 2 / wa 2 / email 1);
// bisa diubah per panggilan: --mt=N --wa=N --email=N.
$budgetsA34 = ['mikrotik' => 2, 'wa' => 2, 'email' => 1];
// Audit37: deadline lunak putaran (detik, default 40). Flush berhenti
// mengklaim baris baru melewati deadline; pagar keras = supervisor
// run_bounded.php di cron (TERM grup 45 dtk, KILL grup +5 dtk).
$deadlineSeconds = 40;
foreach (array_slice($argv ?? [], 1) as $a34arg) {
    if (preg_match('/^--(mikrotik|mt|wa|email)=(\d+)$/', $a34arg, $m34)) { $k34 = ($m34[1] === 'mt') ? 'mikrotik' : $m34[1]; $budgetsA34[$k34] = max(0, min(20, (int)$m34[2])); }
    elseif (preg_match('/^--deadline-seconds=(\d+)$/', $a34arg, $m34)) { $deadlineSeconds = max(1, min(50, (int)$m34[1])); }
}
$stats = qris_effect_flush($db, $budgetsA34, microtime(true) + $deadlineSeconds);
$failed = $db->query("SELECT COUNT(*) AS n FROM qris_effect_outbox WHERE status = 'failed'")->fetch_assoc()['n'];
$pending = $db->query("SELECT COUNT(*) AS n FROM qris_effect_outbox WHERE status IN ('pending','sending')")->fetch_assoc()['n'];
echo date('c') . ' effect_flush ' . json_encode($stats) . ' failed_total=' . $failed . ' pending_total=' . $pending . "\n";
