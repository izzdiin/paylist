-- Audit50 staging warganet: tabel challenge OTP member khusus.
-- Tabel otp lama (mitra/tarik_saldo.php) tidak disentuh.
-- Rollback: DROP TABLE member_otp_challenge (challenge berumur 300 detik)
CREATE TABLE IF NOT EXISTS member_otp_challenge (
  nomor varchar(20) NOT NULL,
  otp_hash char(64) DEFAULT NULL,
  status varchar(16) NOT NULL DEFAULT 'none',
  created_at int(11) NOT NULL DEFAULT 0,
  expires_at int(11) NOT NULL DEFAULT 0,
  attempts int(11) NOT NULL DEFAULT 0,
  last_sent_at int(11) NOT NULL DEFAULT 0,
  send_window_start int(11) NOT NULL DEFAULT 0,
  send_count int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (nomor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
