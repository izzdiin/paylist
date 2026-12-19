<?php
// Audit80 harness terarah (staging saja): notifikasi pencairan dana
// GoPay Merchant tidak pernah melunasi; pembayaran asli nominal sama
// tetap settle tepat sekali; jalur operator atas baris pencairan
// ditolak. Fixture unik AUDIT80, dibersihkan di akhir; log
// 918/919/920 + antrean lama tidak disentuh; tanpa flush/kirim live.
// Jalan: docker exec -i <container-staging> php -- wg|dev2 < berkas ini
error_reporting(E_ALL & ~E_DEPRECATED);
$mode = $argv[1] ?? '';
if (!in_array($mode, ['wg', 'dev2'], true)) { echo "mode wg|dev2\n"; exit(2); }
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
if ($mode === 'wg') {
    require_once '/var/www/html/paylist/paylist_apply.php';
    require_once '/var/www/html/paylist/paylist_match.php';
    $P = 'paylist'; $logT = 'paylist_log'; $tbl = 'payment'; $matchedCol = 'matched_id_payment';
    $genT = 'paylist_allocation_generations'; $genCol = 'payment_id';
} else {
    require_once '/var/www/html/bayarQR/qris_apply.php';
    require_once '/var/www/html/bayarQR/qris_match.php';
    $P = 'qris'; $logT = 'qris_notif_log'; $tbl = 'proforma'; $matchedCol = 'matched_id_proforma';
    $genT = 'qris_allocation_generations'; $genCol = 'proforma_id';
}
$pass = 0; $fail = 0;
function ck($label, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS $label\n"; } else { $fail++; echo "FAIL $label\n"; } }
function q1($db, $sql) { $r = $db->query($sql); return $r ? $r->fetch_assoc() : null; }
function qn($db, $sql) { $r = $db->query($sql); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function tryq($db, $sql) { try { $db->query($sql); } catch (Throwable $e) { /* tabel opsional */ } }

$db->query("SET @paylist_writer_version = 2");
$pel = 999999880; $base = 123000; $kode = 777;
$amount = $base + (int)ceil($base * 0.007) + $kode; // 124638
$idtrx = 'AUDIT80-' . strtoupper($mode) . '-1';
echo "mode=$mode amount=$amount idtrx=$idtrx\n";

// Baseline + prasyarat fixture bersih (jangan timpa data tak dikenal).
ck('baseline 918/919/920 logged NULL =3',
   qn($db, "SELECT COUNT(*) n FROM $logT WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);
$basePem = qn($db, "SELECT COUNT(*) n FROM pemasukan");
$baseLog = qn($db, "SELECT COUNT(*) n FROM $logT");
if (qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=$pel") > 0
    || qn($db, "SELECT COUNT(*) n FROM $tbl WHERE idtrx='$idtrx'") > 0
    || qn($db, "SELECT COUNT(*) n FROM $logT WHERE dedupe_key LIKE 'AUDIT80-%'") > 0) {
    echo "ABORT fixture AUDIT80 sudah ada — periksa manual\n"; exit(2);
}

// Unit helper klasifikasi.
$isDisb = $P . '_is_disbursement_notification';
ck('helper: judul pencairan persis Dudin = true',
   $isDisb('Pencairan dana berhasil', 'Proses pencairan dana sebesar Rp151.059 telah selesai. Silakan cek akun bank Anda.'));
ck('helper: case/spasi fleksibel = true', $isDisb('PENCAIRAN   DANA', ''));
ck('helper: pembayaran asli GoPay = false',
   !$isDisb('GoPay Merchant', 'Rp124.638 di Intermedia Network Solution.'));
ck('helper: kata pencairan saja = false', !$isDisb('Pencairan', 'dana masuk ke rekening'));
ck('helper: kosong = false', !$isDisb('', ''));

// Fixture pelanggan + tagihan UNPAID berkode (lahir 2026-11-01,
// generasi alokasi sah, sebelum semua event).
if ($mode === 'wg') {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'AUDIT80 Test','AUDIT80-Profile','audit80-test@example.invalid','6280000000000','audit80-fixture',$base,CURDATE(),'AUDIT80-fixture-tidak-dipakai',0,'UNPAID',0,'AUDIT80-FAKE','0')");
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('$idtrx',$pel,'AUDIT80 Test','AUDIT80-Profile',$base,'UNPAID',$kode,'2026-11-01 00:00:00')");
} else {
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pel,'AUDIT80 Test','AUDIT80-Profile','audit80-test@example.invalid','6280000000000','audit80-fixture',$base,CURDATE(),'AUDIT80-fixture-tidak-dipakai',0,'UNPAID',0,'AUDIT80-FAKE','0',NULL)");
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('$idtrx','AUDIT80-FAKE',$pel,'AUDIT80 Test','AUDIT80-Profile',$base,'2026-11-01',$base,'UNPAID',$kode)");
}
$targetId = (int)$db->insert_id;
ck('fixture tagihan terbuat', $targetId > 0);
tryq($db, "INSERT INTO $genT ($genCol,kode_unik,expected_nominal,kind,allocated_at) VALUES ($targetId,$kode,$amount,'alloc','2026-11-01 00:00:00')");
$findFn = $P . '_find_candidates';
$hits = $findFn($db, $amount);
ck('kandidat nominal fixture tepat 1 (fixture sendiri)',
   count($hits) === 1 && (int)$hits[0]['id'] === $targetId);

function mkLog($db, $logT, $suf, $amount, $title, $text, $nt) {
    $stmt = $db->prepare("INSERT INTO $logT (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,payload_json) VALUES ('AUDIT80','com.gojek.gopaymerchant',?,?,?,?,NOW(),?,'logged','{}')");
    $dk = 'AUDIT80-' . $suf;
    $stmt->bind_param('issss', $amount, $title, $text, $nt, $dk);
    $stmt->execute(); $id = (int)$db->insert_id; $stmt->close();
    return $id;
}
function targetState($db, $tbl, $targetId) { return q1($db, "SELECT status FROM $tbl WHERE id=$targetId")['status'] ?? '?'; }
function pelState($db, $pel) { return q1($db, "SELECT status_pembayaran,masa_aktif FROM pelanggan WHERE id_pelanggan=$pel"); }

// --- Skenario A: notif pencairan nominal persis sama (insiden Dudin).
$logDisb = mkLog($db, $logT, 'DISB', $amount,
    'Pencairan dana berhasil',
    'Proses pencairan dana sebesar Rp124.638 telah selesai. Silakan cek akun bank Anda.',
    '2026-12-16 21:00:00');
$matchFn = $P . '_match_notification';
$m = $matchFn($db, $logDisb);
echo "A hasil matcher: " . json_encode($m) . "\n";
ck('A matcher logged + disbursement=true', ($m['status'] ?? '') === 'logged' && !empty($m['disbursement']));
$row = q1($db, "SELECT match_status,matched_id_pelanggan,$matchedCol AS mt,applied_at,apply_note FROM $logT WHERE id=$logDisb");
ck('A baris log logged, matched NULL, applied NULL',
   $row['match_status'] === 'logged' && $row['matched_id_pelanggan'] === null && $row['mt'] === null && $row['applied_at'] === null);
ck('A catatan menyebut pencairan dana audit80', stripos((string)$row['apply_note'], 'pencairan dana') !== false);
ck('A tagihan tetap UNPAID', targetState($db, $tbl, $targetId) === 'UNPAID');
ck('A pemasukan tidak bertambah', qn($db, "SELECT COUNT(*) n FROM pemasukan") === $basePem);
$ps = pelState($db, $pel);
ck('A masa aktif tetap 0', (int)$ps['masa_aktif'] === 0);

// --- Skenario B: jalur operator atas baris pencairan ditolak.
$rematchFn = $P . '_rematch_log'; $forceFn = $P . '_force_match'; $resolveFn = $P . '_resolve_spent';
$r = $rematchFn($db, $logDisb, 'audit80-harness');
echo "B rematch: " . json_encode($r) . "\n";
ck('B rematch ditolak pencairan', empty($r['ok']) && empty($r['applied']) && stripos((string)($r['note'] ?? ''), 'pencairan dana') !== false);
$r = $forceFn($db, $logDisb, 'audit80-harness', 'AUDIT80-BUKTI-1', $targetId, '');
echo "B force-match: " . json_encode($r) . "\n";
ck('B force-match ditolak pencairan', empty($r['ok']) && empty($r['applied']) && stripos((string)($r['note'] ?? ''), 'pencairan dana') !== false);
$r = $resolveFn($db, $logDisb, 'audit80-harness', 'AUDIT80-BUKTI-2', $targetId, '');
echo "B resolve: " . json_encode($r) . "\n";
ck('B resolve ditolak pencairan', empty($r['ok']) && empty($r['applied']) && stripos((string)($r['note'] ?? ''), 'pencairan dana') !== false);
if ($mode === 'wg') {
    $r = paylist_manual_release($db, $logDisb, 'audit80-harness', 'AUDIT80-BUKTI-3', $targetId, '');
    echo "B manual-release: " . json_encode($r) . "\n";
    ck('B pelepasan manual ditolak pencairan', empty($r['applied']) && stripos((string)($r['note'] ?? ''), 'pencairan dana') !== false);
}
ck('B tagihan tetap UNPAID sesudah semua jalur operator', targetState($db, $tbl, $targetId) === 'UNPAID');
ck('B pemasukan tetap baseline', qn($db, "SELECT COUNT(*) n FROM pemasukan") === $basePem);

// --- Skenario C: pembayaran asli nominal sama settle tepat sekali.
$logPay = mkLog($db, $logT, 'PAY', $amount,
    'GoPay Merchant', 'Rp124.638 di Intermedia Network Solution.', '2026-12-16 21:01:00');
$m = $matchFn($db, $logPay);
echo "C hasil matcher: " . json_encode($m) . "\n";
ck('C matcher matched ke fixture', ($m['status'] ?? '') === 'matched');
$applyFn = $P . '_apply_payment';
$a = $applyFn($db, $logPay);
echo "C hasil apply: " . json_encode($a) . "\n";
ck('C apply applied', !empty($a['applied']));
ck('C tagihan PAID', targetState($db, $tbl, $targetId) === 'PAID');
ck('C pemasukan bertambah tepat 1', qn($db, "SELECT COUNT(*) n FROM pemasukan") === $basePem + 1);
$ps = pelState($db, $pel);
ck('C masa aktif 30', (int)$ps['masa_aktif'] === 30);
$a2 = $applyFn($db, $logPay);
ck('C apply kedua tidak kredit lagi', empty($a2['applied'])
   && qn($db, "SELECT COUNT(*) n FROM pemasukan") === $basePem + 1
   && (int)pelState($db, $pel)['masa_aktif'] === 30);
// Pencairan sesudah lunas (pola Sutarjo) juga tidak mengubah apa pun.
$logDisb2 = mkLog($db, $logT, 'DISB2', $amount,
    'Pencairan dana berhasil',
    'Proses pencairan dana sebesar Rp124.638 telah selesai. Silakan cek akun bank Anda.',
    '2026-12-16 21:02:00');
$m = $matchFn($db, $logDisb2);
ck('C pencairan sesudah lunas tetap logged disbursement',
   ($m['status'] ?? '') === 'logged' && !empty($m['disbursement'])
   && qn($db, "SELECT COUNT(*) n FROM pemasukan") === $basePem + 1);

// --- Cleanup fixture sendiri + verifikasi lestari.
$logIds = [$logDisb, $logPay, $logDisb2];
$il = implode(',', $logIds);
foreach (["{$P}_effect_outbox", "{$P}_alert_outbox", "{$P}_effect_failed_log",
          "{$P}_event_claims", "{$P}_spent_claims", "{$P}_receipt_claims",
          "{$P}_evidence_watch", "{$P}_evidence_bindings"] as $t) {
    tryq($db, "DELETE FROM $t WHERE log_id IN ($il)");
}
tryq($db, "DELETE FROM {$P}_mikrotik_provisioning WHERE id_pelanggan=$pel");
tryq($db, "DELETE FROM pemasukan WHERE id_pelanggan=$pel");
tryq($db, "DELETE FROM $genT WHERE $genCol=$targetId");
$db->query("DELETE FROM $tbl WHERE id=$targetId");
$db->query("DELETE FROM $logT WHERE id IN ($il)");
$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
ck('cleanup fixture bersih',
   qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=$pel") === 0
   && qn($db, "SELECT COUNT(*) n FROM $logT WHERE dedupe_key LIKE 'AUDIT80-%'") === 0
   && qn($db, "SELECT COUNT(*) n FROM $tbl WHERE idtrx='$idtrx'") === 0);
ck('akhir 918/919/920 lestari =3',
   qn($db, "SELECT COUNT(*) n FROM $logT WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);
ck('akhir pemasukan = baseline', qn($db, "SELECT COUNT(*) n FROM pemasukan") === $basePem);
ck('akhir total log = baseline', qn($db, "SELECT COUNT(*) n FROM $logT") === $baseLog);
echo "TOTAL PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
