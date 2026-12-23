-- Audit94-A: principal notify terbatas per billing, grant
-- terenumerasi dari kode notify/matcher/apply aktual audit89
-- final (jalur terjangkau notify.php: capture + first-delivery
-- guard + disburse guard + match_notification + apply +
-- effect enqueue; fungsi manual-release/closure di berkas
-- matcher yang sama TIDAK terjangkau notify dan tidak diberi
-- grant tulis ops). Belum dijalankan di produksi; staging iso
-- teruji audit93. Ganti <schema>/<host>/kata sandi dari secret
-- store saat provisi owner; jangan commit kata sandi.
-- Hanya endpoint notify Paylist memakai principal ini (db_config
-- notify terpisah); pool web umum wajib dicabut tulisnya atas
-- tabel ops/marker saat provisi (gerbang owner).
-- Tanpa DELETE/DDL/skema lain di mana pun. Grant UPDATE
-- kolom insert log (device/source_pkg/amount/raw_*/
-- notif_time/dedupe_key/payload_json) TETAP diperlukan cek
-- privilege ON DUPLICATE KEY UPDATE MariaDB walau clause
-- hanya id=id (iso audit94 run2 membuktikan ingress gagal
-- tanpanya); trigger audit94 menolak perubahan nyata
-- seluruh kolom identitas di semua baris + seluruh kolom
-- baris marker (non-writer hanya no-op persis; penulis
-- marker eksklusif = writer otoritas USER()).
-- v2: grant UPDATE (consumed_at,idtrx) qris_manual_releases
-- audit93 DICABUT: jalur notify terjangkau memanggil
-- qris_apply_payment tanpa evidence key (matcher), konsumsi
-- ikatan pelepasan hanya jalur operator/writer berbukti;
-- principal notify tidak boleh mengonsumsi/mengubah bukti
-- settlement pelepasan manual di mode terkandung.

-- === Warganet (dialek paylist) ===
CREATE USER 'paylist_notify_wg'@'<host>'
  IDENTIFIED BY '<dari-secret-store>' REQUIRE SSL;
GRANT SELECT (id, secret_hash) ON `<schema_wg>`.paylist_config
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT, INSERT ON `<schema_wg>`.paylist_log
  TO 'paylist_notify_wg'@'<host>';
GRANT UPDATE (id, device, source_pkg, amount, raw_title, raw_text,
              notif_time, dedupe_key, payload_json,
              match_status, apply_note, matched_id_payment,
              matched_id_pelanggan, applied_at, spent_of_log_id,
              receipt_ref, rematch_count, last_rematch_at,
              rematched_by)
  ON `<schema_wg>`.paylist_log TO 'paylist_notify_wg'@'<host>';
-- Matcher/apply ekonomi terjangkau notify:
GRANT SELECT, UPDATE ON `<schema_wg>`.payment
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT, UPDATE ON `<schema_wg>`.pelanggan
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT, INSERT ON `<schema_wg>`.pemasukan
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT, INSERT ON `<schema_wg>`.pemasukan_hotspot
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT ON `<schema_wg>`.poin_status
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT ON `<schema_wg>`.pppoe
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT, UPDATE ON `<schema_wg>`.mitra
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT ON `<schema_wg>`.saldo_mitra
  TO 'paylist_notify_wg'@'<host>';
GRANT INSERT ON `<schema_wg>`.saldo_history
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT, INSERT ON `<schema_wg>`.paylist_event_claims
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT, INSERT ON `<schema_wg>`.paylist_spent_claims
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT, INSERT ON `<schema_wg>`.paylist_spent_amount_locks
  TO 'paylist_notify_wg'@'<host>';
GRANT INSERT, UPDATE ON `<schema_wg>`.paylist_legacy_quarantine_claims
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT ON `<schema_wg>`.paylist_alert_config
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT, INSERT, UPDATE ON `<schema_wg>`.paylist_alert_outbox
  TO 'paylist_notify_wg'@'<host>';
GRANT INSERT ON `<schema_wg>`.paylist_effect_outbox
  TO 'paylist_notify_wg'@'<host>';
