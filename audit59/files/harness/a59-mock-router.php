<?php
// Mock Status API Midtrans staging audit59. Kunci fixture sandbox,
// bukan kredensial produksi; hanya loopback di dalam container.
$key = getenv('A59_MOCK_KEY') ?: 'A59-SANDBOX-FIXTURE-KEY';
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$expect = 'Basic ' . base64_encode($key . ':');
file_put_contents('/tmp/a59-mock-last-auth.txt', hash_equals($expect, $auth) ? 'AUTH-OK' : 'AUTH-BAD');
if (!hash_equals($expect, $auth)) { http_response_code(401); echo json_encode(['status_code'=>'401']); exit; }
if (!preg_match('#^/v2/(.+)/status$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) {
    http_response_code(404); echo json_encode(['status_code'=>'404']); exit;
}
$order = urldecode($m[1]);
$scenario = json_decode((string)@file_get_contents('/tmp/a59-mock-scenario.json'), true);
$cfg = is_array($scenario) && isset($scenario[$order]) && is_array($scenario[$order]) ? $scenario[$order] : [];
$resp = array_merge([
    'order_id' => $order,
    'status_code' => '200',
    'transaction_status' => 'settlement',
    'payment_type' => 'bank_transfer',
    'gross_amount' => '0.00',
    'currency' => 'IDR',
    'fraud_status' => 'accept',
    'settlement_time' => date('Y-m-d H:i:s'),
], $cfg);
$resp['order_id'] = $order;
if (!isset($cfg['signature_key'])) {
    $resp['signature_key'] = hash('sha512', $resp['order_id'] . $resp['status_code'] . $resp['gross_amount'] . $key);
}
header('Content-Type: application/json');
echo json_encode($resp);
