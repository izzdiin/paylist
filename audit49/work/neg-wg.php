<?php
// Audit49 kontrol negatif wg: executor WA vs listener salah/hilang/benar
// + alert terpisah. Fixture saja, tanpa DB tulis, tanpa kirim live.
$mode = $argv[1] ?? '';
require '/var/www/html/paylist/effect_outbox.php';
putenv('PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send');
[$ok, $mid, $err] = paylist_effect_execute_wa(
    ['phone' => '081200000049', 'message' => 'A49 fixture', 'source' => 'manual'],
    42424249, null, 'manual');
echo "mode=$mode ok=" . ($ok ? 1 : 0) . " mid=" . (string)$mid . " err=" . (string)$err . "\n";
if ($mode === 'alert') {
    require '/var/www/html/paylist/paylist_match.php';
    $waCfg = '/var/www/html/wa/wa_config.php';
    if (file_exists($waCfg)) require_once $waCfg;
    [$amid, $aerr] = paylist_alert_send(['wa_number' => '081200000049', 'message' => 'A49 alert fixture']);
    echo "alert mid=" . (string)$amid . " err=" . (string)$aerr . "\n";
}
