-- Audit93: penulis marker eksklusif tingkat DB (staging iso
-- teruji; produksi = DDL provisi owner, belum dijalankan).
-- Snapshot scan sendiri tidak memblokir mutasi marker konkuren;
-- trigger ini yang menegakkan: hanya CURRENT_USER writer
-- otoritas terpin (<writer_user> per billing, koneksi writer
-- config otoritas) boleh INSERT baris marker handoff atau
-- mengubah kolom terproteksi baris marker yang sudah ada.
-- Principal notify/web lain ditolak SIGNAL walau punya grant
-- UPDATE apply_note untuk catatan matcher biasa. Root/admin
-- provisi di luar cakupan (admin terpisah gerbang owner).
-- Ganti <schema>/<log>/<writer_user> per billing:
-- paylist_log (WG) / qris_notif_log (v2).

DELIMITER //
CREATE TRIGGER `<schema>`.paylist_marker_guard_ins
BEFORE INSERT ON `<schema>`.`<log>`
FOR EACH ROW
BEGIN
  IF SUBSTRING_INDEX(USER(), '@', 1) <> '<writer_user>'
     AND (NEW.dedupe_key LIKE 'audit85-handoff:%'
       OR NEW.dedupe_key LIKE 'audit86-handoff:%'
       OR NEW.dedupe_key LIKE 'audit87-handoff:%'
       OR NEW.apply_note LIKE 'audit87 origin-pending:%'
       OR NEW.apply_note LIKE 'audit87 handoff-closed:%'
       OR NEW.apply_note LIKE 'audit86 handoff-closed:%'
       OR NEW.apply_note LIKE 'audit85 handoff-closed:%'
       OR NEW.payload_json LIKE '%audit85_handoff%'
       OR NEW.payload_json LIKE '%audit86_handoff%'
       OR NEW.payload_json LIKE '%audit87_handoff%') THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'marker handoff hanya writer otoritas (audit93)';
  END IF;
END//
CREATE TRIGGER `<schema>`.paylist_marker_guard_upd
BEFORE UPDATE ON `<schema>`.`<log>`
FOR EACH ROW
BEGIN
  -- Kolom identitas/ekonomi log immutable bagi non-writer di
  -- semua baris (grant UPDATE kolom insert hanya untuk cek
  -- ON DUPLICATE KEY UPDATE notify; trigger yang menegakkan).
  IF SUBSTRING_INDEX(USER(), '@', 1) <> '<writer_user>'
     AND NOT (NEW.amount <=> OLD.amount
       AND NEW.dedupe_key <=> OLD.dedupe_key
       AND NEW.payload_json <=> OLD.payload_json) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'amount/dedupe/payload log immutable non-writer (audit93)';
  END IF;
  IF SUBSTRING_INDEX(USER(), '@', 1) <> '<writer_user>'
     AND (OLD.dedupe_key LIKE 'audit85-handoff:%'
       OR OLD.dedupe_key LIKE 'audit86-handoff:%'
       OR OLD.dedupe_key LIKE 'audit87-handoff:%'
       OR OLD.apply_note LIKE 'audit87 origin-pending:%'
       OR OLD.apply_note LIKE 'audit87 handoff-closed:%'
       OR OLD.apply_note LIKE 'audit86 handoff-closed:%'
       OR OLD.apply_note LIKE 'audit85 handoff-closed:%'
       OR OLD.payload_json LIKE '%audit85_handoff%'
       OR OLD.payload_json LIKE '%audit86_handoff%'
       OR OLD.payload_json LIKE '%audit87_handoff%'
       OR NEW.dedupe_key LIKE 'audit85-handoff:%'
       OR NEW.dedupe_key LIKE 'audit86-handoff:%'
       OR NEW.dedupe_key LIKE 'audit87-handoff:%'
       OR NEW.apply_note LIKE 'audit87 origin-pending:%'
       OR NEW.apply_note LIKE 'audit87 handoff-closed:%'
       OR NEW.apply_note LIKE 'audit86 handoff-closed:%'
       OR NEW.apply_note LIKE 'audit85 handoff-closed:%'
       OR NEW.payload_json LIKE '%audit85_handoff%'
       OR NEW.payload_json LIKE '%audit86_handoff%'
       OR NEW.payload_json LIKE '%audit87_handoff%')
     AND NOT (NEW.apply_note <=> OLD.apply_note
       AND NEW.dedupe_key <=> OLD.dedupe_key
       AND NEW.payload_json <=> OLD.payload_json
       AND NEW.amount <=> OLD.amount) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'marker handoff hanya writer otoritas (audit93)';
  END IF;
END//
DELIMITER ;
