<?php
// Audit109-A CANDIDATE — fail-closed config loader staging deV2.
// STATUS: kandidat staging/iso saja. BELUM dideploy, BELUM cutover.
// Nama berkas ini adalah nama INSTALL final (env_loader.php), bukan nama
// kandidat terpisah: peta install eksplisit ada di a-config.md dan
// db_config.php me-require __DIR__.'/env_loader.php' persis.
//
// Dua fase config (re-audit 7878617790 GO2):
// - phase1-containment: principal legacy staging dev2_stg HANYA untuk
//   containment staging; bukan keadaan final, tidak boleh dipin sebagai
//   final. Plaintext hanya sebagai pengecualian eksplisit fase ini.
// - phase2-final: principal dedicated restricted per peran
//   (notify/worker/cli/web), REQUIRE SSL + require-verify wajib,
//   principal legacy ditolak. Pemanggil lain tidak boleh diarahkan ke
//   grant legacy lebar.
// Fase+peran wajib eksplisit di .env; tidak ada default fase/peran/host/
// user/skema/TLS, tidak ada fallback process-env/path alternatif.
//
// Error generik berkode saja; nilai config tidak pernah ditampilkan.
// Kegagalan CLI exit nonzero (die string lama exit 0 — diperbaiki).

if (!function_exists('a109_config_fail')) {
    function a109_config_fail($code)
    {
        // Hanya kode yang dilog. Tidak ada nilai config, host, user,
        // password, atau pesan driver yang diteruskan ke klien/log.
        error_log('A109 config fail code=' . $code);
        $sapi = php_sapi_name();
        if ($sapi === 'cli' || $sapi === 'phpdbg') {
            if (defined('STDERR')) {
                fwrite(STDERR, "Service unavailable.\n");
            } else {
                echo "Service unavailable.\n";
            }
            exit(1);
        }
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo "Service unavailable.\n";
        exit(1);
    }
}

// Pin target staging persis (audit107 target-identity, 2026-12-20):
// deV2-db-iso MariaDB 11.4.14, publish 172.20.0.1:3307->3306, skema deV2.
// Pre-define dari pemanggil tidak boleh menggeser pin: nilai yang sudah
// terdefinisi harus sama persis, kalau tidak gagal tertutup.
$a109Pins = [
    'A109_ENV_PATH' => '/var/www/.env',
    'A109_TARGET_HOSTPORT' => '172.20.0.1:3307',
    'A109_TARGET_HOST' => '172.20.0.1',
    'A109_TARGET_PORT' => 3307,
    'A109_TARGET_SCHEMA' => 'deV2',
    'A109_TARGET_VERSION_PREFIX' => '11.4.14-MariaDB',
    'A109_TARGET_SERVER_PORT' => 3306,
    'A109_TARGET_SERVER_ID' => 1,
    'A109_TLS_CA_PATH' => '/var/www/tls/deV2-db-ca.pem',
];
foreach ($a109Pins as $a109PinName => $a109PinValue) {
    if (defined($a109PinName)) {
        if (constant($a109PinName) !== $a109PinValue) {
            a109_config_fail('A109-CFG-PIN-OVERRIDE');
        }
    } else {
        define($a109PinName, $a109PinValue);
    }
}
unset($a109Pins, $a109PinName, $a109PinValue);

if (!function_exists('a109_role_map')) {
    // Peta fase/peran -> principal persis. Nama principal final mengikuti
    // provisioning restricted audit106 (v2); perubahan nama saat
    // provisioning staging = re-pin eksplisit di bawah GO, bukan fallback.
    // Host pola final 172.% mengikuti HOST_PATTERN audit106; legacy
    // dev2_stg@% adalah keadaan aktual audit107 (fase containment saja).
    function a109_role_map()
    {
        return [
            'phase1-containment' => [
                'legacy-web' => [
                    'user' => 'dev2_stg',
                    'current_user' => 'dev2_stg@%',
                    'tls' => ['require-verify', 'plaintext-staging-exception'],
                ],
            ],
            'phase2-final' => [
                'notify' => [
                    'user' => 'qris_notify_v2',
                    'current_user' => 'qris_notify_v2@172.%',
                    'tls' => ['require-verify'],
                ],
                'worker' => [
                    'user' => 'a106_worker_v2',
                    'current_user' => 'a106_worker_v2@172.%',
                    'tls' => ['require-verify'],
                ],
                'cli' => [
                    'user' => 'a106_writer_v2',
                    'current_user' => 'a106_writer_v2@172.%',
                    'tls' => ['require-verify'],
                ],
                'web' => [
                    'user' => 'a106_web_v2',
                    'current_user' => 'a106_web_v2@172.%',
                    'tls' => ['require-verify'],
                ],
            ],
        ];
    }
}

