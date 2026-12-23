<?php
// Harness fixture sintetis Audit49 WG staging. Jalankan di dalam container.
// HTTP ke 127.0.0.1:80 (Apache staging), gateway WA = stub loopback 18098.
ob_start(); // sesi fixture harus bisa dibuat sesudah echo PASS
require '/var/www/html/db_config.php';
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
function q1($conn, $sql) { $r = $conn->query($sql); return $r ? $r->fetch_assoc() : null; }
function mode($m) { file_put_contents('/tmp/a49-stub-mode', $m); }
function hits() { $f = '/tmp/a49-stub-hits.log'; return file_exists($f) ? count(file($f)) : 0; }
function http($method, $path, $data = null, $cookie = null, $headers = []) {
    $ch = curl_init('http://127.0.0.1' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    $h = $headers;
    if ($cookie) $h[] = 'Cookie: ' . $cookie;
    if ($h) curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [$code, substr((string)$raw, 0, $hs), substr((string)$raw, $hs)];
}
function sessionCookie($vars) {
    $id = 'a49' . bin2hex(random_bytes(8));
    session_id($id); session_start();
    foreach ($vars as $k => $v) $_SESSION[$k] = $v;
    session_write_close();
    $sf = (session_save_path() ?: '/tmp') . '/sess_' . $id;
    if (file_exists($sf)) { @chown($sf, 'www-data'); @chmod($sf, 0666); }
    return 'PHPSESSID=' . $id;
}

$HP = '6289900000491'; $HP2 = '6289900000492';
// bersih sisa fixture lama
$conn->query("DELETE FROM otp WHERE nomor IN ('$HP','$HP2')");
$conn->query("DELETE FROM report WHERE target IN ('$HP','$HP2')");
$conn->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A49-%'");
$conn->query("DELETE FROM payment WHERE idtrx LIKE 'A49-%'");
$conn->query("DELETE FROM task WHERE nama_pelanggan='A49 Fixture'");
$conn->query("DELETE FROM pelanggan WHERE no_hp IN ('$HP','$HP2')");
@unlink('/tmp/a49-stub-hits.log');

$conn->query("INSERT INTO pelanggan (nama_pelanggan, username, layanan, email, no_hp, tagihan, tanggal_pemasangan, password, status_pembayaran, router, masa_aktif, poin)
  VALUES ('A49 Fixture','a49fixture','New Family 7Mbps','a49@example.invalid','$HP',100000,'2026-12-13','x','UNPAID','A49-NONE',0,0)");
$pid = (int)$conn->insert_id;
$conn->query("INSERT INTO pelanggan (nama_pelanggan, username, layanan, email, no_hp, tagihan, tanggal_pemasangan, password, status_pembayaran, router, masa_aktif, poin)
  VALUES ('A49 Fixture2','a49fixture2','New Family 7Mbps','a49b@example.invalid','$HP2',100000,'2026-12-13','x','UNPAID','A49-NONE',0,0)");
$pid2 = (int)$conn->insert_id;
ck('fixture pelanggan dibuat', $pid > 0 && $pid2 > 0);
$admin = sessionCookie(['username' => 'a49-admin-fixture']);

function buatTask($conn, $pid, $new) {
    $conn->query("INSERT INTO task (id_pelanggan, layananNow, layananNew, password, note, nama_pelanggan, tipe)
      VALUES ('$pid','New Family 7Mbps','$new','x','','A49 Fixture','Service change')");
    return (int)$conn->insert_id;
}

// --- servicechange: tanpa sesi fail-closed
$t = buatTask($conn, $pid, 'New Family 13Mbps');
[$c, $h, $b] = http('GET', "/task/servicechange.php?id=$t&id_pelanggan=$pid&layanan=" . urlencode('New Family 13Mbps'));
$row = q1($conn, "SELECT layanan FROM pelanggan WHERE id_pelanggan=$pid");
ck('servicechange tanpa sesi redirect login + state utuh', $c === 302 && strpos($h, 'login.php') !== false && $row['layanan'] === 'New Family 7Mbps');

// --- gateway fail500: commit tetap, report FAILED
mode('fail500'); $h0 = hits();
[$c, $h, $b] = http('GET', "/task/servicechange.php?id=$t&id_pelanggan=$pid&layanan=" . urlencode('New Family 13Mbps'), null, $admin);
$row = q1($conn, "SELECT layanan, tagihan FROM pelanggan WHERE id_pelanggan=$pid");
$task = q1($conn, "SELECT note FROM task WHERE id=$t");
$rep = q1($conn, "SELECT status FROM report WHERE target='$HP' ORDER BY id DESC LIMIT 1");
ck('servicechange gateway 500: layanan tercommit', $row['layanan'] === 'New Family 13Mbps' && (int)$row['tagihan'] === 150000);
ck('servicechange gateway 500: task Approved + redirect sukses', $task['note'] === 'Approved' && $c === 302);
ck('servicechange gateway 500: report FAILED tercatat', $rep && strpos($rep['status'], 'FAILED') === 0);
ck('servicechange gateway 500: stub kena 1x', hits() === $h0 + 1);

// --- retry task sama: idempoten, tanpa kirim ulang
$h0 = hits();
http('GET', "/task/servicechange.php?id=$t&id_pelanggan=$pid&layanan=" . urlencode('New Family 20Mbps'), null, $admin);
$row = q1($conn, "SELECT layanan FROM pelanggan WHERE id_pelanggan=$pid");
ck('servicechange retry Approved: state tidak berubah + tanpa kirim ulang', $row['layanan'] === 'New Family 13Mbps' && hits() === $h0);

// --- malformed
$t2 = buatTask($conn, $pid, 'New Family 20Mbps');
mode('malformed');
http('GET', "/task/servicechange.php?id=$t2&id_pelanggan=$pid&layanan=" . urlencode('New Family 20Mbps'), null, $admin);
$row = q1($conn, "SELECT layanan FROM pelanggan WHERE id_pelanggan=$pid");
$rep = q1($conn, "SELECT status FROM report WHERE target='$HP' ORDER BY id DESC LIMIT 1");
ck('servicechange malformed: commit tetap + report FAILED malformed', $row['layanan'] === 'New Family 20Mbps' && $rep['status'] === 'FAILED: malformed');

// --- timeout (stub tidur 12 dtk, curl timeout 10)
$t3 = buatTask($conn, $pid, 'New Family 25Mbps');
mode('timeout'); $mulai = time();
http('GET', "/task/servicechange.php?id=$t3&id_pelanggan=$pid&layanan=" . urlencode('New Family 25Mbps'), null, $admin);
$dur = time() - $mulai;
$row = q1($conn, "SELECT layanan FROM pelanggan WHERE id_pelanggan=$pid");
$rep = q1($conn, "SELECT status FROM report WHERE target='$HP' ORDER BY id DESC LIMIT 1");
ck('servicechange timeout: commit tetap, durasi terbatas (' . $dur . 's)', $row['layanan'] === 'New Family 25Mbps' && $dur >= 9 && $dur <= 20);
ck('servicechange timeout: report FAILED curl', $rep && strpos($rep['status'], 'FAILED') === 0);

// --- gateway sukses: commit + report terkirim + stub 1x
$t5 = buatTask($conn, $pid, 'New Family 7Mbps');
mode('success'); $h0 = hits();
[$c, $h, $b] = http('GET', "/task/servicechange.php?id=$t5&id_pelanggan=$pid&layanan=" . urlencode('New Family 7Mbps'), null, $admin);
$row = q1($conn, "SELECT layanan FROM pelanggan WHERE id_pelanggan=$pid");
$rep = q1($conn, "SELECT status FROM report WHERE target='$HP' ORDER BY id DESC LIMIT 1");
ck('servicechange gateway sukses: commit + redirect + report sent + stub 1x',
   $row['layanan'] === 'New Family 7Mbps' && $c === 302 && $rep['status'] === 'sent' && hits() === $h0 + 1);

// --- layanan tidak ada: state utuh
$t4 = buatTask($conn, $pid, 'A49-TidakAda');
mode('success'); $h0 = hits();
[$c, $h, $b] = http('GET', "/task/servicechange.php?id=$t4&id_pelanggan=$pid&layanan=A49-TidakAda", null, $admin);
$row = q1($conn, "SELECT layanan FROM pelanggan WHERE id_pelanggan=$pid");
ck('servicechange layanan tidak ada: state utuh + tanpa kirim', $row['layanan'] === 'New Family 7Mbps' && hits() === $h0);

// --- endpoint terhapus fail-closed 404
foreach (['/cust/save.php','/finance/bill_wa.php','/finance/bill_addproforma+wa.php','/hotspot-review.rsc'] as $p) {
    [$c] = http('GET', $p, null, $admin);
    ck("endpoint terhapus $p => 404", $c === 404);
}
foreach (['/cron/wa_isolir.php','/cron/wa-paid.php','/cron/wa-unpaid.php','/cron/status-fonnte.php'] as $p) {
    [$c] = http('GET', $p, null, $admin);
    ck("endpoint terhapus $p => 401 fail-closed cron/.htaccess", $c === 401);
}
[$c, $h, $b] = http('GET', '/cust/in.php', null, $admin);
ck('cust/in.php staging tetap 410 (Audit39)', $c === 410);
[$c, $h, $b] = http('GET', '/finance/in.php', null, $admin);
ck('finance/in.php staging tetap 410 (Audit39)', $c === 410);

// --- OTP
mode('success');
$jar = sessionCookie([]);
[$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jar);
$otpRow = q1($conn, "SELECT otp, waktu FROM otp WHERE nomor='$HP'");
$otp = $otpRow ? (string)$otpRow['otp'] : '';
ck('OTP minta: baris otp ada', $otp !== '');
ck('OTP minta: kode tidak ada di respons', $otp !== '' && strpos($b, $otp) === false);
$repOtp = q1($conn, "SELECT COUNT(*) c FROM report WHERE target='$HP' AND message LIKE '%$otp%'");
ck('OTP minta: kode tidak ada di report', (int)$repOtp['c'] === 0);
// sesi pending bukan sesi login: submit-login salah 5x -> batal
for ($i = 1; $i <= 5; $i++) {
    [$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => '00000'], $jar);
}
$otpRow = q1($conn, "SELECT otp FROM otp WHERE nomor='$HP'");
ck('OTP 5x salah: OTP dibatalkan (rate limit)', $otpRow === null);
// binding: OTP nomor HP tidak bisa dipakai sesi pending HP2
$conn->query("DELETE FROM otp WHERE nomor IN ('$HP','$HP2')");
$jar2 = sessionCookie([]);
http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jar2);
$otpA = (string)q1($conn, "SELECT otp FROM otp WHERE nomor='$HP'")['otp'];
$jar3 = sessionCookie([]);
http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP2], $jar3);
[$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otpA], $jar3);
ck('OTP binding penerima: kode nomor lain ditolak', strpos($h, 'index.php') === false);
// expiry
$conn->query("UPDATE otp SET waktu = " . (time() - 301) . " WHERE nomor='$HP'");
[$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otpA], $jar2);
$otpRow = q1($conn, "SELECT otp FROM otp WHERE nomor='$HP'");
ck('OTP kedaluwarsa >300s ditolak + baris dihapus', strpos($h, 'index.php') === false && $otpRow === null);
// sukses + sekali pakai
$conn->query("DELETE FROM otp WHERE nomor='$HP'");
$jar4 = sessionCookie([]);
http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jar4);
$otpB = (string)q1($conn, "SELECT otp FROM otp WHERE nomor='$HP'")['otp'];
[$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otpB], $jar4);
ck('OTP benar: redirect index', $c === 302 && strpos($h, 'index.php') !== false);
$otpRow = q1($conn, "SELECT otp FROM otp WHERE nomor='$HP'");
ck('OTP sekali pakai: baris terhapus sesudah sukses', $otpRow === null);
$jar5 = sessionCookie(['otp_pending_nomor' => $HP]);
[$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-login' => '1', 'otp' => $otpB], $jar5);
ck('OTP pakai ulang ditolak', strpos($h, 'index.php') === false);
// OTP gateway gagal (500): pesan gagal, kode tidak di respons
$conn->query("DELETE FROM otp WHERE nomor='$HP'");
mode('fail500'); $h0 = hits();
$jar7 = sessionCookie([]);
[$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jar7);
$otpD = (string)(q1($conn, "SELECT otp FROM otp WHERE nomor='$HP'")['otp'] ?? '');
ck('OTP gateway 500: pesan gagal + kode tidak bocor + stub 1x',
   strpos($b, 'Gagal mengirim OTP') !== false && $otpD !== '' && strpos($b, $otpD) === false && hits() === $h0 + 1);
mode('success');
// jeda kirim 60 detik
$conn->query("DELETE FROM otp WHERE nomor='$HP'");
$jar6 = sessionCookie([]);
http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jar6);
$otpC = (string)q1($conn, "SELECT otp FROM otp WHERE nomor='$HP'")['otp'];
$h0 = hits();
[$c, $h, $b] = http('POST', '/member/login_otp.php', ['submit-otp' => '1', 'nomor' => $HP], $jar6);
$otpC2 = (string)q1($conn, "SELECT otp FROM otp WHERE nomor='$HP'")['otp'];
ck('OTP jeda 60s: kirim kedua ditolak, kode sama, tanpa hit stub', $otpC === $otpC2 && hits() === $h0);

