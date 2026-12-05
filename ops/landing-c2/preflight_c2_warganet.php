<?php
/** Preflight pendaratan C2 WARGANET — penegakan invariant
 *  SATU-AKUN (keputusan owner opsi A, 5 Des 2026).
 *  Pemakaian: php preflight_c2_warganet.php <path-webroot>
 *  Kode keluar: 0 = LOLOS, 1 = DITOLAK.
 *  Beda dari v2New: qris_statis warganet memakai kolom
 *  `nama`; fungsi akun paylist_evidence_account(). */
$_SERVER['DOCUMENT_ROOT'] = $argv[1];
require $argv[1] . '/db_config.php';
require $argv[1] . '/paylist/paylist_match.php';
$db = $conn;
$fail = 0;
function pf($ok, $label) { global $fail; if (!$ok) $fail++; echo ($ok ? 'LOLOS  ' : 'DITOLAK '), $label, "\n"; }

$channels = [];
$r = $db->query("SELECT id, payload, nama FROM qris_statis");
while ($row = $r->fetch_assoc()) {
    $sp = strpos($row['payload'], 'ID.CO.SHOPEE.WWW') !== false;
    $gp = strpos($row['payload'], 'COM.GO-JEK.WWW') !== false;
    if ($sp && $gp) { pf(false, "payload #{$row['id']} kanal AMBIGU (dua penanda)"); continue; }
    if (!$sp && !$gp) { pf(false, "payload #{$row['id']} kanal TIDAK DIKENAL (tanpa penanda)"); continue; }
    $ch = $sp ? 'shopeepay' : 'gopay';
    $channels[$ch][] = $row['id'] . ':' . $row['nama'];
}
foreach ($channels as $ch => $rows) {
    pf(count($rows) === 1, "kanal $ch tepat satu payload (" . implode(', ', $rows) . ")");
}
pf(count($channels) >= 1, 'minimal satu kanal terkonfigurasi');

$acct = paylist_evidence_account();
pf($acct !== '', "konstanta akun instalasi = '$acct'");
pf(count($channels) === 1, "pemetaan akun: instalasi satu kanal (" . implode(',', array_keys($channels)) . ") sesuai konstanta '$acct'");

foreach (['paylist_receipt_claims', 'paylist_evidence_watch'] as $t) {
    $r = $db->query("SELECT DISTINCT account FROM $t");
    $vals = []; while ($row = $r->fetch_row()) $vals[] = $row[0];
    $bad = array_filter($vals, fn($v) => $v !== $acct);
    pf(count($bad) === 0, "$t: semua account == '$acct'" . ($vals ? ' (' . implode(',', $vals) . ')' : ' (kosong)'));
}

$n = (int)$db->query("SELECT COUNT(*) c FROM paylist_alert_config")->fetch_assoc()['c'];
pf($n <= 1, "paylist_alert_config $n baris (<= 1)");

echo $fail === 0 ? "PREFLIGHT: LOLOS\n" : "PREFLIGHT: DITOLAK ($fail pemeriksaan gagal)\n";
exit($fail === 0 ? 0 : 1);
