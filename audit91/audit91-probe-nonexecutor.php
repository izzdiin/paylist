<?php
// Audit91 probe regresi lama: entry writer v2new (hardcoded
// tree bayarQR audit90) wajib tetap BLOCK_NON_EXECUTOR — pin
// eksekutor tidak dilemahkan. Dijalankan CLI uid operator di
// container iso; arg: logId paymentId target evidence paidAt.
error_reporting(E_ALL & ~E_DEPRECATED);
require_once '/srv/a91/html/bayarQR/containment_b.php';
[$db, $err] = paylist_release_authority_cli_conn('v2new', 'writer');
if (!($db instanceof mysqli)) {
    echo json_encode(['ok' => false, 'applied' => false,
        'authority_decision' => 'BLOCK_UNVERIFIABLE', 'note' => $err]) . "\n";
    exit(1);
}
$res = paylist_release_destination_direct($db, 'v2new',
    (int)$argv[1], (int)$argv[2], 'Izzudin', (string)$argv[4],
    (string)$argv[5], (string)$argv[3], 'shopeepay',
    'qris_containment_b_release');
echo json_encode($res, JSON_UNESCAPED_SLASHES) . "\n";
exit(!empty($res['ok']) ? 0 : 1);
