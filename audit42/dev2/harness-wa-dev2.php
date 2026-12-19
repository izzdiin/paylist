<?php
// Audit42-B boundary egress WA deV2 staging, stub sintetis saja.
mysqli_report(MYSQLI_REPORT_OFF);
require '/var/www/html/functions/kontak.php';
$pass = 0; $fail = 0;
function ck($l, $c) { global $pass, $fail; if ($c) { $pass++; echo "PASS: $l\n"; } else { $fail++; echo "FAIL: $l\n"; } }
// Matriks env endpoint legacy
putenv('PAYLIST_WA_STUB_URL'); putenv('NOTIF2_WA_URL');
ck('env hilang -> null fail-closed', kontak_wa_endpoint() === null);
putenv('PAYLIST_WA_STUB_URL=https://wa.netter.my.id/send/image');
ck('env gateway live -> null', kontak_wa_endpoint() === null);
putenv('PAYLIST_WA_STUB_URL=https://api.fonnte.com/send');
ck('env fonnte publik -> null', kontak_wa_endpoint() === null);
putenv('PAYLIST_WA_STUB_URL=bukan-url');
ck('env invalid -> null', kontak_wa_endpoint() === null);
putenv('PAYLIST_WA_STUB_URL=http://127.0.0.1:18099/send/image');
ck('env stub loopback -> endpoint stub', kontak_wa_endpoint() === 'http://127.0.0.1:18099/send/image');
putenv('PAYLIST_WA_STUB_URL');
// DNS pin staging-wide (extra_hosts + hosts fonnte)
foreach (['wa.netter.my.id','wawarga.netter.my.id','smtp.zoho.com','api.fonnte.com'] as $h) {
    $ip = gethostbyname($h);
    echo "dns $h -> $ip\n";
    ck("dns $h ter-pin sink 172.20.0.250", $ip === '172.20.0.250');
}
// Sintetis ke host gateway hardcode legacy: wajib mendarat sink
// (TLS gagal), tidak pernah live. Payload nomor sintetis 620000000000.
foreach (['https://wa.netter.my.id/send/image','https://api.fonnte.com/send'] as $url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 6, CURLOPT_POSTFIELDS => ['phone' => '620000000000', 'caption' => 'A42B sintetis']]);
    $res = curl_exec($ch);
    $errno = curl_errno($ch);
    curl_close($ch);
    echo "sintetis $url errno=$errno res=" . ($res === false ? 'false' : 'ada') . "\n";
    ck("sintetis $url gagal di sink (bukan live)", $res === false && $errno !== 0);
}
echo "HASIL A42B-WA: PASS=$pass FAIL=$fail\n";
exit($fail ? 1 : 0);
