-- Audit114 leg B — cek state/fingerprint grant recorder.
-- Read-only. Ganti <schema_wg>/<host>. Jalankan sebagai
-- admin sebelum apply, sesudah apply, dan sesudah rollback.
--
-- Klasifikasi state dari keluaran query 1+2:
--   absent = nol baris grant catat_* untuk principal
--            (pra-delta / sesudah rollback; rute 401).
--   exact  = persis 10 baris kolom di bawah, nol baris
--            tabel-utuh catat_* (sesudah delta v1).
--   drift  = apa pun selain itu (parsial, grant lebar
--            sisa test audit113 SELECT/INSERT/UPDATE
--            tabel-utuh, kolom ekstra) = BLOCK, jangan
--            apply/rollback sebelum drift dijelaskan.
-- Fingerprint = SHA-256 atas baris kanonis query 1+2
-- terurut (format tabel|kolom|privilege huruf kecil),
-- dihitung checker/harness; nilai absent vs exact wajib
-- berbeda, rollback wajib kembali ke fingerprint absent
-- pra-delta yang sama, re-apply idempoten wajib tetap
-- fingerprint exact yang sama.
--
-- Baris exact yang diharapkan (10):
--   catat_config|id|select
--   catat_config|secret_hash|select
--   catat_uang|amount|insert
--   catat_uang|dedupe_key|insert
--   catat_uang|device|insert
--   catat_uang|direction|insert
--   catat_uang|notif_time|insert
--   catat_uang|raw_text|insert
--   catat_uang|raw_title|insert
--   catat_uang|source_pkg|insert

-- Query 1: grant kolom catat_* principal (kanonis).
SELECT CONCAT(Table_name, '|', Column_name, '|',
              LOWER(Column_priv)) AS grant_row
  FROM mysql.columns_priv
 WHERE User = 'paylist_notify_wg' AND Host = '<host>'
   AND Db = '<schema_wg>'
   AND Table_name IN ('catat_config', 'catat_uang')
 ORDER BY grant_row;

-- Query 2: grant tabel-utuh catat_* (wajib nol baris
-- pada state absent maupun exact; baris apa pun = drift).
SELECT CONCAT(Table_name, '||', LOWER(Table_priv))
         AS grant_row
  FROM mysql.tables_priv
 WHERE User = 'paylist_notify_wg' AND Host = '<host>'
   AND Db = '<schema_wg>'
   AND Table_name IN ('catat_config', 'catat_uang')
   AND Table_priv <> ''
 ORDER BY grant_row;
-- Catatan: baris tables_priv Table_priv='' adalah
-- placeholder grant kolom MariaDB, bukan grant
-- tabel-utuh; filter di atas wajib.

-- Query 3: prasyarat tabel recorder ada + bentuk kolom
-- kunci (fingerprint skema; delta grant tidak boleh
-- mengubah skema, nilai sebelum/sesudah wajib sama).
SELECT CONCAT(TABLE_NAME, '|', COLUMN_NAME, '|',
              COLUMN_TYPE, '|', IS_NULLABLE) AS col_row
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = '<schema_wg>'
   AND TABLE_NAME IN ('catat_config', 'catat_uang')
 ORDER BY col_row;

-- Query 4: indeks unik dedupe (jaminan tepat-sekali
-- recorder; wajib uq_catat_dedupe UNIQUE dedupe_key).
SELECT CONCAT(TABLE_NAME, '|', INDEX_NAME, '|',
              NON_UNIQUE, '|', COLUMN_NAME) AS idx_row
  FROM information_schema.STATISTICS
 WHERE TABLE_SCHEMA = '<schema_wg>'
   AND TABLE_NAME IN ('catat_config', 'catat_uang')
 ORDER BY idx_row;
