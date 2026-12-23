<?php
// Audit91-anchor harness staging iso: provisioning satu kali
// vs recovery established, reconcile read-only, trusted
// recorded head/seq, release_enabled=false sebelum repair,
// lost anchor + truncated valid prefix journal-only
// reservation tanpa re-anchor/konflik retry, anchor
// behind/korup/ahead, gagal tulis anchor/restore, lock-loss.
// Root container hanya orkestrator fixture; asersi CLI
// sebagai operator1000/backup1001/web1002 via setpriv.
// Secret hanya env, tidak dicetak. Produksi tidak disentuh.
error_reporting(E_ALL & ~E_DEPRECATED);
$PASS = 0; $FAIL = 0;
function ck($label, $cond, $extra = '') {
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "PASS $label\n"; }
    else { $FAIL++; echo "FAIL $label" . ($extra !== '' ? " :: $extra" : '') . "\n"; }
}
function runAs($uid, $gid, $cmd) {
    $full = 'setpriv --reuid=' . (int)$uid . ' --regid=' . (int)$gid
        . ' --clear-groups --no-new-privs ' . $cmd . ' 2>&1';
    $out = []; $rc = 0;
    exec($full, $out, $rc);
    return [$rc, implode("\n", $out)];
}
$WEB = [1002, 1006]; $OP = [1000, 1005]; $BK = [1001, 1005];
$AUTH = '/srv/a91/authority';
$JOURNAL = $AUTH . '/cross-audit.jsonl';
$ANCHOR = $JOURNAL . '.head-anchor.json';
$LOCKF = $AUTH . '/release.lock';
$CONFIG = '/srv/a91/paylist-release-authority.json';
$CONTAIN = 'php /srv/a91/html/bayarQR/containment_release.php';
function jhash($p) { return is_file($p) ? hash_file('sha256', $p) : 'absent'; }
function anchor() {
    global $ANCHOR;
    $a = json_decode((string)@file_get_contents($ANCHOR), true);
    return is_array($a) ? $a : null;
}
function cli($who, $args) {
    global $CONTAIN;
    [$rc, $out] = runAs($who[0], $who[1], "$CONTAIN $args");
    $d = json_decode(trim($out), true);
    return [$rc, is_array($d) ? $d : ['ok' => false, 'note' => $out], $out];
}
function reconcileAs($who, $actor) {
    return cli($who, "--journal-reconcile --actor=$actor");
}
function repairAs($who, $actor, $mode, $tSeq = null, $tHead = null) {
    $args = "--journal-anchor-$mode --actor=$actor";
    if ($tSeq !== null) $args .= " --trusted-recorded-seq=$tSeq";
    if ($tHead !== null) $args .= " --trusted-recorded-head=$tHead";
    return cli($who, $args);
}
function backupAs($who, $actor, $dest) {
    return cli($who, '--journal-backup=' . escapeshellarg($dest) . " --actor=$actor");
}
function restoreAs($actor, $src, $tSeq = null, $tHead = null, $who = null) {
    global $OP;
    $args = '--journal-restore=' . escapeshellarg($src) . " --actor=$actor";
    if ($tSeq !== null) $args .= " --trusted-recorded-seq=$tSeq";
    if ($tHead !== null) $args .= " --trusted-recorded-head=$tHead";
    return cli($who ?? $OP, $args);
}
function setConfig($mutate) {
    global $CONFIG;
    $cfg = json_decode(file_get_contents($CONFIG), true);
    $mutate($cfg);
    file_put_contents($CONFIG, json_encode($cfg, JSON_PRETTY_PRINT) . "\n");
    chown($CONFIG, 1000); chgrp($CONFIG, 1005); chmod($CONFIG, 0640);
}
function setRelease($enabled, $provisioned = null) {
    setConfig(function (&$c) use ($enabled, $provisioned) {
        $c['release_enabled'] = $enabled;
        $c['destination_release_enabled'] =
            ['warganet' => $enabled, 'v2new' => $enabled];
        if ($provisioned !== null) {
            $c['journal_anchor_provisioned'] = $provisioned;
        }
    });
}
function releaseConfigAsOperator() {
    $code = 'require "/srv/a91/html/bayarQR/release_authority.php";'
        . ' [$c,$e]=paylist_release_authority_config();'
        . ' echo json_encode(["ok"=>$c!==null,"note"=>$e]);';
    [$rc, $out] = runAs(1000, 1005, 'php -r ' . escapeshellarg($code));
    $d = json_decode(trim($out), true);
    return [$rc, is_array($d) ? $d : ['ok' => false, 'note' => $out]];
}
function seedItemPath($n, $amount = null) {
    global $AUTH;
    $item = [[
        'origin_billing' => 'warganet', 'origin_log_id' => 77000 + $n,
        'origin_dedupe_key' => "a91-tail-$n", 'meta_log_id' => 47000 + $n,
        'tuple' => ['evidence_sha256' => hash('sha256', "a91-evidence-$n"),
            'provider' => 'gopay', 'paid_at' => '2026-12-18 11:00:00',
            'amount' => $amount ?? (150000 + $n),
            'destination_billing' => 'v2new',
            'destination_payment_id' => 27000 + $n,
            'destination_target' => (string)(37000 + $n)],
    ]];
    $path = $AUTH . "/backups/seed-$n.json";
    file_put_contents($path, json_encode($item));
    chown($path, 1000); chgrp($path, 1005); chmod($path, 0660);
    return $path;
}
function seedReservation($n, $amount = null) {
    global $OP;
    $path = seedItemPath($n, $amount);
    return runAs($OP[0], $OP[1],
        'php /srv/a91/harness/audit91-anchor-seed.php ' . escapeshellarg($path));
}
function truncateJournalToLines($keep) {
    global $JOURNAL;
    $lines = file($JOURNAL);
    $prefix = implode('', array_slice($lines, 0, $keep));
    clearstatcache(true, $JOURNAL);
    $inoBefore = stat($JOURNAL)['ino'];
    $fh = fopen($JOURNAL, 'r+');
    ftruncate($fh, strlen($prefix)); fflush($fh); fsync($fh); fclose($fh);
    clearstatcache(true, $JOURNAL);
    return [$prefix, $inoBefore, stat($JOURNAL)['ino']];
}
$admin = new mysqli('172.28.0.90', 'a91_admin', getenv('A91_ADMIN_PW'), 'a91_v2_iso', 3306);
if ($admin->connect_error) { echo "FAIL admin DB connect\n"; exit(2); }
function q1($sql) {
    global $admin;
    $r = $admin->query($sql);
    if (!$r) return null;
    $row = $r->fetch_assoc(); $r->close();
    return $row;
}

