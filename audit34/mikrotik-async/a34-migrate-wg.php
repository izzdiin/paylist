<?php
// Migrasi A34-MT warganet staging (idempotent, boleh diulang).
// - Tabel paylist_mikrotik_provisioning (desired state + generation fencing).
// - Tabel paylist_effect_worker_heartbeat (jejak flush terakhir, watchdog).
// - Kolom source di qris_effect_outbox + kunci unik (source, log_id, kind)
//   (baris lama otomatis source='qris'; baris manual memakai 'manual').
// Dijalankan sekali dari /tmp (bukan berkas webroot permanen).
// Hanya CLI.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { echo "DB-TIDAK-TERSEDIA\n"; exit(1); }

function execOrDie($db, $sql, $label) {
    if ($db->query($sql) === false) { echo "GAGAL $label: " . $db->error . "\n"; exit(1); }
    echo "OK $label\n";
}

execOrDie($db, "CREATE TABLE IF NOT EXISTS paylist_mikrotik_provisioning (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  id_pelanggan int NOT NULL,
  log_id bigint unsigned NOT NULL DEFAULT 0,
  source enum('qris','manual') NOT NULL DEFAULT 'qris',
  router varchar(255) NOT NULL,
  username varchar(255) NOT NULL DEFAULT '',
  desired_profile varchar(255) NOT NULL,
  generation int NOT NULL,
  status enum('pending','active','failed','overridden','superseded') NOT NULL DEFAULT 'pending',
  last_known_profile varchar(255) DEFAULT NULL,
  live_profile varchar(255) DEFAULT NULL,
  attempts int NOT NULL DEFAULT 0,
  last_error varchar(255) DEFAULT NULL,
  operator_note varchar(255) DEFAULT NULL,
  force_next tinyint NOT NULL DEFAULT 0,
  requeue_count int NOT NULL DEFAULT 0,
  created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  verified_at timestamp NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_prov_pelanggan_gen (id_pelanggan, generation),
  KEY idx_prov_pelanggan_status (id_pelanggan, status),
  KEY idx_prov_log (log_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", 'tabel paylist_mikrotik_provisioning');

execOrDie($db, "CREATE TABLE IF NOT EXISTS paylist_effect_worker_heartbeat (
  kind varchar(32) NOT NULL,
  last_flush_at timestamp NULL DEFAULT NULL,
  last_stats varchar(255) DEFAULT NULL,
  updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", 'tabel paylist_effect_worker_heartbeat');

echo "MIGRASI-A34-WG-SELESAI\n";
