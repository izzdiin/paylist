-- Audit72 REVISI v2New: validasi identity full-string ketat
-- (review 7754730891). Basis audit71 SHA256 b2eae0dfd3e1c73deb15a57bcc98a8628fd1a8310c84bd6af772217f4532cc88.
-- Diff HANYA: 9 pola REGEXP identity di trg_a71_cb_identity_ins
-- + trg_a58_cb_upd anchor ^...$ diganti \\A...\\z. Alasan:
-- $ PCRE cocok sebelum newline akhir tunggal, sehingga
-- 'abc<LF>' lolos pola lama (terbukti klon MariaDB 10.11.14
-- + 10.5.28); \\A/\\z mengikat awal/akhir string persis,
-- whitespace/control/non-ASCII di mana pun ditolak. Alfabet
-- identity, collation, binding awal NULL/'' sah, dan 74
-- trigger tidak berubah. Definer = akun migrasi
-- least-privilege pengeksekusi berkas ini, BUKAN root
-- default; grant fase DDL + runtime hasil rehearsal klon
-- exact-version 10.5.28 ada di bukti audit72. Berkas ini
-- BUKAN izin eksekusi produksi.
-- Audit70 jalur 3 -- DDL konsolidasi aditif v2New REVISI SEED-GATE
-- Audit71 item 1 REVISI: immutable callback identity (review
-- 7752367061 butir P0 + keputusan owner 7752473437 butir 1).
-- Basis: audit70-ddl-v2new-seedgate.sql SHA256
-- 21638ab3f156c10f00d6e690cdcb846c5bb257029c0f96685a1105cde3f50b09
-- (seed-gate audit70 dipertahankan utuh).
-- Diff HANYA pada tabel qris_callback_allocations: (1) kolom
-- identity selain authoritative_txn_id (sudah utf8mb4_bin) kini
-- eksplisit utf8mb4_bin, selaras Warganet dan perbandingan persis
-- aplikasi, (2) badan trg_a58_cb_upd byte-aware termasuk
-- authoritative_txn_id + nullable, binding awal dari NULL
-- (authoritative juga '' legacy) boleh, ubah/hapus sesudah
-- terikat ditolak, (3) trigger baru trg_a71_cb_identity_ins
-- menolak whitespace/identity invalid sejak INSERT sehingga PAD
-- SPACE utf8mb4_bin tidak mengaburkan kunci unik. Jumlah trigger
-- 73 -> 74. Tanpa normalisasi case. Hash revisi WAJIB review
-- independen + rehearsal MariaDB 10.5.28 persis sebelum eksekusi;
-- berkas ini BUKAN izin eksekusi. Catatan: audit70-verify-v2new.sql
-- menghitung 73 trigger dan badan lama; verifikasi wajib diperbarui
-- ke 74 + hash badan baru sebelum jendela (di luar item ini).
-- (produksi MariaDB 10.5.28, DB v2). Berkas ini menggantikan untuk
-- review berkas audit68-ddl-v2new.sql SHA256
-- 1569ab4c85b7e2335e8b8f1b266f864d5fd0217b01f796628bb2d39e7eecfe17.
-- Diff dari berkas audit68 HANYA: (1) kepala berkas ini, (2) seed
-- memakai satu tangkapan timestamp (@a70_seed_utc/@a70_seed_now) agar
-- pasangan config/history dan meta/log deny persis sama, (3) blok
-- assert fail-fast A70-SEED-GATE sesudah seed dan SEBELUM seksi 4
-- trigger (DROP+CREATE), menjawab review independen 7747962626:
-- enam INSERT IGNORE v2New sebelumnya tanpa assert in-file.
-- Seksi 1 CREATE (27 tabel), seksi 2 ALTER, dan seksi 4 trigger (73)
-- byte-identik dengan berkas audit68. Hash baru berkas ini WAJIB
-- direview independen + rehearsal bagian seed/assert diulang sebelum
-- eksekusi; review atas hash audit68 tidak otomatis berlaku.
-- Sumber skema: SHOW CREATE TABLE/TRIGGER deV2 staging (MariaDB
-- 11.4.14) 15 Des 2026, rencana audit67-migrasi S2-S4.
-- Transformasi audit68: IF NOT EXISTS, buang AUTO_INCREMENT staging,
-- utf8mb4_uca1400_ai_ci -> utf8mb4_general_ci (10.5.28: 0 collation
-- uca1400), targeted utf8mb4_bin pada authoritative_txn_id + effect
-- target (semantik trailing-space/case/non-ASCII: lihat laporan
-- audit70-v2new.md; utf8mb4_bin BUKAN byte-exact untuk spasi akhir).
-- Seed minimum kosong/fail-closed, alert mati, min_writer_version=1,
-- tanpa fixture staging. Seed deny kosong BUKAN bukti sumber
-- otoritatif kosong: aktivasi alokator tetap menunggu sync deny
-- tervalidasi dari sumber otoritatif + mapping merchant (BANGKA satu
-- merchant satu alias, klarifikasi owner 7748104380) di jendela.
-- Gerbang assert bersifat checkpoint awal: berkas ini hanya untuk
-- eksekusi pertama / rerun parsial SEBELUM aktivasi alokator. Sesudah
-- deny tersinkron (generation>1), merchant terdaftar, atau fence
-- dinaikkan, rerun utuh berkas ini akan BERHENTI di gerbang assert
-- sebelum trigger dibuat ulang -- itu fail-closed yang disengaja,
-- bukan jalan pintas; jangan longgarkan assert untuk memaksanya.
-- JANGAN jalankan di produksi tanpa jendela + izin eksekusi per
-- billing + backup/restore drill hari itu + quiescence terbukti
-- (min=1 bukan quiescence) + klien TANPA --force agar error pertama
-- (termasuk kegagalan assert) menghentikan eksekusi sebelum trigger
-- disentuh. Verifikasi sesudahnya: audit70-verify-v2new.sql.
-- Definer trigger = user eksekusi berkas ini (tidak ditulis
-- eksplisit); pilih definer least-privilege yang stabil, bukan root
-- secara default, sesuai keputusan review/eksekusi.
SET NAMES utf8mb4;
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';

