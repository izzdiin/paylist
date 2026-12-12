<?php
// Runner Audit39 wg: apply barrier | claim-race barrier.
error_reporting(E_ALL & ~E_DEPRECATED);
$mode = $argv[1] ?? ''; $epoch = (float)($argv[2] ?? 0);
while (microtime(true) < $epoch) usleep(1000);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if ($mode === 'apply') {
    require_once '/var/www/html/paylist/paylist_apply.php';
    $r = paylist_apply_payment($db, (int)$argv[3]);
    echo "APPLY " . json_encode($r) . "\n"; exit(0);
}
if ($mode === 'claim') {
    $db->begin_transaction();
    try {
        $db->query("INSERT IGNORE INTO paylist_spent_amount_locks (account,amount) VALUES ('a39-race',987654039)");
        $r = $db->query("SELECT account FROM paylist_spent_amount_locks WHERE account='a39-race' AND amount=987654039 FOR UPDATE");
        $r->fetch_assoc();
        $chk = $db->query("SELECT log_id FROM paylist_spent_claims WHERE account='a39-race' AND amount=987654039 AND log_id<>0 LIMIT 1");
        if ($chk->fetch_assoc()) { $db->rollback(); echo "KALAH konflik-terlihat\n"; exit; }
        $fp = hash('sha256', 'a39');
        $stmt = $db->prepare("INSERT INTO paylist_spent_claims (account,amount,identity_key,log_id,fingerprint_hash) VALUES ('a39-race',987654039,'noref',987654039,?)");
        $stmt->bind_param('s', $fp); $ok = $stmt->execute(); $db->commit();
        echo $ok ? "MENANG\n" : "KALAH execute-false\n";
    } catch (Throwable $e) { try { $db->rollback(); } catch (Throwable $x) {} echo "KALAH " . $e->getCode() . " " . $e->getMessage() . "\n"; }
    exit(0);
}
echo "mode tidak dikenal\n"; exit(2);
