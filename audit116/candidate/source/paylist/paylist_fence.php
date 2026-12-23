<?php
// Fence + acknowledgment penyelesaian Audit39-P1 D21 (staging saja).
//
// Menjawab audit ChatGPT PR #8 7648648274 P1: bukti ketiadaan
// (fence absen / PID tidak terlihat) BUKAN bukti selesai.
//   - Host membangkitkan token acak + generasi monotonik per run,
//     mencatat hash token di fence host + fence container utama,
//     dan menjalankan supervisor di JOB CONTAINER efemeral
//     terkelola host (PID namespace + cgroup sendiri, network
//     namespace container target). Orphan reparent/new-session
//     tetap di dalam job; supervisor (PID 1 job) yang exit
//     menghancurkan namespace itu.
//   - Supervisor menulis ACK atomik (tmp+rename+fsync) berisi hash
//     token, generasi, label, exit, ID container target persis,
//     nama job, verified_quiescence=1 HANYA sesudah quiescence
//     terverifikasi dan exit anak normal (bukan 124/125/126).
//   - Host membersihkan fence HANYA bila ack cocok persis dan
//     exit job normal. Exit abnormal/timeout/client mati tidak
//     pernah clear dari ketiadaan: fence tinggal kotor sampai
//     clear-verify operator (ack-recovery, atau isolasi
//     terverifikasi/restart terkendali terikat ID persis +
//     rekonsiliasi efek tak pasti).
//   - ENOENT dibedakan dari tak terbaca/rusak di semua jalur:
//     fence, /proc (entri tak terbaca/rusak yang direktorinya
//     masih ada = scan tidak lengkap = bukti tidak cukup),
//     cgroup.procs. Semua selain ENOENT = fail-closed.
//   - Supervisor menolak start terlambat melewati batas host
//     (PAYLIST_RUN_START_BY) sebelum acquire/spawn.
// CLI: status | acquire | clear-host | clear-verify
// Exit: 0 bersih/berhasil, 6 fence aktif, 125 bukti tidak cukup/
// rusak/survivor, 2 pemakaian salah. Hanya CLI.
// Audit44 D21: berkas ini boleh di-include dari web (gate flush
// efek kedua); akses HTTP langsung tetap 403.
if (php_sapi_name() !== 'cli'
    && basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'paylist_fence.php') {
    http_response_code(403); exit(403);
}
function pf_test_mode(): bool {
    return getenv('PAYLIST_SUPERVISOR_ALLOW_TEST') === '1';
}
function pf_fence_path(): string {
    $p = getenv('PAYLIST_FENCE_PATH');
    if (pf_test_mode() && is_string($p) && preg_match('#^/tmp/a3[89]-[a-z0-9_-]+\.json$#', $p)) return $p;
    return '/run/lock/paylist-staging-fence.json';
}
function pf_proc_root(): string {
    $p = getenv('PAYLIST_FENCE_PROC_ROOT');
    if (pf_test_mode() && is_string($p) && $p !== '' && $p[0] === '/') return rtrim($p, '/');
    return '/proc';
}
function pf_cgroup_procs(): string {
    $p = getenv('PAYLIST_FENCE_CGROUP_PROCS');
    if (pf_test_mode() && is_string($p) && $p !== '' && $p[0] === '/') return $p;
    return '/sys/fs/cgroup/cgroup.procs';
}
function pf_token_hash(string $token): string { return hash('sha256', $token); }

