-- Audit95-C: byte equality marker/identitas, perbaikan
-- addendum re-audit audit94 PR #8 7856416529 (staging iso
-- teruji; produksi = DDL provisi owner, BELUM dijalankan).
-- Celah audit94: perbandingan no-op NEW.x <=> OLD.x untuk
-- kolom tekstual mengikuti collation kolom. Skema tercatat
-- (audit68): kedua tabel log utf8mb4_general_ci (case- dan
-- accent-insensitive, PAD SPACE), payload_json v2
-- utf8mb4_bin, payload_json wg mewarisi general_ci. Maka
-- non-writer bisa mengubah byte tersimpan tanpa memicu
-- trigger: ganti case, hilangkan aksen, tambah spasi ekor
-- pada device/source_pkg/raw_*/notif_time/dedupe_key/
-- apply_note/rematched_by/receipt_ref (+payload_json wg),
-- di baris marker maupun identitas baris biasa.
-- Perbaikan minimal: kolom tekstual dibandingkan
-- BINARY NEW.x <=> BINARY OLD.x (null-safe, byte persis,
-- bebas collation). Operator BINARY dipilih atas
-- CAST(x AS BINARY) agar tak bergantung semantik panjang
-- CAST; probe iso audit95: keduanya 500 byte untuk
-- REPEAT('a',500) di MariaDB 10.11.14.
-- Kolom numerik/waktu tidak berubah (<=> biasa).
-- Pengenalan marker (LIKE dedupe/note/payload) TIDAK
-- diubah: di collation ci ia lebih luas dari byte persis
-- (varian case marker palsu ikut ditolak), selaras dengan
-- pengenalan hilir yang memakai collation kolom yang sama;
-- sesudah patch non-writer tak bisa lagi mengubah case
-- marker yang sudah ada. match_status ENUM: nilai tersimpan
-- kanonis dari daftar enum, BINARY membandingkan label
-- kanonis; mutasi case enum tidak mengubah byte tersimpan
-- (dibuktikan iso) dan tetap lolos sebagai no-op byte.
-- Sisa invarian audit94 dipertahankan utuh: no-op persis
-- + duplikat ODKU id=id lolos, transisi matcher/apply
-- kandidat biasa lolos, writer insert/closure marker,
-- USER() bukan CURRENT_USER(), username writer unik semua
-- host + host grant terbatas + REQUIRE SSL, tanpa grant
-- DELETE/REPLACE/DDL non-writer (gerbang provisi SHOW
-- GRANTS), prasyarat kolom staging/deV2 lengkap +
-- verifikasi information_schema (termasuk collation kolom
-- aktual) sebelum pasang, selain itu BLOCK.
-- Ganti <schema>/<log>/<matched_id>/<writer_user> per billing:
-- paylist_log + matched_id_payment (WG) /
-- qris_notif_log + matched_id_proforma (v2).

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
      SET MESSAGE_TEXT = 'marker handoff hanya writer otoritas (audit95)';
  END IF;
END//
CREATE TRIGGER `<schema>`.paylist_marker_guard_upd
BEFORE UPDATE ON `<schema>`.`<log>`
FOR EACH ROW
BEGIN
  -- Seluruh kolom identitas/ekonomi log immutable bagi
  -- non-writer di semua baris (grant UPDATE kolom insert
  -- hanya memenuhi cek ODKU; perubahan nyata ditolak).
  IF SUBSTRING_INDEX(USER(), '@', 1) <> '<writer_user>'
     AND NOT (NEW.id <=> OLD.id
       AND NEW.received_at <=> OLD.received_at
       AND BINARY NEW.device <=> BINARY OLD.device
       AND BINARY NEW.source_pkg <=> BINARY OLD.source_pkg
       AND NEW.amount <=> OLD.amount
       AND BINARY NEW.raw_title <=> BINARY OLD.raw_title
       AND BINARY NEW.raw_text <=> BINARY OLD.raw_text
       AND BINARY NEW.notif_time <=> BINARY OLD.notif_time
       AND BINARY NEW.dedupe_key <=> BINARY OLD.dedupe_key
       AND BINARY NEW.payload_json <=> BINARY OLD.payload_json) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'identitas log immutable non-writer (audit95)';
  END IF;
  -- Baris marker: SELURUH kolom identitas/settlement/state
  -- immutable bagi non-writer; hanya no-op persis NULL-safe
  -- (duplikat ODKU id=id) yang lolos.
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
     AND NOT (NEW.id <=> OLD.id
       AND NEW.received_at <=> OLD.received_at
       AND BINARY NEW.device <=> BINARY OLD.device
       AND BINARY NEW.source_pkg <=> BINARY OLD.source_pkg
       AND NEW.amount <=> OLD.amount
       AND BINARY NEW.raw_title <=> BINARY OLD.raw_title
       AND BINARY NEW.raw_text <=> BINARY OLD.raw_text
       AND BINARY NEW.notif_time <=> BINARY OLD.notif_time
       AND BINARY NEW.dedupe_key <=> BINARY OLD.dedupe_key
       AND BINARY NEW.match_status <=> BINARY OLD.match_status
       AND BINARY NEW.matched_id_pelanggan <=> BINARY OLD.matched_id_pelanggan
       AND NEW.`<matched_id>` <=> OLD.`<matched_id>`
       AND NEW.applied_at <=> OLD.applied_at
       AND NEW.spent_of_log_id <=> OLD.spent_of_log_id
       AND BINARY NEW.apply_note <=> BINARY OLD.apply_note
       AND BINARY NEW.payload_json <=> BINARY OLD.payload_json
       AND NEW.rematch_count <=> OLD.rematch_count
       AND NEW.last_rematch_at <=> OLD.last_rematch_at
       AND BINARY NEW.rematched_by <=> BINARY OLD.rematched_by
       AND BINARY NEW.receipt_ref <=> BINARY OLD.receipt_ref) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'marker handoff hanya writer otoritas (audit95)';
  END IF;
END//
DELIMITER ;
