<?php
// Audit99 jalur A — kompatibilitas topup existing Warganet vs
// kandidat fail-closed (first-delivery quarantine audit82-87).
// Iso saja: DB a99_iso di container MariaDB sekali pakai,
// skema kloning warganet_staging TANPA data, seed sintetis.
// Fungsi kandidat ASLI yang dijalankan: paylist_find_candidates,
// paylist_match_notification, paylist_duplicate_notification,
// paylist_apply_payment, paylist_manual_release.
// Nol produksi, nol charge, nol kirim live (outbox hanya dihitung).
error_reporting(E_ALL & ~E_DEPRECATED);
$src = $argv[1] ?? '/tmp/a99-html';
echo "AUDIT99 src=$src waktu=" . date('c') . "\n";
require $src . '/db_config.php';
if (DB_NAME !== 'a99_iso') { echo "ABORT DB bukan a99_iso\n"; exit(2); }
$db = $conn;
$db->query("SET @paylist_writer_version = 2");
require $src . '/paylist/paylist_match.php';
require $src . '/paylist/paylist_apply.php';

$pass = 0; $fail = 0;
function ck($l, $c, $extra = '') { global $pass, $fail;
    if ($c) { $pass++; echo "PASS $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; }
    else { $fail++; echo "FAIL $l" . ($extra !== '' ? " [$extra]" : '') . "\n"; } }
function q1($db, $s) { $r = $db->query($s); return $r ? $r->fetch_assoc() : null; }
function qn($db, $s) { $r = $db->query($s); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function esc($db, $v) { return $db->real_escape_string((string)$v); }

// ---- seed sintetis ----
// Mitra topup sintetis; saldo awal 7000.
$db->query("INSERT INTO mitra (id_mitra,nama_mitra,no_hp,email,alamat,bank,no_rek,saldo,refcode) VALUES (9901,'Mitra A99','089900000001','a99@example.invalid','A99','A99','A99',7000,'A99')");
// 12 topup PAID berkode (cermin agregat produksi audit98: 12 PAID
// berkode) nominal harapan berbeda-beda, tagihan 20000+i*1000 kode 60+i.
$paidAmts = [];
for ($i = 0; $i < 12; $i++) {
    $tag = 20000 + $i * 1000; $kode = 60 + $i;
    $paidAmts[] = paylist_expected_nominal($tag, $kode);
    $db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,waktu,nama_mitra,metode,kode_unik)
        VALUES ('Mitra A99','A99-PAID-$i','PAID','089900000001','TopUp-Saldo',$tag,NOW()-INTERVAL 2 DAY,'Mitra A99','qris',$kode)");
}
// 2 topup UNPAID berkode kandidat (cermin 2 outstanding audit98).
// T1 tagihan 50000 kode 101; T2 tagihan 75000 kode 102.
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,waktu,nama_mitra,kode_unik)
    VALUES ('Mitra A99','A99-T1','UNPAID','089900000001','TopUp-Saldo',50000,NOW()-INTERVAL 1 DAY,'Mitra A99',101)");
$t1 = (int)$db->insert_id;
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,waktu,nama_mitra,kode_unik)
    VALUES ('Mitra A99','A99-T2','UNPAID','089900000001','TopUp-Saldo',75000,NOW()-INTERVAL 1 DAY,'Mitra A99',102)");
$t2 = (int)$db->insert_id;
// Topup UNPAID tanpa kode: bukan kandidat.
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,waktu,nama_mitra,kode_unik)
    VALUES ('Mitra A99','A99-TNOKODE','UNPAID','089900000001','TopUp-Saldo',50000,NOW()-INTERVAL 1 DAY,'Mitra A99',NULL)");
// Pelanggan pesaing nominal SAMA persis dengan T2: tagihan 75000 kode 102.
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,waktu,nama_mitra,kode_unik)
    VALUES ('Pelanggan A99','A99-C2','UNPAID','999900002','New Family 20Mbps',75000,NOW()-INTERVAL 1 DAY,'',102)");
$c2 = (int)$db->insert_id;
// Pelanggan tunggal nominal sendiri.
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,waktu,nama_mitra,kode_unik)
    VALUES ('Pelanggan A99','A99-C1','UNPAID','999900001','New Family 20Mbps',100000,NOW()-INTERVAL 1 DAY,'',103)");
