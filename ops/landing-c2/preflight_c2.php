<?php
/** Preflight pendaratan C2 — penegakan invariant SATU-AKUN
 *  (keputusan owner opsi A, 5 Des 2026; diperkuat audit
 *  CPA32: bukan dokumentasi saja, deployment DITOLAK bila
 *  konfigurasi multi-akun terdeteksi).
 *  Pemakaian: php preflight_c2.php <path-webroot>
 *  Kode keluar: 0 = LOLOS, 1 = DITOLAK.
 *  Pemeriksaan:
 *   1. Tepat satu payload merchant per kanal di qris_statis
 *      (kanal dikenali dari penanda domain di payload).
 *   2. Konstanta akun instalasi (qris_evidence_account())
 *      tidak kosong.
 *   3. Semua nilai account pada qris_receipt_claims +
 *      qris_evidence_watch == konstanta instalasi.
 *   4. qris_alert_config paling banyak 1 baris. */
$_SERVER['DOCUMENT_ROOT'] = $argv[1];
require $argv[1] . '/db_config.php';
require $argv[1] . '/bayarQR/qris_match.php';
$db = $conn;
$fail = 0;
function pf($ok, $label) { global $fail; if (!$ok) $fail++; echo ($ok ? 'LOLOS  ' : 'DITOLAK '), $label, "\n"; }

// 1. satu payload per kanal; kanal tak dikenal / ambigu DITOLAK (CPA34)
$channels = [];
$r = $db->query("SELECT id, payload, merchant_name FROM qris_statis");
while ($row = $r->fetch_assoc()) {
    $sp = strpos($row['payload'], 'ID.CO.SHOPEE.WWW') !== false;
    $gp = strpos($row['payload'], 'COM.GO-JEK.WWW') !== false;
    if ($sp && $gp) { pf(false, "payload #{$row['id']} kanal AMBIGU (dua penanda)"); continue; }
    if (!$sp && !$gp) { pf(false, "payload #{$row['id']} kanal TIDAK DIKENAL (tanpa penanda)"); continue; }
    $ch = $sp ? 'shopeepay' : 'gopay';
    $channels[$ch][] = $row['id'] . ':' . $row['merchant_name'];
}
foreach ($channels as $ch => $rows) {
    pf(count($rows) === 1, "kanal $ch tepat satu payload (" . implode(', ', $rows) . ")");
}
pf(count($channels) >= 1, 'minimal satu kanal terkonfigurasi');

// 2. konstanta akun instalasi + pemetaan akun->kanal (CPA34)
$acct = qris_evidence_account();
pf($acct !== '', "konstanta akun instalasi = '$acct'");
$pos = strrpos($acct, '-');
$acctChannel = $pos === false ? '' : substr($acct, $pos + 1);
pf(isset($channels[$acctChannel]), "pemetaan akun: kanal '$acctChannel' dari konstanta terkonfigurasi di qris_statis");

// 3. konsistensi account pada data klaim/watch
foreach (['qris_receipt_claims', 'qris_evidence_watch'] as $t) {
    $r = $db->query("SELECT DISTINCT account FROM $t");
    $vals = []; while ($row = $r->fetch_row()) $vals[] = $row[0];
    $bad = array_filter($vals, fn($v) => $v !== $acct);
    pf(count($bad) === 0, "$t: semua account == '$acct'" . ($vals ? ' (' . implode(',', $vals) . ')' : ' (kosong)'));
}

// 4. config alert <= 1 baris
$n = (int)$db->query("SELECT COUNT(*) c FROM qris_alert_config")->fetch_assoc()['c'];
pf($n <= 1, "qris_alert_config $n baris (<= 1)");

echo $fail === 0 ? "PREFLIGHT: LOLOS\n" : "PREFLIGHT: DITOLAK ($fail pemeriksaan gagal)\n";
exit($fail === 0 ? 0 : 1);
