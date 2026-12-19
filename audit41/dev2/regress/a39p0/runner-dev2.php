<?php
// Runner Audit39 deV2: panggil finance/in.php sebagai subprocess.
// argv: method username csrfMode(valid|missing|invalid) pelId
// Output buffering + shutdown: endpoint exit() di jalur negatif,
// dan notice session_start ganda tidak boleh merusak kode HTTP.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
[$method, $username, $csrfMode, $pel] = [$argv[1] ?? 'POST', $argv[2] ?? '', $argv[3] ?? 'valid', $argv[4] ?? '0'];
$_SERVER['REQUEST_METHOD'] = $method;
if ($username !== '-') {
    session_id('a39' . md5($username . $method . $csrfMode));
    session_start();
    $_SESSION['username'] = $username;
    $_SESSION['api_host'] = ''; $_SESSION['api_username'] = ''; $_SESSION['api_password'] = '';
    $_SESSION['csrf_token'] = 'a39-token-fixture';
}
// Audit41: UI menunjuk invoice eksplisit; runner memilih UNPAID
// tertua sebagai target form + operation_key unik per render.
require '/var/www/html/db_config.php';
$profRow = $conn->query("SELECT id FROM proforma WHERE id_pelanggan=" . (int)$pel . " AND status='UNPAID' ORDER BY tanggal_terbit ASC, id ASC LIMIT 1")->fetch_assoc();
$_POST = ['id' => (string)$pel, 'proforma_id' => (string)($profRow['id'] ?? 0),
          'operation_key' => 'a39-regress-' . bin2hex(random_bytes(8)),
          'nama' => 'HACK-NAMA', 'layanan' => 'HACK-LAYANAN',
          'tagihan' => '1', 'tanggal_pembayaran' => '2000-01-01'];
if ($csrfMode === 'valid') $_POST['csrf_token'] = 'a39-token-fixture';
if ($csrfMode === 'invalid') $_POST['csrf_token'] = 'token-salah';
$_GET = ['id' => (string)$pel, 'tagihan' => '1'];
register_shutdown_function(function () {
    $buf = '';
    while (ob_get_level() > 0) { $buf = ob_get_clean() . $buf; }
    if (preg_match('/\{.*\}/s', $buf, $m)) echo $m[0];
    $code = http_response_code();
    echo "\nCODE=" . ($code === false || $code === 0 ? 200 : $code) . "\n";
});
ob_start();
chdir('/var/www/html/finance');
include '/var/www/html/finance/in.php';
