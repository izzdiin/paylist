-- Audit102 R2: kontrak INSERT watch tervalidasi (USULAN iso/
-- staging saja; BELUM dijalankan di staging live/produksi,
-- provisi = keputusan owner + gerbang terpisah, release OFF).
-- Mengganti GRANT INSERT kolom watch langsung pada
-- principal-delta.sql audit101 (yang terbukti bisa diracuni
-- principal notify: account/provider/log/target arbitrer,
-- digit masa depan) dengan EXECUTE prosedur DEFINER writer
-- otoritas. Tanpa grant bukti mentah baru; notify tetap
-- hanya SELECT view proyeksi hash.
-- Kontrak sempit: hanya jangkar 'auto', target 0, account
-- tetap per billing, digit 12-32 angka yang PERSIS sama
-- dengan receipt_ref 'shopee:<digit>' baris log yang sudah
-- ada dan belum ter-apply. Tidak ada parameter account/
-- provider/target sehingga impersonasi pelunasan manual,
-- ikatan target salah, dan lintas-account tidak terwakili.
-- Jalur operator/writer (watch_add provider manual) tidak
-- memakai prosedur ini dan tidak diubah.
-- Kode notify wajib diganti memanggil prosedur ini untuk
-- jangkar auto (lihat watch-anchor-code.patch); tanpa patch
-- kode, REVOKE di bawah membuat jangkar lama fail-closed.
-- Account v2 terkonfirmasi audit102 integrasi dari kode
-- aktual qris_evidence_account() = 'netter-shopeepay'
-- (iso R2 memakai 'v2new' sintetik; nilai itu BUKAN live).
-- Verifikasi ulang SHOW GRANTS + account watch existing
-- saat preflight staging sebelum REVOKE.

-- === Warganet ===
REVOKE INSERT (digits, account, provider, log_id, target_id)
  ON `<schema_wg>`.paylist_evidence_watch
  FROM 'paylist_notify_wg'@'<host>';
DROP PROCEDURE IF EXISTS `<schema_wg>`.paylist_notify_watch_anchor;
DELIMITER $$
CREATE DEFINER='<definer_wg>'@'<definer_host>'
  PROCEDURE `<schema_wg>`.paylist_notify_watch_anchor(
    IN p_digits VARCHAR(32), IN p_log_id BIGINT)
  SQL SECURITY DEFINER
BEGIN
  IF p_digits IS NULL OR p_digits NOT REGEXP '^[0-9]{12,32}$'
     OR p_log_id IS NULL OR p_log_id <= 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'watch anchor: digit/log tidak sah';
  END IF;
  IF NOT EXISTS (
    SELECT 1 FROM `<schema_wg>`.paylist_log
     WHERE id = p_log_id
       AND receipt_ref = CONCAT('shopee:', p_digits)
       AND applied_at IS NULL) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'watch anchor: log/receipt tidak cocok';
  END IF;
  INSERT INTO `<schema_wg>`.paylist_evidence_watch
    (digits, account, provider, log_id, target_id)
  VALUES (p_digits, 'warganet', 'auto', p_log_id, 0);
END$$
DELIMITER ;
GRANT EXECUTE ON PROCEDURE
  `<schema_wg>`.paylist_notify_watch_anchor
  TO 'paylist_notify_wg'@'<host>';
-- MariaDB: DEFINER juga wajib EXECUTE rutinnya sendiri
-- (tanpa ini CALL sah gagal 1370, terbukti iso run1):
GRANT EXECUTE ON PROCEDURE
  `<schema_wg>`.paylist_notify_watch_anchor
  TO '<definer_wg>'@'<definer_host>';
-- Prasyarat definer writer (grant minimal, bukan root):
--   GRANT SELECT (id, receipt_ref, applied_at)
--     ON `<schema_wg>`.paylist_log TO '<definer_wg>'@'<definer_host>';
--   GRANT INSERT (digits, account, provider, log_id, target_id)
--     ON `<schema_wg>`.paylist_evidence_watch
--     TO '<definer_wg>'@'<definer_host>';
--   + SELECT tabel dasar view proyeksi (sudah dimiliki writer
--     otoritas; verifikasi SHOW GRANTS saat provisi).

-- === v2New (cermin; nama log/watch dialek qris) ===
REVOKE INSERT (digits, account, provider, log_id, target_id)
  ON `<schema_v2>`.qris_evidence_watch
  FROM 'qris_notify_v2'@'<host>';
DROP PROCEDURE IF EXISTS `<schema_v2>`.qris_notify_watch_anchor;
DELIMITER $$
CREATE DEFINER='<definer_v2>'@'<definer_host>'
  PROCEDURE `<schema_v2>`.qris_notify_watch_anchor(
    IN p_digits VARCHAR(32), IN p_log_id BIGINT)
  SQL SECURITY DEFINER
BEGIN
  IF p_digits IS NULL OR p_digits NOT REGEXP '^[0-9]{12,32}$'
     OR p_log_id IS NULL OR p_log_id <= 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'watch anchor: digit/log tidak sah';
  END IF;
  IF NOT EXISTS (
    SELECT 1 FROM `<schema_v2>`.qris_notif_log
     WHERE id = p_log_id
       AND receipt_ref = CONCAT('shopee:', p_digits)
       AND applied_at IS NULL) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'watch anchor: log/receipt tidak cocok';
  END IF;
  INSERT INTO `<schema_v2>`.qris_evidence_watch
    (digits, account, provider, log_id, target_id)
  VALUES (p_digits, 'netter-shopeepay', 'auto', p_log_id, 0);
END$$
DELIMITER ;
GRANT EXECUTE ON PROCEDURE
  `<schema_v2>`.qris_notify_watch_anchor
  TO 'qris_notify_v2'@'<host>';
GRANT EXECUTE ON PROCEDURE
  `<schema_v2>`.qris_notify_watch_anchor
  TO '<definer_v2>'@'<definer_host>';
-- Prasyarat definer writer v2: cermin WG di atas pada
-- qris_notif_log/qris_evidence_watch.

-- Audit102 integrasi: definer WAJIB akun minimal terpisah
-- dari writer authority (EXECUTE ke writer melanggar
-- whitelist DML-scoped authority, BLOCK terbukti composed).
-- Grant definer persis: SELECT (id,receipt_ref,applied_at)
-- log + INSERT kolom watch + EXECUTE prosedurnya sendiri
-- (+ SELECT tabel dasar view/fungsi bila delta terintegrasi
-- yang dipakai; lihat principal-delta.sql). Tanpa
-- UPDATE/DELETE/DDL/grant lebar.
