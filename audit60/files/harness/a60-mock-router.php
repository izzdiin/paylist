<?php
// Mock Status API Midtrans audit60. Kunci fixture sandbox, hanya
// loopback di dalam container, mode uji eksplisit. Skenario per
// order di /tmp/a60-mock-scenario.json: field respons + _http,
// _delay_ms, _redirect.
$key = getenv('A60_MOCK_KEY') ?: 'A60-SANDBOX-FIXTURE-KEY';
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$expect = 'Basic ' . base64_encode($key . ':');
file_put_contents('/tmp/a60-mock-last-auth.txt', hash_equals($expect, $auth) ? 'AUTH-OK' : 'AUTH-BAD');
file_put_contents('/tmp/a60-mock-last-uri.txt', (string)($_SERVER['REQUEST_URI'] ?? ''));
if (!hash_equals($expect, $auth)) { http_response_code(401); echo json_encode(['status_code' => '401']); exit; }
if (!preg_match('#^/v2/(.+)/status$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) {
    http_response_code(404); echo json_encode(['status_code' => '404']); exit;
}
$order = urldecode($m[1]);
$scenario = json_decode((string)@file_get_contents('/tmp/a60-mock-scenario.json'), true);
$cfg = is_array($scenario) && isset($scenario[$order]) && is_array($scenario[$order]) ? $scenario[$order] : [];
if (!empty($cfg['_delay_ms'])) usleep((int)$cfg['_delay_ms'] * 1000);
if (!empty($cfg['_redirect'])) { header('Location: ' . $cfg['_redirect']); http_response_code(302); exit; }
if (!empty($cfg['_http']) && (int)$cfg['_http'] !== 200) {
    http_response_code((int)$cfg['_http']);
    echo json_encode(['status_code' => (string)(int)$cfg['_http']]);
    exit;
}
$resp = array_merge([
    'order_id' => $order,
    'status_code' => '200',
    'transaction_status' => 'settlement',
    'payment_type' => 'bank_transfer',
    'gross_amount' => '0.00',
    'currency' => 'IDR',
    'fraud_status' => 'accept',
    'transaction_id' => 'A60-TXN-' . $order,
    'settlement_time' => date('Y-m-d H:i:s'),
    'transaction_time' => date('Y-m-d H:i:s'),
], array_filter($cfg, function ($k) { return $k[0] !== '_'; }, ARRAY_FILTER_USE_KEY));
$resp['order_id'] = $order;
if (!isset($cfg['signature_key'])) {
    $resp['signature_key'] = hash('sha512', $resp['order_id'] . $resp['status_code'] . $resp['gross_amount'] . $key);
}
header('Content-Type: application/json');
echo json_encode($resp);
