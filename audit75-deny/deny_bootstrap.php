<?php
// Audit72 — perbaikan kecil bootstrap deny/merchant (review Audit71
// PR #8 7754730891). PHP >= 7.4, tanpa sintaks > 7.4. Staging saja;
// berkas ini bukan izin eksekusi produksi.
//
// Perbaikan dari Audit71:
// 1. Kohort historis TIDAK lagi flag pemanggil. Provenance persisten
//    invoice = merchant_id_snapshot + merchant_snapshot_source/at_utc
//    yang ditulis SEKALI pada langkah bootstrap operator
//    (a72_cohort_snapshot_historical, enumerasi ID eksplisit, label
//    kosong + status aktif terverifikasi dari baris persisten).
//    Sesudah itu alokator membaca snapshot persisten; invoice baru
//    berlabel kosong tanpa snapshot = null fail-closed (patch
//    alokator: resolve kosong -> null, bukan __default__).
// 2. Reader TTL umur-sumber hanya dipasang sesudah bootstrap segar
//    terverifikasi: gerbang a72_reader_install_gate() wajib FRESH
//    (status konsisten) sebelum patch reader diterapkan.
// 3. mysqli PHP 7.4 bisa mengembalikan false tanpa exception:
//    SEMUA query/prepare/bind/execute/get_result/begin/commit/
//    rollback/SET TRANSACTION READ ONLY dicek eksplisit; gagal =
//    exception/rollback, tidak pernah sukses palsu.
// 4. Ekspor hanya lewat koneksi read-only khusus dengan identitas
//    DB terverifikasi (DATABASE/CURRENT_USER/hostname/server_id
//    persis yang diharapkan) + grant tanpa tulis; eligibilitas dan
//    pembulatan persis matcher (termasuk kode_unik = 0, EXPIRED
//    retensi, tombstone); transport terautentikasi HMAC-SHA256 +
//    scp SSH host-key; berkas umask 077 sejak sebelum tulis +
//    temp/rename atomik mode 600.
// 5. CLI tidak web-accessible (guard SAPI di deny_cli.php; berkas
//    ini menolak bila dieksekusi langsung via web).
// 6. Status membaca snapshot konsisten satu transaksi READ ONLY
//    REPEATABLE READ + retry terbatas saat refresh konkuren;
//    isi log seed dicek persis sebelum bootstrap.
//
// Tidak mengirim WA/email. Containment/checkout/fence tidak disentuh.

if (php_sapi_name() !== 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit;
}

function a72_profile($name) {
    if ($name === 'warganet') {
        return [
            'name' => 'warganet',
            'lock' => 'paylist_kode_unik_warganet',
            'expected_source' => 'v2new-prod',
            'mod_min' => 59, 'mod_max' => 199,
            'sync_fn' => 'warganet_legacy_deny_sync',
            'create_fn' => 'paylist_d36_create_merchant',
            'resolve_fn' => 'paylist_d36_resolve_merchant_id',
            'snapshot_by_id_fn' => 'paylist_d36_snapshot_merchant_by_id',
            'invoice_table' => 'payment', 'label_col' => 'nama_mitra',
        ];
    }
    if ($name === 'v2new') {
        return [
            'name' => 'v2new',
            'lock' => 'paylist_kode_unik_v2new',
            'expected_source' => 'warganet-prod',
            'mod_min' => 200, 'mod_max' => 999,
            'sync_fn' => 'qris_legacy_deny_sync',
            'create_fn' => 'qris_d36_create_merchant',
            'resolve_fn' => 'qris_d36_resolve_merchant_id',
            'snapshot_by_id_fn' => 'qris_d36_snapshot_merchant_by_id',
            'invoice_table' => 'proforma', 'label_col' => 'router',
        ];
    }
    return null;
}

function a72_digest(array $totals) {
    $t = array_map('intval', $totals);
    sort($t, SORT_NUMERIC);
    return hash('sha256', implode(',', array_map('strval', $t)));
}

// ---- helper mysqli fail-closed (PHP 7.4: false tanpa exception) ----
function a72_q($conn, $sql) {
    $r = $conn->query($sql);
    if ($r === false) throw new RuntimeException('query gagal');
    return $r;
}
function a72_q_one($conn, $sql) {
    $r = a72_q($conn, $sql);
    if ($r === true) throw new RuntimeException('query tanpa hasil');
    $row = $r->fetch_assoc();
    $r->free();
    return $row; // null bila tidak ada baris
}
function a72_prepare($conn, $sql) {
    $st = $conn->prepare($sql);
    if ($st === false) throw new RuntimeException('prepare gagal');
    return $st;
}
function a72_bind($st, $types, array $params) {
    $args = [$types];
    foreach ($params as $i => $v) { $args[] = &$params[$i]; }
    if (call_user_func_array([$st, 'bind_param'], $args) !== true) {
        throw new RuntimeException('bind_param gagal');
    }
}
function a72_exec_stmt($st) {
    if ($st->execute() !== true) throw new RuntimeException('execute gagal');
}
function a72_stmt_one($st) {
    a72_exec_stmt($st);
    $res = $st->get_result();
    if ($res === false) throw new RuntimeException('get_result gagal');
    $row = $res->fetch_assoc();
    $res->free();
    return $row;
}
function a72_in_tx($conn) {
    $row = a72_q_one($conn, "SELECT @@in_transaction AS it");
    if ($row === null || !isset($row['it'])) throw new RuntimeException('status transaksi tidak terbaca');
    return (int)$row['it'] === 1;
}
// Mulai transaksi milik sendiri; menolak bila transaksi luar aktif
// (START TRANSACTION akan meng-commit transaksi luar diam-diam).
function a72_begin($conn, $readOnly = false) {
    if (a72_in_tx($conn)) throw new RuntimeException('transaksi luar aktif');
    if ($readOnly) {
        if ($conn->query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ") !== true) {
            throw new RuntimeException('SET TRANSACTION ISOLATION LEVEL gagal');
        }
        if ($conn->query("SET TRANSACTION READ ONLY") !== true) {
            throw new RuntimeException('SET TRANSACTION READ ONLY gagal');
        }
    }
    if ($conn->begin_transaction() !== true) {
        throw new RuntimeException('begin_transaction gagal');
    }
}
function a72_commit($conn) {
    if ($conn->commit() !== true) throw new RuntimeException('commit gagal');
}
function a72_rollback_quiet($conn) {
    try { return $conn->rollback() === true; } catch (Throwable $e) { return false; }
}
function a72_get_lock($conn, $name) {
    $row = a72_q_one($conn, "SELECT GET_LOCK('" . $name . "', 10) AS l");
    if ($row === null || (int)($row['l'] ?? 0) !== 1) {
        throw new RuntimeException('GET_LOCK tidak didapat');
    }
}
function a72_release_lock_quiet($conn, $name) {
    try {
        $r = $conn->query("SELECT RELEASE_LOCK('" . $name . "')");
        if ($r !== false && $r !== true) $r->free();
    } catch (Throwable $e) { /* lock lepas sendiri saat koneksi mati */ }
}