GRANT INSERT ON `<schema_wg>`.report
  TO 'paylist_notify_wg'@'<host>';
-- Matcher membaca pelepasan manual untuk konflik klaim spent:
GRANT SELECT ON `<schema_wg>`.paylist_manual_releases
  TO 'paylist_notify_wg'@'<host>';
-- TANPA akses: paylist_manual_operations,
-- paylist_evidence_bindings; tanpa tulis releases.

-- === v2New (dialek qris) ===
CREATE USER 'qris_notify_v2'@'<host>'
  IDENTIFIED BY '<dari-secret-store>' REQUIRE SSL;
GRANT SELECT (id, secret_hash) ON `<schema_v2>`.paylist_config
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT ON `<schema_v2>`.qris_notif_log
  TO 'qris_notify_v2'@'<host>';
GRANT UPDATE (id, device, source_pkg, amount, raw_title, raw_text,
              notif_time, dedupe_key, payload_json,
              match_status, apply_note, matched_id_proforma,
              matched_id_pelanggan, applied_at, spent_of_log_id,
              receipt_ref, rematch_count, last_rematch_at,
              rematched_by)
  ON `<schema_v2>`.qris_notif_log TO 'qris_notify_v2'@'<host>';
GRANT SELECT, UPDATE ON `<schema_v2>`.proforma
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT ON `<schema_v2>`.payment
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, UPDATE ON `<schema_v2>`.pelanggan
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT ON `<schema_v2>`.pemasukan
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT ON `<schema_v2>`.router
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT ON `<schema_v2>`.qris_event_claims
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT ON `<schema_v2>`.qris_spent_claims
  TO 'qris_notify_v2'@'<host>';
GRANT INSERT, UPDATE ON `<schema_v2>`.qris_legacy_quarantine_claims
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT ON `<schema_v2>`.qris_allocation_generations
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT ON `<schema_v2>`.paylist_code_tombstone
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT, UPDATE ON `<schema_v2>`.paylist_merchant_registry
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT, UPDATE ON `<schema_v2>`.paylist_merchant_alias
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT ON `<schema_v2>`.paylist_merchant_tenant
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT ON `<schema_v2>`.paylist_retention_config
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT ON `<schema_v2>`.paylist_retention_config_history
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT ON `<schema_v2>`.qris_alert_config
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT, INSERT, UPDATE ON `<schema_v2>`.qris_alert_outbox
  TO 'qris_notify_v2'@'<host>';
GRANT INSERT ON `<schema_v2>`.qris_effect_outbox
  TO 'qris_notify_v2'@'<host>';
GRANT INSERT ON `<schema_v2>`.report
  TO 'qris_notify_v2'@'<host>';
-- Apply notify membaca binding/release saja; konsumsi
-- (consumed_at,idtrx) hanya writer/operator jalur pelepasan
-- berbukti (audit94-A, lihat catatan kepala berkas):
GRANT SELECT ON `<schema_v2>`.qris_evidence_bindings
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT ON `<schema_v2>`.qris_manual_releases
  TO 'qris_notify_v2'@'<host>';
-- TANPA akses: qris_release_operations; tanpa INSERT/UPDATE/
-- DELETE bindings/releases sama sekali.

-- Validasi wajib staging sebelum enable (bukti audit94 iso):
-- 1. SHOW GRANTS persis daftar di atas, tidak lebih.
-- 2. Ingress positif: notify sah durabel, duplikat satu baris,
--    tanpa secret 401 nol baris.
-- 3. Negatif: UPDATE identitas log ditolak trigger semua
--    baris, perubahan nyata kolom apa pun marker ditolak,
--    DELETE/REPLACE ditolak, tulis ops/releases/bindings
--    (termasuk consumed_at/idtrx) ditolak, skema lain
--    ditolak, DDL ditolak, marker palsu ditolak trigger.
-- 4. CURRENT_USER pool aktual endpoint = principal notify;
--    username writer unik semua host, tak dibagi pool mana
--    pun, grant host writer terbatas + REQUIRE SSL.
