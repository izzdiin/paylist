<?php
// Driver Audit34-MT t11 deV2: bayar manual via finance/in.php (pola a31fin-run.php).
// Dipanggil drive script SETELAH t10, dengan fake MT MATI (mt-lie tidak
// relevan — in.php baru TIDAK boleh menyentuh MikroTik sama sekali).
// Verifikasi: respons sukses + diantrikan, proforma PAID, pemasukan tercatat,
// outbox source='manual' 3 baris pending, prov manual pending, TIDAK ada
// baris report/email baru, profil fake TIDAK berubah.
error_reporting(E_ALL & ~E_DEPRECATED);
ob_start();
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-GAGAL\n"; exit(1); }
$pass = 0; $fail = 0;
// Sesi dimulai SEBELUM keluaran apa pun (in.php mengirim header/JSON).
session_start();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['csrf_token'] = 'a39-regress-token';
$_SESSION['username'] = 'system';
$_SESSION['api_host'] = '';
$_SESSION['api_username'] = '';
$_SESSION['api_password'] = '';
function ck($label, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS $label\n"; } else { $fail++; echo "FAIL $label\n"; } }
$P0 = 999999997;
$FAKE_DIR = '/tmp/a34fake';

// Mode flush: verifikasi pasca-flush baris manual (dipanggil drive sesudah
// fake MT dinyalakan kembali) — tanpa mengulang pembayaran.
if (($argv[1] ?? '') === 'flush-check') {
    // Audit46: flush dijalankan drive lewat job effect kanonis;
    // stats worker diteruskan base64 JSON. Assertion persis sama.
    $st = json_decode(base64_decode((string)($argv[2] ?? '')), true); if (!is_array($st)) $st = [];
    echo "flush=" . json_encode($st) . "\n";
    $mt = $db->query("SELECT * FROM qris_effect_outbox WHERE source='manual' AND kind='mikrotik'")->fetch_assoc();
    ck('outbox manual MT sent sesudah flush', $mt && $mt['status'] === 'sent');
    $prov = $db->query("SELECT * FROM qris_mikrotik_provisioning WHERE source='manual'")->fetch_assoc();
    ck('provisioning manual active', $prov && $prov['status'] === 'active' && (string)$prov['live_profile'] === 'A34-Profile');
    $fakeAfter = @json_decode(@file_get_contents($FAKE_DIR . '/mt-state.json'), true);
    ck('profil fake kembali A34-Profile', ($fakeAfter['secrets']['a34-test']['profile'] ?? null) === 'A34-Profile');
    echo "HASIL T11-FLUSH: $pass PASS, $fail FAIL\n";
    exit($fail ? 1 : 0);
}

// Siapkan proforma manual F5 (pelanggan P0 — status apa pun diterima in.php
// selama ada proforma UNPAID tertua; P0 kini PAID masa 90 dari t5/t6).
$db->query("DELETE FROM pemasukan WHERE idtrx='INV-A34MT-MAN'");
$db->query("DELETE FROM proforma WHERE idtrx='PRO-A34MT-MAN'");
$db->query("DELETE FROM qris_effect_outbox WHERE source='manual'");
$db->query("DELETE FROM qris_mikrotik_provisioning WHERE source='manual'");
$db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A34MT-MAN','A34-FAKE',$P0,'A34MT Test','A34-Profile',310000,CURDATE(),310000,'UNPAID',NULL)");
$profId = (int)$db->insert_id;
echo "proforma manual id=$profId\n";

$reportBefore = (int)($db->query("SELECT COUNT(*) n FROM report")->fetch_assoc()['n']);
$emailBefore = (int)($db->query("SELECT COUNT(*) n FROM email_report")->fetch_assoc()['n']);
$fakeBefore = @json_decode(@file_get_contents($FAKE_DIR . '/mt-state.json'), true);
$profileBefore = $fakeBefore['secrets']['a34-test']['profile'] ?? null;

$_POST = ['id' => (string)$P0, 'proforma_id' => (string)$profId,
          'operation_key' => 'a34-regress-' . bin2hex(random_bytes(8)),
          'csrf_token' => 'a39-regress-token']; // Audit41: invoice eksplisit + operation_key
chdir('/var/www/html/finance');
$erA34 = error_reporting();
error_reporting($erA34 & ~E_NOTICE);
ob_start();
include '/var/www/html/finance/in.php';
$out = ob_get_clean();
error_reporting($erA34);
// in.php menutup koneksi mysqli (mysqli_close baris 263) -> buka lagi
// dari konstanta DB_* yang sudah didefinisikan db_config.php.
$db = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);
$db->set_charset('utf8mb4');
echo "RESPON in.php: " . substr($out, 0, 1200) . "\n";

ck('respons sukses', stripos($out, 'berhasil diproses') !== false);
ck('respons menyebut diantrikan (bukan klaim aktif)', stripos($out, 'diantrikan') !== false);
ck('respons TIDAK klaim layanan aktif', stripos($out, 'Layanan aktif') === false);
ck('respons TIDAK ada PERHATIAN MikroTik', stripos($out, 'PERHATIAN MikroTik') === false);
ck('proforma manual PAID', ($db->query("SELECT status FROM proforma WHERE id=$profId")->fetch_assoc()['status'] ?? '') === 'PAID');
ck('pemasukan INV-A34MT-MAN 1', (int)($db->query("SELECT COUNT(*) n FROM pemasukan WHERE idtrx='INV-A34MT-MAN'")->fetch_assoc()['n']) === 1);
$mt = $db->query("SELECT * FROM qris_effect_outbox WHERE source='manual' AND log_id=$profId AND kind='mikrotik'")->fetch_assoc();
$wa = $db->query("SELECT * FROM qris_effect_outbox WHERE source='manual' AND log_id=$profId AND kind='wa'")->fetch_assoc();
$em = $db->query("SELECT * FROM qris_effect_outbox WHERE source='manual' AND log_id=$profId AND kind='email'")->fetch_assoc();
ck('outbox manual mikrotik pending', $mt && $mt['status'] === 'pending');
ck('outbox manual wa pending', $wa && $wa['status'] === 'pending');
ck('outbox manual email pending', $em && $em['status'] === 'pending');
$prov = $db->query("SELECT * FROM qris_mikrotik_provisioning WHERE source='manual' AND log_id=$profId")->fetch_assoc();
ck('provisioning manual pending', $prov && $prov['status'] === 'pending');
ck('payload MT manual bawa provisioning_id', $mt && (int)json_decode($mt['payload'], true)['provisioning_id'] === (int)$prov['id']);
ck('TIDAK ada baris report baru (WA tidak dikirim langsung)', (int)($db->query("SELECT COUNT(*) n FROM report")->fetch_assoc()['n']) === $reportBefore);
ck('TIDAK ada baris email_report baru (email tidak dikirim langsung)', (int)($db->query("SELECT COUNT(*) n FROM email_report")->fetch_assoc()['n']) === $emailBefore);
$fakeAfter = @json_decode(@file_get_contents($FAKE_DIR . '/mt-state.json'), true);
ck('profil fake TIDAK berubah (MikroTik tidak disentuh in.php)', ($fakeAfter['secrets']['a34-test']['profile'] ?? null) === $profileBefore);
echo "HASIL T11-DRIVER: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