// ---- validasi snapshot (sama Audit71) ----
function a72_validate_snapshot(array $profile, array $snap, $nowEpoch = null, $expectedSource = null) {
    $expected = $expectedSource === null ? $profile['expected_source'] : $expectedSource;
    if (!isset($snap['source_billing']) || $snap['source_billing'] !== $expected) {
        return 'source_billing bukan ' . $expected;
    }
    if (!isset($snap['epoch']) || (!is_int($snap['epoch']) && !(is_string($snap['epoch']) && ctype_digit($snap['epoch'])))) {
        return 'epoch hilang';
    }
    $epoch = (int)$snap['epoch'];
    if ($epoch < 1) return 'epoch tidak valid';
    $now = $nowEpoch === null ? time() : (int)$nowEpoch;
    $sourceAge = $now - $epoch;
    if ($sourceAge < -300) return 'epoch masa depan';
    if ($sourceAge > 86400) return 'snapshot sumber basi >24 jam (umur sumber)';
    if (!isset($snap['totals']) || !is_array($snap['totals'])) return 'totals hilang';
    $clean = [];
    foreach ($snap['totals'] as $t) {
        if (!is_int($t) && !(is_string($t) && ctype_digit($t))) return 'total bukan int';
        $t = (int)$t;
        if ($t <= 0) return 'total tidak valid';
        $mod = $t % 1000;
        if ($mod < $profile['mod_min'] || $mod > $profile['mod_max']) {
            return 'mod di luar kelas deny ' . $profile['name'];
        }
        if (isset($clean[$t])) return 'total duplikat';
        $clean[$t] = true;
    }
    $totals = array_keys($clean);
    sort($totals, SORT_NUMERIC);
    if (!isset($snap['count']) || (int)$snap['count'] !== count($totals)) return 'count tidak cocok';
    if (!isset($snap['digest']) || !hash_equals(a72_digest($totals), (string)$snap['digest'])) {
        return 'digest tidak cocok';
    }
    return null;
}

// HMAC transport: kunci bersama berkas mode 600 di kedua host,
// dibagikan lewat jalur operator terautentikasi (SSH host-key),
// tidak pernah lewat snapshot itu sendiri.
function a72_snapshot_canonical(array $snap) {
    $totals = array_map('intval', $snap['totals'] ?? []);
    sort($totals, SORT_NUMERIC);
    return json_encode([
        'source_billing' => (string)($snap['source_billing'] ?? ''),
        'epoch' => (int)($snap['epoch'] ?? 0),
        'count' => (int)($snap['count'] ?? -1),
        'digest' => (string)($snap['digest'] ?? ''),
        'totals' => $totals,
    ]);
}
function a72_sign_snapshot(array $snap, $key) {
    if (!is_string($key) || strlen($key) < 32) throw new InvalidArgumentException('kunci HMAC terlalu pendek');
    $snap['hmac'] = hash_hmac('sha256', a72_snapshot_canonical($snap), $key);
    return $snap;
}
function a72_verify_snapshot_hmac(array $snap, $key) {
    if (!is_string($key) || strlen($key) < 32) return false;
    if (!isset($snap['hmac']) || !is_string($snap['hmac'])) return false;
    return hash_equals(hash_hmac('sha256', a72_snapshot_canonical($snap), $key), $snap['hmac']);
}
function a72_read_hmac_key($path) {
    if (!is_file($path)) throw new RuntimeException('berkas kunci HMAC tidak ada');
    $perm = fileperms($path);
    if ($perm === false || ($perm & 0077) !== 0) {
        throw new RuntimeException('berkas kunci HMAC wajib mode 600');
    }
    $key = file_get_contents($path);
    if ($key === false) throw new RuntimeException('kunci HMAC tidak terbaca');
    $key = rtrim($key, "\r\n");
    if (strlen($key) < 32) throw new RuntimeException('kunci HMAC terlalu pendek');
    return $key;
}

