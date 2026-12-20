<?php
// Audit108-A CANDIDATE — db_config fail-closed staging deV2.
// STATUS: kandidat staging/iso saja. BELUM dideploy, BELUM cutover.
// Menggantikan db_config.php hanya pada cutover ber-GO owner eksplisit
// + hold terverifikasi (re-audit 7878066769 butir 1).
//
// Menghapus fallback default produksi lama: bila .env wajib hilang/
// tidak terbaca/malformed/target salah, proses berhenti SEBELUM koneksi
// apa pun dibuka. Tidak ada host/schema/user default, tidak ada koneksi
// alternatif, tidak ada retry ke target lain, tidak ada downgrade TLS.

require_once(__DIR__ . '/env_loader_failclosed.php');

if (defined('DB_HOST') || defined('DB_NAME') || defined('DB_USERNAME')) {
    a108_config_fail('A108-CFG-PREDEFINED');
}

$a108 = a108_load_validated_target(A108_ENV_PATH);
if (!$a108['ok']) {
    a108_config_fail($a108['code']);
}
$a108Target = $a108['target'];

// Pre-connect: pada mode require-verify, CA wajib ada persis di path
// terpin, bukan symlink, terbaca, tidak writable group/other.
if ($a108Target['tls_mode'] === 'require-verify') {
    $caPerms = is_file(A108_TLS_CA_PATH) && !is_link(A108_TLS_CA_PATH)
        ? fileperms(A108_TLS_CA_PATH) : false;
    if ($caPerms === false || !is_readable(A108_TLS_CA_PATH)
        || ($caPerms & 0022) !== 0) {
        a108_config_fail('A108-CFG-TLS-CA-FILE');
    }
}

define('DB_HOST', $a108Target['hostport']);
define('DB_USERNAME', $a108Target['user']);
define('DB_PASSWORD', $a108Target['password']);
define('DB_NAME', $a108Target['schema']);
define('DB_HOST_ONLY', $a108Target['host']);
define('DB_PORT_INT', $a108Target['port']);

mysqli_report(MYSQLI_REPORT_OFF);
$conn = mysqli_init();
if ($conn === false) {
    a108_config_fail('A108-DB-INIT');
}
mysqli_options($conn, MYSQLI_OPT_CONNECT_TIMEOUT, 5);

$a108Flags = 0;
if ($a108Target['tls_mode'] === 'require-verify') {
    mysqli_ssl_set($conn, null, null, A108_TLS_CA_PATH, null, null);
    $a108Flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT;
}

// Satu-satunya call site koneksi. Kegagalan = berhenti; tidak dicoba
// ulang tanpa TLS dan tidak dicoba ke host/schema lain.
$a108Connected = mysqli_real_connect(
    $conn,
    $a108Target['host'],
    $a108Target['user'],
    $a108Target['password'],
    $a108Target['schema'],
    $a108Target['port'],
    null,
    $a108Flags
);
if (!$a108Connected) {
    a108_config_fail('A108-DB-CONNECT');
}

// Identitas terautentikasi diverifikasi sebelum charset dan sebelum
// query aplikasi/ekonomi apa pun memakai $conn.
$a108IdResult = mysqli_query(
    $conn,
    'SELECT DATABASE() AS db, CURRENT_USER() AS current_user, '
    . 'VERSION() AS version, @@port AS port, @@server_id AS server_id'
);
$a108IdRow = $a108IdResult ? mysqli_fetch_assoc($a108IdResult) : null;
$a108Cipher = null;
$a108CipherResult = mysqli_query(
    $conn,
    "SHOW SESSION STATUS LIKE 'Ssl_cipher'"
);
if ($a108CipherResult) {
    $a108CipherRow = mysqli_fetch_assoc($a108CipherResult);
    $a108Cipher = isset($a108CipherRow['Value'])
        ? $a108CipherRow['Value'] : null;
}
$a108Identity = a108_verify_identity(
    $a108IdRow,
    $a108Cipher,
    $a108Target['tls_mode']
);
if (!$a108Identity['ok']) {
    mysqli_close($conn);
    a108_config_fail($a108Identity['code']);
}

if (!mysqli_set_charset($conn, 'utf8mb4')) {
    mysqli_close($conn);
    a108_config_fail('A108-DB-CHARSET');
}

unset($a108, $a108Target, $a108Flags, $a108Connected, $a108IdResult,
    $a108IdRow, $a108Cipher, $a108CipherResult, $a108CipherRow,
    $a108Identity, $caPerms);