// Baca berkas dengan pembedaan ENOENT vs tak terbaca.
// Return ['state'=>'absent'|'ok'|'unreadable', 'raw'=>?string]
function pf_read_file_state(string $path): array {
    if (!file_exists($path)) {
        // ENOENT hanya bila direktori induk terbaca (bukan izin hilang).
        $dir = dirname($path);
        if (is_dir($dir) && is_readable($dir)) return ['state' => 'absent', 'raw' => null];
        return ['state' => 'unreadable', 'raw' => null];
    }
    $raw = @file_get_contents($path);
    if ($raw === false) return ['state' => 'unreadable', 'raw' => null];
    return ['state' => 'ok', 'raw' => $raw];
}
// Keadaan fence: absent | ok | corrupt | unreadable.
function pf_read_state(): array {
    $r = pf_read_file_state(pf_fence_path());
    if ($r['state'] !== 'ok') return ['state' => $r['state'], 'data' => null];
    $j = json_decode((string)$r['raw'], true);
    if (!is_array($j) || (!isset($j['token_hash']) && !isset($j['token']))) {
        return ['state' => 'corrupt', 'data' => null];
    }
    return ['state' => 'ok', 'data' => $j];
}
function pf_read(): ?array {
    $s = pf_read_state();
    return $s['state'] === 'ok' ? $s['data'] : null;
}
function pf_read_public(): ?array {
    $s = pf_read_state();
    if ($s['state'] !== 'ok') return ['fence_state' => $s['state']];
    $d = $s['data'];
    unset($d['token']);
    if (isset($d['token_hash'])) $d['token_hash'] = substr((string)$d['token_hash'], 0, 12) . '…';
    return $d;
}

// Pindai /proc LENGKAP atau nyatakan tidak lengkap.
// Entri pid yang stat-nya tak terbaca/rusak PADAHAL direktorinya
// masih ada = visibilitas parsial = bukti tidak cukup (fail-closed).
// Entri yang direktorinya sudah hilang = proses exit di tengah
// scan (ENOENT sah, bukan parsial).
// Return [scan pid=>[ppid,pgid,sid,state,starttime,comm], incomplete[]]
function pf_scan2(): array {
    $root = pf_proc_root();
    $names = @scandir($root);
    if ($names === false) return [[], ["scandir $root gagal (tak terbaca)"]];
    $out = [];
    $incomplete = [];
    foreach ($names as $name) {
        if (!ctype_digit($name)) continue;
        $pid = (int)$name;
        if ($pid <= 0) continue;
        $raw = @file_get_contents($root . '/' . $name . '/stat');
        if ($raw === false) {
            if (is_dir($root . '/' . $name)) $incomplete[] = "pid=$pid stat tak terbaca (direktori masih ada)";
            continue;
        }
        $lp = strpos($raw, '(');
        $rp = strrpos($raw, ')');
        $fields = ($lp !== false && $rp !== false && $rp > $lp)
            ? preg_split('/\s+/', trim(substr($raw, $rp + 1))) : false;
        if ($fields === false || !isset($fields[19]) || (int)trim(substr($raw, 0, $lp)) !== $pid) {
            if (is_dir($root . '/' . $name)) $incomplete[] = "pid=$pid stat rusak/tidak utuh";
            continue;
        }
        $out[$pid] = [
            'ppid' => (int)$fields[1],
            'pgid' => (int)$fields[2],
            'sid' => (int)$fields[3],
            'state' => (string)$fields[0],
            'starttime' => (string)$fields[19],
            'comm' => substr($raw, $lp + 1, $rp - $lp - 1),
        ];
    }
    return [$out, $incomplete];
}
function pf_scan(): array { [$s] = pf_scan2(); return $s; }
function pf_cmdline(int $pid): string {
    $raw = @file_get_contents(pf_proc_root() . '/' . $pid . '/cmdline');
    if ($raw === false) return '';
    return trim(str_replace("\0", ' ', $raw));
}
function pf_descendants(array $scan, int $root): array {
    $kids = [];
    foreach ($scan as $pid => $p) $kids[$p['ppid']][] = $pid;
    $seen = [];
    $stack = [$root];
    while ($stack) {
        $cur = array_pop($stack);
        if (isset($seen[$cur])) continue;
        $seen[$cur] = true;
        foreach ($kids[$cur] ?? [] as $k) $stack[] = $k;
    }
    return array_keys($seen);
}

