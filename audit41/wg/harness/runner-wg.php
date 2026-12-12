<?php
// Runner Audit41 wg: panggil finance/manual_in.php subprocess.
// argv: method username csrfMode pelId paymentId operationKey [tz via env]
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
[$method, $username, $csrfMode, $pel, $payId, $opKey] = [
    $argv[1] ?? 'POST', $argv[2] ?? '', $argv[3] ?? 'valid',
    $argv[4] ?? '0', $argv[5] ?? '0', $argv[6] ?? ''];
if ($username !== '-') {
    session_id('a41' . md5($username . $method . $csrfMode . $pel . $payId . $opKey . getmypid()));
    session_start();
    $_SESSION['username'] = $username;
    $_SESSION['csrf_token'] = 'a41-token-fixture';
}
$_SERVER['REQUEST_METHOD'] = $method;
$_POST = ['nama' => 'HACK-NAMA', 'layanan' => 'HACK-LAYANAN', 'tagihan' => '1',
          'tanggal_pembayaran' => '2000-01-01', 'override' => '1', 'force' => '1',
          'force_manual' => '1', 'bypass_409' => '1'];
if ($pel !== '-') $_POST['id'] = (string)$pel;
if ($payId !== '-') $_POST['payment_id'] = (string)$payId;
if ($opKey !== '-') $_POST['operation_key'] = (string)$opKey;
if ($csrfMode === 'valid') $_POST['csrf_token'] = 'a41-token-fixture';
if ($csrfMode === 'invalid') $_POST['csrf_token'] = 'token-salah';
$_GET = ['override' => '1'];
register_shutdown_function(function () {
    $buf = '';
    while (ob_get_level() > 0) { $buf = ob_get_clean() . $buf; }
    if (preg_match('/\{.*\}/s', $buf, $m)) echo $m[0];
    $code = http_response_code();
    echo "\nCODE=" . ($code === false || $code === 0 ? 200 : $code) . "\n";
});
ob_start();
chdir('/var/www/html/finance');
include '/var/www/html/finance/manual_in.php';
