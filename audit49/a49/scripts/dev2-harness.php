<?php
// Harness fixture sintetis Audit49 deV2 staging. Di dalam container deV2.
// HTTP 127.0.0.1 Apache deV2; gateway WA = stub loopback 18098 saja.
// WA_BASE_URL didefinisikan ke stub SEBELUM otp_auth/wa_config dimuat
// (define pertama menang) supaya tidak ada kirim ke gateway live.
ob_start();
define('WA_BASE_URL', 'http://127.0.0.1:18098');
require '/var/www/html/db_config.php';
require_once '/var/www/html/member/otp_auth.php';
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
function q1($conn, $sql) { $r = $conn->query($sql); return $r ? $r->fetch_assoc() : null; }
function qn($conn, $sql) { $r = $conn->query($sql); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function mode($m) { file_put_contents('/tmp/a49-stub-mode', $m); }
function hits() { $f = '/tmp/a49-stub-hits.log'; return file_exists($f) ? count(file($f)) : 0; }
function http($method, $path, $data = null, $cookie = null) {
    $ch = curl_init('http://127.0.0.1' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    if ($cookie) curl_setopt($ch, CURLOPT_HTTPHEADER, ['Cookie: ' . $cookie]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [$code, substr((string)$raw, 0, $hs), substr((string)$raw, $hs)];
}
function sessionCookie($vars) {
    $id = 'a49d' . bin2hex(random_bytes(8));
    session_id($id); session_start();
    foreach ($vars as $k => $v) $_SESSION[$k] = $v;
    session_write_close();
    $sf = (session_save_path() ?: '/tmp') . '/sess_' . $id;
    if (file_exists($sf)) { @chown($sf, 'www-data'); @chmod($sf, 0666); }
    return 'PHPSESSID=' . $id;
}

$PEL = 999999749; $HP = '6289900000493'; $BASE = 987000; $KODE = 249;
function clean($conn, $PEL, $HP) {
    $prof = q1($conn, "SELECT id FROM proforma WHERE idtrx LIKE 'PRO-A49D-%' LIMIT 1");
    if ($prof) {
        $pid = (int)$prof['id'];
        $conn->query("DELETE FROM qris_effect_outbox WHERE source='manual' AND log_id=$pid");
        $conn->query("DELETE c FROM qris_spent_claims c JOIN proforma p ON p.id=c.proforma_id WHERE p.idtrx LIKE 'PRO-A49D-%'");
    }
    $conn->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan=$PEL");
    $conn->query("DELETE FROM qris_manual_operations WHERE id_pelanggan=$PEL");
    $conn->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A49D-%'");
    $conn->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A49D-%'");
    $conn->query("DELETE FROM task WHERE nama_pelanggan='A49D Fixture'");
    $conn->query("DELETE FROM report WHERE target='$HP'");
    $conn->query("DELETE FROM otp WHERE nomor='$HP'");
    $conn->query("DELETE FROM audit_log WHERE username='a49d-finance'");
    $conn->query("DELETE FROM pelanggan WHERE id_pelanggan=$PEL");
    $conn->query("DELETE FROM users WHERE username LIKE 'a49d-%'");
    $conn->query("DELETE FROM router WHERE router='A49D-FAKE'");
}
clean($conn, $PEL, $HP);
@unlink('/tmp/a49-stub-hits.log');

// nominal fixture belum terklaim (dasar + dasar+kode)
$claimed = qn($conn, "SELECT COUNT(*) n FROM qris_spent_claims WHERE amount IN ($BASE, " . ($BASE + $KODE) . ")");
ck('setup nominal fixture belum terklaim', $claimed === 0);

$conn->query("INSERT INTO router (router,host,user,password,port) VALUES ('A49D-FAKE','127.0.0.1','a49d','a49d-fixture',7128)");
$conn->query("INSERT INTO users (username,password,role,router) VALUES ('a49d-finance','a49d-fixture','finance','A49D-FAKE')");
$conn->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo)
  VALUES ($PEL,'A49D Fixture','15Mbps','','$HP','a49d-fixture',$BASE,CURDATE(),'a49d-fixture',0,'UNPAID',0,'A49D-FAKE',0,CURDATE())");
$conn->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik)
  VALUES ('PRO-A49D-1','A49D-FAKE',$PEL,'A49D Fixture','25Mbps',$BASE,CURDATE(),$BASE,'UNPAID',$KODE)");
$prof = (int)$conn->insert_id;
$conn->query("INSERT INTO task (id_pelanggan,layananNow,layananNew,password,note,nama_pelanggan,tipe)
  VALUES ($PEL,'15Mbps','25Mbps','x','','A49D Fixture','Service change')");
$task = (int)$conn->insert_id;
ck('fixture deV2 dibuat', $prof > 0 && $task > 0);
$admin = sessionCookie(['username' => 'a49d-finance', 'csrf_token' => 'a49d-csrf-fixture']);

// --- cust/in.php 410 fail-closed, tanpa tulis
[$c] = http('GET', '/cust/in.php', null, $admin);
ck('cust/in.php GET 410', $c === 410);
[$c] = http('POST', '/cust/in.php', ['id' => (string)$PEL], $admin);
ck('cust/in.php POST 410 + tanpa pemasukan fixture',
   $c === 410 && qn($conn, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A49D-%'") === 0);

// --- servicechange tanpa sesi + terautentikasi tanpa WA
[$c, $h] = http('GET', "/task/servicechange.php?id=$task&id_pelanggan=$PEL&layanan=25Mbps");
$row = q1($conn, "SELECT layanan FROM pelanggan WHERE id_pelanggan=$PEL");
ck('servicechange tanpa sesi redirect login + state utuh',
   $c === 302 && strpos($h, 'login.php') !== false && $row['layanan'] === '15Mbps');
mode('success'); $h0 = hits();
$rep0 = qn($conn, "SELECT COUNT(*) n FROM report WHERE target='$HP'");
[$c, $h] = http('GET', "/task/servicechange.php?id=$task&id_pelanggan=$PEL&layanan=25Mbps", null, $admin);
$row = q1($conn, "SELECT layanan, tagihan FROM pelanggan WHERE id_pelanggan=$PEL");
$tsk = q1($conn, "SELECT note FROM task WHERE id=$task");
ck('servicechange terautentikasi: layanan+tagihan tercommit, task Approved, redirect sukses',
   $row['layanan'] === '25Mbps' && (int)$row['tagihan'] === 159000 && $tsk['note'] === 'Approved' && $c === 302);
ck('servicechange tanpa WA: stub 0 hit + report tidak bertambah',
   hits() === $h0 && qn($conn, "SELECT COUNT(*) n FROM report WHERE target='$HP'") === $rep0);
ck('servicechange tercatat audit_log',
   qn($conn, "SELECT COUNT(*) n FROM audit_log WHERE username='a49d-finance' AND action='task_servicechange'") >= 1);

// --- OTP gagal gateway (stub saja, fungsi asli member_send_otp_wa)
$otpKode = 654321;
mode('fail500'); $h0 = hits();
[$ok, $err] = member_send_otp_wa($HP, $otpKode);
ck('OTP gateway 500: gagal http 500, kode tidak di error, stub 1x',
   $ok === false && strpos($err, 'http 500') === 0 && strpos($err, (string)$otpKode) === false && hits() === $h0 + 1);
mode('malformed'); $h0 = hits();
[$ok, $err] = member_send_otp_wa($HP, $otpKode);
ck('OTP gateway malformed: gagal, kode tidak di error, stub 1x',
   $ok === false && strpos($err, (string)$otpKode) === false && hits() === $h0 + 1);
mode('success'); $h0 = hits();
[$ok, $err] = member_send_otp_wa($HP, $otpKode);
ck('OTP gateway sukses stub: terkirim tercatat stub 1x', $ok === true && hits() === $h0 + 1);

// --- finance/in.php settlement + retry operation_key sama
$post = ['id' => (string)$PEL, 'proforma_id' => (string)$prof,
         'operation_key' => 'a49d-op-00000001', 'csrf_token' => 'a49d-csrf-fixture'];
[$c, $h, $b] = http('POST', '/finance/in.php', $post, $admin);
echo "debug finance settle http=$c body=", substr(preg_replace('/\s+/', ' ', strip_tags((string)$b)), -300), "\n";
$pro = q1($conn, "SELECT status FROM proforma WHERE id=$prof");
$pel = q1($conn, "SELECT status_pembayaran, masa_aktif, poin FROM pelanggan WHERE id_pelanggan=$PEL");
$masuk = qn($conn, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A49D-1'");
$outbox = qn($conn, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE source='manual' AND log_id=$prof");
ck('finance/in settle: 200 + proforma PAID + pemasukan 1',
   $c === 200 && $pro['status'] === 'PAID' && $masuk === 1);
ck('finance/in settle: pelanggan PAID masa_aktif +30',
   $pel['status_pembayaran'] === 'PAID' && (int)$pel['masa_aktif'] === 30);
ck('finance/in settle: efek diantrikan outbox (wa+mikrotik), bukan kirim langsung',
   $outbox >= 2 && hits() === $h0 + 1);
$masa1 = (int)$pel['masa_aktif']; $poin1 = (int)$pel['poin'];
[$c2, $h2, $b2] = http('POST', '/finance/in.php', $post, $admin);
echo "debug finance retry http=$c2 body=", substr(preg_replace('/\s+/', ' ', strip_tags((string)$b2)), -300), "\n";
$pel = q1($conn, "SELECT masa_aktif, poin FROM pelanggan WHERE id_pelanggan=$PEL");
ck('finance/in retry operation_key sama: respons sukses replay',
   $c2 === 200 && strpos($b2, '"success":true') !== false);
ck('finance/in retry: tidak digandakan (pemasukan/masa/poin/outbox)',
   qn($conn, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A49D-1'") === 1
   && (int)$pel['masa_aktif'] === $masa1 && (int)$pel['poin'] === $poin1
   && qn($conn, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE source='manual' AND log_id=$prof") === $outbox);
// operation_key baru untuk proforma yang sudah PAID: ditolak, tanpa ganda
$post3 = $post; $post3['operation_key'] = 'a49d-op-00000002';
[$c3, $h3, $b3] = http('POST', '/finance/in.php', $post3, $admin);
echo "debug finance op-baru http=$c3 body=", substr(preg_replace('/\s+/', ' ', strip_tags((string)$b3)), -300), "\n";
ck('finance/in operation_key baru proforma PAID: ditolak 409 + tanpa ganda',
   $c3 === 409 && qn($conn, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A49D-1'") === 1);

ck('918/919/920 logged + applied_at NULL 3/3',
   qn($conn, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL") === 3);

clean($conn, $PEL, $HP);
$left = qn($conn, "SELECT (SELECT COUNT(*) FROM pelanggan WHERE id_pelanggan=$PEL)
  + (SELECT COUNT(*) FROM proforma WHERE idtrx LIKE 'PRO-A49D-%')
  + (SELECT COUNT(*) FROM pemasukan WHERE idtrx LIKE 'INV-A49D-%')
  + (SELECT COUNT(*) FROM users WHERE username LIKE 'a49d-%')
  + (SELECT COUNT(*) FROM qris_manual_operations WHERE id_pelanggan=$PEL) AS n");
ck('cleanup fixture deV2 bersih', $left === 0);
echo "HASIL DEV2: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
