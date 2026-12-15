<?php
// Audit60 B KPI staging: kohort sintetis ELIGIBLE terbaru +
// throughput manual. Definisi eligible ditetapkan SEBELUM run:
// kandidat UNPAID berkode unik, generasi alokasi lahir sebelum
// event, nominal persis expected dan unik (prakondisi tanpa
// kandidat/klaim/hold lain), notif_time tepercaya dan terbaru
// (event 5-50 menit lalu, received_at sekarang). Target owner:
// auto-settle >=95%, karantina <=5%, review <=24 jam, nol
// loss/double/wrong/unproven. Null-rate historis TIDAK dipakai.
// Kohort tidak-eligible (notif_time kosong) diukur terpisah untuk
// karantina + throughput manual release berbukti; waktu manusia
// operator tidak diukur (hanya waktu sistem + visibilitas antrean).
// Staging saja, fixture RUN, WA stub tidak disentuh, 918 lestari.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php'; $db = $conn;
$db->query("SET @paylist_writer_version = 2");
$r = $db->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment' AND COLUMN_NAME='nama_mitra'");
$isWg = (int)$r->fetch_assoc()['n'] > 0;
$P = $isWg ? 'paylist' : 'qris';
$INV = $isWg ? 'payment' : 'proforma';
$LOG = $isWg ? 'paylist_log' : 'qris_notif_log';
$MATCHCOL = $isWg ? 'matched_id_payment' : 'matched_id_proforma';
if ($isWg) { require_once '/var/www/html/paylist/paylist_match.php'; require_once '/var/www/html/paylist/paylist_apply.php'; }
else { require_once '/var/www/html/bayarQR/qris_match.php'; require_once '/var/www/html/bayarQR/qris_apply.php'; }
$RUN = 'A60K' . date('His') . random_int(100, 999);
$N_ELIG = 60; $N_MANUAL = 20;
$pass = 0; $fail = 0;
function cek($label, $cond, $detail = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
    else { $fail++; echo "FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function tryQ($db, $s) { try { $db->query($s); } catch (Throwable $e) {} }
function expNom($b, $k) { return $b + (int)ceil($b * 0.007) + $k; }
function tsRecv($isWg, $t) { return $isWg ? date('Y-m-d H:i:s', $t) : gmdate('Y-m-d H:i:s', $t); }
function tsNotif($t) { return (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d H:i:s'); }
$snap918 = fn() => qn($db, "SELECT COUNT(*) n FROM $LOG WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL");
$pelBase = $isWg ? 955270000 + (crc32($RUN) % 5000) : 999990000 + (crc32($RUN) % 5000);
function mkPel($db, $isWg, $id) {
    tryQ($db, "DELETE FROM pelanggan WHERE id_pelanggan=$id");
    if (qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=$id") > 0) { $db->query("UPDATE pelanggan SET masa_aktif=0, status_pembayaran='UNPAID' WHERE id_pelanggan=$id"); return; }
    if ($isWg) $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES ($id,'A60K Test','New Family 7Mbps','a60k$id@example.invalid','','2026-01-01','x','UNPAID','',0,0)");
    else $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A60K Test','A60K-Profile','','','a60k-" . substr((string)$id, -3) . "',100000,CURDATE(),'x',0,'UNPAID',0,'A60K-NONE','0',NULL)");
}
function mkCand($db, $isWg, $RUN, $pel, $suf, $base, $kode, $birthTs) {
    $amt = expNom($base, $kode);
    if ($isWg) {
        $w = date('Y-m-d H:i:s', $birthTs);
        $db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('A60K Test','A60K-TRX-$RUN-$suf','UNPAID',$pel,'New Family 7Mbps',$base,$kode,'$w')");
        $pid = (int)$db->insert_id;
        $g = date('Y-m-d H:i:s', $birthTs);
        $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$g')");
    } else {
        $tgl = gmdate('Y-m-d', $birthTs);
        $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A60K-$RUN-$suf','A60K-NONE',$pel,'A60K Test','A60K-Profile',$base,'$tgl',$base,'UNPAID',$kode)");
        $pid = (int)$db->insert_id;
        $w = gmdate('Y-m-d H:i:s', $birthTs);
        $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A60K Test','INV-A60K-$RUN-$suf','A60K-REF','UNPAID',$pel,'A60K-Profile',$base,'$w','Midtrans')");
        $db->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,$kode,$amt,'alloc','$w')");
    }
    return $pid;
}
function mkLog($db, $isWg, $RUN, $suf, $amt, $eventTs) {
    $recv = tsRecv($isWg, time());
    $nt = $eventTs === null ? "''" : "'" . tsNotif($eventTs) . "'";
    $text = $db->real_escape_string("Pembayaran A60K$suf Rp$amt");
    if ($isWg) $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status) VALUES ('a60k','com.gojek.gopaymerchant',$amt,'A60K notif $suf','$text',$nt,'$recv','A60K-$RUN-$suf','logged')");
    else $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,payload_json) VALUES ('A60K','com.gojek.gopaymerchant',$amt,'Pembayaran QRIS statis diterima','$text',$nt,'$recv','A60K-$RUN-$suf','logged','{}')");
    return (int)$db->insert_id;
}
function clean($db, $isWg, $RUN, $pelBase) {
    $in = fn($a) => $a ? implode(',', array_map('intval', $a)) : '0';
    if ($isWg) {
        $pids = []; $r = $db->query("SELECT id FROM payment WHERE idtrx LIKE 'A60K-TRX-%'"); while ($x = $r->fetch_assoc()) $pids[] = (int)$x['id'];
        if ($pids) { tryQ($db, "DELETE FROM paylist_allocation_generations WHERE payment_id IN (" . $in($pids) . ")"); tryQ($db, "DELETE FROM paylist_callback_allocations WHERE target_id IN (" . $in($pids) . ")"); }
        $ids = []; $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A60K-%'"); while ($x = $r->fetch_assoc()) $ids[] = (int)$x['id'];
        foreach (['paylist_effect_outbox','paylist_alert_outbox','paylist_mikrotik_provisioning','paylist_receipt_claims','paylist_legacy_quarantine_claims','paylist_manual_releases','paylist_evidence_bindings','paylist_evidence_watch','paylist_event_claims'] as $t)
            tryQ($db, "DELETE FROM $t WHERE log_id IN (" . $in($ids) . ")");
        tryQ($db, "DELETE FROM paylist_spent_claims WHERE log_id IN (" . $in($ids) . ") OR payment_id IN (" . $in($pids) . ")");
        $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A60K-TRX-%'");
        $db->query("DELETE FROM pemasukan_hotspot WHERE idtrx LIKE 'A60K-TRX-%'");
        $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A60K-%'");
        $db->query("DELETE FROM payment WHERE idtrx LIKE 'A60K-TRX-%'");
    } else {
        $pids = []; $r = $db->query("SELECT id FROM proforma WHERE idtrx LIKE 'PRO-A60K-%'"); while ($x = $r->fetch_assoc()) $pids[] = (int)$x['id'];
        if ($pids) {
            tryQ($db, "DELETE FROM qris_allocation_generations WHERE proforma_id IN (" . $in($pids) . ")");
            tryQ($db, "DELETE FROM qris_callback_allocations WHERE target_id IN (" . $in($pids) . ")");
            tryQ($db, "DELETE FROM qris_spent_claims WHERE proforma_id IN (" . $in($pids) . ")");
        }
        $ids = []; $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A60K-%'"); while ($x = $r->fetch_assoc()) $ids[] = (int)$x['id'];
        foreach (['qris_spent_claims','qris_event_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox','qris_legacy_quarantine_claims'] as $t)
            tryQ($db, "DELETE FROM $t WHERE log_id IN (" . $in($ids) . ")");
        $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A60K-%'");
        $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-A60K-%'");
        $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A60K-%'");
        $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A60K-%'");
        tryQ($db, "DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan BETWEEN $pelBase AND " . ($pelBase + 99));
    }
    for ($try = 0; $try < 5; $try++) { try { $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN $pelBase AND " . ($pelBase + 99)); break; } catch (Throwable $e) { usleep(200000); } }
}
clean($db, $isWg, $RUN, $pelBase);
$effTbl = $isWg ? 'paylist_effect_outbox' : 'qris_effect_outbox';
$alTbl = $isWg ? 'paylist_alert_outbox' : 'qris_alert_outbox';
$eff0 = qn($db, "SELECT COUNT(*) n FROM $effTbl"); $al0 = qn($db, "SELECT COUNT(*) n FROM $alTbl");
echo "RUN $RUN billing=" . ($isWg ? 'warganet' : 'deV2') . " effect=$eff0 alert=$al0\n";
cek('awal 918/919/920 utuh', $snap918() === 3);
$findFn = $P . '_find_candidates'; $holdFn = $P . '_manual_ledger_hold';
$rematchFn = $P . '_rematch_log'; $forceFn = $P . '_force_match';
$eligible = 0; $excludedCollision = 0; $auto = 0; $quar = 0; $loss = 0; $wrong = 0; $unproven = 0;
$dur = []; $settledIds = [];
$t0all = microtime(true);
for ($i = 0; $i < $N_ELIG; $i++) {
    $pel = $pelBase + $i; mkPel($db, $isWg, $pel);
    $base = 960000 + $i * 211 + (crc32($RUN) % 5000);
    $kode = $isWg ? 60 + ($i % 130) : 210 + ($i % 300);
    $amt = expNom($base, $kode);
    // prakondisi eligible: nominal bebas kandidat/klaim/hold lain
    $tries = 0;
    while ((count($findFn($db, $amt)) > 0 || $holdFn($db, $amt) !== null) && $tries < 20) {
        $excludedCollision++; $base += 100003; $amt = expNom($base, $kode); $tries++;
    }
    if ($tries >= 20) { echo "E$i nominal tak bebas, dilewati pra-eligible\n"; continue; }
    $eventTs = time() - (300 + ($i % 46) * 60); // 5-50 menit lalu
    $pid = mkCand($db, $isWg, $RUN, $pel, 'E' . $i, $base, $kode, $eventTs - 3600);
    $lid = mkLog($db, $isWg, $RUN, 'E' . $i, $amt, $eventTs);
    $eligible++;
    $t0 = microtime(true);
    $rm = $rematchFn($db, $lid, 'a60k-harness');
    $dur[] = (microtime(true) - $t0) * 1000;
    $lg = q1($db, "SELECT match_status,$MATCHCOL AS mid,applied_at,notif_time,apply_note FROM $LOG WHERE id=$lid");
    $invSt = q1($db, "SELECT status FROM $INV WHERE id=$pid")['status'] ?? '?';
    $masukN = qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='" . ($isWg ? "A60K-TRX-$RUN-E$i" : "INV-A60K-$RUN-E$i") . "'");
    if (!empty($rm['applied']) && $invSt === 'PAID' && $masukN === 1) {
        $auto++; $settledIds[] = [$lid, $pid, $pel, $i];
        if ((int)($lg['mid'] ?? 0) !== $pid) $wrong++;
        if (empty($lg['notif_time'])) $unproven++;
    } elseif ($lg['match_status'] === 'logged' && $lg['applied_at'] === null && $masukN === 0) {
        $quar++; echo "E$i karantina note=" . substr((string)$lg['apply_note'], 0, 120) . "\n";
    } else {
        $loss++; echo "E$i LOSS rm=" . json_encode($rm) . " inv=$invSt masuk=$masukN lg=" . json_encode($lg) . "\n";
    }
}
$wallElig = microtime(true) - $t0all;
sort($dur); $p50 = $dur ? $dur[intdiv(count($dur), 2)] : 0; $p95 = $dur ? $dur[min(count($dur) - 1, (int)floor(count($dur) * 0.95))] : 0; $mx = $dur ? max($dur) : 0;
$autoRate = $eligible ? $auto / $eligible * 100 : 0;
$quarRate = $eligible ? $quar / $eligible * 100 : 0;
echo sprintf("KPI-ELIGIBLE n=%d auto=%d (%.2f%%) karantina=%d (%.2f%%) loss=%d wrong=%d unproven=%d excluded_collision_pra=%d wall=%.2fs rematch p50=%.1fms p95=%.1fms max=%.1fms\n",
    $eligible, $auto, $autoRate, $quar, $quarRate, $loss, $wrong, $unproven, $excludedCollision, $wallElig, $p50, $p95, $mx);
cek('KPI auto-settle eligible >=95%', $eligible === $N_ELIG && $autoRate >= 95, sprintf('%.2f%% %d/%d', $autoRate, $auto, $eligible));
cek('KPI karantina eligible <=5%', $quarRate <= 5, sprintf('%.2f%% %d/%d', $quarRate, $quar, $eligible));
cek('KPI nol loss/wrong/unproven pada kohort eligible', $loss === 0 && $wrong === 0 && $unproven === 0);
// double: rematch ulang semua log settled, pemasukan tetap 1, masa tetap 30
$double = 0;
foreach ($settledIds as [$lid, $pid, $pel, $i]) {
    $rematchFn($db, $lid, 'a60k-harness-replay-cek');
    $masukN = qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='" . ($isWg ? "A60K-TRX-$RUN-E$i" : "INV-A60K-$RUN-E$i") . "'");
    $masa = (int)(q1($db, "SELECT masa_aktif FROM pelanggan WHERE id_pelanggan=$pel")['masa_aktif'] ?? -1);
    if ($masukN !== 1 || $masa !== 30) { $double++; echo "E$i double masuk=$masukN masa=$masa\n"; }
}
cek('KPI nol double sesudah rematch ulang kohort settled', $double === 0, "double=$double dari " . count($settledIds));

// --- Kohort tidak-eligible: karantina + throughput manual ---
$qIds = []; $manualItems = [];
for ($i = 0; $i < $N_MANUAL; $i++) {
    $pel = $pelBase + 60 + $i; mkPel($db, $isWg, $pel);
    $base = 940000 + $i * 307 + (crc32($RUN) % 4000);
    $kode = $isWg ? 65 + ($i % 120) : 220 + ($i % 280);
    $amt = expNom($base, $kode); $tries = 0;
    while ((count($findFn($db, $amt)) > 0 || $holdFn($db, $amt) !== null) && $tries < 20) { $base += 100003; $amt = expNom($base, $kode); $tries++; }
    $pid = mkCand($db, $isWg, $RUN, $pel, 'M' . $i, $base, $kode, time() - 7200);
    $lid = mkLog($db, $isWg, $RUN, 'M' . $i, $amt, null); // notif_time kosong
    $rm = $rematchFn($db, $lid, 'a60k-harness');
    $lg = q1($db, "SELECT match_status,applied_at,apply_note FROM $LOG WHERE id=$lid");
    if (empty($rm['applied']) && $lg['match_status'] === 'logged' && $lg['applied_at'] === null) {
        $qIds[] = $lid; $manualItems[] = [$lid, $pid, $pel, $i, $amt];
    } else echo "M$i bukan karantina rm=" . json_encode($rm) . "\n";
}
$qVisible = $qIds ? qn($db, "SELECT COUNT(*) n FROM $LOG WHERE id IN (" . implode(',', $qIds) . ") AND match_status='logged' AND applied_at IS NULL AND apply_note LIKE '%notif_time kosong%'") : 0;
echo "KARANTINA-TIDAK-ELIGIBLE n=$N_MANUAL karantina=" . count($qIds) . " visible=$qVisible\n";
cek('kohort notif kosong seluruhnya karantina terlihat durable', count($qIds) === $N_MANUAL && $qVisible === $N_MANUAL);
// throughput manual release berbukti (waktu sistem per item)
$mdur = []; $manualOk = 0; $manualDouble = 0;
$t0m = microtime(true);
foreach ($manualItems as [$lid, $pid, $pel, $i, $amt]) {
    $bukti = 'A60KBUKTI' . $amt;
    $t0 = microtime(true);
    $f = $isWg ? $forceFn($db, $lid, 'a60k-operator', $bukti, $pid, 'gopay')
               : $forceFn($db, $lid, 'a60k-operator', 'bukti a60k ' . $amt, $pid, 'lainnya');
    $mdur[] = (microtime(true) - $t0) * 1000;
    $masukN = qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='" . ($isWg ? "A60K-TRX-$RUN-M$i" : "INV-A60K-$RUN-M$i") . "'");
    if (!empty($f['applied']) && $masukN === 1) $manualOk++; else echo "M$i manual gagal " . json_encode($f) . " masuk=$masukN\n";
    $f2 = $isWg ? $forceFn($db, $lid, 'a60k-operator', $bukti, $pid, 'gopay')
                : $forceFn($db, $lid, 'a60k-operator', 'bukti a60k ' . $amt, $pid, 'lainnya');
    $masuk2 = qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='" . ($isWg ? "A60K-TRX-$RUN-M$i" : "INV-A60K-$RUN-M$i") . "'");
    if ($masuk2 !== 1) $manualDouble++;
}
$wallManual = microtime(true) - $t0m;
sort($mdur); $mp50 = $mdur ? $mdur[intdiv(count($mdur), 2)] : 0; $mmx = $mdur ? max($mdur) : 0;
$perHour = $wallManual > 0 ? count($manualItems) / $wallManual * 3600 : 0;
echo sprintf("THROUGHPUT-MANUAL-SISTEM n=%d ok=%d wall=%.2fs per_item_p50=%.1fms max=%.1fms kapasitas_sistem=%.0f item/jam (tanpa waktu manusia)\n",
    count($manualItems), $manualOk, $wallManual, $mp50, $mmx, $perHour);
cek('manual release berbukti tepat sekali seluruh kohort karantina', $manualOk === $N_MANUAL && $manualDouble === 0,
    "ok=$manualOk double=$manualDouble");
cek('review sistem karantina jauh di bawah 24 jam (visibilitas+release sistem; manusia NOT RUN)',
    $wallManual < 86400 && $qVisible === $N_MANUAL, sprintf('wall=%.2fs', $wallManual));

$eff1 = qn($db, "SELECT COUNT(*) n FROM $effTbl"); $al1 = qn($db, "SELECT COUNT(*) n FROM $alTbl");
echo "effect $eff0->$eff1 alert $al0->$al1 (antrean lama tidak di-flush harness ini)\n";
cek('akhir 918/919/920 utuh', $snap918() === 3);
clean($db, $isWg, $RUN, $pelBase);
$sisa = qn($db, "SELECT COUNT(*) n FROM $LOG WHERE dedupe_key LIKE 'A60K-%'")
      + qn($db, "SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan BETWEEN $pelBase AND " . ($pelBase + 99));
echo "sisa fixture=$sisa\n";
cek('fixture KPI bersih sesudah cleanup', $sisa === 0);
echo "HASIL $pass PASS / $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