echo "== Provisioning satu kali A89->A90 (flag belum true) ==\n";
[$rc, $d] = cli($OP, '--journal-identity');
ck('identity awal exact flag provisioning false release false',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['anchor_status'] ?? '') === 'exact'
    && ($d['anchor_provisioned'] ?? true) === false
    && ($d['release_enabled'] ?? true) === false, json_encode($d));
$genesisHead = $d['head_sha256'] ?? '';
[$rc, $out] = seedReservation(1);
ck('reservasi journal-only R1 seq1 anchor maju', $rc === 0, "rc=$rc $out");
$b0 = $AUTH . '/backups/journal-b0.jsonl';
[$rc, $d] = backupAs($OP, 'Izzudin', $b0);
$man0 = $d['manifest'] ?? [];
ck('backup b0 manifest trusted_record seq1 persis anchor',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($man0['trusted_record']['seq'] ?? -1) === 1
    && ($man0['trusted_record']['head_sha256'] ?? '') === (anchor()['head_sha256'] ?? 'x'),
    json_encode($d));
unlink($ANCHOR);
$jHash1 = jhash($JOURNAL);
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile read-only anchor missing BLOCK scan lulus tanpa re-anchor',
    $rc !== 0 && ($d['ok'] ?? true) === false
    && ($d['anchor_status'] ?? '') === 'missing'
    && ($d['read_only'] ?? false) === true
    && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && !file_exists($ANCHOR) && jhash($JOURNAL) === $jHash1,
    json_encode($d));
