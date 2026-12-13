<?php
// Stub gateway WA loopback Audit49. Mode dari /tmp/a49-stub-mode.
$mode = trim((string)@file_get_contents('/tmp/a49-stub-mode'));
$body = file_get_contents('php://input');
file_put_contents('/tmp/a49-stub-hits.log', $body . "\n", FILE_APPEND);
header('Content-Type: application/json');
if ($mode === 'timeout') { sleep(12); }
if ($mode === 'malformed') { echo 'BUKAN-JSON{{{'; exit; }
if ($mode === 'fail500') { http_response_code(500); echo json_encode(['code' => 'ERROR']); exit; }
if ($mode === 'empty') { echo ''; exit; }
echo json_encode(['code' => 'SUCCESS', 'results' => ['message_id' => 'a49-stub-1', 'status' => 'sent']]);
