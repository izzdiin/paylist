-- Audit103 M1 skema iso sintetis minimal (bukan dump
-- staging/produksi, tanpa baris pelanggan): hanya tabel
-- yang disentuh delta principal A101/A102 kedua billing.
-- Fingerprint berkas ini dicatat harness sebelum import.
-- === WG ===
CREATE TABLE paylist_log (id BIGINT PRIMARY KEY,
  receipt_ref VARCHAR(191) COLLATE utf8mb4_general_ci,
  applied_at DATETIME NULL) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE paylist_manual_operations (
  operation_key_hash CHAR(64) PRIMARY KEY, account VARCHAR(64),
  actor VARCHAR(64), payment_id INT, id_pelanggan INT,
  state VARCHAR(16), result_code INT, result_json LONGTEXT,
  idtrx VARCHAR(64), amount BIGINT) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE paylist_evidence_bindings (
  evidence_key VARCHAR(191) PRIMARY KEY, log_id BIGINT,
  target_id BIGINT, action VARCHAR(32), bound_by VARCHAR(64))
  ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_manual_releases (id BIGINT PRIMARY KEY,
  account VARCHAR(64), log_id BIGINT, payment_id INT,
  evidence_key VARCHAR(191), bound_by VARCHAR(64),
  provider VARCHAR(16), amount BIGINT, action VARCHAR(32),
  consumed_at DATETIME NULL, idtrx VARCHAR(64)) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_evidence_watch (digits VARCHAR(32) NOT NULL,
  account VARCHAR(64) NOT NULL DEFAULT '',
  provider VARCHAR(16) NOT NULL, log_id INT NOT NULL,
  target_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  PRIMARY KEY(digits,account)) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_receipt_claims (
  receipt_ref VARCHAR(191) NOT NULL, log_id BIGINT UNSIGNED NOT NULL,
  claimed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  account VARCHAR(64) NOT NULL DEFAULT '',
  PRIMARY KEY(receipt_ref)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_legacy_tombstone_total (total BIGINT PRIMARY KEY)
  ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_code_tombstone (expected_nominal BIGINT,
  invoice_id BIGINT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_allocation_generations (id BIGINT PRIMARY KEY,
  payment_id BIGINT, kode_unik INT, expected_nominal BIGINT,
  kind VARCHAR(24), allocated_at DATETIME) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4;
-- === V2 ===
CREATE TABLE qris_notif_log (id BIGINT PRIMARY KEY,
  receipt_ref VARCHAR(191) COLLATE utf8mb4_bin,
  applied_at DATETIME NULL) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE qris_release_operations (
  operation_key_hash CHAR(64) PRIMARY KEY, account VARCHAR(64),
  actor VARCHAR(64), payment_id INT, id_pelanggan INT,
  state VARCHAR(16), result_code INT, result_json LONGTEXT,
  idtrx VARCHAR(64), amount BIGINT) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE qris_evidence_bindings (
  evidence_key VARCHAR(191) PRIMARY KEY, log_id BIGINT,
  target_id BIGINT, action VARCHAR(32), bound_by VARCHAR(64))
  ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE qris_manual_releases (id BIGINT PRIMARY KEY,
  account VARCHAR(64), log_id BIGINT, payment_id INT,
  evidence_key VARCHAR(191), bound_by VARCHAR(64),
  provider VARCHAR(16), amount BIGINT, action VARCHAR(32),
  consumed_at DATETIME NULL, idtrx VARCHAR(64)) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4;
CREATE TABLE qris_evidence_watch (digits VARCHAR(32) NOT NULL,
  account VARCHAR(64) NOT NULL DEFAULT '',
  provider VARCHAR(16) NOT NULL, log_id INT NOT NULL,
  target_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  PRIMARY KEY(digits,account)) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4;
CREATE TABLE qris_receipt_claims (
  receipt_ref VARCHAR(191) NOT NULL, log_id BIGINT UNSIGNED NOT NULL,
  claimed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  account VARCHAR(64) NOT NULL DEFAULT '',
  PRIMARY KEY(receipt_ref)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_legacy_tombstone_total (total BIGINT PRIMARY KEY)
  ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_code_tombstone (expected_nominal BIGINT,
  invoice_id BIGINT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE qris_allocation_generations (id BIGINT PRIMARY KEY,
  proforma_id BIGINT, kode_unik INT, expected_nominal BIGINT,
  kind VARCHAR(24), allocated_at DATETIME) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4;
