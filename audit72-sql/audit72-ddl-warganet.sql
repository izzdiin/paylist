-- Audit72 REVISI WG: validasi identity full-string ketat
-- (review 7754730891). Basis audit71 SHA256 7b87781dd166bc431a4494e79869a4f33f3398435992063c101ab10ce43f8476.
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
-- exact-version 10.11.14 ada di bukti audit72. Berkas ini
-- BUKAN izin eksekusi produksi.
-- Audit68 Warganet — DDL konsolidasi aditif Paylist (SATU berkas)
-- Audit71 item 1 REVISI: immutable callback identity (review
-- 7752367061 butir P0 + keputusan owner 7752473437 butir 1).
-- Basis: audit68-ddl-warganet.sql SHA256
-- dd3fa64d60f2fd170977be33ba4f438772a6b6e42795b668aea016312a99f8e0.
-- Diff HANYA pada tabel paylist_callback_allocations: (1) kolom
-- identity eksplisit utf8mb4_bin (sebelumnya uca1400_ai_ci tabel:
-- varian case/aksen/spasi akhir = kunci sama, tidak selaras
-- perbandingan persis aplikasi), (2) badan trg_a58_cb_upd
-- byte-aware termasuk authoritative_txn_id + nullable, binding
-- awal dari NULL (authoritative juga '' legacy) boleh, ubah/hapus
-- sesudah terikat ditolak, (3) trigger baru
-- trg_a71_cb_identity_ins menolak whitespace/identity invalid
-- sejak INSERT. Jumlah trigger 73 -> 74. Tanpa normalisasi case.
-- Hash revisi WAJIB review independen + rehearsal MariaDB
-- 10.11.14 persis sebelum eksekusi; berkas ini BUKAN izin eksekusi.
-- Sumber: SHOW CREATE TABLE / information_schema.TRIGGERS staging
--   warganet_staging (laptopgrt2, MariaDB 11.8.9) 15 Des 2026,
--   HANYA cakupan audit67-migrasi.md §2-§4 Warganet:
--   31 tabel baru, kolom/indeks tabel lama, 73 trigger.
-- Target: DB warganet produksi, MariaDB 10.11.14 (uca1400 didukung).
-- Sifat: aditif + idempoten (CREATE TABLE IF NOT EXISTS,
--   ADD COLUMN/INDEX IF NOT EXISTS, seed INSERT IGNORE + assert,
--   DROP TRIGGER IF EXISTS + CREATE TRIGGER di bawah fence).
--   Tanpa DROP TABLE/COLUMN, tanpa backfill, tanpa fixture staging,
--   tanpa secret. AUTO_INCREMENT staging dibuang (tabel lahir kosong).
-- Seed minimum aman: alert enabled=0 wa_number='' (nomor owner diisi
--   sebelum enabled=1), writer_fence id=1 min_writer_version=1
--   fence_epoch=0, retention __default__ 30 hari config_version=1
--   + 1 baris history v1. Tabel lain kosong (fail-closed).
--   Seed lama yang nilainya berbeda = assert CHECK gagal dan klien
--   berhenti (jangan pakai --force); jangan ditimpa diam-diam.
-- Prasyarat eksekusi: jendela maintenance + fence, backup+restore
--   drill PASS, preflight PASS. File ini sendiri BUKAN izin eksekusi.
-- Jalankan dengan klien mariadb tanpa --force, DB tujuan dipilih
--   eksplisit oleh operator (tidak ada USE di berkas ini).

SET NAMES utf8mb4;
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION collation_connection = 'utf8mb4_uca1400_ai_ci';

-- ============================================================
-- 1) 31 tabel baru (urutan audit67-migrasi.md §5.2 langkah 3)
-- ============================================================

