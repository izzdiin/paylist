<?php
// a34-dev2.php — Audit34 uji klaim-resi (staging deV2 saja).
// Dijalankan DI DALAM container deV2: docker exec deV2 php /tmp/a34-dev2.php <mode> [args]
// Mode: state | setup | mkfixture TAG | mkfixture-same TAG SRC | mklog TAG PKG DIGITS DEDUPE [RECEIVED_AT]
//   verify TAG | apply-one LOGID | rematch-one LOGID | resolve-one LOGID PROFORMA BUKTI PROVIDER
//   force-one LOGID PROFORMA BUKTI PROVIDER | claim-one REF LOGID
//   bind-one BUKTI LOGID TARGET ACTION PROVIDER | set-received LOGID DATETIME
//   logof DEDUPE | cleanup
// Fixture: proforma idtrx LIKE 'A34-%', log dedupe LIKE 'a34-%',
// pelanggan uji 999999034 (kontak+router kosong -> tanpa efek luar).
// TIDAK mencetak total eksak (hanya mod/kode/count/digest-prefix),
// TIDAK mencetak secret/nilai hash. Tanpa WA/email eksternal.
// Antrean lama 918/919/920 tidak disentuh. Tanpa putus-respons pasca-commit.
error_reporting(E_ALL & ~E_DEPRECATED);
$env = [];
foreach (['/var/www/.env', '/usr/local/app/deV2/.env'] as $ef) {
    if (is_readable($ef)) {
        foreach (file($ef) as $l) {
            $l = trim($l);
            if ($l !== '' && strpos($l, '=') !== false) { [$k, $v] = explode('=', $l, 2); $env[trim($k)] = trim($v, " \t'\""); }
        }
        break;
    }
}
$db = new mysqli($env['DB_HOST'], $env['DB_USERNAME'], $env['DB_PASSWORD'], $env['DB_NAME']);
require_once '/var/www/html/bayarQR/qris_match.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
$mode = $argv[1] ?? 'state';
$PEL = 999999034;
$SHOP = 'com.pushnotif.shopeepaymerchantid';
$GOPAY = 'com.pushnotif.gopaymerchantid';

