-- Audit102 integrasi final: delta principal terpaku
-- R1 (hash tuple kanonis penuh WG + cermin v2) + R2
-- (kontrak watch tervalidasi, TANPA grant INSERT watch
-- langsung) + paritas v2 duplicate-ACK. Basis audit101
-- principal-delta 6322cb9c; WG dari R1 78385aa1, v2 dari
-- principal-delta-v2 11672dd0 + fungsi cermin R1.
-- USULAN iso/staging saja; BELUM dijalankan staging live/
-- produksi. Provisi = keputusan owner + gerbang terpisah.
-- Kopling kode: paylist_match/qris_match audit102 wajib
-- satu jendela dengan delta ini (kode baru tanpa delta =
-- 500 park fail-closed; delta tanpa kode = celah lama).
-- Bila staging sudah terpasang delta audit101 (grant
-- INSERT watch ada), jalankan validated-watch-contract.sql
-- (REVOKE + prosedur) sebagai pengganti bagian prosedur
-- di sini; jangan beri INSERT watch mentah baru.
-- Revoke raw-key v2 terpisah: revoke-rawkey-v2.sql, hanya
-- sesudah kode+view+prosedur hijau composed.
-- Definer fungsi/view/prosedur = writer otoritas (bukan
-- notify/web/root produksi), wajib SELECT tabel dasar +
-- EXECUTE rutinnya sendiri. Binlog: periksa privilege
-- pembuatan fungsi NOT DETERMINISTIC preflight.
-- result_json utf8mb4 wajib diverifikasi saat provisi;
-- emoji aktor/bukti di MariaDB 10.5 park fail-closed.

-- === Warganet ===
-- Akun DEFINER terpisah dari writer authority: grant
-- EXECUTE rutin ke writer melanggar whitelist DML-scoped
-- authority (terbukti composed run1 BLOCK_PIN_MISMATCH),
-- jadi definer = akun minimal tersendiri (bukan login
-- aplikasi): SELECT tabel dasar view/fungsi, SELECT kolom
-- log prosedur, INSERT kolom watch prosedur, EXECUTE
-- rutinnya sendiri (di bawah). Tanpa UPDATE/DELETE/DDL.
GRANT SELECT ON `<schema_wg>`.paylist_manual_operations
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT ON `<schema_wg>`.paylist_evidence_bindings
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT ON `<schema_wg>`.paylist_manual_releases
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT ON `<schema_wg>`.paylist_evidence_watch
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT ON `<schema_wg>`.paylist_receipt_claims
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT (id, receipt_ref, applied_at)
  ON `<schema_wg>`.paylist_log
  TO '<definer_wg>'@'<definer_host>';
GRANT INSERT (digits, account, provider, log_id, target_id)
  ON `<schema_wg>`.paylist_evidence_watch
  TO '<definer_wg>'@'<definer_host>';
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
-- Audit102-R1 (re-audit audit101 7865145219): hash tuple
-- kanonis penuh dihitung ulang DI DALAM boundary DEFINER,
-- hanya hash yang keluar ke principal notify. View lama
-- hanya meneruskan tuple_sha256 tersimpan dan tidak membawa
-- candidates/ledger_snapshot_ids, sehingga mutasi kedua
-- field itu (hash tersimpan utuh) tidak terlihat validator
-- notify (false ACK), sedangkan validator lama operator
-- menolak. Fungsi di bawah membaca result_json mentah
-- sebagai writer otoritas (DEFINER), memvalidasi bentuk
-- dokumen/tuple/settlement secara ketat (tipe JSON persis,
-- kunci persis tanpa duplikat/ekstra, tanpa lone surrogate),
-- membangun ulang JSON kanonis yang byte-identik dengan
-- paylist_release_tuple_canonical()+json_encode(...,
-- JSON_UNESCAPED_SLASHES) di PHP (termasuk escape \uXXXX
-- non-ASCII + pasangan surrogate, candidates/snapshot
-- bentuk kanonis terurut unik wajib), dan mengembalikan
-- SHA-256-nya saja.
-- Bentuk invalid/hilang = NULL (fail-closed di PHP).
-- TANPA grant EXECUTE ke principal notify (EXECUTE hanya
-- akun DEFINER terpisah di bawah) dan TANPA SELECT
-- result_json/evidence_key/candidates mentah ke web;
-- principal hanya SELECT view seperti audit101. Definer
-- fungsi+view = writer otoritas yang sama, wajib punya
-- SELECT paylist_manual_operations. Provisi fungsi oleh
-- admin: bila binlog aktif, pembuatan fungsi
-- NOT DETERMINISTIC READS SQL DATA butuh privilege sesuai
-- kebijakan server (SUPER/log_bin_trust_function_creators)
-- -- periksa preflight, jangan longgarkan global demi ini.
-- result_json diasumsikan teks JSON utf8mb4 (penulis tuple
-- json_encode PHP); verifikasi charset kolom saat provisi.
-- Rollback view ke definisi audit101 membuka kembali R1;
-- rollback aman = kode baru tetap (kolom hilang -> 500
-- park) atau cabut SELECT view, bukan view lama + kode lama.
DELIMITER $$
CREATE OR REPLACE
  DEFINER='<definer_wg>'@'<definer_host>'
  FUNCTION `<schema_wg>`.paylist_php_json_string(p_s LONGTEXT)
  RETURNS LONGTEXT CHARSET utf8mb4
  DETERMINISTIC NO SQL SQL SECURITY DEFINER
