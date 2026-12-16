-- Audit72 -- SQL verifikasi v2New READ-ONLY (pengganti audit70-verify).
-- DDL acuan audit72-ddl-v2new.sql SHA256 142007f60dd5ab9380cef6e4c3a2a3f376586f9026b667a52f38945ab075dd0c (74 trigger,
-- identity full-string \\A...\\z). Review 7754730891.
-- Tidak ada INSERT/UPDATE/DELETE/DDL; aman sesi TRANSACTION READ ONLY.
-- DB tujuan dipilih eksplisit operator (tidak ada USE). Fase A sesudah
-- DDL checkpoint SEBELUM aktivasi alokator/mapping/sync deny; fase B
-- sesudah create merchant BANGKA di jendela. Keluaran menyimpang dari
-- harapan komentar = berhenti. Berkas ini bukan izin aktivasi.
SET NAMES utf8mb4;

-- ===== Fase A0: identitas target =====
-- Harapan produksi: db=v2, version 10.5.28-MariaDB.
SELECT 'A0 target' AS cek, DATABASE() AS db, VERSION() AS version,
       NOW() AS now_local, UTC_TIMESTAMP() AS now_utc,
       @@session.time_zone AS session_tz,
       @@log_bin AS log_bin,
       @@log_bin_trust_function_creators AS log_bin_trust;

-- ===== Fase A1: 27 tabel kandidat hadir, tanpa collation uca1400 =====
-- Harapan: candidate_tables_present=27, uca1400_tables=0.
SELECT 'A1 candidate_tables_present' AS cek, COUNT(*) AS nilai
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
 ('paylist_code_tombstone','paylist_legacy_deny_meta',
  'paylist_legacy_deny_sync_log','paylist_legacy_deny_total',
  'paylist_legacy_tombstone_total','paylist_merchant_alias',
  'paylist_merchant_registry','paylist_merchant_tenant',
  'paylist_retention_config','paylist_retention_config_history',
  'paylist_writer_fence','qris_alert_config','qris_alert_outbox',
  'qris_allocation_generations','qris_callback_allocations',
  'qris_callback_retry_queue','qris_effect_failed_log',
  'qris_effect_outbox','qris_effect_worker_heartbeat',
  'qris_event_claims','qris_evidence_bindings','qris_evidence_watch',
  'qris_legacy_quarantine_claims','qris_manual_operations',
  'qris_mikrotik_provisioning','qris_receipt_claims',
  'qris_spent_claims');
SELECT 'A1 uca1400_tables' AS cek, COUNT(*) AS nilai
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_COLLATION LIKE '%uca1400%';
-- Definisi tabel yang pra-ada dengan bentuk berbeda tidak tertangkap
-- IF NOT EXISTS; daftar collation ini dibandingkan dengan rehearsal.
SELECT 'A1 table_collation' AS cek, TABLE_NAME, TABLE_COLLATION
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
 ('paylist_merchant_alias','paylist_merchant_registry',
  'qris_callback_allocations','qris_effect_outbox',
  'paylist_legacy_deny_meta','paylist_retention_config')
 ORDER BY TABLE_NAME;

-- ===== Fase A2: kolom ALTER + indeks aditif =====
-- Harapan: proforma_snapshot_cols=9, qris_notif_log_new_cols=5,
-- indeks aditif hadir masing-masing 1 (idx_a40_proforma_idtrx,
-- idx_receipt_ref, idx_a40_ledger_manual, idx_a40_pemasukan_idtrx).
SELECT 'A2 proforma_snapshot_cols' AS cek, COUNT(*) AS nilai
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'proforma'
   AND COLUMN_NAME IN ('expired_at','code_retired_at',
     'merchant_id_snapshot','merchant_snapshot_at_utc',
     'merchant_snapshot_source','retention_days_snapshot',
     'retention_config_version_snapshot','retention_deadline_utc',
     'retention_snapshot_source');
SELECT 'A2 qris_notif_log_new_cols' AS cek, COUNT(*) AS nilai
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'qris_notif_log'
   AND COLUMN_NAME IN ('spent_of_log_id','rematch_count',
     'last_rematch_at','rematched_by','receipt_ref');
SELECT 'A2 additive_index' AS cek, TABLE_NAME, INDEX_NAME,
       NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
  FROM information_schema.STATISTICS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME IN ('proforma','qris_notif_log','pemasukan')
   AND INDEX_NAME IN ('idx_a40_proforma_idtrx','idx_receipt_ref',
     'idx_a40_ledger_manual','idx_a40_pemasukan_idtrx')
 GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE
 ORDER BY TABLE_NAME, INDEX_NAME;

