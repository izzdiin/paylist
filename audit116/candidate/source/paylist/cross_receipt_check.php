<?php
// Audit86: cek receipt lintas DB — CLI SAJA (web = 403),
// read-only atas kedua DB PIN CONFIG otoritas release,
// di bawah lock serialisasi yang sama, keputusan dicatat ke
// audit JSONL tetap config (fsync + verifikasi readback).
//
// Pakai (aktor terdaftar yang sedang bertugas saja):
//   php cross_receipt_check.php --actor=NAMA_TERDAFTAR \
//     --evidence=REF --provider=shopeepay|gopay|lainnya \
//     --paid-at="Y-m-d H:i:s" --amount=NOMINAL \
//     [--current-log=ID]
// Exit 0 hanya ALLOW_OPERATOR_SINGLE; 3 = BLOCK_*.
// Opsi audit84 --other-db/--audit-log DITOLAK: other_db dan
// path audit tidak pernah caller-supplied. Tanpa config
// otoritas (pin DB + aktor + path tetap) selalu BLOCK.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "forbidden\n";
    exit;
}
error_reporting(E_ALL & ~E_DEPRECATED);
foreach ($argv as $arg) {
    if (strpos((string)$arg, '--other-db') === 0
        || strpos((string)$arg, '--audit-log') === 0) {
        echo json_encode(['decision' => 'BLOCK_CALLER_SUPPLIED',
            'note' => 'opsi caller-supplied other-db/audit-log ditolak — pin DB + path audit hanya config tetap otoritas release (audit86)']) . "\n";
        exit(3);
    }
}
require_once __DIR__ . '/../db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { fwrite(STDERR, "db_unavailable\n"); exit(2); }
require_once __DIR__ . '/release_authority.php';

$opts = getopt('', ['actor:', 'evidence:', 'provider:', 'paid-at:',
    'amount:', 'current-log:', 'destination-billing:']);
$res = paylist_release_authority_check_only($db, [
    'actor' => (string)($opts['actor'] ?? ''),
    'evidence' => (string)($opts['evidence'] ?? ''),
    'provider' => (string)($opts['provider'] ?? ''),
    'paid_at' => (string)($opts['paid-at'] ?? ''),
    'amount' => (int)($opts['amount'] ?? 0),
    'log_id' => (int)($opts['current-log'] ?? 0),
    'destination_billing' => (string)($opts['destination-billing'] ?? ''),
]);
echo json_encode($res, JSON_UNESCAPED_SLASHES) . "\n";
exit($res['decision'] === 'ALLOW_OPERATOR_SINGLE' ? 0 : 3);
