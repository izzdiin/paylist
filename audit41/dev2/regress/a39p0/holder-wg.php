<?php
// Pemegang kunci nominal Audit39: tahan baris kunci N detik.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
$amount = (int)$argv[1]; $sleep = (float)$argv[2];
$db->begin_transaction();
$stmt = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES ('warganet', ?)");
$stmt->bind_param('i', $amount); $stmt->execute(); $stmt->close();
$stmt = $db->prepare("SELECT account FROM paylist_spent_amount_locks WHERE account='warganet' AND amount=? FOR UPDATE");
$stmt->bind_param('i', $amount); $stmt->execute(); $stmt->get_result()->fetch_assoc(); $stmt->close();
echo "HOLDER-LOCKED $amount\n"; flush();
usleep((int)($sleep * 1000000));
$db->commit();
echo "HOLDER-RELEASED $amount\n";