if (!function_exists('a109_parse_env_file')) {
    // Parse murni (tanpa exit, tanpa koneksi) agar harness iso bisa
    // menguji fixture disposable. Return ['ok','code','cfg'].
    function a109_parse_env_file($path)
    {
        $fail = function ($code) {
            return ['ok' => false, 'code' => $code, 'cfg' => []];
        };
        if (!is_string($path) || $path === '') {
            return $fail('A109-CFG-PATH');
        }
        if (is_link($path)) {
            return $fail('A109-CFG-SYMLINK');
        }
        if (!is_file($path)) {
            return $fail('A109-CFG-MISSING');
        }
        $perms = @fileperms($path);
        if ($perms === false) {
            return $fail('A109-CFG-STAT');
        }
        if (($perms & 0444) === 0 || !is_readable($path)) {
            return $fail('A109-CFG-UNREADABLE');
        }
        if (($perms & 0022) !== 0) {
            return $fail('A109-CFG-WRITABLE');
        }
        $size = @filesize($path);
        if ($size === false || $size === 0 || $size > 65536) {
            return $fail('A109-CFG-SIZE');
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return $fail('A109-CFG-UNREADABLE');
        }
        if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
            return $fail('A109-CFG-MALFORMED');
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
            if (!preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m)) {
                return $fail('A109-CFG-MALFORMED');
            }
            $key = $m[1];
            $value = $m[2];
            if (array_key_exists($key, $cfg)) {
                return $fail('A109-CFG-DUPLICATE');
            }
            $len = strlen($value);
            if ($len >= 2
                && (($value[0] === '"' && $value[$len - 1] === '"')
                    || ($value[0] === "'" && $value[$len - 1] === "'"))) {
                $value = substr($value, 1, -1);
            } elseif ($len >= 1 && ($value[0] === '"' || $value[0] === "'")) {
                return $fail('A109-CFG-MALFORMED');
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
                return $fail('A109-CFG-MALFORMED');
            }
            $cfg[$key] = $value;
        }
        return ['ok' => true, 'code' => 'OK', 'cfg' => $cfg];
    }
}

if (!function_exists('a109_validate_target')) {
    // Validasi allowlist pre-connect, murni. Tidak membuka koneksi.
    function a109_validate_target($cfg)
    {
        $fail = function ($code) {
            return ['ok' => false, 'code' => $code, 'target' => []];
        };
        $required = ['DB_HOST', 'DB_USERNAME', 'DB_PASSWORD', 'DB_NAME',
            'INVOICE_DB_HOST', 'INVOICE_DB_NAME', 'DB_TLS_MODE',
            'DB_CONFIG_PHASE', 'DB_ROLE'];
        foreach ($required as $key) {
            if (!isset($cfg[$key]) || !is_string($cfg[$key]) || $cfg[$key] === '') {
                return $fail('A109-CFG-REQUIRED');
            }
        }
        if ($cfg['DB_HOST'] !== A109_TARGET_HOSTPORT
            || $cfg['INVOICE_DB_HOST'] !== A109_TARGET_HOSTPORT) {
            return $fail('A109-CFG-TARGET-HOST');
        }
        if ($cfg['DB_NAME'] !== A109_TARGET_SCHEMA
            || $cfg['INVOICE_DB_NAME'] !== A109_TARGET_SCHEMA) {
            return $fail('A109-CFG-TARGET-SCHEMA');
        }
        $map = a109_role_map();
        $phase = $cfg['DB_CONFIG_PHASE'];
        $role = $cfg['DB_ROLE'];
        if (!isset($map[$phase])) {
            return $fail('A109-CFG-PHASE');
        }
        if (!isset($map[$phase][$role])) {
            return $fail('A109-CFG-ROLE');
        }
        $principal = $map[$phase][$role];
        if ($cfg['DB_USERNAME'] !== $principal['user']) {
            return $fail('A109-CFG-TARGET-USER');
        }
        $tlsMode = $cfg['DB_TLS_MODE'];
        if (!in_array($tlsMode, $principal['tls'], true)) {
            return $fail('A109-CFG-TLS-MODE');
        }
        if ($tlsMode === 'require-verify') {
            if (!isset($cfg['DB_TLS_CA'])
                || $cfg['DB_TLS_CA'] !== A109_TLS_CA_PATH) {
                return $fail('A109-CFG-TLS-CA');
            }
        } elseif (isset($cfg['DB_TLS_CA']) && $cfg['DB_TLS_CA'] !== '') {
            return $fail('A109-CFG-TLS-CA');
        }
        return ['ok' => true, 'code' => 'OK', 'target' => [
            'host' => A109_TARGET_HOST,
            'port' => A109_TARGET_PORT,
            'hostport' => A109_TARGET_HOSTPORT,
            'schema' => A109_TARGET_SCHEMA,
            'user' => $principal['user'],
            'current_user' => $principal['current_user'],
            'password' => $cfg['DB_PASSWORD'],
            'tls_mode' => $tlsMode,
            'phase' => $phase,
            'role' => $role,
        ]];
    }
}

