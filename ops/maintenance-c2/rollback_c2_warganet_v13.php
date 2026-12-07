<?php
/** Rollback/restore C2 v13 — warganet. Adapter tipis di atas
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
    'settle_proof_table' => 'pemasukan',
    'settle_proof_pk' => 'id_pembayaran',
    'settle_tables' => ['paylist_receipt_claims', 'paylist_log', 'pemasukan', 'payment', 'pelanggan'],
    // evidence_loss NONAKTIF di wrapper rilis (CPA44):
    // string operator bukan autentikasi; tanpa kanal
    // otorisasi owner yang terverifikasi, kehilangan
    // bukti tetap ter-fence untuk pemulihan manual.
    'evidence_loss_authorizers' => [],
    // Penolakan bukti pembayaran (klaim/binding) juga
    // NONAKTIF di wrapper rilis (CPA45): hanya operator
    // terdaftar 'reject_authorizers' yang boleh; kosong
    // berarti bukti pembayaran tidak dapat ditolak
    // sepihak — tetap ter-fence untuk keputusan pemilik.
    'reject_authorizers' => [],
    // settle_callback TIDAK dipasang di wrapper rilis:
    // tanpa callback, c2_disposition_settle_item
    // menolak dan generasi tetap ter-fence untuk
    // pemulihan manual terverifikasi (lihat RUNBOOK).
]);
