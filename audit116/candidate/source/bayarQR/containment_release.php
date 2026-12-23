<?php
// Audit88 paritas bayarQR staging (port audit87 terintegrasi,
// dialek qris_notif_log/proforma). Produksi tidak disentuh;
// release tetap disabled tanpa config otoritas terprovisi.
// Pelepasan manual containment B — CLI SAJA (web = 403).
// SLA operator: antrean karantina ditinjau <= 24 jam; event sah
// dengan bukti lengkap dilepas <= 24 jam sejak bukti lengkap.
// Rollback: pause/manual + ingress eksternal ditahan +
// release dinonaktifkan; jangan buka ulang rematch rentan.
//
// Antrean:  php containment_release.php --list
// Lepas:    php containment_release.php --log=ID --payment=ID \
//             --actor=NAMA_TERDAFTAR_BERTUGAS --evidence=REF \
//             --paid-at="Y-m-d H:i:s" --target=ID_PELANGGAN \
//             --provider=shopeepay|gopay|lainnya \
//             --merchant-evidence-ref=v1:<source>:<provider>:
//             <account>:<amount>:<order>:<txn> (WAJIB tiap
//             release manual, audit115; --merchant-account
//             atestasi saja, bukan bukti dan tidak cukup)
// Handoff:  php containment_release.php \
//             --handoff-hold-dedupe=DEDUPE_HOLD_ASAL --payment=ID \
//             --actor=... --evidence=... --paid-at=... \
//             --target=... --provider=...
//           (settlement di billing ini atas hold route-hold/
//           jeda billing lain, TANPA posting ulang event;
//           linkage durabel audit + payload baris rekonsiliasi)
// Tutup hold asal (di billing asal, sesudah handoff lunas):
//           php containment_release.php --close-hold --log=ID \
//             --actor=... --evidence=... --paid-at=... \
//             --provider=...
// Audit87: eksekutor tetap memproses tujuan v2New lewat
// --destination-billing=v2new (writer terpin) / handoff
// --origin-billing + --destination-billing; closure
// --origin-billing dari host eksekutor. --init-journal
// provisi genesis (release_enabled=false), --journal-
// identity verifikasi rantai read-only. Audit91:
// --journal-reconcile read-only murni (tidak menulis
// anchor); --journal-anchor-provision (satu kali A89->A90)
// / --journal-anchor-recover (established) hanya operator
// release_enabled=false + --trusted-recorded-seq=N
// --trusted-recorded-head=SHA256 independen persis tail;
// --journal-restore tanpa anchor sah wajib trusted sama.
// Audit86: semua mode release/closure hanya lewat satu
// otoritas eksklusif release_authority.php — config tetap di
// luar webroot (operator/backup bernama + active_role, pin
// identitas DB kedua billing, lock_path serialisasi
// check-through-commit, audit_log_path JSONL fsync sebelum
// kredit). Tanpa config itu release DISABLED fail-closed.
// Opsi audit84 --cross-db/--cross-audit-log DITOLAK
// (caller-supplied). Bukti wajib independen: referensi
// provider/struk nominal persis, waktu bayar masuk akal,
// identitas tagihan tujuan dinyatakan.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "forbidden\n";
    exit;
}
error_reporting(E_ALL & ~E_DEPRECATED);
require_once __DIR__ . '/containment_b.php';
// Audit91: billing tree ini hanya untuk --list RO antrean
// tree + destination/origin default + dialek callback.
// Entry release/handoff/closure = koneksi RO eksekutor
// terpin config otoritas (bukan writer tree hardcoded
// audit90 yang memicu BLOCK_NON_EXECUTOR di bayarQR, bukan
// db_config primer web); writer tujuan scoped dibuka
// otoritas per destination.
$treeBilling91 = 'v2new';
$treeDialect91 = 'qris';
$treeCallback91 = 'qris_containment_b_release';
$db = null;

