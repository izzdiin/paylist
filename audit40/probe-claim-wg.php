<?php
// Probe errno klaim spent wg di bawah holder kunci nominal (staging).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db = $conn ?? ($mysqli ?? null);
$mode = $argv[1] ?? '';
$amount = 799001;
if ($mode === 'holder') {
    $db->begin_transaction();
    $s = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES ('warganet', ?)");
    $s->bind_param('i', $amount); $s->execute(); $s->close();
    $s = $db->prepare("SELECT account FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=? FOR UPDATE");
    $s->bind_param('i', $amount); $s->execute(); $s->get_result()->fetch_assoc(); $s->close();
    echo "HOLDER-LOCKED\n"; flush();
    sleep(3);
    $db->commit();
    echo "HOLDER-RELEASED\n";
    exit(0);
}
if ($mode === 'raw') {
    $db->query("SET SESSION innodb_lock_wait_timeout=1");
    $db->begin_transaction();
    try {
        $s = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES ('warganet', ?)");
        $s->bind_param('i', $amount); $s->execute(); echo "insert ok affected=" . $s->affected_rows . "\n"; $s->close();
        $s = $db->prepare("SELECT account FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=? FOR UPDATE");
        $s->bind_param('i', $amount); $s->execute(); var_dump($s->get_result()->fetch_assoc()); $s->close();
    } catch (Throwable $e) {
        echo "EXC class=" . get_class($e) . " code=" . var_export($e->getCode(), true)
           . " errno=" . $db->errno . " msg=" . $e->getMessage() . "\n";
    }
    $db->rollback();
    exit(0);
}
if ($mode === 'claim') {
    $db->query("SET SESSION innodb_lock_wait_timeout=1");
    $db->begin_transaction();
    $r = paylist_claim_spent($db, 999999001, $amount, null, 999999001, 'A40-PROBE');
    echo "claim=" . json_encode($r) . " errno=" . $db->errno . "\n";
    $db->rollback();
    exit(0);
}
if ($mode === 'cleanup') {
    $db->query("DELETE FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=$amount");
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx='A40-PROBE'");
    echo "cleanup done\n";
    exit(0);
}
echo "mode?\n"; exit(2);
