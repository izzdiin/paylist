<?php
// Audit72 harness warganet PHP 7.4, klon a72b_wg_clone(+clone2)
// skema integrasi final 74 trigger + seed DDL. Fase 1 alokator
// orig (reader lama), bootstrap + reader-gate, lalu driver
// memasang alokator ter-patch, fase 2 verifikasi. Tanpa produksi.
error_reporting(E_ALL & ~E_DEPRECATED);
$phase = $argv[1] ?? '';
$pass = 0; $fail = 0;
function ck($l, $c, $d = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($d !== '' ? " — $d" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($d !== '' ? " — $d" : '') . "\n"; } }
function scalar($db, $sql) { $r = $db->query($sql); $x = $r ? $r->fetch_row() : null; return $x ? $x[0] : null; }
require '/a72/db_config.php'; $db = $conn;
require_once '/a72/alloc.php';
require_once '/a72/deny_bootstrap.php';
$profile = a72_profile('warganet');
$db->select_db('a72b_wg_clone');
if ($db->query("SET @paylist_writer_version=2") !== true) { echo "FAIL writer version\n"; exit(1); }
function fixture($db, $idtrx, $tagihan, $mitra, $kode = null, $status = 'UNPAID') {
    $st = $db->prepare("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,processed,nama_mitra,metode,kode_unik) VALUES ('A72 Fixture',?,?,'800009372','New Family 7Mbps',?,0,?,'Unknown',?)");
    $st->bind_param('ssdsi', $idtrx, $status, $tagihan, $mitra, $kode);
    if (!$st->execute()) { echo "FAIL fixture $idtrx\n"; exit(1); }
    $id = (int)$db->insert_id; $st->close(); return $id;
}

