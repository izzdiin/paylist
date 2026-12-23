<?php
// Audit71 harness v2New: runtime target deV2 (PHP 8.4), klon
// a71v2_clone ber-trigger 73 + seed persis DDL (deny meta seed
// gen1/epoch1/count0, registry hanya __default__). Allocator =
// salinan staging + patch-reader-ttl. Router legacy fixture id1/2
// BANGKA (cermin produksi; host/user/password kosong, tidak dibaca).
// Snapshot fixture berlabel warganet-staging (mekanisme).
error_reporting(E_ALL & ~E_DEPRECATED);
$pass = 0; $fail = 0;
function ck($l, $c, $d = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($d !== '' ? " — $d" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($d !== '' ? " — $d" : '') . "\n"; } }
function scalar($db, $sql) { $r = $db->query($sql); $x = $r ? $r->fetch_row() : null; return $x ? $x[0] : null; }
chdir('/var/www/html'); require '/var/www/html/db_config.php'; $db = $conn;
require_once '/tmp/a71/qris_match.php'; // salinan ter-patch TTL umur sumber
require_once '/tmp/a71/deny_bootstrap.php';
$profile = a71_profile('v2new');
echo "php=" . PHP_VERSION . " db_awal=" . scalar($db, "SELECT DATABASE()") . "\n";
$db->select_db('a71v2_clone');
$db->query("SET @paylist_writer_version=2");
ck('klon trigger 73', (int)scalar($db, "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a71v2_clone'") === 73);
$m = a71_meta($db);
ck('seed deny meta persis gen1 epoch1 count0', a71_is_seed_meta($m));
ck('seed registry hanya __default__', (int)scalar($db, "SELECT COUNT(*) FROM paylist_merchant_registry") === 1);
ck('seed fence min=1', scalar($db, "SELECT min_writer_version FROM paylist_writer_fence WHERE id=1") == 1);
foreach ([918, 919, 920] as $id) {
    $db->query("INSERT INTO qris_notif_log (id,match_status,amount,applied_at,device,dedupe_key) VALUES ($id,'logged',NULL,NULL,'a71-fixture','a71-fixture-$id')");
}
// router legacy duplikat BANGKA id1/2 — tidak boleh berubah
$routerBefore = [];
$r = $db->query("SELECT id,router,HEX(router) h FROM router ORDER BY id");
while ($x = $r->fetch_assoc()) $routerBefore[] = $x['id'] . '|' . $x['router'] . '|' . $x['h'];
ck('router legacy fixture 1+2 BANGKA', $routerBefore === ['1|BANGKA|42414E474B41', '2|BANGKA|42414E474B41'],
    implode(' ', $routerBefore));

function mkprof($db, $tag, $router, $base = 150000) {
    $st = $db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES (?,?,800009371,'A71 FIXTURE','A71',?,CURDATE(),?,'UNPAID',NULL)");
    $st->bind_param('ssid', $tag, $router, $base, $base); $st->execute();
    $id = (int)$db->insert_id; $st->close(); return $id;
}
$now = time();
$snap = ['source_billing' => 'warganet-staging', 'epoch' => $now, 'count' => 1,
         'totals' => [151300], 'digest' => a71_digest([151300])]; // mod 300