// Tulis berkas atomik: umask 077 SEBELUM berkas lahir, temp di
// direktori yang sama (mode 600 dari tempnam), fsync, rename.
// Target lama mode longgar diganti atomik, tidak pernah terbuka
// sesaat dengan mode longgar.
function a72_write_file_atomic_600($path, $content) {
    $dir = dirname($path);
    if (!is_dir($dir)) throw new RuntimeException('direktori tujuan tidak ada');
    $oldUmask = umask(0077);
    $tmp = null;
    try {
        $tmp = tempnam($dir, '.a72snap-');
        if ($tmp === false || dirname($tmp) !== $dir) {
            if (is_string($tmp) && is_file($tmp)) unlink($tmp);
            throw new RuntimeException('temp snapshot gagal di direktori tujuan');
        }
        if (!chmod($tmp, 0600)) throw new RuntimeException('chmod temp gagal');
        $fh = fopen($tmp, 'wb');
        if ($fh === false) throw new RuntimeException('temp snapshot tidak terbuka');
        $len = strlen($content); $off = 0;
        while ($off < $len) {
            $w = fwrite($fh, substr($content, $off));
            if ($w === false || $w === 0) { fclose($fh); throw new RuntimeException('tulis snapshot gagal'); }
            $off += $w;
        }
        if (!fflush($fh)) { fclose($fh); throw new RuntimeException('fflush snapshot gagal'); }
        if (function_exists('fsync')) fsync($fh);
        if (!fclose($fh)) throw new RuntimeException('tutup snapshot gagal');
        if (!rename($tmp, $path)) throw new RuntimeException('rename snapshot gagal');
        $tmp = null;
        $perm = fileperms($path);
        if ($perm === false || ($perm & 0777) !== 0600) {
            throw new RuntimeException('mode snapshot akhir bukan 600');
        }
    } finally {
        if (is_string($tmp) && is_file($tmp)) unlink($tmp);
        umask($oldUmask);
    }
}

// ---- meta / seed ----
function a72_meta($conn) {
    return a72_q_one($conn, "SELECT version,generation,source_epoch,total_count,digest,source,synced_at,note,UNIX_TIMESTAMP() AS now_epoch FROM paylist_legacy_deny_meta WHERE id=1");
}
function a72_is_seed_meta($m) {
    return $m !== null
        && (int)$m['version'] === 1 && (int)$m['generation'] === 1
        && (int)$m['source_epoch'] === 1 && (int)$m['total_count'] === 0
        && hash_equals(hash('sha256', ''), (string)$m['digest'])
        && (string)$m['source'] === 'audit68-empty'
        && (string)$m['note'] === 'deny kosong awal audit68';
}
// Isi log seed harus persis satu baris seed DDL; apa pun selain itu
// (log hilang, baris ekstra, field beda) = bootstrap ditolak.
function a72_seed_log_exact($conn, $meta) {
    $r = a72_q($conn, "SELECT generation,version,digest,total_count,source_epoch,source,note,synced_at FROM paylist_legacy_deny_sync_log ORDER BY generation ASC");
    $rows = [];
    while ($x = $r->fetch_assoc()) $rows[] = $x;
    $r->free();
    if (count($rows) !== 1) return false;
    $l = $rows[0];
    return (int)$l['generation'] === 1 && (int)$l['version'] === 1
        && (int)$l['total_count'] === 0 && (int)$l['source_epoch'] === 1
        && hash_equals(hash('sha256', ''), (string)$l['digest'])
        && (string)$l['source'] === 'audit68-empty'
        && (string)$l['note'] === 'deny kosong awal audit68'
        && (string)$l['synced_at'] === (string)$meta['synced_at'];
}