if ($phase === '1') {
    echo "php=" . PHP_VERSION . " fase=1 alloc=orig\n";
    ck('runtime PHP 7.4 target', PHP_MAJOR_VERSION === 7 && PHP_MINOR_VERSION === 4, PHP_VERSION);
    ck('klon skema integrasi final 74 trigger', (int)scalar($db, "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='a72b_wg_clone'") === 74);
    ck('seed deny meta kosong registry __default__ saja fence1 alert0',
        (int)scalar($db, "SELECT COUNT(*) FROM paylist_legacy_deny_meta") === 0
        && (int)scalar($db, "SELECT COUNT(*) FROM paylist_merchant_registry") === 1
        && scalar($db, "SELECT min_writer_version FROM paylist_writer_fence WHERE id=1") == 1
        && scalar($db, "SELECT enabled FROM paylist_alert_config WHERE id=1") == 0);
    foreach ([918, 919, 920] as $id) {
        $db->query("INSERT INTO paylist_log (id,match_status,amount,applied_at,dedupe_key) VALUES ($id,'logged',NULL,NULL,'a72-fixture-$id')");
    }
    // kohort historis dari provenance persisten, tanpa flag caller
    $histNull = fixture($db, 'A72-HIST-NULL', 155000, null);
    $histEmpty = fixture($db, 'A72-HIST-EMPTY', 155100, '');
    $named = fixture($db, 'A72-NAMED-1', 152000, 'Ridwan');
    $newEmpty = fixture($db, 'A72-NEW-EMPTY', 156000, null);
    $paidEmpty = fixture($db, 'A72-PAID-EMPTY', 157000, null, null, 'PAID');
    ck('sebelum kohort: invoice kosong resolve null (bukan flag)',
        a72_resolve_invoice_merchant($db, $profile, $histNull) === null);
    $r = a72_cohort_snapshot_historical($db, $profile, [$histNull, $histEmpty, $named], 3);
    ck('kohort berisi invoice bernama ditolak utuh rollback', !$r['ok']
        && scalar($db, "SELECT merchant_id_snapshot FROM payment WHERE id=$histNull") === null);
    $r = a72_cohort_snapshot_historical($db, $profile, [$histNull, $histEmpty], 49);
    ck('kohort jumlah tidak sesuai harapan ditolak', !$r['ok']);
    $r = a72_cohort_snapshot_historical($db, $profile, [$histNull, $paidEmpty], 2);
    ck('kohort invoice PAID ditolak rollback', !$r['ok']
        && scalar($db, "SELECT merchant_id_snapshot FROM payment WHERE id=$histNull") === null);
    $r = a72_cohort_snapshot_historical($db, $profile, [$histNull, $histEmpty], 2);
    ck('kohort historis snapshot __default__ persisten', $r['ok'] && $r['done'] === 2
        && scalar($db, "SELECT merchant_id_snapshot FROM payment WHERE id=$histNull") === '__default__'
        && scalar($db, "SELECT merchant_snapshot_source FROM payment WHERE id=$histNull") === 'hist-cohort-a72'
        && scalar($db, "SELECT nama_mitra FROM payment WHERE id=$histNull") === null
        && scalar($db, "SELECT nama_mitra FROM payment WHERE id=$histEmpty") === '');
    $r = a72_cohort_snapshot_historical($db, $profile, [$histNull, $histEmpty], 2);
    ck('kohort idempoten langkah sama', $r['ok']);
    ck('resolve historis dari snapshot persisten __default__',
        a72_resolve_invoice_merchant($db, $profile, $histNull) === '__default__'
        && a72_resolve_invoice_merchant($db, $profile, $histEmpty) === '__default__');
    ck('invoice baru mitra hilang resolve null fail-closed',
        a72_resolve_invoice_merchant($db, $profile, $newEmpty) === null);
    // merchant bernama
    $r = a72_merchant_ensure($db, $profile, ['Ridwan', 'Ilham suherman', 'Izzudin'], 'owner-mapping-audit72');
    ck('ensure 3 merchant alias tepat1', $r['ok']);
    $ridwanMid = $r['map']['Ridwan']['merchant_id'];
    ck('resolve invoice bernama lewat alias persisten',
        a72_resolve_invoice_merchant($db, $profile, $named) === $ridwanMid);
    // reader-gate sebelum bootstrap wajib gagal
    $gate = a72_reader_install_gate($db, $profile);
    ck('reader-gate sebelum bootstrap FAIL (reader belum boleh dipasang)', !$gate['ok']);
    $p0 = fixture($db, 'A72-PRE-1', 160000, 'Ridwan');
    ck('alokasi sebelum bootstrap null fail-closed', warganet_alokasi_kode_unik($db, $p0, 160000) === null);
    // bootstrap segar
    $snap = ['source_billing' => 'v2new-staging', 'epoch' => time(), 'count' => 1,
             'totals' => [151100], 'digest' => a72_digest([151100])];
    $r = a72_deny_bootstrap($db, $profile, $snap, 'v2new-staging-audit72', 'bootstrap audit72', 'v2new-staging');
    ck('bootstrap atomik gen1', !empty($r['ok']) && $r['generation'] === 1, json_encode($r));
    $gate = a72_reader_install_gate($db, $profile);
    ck('reader-gate sesudah bootstrap segar PASS FRESH', $gate['ok'] && $gate['status']['state'] === 'FRESH');
    file_put_contents('/a72/state.json', json_encode([
        'histNull' => $histNull, 'histEmpty' => $histEmpty, 'named' => $named,
        'newEmpty' => $newEmpty, 'ridwanMid' => $ridwanMid]));
    echo "HASIL fase1 PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}

if ($phase === '2') {
    echo "php=" . PHP_VERSION . " fase=2 alloc=patched\n";
    $s = json_decode(file_get_contents('/a72/state.json'), true);
    ck('resolve label kosong alokator ter-patch null (bukan __default__)',
        paylist_d36_resolve_merchant_id($db, null) === null
        && paylist_d36_resolve_merchant_id($db, '') === null
        && paylist_d36_resolve_merchant_id($db, '  ') === null);
    ck('merchant_key tanpa snapshot null', paylist_d36_merchant_key(['merchant_id_snapshot' => null]) === null);
    $deny = warganet_legacy_deny_totals($db);
    ck('reader TTL ter-patch menerima set segar persis', count($deny) === 1 && isset($deny[151100]));
    $k = warganet_alokasi_kode_unik($db, $s['histNull'], 155000);
    $row = $db->query("SELECT merchant_id_snapshot,nama_mitra FROM payment WHERE id=" . (int)$s['histNull'])->fetch_assoc();
    ck('alokasi historis lahir snapshot __default__ label tetap NULL', is_int($k)
        && $row['merchant_id_snapshot'] === '__default__' && $row['nama_mitra'] === null, 'kode=' . var_export($k, true));
    $k = warganet_alokasi_kode_unik($db, $s['named'], 152000);
    ck('alokasi bernama lahir snapshot merchant benar', is_int($k)
        && scalar($db, "SELECT merchant_id_snapshot FROM payment WHERE id=" . (int)$s['named']) === $s['ridwanMid']);
    $k = warganet_alokasi_kode_unik($db, $s['newEmpty'], 156000);
    ck('alokasi invoice baru mitra hilang null fail-closed', $k === null
        && scalar($db, "SELECT kode_unik FROM payment WHERE id=" . (int)$s['newEmpty']) === null
        && scalar($db, "SELECT merchant_id_snapshot FROM payment WHERE id=" . (int)$s['newEmpty']) === null);
    $unk = fixture($db, 'A72-UNKNOWN-1', 156100, 'Mitra Tak Dikenal');
    ck('alokasi label tak dikenal null', warganet_alokasi_kode_unik($db, $unk, 156100) === null);

    // mysqli false-checks eksplisit
    $threw = false; try { a72_q($db, "SELECT * FROM tabel_tidak_ada_a72"); } catch (Throwable $e) { $threw = true; }
    ck('a72_q query gagal melempar (bukan false diam)', $threw);
    $threw = false; try { a72_prepare($db, "SELECT * FROM tabel_tidak_ada_a72 WHERE id=?"); } catch (Throwable $e) { $threw = true; }
    ck('a72_prepare gagal melempar', $threw);
    // transaksi luar: begin ditolak, transaksi luar utuh
    $db->begin_transaction();
    $threw = false; try { a72_begin($db); } catch (Throwable $e) { $threw = true; }
    $inTx = scalar($db, "SELECT @@in_transaction");
    $db->rollback();
    ck('a72_begin dalam transaksi luar ditolak tanpa commit diam-diam', $threw && (int)$inTx === 1);
    // READ ONLY terverifikasi
    a72_begin($db, true);
    $noteBefore = scalar($db, "SELECT note FROM paylist_legacy_deny_meta WHERE id=1");
    $upd = $db->query("UPDATE paylist_legacy_deny_meta SET note='x' WHERE id=1");
    a72_commit($db);
    // @@transaction_read_only adalah var sesi, tidak mencerminkan
    // karakteristik transaksi berikutnya; bukti RO = tulis false.
    ck('SET TRANSACTION READ ONLY terpasang + tulis ditolak false', $upd === false
        && scalar($db, "SELECT note FROM paylist_legacy_deny_meta WHERE id=1") === $noteBefore);
    // commit/begin pada koneksi tertutup = false -> melempar
    require '/a72/ro-config.php'; $roConn = $a72_ro_conn;
    $roConn->select_db('a72b_wg_clone');
    $identity = ['database' => 'a72b_wg_clone', 'user' => 'a72b_ro@172.%',
                 'hostname' => 'laptopgrt2', 'server_id' => 1];
    $idRow = a72_verify_ro_identity($roConn, $identity);
    ck('identitas koneksi RO terverifikasi db/user/host/server_id', $idRow['db'] === 'a72b_wg_clone');
    $threw = false;
    try { a72_verify_ro_identity($roConn, ['database' => 'warganet_staging', 'user' => 'a72b_ro@172.%']); }
    catch (Throwable $e) { $threw = true; }
    ck('identitas database salah ditolak', $threw);
    $threw = false;
    try { a72_verify_ro_identity($db, ['database' => 'a72b_wg_clone', 'user' => 'warganet_stg@172.%']); }
    catch (Throwable $e) { $threw = true; }
    ck('koneksi utama bergrant tulis ditolak sebagai ekspor RO', $threw);
    $wr = $roConn->query("UPDATE paylist_legacy_deny_meta SET note='x' WHERE id=1");
    ck('user RO khusus tidak bisa menulis (false)', $wr === false);

    // ekspor persis matcher incl kode nol + eligibilitas EXPIRED
    // total mod kelas deny v2New 200..999: base 150000 fee1050
    $exp = [];
    $mk = function ($tag, $base, $kode, $status = 'UNPAID') use ($db) {
        return fixture($db, $tag, $base, 'Ridwan', $kode, $status);
    };
    $idZero = $mk('A72-EXP-ZERO', 150000, 0);            // total 151050 mod50 -> bukan kelas v2
    $idZero2 = $mk('A72-EXP-ZERO2', 150200, 0);          // 150200+1052=151252 mod252 masuk
    $exp[] = 151252;
    $idPend = $mk('A72-EXP-PEND', 150300, 5, 'PENDING'); // 150300+1053+5=151358
    $exp[] = 151358;
    $idExpOk = $mk('A72-EXP-EXPIRED-OK', 150400, 6, 'EXPIRED'); // 150400+1053+6=151459
    $db->query("UPDATE payment SET merchant_id_snapshot='" . $s['ridwanMid'] . "', merchant_snapshot_source='a72-fixture', expired_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY), retention_deadline_utc=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 29 DAY) WHERE id=$idExpOk");
    $exp[] = 151459;
    $idExpRet = $mk('A72-EXP-RETIRED', 150500, 7, 'EXPIRED');
    $db->query("UPDATE payment SET merchant_id_snapshot='" . $s['ridwanMid'] . "', expired_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 40 DAY), retention_deadline_utc=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 DAY), code_retired_at=UTC_TIMESTAMP() WHERE id=$idExpRet");
    $idExpPast = $mk('A72-EXP-PAST', 150600, 8, 'EXPIRED');
    $db->query("UPDATE payment SET merchant_id_snapshot='" . $s['ridwanMid'] . "', expired_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 40 DAY), retention_deadline_utc=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 DAY) WHERE id=$idExpPast");
    $idExpNoSnap = $mk('A72-EXP-NOSNAP', 150700, 9, 'EXPIRED');
    $db->query("UPDATE payment SET expired_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=$idExpNoSnap");
    $mk('A72-EXP-PAID', 150800, 10, 'PAID');
    $mk('A72-EXP-NULLKODE', 150900, null);
    // tombstone legacy atas total kandidat UNPAID
    $idTomb = $mk('A72-EXP-TOMB', 151000, 11); // 151000+1057+11=152068
    $db->query("INSERT INTO paylist_legacy_tombstone_total (total,`mod`,origin,retired_at,note) VALUES (152068,68,'a72-fixture',NOW(),'a72')");
    // pembulatan desimal: tagihan 150100.01 ceil 150101 fee ceil(1050.707)=1051 kode3 total151155 mod155 bukan kelas; pakai 150250.99
    $idDec = fixture($db, 'A72-EXP-DEC', 150250.99, 'Ridwan', 3); // ceil150251+1052+3=151306
    $exp[] = 151306;
    sort($exp);
    $snapExp = a72_export_snapshot($roConn, 'warganet', 'warganet-staging', $identity);
    // total lain dari alokasi fase2 bisa ikut kelas v2; saring fixture
    $got = array_values(array_intersect($snapExp['totals'], array_merge($exp, [151050, 151564, 151665, 151766, 151867, 152068])));
    ck('ekspor RO persis matcher: kode0/PENDING/EXPIRED-eligible/desimal masuk, retired/past/nosnap/PAID/null/tombstone keluar',
        $got === $exp, 'got=' . implode(',', $got) . ' exp=' . implode(',', $exp));
    ck('ekspor valid profil v2new + epoch segar',
        a72_validate_snapshot(a72_profile('v2new'), $snapExp, null, 'warganet-staging') === null);
    $threw = false;
    try { a72_export_snapshot($db, 'warganet', 'warganet-staging', ['database' => 'a72b_wg_clone', 'user' => 'warganet_stg@172.%']); }
    catch (Throwable $e) { $threw = true; }
    ck('ekspor lewat koneksi utama (bukan RO khusus) ditolak', $threw);

    // HMAC + berkas atomik umask077
    $key = a72_read_hmac_key('/a72/hmac.key');
    $signed = a72_sign_snapshot($snapExp, $key);
    ck('HMAC snapshot valid', a72_verify_snapshot_hmac($signed, $key));
    $tamper = $signed; $tamper['totals'][] = 151999; $tamper['count']++;
    ck('HMAC snapshot diubah ditolak', !a72_verify_snapshot_hmac($tamper, $key));
    umask(0022);
    file_put_contents('/a72/snap-out.json', 'lama'); chmod('/a72/snap-out.json', 0644);
    a72_write_file_atomic_600('/a72/snap-out.json', json_encode($signed));
    ck('berkas snapshot atomik mode600 walau umask022 + target lama 644',
        (fileperms('/a72/snap-out.json') & 0777) === 0600
        && count(glob('/a72/.a72snap-*')) === 0);

    // CLI: status/reader-gate/export/cohort + web guard
    $out = []; $code = -1;
    exec('A72_ALLOW_STAGING_SOURCE=1 php /a72/deny_cli.php status --profile=warganet --config=/a72/db_config.php --alloc=/a72/alloc.php --db=a72b_wg_clone 2>&1', $out, $code);
    ck('CLI status FRESH exit0', $code === 0 && strpos(implode("\n", $out), 'state=FRESH') !== false, implode(' ', $out));
    $out = []; $code = -1;
    exec('A72_ALLOW_STAGING_SOURCE=1 php /a72/deny_cli.php reader-gate --profile=warganet --config=/a72/db_config.php --alloc=/a72/alloc.php --db=a72b_wg_clone 2>&1', $out, $code);
    ck('CLI reader-gate PASS exit0', $code === 0 && strpos(implode("\n", $out), 'ok=1') !== false, implode(' ', $out));
    $out = []; $code = -1;
    exec('A72_ALLOW_STAGING_SOURCE=1 php /a72/deny_cli.php export --from=warganet --alloc=/a72/alloc.php --ro-config=/a72/ro-config.php --expect-db=a72b_wg_clone --expect-user="a72b_ro@172.%" --expect-hostname=laptopgrt2 --expect-server-id=1 --out=/a72/snap-cli.json --label=warganet-staging --hmac-key-file=/a72/hmac.key 2>&1', $out, $code);
    ck('CLI export RO+HMAC exit0 mode600', $code === 0 && (fileperms('/a72/snap-cli.json') & 0777) === 0600, implode(' ', $out));
    // web guard: built-in server docroot /a72
    $srv = proc_open('php -S 127.0.0.1:18072 -t /a72', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    usleep(400000);
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
    $body = @file_get_contents('http://127.0.0.1:18072/deny_cli.php?status', false, $ctx);
    $statusLine = $http_response_header[0] ?? '';
    $body2 = @file_get_contents('http://127.0.0.1:18072/deny_bootstrap.php', false, $ctx);
    $statusLine2 = $http_response_header[0] ?? '';
    proc_terminate($srv); proc_close($srv);
    ck('CLI tidak web-accessible 403 tanpa output', strpos($statusLine, '403') !== false && trim((string)$body) === '', $statusLine);
    ck('deny_bootstrap langsung via web 403', strpos($statusLine2, '403') !== false && trim((string)$body2) === '', $statusLine2);

    // refresh CAS/noop + status konkuren refresh loop
    $genBefore = (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1");
    $worker = proc_open('php /a72/harness-worker.php /a72/db_config.php /a72/alloc.php a72b_wg_clone warganet refresh-loop',
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $wpipes);
    $statusOk = 0; $statusBad = [];
    for ($i = 0; $i < 30; $i++) {
        $st = a72_deny_status($db, $profile);
        if ($st['state'] === 'FRESH') $statusOk++; else $statusBad[] = $st['state'] . '/' . ($st['reason'] ?? '');
        usleep(20000);
    }
    $wout = trim(stream_get_contents($wpipes[1])) . trim(stream_get_contents($wpipes[2]));
    fclose($wpipes[1]); fclose($wpipes[2]); proc_close($worker);
    ck('status snapshot konsisten saat refresh konkuren 30/30 FRESH', $statusOk === 30,
        implode(',', $statusBad) . ' ' . $wout);
    $genAfter = (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1");
    ck('refresh loop generation naik tepat 8', $genAfter === $genBefore + 8, "$genBefore->$genAfter");

    // TTL umur sumber + rollover
    $gen = $genAfter;
    $staleEpoch = time() - 90000;
    $db->query("UPDATE paylist_legacy_deny_meta SET source_epoch=$staleEpoch, synced_at=NOW() WHERE id=1");
    $db->query("UPDATE paylist_legacy_deny_sync_log SET source_epoch=$staleEpoch WHERE generation=$gen");
    $st = a72_deny_status($db, $profile);
    ck('status STALE umur sumber walau synced_at segar exit2', $st['state'] === 'STALE' && $st['exit'] === 2);
    $gate = a72_reader_install_gate($db, $profile);
    ck('reader-gate STALE gagal', !$gate['ok']);
    $threw = false; try { warganet_legacy_deny_totals($db); } catch (Throwable $e) { $threw = true; }
    ck('reader TTL menolak basi sumber', $threw);
    $snapR = ['source_billing' => 'v2new-staging', 'epoch' => time() + 60, 'count' => 1,
              'totals' => [151100], 'digest' => a72_digest([151100])];
    $r = a72_deny_refresh($db, $profile, $snapR, 'v2new-staging-audit72', 'rollover a72', 'v2new-staging');
    ck('rollover refresh FRESH lagi', !empty($r['ok']) && a72_deny_status($db, $profile)['state'] === 'FRESH');

    // clone2: isi log seed dicek sebelum bootstrap + HMAC CLI
    $db->select_db('a72b_wg_clone2');
    $db->query("SET @paylist_writer_version=2");
    $seedNow = scalar($db, "SELECT NOW()");
    $emptyDigest = hash('sha256', '');
    $db->query("INSERT INTO paylist_legacy_deny_meta (id,version,synced_at,source,total_count,digest,generation,source_epoch,note) VALUES (1,1,'$seedNow','audit68-empty',0,'$emptyDigest',1,1,'deny kosong awal audit68')");
    $db->query("INSERT INTO paylist_legacy_deny_sync_log (generation,version,digest,total_count,synced_at,source,note,source_epoch) VALUES (1,1,'$emptyDigest',0,'$seedNow','audit68-empty','catatan diubah',1)");
    $snap2 = ['source_billing' => 'v2new-staging', 'epoch' => time(), 'count' => 0,
              'totals' => [], 'digest' => $emptyDigest];
    $r = a72_deny_bootstrap($db, $profile, $snap2, 'x', 'x', 'v2new-staging');
    ck('bootstrap seed log isi tidak persis ditolak tanpa tulis', empty($r['ok'])
        && (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === 1);
    $st = a72_deny_status($db, $profile);
    ck('status seed log tidak persis INVALID', $st['state'] === 'INVALID' && $st['reason'] === 'seed-log-tidak-persis');
    $db->query("UPDATE paylist_legacy_deny_sync_log SET note='deny kosong awal audit68' WHERE generation=1");
    // CLI HMAC salah ditolak, benar diterima
    $signed2 = a72_sign_snapshot($snap2, $key);
    a72_write_file_atomic_600('/a72/snap-clone2.json', json_encode($signed2));
    $badSnap = $signed2; $badSnap['epoch'] = time() + 5;
    a72_write_file_atomic_600('/a72/snap-clone2-bad.json', json_encode($badSnap));
    $out = []; $code = -1;
    exec('A72_ALLOW_STAGING_SOURCE=1 php /a72/deny_cli.php bootstrap --profile=warganet --config=/a72/db_config.php --alloc=/a72/alloc.php --db=a72b_wg_clone2 --snapshot=/a72/snap-clone2-bad.json --hmac-key-file=/a72/hmac.key 2>&1', $out, $code);
    ck('CLI bootstrap HMAC tidak cocok exit2 tanpa tulis', $code === 2
        && (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === 1, implode(' ', $out));
    $out = []; $code = -1;
    exec('A72_ALLOW_STAGING_SOURCE=1 php /a72/deny_cli.php bootstrap --profile=warganet --config=/a72/db_config.php --alloc=/a72/alloc.php --db=a72b_wg_clone2 --snapshot=/a72/snap-clone2.json --hmac-key-file=/a72/hmac.key 2>&1', $out, $code);
    ck('CLI bootstrap seed log persis + HMAC benar gen2 exit0', $code === 0
        && (int)scalar($db, "SELECT generation FROM paylist_legacy_deny_meta WHERE id=1") === 2, implode(' ', $out));
    $db->select_db('a72b_wg_clone');
    ck('918/919/920 klon lestari logged NULL NULL',
        (int)scalar($db, "SELECT COUNT(*) FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND amount IS NULL AND applied_at IS NULL") === 3);
    echo "HASIL fase2 PASS=$pass FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}
echo "fase tidak dikenal\n"; exit(2);
