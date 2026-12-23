-- Audit115 leg B — rollback delta grant recorder v2 (REVOKE sama v1 audit114).
-- Mencabut PERSIS 10 grant kolom recorder-grant-delta.sql
-- (SELECT id+secret_hash catat_config; INSERT 8 kolom
-- catat_uang) dari paylist_notify_wg.
-- Urutan rollback kopling: cabut grant ini DULU (rute
-- myBCA kembali fail-closed 401, baris catat_uang lama
-- utuh — rollback grant, bukan data), BARU revert patch
-- kode INSERT strict bila diperlukan. Jangan revert kode
-- selagi grant sempit aktif (catat.php lama butuh grant
-- UPDATE lebar, akan prepare_failed 500).
-- Grant principal-delta lain tidak disentuh. Ganti
-- <schema_wg>/<host> persis saat apply. REVOKE grant yang
-- tidak ada = error MariaDB; jalankan hanya dari state
-- exact (recorder-state-check.sql).

REVOKE SELECT (id, secret_hash)
  ON `<schema_wg>`.catat_config
  FROM 'paylist_notify_wg'@'<host>';
REVOKE INSERT (device, source_pkg, direction, amount,
               raw_title, raw_text, notif_time, dedupe_key)
  ON `<schema_wg>`.catat_uang
  FROM 'paylist_notify_wg'@'<host>';
