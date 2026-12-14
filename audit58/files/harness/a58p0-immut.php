<?php
// Harness immutability Audit58. Argumen: genTable cbTable targetCol prefix
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db=$conn;
[$gen,$cb,$targetCol,$prefix]=[$argv[1],$argv[2],$argv[3],$argv[4]];
if($prefix==='qris') require_once '/var/www/html/bayarQR/callback_alloc.php';
else require_once '/var/www/html/paylist/callback_alloc.php';
$pass=0;$fail=0;
function ck($l,$c,$d=''){global $pass,$fail;if($c){$pass++;echo "PASS $l".($d?" — $d":'')."\n";}else{$fail++;echo "FAIL $l".($d?" — $d":'')."\n";}}
function attempt($db,$sql){try{$r=$db->query($sql);return $r?['ok',$db->affected_rows]:['err',$db->errno.' '.$db->error];}catch(Throwable $e){return ['err',$e->getCode().' '.$e->getMessage()];}}
$row=$db->query("SELECT id,kode_unik,expected_nominal,kind,allocated_at FROM $gen ORDER BY id ASC LIMIT 1")->fetch_assoc();
ck('baris generasi ada untuk diuji',!!$row,json_encode($row));
$id=(int)$row['id'];
[$st,$det]=attempt($db,"UPDATE $gen SET kode_unik=kode_unik+1 WHERE id=$id");
ck('UPDATE ledger generasi ditolak trigger',$st==='err',"$st $det");
[$st,$det]=attempt($db,"DELETE FROM $gen WHERE id=$id");
ck('DELETE ledger generasi ditolak trigger',$st==='err',"$st $det");
$after=$db->query("SELECT kode_unik FROM $gen WHERE id=$id")->fetch_assoc();
ck('baris generasi utuh sesudah percobaan mutasi',$after&&(int)$after['kode_unik']===(int)$row['kode_unik']);
// binding checkout fixture (residu 1 baris append-only, didokumentasikan)
$ref='A58-IMMUT-'.date('YmdHis');
$fn=$prefix.'_cb_checkout_bind';
[$bst,$bwhy]=$fn($db,'midtrans',$ref,999999001,'999999001',990001,990001,'IDR','A58-MERCH');
ck('binding checkout fixture terbuat',$bst==='bound',"$bst $bwhy ref=$ref");
[$st,$det]=attempt($db,"UPDATE $cb SET target_id=999999002 WHERE provider_ref='$ref'");
ck('retarget binding checkout ditolak trigger',$st==='err',"$st $det");
[$st,$det]=attempt($db,"UPDATE $cb SET amount_expected=1 WHERE provider_ref='$ref'");
ck('ubah nominal binding checkout ditolak trigger',$st==='err',"$st $det");
[$st,$det]=attempt($db,"UPDATE $cb SET merchant_account='LAIN' WHERE provider_ref='$ref'");
ck('ubah akun merchant binding ditolak trigger',$st==='err',"$st $det");
[$st,$det]=attempt($db,"DELETE FROM $cb WHERE provider_ref='$ref'");
ck('DELETE binding callback ditolak trigger',$st==='err',"$st $det");
[$st,$det]=attempt($db,"UPDATE $cb SET state='quarantined', reason='uji transisi sah' WHERE provider_ref='$ref'");
ck('transisi state checkout->quarantined tetap boleh',$st==='ok',"$st $det");
$after=$db->query("SELECT target_id,amount_expected,merchant_account,origin,state FROM $cb WHERE provider_ref='$ref'")->fetch_assoc();
ck('binding utuh sesudah percobaan mutasi',$after&&(int)$after['target_id']===999999001&&(int)$after['amount_expected']===990001&&$after['origin']==='checkout',json_encode($after));
// grant user aplikasi (tanpa nilai rahasia: hanya jenis privilege)
$r=$db->query("SELECT CURRENT_USER() cu");$cu=$r->fetch_assoc()['cu'];
echo "STATE user aplikasi=$cu (grant dirinci di bukti dari probe teredaksi)\n";
echo "HASIL immut-$prefix $pass PASS $fail FAIL\n";
exit($fail?1:0);