ck('snapshot fixture valid', a71_validate_snapshot($profile, $snap, null, 'warganet-staging') === null);
$bad = $snap; $bad['totals'] = [151100]; $bad['digest'] = a71_digest([151100]);
ck('validasi mod 100 kelas lawan ditolak', a71_validate_snapshot($profile, $bad, null, 'warganet-staging') !== null);
$bad = $snap; $bad['epoch'] = $now - 90000;
ck('validasi epoch sumber basi ditolak', a71_validate_snapshot($profile, $bad, null, 'warganet-staging') !== null);
ck('validasi label staging tanpa override ditolak', a71_validate_snapshot($profile, $snap) !== null);
$st = a71_deny_status($db, $profile);
ck('status meta seed INVALID exit2', $st['state'] === 'INVALID' && $st['reason'] === 'meta-seed-belum-bootstrap' && $st['exit'] === 2);
$p0 = mkprof($db, 'A71-PRE-1', 'BANGKA');
qris_alokasi_kode_unik($db, $p0);
ck('alokasi sebelum bootstrap fail-closed kode null', scalar($db, "SELECT kode_unik FROM proforma WHERE id=$p0") === null);
$r = a71_deny_bootstrap($db, $profile, $snap, 'warganet-staging-audit71', 'bootstrap audit71', 'warganet-staging');
ck('bootstrap dari seed CAS gen2 ver2', !empty($r['ok']) && $r['generation'] === 2 && $r['version'] === 2, json_encode($r));
$deny = qris_legacy_deny_totals($db);
ck('reader ter-patch menerima set persis', count($deny) === 1 && isset($deny[151300]));
$st = a71_deny_status($db, $profile);
ck('status FRESH umur sumber exit0', $st['state'] === 'FRESH' && $st['exit'] === 0, json_encode($st));
$r = a71_deny_bootstrap($db, $profile, $snap, 'x', 'x', 'warganet-staging');
ck('bootstrap ulang ditolak tanpa tulis', empty($r['ok'])
    && (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === 2);

// BANGKA satu merchant / satu alias, legacy utuh
ck('resolve BANGKA sebelum ensure null', a71_resolve_label($db, $profile, 'BANGKA', false) === null);
$r = a71_merchant_ensure($db, $profile, ['BANGKA'], 'owner-mapping-audit71');
ck('ensure BANGKA created alias tepat1', $r['ok'] && $r['map']['BANGKA']['created']);
$bangkaMid = $r['map']['BANGKA']['merchant_id'];
ck('merchant_id opaque dibangkitkan di tempat', preg_match('/^mid_[0-9a-f]{32}$/', $bangkaMid) === 1);
$r2 = a71_merchant_ensure($db, $profile, ['BANGKA'], 'owner-mapping-audit71');
ck('ensure idempoten id sama satu merchant', $r2['ok'] && !$r2['map']['BANGKA']['created']
    && $r2['map']['BANGKA']['merchant_id'] === $bangkaMid
    && (int)scalar($db, "SELECT COUNT(*) FROM paylist_merchant_alias WHERE alias_name='BANGKA' AND valid_to_utc IS NULL") === 1);
ck('create BANGKA duplikat ditolak', qris_d36_create_merchant($db, 'BANGKA', 'owner-mapping-audit71') === null);
$routerAfter = [];
$r = $db->query("SELECT id,router,HEX(router) h FROM router ORDER BY id");
while ($x = $r->fetch_assoc()) $routerAfter[] = $x['id'] . '|' . $x['router'] . '|' . $x['h'];
ck('baris legacy router 1+2 utuh tidak diubah', $routerAfter === $routerBefore);
ck('label kosong tanpa otorisasi eksplisit null', a71_resolve_label($db, $profile, null, false) === null
    && a71_resolve_label($db, $profile, '', false) === null);
ck('router tak dikenal null tanpa fallback', a71_resolve_label($db, $profile, 'ROUTER-ASING', false) === null);
ck("varian 'bangka' null case-sensitive", a71_resolve_label($db, $profile, 'bangka', false) === null);

$pB = mkprof($db, 'A71-BANGKA-1', 'BANGKA');
qris_alokasi_kode_unik($db, $pB);
$kodeB = scalar($db, "SELECT kode_unik FROM proforma WHERE id=$pB");
$snapB = scalar($db, "SELECT merchant_id_snapshot FROM proforma WHERE id=$pB");
$totalB = 150000 + (int)ceil(150000 * 0.007) + (int)$kodeB;
ck('alokasi BANGKA lahir snapshot merchant BANGKA', $kodeB !== null && ($totalB % 1000) >= 200 && $snapB === $bangkaMid,
    'kode=' . var_export($kodeB, true) . ' mod=' . ($totalB % 1000));
$pU = mkprof($db, 'A71-UNKNOWN-1', 'ROUTER-ASING');
qris_alokasi_kode_unik($db, $pU);
ck('alokasi router tak dikenal fail-closed', scalar($db, "SELECT kode_unik FROM proforma WHERE id=$pU") === null);

// refresh CAS + noop + penolakan
$snap2 = ['source_billing' => 'warganet-staging', 'epoch' => $now + 10, 'count' => 2,
          'totals' => [151300, 152301], 'digest' => a71_digest([151300, 152301])];
$r = a71_deny_refresh($db, $profile, $snap2, 'warganet-staging-audit71', 'refresh audit71', 'warganet-staging');
ck('refresh CAS gen2->3', !empty($r['ok']) && $r['generation'] === 3, json_encode($r));
$r = a71_deny_refresh($db, $profile, $snap2, 'warganet-staging-audit71', 'refresh ulang', 'warganet-staging');
ck('refresh tumpang tindih sama noop gen tetap3', !empty($r['ok']) && !empty($r['noop']) && $r['generation'] === 3);
$r = a71_deny_refresh($db, $profile, $snap, 'x', 'x', 'warganet-staging');
ck('epoch lama ditolak tanpa tulis', empty($r['ok'])
    && (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === 3);

// CLI status FRESH
$out = []; $code = -1;
exec('A71_ALLOW_STAGING_SOURCE=1 php /tmp/a71/deny_cli.php status --profile=v2new --config=/var/www/html/db_config.php --alloc=/tmp/a71/qris_match.php --db=a71v2_clone 2>&1', $out, $code);
ck('CLI status FRESH exit0', $code === 0 && strpos(implode("\n", $out), 'state=FRESH') !== false, implode(' ', $out));

// TTL umur sumber
$staleEpoch = time() - 90000;
$db->query("UPDATE paylist_legacy_deny_meta SET source_epoch=$staleEpoch, synced_at=NOW() WHERE id=1");
$db->query("UPDATE paylist_legacy_deny_sync_log SET source_epoch=$staleEpoch WHERE generation=3");
$st = a71_deny_status($db, $profile);
ck('status STALE umur sumber walau synced_at segar exit2', $st['state'] === 'STALE' && $st['exit'] === 2);
$threw = false;
try { qris_legacy_deny_totals($db); } catch (Throwable $e) { $threw = true; }
ck('reader ter-patch menolak snapshot basi sumber', $threw);
$pStale = mkprof($db, 'A71-STALE-1', 'BANGKA');
qris_alokasi_kode_unik($db, $pStale);
ck('alokasi stale fail-closed kode null', scalar($db, "SELECT kode_unik FROM proforma WHERE id=$pStale") === null);
$snap3 = ['source_billing' => 'warganet-staging', 'epoch' => time(), 'count' => 2,
          'totals' => [151300, 152301], 'digest' => a71_digest([151300, 152301])];
$r = a71_deny_refresh($db, $profile, $snap3, 'warganet-staging-audit71', 'rollover audit71', 'warganet-staging');
ck('rollover refresh gen3->4 FRESH', !empty($r['ok']) && $r['generation'] === 4
    && a71_deny_status($db, $profile)['state'] === 'FRESH');
qris_alokasi_kode_unik($db, $pStale);
ck('alokasi lahir lagi sesudah rollover', scalar($db, "SELECT kode_unik FROM proforma WHERE id=$pStale") !== null);

// concurrency 2 refresh + 4 alokator
$snap4 = ['source_billing' => 'warganet-staging', 'epoch' => time() + 5, 'count' => 2,
          'totals' => [151300, 152301], 'digest' => a71_digest([151300, 152301])];
file_put_contents('/tmp/a71-snap4.json', json_encode($snap4));
$allocIds = [];
for ($i = 0; $i < 4; $i++) $allocIds[] = mkprof($db, 'A71-CONC-' . $i, 'BANGKA');
$cmds = [];
for ($i = 0; $i < 2; $i++) $cmds[] = 'php /tmp/a71/harness-worker.php /var/www/html/db_config.php /tmp/a71/qris_match.php a71v2_clone v2new refresh /tmp/a71-snap4.json';
foreach ($allocIds as $pid) $cmds[] = "php /tmp/a71/harness-worker.php /var/www/html/db_config.php /tmp/a71/qris_match.php a71v2_clone v2new alloc-v2 $pid";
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
ck('concurrency refresh ganda generation naik tepat1 (4->5)', $gen === 5, "gen=$gen " . implode(' | ', $results));
$kodes = [];
foreach ($allocIds as $pid) $kodes[] = scalar($db, "SELECT kode_unik FROM proforma WHERE id=$pid");
ck('concurrency alokator 4 kode lahir unik', count(array_filter($kodes, 'is_numeric')) === 4
    && count(array_unique($kodes)) === 4, implode(',', $kodes));

// ekspor bentuk-query dari klon v2New (untuk deny warganet)
$snapExp = a71_export_snapshot($db, 'v2new', 'v2new-staging');
ck('ekspor eligible v2new valid untuk profil warganet',
    a71_validate_snapshot(a71_profile('warganet'), $snapExp, null, 'v2new-staging') === null,
    'count=' . $snapExp['count']);
ck('918/919/920 klon lestari logged NULL NULL',
    (int)scalar($db, "SELECT COUNT(*) FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);
$routerEnd = [];
$r = $db->query("SELECT id,router,HEX(router) h FROM router ORDER BY id");
while ($x = $r->fetch_assoc()) $routerEnd[] = $x['id'] . '|' . $x['router'] . '|' . $x['h'];
ck('router legacy utuh akhir harness', $routerEnd === $routerBefore);
echo "HASIL v2new PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
