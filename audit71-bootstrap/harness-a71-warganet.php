<?php
// Audit71 harness warganet: PHP 7.4 target, klon a71wg_clone(+clone2)
// ber-trigger 73 + seed persis DDL (deny meta kosong, registry hanya
// __default__). Allocator = salinan staging + patch-reader-ttl.
// Snapshot fixture berlabel v2new-staging (mekanisme; bukan klaim
// snapshot otoritatif produksi). Tanpa WA live/produksi/backfill.
error_reporting(E_ALL & ~E_DEPRECATED);
$pass = 0; $fail = 0;
function ck($l, $c, $d = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($d !== '' ? " — $d" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($d !== '' ? " — $d" : '') . "\n"; } }
function scalar($db, $sql) { $r = $db->query($sql); $x = $r ? $r->fetch_row() : null; return $x ? $x[0] : null; }
require '/a71/db_config.php'; $db = $conn;
require_once '/a71/kode_unik_alloc.php'; // salinan ter-patch TTL umur sumber
require_once '/a71/deny_bootstrap.php';
$profile = a71_profile('warganet');
echo "php=" . PHP_VERSION . " db_awal=" . scalar($db, "SELECT DATABASE()") . "\n";
ck('runtime PHP 7.4 target', PHP_MAJOR_VERSION === 7 && PHP_MINOR_VERSION === 4, PHP_VERSION);
$db->select_db('a71wg_clone');
$db->query("SET @paylist_writer_version=2");
ck('klon trigger 73', (int)scalar($db, "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a71wg_clone'") === 73);
ck('seed deny meta kosong', (int)scalar($db, "SELECT COUNT(*) FROM paylist_legacy_deny_meta") === 0);
ck('seed registry hanya __default__', (int)scalar($db, "SELECT COUNT(*) FROM paylist_merchant_registry") === 1);
ck('seed fence min=1 alert=0', scalar($db, "SELECT min_writer_version FROM paylist_writer_fence WHERE id=1") == 1
    && scalar($db, "SELECT enabled FROM paylist_alert_config WHERE id=1") == 0);
// fixture 918/919/920 di klon (lestari sepanjang harness)
foreach ([918, 919, 920] as $id) {
    $db->query("INSERT INTO paylist_log (id,match_status,amount,applied_at,dedupe_key) VALUES ($id,'logged',NULL,NULL,'a71-fixture-$id')");
}
function fixture($db, $idtrx, $tagihan, $mitra, $kode = null) {
    $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,processed,nama_mitra,metode,kode_unik) VALUES ('A71 Fixture',?,'UNPAID','800009371','New Family 7Mbps',?,0,?,'Unknown',?)");
    $st->bind_param('sdsi', $idtrx, $tagihan, $mitra, $kode); $st->execute();
    $id = (int)$db->insert_id; $st->close(); return $id;
}
$now = time();
$snap = ['source_billing' => 'v2new-staging', 'epoch' => $now, 'count' => 1,
         'totals' => [151100], 'digest' => a71_digest([151100])]; // mod 100
ck('snapshot fixture valid', a71_validate_snapshot($profile, $snap, null, 'v2new-staging') === null);
$bad = $snap; $bad['digest'] = str_repeat('0', 64);
ck('validasi digest salah ditolak', a71_validate_snapshot($profile, $bad, null, 'v2new-staging') !== null);
$bad = $snap; $bad['totals'] = [151200]; $bad['digest'] = a71_digest([151200]);
ck('validasi mod 200 kelas lawan ditolak', a71_validate_snapshot($profile, $bad, null, 'v2new-staging') !== null);
$bad = $snap; $bad['count'] = 99;
ck('validasi count salah ditolak', a71_validate_snapshot($profile, $bad, null, 'v2new-staging') !== null);
$bad = $snap; $bad['epoch'] = $now - 90000;
ck('validasi epoch sumber basi ditolak', a71_validate_snapshot($profile, $bad, null, 'v2new-staging') !== null);
$bad = $snap; $bad['epoch'] = $now + 3600;
ck('validasi epoch masa depan ditolak', a71_validate_snapshot($profile, $bad, null, 'v2new-staging') !== null);
ck('validasi label staging tanpa override ditolak', a71_validate_snapshot($profile, $snap) !== null);
$bad = $snap; $bad['totals'] = [151100, 151100]; $bad['count'] = 2;
ck('validasi duplikat ditolak', a71_validate_snapshot($profile, $bad, null, 'v2new-staging') !== null);