[$rc, $d] = reconcileAs($BK, 'Ridwan');
ck('reconcile read-only backup aktor missing BLOCK tanpa tulis',
    $rc !== 0 && ($d['anchor_status'] ?? '') === 'missing'
    && !file_exists($ANCHOR), json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 1, $man0['head_sha256']);
ck('recover established ditolak flag belum true (bukan provision)',
    $rc !== 0 && ($d['ok'] ?? true) === false && !file_exists($ANCHOR),
    json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'provision');
ck('provision tanpa trusted record BLOCK tanpa re-anchor',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && !file_exists($ANCHOR), json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'provision', 0, $genesisHead);
ck('provision trusted tertinggal seq0 BLOCK tanpa re-anchor',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && !file_exists($ANCHOR) && jhash($JOURNAL) === $jHash1,
    json_encode($d));
[$rc, $d] = repairAs($BK, 'Ridwan', 'provision', 1, $man0['head_sha256']);
ck('provision aktor backup ditolak operator-only',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_ACTOR'
    && !file_exists($ANCHOR), json_encode($d));
foreach (['--journal-anchor-provision --actor=Izzudin'
            . ' --trusted-recorded-seq=1 --trusted-recorded-head=' . $man0['head_sha256'],
          '--journal-anchor-recover --actor=Izzudin'
            . ' --trusted-recorded-seq=1 --trusted-recorded-head=' . $man0['head_sha256'],
          '--journal-reconcile --actor=Izzudin',
          '--journal-identity'] as $mode) {
    [$rc, $d, $out] = cli($WEB, $mode);
    ck("direct CLI web ditolak: " . strtok($mode, ' '),
        $rc !== 0 && ($d['ok'] ?? true) === false && !file_exists($ANCHOR),
        "rc=$rc $out");
}
setRelease(true);
[$rc, $d] = repairAs($OP, 'Izzudin', 'provision', 1, $man0['head_sha256']);
ck('provision saat release_enabled=true BLOCK disabled wajib dulu',
    $rc !== 0
    && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_ANCHOR_REPAIR'
    && !file_exists($ANCHOR), json_encode($d));
[$rc, $d] = releaseConfigAsOperator();
ck('jalur release BLOCK flag provisioning belum true walau enabled',
    ($d['ok'] ?? true) === false
    && strpos((string)($d['note'] ?? ''), 'journal_anchor_provisioned') !== false,
    json_encode($d));
setRelease(false);
chmod($AUTH, 0570);
[$rc, $d] = repairAs($OP, 'Izzudin', 'provision', 1, $man0['head_sha256']);
chmod($AUTH, 0770);
ck('provision gagal tulis anchor BLOCK journal utuh anchor absen',
    $rc !== 0
    && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_ANCHOR_REPAIR'
    && !file_exists($ANCHOR) && jhash($JOURNAL) === $jHash1,
    json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'provision', 1, $man0['head_sha256']);
$a = anchor();
ck('provision satu kali PASS trusted persis provenance tercatat',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['anchor_status_before'] ?? '') === 'missing'
    && ($a['seq'] ?? -1) === 1
    && ($a['head_sha256'] ?? '') === $man0['head_sha256']
    && ($a['anchor_established_via'] ?? '') === 'provision-one-time'
    && ($a['trusted_recorded_seq'] ?? -1) === 1, json_encode($d));
$anchorHash1 = jhash($ANCHOR);
[$rc, $d] = repairAs($OP, 'Izzudin', 'provision', 1, $man0['head_sha256']);
ck('provision ulang anchor exact ditolak tidak ditulis ulang',
    $rc !== 0 && jhash($ANCHOR) === $anchorHash1, json_encode($d));