$c1 = (int)$db->insert_id;
$amtT1 = paylist_expected_nominal(50000, 101);
$amtT2 = paylist_expected_nominal(75000, 102);
$amtC1 = paylist_expected_nominal(100000, 103);
// Ledger generasi alokasi: kandidat eligible wajib generasi
// alloc kode+nominal sebelum waktu event (audit57 temporal).
foreach ([[$t1,101,$amtT1],[$t2,102,$amtT2],[$c2,102,$amtT2],[$c1,103,$amtC1]] as $g) {
    $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at)
        VALUES ({$g[0]},{$g[1]},{$g[2]},'alloc',NOW()-INTERVAL 1 DAY)");
}
echo "seed t1=$t1 amtT1=$amtT1 t2=$t2 amtT2=$amtT2 c2=$c2 c1=$c1 amtC1=$amtC1 paid12=" . implode(',', $paidAmts) . "\n";

function saldo($db) { return (int)q1($db, "SELECT saldo FROM mitra WHERE id_mitra=9901")['saldo']; }
function efek($db) {
    return [qn($db, "SELECT COUNT(*) n FROM saldo_history"),
            qn($db, "SELECT COUNT(*) n FROM pemasukan_hotspot"),
            qn($db, "SELECT COUNT(*) n FROM pemasukan"),
            qn($db, "SELECT COUNT(*) n FROM paylist_effect_outbox")];
}
function mklog($db, $key, $amount, $pkg = 'id.dana', $title = 'Pembayaran diterima', $text = null) {
    $text = $text ?? ('Rp ' . number_format($amount, 0, ',', '.') . ' diterima');
    $payload = json_encode(['type' => 'payment', 'device' => 'A99-DEV', 'pkg' => $pkg,
        'title' => $title, 'text' => $text, 'amount' => $amount, 'notif_time' => '2026-12-19 11:00:00']);
    $st = $db->prepare("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json)
        VALUES ('A99-DEV',?,?,?,?,?,?,'logged',?)");
    $nt = '2026-12-19 11:00:00';
    $st->bind_param('sisssss', $pkg, $amount, $title, $text, $nt, $key, $payload);
    $st->execute(); $id = (int)$st->insert_id; $st->close();
    return $id;
}

// A. Eksklusi kandidat (matcher): topup TIDAK dieksklusi.
$hits = paylist_find_candidates($db, $amtT1);
ck('A1 kandidat nominal T1 tepat 1 = topup UNPAID berkode (eksklusi TIDAK ada)',
   count($hits) === 1 && (int)$hits[0]['id'] === $t1, 'hits=' . count($hits));
ck('A2 query kandidat tidak memilih kolom layanan (matcher buta layanan)',
   count($hits) === 1 && !array_key_exists('layanan', $hits[0]));
$hits2 = paylist_find_candidates($db, $amtT2);
$ids2 = array_map(function ($h) { return (int)$h['id']; }, $hits2); sort($ids2);
$exp2 = [$t2, $c2]; sort($exp2);
ck('A3 nominal sama topup vs pelanggan = 2 kandidat bersaing', $ids2 === $exp2, implode(',', $ids2));
$paidHits = 0;
foreach ($paidAmts as $a) { $paidHits += count(paylist_find_candidates($db, $a)); }
ck('A4 12 topup PAID berkode = 0 kandidat (tidak kredit ulang)', $paidHits === 0, "hits=$paidHits");
ck('A5 topup UNPAID tanpa kode bukan kandidat (nominal T1 tetap 1 hit)',
   count(paylist_find_candidates($db, $amtT1)) === 1);

// B1. First-delivery tunggal topup -> karantina terikat, nol kredit.
$log1 = mklog($db, 'A99-E1', $amtT1);
$m1 = paylist_match_notification($db, $log1);
$row1 = q1($db, "SELECT match_status,matched_id_payment,matched_id_pelanggan,applied_at FROM paylist_log WHERE id=$log1");
ck('B1 event topup tunggal: ambiguous candidates=1 durable karantina',
   ($m1['status'] ?? '') === 'ambiguous' && ($m1['candidates'] ?? -1) === 1 && !empty($m1['durable']) && !empty($m1['quarantined']),
   json_encode($m1));
ck('B2 karantina terikat payment topup T1 + target mitra, applied_at NULL',
   $row1['match_status'] === 'ambiguous' && (int)$row1['matched_id_payment'] === $t1
   && (string)$row1['matched_id_pelanggan'] === '089900000001' && $row1['applied_at'] === null,
   json_encode($row1));
ck('B2b diagnosis: matched_id_pelanggan bigint menyimpan 89900000001 (nol depan no_hp hilang)',
   (string)$row1['matched_id_pelanggan'] === '89900000001', json_encode($row1));
ck('B3 nol kredit: saldo tetap 7000, T1 UNPAID, efek 0/0/0/0',
   saldo($db) === 7000 && q1($db, "SELECT status FROM payment WHERE id=$t1")['status'] === 'UNPAID'
   && efek($db) === [0, 0, 0, 0], 'saldo=' . saldo($db) . ' efek=' . implode('/', efek($db)));

// B4. Duplikat persis (dedupe sama) -> keputusan sama, tepat satu baris/karantina.
$dup = paylist_duplicate_notification($db, 'A99-E1', $amtT1, 'payment',
    ['type' => 'payment', 'device' => 'A99-DEV', 'pkg' => 'id.dana',
     'title' => 'Pembayaran diterima', 'text' => 'Rp ' . number_format($amtT1, 0, ',', '.') . ' diterima',
     'amount' => $amtT1, 'notif_time' => '2026-12-19 11:00:00']);
ck('B4 duplikat persis: ambiguous durable, ikatan T1 lestari, nol kredit',
   ($dup['status'] ?? '') === 'ambiguous' && !empty($dup['durable'])
   && qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A99-E1'") === 1
   && saldo($db) === 7000 && efek($db) === [0, 0, 0, 0], json_encode($dup));
// B5. Duplikat payload beda nominal -> tidak ack bersih (durable=false = 500 park).
$dupBad = paylist_duplicate_notification($db, 'A99-E1', $amtT1 + 1, 'payment',
    ['type' => 'payment', 'device' => 'A99-DEV', 'pkg' => 'id.dana',
     'title' => 'Pembayaran diterima', 'text' => 'beda', 'amount' => $amtT1 + 1,
     'notif_time' => '2026-12-19 11:00:00']);
ck('B5 duplikat payload beda: durable=false (park rute sama), nol kredit',
   empty($dupBad['durable']) && saldo($db) === 7000, json_encode($dupBad));

// C. Nominal sama topup vs pelanggan -> ambigu tak terikat, nol kredit keduanya.
$log2 = mklog($db, 'A99-E2', $amtT2, 'com.gojek.gopay', 'Pembayaran diterima', 'Rp ' . number_format($amtT2, 0, ',', '.') . ' di Intermedia');
$m2 = paylist_match_notification($db, $log2);
$row2 = q1($db, "SELECT match_status,matched_id_payment,applied_at FROM paylist_log WHERE id=$log2");
ck('C1 tabrakan nominal topup/pelanggan: ambiguous candidates=2 tak terikat durable',
   ($m2['status'] ?? '') === 'ambiguous' && ($m2['candidates'] ?? -1) === 2 && !empty($m2['durable'])
   && $row2['matched_id_payment'] === null && $row2['applied_at'] === null, json_encode($m2));
ck('C2 keduanya tetap UNPAID, saldo tetap, efek nol',
   q1($db, "SELECT status FROM payment WHERE id=$t2")['status'] === 'UNPAID'
   && q1($db, "SELECT status FROM payment WHERE id=$c2")['status'] === 'UNPAID'
   && saldo($db) === 7000 && efek($db) === [0, 0, 0, 0]);

// D. 0 kandidat: nominal topup PAID lama + nominal tak dikenal -> route-hold.
$log3 = mklog($db, 'A99-E3', $paidAmts[0], 'id.dana', 'Pembayaran diterima', 'Rp lama diterima');
$m3 = paylist_match_notification($db, $log3);
ck('D1 nominal 12-PAID lama: route-hold ambiguous candidates=0 durable, nol kredit ulang',
   ($m3['status'] ?? '') === 'ambiguous' && ($m3['candidates'] ?? -1) === 0
   && !empty($m3['route_hold']) && !empty($m3['durable']) && saldo($db) === 7000, json_encode($m3));
// Drain: kandidat lahir sesudah hold, duplikat menilai ulang -> karantina terikat (bukan auto-kredit).
$amtLate = paylist_expected_nominal(30000, 104);
$log4 = mklog($db, 'A99-E4', $amtLate, 'id.dana', 'Pembayaran diterima', 'Rp telat diterima');
$m4 = paylist_match_notification($db, $log4);
ck('D2 hold sebelum kandidat lahir: route-hold candidates=0',
   ($m4['candidates'] ?? -1) === 0 && !empty($m4['route_hold']) && !empty($m4['durable']), json_encode($m4));
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,waktu,nama_mitra,kode_unik)
    VALUES ('Mitra A99','A99-T3','UNPAID','089900000001','TopUp-Saldo',30000,NOW()-INTERVAL 1 HOUR,'Mitra A99',104)");