BEGIN
  DECLARE v_out LONGTEXT DEFAULT '"';
  DECLARE v_i INT DEFAULT 1;
  DECLARE v_n INT;
  DECLARE v_ch LONGTEXT;
  DECLARE v_hex VARCHAR(8);
  DECLARE v_cp BIGINT;
  DECLARE v_bs CHAR(1) DEFAULT CHAR(92);
  IF p_s IS NULL THEN RETURN NULL; END IF;
  SET v_n = CHAR_LENGTH(p_s);
  WHILE v_i <= v_n DO
    SET v_ch = SUBSTRING(p_s, v_i, 1);
    SET v_hex = HEX(CONVERT(v_ch USING utf8mb4));
    IF LENGTH(v_hex) = 2 THEN
      SET v_cp = CONV(v_hex, 16, 10);
    ELSEIF LENGTH(v_hex) = 4 THEN
      SET v_cp = ((CONV(SUBSTRING(v_hex, 1, 2), 16, 10) & 31) << 6)
               | (CONV(SUBSTRING(v_hex, 3, 2), 16, 10) & 63);
    ELSEIF LENGTH(v_hex) = 6 THEN
      SET v_cp = ((CONV(SUBSTRING(v_hex, 1, 2), 16, 10) & 15) << 12)
               | ((CONV(SUBSTRING(v_hex, 3, 2), 16, 10) & 63) << 6)
               | (CONV(SUBSTRING(v_hex, 5, 2), 16, 10) & 63);
    ELSEIF LENGTH(v_hex) = 8 THEN
      SET v_cp = ((CONV(SUBSTRING(v_hex, 1, 2), 16, 10) & 7) << 18)
               | ((CONV(SUBSTRING(v_hex, 3, 2), 16, 10) & 63) << 12)
               | ((CONV(SUBSTRING(v_hex, 5, 2), 16, 10) & 63) << 6)
               | (CONV(SUBSTRING(v_hex, 7, 2), 16, 10) & 63);
    ELSE
      RETURN NULL;
    END IF;
    IF v_ch = '"' THEN
      SET v_out = CONCAT(v_out, v_bs, '"');
    ELSEIF v_ch = v_bs THEN
      SET v_out = CONCAT(v_out, v_bs, v_bs);
    ELSEIF v_cp = 8 THEN
      SET v_out = CONCAT(v_out, v_bs, 'b');
    ELSEIF v_cp = 9 THEN
      SET v_out = CONCAT(v_out, v_bs, 't');
    ELSEIF v_cp = 10 THEN
      SET v_out = CONCAT(v_out, v_bs, 'n');
    ELSEIF v_cp = 12 THEN
      SET v_out = CONCAT(v_out, v_bs, 'f');
    ELSEIF v_cp = 13 THEN
      SET v_out = CONCAT(v_out, v_bs, 'r');
    ELSEIF v_cp < 32 THEN
      SET v_out = CONCAT(v_out, v_bs, 'u',
                         LPAD(LOWER(HEX(v_cp)), 4, '0'));
    ELSEIF v_cp < 128 THEN
      -- ASCII tercetak + DEL 0x7f + '/' mentah: persis
      -- json_encode PHP JSON_UNESCAPED_SLASHES.
      SET v_out = CONCAT(v_out, v_ch);
    ELSEIF v_cp <= 65535 THEN
      SET v_out = CONCAT(v_out, v_bs, 'u',
                         LPAD(LOWER(HEX(v_cp)), 4, '0'));
    ELSE
      SET v_out = CONCAT(v_out, v_bs, 'u',
        LPAD(LOWER(HEX(55296 + ((v_cp - 65536) >> 10))), 4, '0'),
        v_bs, 'u',
        LPAD(LOWER(HEX(56320 + ((v_cp - 65536) & 1023))), 4, '0'));
    END IF;
    SET v_i = v_i + 1;
  END WHILE;
  RETURN CONCAT(v_out, '"');
END$$
CREATE OR REPLACE
  DEFINER='<definer_wg>'@'<definer_host>'
  FUNCTION `<schema_wg>`.paylist_tuple_id_array_canonical(p_arr LONGTEXT)
  RETURNS LONGTEXT CHARSET ascii
  DETERMINISTIC NO SQL SQL SECURITY DEFINER
BEGIN
  DECLARE v_n INT;
  DECLARE v_i INT DEFAULT 0;
  DECLARE v_type VARCHAR(32);
  DECLARE v_val DECIMAL(20, 0);
  DECLARE v_last BIGINT DEFAULT 0;
  DECLARE v_out LONGTEXT DEFAULT '[';
  IF p_arr IS NULL OR JSON_VALID(p_arr) = 0
     OR JSON_TYPE(p_arr) <> 'ARRAY' THEN
    RETURN NULL;
  END IF;
  SET v_n = JSON_LENGTH(p_arr);
  -- Batas fail-closed: tuple sah candidates/snapshot jauh
  -- di bawah ini; di atasnya ACK notify park 500, validator
  -- operator tidak terpengaruh.
  IF v_n > 512 THEN RETURN NULL; END IF;
  -- Penulis tuple selalu menyimpan bentuk kanonis terurut
  -- naik unik (paylist_release_tuple_canonical sebelum
  -- json_encode). Bentuk tersimpan tak terurut/duplikat
  -- ditolak fail-closed (validator lama menerimanya
  -- sesudah kanonisasi; notify lebih ketat, tidak pernah
  -- lebih longgar) -- satu lintasan, tanpa sort SQL mahal.
  WHILE v_i < v_n DO
    SET v_type = JSON_TYPE(JSON_EXTRACT(p_arr, CONCAT('$[', v_i, ']')));
    IF v_type NOT IN ('INTEGER', 'UNSIGNED INTEGER') THEN
      RETURN NULL;
    END IF;
    SET v_val = CAST(JSON_EXTRACT(p_arr, CONCAT('$[', v_i, ']'))
                     AS DECIMAL(20, 0));
    IF v_val <= v_last OR v_val > 9223372036854775807 THEN
      RETURN NULL;
    END IF;
    SET v_out = CONCAT(v_out, IF(v_i = 0, '', ','),
                       CAST(v_val AS CHAR));
    SET v_last = v_val;
    SET v_i = v_i + 1;
  END WHILE;
  RETURN CONCAT(v_out, ']');
END$$
CREATE OR REPLACE
  DEFINER='<definer_wg>'@'<definer_host>'
  FUNCTION `<schema_wg>`.paylist_notify_tuple_recomputed_sha256(
    p_key CHAR(64) CHARSET ascii)
  RETURNS CHAR(64) CHARSET ascii
  NOT DETERMINISTIC READS SQL DATA SQL SECURITY DEFINER