// Bootstrap atomik. GET_LOCK + transaksi koneksi sama, semua dicek.
function a72_deny_bootstrap($conn, array $profile, array $snap, $source, $note, $expectedSource = null) {
    $res = ['ok' => false, 'generation' => null, 'version' => null, 'digest' => null, 'error' => null];
    $err = a72_validate_snapshot($profile, $snap, null, $expectedSource);
    if ($err !== null) { $res['error'] = 'snapshot tidak valid: ' . $err; return $res; }
    $totals = array_map('intval', $snap['totals']);
    sort($totals, SORT_NUMERIC);
    $digest = a72_digest($totals);
    $epoch = (int)$snap['epoch'];
    $locked = false; $ownTx = false;
    try {
        a72_get_lock($conn, $profile['lock']);
        $locked = true;
        a72_begin($conn);
        $ownTx = true;
        $nowRow = a72_q_one($conn, "SELECT NOW() AS n");
        if ($nowRow === null) throw new RuntimeException('NOW tidak terbaca');
        $now = $nowRow['n'];
        $m = a72_q_one($conn, "SELECT version,generation,source_epoch,total_count,digest,source,synced_at,note FROM paylist_legacy_deny_meta WHERE id=1 FOR UPDATE");
        $nTotal = (int)a72_q_one($conn, "SELECT COUNT(*) c FROM paylist_legacy_deny_total")['c'];
        $nLog = (int)a72_q_one($conn, "SELECT COUNT(*) c FROM paylist_legacy_deny_sync_log")['c'];
        if ($m === null) {
            if ($nTotal !== 0 || $nLog !== 0) {
                $res['error'] = 'total/log tidak kosong tanpa meta — keadaan tidak konsisten, bootstrap ditolak';
                return $res;
            }
            $gen = 1; $ver = 1;
            $ins = a72_prepare($conn, "INSERT INTO paylist_legacy_deny_meta (id,version,synced_at,source,total_count,digest,generation,source_epoch,note) VALUES (1,1,?,?,?,?,1,?,?)");
            $tc = count($totals);
            a72_bind($ins, 'ssisis', [$now, $source, $tc, $digest, $epoch, $note]);
            a72_exec_stmt($ins);
            if ($ins->affected_rows !== 1) { $ins->close(); throw new RuntimeException('meta bootstrap affected_rows bukan 1'); }
            $ins->close();
        } elseif (a72_is_seed_meta($m)) {
            if ($nTotal !== 0 || $nLog !== 1 || !a72_seed_log_exact($conn, $m)) {
                $res['error'] = 'meta seed tetapi total/isi log tidak persis seed — bootstrap ditolak';
                return $res;
            }
            $gen = 2; $ver = 2;
            $tc = count($totals);
            $upd = a72_prepare($conn, "UPDATE paylist_legacy_deny_meta SET version=2,generation=2,synced_at=?,source=?,total_count=?,digest=?,source_epoch=?,note=? WHERE id=1 AND generation=1 AND source_epoch=1 AND total_count=0");
            a72_bind($upd, 'ssisis', [$now, $source, $tc, $digest, $epoch, $note]);
            a72_exec_stmt($upd);
            if ($upd->affected_rows !== 1) { $upd->close(); throw new RuntimeException('meta seed CAS gagal'); }
            $upd->close();
        } else {
            $res['error'] = 'meta sudah terinisialisasi — bootstrap ditolak, pakai refresh CAS';
            return $res;
        }
        $it = a72_prepare($conn, "INSERT INTO paylist_legacy_deny_total (total,note) VALUES (?,?)");
        $denyNote = 'bootstrap-a72-gen' . $gen;
        foreach ($totals as $t) {
            a72_bind($it, 'is', [$t, $denyNote]);
            a72_exec_stmt($it);
            if ($it->affected_rows !== 1) { $it->close(); throw new RuntimeException('total bootstrap affected_rows bukan 1'); }
        }
        $it->close();
        $tc = count($totals);
        $log = a72_prepare($conn, "INSERT INTO paylist_legacy_deny_sync_log (generation,source_epoch,version,digest,total_count,synced_at,source,note) VALUES (?,?,?,?,?,?,?,?)");
        a72_bind($log, 'iiisisss', [$gen, $epoch, $ver, $digest, $tc, $now, $source, $note]);
        a72_exec_stmt($log);
        if ($log->affected_rows !== 1) { $log->close(); throw new RuntimeException('log bootstrap affected_rows bukan 1'); }
        $log->close();
        a72_commit($conn);
        $ownTx = false;
        $res['ok'] = true; $res['generation'] = $gen; $res['version'] = $ver; $res['digest'] = $digest;
        return $res;
    } catch (Throwable $e) {
        error_log('Deny bootstrap ' . $profile['name'] . ' GAGAL: ' . get_class($e) . ' code=' . (int)$e->getCode());
        $res['error'] = 'bootstrap deny gagal';
        return $res;
    } finally {
        if ($ownTx) a72_rollback_quiet($conn);
        if ($locked) a72_release_lock_quiet($conn, $profile['lock']);
    }
}

// Refresh berkala. Meta hilang/seed -> bootstrap; selain itu sync
// resmi CAS. Hasil sync divalidasi bentuknya (tanpa sukses palsu).
function a72_deny_refresh($conn, array $profile, array $snap, $source, $note, $expectedSource = null) {
    $err = a72_validate_snapshot($profile, $snap, null, $expectedSource);
    if ($err !== null) {
        return ['ok' => false, 'generation' => null, 'version' => null, 'digest' => null,
                'error' => 'snapshot tidak valid: ' . $err];
    }
    try {
        $m = a72_meta($conn);
    } catch (Throwable $e) {
        return ['ok' => false, 'generation' => null, 'version' => null, 'digest' => null,
                'error' => 'meta tidak terbaca'];
    }
    if ($m === null || a72_is_seed_meta($m)) {
        return a72_deny_bootstrap($conn, $profile, $snap, $source, $note, $expectedSource);
    }
    $epoch = (int)$snap['epoch'];
    $curEpoch = (int)$m['source_epoch'];
    $digest = a72_digest(array_map('intval', $snap['totals']));
    if ($epoch === $curEpoch && hash_equals((string)$m['digest'], $digest)) {
        return ['ok' => true, 'noop' => true, 'generation' => (int)$m['generation'],
                'version' => (int)$m['version'], 'digest' => $digest, 'error' => null];
    }
    if ($epoch <= $curEpoch) {
        return ['ok' => false, 'generation' => (int)$m['generation'], 'version' => (int)$m['version'],
                'digest' => (string)$m['digest'],
                'error' => 'source epoch tidak lebih baru (sumber ' . $epoch . ', tersimpan ' . $curEpoch . ') — ditolak tanpa tulis'];
    }
    $syncFn = $profile['sync_fn'];
    if (!function_exists($syncFn)) {
        return ['ok' => false, 'generation' => null, 'version' => null, 'digest' => null,
                'error' => 'fungsi sync resmi tidak termuat'];
    }
    $r = $syncFn($conn, array_map('intval', $snap['totals']), $source, $note,
                 (int)$m['generation'], $epoch);
    if (!is_array($r) || empty($r['ok']) || !isset($r['generation'])
        || (int)$r['generation'] !== (int)$m['generation'] + 1) {
        return ['ok' => false, 'generation' => (int)$m['generation'], 'version' => (int)$m['version'],
                'digest' => (string)$m['digest'],
                'error' => 'sync resmi gagal/generation tidak naik tepat 1'];
    }
    return $r;
}

