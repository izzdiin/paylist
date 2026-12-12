<?php
// Audit42-B refresh deny-list warganet staging + alokator nyata.
// Mode: sync|alloc|cleanup|state. Snapshot total eksak dari
// /tmp/a42b-deny-snapshot.json (tidak dicetak; count/mod saja).
mysqli_report(MYSQLI_REPORT_OFF);
require '/var/www/html/db_config.php';
require '/var/www/html/payment/kode_unik_alloc.php';
$db = $conn;
$mode = $argv[1] ?? 'state';
function meta($db) {
    return $db->query("SELECT version,generation,total_count,source,source_epoch,
        TIMESTAMPDIFF(SECOND,synced_at,NOW()) age_s FROM paylist_legacy_deny_meta WHERE id=1")->fetch_assoc();
}
if ($mode === 'state') {
    echo "meta=" . json_encode(meta($db)) . "\n";
    $r = $db->query("SELECT COUNT(*) n, GROUP_CONCAT(total%1000 ORDER BY total) mods FROM paylist_legacy_deny_total")->fetch_assoc();
    echo "deny n={$r['n']} mods={$r['mods']}\n";
    echo "fixture=" . $db->query("SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A42BALLOC-%'")->fetch_assoc()['n'] . "\n";
    echo "lock_free=" . $db->query("SELECT IS_FREE_LOCK('paylist_kode_unik_warganet') f")->fetch_assoc()['f'] . "\n";
    echo "log918=" . $db->query("SELECT GROUP_CONCAT(match_status ORDER BY id) s FROM paylist_log WHERE id IN (918,919,920)")->fetch_assoc()['s'] . "\n";
} elseif ($mode === 'sync') {
    $snap = json_decode(file_get_contents('/tmp/a42b-deny-snapshot.json'), true);
    $m = meta($db);
    echo "sebelum meta=" . json_encode($m) . "\n";
    $res = warganet_legacy_deny_sync($db, $snap['totals'], 'audit42b-prod-legacy-sync',
        'refresh-audit42b', (int)$m['generation'], (int)$snap['epoch']);
    echo "sync ok=" . ($res['ok'] ? '1' : '0') . " generation=" . $res['generation']
       . " version=" . $res['version'] . " error=" . ($res['error'] ?? '-') . "\n";
    echo "sesudah meta=" . json_encode(meta($db)) . "\n";
    exit($res['ok'] ? 0 : 1);
} elseif ($mode === 'alloc') {
    // Alokator nyata tanpa bypass: fixture payment UNPAID kode NULL,
    // basis direkayasa agar kandidat pertama alokator tepat total
    // deny-list; alokator wajib melewatinya ke kandidat berikut.
    $deny = warganet_legacy_deny_totals($db); // freshness/digest/gen/epoch
    echo "deny_fresh_count=" . count($deny) . "\n";
    $used = []; $usedNom = [];
    $q = $db->query("SELECT tagihan, kode_unik FROM payment WHERE status='UNPAID' AND kode_unik IS NOT NULL");
    while ($u = $q->fetch_assoc()) {
        $used[(int)$u['kode_unik']] = true;
        $b = (int)ceil((float)$u['tagihan']);
        $usedNom[$b + (int)ceil($b * 0.007) + (int)$u['kode_unik']] = true;
    }
    $tomb = warganet_tombstone_totals($db);
    $base = null; $denyKode = null;
    foreach (array_keys($deny) as $denyTotal) {
        for ($c = 1; $c <= 999 && $base === null; $c++) {
            if (isset($used[$c])) continue;
            // cari basis B: B+ceil(B*0.007)+c = denyTotal
            for ($B = $denyTotal - $c - (int)ceil($denyTotal * 0.007) - 5; $B < $denyTotal; $B++) {
                if ($B <= 0) continue;
                if ($B + (int)ceil($B * 0.007) + $c !== $denyTotal) continue;
                // kandidat pertama (abaikan deny) harus tepat c
                $first = null;
                for ($k = 1; $k <= 999; $k++) {
                    $tot = $B + (int)ceil($B * 0.007) + $k;
                    $mod = $tot % 1000;
                    if ($mod >= 59 && $mod <= 199 && !isset($used[$k])
                        && !isset($usedNom[$tot]) && !isset($tomb[$tot])) { $first = $k; break; }
                }
                if ($first === $c) { $base = $B; $denyKode = $c; break; }
            }
        }
        if ($base !== null) break;
    }
    if ($base === null) { echo "ALLOC-SETUP-GAGAL tidak ada basis kandidat-deny\n"; exit(1); }
    echo "fixture basis_mod=" . ($base % 1000) . " deny_kode=$denyKode deny_mod=" . (($base + (int)ceil($base*0.007) + $denyKode) % 1000) . "\n";
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A42BALLOC-%'");
    $ins = $db->prepare("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu)
                         VALUES ('A42BALLOC-1',999999997,'A42B Test','A42B',?,'UNPAID',NULL,NOW())");
    $ins->bind_param('i', $base); $ins->execute();
    $payId = (int)$ins->insert_id; $ins->close();
    $kode = warganet_alokasi_kode_unik($db, $payId, $base);
    $row = $db->query("SELECT kode_unik,status FROM payment WHERE id=$payId")->fetch_assoc();
    $dbKode = $row['kode_unik'] === null ? null : (int)$row['kode_unik'];
    $total = $dbKode === null ? null : $base + (int)ceil($base * 0.007) + $dbKode;
    echo "alloc kode=" . json_encode($kode) . " db_kode=" . json_encode($dbKode)
       . " status={$row['status']} total_mod=" . ($total === null ? '-' : $total % 1000) . "\n";
    $ok = $kode !== null && $kode === $dbKode && $kode !== $denyKode
        && !isset($deny[$total]) && ($total % 1000) >= 59 && ($total % 1000) <= 199;
    echo $ok ? "ALLOC-DENY-SKIP-OK\n" : "ALLOC-DENY-SKIP-FAIL\n";
    exit($ok ? 0 : 1);
} elseif ($mode === 'cleanup') {
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A42BALLOC-%'");
    echo "cleanup deleted=" . $db->affected_rows . "\n";
}