BEGIN
  DECLARE v_json LONGTEXT;
  DECLARE v_stripped LONGTEXT;
  DECLARE v_keys VARCHAR(512);
  DECLARE v_key VARCHAR(64);
  DECLARE v_count INT;
  DECLARE v_origin INT DEFAULT 0;
  DECLARE v_settle_type VARCHAR(32);
  DECLARE v_log_id DECIMAL(20, 0);
  DECLARE v_payment_id DECIMAL(20, 0);
  DECLARE v_amount DECIMAL(20, 0);
  DECLARE v_target LONGTEXT;
  DECLARE v_actor LONGTEXT;
  DECLARE v_provider LONGTEXT;
  DECLARE v_evidence_key LONGTEXT;
  DECLARE v_evidence_sha256 LONGTEXT;
  DECLARE v_paid_at LONGTEXT;
  DECLARE v_action LONGTEXT;
  DECLARE v_cands LONGTEXT;
  DECLARE v_snap LONGTEXT;
  DECLARE v_canon LONGTEXT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN RETURN NULL; END;
  IF p_key IS NULL
     OR BINARY p_key NOT REGEXP '^[0-9a-f]{64}$' THEN
    RETURN NULL;
  END IF;
  SELECT result_json INTO v_json
    FROM `<schema_wg>`.paylist_manual_operations
   WHERE BINARY operation_key_hash = BINARY p_key LIMIT 1;
  IF v_json IS NULL OR JSON_VALID(v_json) = 0
     OR JSON_TYPE(v_json) <> 'OBJECT' THEN
    RETURN NULL;
  END IF;
  -- Lone surrogate: json_decode PHP menolak dokumennya,
  -- parser MariaDB bisa menggantinya; tolak eksplisit.
  -- Pasangan surrogate sah (emoji penulis PHP) diloloskan.
  SET v_stripped = REGEXP_REPLACE(v_json,
    '\\\\u[dD][89aAbB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}',
    '');
  IF v_stripped REGEXP '\\\\u[dD][89a-fA-F][0-9a-fA-F]{2}' THEN
    RETURN NULL;
  END IF;
  -- Kunci duplikat/ekstra/ter-escape: parser PHP (kunci
  -- terakhir menang) vs MariaDB bisa berbeda; tiap kunci
  -- wajib muncul tepat sekali sebagai teks mentah. Nilai
  -- string yang memuat teks kunci berkuot ikut tertolak
  -- (fail-closed; aktor/bukti sah tidak berbentuk itu).
  SET v_keys = CONCAT(
    'kind,tuple,tuple_sha256,settlement,origin_hash,',
    'v,log_id,payment_id,target,amount,actor,provider,',
    'evidence_key,evidence_sha256,paid_at,paid_at_tz,',
    'action,candidates,ledger_snapshot_ids,idtrx');
  WHILE v_keys <> '' DO
    SET v_key = SUBSTRING_INDEX(v_keys, ',', 1);
    SET v_keys = IF(LOCATE(',', v_keys) = 0, '',
                    SUBSTRING(v_keys, LOCATE(',', v_keys) + 1));
    SET v_count = (LENGTH(BINARY v_json)
      - LENGTH(REPLACE(BINARY v_json,
                       BINARY CONCAT('"', v_key, '"'), '')))
      DIV (LENGTH(v_key) + 2);
    IF v_key IN ('origin_hash', 'idtrx') THEN
      IF v_count > 1 THEN RETURN NULL; END IF;
    ELSEIF v_count <> 1 THEN
      RETURN NULL;
    END IF;
    IF v_key = 'origin_hash' THEN SET v_origin = v_count; END IF;
  END WHILE;
  IF JSON_LENGTH(v_json) <> 4 + v_origin
     OR JSON_CONTAINS_PATH(v_json, 'all', '$.kind', '$.tuple',
          '$.tuple_sha256', '$.settlement') = 0
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.kind')) <> 'STRING'
     OR BINARY JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.kind'))
        <> BINARY 'paylist-release84'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple')) <> 'OBJECT'
     OR JSON_LENGTH(JSON_EXTRACT(v_json, '$.tuple')) <> 14
     OR JSON_CONTAINS_PATH(v_json, 'all', '$.tuple.v',
          '$.tuple.log_id', '$.tuple.payment_id', '$.tuple.target',
          '$.tuple.amount', '$.tuple.actor', '$.tuple.provider',
          '$.tuple.evidence_key', '$.tuple.evidence_sha256',
          '$.tuple.paid_at', '$.tuple.paid_at_tz', '$.tuple.action',
          '$.tuple.candidates', '$.tuple.ledger_snapshot_ids') = 0
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple_sha256')) <> 'STRING'
     OR BINARY JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple_sha256'))
        NOT REGEXP '^[0-9a-f]{64}$' THEN
    RETURN NULL;
  END IF;
  IF v_origin = 1 AND (
       JSON_TYPE(JSON_EXTRACT(v_json, '$.origin_hash')) <> 'STRING'
       OR (BINARY JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.origin_hash'))
             <> BINARY ''
           AND BINARY JSON_UNQUOTE(
                 JSON_EXTRACT(v_json, '$.origin_hash'))
               NOT REGEXP '^[0-9a-f]{64}$')) THEN
    RETURN NULL;
  END IF;
  -- Settlement: null persis (reservasi) atau objek tunggal
  -- {idtrx:string} (settled); bentuk lain invalid.
  SET v_settle_type = JSON_TYPE(JSON_EXTRACT(v_json, '$.settlement'));
  IF v_settle_type = 'NULL' THEN
    SET v_count = (LENGTH(BINARY v_json)
      - LENGTH(REPLACE(BINARY v_json, BINARY '"idtrx"', ''))) DIV 7;
    IF v_count <> 0 THEN RETURN NULL; END IF;
  ELSEIF v_settle_type = 'OBJECT' THEN
    IF JSON_LENGTH(JSON_EXTRACT(v_json, '$.settlement')) <> 1
       OR JSON_TYPE(JSON_EXTRACT(v_json, '$.settlement.idtrx'))
          <> 'STRING'
       OR CHAR_LENGTH(JSON_UNQUOTE(
            JSON_EXTRACT(v_json, '$.settlement.idtrx')))
          NOT BETWEEN 1 AND 191 THEN
      RETURN NULL;
    END IF;
  ELSE
    RETURN NULL;
  END IF;
  IF JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.v'))
       NOT IN ('INTEGER', 'UNSIGNED INTEGER')
     OR CAST(JSON_EXTRACT(v_json, '$.tuple.v') AS DECIMAL(20, 0)) <> 84
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.log_id'))
       NOT IN ('INTEGER', 'UNSIGNED INTEGER')
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.payment_id'))
       NOT IN ('INTEGER', 'UNSIGNED INTEGER')
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.amount'))
       NOT IN ('INTEGER', 'UNSIGNED INTEGER') THEN
    RETURN NULL;
  END IF;
  SET v_log_id = CAST(JSON_EXTRACT(v_json, '$.tuple.log_id')
                      AS DECIMAL(20, 0));
  SET v_payment_id = CAST(JSON_EXTRACT(v_json, '$.tuple.payment_id')
                          AS DECIMAL(20, 0));
  SET v_amount = CAST(JSON_EXTRACT(v_json, '$.tuple.amount')
                      AS DECIMAL(20, 0));
  IF v_log_id NOT BETWEEN 1 AND 9223372036854775807
     OR v_payment_id NOT BETWEEN 1 AND 9223372036854775807
     OR v_amount NOT BETWEEN 1 AND 9223372036854775807 THEN
    RETURN NULL;
  END IF;
  IF JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.target')) <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.actor')) <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.provider')) <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.evidence_key'))
        <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.evidence_sha256'))
        <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.paid_at')) <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.paid_at_tz'))
        <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.action')) <> 'STRING'
     OR BINARY JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.paid_at_tz'))
        <> BINARY 'Asia/Jakarta' THEN
    RETURN NULL;
  END IF;
  SET v_target = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.target'));
  SET v_actor = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.actor'));
  SET v_provider = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.provider'));
  SET v_evidence_key = JSON_UNQUOTE(
    JSON_EXTRACT(v_json, '$.tuple.evidence_key'));
  SET v_evidence_sha256 = JSON_UNQUOTE(
    JSON_EXTRACT(v_json, '$.tuple.evidence_sha256'));
  SET v_paid_at = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.paid_at'));
  SET v_action = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.action'));
  IF CHAR_LENGTH(v_target) NOT BETWEEN 1 AND 191
     OR CHAR_LENGTH(v_actor) NOT BETWEEN 1 AND 64
     OR CHAR_LENGTH(v_evidence_key) NOT BETWEEN 6 AND 191
     OR BINARY v_evidence_sha256
        <> BINARY SHA2(v_evidence_key, 256)
     OR BINARY v_paid_at NOT REGEXP
        '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'
     OR NOT (BINARY v_provider = BINARY 'shopeepay'
             OR BINARY v_provider = BINARY 'gopay'
             OR BINARY v_provider = BINARY 'lainnya')
     OR NOT (BINARY v_action = BINARY 'resolve'
             OR BINARY v_action = BINARY 'forcematch'
             OR BINARY v_action = BINARY 'manual-release'
             OR BINARY v_action = BINARY 'containment') THEN
    RETURN NULL;
  END IF;
  SET v_cands = `<schema_wg>`.paylist_tuple_id_array_canonical(
    JSON_EXTRACT(v_json, '$.tuple.candidates'));
  SET v_snap = `<schema_wg>`.paylist_tuple_id_array_canonical(
    JSON_EXTRACT(v_json, '$.tuple.ledger_snapshot_ids'));
  IF v_cands IS NULL OR v_snap IS NULL THEN RETURN NULL; END IF;
  SET v_canon = CONCAT(
    '{"v":84,"log_id":', CAST(v_log_id AS CHAR),
    ',"payment_id":', CAST(v_payment_id AS CHAR),
    ',"target":', `<schema_wg>`.paylist_php_json_string(v_target),
    ',"amount":', CAST(v_amount AS CHAR),
    ',"actor":', `<schema_wg>`.paylist_php_json_string(v_actor),
    ',"provider":', `<schema_wg>`.paylist_php_json_string(v_provider),
    ',"evidence_key":',
      `<schema_wg>`.paylist_php_json_string(v_evidence_key),
    ',"evidence_sha256":',
      `<schema_wg>`.paylist_php_json_string(v_evidence_sha256),
    ',"paid_at":', `<schema_wg>`.paylist_php_json_string(v_paid_at),
    ',"paid_at_tz":"Asia/Jakarta","action":',
      `<schema_wg>`.paylist_php_json_string(v_action),
    ',"candidates":', v_cands,
    ',"ledger_snapshot_ids":', v_snap, '}');
  IF v_canon IS NULL THEN RETURN NULL; END IF;
  RETURN SHA2(v_canon, 256);