-- ===== Fase A3: collation kunci identitas =====
-- Harapan audit72: KETUJUH kolom identity callback utf8mb4_bin
-- (account, provider, provider_ref, provider_ref_hash, id_pelanggan,
-- merchant_account, authoritative_txn_id); domain tervalidasi
-- trigger full-string membuat kunci unik byte-exact atas nilai sah,
-- varian case = kunci beda, whitespace/control tidak dapat lahir.
-- alias_name/display_name/tenant_key utf8mb4_bin, merchant_id ascii_bin.
SELECT 'A3 key_collation' AS cek, TABLE_NAME, COLUMN_NAME,
       CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_TYPE
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND (
   (TABLE_NAME = 'qris_callback_allocations'
     AND COLUMN_NAME IN ('account','provider','provider_ref',
                         'provider_ref_hash','id_pelanggan',
                         'merchant_account','authoritative_txn_id'))
   OR (TABLE_NAME = 'paylist_merchant_alias'
     AND COLUMN_NAME IN ('merchant_id','alias_name','alias_hash'))
   OR (TABLE_NAME = 'paylist_merchant_registry'
     AND COLUMN_NAME IN ('merchant_id','display_name','name_hash'))
   OR (TABLE_NAME = 'paylist_merchant_tenant'
     AND COLUMN_NAME IN ('merchant_id','tenant_key'))
   OR (TABLE_NAME = 'qris_effect_outbox' AND COLUMN_NAME = 'target'))
 ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT 'A3 identity_bin_count' AS cek, COUNT(*) AS nilai
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'qris_callback_allocations'
   AND COLUMN_NAME IN ('account','provider','provider_ref',
     'provider_ref_hash','id_pelanggan','merchant_account',
     'authoritative_txn_id')
   AND COLLATION_NAME = 'utf8mb4_bin';
-- Harapan: identity_bin_count=7, uq_auth_txn NON_UNIQUE=0,
-- cols=account,authoritative_txn_id.
SELECT 'A3 uq_auth_txn' AS cek, TABLE_NAME, INDEX_NAME, NON_UNIQUE,
       GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
  FROM information_schema.STATISTICS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'qris_callback_allocations'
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
   AND EVENT_OBJECT_TABLE = 'qris_callback_allocations'
   AND EVENT_MANIPULATION = 'INSERT' AND ACTION_TIMING = 'BEFORE'
   AND SHA2(ACTION_STATEMENT, 256) = '35aee8b6588a5384f8f45efa89a2e9202e153db5317c404bc4a7c21586c1f236';

-- ===== Fase A5: seed checkpoint persis (cermin A70-SEED-GATE) =====
-- Harapan fase A: fence 1 baris min=1 epoch=1; alert 1 baris
-- enabled=0 wa kosong; retensi __default__ 30 hari v1 dan history
-- 1 baris dengan effective_from_utc persis sama dengan config.
SELECT 'A5 writer_fence' AS cek, id, min_writer_version, fence_epoch,
       updated_at_utc, updated_by FROM paylist_writer_fence;
SELECT 'A5 alert_config' AS cek, id, enabled,
       (wa_number = '') AS wa_kosong, updated_by
  FROM qris_alert_config;
SELECT 'A5 retention_config' AS cek, merchant_key, merchant_id,
       retention_days, config_version, updated_at_utc,
       effective_from_utc, updated_by FROM paylist_retention_config;
SELECT 'A5 retention_history' AS cek, merchant_id, config_version,
       retention_days, effective_from_utc, updated_by
  FROM paylist_retention_config_history;
SELECT 'A5 retention_history_match' AS cek, COUNT(*) AS nilai
  FROM paylist_retention_config_history h
  JOIN paylist_retention_config c
    ON BINARY c.merchant_id = BINARY h.merchant_id
   AND c.config_version = h.config_version
   AND c.retention_days = h.retention_days
   AND c.effective_from_utc = h.effective_from_utc;

-- ===== Fase A6: deny seed gate (meta/count/digest/generation/history) =====
-- Harapan fase A: meta 1 baris version=1 generation=1
-- source_epoch=1 total_count=0 digest=SHA2('',256)
-- source=audit68-empty, umur 0..86400 detik; deny_total 0 baris;
-- digest hitung ulang = digest meta; log 1 baris generation sama
-- dan seluruh field termasuk synced_at persis sama dengan meta.
-- Seed kosong ini bukan bukti sumber otoritatif kosong.
SELECT 'A6 deny_meta' AS cek, id, version, generation, source_epoch,
       total_count, digest, source, synced_at,
       TIMESTAMPDIFF(SECOND, synced_at, NOW()) AS age_s
  FROM paylist_legacy_deny_meta;
SELECT 'A6 deny_total_rows' AS cek, COUNT(*) AS nilai
  FROM paylist_legacy_deny_total;
SELECT 'A6 deny_digest_recomputed' AS cek,
       SHA2(COALESCE((SELECT GROUP_CONCAT(total ORDER BY total
                        SEPARATOR ',')
                        FROM paylist_legacy_deny_total), ''), 256)
         AS digest_hitung_ulang;
