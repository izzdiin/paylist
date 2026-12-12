<?php
// Fake MikroTik RouterOS API A35 (salinan A34 + mt-delay-print) (di dalam container staging).
// TCP 127.0.0.1:7128, framing length-prefix RouterOS, multi-koneksi.
// State di $DIR/mt-state.json: {secrets: {nama: {.id, profile, comment}},
// profiles: [nama...]}; tiap kalimat dicatat ke $DIR/mt-log.jsonl.
// Flag $DIR/mt-lie (file ada) = set profile DIABAIKAN (read-back gagal).
// File $DIR/mt-override (isi = nama profil) = secret/print SELALU
// mengembalikan profil itu (simulasi perubahan manual di router);
// set tetap dicatat di log, tetapi read-back tetap override.
// A35: file $DIR/mt-delay-print (isi = detik, mis. 4) = JEDA sebelum
// menjawab /ppp/secret/print (simulasi perintah lama in-flight yang
// lambat; generasi baru dibuat harness selama jeda). Dihapus harness
// sesudah tiap uji yang memakainya.
//   php a35-fake-mt.php --dir=/tmp/a35fake [--port=7128] [--maxdetik=1800]
// Berhenti bila klien terakhir putus >60 dtk tanpa koneksi baru, atau
// maxdetik tercapai. Tulis pid ke $DIR/mt-server.pid.
$dir = '/tmp/a35fake';
$port = 7128;
$maxDetik = 1800;
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--dir=(.+)$/', $a, $m)) $dir = $m[1];
    elseif (preg_match('/^--port=(\d+)$/', $a, $m)) $port = (int)$m[1];
    elseif (preg_match('/^--maxdetik=(\d+)$/', $a, $m)) $maxDetik = (int)$m[1];
}
@mkdir($dir, 0777, true);
$stateFile = $dir . '/mt-state.json';
$logFile = $dir . '/mt-log.jsonl';
$lieFile = $dir . '/mt-lie';
$overrideFile = $dir . '/mt-override';
$delayFile = $dir . '/mt-delay-print';
function encLen($len) {
    if ($len < 0x80) return chr($len);
    if ($len < 0x4000) { $len |= 0x8000; return chr(($len >> 8) & 0xFF) . chr($len & 0xFF); }
    if ($len < 0x200000) { $len |= 0xC00000; return chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF); }
    if ($len < 0x10000000) { $len |= 0xE0000000; return chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF); }
    return chr(0xF0) . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
}
function readWord($c) {
    $b = fread($c, 1);
    if ($b === false || $b === '') return null;
    $byte = ord($b);
    if ($byte & 128) {
        if (($byte & 192) == 128) { $len = (($byte & 63) << 8) + ord(fread($c, 1)); }
        elseif (($byte & 224) == 192) { $len = (($byte & 31) << 8) + ord(fread($c, 1)); $len = ($len << 8) + ord(fread($c, 1)); }
        elseif (($byte & 240) == 224) { $len = (($byte & 15) << 8) + ord(fread($c, 1)); $len = ($len << 8) + ord(fread($c, 1)); $len = ($len << 8) + ord(fread($c, 1)); }
        else { $len = ord(fread($c, 1)); $len = ($len << 8) + ord(fread($c, 1)); $len = ($len << 8) + ord(fread($c, 1)); $len = ($len << 8) + ord(fread($c, 1)); }
    } else { $len = $byte; }
    if ($len === 0) return '';
    $out = '';
    while (strlen($out) < $len) { $ch = fread($c, $len - strlen($out)); if ($ch === false || $ch === '') break; $out .= $ch; }
    return $out;
}
function readSentence($c) {
    $words = [];
    while (true) { $w = readWord($c); if ($w === null) return null; if ($w === '') break; $words[] = $w; }
    return $words;
}
function writeSentence($c, $words) {
    foreach ($words as $w) fwrite($c, encLen(strlen($w)) . $w);
    fwrite($c, chr(0));
}
function loadState($f) { $s = @json_decode(@file_get_contents($f), true); return is_array($s) ? $s : ['secrets' => [], 'profiles' => []]; }
function saveState($f, $s) { file_put_contents($f, json_encode($s), LOCK_EX); }
function argVal($words, $key) { foreach ($words as $w) { if (strpos($w, $key) === 0) return substr($w, strlen($key)); } return null; }