END$$
DELIMITER ;
-- EXECUTE hanya untuk akun DEFINER terpisah (view/fungsi berjalan
-- atas namanya); principal notify TIDAK diberi EXECUTE.
GRANT EXECUTE ON FUNCTION `<schema_wg>`.paylist_php_json_string
  TO '<definer_wg>'@'<definer_host>';
GRANT EXECUTE ON FUNCTION
  `<schema_wg>`.paylist_tuple_id_array_canonical
  TO '<definer_wg>'@'<definer_host>';
GRANT EXECUTE ON FUNCTION
  `<schema_wg>`.paylist_notify_tuple_recomputed_sha256
  TO '<definer_wg>'@'<definer_host>';
CREATE OR REPLACE
  DEFINER='<definer_wg>'@'<definer_host>' SQL SECURITY DEFINER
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
           '$.settlement.idtrx')) AS settlement_idtrx,
         `<schema_wg>`.paylist_notify_tuple_recomputed_sha256(
           operation_key_hash) AS tuple_recomputed_sha256,
         JSON_TYPE(JSON_EXTRACT(result_json, '$.settlement'))
           AS settlement_type,
         JSON_TYPE(JSON_EXTRACT(result_json,
           '$.settlement.idtrx')) AS settlement_idtrx_type,
         JSON_LENGTH(JSON_EXTRACT(result_json, '$.settlement'))
           AS settlement_key_count
    FROM `<schema_wg>`.paylist_manual_operations;
GRANT SELECT ON `<schema_wg>`.paylist_notify_tuple_status
  TO 'paylist_notify_wg'@'<host>';
CREATE OR REPLACE
  DEFINER='<definer_wg>'@'<definer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_binding_status AS
  SELECT SHA2(evidence_key, 256) AS evidence_sha256,
         log_id, target_id, action, bound_by
    FROM `<schema_wg>`.paylist_evidence_bindings;
GRANT SELECT ON `<schema_wg>`.paylist_notify_binding_status
  TO 'paylist_notify_wg'@'<host>';
CREATE OR REPLACE
  DEFINER='<definer_wg>'@'<definer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_release_status AS
  SELECT id, account, log_id, payment_id,
         SHA2(evidence_key, 256) AS evidence_sha256,
         bound_by, provider, amount, action, consumed_at, idtrx
    FROM `<schema_wg>`.paylist_manual_releases;
GRANT SELECT ON `<schema_wg>`.paylist_notify_release_status
  TO 'paylist_notify_wg'@'<host>';
CREATE OR REPLACE
  DEFINER='<definer_wg>'@'<definer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_watch_status AS
  SELECT SHA2(digits, 256) AS digits_sha256,
         account, provider, log_id, target_id
    FROM `<schema_wg>`.paylist_evidence_watch;
GRANT SELECT ON `<schema_wg>`.paylist_notify_watch_status
  TO 'paylist_notify_wg'@'<host>';