$t3 = (int)$db->insert_id;
$db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at)
    VALUES ($t3,104,$amtLate,'alloc',NOW()-INTERVAL 2 HOUR)");
$dup4 = paylist_duplicate_notification($db, 'A99-E4', $amtLate, 'payment',
    ['type' => 'payment', 'device' => 'A99-DEV', 'pkg' => 'id.dana',
     'title' => 'Pembayaran diterima', 'text' => 'Rp telat diterima', 'amount' => $amtLate,
     'notif_time' => '2026-12-19 11:00:00']);
$row4 = q1($db, "SELECT match_status,matched_id_payment,applied_at FROM paylist_log WHERE id=$log4");
ck('D3 drain duplikat sesudah topup lahir: karantina terikat T3, tetap nol kredit',
   ($dup4['status'] ?? '') === 'ambiguous' && !empty($dup4['durable'])
   && (int)($row4['matched_id_payment'] ?? 0) === $t3 && $row4['applied_at'] === null
   && saldo($db) === 7000 && efek($db) === [0, 0, 0, 0],
   json_encode($dup4) . ' row=' . json_encode($row4));

// E. Direct apply tanpa override atas karantina topup -> ditolak nol kredit.
$ap1 = paylist_apply_payment($db, $log1, false);
ck('E1 direct apply tanpa operatorOverride ditolak karantina, nol kredit',
   empty($ap1['applied']) && saldo($db) === 7000 && efek($db) === [0, 0, 0, 0], json_encode($ap1));
