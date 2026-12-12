<?php
// Supervisor eksekusi terbatas Audit37 (deV2 staging): menjalankan SATU
// worker CLI allowlist di grup prosesnya sendiri (setsid), menegakkan
// deadline dengan TERM ke seluruh grup, grace, lalu KILL ke grup, dan
// MEMVERIFIKASI grup kosong sebelum keluar. Ini pagar di dalam
// container: `timeout` host atas `docker exec` hanya membunuh client
// docker di host dan tidak membuktikan PHP container berhenti —
// supervisor ini tetap hidup di container walau client docker mati,
// dan tetap menegakkan deadline-nya.
//   php run_bounded.php --deadline=45 --grace=5 -- php effect_worker.php [--mt=2 ...]
// Keluar: kode worker bila selesai sebelum deadline; 124 bila deadline
// tercapai dan grup terverifikasi kosong; 125 bila grup masih hidup
// sesudah KILL (fencing gagal — operator wajib memeriksa).
// Hanya CLI; target dibatasi allowlist basename di direktori ini.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);

$deadline = 45; $grace = 5; $cmd = [];
$args = array_slice($argv ?? [], 1);
for ($i = 0; $i < count($args); $i++) {
    if (preg_match('/^--deadline=(\d+)$/', $args[$i], $m)) $deadline = max(1, min(120, (int)$m[1]));
    elseif (preg_match('/^--grace=(\d+)$/', $args[$i], $m)) $grace = max(0, min(30, (int)$m[1]));
    elseif ($args[$i] === '--') { $cmd = array_slice($args, $i + 1); break; }
    else { fwrite(STDERR, "argumen tidak dikenal: {$args[$i]}\n"); exit(2); }
}
if (!$cmd) { fwrite(STDERR, "pakai: run_bounded.php --deadline=N --grace=N -- php <worker> [args]\n"); exit(2); }
// Allowlist: [timeout -k N N] php <worker-allowlist> [args aman]
$allow = ['effect_worker.php', 'mikrotik_watchdog.php', 'alert_worker.php'];
$rest = $cmd;
if (($rest[0] ?? '') === 'timeout') {
    // Lapisan GNU timeout di dalam grup: bila supervisor sendiri
    // dibunuh paksa, timeout ini tetap membatasi worker.
    if (!preg_match('/^-k$/', $rest[1] ?? '') || !ctype_digit((string)($rest[2] ?? '')) || !ctype_digit((string)($rest[3] ?? ''))) {
        fwrite(STDERR, "bentuk timeout tidak diizinkan\n"); exit(2);
    }
    $rest = array_slice($rest, 4);
}
if (($rest[0] ?? '') !== 'php' || !in_array(basename((string)($rest[1] ?? '')), $allow, true)) {
    fwrite(STDERR, "target tidak ada di allowlist run_bounded\n"); exit(2);
}
foreach (array_slice($rest, 2) as $a) {
    if (!preg_match('/^--[a-z-]+(=\d+)?$/', (string)$a)) { fwrite(STDERR, "argumen worker tidak diizinkan: $a\n"); exit(2); }
}
// Normalisasi path worker ke direktori ini.
$rest[1] = __DIR__ . '/' . basename((string)$rest[1]);
if (($cmd[0] ?? '') === 'timeout') $cmd = array_merge(array_slice($cmd, 0, 4), $rest);
else $cmd = $rest;

$full = array_merge(['setsid', '-w'], $cmd);
$proc = proc_open($full, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
if (!is_resource($proc)) { fwrite(STDERR, "run_bounded: proc_open gagal\n"); exit(1); }
$st = proc_get_status($proc);
$pid = (int)$st['pid'];
$myPgid = function_exists('posix_getpgid') ? @posix_getpgid(0) : null;
$t0 = microtime(true);
$timedOut = false; $exit = null;
while (true) {
    $st = proc_get_status($proc);
    if (!$st['running']) { $exit = (int)$st['exitcode']; break; }
    if (microtime(true) - $t0 >= $deadline) { $timedOut = true; break; }
    usleep(50000);
}
if (!$timedOut) {
    proc_close($proc);
    exit($exit ?? 1);
}
$pgid = function_exists('posix_getpgid') ? @posix_getpgid($pid) : null;
echo date('c') . " run_bounded: deadline {$deadline}dtk tercapai pid=$pid pgid=" . var_export($pgid, true) . " — TERM grup\n";
$groupAlive = function () use ($pgid, $myPgid) {
    return $pgid && $pgid !== $myPgid && @posix_kill(-$pgid, 0);
};
if ($groupAlive()) @posix_kill(-$pgid, 15); // SIGTERM (konstanta pcntl tidak tersedia)
@posix_kill($pid, 15);
$t1 = microtime(true);
while (microtime(true) - $t1 < $grace && $groupAlive()) usleep(50000);
if ($groupAlive()) {
    echo date('c') . " run_bounded: grup masih hidup sesudah grace {$grace}dtk — KILL grup\n";
    @posix_kill(-$pgid, 9); // SIGKILL
    @posix_kill($pid, 9);
}
$t2 = microtime(true);
while (microtime(true) - $t2 < 5) {
    $st = proc_get_status($proc);
    if (!$st['running'] && !$groupAlive()) break;
    usleep(50000);
}
$alive = $groupAlive();
echo date('c') . ' run_bounded: verifikasi grup ' . ($alive ? 'MASIH HIDUP (fencing gagal)' : 'kosong') . "\n";
proc_close($proc);
exit($alive ? 125 : 124);
