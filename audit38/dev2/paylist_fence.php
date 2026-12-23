<?php
// Fence persisten bersama Audit38-D21 (staging kedua billing).
//
// Masalah (audit ChatGPT PR #8 7646865593, P1 D21): flock host lepas
// saat client docker exec mati, supervisor yang exit 125 tidak
// menegakkan fencing, dan leader yang exit normal tidak memeriksa
// descendant. Logging exit125 bukan fail-closed.
//
// Fence ini berkas JSON persisten di container
// (/run/lock/paylist-staging-fence.json, hidup selama container
// hidup; restart container membunuh semua prosesnya sehingga tidak
// ada writer yang bisa selamat dari hilangnya fence). Aturan:
//   - Diambil (O_EXCL, atomik) SEBELUM writer/deploy/requeue mulai.
//   - Dicek SETIAP writer (effect/watchdog/alert lewat token env
//     supervisor; requeue mengambil fence sendiri; deploy host
//     mengambil fence host + container).
//   - Dibersihkan HANYA sesudah quiescence terverifikasi: tidak ada
//     descendant/PGID/SID teramati yang hidup di /proc dan tidak ada
//     PID teramati di cgroup.procs container.
//   - Bukti POSIX/proc/cgroup hilang = fail-closed (exit 125, fence
//     ditinggalkan kotor, writer berikutnya ditolak 126).
// Cgroup per-worker tidak bisa dibuat dari dalam container (sysfs
// cgroup read-only, terbukti mkdir rc=1 kedua staging 12 Des 2026);
// supervisi setara = snapshot /proc descendant+pgid+sid berkala +
// keanggotaan cgroup.procs container + fence persisten ini.
//
// CLI: php paylist_fence.php status|acquire --label=X|
//      clear-verify --confirm-quiescent
// Exit: 0 bersih/berhasil, 6 fence aktif (ditolak), 125 bukti
// quiescence tidak cukup / survivor hidup, 2 pemakaian salah.
// Hanya CLI; include dari berkas CLI lain hanya memuat fungsi.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit(403); }

