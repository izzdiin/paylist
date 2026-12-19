<?php
// Audit88 harness provisi antar-host STAGING terisolasi.
// Jalan di dalam container iso (executor / non-executor),
// mode per argumen. Tidak mencetak secret/password config.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
$mode = $argv[1] ?? '';
$root = '/srv/a88/html';
require_once $root . '/paylist/release_authority.php';

function out($arr) { echo json_encode($arr, JSON_UNESCAPED_SLASHES) . "\n"; }
function cfgRaw() {
    $p = paylist_release_authority_config_path();
    $raw = @file_get_contents($p);
    return is_string($raw) ? json_decode($raw, true) : null;
}

if ($mode === 'init') {
    out(paylist_release_authority_journal_init($argv[2] ?? 'Izzudin'));
    exit(0);
}
if ($mode === 'probe-config') {
    [$cfg, $err] = paylist_release_authority_config();
    if ($cfg === null) { out(['ok' => false, 'err' => $err]); exit(0); }
    $id = paylist_release_authority_journal_identity();
    out(['ok' => true, 'executor' => $cfg['executor_billing'],
        'environment' => $cfg['_environment'],
        'active_role' => $cfg['_active_role'],
        'digest' => $cfg['_digest'],
        'journal_ok' => $id['ok'], 'seq' => $id['seq'] ?? null,
        'uid' => paylist_release_authority_euid()]);
    exit(0);
}
if ($mode === 'conn') {
    // conn <billing> <ro|writer>
    [$cfg, $err] = paylist_release_authority_config();
    if ($cfg === null) { out(['ok' => false, 'err' => $err]); exit(0); }
    [$conn, $schema, $cerr] = paylist_release_authority_billing_conn(
        $cfg, $argv[2], $argv[3]);
    if ($conn === null) { out(['ok' => false, 'err' => $cerr]); exit(0); }
    $r = $conn->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
    $cipher = $r ? (string)$r->fetch_assoc()['Value'] : '';
    $id = paylist_release_authority_db_identity($conn);
    $cu = $conn->query('SELECT CURRENT_USER() AS cu')->fetch_assoc()['cu'];
    $res = ['ok' => true, 'schema' => $schema, 'cipher' => $cipher,
        'server_id' => $id['server_id'], 'hostname' => $id['hostname'],
        'current_user' => $cu];
    if ($argv[3] === 'ro') {
        // RO wajib menolak tulis.
        try {
            $okw = $conn->query("INSERT INTO paylist_log (id, amount, dedupe_key) VALUES (9901, 1, 'A88-RO-WRITE')");
            $res['ro_write_blocked'] = ($okw === false);
        } catch (Throwable $e) { $res['ro_write_blocked'] = true; }
    } else {
        // Writer DML scoped: insert+delete baris probe sendiri.
        try {
            $conn->query("DELETE FROM paylist_log WHERE id = 9902");
            $i = $conn->query("INSERT INTO paylist_log (id, amount, dedupe_key) VALUES (9902, 1, 'A88-WRITER-PROBE')");
            $d = $conn->query("DELETE FROM paylist_log WHERE id = 9902");
            $res['writer_dml_ok'] = ($i === true && $d === true);
        } catch (Throwable $e) { $res['writer_dml_ok'] = false; }
        // Writer tidak boleh DDL.
        try {
            $ddl = $conn->query("CREATE TABLE a88_ddl_probe (id INT)");
            $res['writer_ddl_blocked'] = ($ddl === false);
            if ($ddl === true) $conn->query("DROP TABLE a88_ddl_probe");
        } catch (Throwable $e) { $res['writer_ddl_blocked'] = true; }
    }
    $conn->close();
    out($res);
    exit(0);
}
if ($mode === 'plain-connect' || $mode === 'cross-connect') {
    // Baca kredensial dari config (tidak dicetak), coba koneksi
    // yang wajib gagal: plain tanpa TLS (REQUIRE SSL) atau
    // kredensial billing A ke host DB billing B.
    $cfg = cfgRaw();
    if (!is_array($cfg)) { out(['ok' => false, 'err' => 'config tidak terbaca']); exit(0); }
    $billing = $argv[2]; $kind = $argv[3];
    $blk = $cfg['billings'][$billing][$kind];
    $pin = $cfg['billings'][$billing];
    $host = $blk['host']; $schema = $pin['schema']; $ca = $blk['ssl_ca'];
    if ($mode === 'cross-connect') {
        $other = $pin['other'];
        $host = $cfg['billings'][$other][$kind]['host'];
        $schema = $cfg['billings'][$other]['schema'];
        $ca = $cfg['billings'][$other][$kind]['ssl_ca'];
    }
    $conn = mysqli_init();
    $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
    $flags = 0;
    if ($mode === 'cross-connect') {
        $conn->ssl_set(null, null, $ca, null, null);
        $flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT;
    }
    try {
        $ok = @$conn->real_connect($host, $blk['user'], (string)$blk['password'],
            $schema, 3306, null, $flags);
    } catch (Throwable $e) { $ok = false; }
    out(['connected' => ($ok === true && !$conn->connect_error),
        'errno' => (int)$conn->connect_errno]);
    exit(0);
}
if ($mode === 'lock-hold') {
    [$cfg, $err] = paylist_release_authority_config();
    if ($cfg === null) { out(['ok' => false, 'err' => $err]); exit(0); }
    [$fh, $wait, $lerr] = paylist_release_authority_lock($cfg);
    if ($fh === null) { out(['ok' => false, 'err' => $lerr, 'wait_ms' => $wait]); exit(0); }
    echo "LOCK_HELD uid=" . paylist_release_authority_euid() . "\n";
    fflush(STDOUT);
    usleep((int)round(((float)$argv[2]) * 1000000));
    paylist_release_authority_unlock($fh);
    out(['ok' => true, 'wait_ms' => $wait]);
    exit(0);
}
if ($mode === 'lock-try' || $mode === 'append-probe') {
    [$cfg, $err] = paylist_release_authority_config();
    if ($cfg === null) { out(['ok' => false, 'err' => $err]); exit(0); }
    [$fh, $wait, $lerr] = paylist_release_authority_lock($cfg);
    if ($fh === null) { out(['ok' => false, 'err' => $lerr, 'wait_ms' => $wait]); exit(0); }
    $appended = null;
    if ($mode === 'append-probe') {
        $appended = paylist_release_authority_audit_append($cfg, [
            'kind' => 'audit88_lock_probe',
            'checked_at' => date('Y-m-d H:i:s'),
            'actor_uid' => paylist_release_authority_euid(),
            'probe' => $argv[2] ?? 'x',
        ]);
    }
    paylist_release_authority_unlock($fh);
    out(['ok' => true, 'wait_ms' => $wait, 'appended' => $appended,
        'uid' => paylist_release_authority_euid()]);
    exit(0);
}
if ($mode === 'journal-seq') {
    [$cfg, $err] = paylist_release_authority_config();
    if ($cfg === null) { out(['ok' => false, 'err' => $err]); exit(0); }
    [$records, $rerr] = paylist_release_authority_audit_read($cfg);
    if ($records === null) { out(['ok' => false, 'err' => $rerr]); exit(0); }
    $kinds = [];
    foreach ($records as $r) $kinds[] = (string)$r['kind'];
    out(['ok' => true, 'records' => count($records), 'kinds' => $kinds]);
    exit(0);
}
if ($mode === 'run-release' || $mode === 'run-nonexec') {
    // Primary conn dari db_config tree ini (wg di executor,
    // v2 di non-executor). Inner sintetis: tandai log tujuan
    // applied lewat writer tujuan; wajib tidak terpanggil
    // pada jalur BLOCK.
    require $root . '/db_config.php';
    $db = $conn;
    $n = $argv[2] ?? '1';
    $ctx = ['actor' => 'Izzudin', 'evidence' => 'AUDIT88-BUKTI-' . $n,
        'provider' => 'gopay', 'paid_at' => date('Y-m-d H:i:s', time() - 3600),
        'destination_billing' => 'v2new', 'log_id' => 5002, 'payment_id' => 7001,
        'origin' => ['billing' => 'warganet', 'log_id' => 5001,
            'dedupe_key' => 'A88-ORIGIN-' . $n],
        'action' => 'audit88_probe'];
    $innerCalled = false;
    $res = paylist_release_authority_run($db, $ctx,
        function ($destConn) use (&$innerCalled) {
            $innerCalled = true;
            $ok = $destConn->query(
                "UPDATE paylist_log SET applied_at = NOW(), match_status = 'matched' WHERE id = 5002 AND applied_at IS NULL");
            return ['ok' => $ok === true && $destConn->affected_rows === 1,
                'applied' => $ok === true && $destConn->affected_rows === 1,
                'note' => 'settlement sintetis audit88 lewat writer tujuan'];
        });
    out(['ok' => !empty($res['ok']), 'applied' => $res['applied'] ?? null,
        'decision' => $res['authority_decision'] ?? null,
        'inner_called' => $innerCalled,
        'lock_wait_ms' => $res['authority_lock_wait_ms'] ?? null,
        'note' => mb_substr((string)($res['note'] ?? ''), 0, 220)]);
    exit(0);
}
if ($mode === 'negatives') {
    // Mutasi config satu-satu, wajib BLOCK, pulihkan persis.
    $path = paylist_release_authority_config_path();
    $orig = file_get_contents($path);
    $base = json_decode($orig, true);
    $cases = [];
    $mut = function ($label, $fn, $connBilling = null, $connKind = null)
        use (&$cases, $path, $orig, $base) {
        $cfg = $base;
        $fn($cfg);
        file_put_contents($path, json_encode($cfg));
        chmod($path, 0640);
        [$c, $err] = paylist_release_authority_config();
        $blocked = ($c === null);
        $how = $blocked ? 'config' : '';
        if (!$blocked) {
            [$recs, $jerr] = paylist_release_authority_audit_read($c);
            if ($recs === null) { $blocked = true; $how = 'journal'; $err = $jerr; }
        }
        if (!$blocked && $connBilling !== null) {
            [$conn, $s, $cerr] = paylist_release_authority_billing_conn(
                $c, $connBilling, $connKind);
            $blocked = ($conn === null);
            $how = $blocked ? 'conn' : '';
            if ($conn !== null) $conn->close();
            $err = $cerr;
        }
        file_put_contents($path, $orig);
        chmod($path, 0640);
        $cases[] = ['case' => $label, 'blocked' => $blocked, 'how' => $how,
            'err' => mb_substr((string)$err, 0, 140)];
    };
    $mut('require_tls_false_remote', function (&$c) {
        $c['billings']['v2new']['ro']['require_tls'] = false;
        $c['billings']['v2new']['ro']['ssl_ca'] = '';
        $c['billings']['v2new']['ro']['ssl_verify_host'] = '';
    });
    $mut('ssl_verify_host_salah', function (&$c) {
        $c['billings']['v2new']['writer']['ssl_verify_host'] = '172.22.0.111';
    });
    $mut('ca_ditukar_antar_host', function (&$c) {
        $c['billings']['v2new']['ro']['ssl_ca'] =
            $c['billings']['warganet']['ro']['ssl_ca'];
    }, 'v2new', 'ro');
    $mut('ro_user_writer', function (&$c) {
        $c['billings']['v2new']['ro']['user'] =
            $c['billings']['v2new']['writer']['user'];
        $c['billings']['v2new']['ro']['password'] =
            $c['billings']['v2new']['writer']['password'];
    }, 'v2new', 'ro');
    $mut('writer_user_ro', function (&$c) {
        $c['billings']['v2new']['writer']['user'] =
            $c['billings']['v2new']['ro']['user'];
        $c['billings']['v2new']['writer']['password'] =
            $c['billings']['v2new']['ro']['password'];
    }, 'v2new', 'writer');
    $mut('uid_tidak_disjoint', function (&$c) {
        $c['cli_actor_uids']['Ridwan'] = [1000];
    });
    $mut('trusted_group_gid_salah', function (&$c) {
        $c['trusted_group_gid'] = 1009;
    });
    $mut('account_kosong', function (&$c) {
        $c['billings']['v2new']['account'] = '';
    });
    $mut('server_id_salah', function (&$c) {
        $c['billings']['v2new']['server_id'] = 9999;
    }, 'v2new', 'ro');
    $mut('hostname_salah', function (&$c) {
        $c['billings']['v2new']['hostname'] = 'bukan-host-ini';
    }, 'v2new', 'ro');
    $mut('shared_filesystem_false', function (&$c) {
        $c['shared_filesystem'] = false;
    });
    $mut('release_enabled_false', function (&$c) {
        $c['release_enabled'] = false;
    });
    $mut('lock_identity_inode_salah', function (&$c) {
        $c['lock_identity']['inode'] = (int)$c['lock_identity']['inode'] + 1;
    });
    $mut('journal_genesis_salah', function (&$c) {
        $c['journal_identity']['genesis_sha256'] = str_repeat('0', 64);
    });
    $mut('password_ro_salah', function (&$c) {
        $c['billings']['v2new']['ro']['password'] = 'salah-sengaja-audit88';
    }, 'v2new', 'ro');
    [$c, $err] = paylist_release_authority_config();
    out(['cases' => $cases, 'restored_ok' => $c !== null,
        'digest_restored' => $c['_digest'] ?? null]);
    exit(0);
}
fwrite(STDERR, "mode tidak dikenal: $mode\n");
exit(2);