// Bukti minimum: POSIX, /proc terbaca DAN scan lengkap,
// cgroup.procs terbaca. ENOENT vs tak terbaca dibedakan di pesan.
function pf_evidence_ok(?string &$err = null): bool {
    if (!function_exists('posix_kill') || !function_exists('posix_getpgid')) {
        $err = 'ekstensi POSIX (posix_kill/posix_getpgid) tidak tersedia';
        return false;
    }
    $proc = pf_proc_root();
    $self = pf_read_file_state($proc . '/self/stat');
    if ($self['state'] !== 'ok') {
        $err = $self['state'] === 'absent'
            ? "/proc/self/stat ENOENT ($proc) — bukti hilang"
            : "/proc/self/stat tak terbaca ($proc) — bukti tidak cukup";
        return false;
    }
    [$scan, $incomplete] = pf_scan2();
    if ($incomplete) {
        $err = 'scan /proc tidak lengkap (visibilitas parsial): ' . implode('; ', array_slice($incomplete, 0, 5));
        return false;
    }
    if (!$scan) { $err = 'pindai /proc kosong — bukti tidak cukup'; return false; }
    $cg = pf_read_file_state(pf_cgroup_procs());
    if ($cg['state'] !== 'ok') {
        $err = $cg['state'] === 'absent'
            ? 'cgroup.procs ENOENT (' . pf_cgroup_procs() . ') — bukti hilang'
            : 'cgroup.procs tak terbaca (' . pf_cgroup_procs() . ') — bukti tidak cukup';
        return false;
    }
    return true;
}
function pf_cgroup_pids(): ?array {
    $r = pf_read_file_state(pf_cgroup_procs());
    if ($r['state'] !== 'ok') return null;
    $pids = [];
    foreach (preg_split('/\s+/', trim((string)$r['raw'])) ?: [] as $x) {
        if (ctype_digit($x)) $pids[] = (int)$x;
    }
    return $pids;
}
function pf_fsync_dir(string $dir): void {
    $h = @fopen($dir, 'r');
    if ($h) { if (function_exists('fsync')) @fsync($h); fclose($h); }
}
function pf_write_atomic(string $path, string $content): bool {
    $tmp = $path . '.tmp' . getmypid();
    $h = @fopen($tmp, 'w');
    if ($h === false) return false;
    fwrite($h, $content);
    fflush($h);
    if (function_exists('fsync')) @fsync($h);
    fclose($h);
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    pf_fsync_dir(dirname($path));
    return true;
}
// Ambil fence atomik O_EXCL. Token dari host bila diberikan;
// fence hanya menyimpan HASH token. Return token atau null.
function pf_acquire(string $label, array $extra = [], ?string $token = null): ?string {
    $path = pf_fence_path();
    @mkdir(dirname($path), 0755, true);
    $h = @fopen($path, 'x');
    if ($h === false) return null;
    $token = $token ?? bin2hex(random_bytes(32));
    $data = array_merge([
        'v' => 39,
        'token_hash' => pf_token_hash($token),
        'label' => $label,
        'owner_pid' => getmypid(),
        'started_at' => date('c'),
        'state' => 'active',
        'observed' => [],
        'pgids' => [],
        'sids' => [],
    ], $extra);
    unset($data['token']);
    fwrite($h, json_encode($data) . "\n");
    fflush($h);
    if (function_exists('fsync')) @fsync($h);
    fclose($h);
    pf_fsync_dir(dirname($path));
    return $token;
}
function pf_owns(array $cur, string $token): bool {
    $hash = (string)($cur['token_hash'] ?? '');
    if ($hash !== '') return hash_equals($hash, pf_token_hash($token));
    // Fence legacy a38 menyimpan token plaintext.
    return isset($cur['token']) && hash_equals((string)$cur['token'], $token);
}
function pf_update(string $token, array $patch): bool {
    $cur = pf_read();
    if (!$cur || !pf_owns($cur, $token)) return false;
    $data = array_merge($cur, $patch);
    unset($data['token']);
    return pf_write_atomic(pf_fence_path(), json_encode($data) . "\n");
}
function pf_clear_own(string $token): bool {
    $cur = pf_read();
    if (!$cur || !pf_owns($cur, $token)) return false;
    $ok = @unlink(pf_fence_path());
    if ($ok) pf_fsync_dir(dirname(pf_fence_path()));
    return $ok;
}

