<?php
// Harness audit57 Pekerja B deV2 staging: handler callback nyata
// Tripay+Midtrans via HTTP lokal container, QRIS matcher/apply nyata,
// manual-claim writer, injeksi deadlock. Fixture prefix A57, cleanup
// total, 918/919/920 + antrean lama dijaga. Tanpa kirim live:
// pelanggan router A57-NONE tanpa kontak.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
chdir('/var/www/html');
require '/var/www/html/db_config.php';
$db = $conn;
$db->query("SET @paylist_writer_version = 2");
$RUN = 'A57' . date('His') . random_int(100, 999);
$pass = 0; $fail = 0; $seq = 0;
$pelIds = []; $profIds = []; $payRowIds = []; $logIds = []; $amounts = []; $refs = [];
$baseSeq = 1300000 + (crc32($RUN) % 40000);
$kode = 571;
function cek($nama, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $nama" . ($detail !== '' ? " — $detail" : '') . "\n"; }
    else { $fail++; echo "FAIL $nama" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}
function expNom($base, $kode) { return $base + (int)ceil($base * 0.007) + $kode; }
function nextBase(&$baseSeq) { $baseSeq += 137; return $baseSeq; }
function buatPel($db, $RUN, &$seq, &$pelIds) {
    $seq++; $nama = $RUN . ' Pel ' . $seq;
    $st = $db->prepare("INSERT INTO pelanggan (nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,masa_aktif,poin,router,jatuhTempo,status_pembayaran) VALUES (?,'New Family 7Mbps','','',CURDATE(),'x','0',0,'A57-NONE',CURDATE(),'UNPAID')");
    $st->bind_param('s', $nama); $st->execute(); $id = (int)$st->insert_id; $st->close();
    $pelIds[] = $id; return [$id, $nama];
}
function buatProf($db, $RUN, $pelId, $nama, $status, $base, $kode, &$profIds, &$payRowIds, &$refs, &$seq, $expiredSql = null, $retiredSql = null) {
    $seq++;
    $idtrxPro = 'PRO-' . $RUN . '-' . $seq;
    $idtrxInv = 'INV-' . $RUN . '-' . $seq;
    $midRef = $RUN . '-MID-' . $seq;
    $st = $db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik,expired_at,code_retired_at) VALUES (?,'A57-NONE',?,?,'New Family 7Mbps',?,CURDATE(),?,?,?,?,?)");
    $st->bind_param('sisddssss', $idtrxPro, $pelId, $nama, $base, $base, $status, $kode, $expiredSql, $retiredSql);
    $st->execute(); $id = (int)$st->insert_id; $st->close(); $profIds[] = $id;
    $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan) VALUES (?,?,?,'UNPAID',?,'New Family 7Mbps',?)");
    $pelStr = (string)$pelId;
    $st->bind_param('ssssd', $nama, $idtrxInv, $midRef, $pelStr, $base);
    $st->execute(); $payRowIds[] = (int)$st->insert_id; $st->close();
    if ($kode !== null && $db->query("SHOW TABLES LIKE 'qris_allocation_generations'")->num_rows > 0) {
        $amtGen = expNom($base, $kode);
        $g = $db->prepare("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES (?,?,?,'alloc',NOW()-INTERVAL 2 HOUR)");
        $g->bind_param('iii', $id, $kode, $amtGen); $g->execute(); $g->close();
    }
    $refs[] = $idtrxInv; $refs[] = $midRef; $refs[] = $idtrxPro;
    return [$id, $idtrxInv, $midRef, $idtrxPro];
}
function state($db, $profId, $pelId, $idtrxInv) {
    $st = $db->prepare("SELECT status FROM proforma WHERE id=?"); $st->bind_param('i', $profId); $st->execute();
    $status = $st->get_result()->fetch_assoc()['status'] ?? '?'; $st->close();
    $st = $db->prepare("SELECT masa_aktif,poin FROM pelanggan WHERE id_pelanggan=?"); $st->bind_param('i', $pelId); $st->execute();
    $p = $st->get_result()->fetch_assoc(); $st->close();
    $st = $db->prepare("SELECT COUNT(*) c FROM pemasukan WHERE idtrx=?"); $st->bind_param('s', $idtrxInv); $st->execute();
    $n = (int)$st->get_result()->fetch_assoc()['c']; $st->close();
    return [$status, (int)($p['masa_aktif'] ?? 0), (int)($p['poin'] ?? 0), $n];
}
function alloc($db, $provider, $ref) {
    $st = $db->prepare("SELECT state,target_id,reason FROM qris_callback_allocations WHERE provider=? AND provider_ref=? LIMIT 1");
    $st->bind_param('ss', $provider, $ref); $st->execute();
    $r = $st->get_result()->fetch_assoc(); $st->close(); return $r ?: null;
}
$tripayRow = $db->query("SELECT privateKey,merchantCode FROM tripay LIMIT 1")->fetch_assoc();
$midRow = $db->query("SELECT serverKey,idMerchant FROM midtrans LIMIT 1")->fetch_assoc();
$tripayKey = (string)$tripayRow['privateKey']; $merchantCode = (string)$tripayRow['merchantCode'];
$midKey = (string)$midRow['serverKey']; $merchantId = (string)$midRow['idMerchant'];
function httpPost($url, $body, $headers) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return [$code, (string)$resp];
}
function tripay($key, $ref, $amt, $extra = []) {
    $payload = array_merge(['merchant_ref' => $ref, 'reference' => 'T' . $ref, 'status' => 'PAID',
        'amount' => $amt, 'total_amount' => $amt, 'currency' => 'IDR'], $extra);
    $json = json_encode($payload);
    $sig = hash_hmac('sha256', $json, $key);
    return httpPost('http://127.0.0.1:18058/payment/callback.php', $json,
        ['Content-Type: application/json', 'X-Callback-Signature: ' . $sig, 'X-Callback-Event: payment_status']);
}
function midtrans($key, $merchantId, $order, $amt, $extra = []) {
    $gross = number_format((float)$amt, 2, '.', '');
    $payload = array_merge(['order_id' => $order, 'status_code' => '200', 'gross_amount' => $gross,
        'transaction_status' => 'settlement', 'payment_type' => 'qris', 'merchant_id' => $merchantId,
        'currency' => 'IDR'], $extra);
    if (!isset($extra['signature_key'])) {
        $payload['signature_key'] = hash('sha512', $payload['order_id'] . $payload['status_code'] . $payload['gross_amount'] . $key);
    }
    return httpPost('http://127.0.0.1:18058/payment/status-handler.php', json_encode($payload),
        ['Content-Type: application/json']);
}
function buatLog($db, $RUN, $amt, &$logIds, &$seq) {
    $seq++;
    $dk = $RUN . '-DK-' . $seq;
    $title = 'QRIS ' . $RUN; $text = 'Pembayaran Rp ' . $amt . ' ' . $RUN . ' ' . $seq;
    $nt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
    $st = $db->prepare("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key) VALUES ('A57','id.a57',?,?,?,?,?)");
    $st->bind_param('issss', $amt, $title, $text, $nt, $dk); $st->execute();
    $id = (int)$st->insert_id; $st->close(); $logIds[] = $id; return $id;
}
function qrisMatchApply($logId) {
    $code = 'chdir("/var/www/html"); require "/var/www/html/db_config.php";'
        . 'require "/var/www/html/bayarQR/qris_match.php"; require "/var/www/html/bayarQR/qris_apply.php";'
        . '$m=qris_match_notification($conn,' . (int)$logId . ');'
        . '$a=(($m["status"]??"")==="matched")?qris_apply_payment($conn,' . (int)$logId . '):null;'
        . 'echo json_encode(["match"=>$m,"apply"=>$a]);';
    $out = shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1');
    return json_decode((string)$out, true) ?: ['raw' => (string)$out];
}
function qrisApplyOnly($logId) {
    $code = 'chdir("/var/www/html"); require "/var/www/html/db_config.php";'
        . 'require "/var/www/html/bayarQR/qris_match.php"; require "/var/www/html/bayarQR/qris_apply.php";'
        . 'echo json_encode(qris_apply_payment($conn,' . (int)$logId . '));';
    $out = shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1');
    return json_decode((string)$out, true) ?: ['raw' => (string)$out];
}
$effect0 = (int)$db->query("SELECT COUNT(*) c FROM qris_effect_outbox WHERE status IN ('pending','queued','retry')")->fetch_assoc()['c'];
$alert0 = (int)$db->query("SELECT COUNT(*) c FROM qris_alert_outbox WHERE status IN ('pending','queued','retry')")->fetch_assoc()['c'];
echo "RUN $RUN effect0=$effect0 alert0=$alert0\n";
$expiredEligible = gmdate('Y-m-d H:i:s', time() - 3600);
try {
    // S1 EXPIRED eligible Tripay settle sekali + duplikat
    $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
    [$pel, $nama] = buatPel($db, $RUN, $seq, $pelIds);
    [$prof, $inv, $mid] = buatProf($db, $RUN, $pel, $nama, 'EXPIRED', $base, $kode, $profIds, $payRowIds, $refs, $seq, $expiredEligible);
    [$code, $resp] = tripay($tripayKey, $inv, $amt, ['merchant_code' => $merchantCode]);
    [$stt, $masa, $poin, $n] = state($db, $prof, $pel, $inv); $al = alloc($db, 'tripay', $inv);
    cek('S1 EXPIRED eligible Tripay settle tepat sekali', $stt === 'PAID' && $n === 1 && $masa === 30 && $al && $al['state'] === 'settled',
        "http=$code status=$stt n=$n masa=$masa poin=$poin alloc=" . json_encode($al));
    [$code, $resp] = tripay($tripayKey, $inv, $amt, ['merchant_code' => $merchantCode]);
    [$stt, $masa, $poin, $n] = state($db, $prof, $pel, $inv);
    cek('S1b duplikat Tripay idempoten', $n === 1 && $masa === 30, "n=$n masa=$masa resp=" . mb_substr(preg_replace('/\s+/', ' ', $resp), 0, 100));

    // S2 EXPIRED eligible Midtrans settle sekali + duplikat
    $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
    [$pel, $nama] = buatPel($db, $RUN, $seq, $pelIds);
    [$prof, $inv, $mid] = buatProf($db, $RUN, $pel, $nama, 'EXPIRED', $base, $kode, $profIds, $payRowIds, $refs, $seq, $expiredEligible);
    [$code, $resp] = midtrans($midKey, $merchantId, $mid, $amt);
    [$stt, $masa, $poin, $n] = state($db, $prof, $pel, $inv); $al = alloc($db, 'midtrans', $mid);
    cek('S2 EXPIRED eligible Midtrans settle tepat sekali', $stt === 'PAID' && $n === 1 && $masa === 30 && $al && $al['state'] === 'settled',
        "http=$code status=$stt n=$n masa=$masa poin=$poin");
    [$code, $resp] = midtrans($midKey, $merchantId, $mid, $amt);
    [$stt, $masa, $poin, $n] = state($db, $prof, $pel, $inv);
    cek('S2b duplikat Midtrans idempoten', $n === 1 && $masa === 30, "n=$n masa=$masa");

    // S3 EXPIRED tanpa expired_at / retired / CANCEL karantina
    foreach ([['EXPIRED', null, null, 'expired_at hilang'], ['EXPIRED', $expiredEligible, gmdate('Y-m-d H:i:s', time() - 60), 'retired'], ['CANCEL', null, null, 'CANCEL']] as $i => $cfg) {
        $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
        [$pel, $nama] = buatPel($db, $RUN, $seq, $pelIds);
        [$prof, $inv, $mid] = buatProf($db, $RUN, $pel, $nama, $cfg[0], $base, $kode, $profIds, $payRowIds, $refs, $seq, $cfg[1], $cfg[2]);
        [$code, $resp] = tripay($tripayKey, $inv, $amt);
        [$stt, $masa, $poin, $n] = state($db, $prof, $pel, $inv); $al = alloc($db, 'tripay', $inv);
        cek('S3' . chr(97 + $i) . ' ' . $cfg[3] . ' karantina tanpa kredit',
            $stt === $cfg[0] && $n === 0 && $masa === 0 && $al && $al['state'] === 'quarantined',
            "status=$stt n=$n alloc=" . json_encode($al));
    }

    // S4 signature salah kedua provider
    $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
    [$pel, $nama] = buatPel($db, $RUN, $seq, $pelIds);
    [$prof, $inv, $mid] = buatProf($db, $RUN, $pel, $nama, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    [$codeT, $respT] = tripay('kunci-salah-a57', $inv, $amt);
    [$codeM, $respM] = midtrans($midKey, $merchantId, $mid, $amt, ['signature_key' => str_repeat('0', 128)]);
    [$stt, $masa, $poin, $n] = state($db, $prof, $pel, $inv);
    cek('S4 signature salah Tripay+Midtrans 403 tanpa kredit/alokasi',
        $codeT === 403 && $codeM === 403 && $stt === 'UNPAID' && $n === 0 && alloc($db, 'tripay', $inv) === null && alloc($db, 'midtrans', $mid) === null,
        "tripay=$codeT midtrans=$codeM status=$stt n=$n");

    // S5 nominal kurang/lebih, currency, merchant karantina lalu benar settle
    $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
    [$pel, $nama] = buatPel($db, $RUN, $seq, $pelIds);
    [$prof, $inv, $mid] = buatProf($db, $RUN, $pel, $nama, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    midtrans($midKey, $merchantId, $mid, $base - 5000);
    [$stt, , , $n] = state($db, $prof, $pel, $inv);
    cek('S5 nominal kurang Midtrans karantina', $stt === 'UNPAID' && $n === 0, "status=$stt n=$n");
    tripay($tripayKey, $inv, $amt + 50000);
    [$stt, , , $n] = state($db, $prof, $pel, $inv);
    cek('S5b nominal lebih jauh Tripay karantina', $stt === 'UNPAID' && $n === 0, "status=$stt n=$n");
    midtrans($midKey, $merchantId, $mid, $amt, ['currency' => 'USD']);
    [$stt, , , $n] = state($db, $prof, $pel, $inv);
    cek('S5c mata uang bukan IDR karantina', $stt === 'UNPAID' && $n === 0, "status=$stt");
    tripay($tripayKey, $inv, $amt, ['merchant_code' => 'MERCHANT-SALAH']);
    [$stt, , , $n] = state($db, $prof, $pel, $inv);
    cek('S5d merchant beda karantina', $stt === 'UNPAID' && $n === 0, "status=$stt");
    tripay($tripayKey, $inv, $amt, ['merchant_code' => $merchantCode]);
    [$stt, $masa, $poin, $n] = state($db, $prof, $pel, $inv);
    cek('S5e callback benar sesudah karantina settle tepat sekali', $stt === 'PAID' && $n === 1 && $masa === 30, "status=$stt n=$n masa=$masa");

    // S6 referensi tidak ditemukan + ambigu (dua proforma satu tripayRef)
    $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
    $refHilang = $RUN . '-HILANG'; $refs[] = $refHilang;
    [$code, $resp] = tripay($tripayKey, $refHilang, $amt);
    $al = alloc($db, 'tripay', $refHilang);
    cek('S6 referensi tidak ditemukan karantina', $al && $al['state'] === 'quarantined' && $al['target_id'] === null,
        "alloc=" . json_encode($al));
    [$pelA, $namaA] = buatPel($db, $RUN, $seq, $pelIds);
    [$profA, $invA, $midA] = buatProf($db, $RUN, $pelA, $namaA, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    [$pelB, $namaB] = buatPel($db, $RUN, $seq, $pelIds);
    [$profB, $invB, $midB] = buatProf($db, $RUN, $pelB, $namaB, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    $refAmb = $RUN . '-AMB'; $refs[] = $refAmb;
    $db->query("UPDATE proforma SET tripayRef='" . $db->real_escape_string($refAmb) . "' WHERE id IN ($profA,$profB)");
    [$code, $resp] = tripay($tripayKey, $refAmb, $amt);
    [$sttA, $masaA, , $nA] = state($db, $profA, $pelA, $invA);
    [$sttB, $masaB, , $nB] = state($db, $profB, $pelB, $invB);
    $al = alloc($db, 'tripay', $refAmb);
    cek('S6b referensi ambigu karantina nol kredit keduanya',
        $sttA === 'UNPAID' && $sttB === 'UNPAID' && $nA === 0 && $nB === 0 && $al && strpos((string)$al['reason'], 'ambigu') !== false,
        "alloc=" . json_encode($al));

    // S7 callback commit sebelum cek QRIS: B nominal sama tidak retarget
    $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
    [$pelA, $namaA] = buatPel($db, $RUN, $seq, $pelIds);
    [$profA, $invA, $midA] = buatProf($db, $RUN, $pelA, $namaA, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    [$pelB, $namaB] = buatPel($db, $RUN, $seq, $pelIds);
    [$profB, $invB, $midB] = buatProf($db, $RUN, $pelB, $namaB, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    tripay($tripayKey, $invA, $amt);
    $logId = buatLog($db, $RUN, $amt, $logIds, $seq);
    $r = qrisMatchApply($logId);
    [$sttA, , , $nA] = state($db, $profA, $pelA, $invA);
    [$sttB, $masaB, , $nB] = state($db, $profB, $pelB, $invB);
    cek('S7 callback commit sebelum cek QRIS: B nol kredit',
        $sttA === 'PAID' && $nA === 1 && $sttB === 'UNPAID' && $nB === 0 && $masaB === 0,
        'match=' . json_encode($r['match'] ?? $r));

    // S8 log matched B dulu, callback A commit, apply B tertahan
    $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
    [$pelA, $namaA] = buatPel($db, $RUN, $seq, $pelIds);
    [$profA, $invA, $midA] = buatProf($db, $RUN, $pelA, $namaA, 'UNPAID', $base, $kode + 1, $profIds, $payRowIds, $refs, $seq);
    [$pelB, $namaB] = buatPel($db, $RUN, $seq, $pelIds);
    [$profB, $invB, $midB] = buatProf($db, $RUN, $pelB, $namaB, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    $logId = buatLog($db, $RUN, $amt, $logIds, $seq);
    // Matched tunggal ke B: harapan A beda Rp1 (kode 572), dasar sama,
    // callback A terbayar sebesar harapan B.
    $code = 'chdir("/var/www/html"); require "/var/www/html/db_config.php"; require "/var/www/html/bayarQR/qris_match.php"; echo json_encode(qris_match_notification($conn,' . (int)$logId . '));';
    $m = json_decode((string)shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1'), true);
    tripay($tripayKey, $invA, $amt);
    $a = qrisApplyOnly($logId);
    [$sttA, , , $nA] = state($db, $profA, $pelA, $invA);
    [$sttB, $masaB, , $nB] = state($db, $profB, $pelB, $invB);
    cek('S8 callback sesudah match B: tepat satu kredit (A), apply B tertahan',
        ($m['status'] ?? '') === 'matched' && $sttA === 'PAID' && $nA === 1 && $sttB === 'UNPAID' && $nB === 0 && empty($a['applied']),
        'match=' . json_encode($m) . ' apply=' . json_encode($a));

    // S9 lomba konkuren callback A vs QRIS apply B, 8 putaran
    $okRounds = 0; $detail9 = '';
    for ($round = 1; $round <= 8; $round++) {
        $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
        [$pelA, $namaA] = buatPel($db, $RUN, $seq, $pelIds);
        [$profA, $invA, $midA] = buatProf($db, $RUN, $pelA, $namaA, 'UNPAID', $base, $kode + 1, $profIds, $payRowIds, $refs, $seq);
        [$pelB, $namaB] = buatPel($db, $RUN, $seq, $pelIds);
        [$profB, $invB, $midB] = buatProf($db, $RUN, $pelB, $namaB, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
        $logId = buatLog($db, $RUN, $amt, $logIds, $seq);
        $code = 'chdir("/var/www/html"); require "/var/www/html/db_config.php"; require "/var/www/html/bayarQR/qris_match.php"; echo json_encode(qris_match_notification($conn,' . (int)$logId . '));';
        shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1');
        $payload = json_encode(['merchant_ref' => $invA, 'reference' => 'T' . $invA, 'status' => 'PAID', 'amount' => $amt, 'total_amount' => $amt, 'currency' => 'IDR']);
        $sig = hash_hmac('sha256', $payload, $tripayKey);
        $tmpP = '/tmp/a57cb-payload-' . $RUN . '-' . $round . '.json';
        file_put_contents($tmpP, $payload);
        $applyCode = 'chdir("/var/www/html"); require "/var/www/html/db_config.php"; require "/var/www/html/bayarQR/qris_match.php"; require "/var/www/html/bayarQR/qris_apply.php"; echo json_encode(qris_apply_payment($conn,' . (int)$logId . '));';
        $cmd1 = 'curl -s -X POST -H "Content-Type: application/json" -H "X-Callback-Signature: ' . $sig . '" -H "X-Callback-Event: payment_status" --data-binary @' . $tmpP . ' http://127.0.0.1:18058/payment/callback.php';
        $cmd2 = 'php -r ' . escapeshellarg($applyCode);
        $p1 = proc_open($cmd1, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
        $p2 = proc_open($cmd2, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
        $out1 = stream_get_contents($pipes1[1]); fclose($pipes1[1]); fclose($pipes1[2]); proc_close($p1);
        $out2 = stream_get_contents($pipes2[1]); fclose($pipes2[1]); fclose($pipes2[2]); proc_close($p2);
        @unlink($tmpP);
        [$sttA, , , $nA] = state($db, $profA, $pelA, $invA);
        [$sttB, , , $nB] = state($db, $profB, $pelB, $invB);
        $credits = ($sttA === 'PAID' ? 1 : 0) + ($sttB === 'PAID' ? 1 : 0);
        if ($credits === 1 && $nA + $nB === 1) $okRounds++;
        else $detail9 .= " r$round A=$sttA/$nA B=$sttB/$nB cb=" . mb_substr((string)$out1, 0, 80) . ' apply=' . mb_substr((string)$out2, 0, 120) . ' |';
    }
    cek('S9 lomba callback A vs QRIS B 8 putaran tepat satu kredit', $okRounds === 8, "ok=$okRounds/8 $detail9");

    // S10 manual-claim writer memegang klaim nominal: callback karantina
    $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
    [$pelM, $namaM] = buatPel($db, $RUN, $seq, $pelIds);
    [$profM, $invM, $midM] = buatProf($db, $RUN, $pelM, $namaM, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    [$pelA, $namaA] = buatPel($db, $RUN, $seq, $pelIds);
    [$profA, $invA, $midA] = buatProf($db, $RUN, $pelA, $namaA, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    $manualCode = 'chdir("/var/www/html"); require "/var/www/html/db_config.php"; require "/var/www/html/bayarQR/qris_match.php";'
        . '$conn->query("SET @paylist_writer_version = 2"); $conn->begin_transaction();'
        . '$ok=qris_claim_spent($conn,qris_spent_account(),' . (int)$amt . ',0,' . (int)$profM . ',hash("sha256","a57-manual-' . $RUN . '"));'
        . 'echo "MANUALCLAIM " . json_encode($ok) . "\n"; fflush(STDOUT); sleep(2); $conn->commit(); echo "MANUALCLAIM-COMMIT\n";';
    $tmpOut = '/tmp/a57cb-manual-' . $RUN . '.log';
    $proc = proc_open('php -r ' . escapeshellarg($manualCode) . ' > ' . escapeshellarg($tmpOut) . ' 2>&1', [], $pipes);
    usleep(700000);
    $t0 = microtime(true);
    [$code, $resp] = tripay($tripayKey, $invA, $amt);
    $elapsed = (int)((microtime(true) - $t0) * 1000);
    proc_close($proc);
    [$sttA, $masaA, , $nA] = state($db, $profA, $pelA, $invA);
    $al = alloc($db, 'tripay', $invA);
    cek('S10 callback menunggu klaim manual lalu karantina klaim baru',
        $sttA === 'UNPAID' && $nA === 0 && $al && $al['state'] === 'quarantined',
        "elapsed={$elapsed}ms manual=" . trim((string)@file_get_contents($tmpOut)) . ' alloc=' . json_encode($al));
    @unlink($tmpOut);

    // S11 injeksi deadlock pesaing: callback tepat satu kredit
    $okRounds = 0; $detail11 = '';
    for ($round = 1; $round <= 6; $round++) {
        $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
        [$pelA, $namaA] = buatPel($db, $RUN, $seq, $pelIds);
        [$profA, $invA, $midA] = buatProf($db, $RUN, $pelA, $namaA, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
        // Pesaing: kunci pelanggan dulu, tunggu, lalu kunci proforma
        // (urutan terbalik callback proforma->klaim->pelanggan).
        $compCode = 'chdir("/var/www/html"); require "/var/www/html/db_config.php";'
            . '$conn->query("SET @paylist_writer_version = 2"); $conn->begin_transaction();'
            . '$conn->query("SELECT id_pelanggan FROM pelanggan WHERE id_pelanggan=' . (int)$pelA . ' FOR UPDATE");'
            . 'echo "COMPETITOR locked\n"; fflush(STDOUT); usleep(600000);'
            . 'try { $conn->query("SELECT id FROM proforma WHERE id=' . (int)$profA . ' FOR UPDATE"); $conn->commit(); echo "COMPETITOR commit\n"; }'
            . ' catch (Throwable $e) { $conn->rollback(); echo "COMPETITOR rollback errno=" . (int)$e->getCode() . "\n"; }';
        $tmpOut = '/tmp/a57cb-comp-' . $RUN . '-' . $round . '.log';
        $proc = proc_open('php -r ' . escapeshellarg($compCode) . ' > ' . escapeshellarg($tmpOut) . ' 2>&1', [], $pipes);
        usleep(300000);
        [$code, $resp] = tripay($tripayKey, $invA, $amt);
        proc_close($proc);
        [$sttA, $masaA, , $nA] = state($db, $profA, $pelA, $invA);
        $comp = trim((string)@file_get_contents($tmpOut)); @unlink($tmpOut);
        echo "S11 r$round competitor=$comp status=$sttA n=$nA\n";
        if ($sttA === 'PAID' && $nA === 1 && $masaA === 30) $okRounds++;
        else $detail11 .= " r$round $sttA/$nA resp=" . mb_substr(preg_replace('/\s+/', ' ', $resp), 0, 100) . ' |';
    }
    cek('S11 injeksi deadlock 6 putaran callback tepat satu kredit', $okRounds === 6, "ok=$okRounds/6 $detail11");

    // S12 callback sah berbeda sesudah klaim lama settle
    $base = nextBase($baseSeq); $amt = expNom($base, $kode); $amounts[] = $amt; $amounts[] = $base;
    [$pelA, $namaA] = buatPel($db, $RUN, $seq, $pelIds);
    [$profA, $invA, $midA] = buatProf($db, $RUN, $pelA, $namaA, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    tripay($tripayKey, $invA, $amt);
    $db->query("UPDATE qris_spent_claims SET created_at=NOW()-INTERVAL 601 SECOND WHERE proforma_id=$profA");
    [$pelB, $namaB] = buatPel($db, $RUN, $seq, $pelIds);
    [$profB, $invB, $midB] = buatProf($db, $RUN, $pelB, $namaB, 'UNPAID', $base, $kode, $profIds, $payRowIds, $refs, $seq);
    [$code, $resp] = tripay($tripayKey, $invB, $amt);
    [$sttB, $masaB, , $nB] = state($db, $profB, $pelB, $invB);
    cek('S12 callback sah berbeda sesudah klaim lama settle (tidak dicampur)',
        $sttB === 'PAID' && $nB === 1 && $masaB === 30, "B=$sttB/$nB resp=" . mb_substr(preg_replace('/\s+/', ' ', $resp), 0, 100));
} finally {
    $in = function ($ids) { return $ids ? implode(',', array_map('intval', $ids)) : '0'; };
    $db->query("SET @paylist_writer_version = 2");
    $db->query("DELETE FROM qris_callback_allocations WHERE provider_ref LIKE '" . $db->real_escape_string($RUN) . "%' OR provider_ref LIKE 'INV-" . $db->real_escape_string($RUN) . "%'");
    if ($profIds) {
        $db->query("DELETE FROM qris_effect_outbox WHERE source='manual' AND log_id IN (" . $in($profIds) . ")");
        $db->query("DELETE FROM qris_spent_claims WHERE proforma_id IN (" . $in($profIds) . ")");
        if ($db->query("SHOW COLUMNS FROM qris_event_claims LIKE 'proforma_id'")->num_rows > 0) $db->query("DELETE FROM qris_event_claims WHERE proforma_id IN (" . $in($profIds) . ")");
        $db->query("DELETE FROM qris_allocation_generations WHERE proforma_id IN (" . $in($profIds) . ")");
    }
    if ($logIds) {
        $db->query("DELETE FROM qris_spent_claims WHERE log_id IN (" . $in($logIds) . ")");
        if ($db->query("SHOW COLUMNS FROM qris_event_claims LIKE 'log_id'")->num_rows > 0) $db->query("DELETE FROM qris_event_claims WHERE log_id IN (" . $in($logIds) . ")");
        $db->query("DELETE FROM qris_notif_log WHERE id IN (" . $in($logIds) . ")");
    }
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-" . $db->real_escape_string($RUN) . "%'");
    if ($payRowIds) $db->query("DELETE FROM payment WHERE id IN (" . $in($payRowIds) . ")");
    if ($profIds) $db->query("DELETE FROM proforma WHERE id IN (" . $in($profIds) . ")");
    if ($pelIds) $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (" . $in($pelIds) . ")");
}
$effect1 = (int)$db->query("SELECT COUNT(*) c FROM qris_effect_outbox WHERE status IN ('pending','queued','retry')")->fetch_assoc()['c'];
$alert1 = (int)$db->query("SELECT COUNT(*) c FROM qris_alert_outbox WHERE status IN ('pending','queued','retry')")->fetch_assoc()['c'];
$r918 = $db->query("SELECT id,match_status,applied_at,amount FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id");
$ok918 = true; $d918 = [];
while ($x = $r918->fetch_assoc()) { $d918[] = $x['id'] . ':' . $x['match_status'] . '/' . ($x['applied_at'] ?? 'NULL') . '/' . ($x['amount'] ?? 'NULL'); if ($x['match_status'] !== 'logged' || $x['applied_at'] !== null || $x['amount'] !== null) $ok918 = false; }
cek('antrean lama tidak berubah + 918/919/920 utuh', $effect1 === $effect0 && $alert1 === $alert0 && $ok918 && count($d918) === 3,
    "effect $effect0->$effect1 alert $alert0->$alert1 " . implode(' ', $d918));
$sisa = (int)$db->query("SELECT (SELECT COUNT(*) FROM proforma WHERE idtrx LIKE '%" . $db->real_escape_string($RUN) . "%') + (SELECT COUNT(*) FROM pelanggan WHERE nama_pelanggan LIKE '" . $db->real_escape_string($RUN) . "%') + (SELECT COUNT(*) FROM qris_callback_allocations WHERE provider_ref LIKE '%" . $db->real_escape_string($RUN) . "%') + (SELECT COUNT(*) FROM qris_notif_log WHERE dedupe_key LIKE '" . $db->real_escape_string($RUN) . "%') c")->fetch_assoc()['c'];
cek('fixture bersih 0 sisa', $sisa === 0, "sisa=$sisa");
echo "HASIL: $pass PASS, $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