setRelease(true);
[$rc, $d] = releaseConfigAsOperator();
ck('release tetap BLOCK sebelum owner pin flag true',
    ($d['ok'] ?? true) === false, json_encode($d));
setRelease(true, true);
[$rc, $d] = releaseConfigAsOperator();
ck('release config lulus sesudah owner pin flag true',
    ($d['ok'] ?? false) === true, json_encode($d));
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile read-only exact PASS flag true enabled',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['anchor_status'] ?? '') === 'exact'
    && ($d['anchor_provisioned'] ?? false) === true
    && jhash($ANCHOR) === $anchorHash1, json_encode($d));

echo "== Established: lost anchor + truncated valid prefix journal-only ==\n";
[$rc, $out] = seedReservation(2);
ck('reservasi journal-only R2 seq2 tanpa marker DB', $rc === 0, "rc=$rc $out");
$b1 = $AUTH . '/backups/journal-b1.jsonl';
[$rc, $d] = backupAs($OP, 'Izzudin', $b1);
$man1 = $d['manifest'] ?? [];
ck('backup b1 trusted_record seq2 head R2',
    $rc === 0 && ($man1['trusted_record']['seq'] ?? -1) === 2
    && ($man1['head_sha256'] ?? '') === (anchor()['head_sha256'] ?? 'x'),
    json_encode($d));
// Truncasi in-place ke prefix valid seq1 (inode terpin sama)
// + anchor hilang: R2 journal-only hilang tanpa marker DB,
// scan divergensi prefix lulus (celah audit90).
[$prefix, $inoBefore, $inoAfter] = truncateJournalToLines(2);
unlink($ANCHOR);
$prefixHash = hash('sha256', $prefix);
ck('fixture truncasi prefix seq1 inode sama anchor hilang',
    $inoBefore === $inoAfter && !file_exists($ANCHOR)
    && jhash($JOURNAL) === $prefixHash);
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile read-only prefix terpotong+anchor hilang BLOCK tanpa re-anchor',
    $rc !== 0 && ($d['anchor_status'] ?? '') === 'missing'
    && ($d['seq'] ?? -1) === 1
    && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && !file_exists($ANCHOR) && jhash($JOURNAL) === $prefixHash,
    json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 2, $man1['head_sha256']);
ck('recover saat release_enabled=true BLOCK disabled wajib dulu',
    $rc !== 0
    && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_ANCHOR_REPAIR'
    && !file_exists($ANCHOR), json_encode($d));
setRelease(false);
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover');
ck('recover established tanpa trusted BLOCK tanpa re-anchor',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && !file_exists($ANCHOR), json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 2, $man1['head_sha256']);
ck('recover trusted seq2 di depan prefix seq1 BLOCK tail-loss no re-anchor',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && strpos((string)($d['note'] ?? ''), 'tail-loss') !== false
    && !file_exists($ANCHOR) && jhash($JOURNAL) === $prefixHash,
    json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'provision', 1, $man0['head_sha256']);
ck('provision ulang established ditolak flag true walau trusted prefix',
    $rc !== 0 && !file_exists($ANCHOR), json_encode($d));
// Retry konflik origin R2 tuple berbeda: append strict anchor
// hilang menolak, reservasi konflik tidak tertulis.
[$rc, $out] = seedReservation(2, 999999);
ck('retry konflik reservasi R2 ditolak journal prefix utuh',
    $rc !== 0 && jhash($JOURNAL) === $prefixHash && !file_exists($ANCHOR),
    "rc=$rc $out");
[$rc, $d] = restoreAs('Izzudin', $b0, 2, $man1['head_sha256']);
ck('restore backup stale b0 vs trusted seq2 BLOCK tanpa swap',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && jhash($JOURNAL) === $prefixHash && !file_exists($ANCHOR),
    json_encode($d));