-- ===== 1) CREATE TABLE IF NOT EXISTS: 27 tabel kandidat =====
CREATE TABLE IF NOT EXISTS `paylist_writer_fence` (
  `id` tinyint(4) NOT NULL,
  `min_writer_version` int(11) NOT NULL DEFAULT 1,
  `fence_epoch` bigint(20) NOT NULL DEFAULT 0,
  `updated_at_utc` datetime DEFAULT NULL,
  `updated_by` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_alert_config` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `wa_number` varchar(32) NOT NULL DEFAULT '',
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `updated_by` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_retention_config` (
  `merchant_key` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `merchant_id` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `retention_days` int(11) NOT NULL,
  `updated_at_utc` datetime DEFAULT NULL,
  `updated_by` varchar(64) DEFAULT NULL,
  `config_version` int(11) NOT NULL DEFAULT 1,
  `effective_from_utc` datetime DEFAULT NULL,
  PRIMARY KEY (`merchant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_retention_config_history` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `merchant_id` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `config_version` int(11) NOT NULL,
  `retention_days` int(11) NOT NULL,
  `effective_from_utc` datetime NOT NULL,
  `updated_by` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_hist_merchant_version` (`merchant_id`,`config_version`),
  KEY `idx_hist_lookup` (`merchant_id`,`effective_from_utc`,`config_version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_event_claims` (
  `account` varchar(64) NOT NULL,
  `event_key` char(64) NOT NULL,
  `amount` bigint(20) unsigned NOT NULL,
  `log_id` bigint(20) unsigned NOT NULL,
  `target_id` int(11) NOT NULL,
  `receipt_ref` varchar(64) DEFAULT NULL,
  `fingerprint_hash` char(64) NOT NULL,
  `claim_kind` varchar(32) NOT NULL DEFAULT 'event',
  `evidence_key_hash` char(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`account`,`event_key`),
  KEY `idx_event_log` (`log_id`),
  KEY `idx_event_target` (`target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_spent_claims` (
  `account` varchar(64) NOT NULL,
  `claim_key` char(64) NOT NULL,
  `amount` bigint(20) unsigned NOT NULL,
  `log_id` bigint(20) unsigned NOT NULL,
  `proforma_id` int(11) DEFAULT NULL,
  `fingerprint_hash` char(64) DEFAULT NULL,
  `receipt_ref` varchar(64) DEFAULT NULL,
  `claim_kind` varchar(32) NOT NULL DEFAULT 'amount',
  `evidence_key_hash` char(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`account`,`claim_key`),
  KEY `idx_spent_amount` (`account`,`amount`),
  KEY `idx_spent_log` (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_receipt_claims` (
  `receipt_ref` varchar(64) NOT NULL,
  `log_id` bigint(20) unsigned NOT NULL,
  `claimed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `account` varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`receipt_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_allocation_generations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `proforma_id` int(11) NOT NULL,
  `kode_unik` int(11) DEFAULT NULL,
  `expected_nominal` int(11) DEFAULT NULL,
  `kind` varchar(32) NOT NULL,
  `allocated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_qris_allocgen_target` (`proforma_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_code_tombstone` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(11) NOT NULL,
  `idtrx` varchar(255) DEFAULT NULL,
  `merchant_key` varchar(191) NOT NULL DEFAULT 'default',
  `kode_unik` int(11) NOT NULL,
  `expected_nominal` bigint(20) NOT NULL,
  `expired_at_utc` datetime NOT NULL,
  `retired_at_utc` datetime NOT NULL,
  `retention_days` int(11) NOT NULL,
  `reason` varchar(64) NOT NULL DEFAULT 'd36-retention',
  `merchant_id` varchar(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_d36_invoice_kode_expired` (`invoice_id`,`kode_unik`,`expired_at_utc`),
  KEY `idx_d36_nominal` (`expected_nominal`),
  KEY `idx_d36_kode` (`kode_unik`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_legacy_tombstone_total` (
  `total` bigint(20) NOT NULL,
  `mod` int(11) NOT NULL,
  `origin` varchar(64) NOT NULL DEFAULT '',
  `retired_at` datetime NOT NULL,
  `note` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`total`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_manual_operations` (
  `operation_key_hash` char(64) NOT NULL,
  `account` varchar(64) NOT NULL,
  `proforma_id` int(11) NOT NULL,
  `id_pelanggan` int(11) NOT NULL,
  `username` varchar(128) NOT NULL,
  `status` enum('bound','settled','rejected') NOT NULL DEFAULT 'bound',
  `http_code` int(11) DEFAULT NULL,
  `result_json` text DEFAULT NULL,
  `idtrx` varchar(255) DEFAULT NULL,
  `amount_base` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `settled_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`operation_key_hash`),
  KEY `idx_manual_op_proforma` (`proforma_id`),
  KEY `idx_manual_op_pel` (`id_pelanggan`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_legacy_quarantine_claims` (
  `account` varchar(64) NOT NULL,
  `log_id` int(11) NOT NULL,
  `legacy_pemasukan_id` int(11) NOT NULL,
  `legacy_idtrx_hash` char(64) NOT NULL,
  `id_pelanggan` int(11) NOT NULL,
  `base_amount` int(11) NOT NULL,
  `amount` int(11) NOT NULL,
  `ambiguity_class` varchar(64) NOT NULL,
  `status` enum('quarantined','released') NOT NULL DEFAULT 'quarantined',
  `evidence_key_hash` char(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `released_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`account`,`log_id`,`legacy_pemasukan_id`),
  KEY `idx_legacy_log` (`log_id`),
  KEY `idx_legacy_pel_base` (`id_pelanggan`,`base_amount`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_callback_allocations` (
  `account` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `provider` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `provider_ref` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `provider_ref_hash` char(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `target_id` bigint(20) DEFAULT NULL,
  `id_pelanggan` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `amount_base` bigint(20) DEFAULT NULL,
  `amount_expected` bigint(20) DEFAULT NULL,
  `amount_paid` bigint(20) DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'IDR',
  `state` varchar(16) NOT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `origin` varchar(16) NOT NULL DEFAULT 'callback',
  `merchant_account` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `authoritative_txn_id` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  PRIMARY KEY (`account`,`provider`,`provider_ref_hash`),
  UNIQUE KEY `uq_auth_txn` (`account`,`authoritative_txn_id`),
  KEY `idx_target` (`target_id`),
  KEY `idx_state` (`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_callback_retry_queue` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `account` varchar(191) NOT NULL,
  `provider` varchar(32) NOT NULL,
  `provider_ref` varchar(191) NOT NULL,
  `provider_ref_hash` char(64) NOT NULL,
  `payload_json` text NOT NULL,
  `signature_verified` tinyint(1) NOT NULL DEFAULT 0,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `state` varchar(16) NOT NULL DEFAULT 'pending',
  `next_attempt_at` datetime NOT NULL,
  `last_reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `lease_owner` varchar(64) DEFAULT NULL,
  `lease_until` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_retry` (`account`,`provider`,`provider_ref_hash`),
  KEY `idx_due` (`state`,`next_attempt_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_effect_outbox` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `log_id` bigint(20) unsigned NOT NULL,
  `source` enum('qris','manual') NOT NULL DEFAULT 'qris',
  `kind` enum('mikrotik','wa','email') NOT NULL,
  `target` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`payload`)),
  `status` enum('pending','sending','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `next_attempt_at` timestamp NULL DEFAULT NULL,
  `last_error` varchar(255) DEFAULT NULL,
  `message_id` varchar(128) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `sent_at` timestamp NULL DEFAULT NULL,
  `claimed_at` timestamp NULL DEFAULT NULL,
  `claim_token` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_effect_source_log_kind_target` (`source`,`log_id`,`kind`,`target`),
  KEY `idx_effect_due` (`status`,`next_attempt_at`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_effect_failed_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `outbox_id` bigint(20) unsigned NOT NULL,
  `log_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `kind` varchar(32) NOT NULL DEFAULT '',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_error` varchar(255) DEFAULT NULL,
  `failed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_failed_outbox` (`outbox_id`),
  KEY `idx_failed_at` (`failed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_effect_worker_heartbeat` (
  `kind` varchar(32) NOT NULL,
  `last_flush_at` timestamp NULL DEFAULT NULL,
  `last_stats` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_alert_outbox` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `log_id` bigint(20) unsigned NOT NULL,
  `wa_number` varchar(32) NOT NULL,
  `message` varchar(1000) NOT NULL,
  `status` enum('pending','sending','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
  `claimed_at` timestamp NULL DEFAULT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_error` varchar(255) DEFAULT NULL,
  `message_id` varchar(128) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `sent_at` timestamp NULL DEFAULT NULL,
  `claim_token` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_alert_log` (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_mikrotik_provisioning` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_pelanggan` int(11) NOT NULL,
  `log_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `source` enum('qris','manual') NOT NULL DEFAULT 'qris',
  `router` varchar(255) NOT NULL,
  `username` varchar(255) NOT NULL DEFAULT '',
  `desired_profile` varchar(255) NOT NULL,
  `generation` int(11) NOT NULL,
  `status` enum('pending','active','failed','overridden','superseded') NOT NULL DEFAULT 'pending',
  `last_known_profile` varchar(255) DEFAULT NULL,
  `live_profile` varchar(255) DEFAULT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_error` varchar(255) DEFAULT NULL,
  `operator_note` varchar(255) DEFAULT NULL,
  `force_next` tinyint(4) NOT NULL DEFAULT 0,
  `requeue_count` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `verified_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_prov_pelanggan_gen` (`id_pelanggan`,`generation`),
  KEY `idx_prov_pelanggan_status` (`id_pelanggan`,`status`),
  KEY `idx_prov_log` (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_merchant_registry` (
  `merchant_id` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `name_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `display_name` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `is_default` tinyint(4) NOT NULL DEFAULT 0,
  `created_at_utc` datetime DEFAULT NULL,
  `provenance` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`merchant_id`),
  KEY `idx_merchant_name_hash` (`name_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_merchant_alias` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `merchant_id` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `alias_name` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `alias_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `kind` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'alias',
  `valid_from_utc` datetime DEFAULT NULL,
  `valid_to_utc` datetime DEFAULT NULL,
  `provenance` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_alias_hash` (`alias_hash`),
  KEY `idx_alias_merchant` (`merchant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_merchant_tenant` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `merchant_id` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `tenant_key` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `provenance` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `created_at_utc` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tenant_merchant` (`tenant_key`,`merchant_id`),
  KEY `idx_tenant_merchant` (`merchant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_evidence_bindings` (
  `evidence_key` varchar(191) NOT NULL,
  `log_id` bigint(20) NOT NULL,
  `target_id` bigint(20) NOT NULL,
  `action` varchar(16) NOT NULL,
  `bound_by` varchar(64) NOT NULL DEFAULT '',
  `bound_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`evidence_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `qris_evidence_watch` (
  `digits` varchar(32) NOT NULL,
  `account` varchar(64) NOT NULL DEFAULT '',
  `provider` varchar(16) NOT NULL,
  `log_id` int(11) NOT NULL,
  `target_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`digits`,`account`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_legacy_deny_meta` (
  `id` tinyint(4) NOT NULL,
  `version` int(11) NOT NULL,
  `synced_at` datetime NOT NULL,
  `source` varchar(64) NOT NULL DEFAULT '',
  `total_count` int(11) NOT NULL,
  `digest` char(64) NOT NULL DEFAULT '',
  `generation` int(11) NOT NULL DEFAULT 1,
  `source_epoch` bigint(20) NOT NULL DEFAULT 0,
  `note` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_legacy_deny_sync_log` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `generation` int(11) NOT NULL,
  `source_epoch` bigint(20) NOT NULL DEFAULT 0,
  `version` int(11) NOT NULL,
  `digest` char(64) NOT NULL,
  `total_count` int(11) NOT NULL,
  `synced_at` datetime NOT NULL,
  `source` varchar(64) NOT NULL DEFAULT '',
  `note` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_generation` (`generation`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS `paylist_legacy_deny_total` (
  `total` bigint(20) NOT NULL,
  `note` varchar(64) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`total`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ===== 2) ALTER tabel lama (aditif, kolom nullable/default, indeks non-unik) =====
ALTER TABLE `proforma` ADD COLUMN IF NOT EXISTS `expired_at` datetime DEFAULT NULL AFTER `kode_unik`;
ALTER TABLE `proforma` ADD COLUMN IF NOT EXISTS `code_retired_at` datetime DEFAULT NULL AFTER `expired_at`;
ALTER TABLE `proforma` ADD COLUMN IF NOT EXISTS `merchant_id_snapshot` varchar(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `code_retired_at`;
ALTER TABLE `proforma` ADD COLUMN IF NOT EXISTS `merchant_snapshot_at_utc` datetime DEFAULT NULL AFTER `merchant_id_snapshot`;
ALTER TABLE `proforma` ADD COLUMN IF NOT EXISTS `merchant_snapshot_source` varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `merchant_snapshot_at_utc`;
ALTER TABLE `proforma` ADD COLUMN IF NOT EXISTS `retention_days_snapshot` int(11) DEFAULT NULL AFTER `merchant_snapshot_source`;
ALTER TABLE `proforma` ADD COLUMN IF NOT EXISTS `retention_config_version_snapshot` int(11) DEFAULT NULL AFTER `retention_days_snapshot`;
ALTER TABLE `proforma` ADD COLUMN IF NOT EXISTS `retention_deadline_utc` datetime DEFAULT NULL AFTER `retention_config_version_snapshot`;
ALTER TABLE `proforma` ADD COLUMN IF NOT EXISTS `retention_snapshot_source` varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `retention_deadline_utc`;
ALTER TABLE `proforma` ADD INDEX IF NOT EXISTS `idx_a40_proforma_idtrx` (`idtrx`);
ALTER TABLE `qris_notif_log` ADD COLUMN IF NOT EXISTS `spent_of_log_id` bigint(20) unsigned DEFAULT NULL AFTER `applied_at`;
ALTER TABLE `qris_notif_log` ADD COLUMN IF NOT EXISTS `rematch_count` int(11) NOT NULL DEFAULT 0 AFTER `payload_json`;
ALTER TABLE `qris_notif_log` ADD COLUMN IF NOT EXISTS `last_rematch_at` datetime DEFAULT NULL AFTER `rematch_count`;
ALTER TABLE `qris_notif_log` ADD COLUMN IF NOT EXISTS `rematched_by` varchar(64) DEFAULT NULL AFTER `last_rematch_at`;
ALTER TABLE `qris_notif_log` ADD COLUMN IF NOT EXISTS `receipt_ref` varchar(64) DEFAULT NULL AFTER `rematched_by`;
ALTER TABLE `qris_notif_log` ADD INDEX IF NOT EXISTS `idx_receipt_ref` (`receipt_ref`);
ALTER TABLE `pemasukan` ADD INDEX IF NOT EXISTS `idx_a40_ledger_manual` (`metode`,`tanggal_pembayaran`,`id_pelanggan`);
ALTER TABLE `pemasukan` ADD INDEX IF NOT EXISTS `idx_a40_pemasukan_idtrx` (`idtrx`);

-- ===== 3) Seed minimum aman (INSERT IGNORE: baris ada tidak ditimpa;
-- nilai persisnya di-assert fail-fast di gerbang A70-SEED-GATE di
-- bawah, sebelum seksi 4 trigger; verifikasi read-only sesudah
-- eksekusi memakai audit70-verify-v2new.sql) =====
-- Satu tangkapan timestamp untuk seluruh seed: pasangan
-- retention config/history dan deny meta/log wajib persis sama.
SET @a70_seed_utc = UTC_TIMESTAMP();
SET @a70_seed_now = NOW();
-- writer fence: min=1 (inert), epoch awal 1.
INSERT IGNORE INTO `paylist_writer_fence` (id, min_writer_version, fence_epoch, updated_at_utc, updated_by)
  VALUES (1, 1, 1, @a70_seed_utc, 'audit68-seed');
-- alert mati, nomor kosong (nomor owner belum diberikan; enabled=0 fail-closed).
INSERT IGNORE INTO `qris_alert_config` (id, wa_number, enabled, updated_by)
  VALUES (1, '', 0, 'audit68-seed');
-- retensi default owner 30 hari v1 saja; baris merchant fixture TIDAK disalin.
INSERT IGNORE INTO `paylist_retention_config`
  (merchant_key, merchant_id, retention_days, updated_at_utc, updated_by, config_version, effective_from_utc)
  VALUES ('default', '__default__', 30, @a70_seed_utc, 'audit68-seed', 1, @a70_seed_utc);
INSERT IGNORE INTO `paylist_retention_config_history`
  (merchant_id, config_version, retention_days, effective_from_utc, updated_by)
  VALUES ('__default__', 1, 30, @a70_seed_utc, 'audit68-seed');
-- deny-list kosong terdefinisi: meta + log generasi 1, digest sha256(''),
-- total 0. Tanpa baris ini alokator/guard melempar fail-closed; dengan baris
-- ini himpunan kosong sah TETAPI kesegaran synced_at kedaluwarsa 24 jam
-- (age>86400 ditolak) -- mekanisme sync produksi wajib ada sebelum port.
INSERT IGNORE INTO `paylist_legacy_deny_meta`
  (id, version, synced_at, source, total_count, digest, generation, source_epoch, note)
  VALUES (1, 1, @a70_seed_now, 'audit68-empty', 0, 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 1, 1, 'deny kosong awal audit68');
INSERT IGNORE INTO `paylist_legacy_deny_sync_log`
  (generation, version, digest, total_count, synced_at, source, note, source_epoch)
  VALUES (1, 1, 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 0, @a70_seed_now, 'audit68-empty', 'deny kosong awal audit68', 1);
-- Semua tabel kandidat lain lahir KOSONG: merchant registry/alias/tenant,
-- evidence, deny_total, tombstone_total, claims, generations, callback,
-- effect/alert outbox, heartbeat, manual, mikrotik. Tanpa backfill.

-- ===== 3b) A70-SEED-GATE: assert fail-fast SEBELUM trigger dibuat
-- ulang (review 7747962626). Setiap assert menulis 1 ke tabel
-- temporer ber-CHECK(ok=1); nilai 0/NULL = error = klien berhenti
-- (tanpa --force) SEBELUM satu pun DROP TRIGGER seksi 4 berjalan.
-- Baris SELECT penanda sebelum tiap assert menunjukkan gerbang
-- terakhir yang dicapai pada log eksekusi. Perbandingan string
-- memakai BINARY agar spasi akhir/case tidak lolos lewat collation
-- PAD SPACE / ci. Umur seed dibatasi jendela TTL deny 24 jam:
-- seed basi/masa depan tidak diberkati gerbang ini.
DROP TEMPORARY TABLE IF EXISTS `a70_seed_assert`;
CREATE TEMPORARY TABLE `a70_seed_assert` (ok tinyint NOT NULL CHECK (ok = 1));
SELECT 'A70-SEED-GATE 1/9 writer_fence' AS gate;
INSERT INTO `a70_seed_assert` SELECT COALESCE((
  (SELECT COUNT(*) FROM `paylist_writer_fence`) = 1
  AND (SELECT COUNT(*) FROM `paylist_writer_fence`
        WHERE id = 1 AND min_writer_version = 1 AND fence_epoch = 1
          AND BINARY updated_by = BINARY 'audit68-seed'
          AND updated_at_utc IS NOT NULL
          AND TIMESTAMPDIFF(SECOND, updated_at_utc, UTC_TIMESTAMP())
              BETWEEN -300 AND 86400) = 1), 0);
SELECT 'A70-SEED-GATE 2/9 alert_config mati' AS gate;
INSERT INTO `a70_seed_assert` SELECT COALESCE((
  (SELECT COUNT(*) FROM `qris_alert_config`) = 1
  AND (SELECT COUNT(*) FROM `qris_alert_config`
        WHERE id = 1 AND enabled = 0
          AND BINARY wa_number = BINARY ''
          AND BINARY updated_by = BINARY 'audit68-seed') = 1), 0);
SELECT 'A70-SEED-GATE 3/9 retention_config __default__ 30 hari v1' AS gate;
INSERT INTO `a70_seed_assert` SELECT COALESCE((
  (SELECT COUNT(*) FROM `paylist_retention_config`) = 1
  AND (SELECT COUNT(*) FROM `paylist_retention_config`
        WHERE BINARY merchant_key = BINARY 'default'
          AND BINARY merchant_id = BINARY '__default__'
          AND retention_days = 30 AND config_version = 1
          AND BINARY updated_by = BINARY 'audit68-seed'
          AND updated_at_utc IS NOT NULL
          AND effective_from_utc = updated_at_utc
          AND TIMESTAMPDIFF(SECOND, effective_from_utc, UTC_TIMESTAMP())
              BETWEEN -300 AND 86400) = 1), 0);
SELECT 'A70-SEED-GATE 4/9 retention_history cocok config (nilai+timestamp)' AS gate;
INSERT INTO `a70_seed_assert` SELECT COALESCE((
  (SELECT COUNT(*) FROM `paylist_retention_config_history`) = 1
  AND (SELECT COUNT(*) FROM `paylist_retention_config_history` h
         JOIN `paylist_retention_config` c
           ON BINARY c.merchant_id = BINARY h.merchant_id
          AND c.config_version = h.config_version
        WHERE BINARY h.merchant_id = BINARY '__default__'
          AND h.config_version = 1 AND h.retention_days = 30
          AND c.retention_days = h.retention_days
          AND h.effective_from_utc = c.effective_from_utc
          AND BINARY h.updated_by = BINARY 'audit68-seed') = 1), 0);
SELECT 'A70-SEED-GATE 5/9 deny meta seed kosong persis' AS gate;
INSERT INTO `a70_seed_assert` SELECT COALESCE((
  (SELECT COUNT(*) FROM `paylist_legacy_deny_meta`) = 1
  AND (SELECT COUNT(*) FROM `paylist_legacy_deny_meta`
        WHERE id = 1 AND version = 1 AND generation = 1
          AND source_epoch = 1 AND total_count = 0
          AND BINARY digest = BINARY SHA2('', 256)
          AND BINARY source = BINARY 'audit68-empty'
          AND BINARY note = BINARY 'deny kosong awal audit68'
          AND TIMESTAMPDIFF(SECOND, synced_at, NOW())
              BETWEEN -300 AND 86400) = 1), 0);
SELECT 'A70-SEED-GATE 6/9 deny total kosong + digest kanonik cocok meta' AS gate;
INSERT INTO `a70_seed_assert` SELECT COALESCE((
  (SELECT COUNT(*) FROM `paylist_legacy_deny_total`) = 0
  AND (SELECT COUNT(*) FROM `paylist_legacy_deny_meta` m
        WHERE m.id = 1
          AND m.total_count = (SELECT COUNT(*) FROM `paylist_legacy_deny_total`)
          AND BINARY m.digest = BINARY SHA2(COALESCE((
                SELECT GROUP_CONCAT(total ORDER BY total SEPARATOR ',')
                  FROM `paylist_legacy_deny_total`), ''), 256)) = 1), 0);
SELECT 'A70-SEED-GATE 7/9 deny sync log = meta (generation/digest/count/epoch/timestamp)' AS gate;
INSERT INTO `a70_seed_assert` SELECT COALESCE((
  (SELECT COUNT(*) FROM `paylist_legacy_deny_sync_log`) = 1
  AND (SELECT MAX(generation) FROM `paylist_legacy_deny_sync_log`)
      = (SELECT generation FROM `paylist_legacy_deny_meta` WHERE id = 1)
  AND (SELECT COUNT(*) FROM `paylist_legacy_deny_sync_log` l
         JOIN `paylist_legacy_deny_meta` m ON m.id = 1
        WHERE l.generation = m.generation AND l.version = m.version
          AND l.total_count = m.total_count
          AND l.source_epoch = m.source_epoch
          AND BINARY l.digest = BINARY m.digest
          AND BINARY l.source = BINARY m.source
          AND BINARY l.note = BINARY m.note
          AND l.synced_at = m.synced_at) = 1), 0);
SELECT 'A70-SEED-GATE 8/9 merchant registry/alias/tenant lahir kosong' AS gate;
INSERT INTO `a70_seed_assert` SELECT COALESCE((
  (SELECT COUNT(*) FROM `paylist_merchant_registry`) = 0
  AND (SELECT COUNT(*) FROM `paylist_merchant_alias`) = 0
  AND (SELECT COUNT(*) FROM `paylist_merchant_tenant`) = 0), 0);
SELECT 'A70-SEED-GATE 9/9 tabel klaim/binding/callback lahir kosong' AS gate;
INSERT INTO `a70_seed_assert` SELECT COALESCE((
  (SELECT COUNT(*) FROM `qris_callback_allocations`) = 0
  AND (SELECT COUNT(*) FROM `qris_event_claims`) = 0
  AND (SELECT COUNT(*) FROM `qris_spent_claims`) = 0
  AND (SELECT COUNT(*) FROM `qris_receipt_claims`) = 0
  AND (SELECT COUNT(*) FROM `qris_evidence_bindings`) = 0
  AND (SELECT COUNT(*) FROM `qris_evidence_watch`) = 0
  AND (SELECT COUNT(*) FROM `qris_allocation_generations`) = 0), 0);
DROP TEMPORARY TABLE `a70_seed_assert`;
SELECT 'A70-SEED-GATE PASS 9/9 -- lanjut seksi 4 trigger' AS gate;

-- ===== 4) Trigger 73: tabel kandidat dulu, legacy terakhir =====
-- DROP+CREATE di bawah fence jendela; badan persis deV2.
-- trigger kandidat: 47
DROP TRIGGER IF EXISTS `trg_a57_tomb_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a57_tomb_del` BEFORE DELETE ON `paylist_code_tombstone` FOR EACH ROW
BEGIN IF (SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)>=2 AND COALESCE(@paylist_writer_version,0)<(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK writer lama ditolak: generasi writer < fence (klaim/tombstone-aware wajib)'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_1cc35ea432`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_1cc35ea432` BEFORE INSERT ON `paylist_code_tombstone` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_649d40fa56`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_649d40fa56` BEFORE UPDATE ON `paylist_code_tombstone` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_8002fd7065`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_8002fd7065` BEFORE DELETE ON `paylist_code_tombstone` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a57_legacy_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a57_legacy_del` BEFORE DELETE ON `paylist_legacy_tombstone_total` FOR EACH ROW
BEGIN IF (SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)>=2 AND COALESCE(@paylist_writer_version,0)<(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK writer lama ditolak: generasi writer < fence (klaim/tombstone-aware wajib)'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_9836e5c372`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_9836e5c372` BEFORE UPDATE ON `paylist_legacy_tombstone_total` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_9d5e37c832`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_9d5e37c832` BEFORE INSERT ON `paylist_legacy_tombstone_total` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_ac380ac919`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_ac380ac919` BEFORE DELETE ON `paylist_legacy_tombstone_total` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a59_f_alias_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a59_f_alias_del` BEFORE DELETE ON `paylist_merchant_alias` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a59_f_alias_ins`;
DELIMITER ;;
CREATE TRIGGER `trg_a59_f_alias_ins` BEFORE INSERT ON `paylist_merchant_alias` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a59_f_alias_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a59_f_alias_upd` BEFORE UPDATE ON `paylist_merchant_alias` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_580e7d321f`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_580e7d321f` BEFORE UPDATE ON `paylist_merchant_registry` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_6b9db8b208`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_6b9db8b208` BEFORE INSERT ON `paylist_merchant_registry` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_af0bb892aa`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_af0bb892aa` BEFORE DELETE ON `paylist_merchant_registry` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_registry_immutable`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_registry_immutable` BEFORE UPDATE ON `paylist_merchant_registry` FOR EACH ROW
BEGIN
  IF NOT (NEW.merchant_id <=> OLD.merchant_id) OR NOT (NEW.name_hash <=> OLD.name_hash) OR NOT (NEW.is_default <=> OLD.is_default) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='MERCHANT-REGISTRY-IMMUTABLE';
  END IF;
END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a60_f_tenant_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a60_f_tenant_del` BEFORE DELETE ON `paylist_merchant_tenant` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a60_f_tenant_ins`;
DELIMITER ;;
CREATE TRIGGER `trg_a60_f_tenant_ins` BEFORE INSERT ON `paylist_merchant_tenant` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a60_f_tenant_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a60_f_tenant_upd` BEFORE UPDATE ON `paylist_merchant_tenant` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_49ed83d30f`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_49ed83d30f` BEFORE DELETE ON `paylist_retention_config` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_576885899f`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_576885899f` BEFORE UPDATE ON `paylist_retention_config` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_e42d47f929`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_e42d47f929` BEFORE INSERT ON `paylist_retention_config` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a60_f_hist_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a60_f_hist_del` BEFORE DELETE ON `paylist_retention_config_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a60_f_hist_ins`;
DELIMITER ;;
CREATE TRIGGER `trg_a60_f_hist_ins` BEFORE INSERT ON `paylist_retention_config_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a60_f_hist_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a60_f_hist_upd` BEFORE UPDATE ON `paylist_retention_config_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_fence_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_fence_del` BEFORE DELETE ON `paylist_writer_fence` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_fence_ins`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_fence_ins` BEFORE INSERT ON `paylist_writer_fence` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_fence_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_fence_upd` BEFORE UPDATE ON `paylist_writer_fence` FOR EACH ROW
BEGIN
  IF NEW.min_writer_version < OLD.min_writer_version AND COALESCE(@paylist_writer_version,0) < OLD.min_writer_version THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK';
  END IF;
END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_017f18c0d1`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_017f18c0d1` BEFORE UPDATE ON `qris_allocation_generations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_12202fd6d0`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_12202fd6d0` BEFORE DELETE ON `qris_allocation_generations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_d890825ccc`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_d890825ccc` BEFORE INSERT ON `qris_allocation_generations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_gen_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_gen_del` BEFORE DELETE ON `qris_allocation_generations` FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger generasi alokasi append-only: DELETE ditolak';;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_gen_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_gen_upd` BEFORE UPDATE ON `qris_allocation_generations` FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger generasi alokasi append-only: UPDATE ditolak';;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_cb_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_cb_del` BEFORE DELETE ON `qris_callback_allocations` FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'binding alokasi callback immutable: DELETE ditolak';;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a71_cb_identity_ins`;
DELIMITER ;;
CREATE TRIGGER `trg_a71_cb_identity_ins` BEFORE INSERT ON `qris_callback_allocations` FOR EACH ROW
BEGIN
    -- Audit71: tolak identity invalid sejak INSERT (whitespace di mana
    -- pun, non-ASCII, alfabet di luar kontrak provider). Kolom
    -- identity utf8mb4_bin + domain tervalidasi ini membuat kunci
    -- unik (account, authoritative_txn_id) byte-exact: varian case
    -- adalah kunci beda (selaras perbandingan persis aplikasi),
    -- varian spasi tidak dapat lahir sehingga PAD SPACE utf8mb4_bin
    -- tidak lagi mengaburkan semantik. authoritative NULL/'' =
    -- belum terikat (binding awal lewat UPDATE terverifikasi).
    IF NOT (BINARY NEW.account REGEXP '\\A[A-Za-z0-9][A-Za-z0-9._:/@-]*\\z')
       OR NOT (BINARY NEW.provider REGEXP '\\A[A-Za-z][A-Za-z0-9_-]*\\z')
       OR NOT (BINARY NEW.provider_ref REGEXP '\\A[A-Za-z0-9][A-Za-z0-9._:/-]*\\z')
       OR NOT (BINARY NEW.provider_ref_hash REGEXP '\\A[0-9a-f]{64}\\z')
       OR (NEW.merchant_account IS NOT NULL
           AND NOT (BINARY NEW.merchant_account REGEXP '\\A[A-Za-z0-9][A-Za-z0-9._:/@-]*\\z'))
       OR (NEW.id_pelanggan IS NOT NULL
           AND BINARY NEW.id_pelanggan <> BINARY ''
           AND NOT (BINARY NEW.id_pelanggan REGEXP '\\A[A-Za-z0-9][A-Za-z0-9._:/-]*\\z'))
       OR (NEW.authoritative_txn_id IS NOT NULL
           AND BINARY NEW.authoritative_txn_id <> BINARY ''
           AND NOT (BINARY NEW.authoritative_txn_id REGEXP '\\A[A-Za-z0-9][A-Za-z0-9._:/-]*\\z')) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'identity binding callback tidak valid: whitespace/alfabet di luar kontrak provider';
    END IF;
  END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_cb_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_cb_upd` BEFORE UPDATE ON `qris_callback_allocations` FOR EACH ROW
BEGIN
    -- Audit71: identity immutable byte-aware. Binding awal dari NULL
    -- (authoritative juga dari '' legacy = belum terikat, kontrak
    -- aplikasi) boleh; ubah/hapus sesudah terikat ditolak byte persis
    -- termasuk nullable. Tanpa normalisasi case: aplikasi trim lalu
    -- membandingkan string persis (!==), jadi whitespace tepi dan
    -- alfabet di luar kontrak provider ditolak, bukan dikanonikkan.
    IF BINARY OLD.state = BINARY 'settled'
       AND (NOT (BINARY NEW.state <=> BINARY OLD.state)
            OR NOT (NEW.amount_paid <=> OLD.amount_paid)) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'binding callback settled immutable';
    END IF;
    IF NOT (BINARY NEW.account <=> BINARY OLD.account)
       OR NOT (BINARY NEW.provider <=> BINARY OLD.provider)
       OR NOT (BINARY NEW.provider_ref <=> BINARY OLD.provider_ref)
       OR NOT (BINARY NEW.provider_ref_hash <=> BINARY OLD.provider_ref_hash)
       OR NOT (BINARY NEW.origin <=> BINARY OLD.origin)
       OR NOT (BINARY NEW.currency <=> BINARY OLD.currency)
       OR NOT (BINARY NEW.merchant_account <=> BINARY OLD.merchant_account)
       OR (OLD.target_id IS NOT NULL AND NOT (NEW.target_id <=> OLD.target_id))
       OR (OLD.id_pelanggan IS NOT NULL
           AND NOT (BINARY NEW.id_pelanggan <=> BINARY OLD.id_pelanggan))
       OR (OLD.amount_base IS NOT NULL AND NOT (NEW.amount_base <=> OLD.amount_base))
       OR (OLD.amount_expected IS NOT NULL
           AND NOT (NEW.amount_expected <=> OLD.amount_expected))
       OR (OLD.authoritative_txn_id IS NOT NULL
           AND BINARY OLD.authoritative_txn_id <> BINARY ''
           AND NOT (BINARY NEW.authoritative_txn_id
                    <=> BINARY OLD.authoritative_txn_id))
       OR NEW.created_at <> OLD.created_at THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'field immutable binding callback tidak dapat diubah';
    END IF;
    IF (OLD.authoritative_txn_id IS NULL
        OR BINARY OLD.authoritative_txn_id = BINARY '')
       AND NOT (BINARY NEW.authoritative_txn_id
                <=> BINARY OLD.authoritative_txn_id)
       AND (NEW.authoritative_txn_id IS NULL
            OR NOT (BINARY NEW.authoritative_txn_id REGEXP '\\A[A-Za-z0-9][A-Za-z0-9._:/-]*\\z')) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'authoritative_txn_id tidak valid: whitespace/alfabet di luar kontrak provider';
    END IF;
    IF OLD.id_pelanggan IS NULL AND NEW.id_pelanggan IS NOT NULL
       AND NOT (BINARY NEW.id_pelanggan REGEXP '\\A[A-Za-z0-9][A-Za-z0-9._:/-]*\\z') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'id_pelanggan tidak valid: whitespace/alfabet di luar kontrak';
    END IF;
  END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_72eb2b61dc`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_72eb2b61dc` BEFORE DELETE ON `qris_callback_allocations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_a2dec4ab29`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_a2dec4ab29` BEFORE UPDATE ON `qris_callback_allocations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_d3f73e7556`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_d3f73e7556` BEFORE INSERT ON `qris_callback_allocations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a57_claims_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a57_claims_del` BEFORE DELETE ON `qris_event_claims` FOR EACH ROW
BEGIN IF (SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)>=2 AND COALESCE(@paylist_writer_version,0)<(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK writer lama ditolak: generasi writer < fence (klaim/tombstone-aware wajib)'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_09c6c1d1bb`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_09c6c1d1bb` BEFORE DELETE ON `qris_event_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_7050ddc8e7`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_7050ddc8e7` BEFORE INSERT ON `qris_event_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_86038e7772`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_86038e7772` BEFORE UPDATE ON `qris_event_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_0dc1ad768e`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_0dc1ad768e` BEFORE DELETE ON `qris_receipt_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_35ccca3ffa`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_35ccca3ffa` BEFORE INSERT ON `qris_receipt_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_3ff66a2d2c`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_3ff66a2d2c` BEFORE UPDATE ON `qris_receipt_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_1b11e3009f`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_1b11e3009f` BEFORE DELETE ON `qris_spent_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_7c170c1028`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_7c170c1028` BEFORE INSERT ON `qris_spent_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_dd05ac8a76`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_dd05ac8a76` BEFORE UPDATE ON `qris_spent_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
-- trigger legacy: 26
DROP TRIGGER IF EXISTS `trg_a58_f_2916a74b34`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_2916a74b34` BEFORE UPDATE ON `deposit` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_50b4a56248`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_50b4a56248` BEFORE DELETE ON `deposit` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_9a3474933d`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_9a3474933d` BEFORE INSERT ON `deposit` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_0c9002b923`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_0c9002b923` BEFORE INSERT ON `payment` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_7387578a46`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_7387578a46` BEFORE DELETE ON `payment` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_payment_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_payment_upd` BEFORE UPDATE ON `payment` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
      IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NOT (NEW.status <=> OLD.status) OR NOT (NEW.tagihan <=> OLD.tagihan)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_pelanggan_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_pelanggan_del` BEFORE DELETE ON `pelanggan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_pelanggan_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_pelanggan_upd` BEFORE UPDATE ON `pelanggan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
      IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NOT (NEW.masa_aktif <=> OLD.masa_aktif) OR NOT (NEW.poin <=> OLD.poin) OR NOT (NEW.status_pembayaran <=> OLD.status_pembayaran) OR NOT (NEW.tagihan <=> OLD.tagihan)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_482722d20c`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_482722d20c` BEFORE INSERT ON `pemasukan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_733c87e930`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_733c87e930` BEFORE UPDATE ON `pemasukan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_c84737810c`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_c84737810c` BEFORE DELETE ON `pemasukan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a57_proforma_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a57_proforma_upd` BEFORE UPDATE ON `proforma` FOR EACH ROW
BEGIN IF (NEW.status='PAID' AND OLD.status<>'PAID') OR NOT (NEW.kode_unik <=> OLD.kode_unik) THEN IF (SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)>=2 AND COALESCE(@paylist_writer_version,0)<(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK writer lama ditolak: generasi writer < fence (klaim/tombstone-aware wajib)'; END IF; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_5e8c3ceb45`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_5e8c3ceb45` BEFORE INSERT ON `proforma` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_70fc8eb326`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_70fc8eb326` BEFORE DELETE ON `proforma` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_proforma_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_proforma_upd` BEFORE UPDATE ON `proforma` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
      IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NOT (NEW.status <=> OLD.status) OR NOT (NEW.kode_unik <=> OLD.kode_unik) OR NOT (NEW.tagihan <=> OLD.tagihan) OR NOT (NEW.total_tagihan <=> OLD.total_tagihan) OR NOT (NEW.router <=> OLD.router) OR NOT (NEW.expired_at <=> OLD.expired_at) OR NOT (NEW.code_retired_at <=> OLD.code_retired_at) OR NOT (NEW.merchant_id_snapshot <=> OLD.merchant_id_snapshot)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_snapshot_immutable`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_snapshot_immutable` BEFORE UPDATE ON `proforma` FOR EACH ROW
BEGIN
  IF OLD.merchant_id_snapshot IS NOT NULL AND NOT (NEW.merchant_id_snapshot <=> OLD.merchant_id_snapshot) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='MERCHANT-SNAPSHOT-IMMUTABLE';
  END IF;
END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a59_deadline_immutable`;
DELIMITER ;;
CREATE TRIGGER `trg_a59_deadline_immutable` BEFORE UPDATE ON `proforma` FOR EACH ROW
BEGIN
      IF OLD.retention_deadline_utc IS NOT NULL AND NOT (NEW.retention_deadline_utc <=> OLD.retention_deadline_utc
         AND NEW.retention_days_snapshot <=> OLD.retention_days_snapshot
         AND NEW.retention_config_version_snapshot <=> OLD.retention_config_version_snapshot) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='RETENTION-DEADLINE-IMMUTABLE';
      END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_log_del`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_log_del` BEFORE DELETE ON `qris_notif_log` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_log_ins`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_log_ins` BEFORE INSERT ON `qris_notif_log` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NEW.match_status='matched' OR NEW.applied_at IS NOT NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_log_upd`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_log_upd` BEFORE UPDATE ON `qris_notif_log` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
      IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NOT (NEW.match_status <=> OLD.match_status) OR NOT (NEW.applied_at <=> OLD.applied_at) OR NOT (NEW.amount <=> OLD.amount) OR NOT (NEW.matched_id_proforma <=> OLD.matched_id_proforma)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_df85f0213f`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_df85f0213f` BEFORE UPDATE ON `saldo_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_edb4430e53`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_edb4430e53` BEFORE INSERT ON `saldo_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_f36859058e`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_f36859058e` BEFORE DELETE ON `saldo_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_56e3e2e670`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_56e3e2e670` BEFORE INSERT ON `saldo_mitra` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_9b9f54dfed`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_9b9f54dfed` BEFORE UPDATE ON `saldo_mitra` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_f_a21f69878d`;
DELIMITER ;;
CREATE TRIGGER `trg_a58_f_a21f69878d` BEFORE DELETE ON `saldo_mitra` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END;;
DELIMITER ;
