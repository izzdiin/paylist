<?php
// Audit57 D36 — klasifikasi backfill klaim per-event + bukti backfill
// expired_at. READ-ONLY, tanpa INSERT/UPDATE/DELETE: tabrakan identitas
// TIDAK diterima diam-diam (bukan INSERT IGNORE), melainkan dilaporkan
// per event/target/ledger dan exit 2 agar port/backfill berhenti untuk
// keputusan operator. Identitas direkonstruksi persis migrasi audit56.
error_reporting(E_ALL & ~E_DEPRECATED);
$billing = $argv[1] ?? '';
if (!in_array($billing, ['wg', 'dev2'], true)) { fwrite(STDERR, "mode wg|dev2\n"); exit(2); }
require '/var/www/html/db_config.php'; $db = $conn;
function q($db, $s) { $r = $db->query($s); if (!$r) { echo "ERR " . substr($db->error, 0, 120) . "\n"; return []; } $o = []; while ($x = $r->fetch_assoc()) $o[] = $x; return $o; }
function h12($s) { return substr(hash('sha256', (string)$s), 0, 12); }
function receiptRef($pkg, $title, $text) {
    if (stripos((string)$pkg, 'shopeepay') !== false) {
        if (preg_match_all('/transaksi\s+(\d{12,})/', (string)$title . ' ' . (string)$text, $all)) {
            $u = array_values(array_unique($all[1]));
            if (count($u) === 1) return 'shopee:' . $u[0];
        }
    }
    return null;
}
function fpHashDev2($amount, $title, $text) {
    $norm = mb_strtolower((string)$title . ' ' . (string)$text);
    $norm = preg_replace('/\d{12,}/', '<ref>', $norm);
    $norm = preg_replace('/rp\s*[\d.]+/', 'rp<amount>', $norm);
    $norm = preg_replace('/[^a-z0-9<>]+/', ' ', $norm);
    $norm = trim(preg_replace('/\s+/', ' ', (string)$norm));
    return hash('sha256', 'a37-fp' . "\0" . (int)$amount . "\0" . $norm);
}

