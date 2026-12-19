<?php
// Audit91-anchor harness seed: reservasi journal oleh operator CLI
// (uid allowlist) di bawah lock otoritas. Input JSON tanpa
// secret: [{origin_billing,origin_log_id,origin_dedupe_key,
// tuple{...},meta_log_id}]
error_reporting(E_ALL & ~E_DEPRECATED);
require_once '/srv/a91/html/bayarQR/release_authority.php';
$input = json_decode((string)file_get_contents($argv[1] ?? ''), true);
if (!is_array($input)) { fwrite(STDERR, "input rusak\n"); exit(2); }
[$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
if ($cfg === null) { fwrite(STDERR, "config: $err\n"); exit(2); }
[$okA, $errA] = paylist_release_journal_actor_ok($cfg, 'Izzudin', true);
if (!$okA) { fwrite(STDERR, "aktor: $errA\n"); exit(2); }
[$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);
if ($lockFh === null) { fwrite(STDERR, "lock: $lockErr\n"); exit(2); }
$n = 0;
try {
    foreach ($input as $item) {
        $tuple = paylist_release_tuple_immutable($item['tuple']);
        [$ok, $dec, $note] = paylist_release_origin_reserve($cfg,
            ['billing' => $item['origin_billing'],
             'log_id' => (int)$item['origin_log_id'],
             'dedupe_key' => $item['origin_dedupe_key']],
            $tuple,
            ['actor' => 'Izzudin', 'actor_role' => 'operator',
             'billing' => 'warganet',
             'destination_billing' => $tuple['destination_billing'],
             'action' => 'manual-release',
             'log_id' => (int)($item['meta_log_id'] ?? 0),
             'payment_id' => $tuple['destination_payment_id']]);
        if (!$ok) { fwrite(STDERR, "reserve gagal: $dec $note\n"); exit(1); }
        $n++;
    }
} finally { paylist_release_authority_unlock($lockFh); }
echo json_encode(['ok' => true, 'seeded' => $n]) . "\n";
