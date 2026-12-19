<?php
// Harness Audit54 deV2 staging saja — matcher PENDING + klaim atomik
// lintas kanal. Fixture sintetis prefix A54, pelanggan 99999985x,
// tanpa kontak, router A54-NONE (tidak ada baris router): apply tidak
// mengantre WA/email/MikroTik, harness tidak pernah flush antrean lama.
// Kanal callback disimulasikan sebagai klaim atomik yang sama persis
// predikatnya dengan apply (UPDATE proforma ... status IN
// ('UNPAID','PENDING') + pemasukan idtrx sama + masa +30 dalam satu
// transaksi) karena deV2 tidak punya handler callback Midtrans hidup
// dan callback Tripay-nya legacy mati (DB bs/tabel trx) — lihat bukti.
// 918/919/920 tidak disentuh.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_apply.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
function ck($label, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS $label\n"; } else { $fail++; echo "FAIL $label\n"; } }
function q1($db, $sql) { $r = $db->query($sql); return $r ? $r->fetch_assoc() : null; }
function qn($db, $sql) { $r = $db->query($sql); return $r ? (int)$r->fetch_assoc()['n'] : -1; }
function expNom($base, $kode) { $b = (int)ceil((float)$base); return $b + (int)ceil($b * 0.007) + (int)$kode; }
function pel($db, $id) { return q1($db, "SELECT status_pembayaran,masa_aktif,poin FROM pelanggan WHERE id_pelanggan=$id"); }
function prof($db, $id) { return q1($db, "SELECT status,kode_unik,total_tagihan FROM proforma WHERE id=$id"); }
function logr($db, $id) { return q1($db, "SELECT match_status,matched_id_proforma,applied_at,apply_note,spent_of_log_id FROM qris_notif_log WHERE id=$id"); }
function outboxN($db) { return qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") + qn($db, "SELECT COUNT(*) n FROM qris_alert_outbox"); }
function log918($db) { return qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL"); }

function mkPel($db, $id) {
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A54 Test','A54-Profile','','','a54-" . substr((string)$id,-3) . "',100000,CURDATE(),'A54-fixture-tidak-dipakai',0,'UNPAID',0,'A54-NONE','0',NULL)");
}
function mkProf($db, $pel, $suf, $base, $kode, $status) {
    $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A54-$suf'");
    $db->query("DELETE FROM payment WHERE idtrx='INV-A54-$suf'");
    $db->query("DELETE FROM proforma WHERE idtrx='PRO-A54-$suf'");
    $kodeSql = $kode === null ? 'NULL' : (int)$kode;
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A54-$suf','A54-NONE',$pel,'A54 Test','A54-Profile',$base,CURDATE(),$base,'$status',$kodeSql)");
    return (int)$db->insert_id;
}
function mkPaymentPending($db, $pel, $suf, $base) {
    $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A54 Test','INV-A54-$suf','A54-REF-$suf','PENDING','$pel','A54-Profile',$base,NOW(),'Midtrans')");
}
function mkLog($db, $suf, $amount) {
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A54-LOG$suf'");
    $text = $db->real_escape_string('Rp ' . number_format($amount,0,',','.') . ' di Intermedia Network Solution. A54' . $suf);
    $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A54','com.gojek.gopaymerchant',$amount,'Pembayaran QRIS statis diterima','$text','2026-12-14 08:10:00','A54-LOG$suf','logged','{}')");
    return (int)$db->insert_id;
}
function clean($db, $sufs, $pels) {
    $ids = [];
    foreach ($sufs as $s) { $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key='A54-LOG$s'"); if ($r) while ($x=$r->fetch_assoc()) $ids[]=(int)$x['id']; }
    if ($ids) { $il = implode(',', $ids);
        foreach (['qris_spent_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
    }
    foreach ($sufs as $s) {
        $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A54-$s'");
        $db->query("DELETE FROM payment WHERE idtrx='INV-A54-$s'");
        $db->query("DELETE FROM proforma WHERE idtrx='PRO-A54-$s'");
        $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A54-LOG$s'");
    }
    foreach ($pels as $p) {
        $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan=$p");
        $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$p");
    }
}
// Simulasi klaim callback: predikat atomik sama dengan apply.
function callbackClaim($db, $profId, $pel, $suf, $base, $metode='Midtrans') {
    $db->begin_transaction();
    try {
        $u = $db->prepare("UPDATE proforma SET status='PAID', tanggal_bayar=NOW() WHERE id=? AND status IN ('UNPAID','PENDING')");
        $u->bind_param('i', $profId); $u->execute(); $aff = $u->affected_rows; $u->close();
        if ($aff !== 1) { $db->rollback(); return false; }
        $cek = qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-$suf'");
        if ($cek > 0) { $db->rollback(); return false; }
        $tag = number_format((float)$base,2,'.','');
        $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user,biaya_instalasi,diskon) VALUES ('INV-A54-$suf',$pel,'A54 Test','A54-Profile','$tag',CURDATE(),'$metode','admin','0','0')");
        $db->query("UPDATE pelanggan SET status_pembayaran='PAID', masa_aktif=COALESCE(masa_aktif,0)+30 WHERE id_pelanggan=$pel");
        $db->commit(); return true;
    } catch (Throwable $e) { try{$db->rollback();}catch(Throwable $x){} throw $e; }
}
function precheck($db, $amount, $label) {
    ck("$label prakondisi nominal bebas kandidat lama", count(qris_find_candidates($db,$amount))===0);
    ck("$label prakondisi tanpa klaim spent nominal", qris_spent_claim_lookup($db, qris_spent_account(), $amount)===null);
}

$mode = $argv[1] ?? 'main';

if ($mode === 'repro') {
    // Sebelum patch: PENDING berkode -> 0 kandidat, logged (insiden).
    // Sesudah patch: 1 kandidat. Hanya match, tanpa apply.
    $pelId = 999999859; mkPel($db,$pelId);
    $base=987050; $kode=241; $amt=expNom($base,$kode);
    precheck($db,$amt,'repro');
    $pid = mkProf($db,$pelId,'R0',$base,$kode,'PENDING'); mkPaymentPending($db,$pelId,'R0',$base);
    $lid = mkLog($db,'R0',$amt);
    $hits = qris_find_candidates($db,$amt);
    $m = qris_match_notification($db,$lid);
    echo "REPRO kandidat=".count($hits)." match=".json_encode($m)." log_status=".logr($db,$lid)['match_status']." proforma_status=".prof($db,$pid)['status']."\n";
    clean($db,['R0'],[$pelId]);
    echo "REPRO bersih proforma=".qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx='PRO-A54-R0'")." log918=".log918($db)."\n";
    exit(0);
}

if ($mode === 'race-qris' || $mode === 'race-callback') {
    [$lid,$pid,$pelId,$base] = [(int)$argv[2],(int)$argv[3],(int)$argv[4],(int)$argv[5]];
    for ($i=0;$i<600 && !file_exists('/tmp/a54-go');$i++) usleep(50000);
    $delayMs = (int)($argv[6] ?? 0); if ($delayMs>0) usleep($delayMs*1000);
    if ($mode==='race-qris') {
        $m = qris_match_notification($db,$lid);
        $a = ['applied'=>false];
        if (($m['status']??'')==='matched') { try { $a=qris_apply_payment($db,$lid); } catch(Throwable $e){ $a=['applied'=>false,'err'=>$e->getMessage()]; } }
        echo "RACE-QRIS match=".json_encode($m)." applied=".(!empty($a['applied'])?'1':'0')."\n";
    } else {
        $ok = callbackClaim($db,$pid,$pelId,'S4',$base,'Tripay');
        echo "RACE-CALLBACK klaim=".($ok?'menang':'kalah')."\n";
    }
    exit(0);
}

if ($mode === 'race-prep') {
    $pelId=999999854; mkPel($db,$pelId);
    $base=987400; $kode=244; $amt=expNom($base,$kode);
    precheck($db,$amt,'S4');
    $pid=mkProf($db,$pelId,'S4',$base,$kode,'PENDING'); mkPaymentPending($db,$pelId,'S4',$base);
    $lid=mkLog($db,'S4',$amt);
    echo "RACE-LOG=$lid RACE-PROF=$pid RACE-PEL=$pelId RACE-BASE=$base RACE-AMOUNT=$amt\n";
    echo "HASIL RACE-PREP: $pass PASS, $fail FAIL\n"; exit($fail?1:0);
}
if ($mode === 'race-check') {
    [$lid,$pid,$pelId] = [(int)$argv[2],(int)$argv[3],(int)$argv[4]];
    $p=pel($db,$pelId); $pr=prof($db,$pid); $lg=logr($db,$lid);
    echo "S4 akhir proforma={$pr['status']} pemasukan=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S4'")." masa={$p['masa_aktif']} log={$lg['match_status']} applied=".($lg['applied_at']?'ya':'tidak')." note={$lg['apply_note']}\n";
    ck('S4 konkuren proforma PAID', $pr['status']==='PAID');
    ck('S4 konkuren tepat satu pemasukan', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S4'")===1);
    ck('S4 konkuren masa tepat +30 sekali', (int)$p['masa_aktif']===30);
    ck('S4 konkuren log terlihat operator', in_array($lg['match_status'],['logged','ambiguous','matched'],true));
    clean($db,['S4'],[$pelId]);
    ck('S4 cleanup bersih', qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A54-S4'")===0);
    ck('S4 918/919/920 utuh', log918($db)===3);
    echo "HASIL RACE-CHECK: $pass PASS, $fail FAIL\n"; exit($fail?1:0);
}

// ---------- main ----------
$out0 = outboxN($db);
echo "STATE awal outbox+alert=$out0 log918=".log918($db)." spent_total=".qn($db,"SELECT COUNT(*) n FROM qris_spent_claims")."\n";
ck('awal 918/919/920 logged belum diterapkan', log918($db)===3);

// S1 reproduksi insiden: PENDING berkode + payment PENDING, QRIS settle sekali
$pel1=999999851; mkPel($db,$pel1); $base1=987100; $kode1=241; $amt1=expNom($base1,$kode1);
precheck($db,$amt1,'S1');
$pid1=mkProf($db,$pel1,'S1',$base1,$kode1,'PENDING'); mkPaymentPending($db,$pel1,'S1',$base1);
$lid1=mkLog($db,'S1',$amt1);
$m1=qris_match_notification($db,$lid1); echo "S1 match=".json_encode($m1)."\n";
ck('S1 PENDING berkode match', ($m1['status']??'')==='matched' && (int)($m1['proforma']??0)===$pid1);
$a1=qris_apply_payment($db,$lid1); echo "S1 apply applied=".(!empty($a1['applied'])?'1':'0')." steps=".implode(' | ',$a1['steps'])."\n";
ck('S1 apply settle', !empty($a1['applied']));
ck('S1 proforma PAID', prof($db,$pid1)['status']==='PAID');
$ins1=q1($db,"SELECT metode,tagihan FROM pemasukan WHERE idtrx='INV-A54-S1'");
ck('S1 pemasukan tepat satu QRIS nominal total tersimpan', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S1'")===1 && $ins1['metode']==='QRIS' && (float)$ins1['tagihan']===(float)$base1);
ck('S1 masa +30 sekali', (int)pel($db,$pel1)['masa_aktif']===30);
ck('S1 log applied', logr($db,$lid1)['applied_at']!==null);
$a1b=qris_apply_payment($db,$lid1);
ck('S1 apply ulang skip tanpa kredit kedua', empty($a1b['applied']) && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S1'")===1 && (int)pel($db,$pel1)['masa_aktif']===30);
ck('S1 nol enqueue outbox/alert', outboxN($db)===$out0);
clean($db,['S1'],[$pel1]);

// S2 callback menyusul sesudah QRIS
$pel2=999999852; mkPel($db,$pel2); $base2=987200; $kode2=242; $amt2=expNom($base2,$kode2);
precheck($db,$amt2,'S2');
$pid2=mkProf($db,$pel2,'S2',$base2,$kode2,'PENDING'); mkPaymentPending($db,$pel2,'S2',$base2);
$lid2=mkLog($db,'S2',$amt2);
$m2=qris_match_notification($db,$lid2); $a2=qris_apply_payment($db,$lid2);
ck('S2 QRIS dulu settle PENDING', ($m2['status']??'')==='matched' && !empty($a2['applied']));
$cb2=callbackClaim($db,$pid2,$pel2,'S2',$base2,'Midtrans');
ck('S2 callback menyusul kalah klaim', $cb2===false);
ck('S2 tepat satu pemasukan + masa 30', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S2'")===1 && (int)pel($db,$pel2)['masa_aktif']===30);
clean($db,['S2'],[$pel2]);

// S3 QRIS menyusul sesudah callback
$pel3=999999853; mkPel($db,$pel3); $base3=987300; $kode3=243; $amt3=expNom($base3,$kode3);
precheck($db,$amt3,'S3');
$pid3=mkProf($db,$pel3,'S3',$base3,$kode3,'PENDING'); mkPaymentPending($db,$pel3,'S3',$base3);
$cb3=callbackClaim($db,$pid3,$pel3,'S3',$base3,'Midtrans');
ck('S3 callback dulu menang klaim PENDING', $cb3===true && prof($db,$pid3)['status']==='PAID');
$lid3=mkLog($db,'S3',$amt3);
$m3=qris_match_notification($db,$lid3); echo "S3 match=".json_encode($m3)." note=".logr($db,$lid3)['apply_note']."\n";
ck('S3 QRIS menyusul tidak match PAID', ($m3['status']??'')==='logged' && (int)($m3['candidates']??-1)===0);
$a3=qris_apply_payment($db,$lid3);
ck('S3 apply skip', empty($a3['applied']));
ck('S3 tepat satu pemasukan callback + masa 30', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S3'")===1 && q1($db,"SELECT metode FROM pemasukan WHERE idtrx='INV-A54-S3'")['metode']==='Midtrans' && (int)pel($db,$pel3)['masa_aktif']===30);
ck('S3 log tetap logged terlihat operator', logr($db,$lid3)['match_status']==='logged' && logr($db,$lid3)['applied_at']===null);
clean($db,['S3'],[$pel3]);

// S5 ambigu UNPAID vs PENDING nominal sama -> ambiguous, lalu force-match ke PENDING
$pel5a=999999855; $pel5b=999999856; mkPel($db,$pel5a); mkPel($db,$pel5b);
$base5a=987500; $kode5a=245; $amt5=expNom($base5a,$kode5a);
$base5b=987400; $kode5b=$amt5-((int)ceil($base5b)+(int)ceil($base5b*0.007));
echo "S5 amt=$amt5 kode5b=$kode5b\n";
ck('S5 nominal kedua proforma sama', expNom($base5b,$kode5b)===$amt5);
precheck($db,$amt5,'S5');
$pid5a=mkProf($db,$pel5a,'S5A',$base5a,$kode5a,'UNPAID');
$pid5b=mkProf($db,$pel5b,'S5B',$base5b,$kode5b,'PENDING'); mkPaymentPending($db,$pel5b,'S5B',$base5b);
$lid5=mkLog($db,'S5',$amt5);
$m5=qris_match_notification($db,$lid5); echo "S5 match=".json_encode($m5)."\n";
ck('S5 ambigu 2 kandidat UNPAID+PENDING', ($m5['status']??'')==='ambiguous' && (int)($m5['candidates']??0)===2);
ck('S5 ambigu tanpa settlement', prof($db,$pid5a)['status']==='UNPAID' && prof($db,$pid5b)['status']==='PENDING' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A54-S5A','INV-A54-S5B')")===0 && (int)pel($db,$pel5a)['masa_aktif']===0 && (int)pel($db,$pel5b)['masa_aktif']===0);
$f5=qris_force_match($db,$lid5,'a54-harness','bukti a54 987654321098',$pid5b,'lainnya');
echo "S5 force=".json_encode(['ok'=>$f5['ok']??null,'applied'=>$f5['applied']??null,'note'=>$f5['note']??''])."\n";
ck('S5 force-match operator ke PENDING settle sekali', !empty($f5['applied']) && prof($db,$pid5b)['status']==='PAID' && prof($db,$pid5a)['status']==='UNPAID' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S5B'")===1 && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S5A'")===0);
clean($db,['S5','S5A','S5B'],[$pel5a,$pel5b]);

// S6 UNPAID normal tetap jalan
$pel6=999999857; mkPel($db,$pel6); $base6=987600; $kode6=246; $amt6=expNom($base6,$kode6);
precheck($db,$amt6,'S6');
$pid6=mkProf($db,$pel6,'S6',$base6,$kode6,'UNPAID');
$lid6=mkLog($db,'S6',$amt6);
$m6=qris_match_notification($db,$lid6); $a6=qris_apply_payment($db,$lid6);
ck('S6 UNPAID normal match+settle', ($m6['status']??'')==='matched' && !empty($a6['applied']) && prof($db,$pid6)['status']==='PAID' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S6'")===1 && (int)pel($db,$pel6)['masa_aktif']===30);
clean($db,['S6'],[$pel6]);

// S7 alokator: pemegang PENDING mempertahankan kodenya (tidak dilepas/
// regenerasi). Alokasi kode BARU tidak diuji runtime di sini: snapshot
// deny-list staging basi (>24 jam) membuat alokator fail-closed sebelum
// memilih kandidat — keadaan lama di luar cakupan Audit54, dicatat di
// bukti sebagai NOT RUN. Himpunan terpakai IN ('UNPAID','PENDING')
// terverifikasi dari diff.
$pel7=999999858; mkPel($db,$pel7); $base7=987700;
$pid7a=mkProf($db,$pel7,'S7A',$base7,249,'PENDING');
$al7b=qris_alokasi_kode_unik($db,$pid7a);
echo "S7 kode pending tersimpan=249 hasil alokasi=".($al7b['kode']??'null')."\n";
ck('S7 pemegang PENDING mempertahankan kode 249', (int)($al7b['kode']??0)===249 && (int)prof($db,$pid7a)['kode_unik']===249 && prof($db,$pid7a)['status']==='PENDING');
clean($db,['S7A'],[$pel7]);

// S8 resolve-spent ke PENDING (jalur operator)
$pel8=999999860; mkPel($db,$pel8); $base8=987800; $kode8=248; $amt8=expNom($base8,$kode8);
precheck($db,$amt8,'S8');
$pid8=mkProf($db,$pel8,'S8',$base8,$kode8,'PENDING'); mkPaymentPending($db,$pel8,'S8',$base8);
$lid8w=mkLog($db,'S8W',$amt8+7);
$lid8=mkLog($db,'S8',$amt8);
$db->query("UPDATE qris_notif_log SET spent_of_log_id=$lid8w WHERE id=$lid8");
$r8=qris_resolve_spent($db,$lid8,'a54-harness','bukti a54 876543210987',$pid8,'lainnya');
echo "S8 resolve=".json_encode(['ok'=>$r8['ok']??null,'applied'=>$r8['applied']??null,'note'=>$r8['note']??''])."\n";
ck('S8 resolve-spent ke PENDING settle sekali', !empty($r8['applied']) && prof($db,$pid8)['status']==='PAID' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A54-S8'")===1 && (int)pel($db,$pel8)['masa_aktif']===30);
clean($db,['S8','S8W'],[$pel8]);

ck('akhir nol enqueue outbox/alert selama harness', outboxN($db)===$out0);
ck('akhir 918/919/920 utuh', log918($db)===3);
ck('akhir fixture bersih', qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A54-%'")===0 && qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A54-%'")===0 && qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan BETWEEN 999999850 AND 999999869")===0);
echo "STATE akhir outbox+alert=".outboxN($db)." log918=".log918($db)."\n";
echo "HASIL MAIN: $pass PASS, $fail FAIL\n";
exit($fail?1:0);
