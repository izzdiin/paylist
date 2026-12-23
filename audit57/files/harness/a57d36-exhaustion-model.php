<?php
// Audit57 D36 — model exhaustion pool kode/nominal tombstone permanen.
// READ-ONLY terhadap DB staging. Tanpa TTL deletion/release: tombstone
// nominal hanya bertambah (monoton), jadi kapasitas per base menyusut
// permanen. Pool BERSAMA lintas merchant: merchant_key hanya memilih
// retensi; kode terpegang (held) memblokir kode itu untuk semua base,
// tombstone/deny memblokir nominal persis (untuk base tertentu setara
// memblokir satu kode kandidat). Kapasitas per base = jumlah kode
// c=1..999 dengan (base+fee+c)%1000 di kelas modulo billing:
// warganet 059..199 (140/141, tergantung residu yang hilang karena
// c=1000 tidak ada), deV2 >=200 (799/800).
// Ambang alert usulan (keputusan owner untuk mengaktifkan pengiriman):
// INFO >=50% terblokir atau proyeksi habis <=180 hari; WARN >=70% atau
// <=90 hari; HIGH >=85% atau <=30 hari; CRITICAL >=95%, <=7 hari, atau
// sisa bebas <= max(5, 5% kapasitas). Relief yang sah hanya: base/fee
// baru, pelebaran kelas modulo (keputusan owner, harus tetap disjoint
// lintas billing), atau kebijakan pelepasan berbukti identitas lebih
// kuat (belum ada, tidak diimplementasikan di sini).
error_reporting(E_ALL & ~E_DEPRECATED);

function a57_candidates($billing, $base) {
    $fee = (int)ceil($base * 0.007);
    $out = [];
    for ($c = 1; $c <= 999; $c++) {
        $nom = $base + $fee + $c;
        $mod = $nom % 1000;
        $ok = $billing === 'wg' ? ($mod >= 59 && $mod <= 199) : ($mod >= 200);
        if ($ok) $out[$c] = $nom;
    }
    return $out;
}
function a57_alert($capacity, $blocked, $daysToExhaust) {
    if ($capacity <= 0) return 'CRITICAL';
    $free = $capacity - $blocked;
    $pct = $blocked * 100.0 / $capacity;
    if ($pct >= 95 || $free <= max(5, (int)ceil($capacity * 0.05)) || ($daysToExhaust !== null && $daysToExhaust <= 7)) return 'CRITICAL';
    if ($pct >= 85 || ($daysToExhaust !== null && $daysToExhaust <= 30)) return 'HIGH';
    if ($pct >= 70 || ($daysToExhaust !== null && $daysToExhaust <= 90)) return 'WARN';
    if ($pct >= 50 || ($daysToExhaust !== null && $daysToExhaust <= 180)) return 'INFO';
    return 'OK';
}
function a57_days_to($free, $ratePerDay, $targetFree) {
    if ($ratePerDay <= 0) return null;
    if ($free <= $targetFree) return 0.0;
    return ($free - $targetFree) / $ratePerDay;
}