// Quiescence himpunan teramati + boundary job bila aktif.
// Boundary job (PAYLIST_JOB_BOUNDARY=1, hanya di job container
// efemeral): SEMUA pid cgroup job selain supervisor sendiri
// adalah survivor — termasuk orphan cepat yang reparent/
// new-session sebelum snapshot pertama. Scan tak lengkap =
// tidak quiet. Return [quiet, survivors[], ?err]
function pf_quiescence(array $observed, array $pgids, array $sids, int $leaderPid = 0): array {
    $err = null;
    if (!pf_evidence_ok($err)) return [false, [], $err];
    [$scan, $incomplete] = pf_scan2();
    if ($incomplete) return [false, [], 'scan /proc tidak lengkap: ' . implode('; ', array_slice($incomplete, 0, 5))];
    if (!$scan) return [false, [], 'pindai /proc kosong — bukti tidak cukup'];
    $myPgid = (int)@posix_getpgid(0);
    $survivors = [];
    foreach ($observed as $pid => $start) {
        $pid = (int)$pid;
        if (isset($scan[$pid]) && $scan[$pid]['state'] !== 'Z'
            && (string)$scan[$pid]['starttime'] === (string)$start) {
            $survivors[] = "pid=$pid comm={$scan[$pid]['comm']} state={$scan[$pid]['state']}";
        }
    }
    $pgidSet = array_fill_keys(array_map('intval', $pgids), true);
    $sidSet = array_fill_keys(array_map('intval', $sids), true);
    unset($pgidSet[$myPgid]);
    foreach ($scan as $pid => $p) {
        if ($p['state'] === 'Z' || $pid === getmypid()) continue;
        if (isset($pgidSet[$p['pgid']])) $survivors[] = "pgid={$p['pgid']} pid=$pid comm={$p['comm']}";
        elseif (isset($sidSet[$p['sid']])) $survivors[] = "sid={$p['sid']} pid=$pid comm={$p['comm']}";
    }
    if ($leaderPid > 0 && isset($scan[$leaderPid])) {
        foreach (pf_descendants($scan, $leaderPid) as $pid) {
            if ($pid !== $leaderPid && isset($scan[$pid]) && $scan[$pid]['state'] !== 'Z') {
                $survivors[] = "descendant leader pid=$pid comm={$scan[$pid]['comm']}";
            }
        }
    }
    $cgPids = pf_cgroup_pids();
    if ($cgPids === null) return [false, $survivors, 'cgroup.procs tak terbaca/ENOENT saat verifikasi'];
    if (getenv('PAYLIST_JOB_BOUNDARY') === '1') {
        // Reap zombie adopsi (orphan yang parent-nya PID 1 job).
        if (function_exists('pcntl_waitpid')) {
            while (@pcntl_waitpid(-1, $st, WNOHANG) > 0) { /* reap */ }
            [$scan] = pf_scan2();
            $cgPids = pf_cgroup_pids() ?? $cgPids;
        }
        foreach ($cgPids as $pid) {
            if ($pid === getmypid()) continue;
            if (isset($scan[$pid]) && $scan[$pid]['state'] === 'Z') continue;
            $survivors[] = "job-boundary pid=$pid comm=" . ($scan[$pid]['comm'] ?? '?')
                . ' state=' . ($scan[$pid]['state'] ?? '?');
        }
    } else {
        $cgSet = array_fill_keys($cgPids, true);
        foreach ($observed as $pid => $start) {
            $pid = (int)$pid;
            if (isset($cgSet[$pid]) && isset($scan[$pid]) && $scan[$pid]['state'] !== 'Z'
                && (string)$scan[$pid]['starttime'] === (string)$start) {
                $survivors[] = "cgroup.procs masih memuat pid=$pid";
            }
        }
    }
    $survivors = array_values(array_unique($survivors));
    return [$survivors === [], $survivors, null];
}

// Writer hidup di container ini (untuk clear-host/clear-verify).
// Return [survivors[], ?err] — scan tak lengkap = err.
function pf_live_writers(): array {
    [$scan, $incomplete] = pf_scan2();
    if ($incomplete) return [[], 'scan /proc tidak lengkap: ' . implode('; ', array_slice($incomplete, 0, 5))];
    $out = [];
    foreach ($scan as $pid => $p) {
        if ($pid === getmypid() || $p['state'] === 'Z') continue;
        $cmd = pf_cmdline($pid);
        if (preg_match('/(effect_worker|mikrotik_watchdog|alert_worker|mikrotik_requeue|run_bounded|worker_supervisor)\.php/', $cmd)) {
            $out[] = "writer hidup pid=$pid cmd=$cmd";
        }
    }
    return [$out, null];
}

