-- Audit72 -- SQL verifikasi Warganet READ-ONLY.
-- DDL acuan audit72-ddl-warganet.sql SHA256 f35564549b3f99f9688baef6a1edcf9d4f641a7ef525b6fd8445c222d0767743 (74 trigger,
-- identity full-string \\A...\\z). Review 7754730891.
-- Tidak ada INSERT/UPDATE/DELETE/DDL; aman sesi TRANSACTION READ ONLY.
-- DB tujuan dipilih eksplisit operator (tidak ada USE). Dijalankan
-- sesudah DDL checkpoint SEBELUM aktivasi alokator/mapping/sync deny.
-- Keluaran menyimpang dari harapan komentar = berhenti, jangan lanjut
-- aktivasi. Berkas ini bukan izin aktivasi/eksekusi.
SET NAMES utf8mb4;

-- ===== Fase A0: identitas target =====
-- Harapan produksi: db=warganet, version 10.11.14-MariaDB.
SELECT 'A0 target' AS cek, DATABASE() AS db, VERSION() AS version,
       NOW() AS now_local, UTC_TIMESTAMP() AS now_utc,
       @@session.time_zone AS session_tz,
       @@log_bin AS log_bin,
       @@log_bin_trust_function_creators AS log_bin_trust;

-- ===== Fase A1: 31 tabel kandidat hadir =====
-- Harapan: candidate_tables_present=31.
SELECT 'A1 candidate_tables_present' AS cek, COUNT(*) AS nilai
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
 ('paylist_writer_fence','paylist_alert_config','paylist_retention_config',
  'paylist_retention_config_history','paylist_event_claims','paylist_spent_claims',
  'paylist_spent_amount_locks','paylist_receipt_claims','paylist_allocation_generations',
  'paylist_code_tombstone','paylist_legacy_tombstone_total','paylist_manual_operations',
  'paylist_manual_releases','paylist_legacy_ambiguity','paylist_legacy_quarantine_claims',
  'paylist_callback_allocations','paylist_callback_retry_queue','paylist_effect_outbox',
  'paylist_effect_failed_log','paylist_effect_worker_heartbeat','paylist_alert_outbox',
  'paylist_mikrotik_provisioning','paylist_mikrotik_requeue_audit','paylist_merchant_registry',
  'paylist_merchant_alias','paylist_merchant_tenant','paylist_evidence_bindings',
  'paylist_evidence_watch','paylist_legacy_deny_meta','paylist_legacy_deny_sync_log',
  'paylist_legacy_deny_total');

-- ===== Fase A2: kolom ALTER + indeks aditif =====
-- Harapan: payment_snapshot_cols=9, paylist_log_new_cols=5, indeks
-- aditif hadir masing-masing 1 (idx_a40_payment_idtrx, idx_receipt_ref,
-- idx_a37_amount_status_applied, idx_a40_ledger_manual,
-- idx_a40_pemasukan_idtrx).
SELECT 'A2 payment_snapshot_cols' AS cek, COUNT(*) AS nilai
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment'
   AND COLUMN_NAME IN ('expired_at','code_retired_at',
     'merchant_id_snapshot','merchant_snapshot_at_utc',
     'merchant_snapshot_source','retention_days_snapshot',
     'retention_config_version_snapshot','retention_deadline_utc',
     'retention_snapshot_source');
SELECT 'A2 paylist_log_new_cols' AS cek, COUNT(*) AS nilai
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paylist_log'
   AND COLUMN_NAME IN ('spent_of_log_id','rematch_count',
     'last_rematch_at','rematched_by','receipt_ref');
SELECT 'A2 additive_index' AS cek, TABLE_NAME, INDEX_NAME,
       NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
  FROM information_schema.STATISTICS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME IN ('payment','paylist_log','pemasukan')
   AND INDEX_NAME IN ('idx_a40_payment_idtrx','idx_receipt_ref',
     'idx_a37_amount_status_applied','idx_a40_ledger_manual',
     'idx_a40_pemasukan_idtrx')
 GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE
 ORDER BY TABLE_NAME, INDEX_NAME;

-- ===== Fase A3: collation kunci identitas =====
-- Harapan audit72: KETUJUH kolom identity callback utf8mb4_bin;
-- domain tervalidasi trigger full-string membuat kunci unik
-- byte-exact atas nilai sah, varian case = kunci beda.
SELECT 'A3 key_collation' AS cek, TABLE_NAME, COLUMN_NAME,
       CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_TYPE
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND (
   (TABLE_NAME = 'paylist_callback_allocations'
     AND COLUMN_NAME IN ('account','provider','provider_ref',
                         'provider_ref_hash','id_pelanggan',
                         'merchant_account','authoritative_txn_id'))
   OR (TABLE_NAME = 'paylist_merchant_alias'
     AND COLUMN_NAME IN ('merchant_id','alias_name','alias_hash'))
   OR (TABLE_NAME = 'paylist_merchant_registry'
     AND COLUMN_NAME IN ('merchant_id','display_name','name_hash'))
   OR (TABLE_NAME = 'paylist_merchant_tenant'
     AND COLUMN_NAME IN ('merchant_id','tenant_key')))
 ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT 'A3 identity_bin_count' AS cek, COUNT(*) AS nilai
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'paylist_callback_allocations'
   AND COLUMN_NAME IN ('account','provider','provider_ref',
     'provider_ref_hash','id_pelanggan','merchant_account',
     'authoritative_txn_id')
   AND COLLATION_NAME = 'utf8mb4_bin';
