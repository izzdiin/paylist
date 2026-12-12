<?php
// P2 Audit37: pertumbuhan scan sidik tanpa indeks.
// Query cermin qris_spent_source/qris_durable_spent_source/
// qris_notiftime_repost_source (idx_amount membantu, raw_title/
// raw_text tanpa indeks) vs lookup klaim PK qris_spent_claims.
// Tabel nyata (read-only) + tabel TEMPORARY sintetis session-only.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB TIDAK TERSEDIA\n"; exit(1); }
require '/var/www/html/bayarQR/qris_match.php';

function explain($db, $sql) {
    $r = $db->query("EXPLAIN " . $sql);
    if (!$r) return "EXPLAIN gagal: " . $db->error;
    $out = [];
    while ($row = $r->fetch_assoc()) $out[] = json_encode($row);
    return implode("\n", $out);
}
function timing($label, $fn, $iters) {
    $t0 = microtime(true); $res = null;
    for ($i = 0; $i < $iters; $i++) $res = $fn();
    $ms = (microtime(true) - $t0) * 1000;
    printf("%s iters=%d total_ms=%.2f per_call_ms=%.3f hasil=%s\n", $label, $iters, $ms, $ms / $iters, json_encode($res));
}
$n = (int)$db->query("SELECT COUNT(*) n FROM qris_notif_log")->fetch_assoc()['n'];
$amtRow = $db->query("SELECT amount, COUNT(*) c FROM qris_notif_log GROUP BY amount ORDER BY c DESC LIMIT 1")->fetch_assoc();
echo "tabel nyata qris_notif_log rows=$n nominal_terpadat={$amtRow['amount']} count={$amtRow['c']}\n";
$sample = $db->query("SELECT id, amount, raw_title, raw_text, source_pkg, received_at, notif_time FROM qris_notif_log WHERE applied_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch_assoc();
echo "sampel ter-apply amount={$sample['amount']} pkg={$sample['source_pkg']}\n";
$esc = fn($v) => $db->real_escape_string((string)$v);
echo "EXPLAIN spent_source-like:\n" . explain($db, "SELECT id FROM qris_notif_log WHERE amount={$sample['amount']} AND raw_title='{$esc($sample['raw_title'])}' AND raw_text='{$esc($sample['raw_text'])}' AND applied_at IS NOT NULL ORDER BY applied_at ASC LIMIT 1") . "\n";
echo "EXPLAIN klaim PK:\n" . explain($db, "SELECT log_id FROM qris_spent_claims WHERE account='qris-pool' AND claim_key='" . qris_spent_claim_key('qris-pool', (int)$sample['amount']) . "' LIMIT 1") . "\n";
timing('nyata durable_spent_source', fn() => qris_durable_spent_source($db, $sample), 200);
timing('nyata spent_source_72jam', fn() => qris_spent_source($db, $sample), 200);
timing('nyata spent_claim_lookup', fn() => qris_spent_claim_lookup($db, 'qris-pool', (int)$sample['amount']), 200);

// Sintetis TEMPORARY 100k: nominal menyebar, 500 baris senominal target.
$db->query("CREATE TEMPORARY TABLE a37_scan_synth (id INT PRIMARY KEY AUTO_INCREMENT, amount BIGINT, raw_title VARCHAR(255), raw_text TEXT, source_pkg VARCHAR(128), applied_at DATETIME NULL, KEY idx_amount (amount))");
$ins = $db->prepare("INSERT INTO a37_scan_synth (amount, raw_title, raw_text, source_pkg, applied_at) VALUES (?, ?, ?, ?, NOW())");
$targetAmt = 987654321;
$db->begin_transaction();
for ($i = 0; $i < 100000; $i++) {
    $amt = ($i % 200 === 0) ? $targetAmt : 100000 + ($i % 50000);
    $title = 'Pembayaran QRIS statis diterima';
    $text = 'Rp ' . number_format($amt, 0, ',', '.') . ' di Intermedia Network Solution. Lihat detail';
    $pkg = 'com.gojek.gopaymerchant';
    $ins->bind_param('isss', $amt, $title, $text, $pkg);
    $ins->execute();
}
$db->commit();
$ins->close();
$cnt = (int)$db->query("SELECT COUNT(*) n FROM a37_scan_synth WHERE amount=$targetAmt")->fetch_assoc()['n'];
echo "sintetis rows=100000 senominal_target=$cnt\n";
echo "EXPLAIN sintetis spent-like:\n" . explain($db, "SELECT id FROM a37_scan_synth WHERE amount=$targetAmt AND raw_title='Pembayaran QRIS statis diterima' AND raw_text LIKE '%987.654.321%' AND applied_at IS NOT NULL ORDER BY applied_at ASC LIMIT 1") . "\n";
$sql = "SELECT id FROM a37_scan_synth WHERE amount=$targetAmt AND raw_title='Pembayaran QRIS statis diterima' AND raw_text='Rp 987.654.321 di Intermedia Network Solution. Lihat detail' AND applied_at IS NOT NULL ORDER BY applied_at ASC LIMIT 1";
timing('sintetis scan senominal', function () use ($db, $sql) { $r = $db->query($sql); return $r ? $r->fetch_assoc() : null; }, 200);
$db->query("DROP TEMPORARY TABLE a37_scan_synth");
echo "tabel temporary di-drop, sesi selesai\n";
