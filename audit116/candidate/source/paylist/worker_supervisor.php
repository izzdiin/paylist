<?php
// Supervisor worker Audit39-P1 D21 (basis Audit38-D21) (warganet staging).
// Perbaikan temuan audit ChatGPT PR #8 7646865593 (P1 D21):
// - Exit 125 kini menegakkan fencing persisten (paylist_fence.php):
//   fence diambil sebelum anak mulai, dibersihkan hanya sesudah
//   quiescence /proc+cgroup terverifikasi; survivor/bukti hilang =
//   fence kotor ditinggalkan dan writer/deploy/requeue berikutnya
//   ditolak 126 sampai clear-verify operator.
// - Leader exit normal diperiksa descendant-nya; PGID/SID + semua
//   descendant dicatat sebelum deadline; PGID hilang fail-closed.
// - Lapisan GNU timeout di dalam grup setsid membatasi anak bila
//   supervisor dibunuh paksa; process group GNU timeout sendiri
//   ditangani lewat himpunan pgid/sid/pid teramati.
//   php worker_supervisor.php --timeout=50 --label=effect -- effect_worker.php [--mt=2 ...]
// Keluar: kode worker; 124 deadline+bersih; 125 fencing event/
// survivor; 126 fence aktif (ditolak); 2 pemakaian salah.
// Hanya CLI; allowlist effect/watchdog/alert di direktori ini;
// berkas uji /tmp/a38-*.php hanya bila env
// PAYLIST_SUPERVISOR_ALLOW_TEST=1 (cron tidak pernah menyetelnya).
if (php_sapi_name() !== 'cli') { http_response_code(403); exit(403); }
error_reporting(E_ALL & ~E_DEPRECATED);

$deadline = 50; $grace = 5; $label = 'worker'; $childArgs = []; $seenDash = false;
foreach (array_slice($argv ?? [], 1) as $a) {
    if (!$seenDash && $a === '--') { $seenDash = true; continue; }
    if (!$seenDash && preg_match('/^--timeout=(\d+)$/', $a, $m)) { $deadline = max(1, min(300, (int)$m[1])); continue; }
    if (!$seenDash && preg_match('/^--grace=(\d+)$/', $a, $m)) { $grace = max(0, min(30, (int)$m[1])); continue; }
    if (!$seenDash && preg_match('/^--label=([a-z0-9_-]+)$/i', $a, $m)) { $label = $m[1]; continue; }
    $childArgs[] = $a;
}
if (!$childArgs) { fwrite(STDERR, "supervisor: skrip anak wajib\n"); exit(2); }
$script = array_shift($childArgs);
$allow = ['effect_worker.php', 'mikrotik_watchdog.php', 'alert_worker.php', 'mikrotik_requeue.php', 'cb_retry_worker.php']; // audit61 B3
$testMode = getenv('PAYLIST_SUPERVISOR_ALLOW_TEST') === '1';
$isStubScript = (bool)preg_match('#^/tmp/(a3[789]-[a-z0-9_-]+|a44-stubs/a44-stub-[a-z0-9_-]+)\.php$#', $script);
if ($testMode && in_array($script, $allow, true)) {
    // Audit44: jalur stub-only TIDAK boleh menjalankan worker nyata.
    fwrite(STDERR, date('c') . " FENCE-REFUSED stub-only: worker nyata $script ditolak dalam mode uji — efek nyata hanya lewat wrapper cron/requeue host\n");
    exit(126);
}
if (in_array($script, $allow, true)) {
    $scriptPath = __DIR__ . '/' . $script;
} elseif ($testMode && $isStubScript) {
    $scriptPath = $script;
} else {
    fwrite(STDERR, "supervisor: skrip tidak diizinkan: $script\n");
    exit(2);
}
foreach ($childArgs as $a) {
    if (!preg_match('/^--[a-z-]+(=\d+)?$/', (string)$a)
        && !preg_match('/^--(actor|reason)=[A-Za-z0-9_.,: -]{1,120}$/', (string)$a)) {
        fwrite(STDERR, "supervisor: argumen worker tidak diizinkan: $a\n"); exit(2);
    }
}
if (!is_file($scriptPath)) { fwrite(STDERR, "supervisor: skrip tidak ada: $scriptPath\n"); exit(2); }

require_once __DIR__ . '/paylist_fence.php';