// Status operator: snapshot konsisten satu transaksi READ ONLY
// REPEATABLE READ; inkonsistensi sesaat (refresh konkuren pada
// isolasi sesi lain) di-retry terbatas sebelum INVALID.
function a72_deny_status_once($conn, array $profile) {
    a72_begin($conn, true);
    try {
        $m = a72_meta($conn);
        if ($m === null) {
            $out = ['state' => 'INVALID', 'reason' => 'meta-hilang', 'exit' => 2];
            a72_commit($conn);
            return $out;
        }
        if (a72_is_seed_meta($m)) {
            $exact = a72_seed_log_exact($conn, $m);
            $out = ['state' => 'INVALID',
                    'reason' => $exact ? 'meta-seed-belum-bootstrap' : 'seed-log-tidak-persis',
                    'exit' => 2];
            a72_commit($conn);
            return $out;
        }
        $sourceAge = (int)$m['now_epoch'] - (int)$m['source_epoch'];
        $r = a72_q($conn, "SELECT total FROM paylist_legacy_deny_total ORDER BY total ASC");
        $totals = [];
        while ($x = $r->fetch_assoc()) $totals[] = (int)$x['total'];
        $r->free();
        if (count($totals) !== (int)$m['total_count'] || !hash_equals(a72_digest($totals), (string)$m['digest'])) {
            $out = ['state' => 'INVALID', 'reason' => 'isi-tidak-cocok-meta', 'exit' => 2, 'retryable' => true];
            a72_commit($conn);
            return $out;
        }
        $log = a72_q_one($conn, "SELECT generation,version,digest,total_count,source_epoch FROM paylist_legacy_deny_sync_log WHERE generation=" . (int)$m['generation']);
        if (!$log || (int)$log['version'] !== (int)$m['version']
            || (int)$log['total_count'] !== (int)$m['total_count']
            || !hash_equals((string)$log['digest'], (string)$m['digest'])
            || (int)$log['source_epoch'] !== (int)$m['source_epoch']) {
            $out = ['state' => 'INVALID', 'reason' => 'log-generasi-tidak-cocok', 'exit' => 2, 'retryable' => true];
            a72_commit($conn);
            return $out;
        }
        $max = a72_q_one($conn, "SELECT MAX(generation) AS mx FROM paylist_legacy_deny_sync_log");
        if ($max === null || $max['mx'] === null || (int)$max['mx'] !== (int)$m['generation']) {
            $out = ['state' => 'INVALID', 'reason' => 'generation-bukan-terbaru', 'exit' => 2, 'retryable' => true];
            a72_commit($conn);
            return $out;
        }
        $state = ($sourceAge < -300 || $sourceAge > 86400) ? 'STALE' : ($sourceAge > 43200 ? 'WARN' : 'FRESH');
        $out = ['state' => $state, 'source_age_s' => $sourceAge,
                'generation' => (int)$m['generation'], 'version' => (int)$m['version'],
                'source_epoch' => (int)$m['source_epoch'], 'count' => (int)$m['total_count'],
                'source' => $m['source'], 'synced_at' => $m['synced_at'],
                'digest12' => substr((string)$m['digest'], 0, 12),
                'exit' => $state === 'FRESH' ? 0 : ($state === 'WARN' ? 1 : 2)];
        a72_commit($conn);
        return $out;
    } catch (Throwable $e) {
        a72_rollback_quiet($conn);
        throw $e;
    }
}
function a72_deny_status($conn, array $profile) {
    $last = null;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        try {
            $st = a72_deny_status_once($conn, $profile);
        } catch (Throwable $e) {
            return ['state' => 'INVALID', 'reason' => 'meta-tidak-terbaca', 'exit' => 2];
        }
        if (empty($st['retryable'])) { unset($st['retryable']); return $st; }
        $last = $st;
        if ($attempt < 2) usleep(50000);
    }
    unset($last['retryable']);
    return $last;
}

// Gerbang pemasangan reader TTL: hanya sesudah bootstrap segar
// terverifikasi (FRESH dua kali baca konsisten, generation sama).
function a72_reader_install_gate($conn, array $profile) {
    $a = a72_deny_status($conn, $profile);
    if ($a['state'] !== 'FRESH') return ['ok' => false, 'status' => $a];
    $b = a72_deny_status($conn, $profile);
    if ($b['state'] !== 'FRESH' || $b['generation'] !== $a['generation']
        || $b['digest12'] !== $a['digest12']) {
        return ['ok' => false, 'status' => $b];
    }
    return ['ok' => true, 'status' => $b];
}

