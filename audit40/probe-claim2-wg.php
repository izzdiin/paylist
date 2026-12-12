<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db = $conn ?? ($mysqli ?? null);
$mode = $argv[1] ?? '';
$amount = 799002;
if ($mode === 'holder') {
    $db->begin_transaction();
    $s = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES ('warganet', ?)");
    $s->bind_param('i', $amount); $s->execute(); $s->close();
    $s = $db->prepare("SELECT account FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=? FOR UPDATE");
    $s->bind_param('i', $amount); $s->execute(); $s->get_result()->fetch_assoc(); $s->close();
    echo "HOLDER-LOCKED\n"; flush(); usleep(2500000); $db->commit(); echo "HOLDER-RELEASED\n"; exit(0);
}
if ($mode === 'cleanup') {
    $db->query("DELETE FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=$amount");
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx='A40-PROBE2'");
    echo "cleanup done\n"; exit(0);
}
// mode holdclaim
$GLOBALS['t0']=microtime(true);
$db->query("SET SESSION innodb_lock_wait_timeout=1");
for ($att=1;$att<=3;$att++) {
echo "attempt $att t=" . round(microtime(true)-$GLOBALS['t0'],2) . "\n";
$db->begin_transaction();
try {
    $rel = paylist_manual_release_row($db, 999999002);
    echo "release=" . json_encode($rel) . "\n";
    $hold = paylist_manual_ledger_hold($db, $amount, 999999870, 710000, 'A39-DL1');
    echo "hold=" . json_encode($hold) . "\n";
    // raw insert/select agar errno terlihat
    $s = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES ('warganet', ?)");
    $s->bind_param('i', $amount); $s->execute(); echo "insert ok affected=" . $s->affected_rows . "\n"; $s->close();
    $s = $db->prepare("SELECT account FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=? FOR UPDATE");
    $s->bind_param('i', $amount); $s->execute(); var_dump($s->get_result()->fetch_assoc()); $s->close();
} catch (Throwable $e) {
    echo "EXC class=" . get_class($e) . " code=" . var_export($e->getCode(), true)
       . " errno=" . $db->errno . " msg=" . $e->getMessage() . "\n";
}
$db->rollback(); usleep(75000); }
