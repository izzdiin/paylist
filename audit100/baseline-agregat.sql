-- Audit100-B baseline agregat read-only, TANPA PII (tanpa nama/nomor/payload).
-- Dijalankan di dalam sync.lock sebelum & sesudah dump; hasil harus identik.
-- Deterministik: tanpa NOW()/RAND(). Belum terpasang di standby.
SELECT 'tables', COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = 'warganet';
SELECT 'pelanggan', COUNT(*) FROM pelanggan;
SELECT 'payment', COUNT(*) FROM payment;
SELECT 'pemasukan', COUNT(*) FROM pemasukan;
SELECT 'paylist_log', COUNT(*) FROM paylist_log;
SELECT 'paylist_log_max_id', IFNULL(MAX(id), 0) FROM paylist_log;
SELECT 'paylist_log_max_received_at', IFNULL(MAX(received_at), '1970-01-01 00:00:00')
  FROM paylist_log;
SELECT 'ambiguous', COUNT(*) FROM paylist_log WHERE match_status = 'ambiguous';
SELECT 'matched_unapplied', COUNT(*) FROM paylist_log
 WHERE match_status = 'matched' AND applied_at IS NULL;
SELECT 'unpaid_nama_mitra_kosong', COUNT(*) FROM payment
 WHERE status = 'UNPAID' AND (nama_mitra IS NULL OR nama_mitra = '');
SELECT CONCAT('log_', id), match_status,
       IF(amount IS NULL, 'amount_null', 'amount_ada'),
       IF(applied_at IS NULL, 'unapplied', 'applied')
  FROM paylist_log WHERE id IN (918, 919, 920) ORDER BY id;