// Konteks run dari host (env job). Null bila tidak lengkap.
function pf_run_context(): ?array {
    $token = getenv('PAYLIST_RUN_TOKEN');
    $tokenFile = getenv('PAYLIST_RUN_TOKEN_FILE');
    if ((!is_string($token) || $token === '') && is_string($tokenFile) && $tokenFile !== '') {
        $r = pf_read_file_state($tokenFile);
        if ($r['state'] === 'ok') $token = trim((string)$r['raw']);
    }
    $gen = getenv('PAYLIST_RUN_GENERATION');
    $label = getenv('PAYLIST_RUN_LABEL');
    $startBy = getenv('PAYLIST_RUN_START_BY');
    $ctrId = getenv('PAYLIST_CONTAINER_ID');
    $job = getenv('PAYLIST_JOB_NAME');
    $ack = getenv('PAYLIST_ACK_PATH');
    if (!is_string($token) || !preg_match('/^[a-f0-9]{32,128}$/', $token)) return null;
    if (!is_string($gen) || !ctype_digit($gen) || (int)$gen <= 0) return null;
    if (!is_string($label) || !preg_match('/^[a-z0-9_-]+$/i', $label)) return null;
    if (!is_string($startBy) || !ctype_digit($startBy)) return null;
    if (!is_string($ctrId) || !preg_match('/^[a-f0-9]{64}$/', $ctrId)) return null;
    if (!is_string($job) || !preg_match('/^[a-z0-9][a-z0-9_.-]+$/i', $job)) return null;
    if (!is_string($ack) || $ack === '' || $ack[0] !== '/') return null;
    return [
        'token' => $token, 'generation' => (int)$gen, 'label' => $label,
        'start_by' => (int)$startBy, 'container_id' => $ctrId,
        'job_name' => $job, 'ack_path' => $ack,
    ];
}
// ACK positif atomik: hanya sesudah quiescence terverifikasi +
// exit normal (pemanggil menegakkan keduanya).
function pf_write_ack(array $ctx, int $exit): bool {
    $ack = [
        'v' => 39,
        'token_hash' => pf_token_hash($ctx['token']),
        'generation' => $ctx['generation'],
        'label' => $ctx['label'],
        'exit' => $exit,
        'container_id' => $ctx['container_id'],
        'job_name' => $ctx['job_name'],
        'verified_quiescence' => 1,
        'completed_at' => date('c'),
    ];
    @mkdir(dirname($ctx['ack_path']), 0755, true);
    return pf_write_atomic($ctx['ack_path'], json_encode($ack) . "\n");
}

