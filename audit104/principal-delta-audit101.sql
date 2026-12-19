-- Audit101-A principal: delta grant sempit + view proyeksi
-- hash (turunan usulan audit101-B grant-delta.sql, dikoreksi
-- terhadap query aktual kedua tree). USULAN iso/staging saja;
-- BELUM dijalankan di staging live/produksi. Provisi nyata =
-- keputusan owner + gerbang terpisah, terkopling patch kode
-- duplicate-decision membaca view (principal.patch).
-- Koreksi dari B: v2 legacy tombstone SELECT(total) ditambah
-- (qris_tombstone_totals), kolom generasi v2 = proforma_id
-- (bukan payment_id), view watch/receipt v2 ditambah, dan
-- INSERT kolom watch sempit ditambah sebagai gap tulis
-- terpisah (anchor auto struk Shopee; tanpa ini first
-- delivery Shopee fail-closed 500). Tanpa SELECT
-- result_json/evidence_key/digits/receipt_ref mentah, tanpa
-- INSERT/UPDATE/DELETE ops/bindings/releases/tombstone/
-- generasi, tanpa retention/merchant (tidak terjangkau
-- notify; eligibility EXPIRED memakai snapshot payment/
-- proforma). View SQL SECURITY DEFINER, DEFINER wajib akun
-- writer otoritas (bukan notify/web/root produksi).
-- REVOKE di bawah hanya sesudah kode view terdeploy +
-- composed iso hijau (di iso audit101-A dijalankan untuk
-- membuktikan jalur view, bukan grant lebar lama).

-- === Warganet ===
GRANT SELECT (total)
  ON `<schema_wg>`.paylist_legacy_tombstone_total
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT (expected_nominal, invoice_id)
  ON `<schema_wg>`.paylist_code_tombstone
  TO 'paylist_notify_wg'@'<host>';
GRANT SELECT (id, payment_id, kode_unik, expected_nominal, kind,
              allocated_at)
  ON `<schema_wg>`.paylist_allocation_generations
  TO 'paylist_notify_wg'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_wg>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_tuple_status AS
  SELECT operation_key_hash, account, actor, payment_id,
         id_pelanggan, state, result_code, idtrx, amount,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.kind'))
           AS tuple_kind,
         CAST(JSON_EXTRACT(result_json, '$.tuple.log_id')
           AS UNSIGNED) AS tuple_log_id,
         CAST(JSON_EXTRACT(result_json, '$.tuple.payment_id')
           AS UNSIGNED) AS tuple_payment_id,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.target'))
           AS tuple_target,
         CAST(JSON_EXTRACT(result_json, '$.tuple.amount')
           AS UNSIGNED) AS tuple_amount,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.actor'))
           AS tuple_actor,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.provider'))
           AS tuple_provider,
         SHA2(JSON_UNQUOTE(
           JSON_EXTRACT(result_json, '$.tuple.evidence_key')), 256)
           AS tuple_evidence_sha256,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.paid_at'))
           AS tuple_paid_at,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.action'))
           AS tuple_action,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple_sha256'))
           AS tuple_sha256,
         JSON_UNQUOTE(JSON_EXTRACT(result_json,
           '$.settlement.idtrx')) AS settlement_idtrx
    FROM `<schema_wg>`.paylist_manual_operations;
GRANT SELECT ON `<schema_wg>`.paylist_notify_tuple_status
  TO 'paylist_notify_wg'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_wg>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_binding_status AS
  SELECT SHA2(evidence_key, 256) AS evidence_sha256,
         log_id, target_id, action, bound_by
    FROM `<schema_wg>`.paylist_evidence_bindings;
GRANT SELECT ON `<schema_wg>`.paylist_notify_binding_status
  TO 'paylist_notify_wg'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_wg>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_release_status AS
  SELECT id, account, log_id, payment_id,
         SHA2(evidence_key, 256) AS evidence_sha256,
         bound_by, provider, amount, action, consumed_at, idtrx
    FROM `<schema_wg>`.paylist_manual_releases;
GRANT SELECT ON `<schema_wg>`.paylist_notify_release_status
  TO 'paylist_notify_wg'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_wg>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_watch_status AS
  SELECT SHA2(digits, 256) AS digits_sha256,
         account, provider, log_id, target_id
    FROM `<schema_wg>`.paylist_evidence_watch;
GRANT SELECT ON `<schema_wg>`.paylist_notify_watch_status
  TO 'paylist_notify_wg'@'<host>';