[$rc, $d] = restoreAs('Izzudin', $b1);
ck('restore segar b1 tanpa trusted+anchor hilang BLOCK freshness',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && jhash($JOURNAL) === $prefixHash && !file_exists($ANCHOR),
    json_encode($d));
[$rc, $d] = restoreAs('Izzudin', $b1, 2, $man1['head_sha256']);
$quar = $d['quarantine_path'] ?? null;
ck('restore segar b1 persis trusted PASS karantina prefix anchor exact',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['seq'] ?? -1) === 2
    && $quar !== null && is_file($quar)
    && file_get_contents($quar) === $prefix
    && (anchor()['head_sha256'] ?? '') === $man1['head_sha256']
    && (anchor()['anchor_established_via'] ?? '') === 'restore',
    json_encode($d));
$newIdent = $d['journal_identity'] ?? null;
setConfig(function (&$c) use ($newIdent) { $c['journal_identity'] = $newIdent; });
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('re-pin inode restore + reconcile read-only PASS disabled',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['release_enabled'] ?? true) === false, json_encode($d));
setRelease(true);

echo "== Anchor behind: gagal tulis anchor sesudah append ==\n";
// Direktori authority owner-write mati saat append R3:
// journal fsync durabel seq3, tulis anchor gagal, append
// dilaporkan gagal, anchor tertinggal seq2.
$seedPath3 = seedItemPath(3);
$anchorSeq2Hash = jhash($ANCHOR);
chmod($AUTH, 0570);
[$rc, $out] = runAs($OP[0], $OP[1],
    'php /srv/a91/harness/audit91-anchor-seed.php ' . escapeshellarg($seedPath3));
chmod($AUTH, 0770);
$a = anchor();
ck('append R3 gagal tulis anchor dilaporkan gagal anchor behind seq2',
    $rc !== 0 && ($a['seq'] ?? -1) === 2
    && jhash($ANCHOR) === $anchorSeq2Hash, "rc=$rc $out");
$lines3 = file($JOURNAL);
$tail3 = json_decode(trim(end($lines3)), true);
ck('journal tail seq3 durabel walau anchor gagal',
    ($tail3['seq'] ?? -1) === 3, json_encode($tail3));
$head3 = $tail3['record_sha256'] ?? '';
$anchorBehindHash = $anchorSeq2Hash;
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile read-only anchor behind BLOCK tanpa menulis anchor',
    $rc !== 0 && ($d['anchor_status'] ?? '') === 'behind'
    && ($d['anchor_seq'] ?? -1) === 2 && ($d['seq'] ?? -1) === 3
    && jhash($ANCHOR) === $anchorBehindHash, json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 3, $head3);
ck('recover behind saat enabled BLOCK disabled wajib dulu',
    $rc !== 0 && jhash($ANCHOR) === $anchorBehindHash, json_encode($d));
setRelease(false);
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover');
ck('recover behind tanpa trusted BLOCK anchor utuh',
    $rc !== 0 && jhash($ANCHOR) === $anchorBehindHash, json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 2, $man1['head_sha256']);
ck('recover behind trusted tertinggal seq2 BLOCK anchor utuh',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && jhash($ANCHOR) === $anchorBehindHash, json_encode($d));
chmod($AUTH, 0570);
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 3, $head3);
chmod($AUTH, 0770);
ck('recover behind gagal tulis anchor BLOCK anchor behind utuh',
    $rc !== 0
    && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_ANCHOR_REPAIR'
    && jhash($ANCHOR) === $anchorBehindHash, json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 3, $head3);
ck('recover behind PASS trusted seq3 provenance recover-established',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['anchor_status_before'] ?? '') === 'behind'
    && (anchor()['seq'] ?? -1) === 3
    && (anchor()['anchor_established_via'] ?? '') === 'recover-established',
    json_encode($d));
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile PASS sesudah recover behind', $rc === 0
    && ($d['ok'] ?? false) === true, json_encode($d));
