<?php
// Audit49 kontrol negatif deV2: endpoint stub tetap + identitas alert.
// Fixture saja, tanpa DB tulis, tanpa kirim live.
require '/var/www/html/functions/kontak.php';
require '/var/www/html/bayarQR/qris_match.php';
$pass = 0; $fail = 0;
function ck($nama, $kond) { global $pass, $fail;
    echo ($kond ? 'PASS ' : 'FAIL ') . $nama . "\n"; $kond ? $pass++ : $fail++; }
putenv('PAYLIST_WA_STUB_URL'); putenv('NOTIF2_WA_URL');
ck('endpoint env hilang null', kontak_wa_stub_endpoint('image') === null);
foreach ([
    'http://127.0.0.1:18098/send/image',
    'http://127.0.0.1:18099/send',
    'http://192.168.11.5:18099/send/image',
    'http://staging-sink:18099/send/image',
    'https://wa.netter.my.id/send/image',
    'http://localhost:18099/send/image',
] as $u) {
    putenv('PAYLIST_WA_STUB_URL=' . $u);
    ck("endpoint bukan tetap ditolak $u", kontak_wa_stub_endpoint('image') === null);
}
putenv('PAYLIST_WA_STUB_URL=http://127.0.0.1:18099/send/image');
ck('endpoint tetap image persis', kontak_wa_stub_endpoint('image') === 'http://127.0.0.1:18099/send/image');
ck('endpoint tetap message persis', kontak_wa_stub_endpoint('message') === 'http://127.0.0.1:18099/send/message');
// Alert terpisah: mode dari argv (hilang|salah|benar), stub diatur shell.
$mode = $argv[1] ?? '';
[$mid, $err] = qris_alert_send(['wa_number' => '6281200000049', 'message' => 'A49 alert fixture']);
echo "alert mode=$mode mid=" . (string)$mid . " err=" . (string)$err . "\n";
if ($mode === 'benar') {
    ck('alert stub benar terkirim stub', $mid === 'a49-alert-stub-1');
} else {
    ck("alert $mode fail-closed identitas", $mid === null && strpos((string)$err, 'identitas stub WA tidak terbukti') !== false);
}
putenv('PAYLIST_WA_STUB_URL');
echo "HASIL NEGATIF A49 DEV2-PHP mode=$mode: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