// --- Tripay callback
$gw = q1($conn, "SELECT privateKey FROM tripay LIMIT 1");
$pkey = $gw['privateKey'] ?? null;
ck('Tripay kunci merchant terbaca dari DB (nilai tidak dicetak)', !empty($pkey));
$conn->query("UPDATE pelanggan SET status_pembayaran='UNPAID', masa_aktif=0, poin=0, layanan='New Family 7Mbps' WHERE id_pelanggan=$pid");
$ref = 'A49-TRIPAY-1';
$cols = []; $r = $conn->query("SHOW COLUMNS FROM payment");
while ($x = $r->fetch_assoc()) $cols[] = $x['Field'];
echo 'payment cols: ' . implode(',', $cols) . "\n";
$vals = ['idtrx' => $ref, 'id_pelanggan' => $pid, 'nama_pelanggan' => 'A49 Fixture',
         'layanan' => 'New Family 7Mbps', 'tagihan' => 100000, 'status' => 'UNPAID',
         'waktu' => date('Y-m-d H:i:s'), 'nama_mitra' => ''];
$use = array_intersect_key($vals, array_flip($cols));
$sql = "INSERT INTO payment (" . implode(',', array_keys($use)) . ") VALUES (" .
       implode(',', array_map(function ($v) use ($conn) { return "'" . $conn->real_escape_string((string)$v) . "'"; }, $use)) . ")";
