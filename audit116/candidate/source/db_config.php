<?php
// Audit109-A CANDIDATE — db_config fail-closed staging deV2.
// STATUS: kandidat staging/iso saja. BELUM dideploy, BELUM cutover.
// Nama berkas = nama INSTALL final (db_config.php). Peta install:
// candidate/db_config.php  -> /var/www/html/db_config.php
// candidate/env_loader.php -> /var/www/html/env_loader.php
// Require di bawah persis __DIR__.'/env_loader.php' (berkas pasangan
// install yang sama); tidak ada nama kandidat terpisah yang tersisa.
//
// Fallback default produksi lama dihapus: .env hilang/tidak terbaca/
// malformed/target salah = berhenti SEBELUM koneksi, CLI exit nonzero,
// web 503 generik. Satu call site koneksi, tanpa retry/fallback/
// downgrade TLS. Warning driver ditekan (@ + MYSQLI_REPORT_OFF) agar
// pesan mysqli (host/user) tidak bocor ke klien/log; error generik saja.

require_once(__DIR__ . '/env_loader.php');

if (defined('DB_HOST') || defined('DB_NAME') || defined('DB_USERNAME')
    || defined('DB_PASSWORD')) {
    a109_config_fail('A109-CFG-PREDEFINED');
}

$a109 = a109_load_validated_target(A109_ENV_PATH);
if (!$a109['ok']) {
    a109_config_fail($a109['code']);
}
$a109Target = $a109['target'];

if ($a109Target['tls_mode'] === 'require-verify') {
    $caPerms = is_file(A109_TLS_CA_PATH) && !is_link(A109_TLS_CA_PATH)
        ? @fileperms(A109_TLS_CA_PATH) : false;
    if ($caPerms === false || !is_readable(A109_TLS_CA_PATH)
        || ($caPerms & 0444) === 0 || ($caPerms & 0022) !== 0) {
        a109_config_fail('A109-CFG-TLS-CA-FILE');
    }
}

define('DB_HOST', $a109Target['hostport']);
define('DB_USERNAME', $a109Target['user']);
define('DB_PASSWORD', $a109Target['password']);
define('DB_NAME', $a109Target['schema']);
define('DB_HOST_ONLY', $a109Target['host']);
define('DB_PORT_INT', $a109Target['port']);
define('DB_CONFIG_PHASE', $a109Target['phase']);
define('DB_ROLE', $a109Target['role']);

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @mysqli_init();
if ($conn === false) {
    a109_config_fail('A109-DB-INIT');
}
@mysqli_options($conn, MYSQLI_OPT_CONNECT_TIMEOUT, 5);

$a109Flags = 0;
if ($a109Target['tls_mode'] === 'require-verify') {
    if (!@mysqli_ssl_set($conn, null, null, A109_TLS_CA_PATH, null, null)) {
        a109_config_fail('A109-DB-TLS-SET');
    }
    $a109Flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT;
}

// Satu-satunya call site koneksi. Kegagalan = berhenti (CLI nonzero /
// web 503); tidak dicoba ulang tanpa TLS, ke host lain, atau user lain.
$a109Connected = @mysqli_real_connect(
    $conn,
    $a109Target['host'],
    $a109Target['user'],
    $a109Target['password'],
    $a109Target['schema'],
    $a109Target['port'],
    null,
    $a109Flags
);
if (!$a109Connected) {
    a109_config_fail('A109-DB-CONNECT');
}

$a109IdResult = @mysqli_query(
    $conn,
    'SELECT DATABASE() AS db, CURRENT_USER() AS cu, '
    . 'VERSION() AS ver, @@port AS prt, @@server_id AS sid'
);
$a109IdRow = $a109IdResult ? @mysqli_fetch_assoc($a109IdResult) : null;
$a109Cipher = null;
$a109CipherResult = @mysqli_query(
    $conn,
    "SHOW SESSION STATUS LIKE 'Ssl_cipher'"
);
if ($a109CipherResult) {
    $a109CipherRow = @mysqli_fetch_assoc($a109CipherResult);
    $a109Cipher = isset($a109CipherRow['Value'])
        ? $a109CipherRow['Value'] : null;
}
$a109Identity = a109_verify_identity($a109IdRow, $a109Cipher, $a109Target);
if (!$a109Identity['ok']) {
    @mysqli_close($conn);
    a109_config_fail($a109Identity['code']);
}

if (!@mysqli_set_charset($conn, 'utf8mb4')) {
    @mysqli_close($conn);
    a109_config_fail('A109-DB-CHARSET');
}

unset($a109, $a109Target, $a109Flags, $a109Connected, $a109IdResult,
    $a109IdRow, $a109Cipher, $a109CipherResult, $a109CipherRow,
    $a109Identity, $caPerms);
