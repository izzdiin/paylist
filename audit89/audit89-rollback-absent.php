<?php
// Audit89-A: install/rollback berkas dengan manifest absent-file.
// - berkas ABSENT sebelum install: rollback menghapusnya (hanya
//   bila hash masih persis yang diinstall);
// - berkas ADA sebelum install: backup .bak di luar webroot
//   sebelum ditimpa, rollback memulihkan hash persis;
// - berkas di luar manifest (mis. alert_status.php lama): tidak
//   disentuh, hash lestari;
// - rollback berkas tidak menyentuh data finansial DB (harness
//   membuktikan hitungan pemasukan sebelum/sesudah sama).
// Usage:
//   php audit89-rollback-absent.php install <src> <dst> <backup> <manifest>
//   php audit89-rollback-absent.php rollback <dst> <backup> <manifest>
//   php audit89-rollback-absent.php verify-absent <dst> <manifest>
if (php_sapi_name() !== 'cli') { http_response_code(403); exit(2); }
$cmd = $argv[1] ?? '';
function sha($p) { return hash_file('sha256', $p); }
if ($cmd === 'install') {
    [, , $src, $dst, $backup, $manifest] = $argv;
    if (!is_dir($backup)) mkdir($backup, 0755, true);
    $entries = [];
    $files = scandir($src);
    sort($files);
    foreach ($files as $name) {
        $f = "$src/$name";
        if (!is_file($f)) continue;
        $target = "$dst/$name";
        $absent = !file_exists($target);
        $before = $absent ? null : sha($target);
        if (!$absent) copy($target, "$backup/$name.bak");
        copy($f, $target);
        $entries[] = ['name' => $name, 'absent_before' => $absent,
            'sha256_before' => $before, 'sha256_after' => sha($target)];
    }
    file_put_contents($manifest, json_encode($entries, JSON_PRETTY_PRINT) . "\n");
    echo json_encode(['installed' => count($entries),
        'absent_before' => count(array_filter($entries, fn($e) => $e['absent_before'])),
        'existed_before' => count(array_filter($entries, fn($e) => !$e['absent_before']))]) . "\n";
    exit(0);
}
if ($cmd === 'rollback') {
    [, , $dst, $backup, $manifest] = $argv;
    $entries = json_decode((string)file_get_contents($manifest), true);
    $removed = 0; $restored = 0;
    foreach ($entries as $e) {
        $target = "$dst/{$e['name']}";
        if ($e['absent_before']) {
            if (file_exists($target)) {
                if (sha($target) !== $e['sha256_after']) {
                    echo "STOP {$e['name']} berubah sejak install, tidak dihapus\n";
                    exit(1);
                }
                unlink($target); $removed++;
            }
        } else {
            $bak = "$backup/{$e['name']}.bak";
            if (!file_exists($bak) || sha($bak) !== $e['sha256_before']) {
                echo "STOP backup {$e['name']} tidak persis hash sebelum\n";
                exit(1);
            }
            copy($bak, $target);
            if (sha($target) !== $e['sha256_before']) {
                echo "STOP restore {$e['name']} hash tidak persis\n";
                exit(1);
            }
            $restored++;
        }
    }
    echo json_encode(['removed_absent' => $removed,
        'restored_existed' => $restored]) . "\n";
    exit(0);
}
if ($cmd === 'verify-absent') {
    [, , $dst, $manifest] = $argv;
    $entries = json_decode((string)file_get_contents($manifest), true);
    $bad = [];
    foreach ($entries as $e) {
        $target = "$dst/{$e['name']}";
        if ($e['absent_before'] && file_exists($target)) $bad[] = $e['name'] . ':masih-ada';
        if (!$e['absent_before'] && (!file_exists($target)
            || sha($target) !== $e['sha256_before'])) $bad[] = $e['name'] . ':tidak-pulih-persis';
    }
    echo json_encode(['ok' => $bad === [], 'bad' => $bad]) . "\n";
    exit($bad === [] ? 0 : 1);
}
fwrite(STDERR, "usage: install|rollback|verify-absent ...\n");
exit(2);