-- Audit102 R2: kontrak watch tervalidasi (mengganti GRANT
-- INSERT watch langsung audit101 yang terbukti bisa
-- diracuni principal notify). Tanpa parameter account/
-- provider/target: account 'warganet', provider 'auto',
-- target 0, digit 12-32 persis receipt_ref log belum
-- ter-apply; selain itu SIGNAL 1644. EXECUTE notify +
-- akun DEFINER terpisah (MariaDB mewajibkan EXECUTE sendiri).
DROP PROCEDURE IF EXISTS `<schema_wg>`.paylist_notify_watch_anchor;
DELIMITER $$
CREATE DEFINER='<definer_wg>'@'<definer_host>'
  PROCEDURE `<schema_wg>`.paylist_notify_watch_anchor(
    IN p_digits VARCHAR(32) CHARSET ascii, IN p_log_id BIGINT)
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
       AND BINARY receipt_ref = BINARY CONCAT('shopee:', p_digits)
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
GRANT EXECUTE ON PROCEDURE
  `<schema_wg>`.paylist_notify_watch_anchor
  TO '<definer_wg>'@'<definer_host>';
CREATE OR REPLACE
  DEFINER='<definer_wg>'@'<definer_host>' SQL SECURITY DEFINER
  VIEW `<schema_wg>`.paylist_notify_receipt_claim_status AS
  SELECT SHA2(receipt_ref, 256) AS receipt_sha256,
         log_id, account
    FROM `<schema_wg>`.paylist_receipt_claims;
GRANT SELECT ON `<schema_wg>`.paylist_notify_receipt_claim_status
  TO 'paylist_notify_wg'@'<host>';
REVOKE SELECT ON `<schema_wg>`.paylist_manual_releases
  FROM 'paylist_notify_wg'@'<host>';

-- === v2New ===
-- Akun DEFINER terpisah dari writer authority: grant
-- EXECUTE rutin ke writer melanggar whitelist DML-scoped
-- authority (terbukti composed run1 BLOCK_PIN_MISMATCH),
-- jadi definer = akun minimal tersendiri (bukan login
-- aplikasi): SELECT tabel dasar view/fungsi, SELECT kolom
-- log prosedur, INSERT kolom watch prosedur, EXECUTE
-- rutinnya sendiri (di bawah). Tanpa UPDATE/DELETE/DDL.
GRANT SELECT ON `<schema_v2>`.qris_release_operations
  TO '<definer_v2>'@'<definer_host>';
GRANT SELECT ON `<schema_v2>`.qris_evidence_bindings
  TO '<definer_v2>'@'<definer_host>';
GRANT SELECT ON `<schema_v2>`.qris_manual_releases
  TO '<definer_v2>'@'<definer_host>';
GRANT SELECT ON `<schema_v2>`.qris_evidence_watch
  TO '<definer_v2>'@'<definer_host>';
GRANT SELECT ON `<schema_v2>`.qris_receipt_claims
  TO '<definer_v2>'@'<definer_host>';
GRANT SELECT (id, receipt_ref, applied_at)
  ON `<schema_v2>`.qris_notif_log
  TO '<definer_v2>'@'<definer_host>';
GRANT INSERT (digits, account, provider, log_id, target_id)
  ON `<schema_v2>`.qris_evidence_watch
  TO '<definer_v2>'@'<definer_host>';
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
-- Audit102 integrasi cermin R1: hash tuple kanonis penuh
-- boundary DEFINER qris (fungsi cermin WG, tabel
-- qris_release_operations); EXECUTE hanya writer.
DELIMITER $$
CREATE OR REPLACE
  DEFINER='<definer_v2>'@'<definer_host>'
  FUNCTION `<schema_v2>`.qris_php_json_string(p_s LONGTEXT)
  RETURNS LONGTEXT CHARSET utf8mb4
  DETERMINISTIC NO SQL SQL SECURITY DEFINER
BEGIN
  DECLARE v_out LONGTEXT DEFAULT '"';
  DECLARE v_i INT DEFAULT 1;
  DECLARE v_n INT;
  DECLARE v_ch LONGTEXT;
  DECLARE v_hex VARCHAR(8);
  DECLARE v_cp BIGINT;
  DECLARE v_bs CHAR(1) DEFAULT CHAR(92);
  IF p_s IS NULL THEN RETURN NULL; END IF;
  SET v_n = CHAR_LENGTH(p_s);
  WHILE v_i <= v_n DO
    SET v_ch = SUBSTRING(p_s, v_i, 1);
    SET v_hex = HEX(CONVERT(v_ch USING utf8mb4));
    IF LENGTH(v_hex) = 2 THEN
      SET v_cp = CONV(v_hex, 16, 10);
    ELSEIF LENGTH(v_hex) = 4 THEN
      SET v_cp = ((CONV(SUBSTRING(v_hex, 1, 2), 16, 10) & 31) << 6)
               | (CONV(SUBSTRING(v_hex, 3, 2), 16, 10) & 63);
    ELSEIF LENGTH(v_hex) = 6 THEN
      SET v_cp = ((CONV(SUBSTRING(v_hex, 1, 2), 16, 10) & 15) << 12)
               | ((CONV(SUBSTRING(v_hex, 3, 2), 16, 10) & 63) << 6)
               | (CONV(SUBSTRING(v_hex, 5, 2), 16, 10) & 63);
    ELSEIF LENGTH(v_hex) = 8 THEN
      SET v_cp = ((CONV(SUBSTRING(v_hex, 1, 2), 16, 10) & 7) << 18)
               | ((CONV(SUBSTRING(v_hex, 3, 2), 16, 10) & 63) << 12)
               | ((CONV(SUBSTRING(v_hex, 5, 2), 16, 10) & 63) << 6)
               | (CONV(SUBSTRING(v_hex, 7, 2), 16, 10) & 63);
    ELSE
      RETURN NULL;
    END IF;
    IF v_ch = '"' THEN
      SET v_out = CONCAT(v_out, v_bs, '"');
    ELSEIF v_ch = v_bs THEN
      SET v_out = CONCAT(v_out, v_bs, v_bs);
    ELSEIF v_cp = 8 THEN
      SET v_out = CONCAT(v_out, v_bs, 'b');
    ELSEIF v_cp = 9 THEN
      SET v_out = CONCAT(v_out, v_bs, 't');
    ELSEIF v_cp = 10 THEN
      SET v_out = CONCAT(v_out, v_bs, 'n');
    ELSEIF v_cp = 12 THEN
      SET v_out = CONCAT(v_out, v_bs, 'f');
    ELSEIF v_cp = 13 THEN
      SET v_out = CONCAT(v_out, v_bs, 'r');
    ELSEIF v_cp < 32 THEN
      SET v_out = CONCAT(v_out, v_bs, 'u',
                         LPAD(LOWER(HEX(v_cp)), 4, '0'));
    ELSEIF v_cp < 128 THEN
      -- ASCII tercetak + DEL 0x7f + '/' mentah: persis
      -- json_encode PHP JSON_UNESCAPED_SLASHES.
      SET v_out = CONCAT(v_out, v_ch);
    ELSEIF v_cp <= 65535 THEN
      SET v_out = CONCAT(v_out, v_bs, 'u',
                         LPAD(LOWER(HEX(v_cp)), 4, '0'));
    ELSE
      SET v_out = CONCAT(v_out, v_bs, 'u',
        LPAD(LOWER(HEX(55296 + ((v_cp - 65536) >> 10))), 4, '0'),
        v_bs, 'u',
        LPAD(LOWER(HEX(56320 + ((v_cp - 65536) & 1023))), 4, '0'));
    END IF;
    SET v_i = v_i + 1;
  END WHILE;
  RETURN CONCAT(v_out, '"');
