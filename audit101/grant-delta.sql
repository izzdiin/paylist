-- Audit101-B — delta grant SELECT sempit principal notify.
-- USULAN staging/iso saja. BELUM dijalankan di produksi/staging
-- live; provisi nyata = keputusan owner + gerbang terpisah.
-- Dasar: re-audit audit100 (R8 + gap matcher), principal
-- audit94 (notify_principal.sql d03def75), query terjangkau
-- notify pada tree final-patched audit100 + helper
-- support/kode_unik_alloc.php.
--
-- Prinsip: TOLAK grant lebar. Tidak ada SELECT tabel utuh baru,
-- tidak ada INSERT/UPDATE/DELETE/DDL baru, tidak ada akses
-- skema lain. Kolom sensitif (result_json, evidence_key mentah,
-- digits watch mentah, receipt_ref mentah) TIDAK diberikan;
-- validasi duplikat/ACK memakai view proyeksi hash di bawah.
-- View WAJIB SQL SECURITY DEFINER dengan DEFINER = akun writer
-- otoritas (bukan notify, bukan pool web, bukan root di
-- produksi); principal notify hanya SELECT view. Ganti
-- <schema_wg>/<schema_v2>/<host>/<writer_*> saat provisi owner.
-- Penerapan view+revoke di bawah TERKOPEL perubahan kode
-- duplicate-decision (bagian A): sebelum kode membaca view,
-- jangan cabut grant lama yang masih dipakai kode lama dan
-- jangan beri SELECT result_json/evidence_key sebagai jalan
-- pintas — R8 tetap fail-closed (500 park, nol kredit kedua).

-- ================= Warganet =================
-- Matcher: warganet_tombstone_totals()
--   SELECT total FROM paylist_legacy_tombstone_total
GRANT SELECT (total)
  ON `<schema_wg>`.paylist_legacy_tombstone_total
  TO 'paylist_notify_wg'@'<host>';
-- Matcher/apply: paylist_d36_tombstone_nominals()
--   SELECT expected_nominal, invoice_id FROM paylist_code_tombstone
GRANT SELECT (expected_nominal, invoice_id)
  ON `<schema_wg>`.paylist_code_tombstone
  TO 'paylist_notify_wg'@'<host>';
-- Matcher temporal: paylist_a57_generation_latest()
--   SELECT id, payment_id, kode_unik, expected_nominal, kind,
--          allocated_at FROM paylist_allocation_generations
--   WHERE payment_id = ? ORDER BY id DESC LIMIT 1
GRANT SELECT (id, payment_id, kode_unik, expected_nominal, kind,
              allocated_at)
  ON `<schema_wg>`.paylist_allocation_generations
  TO 'paylist_notify_wg'@'<host>';
-- TANPA grant retention_config/history/merchant_*: tidak ada
-- query terjangkau notify pada tree final (eligibility EXPIRED
-- memakai snapshot merchant_id+deadline di baris payment yang
-- sudah ter-grant). Least privilege: jangan beri "untuk jaga-jaga".

-- Proyeksi tuple terverifikasi (pengganti SELECT
-- paylist_manual_operations incl. result_json mentah).
-- evidence_key hanya sebagai SHA-256; tuple_sha256 + field
-- tuple non-bukti diekspos untuk silang-periksa log/payment/
-- ledger oleh kode bagian A.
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

-- Menggantikan SELECT tabel utuh paylist_manual_releases
-- audit94 (yang mengekspos evidence_key mentah).
CREATE OR REPLACE
  DEFINER='<writer_wg>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_release_status AS
  SELECT id, account, log_id, payment_id,
         SHA2(evidence_key, 256) AS evidence_sha256,
         bound_by, provider, amount, action, consumed_at, idtrx
    FROM `<schema_wg>`.paylist_manual_releases;
GRANT SELECT ON `<schema_wg>`.paylist_notify_release_status
  TO 'paylist_notify_wg'@'<host>';

-- Watch/receipt-claim: baca status via hash saja. INSERT watch
-- (paylist_evidence_watch_add) dan INSERT receipt claim
-- (paylist_claim_receipt_ref) adalah gap TULIS terpisah di luar
-- scope SELECT ini — tidak digrant di sini, residual A/owner.
CREATE OR REPLACE
  DEFINER='<writer_wg>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_watch_status AS
  SELECT SHA2(digits, 256) AS digits_sha256,
         account, provider, log_id, target_id
    FROM `<schema_wg>`.paylist_evidence_watch;
GRANT SELECT ON `<schema_wg>`.paylist_notify_watch_status
  TO 'paylist_notify_wg'@'<host>';

CREATE OR REPLACE
  DEFINER='<writer_wg>'@'<writer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_receipt_claim_status AS
  SELECT SHA2(receipt_ref, 256) AS receipt_sha256,
         log_id, account
    FROM `<schema_wg>`.paylist_receipt_claims;
GRANT SELECT ON `<schema_wg>`.paylist_notify_receipt_claim_status
  TO 'paylist_notify_wg'@'<host>';

-- ================= v2New =================
-- Kolom cermin WG; bentuk tabel generasi/tombstone v2 aktual
-- WAJIB diverifikasi pada skema deV2 di composed bagian A
-- sebelum provisi (di iso sintetik, bukan bukti skema live).
GRANT SELECT (expected_nominal, invoice_id)
  ON `<schema_v2>`.paylist_code_tombstone
  TO 'qris_notify_v2'@'<host>';
GRANT SELECT (id, payment_id, kode_unik, expected_nominal, kind,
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

-- ===== REVOKE lebar lama (TERKOPEL kode A, owner-gated) =====
-- Jangan jalankan sebelum kode duplicate/matcher membaca view
-- di atas dan composed iso hijau. Dicatat agar grant lebar
-- lama tidak bertahan diam-diam:
-- REVOKE SELECT ON `<schema_wg>`.paylist_manual_releases
--   FROM 'paylist_notify_wg'@'<host>';
-- REVOKE SELECT ON `<schema_v2>`.qris_evidence_bindings
--   FROM 'qris_notify_v2'@'<host>';
-- REVOKE SELECT ON `<schema_v2>`.qris_manual_releases
--   FROM 'qris_notify_v2'@'<host>';
-- v2 audit94 juga SELECT,INSERT retention_config/history +
-- SELECT,INSERT,UPDATE merchant_registry/alias + SELECT,INSERT
-- merchant_tenant + SELECT,INSERT allocation_generations +
-- SELECT code_tombstone tabel utuh: sempitkan ke kolom di atas /
-- cabut tulisnya HANYA sesudah pemetaan query v2 terjangkau
-- diverifikasi di composed A (bentuk matcher v2 tidak ada di
-- tree final-patched audit100 — UNKNOWN, jangan tebak cabut).
-- WG payment/pelanggan/mitra SELECT,UPDATE tabel utuh audit94
-- juga lebar pra-ada: penyempitan kolomnya pekerjaan terpisah,
-- tidak disentuh delta ini agar tidak mematahkan apply.