GRANT INSERT (digits, account, provider, log_id, target_id)
  ON `<schema_wg>`.paylist_evidence_watch
  TO 'paylist_notify_wg'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_wg>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_receipt_claim_status AS
  SELECT SHA2(receipt_ref, 256) AS receipt_sha256,
         log_id, account
    FROM `<schema_wg>`.paylist_receipt_claims;
GRANT SELECT ON `<schema_wg>`.paylist_notify_receipt_claim_status
  TO 'paylist_notify_wg'@'<host>';
REVOKE SELECT ON `<schema_wg>`.paylist_manual_releases
  FROM 'paylist_notify_wg'@'<host>';

-- === v2New ===
GRANT SELECT (total)
  ON `<schema_v2>`.paylist_legacy_tombstone_total
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT (expected_nominal, invoice_id)
  ON `<schema_v2>`.paylist_code_tombstone
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT (id, proforma_id, kode_unik, expected_nominal, kind,
              allocated_at)
  ON `<schema_v2>`.qris_allocation_generations
  TO 'qris_notify_v2'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_v2>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_v2>`.qris_notify_tuple_status AS
  SELECT operation_key_hash, account, actor, payment_id,
         id_pelanggan, state, result_code, idtrx, amount,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.kind'))
           AS tuple_kind,
         CAST(JSON_EXTRACT(result_json, '$.tuple.log_id')
           AS UNSIGNED) AS tuple_log_id,
         CAST(JSON_EXTRACT(result_json, '$.tuple.payment_id')
           AS UNSIGNED) AS tuple_payment_id,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.target'))
           AS tuple_target,
         CAST(JSON_EXTRACT(result_json, '$.tuple.amount')
           AS UNSIGNED) AS tuple_amount,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.actor'))
           AS tuple_actor,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.provider'))
           AS tuple_provider,
         SHA2(JSON_UNQUOTE(
           JSON_EXTRACT(result_json, '$.tuple.evidence_key')), 256)
           AS tuple_evidence_sha256,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.paid_at'))
           AS tuple_paid_at,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple.action'))
           AS tuple_action,
         JSON_UNQUOTE(JSON_EXTRACT(result_json, '$.tuple_sha256'))
           AS tuple_sha256,
         JSON_UNQUOTE(JSON_EXTRACT(result_json,
           '$.settlement.idtrx')) AS settlement_idtrx
    FROM `<schema_v2>`.qris_release_operations;
GRANT SELECT ON `<schema_v2>`.qris_notify_tuple_status
  TO 'qris_notify_v2'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_v2>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_v2>`.qris_notify_binding_status AS
  SELECT SHA2(evidence_key, 256) AS evidence_sha256,
         log_id, target_id, action, bound_by
    FROM `<schema_v2>`.qris_evidence_bindings;
GRANT SELECT ON `<schema_v2>`.qris_notify_binding_status
  TO 'qris_notify_v2'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_v2>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_v2>`.qris_notify_release_status AS
  SELECT id, account, log_id, payment_id,
         SHA2(evidence_key, 256) AS evidence_sha256,
         bound_by, provider, amount, action, consumed_at, idtrx
    FROM `<schema_v2>`.qris_manual_releases;
GRANT SELECT ON `<schema_v2>`.qris_notify_release_status
  TO 'qris_notify_v2'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_v2>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_v2>`.qris_notify_watch_status AS
  SELECT SHA2(digits, 256) AS digits_sha256,
         account, provider, log_id, target_id
    FROM `<schema_v2>`.qris_evidence_watch;
GRANT SELECT ON `<schema_v2>`.qris_notify_watch_status
  TO 'qris_notify_v2'@'<host>';
GRANT INSERT (digits, account, provider, log_id, target_id)
  ON `<schema_v2>`.qris_evidence_watch
  TO 'qris_notify_v2'@'<host>';
CREATE OR REPLACE
  DEFINER='<writer_v2>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_v2>`.qris_notify_receipt_claim_status AS
  SELECT SHA2(receipt_ref, 256) AS receipt_sha256,
         log_id, account
    FROM `<schema_v2>`.qris_receipt_claims;
GRANT SELECT ON `<schema_v2>`.qris_notify_receipt_claim_status
  TO 'qris_notify_v2'@'<host>';
-- REVOKE v2 bindings/releases DITAHAN: kode qris_match/notify
-- v2 belum membaca view (paritas duplicate-decision v2 =
-- residual terpisah); mencabut sekarang mematahkan matcher
-- v2. Jangan jalankan sebelum patch v2 + composed hijau:
-- REVOKE SELECT ON `<schema_v2>`.qris_evidence_bindings
--   FROM 'qris_notify_v2'@'<host>';
-- REVOKE SELECT ON `<schema_v2>`.qris_manual_releases
--   FROM 'qris_notify_v2'@'<host>';
