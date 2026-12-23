<?php
// Repro Audit57 warganet staging SEBELUM patch: toleransi 60 dtk + delayed.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db=$conn ?? ($mysqli ?? null);
require_once '/var/www/html/paylist/paylist_match.php';
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function clean($db){
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'A57R-TRX-%'");
 $db->query("DELETE FROM paylist_log WHERE dedupe_key LIKE 'A57R-%'");
 $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 955263001 AND 955263009");
}
clean($db);
function mkPel($db,$id){$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,tanggal_pemasangan,password,status_pembayaran,router,masa_aktif,poin) VALUES ($id,'A57R Test','New Family 7Mbps','a57r$id@example.invalid','','2026-01-01','x','UNPAID','',0,0)");}
function expNom($b,$k){return $b+(int)ceil($b*0.007)+$k;}
// R60
$pel=955263001;mkPel($db,$pel);$base=987100;$kode=81;$amt=expNom($base,$kode);
echo "R60 amt=$amt kandidat_awal=".count(paylist_find_candidates($db,$amt))."\n";
$recv=date('Y-m-d H:i:s',time()-120); $birth=date('Y-m-d H:i:s',time()-90);
$db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status) VALUES ('a57r','com.gojek.gopaymerchant',$amt,'A57R notif','Pembayaran A57R60 Rp$amt','$recv','$recv','A57R-60','logged')");
$lid=(int)$db->insert_id;
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('A57R Test','A57R-TRX-60','UNPAID','$pel','New Family 7Mbps',$base,$kode,'$birth')");
$pid=(int)$db->insert_id;
$m=paylist_match_notification($db,$lid);
echo "R60 kandidat lahir +30dtk sesudah event: status=".($m['status']??'?')." payment=".($m['payment']??($m['id_payment']??'-'))." (matched=RETARGET) ".json_encode($m)."\n";
// RDELAY
$pel3=955263003;mkPel($db,$pel3);$base3=987300;$kode3=83;$amt3=expNom($base3,$kode3);
echo "RDELAY amt=$amt3 kandidat_awal=".count(paylist_find_candidates($db,$amt3))."\n";
$nt3=date('Y-m-d H:i:s',time()-86400); $birth3=date('Y-m-d H:i:s',time()-3600);
$db->query("INSERT INTO paylist_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status) VALUES ('a57r','com.gojek.gopaymerchant',$amt3,'A57R notif','Pembayaran A57RDELAY Rp$amt3','$nt3',NOW(),'A57R-DELAY','logged')");
$lid3=(int)$db->insert_id;
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('A57R Test','A57R-TRX-DELAY','UNPAID','$pel3','New Family 7Mbps',$base3,$kode3,'$birth3')");
$m3=paylist_match_notification($db,$lid3);
echo "RDELAY delayed first delivery kandidat lahir sesudah notif: status=".($m3['status']??'?')." (matched=RETARGET) ".json_encode($m3)."\n";
clean($db);
echo "sisa=".qn($db,"SELECT COUNT(*) n FROM payment WHERE idtrx LIKE 'A57R-%'")." 918=".qn($db,"SELECT COUNT(*) n FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")."\n";
