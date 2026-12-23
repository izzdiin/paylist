<?php
// Audit108-A CANDIDATE — fail-closed config loader untuk staging deV2.
// STATUS: kandidat staging/iso saja. BELUM dideploy, BELUM cutover.
// Cutover staging aktual butuh GO owner eksplisit + hold terverifikasi
// (re-audit 7878066769 butir 1). File ini menggantikan env_loader.php
// hanya pada cutover tersebut, berpasangan dengan db_config_failclosed.php.
//
// Prinsip:
// - Satu path .env wajib, di luar docroot. Tidak ada path alternatif,
//   tidak ada fallback process-env, tidak ada default produksi.
// - Parse ketat: file hilang/tidak terbaca/malformed = gagal tertutup.
// - Kunci target DB tidak boleh dibaca lewat v2_env(); hanya lewat
//   a108_load_validated_target() yang memvalidasi allowlist pre-connect.
// - Error generik berkode; nilai config tidak pernah ditampilkan/dilog.

if (!defined('A108_ENV_PATH')) {
    define('A108_ENV_PATH', '/var/www/.env');
}
// Target staging terpin persis (audit107 target-identity, 2026-12-20):
// deV2-db-iso MariaDB 11.4.14, publish 172.20.0.1:3307->3306, skema deV2.
// Drift dari pin ini = BLOCK sampai owner me-re-pin secara eksplisit.
if (!defined('A108_TARGET_HOSTPORT')) {
    define('A108_TARGET_HOSTPORT', '172.20.0.1:3307');
    define('A108_TARGET_HOST', '172.20.0.1');
    define('A108_TARGET_PORT', 3307);
    define('A108_TARGET_SCHEMA', 'deV2');
    define('A108_TARGET_USER', 'dev2_stg');
    define('A108_TARGET_CURRENT_USER', 'dev2_stg@%');
    define('A108_TARGET_VERSION_PREFIX', '11.4.14-MariaDB');
    define('A108_TARGET_SERVER_PORT', 3306);
    define('A108_TARGET_SERVER_ID', 1);
    define('A108_TLS_CA_PATH', '/var/www/tls/deV2-db-ca.pem');
}

if (!function_exists('a108_config_fail')) {
    function a108_config_fail($code)
    {
        // Hanya kode yang dilog. Tidak ada nilai config, host, user,
        // password, atau pesan error driver yang diteruskan ke klien/log.
        error_log('A108 config fail code=' . $code);
        if (!headers_sent()) {
            http_response_code(503);
        }
        die('Service unavailable.');
    }
}

if (!function_exists('a108_parse_env_file')) {
    // Parse murni (tanpa die, tanpa koneksi) agar bisa diuji harness iso
    // dengan fixture disposable. Return: ['ok'=>bool,'code'=>string,'cfg'=>array]
    function a108_parse_env_file($path)
    {
        $fail = function ($code) {
            return ['ok' => false, 'code' => $code, 'cfg' => []];
        };
        if (!is_string($path) || $path === '') {
            return $fail('A108-CFG-PATH');
        }
        if (is_link($path)) {
            return $fail('A108-CFG-SYMLINK');
        }
        if (!is_file($path)) {
            return $fail('A108-CFG-MISSING');
        }
        $perms = fileperms($path);
        if ($perms === false) {
            return $fail('A108-CFG-STAT');
        }
        // Tidak ada bit baca sama sekali = unreadable (juga untuk root).
        if (($perms & 0444) === 0 || !is_readable($path)) {
            return $fail('A108-CFG-UNREADABLE');
        }
        // Writable oleh group/other = config bisa diubah pihak lain: tolak.
        if (($perms & 0022) !== 0) {
            return $fail('A108-CFG-WRITABLE');
        }
        $size = filesize($path);
        if ($size === false || $size === 0 || $size > 65536) {
            return $fail('A108-CFG-SIZE');
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            return $fail('A108-CFG-UNREADABLE');
        }
        if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
            return $fail('A108-CFG-MALFORMED');
        }
        $cfg = [];
        foreach (explode("\n", $raw) as $line) {
            if (substr($line, -1) === "\r") {
                $line = substr($line, 0, -1);
            }
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] === '#') {
                continue;
            }
            // Kunci wajib di kolom 0, format KEY=value persis.
            if (!preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m)) {
                return $fail('A108-CFG-MALFORMED');
            }
            $key = $m[1];
            $value = $m[2];
            if (array_key_exists($key, $cfg)) {
                return $fail('A108-CFG-DUPLICATE');
            }
            $len = strlen($value);
            if ($len >= 2
                && (($value[0] === '"' && $value[$len - 1] === '"')
                    || ($value[0] === "'" && $value[$len - 1] === "'"))) {
                $value = substr($value, 1, -1);
            } elseif ($len >= 1 && ($value[0] === '"' || $value[0] === "'")) {
                return $fail('A108-CFG-MALFORMED');
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
                return $fail('A108-CFG-MALFORMED');
            }
            $cfg[$key] = $value;
        }
        return ['ok' => true, 'code' => 'OK', 'cfg' => $cfg];
    }
}

