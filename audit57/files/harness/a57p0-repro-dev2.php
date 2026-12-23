<?php
// Repro Audit57 deV2 staging SEBELUM patch: toleransi 60 dtk + date+1d + delayed.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
require_once '/var/www/html/bayarQR/qris_match.php';
$db=$conn;
function qn($db,$s){$r=$db->query($s);return $r?(int)$r->fetch_assoc()['n']:-1;}
function clean($db){
 $db->query("DELETE FROM payment WHERE idtrx LIKE 'INV-A57R-%'");
 $db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A57R-%'");
 $db->query("DELETE FROM qris_notif_log WHERE dedupe_key LIKE 'A57R-%'");
 $db->query("DELETE FROM pelanggan WHERE id_pelanggan BETWEEN 999999860 AND 999999869");
}
clean($db);
function mkPel($db,$id){$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif,jatuhTempo) VALUES ($id,'A57R Test','A57-Profile','','','a57r-".substr((string)$id,-3)."',100000,CURDATE(),'a57-fixture',0,'UNPAID',0,'A57-NONE','0',NULL)");}
function expNom($b,$k){return $b+(int)ceil($b*0.007)+$k;}
// R60: event diterima 120 dtk lalu, kandidat lahir 30 dtk sesudah event
$pel=999999860;mkPel($db,$pel);$base=987100;$kode=281;$amt=expNom($base,$kode);
echo "R60 amt=$amt kandidat_awal=".count(qris_find_candidates($db,$amt))."\n";
$recv=date('Y-m-d H:i:s',time()-120); // PHP UTC = basis DB deV2
$nt=(new DateTimeImmutable('@'.(time()-120)))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d H:i:s');
$birth=date('Y-m-d H:i:s',time()-90);
$db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,payload_json) VALUES ('A57R','com.gojek.gopaymerchant',$amt,'Pembayaran QRIS statis diterima','Rp ".number_format($amt,0,',','.')." di Intermedia Network Solution. A57R60','$nt','$recv','A57R-60','logged','{}')");
$lid=(int)$db->insert_id;
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A57R-60','A57-NONE',$pel,'A57R Test','A57-Profile',$base,CURDATE(),$base,'UNPAID',$kode)");
$pid=(int)$db->insert_id;
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A57R Test','INV-A57R-60','A57R-REF-60','UNPAID','$pel','A57-Profile',$base,'$birth','Midtrans')");
$m=qris_match_notification($db,$lid);
echo "R60 kandidat lahir +30dtk sesudah event: status=".($m['status']??'?')." proforma=".($m['proforma']??'-')." (matched=RETARGET)\n";
// RDATE: tanpa payment row, tanggal_terbit hari ini, event kemarin siang UTC
$pel2=999999861;mkPel($db,$pel2);$base2=987200;$kode2=282;$amt2=expNom($base2,$kode2);
echo "RDATE amt=$amt2 kandidat_awal=".count(qris_find_candidates($db,$amt2))."\n";
$recv2=date('Y-m-d H:i:s',time()-86400);
$nt2=(new DateTimeImmutable('@'.(time()-86400)))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d H:i:s');
$db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,payload_json) VALUES ('A57R','com.gojek.gopaymerchant',$amt2,'Pembayaran QRIS statis diterima','Rp ".number_format($amt2,0,',','.')." di Intermedia Network Solution. A57RDATE','$nt2','$recv2','A57R-DATE','logged','{}')");
$lid2=(int)$db->insert_id;
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A57R-DATE','A57-NONE',$pel2,'A57R Test','A57-Profile',$base2,CURDATE(),$base2,'UNPAID',$kode2)");
$pid2=(int)$db->insert_id;
$m2=qris_match_notification($db,$lid2);
echo "RDATE date-only terbit sesudah hari event: status=".($m2['status']??'?')." proforma=".($m2['proforma']??'-')." (matched=RETARGET)\n";
// RDELAY: notif_time 1 hari lalu, received sekarang, kandidat lahir 1 jam lalu
$pel3=999999862;mkPel($db,$pel3);$base3=987300;$kode3=283;$amt3=expNom($base3,$kode3);
echo "RDELAY amt=$amt3 kandidat_awal=".count(qris_find_candidates($db,$amt3))."\n";
$nt3=(new DateTimeImmutable('@'.(time()-86400)))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d H:i:s');
$db->query("INSERT INTO qris_notif_log (device,source_pkg,amount,raw_title,raw_text,notif_time,received_at,dedupe_key,match_status,payload_json) VALUES ('A57R','com.gojek.gopaymerchant',$amt3,'Pembayaran QRIS statis diterima','Rp ".number_format($amt3,0,',','.')." di Intermedia Network Solution. A57RDELAY','$nt3',NOW(),'A57R-DELAY','logged','{}')");
$lid3=(int)$db->insert_id;
$birth3=date('Y-m-d H:i:s',time()-3600);
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A57R-DELAY','A57-NONE',$pel3,'A57R Test','A57-Profile',$base3,CURDATE(),$base3,'UNPAID',$kode3)");
$pid3=(int)$db->insert_id;
$db->query("INSERT INTO payment (nama_pelanggan,idtrx,midtransReff,status,id_pelanggan,layanan,tagihan,waktu,metode) VALUES ('A57R Test','INV-A57R-DELAY','A57R-REF-DELAY','UNPAID','$pel3','A57-Profile',$base3,'$birth3','Midtrans')");
$m3=qris_match_notification($db,$lid3);
echo "RDELAY delayed first delivery kandidat lahir sesudah notif: status=".($m3['status']??'?')." proforma=".($m3['proforma']??'-')." (matched=RETARGET)\n";
clean($db);
echo "sisa=".qn($db,"SELECT COUNT(*) n FROM proforma WHERE idtrx LIKE 'PRO-A57R-%'")." 918=".qn($db,"SELECT COUNT(*) n FROM qris_notif_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL")."\n";
