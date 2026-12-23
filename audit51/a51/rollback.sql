-- Audit51 rollback aman: state challenge dipertahankan, tanpa DROP.
-- Urutan rollback: (1) pulihkan member/login_otp.php dari backup .bak
-- di luar webroot, (2) jalankan normalisasi ini agar status baru yang
-- tidak dikenal kode lama (reserved/sent/unknown/stale) menjadi failed
-- dengan hash terhapus, (3) kolom aditif audit51 dibiarkan ada karena
-- kode lama mengabaikannya dan baris/hitungan kuota tetap utuh.
-- Challenge berumur 300 detik sehingga tidak ada kode sah yang hilang
-- selain yang memang harus diminta ulang sesudah rollback.
UPDATE member_otp_challenge
SET otp_hash = NULL, status = 'failed', last_sent_at = 0
WHERE status IN ('reserved', 'sent', 'unknown', 'stale');