END$$
CREATE OR REPLACE
  DEFINER='<definer_v2>'@'<definer_host>'
  FUNCTION `<schema_v2>`.qris_tuple_id_array_canonical(p_arr LONGTEXT)
  RETURNS LONGTEXT CHARSET ascii
  DETERMINISTIC NO SQL SQL SECURITY DEFINER
BEGIN
  DECLARE v_n INT;
  DECLARE v_i INT DEFAULT 0;
  DECLARE v_type VARCHAR(32);
  DECLARE v_val DECIMAL(20, 0);
  DECLARE v_last BIGINT DEFAULT 0;
  DECLARE v_out LONGTEXT DEFAULT '[';
  IF p_arr IS NULL OR JSON_VALID(p_arr) = 0
     OR JSON_TYPE(p_arr) <> 'ARRAY' THEN
    RETURN NULL;
  END IF;
  SET v_n = JSON_LENGTH(p_arr);
  -- Batas fail-closed: tuple sah candidates/snapshot jauh
  -- di bawah ini; di atasnya ACK notify park 500, validator
  -- operator tidak terpengaruh.
  IF v_n > 512 THEN RETURN NULL; END IF;
  -- Penulis tuple selalu menyimpan bentuk kanonis terurut
  -- naik unik (qris_release_tuple_canonical sebelum
  -- json_encode). Bentuk tersimpan tak terurut/duplikat
  -- ditolak fail-closed (validator lama menerimanya
  -- sesudah kanonisasi; notify lebih ketat, tidak pernah
  -- lebih longgar) -- satu lintasan, tanpa sort SQL mahal.
  WHILE v_i < v_n DO
    SET v_type = JSON_TYPE(JSON_EXTRACT(p_arr, CONCAT('$[', v_i, ']')));
    IF v_type NOT IN ('INTEGER', 'UNSIGNED INTEGER') THEN
      RETURN NULL;
    END IF;
    SET v_val = CAST(JSON_EXTRACT(p_arr, CONCAT('$[', v_i, ']'))
                     AS DECIMAL(20, 0));
    IF v_val <= v_last OR v_val > 9223372036854775807 THEN
      RETURN NULL;
    END IF;
    SET v_out = CONCAT(v_out, IF(v_i = 0, '', ','),
                       CAST(v_val AS CHAR));
    SET v_last = v_val;
    SET v_i = v_i + 1;
  END WHILE;
  RETURN CONCAT(v_out, ']');
END$$
CREATE OR REPLACE
  DEFINER='<definer_v2>'@'<definer_host>'
  FUNCTION `<schema_v2>`.qris_notify_tuple_recomputed_sha256(
    p_key CHAR(64) CHARSET ascii)
  RETURNS CHAR(64) CHARSET ascii
  NOT DETERMINISTIC READS SQL DATA SQL SECURITY DEFINER
