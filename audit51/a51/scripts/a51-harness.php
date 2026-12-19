<?php
// Harness Audit51 OTP warganet staging. Jalankan di dalam container.
// Fase: setup | main <sessdir> <metric> | prepare <label> |
// verify-revoked <label> <metric> | verify-epoch <label> <metric> |
// schema-invalid | proxy-send | pin-deny <label> | identity-replaced <metric> |
// rollback-copy | schema-restore | cleanup | final <metric>
// Gateway WA hanya stub loopback terpaku 18097; kode OTP dibaca dari
// payload stub (seperti penerima), tidak pernah dicetak ke log harness.
// State lintas fase (jar+csrf+kode fixture) di /tmp/a51-state.json 600.
ob_start();
require '/var/www/html/db_config.php';
$phase = $argv[1] ?? '';
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
function q1($conn, $sql) { $r = $conn->query($sql); return $r ? $r->fetch_assoc() : null; }
function mode($m) { file_put_contents('/tmp/a51-stub-mode', $m); }
function hits() { $f = '/tmp/a51-stub-hits.log'; return file_exists($f) ? count(file($f)) : 0; }
function proxyHits() { $f = '/tmp/a51-proxy-hits.log'; return file_exists($f) ? count(file($f)) : 0; }
function lastOtp($phone) {
    $lines = @file('/tmp/a51-stub-hits.log') ?: [];
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $d = json_decode($lines[$i], true);
        if (($d['phone'] ?? '') === $phone
            && preg_match('/(\d{6})/', (string)($d['message'] ?? ''), $m)) {
            return $m[1];
        }
    }
    return '';
}
const MSG_KIRIM = 'Jika nomor terdaftar, kode OTP akan dikirim';
const MSG_GAGAL = 'Kode OTP tidak valid atau sudah kedaluwarsa';
const STATE_FILE = '/tmp/a51-state.json';

