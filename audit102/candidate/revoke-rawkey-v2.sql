-- Audit102 paritas v2: revoke raw-key persis, HANYA sesudah
-- kode qris_match/notify pembaca view + view proyeksi hash
-- terdeploy atomik dan composed iso hijau (di iso audit102
-- dijalankan di antara fase harness untuk membuktikan jalur
-- view sesudah grant lama dicabut). Jangan jalankan di
-- produksi/staging live tanpa keputusan owner + gerbang
-- terpisah. Hanya dua SELECT mentah ini; tidak menyentuh
-- grant lain.
REVOKE SELECT ON `<schema_v2>`.qris_evidence_bindings
  FROM 'qris_notify_v2'@'<host>';
REVOKE SELECT ON `<schema_v2>`.qris_manual_releases
  FROM 'qris_notify_v2'@'<host>';