foreach ($argv as $arg) {
    if (strpos((string)$arg, '--cross-db') === 0
        || strpos((string)$arg, '--cross-audit-log') === 0) {
        echo json_encode(['ok' => false, 'applied' => false,
            'authority_decision' => 'BLOCK_CALLER_SUPPLIED',
            'note' => 'opsi caller-supplied cross-db/cross-audit-log ditolak — pin DB + path audit hanya config tetap otoritas release (audit86)']) . "\n";
        exit(1);
    }
}
// Audit90: antrean/identitas journal hanya CLI uid
// operator/backup terdaftar (bukan uid web walau db_config
// primer terbaca web untuk notify karantina).
foreach ($argv as $arg90) {
    if ($arg90 === '--list' || $arg90 === '--journal-identity') {
        [$gateOk, $gateNote, $gateDec] = paylist_release_authority_cli_operator_ok();
        if (!$gateOk) {
            echo json_encode(['ok' => false, 'applied' => false,
                'authority_decision' => $gateDec, 'note' => $gateNote],
                JSON_UNESCAPED_SLASHES) . "\n";
            exit(1);
        }
    }
}
$opts = getopt('', array('list', 'limit:', 'offset:', 'log:', 'payment:', 'proforma:', 'actor:', 'evidence:', 'paid-at:', 'target:', 'provider:', 'merchant-account:', 'merchant-evidence-ref:', 'handoff-hold-dedupe:', 'close-hold', 'destination-billing:', 'origin-billing:', 'init-journal', 'journal-identity', 'journal-backup:', 'journal-restore:', 'journal-reconcile', 'journal-anchor-provision', 'journal-anchor-recover', 'checkpoint-recover', 'trusted-recorded-seq:', 'trusted-recorded-head:'));
if (isset($opts['list'])) {
    [$db, $connErr90] = paylist_release_authority_cli_conn($treeBilling91, 'ro');
    if (!($db instanceof mysqli)) {
        echo json_encode(['ok' => false, 'applied' => false,
            'authority_decision' => 'BLOCK_DISABLED', 'note' => $connErr90],
            JSON_UNESCAPED_SLASHES) . "\n";
        exit(1);
    }
    // Audit83 B5: tidak ada antrean terdampar diam-diam —
    // semua baris belum diterapkan berstatus keputusan tahan
    // (ambiguous/logged/spent) tampil tertua dulu (SLA 24 jam)
    // dengan total + paging eksplisit.
    $limit = max(1, min(500, (int)($opts['limit'] ?? 200)));
    $offset = max(0, (int)($opts['offset'] ?? 0));
    $where = "applied_at IS NULL AND (match_status IN ('ambiguous','logged','matched') "
        . "OR spent_of_log_id IS NOT NULL)";
    $totRes = $db->query("SELECT COUNT(*) AS n FROM qris_notif_log WHERE $where");
    $total = $totRes ? (int)$totRes->fetch_assoc()['n'] : -1;
    $res = $db->query(
        "SELECT id, amount, match_status, matched_id_proforma, spent_of_log_id, received_at, apply_note FROM qris_notif_log "
        . "WHERE $where ORDER BY id ASC LIMIT $limit OFFSET $offset"
    );
    $n = 0;
    while ($res && ($row = $res->fetch_assoc())) {
        $n++;
        echo json_encode($row, JSON_UNESCAPED_SLASHES) . "\n";
    }
    echo "quarantine_total=$total shown=$n offset=$offset limit=$limit sla_review_max=24h\n";
    exit(0);
}
$journalMode90 = isset($opts['journal-backup']) || isset($opts['journal-restore'])
    || isset($opts['journal-reconcile']) || isset($opts['init-journal'])
    || isset($opts['journal-identity'])
    || isset($opts['journal-anchor-provision'])
    || isset($opts['journal-anchor-recover'])
    || isset($opts['checkpoint-recover']);
