<?php
// Stub gateway WA loopback Audit51: identitas + bukti HMAC rahasia stub.
// Rahasia dibaca dari /tmp/a51-stub-secret (600, dibuat runner per run,
// tidak dicetak). Mode dari /tmp/a51-stub-mode:
// success|fail500|malformed|identitybad|echobad|slow|veryslow
$mode = trim((string)@file_get_contents('/tmp/a51-stub-mode'));
$secret = trim((string)@file_get_contents('/tmp/a51-stub-secret'));
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$nonce = (string)($_SERVER['HTTP_X_A51_NONCE'] ?? '');
if ($path === '/identity') {
    header('Content-Type: application/json');
    if ($mode === 'identitybad') {
        echo json_encode(['identity' => 'BUKAN-STUB', 'proof' => str_repeat('0', 64)]);
        exit;
    }
    echo json_encode([
        'identity' => 'PAYLIST-WA-STUB-IDENTITY-v1',
        'proof' => hash_hmac('sha256', $nonce . '|PAYLIST-WA-STUB-IDENTITY-v1', $secret),
    ]);
    exit;
}
$body = file_get_contents('php://input');
file_put_contents('/tmp/a51-stub-hits.log', $body . "\n", FILE_APPEND);
@chmod('/tmp/a51-stub-hits.log', 0600);
header('Content-Type: application/json');
if ($mode === 'slow') { sleep(3); }
if ($mode === 'veryslow') { sleep(8); }
if ($mode === 'malformed') { echo 'BUKAN-JSON{{{'; exit; }
if ($mode === 'fail500') {
    http_response_code(500);
    echo json_encode(['code' => 'ERROR']);
    exit;
}
$generation = (string)($_SERVER['HTTP_X_A51_GENERATION'] ?? '');
$proof = $mode === 'echobad'
    ? str_repeat('0', 64)
    : hash_hmac('sha256', $nonce . '|' . $generation . '|SUCCESS', $secret);
echo json_encode(['code' => 'SUCCESS', 'proof' => $proof,
    'results' => ['message_id' => 'a51-stub-1', 'status' => 'sent']]);
