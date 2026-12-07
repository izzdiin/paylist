<?php
/** Migrasi skema C2 untuk warganet (pendaratan produksi).
 *  IDEMPOTEN + terverifikasi: setiap langkah dicek dulu di
 *  information_schema; aman dijalankan berulang.
 *  Isi delta dari produksi (terverifikasi 5 Des 2026):
 *    + 5 tabel: paylist_receipt_claims, paylist_evidence_bindings,
 *      paylist_evidence_watch, paylist_alert_outbox, paylist_alert_config
 *    + 5 kolom paylist_log: spent_of_log_id, rematch_count,
 *      last_rematch_at, rematched_by, receipt_ref
 *    + indeks idx_receipt_ref pada paylist_log
 *    + 1 baris paylist_alert_config (enabled=0 — alert mulai
 *      NONAKTIF sesuai rencana pendaratan)
 *  Pemakaian: php migrasi_c2_warganet.php <path-webroot-target>
 *  JANGAN dijalankan ke produksi tanpa persetujuan owner
 *  terpisah + jendela off-peak (lihat rencana pendaratan). */
const ALERT_WA_NUMBER = '6283871324612'; // nomor operator (alert ambigu)

function c2_steps(mysqli $db): array
{
    $log = [];
    $tables = [
        'paylist_receipt_claims' => "CREATE TABLE IF NOT EXISTS `paylist_receipt_claims` (
            `receipt_ref` varchar(64) NOT NULL, `log_id` bigint(20) unsigned NOT NULL,
            `claimed_at` timestamp NOT NULL DEFAULT current_timestamp(),
            `account` varchar(64) NOT NULL DEFAULT '', PRIMARY KEY (`receipt_ref`)
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        'paylist_evidence_bindings' => "CREATE TABLE IF NOT EXISTS `paylist_evidence_bindings` (
            `evidence_key` varchar(191) NOT NULL, `log_id` bigint(20) NOT NULL,
            `target_id` bigint(20) NOT NULL, `action` varchar(16) NOT NULL,
            `bound_by` varchar(64) NOT NULL DEFAULT '',
            `bound_at` timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`evidence_key`)
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        'paylist_evidence_watch' => "CREATE TABLE IF NOT EXISTS `paylist_evidence_watch` (
            `digits` varchar(32) NOT NULL, `account` varchar(64) NOT NULL DEFAULT '',
            `provider` varchar(16) NOT NULL, `log_id` int(11) NOT NULL,
            `target_id` int(11) NOT NULL,
            `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`digits`,`account`)
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        'paylist_alert_outbox' => "CREATE TABLE IF NOT EXISTS `paylist_alert_outbox` (
            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `log_id` bigint(20) unsigned NOT NULL, `wa_number` varchar(32) NOT NULL,
            `message` varchar(1000) NOT NULL,
            `status` enum('pending','sending','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
            `claimed_at` timestamp NULL DEFAULT NULL, `attempts` int(11) NOT NULL DEFAULT 0,
            `last_error` varchar(255) DEFAULT NULL, `message_id` varchar(128) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
            `sent_at` timestamp NULL DEFAULT NULL, `claim_token` varchar(64) DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `uq_alert_log` (`log_id`)
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        'paylist_alert_config' => "CREATE TABLE IF NOT EXISTS `paylist_alert_config` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT, `wa_number` varchar(32) NOT NULL DEFAULT '',
            `enabled` tinyint(1) NOT NULL DEFAULT 0,
            `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
            `updated_by` varchar(64) DEFAULT NULL, PRIMARY KEY (`id`)
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
    ];
    foreach ($tables as $t => $ddl) {
        $exists = $db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t'")->num_rows > 0;
        $db->query($ddl);
        $log[] = ($exists ? 'SKIP (sudah ada) ' : 'BUAT ') . $t;
    }
    $cols = [
        'spent_of_log_id' => "`spent_of_log_id` bigint(20) DEFAULT NULL",
        'rematch_count'   => "`rematch_count` int(11) NOT NULL DEFAULT 0",
        'last_rematch_at' => "`last_rematch_at` timestamp NULL DEFAULT NULL",
        'rematched_by'    => "`rematched_by` varchar(64) DEFAULT NULL",
        'receipt_ref'     => "`receipt_ref` varchar(64) DEFAULT NULL",
    ];
    foreach ($cols as $c => $def) {
        $exists = $db->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paylist_log' AND COLUMN_NAME = '$c'")->num_rows > 0;
        if (!$exists) { $db->query("ALTER TABLE `paylist_log` ADD COLUMN $def"); $log[] = "TAMBAH kolom paylist_log.$c"; }
        else $log[] = "SKIP (sudah ada) kolom paylist_log.$c";
    }
    $idx = $db->query("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paylist_log' AND INDEX_NAME = 'idx_receipt_ref'")->num_rows > 0;
    if (!$idx) { $db->query("ALTER TABLE `paylist_log` ADD INDEX `idx_receipt_ref` (`receipt_ref`)"); $log[] = 'TAMBAH indeks idx_receipt_ref'; }
    else $log[] = 'SKIP (sudah ada) indeks idx_receipt_ref';
    $n = (int)$db->query("SELECT COUNT(*) c FROM paylist_alert_config")->fetch_assoc()['c'];
    if ($n === 0) {
        $st = $db->prepare("INSERT INTO paylist_alert_config (wa_number, enabled, updated_by) VALUES (?, 0, 'migrasi_c2')");
        $num = ALERT_WA_NUMBER; $st->bind_param('s', $num); $st->execute(); $st->close();
        $log[] = 'SISIP paylist_alert_config (enabled=0)';
    } else $log[] = "SKIP paylist_alert_config (sudah $n baris)";
    return $log;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    $_SERVER['DOCUMENT_ROOT'] = $argv[1];
    require $argv[1] . '/db_config.php';
    foreach (c2_steps($conn) as $l) echo $l, "\n";
    echo "MIGRASI SELESAI\n";
}
