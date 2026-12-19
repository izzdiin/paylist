<?php
// Stub gateway WA loopback Audit50 + endpoint identitas terpaku.
// Mode dari /tmp/a50-stub-mode: success|fail500|malformed|identitybad
$mode = trim((string)@file_get_contents('/tmp/a50-stub-mode'));
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/identity') {
    header('Content-Type: text/plain');
    echo $mode === 'identitybad' ? 'BUKAN-STUB' : 'PAYLIST-WA-STUB-IDENTITY-v1';
    exit;
}
$body = file_get_contents('php://input');
file_put_contents('/tmp/a50-stub-hits.log', $body . "\n", FILE_APPEND);
@chmod('/tmp/a50-stub-hits.log', 0600);
header('Content-Type: application/json');
if ($mode === 'malformed') { echo 'BUKAN-JSON{{{'; exit; }
if ($mode === 'fail500') { http_response_code(500); echo json_encode(['code' => 'ERROR']); exit; }
echo json_encode(['code' => 'SUCCESS', 'results' => ['message_id' => 'a50-stub-1', 'status' => 'sent']]);