// --- Konteks run host Audit39-P1 ------------------------------------
// Target nyata WAJIB konteks host lengkap (token+generasi+label+
// start_by+ID container persis+job+ack) dan berjalan di job
// container efemeral (PAYLIST_JOB_BOUNDARY=1). Supervisor langsung
// tanpa konteks host ditolak 126 — host otoritas run dan ack.
// Stub uji (PAYLIST_SUPERVISOR_ALLOW_TEST=1) boleh tanpa konteks
// untuk uji unit; ack hanya ditulis bila konteks lengkap.
$runCtx = pf_run_context();
$isTestStub = $testMode && $isStubScript;
if ($runCtx !== null) {
    $label = $runCtx['label'];
    if (time() > $runCtx['start_by']) {
        // Start terlambat melewati batas host: tolak SEBELUM
        // acquire/spawn, tanpa ack (exit abnormal, fence host
        // tetap kotor untuk clear-verify operator).
        fwrite(STDERR, date('c') . " LATE-START-REFUSED label=$label generation={$runCtx['generation']} start_by={$runCtx['start_by']} now=" . time() . " — anak tidak dimulai, tanpa ack\n");
        exit(125);
    }
    if (getenv('PAYLIST_JOB_BOUNDARY') !== '1') {
        fwrite(STDERR, date('c') . " FENCE-REFUSED label=$label: konteks host tanpa boundary job container — ditolak\n");
        exit(126);
    }
} else {
    // Audit44: stub pun WAJIB job container terkelola host.
    // Supervisor langsung di container utama (docker exec +
    // ALLOW_TEST) ditolak 126 — snapshot/polling /proc bukan
    // invarian containment; cgroup job yang menegakkannya.
    fwrite(STDERR, date('c') . " FENCE-REFUSED label=$label: supervisor langsung tanpa konteks run host + boundary job container ditolak (termasuk stub) — pakai wrapper host\n");
    exit(126);
}

// --- Fence persisten: diambil SEBELUM anak mulai ---------------------
$err = null;
$evidenceOk = pf_evidence_ok($err);
$fenceExtra = ['script' => basename($scriptPath), 'stub' => $isTestStub ? 1 : 0];
if ($runCtx !== null) {
    $fenceExtra += [
        'generation' => $runCtx['generation'],
        'container_id' => $runCtx['container_id'],
        'job_name' => $runCtx['job_name'],
        'start_by' => $runCtx['start_by'],
    ];
}
$fenceToken = pf_acquire($label, $fenceExtra, $runCtx['token'] ?? null);
if ($fenceToken === null) {
    fwrite(STDERR, date('c') . " FENCE-REFUSED label=$label fence aktif milik "
        . json_encode(pf_read_public()) . " — writer/deploy/requeue berikutnya ditolak sampai quiescence terverifikasi + clear-verify\n");
    exit(126);
}
if (!$evidenceOk) {
    // Fail-closed: bukti POSIX/proc/cgroup hilang = anak TIDAK
    // dimulai, fence ditinggalkan kotor agar pihak berikutnya juga
    // ditolak sampai bukti pulih dan operator clear-verify.
    pf_update($fenceToken, ['state' => 'dirty-no-evidence']);
    fwrite(STDERR, date('c') . " FENCING-GAGAL label=$label bukti hilang: $err — anak tidak dimulai, fence kotor\n");
    exit(125);
}

// Lapisan GNU timeout DI DALAM grup setsid: bila supervisor sendiri
// dibunuh paksa, timeout tetap membatasi anak. GNU timeout dapat
// membuat process group sendiri untuk anaknya — karena itu PGID
// tidak diasumsikan satu: snapshot /proc berkala mencatat SEMUA
// descendant + pgid + sid sejak sebelum deadline, dan pembunuhan/
// verifikasi memakai himpunan teramati itu, bukan satu PGID tebakan.
$gnuTimeout = $deadline + $grace;
$cmd = array_merge(
    ['/usr/bin/setsid', '/usr/bin/timeout', '-k', (string)max(1, $grace), (string)$gnuTimeout,
     PHP_BINARY, $scriptPath],
    $childArgs
);
if ($runCtx !== null && time() > $runCtx['start_by']) {
    pf_update($fenceToken, ['state' => 'dirty-late-start']);
    fwrite(STDERR, date('c') . " LATE-START-REFUSED label=$label generation={$runCtx['generation']} sesudah acquire, sebelum spawn — anak tidak dimulai, tanpa ack, fence kotor\n");
    exit(125);
}
$env = getenv();
if (!is_array($env)) $env = [];
if ($isTestStub) {
    // Anak stub tidak menerima token/generasi fence: gate
    // worker/flush efek nyata menolaknya (stub-only).
    unset($env['PAYLIST_FENCE_TOKEN'], $env['PAYLIST_RUN_GENERATION']);
    $env['PAYLIST_STUB_ONLY'] = '1';
} else {
    $env['PAYLIST_FENCE_TOKEN'] = $fenceToken;
    $env['PAYLIST_RUN_GENERATION'] = (string)$runCtx['generation'];
    unset($env['PAYLIST_STUB_ONLY'], $env['PAYLIST_SUPERVISOR_ALLOW_TEST']);
}
// Anak tidak boleh menulis ack / membaca token file host.
unset($env['PAYLIST_ACK_PATH'], $env['PAYLIST_RUN_TOKEN'], $env['PAYLIST_RUN_TOKEN_FILE']);
$desc = [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR];
$proc = proc_open($cmd, $desc, $pipes, null, $env);
if (!is_resource($proc)) {
    pf_update($fenceToken, ['state' => 'dirty-spawn-failed']);
    fwrite(STDERR, date('c') . " FENCING-GAGAL label=$label proc_open gagal — fence kotor\n");
    exit(125);
}
$status = proc_get_status($proc);
$leaderPid = (int)$status['pid'];
$myPgid = (int)@posix_getpgid(0);
$mySid = function_exists('posix_getsid') ? (int)@posix_getsid(0) : 0;
$start = microtime(true);

