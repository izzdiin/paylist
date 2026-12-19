<?php
// Supervisor worker A37 P1 (audit PR #8 7641861227) — eksekusi
// terbatas TERawasi DI DALAM container. Masalah D21: cron host memakai
// `timeout 55 docker exec ...` — timeout host membunuh klien docker
// exec, TIDAK membuktikan PHP di container berhenti; PHP yatim bisa
// menulis router/DB sesudah flock host lepas dan deploy/watchdog/
// requeue berikutnya jalan bersamaan dengannya.
// Supervisor ini jalan di container, di bawah flock host yang sama:
//   flock -n /var/lock/paylist-staging-singlewriter.lock \
//     timeout 55 docker exec warganet-staging php \
//     /var/www/html/paylist/worker_supervisor.php \
//     --timeout=50 --label=effect -- effect_worker.php [--mt=2 ...]
// Anak dijalankan sebagai process-group sendiri (setsid). Bila anak
// melewati --timeout: SIGTERM ke SELURUH grup, tenggang 5 dtk, lalu
// SIGKILL ke grup, reap, dan VERIFIKASI tidak ada anggota grup yang
// tersisa (kill(-pgid,0) ESRCH + pindai /proc) SEBELUM supervisor
// keluar — jadi docker exec kembali dan flock host lepas hanya
// sesudah PHP/child benar-benar mati. Sisa yang tidak bisa dibunuh
// (mis. D-state) = exit 125 + baris FENCING-GAGAL (jujur, bukan klaim
// bersih). Timeout = exit 124. Hanya CLI. Skrip anak allowlist:
// effect_worker.php / mikrotik_watchdog.php / alert_worker.php di
// direktori ini; berkas uji /tmp/a37-*.php hanya bila env operator
// PAYLIST_SUPERVISOR_ALLOW_TEST=1 (cron tidak pernah menyetelnya).
if (php_sapi_name() !== 'cli') { http_response_code(403); exit(403); }
error_reporting(E_ALL & ~E_DEPRECATED);

$timeoutSec = 50; $label = 'worker'; $childArgs = []; $seenDash = false;
foreach (array_slice($argv ?? [], 1) as $a) {
    if (!$seenDash && $a === '--') { $seenDash = true; continue; }
    if (!$seenDash && preg_match('/^--timeout=(\d+)$/', $a, $m)) { $timeoutSec = max(1, min(300, (int)$m[1])); continue; }
    if (!$seenDash && preg_match('/^--label=([a-z0-9_-]+)$/i', $a, $m)) { $label = $m[1]; continue; }
    $childArgs[] = $a;
}
if (!$childArgs) { fwrite(STDERR, "supervisor: skrip anak wajib\n"); exit(2); }
$script = array_shift($childArgs);
$allow = ['effect_worker.php', 'mikrotik_watchdog.php', 'alert_worker.php'];
if (in_array($script, $allow, true)) {
    $scriptPath = __DIR__ . '/' . $script;
} elseif (getenv('PAYLIST_SUPERVISOR_ALLOW_TEST') === '1'
    && preg_match('#^/tmp/a37-[a-z0-9_-]+\.php$#', $script)) {
    $scriptPath = $script;
} else {
    fwrite(STDERR, "supervisor: skrip tidak diizinkan: $script\n");
    exit(2);
}
if (!is_file($scriptPath)) { fwrite(STDERR, "supervisor: skrip tidak ada: $scriptPath\n"); exit(2); }

$cmd = array_merge(['/usr/bin/setsid', PHP_BINARY, $scriptPath], $childArgs);
$desc = [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR];
$proc = proc_open($cmd, $desc, $pipes);
if (!is_resource($proc)) { fwrite(STDERR, "supervisor: proc_open gagal\n"); exit(125); }
$status = proc_get_status($proc);
$pid = (int)$status['pid'];
// setsid: anak adalah pemimpin sesi/grup baru, pgid == pid anak.
$pgid = $pid;
$start = microtime(true);
$timedOut = false; $exitCode = null;
while (true) {
    $status = proc_get_status($proc);
    if (!$status['running']) { $exitCode = (int)$status['exitcode']; break; }
    if ((microtime(true) - $start) >= $timeoutSec) { $timedOut = true; break; }
    usleep(50000);
}
$killGroup = function ($sig) use ($pgid) {
    if (function_exists('posix_kill')) { @posix_kill(-$pgid, $sig); }
};
$groupAlive = function () use ($pgid) {
    if (function_exists('posix_kill') && @posix_kill(-$pgid, 0)) return true;
    // Pindai /proc: anggota grup mana pun (termasuk child yang
    // di-spawn anak) yang masih ada = grup belum bersih.
    foreach (glob('/proc/[0-9]*/stat') ?: [] as $f) {
        $raw = @file_get_contents($f);
        if ($raw === false) continue;
        $rp = strrpos($raw, ')');
        if ($rp === false) continue;
        $fields = preg_split('/\s+/', trim(substr($raw, $rp + 1)));
        // sesudah comm: state ppid pgrp ...
        if (isset($fields[2]) && (int)$fields[2] === $pgid && ($fields[0] ?? '') !== 'Z') return true;
    }
    return false;
};
$termSent = false; $killSent = false;
if ($timedOut) {
    $killGroup(15); $termSent = true; // SIGTERM grup
    $graceEnd = microtime(true) + 5;
    while (microtime(true) < $graceEnd) {
        $status = proc_get_status($proc);
        if (!$status['running'] && !$groupAlive()) break;
        usleep(50000);
    }
    if ($groupAlive()) {
        $killGroup(9); $killSent = true; // SIGKILL grup
        $killEnd = microtime(true) + 5;
        while (microtime(true) < $killEnd && $groupAlive()) usleep(50000);
    }
}
$status = proc_get_status($proc);
if ($status['running']) {
    // Anak utama masih jalan sesudah SIGKILL grup = fencing gagal.
    $survivors = true;
} else {
    if ($exitCode === null) $exitCode = (int)$status['exitcode'];
    $survivors = $groupAlive();
}
proc_close($proc);
$dur = round(microtime(true) - $start, 3);
$verified = !$survivors;
echo date('c') . ' supervisor label=' . $label . ' script=' . basename($scriptPath)
    . ' pid=' . $pid . ' pgid=' . $pgid . ' timeout_s=' . $timeoutSec
    . ' dur_s=' . $dur . ' timed_out=' . ($timedOut ? 1 : 0)
    . ' term=' . ($termSent ? 1 : 0) . ' kill=' . ($killSent ? 1 : 0)
    . ' child_exit=' . ($exitCode === null ? '?' : $exitCode)
    . ' verified_no_survivors=' . ($verified ? 1 : 0) . "\n";
if (!$verified) {
    echo date('c') . ' FENCING-GAGAL label=' . $label . ' pgid=' . $pgid
        . " anggota grup masih hidup sesudah SIGKILL — selidiki sebelum deploy/requeue\n";
    exit(125);
}
exit($timedOut ? 124 : max(0, (int)$exitCode));