if (!function_exists('a108_validate_target')) {
    // Validasi allowlist pre-connect, murni. Tidak membuka koneksi apa pun.
    // Semua kunci target wajib ada dan persis; tidak ada default.
    function a108_validate_target($cfg)
    {
        $fail = function ($code) {
            return ['ok' => false, 'code' => $code, 'target' => []];
        };
        $required = ['DB_HOST', 'DB_USERNAME', 'DB_PASSWORD', 'DB_NAME',
            'INVOICE_DB_HOST', 'INVOICE_DB_NAME', 'DB_TLS_MODE'];
        foreach ($required as $key) {
            if (!isset($cfg[$key]) || !is_string($cfg[$key]) || $cfg[$key] === '') {
                return $fail('A108-CFG-REQUIRED');
            }
        }
        // Perbandingan string persis menutup varian hostname, port hilang,
        // port lain, leading-zero, spasi, dan skema/user produksi.
        if ($cfg['DB_HOST'] !== A108_TARGET_HOSTPORT
            || $cfg['INVOICE_DB_HOST'] !== A108_TARGET_HOSTPORT) {
            return $fail('A108-CFG-TARGET-HOST');
        }
        if ($cfg['DB_NAME'] !== A108_TARGET_SCHEMA
            || $cfg['INVOICE_DB_NAME'] !== A108_TARGET_SCHEMA) {
            return $fail('A108-CFG-TARGET-SCHEMA');
        }
        if ($cfg['DB_USERNAME'] !== A108_TARGET_USER) {
            return $fail('A108-CFG-TARGET-USER');
        }
        $tlsMode = $cfg['DB_TLS_MODE'];
        if ($tlsMode !== 'require-verify'
            && $tlsMode !== 'plaintext-staging-exception') {
            return $fail('A108-CFG-TLS-MODE');
        }
        if ($tlsMode === 'require-verify') {
            if (!isset($cfg['DB_TLS_CA'])
                || $cfg['DB_TLS_CA'] !== A108_TLS_CA_PATH) {
                return $fail('A108-CFG-TLS-CA');
            }
        } elseif (isset($cfg['DB_TLS_CA']) && $cfg['DB_TLS_CA'] !== '') {
            // Mode plaintext eksplisit tidak boleh setengah-TLS/ambigu.
            return $fail('A108-CFG-TLS-CA');
        }
        return ['ok' => true, 'code' => 'OK', 'target' => [
            'host' => A108_TARGET_HOST,
            'port' => A108_TARGET_PORT,
            'hostport' => A108_TARGET_HOSTPORT,
            'schema' => A108_TARGET_SCHEMA,
            'user' => A108_TARGET_USER,
            'password' => $cfg['DB_PASSWORD'],
            'tls_mode' => $tlsMode,
        ]];
    }
}

if (!function_exists('a108_load_validated_target')) {
    function a108_load_validated_target($path)
    {
        $parsed = a108_parse_env_file($path);
        if (!$parsed['ok']) {
            return ['ok' => false, 'code' => $parsed['code'], 'target' => []];
        }
        return a108_validate_target($parsed['cfg']);
    }
}

if (!function_exists('a108_verify_identity')) {
    // Verifikasi identitas server sesudah connect, SEBELUM query ekonomi
    // apa pun. $row dari SELECT DATABASE(),CURRENT_USER(),VERSION(),
    // @@port,@@server_id; $sslCipher dari SHOW SESSION STATUS 'Ssl_cipher'.
    // @@hostname sengaja tidak dipin: isinya container-id yang berubah
    // saat container dibuat ulang; pin versi+user+skema+port yang mengikat.
    function a108_verify_identity($row, $sslCipher, $tlsMode)
    {
        $fail = function ($code) {
            return ['ok' => false, 'code' => $code];
        };
        if (!is_array($row)
            || !isset($row['db'], $row['current_user'], $row['version'],
                $row['port'], $row['server_id'])) {
            return $fail('A108-ID-MISSING');
        }
        if ($row['db'] !== A108_TARGET_SCHEMA) {
            return $fail('A108-ID-SCHEMA');
        }
        if ($row['current_user'] !== A108_TARGET_CURRENT_USER) {
            return $fail('A108-ID-USER');
        }
        if (!is_string($row['version'])
            || strpos($row['version'], A108_TARGET_VERSION_PREFIX) !== 0) {
            return $fail('A108-ID-VERSION');
        }
        if ((int) $row['port'] !== A108_TARGET_SERVER_PORT
            || (int) $row['server_id'] !== A108_TARGET_SERVER_ID) {
            return $fail('A108-ID-PORT');
        }
        if ($tlsMode === 'require-verify') {
            if (!is_string($sslCipher) || $sslCipher === '') {
                return $fail('A108-ID-TLS');
            }
        } elseif ($tlsMode !== 'plaintext-staging-exception') {
            return $fail('A108-ID-TLS-MODE');
        }
        // plaintext-staging-exception: cipher kosong adalah keadaan yang
        // diketahui (audit107); cipher terisi juga diterima (lebih kuat).
        // Mode ini hanya sah karena host terpin gateway docker privat +
        // egress allowlist; bukan downgrade diam-diam: mode wajib eksplisit
        // di config dan kegagalan TLS pada mode require-verify tidak pernah
        // dicoba ulang tanpa TLS.
        return ['ok' => true, 'code' => 'OK'];
    }
}

if (!function_exists('v2_env')) {
    // Kompatibilitas pemanggil non-DB (email/wa/login). Kunci target DB
    // dilarang lewat jalur ini agar tidak ada pembacaan tanpa validasi.
    function v2_env($key, $default = null)
    {
        if (strpos($key, 'DB_') === 0 || strpos($key, 'INVOICE_DB_') === 0) {
            a108_config_fail('A108-CFG-DIRECT-TARGET-KEY');
        }
        static $cache = null;
        if ($cache === null) {
            $parsed = a108_parse_env_file(A108_ENV_PATH);
            if (!$parsed['ok']) {
                a108_config_fail($parsed['code']);
            }
            $cache = $parsed['cfg'];
        }
        return array_key_exists($key, $cache) ? $cache[$key] : $default;
    }
}