if (!$journalMode90) {
    // Audit91: entry eksekutor terpin RO (executor_billing
    // config), apa pun tree CLI ini; destination/origin +
    // writer scoped ditentukan otoritas di bawah lock.
    [$db, $executor91, $connErr91, $connDec91] =
        paylist_release_authority_cli_executor_conn();
    if (!($db instanceof mysqli)) {
        echo json_encode(['ok' => false, 'applied' => false,
            'authority_decision' => $connDec91 ?? 'BLOCK_DISABLED',
            'note' => $connErr91],
            JSON_UNESCAPED_SLASHES) . "\n";
        exit(1);
    }
}
if (isset($opts['journal-backup'])) {
    $res = paylist_release_authority_journal_backup(
        (string)($opts['actor'] ?? ''), (string)$opts['journal-backup']);
} elseif (isset($opts['journal-restore'])) {
    $res = paylist_release_authority_journal_restore(
        (string)($opts['actor'] ?? ''), (string)$opts['journal-restore'],
        $opts['trusted-recorded-seq'] ?? null,
        $opts['trusted-recorded-head'] ?? null);
} elseif (isset($opts['journal-anchor-provision'])
    || isset($opts['journal-anchor-recover'])) {
    $res = paylist_release_authority_journal_anchor_repair(
        (string)($opts['actor'] ?? ''),
        isset($opts['journal-anchor-provision']) ? 'provision' : 'recover',
        $opts['trusted-recorded-seq'] ?? null,
        $opts['trusted-recorded-head'] ?? null);
} elseif (isset($opts['checkpoint-recover'])) {
    // Audit93: pulihkan suffix checkpoint tertunda, hanya
    // operator CLI release_enabled=false (dicek otoritas).
    $res = paylist_release_authority_checkpoint_recover(
        (string)($opts['actor'] ?? ''));
} elseif (isset($opts['journal-reconcile'])) {
    $res = paylist_release_authority_journal_reconcile((string)($opts['actor'] ?? ''));
} elseif (isset($opts['init-journal'])) {
    $res = paylist_release_authority_journal_init((string)($opts['actor'] ?? ''));
} elseif (isset($opts['journal-identity'])) {
    $res = paylist_release_authority_journal_identity();
} elseif (isset($opts['close-hold'])) {
    $res = paylist_release_handoff_close(
        $db, (int)($opts['log'] ?? 0),
        (string)($opts['actor'] ?? ''), (string)($opts['evidence'] ?? ''),
        (string)($opts['provider'] ?? ''), (string)($opts['paid-at'] ?? ''),
        (string)($opts['origin-billing'] ?? ''));
} elseif (trim((string)($opts['handoff-hold-dedupe'] ?? '')) !== '') {
    $res = paylist_release_handoff_reconcile(
        $db, (string)$opts['handoff-hold-dedupe'],
        (int)($opts['proforma'] ?? $opts['payment'] ?? 0), (string)($opts['actor'] ?? ''),
        (string)($opts['evidence'] ?? ''), (string)($opts['paid-at'] ?? ''),
        (string)($opts['target'] ?? ''), (string)($opts['provider'] ?? ''),
        $treeCallback91,
        (string)($opts['destination-billing'] ?? $treeBilling91),
        (string)($opts['origin-billing'] ?? ''),
        (string)($opts['merchant-account'] ?? ''),
        (string)($opts['merchant-evidence-ref'] ?? ''));
} elseif (trim((string)($opts['destination-billing'] ?? '')) !== '') {
    // Audit87: invoice sah billing tujuan diproses host
    // eksekutor tetap lewat writer tujuan terpin.
    $res = paylist_release_destination_direct(
        $db, (string)$opts['destination-billing'],
        (int)($opts['log'] ?? 0), (int)($opts['proforma'] ?? $opts['payment'] ?? 0),
        (string)($opts['actor'] ?? ''), (string)($opts['evidence'] ?? ''),
        (string)($opts['paid-at'] ?? ''), (string)($opts['target'] ?? ''),
        (string)($opts['provider'] ?? ''), 'qris_containment_b_release',
        (string)($opts['merchant-account'] ?? ''),
        (string)($opts['merchant-evidence-ref'] ?? ''));
} else {
    $res = qris_containment_b_release(
        $db,
        (int)($opts['log'] ?? 0),
        (int)($opts['proforma'] ?? $opts['payment'] ?? 0),
        (string)($opts['actor'] ?? ''),
        (string)($opts['evidence'] ?? ''),
        (string)($opts['paid-at'] ?? ''),
        (string)($opts['target'] ?? ''),
        (string)($opts['provider'] ?? ''), '', '',
        (string)($opts['merchant-account'] ?? ''),
        (string)($opts['merchant-evidence-ref'] ?? '')
    );
}
echo json_encode($res, JSON_UNESCAPED_SLASHES) . "\n";
exit(!empty($res['ok']) ? 0 : 1);