// ---- ekspor otoritatif: koneksi RO khusus + identitas terverifikasi ----
// $expectedIdentity wajib memuat database + user; hostname/server_id
// dicek bila diberikan. Grant user tidak boleh memuat tulis/DDL.
function a72_verify_ro_identity($conn, array $expectedIdentity) {
    if (empty($expectedIdentity['database']) || empty($expectedIdentity['user'])) {
        throw new InvalidArgumentException('identitas ekspor wajib database+user');
    }
    $row = a72_q_one($conn, "SELECT DATABASE() AS db, CURRENT_USER() AS u, @@hostname AS h, @@server_id AS sid");
    if ($row === null) throw new RuntimeException('identitas DB tidak terbaca');
    if ((string)$row['db'] !== (string)$expectedIdentity['database']) {
        throw new RuntimeException('database ekspor tidak sesuai identitas');
    }
    if ((string)$row['u'] !== (string)$expectedIdentity['user']) {
        throw new RuntimeException('user ekspor bukan user read-only khusus');
    }
    if (isset($expectedIdentity['hostname']) && (string)$row['h'] !== (string)$expectedIdentity['hostname']) {
        throw new RuntimeException('hostname ekspor tidak sesuai identitas');
    }
    if (isset($expectedIdentity['server_id']) && (int)$row['sid'] !== (int)$expectedIdentity['server_id']) {
        throw new RuntimeException('server_id ekspor tidak sesuai identitas');
    }
    $r = a72_q($conn, "SHOW GRANTS FOR CURRENT_USER()");
    $write = ['INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER',
              'INDEX', 'REFERENCES', 'TRIGGER', 'EVENT', 'GRANT OPTION',
              'ALL PRIVILEGES', 'SUPER', 'FILE', 'PROCESS', 'RELOAD',
              'SHUTDOWN', 'CREATE USER', 'LOCK TABLES'];
    while ($g = $r->fetch_row()) {
        $grant = strtoupper((string)$g[0]);
        foreach ($write as $w) {
            if (preg_match('/\b' . preg_quote($w, '/') . '\b/', $grant)) {
                $r->free();
                throw new RuntimeException('grant ekspor memuat hak tulis/DDL: ' . $w);
            }
        }
    }
    $r->free();
    return $row;
}

// Total persis matcher: ceil(float base) + ceil(ceil(base)*0.007)
// + kode_unik, aritmetika float yang sama dengan matcher (bukan
// pembulatan desimal "lebih benar" yang bisa beda di batas).
function a72_expected_total($base, $kode) {
    $b = (int)ceil((float)$base);
    return $b + (int)ceil($b * 0.007) + (int)$kode;
}