if ($billing === 'wg') {
    $logT = 'paylist_log'; $tgtCol = 'matched_id_payment'; $claimT = 'paylist_event_claims';
    $invT = 'payment'; $spentT = 'paylist_spent_claims'; $spentTgt = 'payment_id';
    $account = null; $r = q($db, "SELECT account FROM paylist_spent_claims LIMIT 1");
    if ($r) $account = $r[0]['account'];
} else {
    $logT = 'qris_notif_log'; $tgtCol = 'matched_id_proforma'; $claimT = 'qris_event_claims';
    $invT = 'proforma'; $spentT = 'qris_spent_claims'; $spentTgt = 'proforma_id';
    $account = defined('QRIS_SPENT_ACCOUNT') ? (string)QRIS_SPENT_ACCOUNT : 'qris-pool';
}
$rows = q($db, "SELECT id,amount,raw_title,raw_text,notif_time,source_pkg,receipt_ref,$tgtCol AS target_id,applied_at,received_at,device FROM $logT WHERE match_status='matched' AND applied_at IS NOT NULL AND amount>0 AND $tgtCol IS NOT NULL ORDER BY applied_at ASC,id ASC");
$groups = [];
foreach ($rows as $r) {
    $ref = !empty($r['receipt_ref']) ? (string)$r['receipt_ref'] : receiptRef($r['source_pkg'], $r['raw_title'], $r['raw_text']);
    if ($billing === 'wg') {
        $fpId = hash('sha256', (int)$r['amount'] . "\0" . (string)$r['raw_title'] . "\0" . (string)$r['raw_text']);
        $identity = $ref !== null ? 'ref:' . $ref : 'fp:' . $fpId . ':nt:' . (string)($r['notif_time'] ?? '');
    } else {
        $identity = $ref !== null ? 'ref:' . $ref : 'fp:' . fpHashDev2($r['amount'], $r['raw_title'], $r['raw_text']) . ':nt:' . (string)($r['notif_time'] ?? '');
    }
    $key = hash('sha256', 'a56-event' . "\0" . $account . "\0" . $identity);
    $r['_key'] = substr($key, 0, 16);
    $r['_identity_type'] = $ref !== null ? 'receipt_ref' : 'fingerprint+notif_time';
    $r['_fp'] = substr(hash('sha256', (string)$r['raw_title'] . "\0" . (string)$r['raw_text']), 0, 16);
    unset($r['raw_title'], $r['raw_text']);
    $groups[$key][] = $r;
}
$collisions = array_filter($groups, function ($g) { return count($g) > 1; });
echo "billing=$billing applied=" . count($rows) . " identity_groups=" . count($groups) . " collisions=" . count($collisions) . "\n";
$i = 0;
foreach ($collisions as $key => $g) {
    $i++;
    $targets = array_unique(array_map(function ($r) { return (int)$r['target_id']; }, $g));
    $ledgerTotal = 0; $detail = [];
    foreach ($g as $r) {
        $inv = q($db, "SELECT id,status,id_pelanggan,idtrx FROM $invT WHERE id=" . (int)$r['target_id']);
        $inv = $inv[0] ?? null;
        $ledger = [];
        if ($inv && !empty($inv['idtrx'])) {
            $ledger = q($db, "SELECT id_pembayaran AS id,tipe_payment AS metode,tagihan AS jumlah,tanggal_pembayaran AS tanggal FROM pemasukan WHERE idtrx='" . $db->real_escape_string($inv['idtrx']) . "'");
            if (!$ledger) $ledger = q($db, "SELECT id_pembayaran AS id,metode,tagihan AS jumlah,tanggal_pembayaran AS tanggal FROM pemasukan WHERE idtrx='" . $db->real_escape_string($inv['idtrx']) . "'");
        }
        $ledgerTotal += count($ledger);
        $claim = q($db, "SELECT log_id,target_id,claim_kind FROM $claimT WHERE event_key='$key'");
        $spent = q($db, "SELECT log_id,$spentTgt AS target_id,amount FROM $spentT WHERE log_id=" . (int)$r['id']);
        $pel = $inv ? (string)$inv['id_pelanggan'] : '';
        $detail[] = ['log_id' => (int)$r['id'], 'amount' => (int)$r['amount'], 'notif_time' => $r['notif_time'],
            'applied_at' => $r['applied_at'], 'identity_type' => $r['_identity_type'], 'fp' => $r['_fp'],
            'target_id' => (int)$r['target_id'], 'target_status' => $inv['status'] ?? null,
            'pelanggan_fixture_namespace' => (bool)preg_match('/^999999\d{3}$/', $pel),
            'idtrx_hash' => $inv ? h12($inv['idtrx']) : null,
            'ledger_rows' => $ledger, 'event_claim_winner' => $claim, 'spent_claim_for_log' => $spent];
    }
    if (count($targets) === 1) $kelas = 'duplikat-event-target-sama';
    elseif ($ledgerTotal >= count($g)) $kelas = 'identitas-tak-terbedakan-kredit-ganda-tercatat';
    else $kelas = 'identitas-tak-terbedakan-target-beda-ledger-tak-lengkap';
    echo "TABRAKAN-$i key=" . substr($key, 0, 16) . " kelas=$kelas n=" . count($g) . " target_berbeda=" . count($targets) . " ledger_total=$ledgerTotal\n";
    foreach ($detail as $d) echo json_encode($d) . "\n";
    echo "keputusan: JANGAN backfill klaim kedua dan JANGAN hapus ledger diam-diam; pemenang pertama memegang klaim, kredit kedua tanpa klaim event/spent adalah temuan rekonsiliasi operator (bukti independen membedakan pembayaran sah kedua vs duplikat).\n";
}
// Bukti backfill expired_at: hanya transisi otoritatif yang menyebut
// payment/proforma + EXPIRED + waktu transisi. updated_at/waktu lahir/
// tanggal_terbit BUKAN bukti transisi.
if ($billing === 'wg') {
    $exp = q($db, "SELECT COUNT(*) n,SUM(kode_unik IS NOT NULL AND expired_at IS NULL) berkode_tanpa_expired_at,SUM(kode_unik IS NULL AND expired_at IS NULL) tanpa_kode_tanpa_expired_at FROM payment WHERE status='EXPIRED'");
    $audit = q($db, "SELECT COUNT(*) n FROM log_status_pembayaran");
    echo "expired_at_backfill wg " . json_encode($exp[0]) . " log_status_pembayaran_rows=" . $audit[0]['n'] . " (tabel status pelanggan, bukan transisi payment; 0 bukti otoritatif)\n";
} else {
    $exp = q($db, "SELECT COUNT(*) n,SUM(kode_unik IS NOT NULL AND expired_at IS NULL) berkode_tanpa_expired_at,SUM(kode_unik IS NULL AND expired_at IS NULL) tanpa_kode_tanpa_expired_at FROM proforma WHERE status='EXPIRED'");
    $audit = q($db, "SELECT COUNT(*) n,SUM(CAST(detail AS CHAR) LIKE '%EXPIRED%' OR CAST(changes AS CHAR) LIKE '%EXPIRED%' OR action LIKE '%expir%') menyebut_expired FROM audit_log");
    echo "expired_at_backfill dev2 " . json_encode($exp[0]) . " audit_log=" . json_encode($audit[0]) . " (0 bukti transisi proforma->EXPIRED)\n";
}
echo "backfill_expired_at_yang_sah=0; baris tanpa expired_at tetap held fail-closed sampai bukti transisi otoritatif per baris diajukan operator.\n";
exit(count($collisions) ? 2 : 0);
