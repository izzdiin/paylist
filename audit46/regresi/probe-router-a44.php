<?php
// Audit44 fake probe HTTP (dalam container, 127.0.0.1:8899).
// Mode dari /tmp/a44-probe-mode: ok|wrong-body|wrong-code.
$mode = trim((string)@file_get_contents('/tmp/a44-probe-mode'));
if ($mode === 'wrong-body') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'MAINTENANCE']);
} elseif ($mode === 'wrong-code') {
    http_response_code(200);
    echo json_encode(['ok' => false, 'error' => 'C2_FENCE']);
} else {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'C2_FENCE', 'message' => 'fake probe audit44']);
}