// Audit44 D21 containment WAJIB: efek kedua (flush WA/email/
// router, worker/watchdog/alert/requeue) HANYA di dalam job
// container efemeral terkelola host (PAYLIST_JOB_BOUNDARY=1)
// dengan token+generasi fence yang cocok persis, dan TIDAK
// pernah dari jalur stub-only (PAYLIST_STUB_ONLY=1 / fence
// stub). Di luar itu fail-closed — polling/snapshot bukan
// invarian, cgroup job adalah boundary-nya.
function pf_effect_allowed(): bool {
    if (getenv('PAYLIST_JOB_BOUNDARY') !== '1') return false;
    if (getenv('PAYLIST_STUB_ONLY') === '1') return false;
    if (getenv('PAYLIST_SUPERVISOR_ALLOW_TEST') === '1') return false;
    $token = getenv('PAYLIST_FENCE_TOKEN');
    $gen = getenv('PAYLIST_RUN_GENERATION');
    $cur = pf_read();
    if (!is_string($token) || $token === '' || !$cur || !pf_owns($cur, $token)) return false;
    if (!empty($cur['stub'])) return false;
    if (!isset($cur['generation']) || !is_string($gen) || !ctype_digit($gen)
        || (int)$gen !== (int)$cur['generation']) return false;
    return true;
}
// Gate flush efek kedua: lempar (fail-closed) di luar boundary
// job / dari jalur stub. Pemanggil web tidak lagi flush inline.
function pf_effect_gate(string $label): void {
    if (!pf_effect_allowed()) {
        throw new RuntimeException('FENCE-REFUSED label=' . $label
            . ': efek kedua ditolak di luar job container terkelola host (boundary cgroup + token/generasi fence wajib; jalur stub-only tidak boleh efek nyata)');
    }
}
// Gate anak worker/watchdog/alert/requeue di bawah supervisor.
function pf_child_gate(string $label): void {
    if (!pf_effect_allowed()) {
        fwrite(STDERR, date('c') . " FENCE-REFUSED label=$label: containment job container terkelola host tidak terbukti (boundary/token/generasi) atau jalur stub-only — jalankan lewat wrapper cron/requeue host, bukan langsung\n");
        exit(126);
    }
}
// Requeue: hanya di bawah supervisor job (gate). Langsung di
// container utama ditolak 126 — termasuk saat fence kotor/aktif,
// dan juga saat bersih (host adalah otoritas run + ack).
function pf_requeue_acquire(string $label): void {
    $token = getenv('PAYLIST_FENCE_TOKEN');
    $cur = pf_read();
    if (is_string($token) && $token !== '' && $cur && pf_owns($cur, $token)
        && getenv('PAYLIST_JOB_BOUNDARY') === '1') {
        pf_child_gate($label);
        return;
    }
    fwrite(STDERR, date('c') . " FENCE-REFUSED label=$label: requeue langsung ditolak — pakai paylist-staging-requeue.sh (job terkelola host + ack); fence=" . json_encode(pf_read_public()) . "\n");
    exit(126);
}