function pf_test_mode(): bool {
    return getenv('PAYLIST_SUPERVISOR_ALLOW_TEST') === '1';
}
function pf_fence_path(): string {
    $p = getenv('PAYLIST_FENCE_PATH');
    if (pf_test_mode() && is_string($p) && preg_match('#^/tmp/a38-[a-z0-9_-]+\.json$#', $p)) return $p;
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

// Bukti minimum untuk berani memulai/membersihkan: POSIX kill/pgid,
// /proc terbaca, cgroup.procs terbaca. Hilang satu = fail-closed.
function pf_evidence_ok(?string &$err = null): bool {
    if (!function_exists('posix_kill') || !function_exists('posix_getpgid')) {
        $err = 'ekstensi POSIX (posix_kill/posix_getpgid) tidak tersedia';
        return false;
    }
    $proc = pf_proc_root();
    if (!is_dir($proc) || @file_get_contents($proc . '/self/stat') === false) {
        $err = "/proc tidak terbaca ($proc)";
        return false;
    }
    if (@file_get_contents(pf_cgroup_procs()) === false) {
        $err = 'cgroup.procs tidak terbaca (' . pf_cgroup_procs() . ')';
        return false;
    }
    return true;
}

// Pindai /proc: pid => [ppid,pgid,sid,state,starttime,comm]
function pf_scan(): array {
    $out = [];
    foreach (glob(pf_proc_root() . '/[0-9]*/stat') ?: [] as $f) {
        $raw = @file_get_contents($f);
        if ($raw === false) continue;
        $lp = strpos($raw, '(');
        $rp = strrpos($raw, ')');
        if ($lp === false || $rp === false || $rp <= $lp) continue;
        $pid = (int)trim(substr($raw, 0, $lp));
        if ($pid <= 0) continue;
        $fields = preg_split('/\s+/', trim(substr($raw, $rp + 1)));
        // sesudah comm: state ppid pgrp session ... starttime(idx 19)
        if (!isset($fields[19])) continue;
        $out[$pid] = [
            'ppid' => (int)$fields[1],
            'pgid' => (int)$fields[2],
            'sid' => (int)$fields[3],
            'state' => (string)$fields[0],
            'starttime' => (string)$fields[19],
            'comm' => substr($raw, $lp + 1, $rp - $lp - 1),
        ];
    }
    return $out;
}
function pf_cmdline(int $pid): string {
    $raw = @file_get_contents(pf_proc_root() . '/' . $pid . '/cmdline');
    if ($raw === false) return '';
    return trim(str_replace("\0", ' ', $raw));
}
// Semua descendant (termasuk root) dari peta scan.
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
function pf_read_public(): ?array {
    $cur = pf_read();
    if ($cur && isset($cur['token'])) $cur['token'] = '<redacted>';
    return $cur;
}
function pf_read(): ?array {
    $raw = @file_get_contents(pf_fence_path());
    if ($raw === false) return null;
    $j = json_decode($raw, true);
    return is_array($j) ? $j : ['corrupt' => true, 'raw' => substr($raw, 0, 200)];
}
function pf_fsync_dir(string $dir): void {
    $h = @fopen($dir, 'r');
    if ($h) { if (function_exists('fsync')) @fsync($h); fclose($h); }
}
// Ambil fence atomik O_EXCL. Return token, atau null bila sudah ada.
function pf_acquire(string $label, array $extra = []): ?string {
    $path = pf_fence_path();
    @mkdir(dirname($path), 0755, true);
    $h = @fopen($path, 'x');
    if ($h === false) return null;
    $token = bin2hex(random_bytes(16));
    $data = array_merge([
        'token' => $token,
        'label' => $label,
        'owner_pid' => getmypid(),
        'started_at' => date('c'),
        'state' => 'active',
        'observed' => [],
        'pgids' => [],
        'sids' => [],
    ], $extra);
    fwrite($h, json_encode($data) . "\n");
    fflush($h);
    if (function_exists('fsync')) @fsync($h);
    fclose($h);
    pf_fsync_dir(dirname($path));
    return $token;
}
// Perbarui isi fence milik sendiri (snapshot teramati / state kotor).
function pf_update(string $token, array $patch): bool {
    $cur = pf_read();
    if (!$cur || !hash_equals((string)($cur['token'] ?? ''), $token)) return false;
    $data = array_merge($cur, $patch);
    $path = pf_fence_path();
    $tmp = $path . '.tmp' . getmypid();
    if (@file_put_contents($tmp, json_encode($data) . "\n") === false) return false;
    $ok = @rename($tmp, $path);
    if ($ok) pf_fsync_dir(dirname($path));
    return $ok;
}
function pf_clear_own(string $token): bool {
    $cur = pf_read();
    if (!$cur || !hash_equals((string)($cur['token'] ?? ''), $token)) return false;
    $ok = @unlink(pf_fence_path());
    if ($ok) pf_fsync_dir(dirname(pf_fence_path()));
    return $ok;
}

// Verifikasi quiescence terhadap himpunan teramati.
// $observed: pid => starttime; $pgids/$sids: daftar int.
// Return [bool $quiet, string[] $survivors, ?string $err]
function pf_quiescence(array $observed, array $pgids, array $sids, int $leaderPid = 0): array {
    $err = null;
    if (!pf_evidence_ok($err)) return [false, [], $err];
    $scan = pf_scan();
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
    // Keanggotaan cgroup container: PID teramati tidak boleh ada di sana.
    $cg = @file_get_contents(pf_cgroup_procs());
    if ($cg === false) return [false, $survivors, 'cgroup.procs tidak terbaca saat verifikasi'];
    $cgSet = array_fill_keys(array_map('intval', preg_split('/\s+/', trim($cg)) ?: []), true);
    foreach ($observed as $pid => $start) {
        $pid = (int)$pid;
        if (isset($cgSet[$pid]) && isset($scan[$pid]) && $scan[$pid]['state'] !== 'Z'
            && (string)$scan[$pid]['starttime'] === (string)$start) {
            $survivors[] = "cgroup.procs masih memuat pid=$pid";
        }
    }
    $survivors = array_values(array_unique($survivors));
    return [$survivors === [], $survivors, null];
}

// Gate anak worker/watchdog/alert: hanya boleh jalan di bawah fence
// supervisor dengan token yang cocok. Langsung tanpa supervisor =
// ditolak 126 (jalur lama tidak bisa bypass fence).
function pf_child_gate(string $label): void {
    $token = getenv('PAYLIST_FENCE_TOKEN');
    $cur = pf_read();
    if (!is_string($token) || $token === '' || !$cur
        || !hash_equals((string)($cur['token'] ?? ''), $token)) {
        fwrite(STDERR, date('c') . " FENCE-REFUSED label=$label: tidak ada token fence supervisor yang cocok — jalankan lewat supervisor/cron wrapper, bukan langsung\n");
        exit(126);
    }
}
// Requeue mengambil fence sendiri; dibersihkan saat shutdown hanya
// sesudah tidak ada descendant hidup. Fence aktif = ditolak 126.
function pf_requeue_acquire(string $label): void {
    $token = pf_acquire($label);
    if ($token === null) {
        $cur = pf_read();
        fwrite(STDERR, date('c') . " FENCE-REFUSED label=$label: fence aktif milik " . json_encode(pf_read_public()) . " — writer lain berjalan atau fence kotor; selidiki/clear-verify dulu\n");
        exit(126);
    }
    $err = null;
    if (!pf_evidence_ok($err)) {
        pf_update($token, ['state' => 'dirty-no-evidence']);
        fwrite(STDERR, date('c') . " FENCING-GAGAL label=$label: bukti POSIX/proc/cgroup hilang ($err) — fence ditinggalkan kotor\n");
        exit(125);
    }
    register_shutdown_function(function () use ($token, $label) {
        $scan = pf_scan();
        $desc = pf_descendants($scan, (int)getmypid());
        $observed = [];
        foreach ($desc as $pid) {
            if ($pid !== getmypid() && isset($scan[$pid])) $observed[$pid] = $scan[$pid]['starttime'];
        }
        [$quiet, $survivors, $err] = pf_quiescence($observed, [], []);
        if ($quiet) {
            pf_clear_own($token);
        } else {
            pf_update($token, ['state' => 'dirty-survivor', 'observed' => $observed]);
            fwrite(STDERR, date('c') . " FENCING-GAGAL label=$label: descendant masih hidup sesudah requeue (" . implode('; ', $survivors) . ($err ? " err=$err" : '') . ") — fence ditinggalkan kotor\n");
        }
    });
}

// --- CLI tool -------------------------------------------------------
if (realpath((string)($argv[0] ?? '')) === __FILE__) {
    $mode = $argv[1] ?? '';
    $label = 'cli';
    $confirm = false;
    foreach (array_slice($argv, 2) as $a) {
        if (preg_match('/^--label=([a-z0-9_-]+)$/i', $a, $m)) $label = $m[1];
        elseif ($a === '--confirm-quiescent') $confirm = true;
        else { fwrite(STDERR, "argumen tidak dikenal: $a\n"); exit(2); }
    }
    if ($mode === 'status') {
        $cur = pf_read();
        if ($cur === null) { echo "FENCE-ABSENT\n"; exit(0); }
        echo 'FENCE-ACTIVE ' . json_encode(pf_read_public()) . "\n";
        exit(6);
    }
    if ($mode === 'acquire') {
        $token = pf_acquire($label);
        if ($token === null) {
            echo 'FENCE-ACTIVE ' . json_encode(pf_read_public()) . "\n";
            exit(6);
        }
        $err = null;
        if (!pf_evidence_ok($err)) {
            pf_update($token, ['state' => 'dirty-no-evidence']);
            echo "FENCING-GAGAL bukti hilang: $err — fence ditinggalkan kotor token=$token\n";
            exit(125);
        }
        echo "FENCE-ACQUIRED token=$token label=$label\n";
        exit(0);
    }
    if ($mode === 'clear-verify') {
        if (!$confirm) { fwrite(STDERR, "clear-verify wajib --confirm-quiescent\n"); exit(2); }
        $err = null;
        if (!pf_evidence_ok($err)) {
            echo "FENCING-GAGAL bukti hilang: $err — fence TIDAK dibersihkan\n";
            exit(125);
        }
        $cur = pf_read();
        $observed = [];
        $pgids = [];
        $sids = [];
        if ($cur) {
            foreach (($cur['observed'] ?? []) as $pid => $start) $observed[(int)$pid] = (string)$start;
            $pgids = array_map('intval', $cur['pgids'] ?? []);
            $sids = array_map('intval', $cur['sids'] ?? []);
        }
        [$quiet, $survivors, $qerr] = pf_quiescence($observed, $pgids, $sids);
        // Selain himpunan teramati: tidak boleh ada writer/supervisor
        // mana pun yang hidup di container saat fence dibersihkan.
        $scan = pf_scan();
        foreach ($scan as $pid => $p) {
            if ($pid === getmypid() || $p['state'] === 'Z') continue;
            $cmd = pf_cmdline($pid);
            if (preg_match('/(effect_worker|mikrotik_watchdog|alert_worker|mikrotik_requeue|run_bounded|worker_supervisor)\.php/', $cmd)) {
                $survivors[] = "writer hidup pid=$pid cmd=$cmd";
            }
        }
        $survivors = array_values(array_unique($survivors));
        if (!$quiet || $survivors !== []) {
            echo 'FENCING-GAGAL quiescence tidak terbukti: ' . implode('; ', $survivors) . ($qerr ? " err=$qerr" : '') . " — fence TIDAK dibersihkan\n";
            exit(125);
        }
        if ($cur === null) { echo "FENCE-ABSENT quiescence terverifikasi (tidak ada writer hidup)\n"; exit(0); }
        if (!@unlink(pf_fence_path())) { echo "FENCING-GAGAL tidak bisa menghapus fence\n"; exit(125); }
        pf_fsync_dir(dirname(pf_fence_path()));
        echo 'FENCE-CLEARED quiescence terverifikasi label=' . ($cur['label'] ?? '?') . "\n";
        exit(0);
    }
    fwrite(STDERR, "pakai: paylist_fence.php status|acquire --label=X|clear-verify --confirm-quiescent\n");
    exit(2);
}
