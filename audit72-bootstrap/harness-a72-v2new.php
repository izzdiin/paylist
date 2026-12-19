<?php
// Audit72 harness v2New deV2 PHP 8.4, klon a72b_v2_clone skema
// integrasi final 74 trigger + seed meta/log persis DDL.
// Fase1 alloc orig + bootstrap + reader-gate; driver pasang
// alloc ter-patch; fase2 verifikasi. Router legacy 1+2 BANGKA utuh.
error_reporting(E_ALL & ~E_DEPRECATED);
$phase = $argv[1] ?? '';
$pass = 0; $fail = 0;
function ck($l, $c, $d = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($d !== '' ? " — $d" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($d !== '' ? " — $d" : '') . "\n"; } }
function scalar($db, $sql) { $r = $db->query($sql); $x = $r ? $r->fetch_row() : null; return $x ? $x[0] : null; }
chdir('/var/www/html'); require '/var/www/html/db_config.php'; $db = $conn;
require_once '/tmp/a72b/alloc.php';
require_once '/tmp/a72b/deny_bootstrap.php';
$profile = a72_profile('v2new');
$db->select_db('a72b_v2_clone');
if ($db->query("SET @paylist_writer_version=2") !== true) { echo "FAIL writer\n"; exit(1); }
function mkprof($db, $tag, $router, $base = 150000, $kode = null, $status = 'UNPAID', $total = null) {
    $st = $db->prepare("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES (?,?,800009372,'A72 FIXTURE','A72',?,CURDATE(),?,?,?)");
    $tot = $total === null ? $base : $total;
    $st->bind_param('ssddsi', $tag, $router, $base, $tot, $status, $kode);
    if (!$st->execute()) { echo "FAIL fixture $tag\n"; exit(1); }
    $id = (int)$db->insert_id; $st->close(); return $id;
}
function routerRows($db) {
    $out = [];
    $r = $db->query("SELECT id,router,HEX(router) h FROM router ORDER BY id");
    while ($x = $r->fetch_assoc()) $out[] = $x['id'] . '|' . $x['router'] . '|' . $x['h'];
    return $out;
}

