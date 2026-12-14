<?php
// Audit58 migrasi staging: kolom origin + merchant_account pada
// tabel alokasi callback. Idempoten. Argumen: nama tabel.
require '/var/www/html/db_config.php';
$db = $conn;
$table = $argv[1] ?? '';
if (!in_array($table, ['qris_callback_allocations', 'paylist_callback_allocations'], true)) {
    fwrite(STDERR, "tabel tidak dikenal\n"); exit(1);
}
foreach (['origin' => "VARCHAR(16) NOT NULL DEFAULT 'callback'",
          'merchant_account' => "VARCHAR(191) NULL"] as $col => $def) {
    $r = $db->query("SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND COLUMN_NAME='$col'");
    $exists = (int)$r->fetch_assoc()['c'] > 0;
    if ($exists) { echo "$table.$col sudah ada\n"; continue; }
    if (!$db->query("ALTER TABLE $table ADD COLUMN $col $def")) {
        fwrite(STDERR, "ALTER $table.$col gagal: " . $db->error . "\n"); exit(1);
    }
    echo "$table.$col ditambah\n";
}
$r = $db->query("SELECT COUNT(*) c FROM $table");
echo "$table rows=" . $r->fetch_assoc()['c'] . "\n";
echo "MIGRATE-A58-OK\n";
