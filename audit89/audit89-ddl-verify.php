<?php
// Audit89-A: verifikasi DDL tuple release PERSIS (kolom, indeks,
// engine, charset) — CREATE TABLE IF NOT EXISTS saja tidak cukup:
// tabel pra-ada berbentuk salah akan lolos diam-diam, verifier ini
// wajib menolaknya. CLI saja.
// Usage: php audit89-ddl-verify.php <host> <user> <schema> <dialect>
// Password dari env A89_DDL_PW (tidak di argv/log).
// Exit 0 = persis, 1 = mismatch (detail JSON), 2 = koneksi gagal.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit(2); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
[, $host, $user, $schema, $dialect] = $argv + [null, '', '', '', ''];
$pass = (string)(getenv('A89_DDL_PW') ?: '');
if ($host === '' || $user === '' || $schema === ''
    || !in_array($dialect, ['paylist', 'qris'], true)) {
    fwrite(STDERR, "usage: host user schema paylist|qris (env A89_DDL_PW)\n");
    exit(2);
}
try {
    $db = new mysqli($host, $user, $pass, $schema, 3306);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => 'connect gagal']) . "\n";
    exit(2);
}

// Bentuk harapan: [kolom => [tipe, null(YES/NO), default, extra]]
$opsCols = [
    'account' => ['varchar(64)', 'NO', null, ''],
    'operation_key_hash' => ['char(64)', 'NO', null, ''],
    'actor' => ['varchar(64)', 'NO', null, ''],
    'payment_id' => ['int(11)', 'NO', null, ''],
    'id_pelanggan' => ['int(11)', 'NO', null, ''],
    'state' => ["enum('bound','settled','rejected')", 'NO', 'bound', ''],
    'result_code' => ['int(11)', 'YES', null, ''],
    'result_json' => ['text', 'YES', null, ''],
    'idtrx' => ['varchar(255)', 'YES', null, ''],
    'amount' => ['bigint(20)', 'YES', null, ''],
    'created_at' => ['timestamp', 'NO', 'current_timestamp()', ''],
    'updated_at' => ['timestamp', 'NO', 'current_timestamp()',
        'on update current_timestamp()'],
];
$relCols = [
    'id' => ['bigint(20) unsigned', 'NO', null, 'auto_increment'],
    'account' => ['varchar(64)', 'NO', null, ''],
    'log_id' => ['bigint(20)', 'NO', null, ''],
    'payment_id' => ['int(11)', 'NO', null, ''],
    'evidence_key' => ['varchar(191)', 'NO', null, ''],
    'bound_by' => ['varchar(64)', 'NO', '', ''],
    'provider' => ['varchar(16)', 'NO', '', ''],
    'amount' => ['bigint(20)', 'NO', null, ''],
    'action' => ['varchar(24)', 'NO', 'manual-release', ''],
    'created_at' => ['timestamp', 'NO', 'current_timestamp()', ''],
    'consumed_at' => ['timestamp', 'YES', null, ''],
    'idtrx' => ['varchar(255)', 'YES', null, ''],
];
if ($dialect === 'qris') {
    $tables = [
        'qris_release_operations' => [$opsCols, [
            'PRIMARY' => [true, ['operation_key_hash']],
            'idx_qris_release_op_payment' => [false, ['payment_id']],
            'idx_qris_release_op_state' => [false, ['state']],
        ]],
        'qris_manual_releases' => [$relCols, [
            'PRIMARY' => [true, ['id']],
            'uq_qris_manual_release_log' => [true, ['log_id']],
            'uq_qris_manual_release_evidence' => [true, ['evidence_key']],
        ]],
    ];
} else {
    $tables = [
        'paylist_manual_operations' => [$opsCols, [
            'PRIMARY' => [true, ['operation_key_hash']],
            'idx_manual_op_payment' => [false, ['payment_id']],
            'idx_manual_op_state' => [false, ['state']],
        ]],
        'paylist_manual_releases' => [$relCols, [
            'PRIMARY' => [true, ['id']],
            'uq_manual_release_log' => [true, ['log_id']],
            'uq_manual_release_evidence' => [true, ['evidence_key']],
        ]],
    ];
}