// Himpunan teramati: pid=>starttime, pgids, sids (tanpa grup sendiri).
$observed = [];
$pgids = [];
$sids = [];
$leaderPgid = null;
$leaderSid = null;
$scanIncomplete = [];
$snapshot = function () use (&$observed, &$pgids, &$sids, &$leaderPgid, &$leaderSid, $leaderPid, $myPgid, $mySid, &$scanIncomplete) {
    [$scan, $scanIncomplete] = pf_scan2();
    if (!$scan) return false;
    // Leader setsid: pgid/sid-nya dicatat SEGERA (sebelum deadline),
    // bukan sesudah timeout seperti versi lama. Audit43: HANYA
    // sesudah setsid() benar-benar jalan (sid == pid leader).
    // Snapshot pertama kerap mendahului setsid: leader masih di
    // pgid/sid supervisor, dan mencatatnya membuat orphan
    // descendant (pgid=sid=pid leader) tidak pernah cocok dengan
    // himpunan teramati — race stub D21 audit42 (rc0, survivor
    // sleep tersisa). Selama belum setsid, leaderPgid/leaderSid
    // tetap null; fallback sesudah leader exit mengisinya dengan
    // pid leader dan snapshot ulang menemukan orphan via sid.
    if (isset($scan[$leaderPid]) && $scan[$leaderPid]['sid'] === $leaderPid) {
        $leaderPgid = $scan[$leaderPid]['pgid'];
        $leaderSid = $scan[$leaderPid]['sid'];
    }
    $members = pf_descendants($scan, $leaderPid);
    // Anggota grup/sesi leader walau ppid sudah berubah (reparent).
    foreach ($scan as $pid => $p) {
        if (($leaderPgid !== null && $p['pgid'] === $leaderPgid)
            || ($leaderSid !== null && $p['sid'] === $leaderSid)) {
            $members[] = $pid;
        }
    }
    foreach (array_unique($members) as $pid) {
        if (!isset($scan[$pid]) || $pid === getmypid()) continue;
        $observed[$pid] = $scan[$pid]['starttime'];
        if ($scan[$pid]['pgid'] !== $myPgid) $pgids[$scan[$pid]['pgid']] = true;
        // Sid supervisor sendiri bukan sid job: mencatatnya
        // membuat quiescence mustahil dan killObserved bisa
        // menyasar anggota sesi supervisor.
        if ($scan[$pid]['sid'] !== $mySid) $sids[$scan[$pid]['sid']] = true;
    }
    return true;
};
$lastFenceWrite = 0.0;
$persistObserved = function (bool $force = false) use (&$observed, &$pgids, &$sids, &$lastFenceWrite, $fenceToken, $leaderPid) {
    $now = microtime(true);
    if (!$force && $now - $lastFenceWrite < 1.0) return;
    $lastFenceWrite = $now;
    pf_update($fenceToken, [
        'leader_pid' => $leaderPid,
        'observed' => $observed,
        'pgids' => array_map('intval', array_keys($pgids)),
        'sids' => array_map('intval', array_keys($sids)),
    ]);
};
$killObserved = function (int $sig) use (&$observed, &$pgids, $myPgid) {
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
};
$quiescent = function () use (&$observed, &$pgids, &$sids, $leaderPid) {
    return pf_quiescence($observed, array_map('intval', array_keys($pgids)),
        array_map('intval', array_keys($sids)), $leaderPid);
};
// TERM himpunan teramati -> grace -> KILL -> verifikasi quiescence.
$terminate = function (string $why) use ($snapshot, $killObserved, $quiescent, $persistObserved, $grace, $label) {
    $snapshot();
    $persistObserved(true);
    echo date('c') . " supervisor label=$label $why — TERM descendant/pgid teramati\n";
    $killObserved(15);
    $end = microtime(true) + $grace;
    while (microtime(true) < $end) {
        $snapshot();
        [$quiet] = $quiescent();
        if ($quiet) return [true, []];
        usleep(50000);
    }
    $snapshot();
    [$quiet, $survivors] = $quiescent();
    if (!$quiet) {
        echo date('c') . " supervisor label=$label masih hidup sesudah grace — KILL descendant/pgid teramati\n";
        $killObserved(9);
        $end = microtime(true) + 5;
        while (microtime(true) < $end) {
            $snapshot();
            [$quiet, $survivors] = $quiescent();
            if ($quiet) break;
            usleep(50000);
        }
    }
    return [$quiet, $survivors];
};

