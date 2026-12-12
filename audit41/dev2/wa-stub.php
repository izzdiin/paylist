<?php
file_put_contents('/tmp/a41-wa-stub.log', $_SERVER['REQUEST_URI'] . ' ' . json_encode($_POST) . "\n", FILE_APPEND);
header('Content-Type: application/json');
echo json_encode(['results' => ['status' => true, 'message_id' => 'a41d-stub-1']]);