if (!function_exists('a109_load_validated_target')) {
    function a109_load_validated_target($path)
    {
        $parsed = a109_parse_env_file($path);
        if (!$parsed['ok']) {
            return ['ok' => false, 'code' => $parsed['code'], 'target' => []];
        }
        return a109_validate_target($parsed['cfg']);
    }
}

if (!function_exists('a109_verify_identity')) {
    // Identitas terautentikasi sesudah connect, SEBELUM charset/query
    // aplikasi. @@hostname sengaja tidak dipin (container-id berubah).
    // Alias baris db/cu/ver/prt/sid: alias current_user adalah kata
    // reserved MariaDB (syntax error, terbukti runtime iso audit109).
    function a109_verify_identity($row, $sslCipher, $target)
    {
        $fail = function ($code) {
            return ['ok' => false, 'code' => $code];
        };
        if (!is_array($row) || !is_array($target)
            || !isset($row['db'], $row['cu'], $row['ver'],
                $row['prt'], $row['sid'],
                $target['schema'], $target['current_user'],
                $target['tls_mode'])) {
            return $fail('A109-ID-MISSING');
        }
        if ($row['db'] !== $target['schema']) {
            return $fail('A109-ID-SCHEMA');
        }
        if ($row['cu'] !== $target['current_user']) {
            return $fail('A109-ID-USER');
        }
        if (!is_string($row['ver'])
            || strpos($row['ver'], A109_TARGET_VERSION_PREFIX) !== 0) {
            return $fail('A109-ID-VERSION');
        }
        if ((int) $row['prt'] !== A109_TARGET_SERVER_PORT
            || (int) $row['sid'] !== A109_TARGET_SERVER_ID) {
            return $fail('A109-ID-PORT');
        }
        if ($target['tls_mode'] === 'require-verify') {
            if (!is_string($sslCipher) || $sslCipher === '') {
                return $fail('A109-ID-TLS');
            }
        } elseif ($target['tls_mode'] !== 'plaintext-staging-exception') {
            return $fail('A109-ID-TLS-MODE');
        }
        return ['ok' => true, 'code' => 'OK'];
    }
}

if (!function_exists('v2_env')) {
    // Kompatibilitas pemanggil non-DB (email/wa/login; kunci aktual
    // SMTP_*/WA_BASIC_AUTH_*/RECAPTCHA_SECRET/REGISTRASI_PUBLIK_ROUTER
    // audit109 probe). Signature + default pemanggil dipertahankan.
    // Kunci DB_*/INVOICE_DB_* (termasuk DB_CONFIG_PHASE/DB_ROLE/DB_TLS_*)
    // dilarang lewat jalur ini. .env hilang/malformed = gagal tertutup
    // juga untuk pemanggil non-DB (perubahan disengaja, lihat a-config.md).
    function v2_env($key, $default = null)
    {
        if (!is_string($key)
            || strpos($key, 'DB_') === 0
            || strpos($key, 'INVOICE_DB_') === 0) {
            a109_config_fail('A109-CFG-DIRECT-TARGET-KEY');
        }
        static $cache = null;
        if ($cache === null) {
            $parsed = a109_parse_env_file(A109_ENV_PATH);
            if (!$parsed['ok']) {
                a109_config_fail($parsed['code']);
            }
            $cache = $parsed['cfg'];
        }
        return array_key_exists($key, $cache) ? $cache[$key] : $default;
    }
}