-- tabel baru: paylist_writer_fence
CREATE TABLE IF NOT EXISTS `paylist_writer_fence` (
  `id` tinyint(4) NOT NULL,
  `min_writer_version` int(11) NOT NULL DEFAULT 1,
  `fence_epoch` bigint(20) NOT NULL DEFAULT 0,
  `updated_at_utc` datetime DEFAULT NULL,
  `updated_by` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_alert_config
CREATE TABLE IF NOT EXISTS `paylist_alert_config` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `wa_number` varchar(32) NOT NULL DEFAULT '',
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `updated_by` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_retention_config
CREATE TABLE IF NOT EXISTS `paylist_retention_config` (
  `merchant_key` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `merchant_id` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `retention_days` int(11) NOT NULL,
  `updated_at_utc` datetime DEFAULT NULL,
  `updated_by` varchar(64) DEFAULT NULL,
  `config_version` int(11) NOT NULL DEFAULT 1,
  `effective_from_utc` datetime DEFAULT NULL,
  PRIMARY KEY (`merchant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_retention_config_history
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_event_claims
CREATE TABLE IF NOT EXISTS `paylist_event_claims` (
  `account` varchar(64) NOT NULL,
  `event_key` char(64) NOT NULL,
  `amount` bigint(20) NOT NULL,
  `log_id` bigint(20) NOT NULL,
  `target_id` int(11) NOT NULL,
  `receipt_ref` varchar(64) DEFAULT NULL,
  `fingerprint_hash` char(64) NOT NULL,
  `claim_kind` varchar(32) NOT NULL DEFAULT 'event',
  `evidence_key_hash` char(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`account`,`event_key`),
  KEY `idx_event_log` (`log_id`),
  KEY `idx_event_target` (`target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_spent_claims
CREATE TABLE IF NOT EXISTS `paylist_spent_claims` (
  `account` varchar(64) NOT NULL,
  `amount` bigint(20) NOT NULL,
  `identity_key` varchar(191) NOT NULL,
  `receipt_ref` varchar(64) DEFAULT NULL,
  `fingerprint_hash` char(64) NOT NULL,
  `log_id` bigint(20) NOT NULL,
  `payment_id` int(11) DEFAULT NULL,
  `idtrx` varchar(255) DEFAULT NULL,
  `claimed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`account`,`amount`,`identity_key`),
  KEY `idx_spent_claim_log` (`log_id`),
  KEY `idx_spent_claim_idtrx` (`idtrx`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_spent_amount_locks
CREATE TABLE IF NOT EXISTS `paylist_spent_amount_locks` (
  `account` varchar(64) NOT NULL,
  `amount` bigint(20) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`account`,`amount`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_receipt_claims
CREATE TABLE IF NOT EXISTS `paylist_receipt_claims` (
  `receipt_ref` varchar(64) NOT NULL,
  `log_id` bigint(20) unsigned NOT NULL,
  `claimed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `account` varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`receipt_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- tabel baru: paylist_allocation_generations
CREATE TABLE IF NOT EXISTS `paylist_allocation_generations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `payment_id` int(11) NOT NULL,
  `kode_unik` int(11) DEFAULT NULL,
  `expected_nominal` int(11) DEFAULT NULL,
  `kind` varchar(32) NOT NULL,
  `allocated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_paylist_allocgen_target` (`payment_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_code_tombstone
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_legacy_tombstone_total
CREATE TABLE IF NOT EXISTS `paylist_legacy_tombstone_total` (
  `total` bigint(20) NOT NULL,
  `mod` int(11) NOT NULL,
  `origin` varchar(64) NOT NULL DEFAULT '',
  `retired_at` datetime NOT NULL,
  `note` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`total`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_manual_operations
CREATE TABLE IF NOT EXISTS `paylist_manual_operations` (
  `account` varchar(64) NOT NULL,
  `operation_key_hash` char(64) NOT NULL,
  `actor` varchar(64) NOT NULL,
  `payment_id` int(11) NOT NULL,
  `id_pelanggan` int(11) NOT NULL,
  `state` enum('bound','settled','rejected') NOT NULL DEFAULT 'bound',
  `result_code` int(11) DEFAULT NULL,
  `result_json` text DEFAULT NULL,
  `idtrx` varchar(255) DEFAULT NULL,
  `amount` bigint(20) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`operation_key_hash`),
  KEY `idx_manual_op_payment` (`payment_id`),
  KEY `idx_manual_op_state` (`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_manual_releases
CREATE TABLE IF NOT EXISTS `paylist_manual_releases` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `account` varchar(64) NOT NULL,
  `log_id` bigint(20) NOT NULL,
  `payment_id` int(11) NOT NULL,
  `evidence_key` varchar(191) NOT NULL,
  `bound_by` varchar(64) NOT NULL DEFAULT '',
  `provider` varchar(16) NOT NULL DEFAULT '',
  `amount` bigint(20) NOT NULL,
  `action` varchar(24) NOT NULL DEFAULT 'manual-release',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `consumed_at` timestamp NULL DEFAULT NULL,
  `idtrx` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_manual_release_log` (`log_id`),
  UNIQUE KEY `uq_manual_release_evidence` (`evidence_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_legacy_ambiguity
CREATE TABLE IF NOT EXISTS `paylist_legacy_ambiguity` (
  `account` varchar(64) NOT NULL,
  `ledger_key` char(64) NOT NULL,
  `id_pembayaran` int(11) NOT NULL,
  `ledger_idtrx` varchar(255) DEFAULT NULL,
  `id_pelanggan` int(11) NOT NULL,
  `base_amount` bigint(20) NOT NULL,
  `state` enum('quarantined','released') NOT NULL DEFAULT 'quarantined',
  `first_log_id` bigint(20) DEFAULT NULL,
  `evidence_key` varchar(191) DEFAULT NULL,
  `released_log_id` bigint(20) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `released_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`account`,`ledger_key`),
  KEY `idx_amb_pel_base_state` (`account`,`id_pelanggan`,`base_amount`,`state`),
  KEY `idx_amb_ledger` (`id_pembayaran`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_legacy_quarantine_claims
CREATE TABLE IF NOT EXISTS `paylist_legacy_quarantine_claims` (
  `account` varchar(64) NOT NULL,
  `log_id` bigint(20) NOT NULL,
  `legacy_pemasukan_id` int(11) NOT NULL,
  `legacy_idtrx_hash` char(64) NOT NULL,
  `id_pelanggan` int(11) NOT NULL,
  `base_amount` bigint(20) NOT NULL,
  `amount` bigint(20) NOT NULL,
  `ambiguity_class` varchar(64) NOT NULL,
  `status` enum('quarantined','released') NOT NULL DEFAULT 'quarantined',
  `payment_id` int(11) DEFAULT NULL,
  `evidence_key_hash` char(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `released_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`account`,`log_id`,`legacy_pemasukan_id`),
  KEY `idx_qc_pel_base_status` (`account`,`id_pelanggan`,`base_amount`,`status`),
  KEY `idx_qc_ledger` (`legacy_pemasukan_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_callback_allocations
CREATE TABLE IF NOT EXISTS `paylist_callback_allocations` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_callback_retry_queue
CREATE TABLE IF NOT EXISTS `paylist_callback_retry_queue` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_effect_outbox
CREATE TABLE IF NOT EXISTS `paylist_effect_outbox` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `log_id` bigint(20) unsigned NOT NULL,
  `source` enum('qris','manual') NOT NULL DEFAULT 'qris',
  `kind` enum('mikrotik','wa','email') NOT NULL,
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
  UNIQUE KEY `uq_effect_source_log_kind` (`source`,`log_id`,`kind`),
  KEY `idx_effect_due` (`status`,`next_attempt_at`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_effect_failed_log
CREATE TABLE IF NOT EXISTS `paylist_effect_failed_log` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_effect_worker_heartbeat
CREATE TABLE IF NOT EXISTS `paylist_effect_worker_heartbeat` (
  `kind` varchar(32) NOT NULL,
  `last_flush_at` timestamp NULL DEFAULT NULL,
  `last_stats` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_alert_outbox
CREATE TABLE IF NOT EXISTS `paylist_alert_outbox` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `log_id` bigint(20) unsigned NOT NULL,
  `wa_number` varchar(32) NOT NULL,
  `message` varchar(1000) NOT NULL,
  `status` enum('pending','sending','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_error` varchar(255) DEFAULT NULL,
  `message_id` varchar(128) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `sent_at` timestamp NULL DEFAULT NULL,
  `claimed_at` timestamp NULL DEFAULT NULL,
  `claim_token` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_alert_log` (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_mikrotik_provisioning
CREATE TABLE IF NOT EXISTS `paylist_mikrotik_provisioning` (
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
  `expected_prior_profile` varchar(255) DEFAULT NULL,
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_mikrotik_requeue_audit
CREATE TABLE IF NOT EXISTS `paylist_mikrotik_requeue_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `prov_id` bigint(20) unsigned NOT NULL,
  `actor` varchar(128) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `is_force` tinyint(4) NOT NULL DEFAULT 0,
  `prev_status` varchar(32) NOT NULL,
  `outbox_reset` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_requeue_audit_prov` (`prov_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_merchant_registry
CREATE TABLE IF NOT EXISTS `paylist_merchant_registry` (
  `merchant_id` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `name_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `display_name` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `is_default` tinyint(4) NOT NULL DEFAULT 0,
  `created_at_utc` datetime DEFAULT NULL,
  `provenance` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`merchant_id`),
  KEY `idx_merchant_name_hash` (`name_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_merchant_alias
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_merchant_tenant
CREATE TABLE IF NOT EXISTS `paylist_merchant_tenant` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `merchant_id` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `tenant_key` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `provenance` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `created_at_utc` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tenant_merchant` (`tenant_key`,`merchant_id`),
  KEY `idx_tenant_merchant` (`merchant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_evidence_bindings
CREATE TABLE IF NOT EXISTS `paylist_evidence_bindings` (
  `evidence_key` varchar(191) NOT NULL,
  `log_id` bigint(20) NOT NULL,
  `target_id` bigint(20) NOT NULL,
  `action` varchar(16) NOT NULL,
  `bound_by` varchar(64) NOT NULL DEFAULT '',
  `bound_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`evidence_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- tabel baru: paylist_evidence_watch
CREATE TABLE IF NOT EXISTS `paylist_evidence_watch` (
  `digits` varchar(32) NOT NULL,
  `account` varchar(64) NOT NULL DEFAULT '',
  `provider` varchar(16) NOT NULL,
  `log_id` int(11) NOT NULL,
  `target_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`digits`,`account`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_legacy_deny_meta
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_legacy_deny_sync_log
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- tabel baru: paylist_legacy_deny_total
CREATE TABLE IF NOT EXISTS `paylist_legacy_deny_total` (
  `total` bigint(20) NOT NULL,
  `note` varchar(64) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`total`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- ============================================================
-- 2) Kolom + indeks tabel lama (audit67-migrasi.md §2.1 persis,
--    definisi kolom disalin dari SHOW CREATE staging)
-- ============================================================
ALTER TABLE `payment`
  ADD COLUMN IF NOT EXISTS `expired_at` datetime DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `code_retired_at` datetime DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `merchant_id_snapshot` varchar(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `merchant_snapshot_at_utc` datetime DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `merchant_snapshot_source` varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `retention_days_snapshot` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `retention_config_version_snapshot` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `retention_deadline_utc` datetime DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `retention_snapshot_source` varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE `payment`
  ADD INDEX IF NOT EXISTS `idx_a40_payment_idtrx` (`idtrx`),
  ALGORITHM=INPLACE, LOCK=NONE;

ALTER TABLE `paylist_log`
  ADD COLUMN IF NOT EXISTS `spent_of_log_id` bigint(20) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `rematch_count` int(11) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `last_rematch_at` timestamp NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `rematched_by` varchar(64) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `receipt_ref` varchar(64) DEFAULT NULL,
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE `paylist_log`
  ADD INDEX IF NOT EXISTS `idx_receipt_ref` (`receipt_ref`),
  ADD INDEX IF NOT EXISTS `idx_a37_amount_status_applied` (`amount`,`match_status`,`applied_at`),
  ALGORITHM=INPLACE, LOCK=NONE;

ALTER TABLE `pemasukan`
  ADD INDEX IF NOT EXISTS `idx_a40_ledger_manual` (`tipe_payment`,`tanggal_pembayaran`,`id_pelanggan`),
  ADD INDEX IF NOT EXISTS `idx_a40_pemasukan_idtrx` (`idtrx`),
  ALGORITHM=INPLACE, LOCK=NONE;

-- ============================================================
-- 3) Seed minimum aman + assert (sebelum trigger, §5.2 langkah 5)
-- ============================================================
SET @a68_seed_now_utc = UTC_TIMESTAMP();
INSERT IGNORE INTO `paylist_writer_fence`
  (id, min_writer_version, fence_epoch, updated_at_utc, updated_by)
  VALUES (1, 1, 0, @a68_seed_now_utc, 'audit68-ddl');
INSERT IGNORE INTO `paylist_alert_config`
  (id, wa_number, enabled, updated_by)
  VALUES (1, '', 0, 'audit68-ddl');
INSERT IGNORE INTO `paylist_retention_config`
  (merchant_key, merchant_id, retention_days, updated_at_utc, updated_by, config_version, effective_from_utc)
  VALUES ('default', '__default__', 30, @a68_seed_now_utc, 'audit68-ddl', 1, @a68_seed_now_utc);
INSERT IGNORE INTO `paylist_retention_config_history`
  (merchant_id, config_version, retention_days, effective_from_utc, updated_by)
  VALUES ('__default__', 1, 30, @a68_seed_now_utc, 'audit68-ddl');

-- Assert: nilai seed persis; beda = CHECK gagal, eksekusi berhenti.
DROP TEMPORARY TABLE IF EXISTS `a68_seed_assert`;
CREATE TEMPORARY TABLE `a68_seed_assert` (ok tinyint NOT NULL CHECK (ok = 1));
INSERT INTO `a68_seed_assert` SELECT
  (SELECT COUNT(*) = 1 AND MIN(min_writer_version) = 1 AND MIN(fence_epoch) = 0
     FROM `paylist_writer_fence` WHERE id = 1);
INSERT INTO `a68_seed_assert` SELECT
  (SELECT COUNT(*) = 1 AND MIN(enabled) = 0 AND MIN(wa_number) = ''
     FROM `paylist_alert_config` WHERE id = 1);
INSERT INTO `a68_seed_assert` SELECT
  (SELECT COUNT(*) = 1 AND MIN(retention_days) = 30 AND MIN(config_version) = 1
     FROM `paylist_retention_config` WHERE merchant_id = '__default__');
INSERT INTO `a68_seed_assert` SELECT
  (SELECT COUNT(*) = 1 AND MIN(retention_days) = 30
     FROM `paylist_retention_config_history`
     WHERE merchant_id = '__default__' AND config_version = 1);
DROP TEMPORARY TABLE `a68_seed_assert`;

-- ============================================================
-- 4) 74 trigger (badan disalin persis staging audit72; tabel kandidat
--    dulu, tabel legacy terakhir; di bawah fence maintenance)
-- ============================================================

DROP TRIGGER IF EXISTS `trg_a58_f_30017feb58`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_30017feb58` BEFORE DELETE ON `paylist_allocation_generations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_7b2c3b4d97`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_7b2c3b4d97` BEFORE UPDATE ON `paylist_allocation_generations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_8529c867ee`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_8529c867ee` BEFORE INSERT ON `paylist_allocation_generations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_gen_del`;
DELIMITER $$
CREATE TRIGGER `trg_a58_gen_del` BEFORE DELETE ON `paylist_allocation_generations` FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger generasi alokasi append-only: DELETE ditolak'$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_gen_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a58_gen_upd` BEFORE UPDATE ON `paylist_allocation_generations` FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger generasi alokasi append-only: UPDATE ditolak'$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_cb_del`;
DELIMITER $$
CREATE TRIGGER `trg_a58_cb_del` BEFORE DELETE ON `paylist_callback_allocations` FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'binding alokasi callback immutable: DELETE ditolak'$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a71_cb_identity_ins`;
DELIMITER $$
CREATE TRIGGER `trg_a71_cb_identity_ins` BEFORE INSERT ON `paylist_callback_allocations` FOR EACH ROW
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
  END$$
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_a58_cb_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a58_cb_upd` BEFORE UPDATE ON `paylist_callback_allocations` FOR EACH ROW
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
  END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_373316811a`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_373316811a` BEFORE INSERT ON `paylist_callback_allocations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_b676c0f507`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_b676c0f507` BEFORE UPDATE ON `paylist_callback_allocations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_fd3e993404`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_fd3e993404` BEFORE DELETE ON `paylist_callback_allocations` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a57_tomb_del`;
DELIMITER $$
CREATE TRIGGER `trg_a57_tomb_del` BEFORE DELETE ON `paylist_code_tombstone` FOR EACH ROW
BEGIN IF (SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)>=2 AND COALESCE(@paylist_writer_version,0)<(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK writer lama ditolak: generasi writer < fence (klaim/tombstone-aware wajib)'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_1cc35ea432`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_1cc35ea432` BEFORE INSERT ON `paylist_code_tombstone` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_649d40fa56`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_649d40fa56` BEFORE UPDATE ON `paylist_code_tombstone` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_8002fd7065`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_8002fd7065` BEFORE DELETE ON `paylist_code_tombstone` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a57_claims_del`;
DELIMITER $$
CREATE TRIGGER `trg_a57_claims_del` BEFORE DELETE ON `paylist_event_claims` FOR EACH ROW
BEGIN IF (SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)>=2 AND COALESCE(@paylist_writer_version,0)<(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK writer lama ditolak: generasi writer < fence (klaim/tombstone-aware wajib)'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_1e3fdcf479`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_1e3fdcf479` BEFORE DELETE ON `paylist_event_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_4964461382`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_4964461382` BEFORE UPDATE ON `paylist_event_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_b6b8d31c40`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_b6b8d31c40` BEFORE INSERT ON `paylist_event_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a57_legacy_del`;
DELIMITER $$
CREATE TRIGGER `trg_a57_legacy_del` BEFORE DELETE ON `paylist_legacy_tombstone_total` FOR EACH ROW
BEGIN IF (SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)>=2 AND COALESCE(@paylist_writer_version,0)<(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK writer lama ditolak: generasi writer < fence (klaim/tombstone-aware wajib)'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_9836e5c372`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_9836e5c372` BEFORE UPDATE ON `paylist_legacy_tombstone_total` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_9d5e37c832`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_9d5e37c832` BEFORE INSERT ON `paylist_legacy_tombstone_total` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_ac380ac919`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_ac380ac919` BEFORE DELETE ON `paylist_legacy_tombstone_total` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a59_f_alias_del`;
DELIMITER $$
CREATE TRIGGER `trg_a59_f_alias_del` BEFORE DELETE ON `paylist_merchant_alias` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a59_f_alias_ins`;
DELIMITER $$
CREATE TRIGGER `trg_a59_f_alias_ins` BEFORE INSERT ON `paylist_merchant_alias` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a59_f_alias_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a59_f_alias_upd` BEFORE UPDATE ON `paylist_merchant_alias` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_580e7d321f`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_580e7d321f` BEFORE UPDATE ON `paylist_merchant_registry` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_6b9db8b208`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_6b9db8b208` BEFORE INSERT ON `paylist_merchant_registry` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_af0bb892aa`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_af0bb892aa` BEFORE DELETE ON `paylist_merchant_registry` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_registry_immutable`;
DELIMITER $$
CREATE TRIGGER `trg_a58_registry_immutable` BEFORE UPDATE ON `paylist_merchant_registry` FOR EACH ROW
BEGIN
  IF NOT (NEW.merchant_id <=> OLD.merchant_id) OR NOT (NEW.name_hash <=> OLD.name_hash) OR NOT (NEW.is_default <=> OLD.is_default) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='MERCHANT-REGISTRY-IMMUTABLE';
  END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a60_f_tenant_del`;
DELIMITER $$
CREATE TRIGGER `trg_a60_f_tenant_del` BEFORE DELETE ON `paylist_merchant_tenant` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a60_f_tenant_ins`;
DELIMITER $$
CREATE TRIGGER `trg_a60_f_tenant_ins` BEFORE INSERT ON `paylist_merchant_tenant` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a60_f_tenant_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a60_f_tenant_upd` BEFORE UPDATE ON `paylist_merchant_tenant` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_595c7b35b6`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_595c7b35b6` BEFORE UPDATE ON `paylist_receipt_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_a641f0616b`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_a641f0616b` BEFORE DELETE ON `paylist_receipt_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_a8edd70e3b`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_a8edd70e3b` BEFORE INSERT ON `paylist_receipt_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_49ed83d30f`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_49ed83d30f` BEFORE DELETE ON `paylist_retention_config` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_576885899f`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_576885899f` BEFORE UPDATE ON `paylist_retention_config` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_e42d47f929`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_e42d47f929` BEFORE INSERT ON `paylist_retention_config` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a60_f_hist_del`;
DELIMITER $$
CREATE TRIGGER `trg_a60_f_hist_del` BEFORE DELETE ON `paylist_retention_config_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a60_f_hist_ins`;
DELIMITER $$
CREATE TRIGGER `trg_a60_f_hist_ins` BEFORE INSERT ON `paylist_retention_config_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a60_f_hist_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a60_f_hist_upd` BEFORE UPDATE ON `paylist_retention_config_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_54bda51e1d`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_54bda51e1d` BEFORE UPDATE ON `paylist_spent_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_74f22d362b`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_74f22d362b` BEFORE DELETE ON `paylist_spent_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_9fd9cd1a26`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_9fd9cd1a26` BEFORE INSERT ON `paylist_spent_claims` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_fence_del`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_fence_del` BEFORE DELETE ON `paylist_writer_fence` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_fence_ins`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_fence_ins` BEFORE INSERT ON `paylist_writer_fence` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_fence_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_fence_upd` BEFORE UPDATE ON `paylist_writer_fence` FOR EACH ROW
BEGIN
  IF NEW.min_writer_version < OLD.min_writer_version AND COALESCE(@paylist_writer_version,0) < OLD.min_writer_version THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK';
  END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_2916a74b34`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_2916a74b34` BEFORE UPDATE ON `deposit` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_50b4a56248`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_50b4a56248` BEFORE DELETE ON `deposit` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_9a3474933d`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_9a3474933d` BEFORE INSERT ON `deposit` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_log_del`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_log_del` BEFORE DELETE ON `paylist_log` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_log_ins`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_log_ins` BEFORE INSERT ON `paylist_log` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NEW.match_status='matched' OR NEW.applied_at IS NOT NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_log_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_log_upd` BEFORE UPDATE ON `paylist_log` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
      IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NOT (NEW.match_status <=> OLD.match_status) OR NOT (NEW.applied_at <=> OLD.applied_at) OR NOT (NEW.amount <=> OLD.amount) OR NOT (NEW.matched_id_payment <=> OLD.matched_id_payment)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a57_payment_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a57_payment_upd` BEFORE UPDATE ON `payment` FOR EACH ROW
BEGIN IF (NEW.status='PAID' AND OLD.status<>'PAID') OR NOT (NEW.kode_unik <=> OLD.kode_unik) THEN IF (SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)>=2 AND COALESCE(@paylist_writer_version,0)<(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK writer lama ditolak: generasi writer < fence (klaim/tombstone-aware wajib)'; END IF; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_0c9002b923`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_0c9002b923` BEFORE INSERT ON `payment` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_7387578a46`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_7387578a46` BEFORE DELETE ON `payment` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_payment_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_payment_upd` BEFORE UPDATE ON `payment` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
      IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NOT (NEW.status <=> OLD.status) OR NOT (NEW.kode_unik <=> OLD.kode_unik) OR NOT (NEW.tagihan <=> OLD.tagihan) OR NOT (NEW.nama_mitra <=> OLD.nama_mitra) OR NOT (NEW.expired_at <=> OLD.expired_at) OR NOT (NEW.code_retired_at <=> OLD.code_retired_at) OR NOT (NEW.merchant_id_snapshot <=> OLD.merchant_id_snapshot)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_snapshot_immutable`;
DELIMITER $$
CREATE TRIGGER `trg_a58_snapshot_immutable` BEFORE UPDATE ON `payment` FOR EACH ROW
BEGIN
  IF OLD.merchant_id_snapshot IS NOT NULL AND NOT (NEW.merchant_id_snapshot <=> OLD.merchant_id_snapshot) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='MERCHANT-SNAPSHOT-IMMUTABLE';
  END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a59_deadline_immutable`;
DELIMITER $$
CREATE TRIGGER `trg_a59_deadline_immutable` BEFORE UPDATE ON `payment` FOR EACH ROW
BEGIN
      IF OLD.retention_deadline_utc IS NOT NULL AND NOT (NEW.retention_deadline_utc <=> OLD.retention_deadline_utc
         AND NEW.retention_days_snapshot <=> OLD.retention_days_snapshot
         AND NEW.retention_config_version_snapshot <=> OLD.retention_config_version_snapshot) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='RETENTION-DEADLINE-IMMUTABLE';
      END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_pelanggan_del`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_pelanggan_del` BEFORE DELETE ON `pelanggan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_pelanggan_upd`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_pelanggan_upd` BEFORE UPDATE ON `pelanggan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
      IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NOT (NEW.masa_aktif <=> OLD.masa_aktif) OR NOT (NEW.poin <=> OLD.poin) OR NOT (NEW.status_pembayaran <=> OLD.status_pembayaran) OR NOT (NEW.tagihan <=> OLD.tagihan)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_482722d20c`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_482722d20c` BEFORE INSERT ON `pemasukan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_733c87e930`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_733c87e930` BEFORE UPDATE ON `pemasukan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_c84737810c`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_c84737810c` BEFORE DELETE ON `pemasukan` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_26e2b22f65`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_26e2b22f65` BEFORE INSERT ON `pemasukan_hotspot` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_b41b9428fb`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_b41b9428fb` BEFORE DELETE ON `pemasukan_hotspot` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_d1ac5b74f0`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_d1ac5b74f0` BEFORE UPDATE ON `pemasukan_hotspot` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_df85f0213f`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_df85f0213f` BEFORE UPDATE ON `saldo_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_edb4430e53`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_edb4430e53` BEFORE INSERT ON `saldo_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_f36859058e`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_f36859058e` BEFORE DELETE ON `saldo_history` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_56e3e2e670`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_56e3e2e670` BEFORE INSERT ON `saldo_mitra` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_9b9f54dfed`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_9b9f54dfed` BEFORE UPDATE ON `saldo_mitra` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_a58_f_a21f69878d`;
DELIMITER $$
CREATE TRIGGER `trg_a58_f_a21f69878d` BEFORE DELETE ON `saldo_mitra` FOR EACH ROW
BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END$$
DELIMITER ;

-- Selesai. Verifikasi paritas deterministik + smoke kode lama
-- wajib sesudah berkas ini (audit67-migrasi.md §5.4); selisih
-- apa pun = jendela tidak ditutup sebagai sukses.
