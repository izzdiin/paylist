<?php
// Injeksi lock-wait 1205 deV2 staging: sesi timeout 1 dtk (bukan
// global), pesaing memegang kunci proforma 2,5 dtk. Settlement
// callback harus retry 1205 lalu settle tepat sekali.
error_reporting(E_ALL & ~E_DEPRECATED);
chdir('/var/www/html');
require '/var/www/html/db_config.php';
require '/var/www/html/bayarQR/callback_alloc.php';
$db = $conn;
$db->query("SET @paylist_writer_version = 2");
$RUN = 'A57LW' . date('His') . random_int(100, 999);
$base = 1400000 + (crc32($RUN) % 40000);
$kode = 571;
$amt = $base + (int)ceil($base * 0.007) + $kode;
$pelId = null; $profId = null; $payId = null;
try {
    $nama = $RUN . ' Pel';
    $st = $db->prepare("INSERT INTO pelanggan (nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,masa_aktif,poin,router,jatuhTempo,status_pembayaran) VALUES (?,'New Family 7Mbps','','',CURDATE(),'x','0',0,'A57-NONE',CURDATE(),'UNPAID')");
    $st->bind_param('s', $nama); $st->execute(); $pelId = (int)$st->insert_id; $st->close();
    $idtrxPro = 'PRO-' . $RUN; $idtrxInv = 'INV-' . $RUN;
    $st = $db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES (?,'A57-NONE',?,?,'New Family 7Mbps',?,CURDATE(),?,'UNPAID',?)");
    $st->bind_param('sisddi', $idtrxPro, $pelId, $nama, $base, $base, $kode);
    $st->execute(); $profId = (int)$st->insert_id; $st->close();
    $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan) VALUES (?,?,?,'UNPAID',?,'New Family 7Mbps',?)");
    $mid = $RUN . '-MID'; $pelStr = (string)$pelId;
    $st->bind_param('ssssd', $nama, $idtrxInv, $mid, $pelStr, $base);
    $st->execute(); $payId = (int)$st->insert_id; $st->close();
    // Bukti errno 1205 mentah pada sesi timeout 1 dtk.
    $compCode = 'chdir("/var/www/html"); require "/var/www/html/db_config.php";'
        . '$conn->query("SET @paylist_writer_version = 2"); $conn->begin_transaction();'
        . '$conn->query("SELECT id FROM proforma WHERE id=' . (int)$profId . ' FOR UPDATE");'
        . 'echo "LOCKED\n"; fflush(STDOUT); usleep(2500000); $conn->commit(); echo "RELEASED\n";';
    $tmpOut = '/tmp/a57lw-comp.log';
    $proc = proc_open('php -r ' . escapeshellarg($compCode) . ' > ' . escapeshellarg($tmpOut) . ' 2>&1', [], $pipes);
    usleep(400000);
    $db->query("SET SESSION innodb_lock_wait_timeout = 1");
    $errno1205 = 0;
    $db->begin_transaction();
    try { $db->query("SELECT id FROM proforma WHERE id=$profId FOR UPDATE"); }
    catch (Throwable $e) { $errno1205 = (int)$e->getCode(); }
    $db->rollback();
    echo "errno_mentah=$errno1205\n";
    proc_close($proc);
    // Settlement nyata: pesaing pegang 2,5 dtk, timeout sesi 1 dtk,
    // retry internal harus melewati 1205 dan settle tepat sekali.
    $proc = proc_open('php -r ' . escapeshellarg($compCode) . ' > ' . escapeshellarg($tmpOut) . ' 2>&1', [], $pipes);
    usleep(400000);
    $t0 = microtime(true);
    $res = qris_cb_settle($db, 'tripay', $idtrxInv, $amt, ['currency' => 'IDR', 'merchant_ok' => true, 'metode' => 'Tripay']);
    $elapsed = (int)((microtime(true) - $t0) * 1000);
    proc_close($proc);
    $db->query("SET SESSION innodb_lock_wait_timeout = 50");
    $status = $db->query("SELECT status FROM proforma WHERE id=$profId")->fetch_assoc()['status'];
    $n = (int)$db->query("SELECT COUNT(*) c FROM pemasukan WHERE idtrx='" . $db->real_escape_string($idtrxInv) . "'")->fetch_assoc()['c'];
    $masa = (int)$db->query("SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pelId")->fetch_assoc()['masa_aktif'];
    $ok = $errno1205 === 1205 && ($res['outcome'] ?? '') === 'settled' && $status === 'PAID' && $n === 1 && $masa === 30 && $elapsed >= 1000;
    echo ($ok ? 'PASS' : 'FAIL') . " lock-wait 1205 retry settlement tepat sekali — elapsed={$elapsed}ms outcome=" . ($res['outcome'] ?? '?') . " status=$status n=$n masa=$masa competitor=" . trim((string)@file_get_contents($tmpOut)) . "\n";
    echo "HASIL: " . ($ok ? '1 PASS, 0 FAIL' : '0 PASS, 1 FAIL') . "\n";
    $rc = $ok ? 0 : 1;
} finally {
    $db->query("SET @paylist_writer_version = 2");
    $db->query("DELETE FROM qris_callback_allocations WHERE provider_ref LIKE '%" . $db->real_escape_string($RUN) . "%'");
    if ($profId) {
        $db->query("DELETE FROM qris_effect_outbox WHERE source='manual' AND log_id=$profId");
        $db->query("DELETE FROM qris_spent_claims WHERE proforma_id=$profId");
    }
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-" . $db->real_escape_string($RUN) . "%'");
    if ($payId) $db->query("DELETE FROM payment WHERE id=$payId");
    if ($profId) $db->query("DELETE FROM proforma WHERE id=$profId");
    if ($pelId) $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pelId");
}
exit($rc ?? 1);
