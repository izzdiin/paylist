-- Audit51 staging warganet: kolom state challenge OTP member.
-- Aditif dan idempoten. Dijalankan dan divalidasi SEBELUM berkas
-- login_otp.php audit51 di-deploy. Tabel otp lama tidak disentuh.
-- Rollback TIDAK memakai DROP: lihat rollback.sql.
ALTER TABLE member_otp_challenge
  ADD COLUMN IF NOT EXISTS generation bigint NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS config_epoch char(64) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS reserved_at int(11) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS finalized_at int(11) NOT NULL DEFAULT 0;
