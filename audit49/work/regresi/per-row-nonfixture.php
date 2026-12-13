<?php
// Audit44: hash per baris nonfixture, SELECT saja. Kanonik: nama kolom +
// tag NULL/nilai + panjang byte + nilai mentah, urut kolom skema.
require '/var/www/html/db_config.php';
$db = $conn; mysqli_report(MYSQLI_REPORT_OFF);
function canon($row) {
    $s = '';
    foreach ($row as $k => $v) {
        $s .= strlen($k) . ':' . $k . '=';
        $s .= ($v === null) ? "NULL;" : ('V' . strlen((string)$v) . ':' . (string)$v . ';');
    }
    return $s;
}
function dumpTable($db, $t, $order) {
    $r = $db->query("SELECT * FROM `$t` ORDER BY $order");
    if (!$r) { echo "$t ABSEN\n"; return; }
    $hashes = []; $i = 0;
    while ($row = $r->fetch_assoc()) {
        $i++; $h = hash('sha256', canon($row)); $hashes[] = $h;
        echo "$t baris=$i sha256=$h\n";
    }
    echo "$t TOTAL n=$i root_sha256=" . hash('sha256', implode("\n", $hashes)) . "\n";
}
$dbname = $db->query("SELECT DATABASE() d")->fetch_assoc()['d'];
echo "db=$dbname waktu=" . date('c') . "\n";
if ($dbname === 'deV2') {
    dumpTable($db, 'qris_spent_claims', 'account,claim_key');
    dumpTable($db, 'qris_legacy_quarantine_claims', 'account,log_id,legacy_pemasukan_id');
    $logt = 'qris_notif_log';
    // agregat lama untuk rekonsiliasi
    $rows = $db->query("SELECT account,claim_key,amount,log_id,proforma_id,claim_kind FROM qris_spent_claims ORDER BY account,claim_key")->fetch_all(MYSQLI_ASSOC);
    echo "legacy_dev2_claims_agregat=" . hash('sha256', json_encode($rows)) . ":" . count($rows) . " (catatan audit42: 6794358ca64ac3547fa0aeeb7228587080e55046c8c008f0bd171885e5701dee:73)\n";
} else {
    dumpTable($db, 'paylist_spent_claims', 'account,amount,identity_key');
    dumpTable($db, 'paylist_legacy_quarantine_claims', 'account,log_id,legacy_pemasukan_id');
    dumpTable($db, 'paylist_legacy_ambiguity', 'account,ledger_key');
    $logt = 'paylist_log';
    $r = $db->query("SELECT COUNT(*) n, COALESCE(SUM(CRC32(CONCAT(account,':',amount,':',identity_key,':',log_id))),0) crc FROM paylist_spent_claims")->fetch_assoc();
    echo "legacy_wg_spent_agregat=[{$r['n']},\"{$r['crc']}\"] (catatan audit43: [61,\"115932722886\"])\n";
}
// 918/919/920 per baris, semua kolom + subset lama per baris
$r = $db->query("SELECT * FROM `$logt` WHERE id IN (918,919,920) ORDER BY id");
$subset = [];
while ($row = $r->fetch_assoc()) {
    $sub = ['id'=>$row['id'],'match_status'=>$row['match_status'],'applied_at'=>$row['applied_at'],'amount'=>$row['amount'],'spent_of_log_id'=>$row['spent_of_log_id']];
    $subset[] = $sub;
    echo "$logt id={$row['id']} match_status={$row['match_status']} applied_at=" . var_export($row['applied_at'], true)
       . " sha256_semua_kolom=" . hash('sha256', canon($row))
       . " sha256_subset_lama=" . hash('sha256', json_encode($sub)) . "\n";
}
echo "$logt legacy_agregat918=" . hash('sha256', json_encode($subset)) . " (catatan: c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19)\n";
$n = $db->query("SELECT COUNT(*) n FROM `$logt` WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")->fetch_assoc()['n'];
echo "$logt 918-920 logged+applied_null=$n/3\n";