$st = a71_deny_status($db, $profile);
ck('status meta hilang INVALID exit2', $st['state'] === 'INVALID' && $st['exit'] === 2);
$p0 = fixture($db, 'A71-PRE-1', 160000, null);
ck('alokasi sebelum bootstrap null fail-closed', warganet_alokasi_kode_unik($db, $p0, 160000) === null);
$r = a71_deny_bootstrap($db, $profile, $bad, 'x', 'x', 'v2new-staging');
ck('bootstrap invalid tanpa tulis', empty($r['ok']) && (int)scalar($db, "SELECT COUNT(*) FROM paylist_legacy_deny_meta") === 0);
$r = a71_deny_bootstrap($db, $profile, $snap, 'v2new-staging-audit71', 'bootstrap audit71', 'v2new-staging');
ck('bootstrap atomik gen1 ver1', !empty($r['ok']) && $r['generation'] === 1 && $r['version'] === 1, json_encode($r));
$deny = warganet_legacy_deny_totals($db);
ck('reader ter-patch menerima set persis', count($deny) === 1 && isset($deny[151100]));
$st = a71_deny_status($db, $profile);
ck('status FRESH umur sumber exit0', $st['state'] === 'FRESH' && $st['exit'] === 0 && $st['source_age_s'] < 300, json_encode($st));
$r = a71_deny_bootstrap($db, $profile, $snap, 'x', 'x', 'v2new-staging');
ck('bootstrap ulang ditolak tanpa tulis', empty($r['ok']) && (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === 1);

// alokator melewati total deny: base agar kandidat kode2 = 151100
$base = null;
for ($b = 1; $b < 3000000; $b++) { if ($b + (int)ceil($b * 0.007) === 151100 - 2) { $base = $b; break; } }
ck('fixture base deny terhitung', $base !== null, "base=$base");
fixture($db, 'A71-BLOCK-1', $base, null, 1);
$pD = fixture($db, 'A71-DENY-1', $base, null);
$k = warganet_alokasi_kode_unik($db, $pD, $base);
ck('alokator melewati total deny (kode2->3)', $k === 3, 'kode=' . var_export($k, true));

// merchant mapping 3 label bernama + kohort historis
$labels = ['Ridwan', 'Ilham suherman', 'Izzudin'];
foreach ($labels as $lb) ck("resolve '$lb' sebelum ensure null", a71_resolve_label($db, $profile, $lb, false) === null);
$r = a71_merchant_ensure($db, $profile, $labels, 'owner-mapping-audit71');
ck('ensure 3 merchant created alias tepat1', $r['ok'] && $r['map']['Ridwan']['created']
    && $r['map']['Ilham suherman']['created'] && $r['map']['Izzudin']['created']);
$mids = []; foreach ($labels as $lb) $mids[$lb] = $r['map'][$lb]['merchant_id'];
ck('merchant_id opaque dibangkitkan di tempat', preg_match('/^mid_[0-9a-f]{32}$/', $mids['Ridwan']) === 1);
$r2 = a71_merchant_ensure($db, $profile, $labels, 'owner-mapping-audit71');
ck('ensure idempoten created=0 id sama', $r2['ok'] && !$r2['map']['Ridwan']['created']
    && $r2['map']['Ridwan']['merchant_id'] === $mids['Ridwan']);
ck('create duplikat label aktif ditolak', paylist_d36_create_merchant($db, 'Ridwan', 'owner-mapping-audit71') === null);
ck('alias Ridwan ke merchant lain ditolak', paylist_d36_add_alias($db, $mids['Izzudin'], 'Ridwan', 'a71') === false);
ck('historis NULL -> __default__', a71_resolve_label($db, $profile, null, true) === '__default__');
ck("historis '' -> __default__", a71_resolve_label($db, $profile, '', true) === '__default__');
ck('masa depan NULL tanpa kohort -> null', a71_resolve_label($db, $profile, null, false) === null);
ck("masa depan '' tanpa kohort -> null", a71_resolve_label($db, $profile, '  ', false) === null);
ck('label tak dikenal null tanpa fallback', a71_resolve_label($db, $profile, 'Mitra Tak Dikenal', true) === null);
ck("varian 'ridwan' null case-sensitive", a71_resolve_label($db, $profile, 'ridwan', false) === null);
foreach ($labels as $i => $lb) {
    $p = fixture($db, 'A71-ALLOC-' . $i, 152000 + $i * 1000, $lb);
    $k = warganet_alokasi_kode_unik($db, $p, 152000 + $i * 1000);
    $row = $db->query("SELECT merchant_id_snapshot,nama_mitra FROM payment WHERE id=$p")->fetch_assoc();
    ck("alokasi '$lb' snapshot benar label lestari", is_int($k) && $row['merchant_id_snapshot'] === $mids[$lb] && $row['nama_mitra'] === $lb);
}
$pNull = fixture($db, 'A71-ALLOC-NULL', 155000, null);
$k = warganet_alokasi_kode_unik($db, $pNull, 155000);
$row = $db->query("SELECT merchant_id_snapshot,nama_mitra FROM payment WHERE id=$pNull")->fetch_assoc();
ck('alokasi historis NULL snapshot __default__ label tetap NULL', is_int($k)
    && $row['merchant_id_snapshot'] === '__default__' && $row['nama_mitra'] === null);
$pUnk = fixture($db, 'A71-ALLOC-UNK', 156000, 'Mitra Tak Dikenal');
ck('alokasi label tak dikenal null', warganet_alokasi_kode_unik($db, $pUnk, 156000) === null);

// refresh CAS + noop + penolakan
$snap2 = ['source_billing' => 'v2new-staging', 'epoch' => $now + 10, 'count' => 2,
          'totals' => [151100, 152101], 'digest' => a71_digest([151100, 152101])];
$r = a71_deny_refresh($db, $profile, $snap2, 'v2new-staging-audit71', 'refresh audit71', 'v2new-staging');
ck('refresh CAS gen1->2', !empty($r['ok']) && $r['generation'] === 2, json_encode($r));
$r = a71_deny_refresh($db, $profile, $snap2, 'v2new-staging-audit71', 'refresh ulang', 'v2new-staging');
ck('refresh tumpang tindih sama = noop gen tetap2', !empty($r['ok']) && !empty($r['noop']) && $r['generation'] === 2);
$snapBad = $snap2; $snapBad['totals'] = [151100]; $snapBad['count'] = 1; $snapBad['digest'] = a71_digest([151100]);
$r = a71_deny_refresh($db, $profile, $snapBad, 'x', 'x', 'v2new-staging');
ck('epoch sama digest beda ditolak tanpa tulis', empty($r['ok'])
    && (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === 2);
$r = a71_deny_refresh($db, $profile, $snap, 'x', 'x', 'v2new-staging');
ck('epoch lama ditolak tanpa tulis', empty($r['ok'])
    && (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === 2);

// CLI status FRESH exit0
file_put_contents('/tmp/a71-snap2.json', json_encode($snap2));
$out = []; $code = -1;
exec('A71_ALLOW_STAGING_SOURCE=1 php /a71/deny_cli.php status --profile=warganet --config=/a71/db_config.php --alloc=/a71/kode_unik_alloc.php --db=a71wg_clone 2>&1', $out, $code);
ck('CLI status FRESH exit0', $code === 0 && strpos(implode("\n", $out), 'state=FRESH') !== false, implode(' ', $out));

// TTL umur sumber: synced_at segar tetapi source_epoch basi
$staleEpoch = time() - 90000;
$db->query("UPDATE paylist_legacy_deny_meta SET source_epoch=$staleEpoch, synced_at=NOW() WHERE id=1");
$db->query("UPDATE paylist_legacy_deny_sync_log SET source_epoch=$staleEpoch WHERE generation=2");
$st = a71_deny_status($db, $profile);
ck('status STALE umur sumber walau synced_at segar exit2', $st['state'] === 'STALE' && $st['exit'] === 2 && $st['source_age_s'] > 86400);
$threw = false;
try { warganet_legacy_deny_totals($db); } catch (Throwable $e) { $threw = true; }
ck('reader ter-patch menolak snapshot basi sumber', $threw);
$pStale = fixture($db, 'A71-STALE-1', 157000, 'Ridwan');
ck('alokasi stale fail-closed null', warganet_alokasi_kode_unik($db, $pStale, 157000) === null);
$out = []; $code = -1;
exec('A71_ALLOW_STAGING_SOURCE=1 php /a71/deny_cli.php status --profile=warganet --config=/a71/db_config.php --alloc=/a71/kode_unik_alloc.php --db=a71wg_clone 2>&1', $out, $code);
ck('CLI status STALE exit2', $code === 2 && strpos(implode("\n", $out), 'state=STALE') !== false, implode(' ', $out));
// rollover: refresh snapshot segar epoch kini
$snap3 = ['source_billing' => 'v2new-staging', 'epoch' => time(), 'count' => 2,
          'totals' => [151100, 152101], 'digest' => a71_digest([151100, 152101])];
$r = a71_deny_refresh($db, $profile, $snap3, 'v2new-staging-audit71', 'rollover audit71', 'v2new-staging');
ck('rollover refresh gen2->3 FRESH', !empty($r['ok']) && $r['generation'] === 3
    && a71_deny_status($db, $profile)['state'] === 'FRESH');
$k = warganet_alokasi_kode_unik($db, $pStale, 157000);
ck('alokasi lahir lagi sesudah rollover', is_int($k), 'kode=' . var_export($k, true));

// concurrency: 2 refresh snapshot sama + 4 alokator bersamaan
$snap4 = ['source_billing' => 'v2new-staging', 'epoch' => time() + 5, 'count' => 2,
          'totals' => [151100, 152101], 'digest' => a71_digest([151100, 152101])];
file_put_contents('/tmp/a71-snap4.json', json_encode($snap4));
$allocIds = [];
for ($i = 0; $i < 4; $i++) $allocIds[] = fixture($db, 'A71-CONC-' . $i, 158000, 'Ridwan');
$cmds = [];
for ($i = 0; $i < 2; $i++) $cmds[] = 'php /a71/harness-worker.php /a71/db_config.php /a71/kode_unik_alloc.php a71wg_clone warganet refresh /tmp/a71-snap4.json';
foreach ($allocIds as $pid) $cmds[] = "php /a71/harness-worker.php /a71/db_config.php /a71/kode_unik_alloc.php a71wg_clone warganet alloc-wg $pid 158000";
$procs = [];
foreach ($cmds as $c) {
    $p = proc_open($c, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $procs[] = [$p, $pipes];
}
$results = [];
foreach ($procs as $pair) {
    $results[] = trim(stream_get_contents($pair[1][1])) . trim(stream_get_contents($pair[1][2]));
    fclose($pair[1][1]); fclose($pair[1][2]); proc_close($pair[0]);
}
$gen = (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1");
ck('concurrency refresh ganda: generation naik tepat 1 (3->4)', $gen === 4, "gen=$gen " . implode(' | ', $results));
$kodes = [];
foreach ($allocIds as $pid) $kodes[] = scalar($db, "SELECT kode_unik FROM payment WHERE id=$pid");
ck('concurrency alokator: 4 kode lahir unik', count(array_filter($kodes, 'is_numeric')) === 4
    && count(array_unique($kodes)) === 4, implode(',', $kodes));

// ekspor otoritatif bentuk-query dari klon warganet (untuk deny v2New)
$snapExp = a71_export_snapshot($db, 'warganet', 'warganet-staging');
$v2profile = a71_profile('v2new');
ck('ekspor eligible warganet valid untuk profil v2new',
    a71_validate_snapshot($v2profile, $snapExp, null, 'warganet-staging') === null,
    'count=' . $snapExp['count']);

// clone2: snapshot kosong otoritatif (mekanisme)
$db->select_db('a71wg_clone2');
$db->query("SET @paylist_writer_version=2");
$emptyBad = ['source_billing' => 'v2new-staging', 'epoch' => time(), 'count' => 0,
             'totals' => [], 'digest' => str_repeat('0', 64)];
$r = a71_deny_bootstrap($db, $profile, $emptyBad, 'x', 'x', 'v2new-staging');
ck('bootstrap kosong digest salah ditolak', empty($r['ok']));
$empty = ['source_billing' => 'v2new-staging', 'epoch' => time(), 'count' => 0,
          'totals' => [], 'digest' => hash('sha256', '')];
$r = a71_deny_bootstrap($db, $profile, $empty, 'v2new-staging-audit71', 'bootstrap kosong tervalidasi', 'v2new-staging');
ck('bootstrap kosong tervalidasi gen1 count0', !empty($r['ok']) && $r['generation'] === 1
    && count(warganet_legacy_deny_totals($db)) === 0
    && a71_deny_status($db, $profile)['state'] === 'FRESH');

$db->select_db('a71wg_clone');
ck('918/919/920 klon lestari logged NULL NULL',
    (int)scalar($db, "SELECT COUNT(*) FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);
echo "HASIL warganet PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
