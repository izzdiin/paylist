<?php
/** Rollback/restore C2 v9 — warganet. Adapter tipis di atas
 *  core bersama ops/maintenance-c2/c2_maintenance.php.
 *  Semua logika tinggal di core; berkas ini hanya
 *  mendefinisikan identitas instalasi. */
require_once __DIR__ . '/c2_maintenance.php';
c2_adapt([
    'prefix' => 'paylist',
    'log_table' => 'paylist_log',
    'account' => 'warganet',
    'migration_updated_by' => 'migrasi_c2',
    'fence_dir' => 'paylist',
    'ledger_tables' => ['payment', 'pemasukan', 'pemasukan_hotspot', 'pelanggan', 'mitra', 'saldo_mitra', 'saldo_history', 'hotspot'],
    'seed_config' => ['wa_number' => '6283871324612', 'enabled' => 0, 'updated_by' => 'migrasi_c2'],
]);