function jarBaru() { return ['id' => null, 'csrf' => null]; }
function ambilDariRespons(&$jar, $headers, $body) {
    if (preg_match_all('/^Set-Cookie: PHPSESSID=([^;]+);/mi', $headers, $m)) {
        $jar['id'] = end($m[1]);
    }
    if (preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', (string)$body, $m)) {
        $jar['csrf'] = $m[1];
    }
}
function http($method, $path, $data, &$jar, $extraHeaders = []) {
    $ch = curl_init('http://127.0.0.1' . $path);
    $headers = $extraHeaders;
    if (!empty($jar['id'])) $headers[] = 'Cookie: PHPSESSID=' . $jar['id'];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers]);
    if ($data !== null) {
        if ((isset($data['submit-otp']) || isset($data['submit-login']))
            && !array_key_exists('csrf_token', $data) && empty($data['_nocsrf'])) {
            $data['csrf_token'] = (string)($jar['csrf'] ?? '');
        }
        unset($data['_nocsrf']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $h = substr((string)$raw, 0, $hs); $b = substr((string)$raw, $hs);
    ambilDariRespons($jar, $h, $b);
    return [$code, $h, $b];
}
function getForm(&$jar, $headers = []) {
    return http('GET', '/member/login_otp.php', null, $jar, $headers);
}
function kirim(&$jar, $hp) {
    return http('POST', '/member/login_otp.php',
        ['submit-otp' => '1', 'nomor' => $hp], $jar);
}
function verifikasi(&$jar, $otp) {
    return http('POST', '/member/login_otp.php',
        ['submit-login' => '1', 'otp' => $otp], $jar);
}
function withCsrf($jar, $data) { $data['csrf_token'] = (string)($jar['csrf'] ?? ''); return $data; }
function httpParalel($reqs) {
    $mh = curl_multi_init(); $handles = [];
    foreach ($reqs as $i => $r) {
        $ch = curl_init('http://127.0.0.1' . $r['path']);
        $headers = [];
        if (!empty($r['jar']['id'])) $headers[] = 'Cookie: PHPSESSID=' . $r['jar']['id'];
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $r['data'], CURLOPT_HTTPHEADER => $headers]);
        curl_multi_add_handle($mh, $ch); $handles[$i] = $ch;
    }
    do { $st = curl_multi_exec($mh, $aktif); curl_multi_select($mh, 1.0); }
    while ($aktif && $st === CURLM_OK);
    $out = [];
    foreach ($handles as $i => $ch) {
        $raw = curl_multi_getcontent($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $h = substr((string)$raw, 0, $hs); $b = substr((string)$raw, $hs);
        ambilDariRespons($reqs[$i]['jar'], $h, $b);
        $out[$i] = [$code, $h, $b, $reqs[$i]['jar']];
        curl_multi_remove_handle($mh, $ch); curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}
// Mulai satu POST tanpa menunggu selesai (untuk mengamati state reserved).
function httpMulai($data, $jar) {
    $mh = curl_multi_init();
    $ch = curl_init('http://127.0.0.1/member/login_otp.php');
    $headers = [];
    if (!empty($jar['id'])) $headers[] = 'Cookie: PHPSESSID=' . $jar['id'];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => withCsrf($jar, $data), CURLOPT_HTTPHEADER => $headers]);
    curl_multi_add_handle($mh, $ch);
    // Dorong multi sesaat agar request benar-benar sampai ke Apache/stub
    // sebelum harness mengamati state reserved di DB.
    $akhir = microtime(true) + 0.6;
    do { $st = curl_multi_exec($mh, $aktif); curl_multi_select($mh, 0.1); }
    while ($aktif && $st === CURLM_OK && microtime(true) < $akhir);
    return [$mh, $ch];
}
function httpSelesai($mh, $ch, &$jar) {
    do { $st = curl_multi_exec($mh, $aktif); curl_multi_select($mh, 1.0); }
    while ($aktif && $st === CURLM_OK);
    $raw = curl_multi_getcontent($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $h = substr((string)$raw, 0, $hs); $b = substr((string)$raw, $hs);
    ambilDariRespons($jar, $h, $b);
    curl_multi_remove_handle($mh, $ch); curl_close($ch); curl_multi_close($mh);
    return [$code, $h, $b];
}

$HP = '6289900000511'; $HP2 = '6289900000512'; $HP3 = '6289900000513';
$HPX = '6289900000599';
function challenge($conn, $hp) {
    return q1($conn, "SELECT * FROM member_otp_challenge WHERE nomor='$hp'");
}
function resetChallenge($conn, $hp) {
    $conn->query("DELETE FROM member_otp_challenge WHERE nomor='$hp'");
}
function lepasJeda($conn, $hp) {
    $conn->query("UPDATE member_otp_challenge SET last_sent_at = last_sent_at - 61 WHERE nomor='$hp'");
}
function tungguStatus($conn, $hp, $status, $detik = 3) {
    $akhir = microtime(true) + $detik;
    do {
        $row = challenge($conn, $hp);
        if ($row && $row['status'] === $status) return $row;
        usleep(100000);
    } while (microtime(true) < $akhir);
    return challenge($conn, $hp);
}
function metrik($path) { return is_string($path) && file_exists($path) ? (string)file_get_contents($path) : ''; }
function simpanState($jar, $otp, $gen) {
    file_put_contents(STATE_FILE, json_encode(
        ['id' => $jar['id'], 'csrf' => $jar['csrf'], 'otp' => $otp, 'gen' => $gen]));
    @chmod(STATE_FILE, 0600);
}
function muatState() {
    $s = json_decode((string)@file_get_contents(STATE_FILE), true);
    return is_array($s) ? $s : null;
}
function bersihkanFixture($conn, $HP, $HP2, $HP3) {
    $conn->query("DELETE FROM member_otp_challenge WHERE nomor IN ('$HP','$HP2','$HP3')");
    $conn->query("DELETE FROM report WHERE target IN ('$HP','$HP2','$HP3')");
    $conn->query("DELETE FROM pelanggan WHERE no_hp IN ('$HP','$HP2','$HP3')");
    @unlink(STATE_FILE);
}

if ($phase === 'setup') {
    bersihkanFixture($conn, $HP, $HP2, $HP3);
    foreach ([[$HP, 'a51fixture'], [$HP2, 'a51fixture2'], [$HP3, 'a51fixture3']] as $f) {
        $conn->query("INSERT INTO pelanggan (nama_pelanggan, username, layanan, email, no_hp, tagihan, tanggal_pemasangan, password, status_pembayaran, router, masa_aktif, poin)
          VALUES ('A51 Fixture','{$f[1]}','New Family 7Mbps','a51@example.invalid','{$f[0]}',100000,'2026-12-13','x','UNPAID','A51-NONE',0,0)");
    }
    $c = q1($conn, "SELECT COUNT(*) c FROM pelanggan WHERE no_hp IN ('$HP','$HP2','$HP3')");
    ck('setup fixture 3 pelanggan', (int)$c['c'] === 3);
    $r = q1($conn, "SELECT COUNT(*) c FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL");
    ck('setup 918/919/920 logged applied NULL 3/3', (int)$r['c'] === 3);
    $r = q1($conn, "SELECT (SELECT COUNT(*) FROM paylist_spent_claims) s, (SELECT COUNT(*) FROM paylist_receipt_claims) r, (SELECT COUNT(*) FROM otp) o");
    echo "setup klaim spent={$r['s']} receipt={$r['r']} otp-legacy={$r['o']}\n";
    file_put_contents('/tmp/a51-baseline.json', json_encode($r));
    @chmod('/tmp/a51-baseline.json', 0600);
    $cols = [];
    $res = $conn->query("SELECT COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='member_otp_challenge'");
    while ($x = $res->fetch_assoc()) $cols[$x['COLUMN_NAME']] = $x['DATA_TYPE'];
    ck('setup skema audit51 lengkap (generation bigint, config_epoch char, reserved/finalized int)',
        ($cols['generation'] ?? '') === 'bigint' && ($cols['config_epoch'] ?? '') === 'char'
        && ($cols['reserved_at'] ?? '') === 'int' && ($cols['finalized_at'] ?? '') === 'int');
    @unlink('/tmp/a51-stub-hits.log'); @unlink('/tmp/a51-proxy-hits.log'); mode('success');
} elseif ($phase === 'main') {
    $sessDir = $argv[2] ?? ''; $metricPath = $argv[3] ?? '';
    mode('success');
    // --- GET, cookie, CSRF token di form
    $jar = jarBaru();
    [$c, $h, $b] = getForm($jar);
    ck('GET 200 + form nomor/OTP/2 tombol + hidden csrf_token 64hex',
        $c === 200 && strpos($b, 'name="nomor"') !== false && strpos($b, 'name="otp"') !== false
        && strpos($b, 'name="submit-otp"') !== false && strpos($b, 'name="submit-login"') !== false
        && $jar['csrf'] !== null);
    ck('cookie HTTP: HttpOnly + SameSite=Lax, tanpa Secure di HTTP polos',
        stripos($h, 'httponly') !== false && stripos($h, 'samesite=lax') !== false
        && stripos($h, 'secure') === false);
    $jarHttps = jarBaru();
    [$c, $h, $b] = getForm($jarHttps, ['X-Forwarded-Proto: https']);
    ck('cookie HTTPS (X-Forwarded-Proto https): Secure + HttpOnly + SameSite=Lax',
        stripos($h, 'secure') !== false && stripos($h, 'httponly') !== false
        && stripos($h, 'samesite=lax') !== false);
    // --- fiksasi sesi: ID pilihan penyerang tidak diadopsi (strict mode)
    $idPilihan = 'a51fixation' . bin2hex(random_bytes(8));
    $jarFix = ['id' => $idPilihan, 'csrf' => null];
    [$c, $h, $b] = getForm($jarFix);
    ck('fiksasi: PHPSESSID pilihan klien tidak diadopsi, server menerbitkan ID lain',
        $jarFix['id'] !== null && $jarFix['id'] !== $idPilihan);
    // --- CSRF kirim: tanpa token / token salah / cross-origin
    resetChallenge($conn, $HP); $h0 = hits();
    $jarC = jarBaru(); getForm($jarC);
    [$c, $h, $b] = http('POST', '/member/login_otp.php',
        ['submit-otp' => '1', 'nomor' => $HP, '_nocsrf' => 1], $jarC);
    ck('CSRF kirim tanpa token: generik + nol hit + tanpa challenge',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0 && challenge($conn, $HP) === null);
    [$c, $h, $b] = http('POST', '/member/login_otp.php',
        ['submit-otp' => '1', 'nomor' => $HP, 'csrf_token' => str_repeat('0', 64)], $jarC);
    ck('CSRF kirim token salah: generik + nol hit + tanpa challenge',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0 && challenge($conn, $HP) === null);
    [$c, $h, $b] = http('POST', '/member/login_otp.php',
        ['submit-otp' => '1', 'nomor' => $HP], $jarC,
        ['Origin: https://situs-lain.example']);
    ck('CSRF kirim cross-origin (token valid): generik + nol hit + tanpa challenge',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0 && challenge($conn, $HP) === null);
    [$c, $h, $b] = http('POST', '/member/login_otp.php',
        ['submit-otp' => '1', 'nomor' => $HP], $jarC,
        ['Referer: https://situs-lain.example/form']);
    ck('CSRF kirim Referer cross-origin: generik + nol hit',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0 && challenge($conn, $HP) === null);
    ck('metrik csrf_reject tercatat', strpos(metrik($metricPath), 'event=csrf_reject') !== false);
    // --- tak terdaftar / di luar allowlist
    [$c, $h, $bX] = kirim($jarC, $HPX);
    ck('nomor tak terdaftar: generik + nol hit + tanpa challenge',
        strpos($bX, MSG_KIRIM) !== false && hits() === $h0 && challenge($conn, $HPX) === null);
    $jar3 = jarBaru(); getForm($jar3);
    [$c, $h, $b3] = kirim($jar3, $HP3);
    ck('terdaftar di luar allowlist: generik + nol hit + tanpa challenge',
        strpos($b3, MSG_KIRIM) !== false && hits() === $h0 && challenge($conn, $HP3) === null);
    // --- kirim sukses: state sent, generasi, epoch, rotasi csrf + sesi
    resetChallenge($conn, $HP);
    $jarA = jarBaru(); getForm($jarA);
    $idSebelum = $jarA['id']; $csrfSebelum = $jarA['csrf']; $h0 = hits();
    [$c, $h, $b] = kirim($jarA, $HP);
    $otp = lastOtp($HP); $row = challenge($conn, $HP);
    ck('kirim sukses: stub tepat 1x + generik identik nomor tak terdaftar',
        hits() === $h0 + 1 && strpos($b, MSG_KIRIM) !== false);
    ck('kirim sukses: sesi diregenerasi + token CSRF dirotasi',
        $jarA['id'] !== $idSebelum && $jarA['csrf'] !== null && $jarA['csrf'] !== $csrfSebelum);
    ck('state sent: hash 64hex bukan plaintext, generation>=1, epoch 64hex, reserved/finalized terisi',
        $row && $row['status'] === 'sent'
        && preg_match('/^[0-9a-f]{64}$/', (string)$row['otp_hash']) && $row['otp_hash'] !== $otp
        && (int)$row['generation'] >= 1
        && preg_match('/^[0-9a-f]{64}$/', (string)$row['config_epoch'])
        && (int)$row['reserved_at'] > 0 && (int)$row['finalized_at'] >= (int)$row['reserved_at']
        && (int)$row['attempts'] === 0 && (int)$row['send_count'] === 1);
    ck('kode tidak ada di respons', $otp !== '' && strpos($b, $otp) === false);
    $rep = q1($conn, "SELECT COUNT(*) c FROM report WHERE target='$HP' AND message LIKE '%$otp%'");
    ck('kode tidak ada di report', (int)$rep['c'] === 0);
    $met = metrik($metricPath);
    ck('metrik reserved + gateway_outcome sent_proven tercatat',
        strpos($met, 'event=reserved') !== false
        && strpos($met, 'outcome=sent_proven') !== false);
    ck('metrik teredaksi: tanpa nomor utuh dan tanpa nilai OTP',
        strpos($met, $HP) === false && ($otp === '' || strpos($met, $otp) === false));
    $hashAwal = $row['otp_hash'];
    // berkas sesi terisolasi
    $sf = $sessDir . '/sess_' . $jarA['id'];
    ck('berkas sesi di direktori terisolasi mode 600 milik www-data',
        $sessDir !== '' && file_exists($sf) && (fileperms($sf) & 0777) === 0600
        && posix_getpwuid(fileowner($sf))['name'] === 'www-data');
    // --- jeda lintas sesi
    $jarB = jarBaru(); getForm($jarB); $h0 = hits();
    [$c, $h, $b] = kirim($jarB, $HP);
    $row = challenge($conn, $HP);
    ck('jeda 60s sesi lain: generik + nol hit + hash/count utuh',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0
        && $row['otp_hash'] === $hashAwal && (int)$row['send_count'] === 1);
    // --- CSRF verifikasi: kode benar tanpa token / cross-origin ditolak
    [$c, $h, $b] = http('POST', '/member/login_otp.php',
        ['submit-login' => '1', 'otp' => $otp, '_nocsrf' => 1], $jarA);
    $row = challenge($conn, $HP);
    ck('CSRF verifikasi tanpa token (kode benar): generik, tetap sent, attempts 0',
        strpos($b, MSG_GAGAL) !== false && strpos($h, 'index.php') === false
        && $row['status'] === 'sent' && (int)$row['attempts'] === 0);
    [$c, $h, $b] = http('POST', '/member/login_otp.php',
        ['submit-login' => '1', 'otp' => $otp], $jarA,
        ['Origin: https://situs-lain.example']);
    $row = challenge($conn, $HP);
    ck('CSRF verifikasi cross-origin (kode benar): generik, tetap sent, attempts 0',
        strpos($b, MSG_GAGAL) !== false && $row['status'] === 'sent'
        && (int)$row['attempts'] === 0);
    // attempts global
    verifikasi($jarA, '000000');
    verifikasi($jarB, '111111');
    $row = challenge($conn, $HP);
    ck('attempts persisten global: 2 dari dua sesi, tetap sent',
        (int)$row['attempts'] === 2 && $row['status'] === 'sent');
    // --- konsumsi konkuren tepat satu
    $idA = $jarA['id']; $idB = $jarB['id'];
    $res = httpParalel([
        ['path' => '/member/login_otp.php', 'data' => withCsrf($jarA, ['submit-login' => '1', 'otp' => $otp]), 'jar' => $jarA],
        ['path' => '/member/login_otp.php', 'data' => withCsrf($jarB, ['submit-login' => '1', 'otp' => $otp]), 'jar' => $jarB],
    ]);
    $sukses = 0; $gagal = 0; $pemenang = null;
    foreach ($res as $r) {
        if ($r[0] === 302 && strpos($r[1], 'index.php') !== false) { $sukses++; $pemenang = $r[3]; }
        if ($r[0] === 200 && strpos($r[2], MSG_GAGAL) !== false) $gagal++;
    }
    $row = challenge($conn, $HP);
    ck('konkuren konsumsi kode sama: tepat satu sukses, satu generik',
        $sukses === 1 && $gagal === 1);
    ck('konsumsi atomik: consumed + hash terhapus',
        $row['status'] === 'consumed' && $row['otp_hash'] === null);
    ck('sesi pemenang diregenerasi (anti fiksasi login)',
        $pemenang !== null && $pemenang['id'] !== $idA && $pemenang['id'] !== $idB);
    $jarWin = $pemenang;
    $wf = $sessDir . '/sess_' . $jarWin['id'];
    $isiWin = file_exists($wf) ? (string)file_get_contents($wf) : '';
    ck('sesi pemenang berisi nomor_whatsapp (index-auth diuji fase sesi default)',
        strpos($isiWin, 'nomor_whatsapp') !== false);
    $jarC2 = jarBaru(); getForm($jarC2); kirim($jarC2, $HP);
    [$c, $h, $b] = verifikasi($jarC2, $otp);
    ck('pakai ulang sesudah konsumsi: generik ditolak',
        strpos($b, MSG_GAGAL) !== false && strpos($h, 'index.php') === false);
    // --- state reserved teramati saat gateway lambat; verifikasi ditolak
    resetChallenge($conn, $HP); mode('slow');
    $jarS = jarBaru(); getForm($jarS);
    [$mh, $ch] = httpMulai(['submit-otp' => '1', 'nomor' => $HP], $jarS);
    $row = tungguStatus($conn, $HP, 'reserved');
    $otpSlow = lastOtp($HP);
    ck('state reserved teramati selama gateway belum menjawab (hash ada, finalized 0)',
        $row && $row['status'] === 'reserved' && $row['otp_hash'] !== null
        && (int)$row['finalized_at'] === 0 && (int)$row['generation'] >= 1);
    $jarV = jarBaru(); getForm($jarV); kirim($jarV, $HP); // jeda: pending terikat
    [$c, $h, $b] = verifikasi($jarV, $otpSlow);
    $row = challenge($conn, $HP);
    ck('verifikasi saat reserved (kode benar): generik, attempts 0, tetap reserved',
        $otpSlow !== '' && strpos($b, MSG_GAGAL) !== false
        && (int)$row['attempts'] === 0 && $row['status'] === 'reserved');
    [$c, $h, $b] = httpSelesai($mh, $ch, $jarS);
    mode('success');
    $row = challenge($conn, $HP);
    ck('finalisasi reserved -> sent sesudah bukti gateway',
        strpos($b, MSG_KIRIM) !== false && $row['status'] === 'sent'
        && (int)$row['finalized_at'] > 0);
    [$c, $h, $b] = verifikasi($jarS, $otpSlow);
    ck('kode sent bisa diverifikasi sesudah finalisasi', $c === 302);
    // --- finalisasi terikat generasi: kiriman lama kalah generasi
    resetChallenge($conn, $HP); mode('slow');
    $jar1 = jarBaru(); getForm($jar1);
    [$mh, $ch] = httpMulai(['submit-otp' => '1', 'nomor' => $HP], $jar1);
    $row1 = tungguStatus($conn, $HP, 'reserved');
    $otp1 = lastOtp($HP); $gen1 = (int)($row1['generation'] ?? 0);
    ck('race: generasi lama benar-benar reserved sebelum pengganti',
        $row1 && $row1['status'] === 'reserved' && $gen1 >= 1 && $otp1 !== '');
    lepasJeda($conn, $HP); mode('success');
    $jar2 = jarBaru(); getForm($jar2); kirim($jar2, $HP);
    $otp2 = lastOtp($HP); $row2 = challenge($conn, $HP);
    ck('generasi pengganti reserved->sent saat generasi lama masih terbang',
        $row2['status'] === 'sent' && (int)$row2['generation'] === $gen1 + 1
        && $otp1 !== '' && $otp2 !== '' && $otp1 !== $otp2);
    $hash2 = $row2['otp_hash'];
    [$c, $h, $b] = httpSelesai($mh, $ch, $jar1);
    $row = challenge($conn, $HP);
    ck('finalisasi generasi lama kalah: state pengganti utuh (gen/hash/status)',
        $row['status'] === 'sent' && (int)$row['generation'] === $gen1 + 1
        && $row['otp_hash'] === $hash2);
    ck('metrik finalize_conflict tercatat',
        strpos(metrik($metricPath), 'event=finalize_conflict') !== false);
    [$c, $h, $b] = verifikasi($jar2, $otp1);
    ck('kode generasi lama ditolak generik', strpos($b, MSG_GAGAL) !== false);
    [$c, $h, $b] = verifikasi($jar2, $otp2);
    ck('kode generasi pengganti diterima', $c === 302);
    // --- failed: gateway 500
    resetChallenge($conn, $HP); mode('fail500'); $h0 = hits();
    $jarN = jarBaru(); getForm($jarN);
    [$c, $h, $b] = kirim($jarN, $HP);
    $otpGagal = lastOtp($HP); $row = challenge($conn, $HP);
    ck('gateway 500: state failed, hash terhapus, jeda dilepas, kuota terhitung',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0 + 1
        && $row['status'] === 'failed' && $row['otp_hash'] === null
        && (int)$row['last_sent_at'] === 0 && (int)$row['send_count'] === 1);
    [$c, $h, $b] = verifikasi($jarN, $otpGagal);
    ck('kode kiriman failed tidak bisa dipakai', strpos($b, MSG_GAGAL) !== false);
    mode('success'); kirim($jarN, $HP);
    $row = challenge($conn, $HP);
    ck('retry sesudah failed langsung bisa (count 2, sent)',
        $row['status'] === 'sent' && (int)$row['send_count'] === 2);
    // --- identitas stub salah: nol POST, failed
    resetChallenge($conn, $HP); mode('identitybad'); $h0 = hits();
    $jarO = jarBaru(); getForm($jarO);
    [$c, $h, $b] = kirim($jarO, $HP);
    $row = challenge($conn, $HP);
    ck('identitas stub salah: generik + nol POST + state failed',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0 && $row['status'] === 'failed');
    mode('success');
    // --- unknown: respons malformed
    resetChallenge($conn, $HP); mode('malformed');
    $jarU = jarBaru(); getForm($jarU);
    [$c, $h, $b] = kirim($jarU, $HP);
    $otpU = lastOtp($HP); $row = challenge($conn, $HP);
    ck('respons gateway malformed: state unknown, hash terhapus (bukan sent diam-diam)',
        $row['status'] === 'unknown' && $row['otp_hash'] === null
        && (int)$row['last_sent_at'] === 0);
    [$c, $h, $b] = verifikasi($jarU, $otpU);
    ck('kode unknown tidak bisa dipakai', strpos($b, MSG_GAGAL) !== false);
    mode('success'); kirim($jarU, $HP);
    $row = challenge($conn, $HP);
    ck('retry sesudah unknown bisa (sent, count 2)',
        $row['status'] === 'sent' && (int)$row['send_count'] === 2);
    // --- unknown: bukti HMAC SUCCESS salah (echobad)
    resetChallenge($conn, $HP); mode('echobad');
    $jarE = jarBaru(); getForm($jarE);
    [$c, $h, $b] = kirim($jarE, $HP);
    $row = challenge($conn, $HP);
    ck('bukti HMAC SUCCESS salah: state unknown, hash terhapus',
        $row['status'] === 'unknown' && $row['otp_hash'] === null);
    mode('success');
    // --- unknown: timeout gateway (veryslow 8s > timeout 5s)
    resetChallenge($conn, $HP); mode('veryslow');
    $jarT = jarBaru(); getForm($jarT);
    $t0 = microtime(true);
    [$c, $h, $b] = kirim($jarT, $HP);
    $durasi = microtime(true) - $t0;
    $otpT = lastOtp($HP); $row = challenge($conn, $HP);
    ck('timeout gateway: state unknown, hash terhapus, respons generik',
        $row['status'] === 'unknown' && $row['otp_hash'] === null
        && strpos($b, MSG_KIRIM) !== false);
    echo 'info timeout gateway durasi ' . round($durasi, 1) . " detik\n";
    [$c, $h, $b] = verifikasi($jarT, $otpT);
    ck('kode timeout/unknown tidak bisa dipakai', strpos($b, MSG_GAGAL) !== false);
    ck('metrik gateway_outcome unknown tercatat',
        strpos(metrik($metricPath), 'outcome=unknown_') !== false);
    mode('success'); kirim($jarT, $HP);
    $otpT2 = lastOtp($HP); $row = challenge($conn, $HP);
    ck('retry sesudah timeout bisa (sent, count 2)',
        $row['status'] === 'sent' && (int)$row['send_count'] === 2);
    // --- reserved basi disapu unknown saat verifikasi (crash ditinggal)
    $conn->query("UPDATE member_otp_challenge SET status='reserved', reserved_at=" . (time() - 46) . ", finalized_at=0 WHERE nomor='$HP'");
    [$c, $h, $b] = verifikasi($jarT, $otpT2);
    $row = challenge($conn, $HP);
    ck('reserved basi >45s disapu unknown saat verifikasi, kode benar ditolak',
        strpos($b, MSG_GAGAL) !== false && $row['status'] === 'unknown'
        && $row['otp_hash'] === null);
    ck('metrik reserved_stale_swept tercatat',
        strpos(metrik($metricPath), 'event=reserved_stale_swept') !== false);
    // --- kedaluwarsa
    kirim($jarT, $HP); $otpExp = lastOtp($HP);
    $conn->query("UPDATE member_otp_challenge SET expires_at=" . (time() - 1) . " WHERE nomor='$HP'");
    [$c, $h, $b] = verifikasi($jarT, $otpExp);
    $row = challenge($conn, $HP);
    ck('kedaluwarsa: generik + expired + hash terhapus',
        strpos($b, MSG_GAGAL) !== false && $row['status'] === 'expired'
        && $row['otp_hash'] === null);
    // --- locked 5x
    resetChallenge($conn, $HP);
    $jarH = jarBaru(); getForm($jarH); kirim($jarH, $HP);
    $otp4 = lastOtp($HP);
    $jarI = jarBaru(); getForm($jarI); kirim($jarI, $HP);
    foreach ([$jarH, $jarI, $jarH, $jarI, $jarH] as $j) verifikasi($j, '222222');
    $row = challenge($conn, $HP);
    ck('5x salah lintas sesi: locked + attempts 5 + hash terhapus',
        $row['status'] === 'locked' && (int)$row['attempts'] === 5
        && $row['otp_hash'] === null);
    [$c, $h, $b] = verifikasi($jarH, $otp4);
    ck('kode benar sesudah locked tetap ditolak', strpos($b, MSG_GAGAL) !== false);
    // --- kuota 3/15m + reset jendela
    resetChallenge($conn, $HP);
    $jarQ = jarBaru(); getForm($jarQ);
    for ($i = 1; $i <= 3; $i++) { kirim($jarQ, $HP); lepasJeda($conn, $HP); }
    $row = challenge($conn, $HP); $hashQ = $row['otp_hash']; $h0 = hits();
    [$c, $h, $b] = kirim($jarQ, $HP);
    $row = challenge($conn, $HP);
    ck('kuota 3/15m habis: generik + nol hit + hash/count utuh',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0
        && $row['otp_hash'] === $hashQ && (int)$row['send_count'] === 3);
    $conn->query("UPDATE member_otp_challenge SET send_window_start=send_window_start-901 WHERE nomor='$HP'");
    $h0 = hits(); kirim($jarQ, $HP);
    $row = challenge($conn, $HP);
    ck('jendela kuota lewat: kirim lagi count reset 1',
        hits() === $h0 + 1 && (int)$row['send_count'] === 1);
    // --- kirim konkuren dari kosong tepat satu
    resetChallenge($conn, $HP); $h0 = hits();
    $jarJ = jarBaru(); getForm($jarJ);
    $jarK = jarBaru(); getForm($jarK);
    httpParalel([
        ['path' => '/member/login_otp.php', 'data' => withCsrf($jarJ, ['submit-otp' => '1', 'nomor' => $HP]), 'jar' => $jarJ],
        ['path' => '/member/login_otp.php', 'data' => withCsrf($jarK, ['submit-otp' => '1', 'nomor' => $HP]), 'jar' => $jarK],
    ]);
    $row = challenge($conn, $HP);
    ck('kirim konkuren dua sesi: tepat 1 hit + count 1 + sent',
        hits() === $h0 + 1 && (int)$row['send_count'] === 1 && $row['status'] === 'sent');
    // --- binding penerima
    resetChallenge($conn, $HP); resetChallenge($conn, $HP2);
    $jarP = jarBaru(); getForm($jarP); kirim($jarP, $HP);
    $otpP = lastOtp($HP);
    $jarR = jarBaru(); getForm($jarR); kirim($jarR, $HP2);
    [$c, $h, $b] = verifikasi($jarR, $otpP);
    $row2 = challenge($conn, $HP2);
    ck('binding penerima: kode nomor lain ditolak + attempts HP2 naik',
        strpos($b, MSG_GAGAL) !== false && (int)$row2['attempts'] === 1);
} elseif ($phase === 'index-auth') {
    // Env tanpa A50_SESSION_SAVE_PATH: sesi default seperti deployment
    // normal, login_otp -> index.php harus terautentikasi.
    mode('success'); resetChallenge($conn, $HP);
    $jar = jarBaru(); getForm($jar); kirim($jar, $HP);
    $otp = lastOtp($HP);
    [$c, $h, $b] = verifikasi($jar, $otp);
    ck('index-auth: verifikasi sukses redirect index', $c === 302);
    [$c, $h, $b] = http('GET', '/member/index.php', null, $jar);
    ck('index-auth: sesi terautentikasi di index (tanpa redirect login)',
        strpos($h, 'login') === false);
} elseif ($phase === 'prepare') {
    $label = $argv[2] ?? 'prepare';
    mode('success'); resetChallenge($conn, $HP);
    $jar = jarBaru(); getForm($jar); $h0 = hits();
    [$c, $h, $b] = kirim($jar, $HP);
    $otp = lastOtp($HP); $row = challenge($conn, $HP);
    ck("prepare[$label]: challenge sent aktif + epoch terisi + stub 1x",
        hits() === $h0 + 1 && $row && $row['status'] === 'sent'
        && preg_match('/^[0-9a-f]{64}$/', (string)$row['config_epoch']) && $otp !== '');
    simpanState($jar, $otp, (int)$row['generation']);
} elseif ($phase === 'verify-revoked' || $phase === 'verify-epoch') {
    $label = $argv[2] ?? $phase; $metricPath = $argv[3] ?? '';
    $s = muatState();
    ck("verify[$label]: state prepare tersedia", $s !== null);
    if ($s) {
        $jar = ['id' => $s['id'], 'csrf' => $s['csrf']];
        $sebelum = challenge($conn, $HP);
        [$c, $h, $b] = verifikasi($jar, $s['otp']);
        $row = challenge($conn, $HP);
        ck("verify[$label]: kode benar ditolak generik sesudah admisi/epoch berubah",
            $sebelum && $sebelum['status'] === 'sent'
            && strpos($b, MSG_GAGAL) !== false && strpos($h, 'index.php') === false);
        ck("verify[$label]: challenge diinvalidasi stale + hash terhapus",
            $row && $row['status'] === 'stale' && $row['otp_hash'] === null);
        $met = metrik($metricPath);
        ck("verify[$label]: metrik penolakan admisi/epoch tercatat",
            strpos($met, 'event=admission_denied_verify') !== false
            || strpos($met, 'outcome=epoch_changed') !== false);
        // sesudah stale, kode yang sama tetap tidak bisa dipakai
        [$c, $h, $b] = verifikasi($jar, $s['otp']);
        ck("verify[$label]: percobaan kedua tetap generik ditolak",
            strpos($b, MSG_GAGAL) !== false && strpos($h, 'index.php') === false);
    }
} elseif ($phase === 'schema-invalid') {
    mode('success'); resetChallenge($conn, $HP);
    $jar = jarBaru(); getForm($jar); kirim($jar, $HP);
    $otp = lastOtp($HP); $row = challenge($conn, $HP);
    ck('schema-invalid: challenge sent sebelum skema dirusak fixture',
        $row && $row['status'] === 'sent' && $otp !== '');
    $hash = $row['otp_hash']; $gen = $row['generation'];
    $conn->query("ALTER TABLE member_otp_challenge RENAME COLUMN reserved_at TO reserved_at_a51x");
    try {
        $h0 = hits();
        $jar2 = jarBaru(); getForm($jar2);
        [$c, $h, $b] = kirim($jar2, $HP);
        $row = challenge($conn, $HP);
        ck('skema invalid kirim: generik fail-closed + nol hit + baris utuh',
            strpos($b, MSG_KIRIM) !== false && hits() === $h0
            && $row['status'] === 'sent' && $row['otp_hash'] === $hash
            && (string)$row['generation'] === (string)$gen);
        [$c, $h, $b] = verifikasi($jar, $otp);
        $row = challenge($conn, $HP);
        ck('skema invalid verifikasi kode benar: generik + tanpa tulis DB (tetap sent)',
            strpos($b, MSG_GAGAL) !== false && strpos($h, 'index.php') === false
            && $row['status'] === 'sent' && $row['otp_hash'] === $hash
            && (int)$row['attempts'] === 0);
    } finally {
        $conn->query("ALTER TABLE member_otp_challenge RENAME COLUMN reserved_at_a51x TO reserved_at");
    }
    $cols = q1($conn, "SELECT COUNT(*) c FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='member_otp_challenge' AND COLUMN_NAME='reserved_at'");
    ck('skema dipulihkan sesudah uji invalid', (int)$cols['c'] === 1);
    [$c, $h, $b] = verifikasi($jar, $otp);
    ck('sesudah skema pulih kode yang sama diterima (tidak hancur saat fail-closed)',
        $c === 302 && strpos($h, 'index.php') !== false);
} elseif ($phase === 'schema-restore') {
    $x = q1($conn, "SELECT COUNT(*) c FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='member_otp_challenge' AND COLUMN_NAME='reserved_at_a51x'");
    if ((int)$x['c'] === 1) {
        $conn->query("ALTER TABLE member_otp_challenge RENAME COLUMN reserved_at_a51x TO reserved_at");
        echo "schema-restore: reserved_at dipulihkan\n";
    } else {
        echo "schema-restore: tidak ada yang perlu dipulihkan\n";
    }
} elseif ($phase === 'proxy-send') {
    mode('success'); resetChallenge($conn, $HP);
    @unlink('/tmp/a51-proxy-hits.log');
    $jar = jarBaru(); getForm($jar); $h0 = hits();
    [$c, $h, $b] = kirim($jar, $HP);
    $row = challenge($conn, $HP);
    ck('env proxy sintetis terpasang: kirim tetap ke stub terpaku (sent, stub 1x)',
        $row && $row['status'] === 'sent' && hits() === $h0 + 1);
    ck('env proxy sintetis: nol hit proxy (proxy curl dimatikan eksplisit)',
        proxyHits() === 0);
} elseif ($phase === 'pin-deny') {
    $label = $argv[2] ?? 'pin';
    mode('success'); resetChallenge($conn, $HP);
    $h0 = hits(); $p0 = proxyHits();
    $jar = jarBaru(); getForm($jar);
    [$c, $h, $b] = kirim($jar, $HP);
    ck("pin[$label]: generik fail-closed + nol hit stub/proxy + tanpa challenge",
        strpos($b, MSG_KIRIM) !== false && hits() === $h0 && proxyHits() === $p0
        && challenge($conn, $HP) === null);
} elseif ($phase === 'identity-replaced') {
    // Stub di port terpaku yang sama sudah di-restart runner dengan
    // rahasia berbeda (simulasi penggantian listener): bukti HMAC
    // identitas tidak cocok, POST tidak boleh terkirim.
    $metricPath = $argv[2] ?? '';
    mode('success'); resetChallenge($conn, $HP); $h0 = hits();
    $jar = jarBaru(); getForm($jar);
    [$c, $h, $b] = kirim($jar, $HP);
    $row = challenge($conn, $HP);
    ck('listener terganti di port terpaku (HMAC identitas salah): generik + nol POST + failed',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0
        && $row && $row['status'] === 'failed' && $row['otp_hash'] === null);
    ck('metrik identity_unproven tercatat',
        strpos(metrik($metricPath), 'outcome=failed_identity_unproven') !== false);
} elseif ($phase === 'rollback-copy') {
    $sql = (string)@file_get_contents('/tmp/a51-rollback.sql');
    $sqlTanpaKomentar = preg_replace('/^--.*$/m', '', $sql);
    ck('rollback.sql tanpa pernyataan DROP (di luar komentar)',
        $sql !== '' && stripos($sqlTanpaKomentar, 'DROP') === false);
    $conn->query("DROP TABLE IF EXISTS member_otp_challenge_a51rb");
    $conn->query("CREATE TABLE member_otp_challenge_a51rb LIKE member_otp_challenge");
    $now = time();
    foreach (['reserved', 'sent', 'unknown', 'stale', 'consumed'] as $i => $st) {
        $nomor = '628990000052' . $i;
        $hash = $st === 'consumed' ? 'NULL' : "'" . str_repeat('a', 64) . "'";
        $conn->query("INSERT INTO member_otp_challenge_a51rb
            (nomor, otp_hash, status, created_at, expires_at, attempts,
             last_sent_at, send_window_start, send_count, generation,
             config_epoch, reserved_at, finalized_at)
            VALUES ('$nomor', $hash, '$st', $now, $now, 0, $now, $now, 2, 3,
             '" . str_repeat('b', 64) . "', $now, $now)");
    }
    $pernyataan = preg_replace('/^--.*$/m', '', $sql);
    $pernyataan = str_replace('member_otp_challenge',
        'member_otp_challenge_a51rb', $pernyataan);
    foreach (array_filter(array_map('trim', explode(';', $pernyataan))) as $q) {
        if ($q !== '') $conn->query($q);
    }
    $r = q1($conn, "SELECT COUNT(*) total,
        SUM(status='failed' AND otp_hash IS NULL AND last_sent_at=0) ternormalisasi,
        SUM(status='consumed') consumed_utuh,
        SUM(send_count=2 AND generation=3) riwayat_utuh
        FROM member_otp_challenge_a51rb");
    ck('rollback salinan: reserved/sent/unknown/stale -> failed hash kosong',
        (int)$r['ternormalisasi'] === 4);
    ck('rollback salinan: baris + consumed + kuota/generasi dipertahankan (tanpa DROP)',
        (int)$r['total'] === 5 && (int)$r['consumed_utuh'] === 1
        && (int)$r['riwayat_utuh'] === 5);
    $cols = q1($conn, "SELECT COUNT(*) c FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='member_otp_challenge_a51rb'");
    ck('rollback salinan: kolom aditif tetap ada', (int)$cols['c'] === 13);
    $conn->query("DROP TABLE member_otp_challenge_a51rb");
    echo "info tabel salinan rollback dibuang sesudah uji; tabel asli tidak disentuh\n";
} elseif ($phase === 'cleanup') {
    bersihkanFixture($conn, $HP, $HP2, $HP3);
    echo "cleanup fixture selesai\n";
} elseif ($phase === 'final') {
    $metricPath = $argv[2] ?? '';
    bersihkanFixture($conn, $HP, $HP2, $HP3);
    $base = json_decode((string)@file_get_contents('/tmp/a51-baseline.json'), true) ?: [];
    $r = q1($conn, "SELECT COUNT(*) c FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL");
    ck('final 918/919/920 logged applied NULL 3/3', (int)$r['c'] === 3);
    $r = q1($conn, "SELECT (SELECT COUNT(*) FROM paylist_spent_claims) s, (SELECT COUNT(*) FROM paylist_receipt_claims) r, (SELECT COUNT(*) FROM otp) o");
    ck('final klaim nonfixture + otp legacy utuh sama baseline',
        (int)$r['s'] === (int)($base['s'] ?? -1) && (int)$r['r'] === (int)($base['r'] ?? -1)
        && (int)$r['o'] === (int)($base['o'] ?? -1));
    $r = q1($conn, "SELECT (SELECT COUNT(*) FROM pelanggan WHERE no_hp IN ('$HP','$HP2','$HP3'))
        + (SELECT COUNT(*) FROM member_otp_challenge WHERE nomor IN ('$HP','$HP2','$HP3'))
        + (SELECT COUNT(*) FROM report WHERE target IN ('$HP','$HP2','$HP3')) AS c");
    ck('final fixture bersih (pelanggan/challenge/report 0)', (int)$r['c'] === 0);
    $cols = q1($conn, "SELECT COUNT(*) c FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='member_otp_challenge'");
    ck('final tabel challenge asli utuh 13 kolom (rollback tidak DROP)', (int)$cols['c'] === 13);
    $met = metrik($metricPath);
    $events = [];
    foreach (explode("\n", trim($met)) as $line) {
        if (preg_match('/event=([a-z_]+)/', $line, $m)) $events[$m[1]] = true;
    }
    echo 'info metrik baris=' . ($met === '' ? 0 : count(explode("\n", trim($met))))
        . ' event=' . implode(',', array_keys($events)) . "\n";
    ck('final metrik tanpa nomor fixture utuh',
        strpos($met, $HP) === false && strpos($met, $HP2) === false
        && strpos($met, $HP3) === false);
    ck('final metrik memuat event inti audit51',
        isset($events['reserved'], $events['gateway_outcome'], $events['csrf_reject'],
            $events['admission_denied_verify'], $events['challenge_stale'],
            $events['finalize_conflict'], $events['reserved_stale_swept']));
} else {
    echo "fase tidak dikenal\n"; exit(2);
}
echo "HASIL fase $phase: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
