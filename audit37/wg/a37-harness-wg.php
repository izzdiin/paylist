<?php
// Harness Audit37 warganet staging (PR #8 7641861227): P0 klaim spent
// atomik + pelepasan manual terautentikasi, P1 stub efek eksternal,
// P2 scan sidik. Container: docker exec warganet-staging php
// /tmp/a37-harness-wg.php <mode>. Fixture pelanggan 999999910..901,
// prefix A37, router A37-FAKE. Log 918/919/920 tidak disentuh.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_apply.php';
require_once '/var/www/html/paylist/paylist_match.php';
require_once '/var/www/html/paylist/effect_outbox.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($label, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS $label\n"; } else { $fail++; echo "FAIL $label\n"; } }
function q1($db, $sql) { $r = $db->query($sql); return $r ? $r->fetch_assoc() : null; }
function qn($db, $sql) { $r = $db->query($sql); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($base, $kode) { $b = (int)ceil((float)$base); return $b + (int)ceil($b * 0.007) + (int)$kode; }
$PELS = [999999910,999999909,999999908,999999907,999999906,999999905,999999904,999999903,999999902,999999901];
function pelSingkat($db, $pel) { $s = q1($db, "SELECT status_pembayaran,masa_aktif,poin FROM pelanggan WHERE id_pelanggan=$pel"); return $s ? ($s['status_pembayaran'].'/'.$s['masa_aktif'].'/'.$s['poin']) : 'TIDAK-ADA'; }
function logRow($db, $id) { return q1($db, "SELECT * FROM paylist_log WHERE id=".(int)$id); }
function mkPel($db, $pel) {
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A37 Test','A37-Profile','a37-test@example.invalid','6280000000000','a37-".substr((string)$pel,-3)."',100000,CURDATE(),'A37-fixture-tidak-dipakai',0,'UNPAID',0,'A37-FAKE','0')");
}
function cleanAll($db) {
    global $PELS;
    $ids = [];
    $r = $db->query("SELECT id FROM paylist_log WHERE dedupe_key LIKE 'A37-%'");
    if ($r) while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    $db->query("DELETE FROM paylist_spent_claims WHERE idtrx LIKE 'A37-%' OR account='a37-akun-lain'");
    $db->query("DELETE FROM paylist_manual_releases WHERE evidence_key LIKE '%a37%' OR bound_by LIKE 'a37%'");
    if ($ids) {
        $il = implode(',', $ids);
        foreach (['paylist_effect_failed_log','paylist_effect_outbox','paylist_receipt_claims','paylist_evidence_watch','paylist_evidence_bindings','paylist_spent_claims','paylist_manual_releases'] as $t) {
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
        }
    }
    $db->query("DELETE FROM report WHERE target='6280000000000'");
    // Baris yatim fixture (log pemenang sengaja dihapus skenario retensi):
    $db->query("DELETE FROM paylist_effect_outbox WHERE payload LIKE '%A37%' OR payload LIKE '%6280000000000%'");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE router LIKE 'A37-%'");
    $db->query("DELETE FROM pemasukan WHERE idtrx LIKE 'A37-%'");
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A37-%'");
    $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A37-%'");
    $db->query("DELETE FROM paylist_mikrotik_provisioning WHERE id_pelanggan IN (".implode(',', $PELS).")");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan IN (".implode(',', $PELS).")");
    $db->query("DELETE FROM router WHERE router LIKE 'A37-%'");
    $db->query("DELETE FROM users WHERE username='a37-admin'");
}
// payment + log; opts: pkg,title,text,notif_time,recvSql,status
function mkFix($db, $pel, $suf, $base, $kode, $o = []) {
    $amount = expNom($base, $kode);
    $db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu) VALUES ('A37-$suf','$pel','A37 Test','A37-Profile',$base,'UNPAID',$kode,NOW())");
    $payId = (int)$db->insert_id;
    $pkg = $db->real_escape_string($o['pkg'] ?? 'com.gopay.merchant');
    $title = $db->real_escape_string($o['title'] ?? 'GoPay Merchant');
    $text = $db->real_escape_string($o['text'] ?? ('Rp'.number_format($amount,0,',','.').' di Intermedia Network Solution.'));
    $nt = $db->real_escape_string($o['notif_time'] ?? '2026-12-12 10:00:00');
    $recv = $o['recvSql'] ?? 'DEFAULT';
    $status = $o['status'] ?? 'logged';
    $mpel = $status === 'matched' ? (string)$pel : 'NULL';
    $mpay = $status === 'matched' ? (string)$payId : 'NULL';
    $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,matched_id_pelanggan,matched_id_payment,payload_json) VALUES ('A37','$pkg',$amount,'$title','$text','$nt',$recv,'A37-LOG$suf','$status',$mpel,$mpay,'{}')");
    $logId = (int)$db->insert_id;
    echo "fixture $suf pel=$pel payment=$payId log=$logId amount=$amount\n";
    return [$payId, $logId, $amount];
}
function forceMatched($db, $logId, $pel, $payId) {
    $db->query("UPDATE paylist_log SET match_status='matched', matched_id_pelanggan=$pel, matched_id_payment=$payId WHERE id=$logId");
}
function hasil($mode) { global $pass, $fail; echo "HASIL $mode: $pass PASS, $fail FAIL\n"; exit($fail ? 1 : 0); }
$mode = $argv[1] ?? 'state';