$srv = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if (!$srv) { fwrite(STDERR, "a34-fake-mt gagal listen $port: $errstr\n"); exit(1); }
file_put_contents($dir . '/mt-server.pid', (string)getmypid());
echo "a34-fake-mt listen $port pid=" . getmypid() . " dir=$dir\n";
$t0 = microtime(true);
$lastConn = microtime(true);
$connN = 0;
while (microtime(true) - $t0 < $maxDetik) {
    $conn = @stream_socket_accept($srv, 5);
    if (!$conn) {
        if ($connN > 0 && microtime(true) - $lastConn > 60) { echo "a34-fake-mt: idle 60 dtk, berhenti\n"; break; }
        continue;
    }
    $connN++;
    $lastConn = microtime(true);
    stream_set_timeout($conn, 10);
    while (true) {
        $words = readSentence($conn);
        if ($words === null) break;
        $lastConn = microtime(true);
        $state = loadState($stateFile);
        $lie = file_exists($lieFile);
        $override = file_exists($overrideFile) ? trim((string)@file_get_contents($overrideFile)) : '';
        $masked = array_map(function ($w) { return str_starts_with($w, '=password=') ? '=password=<redacted>' : $w; }, $words);
        file_put_contents($logFile, json_encode(['ts' => microtime(true), 'conn' => $connN, 'cmd' => $masked]) . "\n", FILE_APPEND | LOCK_EX);
        $cmd = $words[0] ?? '';
        if ($cmd === '/login') {
            writeSentence($conn, ['!done']);
        } elseif ($cmd === '/ppp/profile/print') {
            $name = argVal($words, '?name=');
            if ($name !== null && in_array($name, $state['profiles'], true)) {
                writeSentence($conn, ['!re', '=name=' . $name]);
            }
            writeSentence($conn, ['!done']);
        } elseif ($cmd === '/ppp/secret/print') {
            // A35: jeda in-flight (bila file mt-delay-print ada).
            if (file_exists($delayFile)) {
                $d = (int)trim((string)@file_get_contents($delayFile));
                if ($d > 0 && $d <= 15) sleep($d);
            }
            $name = argVal($words, '?name=');
            $list = $name !== null ? (isset($state['secrets'][$name]) ? [$name] : []) : array_keys($state['secrets']);
            foreach ($list as $n) {
                $s = $state['secrets'][$n];
                $prof = ($override !== '') ? $override : $s['profile'];
                writeSentence($conn, ['!re', '=.id=' . $s['.id'], '=name=' . $n, '=profile=' . $prof, '=comment=' . $s['comment']]);
            }
            writeSentence($conn, ['!done']);
        } elseif ($cmd === '/ppp/secret/set') {
            $id = argVal($words, '=.id=');
            $target = null;
            foreach ($state['secrets'] as $n => $s) { if ($s['.id'] === $id) { $target = $n; break; } }
            if ($target !== null && !$lie) {
                $np = argVal($words, '=profile=');
                $nc = argVal($words, '=comment=');
                if ($np !== null) $state['secrets'][$target]['profile'] = $np;
                if ($nc !== null) $state['secrets'][$target]['comment'] = $nc;
                saveState($stateFile, $state);
            }
            writeSentence($conn, ['!done']);
        } elseif ($cmd === '/ppp/active/print') {
            writeSentence($conn, ['!done']);
        } elseif ($cmd === '/ppp/active/remove') {
            writeSentence($conn, ['!done']);
        } else {
            writeSentence($conn, ['!trap', '=message=perintah tidak dikenal', '!done']);
        }
    }
    fclose($conn);
}
fclose($srv);
echo "a34-fake-mt: selesai (koneksi=$connN)\n";
