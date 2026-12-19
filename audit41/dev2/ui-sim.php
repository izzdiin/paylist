<?php
// Simulasi render history_proforma.php Audit41: fixture A41UI.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn;
$pel = 999999778;
$db->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A41UI-%'");
$db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
$db->query("DELETE FROM users WHERE username='a41ui-super'");
$db->query("DELETE FROM router WHERE router='A41UI-FAKE'");
$db->query("INSERT INTO router (router,host,user,password,port) VALUES ('A41UI-FAKE','127.0.0.1','x','x',7128)");
$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif) VALUES ($pel,'A41UI Test','A41UI-Profile','','','a41ui',100000,CURDATE(),'x',0,'UNPAID',0,'A41UI-FAKE',0)");
$db->query("INSERT INTO users (username,password,role,router) VALUES ('a41ui-super','x','super administrator','All')");
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A41UI-UNPAID','A41UI-FAKE',$pel,'A41UI Test','A41UI-Profile',100000,CURDATE(),100000,'UNPAID',271),('PRO-A41UI-PAID','A41UI-FAKE',$pel,'A41UI Test','A41UI-Profile',100000,DATE_SUB(CURDATE(),INTERVAL 30 DAY),100000,'PAID',NULL)");
$unpaidId = (int)$db->query("SELECT id FROM proforma WHERE idtrx='PRO-A41UI-UNPAID'")->fetch_assoc()['id'];
session_id('a41ui-sim');
session_start();
$_SESSION['username'] = 'a41ui-super';
$_GET['id'] = (string)$pel;
chdir('/var/www/html/finance');
ob_start();
include '/var/www/html/finance/history_proforma.php';
$html = ob_get_clean();
file_put_contents('/tmp/a41ui-history.html', $html);
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
ck('UI form Bayar ada untuk baris UNPAID', strpos($html, "name='proforma_id' value='$unpaidId'") !== false);
ck('UI operation_key acak 32 hex ada', preg_match("/name='operation_key' value='[0-9a-f]{32}'/", $html) === 1);
ck('UI csrf field ada', strpos($html, 'csrf_token') !== false);
ck('UI hanya satu form Bayar (baris PAID tanpa form)', substr_count($html, "action='in.php'") === 1);
ck('UI tabel riwayat render', strpos($html, 'History Penagihan') !== false && strpos($html, 'A41UI Test') !== false);
// cleanup fixture
$db2 = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);
$db2->query("DELETE FROM proforma WHERE idtrx LIKE 'PRO-A41UI-%'");
$db2->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
$db2->query("DELETE FROM users WHERE username='a41ui-super'");
$db2->query("DELETE FROM router WHERE router='A41UI-FAKE'");
echo "HASIL UI-SIM: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
