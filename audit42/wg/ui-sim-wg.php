<?php
// Audit42-B render history_proforma.php warganet staging (fixture A42BUI).
mysqli_report(MYSQLI_REPORT_OFF);
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn;
$pel = 999999776;
function cleanup($db, $pel) {
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A42BUI-%'");
    $db->query("DELETE FROM proforma WHERE id_pelanggan=$pel");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
    $db->query("DELETE FROM users WHERE username='a42bui-finance'");
}
cleanup($db, $pel);
$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif)
            VALUES ($pel,'A42BUI Test','A42BUI-Profile','','','a42bui',100000,CURDATE(),'x',0,'UNPAID',0,'A42BUI-R',0)");
echo "pelanggan err=" . $db->error . "\n";
$db->query("INSERT INTO users (username,password,role,saldo) VALUES ('a42bui-finance','x','finance',0)");
echo "users err=" . $db->error . "\n";
// proforma: kolom dari history_proforma (id_pelanggan,layanan,tagihan,tanggal_terbit,biaya_instalasi,diskon)
$cols = [];
$r = $db->query("SHOW COLUMNS FROM proforma");
while ($row = $r->fetch_assoc()) $cols[] = $row['Field'];
echo "proforma_cols=" . implode(',', $cols) . "\n";
$db->query("INSERT INTO proforma (id_pelanggan,layanan,tagihan,tanggal_terbit,biaya_instalasi,diskon)
            VALUES ($pel,'A42BUI-Profile',100000,CURDATE(),0,0)");
echo "proforma err=" . $db->error . "\n";
$db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu)
            VALUES ('A42BUI-UNPAID',$pel,'A42BUI Test','A42BUI-Profile',100000,'UNPAID',NULL,NOW())");
echo "payment err=" . $db->error . "\n";
$payId = (int)$db->query("SELECT id FROM payment WHERE idtrx='A42BUI-UNPAID'")->fetch_assoc()['id'];
session_id('a42bui-sim');
session_start();
$_SESSION['username'] = 'a42bui-finance';
$_GET['id'] = (string)$pel;
chdir('/var/www/html/finance');
ob_start();
include '/var/www/html/finance/history_proforma.php';
$html = ob_get_clean();
file_put_contents('/tmp/a42bui-history.html', $html);
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
ck('form Bayar manual ada', strpos($html, "action='manual_in.php'") !== false);
ck('payment_id immutable tertanam', strpos($html, "name='payment_id' value='$payId'") !== false);
ck('operation_key 32 hex', preg_match("/name='operation_key' value='[0-9a-f]{32}'/", $html) === 1);
ck('csrf field ada', strpos($html, 'csrf_token') !== false);
ck('tabel riwayat render', strpos($html, 'History Penagihan') !== false && strpos($html, 'A42BUI Test') !== false);
ck('tombol Edit tetangga ada (super saja: finance tanpa Edit)', strpos($html, 'edit-btn') !== false);
cleanup($db, $pel);
echo "fixture dibersihkan\n";
echo "HASIL UI-SIM-WG: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