$timedOut = false;
$exitCode = null;
$pgidMissing = false;
$procPartial = false;
while (true) {
    $snapshot();
    if ($scanIncomplete) { $procPartial = true; break; }
    $persistObserved();
    $status = proc_get_status($proc);
    if (!$status['running']) { $exitCode = (int)$status['exitcode']; break; }
    if ($leaderPgid === null && microtime(true) - $start > 2.0) {
        // Audit52/D33 (akar fence basi gen3872 deV2: pgid-hilang
        // 125 walau anak sehat + quiescence terverifikasi):
        // snapshot awal iterasi bisa basi bila supervisor
        // terblokir/deschedule sesudah snapshot pra-setsid, atau
        // setsid leader sendiri kelaparan CPU >2 dtk. Jangan
        // vonis dari snapshot basi: polling snapshot+status
        // segar maks 3 dtk lagi (fence tetap dipegang, deadline
        // tetap ditegakkan, tanpa writer overlap). PGID terbaca
        // = lanjut normal; leader exit = jalur exit normal;
        // tetap tak terbaca padahal leader hidup sesudah grace =
        // fail-closed seperti lama, BUKAN dianggap grup kosong.
        $pgidGraceEnd = microtime(true) + 3.0;
        $pgidResolved = false;
        while (microtime(true) < $pgidGraceEnd) {
            $snapshot();
            if ($scanIncomplete) { $procPartial = true; $pgidResolved = true; break; }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exitCode = (int)$status['exitcode'];
                $pgidResolved = true;
                break;
            }
            if ($leaderPgid !== null) break;
            if ((microtime(true) - $start) >= $deadline) {
                $timedOut = true;
                $pgidResolved = true;
                break;
            }
            usleep(10000);
        }
        if ($pgidResolved) break;
        if ($leaderPgid !== null) { $persistObserved(true); continue; }
        $pgidMissing = true;
        break;
    }
    if ((microtime(true) - $start) >= $deadline) { $timedOut = true; break; }
    // Audit43: poll 10 ms (dari 50 ms) agar descendant berumur
    // pendek lebih mungkin teramati sebelum leader exit.
    usleep(10000);
}
// Snapshot terakhir + PGID cadangan setsid (pgid=sid=leader) bila
// leader exit sangat cepat sebelum snapshot pertama sempat mencatat.
$snapshot();
if ($leaderPgid === null) {
    $leaderPgid = $leaderPid;
    $leaderSid = $leaderPid;
    if ($leaderPgid !== $myPgid) $pgids[$leaderPgid] = true;
    $sids[$leaderSid] = true;
    $snapshot();
}
$persistObserved(true);