BEGIN
  DECLARE v_json LONGTEXT;
  DECLARE v_stripped LONGTEXT;
  DECLARE v_keys VARCHAR(512);
  DECLARE v_key VARCHAR(64);
  DECLARE v_count INT;
  DECLARE v_origin INT DEFAULT 0;
  DECLARE v_settle_type VARCHAR(32);
  DECLARE v_log_id DECIMAL(20, 0);
  DECLARE v_payment_id DECIMAL(20, 0);
  DECLARE v_amount DECIMAL(20, 0);
  DECLARE v_target LONGTEXT;
  DECLARE v_actor LONGTEXT;
  DECLARE v_provider LONGTEXT;
  DECLARE v_evidence_key LONGTEXT;
  DECLARE v_evidence_sha256 LONGTEXT;
  DECLARE v_paid_at LONGTEXT;
  DECLARE v_action LONGTEXT;
  DECLARE v_cands LONGTEXT;
  DECLARE v_snap LONGTEXT;
  DECLARE v_canon LONGTEXT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN RETURN NULL; END;
  IF p_key IS NULL
     OR BINARY p_key NOT REGEXP '^[0-9a-f]{64}$' THEN
    RETURN NULL;
  END IF;
  SELECT result_json INTO v_json
    FROM `<schema_v2>`.qris_release_operations
   WHERE BINARY operation_key_hash = BINARY p_key LIMIT 1;
  IF v_json IS NULL OR JSON_VALID(v_json) = 0
     OR JSON_TYPE(v_json) <> 'OBJECT' THEN
    RETURN NULL;
  END IF;
  -- Lone surrogate: json_decode PHP menolak dokumennya,
  -- parser MariaDB bisa menggantinya; tolak eksplisit.
  -- Pasangan surrogate sah (emoji penulis PHP) diloloskan.
  SET v_stripped = REGEXP_REPLACE(v_json,
    '\\\\u[dD][89aAbB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}',
    '');
  IF v_stripped REGEXP '\\\\u[dD][89a-fA-F][0-9a-fA-F]{2}' THEN
    RETURN NULL;
  END IF;
  -- Kunci duplikat/ekstra/ter-escape: parser PHP (kunci
  -- terakhir menang) vs MariaDB bisa berbeda; tiap kunci
  -- wajib muncul tepat sekali sebagai teks mentah. Nilai
  -- string yang memuat teks kunci berkuot ikut tertolak
  -- (fail-closed; aktor/bukti sah tidak berbentuk itu).
  SET v_keys = CONCAT(
    'kind,tuple,tuple_sha256,settlement,origin_hash,',
    'v,log_id,payment_id,target,amount,actor,provider,',
    'evidence_key,evidence_sha256,paid_at,paid_at_tz,',
    'action,candidates,ledger_snapshot_ids,idtrx');
  WHILE v_keys <> '' DO
    SET v_key = SUBSTRING_INDEX(v_keys, ',', 1);
    SET v_keys = IF(LOCATE(',', v_keys) = 0, '',
                    SUBSTRING(v_keys, LOCATE(',', v_keys) + 1));
    SET v_count = (LENGTH(BINARY v_json)
      - LENGTH(REPLACE(BINARY v_json,
                       BINARY CONCAT('"', v_key, '"'), '')))
      DIV (LENGTH(v_key) + 2);
    IF v_key IN ('origin_hash', 'idtrx') THEN
      IF v_count > 1 THEN RETURN NULL; END IF;
    ELSEIF v_count <> 1 THEN
      RETURN NULL;
    END IF;
    IF v_key = 'origin_hash' THEN SET v_origin = v_count; END IF;
  END WHILE;
  IF JSON_LENGTH(v_json) <> 4 + v_origin
     OR JSON_CONTAINS_PATH(v_json, 'all', '$.kind', '$.tuple',
          '$.tuple_sha256', '$.settlement') = 0
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.kind')) <> 'STRING'
     OR BINARY JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.kind'))
        <> BINARY 'paylist-release84'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple')) <> 'OBJECT'
     OR JSON_LENGTH(JSON_EXTRACT(v_json, '$.tuple')) <> 14
     OR JSON_CONTAINS_PATH(v_json, 'all', '$.tuple.v',
          '$.tuple.log_id', '$.tuple.payment_id', '$.tuple.target',
          '$.tuple.amount', '$.tuple.actor', '$.tuple.provider',
          '$.tuple.evidence_key', '$.tuple.evidence_sha256',
          '$.tuple.paid_at', '$.tuple.paid_at_tz', '$.tuple.action',
          '$.tuple.candidates', '$.tuple.ledger_snapshot_ids') = 0
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple_sha256')) <> 'STRING'
     OR BINARY JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple_sha256'))
        NOT REGEXP '^[0-9a-f]{64}$' THEN
    RETURN NULL;
  END IF;
  IF v_origin = 1 AND (
       JSON_TYPE(JSON_EXTRACT(v_json, '$.origin_hash')) <> 'STRING'
       OR (BINARY JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.origin_hash'))
             <> BINARY ''
           AND BINARY JSON_UNQUOTE(
                 JSON_EXTRACT(v_json, '$.origin_hash'))
               NOT REGEXP '^[0-9a-f]{64}$')) THEN
    RETURN NULL;
  END IF;
  -- Settlement: null persis (reservasi) atau objek tunggal
  -- {idtrx:string} (settled); bentuk lain invalid.
  SET v_settle_type = JSON_TYPE(JSON_EXTRACT(v_json, '$.settlement'));
  IF v_settle_type = 'NULL' THEN
    SET v_count = (LENGTH(BINARY v_json)
      - LENGTH(REPLACE(BINARY v_json, BINARY '"idtrx"', ''))) DIV 7;
    IF v_count <> 0 THEN RETURN NULL; END IF;
  ELSEIF v_settle_type = 'OBJECT' THEN
    IF JSON_LENGTH(JSON_EXTRACT(v_json, '$.settlement')) <> 1
       OR JSON_TYPE(JSON_EXTRACT(v_json, '$.settlement.idtrx'))
          <> 'STRING'
       OR CHAR_LENGTH(JSON_UNQUOTE(
            JSON_EXTRACT(v_json, '$.settlement.idtrx')))
          NOT BETWEEN 1 AND 191 THEN
      RETURN NULL;
    END IF;
  ELSE
    RETURN NULL;
  END IF;
  IF JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.v'))
       NOT IN ('INTEGER', 'UNSIGNED INTEGER')
     OR CAST(JSON_EXTRACT(v_json, '$.tuple.v') AS DECIMAL(20, 0)) <> 84
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.log_id'))
       NOT IN ('INTEGER', 'UNSIGNED INTEGER')
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.payment_id'))
       NOT IN ('INTEGER', 'UNSIGNED INTEGER')
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.amount'))
       NOT IN ('INTEGER', 'UNSIGNED INTEGER') THEN
    RETURN NULL;
  END IF;
  SET v_log_id = CAST(JSON_EXTRACT(v_json, '$.tuple.log_id')
                      AS DECIMAL(20, 0));
  SET v_payment_id = CAST(JSON_EXTRACT(v_json, '$.tuple.payment_id')
                          AS DECIMAL(20, 0));
  SET v_amount = CAST(JSON_EXTRACT(v_json, '$.tuple.amount')
                      AS DECIMAL(20, 0));
  IF v_log_id NOT BETWEEN 1 AND 9223372036854775807
     OR v_payment_id NOT BETWEEN 1 AND 9223372036854775807
     OR v_amount NOT BETWEEN 1 AND 9223372036854775807 THEN
    RETURN NULL;
  END IF;
  IF JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.target')) <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.actor')) <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.provider')) <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.evidence_key'))
        <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.evidence_sha256'))
        <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.paid_at')) <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.paid_at_tz'))
        <> 'STRING'
     OR JSON_TYPE(JSON_EXTRACT(v_json, '$.tuple.action')) <> 'STRING'
     OR BINARY JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.paid_at_tz'))
        <> BINARY 'Asia/Jakarta' THEN
    RETURN NULL;
  END IF;
  SET v_target = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.target'));
  SET v_actor = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.actor'));
  SET v_provider = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.provider'));
  SET v_evidence_key = JSON_UNQUOTE(
    JSON_EXTRACT(v_json, '$.tuple.evidence_key'));
  SET v_evidence_sha256 = JSON_UNQUOTE(
    JSON_EXTRACT(v_json, '$.tuple.evidence_sha256'));
  SET v_paid_at = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.paid_at'));
  SET v_action = JSON_UNQUOTE(JSON_EXTRACT(v_json, '$.tuple.action'));
  IF CHAR_LENGTH(v_target) NOT BETWEEN 1 AND 191
     OR CHAR_LENGTH(v_actor) NOT BETWEEN 1 AND 64
     OR CHAR_LENGTH(v_evidence_key) NOT BETWEEN 6 AND 191
     OR BINARY v_evidence_sha256
        <> BINARY SHA2(v_evidence_key, 256)
     OR BINARY v_paid_at NOT REGEXP
        '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'
     OR NOT (BINARY v_provider = BINARY 'shopeepay'
             OR BINARY v_provider = BINARY 'gopay'
             OR BINARY v_provider = BINARY 'lainnya')
     OR NOT (BINARY v_action = BINARY 'resolve'
             OR BINARY v_action = BINARY 'forcematch'
             OR BINARY v_action = BINARY 'manual-release'
             OR BINARY v_action = BINARY 'containment') THEN
    RETURN NULL;
  END IF;
  SET v_cands = `<schema_v2>`.qris_tuple_id_array_canonical(
    JSON_EXTRACT(v_json, '$.tuple.candidates'));
  SET v_snap = `<schema_v2>`.qris_tuple_id_array_canonical(
    JSON_EXTRACT(v_json, '$.tuple.ledger_snapshot_ids'));
  IF v_cands IS NULL OR v_snap IS NULL THEN RETURN NULL; END IF;
  SET v_canon = CONCAT(
    '{"v":84,"log_id":', CAST(v_log_id AS CHAR),
    ',"payment_id":', CAST(v_payment_id AS CHAR),
    ',"target":', `<schema_v2>`.qris_php_json_string(v_target),
    ',"amount":', CAST(v_amount AS CHAR),
    ',"actor":', `<schema_v2>`.qris_php_json_string(v_actor),
    ',"provider":', `<schema_v2>`.qris_php_json_string(v_provider),
    ',"evidence_key":',
      `<schema_v2>`.qris_php_json_string(v_evidence_key),
    ',"evidence_sha256":',
      `<schema_v2>`.qris_php_json_string(v_evidence_sha256),
    ',"paid_at":', `<schema_v2>`.qris_php_json_string(v_paid_at),
    ',"paid_at_tz":"Asia/Jakarta","action":',
      `<schema_v2>`.qris_php_json_string(v_action),
    ',"candidates":', v_cands,
    ',"ledger_snapshot_ids":', v_snap, '}');
  IF v_canon IS NULL THEN RETURN NULL; END IF;
  RETURN SHA2(v_canon, 256);