ck('fixture payment Tripay dibuat', $conn->query($sql) === true);
$payload = json_encode(['merchant_ref' => $ref, 'status' => 'PAID', 'payment_method' => 'A49TEST']);
$sig = hash_hmac('sha256', $payload, $pkey);
$cb = function ($sigUse) use ($payload) {
    return http('POST', '/payment/callback.php', $payload, null,
        ['Content-Type: application/json', 'X-Callback-Signature: ' . $sigUse, 'X-Callback-Event: payment_status']);
};
mode('malformed');
[$c, $h, $b] = $cb('salah');
echo "debug Tripay sig-salah http=$c body=", substr(preg_replace('/\s+/', ' ', (string)$b), 0, 200), "\n";
$row = q1($conn, "SELECT status FROM payment WHERE idtrx='$ref'");
ck('Tripay signature salah: ditolak, status utuh', $row['status'] === 'UNPAID');
$h0 = hits();
[$c, $h, $b] = $cb($sig);
echo "debug Tripay PAID http=$c body=", substr(preg_replace('/\s+/', ' ', strip_tags((string)$b)), -500), "\n";
$row = q1($conn, "SELECT status FROM payment WHERE idtrx='$ref'");
$pel = q1($conn, "SELECT status_pembayaran, masa_aktif, poin FROM pelanggan WHERE id_pelanggan=$pid");
$masuk = q1($conn, "SELECT COUNT(*) c FROM pemasukan WHERE idtrx='$ref'");
ck('Tripay PAID gateway malformed: settlement tercommit', $row['status'] === 'PAID' && $pel['status_pembayaran'] === 'PAID');
ck('Tripay PAID: masa_aktif +30, poin +10, pemasukan 1', (int)$pel['masa_aktif'] === 30 && (int)$pel['poin'] === 10 && (int)$masuk['c'] === 1);
ck('Tripay PAID: struk ke stub 1x (host wawarga dialihkan ke stub)', hits() === $h0 + 1);
// callback ganda
mode('success'); $h0 = hits();
[$c, $h, $b] = $cb($sig);
$pel = q1($conn, "SELECT masa_aktif, poin FROM pelanggan WHERE id_pelanggan=$pid");
$masuk = q1($conn, "SELECT COUNT(*) c FROM pemasukan WHERE idtrx='$ref'");
ck('Tripay callback ganda: tidak digandakan', (int)$pel['masa_aktif'] === 30 && (int)$pel['poin'] === 10 && (int)$masuk['c'] === 1);
ck('Tripay callback ganda: respons duplicate + tanpa kirim ulang', strpos($b, 'duplicate') !== false && hits() === $h0);
// EXPIRED sesudah PAID tidak menurunkan
$payload2 = json_encode(['merchant_ref' => $ref, 'status' => 'EXPIRED']);
$sig2 = hash_hmac('sha256', $payload2, $pkey);
http('POST', '/payment/callback.php', $payload2, null,
    ['Content-Type: application/json', 'X-Callback-Signature: ' . $sig2, 'X-Callback-Event: payment_status']);