$fencingEvent = '';
$quiet = false;
$survivors = [];
if ($procPartial) {
    $fencingEvent = 'proc-visibilitas-parsial';
    [$quiet, $survivors] = $terminate('scan /proc tidak lengkap (bukti tidak cukup, fail-closed)');
} elseif ($pgidMissing) {
    $fencingEvent = 'pgid-hilang';
    [$quiet, $survivors] = $terminate('PGID leader tidak terbaca (bukti hilang, fail-closed)');
} elseif ($timedOut || ($exitCode === 124 && (microtime(true) - $start) >= $deadline)) {
    // Audit68: balapan klasifikasi deadline. Di bawah beban host,
    // poll supervisor bisa terdeschedule melewati deadline+grace:
    // GNU timeout sudah membunuh leader (exit 124) sebelum loop
    // sempat menyetel $timedOut, lalu descendant yang masih hidup
    // salah diklasifikasi fencing-event 125 (deV2 502/1 gen10712:
    // deadline 3, dur 5,284, timed_out=0, child_exit=124).
    // Exit 124 sesudah deadline = deadline, bukan leader-exit
    // normal. Keamanan tidak berubah: terminate + quiescence
    // tetap wajib, exit abnormal tetap tanpa ack/fence kotor.
    $timedOut = true;
    [$quiet, $survivors] = $terminate("deadline {$deadline}dtk tercapai");
} else {
    // Leader exit normal BUKAN bukti selesai: periksa descendant.
    [$quiet, $survivors] = $quiescent();
    if (!$quiet) {
        $fencingEvent = 'descendant-sesudah-leader-exit';
        [$quiet, $survivors] = $terminate('leader exit normal tetapi descendant masih hidup');
    }
}
$status = proc_get_status($proc);
if ($status['running']) {
    // Leader sendiri masih jalan sesudah KILL = survivor.
    $quiet = false;
    $survivors[] = "leader pid=$leaderPid masih running";
}
proc_close($proc);
// Verifikasi ulang sesudah reap leader.
$snapshot();
[$quiet2, $survivors2, $qerr] = $quiescent();
$quiet = $quiet && $quiet2;
$survivors = array_values(array_unique(array_merge($survivors, $survivors2)));
$dur = round(microtime(true) - $start, 3);
echo date('c') . ' supervisor label=' . $label . ' script=' . basename($scriptPath)
    . ' leader_pid=' . $leaderPid . ' leader_pgid=' . $leaderPgid
    . ' observed_pids=' . count($observed)
    . ' observed_pgids=' . count($pgids)
    . ' observed_sids=' . count($sids)
    . ' deadline_s=' . $deadline . ' dur_s=' . $dur
    . ' timed_out=' . ($timedOut ? 1 : 0)
    . ' child_exit=' . ($exitCode === null ? '?' : $exitCode)
    . ' fencing_event=' . ($fencingEvent !== '' ? $fencingEvent : '-')
    . ' generation=' . ($runCtx['generation'] ?? 0)
    . ' verified_quiescence=' . ($quiet ? 1 : 0) . "\n";
if (!$quiet) {
    // Fence DITINGGALKAN kotor: writer/deploy/requeue berikutnya
    // ditolak sampai quiescence terbukti + clear-verify operator.
    pf_update($fenceToken, ['state' => 'dirty-survivor',
        'observed' => $observed,
        'pgids' => array_map('intval', array_keys($pgids)),
        'sids' => array_map('intval', array_keys($sids))]);
    echo date('c') . ' FENCING-GAGAL label=' . $label . ' survivor/bukti: '
        . implode('; ', $survivors) . ($qerr ? " err=$qerr" : '')
        . " — fence persisten ditinggalkan, writer berikutnya ditolak\n";
    exit(125);
}
if ($fencingEvent !== '' || $timedOut) {
    // Exit abnormal (fencing/timeout): TANPA ack positif. Fence
    // job dibersihkan (quiescence terverifikasi di dalam job),
    // tetapi host TIDAK boleh clear dari ketiadaan — fence
    // host+container utama tinggal kotor sampai clear-verify.
    pf_clear_own($fenceToken);
} else {
    $finalExit = max(0, (int)$exitCode);
    if (in_array($finalExit, [124, 125, 126], true)) {
        pf_clear_own($fenceToken);
        echo date('c') . " TANPA-ACK label=$label child_exit=$finalExit abnormal — host tidak boleh clear, fence host kotor sampai clear-verify\n";
        exit($finalExit);
    }
    if ($runCtx !== null) {
        if (!pf_write_ack($runCtx, $finalExit)) {
            pf_update($fenceToken, ['state' => 'dirty-ack-failed']);
            echo date('c') . " FENCING-GAGAL label=$label ack gagal ditulis — fence kotor, host tidak boleh clear\n";
            exit(125);
        }
        echo date('c') . " ACK label=$label generation={$runCtx['generation']} exit=$finalExit verified_quiescence=1 job={$runCtx['job_name']}\n";
    }
    pf_clear_own($fenceToken);
    exit($finalExit);
}
if ($fencingEvent !== '') {
    // Peristiwa fencing terkandung + terverifikasi bersih, tetapi
    // tetap exit 125 agar wrapper host meninggalkan fence host
    // kotor untuk perhatian operator (clear-verify sesudahnya).
    echo date('c') . " FENCING-EVENT label=$label $fencingEvent terkandung, quiescence terverifikasi, fence container dibersihkan\n";
    exit(125);
}
exit($timedOut ? 124 : max(0, (int)$exitCode));