END$$
DELIMITER ;
-- EXECUTE hanya untuk akun DEFINER terpisah (view/fungsi berjalan
-- atas namanya); principal notify TIDAK diberi EXECUTE.
GRANT EXECUTE ON FUNCTION `<schema_v2>`.qris_php_json_string
  TO '<definer_v2>'@'<definer_host>';
GRANT EXECUTE ON FUNCTION
  `<schema_v2>`.qris_tuple_id_array_canonical
  TO '<definer_v2>'@'<definer_host>';
GRANT EXECUTE ON FUNCTION
  `<schema_v2>`.qris_notify_tuple_recomputed_sha256
  TO '<definer_v2>'@'<definer_host>';
CREATE OR REPLACE
  DEFINER='<definer_v2>'@'<definer_host>' SQL SECURITY DEFINER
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
           '$.settlement.idtrx')) AS settlement_idtrx,
         `<schema_v2>`.qris_notify_tuple_recomputed_sha256(
           operation_key_hash) AS tuple_recomputed_sha256,
         JSON_TYPE(JSON_EXTRACT(result_json, '$.settlement'))
           AS settlement_type,
         JSON_TYPE(JSON_EXTRACT(result_json,
           '$.settlement.idtrx')) AS settlement_idtrx_type,
         JSON_LENGTH(JSON_EXTRACT(result_json, '$.settlement'))
           AS settlement_key_count
    FROM `<schema_v2>`.qris_release_operations;
GRANT SELECT ON `<schema_v2>`.qris_notify_tuple_status
  TO 'qris_notify_v2'@'<host>';
CREATE OR REPLACE
  DEFINER='<definer_v2>'@'<definer_host>' SQL SECURITY DEFINER
  VIEW `<schema_v2>`.qris_notify_binding_status AS
  SELECT SHA2(evidence_key, 256) AS evidence_sha256,
         log_id, target_id, action, bound_by
    FROM `<schema_v2>`.qris_evidence_bindings;
GRANT SELECT ON `<schema_v2>`.qris_notify_binding_status
  TO 'qris_notify_v2'@'<host>';
CREATE OR REPLACE
  DEFINER='<definer_v2>'@'<definer_host>' SQL SECURITY DEFINER
  VIEW `<schema_v2>`.qris_notify_release_status AS
  SELECT id, account, log_id, payment_id,
         SHA2(evidence_key, 256) AS evidence_sha256,
         bound_by, provider, amount, action, consumed_at, idtrx
    FROM `<schema_v2>`.qris_manual_releases;
GRANT SELECT ON `<schema_v2>`.qris_notify_release_status
  TO 'qris_notify_v2'@'<host>';
CREATE OR REPLACE
  DEFINER='<definer_v2>'@'<definer_host>' SQL SECURITY DEFINER
  VIEW `<schema_v2>`.qris_notify_watch_status AS
  SELECT SHA2(digits, 256) AS digits_sha256,
         account, provider, log_id, target_id
    FROM `<schema_v2>`.qris_evidence_watch;
GRANT SELECT ON `<schema_v2>`.qris_notify_watch_status
  TO 'qris_notify_v2'@'<host>';
-- Audit102 R2: kontrak watch tervalidasi (mengganti GRANT
-- INSERT watch langsung audit101 yang terbukti bisa
-- diracuni principal notify). Tanpa parameter account/
-- provider/target: account 'netter-shopeepay' (qris_evidence_account kode aktual), provider 'auto',
-- target 0, digit 12-32 persis receipt_ref log belum
-- ter-apply; selain itu SIGNAL 1644. EXECUTE notify +
-- akun DEFINER terpisah (MariaDB mewajibkan EXECUTE sendiri).
DROP PROCEDURE IF EXISTS `<schema_v2>`.qris_notify_watch_anchor;
DELIMITER $$
CREATE DEFINER='<definer_v2>'@'<definer_host>'
  PROCEDURE `<schema_v2>`.qris_notify_watch_anchor(
    IN p_digits VARCHAR(32) CHARSET ascii, IN p_log_id BIGINT)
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
       AND BINARY receipt_ref = BINARY CONCAT('shopee:', p_digits)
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
CREATE OR REPLACE
  DEFINER='<definer_v2>'@'<definer_host>' SQL SECURITY DEFINER
  VIEW `<schema_v2>`.qris_notify_receipt_claim_status AS
  SELECT SHA2(receipt_ref, 256) AS receipt_sha256,
         log_id, account
    FROM `<schema_v2>`.qris_receipt_claims;
GRANT SELECT ON `<schema_v2>`.qris_notify_receipt_claim_status
  TO 'qris_notify_v2'@'<host>';
