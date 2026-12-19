-- Audit102-R1 skema iso sintetis minimal (bukan dump
-- staging/produksi): hanya tabel yang disentuh jalur
-- duplikat notify operator-bind + delta principal WG.
CREATE TABLE paylist_config (
  id INT AUTO_INCREMENT PRIMARY KEY,
  secret_hash VARCHAR(64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  device VARCHAR(64), source_pkg VARCHAR(128), amount BIGINT,
  raw_title VARCHAR(500), raw_text VARCHAR(500),
  notif_time VARCHAR(32), dedupe_key VARCHAR(128) UNIQUE,
  match_status VARCHAR(32), matched_id_pelanggan VARCHAR(191),
  matched_id_payment INT, applied_at DATETIME,
  spent_of_log_id INT, apply_note VARCHAR(255),
  payload_json TEXT, receipt_ref VARCHAR(191),
  received_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  rematch_count INT DEFAULT 0, last_rematch_at DATETIME,
  rematched_by VARCHAR(64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE payment (
  id INT AUTO_INCREMENT PRIMARY KEY,
  id_pelanggan VARCHAR(191), nama_pelanggan VARCHAR(191),
  tagihan DECIMAL(14,2), kode_unik INT, status VARCHAR(32),
  idtrx VARCHAR(64), layanan VARCHAR(64), waktu DATETIME,
  expired_at DATETIME, code_retired_at DATETIME,
  nama_mitra VARCHAR(191)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE pemasukan (
  id_pembayaran INT AUTO_INCREMENT PRIMARY KEY,
  idtrx VARCHAR(64), id_pelanggan VARCHAR(191),
  layanan VARCHAR(64), tagihan DECIMAL(14,2),
  tanggal_pembayaran DATE, tipe_payment VARCHAR(32)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE pemasukan_hotspot (
  id INT AUTO_INCREMENT PRIMARY KEY,
  idtrx VARCHAR(64), id_pelanggan VARCHAR(191),
  tagihan DECIMAL(14,2)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_manual_operations (
  operation_key_hash CHAR(64) PRIMARY KEY,
  account VARCHAR(64), actor VARCHAR(64), payment_id INT,
  id_pelanggan INT, state VARCHAR(16), result_code INT,
  result_json LONGTEXT, idtrx VARCHAR(64), amount BIGINT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_evidence_bindings (
  evidence_key VARCHAR(191) PRIMARY KEY,
  log_id INT, target_id INT, action VARCHAR(32),
  bound_by VARCHAR(64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_manual_releases (
  id INT AUTO_INCREMENT PRIMARY KEY,
  account VARCHAR(64), log_id INT UNIQUE, payment_id INT,
  evidence_key VARCHAR(191) UNIQUE, bound_by VARCHAR(64),
  provider VARCHAR(32), amount BIGINT, action VARCHAR(32),
  consumed_at DATETIME, idtrx VARCHAR(64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_evidence_watch (
  digits VARCHAR(64), account VARCHAR(64), provider VARCHAR(32),
  log_id INT, target_id INT, PRIMARY KEY (digits, account)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_receipt_claims (
  receipt_ref VARCHAR(191) PRIMARY KEY,
  log_id INT, account VARCHAR(64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_legacy_tombstone_total (
  total BIGINT PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_code_tombstone (
  expected_nominal BIGINT, invoice_id INT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE paylist_allocation_generations (
  id INT AUTO_INCREMENT PRIMARY KEY, payment_id INT,
  kode_unik INT, expected_nominal BIGINT, kind VARCHAR(32),
  allocated_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
