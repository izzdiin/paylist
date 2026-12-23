<?php
// Audit40 poin 3 deV2 staging: backfill klaim spent dari ledger manual
// legacy >7 hari (pemasukan metode='Manual', tanggal < CURDATE()-7).
// Nominal turunan per baris: (a) tagihan persis, (b) nominal harapan
// proforma ter-join (INV->PRO) bila kode_unik masih ada. Kode-NULL /
// tanpa proforma: nominal harapan tidak dapat diturunkan dari ledger
// (kode sudah lepas) — hanya klaim tagihan yang ditanam; residual
// identitas dilaporkan, tidak ditutup diam-diam.
// Hash saja: fingerprint = sha256 atas id baris + hash idtrx; tanpa
// nama/HP/teks mentah. Atomik: satu transaksi. Idempoten: INSERT
// IGNORE pada PK (account, claim_key); jalan dua kali tidak menggandakan.
// created_at = tanggal ledger (bukan NOW) agar aturan manual <10 menit
// tidak terpicu klaim backfill. Mode: map|backfill|verify.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$mode = $argv[1] ?? 'map';
$account = qris_spent_account();

function a40_rows($db) {
    $sql = "SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.tagihan, m.tanggal_pembayaran,
                   p.id AS pid, p.tagihan AS p_tagihan, p.addon, p.biaya_instalasi, p.pajak,
                   p.diskon, p.total_tagihan, p.kode_unik
            FROM pemasukan m
            LEFT JOIN proforma p ON p.idtrx = REPLACE(m.idtrx, 'INV-', 'PRO-')
            WHERE m.metode = 'Manual'
              AND m.tanggal_pembayaran < DATE_SUB(CURDATE(), INTERVAL 7 DAY)
            ORDER BY m.tanggal_pembayaran ASC, m.id_pembayaran ASC";
    $r = $db->query($sql);
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}
function a40_amounts($row) {
    // [nominal => jenis] nominal turunan satu baris ledger
    $out = [];
    $t = qris_manual_tagihan_nominal($row['tagihan']);
    if ($t > 0) $out[$t] = 'tagihan-persis';
    if ($row['pid'] !== null && $row['kode_unik'] !== null) {
        $base = qris_base_from_proforma_row([
            'total_tagihan' => $row['total_tagihan'], 'tagihan' => $row['p_tagihan'],
            'addon' => $row['addon'], 'biaya_instalasi' => $row['biaya_instalasi'],
            'pajak' => $row['pajak'], 'diskon' => $row['diskon']]);
        $e = qris_expected_nominal($base, (int)$row['kode_unik']);
        if ($e > 0 && !isset($out[$e])) $out[$e] = 'nominal-harapan-kode-ada';
    }
    return $out;
}
function a40_map($db, $account) {
    $rows = a40_rows($db);
    $kodeAda = 0; $kodeNull = 0; $tanpa = 0; $amounts = [];
    foreach ($rows as $r) {
        if ($r['pid'] === null) $tanpa++;
        elseif ($r['kode_unik'] === null) $kodeNull++;
        else $kodeAda++;
        foreach (a40_amounts($r) as $a => $k) $amounts[$a] = true;
    }
    $uncovered = 0;
    foreach (array_keys($amounts) as $a) {
        if (!qris_spent_claim_lookup($db, $account, (int)$a)) $uncovered++;
    }
    $totalKlaim = (int)$db->query("SELECT COUNT(*) n FROM qris_spent_claims")->fetch_assoc()['n'];
    $backfillKlaim = (int)$db->query("SELECT COUNT(*) n FROM qris_spent_claims WHERE claim_kind='manual-ledger-backfill'")->fetch_assoc()['n'];
    echo "PETA deV2 ledger-manual>7hari baris=" . count($rows)
        . " kode-ada=$kodeAda kode-NULL=$kodeNull tanpa-proforma=$tanpa"
        . " nominal-turunan-unik=" . count($amounts)
        . " nominal-uncovered=$uncovered"
        . " klaim-total=$totalKlaim klaim-backfill-manual=$backfillKlaim\n";
    return [$rows, $amounts, $uncovered];
}

if ($mode === 'map' || $mode === 'verify') {
    [, , $unc] = a40_map($db, $account);
    echo ($mode === 'verify' ? ($unc === 0 ? "VERIFY uncovered=0 PASS\n" : "VERIFY uncovered=$unc FAIL\n") : "MAP-OK\n");
    exit($mode === 'verify' && $unc !== 0 ? 1 : 0);
}
if ($mode === 'backfill') {
    [$rows, $amounts, $uncBefore] = a40_map($db, $account);
    $before = (int)$db->query("SELECT COUNT(*) n FROM qris_spent_claims")->fetch_assoc()['n'];
    $db->begin_transaction();
    try {
        $ins = $db->prepare("INSERT IGNORE INTO qris_spent_claims
            (account, claim_key, amount, log_id, proforma_id, fingerprint_hash, receipt_ref, claim_kind, evidence_key_hash, created_at)
            VALUES (?, ?, ?, 0, ?, ?, NULL, 'manual-ledger-backfill', NULL, ?)");
        $baru = 0; $lewat = 0;
        foreach ($rows as $r) {
            foreach (a40_amounts($r) as $amt => $jenis) {
                $key = qris_spent_claim_key($account, (int)$amt);
                $fp = hash('sha256', 'a40-manual-ledger-backfill' . "\0" . $account . "\0" . (int)$amt
                    . "\0" . (int)$r['id_pembayaran'] . "\0" . hash('sha256', (string)$r['idtrx']) . "\0" . $jenis);
                $pid = $r['pid'] !== null ? (int)$r['pid'] : null;
                $cat = (string)$r['tanggal_pembayaran'] . ' 00:00:00';
                $amtI = (int)$amt;
                $ins->bind_param('ssiiss', $account, $key, $amtI, $pid, $fp, $cat);
                $ins->execute();
                if ($ins->affected_rows === 1) $baru++; else $lewat++;
            }
        }
        $ins->close();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        echo "BACKFILL-GAGAL rollback: " . $e->getMessage() . "\n";
        exit(1);
    }
    $after = (int)$db->query("SELECT COUNT(*) n FROM qris_spent_claims")->fetch_assoc()['n'];
    echo "BACKFILL deV2 klaim-sebelum=$before klaim-baru=$baru dilewati-sudah-ada=$lewat klaim-sesudah=$after uncovered-sebelum=$uncBefore\n";
    [, , $uncAfter] = a40_map($db, $account);
    echo $uncAfter === 0 ? "BACKFILL uncovered-sesudah=0 PASS\n" : "BACKFILL uncovered-sesudah=$uncAfter FAIL\n";
    exit($uncAfter === 0 ? 0 : 1);
}
echo "mode tidak dikenal\n"; exit(2);