setRelease(true);

echo "== Anchor korup established ==\n";
$b2 = $AUTH . '/backups/journal-b2.jsonl';
[$rc, $d] = backupAs($OP, 'Izzudin', $b2);
$man2 = $d['manifest'] ?? [];
ck('backup b2 trusted seq3', $rc === 0 && ($man2['seq'] ?? -1) === 3,
    json_encode($d));
file_put_contents($ANCHOR, "anchor-rusak-fixture\n");
chown($ANCHOR, 1000); chgrp($ANCHOR, 1005); chmod($ANCHOR, 0660);
$corruptHash = jhash($ANCHOR);
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile read-only anchor korup BLOCK tanpa menulis',
    $rc !== 0 && ($d['anchor_status'] ?? '') === 'corrupt'
    && jhash($ANCHOR) === $corruptHash, json_encode($d));
setRelease(false);
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover');
ck('recover korup tanpa trusted BLOCK anchor korup utuh',
    $rc !== 0 && jhash($ANCHOR) === $corruptHash, json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 3, $man2['head_sha256']);
$aq = $d['anchor_quarantine_path'] ?? null;
ck('recover korup PASS trusted seq3 anchor korup dikarantina',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['anchor_status_before'] ?? '') === 'corrupt'
    && $aq !== null && is_file($aq)
    && file_get_contents($aq) === "anchor-rusak-fixture\n"
    && (anchor()['seq'] ?? -1) === 3, json_encode($d));
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile PASS sesudah recover korup disabled', $rc === 0
    && ($d['ok'] ?? false) === true, json_encode($d));
setRelease(true);

echo "== Anchor ahead: truncasi prefix anchor tetap ada ==\n";
[$rc, $out] = seedReservation(4);
ck('reservasi R4 seq4', $rc === 0, "rc=$rc $out");
$b3 = $AUTH . '/backups/journal-b3.jsonl';
[$rc, $d] = backupAs($OP, 'Izzudin', $b3);
$man3 = $d['manifest'] ?? [];
ck('backup b3 trusted seq4', $rc === 0 && ($man3['seq'] ?? -1) === 4,
    json_encode($d));
[$prefix3, $inoB, $inoA] = truncateJournalToLines(4);
$anchorAheadHash = jhash($ANCHOR);
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile anchor ahead seq4 vs journal seq3 BLOCK tail-loss',
    $rc !== 0 && ($d['anchor_status'] ?? '') === 'ahead'
    && ($d['anchor_seq'] ?? -1) === 4 && ($d['seq'] ?? -1) === 3
    && $inoB === $inoA && jhash($ANCHOR) === $anchorAheadHash,
    json_encode($d));
setRelease(false);
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 4, $man3['head_sha256']);
ck('recover anchor ahead BLOCK no re-anchor anchor utuh',
    $rc !== 0 && ($d['authority_decision'] ?? '') === 'BLOCK_JOURNAL_STALE'
    && jhash($ANCHOR) === $anchorAheadHash
    && jhash($JOURNAL) === hash('sha256', $prefix3), json_encode($d));
[$rc, $d] = restoreAs('Izzudin', $b3, 4, $man3['head_sha256']);
ck('restore b3 persis anchor+trusted PASS sesudah truncasi',
    $rc === 0 && ($d['ok'] ?? false) === true && ($d['seq'] ?? -1) === 4
    && (anchor()['head_sha256'] ?? '') === $man3['head_sha256'],
    json_encode($d));
$newIdent = $d['journal_identity'] ?? null;
setConfig(function (&$c) use ($newIdent) { $c['journal_identity'] = $newIdent; });
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile PASS sesudah restore ahead disabled', $rc === 0
    && ($d['ok'] ?? false) === true, json_encode($d));

