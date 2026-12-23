<?php
// Harness Audit50 OTP warganet staging. Jalankan di dalam container.
// Fase: setup | deny | main | isolated <dir> | cleanup-selftest <dir> | final
// Gateway WA hanya stub loopback 18097; kode OTP dibaca dari payload stub
// (seperti penerima), tidak pernah dicetak ke log harness.
ob_start();
require '/var/www/html/db_config.php';
$phase = $argv[1] ?? '';
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
function q1($conn, $sql) { $r = $conn->query($sql); return $r ? $r->fetch_assoc() : null; }
function mode($m) { file_put_contents('/tmp/a50-stub-mode', $m); }
function hits() { $f = '/tmp/a50-stub-hits.log'; return file_exists($f) ? count(file($f)) : 0; }
function lastOtp($phone) {
    $lines = @file('/tmp/a50-stub-hits.log') ?: [];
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

function jarBaru() { return ['id' => null]; }
function ambilCookie(&$jar, $headers) {
    if (preg_match_all('/^Set-Cookie: PHPSESSID=([^;]+);/mi', $headers, $m)) {
        $jar['id'] = end($m[1]);
    }
}
function http($method, $path, $data, &$jar) {
    $ch = curl_init('http://127.0.0.1' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    if (!empty($jar['id'])) curl_setopt($ch, CURLOPT_HTTPHEADER, ['Cookie: PHPSESSID=' . $jar['id']]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $h = substr((string)$raw, 0, $hs); $b = substr((string)$raw, $hs);
    ambilCookie($jar, $h);
    return [$code, $h, $b];
}
// Dua request benar-benar paralel (curl_multi), jar terpisah.
function httpParalel($reqs) {
    $mh = curl_multi_init(); $handles = [];
    foreach ($reqs as $i => $r) {
        $ch = curl_init('http://127.0.0.1' . $r['path']);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $r['data']]);
        if (!empty($r['jar']['id'])) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Cookie: PHPSESSID=' . $r['jar']['id']]);
        }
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
        ambilCookie($reqs[$i]['jar'], $h);
        $out[$i] = [$code, $h, $b, $reqs[$i]['jar']];
        curl_multi_remove_handle($mh, $ch); curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}

$HP = '6289900000501'; $HP2 = '6289900000502'; $HP3 = '6289900000503';
$HPX = '6289900000599'; // tidak terdaftar
$trackedSessions = [];
$cleanupFixture = false;
register_shutdown_function(function () use (&$trackedSessions, &$cleanupFixture, $conn, $HP, $HP2, $HP3) {
    foreach ($trackedSessions as $f) { @unlink($f); }
    if ($cleanupFixture) {
        $conn->query("DELETE FROM member_otp_challenge WHERE nomor IN ('$HP','$HP2','$HP3')");
        $conn->query("DELETE FROM report WHERE target IN ('$HP','$HP2','$HP3')");
        $conn->query("DELETE FROM pelanggan WHERE no_hp IN ('$HP','$HP2','$HP3')");
    }
});
function challenge($conn, $hp) {
    return q1($conn, "SELECT * FROM member_otp_challenge WHERE nomor='$hp'");
}
function resetChallenge($conn, $hp) {
    $conn->query("DELETE FROM member_otp_challenge WHERE nomor='$hp'");
}
function lepasJeda($conn, $hp) {
    $conn->query("UPDATE member_otp_challenge SET last_sent_at = last_sent_at - 61 WHERE nomor='$hp'");
}

if ($phase === 'setup') {
    resetChallenge($conn, $HP); resetChallenge($conn, $HP2); resetChallenge($conn, $HP3);
    $conn->query("DELETE FROM pelanggan WHERE no_hp IN ('$HP','$HP2','$HP3')");
    foreach ([[$HP, 'a50fixture'], [$HP2, 'a50fixture2'], [$HP3, 'a50fixture3']] as $f) {
        $conn->query("INSERT INTO pelanggan (nama_pelanggan, username, layanan, email, no_hp, tagihan, tanggal_pemasangan, password, status_pembayaran, router, masa_aktif, poin)
          VALUES ('A50 Fixture','{$f[1]}','New Family 7Mbps','a50@example.invalid','{$f[0]}',100000,'2026-12-13','x','UNPAID','A50-NONE',0,0)");
    }
    $c = q1($conn, "SELECT COUNT(*) c FROM pelanggan WHERE no_hp IN ('$HP','$HP2','$HP3')");
    ck('setup fixture 3 pelanggan', (int)$c['c'] === 3);
    $r = q1($conn, "SELECT COUNT(*) c FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL");
    ck('setup 918/919/920 logged applied NULL 3/3', (int)$r['c'] === 3);
    $r = q1($conn, "SELECT (SELECT COUNT(*) FROM paylist_spent_claims) s, (SELECT COUNT(*) FROM paylist_receipt_claims) r, (SELECT COUNT(*) FROM otp) o");
    echo "setup klaim spent={$r['s']} receipt={$r['r']} otp-legacy={$r['o']}\n";
    file_put_contents('/tmp/a50-baseline.json', json_encode($r));
    @unlink('/tmp/a50-stub-hits.log'); mode('success');
} elseif ($phase === 'deny') {
    // Env gateway absen ATAU menunjuk live: kirim harus fail-closed.
    $label = $argv[2] ?? 'deny';
    mode('success'); $h0 = hits();
    resetChallenge($conn, $HP);
    $jar = jarBaru();
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jar);
    $row = challenge($conn, $HP);
    ck("deny[$label]: respons generik", strpos($b, MSG_KIRIM) !== false);
    ck("deny[$label]: nol hit stub (tanpa kirim live)", hits() === $h0);
    ck("deny[$label]: tidak ada challenge aktif", $row === null || $row['status'] !== 'active');
} elseif ($phase === 'main') {
    $cleanupFixture = true;
    mode('success');
    // --- GET + nomor tak terdaftar / di luar allowlist: generik, nol hit
    $jar = jarBaru();
    [$c, $h, $b] = http('GET', '/member/login_otp.php', null, $jar);
    ck('GET login_otp 200 + form nomor/OTP/2 tombol',
        $c === 200 && strpos($b, 'name="nomor"') !== false && strpos($b, 'name="otp"') !== false
        && strpos($b, 'name="submit-otp"') !== false && strpos($b, 'name="submit-login"') !== false);
    ck('cookie sesi HttpOnly', stripos($h, 'httponly') !== false);
    $h0 = hits();
    [$c, $h, $bX] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HPX], $jar);
    ck('nomor tak terdaftar: generik + nol hit + tanpa challenge',
        strpos($bX, MSG_KIRIM) !== false && hits() === $h0 && challenge($conn, $HPX) === null);
    $jar3 = jarBaru(); http('GET', '/member/login_otp.php', null, $jar3);
    [$c, $h, $b3] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP3], $jar3);
    ck('terdaftar di luar allowlist fixture: generik + nol hit + tanpa challenge',
        strpos($b3, MSG_KIRIM) !== false && hits() === $h0 && challenge($conn, $HP3) === null);

    // --- kirim sukses: hash saja, generik sama persis, regen sesi pending
    resetChallenge($conn, $HP);
    $jarA = jarBaru(); http('GET', '/member/login_otp.php', null, $jarA);
    $idSebelum = $jarA['id']; $h0 = hits();
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarA);
    $otp = lastOtp($HP); $row = challenge($conn, $HP);
    ck('kirim sukses: stub tepat 1x + respons generik identik nomor tak terdaftar',
        hits() === $h0 + 1 && strpos($b, MSG_KIRIM) !== false);
    ck('kirim sukses: sesi diregenerasi saat pending diikat',
        $jarA['id'] !== null && $jarA['id'] !== $idSebelum);
    ck('challenge aktif: hash 64 hex, bukan kode plaintext, attempts 0, send_count 1',
        $row && $row['status'] === 'active' && preg_match('/^[0-9a-f]{64}$/', (string)$row['otp_hash'])
        && $row['otp_hash'] !== $otp && (int)$row['attempts'] === 0 && (int)$row['send_count'] === 1);
    ck('kode tidak ada di respons', $otp !== '' && strpos($b, $otp) === false);
    $rep = q1($conn, "SELECT COUNT(*) c FROM report WHERE target='$HP' AND message LIKE '%$otp%'");
    ck('kode tidak ada di report', (int)$rep['c'] === 0);
    $hashAwal = $row['otp_hash'];

    // --- jeda 60 detik lintas sesi
    $jarB = jarBaru(); http('GET', '/member/login_otp.php', null, $jarB);
    $h0 = hits();
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarB);
    $row = challenge($conn, $HP);
    ck('jeda 60s sesi lain: generik + nol hit + hash/count utuh',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0
        && $row['otp_hash'] === $hashAwal && (int)$row['send_count'] === 1);

    // --- attempts global lintas sesi
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => '000000'], $jarA);
    ck('salah sesi A: generik gagal', strpos($b, MSG_GAGAL) !== false && strpos($h, 'index.php') === false);
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => '111111'], $jarB);
    $row = challenge($conn, $HP);
    ck('attempts persisten global: 2 dari dua sesi', (int)$row['attempts'] === 2 && $row['status'] === 'active');

    // --- INTI P1: dua sesi konkuren konsumsi kode sama, tepat satu sukses
    $idA = $jarA['id']; $idB = $jarB['id'];
    $res = httpParalel([
        ['path' => '/member/login_otp.php', 'data' => ['submit-login' => '1', 'otp' => $otp], 'jar' => $jarA],
        ['path' => '/member/login_otp.php', 'data' => ['submit-login' => '1', 'otp' => $otp], 'jar' => $jarB],
    ]);
    $sukses = 0; $gagalGenerik = 0; $pemenang = null;
    foreach ($res as $i => $r) {
        if ($r[0] === 302 && strpos($r[1], 'index.php') !== false) { $sukses++; $pemenang = $r[3]; }
        if ($r[0] === 200 && strpos($r[2], MSG_GAGAL) !== false) { $gagalGenerik++; }
    }
    $row = challenge($conn, $HP);
    ck('konkuren konsumsi kode sama: tepat satu sukses, satu generik',
        $sukses === 1 && $gagalGenerik === 1);
    ck('konsumsi atomik: status consumed + hash terhapus',
        $row['status'] === 'consumed' && $row['otp_hash'] === null);
    ck('sesi pemenang diregenerasi', $pemenang !== null
        && $pemenang['id'] !== $idA && $pemenang['id'] !== $idB);
    $jarWin = $pemenang;
    [$c, $h, $b] = http('GET', '/member/index.php', null, $jarWin);
    ck('sesi pemenang terautentikasi di index (tanpa redirect login)',
        strpos($h, 'login') === false);
    // pakai ulang kode sama dari sesi pending lain
    $jarC = jarBaru(); http('GET', '/member/login_otp.php', null, $jarC);
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarC); // jeda, pending terikat
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otp], $jarC);
    ck('pakai ulang sesudah konsumsi: generik ditolak',
        strpos($b, MSG_GAGAL) !== false && strpos($h, 'index.php') === false);

    // --- resend sesudah jeda: kode lama mati, kode baru hidup
    lepasJeda($conn, $HP); $h0 = hits();
    $jarD = jarBaru(); http('GET', '/member/login_otp.php', null, $jarD);
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarD);
    $otp2 = lastOtp($HP); $row = challenge($conn, $HP);
    ck('resend sesudah jeda: stub 1x, hash berganti, attempts reset, count 2',
        hits() === $h0 + 1 && $otp2 !== '' && $otp2 !== $otp
        && $row['otp_hash'] !== $hashAwal && (int)$row['attempts'] === 0 && (int)$row['send_count'] === 2);
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otp], $jarD);
    $row = challenge($conn, $HP);
    ck('kode lama sesudah resend: generik + attempts 1',
        strpos($b, MSG_GAGAL) !== false && (int)$row['attempts'] === 1);

    // --- resend vs verify konkuren (kode2): invarian, bukan urutan
    lepasJeda($conn, $HP); $h0 = hits();
    $jarE = jarBaru(); http('GET', '/member/login_otp.php', null, $jarE);
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarE); // jeda, pending
    $jarF = jarBaru(); http('GET', '/member/login_otp.php', null, $jarF);
    $res = httpParalel([
        ['path' => '/member/login_otp.php', 'data' => ['submit-login' => '1', 'otp' => $otp2], 'jar' => $jarE],
        ['path' => '/member/login_otp.php', 'data' => ['submit-otp' => '1', 'nomor' => $HP], 'jar' => $jarF],
    ]);
    $jarE = $res[0][3]; $jarF = $res[1][3]; // cookie hasil regenerasi paralel
    $verifySukses = ($res[0][0] === 302);
    $otp3 = lastOtp($HP); $row = challenge($conn, $HP);
    ck('resend vs verify konkuren: resend tepat 1 hit, kode baru beda',
        hits() === $h0 + 1 && $otp3 !== '' && $otp3 !== $otp2);
    ck('resend vs verify konkuren: state akhir aktif dgn challenge baru',
        $row['status'] === 'active' && $row['otp_hash'] !== null);
    // kode lama tidak bisa sukses lagi apa pun urutannya
    $jarG = jarBaru(); http('GET', '/member/login_otp.php', null, $jarG);
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarG);
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otp2], $jarG);
    ck('resend vs verify: kode lama sesudahnya selalu ditolak (sukses maks 1x)',
        strpos($h, 'index.php') === false && strpos($b, MSG_GAGAL) !== false);
    echo 'info resend-vs-verify: verify ' . ($verifySukses ? 'menang duluan' : 'kalah dari resend') . "\n";

    // --- kedaluwarsa
    $conn->query("UPDATE member_otp_challenge SET expires_at = " . (time() - 1) . " WHERE nomor='$HP'");
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otp3], $jarF);
    $row = challenge($conn, $HP);
    ck('kedaluwarsa: generik sama + status expired + hash terhapus',
        strpos($b, MSG_GAGAL) !== false && $row['status'] === 'expired' && $row['otp_hash'] === null);

    // --- attempts habis lintas sesi mengunci challenge
    resetChallenge($conn, $HP);
    $jarH = jarBaru(); http('GET', '/member/login_otp.php', null, $jarH);
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarH);
    $otp4 = lastOtp($HP);
    $jarI = jarBaru(); http('GET', '/member/login_otp.php', null, $jarI);
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarI);
    foreach ([$jarH, $jarI, $jarH, $jarI, $jarH] as $j) {
        http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => '222222'], $j);
    }
    $row = challenge($conn, $HP);
    ck('5x salah lintas sesi: locked + attempts 5 + hash terhapus',
        $row['status'] === 'locked' && (int)$row['attempts'] === 5 && $row['otp_hash'] === null);
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otp4], $jarH);
    ck('kode benar sesudah locked: tetap generik ditolak',
        strpos($b, MSG_GAGAL) !== false && strpos($h, 'index.php') === false);

    // --- kuota kirim persisten 3/15 menit + reset jendela
    resetChallenge($conn, $HP);
    $jarQ = jarBaru(); http('GET', '/member/login_otp.php', null, $jarQ);
    for ($i = 1; $i <= 3; $i++) {
        http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarQ);
        lepasJeda($conn, $HP);
    }
    $row = challenge($conn, $HP); $hashQ = $row['otp_hash']; $h0 = hits();
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarQ);
    $row = challenge($conn, $HP);
    ck('kuota 3/15m habis: generik + nol hit + hash/count utuh',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0
        && $row['otp_hash'] === $hashQ && (int)$row['send_count'] === 3);
    $conn->query("UPDATE member_otp_challenge SET send_window_start = send_window_start - 901 WHERE nomor='$HP'");
    $h0 = hits();
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarQ);
    $row = challenge($conn, $HP);
    ck('jendela kuota lewat: kirim lagi, count reset ke 1',
        hits() === $h0 + 1 && (int)$row['send_count'] === 1);

    // --- kirim konkuren dari kosong: tepat satu hit (jeda atomik)
    resetChallenge($conn, $HP); $h0 = hits();
    $jarJ = jarBaru(); http('GET', '/member/login_otp.php', null, $jarJ);
    $jarK = jarBaru(); http('GET', '/member/login_otp.php', null, $jarK);
    httpParalel([
        ['path' => '/member/login_otp.php', 'data' => ['submit-otp' => '1', 'nomor' => $HP], 'jar' => $jarJ],
        ['path' => '/member/login_otp.php', 'data' => ['submit-otp' => '1', 'nomor' => $HP], 'jar' => $jarK],
    ]);
    $row = challenge($conn, $HP);
    ck('kirim konkuren dua sesi: tepat 1 hit + send_count 1',
        hits() === $h0 + 1 && (int)$row['send_count'] === 1 && $row['status'] === 'active');

    // --- kuota konkuren di batas: count 2 -> tepat satu lolos ke 3
    $conn->query("UPDATE member_otp_challenge SET send_count=2, last_sent_at=last_sent_at-61 WHERE nomor='$HP'");
    $h0 = hits();
    $jarL = jarBaru(); http('GET', '/member/login_otp.php', null, $jarL);
    $jarM = jarBaru(); http('GET', '/member/login_otp.php', null, $jarM);
    httpParalel([
        ['path' => '/member/login_otp.php', 'data' => ['submit-otp' => '1', 'nomor' => $HP], 'jar' => $jarL],
        ['path' => '/member/login_otp.php', 'data' => ['submit-otp' => '1', 'nomor' => $HP], 'jar' => $jarM],
    ]);
    $row = challenge($conn, $HP);
    ck('kuota konkuren di batas: tepat 1 hit + count tepat 3',
        hits() === $h0 + 1 && (int)$row['send_count'] === 3);

    // --- gateway gagal 500: generik, challenge batal, retry langsung bisa
    resetChallenge($conn, $HP); mode('fail500'); $h0 = hits();
    $jarN = jarBaru(); http('GET', '/member/login_otp.php', null, $jarN);
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarN);
    $otpGagal = lastOtp($HP); $row = challenge($conn, $HP);
    ck('gateway 500: generik identik + stub 1x + challenge failed/hash kosong',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0 + 1
        && $row['status'] === 'failed' && $row['otp_hash'] === null);
    ck('gateway 500: kode tidak bocor di respons', $otpGagal !== '' && strpos($b, $otpGagal) === false);
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otpGagal], $jarN);
    ck('kode dari kiriman gagal: tidak bisa dipakai', strpos($b, MSG_GAGAL) !== false);
    mode('success'); $h0 = hits();
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarN);
    $otp5 = lastOtp($HP); $row = challenge($conn, $HP);
    ck('retry sesudah gateway gagal: langsung bisa, kuota tetap terhitung (count 2)',
        hits() === $h0 + 1 && $row['status'] === 'active' && (int)$row['send_count'] === 2);

    // --- identitas stub salah: nol POST, challenge batal
    resetChallenge($conn, $HP); mode('identitybad'); $h0 = hits();
    $jarO = jarBaru(); http('GET', '/member/login_otp.php', null, $jarO);
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarO);
    $row = challenge($conn, $HP);
    ck('identitas stub salah: generik + nol POST + challenge failed',
        strpos($b, MSG_KIRIM) !== false && hits() === $h0 && $row['status'] === 'failed');
    mode('success');

    // --- binding penerima: kode HP tidak berlaku untuk pending HP2
    resetChallenge($conn, $HP); resetChallenge($conn, $HP2);
    $jarP = jarBaru(); http('GET', '/member/login_otp.php', null, $jarP);
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarP);
    $otpP = lastOtp($HP);
    $jarR = jarBaru(); http('GET', '/member/login_otp.php', null, $jarR);
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP2], $jarR);
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otpP], $jarR);
    $row2 = challenge($conn, $HP2);
    ck('binding penerima: kode nomor lain generik ditolak + attempts HP2 naik',
        strpos($b, MSG_GAGAL) !== false && (int)$row2['attempts'] === 1);
} elseif ($phase === 'isolated') {
    // P2: sesi fixture di direktori terisolasi, berkas 600 milik www-data.
    $dir = $argv[2] ?? '';
    ck('direktori sesi terisolasi ada + mode 700',
        is_dir($dir) && (fileperms($dir) & 0777) === 0700);
    $cleanupFixture = true;
    $conn->query("DELETE FROM pelanggan WHERE no_hp='$HP'");
    $conn->query("INSERT INTO pelanggan (nama_pelanggan, username, layanan, email, no_hp, tagihan, tanggal_pemasangan, password, status_pembayaran, router, masa_aktif, poin) VALUES ('A50 Fixture','a50fixture','New Family 7Mbps','a50@example.invalid','$HP',100000,'2026-12-13','x','UNPAID','A50-NONE',0,0)");
    mode('success'); resetChallenge($conn, $HP);
    $jarS = jarBaru(); http('GET', '/member/login_otp.php', null, $jarS);
    http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jarS);
    $otp = lastOtp($HP);
    $sf = $dir . '/sess_' . $jarS['id'];
    ck('berkas sesi Apache di direktori terisolasi, mode 600, milik www-data',
        file_exists($sf) && (fileperms($sf) & 0777) === 0600
        && posix_getpwuid(fileowner($sf))['name'] === 'www-data');
    // sesi preset harness (pending) dibuat di direktori yang sama
    $id = 'a50' . bin2hex(random_bytes(8));
    session_save_path($dir); session_id($id); session_start();
    $_SESSION['otp_pending_nomor'] = $HP;
    session_write_close();
    $pf = $dir . '/sess_' . $id;
    @chown($pf, 'www-data'); @chmod($pf, 0600);
    $trackedSessions[] = $pf;
    ck('sesi preset harness mode 600 (bukan 666) milik www-data',
        file_exists($pf) && (fileperms($pf) & 0777) === 0600
        && posix_getpwuid(fileowner($pf))['name'] === 'www-data');
    $jarT = ['id' => $id];
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otp], $jarT);
    ck('sesi preset terisolasi terbaca Apache: login sukses redirect',
        $c === 302 && strpos($h, 'index.php') !== false);
    ck('sesi lama preset terhapus sesudah regenerasi', !file_exists($pf));
    $nf = $dir . '/sess_' . $jarT['id'];
    $isi = file_exists($nf) ? (string)file_get_contents($nf) : '';
    ck('berkas sesi hasil regenerasi di direktori terisolasi mode 600 + berisi nomor_whatsapp',
        file_exists($nf) && (fileperms($nf) & 0777) === 0600
        && strpos($isi, 'nomor_whatsapp') !== false);
    $trackedSessions[] = $nf; $trackedSessions[] = $sf;
} elseif ($phase === 'cleanup-selftest') {
    $dir = $argv[2] ?? '';
    $id = 'a50' . bin2hex(random_bytes(8));
    session_save_path($dir); session_id($id); session_start();
    $_SESSION['otp_pending_nomor'] = $HP;
    session_write_close();
    $pf = $dir . '/sess_' . $id;
    @chown($pf, 'www-data'); @chmod($pf, 0600);
    $trackedSessions[] = $pf;
    echo "selftest berkas sesi dibuat: $pf mode " . decoct(fileperms($pf) & 0777) . "\n";
    echo "selftest sengaja gagal untuk membuktikan cleanup shutdown\n";
    exit(1);
} elseif ($phase === 'final') {
    $base = json_decode((string)@file_get_contents('/tmp/a50-baseline.json'), true) ?: [];
    $r = q1($conn, "SELECT COUNT(*) c FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL");
    ck('final 918/919/920 logged applied NULL 3/3', (int)$r['c'] === 3);
    $r = q1($conn, "SELECT (SELECT COUNT(*) FROM paylist_spent_claims) s, (SELECT COUNT(*) FROM paylist_receipt_claims) r, (SELECT COUNT(*) FROM otp) o");
    ck('final klaim nonfixture + otp legacy utuh (spent/receipt/otp sama baseline)',
        (int)$r['s'] === (int)($base['s'] ?? -1) && (int)$r['r'] === (int)($base['r'] ?? -1)
        && (int)$r['o'] === (int)($base['o'] ?? -1));
    $r = q1($conn, "SELECT (SELECT COUNT(*) FROM pelanggan WHERE no_hp IN ('$HP','$HP2','$HP3'))
        + (SELECT COUNT(*) FROM member_otp_challenge WHERE nomor IN ('$HP','$HP2','$HP3'))
        + (SELECT COUNT(*) FROM report WHERE target IN ('$HP','$HP2','$HP3')) AS c");
    ck('final fixture bersih (pelanggan/challenge/report 0)', (int)$r['c'] === 0);
} else {
    echo "fase tidak dikenal\n"; exit(2);
}
echo "HASIL fase $phase: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
