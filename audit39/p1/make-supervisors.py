#!/usr/bin/env python3
"""Patch supervisor a38 -> a39-p1 (kedua billing, inti sama)."""
import pathlib, sys
base = pathlib.Path(__file__).parent
files = [base/"patched-dev2/run_bounded.php", base/"patched-wg/worker_supervisor.php"]

def rep(s, old, new, name):
    if old not in s:
        sys.exit(f"POLA TIDAK DITEMUKAN: {name}")
    return s.replace(old, new, 1)

for f in files:
    s = f.read_text()
    # Header audit39
    s = rep(s, "Audit38-D21", "Audit39-P1 D21 (basis Audit38-D21)", "header")
    # Allowlist + requeue; pola stub a39
    s = rep(s, "$allow = ['effect_worker.php', 'mikrotik_watchdog.php', 'alert_worker.php'];",
            "$allow = ['effect_worker.php', 'mikrotik_watchdog.php', 'alert_worker.php', 'mikrotik_requeue.php'];", "allow")
    s = s.replace(r"#^/tmp/a3[78]-[a-z0-9_-]+\.php$#", r"#^/tmp/a3[789]-[a-z0-9_-]+\.php$#")
    # Validasi argumen anak deV2: izinkan argumen requeue terbatas
    if "run_bounded" in f.name:
        s = rep(s, """foreach ($childArgs as $a) {
    if (!preg_match('/^--[a-z-]+(=\\d+)?$/', (string)$a)) { fwrite(STDERR, "argumen worker tidak diizinkan: $a\\n"); exit(2); }
}""",
"""foreach ($childArgs as $a) {
    if (!preg_match('/^--[a-z-]+(=\\d+)?$/', (string)$a)
        && !preg_match('/^--(actor|reason)=[A-Za-z0-9_.,: -]{1,120}$/', (string)$a)) {
        fwrite(STDERR, "argumen worker tidak diizinkan: $a\\n"); exit(2);
    }
}""", "childargs-dev2")
    else:
        s = rep(s, "if (!is_file($scriptPath)) { fwrite(STDERR, \"supervisor: skrip tidak ada: $scriptPath\\n\"); exit(2); }",
"""foreach ($childArgs as $a) {
    if (!preg_match('/^--[a-z-]+(=\\d+)?$/', (string)$a)
        && !preg_match('/^--(actor|reason)=[A-Za-z0-9_.,: -]{1,120}$/', (string)$a)) {
        fwrite(STDERR, "supervisor: argumen worker tidak diizinkan: $a\\n"); exit(2);
    }
}
if (!is_file($scriptPath)) { fwrite(STDERR, "supervisor: skrip tidak ada: $scriptPath\\n"); exit(2); }""", "childargs-wg")

    # Konteks run host + start terlambat + fence bertoken/generasi
    s = rep(s, """require_once __DIR__ . '/paylist_fence.php';

// --- Fence persisten: diambil SEBELUM anak mulai ---------------------
$err = null;
$evidenceOk = pf_evidence_ok($err);
$fenceToken = pf_acquire($label, ['script' => basename($scriptPath)]);""",
"""require_once __DIR__ . '/paylist_fence.php';

// --- Konteks run host Audit39-P1 ------------------------------------
// Target nyata WAJIB konteks host lengkap (token+generasi+label+
// start_by+ID container persis+job+ack) dan berjalan di job
// container efemeral (PAYLIST_JOB_BOUNDARY=1). Supervisor langsung
// tanpa konteks host ditolak 126 — host otoritas run dan ack.
// Stub uji (PAYLIST_SUPERVISOR_ALLOW_TEST=1) boleh tanpa konteks
// untuk uji unit; ack hanya ditulis bila konteks lengkap.
$runCtx = pf_run_context();
$isTestStub = getenv('PAYLIST_SUPERVISOR_ALLOW_TEST') === '1'
    && preg_match('#^/tmp/a3[789]-#', $scriptPath);
if ($runCtx !== null) {
    $label = $runCtx['label'];
    if (time() > $runCtx['start_by']) {
        // Start terlambat melewati batas host: tolak SEBELUM
        // acquire/spawn, tanpa ack (exit abnormal, fence host
        // tetap kotor untuk clear-verify operator).
        fwrite(STDERR, date('c') . " LATE-START-REFUSED label=$label generation={$runCtx['generation']} start_by={$runCtx['start_by']} now=" . time() . " — anak tidak dimulai, tanpa ack\\n");
        exit(125);
    }
    if (getenv('PAYLIST_JOB_BOUNDARY') !== '1') {
        fwrite(STDERR, date('c') . " FENCE-REFUSED label=$label: konteks host tanpa boundary job container — ditolak\\n");
        exit(126);
    }
} elseif (!$isTestStub) {
    fwrite(STDERR, date('c') . " FENCE-REFUSED label=$label: supervisor langsung tanpa konteks run host (token/generasi/start_by/ID container/job/ack) ditolak — pakai wrapper cron/requeue host\\n");
    exit(126);
}

// --- Fence persisten: diambil SEBELUM anak mulai ---------------------
$err = null;
$evidenceOk = pf_evidence_ok($err);
$fenceExtra = ['script' => basename($scriptPath)];
if ($runCtx !== null) {
    $fenceExtra += [
        'generation' => $runCtx['generation'],
        'container_id' => $runCtx['container_id'],
        'job_name' => $runCtx['job_name'],
        'start_by' => $runCtx['start_by'],
    ];
}
$fenceToken = pf_acquire($label, $fenceExtra, $runCtx['token'] ?? null);""", "runctx")

    # Recheck start_by sebelum spawn + env anak tanpa ack/token-file
    s = rep(s, """$env = getenv();
if (!is_array($env)) $env = [];
$env['PAYLIST_FENCE_TOKEN'] = $fenceToken;""",
"""if ($runCtx !== null && time() > $runCtx['start_by']) {
    pf_update($fenceToken, ['state' => 'dirty-late-start']);
    fwrite(STDERR, date('c') . " LATE-START-REFUSED label=$label generation={$runCtx['generation']} sesudah acquire, sebelum spawn — anak tidak dimulai, tanpa ack, fence kotor\\n");
    exit(125);
}
$env = getenv();
if (!is_array($env)) $env = [];
$env['PAYLIST_FENCE_TOKEN'] = $fenceToken;
if ($runCtx !== null) $env['PAYLIST_RUN_GENERATION'] = (string)$runCtx['generation'];
// Anak tidak boleh menulis ack / membaca token file host.
unset($env['PAYLIST_ACK_PATH'], $env['PAYLIST_RUN_TOKEN'], $env['PAYLIST_RUN_TOKEN_FILE']);""", "spawn-env")

    # Snapshot: scan tak lengkap = bukti tidak cukup
    s = rep(s, """$snapshot = function () use (&$observed, &$pgids, &$sids, &$leaderPgid, &$leaderSid, $leaderPid, $myPgid) {
    $scan = pf_scan();
    if (!$scan) return false;""",
"""$scanIncomplete = [];
$snapshot = function () use (&$observed, &$pgids, &$sids, &$leaderPgid, &$leaderSid, $leaderPid, $myPgid, &$scanIncomplete) {
    [$scan, $scanIncomplete] = pf_scan2();
    if (!$scan) return false;""", "snapshot")

    # killObserved: boundary job = semua pid cgroup selain diri
    s = rep(s, """$killObserved = function (int $sig) use (&$observed, &$pgids, $myPgid) {
    foreach (array_keys($pgids) as $pgid) {
        if ((int)$pgid !== $myPgid && (int)$pgid > 1) @posix_kill(-(int)$pgid, $sig);
    }
    foreach (array_keys($observed) as $pid) {
        if ((int)$pid !== getmypid()) @posix_kill((int)$pid, $sig);
    }
};""",
"""$killObserved = function (int $sig) use (&$observed, &$pgids, $myPgid) {
    foreach (array_keys($pgids) as $pgid) {
        if ((int)$pgid !== $myPgid && (int)$pgid > 1) @posix_kill(-(int)$pgid, $sig);
    }
    foreach (array_keys($observed) as $pid) {
        if ((int)$pid !== getmypid()) @posix_kill((int)$pid, $sig);
    }
    if (getenv('PAYLIST_JOB_BOUNDARY') === '1') {
        // Boundary job: orphan reparent/new-session yang lolos
        // snapshot tetap anggota cgroup job — TERM/KILL semua
        // pid job selain supervisor sendiri.
        foreach (pf_cgroup_pids() ?? [] as $pid) {
            if ($pid !== getmypid() && $pid > 1) @posix_kill($pid, $sig);
        }
    }
};""", "kill-boundary")

    # Loop utama: scan tak lengkap -> fencing event
    s = rep(s, """$timedOut = false;
$exitCode = null;
$pgidMissing = false;
while (true) {
    $snapshot();""",
"""$timedOut = false;
$exitCode = null;
$pgidMissing = false;
$procPartial = false;
while (true) {
    $snapshot();
    if ($scanIncomplete) { $procPartial = true; break; }""", "loop-partial")
    s = rep(s, """if ($pgidMissing) {
    $fencingEvent = 'pgid-hilang';""",
"""if ($procPartial) {
    $fencingEvent = 'proc-visibilitas-parsial';
    [$quiet, $survivors] = $terminate('scan /proc tidak lengkap (bukti tidak cukup, fail-closed)');
} elseif ($pgidMissing) {
    $fencingEvent = 'pgid-hilang';""", "partial-event")

    # Log generasi
    s = rep(s, "    . ' verified_quiescence=' . ($quiet ? 1 : 0) . \"\\n\";",
            "    . ' generation=' . ($runCtx['generation'] ?? 0)\n    . ' verified_quiescence=' . ($quiet ? 1 : 0) . \"\\n\";", "log-gen")

    # Ack positif hanya exit normal + quiet + tanpa fencing event
    s = rep(s, """// Quiescence terverifikasi: fence boleh dibersihkan.
pf_clear_own($fenceToken);
if ($fencingEvent !== '') {""",
"""if ($fencingEvent !== '' || $timedOut) {
    // Exit abnormal (fencing/timeout): TANPA ack positif. Fence
    // job dibersihkan (quiescence terverifikasi di dalam job),
    // tetapi host TIDAK boleh clear dari ketiadaan — fence
    // host+container utama tinggal kotor sampai clear-verify.
    pf_clear_own($fenceToken);
} else {
    $finalExit = max(0, (int)$exitCode);
    if (in_array($finalExit, [124, 125, 126], true)) {
        pf_clear_own($fenceToken);
        echo date('c') . " TANPA-ACK label=$label child_exit=$finalExit abnormal — host tidak boleh clear, fence host kotor sampai clear-verify\\n";
        exit($finalExit);
    }
    if ($runCtx !== null) {
        if (!pf_write_ack($runCtx, $finalExit)) {
            pf_update($fenceToken, ['state' => 'dirty-ack-failed']);
            echo date('c') . " FENCING-GAGAL label=$label ack gagal ditulis — fence kotor, host tidak boleh clear\\n";
            exit(125);
        }
        echo date('c') . " ACK label=$label generation={$runCtx['generation']} exit=$finalExit verified_quiescence=1 job={$runCtx['job_name']}\\n";
    }
    pf_clear_own($fenceToken);
    exit($finalExit);
}
if ($fencingEvent !== '') {""", "ack")
    f.write_text(s)
    print("patched", f)
print("OK")