$mode = $argv[1] ?? 'selftest';
if ($mode === 'selftest') {
    $pass = 0; $fail = 0;
    $cek = function ($label, $cond, $detail = '') use (&$pass, &$fail) {
        if ($cond) { $pass++; echo "PASS $label" . ($detail ? " — $detail" : '') . "\n"; }
        else { $fail++; echo "FAIL $label" . ($detail ? " — $detail" : '') . "\n"; }
    };
    $capsWg = []; $capsDv = [];
    for ($base = 10000; $base <= 1000000; $base += 1000) {
        $capsWg[count(a57_candidates('wg', $base))] = true;
        $capsDv[count(a57_candidates('dev2', $base))] = true;
    }
    $cek('kapasitas wg per base 140/141', array_keys($capsWg) == [141, 140] || array_keys($capsWg) == [140, 141], json_encode(array_keys($capsWg)));
    $cek('kapasitas dev2 per base 799/800', count($capsDv) === 2 && isset($capsDv[799]) && isset($capsDv[800]), json_encode(array_keys($capsDv)));
    // monoton: tambah tombstone tidak pernah menambah bebas
    $cand = a57_candidates('wg', 159000); $cap = count($cand);
    $blocked = [];
    $freePrev = $cap; $mono = true;
    foreach (array_keys($cand) as $c) { $blocked[$c] = true; $free = $cap - count($blocked); if ($free > $freePrev) $mono = false; $freePrev = $free; }
    $cek('monoton tanpa TTL: bebas hanya menyusut', $mono && $freePrev === 0, "cap=$cap");
    $cek('alert OK 0%', a57_alert(141, 0, null) === 'OK');
    $cek('alert INFO 50%', a57_alert(100, 50, null) === 'INFO');
    $cek('alert WARN 70%', a57_alert(100, 70, null) === 'WARN');
    $cek('alert HIGH 85%', a57_alert(100, 85, null) === 'HIGH');
    $cek('alert CRITICAL 95%', a57_alert(100, 95, null) === 'CRITICAL');
    $cek('alert CRITICAL sisa<=5', a57_alert(141, 136, null) === 'CRITICAL');
    $cek('alert proyeksi 20 hari = HIGH walau % rendah', a57_alert(800, 10, 20.0) === 'HIGH');
    $cek('proyeksi wg cap141 rate1/hari habis 141 hari', abs(a57_days_to(141, 1.0, 0) - 141.0) < 0.001);
    $cek('proyeksi wg rate0.1/hari habis 1410 hari', abs(a57_days_to(141, 0.1, 0) - 1410.0) < 0.001);
    $cek('proyeksi dev2 cap800 rate1/hari habis 800 hari', abs(a57_days_to(800, 1.0, 0) - 800.0) < 0.001);
    $cek('rate nol = tanpa proyeksi (bukan tak hingga palsu)', a57_days_to(141, 0.0, 0) === null);
    echo "HASIL SELFTEST: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

$billing = $mode;
if (!in_array($billing, ['wg', 'dev2'], true)) { fwrite(STDERR, "mode wg|dev2|selftest\n"); exit(2); }
require '/var/www/html/db_config.php'; $db = $conn;
if ($billing === 'wg') {
    require_once '/var/www/html/payment/kode_unik_alloc.php';
    $invSql = "SELECT tagihan AS base, kode_unik, status, expired_at, code_retired_at, nama_mitra AS merchant FROM payment WHERE kode_unik IS NOT NULL";
    $heldFn = 'paylist_d36_row_held'; $eligFn = 'paylist_d36_row_eligible';
    $rowKey = 'nama_mitra';
} else {
    require_once '/var/www/html/bayarQR/qris_match.php';
    $invSql = "SELECT total_tagihan AS base, kode_unik, status, expired_at, code_retired_at, router AS merchant, tagihan, addon, biaya_instalasi, pajak, diskon FROM proforma WHERE kode_unik IS NOT NULL";
    $heldFn = 'qris_d36_row_held'; $eligFn = 'qris_d36_row_eligible';
    $rowKey = 'router';
}
$now = time();
$rows = [];
$res = $db->query($invSql);
while ($r = $res->fetch_assoc()) {
    // base efektif alokator deV2 dari komponen, bukan total_tagihan mentah
    if ($billing === 'dev2') $r['base'] = qris_base_from_proforma_row($r);
    $r[$rowKey] = $r['merchant'];
    $rows[] = $r;
}
$tombNom = [];
$res = $db->query("SELECT expected_nominal, merchant_key, retired_at_utc FROM paylist_code_tombstone");
$tombByMerchant = []; $tomb30 = 0;
while ($r = $res->fetch_assoc()) {
    $tombNom[(int)$r['expected_nominal']] = true;
    $tombByMerchant[$r['merchant_key']] = ($tombByMerchant[$r['merchant_key']] ?? 0) + 1;
    if (strtotime($r['retired_at_utc'] . ' UTC') >= $now - 30 * 86400) $tomb30++;
}
$res = $db->query("SELECT total FROM paylist_legacy_tombstone_total");
$legacyNom = [];
while ($r = $res->fetch_assoc()) $legacyNom[(int)$r['total']] = true;
$denyNom = [];
$res = $db->query("SELECT total FROM paylist_legacy_deny_total");
if ($res) while ($r = $res->fetch_assoc()) $denyNom[(int)$r['total']] = true;

$heldCodes = []; $pipeline = []; $missingHeld = 0;
foreach ($rows as $r) {
    if (!in_array($r['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) continue;
    if ($heldFn($db, $r, $now)) {
        $heldCodes[(int)$r['kode_unik']] = true;
        if ($r['status'] === 'EXPIRED' && empty($r['expired_at'])) $missingHeld++;
    }
    if ($r['status'] === 'EXPIRED' && empty($r['code_retired_at']) && !empty($r['expired_at']) && $eligFn($db, $r, $now)) {
        $b = (int)ceil((float)$r['base']);
        $pipeline[$b] = ($pipeline[$b] ?? 0) + 1;
    }
}
$bases = [];
foreach ($rows as $r) { $b = (int)ceil((float)$r['base']); $bases[$b] = ($bases[$b] ?? 0) + 1; }
arsort($bases);
echo "billing=$billing now_utc=" . gmdate('Y-m-d H:i:s', $now) . " held_codes_distinct=" . count($heldCodes)
    . " missing_timestamp_held=$missingHeld tombstone_d36=" . count($tombNom)
    . " tombstone_legacy=" . count($legacyNom) . " deny=" . count($denyNom)
    . " tombstone_30d=$tomb30\n";
echo "tombstone_per_merchant=" . json_encode($tombByMerchant) . "\n";
$worst = 'OK'; $rank = ['OK' => 0, 'INFO' => 1, 'WARN' => 2, 'HIGH' => 3, 'CRITICAL' => 4];
foreach (array_slice($bases, 0, 15, true) as $base => $nInv) {
    $cand = a57_candidates($billing, $base);
    $blocked = [];
    foreach ($cand as $c => $nom) {
        if (isset($heldCodes[$c]) || isset($tombNom[$nom]) || isset($legacyNom[$nom]) || isset($denyNom[$nom])) $blocked[$c] = true;
    }
    $cap = count($cand); $blk = count($blocked); $free = $cap - $blk;
    $alert = a57_alert($cap, $blk, null);
    if ($rank[$alert] > $rank[$worst]) $worst = $alert;
    echo json_encode(['base' => $base, 'invoice_berkode' => $nInv, 'capacity' => $cap, 'blocked' => $blk,
        'free' => $free, 'blocked_pct' => round($blk * 100 / $cap, 2), 'pipeline_expired_eligible' => $pipeline[$base] ?? 0,
        'alert' => $alert,
        'days_to_exhaust_rate_0.1' => a57_days_to($free, 0.1, 0),
        'days_to_exhaust_rate_1' => a57_days_to($free, 1.0, 0),
        'days_to_exhaust_rate_5' => a57_days_to($free, 5.0, 0)]) . "\n";
}
echo "alert_terburuk_base_teratas=$worst\n";
echo "catatan: rate skenario, bukan ramalan; rate nyata per base/merchant wajib dari tombstone retired_at_utc (staging saat ini terlalu sedikit untuk rate produksi).\n";
