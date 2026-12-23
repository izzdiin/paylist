<?php
// Audit40 poin 3 warganet staging: backfill klaim spent dari ledger
// manual legacy >7 hari (pemasukan tipe_payment='manual',
// tanggal < CURDATE()-7). Ledger manual warganet tidak ter-join ke
// payment (idtrx INV-xxxxx/pelanggan/tanggal), jadi nominal turunan
// hanya tagihan persis; nominal harapan (dasar+fee+kode) tidak dapat
// diturunkan — residual identitas dilaporkan apa adanya.
// Satu klaim per baris ledger: identity_key =
// 'manual-ledger-backfill:<sha256>' (hash saja, tanpa idtrx mentah
// yang memuat id pelanggan, tanpa nama/HP). log_id=0, payment_id
// NULL, idtrx NULL, claimed_at = tanggal ledger. Atomik satu
// transaksi, idempoten INSERT IGNORE pada PK
// (account, amount, identity_key). Baris kunci nominal ikut ditanam
// (INSERT IGNORE paylist_spent_amount_locks).
// Mode: map|backfill|verify.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$mode = $argv[1] ?? 'map';
$account = function_exists('paylist_evidence_account') ? paylist_evidence_account() : 'warganet';

function a40_rows($db) {
    $sql = "SELECT id_pembayaran, idtrx, id_pelanggan, tagihan, tanggal_pembayaran
            FROM pemasukan
            WHERE tipe_payment = 'manual'
              AND tanggal_pembayaran < DATE_SUB(CURDATE(), INTERVAL 7 DAY)
            ORDER BY tanggal_pembayaran ASC, id_pembayaran ASC";
    $r = $db->query($sql);
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}
function a40_identity($account, $row, $amt) {
    return 'manual-ledger-backfill:' . hash('sha256', 'a40-manual-ledger-backfill' . "\0" . $account
        . "\0" . (int)$amt . "\0" . (int)$row['id_pembayaran'] . "\0" . hash('sha256', (string)$row['idtrx']));
}
function a40_amount($row) {
    $s = trim((string)$row['tagihan']);
    if (preg_match('/^\d+(\.\d{1,2})?$/', $s)) return (int)round((float)$s);
    $d = preg_replace('/\D+/', '', $s);
    return $d === '' ? 0 : (int)$d;
}
function a40_map($db, $account) {
    $rows = a40_rows($db);
    $amounts = []; $uncoveredRows = 0;
    $sel = $db->prepare("SELECT COUNT(*) n FROM paylist_spent_claims WHERE account=? AND amount=? AND identity_key=?");
    foreach ($rows as $r) {
        $amt = a40_amount($r);
        if ($amt > 0) $amounts[$amt] = true;
        $idk = a40_identity($account, $r, $amt);
        $sel->bind_param('sis', $account, $amt, $idk);
        $sel->execute();
        $n = (int)$sel->get_result()->fetch_assoc()['n'];
        if ($n === 0) $uncoveredRows++;
    }
    $sel->close();
    $totalKlaim = (int)$db->query("SELECT COUNT(*) n FROM paylist_spent_claims")->fetch_assoc()['n'];
    $backfillKlaim = (int)$db->query("SELECT COUNT(*) n FROM paylist_spent_claims WHERE identity_key LIKE 'manual-ledger-backfill:%'")->fetch_assoc()['n'];
    echo "PETA wg ledger-manual>7hari baris=" . count($rows)
        . " nominal-turunan-unik=" . count($amounts)
        . " baris-uncovered=$uncoveredRows"
        . " klaim-total=$totalKlaim klaim-backfill-manual=$backfillKlaim account=$account\n";
    return [$rows, $amounts, $uncoveredRows];
}

if ($mode === 'map' || $mode === 'verify') {
    [, , $unc] = a40_map($db, $account);
    echo ($mode === 'verify' ? ($unc === 0 ? "VERIFY uncovered=0 PASS\n" : "VERIFY uncovered=$unc FAIL\n") : "MAP-OK\n");
    exit($mode === 'verify' && $unc !== 0 ? 1 : 0);
}
if ($mode === 'backfill') {
    [$rows, , $uncBefore] = a40_map($db, $account);
    $before = (int)$db->query("SELECT COUNT(*) n FROM paylist_spent_claims")->fetch_assoc()['n'];
    $db->begin_transaction();
    try {
        $ins = $db->prepare("INSERT IGNORE INTO paylist_spent_claims
            (account, amount, identity_key, receipt_ref, fingerprint_hash, log_id, payment_id, idtrx, claimed_at)
            VALUES (?, ?, ?, NULL, ?, 0, NULL, NULL, ?)");
        $lock = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES (?, ?)");
        $baru = 0; $lewat = 0; $lockBaru = 0;
        foreach ($rows as $r) {
            $amt = a40_amount($r);
            if ($amt <= 0) { $lewat++; continue; }
            $idk = a40_identity($account, $r, $amt);
            $fp = hash('sha256', 'a40-manual-ledger-backfill-fp' . "\0" . $account . "\0" . $amt
                . "\0" . (int)$r['id_pembayaran'] . "\0" . hash('sha256', (string)$r['idtrx']));
            $cat = (string)$r['tanggal_pembayaran'] . ' 00:00:00';
            $ins->bind_param('sisss', $account, $amt, $idk, $fp, $cat);
            $ins->execute();
            if ($ins->affected_rows === 1) $baru++; else $lewat++;
            $lock->bind_param('si', $account, $amt);
            $lock->execute();
            if ($lock->affected_rows === 1) $lockBaru++;
        }
        $ins->close(); $lock->close();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        echo "BACKFILL-GAGAL rollback: " . $e->getMessage() . "\n";
        exit(1);
    }
    $after = (int)$db->query("SELECT COUNT(*) n FROM paylist_spent_claims")->fetch_assoc()['n'];
    echo "BACKFILL wg klaim-sebelum=$before klaim-baru=$baru dilewati-sudah-ada=$lewat kunci-nominal-baru=$lockBaru klaim-sesudah=$after uncovered-sebelum=$uncBefore\n";
    [, , $uncAfter] = a40_map($db, $account);
    echo $uncAfter === 0 ? "BACKFILL uncovered-sesudah=0 PASS\n" : "BACKFILL uncovered-sesudah=$uncAfter FAIL\n";
    exit($uncAfter === 0 ? 0 : 1);
}
echo "mode tidak dikenal\n"; exit(2);