function a72_export_snapshot($roConn, $sourceName, $sourceLabel, array $expectedIdentity) {
    if ($sourceName === 'v2new') {
        $eligibleFn = 'qris_d36_row_eligible';
        $tombFn = 'qris_tombstone_totals';
        $d36TombFn = 'qris_d36_tombstone_nominals';
        $modMin = 59; $modMax = 199; // kelas deny warganet
    } elseif ($sourceName === 'warganet') {
        $eligibleFn = 'paylist_d36_row_eligible';
        $tombFn = 'warganet_tombstone_totals';
        $d36TombFn = 'paylist_d36_tombstone_nominals';
        $modMin = 200; $modMax = 999; // kelas deny v2New
    } else {
        throw new InvalidArgumentException('sourceName tidak dikenal');
    }
    foreach ([$eligibleFn, $tombFn, $d36TombFn] as $fn) {
        if (!function_exists($fn)) {
            throw new RuntimeException('fungsi eligibilitas matcher tidak termuat: ' . $fn);
        }
    }
    a72_verify_ro_identity($roConn, $expectedIdentity);
    a72_begin($roConn, true);
    try {
        $epochRow = a72_q_one($roConn, "SELECT UNIX_TIMESTAMP() AS e");
        if ($epochRow === null) throw new RuntimeException('epoch sumber tidak terbaca');
        $epoch = (int)$epochRow['e'];
        $tombTotals = $tombFn($roConn);
        $d36Tomb = $d36TombFn($roConn);
        if (!is_array($tombTotals) || !is_array($d36Tomb)) {
            throw new RuntimeException('tombstone matcher tidak terbaca');
        }
        if ($sourceName === 'v2new') {
            $r = a72_q($roConn, "SELECT id,tagihan,addon,biaya_instalasi,pajak,diskon,total_tagihan,kode_unik,status,expired_at,code_retired_at,router,merchant_id_snapshot,retention_deadline_utc FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
        } else {
            $r = a72_q($roConn, "SELECT id,tagihan,kode_unik,status,expired_at,code_retired_at,nama_mitra,merchant_id_snapshot,retention_deadline_utc FROM payment WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
        }
        $totals = [];
        while ($x = $r->fetch_assoc()) {
            // kode_unik = 0 tetap kandidat matcher (IS NOT NULL);
            // tidak ada saringan > 0 di sini.
            if (!$eligibleFn($roConn, $x, $epoch)) continue;
            if ($sourceName === 'v2new') {
                $base = ((float)$x['total_tagihan'] > 0) ? (float)$x['total_tagihan']
                    : (float)$x['tagihan'] + (float)$x['addon'] + (float)$x['biaya_instalasi']
                      + (float)$x['pajak'] - (float)$x['diskon'];
            } else {
                $base = (float)$x['tagihan'];
            }
            $total = a72_expected_total($base, $x['kode_unik']);
            if (isset($tombTotals[$total])) continue;
            if (isset($d36Tomb[$total]) && (int)$d36Tomb[$total] !== (int)$x['id']) continue;
            $mod = $total % 1000;
            if ($mod >= $modMin && $mod <= $modMax) $totals[] = $total;
        }
        $r->free();
        a72_commit($roConn);
    } catch (Throwable $e) {
        a72_rollback_quiet($roConn);
        throw $e;
    }
    $totals = array_values(array_unique($totals));
    sort($totals, SORT_NUMERIC);
    return ['source_billing' => $sourceLabel, 'epoch' => $epoch,
            'count' => count($totals), 'digest' => a72_digest($totals), 'totals' => $totals];
}

// ---- ekspor LEGACY pra-migrasi (Audit75) ----
// Sumber deny billing lawan SEBELUM billing sumber dimigrasi:
// exporter penuh di atas membaca kolom/tabel skema baru
// (expired_at, code_retired_at, merchant_id_snapshot,
// retention_deadline_utc, paylist_legacy_tombstone_total,
// paylist_code_tombstone) + fungsi alokator baru, yang semuanya
// BELUM ada di produksi legacy hari ini (terverifikasi read-only
// Audit75: proforma v2 17 kolom, payment warganet 12 kolom, tanpa
// tabel paylist_* deny/tombstone/merchant). Varian ini mandiri
// (tanpa --alloc/fungsi alokator) dan hanya membaca kolom legacy
// yang sudah ada: proforma(id,tagihan,addon,biaya_instalasi,pajak,
// diskon,total_tagihan,kode_unik,status,router) /
// payment(id,tagihan,kode_unik,status,nama_mitra).
//
// Eligibilitas legacy = SUPERSET fail-closed: semua baris
// UNPAID/PENDING/EXPIRED berkode (termasuk kode_unik=0) dihitung
// terpegang. Tanpa expired_at/deadline retensi, EXPIRED berkode
// tidak bisa dibuktikan bebas, jadi tetap masuk deny (arah aman:
// alokator lawan melewati total ekstra, tidak pernah menabrak).
// Tombstone tidak dikurangkan: tabel/kolom pensiun belum ada dan
// sweep pensiun belum berjalan pra-migrasi, jadi himpunan pensiun
// kosong karena konstruksi, bukan asumsi. Formula total dan
// saringan kelas mod persis exporter penuh.
//
// Penjaga transisi: bila skema baru terdeteksi (kolom
// merchant_id_snapshot ATAU tabel paylist_code_tombstone ada),
// ekspor legacy DITOLAK — sesudah DDL billing sumber, operator
// wajib mengganti EXPORT_CMD ke exporter penuh di jendela billing
// itu; kegagalan tertutup ini membuat kelalaian terlihat (deny
// menua fail-closed) alih-alih superset basi berjalan diam-diam.
function a72_export_snapshot_legacy($roConn, $sourceName, $sourceLabel, array $expectedIdentity) {
    if ($sourceName === 'v2new') {
        $modMin = 59; $modMax = 199; // kelas deny warganet
        $invoiceTable = 'proforma';
        $sql = "SELECT id,tagihan,addon,biaya_instalasi,pajak,diskon,total_tagihan,kode_unik,status,router FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL";
    } elseif ($sourceName === 'warganet') {
        $modMin = 200; $modMax = 999; // kelas deny v2New
        $invoiceTable = 'payment';
        $sql = "SELECT id,tagihan,kode_unik,status,nama_mitra FROM payment WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL";
    } else {
        throw new InvalidArgumentException('sourceName tidak dikenal');
    }
    a72_verify_ro_identity($roConn, $expectedIdentity);
    a72_begin($roConn, true);
    try {
        $epochRow = a72_q_one($roConn, "SELECT UNIX_TIMESTAMP() AS e");
        if ($epochRow === null) throw new RuntimeException('epoch sumber tidak terbaca');
        $epoch = (int)$epochRow['e'];
        $newCol = a72_q_one($roConn, "SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . $invoiceTable . "' AND COLUMN_NAME='merchant_id_snapshot'");
        $newTab = a72_q_one($roConn, "SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_code_tombstone'");
        if ((int)($newCol['c'] ?? 0) > 0 || (int)($newTab['c'] ?? 0) > 0) {
            throw new RuntimeException('skema baru terdeteksi di sumber: ekspor legacy ditolak, pakai exporter penuh');
        }
        $r = a72_q($roConn, $sql);
        $totals = [];
        while ($x = $r->fetch_assoc()) {
            if ($sourceName === 'v2new') {
                $base = ((float)$x['total_tagihan'] > 0) ? (float)$x['total_tagihan']
                    : (float)$x['tagihan'] + (float)$x['addon'] + (float)$x['biaya_instalasi']
                      + (float)$x['pajak'] - (float)$x['diskon'];
            } else {
                $base = (float)$x['tagihan'];
            }
            $total = a72_expected_total($base, $x['kode_unik']);
            $mod = $total % 1000;
            if ($mod >= $modMin && $mod <= $modMax) $totals[] = $total;
        }
        $r->free();
        a72_commit($roConn);
    } catch (Throwable $e) {
        a72_rollback_quiet($roConn);
        throw $e;
    }
    $totals = array_values(array_unique($totals));
    sort($totals, SORT_NUMERIC);
    return ['source_billing' => $sourceLabel, 'epoch' => $epoch,
            'count' => count($totals), 'digest' => a72_digest($totals), 'totals' => $totals];
}

// ---- merchant mapping + kohort historis dari provenance persisten ----
function a72_merchant_ensure($conn, array $profile, array $labels, $provenance) {
    $resolveFn = $profile['resolve_fn'];
    $createFn = $profile['create_fn'];
    if (!function_exists($resolveFn) || !function_exists($createFn)) {
        return ['ok' => false, 'error' => 'fungsi merchant alokator tidak termuat', 'map' => []];
    }
    $out = [];
    foreach ($labels as $label) {
        if (trim((string)$label) === '') {
            return ['ok' => false, 'error' => 'label kosong bukan merchant bernama', 'map' => $out];
        }
        $mid = $resolveFn($conn, $label);
        $created = false;
        if ($mid === null) {
            $mid = $createFn($conn, $label, $provenance);
            $created = true;
            if (!is_string($mid) || $mid === '') {
                return ['ok' => false, 'error' => 'create merchant gagal untuk label ' . $label, 'map' => $out];
            }
        }
        if ($resolveFn($conn, $label) !== $mid) {
            return ['ok' => false, 'error' => 'resolve tidak stabil untuk label ' . $label, 'map' => $out];
        }
        try {
            $st = a72_prepare($conn, "SELECT COUNT(*) c FROM paylist_merchant_alias WHERE merchant_id=? AND valid_to_utc IS NULL");
            a72_bind($st, 's', [$mid]);
            $row = a72_stmt_one($st);
            $st->close();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'alias tidak terbaca untuk label ' . $label, 'map' => $out];
        }
        if ($row === null || (int)$row['c'] !== 1) {
            return ['ok' => false, 'error' => 'alias terbuka bukan tepat 1 untuk label ' . $label, 'map' => $out];
        }
        $out[$label] = ['merchant_id' => $mid, 'created' => $created];
    }
    return ['ok' => true, 'error' => null, 'map' => $out];
}

function a72_invoice_row($conn, array $profile, $invoiceId) {
    $st = a72_prepare($conn, "SELECT id,status," . $profile['label_col'] . " AS label,merchant_id_snapshot,merchant_snapshot_source,merchant_snapshot_at_utc FROM " . $profile['invoice_table'] . " WHERE id=?");
    $id = (int)$invoiceId;
    a72_bind($st, 'i', [$id]);
    $row = a72_stmt_one($st);
    $st->close();
    return $row;
}

// Resolusi merchant invoice dari provenance persisten saja:
// snapshot persisten menang; label bernama lewat alias; label
// kosong tanpa snapshot = null. TIDAK ada parameter flag kohort.
function a72_resolve_invoice_merchant($conn, array $profile, $invoiceId) {
    try {
        $row = a72_invoice_row($conn, $profile, $invoiceId);
    } catch (Throwable $e) {
        return null;
    }
    if ($row === null) return null;
    $snap = $row['merchant_id_snapshot'];
    if ($snap !== null && $snap !== '') return (string)$snap;
    $label = trim((string)($row['label'] ?? ''));
    if ($label === '') return null; // mitra hilang baru: fail-closed
    $resolveFn = $profile['resolve_fn'];
    if (!function_exists($resolveFn)) return null;
    return $resolveFn($conn, $row['label']);
}

// Langkah bootstrap operator kohort historis: enumerasi ID invoice
// eksplisit (hasil query produksi terverifikasi owner, mis. 35 NULL
// + 14 kosong UNPAID warganet). Setiap baris diverifikasi dari
// provenance persistennya sendiri (label kosong, status aktif,
// snapshot belum ada / sudah __default__ dari langkah ini) lalu
// snapshot __default__ ditulis sekali (trigger immutable, label
// historis tidak diubah, tanpa backfill label). Satu transaksi di
// bawah GET_LOCK alokator; satu baris tidak cocok = semua batal.
function a72_cohort_snapshot_historical($conn, array $profile, array $invoiceIds, $expectedCount = null) {
    $ids = [];
    foreach ($invoiceIds as $id) {
        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            return ['ok' => false, 'error' => 'id invoice kohort bukan int', 'done' => 0];
        }
        $id = (int)$id;
        if ($id <= 0 || isset($ids[$id])) {
            return ['ok' => false, 'error' => 'id invoice kohort duplikat/tidak valid', 'done' => 0];
        }
        $ids[$id] = true;
    }
    $ids = array_keys($ids);
    if ($expectedCount !== null && count($ids) !== (int)$expectedCount) {
        return ['ok' => false, 'error' => 'jumlah kohort tidak sesuai harapan', 'done' => 0];
    }
    $byIdFn = $profile['snapshot_by_id_fn'];
    if (!function_exists($byIdFn)) {
        return ['ok' => false, 'error' => 'fungsi snapshot_by_id tidak termuat', 'done' => 0];
    }
    $locked = false; $ownTx = false;
    try {
        a72_get_lock($conn, $profile['lock']);
        $locked = true;
        a72_begin($conn);
        $ownTx = true;
        foreach ($ids as $id) {
            $row = a72_invoice_row($conn, $profile, $id);
            if ($row === null) throw new RuntimeException('invoice kohort tidak ditemukan: ' . $id);
            if (!in_array($row['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
                throw new RuntimeException('invoice kohort bukan status aktif: ' . $id);
            }
            if (trim((string)($row['label'] ?? '')) !== '') {
                throw new RuntimeException('invoice kohort berlabel bernama: ' . $id);
            }
            $snap = $row['merchant_id_snapshot'];
            if ($snap !== null && $snap !== '') {
                if ($snap === '__default__' && $row['merchant_snapshot_source'] === 'hist-cohort-a72') {
                    continue; // idempoten langkah yang sama
                }
                throw new RuntimeException('invoice kohort sudah bersnapshot lain: ' . $id);
            }
            $mid = $byIdFn($conn, $id, '__default__', 'hist-cohort-a72');
            if ($mid !== '__default__') {
                throw new RuntimeException('snapshot kohort gagal: ' . $id);
            }
        }
        a72_commit($conn);
        $ownTx = false;
        return ['ok' => true, 'error' => null, 'done' => count($ids)];
    } catch (Throwable $e) {
        error_log('Kohort historis ' . $profile['name'] . ' GAGAL: ' . get_class($e));
        return ['ok' => false, 'error' => $e->getMessage(), 'done' => 0];
    } finally {
        if ($ownTx) a72_rollback_quiet($conn);
        if ($locked) a72_release_lock_quiet($conn, $profile['lock']);
    }
}
