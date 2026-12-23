<?php
// Audit73 stub terisolasi captcha + WA (container deV2, 127.0.0.1).
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
file_put_contents('/tmp/a73-stub-hits.log', $uri . "\n", FILE_APPEND);
header('Content-Type: application/json');
if ($uri === '/siteverify') {
    echo json_encode(['success' => (($_POST['response'] ?? '') === 'a73-ok')]);
} elseif ($uri === '/send/message') {
    echo json_encode(['results' => ['message_id' => 'a73-stub-wa', 'status' => 'sent']]);
} else {
    http_response_code(404);
    echo json_encode(['error' => 'stub path tidak dikenal']);
}