// --- CLI tool -------------------------------------------------------
if (realpath((string)($argv[0] ?? '')) === __FILE__) {
    if (php_sapi_name() !== 'cli') { http_response_code(403); exit(403); }
    $mode = $argv[1] ?? '';
    $opt = [];
    foreach (array_slice($argv, 2) as $a) {
        if (preg_match('/^--([a-z-]+)=(.*)$/s', $a, $m)) $opt[$m[1]] = $m[2];
        elseif (preg_match('/^--([a-z-]+)$/', $a, $m)) $opt[$m[1]] = '1';
        else { fwrite(STDERR, "argumen tidak dikenal: $a\n"); exit(2); }
    }
    $label = $opt['label'] ?? 'cli';
    if (!preg_match('/^[a-z0-9_-]+$/i', $label)) { fwrite(STDERR, "label tidak sah\n"); exit(2); }

    if ($mode === 'status') {
        $s = pf_read_state();
        if ($s['state'] === 'absent') { echo "FENCE-ABSENT\n"; exit(0); }
        if ($s['state'] === 'ok') { echo 'FENCE-ACTIVE ' . json_encode(pf_read_public()) . "\n"; exit(6); }
        echo 'FENCE-' . strtoupper($s['state']) . " fence {$s['state']} (bukan ENOENT) — fail-closed, clear-verify operator + rekonsiliasi diperlukan\n";
        exit(125);
    }
    if ($mode === 'acquire') {
        // Host acquire: hash token + generasi + ID container persis.
        $extra = [];
        $token = null;
        if (isset($opt['token-hash'])) {
            if (!preg_match('/^[a-f0-9]{64}$/', $opt['token-hash'])
                || !isset($opt['generation']) || !ctype_digit($opt['generation'])
                || !isset($opt['container-id']) || !preg_match('/^[a-f0-9]{64}$/', $opt['container-id'])) {
                fwrite(STDERR, "acquire host wajib --token-hash --generation --container-id yang sah\n");
                exit(2);
            }
            $extra = [
                'token_hash' => $opt['token-hash'],
                'generation' => (int)$opt['generation'],
                'container_id' => $opt['container-id'],
                'job_name' => $opt['job-name'] ?? '',
                'start_by' => isset($opt['start-by']) && ctype_digit($opt['start-by']) ? (int)$opt['start-by'] : 0,
                'acquired_by' => 'host',
            ];
            // Token plaintext tidak masuk container utama; fence
            // ditulis langsung dengan hash dari host.
            $path = pf_fence_path();
            @mkdir(dirname($path), 0755, true);
            $h = @fopen($path, 'x');
            if ($h === false) {
                echo 'FENCE-ACTIVE ' . json_encode(pf_read_public()) . "\n";
                exit(6);
            }
            $data = array_merge(['v' => 39, 'label' => $label, 'owner_pid' => 0,
                'started_at' => date('c'), 'state' => 'active',
                'observed' => [], 'pgids' => [], 'sids' => []], $extra);
            fwrite($h, json_encode($data) . "\n");
            fflush($h);
            if (function_exists('fsync')) @fsync($h);
            fclose($h);
            pf_fsync_dir(dirname($path));
            $err = null;
            if (!pf_evidence_ok($err)) {
                echo "FENCING-GAGAL bukti hilang/tidak lengkap: $err — fence ditinggalkan kotor\n";
                exit(125);
            }
            echo "FENCE-ACQUIRED label=$label generation={$extra['generation']} (hash token host)\n";
            exit(0);
        }
        $token = pf_acquire($label);
        if ($token === null) {
            echo 'FENCE-ACTIVE ' . json_encode(pf_read_public()) . "\n";
            exit(6);
        }
        $err = null;
        if (!pf_evidence_ok($err)) {
            pf_update($token, ['state' => 'dirty-no-evidence']);
            echo "FENCING-GAGAL bukti hilang/tidak lengkap: $err — fence ditinggalkan kotor\n";
            exit(125);
        }
        echo "FENCE-ACQUIRED label=$label\n";
        exit(0);
    }
    if ($mode === 'clear-host') {
        // Host clear sesudah ack terverifikasi di host: ikatan
        // generasi+hash+ID container persis + tidak ada writer.
        $cur = pf_read();
        if (!$cur) {
            $s = pf_read_state();
            if ($s['state'] === 'absent') { echo "FENCE-ABSENT (clear-host: sudah absen)\n"; exit(0); }
            echo "FENCING-GAGAL fence {$s['state']} — tidak dibersihkan dari ketiadaan\n";
            exit(125);
        }
        $match = isset($opt['token-hash'], $opt['generation'], $opt['container-id'])
            && hash_equals((string)($cur['token_hash'] ?? ''), $opt['token-hash'])
            && (int)($cur['generation'] ?? -1) === (int)$opt['generation']
            && hash_equals((string)($cur['container_id'] ?? ''), $opt['container-id']);
        if (!$match) {
            echo "FENCING-GAGAL clear-host: generasi/hash/ID container tidak cocok fence — TIDAK dibersihkan\n";
            exit(125);
        }
        [$writers, $werr] = pf_live_writers();
        if ($werr || $writers) {
            echo 'FENCING-GAGAL clear-host: ' . implode('; ', $writers) . ($werr ? " err=$werr" : '') . " — TIDAK dibersihkan\n";
            exit(125);
        }
        if (!@unlink(pf_fence_path())) { echo "FENCING-GAGAL tidak bisa menghapus fence\n"; exit(125); }
        pf_fsync_dir(dirname(pf_fence_path()));
        echo "FENCE-CLEARED clear-host ack terverifikasi generation={$opt['generation']}\n";
        exit(0);
    }
    if ($mode === 'clear-verify') {
        if (!isset($opt['confirm-quiescent'])) { fwrite(STDERR, "clear-verify wajib --confirm-quiescent\n"); exit(2); }
        $err = null;
        if (!pf_evidence_ok($err)) {
            echo "FENCING-GAGAL bukti hilang/tidak lengkap: $err — fence TIDAK dibersihkan\n";
            exit(125);
        }
        [$writers, $werr] = pf_live_writers();
        if ($werr || $writers) {
            echo 'FENCING-GAGAL quiescence tidak terbukti: ' . implode('; ', $writers) . ($werr ? " err=$werr" : '') . " — fence TIDAK dibersihkan\n";
            exit(125);
        }
        $s = pf_read_state();
        if ($s['state'] === 'absent') {
            echo "FENCE-ABSENT scan lengkap, tidak ada writer hidup\n";
            exit(0);
        }
        $reconcile = trim((string)($opt['reconcile-uncertain-effects'] ?? ''));
        $ackVerified = isset($opt['ack-verified']);
        $isolation = isset($opt['isolation-verified']);
        $restart = isset($opt['restart-verified']);
        if ($s['state'] !== 'ok') {
            // Fence rusak/tak terbaca: hanya isolasi + rekonsiliasi.
            if (!$isolation || $reconcile === '') {
                echo "FENCING-GAGAL fence {$s['state']}: wajib --isolation-verified + --reconcile-uncertain-effects=... — TIDAK dibersihkan\n";
                exit(125);
            }
        } else {
            $cur = $s['data'];
            $observed = [];
            foreach (($cur['observed'] ?? []) as $pid => $start) $observed[(int)$pid] = (string)$start;
            [$quiet, $survivors, $qerr] = pf_quiescence($observed,
                array_map('intval', $cur['pgids'] ?? []),
                array_map('intval', $cur['sids'] ?? []));
            if (!$quiet) {
                echo 'FENCING-GAGAL survivor teramati: ' . implode('; ', $survivors) . ($qerr ? " err=$qerr" : '') . " — TIDAK dibersihkan\n";
                exit(125);
            }
            if (isset($cur['generation'])) {
                // Ikatan persis: generasi + ID container fence.
                if (!isset($opt['expect-generation']) || (int)$opt['expect-generation'] !== (int)$cur['generation']) {
                    echo "FENCING-GAGAL clear-verify: --expect-generation tidak cocok fence (target salah?) — TIDAK dibersihkan\n";
                    exit(125);
                }
                if ($restart) {
                    $old = (string)($opt['expect-old-container-id'] ?? '');
                    $new = (string)($opt['expect-new-container-id'] ?? '');
                    if (!hash_equals((string)($cur['container_id'] ?? ''), $old)
                        || !preg_match('/^[a-f0-9]{64}$/', $new) || $new === $old) {
                        echo "FENCING-GAGAL restart: ID lama/baru tidak terikat persis fence — TIDAK dibersihkan\n";
                        exit(125);
                    }
                    if ($reconcile === '') {
                        echo "FENCING-GAGAL restart terkendali wajib --reconcile-uncertain-effects=... — TIDAK dibersihkan\n";
                        exit(125);
                    }
                } elseif (!isset($opt['expect-container-id'])
                    || !hash_equals((string)($cur['container_id'] ?? ''), (string)$opt['expect-container-id'])) {
                    echo "FENCING-GAGAL clear-verify: --expect-container-id tidak cocok fence (target salah?) — TIDAK dibersihkan\n";
                    exit(125);
                }
                if (!$ackVerified && !($isolation && $reconcile !== '')) {
                    echo "FENCING-GAGAL clear-verify: wajib ack terverifikasi host, atau isolasi terverifikasi + rekonsiliasi efek tak pasti — ketiadaan proses saja tidak cukup, TIDAK dibersihkan\n";
                    exit(125);
                }
            } else {
                // Fence legacy a38: isolasi + rekonsiliasi wajib.
                if (!$isolation || $reconcile === '') {
                    echo "FENCING-GAGAL fence legacy: wajib --isolation-verified + --reconcile-uncertain-effects=... — TIDAK dibersihkan\n";
                    exit(125);
                }
            }
        }
        if (!@unlink(pf_fence_path())) { echo "FENCING-GAGAL tidak bisa menghapus fence\n"; exit(125); }
        pf_fsync_dir(dirname(pf_fence_path()));
        $how = $ackVerified ? 'ack-recovery' : ($restart ? 'restart+rekonsiliasi' : 'isolasi+rekonsiliasi');
        echo "FENCE-CLEARED clear-verify mode=$how scan lengkap, tidak ada writer/survivor"
            . ($reconcile !== '' ? ' reconcile_sha=' . substr(hash('sha256', $reconcile), 0, 12) : '') . "\n";
        exit(0);
    }
    fwrite(STDERR, "pakai: paylist_fence.php status|acquire|clear-host|clear-verify ...\n");
    exit(2);
}