function q1($db, $sql) { $r = $db->query($sql); return $r ? $r->fetch_assoc() : null; }
function fbase($b) { $bi = (int)ceil((float)$b); return $bi + (int)ceil($bi * 0.007); }
function digitsOf($code) { return '8888' . sprintf('%04d', $code) . sprintf('%08d', $code); }
function tagCode($tag) {
    $m = ['K1' => 2001, 'K2' => 2002, 'K3' => 2003, 'K4' => 2004, 'K5' => 2005,
          'K6' => 2006, 'K7' => 2007, 'K8' => 2008, 'K9' => 2009, 'K10' => 2010,
          'R1' => 2011, 'F1' => 2012, 'H1' => 2013, 'H2' => 2014, 'H3' => 2015];
    if (isset($m[$tag])) return $m[$tag];
    if (preg_match('/^D(\d+)$/', $tag, $mm)) return 2016 + (int)$mm[1];
    return 0;
}
function denySet($db) {
    $s = []; $r = $db->query("SELECT total FROM paylist_legacy_deny_total");
    while ($row = $r->fetch_assoc()) $s[(int)$row['total']] = true;
    return $s;
}
function tombSet($db) {
    $s = []; $r = $db->query("SELECT total FROM paylist_legacy_tombstone_total");
    while ($row = $r->fetch_assoc()) $s[(int)$row['total']] = true;
    return $s;
}
function usedSets($db) {
    $tot = []; $kod = [];
    $r = $db->query("SELECT tagihan, total_tagihan, kode_unik FROM proforma WHERE status='UNPAID' AND kode_unik IS NOT NULL");
    while ($u = $r->fetch_assoc()) {
        $kod[(int)$u['kode_unik']] = true;
        $base = ((float)$u['total_tagihan'] > 0) ? (float)$u['total_tagihan'] : (float)$u['tagihan'];
        $tot[fbase($base) + (int)$u['kode_unik']] = true;
    }
    return [$tot, $kod];
}
function pickAmount($db, $tag) {
    $deny = denySet($db); $tomb = tombSet($db);
    [$usedTot, $usedKod] = usedSets($db);
    for ($base = 301000; $base <= 399000; $base += 1000) {
        for ($kode = 201; $kode <= 999; $kode++) {
            $total = fbase($base) + $kode;
            $mod = $total % 1000;
            if ($mod < 200 || $mod > 999) continue;
            if (isset($deny[$total]) || isset($tomb[$total]) || isset($usedTot[$total]) || isset($usedKod[$kode])) continue;
            return [$base, $kode, $total];
        }
    }
    return null;
}
function insertProforma($db, $tag, $base, $kode) {
    $idtrx = 'A34-' . $tag;
    $db->query("DELETE FROM proforma WHERE idtrx='$idtrx'");
    $pel = (int)$GLOBALS['PEL'];
    $st = $db->prepare("INSERT INTO proforma (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_terbit, biaya_instalasi, addon, diskon, total_tagihan, pajak, status, kode_unik) VALUES (?, $pel, 'Demo', 'A34-TEST', ?, CURDATE(), 0, 0, 0, ?, 0, 'UNPAID', ?)");
    $st->bind_param('sdii', $idtrx, $base, $base, $kode); $st->execute();
    $id = $db->insert_id; $st->close();
    echo json_encode(['tag' => $tag, 'proforma_id' => $id, 'idtrx' => $idtrx, 'base' => $base, 'kode' => $kode, 'total_mod' => (fbase($base) + $kode) % 1000]) . "\n";
    return [$id, $base, $kode, fbase($base) + $kode];
}
function mkProforma($db, $tag) {
    $pick = pickAmount($db, $tag);
    if (!$pick) { echo "mkfixture $tag GAGAL: tidak ada (base,kode) bebas di kelas 200-999\n"; exit(1); }
    return insertProforma($db, $tag, $pick[0], $pick[1]);
}
function proformaTotal($db, $tag) {
    $p = q1($db, "SELECT tagihan, total_tagihan, kode_unik FROM proforma WHERE idtrx='A34-$tag'");
    if (!$p) return null;
    $base = ((float)$p['total_tagihan'] > 0) ? (float)$p['total_tagihan'] : (float)$p['tagihan'];
    return [$p, fbase($base) + (int)$p['kode_unik']];
}
function mkLog($db, $tag, $pkg, $digits, $dedupe, $receivedAt = null) {
    $pt = proformaTotal($db, $tag);
    if (!$pt) { echo "mklog $tag GAGAL: proforma tidak ada\n"; exit(1); }
    [$p, $total] = $pt;
    if ($pkg === 'shopee') {
        $sp = $GLOBALS['SHOP'];
        $txt = 'Rp ' . number_format($total, 0, ',', '.') . ' masuk. transaksi ' . $digits . ' di Intermedia.';
    } else {
        $sp = $GLOBALS['GOPAY'];
        $txt = 'Rp ' . number_format($total, 0, ',', '.') . ' masuk di Intermedia.';
    }
    $recv = $receivedAt ? "'" . $db->real_escape_string($receivedAt) . "'" : 'NOW()';
    $st = $db->prepare("INSERT INTO qris_notif_log (device, source_pkg, amount, raw_title, raw_text, notif_time, received_at, dedupe_key, match_status, payload_json) VALUES ('a34', ?, ?, 'Pembayaran QRIS', ?, NOW(), $recv, ?, 'logged', '{}')");
    $st->bind_param('siss', $sp, $total, $txt, $dedupe); $st->execute();
    $id = $db->insert_id; $st->close();
    $m = qris_match_notification($db, $id);
    echo json_encode(['log_id' => $id, 'tag' => $tag, 'total_mod' => $total % 1000, 'match' => $m]) . "\n";
    return [$id, $m, $total];
}
function fixtureState($db, $tag) {
    $idtrx = 'A34-' . $tag;
    $p = q1($db, "SELECT id, status, kode_unik, tagihan, total_tagihan FROM proforma WHERE idtrx='$idtrx'");
    if (!$p) return ['tag' => $tag, 'ada' => false];
    $base = ((float)$p['total_tagihan'] > 0) ? (float)$p['total_tagihan'] : (float)$p['tagihan'];
    $total = ($p['kode_unik'] === null) ? null : fbase($base) + (int)$p['kode_unik'];
    $pem = (int)q1($db, "SELECT COUNT(*) c FROM pemasukan WHERE idtrx='$idtrx'")['c'];
    $logs = [];
    $r = $db->query("SELECT id, dedupe_key, match_status, applied_at, apply_note, receipt_ref, spent_of_log_id, rematch_count FROM qris_notif_log WHERE dedupe_key LIKE 'a34-" . strtolower($tag) . "%' ORDER BY id");
    while ($row = $r->fetch_assoc()) $logs[] = $row;
    $outbox = 0; $claims = 0; $watch = 0; $binds = 0;
    foreach ($logs as $lg) {
        $lid = (int)$lg['id'];
        $outbox += (int)q1($db, "SELECT COUNT(*) c FROM qris_effect_outbox WHERE log_id=$lid")['c'];
        if (!empty($lg['receipt_ref'])) $claims += (int)q1($db, "SELECT COUNT(*) c FROM qris_receipt_claims WHERE receipt_ref='" . $db->real_escape_string($lg['receipt_ref']) . "' AND log_id=$lid")['c'];
        $binds += (int)q1($db, "SELECT COUNT(*) c FROM qris_evidence_bindings WHERE log_id=$lid")['c'];
        $watch += (int)q1($db, "SELECT COUNT(*) c FROM qris_evidence_watch WHERE log_id=$lid")['c'];
    }
    return ['tag' => $tag, 'ada' => true, 'proforma_id' => (int)$p['id'], 'status' => $p['status'], 'kode' => $p['kode_unik'] === null ? null : (int)$p['kode_unik'], 'total_mod' => $total === null ? null : ($total % 1000), 'pemasukan' => $pem, 'logs' => $logs, 'outbox' => $outbox, 'claims' => $claims, 'watch' => $watch, 'bindings' => $binds];
}
function cleanupAll($db) {
    $db->query("DELETE FROM qris_effect_outbox WHERE log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'a34-%')");
    echo "cleanup outbox deleted=" . $db->affected_rows . "\n";
    $db->query("DELETE FROM qris_evidence_bindings WHERE log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'a34-%')");
    echo "cleanup bindings deleted=" . $db->affected_rows . "\n";
    $db->query("DELETE FROM qris_receipt_claims WHERE log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'a34-%')");
    echo "cleanup claims deleted=" . $db->affected_rows . "\n";
    $db->query("DELETE FROM qris_evidence_watch WHERE log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'a34-%')");
    echo "cleanup watch deleted=" . $db->affected_rows . "\n";
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'a34-%'");
    echo "cleanup logs deleted=" . $db->affected_rows . "\n";
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A34-%'");
    echo "cleanup pemasukan deleted=" . $db->affected_rows . "\n";
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'A34-%'");
    echo "cleanup proforma deleted=" . $db->affected_rows . "\n";
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=" . $GLOBALS['PEL']);
    echo "cleanup pelanggan deleted=" . $db->affected_rows . "\n";
    echo "cleanup selesai\n";
}