echo "== Gagal restore + lock-loss (release OFF) ==\n";
$jHash4 = jhash($JOURNAL);
clearstatcache(true, $JOURNAL);
$jIno4 = stat($JOURNAL)['ino'];
chmod($AUTH, 0570);
[$rc, $d] = restoreAs('Izzudin', $b3, 4, $man3['head_sha256']);
chmod($AUTH, 0770);
clearstatcache(true, $JOURNAL);
ck('restore gagal tulis temp BLOCK journal+anchor utuh disabled',
    $rc !== 0 && ($d['ok'] ?? true) === false
    && jhash($JOURNAL) === $jHash4 && stat($JOURNAL)['ino'] === $jIno4,
    json_encode($d));
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('reconcile PASS sesudah gagal restore', $rc === 0
    && ($d['ok'] ?? false) === true
    && ($d['release_enabled'] ?? true) === false, json_encode($d));
// Lock hilang/diganti inode baru saat release OFF: semua
// mode journal BLOCK, tidak dibuat ulang/dipin diam-diam.
$anchorHash4 = jhash($ANCHOR);
rename($LOCKF, $LOCKF . '.saved');
file_put_contents($LOCKF, '');
chown($LOCKF, 1000); chgrp($LOCKF, 1005); chmod($LOCKF, 0660);
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('lock-loss reconcile BLOCK identitas lock tidak persis pin',
    $rc !== 0 && ($d['ok'] ?? true) === false
    && strpos((string)($d['note'] ?? ''), 'lock_path') !== false
    && jhash($JOURNAL) === $jHash4 && jhash($ANCHOR) === $anchorHash4,
    json_encode($d));
[$rc, $d] = repairAs($OP, 'Izzudin', 'recover', 4, $man3['head_sha256']);
ck('lock-loss anchor repair BLOCK tanpa re-anchor',
    $rc !== 0 && jhash($ANCHOR) === $anchorHash4, json_encode($d));
[$rc, $d] = cli($OP, '--journal-identity');
ck('lock-loss identity BLOCK read-only',
    $rc !== 0 && ($d['ok'] ?? true) === false, json_encode($d));
unlink($LOCKF);
rename($LOCKF . '.saved', $LOCKF);
[$rc, $d] = reconcileAs($OP, 'Izzudin');
ck('lock asli dipulihkan reconcile PASS release tetap OFF',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['release_enabled'] ?? true) === false, json_encode($d));
setRelease(true);

echo "== Invarian akhir ==\n";
[$rc, $out] = seedReservation(5);
ck('append R5 seq5 anchor exact provenance restore dipertahankan',
    $rc === 0 && (anchor()['seq'] ?? -1) === 5
    && (anchor()['anchor_established_via'] ?? '') === 'restore'
    && (anchor()['trusted_recorded_seq'] ?? -1) === 4, "rc=$rc $out");
foreach (['a91_wg_iso.paylist_log', 'a91_v2_iso.qris_notif_log'] as $t) {
    $n = (int)(q1("SELECT COUNT(*) n FROM $t WHERE id IN (918,919,920)")['n'] ?? -1);
    ck("seed 918/919/920 lestari $t", $n === 3, "n=$n");
}
[$rc, $d] = cli($OP, '--journal-identity');
ck('identity akhir exact provisioned enabled seq5',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['anchor_status'] ?? '') === 'exact'
    && ($d['anchor_provisioned'] ?? false) === true
    && ($d['release_enabled'] ?? false) === true
    && ($d['seq'] ?? -1) === 5
    && ($d['anchor_head_sha256'] ?? '') === ($d['head_sha256'] ?? 'x'),
    json_encode($d));
[$rc, $d] = reconcileAs($BK, 'Ridwan');
ck('reconcile akhir backup aktor read-only PASS',
    $rc === 0 && ($d['ok'] ?? false) === true
    && ($d['read_only'] ?? false) === true, json_encode($d));
echo "AUDIT91-ANCHOR-HARNESS PASS=$PASS FAIL=$FAIL\n";
exit($FAIL === 0 ? 0 : 1);