SELECT 'A6 deny_meta_log_match' AS cek, COUNT(*) AS nilai
  FROM paylist_legacy_deny_sync_log l
  JOIN paylist_legacy_deny_meta m ON m.id = 1
 WHERE l.generation = m.generation AND l.version = m.version
   AND l.total_count = m.total_count
   AND l.source_epoch = m.source_epoch
   AND BINARY l.digest = BINARY m.digest
   AND BINARY l.source = BINARY m.source
   AND BINARY l.note = BINARY m.note
   AND l.synced_at = m.synced_at;
SELECT 'A6 deny_log_rows_max_generation' AS cek, COUNT(*) AS rows_log,
       MAX(generation) AS max_generation
  FROM paylist_legacy_deny_sync_log;

-- ===== Fase A7: tabel kandidat lahir kosong =====
-- Harapan fase A: semua 0. Merchant mapping dan sync deny adalah
-- langkah jendela terpisah sesudah fase ini.
SELECT 'A7 empty_counts' AS cek,
  (SELECT COUNT(*) FROM paylist_merchant_registry) AS registry_rows,
  (SELECT COUNT(*) FROM paylist_merchant_alias) AS alias_rows,
  (SELECT COUNT(*) FROM paylist_merchant_tenant) AS tenant_rows,
  (SELECT COUNT(*) FROM qris_callback_allocations) AS callback_rows,
  (SELECT COUNT(*) FROM qris_event_claims) AS event_claims_rows,
  (SELECT COUNT(*) FROM qris_spent_claims) AS spent_claims_rows,
  (SELECT COUNT(*) FROM qris_receipt_claims) AS receipt_claims_rows,
  (SELECT COUNT(*) FROM qris_evidence_bindings) AS evidence_rows,
  (SELECT COUNT(*) FROM qris_allocation_generations) AS generation_rows;

-- ===== Fase A8: legacy router BANGKA + log 918/919/920 =====
-- Harapan produksi (klarifikasi owner 7748104380): router id 1 dan
-- 2 keduanya bernama persis BANGKA (hex 42414E474B41) = duplikat
-- data, bukan tenant terpisah. Query ini hanya membaca id+nama;
-- host/user/password router tidak dibaca. Baris legacy tidak
-- dihapus/diubah dan perilaku seleksi router tidak diubah.
SELECT 'A8 router_legacy' AS cek, id, router, HEX(router) AS router_hex
  FROM router ORDER BY id;
SELECT 'A8 pelanggan_router_dist' AS cek, router, HEX(router) AS router_hex,
       COUNT(*) AS pelanggan
  FROM pelanggan GROUP BY router, HEX(router) ORDER BY pelanggan DESC;
SELECT 'A8 proforma_router_dist' AS cek, status, router,
       HEX(router) AS router_hex, COUNT(*) AS proforma
  FROM proforma GROUP BY status, router, HEX(router)
 ORDER BY status, proforma DESC;
-- Harapan: tepat 3 baris logged, amount/applied_at NULL.
SELECT 'A8 log918_920' AS cek, id, match_status,
       IFNULL(amount, 'NULL') AS amount,
       IFNULL(applied_at, 'NULL') AS applied_at
  FROM qris_notif_log WHERE id IN (918, 919, 920) ORDER BY id;

-- ===== Fase B: mapping BANGKA sesudah create merchant di jendela =====
-- Dijalankan HANYA sesudah satu merchant dibuat lewat jalur resmi
-- qris_d36_create_merchant(db,'BANGKA',provenance) di produksi
-- (merchant_id dibangkitkan saat itu, bukan disalin dari staging).
-- Harapan: registry BANGKA tepat 1, alias terbuka BANGKA tepat 1
-- kind=created, keduanya merchant_id yang sama; tidak ada alias
-- BANGKA kedua/tertutup dari mapping ini. Sebelum create merchant
-- hasil fase B adalah 0 baris dan itu keadaan fase A yang benar.
SELECT 'B1 bangka_registry' AS cek, merchant_id, display_name,
       HEX(display_name) AS display_hex, is_default, provenance
  FROM paylist_merchant_registry
 WHERE BINARY display_name = BINARY 'BANGKA';
SELECT 'B2 bangka_alias' AS cek, merchant_id, alias_name,
       HEX(alias_name) AS alias_hex, kind, valid_from_utc,
       valid_to_utc, provenance
  FROM paylist_merchant_alias
 WHERE BINARY alias_name = BINARY 'BANGKA'
 ORDER BY id;
SELECT 'B3 bangka_open_alias_count' AS cek, COUNT(*) AS nilai,
       COUNT(DISTINCT merchant_id) AS merchant_distinct
  FROM paylist_merchant_alias
 WHERE BINARY alias_name = BINARY 'BANGKA' AND valid_to_utc IS NULL;
