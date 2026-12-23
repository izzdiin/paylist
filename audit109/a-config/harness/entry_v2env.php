<?php
// Harness v2_env (iso): mode dari argv[1].
require_once(__DIR__ . '/env_loader.php');
$mode = isset($argv[1]) ? $argv[1] : '';
if ($mode === 'non-db-default') {
    $v = v2_env('A109_ABSENT_KEY', 'fallback-default');
    echo 'V2ENV=' . $v . "\n";
    exit($v === 'fallback-default' ? 0 : 2);
}
if ($mode === 'non-db-present') {
    $v = v2_env('SMTP_USER', 'fallback-default');
    echo 'V2ENV_PRESENT=' . ($v === 'smtp-fixture' ? '1' : '0') . "\n";
    exit($v === 'smtp-fixture' ? 0 : 2);
}
if ($mode === 'db-key') {
    $v = v2_env('DB_PASSWORD');
    echo "V2ENV_DB_LEAKED\n";
    exit(0);
}
echo "V2ENV_BAD_MODE\n";
exit(2);