function a89_norm_default($v) {
    if ($v === null) return null;
    $v = strtolower(trim((string)$v));
    if ($v === 'null') return null;
    if (strlen($v) >= 2 && $v[0] === "'" && substr($v, -1) === "'") {
        $v = str_replace("''", "'", substr($v, 1, -1));
    }
    return $v;
}
$problems = [];
$detail = [];
foreach ($tables as $table => [$wantCols, $wantIdx]) {
    $st = $db->prepare(
        'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES '
        . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
    $st->bind_param('ss', $schema, $table);
    $st->execute();
    $t = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$t) { $problems[] = "$table: tabel absent"; continue; }
    $detail[$table] = ['engine' => $t['ENGINE'],
        'collation' => $t['TABLE_COLLATION']];
    if ($t['ENGINE'] !== 'InnoDB') {
        $problems[] = "$table: engine {$t['ENGINE']} != InnoDB";
    }
    if (strpos((string)$t['TABLE_COLLATION'], 'utf8mb4_') !== 0) {
        $problems[] = "$table: collation {$t['TABLE_COLLATION']} bukan utf8mb4";
    }
    $st = $db->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, '
        . 'EXTRA, CHARACTER_SET_NAME FROM information_schema.COLUMNS '
        . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? '
        . 'ORDER BY ORDINAL_POSITION');
    $st->bind_param('ss', $schema, $table);
    $st->execute();
    $gotCols = [];
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) {
        $gotCols[$r['COLUMN_NAME']] = [
            strtolower((string)$r['COLUMN_TYPE']),
            $r['IS_NULLABLE'],
            a89_norm_default($r['COLUMN_DEFAULT']),
            strtolower((string)$r['EXTRA']),
        ];
        if ($r['CHARACTER_SET_NAME'] !== null
            && $r['CHARACTER_SET_NAME'] !== 'utf8mb4') {
            $problems[] = "$table.{$r['COLUMN_NAME']}: charset "
                . $r['CHARACTER_SET_NAME'] . ' != utf8mb4';
        }
    }
    $st->close();
    if (array_keys($gotCols) !== array_keys($wantCols)) {
        $problems[] = "$table: daftar/urutan kolom beda got="
            . implode(',', array_keys($gotCols));
    } else {
        foreach ($wantCols as $col => $want) {
            $wantNorm = [strtolower($want[0]), $want[1],
                $want[2] === null ? null : strtolower((string)$want[2]),
                strtolower($want[3])];
            if ($gotCols[$col] !== $wantNorm) {
                $problems[] = "$table.$col: got="
                    . json_encode($gotCols[$col]) . ' want='
                    . json_encode($wantNorm);
            }
        }
    }
    $st = $db->prepare(
        'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME '
        . 'FROM information_schema.STATISTICS '
        . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? '
        . 'ORDER BY INDEX_NAME, SEQ_IN_INDEX');
    $st->bind_param('ss', $schema, $table);
    $st->execute();
    $gotIdx = [];
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) {
        $gotIdx[$r['INDEX_NAME']][0] = ((int)$r['NON_UNIQUE'] === 0);
        $gotIdx[$r['INDEX_NAME']][1][] = $r['COLUMN_NAME'];
    }
    $st->close();
    ksort($gotIdx);
    $wantSorted = $wantIdx;
    ksort($wantSorted);
    if ($gotIdx !== $wantSorted) {
        $problems[] = "$table: indeks beda got=" . json_encode($gotIdx)
            . ' want=' . json_encode($wantSorted);
    }
    $detail[$table]['columns'] = count($gotCols);
    $detail[$table]['indexes'] = array_keys($gotIdx);
}
echo json_encode(['ok' => $problems === [], 'schema' => $schema,
    'dialect' => $dialect, 'tables' => $detail,
    'problems' => $problems], JSON_UNESCAPED_SLASHES) . "\n";
exit($problems === [] ? 0 : 1);
