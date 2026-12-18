-- Audit92 DESAIN (belum dijalankan di mana pun): principal notify
-- terbatas per billing. Ganti <schema>, host pola, dan kata sandi
-- dari secret store saat provisi owner; jangan commit kata sandi.
-- Daftar tabel WAJIB diverifikasi terhadap kode notify/matcher
-- aktual sebelum provisi (kode notify tidak ada di merged-final
-- audit91) dan diuji ingress positif + negatif di staging.
-- Aplikasi billing lain tidak diubah; pool web umum tetap seperti
-- sekarang, hanya endpoint notify Paylist yang memakai principal ini.

-- === Warganet (dialek paylist) ===
CREATE USER 'paylist_notify_wg'@'172.%'
  IDENTIFIED BY '<dari-secret-store>' REQUIRE SSL;
-- Capture: baca secret notify + dedupe, tulis baris log baru.
GRANT SELECT (id, secret_hash) ON `<schema_wg>`.paylist_config
  TO 'paylist_notify_wg'@'172.%';
GRANT SELECT, INSERT ON `<schema_wg>`.paylist_log
  TO 'paylist_notify_wg'@'172.%';
-- Matcher dalam request yang sama (bila endpoint monolitik):
-- update kolom status saja; amount/dedupe_key/payload_json
-- immutable sesudah insert, tanpa DELETE/DDL.
GRANT UPDATE (match_status, apply_note, matched_id_payment,
              matched_id_pelanggan, applied_at, spent_of_log_id)
  ON `<schema_wg>`.paylist_log TO 'paylist_notify_wg'@'172.%';
-- Tabel ekonomi yang disentuh matcher otomatis: enumerasi persis
-- dari kode aktual (payment, pelanggan, pemasukan[_hotspot],
-- outbox) sebelum grant; contoh bentuknya, bukan daftar final:
-- GRANT SELECT, UPDATE ON `<schema_wg>`.payment TO ...;
-- TANPA akses: paylist_manual_operations, paylist_manual_releases,
-- paylist_evidence_bindings, skema billing lain, mysql.*.

-- === v2New (dialek qris) ===
CREATE USER 'qris_notify_v2'@'172.%'
  IDENTIFIED BY '<dari-secret-store>' REQUIRE SSL;
GRANT SELECT, INSERT ON `<schema_v2>`.qris_notif_log
  TO 'qris_notify_v2'@'172.%';
GRANT UPDATE (match_status, apply_note, matched_id_proforma,
              matched_id_pelanggan, applied_at, spent_of_log_id)
  ON `<schema_v2>`.qris_notif_log TO 'qris_notify_v2'@'172.%';
-- Config secret v2 + tabel ekonomi matcher: sama, enumerasi dari
-- kode aktual. TANPA akses qris_release_operations,
-- qris_manual_releases, qris_evidence_bindings, skema lain.

-- Validasi wajib staging sebelum enable (catat buktinya):
-- 1. SHOW GRANTS persis daftar di atas, tidak lebih.
-- 2. Ingress positif: notify sah -> 200, karantina/match durabel,
--    duplikat tepat satu baris; tanpa secret -> 401 nol baris.
-- 3. Negatif: UPDATE amount/dedupe_key ditolak, DELETE ditolak,
--    SELECT tabel ops/releases/bindings ditolak, skema lain
--    ditolak, DDL ditolak.
-- 4. Pool/credential aktual endpoint terverifikasi (CURRENT_USER
--    dari request uji), bukan sekadar config file.