// E2. Paksa matched + override tanpa tuple pelepasan -> cabang topup rollback nol kredit.
$db->query("UPDATE paylist_log SET match_status='matched' WHERE id=$log1");
$ap2 = paylist_apply_payment($db, $log1, true);
ck('E2 apply override tanpa tuple: ditolak fail-closed, T1 UNPAID, nol kredit/ledger',
   empty($ap2['applied']) && q1($db, "SELECT status FROM payment WHERE id=$t1")['status'] === 'UNPAID'
   && saldo($db) === 7000 && efek($db) === [0, 0, 0, 0], json_encode($ap2));
$db->query("UPDATE paylist_log SET match_status='ambiguous' WHERE id=$log1");

// F. Pelepasan manual tanpa config otoritas release -> disabled fail-closed (UNKNOWN/manual review).
$rel = paylist_manual_release($db, $log1, 'audit99-operator', 'A99-BUKTI-123456789012', $t1, 'gopay', '2026-12-19 11:05:00');
$rowF = q1($db, "SELECT match_status,matched_id_payment,applied_at FROM paylist_log WHERE id=$log1");
ck('F1 manual release tanpa otoritas terprovisi: ok=false applied=false, hold lestari nol kredit',
   empty($rel['ok']) && empty($rel['applied']) && $rowF['applied_at'] === null
   && saldo($db) === 7000 && efek($db) === [0, 0, 0, 0],
   json_encode($rel) . ' row=' . json_encode($rowF));

// G. Merchant/account eligibility: pkg asing nominal topup tetap masuk karantina
//    terikat (matcher tanpa filter merchant/account) — fail-closed menahan,
//    tetapi eligibility merchant TIDAK terbukti dari matcher.
$log5 = mklog($db, 'A99-E5', $amtC1, 'com.asing.tidakdikenal', 'Pembayaran diterima', 'Rp asing diterima');
$m5 = paylist_match_notification($db, $log5);
ck('G1 pkg asing nominal pelanggan: karantina terikat candidates=1 nol kredit (tanpa filter merchant)',
   ($m5['status'] ?? '') === 'ambiguous' && ($m5['candidates'] ?? -1) === 1 && !empty($m5['durable'])
   && q1($db, "SELECT status FROM payment WHERE id=$c1")['status'] === 'UNPAID' && efek($db) === [0, 0, 0, 0],
   json_encode($m5));

// H. Invarian akhir tepat-sekali: tidak ada applied, tidak ada kredit, antrean operator utuh.
ck('H1 invarian akhir: applied=0, saldo=7000, efek 0/0/0/0, 2 UNPAID kandidat awal tetap UNPAID',
   qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE applied_at IS NOT NULL") === 0
   && saldo($db) === 7000 && efek($db) === [0, 0, 0, 0]
   && qn($db, "SELECT COUNT(*) n FROM payment WHERE id IN ($t1,$t2) AND status='UNPAID'") === 2);
echo "antrean_operator=" . qn($db, "SELECT COUNT(*) n FROM paylist_log WHERE applied_at IS NULL AND match_status='ambiguous'")
   . " log_total=" . qn($db, "SELECT COUNT(*) n FROM paylist_log") . "\n";
echo "TOTAL AUDIT99 PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