SELECT 'A3 uq_auth_txn' AS cek, TABLE_NAME, INDEX_NAME, NON_UNIQUE,
       GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
  FROM information_schema.STATISTICS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'paylist_callback_allocations'
   AND INDEX_NAME = 'uq_auth_txn'
 GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE;

-- ===== Fase A4: 74 trigger + definer + hash badan persis audit72 =====
-- Harapan: triggers_total=74, definer_distinct=1 dan definer persis
-- akun migrator least-privilege (bukan root), hash badan callback:
-- trg_a58_cb_upd=8438b0733f026e7707e5bbf6414461e76e7de6124a527a3b1e4f1e00031352ee
-- trg_a71_cb_identity_ins=35aee8b6588a5384f8f45efa89a2e9202e153db5317c404bc4a7c21586c1f236
-- (SHA2 ACTION_STATEMENT; identik kedua billing di klon exact-version).
SELECT 'A4 triggers_total' AS cek, COUNT(*) AS nilai
  FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE();
SELECT 'A4 definer' AS cek, DEFINER, COUNT(*) AS n
  FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
 GROUP BY DEFINER;
SELECT 'A4 trigger' AS cek, TRIGGER_NAME, EVENT_OBJECT_TABLE,
       EVENT_MANIPULATION, ACTION_TIMING, DEFINER,
       SHA2(ACTION_STATEMENT, 256) AS body_sha256
  FROM information_schema.TRIGGERS
 WHERE TRIGGER_SCHEMA = DATABASE()
 ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;
SELECT 'A4 cb_upd_hash_match' AS cek, COUNT(*) AS nilai
  FROM information_schema.TRIGGERS
 WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_a58_cb_upd'
   AND SHA2(ACTION_STATEMENT, 256) = '8438b0733f026e7707e5bbf6414461e76e7de6124a527a3b1e4f1e00031352ee';
SELECT 'A4 cb_identity_ins_hash_match' AS cek, COUNT(*) AS nilai
  FROM information_schema.TRIGGERS
 WHERE TRIGGER_SCHEMA = DATABASE()
   AND TRIGGER_NAME = 'trg_a71_cb_identity_ins'
   AND EVENT_OBJECT_TABLE = 'paylist_callback_allocations'
   AND EVENT_MANIPULATION = 'INSERT' AND ACTION_TIMING = 'BEFORE'
   AND SHA2(ACTION_STATEMENT, 256) = '35aee8b6588a5384f8f45efa89a2e9202e153db5317c404bc4a7c21586c1f236';

-- ===== Fase A5: seed checkpoint persis =====
-- Harapan: fence 1 baris min=1 epoch=0; alert 1 baris enabled=0
-- wa kosong; retensi __default__ 30 hari v1 + history 1 baris cocok.
SELECT 'A5 writer_fence' AS cek, id, min_writer_version, fence_epoch,
       updated_at_utc, updated_by FROM paylist_writer_fence;
SELECT 'A5 alert_config' AS cek, id, enabled,
       (wa_number = '') AS wa_kosong, updated_by
  FROM paylist_alert_config;
SELECT 'A5 retention_config' AS cek, merchant_key, merchant_id,
       retention_days, config_version, updated_at_utc,
       effective_from_utc, updated_by FROM paylist_retention_config;
SELECT 'A5 retention_history_match' AS cek, COUNT(*) AS nilai
  FROM paylist_retention_config_history h
  JOIN paylist_retention_config c
    ON BINARY c.merchant_id = BINARY h.merchant_id
   AND c.config_version = h.config_version
   AND c.retention_days = h.retention_days
   AND c.effective_from_utc = h.effective_from_utc;

-- ===== Fase A6: tabel kandidat lahir kosong =====
-- Harapan fase A: semua 0. Merchant mapping dan sync deny adalah
-- langkah jendela terpisah sesudah fase ini.
SELECT 'A6 empty_counts' AS cek,
  (SELECT COUNT(*) FROM paylist_merchant_registry) AS registry_rows,
  (SELECT COUNT(*) FROM paylist_merchant_alias) AS alias_rows,
  (SELECT COUNT(*) FROM paylist_merchant_tenant) AS tenant_rows,
  (SELECT COUNT(*) FROM paylist_callback_allocations) AS callback_rows,
  (SELECT COUNT(*) FROM paylist_event_claims) AS event_claims_rows,
  (SELECT COUNT(*) FROM paylist_spent_claims) AS spent_claims_rows,
  (SELECT COUNT(*) FROM paylist_receipt_claims) AS receipt_claims_rows,
  (SELECT COUNT(*) FROM paylist_evidence_bindings) AS evidence_rows,
  (SELECT COUNT(*) FROM paylist_allocation_generations) AS generation_rows;

-- ===== Fase A7: log 918/919/920 lestari =====
-- Harapan: tepat 3 baris logged, amount/applied_at NULL.
SELECT 'A7 log918_920' AS cek, id, match_status,
       IFNULL(amount, 'NULL') AS amount,
       IFNULL(applied_at, 'NULL') AS applied_at
  FROM paylist_log WHERE id IN (918, 919, 920) ORDER BY id;
