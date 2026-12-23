-- Audit88 DDL staging kandidat bayarQR (iso saja, BELUM ada di
-- deV2 aktual, jangan jalankan ke produksi/deV2 live tanpa
-- jendela + GO owner). Bentuk mirror persis tabel tuple
-- paylist audit84-87; kolom payment_id semantiknya proforma
-- id agar mesin tuple bersama satu bentuk. Tabel legacy
-- qris_manual_operations TIDAK dipakai ulang (bentuk beda).
CREATE TABLE IF NOT EXISTS qris_release_operations (
  account VARCHAR(64) NOT NULL,
  operation_key_hash CHAR(64) NOT NULL,
  actor VARCHAR(64) NOT NULL,
  payment_id INT NOT NULL,
  id_pelanggan INT NOT NULL,
  state ENUM('bound','settled','rejected') NOT NULL DEFAULT 'bound',
  result_code INT DEFAULT NULL,
  result_json TEXT DEFAULT NULL,
  idtrx VARCHAR(255) DEFAULT NULL,
  amount BIGINT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (operation_key_hash),
  KEY idx_qris_release_op_payment (payment_id),
  KEY idx_qris_release_op_state (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS qris_manual_releases (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account VARCHAR(64) NOT NULL,
  log_id BIGINT NOT NULL,
  payment_id INT NOT NULL,
  evidence_key VARCHAR(191) NOT NULL,
  bound_by VARCHAR(64) NOT NULL DEFAULT '',
  provider VARCHAR(16) NOT NULL DEFAULT '',
  amount BIGINT NOT NULL,
  action VARCHAR(24) NOT NULL DEFAULT 'manual-release',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  consumed_at TIMESTAMP NULL DEFAULT NULL,
  idtrx VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_qris_manual_release_log (log_id),
  UNIQUE KEY uq_qris_manual_release_evidence (evidence_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
