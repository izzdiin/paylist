<?php
// Audit43 render history_proforma.php warganet staging (fixture A43UI).
// Pola audit42-b: user fixture finance di DB staging + sesi CLI,
// BUKAN akun admin nyata. Fixture dibersihkan di akhir.
session_id('a43ui-sim');
session_start();
mysqli_report(MYSQLI_REPORT_OFF);
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn;
$pel = 999999776;
function cleanup($db, $pel) {
    $db->query("DELETE FROM payment WHERE idtrx LIKE 'A43UI-%'");
    $db->query("DELETE FROM proforma WHERE id_pelanggan=$pel");
    $db->query("DELETE FROM pelanggan WHERE id_pelanggan=$pel");
    $db->query("DELETE FROM users WHERE username='a43ui-finance'");
}
cleanup($db, $pel);
$db->query("INSERT INTO pelanggan (id_pelanggan,nama_pelanggan,layanan,email,no_hp,username,tagihan,tanggal_pemasangan,password,pajak,status_pembayaran,poin,router,masa_aktif)
            VALUES ($pel,'A43UI Test','A43UI-Profile','','','a43ui',100000,CURDATE(),'x',0,'UNPAID',0,'A43UI-R',0)");
echo "pelanggan err=" . $db->error . "\n";
$db->query("INSERT INTO users (username,password,role,saldo) VALUES ('a43ui-finance','x','finance',0)");
echo "users err=" . $db->error . "\n";
$db->query("INSERT INTO proforma (id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,biaya_instalasi,diskon)
            VALUES ($pel,'A43UI Test','A43UI-Profile',100000,CURDATE(),0,0)");
echo "proforma err=" . $db->error . "\n";
$db->query("INSERT INTO payment (idtrx,id_pelanggan,nama_pelanggan,layanan,tagihan,status,kode_unik,waktu)
            VALUES ('A43UI-UNPAID',$pel,'A43UI Test','A43UI-Profile',100000,'UNPAID',NULL,NOW())");
echo "payment err=" . $db->error . "\n";
$payId = (int)$db->query("SELECT id FROM payment WHERE idtrx='A43UI-UNPAID'")->fetch_assoc()['id'];
$_SESSION['username'] = 'a43ui-finance';
$_GET['id'] = (string)$pel;
chdir('/var/www/html/finance');
ob_start();
include '/var/www/html/finance/history_proforma.php';
$html = ob_get_clean();
file_put_contents('/tmp/a43ui-history.html', $html);
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
ck('form Bayar manual kanonis manual_in.php ada', strpos($html, "action='manual_in.php'") !== false);
ck('payment_id immutable tertanam', strpos($html, "name='payment_id' value='$payId'") !== false);
ck('operation_key 32 hex', preg_match("/name='operation_key' value='[0-9a-f]{32}'/", $html) === 1);
ck('csrf field ada', strpos($html, 'csrf_token') !== false);
ck('tabel riwayat render', strpos($html, 'History Penagihan') !== false && strpos($html, 'A43UI Test') !== false);
ck('tetangga Lihat ada', strpos($html, 'view_proforma.php?id=') !== false);
ck('tetangga dropdown+cancel-btn ada', strpos($html, 'dropdown-content') !== false && strpos($html, 'cancel-btn') !== false);
ck('finance tanpa edit-btn (khusus super)', strpos($html, "<button class='edit-btn'>") === false);
ck('blok script tetangga utuh', strpos($html, "querySelectorAll('.cancel-btn')") !== false);
cleanup($db, $pel);
$left = (int)$db->query("SELECT COUNT(*) n FROM pelanggan WHERE id_pelanggan=$pel")->fetch_assoc()['n'];
ck('fixture dibersihkan', $left === 0);
echo "HASIL UI-SIM-WG: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