if ($mode === 'state') {
    $m = $db->query("SELECT version, generation, source_epoch, total_count, LEFT(digest,12) d FROM paylist_legacy_deny_meta WHERE id=1")->fetch_assoc();
    echo "meta ver=" . (int)$m['version'] . " gen=" . (int)$m['generation'] . " epoch=" . (int)$m['source_epoch'] . " count=" . (int)$m['total_count'] . " digest=" . $m['d'] . "\n";
    $deny = denySet($db);
    echo "deny count=" . count($deny) . " mods=[" . implode(',', array_map(fn($t) => $t % 1000, array_keys($deny))) . "]\n";
    $tomb = tombSet($db);
    echo "tomb count=" . count($tomb) . " mods=[" . implode(',', array_map(fn($t) => $t % 1000, array_keys($tomb))) . "]\n";
    $q = $db->query("SELECT id, match_status, applied_at IS NULL AS belum FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id");
    while ($x = $q->fetch_assoc()) echo "antrean id=" . $x['id'] . " status=" . $x['match_status'] . " applied_null=" . (int)$x['belum'] . "\n";
    echo "sha-match=" . hash_file('sha256', '/var/www/html/bayarQR/qris_match.php') . "\n";
    echo "sha-apply=" . hash_file('sha256', '/var/www/html/bayarQR/qris_apply.php') . "\n";
    echo "sha-outbox=" . hash_file('sha256', '/var/www/html/bayarQR/effect_outbox.php') . "\n";
    echo "sha-in=" . hash_file('sha256', '/var/www/html/finance/in.php') . "\n";
    echo "fixture proforma A34%=" . (int)q1($db, "SELECT COUNT(*) c FROM proforma WHERE idtrx LIKE 'A34-%'")['c'] . " log a34-%=" . (int)q1($db, "SELECT COUNT(*) c FROM qris_notif_log WHERE dedupe_key LIKE 'a34-%'")['c'] . " pemasukan A34%=" . (int)q1($db, "SELECT COUNT(*) c FROM pemasukan WHERE idtrx LIKE 'A34-%'")['c'] . "\n";
    echo "lock-bebas=" . (int)$db->query("SELECT IS_FREE_LOCK('paylist_kode_unik_v2new') f")->fetch_assoc()['f'] . "\n";
} elseif ($mode === 'setup') {
    cleanupAll($db);
    $db->query("INSERT INTO pelanggan (id_pelanggan, username, nama_pelanggan, layanan, email, no_hp, tagihan, tanggal_pemasangan, password, pajak, status_pembayaran, router, masa_aktif, poin) VALUES ($PEL, '$PEL', 'STG A34', 'A34-TEST', '', '', 0, '2026-01-01', 'x', 0, 'UNPAID', NULL, '10', 0)");
    echo "pelanggan uji dibuat id=$PEL (kontak+router kosong -> tanpa efek luar)\n";
    foreach (['K1', 'K3', 'K5', 'K7', 'K9', 'F1', 'H1', 'H2', 'H3'] as $tag) mkProforma($db, $tag);
    echo "setup selesai\n";
} elseif ($mode === 'mkfixture') {
    $tag = $argv[2] ?? '';
    if ($tag === '' || tagCode($tag) === 0) { echo "mkfixture: tag tidak dikenal\n"; exit(1); }
    mkProforma($db, $tag);
} elseif ($mode === 'mkfixture-same') {
    // Duplikat total proforma sumber (base+kode sama, idtrx beda) — untuk
    // uji lintas-tagihan. Langsung INSERT, lewati alokator.
    $tag = $argv[2] ?? ''; $src = $argv[3] ?? '';
    $p = q1($db, "SELECT tagihan, total_tagihan, kode_unik FROM proforma WHERE idtrx='A34-$src'");
    if (!$p || $tag === '' || tagCode($tag) === 0) { echo "mkfixture-same GAGAL\n"; exit(1); }
    $base = ((float)$p['total_tagihan'] > 0) ? (float)$p['total_tagihan'] : (float)$p['tagihan'];
    insertProforma($db, $tag, (int)$base, (int)$p['kode_unik']);
} elseif ($mode === 'mklog') {
    $tag = $argv[2] ?? ''; $pkg = $argv[3] ?? 'shopee';
    $digits = $argv[4] ?? ''; $dedupe = $argv[5] ?? '';
    $recv = $argv[6] ?? null;
    if ($tag === '' || $dedupe === '') { echo "mklog: argumen kurang\n"; exit(1); }
    if ($digits === '' || $digits === '-') $digits = digitsOf(tagCode($tag));
    mkLog($db, $tag, $pkg, $digits, $dedupe, $recv);
} elseif ($mode === 'verify') {
    $tag = $argv[2] ?? '';
    $s = fixtureState($db, $tag);
    if (!$s['ada']) { echo "$tag TIDAK-ADA\n"; exit(0); }
    $logTxt = [];
    foreach ($s['logs'] as $lg) {
        $logTxt[] = 'id=' . $lg['id'] . ':' . $lg['match_status'] . ':applied=' . ($lg['applied_at'] === null ? 'NULL' : 'ISI') . ':ref=' . ($lg['receipt_ref'] ?? '-') . ':spent_of=' . ($lg['spent_of_log_id'] ?? '-') . ':rc=' . $lg['rematch_count'];
    }
    echo "$tag proforma=" . $s['proforma_id'] . " status=" . $s['status'] . " kode=" . $s['kode'] . " total_mod=" . $s['total_mod'] . " pemasukan=" . $s['pemasukan'] . " outbox=" . $s['outbox'] . " claims=" . $s['claims'] . " watch=" . $s['watch'] . " bindings=" . $s['bindings'] . " logs=[" . implode(' | ', $logTxt) . "]\n";
} elseif ($mode === 'cleanup') {
    cleanupAll($db);
} elseif ($mode === 'apply-one') {
    $logId = (int)($argv[2] ?? 0);
    $r = qris_apply_payment($db, $logId);
    echo json_encode(['log_id' => $logId, 'applied' => !empty($r['applied']), 'steps' => $r['steps'] ?? []]) . "\n";
} elseif ($mode === 'rematch-one') {
    $logId = (int)($argv[2] ?? 0);
    $r = qris_rematch_log($db, $logId, 'a34-uji');
    echo json_encode($r) . "\n";
} elseif ($mode === 'resolve-one') {
    $logId = (int)($argv[2] ?? 0); $prof = (int)($argv[3] ?? 0);
    $bukti = $argv[4] ?? ''; $prov = $argv[5] ?? '';
    $r = qris_resolve_spent($db, $logId, 'a34-uji', $bukti, $prof, $prov);
    echo json_encode($r) . "\n";
} elseif ($mode === 'force-one') {
    $logId = (int)($argv[2] ?? 0); $prof = (int)($argv[3] ?? 0);
    $bukti = $argv[4] ?? ''; $prov = $argv[5] ?? '';
    $r = qris_force_match($db, $logId, 'a34-uji', $bukti, $prof, $prov);
    echo json_encode($r) . "\n";
} elseif ($mode === 'claim-one') {
    $ref = $argv[2] ?? ''; $logId = (int)($argv[3] ?? 0);
    [$ok, $err] = qris_claim_receipt_ref($db, $ref, $logId);
    echo json_encode(['ok' => $ok, 'err' => $err]) . "\n";
} elseif ($mode === 'bind-one') {
    $bukti = $argv[2] ?? ''; $logId = (int)($argv[3] ?? 0);
    $target = (int)($argv[4] ?? 0); $action = $argv[5] ?? 'forcematch'; $prov = $argv[6] ?? '';
    [$ok, $note] = qris_bind_evidence($db, $bukti, $logId, $target, $action, 'a34-uji', $prov);
    echo json_encode(['ok' => $ok, 'note' => $note]) . "\n";
} elseif ($mode === 'set-received') {
    $logId = (int)($argv[2] ?? 0); $dt = $db->real_escape_string($argv[3] ?? '');
    $db->query("UPDATE qris_notif_log SET received_at='$dt' WHERE id=$logId");
    echo "set-received log=$logId affected=" . $db->affected_rows . "\n";
} elseif ($mode === 'count-claims') {
    $ref = $db->real_escape_string($argv[2] ?? '');
    $c = (int)q1($db, "SELECT COUNT(*) c FROM qris_receipt_claims WHERE receipt_ref='$ref'")['c'];
    $o = q1($db, "SELECT log_id FROM qris_receipt_claims WHERE receipt_ref='$ref'");
    echo "claims ref count=$c owner=" . ($o ? (int)$o['log_id'] : '-') . "\n";
} elseif ($mode === 'logof') {
    $dd = $db->real_escape_string($argv[2] ?? '');
    $row = q1($db, "SELECT id, match_status, applied_at, matched_id_proforma, apply_note, receipt_ref, spent_of_log_id, rematch_count FROM qris_notif_log WHERE dedupe_key='$dd'");
    echo json_encode($row ?: null) . "\n";
} else {
    echo "mode tidak dikenal: $mode\n"; exit(1);
}
