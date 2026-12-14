<?php
// Harness Audit55 deV2 staging saja — kandidat EXPIRED berkode unik +
// rematch duplikat dedupe atas baris logged. Fixture sintetis prefix
// A55, pelanggan 99999988x, tanpa kontak, router A55-NONE (tidak ada
// baris router): apply tidak mengantre WA/email/MikroTik, harness
// tidak pernah flush antrean lama. Duplikat notify diuji lewat helper
// yang sama persis dipanggil notify.php (qris_duplicate_rematch) —
// HTTP notify ber-secret NOT RUN (secret perangkat tidak dipegang
// agen dan tidak diekstrak). Kanal callback disimulasikan klaim
// atomik predikat sama dengan apply karena deV2 tidak punya handler
// callback hidup. 918/919/920 tidak disentuh.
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
function logr($db, $id) { return q1($db, "SELECT match_status,matched_id_proforma,applied_at,apply_note,spent_of_log_id,rematch_count,rematched_by FROM qris_notif_log WHERE id=$id"); }
function outboxN($db) { return qn($db, "SELECT COUNT(*) n FROM qris_effect_outbox") + qn($db, "SELECT COUNT(*) n FROM qris_alert_outbox"); }
function log918($db) { return qn($db, "SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL"); }

function mkPel($db, $id) {
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$id");
    $db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A55 Test','A55-Profile','','','a55-" . substr((string)$id,-3) . "',100000,CURDATE(),'A55-fixture-tidak-dipakai',0,'UNPAID',0,'A55-NONE','0',NULL)");
}
function mkProf($db, $pel, $suf, $base, $kode, $status) {
    $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A55-$suf'");
    $db->query("DELETE FROM payment WHERE idtrx='INV-A55-$suf'");
    $db->query("DELETE FROM proforma WHERE idtrx='PRO-A55-$suf'");
    $kodeSql = $kode === null ? 'NULL' : (int)$kode;
    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A55-$suf','A55-NONE',$pel,'A55 Test','A55-Profile',$base,CURDATE(),$base,'$status',$kodeSql)");
    return (int)$db->insert_id;
}
function mkPayment($db, $pel, $suf, $base, $status) {
    $db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A55 Test','INV-A55-$suf','A55-REF-$suf','$status','$pel','A55-Profile',$base,NOW(),'Midtrans')");
}
function mkLog($db, $suf, $amount) {
    $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A55-LOG$suf'");
    $text = $db->real_escape_string('Rp ' . number_format($amount,0,',','.') . ' di Intermedia Network Solution. A55' . $suf);
    $db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES ('A55','com.gojek.gopaymerchant',$amount,'Pembayaran QRIS statis diterima','$text','2026-12-14 08:45:00','A55-LOG$suf','logged','{}')");
    return (int)$db->insert_id;
}
function clean($db, $sufs, $pels) {
    $ids = [];
    foreach ($sufs as $s) { $r = $db->query("SELECT id FROM qris_notif_log WHERE dedupe_key='A55-LOG$s'"); if ($r) while ($x=$r->fetch_assoc()) $ids[]=(int)$x['id']; }
    if ($ids) { $il = implode(',', $ids);
        foreach (['qris_spent_claims','qris_effect_outbox','qris_receipt_claims','qris_evidence_watch','qris_evidence_bindings','qris_alert_outbox'] as $t)
            $db->query("DELETE FROM $t WHERE log_id IN ($il)");
    }
    foreach ($sufs as $s) {
        $db->query("DELETE FROM pemasukan WHERE idtrx='INV-A55-$s'");
        $db->query("DELETE FROM payment WHERE idtrx='INV-A55-$s'");
        $db->query("DELETE FROM proforma WHERE idtrx='PRO-A55-$s'");
        $db->query("DELETE FROM qris_notif_log WHERE dedupe_key='A55-LOG$s'");
    }
    foreach ($pels as $p) {
        $db->query("DELETE FROM qris_mikrotik_provisioning WHERE id_pelanggan=$p");
        $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$p");
    }
}
// Simulasi klaim kanal lain: predikat atomik sama dengan apply Audit55.
function callbackClaim($db, $profId, $pel, $suf, $base) {
    $db->begin_transaction();
    try {
        $u = $db->prepare("UPDATE proforma SET status='PAID', tanggal_bayar=NOW() WHERE id=? AND status IN ('UNPAID','PENDING','EXPIRED')");
        $u->bind_param('i', $profId); $u->execute(); $aff = $u->affected_rows; $u->close();
        if ($aff !== 1) { $db->rollback(); return false; }
        if (qn($db, "SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-$suf'") > 0) { $db->rollback(); return false; }
        $tag = number_format((float)$base,2,'.','');
        $db->query("INSERT INTO pemasukan (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_pembayaran,metode,user,biaya_instalasi,diskon) VALUES ('INV-A55-$suf',$pel,'A55 Test','A55-Profile','$tag',CURDATE(),'Midtrans','admin','0','0')");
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
    // Sebelum patch: EXPIRED berkode -> 0 kandidat, logged; helper
    // rematch duplikat belum ada sehingga duplikat dedupe atas baris
    // logged hanya mengembalikan status tersimpan (notify.php lama).
    $pelId = 999999889; mkPel($db,$pelId);
    $base=988050; $kode=251; $amt=expNom($base,$kode);
    precheck($db,$amt,'repro');
    $pid = mkProf($db,$pelId,'R0',$base,$kode,'EXPIRED'); mkPayment($db,$pelId,'R0',$base,'EXPIRED');
    $lid = mkLog($db,'R0',$amt);
    $hits = qris_find_candidates($db,$amt);
    $m = qris_match_notification($db,$lid);
    echo "REPRO-EXPIRED kandidat=".count($hits)." match=".json_encode($m)." log_status=".logr($db,$lid)['match_status']." proforma_status=".prof($db,$pid)['status']."\n";
    echo "REPRO-DUPLIKAT helper_rematch=". (function_exists('qris_duplicate_rematch') ? 'ada' : 'tidak-ada') . " log_status=".logr($db,$lid)['match_status']." rematch_count=".logr($db,$lid)['rematch_count']."\n";
    clean($db,['R0'],[$pelId]);
    echo "REPRO bersih proforma=".qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx='PRO-A55-R0'")." log918=".log918($db)."\n";
    exit(0);
}

if ($mode === 'race-qris' || $mode === 'race-callback') {
    [$lid,$pid,$pelId,$base] = [(int)$argv[2],(int)$argv[3],(int)$argv[4],(int)$argv[5]];
    for ($i=0;$i<600 && !file_exists('/tmp/a55-go');$i++) usleep(50000);
    $delayMs = (int)($argv[6] ?? 0); if ($delayMs>0) usleep($delayMs*1000);
    if ($mode==='race-qris') {
        $m = qris_match_notification($db,$lid);
        $a = ['applied'=>false];
        if (($m['status']??'')==='matched') { try { $a=qris_apply_payment($db,$lid); } catch(Throwable $e){ $a=['applied'=>false,'err'=>$e->getMessage()]; } }
        echo "RACE-QRIS match=".json_encode($m)." applied=".(!empty($a['applied'])?'1':'0')."\n";
    } else {
        $ok = callbackClaim($db,$pid,$pelId,'S9',$base);
        echo "RACE-CALLBACK klaim=".($ok?'menang':'kalah')."\n";
    }
    exit(0);
}
if ($mode === 'race-prep') {
    $pelId=999999884; mkPel($db,$pelId);
    $base=988400; $kode=254; $amt=expNom($base,$kode);
    precheck($db,$amt,'S9');
    $pid=mkProf($db,$pelId,'S9',$base,$kode,'EXPIRED'); mkPayment($db,$pelId,'S9',$base,'EXPIRED');
    $lid=mkLog($db,'S9',$amt);
    echo "RACE-LOG=$lid RACE-PROF=$pid RACE-PEL=$pelId RACE-BASE=$base RACE-AMOUNT=$amt\n";
    echo "HASIL RACE-PREP: $pass PASS, $fail FAIL\n"; exit($fail?1:0);
}
if ($mode === 'race-check') {
    [$lid,$pid,$pelId] = [(int)$argv[2],(int)$argv[3],(int)$argv[4]];
    $p=pel($db,$pelId); $pr=prof($db,$pid); $lg=logr($db,$lid);
    echo "S9 akhir proforma={$pr['status']} pemasukan=".qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S9'")." masa={$p['masa_aktif']} log={$lg['match_status']} applied=".($lg['applied_at']?'ya':'tidak')."\n";
    ck('S9 konkuren EXPIRED proforma PAID', $pr['status']==='PAID');
    ck('S9 konkuren tepat satu pemasukan', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S9'")===1);
    ck('S9 konkuren masa tepat +30 sekali', (int)$p['masa_aktif']===30);
    ck('S9 konkuren log terlihat operator', in_array($lg['match_status'],['logged','ambiguous','matched'],true));
    clean($db,['S9'],[$pelId]);
    ck('S9 cleanup bersih', qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A55-S9'")===0);
    ck('S9 918/919/920 utuh', log918($db)===3);
    echo "HASIL RACE-CHECK: $pass PASS, $fail FAIL\n"; exit($fail?1:0);
}

// ---------- main ----------
$out0 = outboxN($db);
echo "STATE awal outbox+alert=$out0 log918=".log918($db)." spent_total=".qn($db,"SELECT COUNT(*) n FROM qris_spent_claims")."\n";
ck('awal 918/919/920 logged belum diterapkan', log918($db)===3);
ck('helper rematch duplikat tersedia', function_exists('qris_duplicate_rematch'));

// S1 EXPIRED berkode match + settle sekali
$pel1=999999881; mkPel($db,$pel1); $base1=988100; $kode1=251; $amt1=expNom($base1,$kode1);
precheck($db,$amt1,'S1');
$pid1=mkProf($db,$pel1,'S1',$base1,$kode1,'EXPIRED'); mkPayment($db,$pel1,'S1',$base1,'EXPIRED');
$lid1=mkLog($db,'S1',$amt1);
$m1=qris_match_notification($db,$lid1); echo "S1 match=".json_encode($m1)."\n";
ck('S1 EXPIRED berkode match', ($m1['status']??'')==='matched' && (int)($m1['proforma']??0)===$pid1);
$a1=qris_apply_payment($db,$lid1);
ck('S1 apply settle EXPIRED', !empty($a1['applied']) && prof($db,$pid1)['status']==='PAID');
$ins1=q1($db,"SELECT metode,tagihan FROM pemasukan WHERE idtrx='INV-A55-S1'");
ck('S1 pemasukan tepat satu QRIS nominal total tersimpan', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S1'")===1 && $ins1['metode']==='QRIS' && (float)$ins1['tagihan']===(float)$base1);
ck('S1 masa +30 sekali + log applied', (int)pel($db,$pel1)['masa_aktif']===30 && logr($db,$lid1)['applied_at']!==null);
$a1b=qris_apply_payment($db,$lid1);
ck('S1 apply ulang skip tanpa kredit kedua', empty($a1b['applied']) && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S1'")===1 && (int)pel($db,$pel1)['masa_aktif']===30);
ck('S1 nol enqueue outbox/alert', outboxN($db)===$out0);
clean($db,['S1'],[$pel1]);

// S2 EXPIRED tanpa kode tidak settle (matcher + apply binding manual)
$pel2=999999882; mkPel($db,$pel2); $base2=988200; $amt2=expNom($base2,252);
precheck($db,$amt2,'S2');
$pid2=mkProf($db,$pel2,'S2',$base2,null,'EXPIRED'); mkPayment($db,$pel2,'S2',$base2,'EXPIRED');
$lid2=mkLog($db,'S2',$amt2);
$m2=qris_match_notification($db,$lid2); echo "S2 match=".json_encode($m2)."\n";
ck('S2 EXPIRED tanpa kode 0 kandidat logged', ($m2['status']??'')==='logged' && (int)($m2['candidates']??-1)===0 && logr($db,$lid2)['match_status']==='logged');
$db->query("UPDATE qris_notif_log SET match_status='matched',matched_id_pelanggan=$pel2,matched_id_proforma=$pid2 WHERE id=$lid2");
$a2=qris_apply_payment($db,$lid2);
ck('S2 apply binding manual EXPIRED tanpa kode ditolak', empty($a2['applied']) && prof($db,$pid2)['status']==='EXPIRED' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S2'")===0 && (int)pel($db,$pel2)['masa_aktif']===0);
clean($db,['S2'],[$pel2]);

// S3 ambigu EXPIRED vs UNPAID nominal sama -> tidak auto-settle,
// force-match operator ke EXPIRED settle tepat sekali
$pel3a=999999883; $pel3b=999999885; mkPel($db,$pel3a); mkPel($db,$pel3b);
$base3a=988300; $kode3a=253; $amt3=expNom($base3a,$kode3a);
$base3b=988200; $kode3b=$amt3-((int)ceil($base3b)+(int)ceil($base3b*0.007));
ck('S3 nominal kedua proforma sama', expNom($base3b,$kode3b)===$amt3);
precheck($db,$amt3,'S3');
$pid3a=mkProf($db,$pel3a,'S3A',$base3a,$kode3a,'EXPIRED');
$pid3b=mkProf($db,$pel3b,'S3B',$base3b,$kode3b,'UNPAID');
$lid3=mkLog($db,'S3',$amt3);
$m3=qris_match_notification($db,$lid3); echo "S3 match=".json_encode($m3)."\n";
ck('S3 ambigu 2 kandidat EXPIRED+UNPAID', ($m3['status']??'')==='ambiguous' && (int)($m3['candidates']??0)===2);
ck('S3 ambigu tanpa settlement', prof($db,$pid3a)['status']==='EXPIRED' && prof($db,$pid3b)['status']==='UNPAID' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx IN ('INV-A55-S3A','INV-A55-S3B')")===0 && (int)pel($db,$pel3a)['masa_aktif']===0 && (int)pel($db,$pel3b)['masa_aktif']===0);
$f3=qris_force_match($db,$lid3,'a55-harness','bukti a55 987654321098',$pid3a,'lainnya');
ck('S3 force-match operator ke EXPIRED settle sekali', !empty($f3['applied']) && prof($db,$pid3a)['status']==='PAID' && prof($db,$pid3b)['status']==='UNPAID' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S3A'")===1 && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S3B'")===0);
clean($db,['S3','S3A','S3B'],[$pel3a,$pel3b]);

// S4 duplikat dedupe atas baris logged -> rematch -> settle sekali;
// duplikat berikutnya (matched+applied) idempoten tanpa rematch baru
$pel4=999999886; mkPel($db,$pel4); $base4=988500; $kode4=255; $amt4=expNom($base4,$kode4);
precheck($db,$amt4,'S4');
$lid4=mkLog($db,'S4',$amt4); // tiba saat kandidat belum eligible
$m4=qris_match_notification($db,$lid4);
ck('S4 log awal logged tanpa kandidat', ($m4['status']??'')==='logged' && logr($db,$lid4)['match_status']==='logged');
$pid4=mkProf($db,$pel4,'S4',$base4,$kode4,'EXPIRED'); mkPayment($db,$pel4,'S4',$base4,'EXPIRED');
$d4=qris_duplicate_rematch($db,'A55-LOGS4'); echo "S4 duplikat1=".json_encode($d4)."\n";
ck('S4 duplikat logged di-rematch matched+applied', ($d4['status']??'')==='matched' && ($d4['apply']??'')==='ok' && !empty($d4['rematched']) && prof($db,$pid4)['status']==='PAID');
ck('S4 tepat satu pemasukan + masa 30', qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S4'")===1 && (int)pel($db,$pel4)['masa_aktif']===30);
$rc4=(int)logr($db,$lid4)['rematch_count'];
$d4b=qris_duplicate_rematch($db,'A55-LOGS4'); echo "S4 duplikat2=".json_encode($d4b)."\n";
ck('S4 duplikat matched idempoten tanpa kredit/rematch kedua', ($d4b['status']??'')==='matched' && empty($d4b['rematched']) && (int)logr($db,$lid4)['rematch_count']===$rc4 && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S4'")===1 && (int)pel($db,$pel4)['masa_aktif']===30);
clean($db,['S4'],[$pel4]);

// S5 duplikat logged yang tetap tanpa kandidat: rematch tercatat,
// tetap logged, tanpa settlement; duplikat spent/ambiguous tidak
// di-rematch (jalur operator masing-masing)
$pel5=999999887; mkPel($db,$pel5); $base5=988600; $amt5=expNom($base5,256);
precheck($db,$amt5,'S5');
$lid5=mkLog($db,'S5',$amt5);
$d5=qris_duplicate_rematch($db,'A55-LOGS5'); echo "S5 duplikat=".json_encode($d5)."\n";
ck('S5 duplikat logged tanpa kandidat tetap logged ter-rematch', ($d5['status']??'')==='logged' && !empty($d5['rematched']) && (int)logr($db,$lid5)['rematch_count']===1 && logr($db,$lid5)['rematched_by']==='notify-duplicate' && logr($db,$lid5)['applied_at']===null);
$lid5w=mkLog($db,'S5W',$amt5+7);
$db->query("UPDATE qris_notif_log SET spent_of_log_id=$lid5w WHERE id=$lid5");
$d5b=qris_duplicate_rematch($db,'A55-LOGS5');
ck('S5 duplikat spent tidak di-rematch', ($d5b['status']??'')==='logged' && empty($d5b['rematched']) && (int)logr($db,$lid5)['rematch_count']===1);
clean($db,['S5','S5W'],[$pel5]);

// S6 UNPAID + PENDING normal tetap jalan (regresi Audit54)
foreach ([['S6U','UNPAID',999999888,988700,257],['S6P','PENDING',999999890,988800,258]] as [$suf,$st,$pelId,$base,$kode]) {
    mkPel($db,$pelId); $amt=expNom($base,$kode); precheck($db,$amt,$suf);
    $pid=mkProf($db,$pelId,$suf,$base,$kode,$st); mkPayment($db,$pelId,$suf,$base,$st);
    $lid=mkLog($db,$suf,$amt);
    $m=qris_match_notification($db,$lid); $a=qris_apply_payment($db,$lid);
    ck("S6 $st normal match+settle", ($m['status']??'')==='matched' && !empty($a['applied']) && prof($db,$pid)['status']==='PAID' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-$suf'")===1 && (int)pel($db,$pelId)['masa_aktif']===30);
    clean($db,[$suf],[$pelId]);
}

// S7 alokator: pemegang EXPIRED mempertahankan kodenya. Alokasi kode
// BARU tidak diuji runtime: snapshot deny-list staging basi membuat
// alokator fail-closed (keadaan lama Audit54) — himpunan terpakai
// IN ('UNPAID','PENDING','EXPIRED') terverifikasi dari diff.
$pel7=999999891; mkPel($db,$pel7); $base7=988900;
$pid7=mkProf($db,$pel7,'S7',$base7,259,'EXPIRED');
$al7=qris_alokasi_kode_unik($db,$pid7);
ck('S7 pemegang EXPIRED mempertahankan kode 259', (int)($al7['kode']??0)===259 && (int)prof($db,$pid7)['kode_unik']===259 && prof($db,$pid7)['status']==='EXPIRED');
clean($db,['S7'],[$pel7]);

// S8 resolve-spent operator ke EXPIRED settle tepat sekali
$pel8=999999892; mkPel($db,$pel8); $base8=989000; $kode8=260; $amt8=expNom($base8,$kode8);
precheck($db,$amt8,'S8');
$pid8=mkProf($db,$pel8,'S8',$base8,$kode8,'EXPIRED'); mkPayment($db,$pel8,'S8',$base8,'EXPIRED');
$lid8w=mkLog($db,'S8W',$amt8+7);
$lid8=mkLog($db,'S8',$amt8);
$db->query("UPDATE qris_notif_log SET spent_of_log_id=$lid8w WHERE id=$lid8");
$r8=qris_resolve_spent($db,$lid8,'a55-harness','bukti a55 876543210987',$pid8,'lainnya');
ck('S8 resolve-spent ke EXPIRED settle sekali', !empty($r8['applied']) && prof($db,$pid8)['status']==='PAID' && qn($db,"SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A55-S8'")===1 && (int)pel($db,$pel8)['masa_aktif']===30);
clean($db,['S8','S8W'],[$pel8]);

ck('akhir nol enqueue outbox/alert selama harness', outboxN($db)===$out0);
ck('akhir 918/919/920 utuh', log918($db)===3);
ck('akhir fixture bersih', qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A55-%'")===0 && qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE dedupe_key LIKE 'A55-%'")===0 && qn($db,"SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan BETWEEN 999999880 AND 999999899")===0);
echo "STATE akhir outbox+alert=".outboxN($db)." log918=".log918($db)."\n";
echo "HASIL MAIN: $pass PASS, $fail FAIL\n";
exit($fail?1:0);
