-- Audit94-A: penulis marker eksklusif tingkat DB, perbaikan
-- re-audit audit93 #7847884031 butir 1 (staging iso teruji;
-- produksi = DDL provisi owner, BELUM dijalankan).
-- Celah audit93: trigger UPDATE baris marker hanya menjaga
-- apply_note/dedupe_key/payload_json/amount, padahal principal
-- notify memegang grant UPDATE id/match_status/matched_*/
-- applied_at/spent_of_log_id/receipt_ref/rematch_* sehingga
-- bisa mengubah identitas/state/settlement marker tanpa
-- menyentuh empat kolom itu.
-- Perbaikan: pada baris marker (OLD atau NEW cocok pola
-- handoff 85/86/87), non-writer hanya boleh UPDATE no-op
-- persis NULL-safe atas SELURUH kolom log (identitas +
-- settlement + state + rematch); perubahan nyata kolom apa
-- pun ditolak SIGNAL. Baris biasa tidak berubah perilakunya:
-- matcher/apply notify tetap boleh transisi state kandidat
-- biasa; seluruh kolom identitas (id/received_at/device/
-- source_pkg/amount/raw_*/notif_time/dedupe_key/payload_json)
-- immutable non-writer di SEMUA baris. Grant UPDATE kolom
-- insert principal notify tetap diperlukan cek privilege
-- ON DUPLICATE KEY UPDATE MariaDB (iso audit94 run2: tanpa
-- grant itu ingress biasa gagal), trigger inilah yang
-- menolak perubahan nyatanya; no-op id=id tetap lolos.
-- No-op persis wajib lolos agar duplikat ingress
-- ON DUPLICATE KEY UPDATE id=id atas baris origin yang sudah
-- bermarker origin-pending/handoff-closed tidak gagal.
-- USER() (bukan CURRENT_USER()): di dalam trigger
-- CURRENT_USER() = definer trigger, bukan pemanggil.
-- Konsekuensi provisi wajib: username writer unik di semua
-- host (tidak ada akun '<writer_user>'@host-lain/%/anonim),
-- grant host writer dibatasi + REQUIRE SSL, pool web/notify
-- tidak pernah memakai username writer, dan tidak ada
-- principal non-writer bergrant DELETE/REPLACE/DDL atas log
-- (trigger UPDATE tidak menghentikan DELETE; itu gerbang
-- grant provisi, diverifikasi SHOW GRANTS saat preflight).
-- Root/admin provisi di luar cakupan (admin terpisah gerbang
-- owner). Prasyarat skema: kolom log bentuk staging/deV2
-- lengkap (received_at, spent_of_log_id, rematch_*,
-- receipt_ref ada); pasang hanya sesudah DDL migrasi kolom
-- itu + verifikasi information_schema, selain itu BLOCK.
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
      SET MESSAGE_TEXT = 'marker handoff hanya writer otoritas (audit94)';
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
       AND NEW.device <=> OLD.device
       AND NEW.source_pkg <=> OLD.source_pkg
       AND NEW.amount <=> OLD.amount
       AND NEW.raw_title <=> OLD.raw_title
       AND NEW.raw_text <=> OLD.raw_text
       AND NEW.notif_time <=> OLD.notif_time
       AND NEW.dedupe_key <=> OLD.dedupe_key
       AND NEW.payload_json <=> OLD.payload_json) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'identitas log immutable non-writer (audit94)';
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
       AND NEW.device <=> OLD.device
       AND NEW.source_pkg <=> OLD.source_pkg
       AND NEW.amount <=> OLD.amount
       AND NEW.raw_title <=> OLD.raw_title
       AND NEW.raw_text <=> OLD.raw_text
       AND NEW.notif_time <=> OLD.notif_time
       AND NEW.dedupe_key <=> OLD.dedupe_key
       AND NEW.match_status <=> OLD.match_status
       AND NEW.matched_id_pelanggan <=> OLD.matched_id_pelanggan
       AND NEW.`<matched_id>` <=> OLD.`<matched_id>`
       AND NEW.applied_at <=> OLD.applied_at
       AND NEW.spent_of_log_id <=> OLD.spent_of_log_id
       AND NEW.apply_note <=> OLD.apply_note
       AND NEW.payload_json <=> OLD.payload_json
       AND NEW.rematch_count <=> OLD.rematch_count
       AND NEW.last_rematch_at <=> OLD.last_rematch_at
       AND NEW.rematched_by <=> OLD.rematched_by
       AND NEW.receipt_ref <=> OLD.receipt_ref) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'marker handoff hanya writer otoritas (audit94)';
  END IF;
END//
DELIMITER ;
