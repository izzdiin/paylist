<?php
/** Rollback/restore C2 v8 — v2New. Adapter tipis di atas
 *  core bersama ops/maintenance-c2/c2_maintenance.php.
 *  Semua logika tinggal di core; berkas ini hanya
 *  mendefinisikan identitas instalasi. */
require_once __DIR__ . '/c2_maintenance.php';
c2_adapt([
    'prefix' => 'qris',
    'log_table' => 'qris_notif_log',
    'account' => 'netter-shopeepay',
    'migration_updated_by' => 'migrasi_c2',
    'fence_dir' => 'bayarQR',
    'ledger_tables' => ['proforma', 'pemasukan', 'pelanggan', 'mitra', 'saldo_mitra', 'saldo_history', 'hotspot'],
    'seed_config' => ['wa_number' => '6283871324612', 'enabled' => 0, 'updated_by' => 'migrasi_c2'],
]);