$row = q1($conn, "SELECT status FROM payment WHERE idtrx='$ref'");
ck('Tripay EXPIRED sesudah PAID: status tetap PAID', $row['status'] === 'PAID');

// 918/919/920 utuh
$r = $conn->query("SELECT COUNT(*) c FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL");
ck('918/919/920 logged + applied_at NULL 3/3', (int)$r->fetch_assoc()['c'] === 3);

// cleanup fixture
$conn->query("DELETE FROM otp WHERE nomor IN ('$HP','$HP2')");
$conn->query("DELETE FROM report WHERE target IN ('$HP','$HP2')");
$conn->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A49-%'");
$conn->query("DELETE FROM payment WHERE idtrx LIKE 'A49-%'");
$conn->query("DELETE FROM task WHERE nama_pelanggan='A49 Fixture'");
$conn->query("DELETE FROM pelanggan WHERE no_hp IN ('$HP','$HP2')");
$left = q1($conn, "SELECT (SELECT COUNT(*) FROM pelanggan WHERE no_hp IN ('$HP','$HP2')) + (SELECT COUNT(*) FROM payment WHERE idtrx LIKE 'A49-%') + (SELECT COUNT(*) FROM otp WHERE nomor IN ('$HP','$HP2')) AS c");
ck('cleanup fixture bersih', (int)$left['c'] === 0);
echo "HASIL WG: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
