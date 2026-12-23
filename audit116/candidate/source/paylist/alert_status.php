<?php
// Status outbox alert WA untuk operator (warganet staging): hitungan
// per status + daftar baris 'failed' agar kegagalan terlihat tanpa
// membuka DB. Sesi login + role administrator (gerbang yang sama
// dengan paylist_rematch.php). Hanya baca.
session_start();
header('Content-Type: application/json');
if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}
require __DIR__ . '/../db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!$db) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'db']);
    exit;
}
$roleStmt = $db->prepare("SELECT role FROM users WHERE username = ?");
$roleStmt->bind_param('s', $_SESSION['username']);
$roleStmt->execute();
$roleRow = $roleStmt->get_result()->fetch_assoc();
$roleStmt->close();
if (!$roleRow || !in_array($roleRow['role'], ['super administrator', 'administrator'], true)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden_role']);
    exit;
}
$counts = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'cancelled' => 0];
$res = $db->query("SELECT status, COUNT(*) AS n FROM paylist_alert_outbox GROUP BY status");
while ($r = $res->fetch_assoc()) { $counts[$r['status']] = (int)$r['n']; }
$failed = [];
$res = $db->query("SELECT id, log_id, attempts, last_error, created_at FROM paylist_alert_outbox WHERE status = 'failed' ORDER BY id DESC LIMIT 20");
while ($r = $res->fetch_assoc()) {
    $failed[] = ['id' => (int)$r['id'], 'log_id' => (int)$r['log_id'], 'attempts' => (int)$r['attempts'],
                 'last_error' => $r['last_error'], 'created_at' => $r['created_at']];
}
echo json_encode(['ok' => true, 'counts' => $counts, 'failed' => $failed]);