if ($mode === 'state') {
    echo "P997=".pelSingkat($db,999999997)." log918/919/920=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")." outbox=".qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox")." prov=".qn($db,"SELECT COUNT(*) n FROM paylist_mikrotik_provisioning")."\n";
    echo "klaim_spent=".qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims")." rilis_manual=".qn($db,"SELECT COUNT(*) n FROM paylist_manual_releases")."\n";
    exit(0);
}
if ($mode === 'setup') {
    cleanAll($db);
    $db->query("INSERT INTO router (router,host,user,password) VALUES ('A37-FAKE','127.0.0.1','a37','a37')");
    foreach ($PELS as $p) mkPel($db, $p);
    ck('setup log 918/919/920 logged=3', qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'") === 3);
    ck('setup tabel klaim ada', qn($db,"SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('paylist_spent_claims','paylist_spent_amount_locks','paylist_manual_releases')") === 3);
    hasil('SETUP');
}
if ($mode === 'p0-race-prep') {
    // (1) dua log beda dedupe, sidik sama, dua invoice nominal sama,
    // keduanya matched sebelum commit (balapan apply di drive).
    [$pay1,$log1,$amt] = mkFix($db,$PELS[0],'RACE1',910000,111,['status'=>'matched']);
    [$pay2,$log2] = mkFix($db,$PELS[1],'RACE2',910000,111,['status'=>'matched','notif_time'=>'2026-12-12 10:00:05']);
    echo "RACE-LOG1=$log1 RACE-LOG2=$log2 RACE-PAY1=$pay1 RACE-PAY2=$pay2 RACE-AMOUNT=$amt\n";
    hasil('P0-RACE-PREP');
}
if ($mode === 'p0-race-check') {
    $log1=(int)$argv[2]; $log2=(int)$argv[3];
    $a1=logRow($db,$log1); $a2=logRow($db,$log2);
    $applied = (!empty($a1['applied_at'])?1:0)+(!empty($a2['applied_at'])?1:0);
    ck('race tepat satu log ter-apply', $applied === 1);
    ck('race tepat satu payment PAID', qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A37-RACE%' AND status='PAID'") === 1);
    ck('race pemasukan tepat 1', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A37-RACE%'") === 1);
    ck('race klaim spent tepat 1 (noref)', qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE idtrx LIKE 'A37-RACE%' AND identity_key='noref'") === 1);
    $loser = !empty($a1['applied_at']) ? $a2 : $a1;
    ck('race loser belum ter-apply + catatan klaim spent', empty($loser['applied_at']) && strpos((string)$loser['apply_note'],'klaim spent') !== false);
    $masa = (int)q1($db,"SELECT COALESCE(SUM(masa_aktif),0) n FROM pelanggan WHERE id_pelanggan IN ({$PELS[0]},{$PELS[1]})")['n'];
    ck('race masa aktif total tepat 30 (sekali)', $masa === 30);
    ck('race outbox hanya milik pemenang', qn($db,"SELECT COUNT(DISTINCT log_id) n FROM paylist_effect_outbox WHERE log_id IN ($log1,$log2)") === 1);
    hasil('P0-RACE-CHECK');
}
if ($mode === 'p0-variants') {
    // (2) judul/teks berubah + (3) referensi muncul/hilang/berbeda/sama
    [$pay1,$log1,$amt] = mkFix($db,$PELS[2],'VAR1',920000,112,['status'=>'matched']);
    $r = paylist_apply_payment($db,$log1);
    ck('var settle pertama applied', !empty($r['applied']));
    [$pay2,$log2] = mkFix($db,$PELS[3],'VAR2',920000,112,['title'=>'Judul Berubah Total','text'=>'Teks lain sama sekali Rp920.112 masuk.','notif_time'=>'2026-12-12 11:00:00']);
    $m = paylist_match_notification($db,$log2);
    ck('var judul/teks berubah matcher menahan a37', $m['status']==='logged' && ($m['via']??'')==='a37-spent-claim');
    forceMatched($db,$log2,$PELS[3],$pay2);
    $r2 = paylist_apply_payment($db,$log2);
    ck('var judul/teks berubah apply ditolak klaim spent', empty($r2['applied']) && strpos($r2['note'],'klaim spent')!==false);
    ck('var invoice2 tetap UNPAID pemasukan tetap 1', q1($db,"SELECT status FROM payment WHERE id=$pay2")['status']==='UNPAID' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A37-VAR%'")===1);
    // referensi muncul belakangan (Shopee) sesudah klaim noref
    [$pay3,$log3] = mkFix($db,$PELS[3],'VAR3',920000,112,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685500777 sebesar Rp920.112','notif_time'=>'2026-12-12 11:05:00']);
    $m3 = paylist_match_notification($db,$log3);
    ck('var referensi muncul matcher menahan', $m3['status']==='logged' && !empty($m3['suspected']));
    forceMatched($db,$log3,$PELS[3],$pay3);
    $r3 = paylist_apply_payment($db,$log3);
    ck('var referensi muncul apply ditolak', empty($r3['applied']));
    // referensi hilang: settle bereferensi, replay tanpa referensi
    [$pay4,$log4,$amt4] = mkFix($db,$PELS[4],'VAR4',930000,113,['status'=>'matched','pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685500888']);
    $r4 = paylist_apply_payment($db,$log4);
    ck('var settle bereferensi applied', !empty($r4['applied']));
    [$pay5,$log5] = mkFix($db,$PELS[5],'VAR5',930000,113,['notif_time'=>'2026-12-12 11:10:00']);
    $m5 = paylist_match_notification($db,$log5);
    ck('var referensi hilang matcher menahan a37', $m5['status']==='logged' && ($m5['via']??'')==='a37-spent-claim');
    forceMatched($db,$log5,$PELS[5],$pay5);
    ck('var referensi hilang apply ditolak', empty(paylist_apply_payment($db,$log5)['applied']));
    $db->query("UPDATE payment SET status='CANCELLED' WHERE id=$pay5"); // fixture: singkirkan kandidat VAR5 agar VAR6 kandidat tunggal
    // dua referensi BERBEDA = terbukti dua pembayaran
    [$pay6,$log6] = mkFix($db,$PELS[5],'VAR6',930000,113,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685500999','notif_time'=>'2026-12-12 11:15:00']);
    $m6 = paylist_match_notification($db,$log6);
    ck('var referensi berbeda matcher matched', $m6['status']==='matched');
    $r6 = paylist_apply_payment($db,$log6);
    ck('var referensi berbeda apply lunas', !empty($r6['applied']));
    ck('var klaim ref tepat 2 untuk nominal itu', qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt4 AND identity_key LIKE 'ref:%'")===2);
    // referensi SAMA replay
    [$pay7,$log7] = mkFix($db,$PELS[5],'VAR7',930000,113,['pkg'=>'id.co.shopeepay.merchant','title'=>'ShopeePay Merchant','text'=>'Pembayaran diterima transaksi 1021571685500888','notif_time'=>'2026-12-12 11:20:00']);
    $m7 = paylist_match_notification($db,$log7);
    ck('var referensi sama replay tertahan', $m7['status']==='logged' && !empty($m7['spent']));
    ck('var pemasukan VAR tepat 3 (VAR1,VAR4,VAR6)', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A37-VAR%'")===3);
    hasil('P0-VARIANTS');
}
if ($mode === 'p0-retention') {
    // (4) log ter-apply dihapus / dibalik — klaim tetap menahan
    [$pay1,$log1,$amt] = mkFix($db,$PELS[6],'RET1',940000,114,['status'=>'matched']);
    ck('ret settle applied', !empty(paylist_apply_payment($db,$log1)['applied']));
    $db->query("DELETE FROM paylist_log WHERE id=$log1");
    ck('ret log pemenang terhapus, klaim tetap 1', qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE amount=$amt")===1);
    [$pay2,$log2] = mkFix($db,$PELS[7],'RET2',940000,114,['notif_time'=>'2026-12-12 12:00:00']);
    $m = paylist_match_notification($db,$log2);
    ck('ret replay sesudah log dihapus tertahan a37', $m['status']==='logged' && ($m['via']??'')==='a37-spent-claim');
    forceMatched($db,$log2,$PELS[7],$pay2);
    ck('ret replay apply ditolak', empty(paylist_apply_payment($db,$log2)['applied']));
    // dibalik: applied_at dikosongkan + status logged
    [$pay3,$log3,$amt3] = mkFix($db,$PELS[6],'RET3',950000,115,['status'=>'matched']);
    ck('ret settle2 applied', !empty(paylist_apply_payment($db,$log3)['applied']));
    $db->query("UPDATE paylist_log SET applied_at=NULL, match_status='logged', matched_id_pelanggan=NULL, matched_id_payment=NULL WHERE id=$log3");
    [$pay4,$log4] = mkFix($db,$PELS[7],'RET4',950000,115,['notif_time'=>'2026-12-12 12:05:00']);
    $m4 = paylist_match_notification($db,$log4);
    ck('ret replay sesudah log dibalik tertahan', $m4['status']==='logged' && !empty($m4['suspected']));
    forceMatched($db,$log4,$PELS[7],$pay4);
    ck('ret replay2 apply ditolak', empty(paylist_apply_payment($db,$log4)['applied']));
    ck('ret pemasukan tepat 2', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A37-RET%'")===2);
    hasil('P0-RETENTION');
}
if ($mode === 'p0-namespace') {
    // (5) namespace antar-akun
    $amt = expNom(960000,116);
    $db->query("INSERT INTO paylist_spent_claims (account,amount,identity_key,receipt_ref,fingerprint_hash,log_id,payment_id,idtrx) VALUES ('a37-akun-lain',$amt,'noref',NULL,'".str_repeat('a',64)."',999999999,NULL,'A37-LAIN')");
    [$pay1,$log1] = mkFix($db,$PELS[8],'NS1',960000,116,['status'=>'matched']);
    $r = paylist_apply_payment($db,$log1);
    ck('ns klaim akun lain tidak menahan akun ini', !empty($r['applied']));
    ck('ns konflik akun lain terdeteksi di namespace-nya', paylist_spent_claim_conflict($db,$amt,null,123456,'a37-akun-lain') === 999999999);
    ck('ns klaim dua akun berdampingan', qn($db,"SELECT COUNT(DISTINCT account) n FROM paylist_spent_claims WHERE amount=$amt")===2);
    [$pay2,$log2] = mkFix($db,$PELS[9],'NS2',960000,116,['notif_time'=>'2026-12-12 12:10:00']);
    $m = paylist_match_notification($db,$log2);
    ck('ns replay akun sama tetap tertahan', $m['status']==='logged' && (!empty($m['suspected']) || !empty($m['spent'])));
    hasil('P0-NAMESPACE');
}
if ($mode === 'p0-legit') {
    // (6) pembayaran asli identik di dalam & di luar 72 jam
    // di dalam jendela: settle lalu legit kedua 1 jam kemudian
    [$pay1,$log1,$amt] = mkFix($db,$PELS[0],'LEG1',970000,117,['status'=>'matched','recvSql'=>"(NOW() - INTERVAL 1 HOUR)"]);
    ck('leg-dalam settle1 applied', !empty(paylist_apply_payment($db,$log1)['applied']));
    [$pay2,$log2] = mkFix($db,$PELS[0],'LEG2',970000,117,['notif_time'=>'2026-12-12 13:00:00']);
    $m = paylist_match_notification($db,$log2);
    ck('leg-dalam legit kedua tertahan (bukti terjaga, tidak hilang)', $m['status']==='logged' && logRow($db,$log2) !== null);
    // Di dalam 72 jam baris bertanda spent: jalan pulihnya resolve
    // tertaut berbukti (ikatan pelepasan A37 dibuat di transaksi resolve).
    $rel = paylist_resolve_spent($db,$log2,'a37-operator','BUKTI-A37-LEG-DALAM-001',$pay2,'gopay');
    ck('leg-dalam resolve berbukti lunas', !empty($rel['ok']) && !empty($rel['applied']));
    ck('leg-dalam pemasukan 2, payment2 PAID', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A37-LEG%'")===2 && q1($db,"SELECT status FROM payment WHERE id=$pay2")['status']==='PAID');
    $rr = paylist_rematch_log($db,$log2,'a37-operator');
    ck('leg-dalam rematch sesudah lunas tidak ganda', empty($rr['applied']) && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A37-LEG%'")===2);
    // di luar jendela: pemenang 200 jam lalu
    [$pay3,$log3,$amt3] = mkFix($db,$PELS[1],'LEG3',980000,118,['status'=>'matched','recvSql'=>"(NOW() - INTERVAL 200 HOUR)",'notif_time'=>'2026-12-04 10:00:00']);
    ck('leg-luar settle1 applied', !empty(paylist_apply_payment($db,$log3)['applied']));
    [$pay4,$log4] = mkFix($db,$PELS[1],'LEG4',980000,118,['notif_time'=>'2026-12-12 13:05:00']);
    $m4 = paylist_match_notification($db,$log4);
    ck('leg-luar legit kedua tertahan dugaan', $m4['status']==='logged' && !empty($m4['suspected']));
    $rel4 = paylist_manual_release($db,$log4,'a37-operator','BUKTI-A37-LEG-LUAR-002',$pay4,'gopay');
    ck('leg-luar lepas manual lunas', !empty($rel4['ok']) && !empty($rel4['applied']));
    ck('leg-luar pemasukan LEG3+LEG4 = 2', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('A37-LEG3','A37-LEG4')")===2);
    // bukti yang sama dipakai ulang untuk log ketiga -> ditolak
    [$pay5,$log5] = mkFix($db,$PELS[1],'LEG5',980000,118,['notif_time'=>'2026-12-12 13:10:00']);
    paylist_match_notification($db,$log5);
    $rel5 = paylist_manual_release($db,$log5,'a37-operator','BUKTI-A37-LEG-LUAR-002',$pay5,'gopay');
    ck('leg bukti pakai-ulang ditolak', empty($rel5['applied']) && q1($db,"SELECT status FROM payment WHERE id=$pay5")['status']==='UNPAID');
    ck('leg klaim manual tepat 2', qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE identity_key LIKE 'manual:%' AND idtrx LIKE 'A37-LEG%'")===2);
    hasil('P0-LEGIT');
}
if ($mode === 'p0-manual-prep') {
    // (7) fixture tertahan + admin staging sungguhan untuk login HTTP
    [$pay1,$log1,$amt] = mkFix($db,$PELS[2],'MAN1',990000,119,['status'=>'matched','recvSql'=>"(NOW() - INTERVAL 200 HOUR)",'notif_time'=>'2026-12-04 09:00:00']);
    ck('man settle1 applied', !empty(paylist_apply_payment($db,$log1)['applied']));
    [$pay2,$log2] = mkFix($db,$PELS[2],'MAN2',990000,119,['notif_time'=>'2026-12-12 14:00:00']);
    $m = paylist_match_notification($db,$log2);
    ck('man log kedua tertahan dugaan', $m['status']==='logged' && !empty($m['suspected']));
    [$pay3,$log3] = mkFix($db,$PELS[2],'MAN3',990000,119,['notif_time'=>'2026-12-12 14:05:00']);
    paylist_match_notification($db,$log3);
    $hash = password_hash('A37-Admin-Staging-2026!', PASSWORD_DEFAULT);
    $db->query("DELETE FROM users WHERE username='a37-admin'");
    $st = $db->prepare("INSERT INTO users (fullName,username,password,email,role,saldo,service) VALUES ('A37 Admin Staging','a37-admin',?,'a37-admin@example.invalid','administrator',0,'free')");
    $st->bind_param('s',$hash); $st->execute(); $st->close();
    echo "MAN-LOG2=$log2 MAN-PAY2=$pay2 MAN-LOG3=$log3 MAN-PAY3=$pay3 MAN-AMOUNT=$amt\n";
    hasil('P0-MANUAL-PREP');
}
if ($mode === 'p0-manual-check') {
    $log2=(int)$argv[2]; $pay2=(int)$argv[3];
    $row=logRow($db,$log2);
    ck('man-http log ter-apply', !empty($row['applied_at']));
    ck('man-http payment PAID pemasukan tepat 1 untuk MAN2', q1($db,"SELECT status FROM payment WHERE id=$pay2")['status']==='PAID' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='A37-MAN2'")===1);
    $rel=q1($db,"SELECT * FROM paylist_manual_releases WHERE log_id=$log2");
    ck('man-http ikatan rilis terkonsumsi ke ledger A37-MAN2', $rel && $rel['consumed_at']!==null && $rel['idtrx']==='A37-MAN2');
    ck('man-http aktor tercatat a37-admin', $rel && $rel['bound_by']==='a37-admin');
    ck('man-http bukti tercatat di ikatan', $rel && strpos($rel['evidence_key'],'buktia37manualhttp')!==false);
    ck('man-http apply_note memuat lepas-manual+bukti+aktor', strpos((string)$row['apply_note'],'lepas-manual-a37')!==false && strpos((string)$row['apply_note'],'BUKTI-A37-MANUAL-HTTP-003')!==false && strpos((string)$row['apply_note'],'a37-admin')!==false);
    ck('man-http klaim spent manual ada', qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE log_id=$log2 AND identity_key LIKE 'manual:%'")===1);
    ck('man-http evidence binding ada', qn($db,"SELECT COUNT(*) n FROM paylist_evidence_bindings WHERE log_id=$log2 AND bound_by='a37-admin'")===1);
    hasil('P0-MANUAL-CHECK');
}
if ($mode === 'p2-scan') {
    // P2: pertumbuhan scan sidik tanpa indeks vs berindeks (sintetis)
    $db->query("DROP TABLE IF EXISTS a37_scan_synth");
    $db->query("CREATE TABLE a37_scan_synth (id BIGINT AUTO_INCREMENT PRIMARY KEY, amount BIGINT, match_status VARCHAR(16), applied_at TIMESTAMP NULL, raw_title VARCHAR(500), raw_text VARCHAR(500)) ENGINE=InnoDB");
    $target = 424242424;
    foreach ([10000,100000,300000] as $total) {
        $cur = qn($db,"SELECT COUNT(*) n FROM a37_scan_synth");
        $need = $total - $cur;
        if ($need > 0) {
            // isi massal: amount acak semu dari id
            $db->query("INSERT INTO a37_scan_synth (amount,match_status,applied_at,raw_title,raw_text)
              SELECT 100000 + MOD(n*7919, 900000), 'matched', NOW(), 'GoPay Merchant', CONCAT('Rp',n,' di Intermedia Network Solution.')
              FROM (SELECT a.n + b.n*1000 + 1 AS n FROM
                (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a,
                (SELECT 0 n UNION SELECT 10 UNION SELECT 20 UNION SELECT 30 UNION SELECT 40 UNION SELECT 50 UNION SELECT 60 UNION SELECT 70 UNION SELECT 80 UNION SELECT 90) b) t
              LIMIT $need");
            // LIMIT di atas maks 100; ulangi bila perlu
            while (qn($db,"SELECT COUNT(*) n FROM a37_scan_synth") < $total) {
                $db->query("INSERT INTO a37_scan_synth (amount,match_status,applied_at,raw_title,raw_text) SELECT amount+1,match_status,applied_at,raw_title,raw_text FROM a37_scan_synth LIMIT ".min(50000,$total-qn($db,"SELECT COUNT(*) n FROM a37_scan_synth")));
            }
        }
        $db->query("INSERT INTO a37_scan_synth (amount,match_status,applied_at,raw_title,raw_text) VALUES ($target,'matched',NOW(),'GoPay Merchant','target')");
        $sql = "SELECT id FROM a37_scan_synth WHERE amount=$target AND match_status='matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1";
        $ex = q1($db,"EXPLAIN $sql");
        $t0=microtime(true); for($i=0;$i<5;$i++) $db->query($sql)->fetch_assoc(); $ms=(microtime(true)-$t0)*1000/5;
        echo "SCAN total~$total tanpa-indeks type=".($ex['type']??'?')." key=".($ex['key']??'NULL')." rows=".($ex['rows']??'?')." avg_ms=".round($ms,2)."\n";
        $db->query("DELETE FROM a37_scan_synth WHERE amount=$target");
    }
    $db->query("ALTER TABLE a37_scan_synth ADD INDEX idx_scan (amount,match_status,applied_at)");
    $db->query("INSERT INTO a37_scan_synth (amount,match_status,applied_at,raw_title,raw_text) VALUES ($target,'matched',NOW(),'GoPay Merchant','target')");
    $sql = "SELECT id FROM a37_scan_synth WHERE amount=$target AND match_status='matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1";
    $ex = q1($db,"EXPLAIN $sql");
    $t0=microtime(true); for($i=0;$i<20;$i++) $db->query($sql)->fetch_assoc(); $ms=(microtime(true)-$t0)*1000/20;
    echo "SCAN total~300000 berindeks type=".($ex['type']??'?')." key=".($ex['key']??'NULL')." rows=".($ex['rows']??'?')." avg_ms=".round($ms,3)."\n";
    ck('p2 EXPLAIN berindeks memakai idx_scan', ($ex['key']??'')==='idx_scan');
    $ex2 = q1($db,"EXPLAIN SELECT id FROM paylist_log WHERE amount=123456 AND match_status='matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1");
    echo "SCAN paylist_log-live type=".($ex2['type']??'?')." key=".($ex2['key']??'NULL')." rows=".($ex2['rows']??'?')." total_log=".qn($db,"SELECT COUNT(*) n FROM paylist_log")."\n";
    ck('p2 paylist_log live memakai idx_a37', ($ex2['key']??'')==='idx_a37_amount_status_applied');
    $ex3 = q1($db,"EXPLAIN SELECT log_id FROM paylist_spent_claims WHERE account='warganet' AND amount=123456");
    echo "SCAN klaim-spent type=".($ex3['type']??'?')." key=".($ex3['key']??'NULL')." rows=".($ex3['rows']??'?')."\n";
    ck('p2 klaim spent lookup PK', ($ex3['key']??'')==='PRIMARY');
    $db->query("DROP TABLE IF EXISTS a37_scan_synth");
    hasil('P2-SCAN');
}
if ($mode === 'ext-wa-prep') {
    $suf=$argv[2]??'WA1'; $base=(int)($argv[3]??1000000);
    [$pay1,$log1,$amt]=mkFix($db,$PELS[3],'EXT'.$suf,$base,121,['status'=>'matched']);
    ck('ext-wa apply', !empty(paylist_apply_payment($db,$log1)['applied']));
    $db->query("DELETE FROM paylist_effect_outbox WHERE log_id=$log1 AND kind='mikrotik'");
    $wa=q1($db,"SELECT id,status FROM paylist_effect_outbox WHERE log_id=$log1 AND kind='wa'");
    ck('ext-wa outbox WA pending', $wa && $wa['status']==='pending');
    echo "EXT-LOG=$log1 EXT-WA=".($wa['id']??0)." EXT-PAY=$pay1\n";
    hasil('EXT-WA-PREP');
}
if ($mode === 'ext-mt-prep') {
    $suf=$argv[2]??'MT1'; $base=(int)($argv[3]??1010000);
    [$pay1,$log1,$amt]=mkFix($db,$PELS[4],'EXT'.$suf,$base,122,['status'=>'matched']);
    ck('ext-mt apply', !empty(paylist_apply_payment($db,$log1)['applied']));
    $db->query("DELETE FROM paylist_effect_outbox WHERE log_id=$log1 AND kind='wa'");
    $mt=q1($db,"SELECT id,status FROM paylist_effect_outbox WHERE log_id=$log1 AND kind='mikrotik'");
    $pv=q1($db,"SELECT id,status FROM paylist_mikrotik_provisioning WHERE log_id=$log1");
    ck('ext-mt outbox MT pending + prov pending', $mt && $mt['status']==='pending' && $pv && $pv['status']==='pending');
    echo "EXT-LOG=$log1 EXT-MT=".($mt['id']??0)." EXT-PROV=".($pv['id']??0)." EXT-PEL={$PELS[4]}\n";
    hasil('EXT-MT-PREP');
}
if ($mode === 'ext-check') {
    // ext-check <outboxId> <statusHarap>
    $oid=(int)$argv[2]; $want=$argv[3]??'sent';
    $row=q1($db,"SELECT id,log_id,kind,status,attempts,message_id,last_error FROM paylist_effect_outbox WHERE id=$oid");
    echo "outbox ".json_encode($row)."\n";
    ck("ext outbox $oid status=$want", $row && $row['status']===$want);
    hasil('EXT-CHECK');
}
if ($mode === 'backlog-prep') {
    $n=(int)($argv[2]??12);
    for($i=1;$i<=$n;$i++){
        $db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,dedupe_key,match_status,payload_json) VALUES ('A37','com.gopay.merchant',NULL,'A37 backlog','fixture','A37-BL-$i','logged','{}')");
        $lid=(int)$db->insert_id;
        $payload=json_encode(['phone'=>'6280000000000','message'=>'A37 backlog fixture '.$i]);
        $st=$db->prepare("INSERT INTO paylist_effect_outbox (log_id,kind,payload,status) VALUES (?,'wa',?,'pending')");
        $st->bind_param('is',$lid,$payload); $st->execute(); $st->close();
    }
    ck("backlog $n baris WA pending", qn($db,"SELECT COUNT(*) n FROM paylist_effect_outbox o JOIN paylist_log l ON l.id=o.log_id WHERE l.dedupe_key LIKE 'A37-BL-%' AND o.status='pending'")===$n);
    hasil('BACKLOG-PREP');
}
if ($mode === 'backlog-state') {
    $r=$db->query("SELECT o.status,COUNT(*) n FROM paylist_effect_outbox o JOIN paylist_log l ON l.id=o.log_id WHERE l.dedupe_key LIKE 'A37-BL-%' GROUP BY o.status");
    $parts=[]; while($row=$r->fetch_assoc()) $parts[]=$row['status'].'='.$row['n'];
    $hb=q1($db,"SELECT last_flush_at,TIMESTAMPDIFF(SECOND,last_flush_at,NOW()) umur FROM paylist_effect_worker_heartbeat WHERE kind='effect'");
    echo "BACKLOG ".implode(' ',$parts)." heartbeat=".($hb['last_flush_at']??'-')." umur=".($hb['umur']??'-')."s\n";
    exit(0);
}
if ($mode === 'clear-backoff') {
    $oid=(int)($argv[2]??0);
    $db->query("UPDATE paylist_effect_outbox SET next_attempt_at=NULL WHERE id=$oid");
    echo "backoff dipangkas outbox=$oid\n"; exit(0);
}
if ($mode === 'cleanup') {
    cleanAll($db);
    ck('cleanup fixture payment 0', qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A37-%'")===0);
    ck('cleanup fixture log 0', qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key LIKE 'A37-%'")===0);
    ck('cleanup fixture pemasukan 0', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx LIKE 'A37-%'")===0);
    ck('cleanup klaim fixture 0', qn($db,"SELECT COUNT(*) n FROM paylist_spent_claims WHERE idtrx LIKE 'A37-%'")===0);
    ck('cleanup rilis fixture 0', qn($db,"SELECT COUNT(*) n FROM paylist_manual_releases WHERE bound_by LIKE 'a37%'")===0);
    ck('cleanup admin fixture 0', qn($db,"SELECT COUNT(*) n FROM users WHERE username='a37-admin'")===0);
    ck('cleanup P997 ISOLIR/0/0', pelSingkat($db,999999997)==='ISOLIR/0/0');
    ck('cleanup log 918/919/920 logged=3', qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged'")===3);
    hasil('CLEANUP');
}
echo "mode tidak dikenal: $mode\n"; exit(2);