if ($phase === '1') {
    echo "php=" . PHP_VERSION . " fase=1 alloc=orig\n";
    ck('klon skema integrasi final 74 trigger', (int)scalar($db, "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a72b_v2_clone'") === 74);
    $m = a72_meta($db);
    ck('seed meta persis + isi log seed persis', a72_is_seed_meta($m) && a72_seed_log_exact($db, $m));
    ck('seed registry __default__ saja fence1', (int)scalar($db, "SELECT COUNT(*) FROM paylist_merchant_registry") === 1
        && scalar($db, "SELECT min_writer_version FROM paylist_writer_fence WHERE id=1") == 1);
    foreach ([918, 919, 920] as $id) {
        $db->query("INSERT INTO qris_notif_log (id,match_status,amount,applied_at,device,dedupe_key) VALUES ($id,'logged',NULL,NULL,'a72-fixture','a72-fixture-$id')");
    }
    $routerBefore = routerRows($db);
    ck('router legacy fixture 1+2 BANGKA', $routerBefore === ['1|BANGKA|42414E474B41', '2|BANGKA|42414E474B41']);
    $gate = a72_reader_install_gate($db, $profile);
    ck('reader-gate seed sebelum bootstrap FAIL', !$gate['ok']);
    $p0 = mkprof($db, 'A72-PRE-1', 'BANGKA');
    qris_alokasi_kode_unik($db, $p0);
    ck('alokasi sebelum bootstrap fail-closed', scalar($db, "SELECT kode_unik FROM proforma WHERE id=$p0") === null);
    // isi log seed diubah -> bootstrap ditolak; dipulihkan -> ok
    $snap = ['source_billing' => 'warganet-staging', 'epoch' => time(), 'count' => 1,
             'totals' => [151300], 'digest' => a72_digest([151300])];
    $db->query("UPDATE paylist_legacy_deny_sync_log SET note='diubah' WHERE generation=1");
    $r = a72_deny_bootstrap($db, $profile, $snap, 'x', 'x', 'warganet-staging');
    ck('bootstrap isi log seed tidak persis ditolak tanpa tulis', empty($r['ok'])
        && (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === 1);
    $db->query("UPDATE paylist_legacy_deny_sync_log SET note='deny kosong awal audit68' WHERE generation=1");
    $r = a72_deny_bootstrap($db, $profile, $snap, 'warganet-staging-audit72', 'bootstrap audit72', 'warganet-staging');
    ck('bootstrap seed CAS gen2 ver2', !empty($r['ok']) && $r['generation'] === 2 && $r['version'] === 2, json_encode($r));
    $gate = a72_reader_install_gate($db, $profile);
    ck('reader-gate sesudah bootstrap segar PASS', $gate['ok'] && $gate['status']['state'] === 'FRESH');
    file_put_contents('/tmp/a72b/state.json', json_encode(['router' => $routerBefore]));
    echo "HASIL fase1 PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === '2') {
    echo "php=" . PHP_VERSION . " fase=2 alloc=patched\n";
    $s = json_decode(file_get_contents('/tmp/a72b/state.json'), true);
    ck('resolve router kosong ter-patch null bukan BANGKA/default',
        qris_d36_resolve_merchant_id($db, '') === null
        && qris_d36_resolve_merchant_id($db, null) === null);
    $deny = qris_legacy_deny_totals($db);
    ck('reader TTL ter-patch menerima set segar', count($deny) === 1 && isset($deny[151300]));
    $r = a72_merchant_ensure($db, $profile, ['BANGKA'], 'owner-mapping-audit72');
    ck('ensure BANGKA satu merchant alias tepat1', $r['ok'] && $r['map']['BANGKA']['created']);
    $bangkaMid = $r['map']['BANGKA']['merchant_id'];
    $r2 = a72_merchant_ensure($db, $profile, ['BANGKA'], 'owner-mapping-audit72');
    ck('ensure BANGKA idempoten satu alias terbuka', $r2['ok'] && !$r2['map']['BANGKA']['created']
        && (int)scalar($db, "SELECT COUNT(*) FROM paylist_merchant_alias WHERE alias_name='BANGKA' AND valid_to_utc IS NULL") === 1);
    ck('router legacy 1+2 utuh', routerRows($db) === $s['router']);
    $pB = mkprof($db, 'A72-BANGKA-1', 'BANGKA');
    ck('resolve invoice BANGKA dari alias persisten', a72_resolve_invoice_merchant($db, $profile, $pB) === $bangkaMid);
    qris_alokasi_kode_unik($db, $pB);
    ck('alokasi BANGKA lahir snapshot benar', scalar($db, "SELECT kode_unik FROM proforma WHERE id=$pB") !== null
        && scalar($db, "SELECT merchant_id_snapshot FROM proforma WHERE id=$pB") === $bangkaMid);
    $pEmpty = mkprof($db, 'A72-EMPTY-1', '');
    ck('invoice router kosong baru resolve null', a72_resolve_invoice_merchant($db, $profile, $pEmpty) === null);
    qris_alokasi_kode_unik($db, $pEmpty);
    ck('alokasi router kosong fail-closed kode null', scalar($db, "SELECT kode_unik FROM proforma WHERE id=$pEmpty") === null);
    $pU = mkprof($db, 'A72-UNKNOWN-1', 'ROUTER-ASING');
    qris_alokasi_kode_unik($db, $pU);
    ck('alokasi router asing fail-closed', scalar($db, "SELECT kode_unik FROM proforma WHERE id=$pU") === null);

    // mysqli false + RO identity/export persis matcher v2New
    $threw = false; try { a72_q($db, "SELECT * FROM tabel_tidak_ada_a72"); } catch (Throwable $e) { $threw = true; }
    ck('a72_q gagal melempar', $threw);
    a72_begin($db, true);
    $upd = null;
    try { $upd = $db->query("UPDATE paylist_legacy_deny_meta SET note='x' WHERE id=1"); }
    catch (Throwable $e) { $upd = false; } // PHP>=8.1 mysqli melempar
    a72_commit($db);
    ck('SET TRANSACTION READ ONLY tulis ditolak', $upd === false);
    require '/tmp/a72b/ro-config.php'; $roConn = $a72_ro_conn;
    $roConn->select_db('a72b_v2_clone');
    $hostRow = a72_q_one($roConn, "SELECT @@hostname h, @@server_id sid, CURRENT_USER() u");
    $identity = ['database' => 'a72b_v2_clone', 'user' => $hostRow['u'],
                 'hostname' => $hostRow['h'], 'server_id' => (int)$hostRow['sid']];
    $snapExp = a72_export_snapshot($roConn, 'v2new', 'v2new-staging', $identity);
    ck('ekspor RO identitas terverifikasi valid profil warganet',
        a72_validate_snapshot(a72_profile('warganet'), $snapExp, null, 'v2new-staging') === null,
        'count=' . $snapExp['count'] . ' user=' . $hostRow['u']);
    // fixture kode0 kelas deny warganet mod59..199
    $idZero = mkprof($db, 'A72-EXP-ZERO', 'BANGKA', 150100, 0); // total151151 mod151 masuk kelas deny warganet
    $idExpRet = mkprof($db, 'A72-EXP-RETIRED', 'BANGKA', 150100, 5, 'EXPIRED'); // 151156 mod156 tapi retired
    $db->query("UPDATE proforma SET merchant_id_snapshot='$bangkaMid', expired_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 40 DAY), retention_deadline_utc=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 DAY), code_retired_at=UTC_TIMESTAMP() WHERE id=$idExpRet");
    $snapExp2 = a72_export_snapshot($roConn, 'v2new', 'v2new-staging', $identity);
    ck('ekspor kode0 masuk, EXPIRED retired keluar persis matcher',
        in_array(151151, $snapExp2['totals'], true) && !in_array(151156, $snapExp2['totals'], true),
        'count=' . $snapExp2['count']);
    $threw = false;
    try { a72_export_snapshot($db, 'v2new', 'v2new-staging', ['database' => 'a72b_v2_clone', 'user' => scalar($db, "SELECT CURRENT_USER()")]); }
    catch (Throwable $e) { $threw = true; }
    ck('ekspor koneksi utama bergrant tulis ditolak', $threw);

    // CLI status/gate/web guard
    $out = []; $code = -1;
    exec('A72_ALLOW_STAGING_SOURCE=1 php /tmp/a72b/deny_cli.php status --profile=v2new --config=/var/www/html/db_config.php --alloc=/tmp/a72b/alloc.php --db=a72b_v2_clone 2>&1', $out, $code);
    ck('CLI status FRESH exit0', $code === 0 && strpos(implode("\n", $out), 'state=FRESH') !== false, implode(' ', $out));
    $srv = proc_open('php -S 127.0.0.1:18073 -t /tmp/a72b', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    usleep(400000);
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
    $body = @file_get_contents('http://127.0.0.1:18073/deny_cli.php?status', false, $ctx);
    $statusLine = $http_response_header[0] ?? '';
    proc_terminate($srv); proc_close($srv);
    ck('CLI tidak web-accessible 403 tanpa output', strpos($statusLine, '403') !== false && trim((string)$body) === '', $statusLine);

    // status konkuren refresh loop
    $genBefore = (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1");
    $worker = proc_open('php /tmp/a72b/harness-worker.php /var/www/html/db_config.php /tmp/a72b/alloc.php a72b_v2_clone v2new refresh-loop',
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $wpipes);
    $ok = 0; $bad = [];
    for ($i = 0; $i < 30; $i++) {
        $st = a72_deny_status($db, $profile);
        if ($st['state'] === 'FRESH') $ok++; else $bad[] = $st['state'];
        usleep(20000);
    }
    $wout = trim(stream_get_contents($wpipes[1])) . trim(stream_get_contents($wpipes[2]));
    fclose($wpipes[1]); fclose($wpipes[2]); proc_close($worker);
    ck('status konsisten refresh konkuren 30/30 FRESH', $ok === 30, implode(',', $bad) . ' ' . $wout);
    ck('refresh loop generation naik tepat8',
        (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === $genBefore + 8);

    // TTL stale + rollover
    $gen = (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1");
    $staleEpoch = time() - 90000;
    $db->query("UPDATE paylist_legacy_deny_meta SET source_epoch=$staleEpoch, synced_at=NOW() WHERE id=1");
    $db->query("UPDATE paylist_legacy_deny_sync_log SET source_epoch=$staleEpoch WHERE generation=$gen");
    ck('status STALE umur sumber exit2 + gate gagal',
        a72_deny_status($db, $profile)['state'] === 'STALE' && !a72_reader_install_gate($db, $profile)['ok']);
    $threw = false; try { qris_legacy_deny_totals($db); } catch (Throwable $e) { $threw = true; }
    ck('reader TTL menolak basi', $threw);
    $snapR = ['source_billing' => 'warganet-staging', 'epoch' => time() + 60, 'count' => 1,
              'totals' => [151300], 'digest' => a72_digest([151300])];
    $r = a72_deny_refresh($db, $profile, $snapR, 'warganet-staging-audit72', 'rollover a72', 'warganet-staging');
    ck('rollover FRESH lagi', !empty($r['ok']) && a72_deny_status($db, $profile)['state'] === 'FRESH');
    ck('918/919/920 klon lestari', (int)scalar($db, "SELECT COUNT(*) FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);
    ck('router legacy utuh akhir', routerRows($db) === $s['router']);
    echo "HASIL fase2 PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}
echo "fase tidak dikenal\n"; exit(2);
