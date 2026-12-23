<?php
// Harness Audit34-MT deV2 staging — MikroTik asinkron via outbox.
// Dijalankan di container: docker exec deV2 php /tmp/a34-harness-dev2.php <mode>
// Mode: setup | t1 | t2 | t3 | t4 | t4clean | t5 | t6 | t7 | t8 | t9 | t10 | t11 | cleanup | state
// Fake MikroTik (a34-fake-mt.php, 127.0.0.1:7128) dikendalikan drive script.
// Cron worker + watchdog DITAHAN drive script (flock host) selama uji.
// Fixture: pelanggan 999999997 + B1/B2/B3 (999999995/4/3), prefix A34MT.
// TIDAK menyentuh: pelanggan 999999998, log 918/919/920, antrean lama,
// produksi. Tidak ada kiriman WA/email sungguhan (kontak fixture palsu;
// gateway staging gagal TLS / SMTP staging mati — hanya percobaan).
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/effect_outbox.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($label, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS $label\n"; } else { $fail++; echo "FAIL $label\n"; } }
// Audit46: flush TIDAK lagi langsung di container utama (gate fence
// audit44 menolak 126/FENCE-REFUSED). Mode dipecah prep/check; drive
// host menjalankan effect_worker lewat wrapper job kanonis di antara
// fase dan meneruskan stats worker (base64 JSON) ke fase check.
// Assertion ck() persis sama, hanya titik flush berpindah.
function a46Save($k, $v) { file_put_contents("/tmp/a46-$k.json", json_encode($v)); }
function a46Load($k) { $v = json_decode(@file_get_contents("/tmp/a46-$k.json"), true); return is_array($v) ? $v : []; }
function a46Stats($argv, $i = 2) { $v = json_decode(base64_decode((string)($argv[$i] ?? '')), true); return is_array($v) ? $v : []; }
function q1($db, $sql) { $r = $db->query($sql); return $r ? $r->fetch_assoc() : null; }
function qn($db, $sql) { $r = $db->query($sql); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($base, $kode) { $b = (int)ceil((float)$base); return $b + (int)ceil($b * 0.007) + (int)$kode; }
function outboxRow($db, $logId, $kind, $source = 'qris') {
    $s = $db->prepare("SELECT * FROM qris_effect_outbox WHERE source = ? AND log_id = ? AND kind = ? LIMIT 1");
    $s->bind_param('sis', $source, $logId, $kind);
    $s->execute(); $r = $s->get_result()->fetch_assoc(); $s->close(); return $r;
}
function provRows($db, $pel) {
    $s = $db->prepare("SELECT * FROM qris_mikrotik_provisioning WHERE id_pelanggan = ? ORDER BY generation ASC");
    $s->bind_param('i', $pel); $s->execute(); $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close(); return $rows;
}
function pelState($db, $pel) {
    return q1($db, "SELECT id_pelanggan,status_pembayaran,masa_aktif,poin,jatuhTempo,router FROM pelanggan WHERE id_pelanggan=$pel");
}
function fakeState($path) { $s = @json_decode(@file_get_contents($path), true); return is_array($s) ? $s : null; }
function fakeLogSets($db, $path, $sinceTs) {
    // Hitung hanya kalimat set yang MENGUBAH profil (=profile=).
    // Executor wg lawas mengirim DUA set per penerapan (comment, lalu
    // profile); deV2 satu set (profile+comment). Yang diuji adalah
    // berapa kali PROFIL diubah, bukan berapa kalimat set terkirim.
    $n = 0; $profiles = [];
    foreach (@file($path) ?: [] as $l) {
        $j = json_decode(trim($l), true);
        if (!is_array($j) || ($j['ts'] ?? 0) <= $sinceTs) continue;
        $cmd = $j['cmd'][0] ?? '';
        if ($cmd === '/ppp/secret/set') {
            foreach ($j['cmd'] as $w) if (strpos($w, '=profile=') === 0) { $n++; $profiles[] = substr($w, 9); }
        }
    }
    return [$n, $profiles];
}
$FAKE_DIR = '/tmp/a34fake';
$P0 = 999999997;

// Fixture F1..F4: [suffix, base, kode, layanan]
$FIX = [
    1 => ['1', 300000, 250, 'A34-Profile'],
    2 => ['2', 301000, 251, 'A34-Profile'],
    3 => ['3', 302000, 252, 'A34-Profile'],
    4 => ['4', 303000, 253, 'A34-Profile2'],
];
function mkFixture($db, $n) {
    global $FIX, $P0;
    [$suf, $base, $kode, $lay] = $FIX[$n];
    $amount = expNom($base, $kode);
    $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A34MT-$suf'");
    $db->query("DELETE FROM proforma WHERE idtrx='PRO-A34MT-$suf'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A34MT-LOG$suf'");
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A34MT-$suf','A34-FAKE',$P0,'A34MT Test','$lay', $base, CURDATE(), $base, 'UNPAID', $kode)");
    $profId = (int)$db->insert_id;
    $db->query("INSERT INTO qris_notif_log (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status, matched_id_pelanggan, matched_id_proforma, payload_json) VALUES ('A34MT','com.a34mt.test',$amount,'A34MT Test','A34MT-$suf','2026-12-11 17:00:00','A34MT-LOG$suf','matched',$P0,$profId,'{}')");
    $logId = (int)$db->insert_id;
    echo "fixture F$n: proforma=$profId log=$logId amount=$amount layanan=$lay\n";
    return [$profId, $logId, $amount];
}
function delFixture($db, $n) {
    global $FIX;
    [$suf] = $FIX[$n];
    $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A34MT-$suf'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A34MT-LOG$suf'");
    $db->query("DELETE FROM proforma WHERE idtrx='PRO-A34MT-$suf'");
    $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A34MT-$suf%'");
}
function delFixtureOutboxProv($db, $logIds, $pels) {
    $ids = implode(',', array_map('intval', $logIds));
    if ($ids !== '') {
        $db->query("DELETE FROM qris_effect_failed_log WHERE log_id IN ($ids)");
        $db->query("DELETE FROM qris_spent_claims WHERE log_id IN ($ids)");
        $db->query("DELETE FROM qris_effect_outbox WHERE log_id IN ($ids)");
    }
    foreach ($pels as $p) $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan=" . (int)$p);
}

$mode = $argv[1] ?? 'state';
if ($mode === 'state') {
    echo "P0=" . json_encode(pelState($db, $P0)) . "\n";
    echo "P998=" . json_encode(pelState($db, 999999998)) . " (harus PAID/330/10/2027-11-06)\n";
    echo "outbox total=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") . " prov total=" . qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning") . "\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") . "\n";
    echo "fake=" . json_encode(fakeState($FAKE_DIR . '/mt-state.json')) . "\n";
    exit(0);
}
if ($mode === 'setup') {
    $db->query("DELETE FROM qris_spent_claims WHERE claim_kind='amount' AND amount IN (302350,303358,304366,305374,306378,307386,308394)"); // A37 fixture
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A34MT-%'");
    $db->query("DELETE FROM qris_manual_operations WHERE id_pelanggan IN (999999997,999999995,999999994,999999993)"); // Audit41 fixture
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A34MT-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-%'");
    $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A34-Profile%'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan IN (999999997,999999995,999999994,999999993)");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (999999997,999999995,999999994,999999993)");
    $db->query("DELETE FROM router WHERE router LIKE 'A34-%'");
    foreach (['A34-FAKE','A34-FAKE-B1','A34-FAKE-B2','A34-FAKE-B3'] as $rt) {
        $db->query("INSERT INTO router (router,host,user,password) VALUES ('$rt','127.0.0.1','a34','a34')");
    }
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES (999999997,'A34MT Test','A34-Profile','a34-test@example.invalid','6280000000000','a34-test',100000,CURDATE(),'A34MT-fixture-tidak-dipakai',0,'UNPAID',0,'A34-FAKE','0',NULL)");
    // REGRESI-A35: riwayat layanan sebelumnya (OLD) sebagai prior
    // otoritatif. Aturan A35 menuntut baseline otoritatif: tanpa proforma
    // prior ini, live OLD yang tak tercatat di billing akan ditolak
    // sebagai override (bukan cacat produk — fixture A34 lama tidak
    // memodelkan riwayat layanan; pelanggan nyata punya proforma lama).
    // Proforma ini TANPA baris log/prov (riwayat legacy) dan ber-id
    // paling kecil agar selalu jadi pilihan terakhir walk-back.
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A34MT-PRIOR-999999997','A34-FAKE',999999997,'A34MT Test','A34-OLD',100000,CURDATE(),100000,'PAID',259)");
    echo "setup pelanggan err=" . $db->error . "\n";
    @mkdir($FAKE_DIR, 0777, true);
    file_put_contents($FAKE_DIR . '/mt-state.json', json_encode(['secrets' => ['a34-test' => ['.id' => '*1', 'profile' => 'A34-OLD', 'comment' => 'A34MT Test']], 'profiles' => ['A34-Profile', 'A34-Profile2']]));
    @unlink($FAKE_DIR . '/mt-lie'); @unlink($FAKE_DIR . '/mt-override');
    file_put_contents($FAKE_DIR . '/mt-log.jsonl', '');
    echo "outbox=" . qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") . " (harap 0)\n";
    echo "log918/919/920 logged=" . qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") . " (harap 3)\n";
    echo "HASIL SETUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't1') {
    // 7.1: enqueue atomik — rename tabel outbox, apply harus rollback total.
    [$profId, $logId] = mkFixture($db, 1);
    ck('pra: UNPAID + applied_at NULL', q1($db, "SELECT status FROM proforma WHERE id=$profId")['status'] === 'UNPAID');
    $ren1 = $db->query("RENAME TABLE qris_effect_outbox TO qris_effect_outbox_a34park");
    ck('rename tabel berhasil', $ren1 === true);
    $t0 = microtime(true);
    try { $res = qris_apply_payment($db, $logId); } finally {
        $ren2 = $db->query("RENAME TABLE qris_effect_outbox_a34park TO qris_effect_outbox");
        echo "rename-kembali err=" . $db->error . " jendela=" . round(microtime(true) - $t0, 3) . " dtk\n";
    }
    echo "apply result=" . json_encode($res) . "\n";
    ck('apply gagal (applied=false)', empty($res['applied']));
    ck('proforma tetap UNPAID', q1($db, "SELECT status FROM proforma WHERE id=$profId")['status'] === 'UNPAID');
    ck('applied_at tetap NULL', q1($db, "SELECT applied_at FROM qris_notif_log WHERE id=$logId")['applied_at'] === null);
    ck('pemasukan tetap 0', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A34MT-1'") === 0);
    ck('provisioning 0 (rollback ikut)', count(provRows($db, $P0)) === 0);
    ck('outbox kembali 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0);
    delFixture($db, 1);
    echo "HASIL T1: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't2-prep') {
    // 7.2: struk independen dari aktivasi; MT mati -> requeue, WA/email tetap dicoba.
    [$profId, $logId] = mkFixture($db, 1);
    $res = qris_apply_payment($db, $logId);
    echo "apply=" . json_encode($res) . "\n";
    ck('apply sukses', !empty($res['applied']));
    // Struk SUDAH ada sebelum flush apa pun (MT belum disentuh).
    ck('payment PAID sesudah apply', q1($db, "SELECT status FROM proforma WHERE id=$profId")['status'] === 'PAID');
    ck('struk pemasukan 1 sesudah apply (sebelum flush)', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A34MT-1'") === 1);
    $pel = pelState($db, $P0);
    ck('pelanggan PAID masa 30', $pel['status_pembayaran'] === 'PAID' && (int)$pel['masa_aktif'] === 30);
    $mt = outboxRow($db, $logId, 'mikrotik');
    $wa = outboxRow($db, $logId, 'wa');
    $em = outboxRow($db, $logId, 'email');
    ck('outbox mikrotik pending', $mt && $mt['status'] === 'pending');
    ck('outbox wa pending', $wa && $wa['status'] === 'pending');
    ck('outbox email pending', $em && $em['status'] === 'pending');
    $prov = provRows($db, $P0);
    ck('provisioning 1 pending gen1', count($prov) === 1 && $prov[0]['status'] === 'pending' && (int)$prov[0]['generation'] === 1 && (string)$prov[0]['desired_profile'] === 'A34-Profile');
    ck('payload mikrotik bawa provisioning_id', $mt && (int)json_decode($mt['payload'], true)['provisioning_id'] === (int)$prov[0]['id']);
    a46Save('t2', ['payId' => $profId, 'logId' => $logId]);
    echo "HASIL T2-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't2-check') {
    $s46 = a46Load('t2'); $profId = (int)$s46['payId']; $logId = (int)$s46['logId'];
    $stats = a46Stats($argv);
    echo "flush=" . json_encode($stats) . "\n";
    $mt = outboxRow($db, $logId, 'mikrotik');
    $wa = outboxRow($db, $logId, 'wa');
    $em = outboxRow($db, $logId, 'email');
    ck('MT gagal connect -> pending attempts=1', $mt['status'] === 'pending' && (int)$mt['attempts'] === 1 && stripos((string)$mt['last_error'], 'connect gagal') !== false);
    // Delta dihitung di SQL (TIMESTAMPDIFF): strtotime PHP memakai WIB
    // (date_default_timezone_set di qris_apply) sedangkan string TIMESTAMP
    // DB adalah UTC — selisih 7 jam bila dihitung di PHP.
    $d1 = (int)q1($db, "SELECT TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) AS d FROM qris_effect_outbox WHERE id=" . (int)$mt['id'])['d'];
    echo "backoff1 delta=$d1 dtk (harap ~60)\n";
    ck('MT backoff pertama ~60 dtk', $d1 >= 30 && $d1 <= 120);
    ck('WA tetap dicoba walau MT gagal (attempts=1)', (int)$wa['attempts'] === 1 && $wa['status'] === 'pending');
    ck('email tetap dicoba walau MT gagal (attempts=1)', (int)$em['attempts'] === 1 && $em['status'] === 'pending');
    ck('provisioning masih pending (belum failed/active)', provRows($db, $P0)[0]['status'] === 'pending');
    ck('struk tetap 1 + payment tetap PAID sesudah MT gagal', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A34MT-1'") === 1 && q1($db, "SELECT status FROM proforma WHERE id=$profId")['status'] === 'PAID');
    echo "HASIL T2: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't3-prep') {
    // Retry/backoff: paksa jatuh tempo, flush -> attempts=2, backoff 300 dtk.
    $db->query("UPDATE qris_effect_outbox SET next_attempt_at=NULL WHERE payload LIKE '%A34-Profile%' AND status='pending'");
    echo "HASIL T3-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't3-check') {
    $stats = a46Stats($argv);
    echo "flush=" . json_encode($stats) . "\n";
    $r = q1($db, "SELECT * FROM qris_effect_outbox WHERE kind='mikrotik' AND payload LIKE '%A34-Profile%' AND status='pending' LIMIT 1");
    ck('MT attempts=2', $r && (int)$r['attempts'] === 2);
    $d2 = $r ? (int)q1($db, "SELECT TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) AS d FROM qris_effect_outbox WHERE id=" . (int)$r['id'])['d'] : -1;
    echo "backoff2 delta=$d2 dtk (harap ~300)\n";
    ck('MT backoff kedua ~300 dtk', $d2 >= 240 && $d2 <= 360);
    echo "HASIL T3: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't4a-prep') {
    // 7.3: gagal permanen -> PAID tetap, provisioning FAILED, requeue manual.
    $mt = q1($db, "SELECT * FROM qris_effect_outbox WHERE kind='mikrotik' AND payload LIKE '%A34-Profile%' AND status='pending' LIMIT 1");
    if (!$mt) { echo "FAIL t4: tidak ada baris MT pending\n"; exit(1); }
    $oid = (int)$mt['id'];
    $provId = (int)json_decode($mt['payload'], true)['provisioning_id'];
    $db->query("UPDATE qris_effect_outbox SET attempts=4, next_attempt_at=NULL WHERE id=$oid");
    a46Save('t4a', ['oid' => $oid, 'provId' => $provId]);
    echo "HASIL T4A-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't4a-check') {
    $s46 = a46Load('t4a'); $oid = (int)$s46['oid']; $provId = (int)$s46['provId'];
    $stats = a46Stats($argv);
    echo "flush=" . json_encode($stats) . "\n";
    $mt2 = q1($db, "SELECT * FROM qris_effect_outbox WHERE id=$oid");
    ck('MT status failed attempts=5', $mt2['status'] === 'failed' && (int)$mt2['attempts'] === 5);
    $pr = q1($db, "SELECT * FROM qris_mikrotik_provisioning WHERE id=$provId");
    ck('provisioning FAILED', $pr['status'] === 'failed');
    ck('failed-log tercatat', qn($db, "SELECT COUNT(*) n FROM qris_effect_failed_log WHERE outbox_id=$oid") === 1);
    ck('payment tetap PAID', q1($db, "SELECT status FROM proforma WHERE idtrx='PRO-A34MT-1'")['status'] === 'PAID');
    $pel = pelState($db, $P0);
    ck('pelanggan tetap PAID masa 30 (tidak berubah)', $pel['status_pembayaran'] === 'PAID' && (int)$pel['masa_aktif'] === 30);
    ck('pemasukan tetap 1', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A34MT-1'") === 1);
    echo "A39-PROV=$provId A39-OID=$oid\n";
    echo "HASIL T4A: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't4b') {
    $provId = (int)($argv[2] ?? 0); $oid = (int)($argv[3] ?? 0); $rc = (int)($argv[4] ?? 99);
    ck('requeue CLI sukses', $rc === 0);
    $pr2 = q1($db, "SELECT * FROM qris_mikrotik_provisioning WHERE id=$provId");
    ck('provisioning kembali pending requeue=1', $pr2['status'] === 'pending' && (int)$pr2['requeue_count'] === 1);
    $mt3 = q1($db, "SELECT * FROM qris_effect_outbox WHERE id=$oid");
    ck('outbox MT kembali pending attempts=0', $mt3['status'] === 'pending' && (int)$mt3['attempts'] === 0);
    ck('payment MASIH PAID sesudah requeue', q1($db, "SELECT status FROM proforma WHERE idtrx='PRO-A34MT-1'")['status'] === 'PAID');
    echo "HASIL T4: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't4clean') {
    $logs = [];
    $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key='A34MT-LOG1'");
    while ($row = $r->fetch_assoc()) $logs[] = (int)$row['id'];
    delFixtureOutboxProv($db, $logs, [$P0]);
    delFixture($db, 1);
    $db->query("UPDATE pelanggan SET status_pembayaran='UNPAID', masa_aktif='0', poin=0, jatuhTempo=NULL WHERE id_pelanggan=$P0");
    ck('P0 kembali UNPAID/0/0', pelState($db, $P0)['status_pembayaran'] === 'UNPAID' && (int)pelState($db, $P0)['masa_aktif'] === 0);
    ck('prov P0 0', count(provRows($db, $P0)) === 0);
    echo "HASIL T4CLEAN: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't5-prep') {
    // 7.4 fencing generasi: dua settlement, gen lama superseded tanpa set.
    [$p2, $l2] = mkFixture($db, 2);
    $r2 = qris_apply_payment($db, $l2);
    ck('apply F2 sukses', !empty($r2['applied']));
    [$p3, $l3] = mkFixture($db, 3);
    $r3 = qris_apply_payment($db, $l3);
    ck('apply F3 sukses', !empty($r3['applied']));
    $prov = provRows($db, $P0);
    ck('prov gen1+gen2 pending', count($prov) === 2 && $prov[0]['status'] === 'pending' && (int)$prov[0]['generation'] === 1 && $prov[1]['status'] === 'pending' && (int)$prov[1]['generation'] === 2);
    $tsMark = microtime(true);
    a46Save('t5', ['l2' => $l2, 'l3' => $l3, 'tsMark' => $tsMark]);
    echo "HASIL T5-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't5-mid') {
    $s46 = a46Load('t5'); $l2 = (int)$s46['l2']; $l3 = (int)$s46['l3']; $tsMark = (float)$s46['tsMark'];
    $st1 = a46Stats($argv);
    echo "flush1=" . json_encode($st1) . "\n";
    $mt2 = outboxRow($db, $l2, 'mikrotik');
    $mt3 = outboxRow($db, $l3, 'mikrotik');
    ck('gen1 MT cancelled (superseded)', $mt2['status'] === 'cancelled' && stripos((string)$mt2['last_error'], 'TERMINAL-CANCEL') === 0);
    ck('gen2 MT ter-skip cap router (pending attempts=0)', $mt3['status'] === 'pending' && (int)$mt3['attempts'] === 0);
    ck('prov gen1 superseded', provRows($db, $P0)[0]['status'] === 'superseded');
    [$setN1] = fakeLogSets($db, $FAKE_DIR . '/mt-log.jsonl', $tsMark);
    ck('belum ada set profil sampai sini (gen1 tanpa set)', $setN1 === 0);
    a46Save('t5', ['l2' => $l2, 'l3' => $l3, 'tsMark' => $tsMark]);
    echo "HASIL T5-MID: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't5-check') {
    $s46 = a46Load('t5'); $l2 = (int)$s46['l2']; $l3 = (int)$s46['l3']; $tsMark = (float)$s46['tsMark'];
    $st2 = a46Stats($argv);
    echo "flush2=" . json_encode($st2) . "\n";
    $mt3 = outboxRow($db, $l3, 'mikrotik');
    ck('gen2 MT sent', $mt3['status'] === 'sent');
    $prov = provRows($db, $P0);
    ck('prov gen2 active + verified', $prov[1]['status'] === 'active' && (string)$prov[1]['live_profile'] === 'A34-Profile' && (string)$prov[1]['last_known_profile'] === 'A34-Profile' && $prov[1]['verified_at'] !== null);
    $fs = fakeState($FAKE_DIR . '/mt-state.json');
    ck('profil live fake = A34-Profile', ($fs['secrets']['a34-test']['profile'] ?? '') === 'A34-Profile');
    [$setN2, $setProf] = fakeLogSets($db, $FAKE_DIR . '/mt-log.jsonl', $tsMark);
    ck('tepat 1 set profil A34-Profile (hanya gen2)', $setN2 === 1 && $setProf === ['A34-Profile']);
    echo "HASIL T5: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't6a-prep') {
    // 7.4 override manual tak dikenal: batalkan + flag, tanpa timpa; force requeue jalan.
    [$p4, $l4] = mkFixture($db, 4);
    $r4 = qris_apply_payment($db, $l4);
    ck('apply F4 sukses', !empty($r4['applied']));
    $prov = provRows($db, $P0);
    $g3 = $prov[2];
    ck('prov gen3 pending + last_known diwariskan', $g3['status'] === 'pending' && (int)$g3['generation'] === 3 && (string)$g3['last_known_profile'] === 'A34-Profile');
    file_put_contents($FAKE_DIR . '/mt-override', "A34-MANUAL");
    $tsMark = microtime(true);
    a46Save('t6a', ['l4' => $l4, 'g3id' => (int)$g3['id'], 'tsMark' => $tsMark]);
    echo "HASIL T6A-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't6a-check') {
    $s46 = a46Load('t6a'); $l4 = (int)$s46['l4']; $g3 = ['id' => (int)$s46['g3id']]; $tsMark = (float)$s46['tsMark'];
    $st1 = a46Stats($argv);
    echo "flush1=" . json_encode($st1) . "\n";
    $mt4 = outboxRow($db, $l4, 'mikrotik');
    ck('gen3 MT cancelled (override)', $mt4['status'] === 'cancelled' && stripos((string)$mt4['last_error'], 'TERMINAL-OVERRIDE') === 0);
    $g3b = provRows($db, $P0)[2];
    ck('prov gen3 overridden + catatan operator', $g3b['status'] === 'overridden' && stripos((string)$g3b['last_error'], 'A34-MANUAL') !== false && stripos((string)$g3b['operator_note'], 'Tinjau manual') !== false);
    [$setN1] = fakeLogSets($db, $FAKE_DIR . '/mt-log.jsonl', $tsMark);
    ck('TIDAK ada set profil saat override (tidak ditimpa)', $setN1 === 0);
    $fs = fakeState($FAKE_DIR . '/mt-state.json');
    ck('profil live fake tetap A34-Profile', ($fs['secrets']['a34-test']['profile'] ?? '') === 'A34-Profile');
    echo "A39-PROV=" . (int)$g3['id'] . " A39-L4=$l4\n";
    echo "HASIL T6A: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't6b-prep') {
    $g3id = (int)($argv[2] ?? 0); $l4 = (int)($argv[3] ?? 0); $rc = (int)($argv[4] ?? 99);
    ck('requeue --force sukses', $rc === 0);
    $g3c = q1($db, "SELECT * FROM qris_mikrotik_provisioning WHERE id=" . $g3id);
    ck('prov gen3 pending force_next=1', $g3c['status'] === 'pending' && (int)$g3c['force_next'] === 1);
    @unlink($FAKE_DIR . '/mt-override');
    $tsMark2 = microtime(true);
    a46Save('t6b', ['g3id' => $g3id, 'l4' => $l4, 'tsMark2' => $tsMark2]);
    echo "HASIL T6B-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't6b-check') {
    $s46 = a46Load('t6b'); $g3id = (int)$s46['g3id']; $l4 = (int)$s46['l4']; $tsMark2 = (float)$s46['tsMark2'];
    $st2 = a46Stats($argv);
    echo "flush2=" . json_encode($st2) . "\n";
    $mt4b = outboxRow($db, $l4, 'mikrotik');
    ck('gen3 MT sent sesudah force', $mt4b['status'] === 'sent');
    $g3d = provRows($db, $P0)[2];
    ck('prov gen3 active live=A34-Profile2', $g3d['status'] === 'active' && (string)$g3d['live_profile'] === 'A34-Profile2');
    [$setN2, $setProf] = fakeLogSets($db, $FAKE_DIR . '/mt-log.jsonl', $tsMark2);
    ck('tepat 1 set A34-Profile2 sesudah force', $setN2 === 1 && $setProf === ['A34-Profile2']);
    echo "HASIL T6: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
// Audit39: watchdog dijalankan drive host sebagai job kanonis
// (supervisor langsung ditolak 126); harness hanya prep + check rc/kata.
if ($mode === 't7check') {
    $sc = $argv[2] ?? ''; $rc = (int)($argv[3] ?? 99); $has = (int)($argv[4] ?? 0);
    if ($sc === 'sehat') ck('watchdog sehat exit 0', $rc === 0);
    elseif ($sc === 'basi') ck('watchdog heartbeat basi exit 2', $rc === 2 && $has === 1);
    elseif ($sc === 'macet') ck('watchdog pending macet exit 2', $rc === 2 && $has === 1);
    elseif ($sc === 'sehat2') ck('watchdog kembali sehat exit 0', $rc === 0);
    else { echo "skenario t7 tidak dikenal\n"; exit(2); }
    echo "HASIL T7-$sc: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't7basi-prep') {
    $db->query("UPDATE qris_effect_worker_heartbeat SET last_flush_at=(NOW() - INTERVAL 10 MINUTE) WHERE kind='effect'");
    echo "HASIL T7BASI-PREP: $pass PASS, $fail FAIL\n"; exit(0);
}
if ($mode === 't7macet-prep') {
    // Audit46: heartbeat dipulihkan drive lewat job effect kanonis SEBELUM mode ini.
    $db->begin_transaction();
    $db->query("SELECT * FROM pelanggan WHERE id_pelanggan=$P0 FOR UPDATE");
    [$pid, $gen] = qris_mikrotik_prov_create($db, 9000001, $P0, 'a34-test', 'A34-Profile', 'A34-FAKE', 'qris');
    qris_effect_enqueue($db, 9000001, 'mikrotik', ['username' => 'a34-test', 'id_pelanggan' => $P0, 'nama_pelanggan' => 'A34MT Test', 'layanan' => 'A34-Profile', 'router' => 'A34-FAKE', 'status_lama' => 'PAID', 'provisioning_id' => $pid, 'generation' => $gen]);
    $db->commit();
    $db->query("UPDATE qris_effect_outbox SET created_at=(NOW() - INTERVAL 20 MINUTE) WHERE log_id=9000001 AND kind='mikrotik'");
    echo "A39-PID=$pid\n";
    echo "HASIL T7MACET-PREP: $pass PASS, $fail FAIL\n"; exit(0);
}
if ($mode === 't7sehat-prep') {
    $pid = (int)($argv[2] ?? 0);
    $db->query("DELETE FROM qris_effect_outbox WHERE log_id=9000001");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id=$pid");
    // Audit46: heartbeat dipulihkan drive lewat job effect kanonis SESUDAH mode ini.
    echo "HASIL T7SEHAT-PREP: $pass PASS, $fail FAIL\n"; exit(0);
}
if ($mode === 't8-prep') {
    // 7.6 anggaran per kind: 3 MT + 3 WA + 2 email, budget mt2/wa2/email1.
    $B = [999999995 => ['B1', 'A34-FAKE-B1', 'a34-b1', 304000, 250], 999999994 => ['B2', 'A34-FAKE-B2', 'a34-b2', 305000, 251], 999999993 => ['B3', 'A34-FAKE-B3', 'a34-b3', 306000, 252]];
    $fs = fakeState($FAKE_DIR . '/mt-state.json');
    foreach ($B as $pid => [$suf, $rt, $un, $base, $kode]) {
        $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($pid,'A34MT $suf','A34-Profile','a34-test@example.invalid','6280000000000','$un',100000,CURDATE(),'A34MT-fixture-tidak-dipakai',0,'UNPAID',0,'$rt','0',NULL)");
        // REGRESI-A35: riwayat layanan sebelumnya (OLD) sebagai prior
        // otoritatif (lihat catatan di setup).
        $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A34MT-PRIOR-$pid','$rt',$pid,'A34MT $suf','A34-OLD',100000,CURDATE(),100000,'PAID',259)");
        $fs['secrets'][$un] = ['.id' => '*1' . $pid, 'profile' => 'A34-OLD', 'comment' => "A34MT $suf"];
        $amount = expNom($base, $kode);
        $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A34MT-$suf','$rt',$pid,'A34MT $suf','A34-Profile',$base,CURDATE(),$base,'UNPAID',$kode)");
        $profId = (int)$db->insert_id;
        $db->query("INSERT INTO qris_notif_log (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status, matched_id_pelanggan, matched_id_proforma, payload_json) VALUES ('A34MT','com.a34mt.test',$amount,'A34MT Test','A34MT-$suf','2026-12-11 17:00:00','A34MT-LOG$suf','matched',$pid,$profId,'{}')");
        $logId = (int)$db->insert_id;
        $res = qris_apply_payment($db, $logId);
        ck("apply $suf sukses", !empty($res['applied']));
    }
    file_put_contents($FAKE_DIR . '/mt-state.json', json_encode($fs));
    // Audit46: parkir baris WA/email pending lama (bukan fixture B)
    // agar anggaran t8 terisolasi dari backoff yang jatuh tempo
    // selama latensi job; baris itu fixture A34MT, dibersihkan cleanup.
    $db->query("UPDATE qris_effect_outbox SET next_attempt_at=(NOW() + INTERVAL 1 DAY) WHERE kind IN ('wa','email') AND status='pending' AND log_id NOT IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-LOGB%') AND log_id NOT IN (9000011,9000012)");
    echo "HASIL T8-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't8-check') {
    $st = a46Stats($argv);
    echo "flush=" . json_encode($st) . "\n";
    $mtAtt = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='mikrotik' AND payload LIKE '%A34-Profile%' AND attempts>=1 AND log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-LOGB%')");
    $mtUnt = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='mikrotik' AND payload LIKE '%A34-Profile%' AND attempts=0 AND status='pending' AND log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-LOGB%')");
    $waAtt = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='wa' AND attempts>=1 AND log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-LOGB%')");
    $waUnt = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='wa' AND attempts=0 AND status='pending' AND log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-LOGB%')");
    $emAtt = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='email' AND attempts>=1 AND log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-LOGB%')");
    $emUnt = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='email' AND attempts=0 AND status='pending' AND log_id IN (SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-LOGB%')");
    echo "MT attempted=$mtAtt untouched=$mtUnt | WA attempted=$waAtt untouched=$waUnt | email attempted=$emAtt untouched=$emUnt\n";
    ck('anggaran MT: tepat 2 dicoba, 1 utuh', $mtAtt === 2 && $mtUnt === 1);
    ck('anggaran WA: tepat 2 dicoba, 1 utuh', $waAtt === 2 && $waUnt === 1);
    ck('anggaran email: tepat 1 dicoba, 2 utuh', $emAtt === 1 && $emUnt === 2);
    ck('by_kind flush cocok anggaran', ($st['by_kind']['mikrotik'] ?? -1) === 2 && ($st['by_kind']['wa'] ?? -1) === 2 && ($st['by_kind']['email'] ?? -1) === 1);
    echo "HASIL T8: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't9-prep') {
    // 7.6 cap per router: 2 MT satu router, budget mt=2 -> hanya 1 per putaran.
    // Desired A34-Profile2: live (A34-Profile, dari sukses t8) sama
    // dengan last_known -> set sah, bukan override. (Reset fake ke
    // A34-OLD justru memicu override dengan benar — bukan yang diuji.)
    $made = [];
    foreach ([[999999995, 'a34-b1', 9000011], [999999994, 'a34-b2', 9000012]] as [$pid, $un, $lid]) {
        $db->begin_transaction();
        $db->query("SELECT * FROM pelanggan WHERE id_pelanggan=$pid FOR UPDATE");
        [$prid, $gen] = qris_mikrotik_prov_create($db, $lid, $pid, $un, 'A34-Profile2', 'A34-FAKE', 'qris');
        qris_effect_enqueue($db, $lid, 'mikrotik', ['username' => $un, 'id_pelanggan' => $pid, 'nama_pelanggan' => "A34MT $un", 'layanan' => 'A34-Profile2', 'router' => 'A34-FAKE', 'status_lama' => 'PAID', 'provisioning_id' => $prid, 'generation' => $gen]);
        $db->commit();
        $made[] = $lid;
    }
    echo "HASIL T9-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't9-mid') {
    $st1 = a46Stats($argv);
    echo "flush1=" . json_encode($st1) . "\n";
    $att = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='mikrotik' AND log_id IN (9000011,9000012) AND attempts>=1");
    $unt = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='mikrotik' AND log_id IN (9000011,9000012) AND attempts=0 AND status='pending'");
    ck('cap router: putaran 1 tepat 1 dicoba, 1 utuh', $att === 1 && $unt === 1);
    echo "HASIL T9-MID: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't9-check') {
    $st2 = a46Stats($argv);
    echo "flush2=" . json_encode($st2) . "\n";
    $sent = qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE kind='mikrotik' AND log_id IN (9000011,9000012) AND status='sent'");
    ck('cap router: putaran 2 baris kedua ikut terkirim', $sent === 2);
    echo "HASIL T9: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't10-prep') {
    // 7.4 serialisasi per pelanggan: GET_LOCK dipegang -> baris di-skip tanpa klaim.
    // Baris MT B3 dari t8 sudah terkonsumsi flush t9 -> buat baris segar.
    $db->begin_transaction();
    $db->query("SELECT * FROM pelanggan WHERE id_pelanggan=999999993 FOR UPDATE");
    [$prid10, $gen10] = qris_mikrotik_prov_create($db, 9000031, 999999993, 'a34-b3', 'A34-Profile', 'A34-FAKE-B3', 'qris');
    qris_effect_enqueue($db, 9000031, 'mikrotik', ['username' => 'a34-b3', 'id_pelanggan' => 999999993, 'nama_pelanggan' => 'A34MT B3', 'layanan' => 'A34-Profile', 'router' => 'A34-FAKE-B3', 'status_lama' => 'PAID', 'provisioning_id' => $prid10, 'generation' => $gen10]);
    $db->commit();
    $b3 = q1($db, "SELECT * FROM qris_effect_outbox WHERE log_id=9000031 AND kind='mikrotik'");
    if (!$b3) { echo "FAIL t10: baris MT B3 sintetis tidak terbentuk\n"; exit(1); }
    $oid = (int)$b3['id'];
    // Kunci dipegang proses PHP TERPISAH (koneksi mysqli sendiri, kredensial
    // sama via db_config.php); harness utama flush dan harus meng-skip.
    file_put_contents('/tmp/a34hold.php', "<?php\nrequire '/var/www/html/db_config.php';\n\$db = \$conn ?? (\$mysqli ?? null);\n\$g = \$db->query(\"SELECT GET_LOCK('a34mt-dev2-p-999999993', 5) AS g\")->fetch_assoc();\nfile_put_contents('/tmp/a34hold.ready', (string)\$g['g']);\n sleep(60);\n");
    @unlink('/tmp/a34hold.ready');
    $pid = (int)trim(shell_exec("php /tmp/a34hold.php > /tmp/a34hold.log 2>&1 & echo $!"));
    $ready = null;
    for ($i = 0; $i < 50 && $ready === null; $i++) { usleep(100000); if (file_exists('/tmp/a34hold.ready')) $ready = trim(file_get_contents('/tmp/a34hold.ready')); }
    ck('kunci pelanggan B3 dipegang koneksi lain', $ready === '1');
    a46Save('t10', ['oid' => $oid, 'pid' => $pid]);
    echo "HASIL T10-PREP: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't10-mid') {
    $s46 = a46Load('t10'); $oid = (int)$s46['oid']; $pid = (int)$s46['pid'];
    $st1 = a46Stats($argv);
    echo "flush-terkunci=" . json_encode($st1) . "\n";
    $b3a = q1($db, "SELECT * FROM qris_effect_outbox WHERE id=$oid");
    ck('baris B3 di-skip (attempts tetap 0, pending)', (int)$b3a['attempts'] === 0 && $b3a['status'] === 'pending');
    ck('stats skipped >= 1', ($st1['skipped'] ?? 0) >= 1);
    if ($pid > 0) shell_exec("kill $pid 2>/dev/null");
    echo "HASIL T10-MID: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0);
}
if ($mode === 't10-poll') {
    $s46 = a46Load('t10'); $oid = (int)$s46['oid'];
    $chk = q1($db, "SELECT status FROM qris_effect_outbox WHERE id=$oid");
    echo "T10-STATUS=" . ($chk['status'] ?? '?') . "\n"; exit(0);
}
if ($mode === 't10-check') {
    $s46 = a46Load('t10'); $oid = (int)$s46['oid'];
    $st2 = a46Stats($argv);
    echo "flush-lepas=" . json_encode($st2) . "\n";
    $b3b = q1($db, "SELECT * FROM qris_effect_outbox WHERE id=$oid");
    ck('baris B3 terkirim sesudah kunci lepas', $b3b['status'] === 'sent');
    echo "HASIL T10: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't11') {
    // 7.2 manual: driver in.php terpisah (a34-manual-dev2.php) — mode ini
    // hanya memverifikasi hasil sesudah driver jalan (dipanggil drive).
    $r = q1($db, "SELECT COUNT(*) n FROM qris_effect_outbox WHERE source='manual'");
    echo "manual outbox=" . json_encode($r) . "\n";
    echo "HASIL T11: lihat driver a34-manual-dev2.php\n";
    exit(0);
}
if ($mode === 'cleanup') {
    $ids = [];
    $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-%'");
    while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    $ids[] = 9000001; $ids[] = 9000011; $ids[] = 9000012; $ids[] = 9000021; $ids[] = 9000022; $ids[] = 9000031;
    $idList = implode(',', $ids);
    $db->query("DELETE FROM qris_effect_failed_log WHERE log_id IN ($idList)");
    $db->query("DELETE FROM qris_spent_claims WHERE log_id IN ($idList) OR (claim_kind='amount' AND amount IN (302350,303358,304366,305374,306378,307386,308394))");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'INV-A34MT-%'");
    $db->query("DELETE FROM qris_manual_operations WHERE id_pelanggan IN (999999997,999999995,999999994,999999993)"); // Audit41 fixture
    $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A34MT-%'");
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-%'");
    $db->query("DELETE FROM qris_effect_outbox WHERE payload LIKE '%A34-Profile%' OR source='manual'");
    $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan IN (999999997,999999995,999999994,999999993)");
    $db->query("DELETE FROM report WHERE message LIKE '%A34-Profile%'");
    $db->query("DELETE FROM email_report WHERE subject LIKE '%INV-A34MT-%'");
    $db->query("DELETE FROM audit_log WHERE detail LIKE '%A34MT%'");
    $db->query("DELETE FROM router WHERE router LIKE 'A34-%'");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (999999997,999999995,999999994,999999993)");
    // Sisa failed-log dari baris outbox fixture yang sudah terhapus.
    $db->query("DELETE FROM qris_effect_failed_log WHERE outbox_id NOT IN (SELECT id FROM qris_effect_outbox) AND log_id IN ($idList)");
    ck('outbox 0', qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") === 0);
    ck('prov 0', qn($db, "SELECT COUNT(*) n FROM qris_mikrotik_provisioning") === 0);
    ck('proforma A34MT 0', qn($db, "SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A34MT-%'") === 0);
    ck('log A34MT 0', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A34MT-%'") === 0);
    ck('pemasukan A34MT 0', qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'INV-A34MT-%'") === 0);
    ck('P998 utuh PAID/330/10/2027-11-06', pelState($db, 999999998)['status_pembayaran'] === 'PAID' && (int)pelState($db, 999999998)['masa_aktif'] === 330);
    ck('log918/919/920 tetap logged', qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    echo "HASIL CLEANUP: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}
echo "mode tidak dikenal: $mode\n";
exit(2);
