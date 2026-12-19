<?php
// Audit60 B harness D36: deadline snapshot expired_at UTC + config
// efektif saat expiry (boundary persis, transisi tertunda, backfill
// riwayat, tanpa perpanjangan retroaktif), caller by-ID konfigurasi
// billing terautentikasi + otorisasi tenant, held tanpa deadline
// lestari. Staging saja, fixture RUN, 918/919/920 lestari.
// Catatan simulasi: effective_from riwayat fixture digeser ke masa
// lalu sesudah set_retention nyata, untuk mensimulasikan riwayat
// config yang sudah berjalan; jalur baca/backfill yang diuji nyata.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php'; $db = $conn;
$db->query("SET @paylist_writer_version = 2");
$r = $db->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment' AND COLUMN_NAME='nama_mitra'");
$isWg = (int)$r->fetch_assoc()['n'] > 0;
$P = $isWg ? 'paylist' : 'qris';
$INV = $isWg ? 'payment' : 'proforma';
$LOG = $isWg ? 'paylist_log' : 'qris_notif_log';
if ($isWg) { require_once '/var/www/html/paylist/paylist_match.php'; require_once '/var/www/html/paylist/paylist_apply.php'; }
else { require_once '/var/www/html/bayarQR/qris_match.php'; require_once '/var/www/html/bayarQR/qris_apply.php'; }
$F = function($n) use ($P) { return $P . '_d36_' . $n; };
$RUN = 'A60B' . date('His') . random_int(100, 999);
$pass = 0; $fail = 0;
function cek($label, $cond, $detail = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
    else { $fail++; echo "FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}
function q1($db, $sql, $types = '', ...$args) {
    $st = $db->prepare($sql); if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute(); $r = $st->get_result()->fetch_assoc(); $st->close(); return $r;
}
$snap918 = function() use ($db, $LOG) {
    $r = $db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM $LOG WHERE id IN (918,919,920) ORDER BY id");
    $o = []; while ($x = $r->fetch_assoc()) $o[] = $x; return json_encode($o);
};
$snap0 = $snap918();
$held0 = (int)q1($db, "SELECT COUNT(*) n FROM $INV WHERE status='EXPIRED' AND kode_unik IS NOT NULL AND retention_deadline_utc IS NULL")['n'];
$pelIds = []; $payIds = []; $mids = []; $tenants = []; $seq = 0;
function buatPel($db, $RUN, $isWg, &$seq, &$pelIds) {
    $seq++; $id = ($isWg ? 958300000 : 999999100) + (crc32($RUN) % ($isWg ? 600000 : 150)) + $seq * 13;
    while ((int)q1($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=?", 'i', $id)['n'] > 0) $id++;
    $nama = $RUN . ' Pel ' . $seq;
    if ($isWg) {
        $st = $db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES (?,?, 'New Family 7Mbps', ?, '', '2026-01-01', 'x', 'UNPAID', '', 0, 0)");
        $email = strtolower($RUN) . $seq . '@example.invalid'; $st->bind_param('iss', $id, $nama, $email);
    } else {
        $st = $db->prepare("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES (?,?, 'A60-Profile', '', '', ?, 100000, CURDATE(), 'x', 0, 'UNPAID', 0, 'A60-NONE', '0', NULL)");
        $user = 'a60-' . $id; $st->bind_param('iss', $id, $nama, $user);
    }
    $st->execute(); $st->close(); $pelIds[] = $id; return [$id, $nama];
}
function buatPay($db, $RUN, $isWg, $pelId, $nama, $status, $base, $kode, $merchant, &$seq, &$payIds) {
    $seq++;
    if ($isWg) {
        $idtrx = $RUN . '-TRX-' . $seq;
        $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,nama_mitra,waktu) VALUES (?,?,?,?, 'New Family 7Mbps', ?,?,?, '2026-12-01 00:00:00')");
        $st->bind_param('ssssiis', $nama, $idtrx, $status, $pelId, $base, $kode, $merchant);
        $st->execute(); $id = (int)$st->insert_id; $st->close();
    } else {
        $idtrx = 'PRO-' . $RUN . '-' . $seq;
        $router = $merchant ?? 'A60-NONE';
        $st = $db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES (?,?,?,?, 'A60-Profile', ?, '2026-12-01', ?,?,?)");
        $st->bind_param('ssisiisi', $idtrx, $router, $pelId, $nama, $base, $base, $status, $kode);
        $st->execute(); $id = (int)$st->insert_id; $st->close();
        $inv = 'INV-' . $RUN . '-' . $seq;
        $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES (?,?,'A60-REF',?,?, 'A60-Profile', ?, '2026-12-01 00:00:00', 'Midtrans')");
        $st->bind_param('sssii', $nama, $inv, $status, $pelId, $base);
        $st->execute(); $st->close();
    }
    $payIds[] = $id; return $id;
}
// set_retention nyata lalu geser effective riwayat+config fixture
function riwayat($db, $F, $mid, array $versi) {
    // $versi: [[days, effectiveTs], ...] berurutan versi naik
    $last = null;
    foreach ($versi as [$days, $eff]) {
        $last = $F('set_retention')($db, $mid, $days, 'a60');
        if (empty($last['ok'])) return $last;
        $effUtc = gmdate('Y-m-d H:i:s', $eff);
        $st = $db->prepare("UPDATE paylist_retention_config_history SET effective_from_utc=? WHERE merchant_id=? AND config_version=?");
        $st->bind_param('ssi', $effUtc, $mid, $last['config_version']); $st->execute(); $st->close();
        $st = $db->prepare("UPDATE paylist_retention_config SET effective_from_utc=?, updated_at_utc=? WHERE merchant_id=?");
        $st->bind_param('sss', $effUtc, $effUtc, $mid); $st->execute(); $st->close();
    }
    return $last;
}
function invRow($db, $INV, $id) {
    return q1($db, "SELECT id,status,kode_unik,expired_at,code_retired_at,merchant_id_snapshot,retention_days_snapshot,retention_config_version_snapshot,retention_deadline_utc,retention_snapshot_source FROM $INV WHERE id=?", 'i', $id);
}
$now = time();
try {
echo "RUN $RUN billing=" . ($isWg ? 'warganet' : 'deV2') . " held_awal=$held0\n";
cek('awal 918/919/920 logged/null', strpos($snap0, '"logged"') !== false && strpos($snap0, '"applied_at":null') !== false);

// --- 1. Boundary persis deadline ---
$nameA = $RUN . '-A'; $idA = $F('create_merchant')($db, $nameA, 'a60'); $mids[] = $idA;
$expA = $now - 3600;
riwayat($db, $F, $idA, [[7, $expA - 86400]]);
$histN = (int)q1($db, "SELECT COUNT(*) n FROM paylist_retention_config_history WHERE merchant_id=?", 's', $idA)['n'];
cek('set_retention menulis riwayat config', $histN === 1, "history=$histN");
[$pel, $nama] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$invA = buatPay($db, $RUN, $isWg, $pel, $nama, 'UNPAID', 710000, 711, $nameA, $seq, $payIds);
cek('mark_expired by-ID expired_at UTC eksplisit', $F('mark_expired')($db, $invA, gmdate('Y-m-d H:i:s', $expA), $idA) === true);
$rowA = invRow($db, $INV, $invA); $dlA = $expA + 7 * 86400;
cek('deadline snapshot = expired_at UTC + 7 hari persis',
    $rowA['expired_at'] === gmdate('Y-m-d H:i:s', $expA) && $rowA['retention_deadline_utc'] === gmdate('Y-m-d H:i:s', $dlA)
    && (int)$rowA['retention_days_snapshot'] === 7 && $rowA['merchant_id_snapshot'] === $idA,
    "expired={$rowA['expired_at']} deadline={$rowA['retention_deadline_utc']}");
cek('boundary deadline-1 eligible+held true',
    $F('row_eligible')($db, $rowA, $dlA - 1) === true && $F('row_held')($db, $rowA, $dlA - 1) === true);
cek('boundary tepat deadline eligible+held false',
    $F('row_eligible')($db, $rowA, $dlA) === false && $F('row_held')($db, $rowA, $dlA) === false);
cek('boundary expired_at tepat eligible true, expired-1 false',
    $F('row_eligible')($db, $rowA, $expA) === true && $F('row_eligible')($db, $rowA, $expA - 1) === false);
$db->begin_transaction();
try { $retBefore = $F('retire_one')($db, $invA, $dlA - 1); $db->commit(); }
catch (Throwable $e) { $db->rollback(); $retBefore = null; }
cek('retire deadline-1 ditolak', $retBefore === false);
$db->begin_transaction();
try { $retAt = $F('retire_one')($db, $invA, $dlA); $db->commit(); }
catch (Throwable $e) { $db->rollback(); $retAt = null; echo "retire err " . $e->getMessage() . "\n"; }
cek('retire tepat deadline berhasil', $retAt === true);

// --- 2. Transisi tertunda: config saat expiry, bukan terkini ---
$nameB = $RUN . '-B'; $idB = $F('create_merchant')($db, $nameB, 'a60'); $mids[] = $idB;
$expB = $now - 10 * 86400;
riwayat($db, $F, $idB, [[7, $now - 20 * 86400], [90, $now - 86400]]);
$cfgAt = $F('retention_config_at')($db, $idB, $expB);
cek('config_at expiry lama = 7 hari walau config kini 90',
    $cfgAt !== null && $cfgAt['days'] === 7, json_encode($cfgAt));
[$pel, $nama] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$invB = buatPay($db, $RUN, $isWg, $pel, $nama, 'PENDING', 720000, 712, $nameB, $seq, $payIds);
cek('mark_expired tertunda (expired 10 hari lalu) berhasil', $F('mark_expired')($db, $invB, $expB, $idB) === true);
$rowB = invRow($db, $INV, $invB);
cek('deadline tertunda tanpa perpanjangan retroaktif (expired+7, bukan +90)',
    $rowB['retention_deadline_utc'] === gmdate('Y-m-d H:i:s', $expB + 7 * 86400) && (int)$rowB['retention_days_snapshot'] === 7,
    "deadline={$rowB['retention_deadline_utc']}");
cek('baris tertunda sudah lewat deadline: tidak eligible sekarang', $F('row_eligible')($db, $rowB, $now) === false);

// --- 3. Boundary effective config persis ---
$nameC = $RUN . '-C'; $idC = $F('create_merchant')($db, $nameC, 'a60'); $mids[] = $idC;
$expC = $now - 10 * 86400;
riwayat($db, $F, $idC, [[7, $now - 20 * 86400], [14, $expC]]);
$cfgExact = $F('retention_config_at')($db, $idC, $expC);
$cfgBefore = $F('retention_config_at')($db, $idC, $expC - 1);
cek('boundary effective persis = config baru; 1 detik sebelum = config lama',
    $cfgExact !== null && $cfgExact['days'] === 14 && $cfgBefore !== null && $cfgBefore['days'] === 7,
    "exact=" . ($cfgExact['days'] ?? 'null') . " before=" . ($cfgBefore['days'] ?? 'null'));

// --- 4. Backfill riwayat, tanpa perpanjangan ---
[$pel, $nama] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$invD = buatPay($db, $RUN, $isWg, $pel, $nama, 'EXPIRED', 730000, 713, $nameB, $seq, $payIds);
$F('snapshot_merchant_by_id')($db, $invD, $idB, 'a60');
$db->query("UPDATE $INV SET expired_at='" . gmdate('Y-m-d H:i:s', $expB) . "' WHERE id=$invD");
cek('backfill deadline dari riwayat saat expiry berhasil', $F('backfill_deadline')($db, $invD) === true);
$rowD = invRow($db, $INV, $invD);
cek('backfill = expired+7 (config kini 90 tidak memanjangkan)',
    $rowD['retention_deadline_utc'] === gmdate('Y-m-d H:i:s', $expB + 7 * 86400)
    && $rowD['retention_snapshot_source'] === 'backfill-a60', "deadline={$rowD['retention_deadline_utc']}");
cek('backfill kedua ditolak (deadline immutable)', $F('backfill_deadline')($db, $invD) === false);

// --- 5. Tanpa riwayat menutupi: held lestari ---
$nameE = $RUN . '-E'; $idE = $F('create_merchant')($db, $nameE, 'a60'); $mids[] = $idE;
riwayat($db, $F, $idE, [[90, $now - 86400]]);
[$pel, $nama] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$invE = buatPay($db, $RUN, $isWg, $pel, $nama, 'EXPIRED', 740000, 714, $nameE, $seq, $payIds);
$F('snapshot_merchant_by_id')($db, $invE, $idE, 'a60');
$db->query("UPDATE $INV SET expired_at='" . gmdate('Y-m-d H:i:s', $expB) . "' WHERE id=$invE");
cek('backfill tanpa riwayat menutupi expiry ditolak', $F('backfill_deadline')($db, $invE) === false);
$rowE = invRow($db, $INV, $invE);
cek('baris held tanpa deadline lestari (held true, eligible false, deadline null)',
    $rowE['retention_deadline_utc'] === null && $F('row_held')($db, $rowE, $now) === true
    && $F('row_eligible')($db, $rowE, $now) === false);
cek('mark_expired tanpa bukti config saat expiry ditolak fail-closed', (function() use ($db, $F, $RUN, $isWg, &$seq, &$pelIds, &$payIds, $nameE, $idE, $expB) {
    [$p2, $n2] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
    $i2 = buatPay($db, $RUN, $isWg, $p2, $n2, 'UNPAID', 745000, 715, $nameE, $seq, $payIds);
    return $F('mark_expired')($db, $i2, $expB, $idE) === false;
})());

// --- 6. Penolakan mark_expired invalid ---
[$pel, $nama] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$invF = buatPay($db, $RUN, $isWg, $pel, $nama, 'UNPAID', 750000, 716, $nameA, $seq, $payIds);
cek('mark_expired expired_at masa depan ditolak', $F('mark_expired')($db, $invF, $now + 3600, $idA) === false);
cek('mark_expired expired_at invalid ditolak', $F('mark_expired')($db, $invF, 'kemarin', $idA) === false);
cek('mark_expired merchant tak terdaftar ditolak', $F('mark_expired')($db, $invF, $now - 60, 'mid_' . str_repeat('0', 32)) === false);

// --- 7. Tenant: caller by-ID konfigurasi billing terautentikasi ---
$nameG = $RUN . '-G'; $idG = $F('create_merchant')($db, $nameG, 'a60'); $mids[] = $idG;
$nameH = $RUN . '-H'; $idH = $F('create_merchant')($db, $nameH, 'a60'); $mids[] = $idH;
$tenG = $RUN . '-tenant-g'; $tenH = $RUN . '-tenant-h'; $tenants[] = $tenG; $tenants[] = $tenH;
cek('bind merchant-tenant eksplisit', $F('bind_merchant_tenant')($db, $idG, $tenG, 'a60') === true
    && $F('bind_merchant_tenant')($db, $idH, $tenH, 'a60') === true);
cek('bind merchant tak terdaftar ditolak', $F('bind_merchant_tenant')($db, 'mid_' . str_repeat('1', 32), $tenG, 'a60') === false);
cek('merchant dari konfigurasi billing tenant = ID terikat',
    $F('merchant_id_from_billing_config')($db, $tenG) === $idG);
cek('tenant tak terikat fail-closed', $F('merchant_id_from_billing_config')($db, $RUN . '-tenant-asing') === null);
// pembuat invoice: invoice label tenant G, propagasi tenant G
[$pel, $nama] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$invG = buatPay($db, $RUN, $isWg, $pel, $nama, 'UNPAID', 760000, 717, $nameG, $seq, $payIds);
cek('propagasi pembuat invoice tenant sah = merchant terikat',
    $F('propagate_invoice_merchant')($db, $invG, $tenG) === $idG
    && invRow($db, $INV, $invG)['merchant_id_snapshot'] === $idG);
// lintas-tenant: invoice label G dipropagasi tenant H
[$pel, $nama] = buatPel($db, $RUN, $isWg, $seq, $pelIds);
$invX = buatPay($db, $RUN, $isWg, $pel, $nama, 'UNPAID', 765000, 718, $nameG, $seq, $payIds);
cek('propagasi lintas-tenant ditolak, snapshot tetap kosong',
    $F('propagate_invoice_merchant')($db, $invX, $tenH) === null
    && invRow($db, $INV, $invX)['merchant_id_snapshot'] === null);
cek('snapshot by-ID tenant salah ditolak',
    $F('snapshot_merchant_by_id_tenant')($db, $invX, $idH, $tenG) === null);
cek('snapshot by-ID tenant sah tetapi label invoice tenant lain ditolak',
    $F('snapshot_merchant_by_id_tenant')($db, $invX, $idH, $tenH) === null);
cek('propagasi tenant sah sesudah percobaan lintas tetap jalan',
    $F('propagate_invoice_merchant')($db, $invX, $tenG) === $idG);
cek('propagasi tenant lain atas snapshot existing ditolak tak ditimpa',
    $F('propagate_invoice_merchant')($db, $invX, $tenH) === null
    && invRow($db, $INV, $invX)['merchant_id_snapshot'] === $idG);
// tenant ambigu: satu tenant dua merchant
$tenAmb = $RUN . '-tenant-amb'; $tenants[] = $tenAmb;
$F('bind_merchant_tenant')($db, $idG, $tenAmb, 'a60');
$F('bind_merchant_tenant')($db, $idH, $tenAmb, 'a60');
cek('tenant ambigu dua merchant fail-closed', $F('merchant_id_from_billing_config')($db, $tenAmb) === null);

$held1 = (int)q1($db, "SELECT COUNT(*) n FROM $INV WHERE status='EXPIRED' AND kode_unik IS NOT NULL AND retention_deadline_utc IS NULL")['n'];
cek('held existing tanpa deadline lestari (selisih hanya fixture invE)',
    $held1 === $held0 + 1, "held $held0->$held1");
cek('akhir 918/919/920 tidak berubah', $snap918() === $snap0);
} catch (Throwable $e) {
    $fail++; echo "FAIL exception " . get_class($e) . ": " . substr($e->getMessage(), 0, 240) . "\n";
} finally {
    try {
        $db->query("SET @paylist_writer_version = 2");
        foreach ($payIds as $pid) {
            $db->query("DELETE FROM paylist_code_tombstone WHERE invoice_id = " . (int)$pid);
            $db->query("DELETE FROM $INV WHERE id = " . (int)$pid);
            if (!$isWg) $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-$RUN-%'");
        }
        foreach ($pelIds as $pid) $db->query("DELETE FROM pelanggan WHERE id_pelanggan = " . (int)$pid);
        foreach (array_unique(array_filter($mids)) as $mid) {
            foreach (['paylist_retention_config_history', 'paylist_retention_config', 'paylist_merchant_tenant'] as $t) {
                $st = $db->prepare("DELETE FROM $t WHERE merchant_id = ?");
                $st->bind_param('s', $mid); $st->execute(); $st->close();
            }
        }
        echo "cleanup fixture selesai pay=" . count($payIds) . " pel=" . count($pelIds) . " (registry/alias fixture append-only tertinggal)\n";
    } catch (Throwable $e) { echo "cleanup err " . get_class($e) . "\n"; }
}
$heldEnd = (int)q1($db, "SELECT COUNT(*) n FROM $INV WHERE status='EXPIRED' AND kode_unik IS NOT NULL AND retention_deadline_utc IS NULL")['n'];
echo "held akhir=$heldEnd (awal $held0)\n";
echo "HASIL $pass PASS / $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
