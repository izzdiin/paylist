-- Audit92: inventaris marker legacy 85/86, READ-ONLY.
-- Jalankan hanya dengan principal RO scoped (SELECT satu skema,
-- REQUIRE SSL, pin server_id/hostname seperti blok ro authority),
-- staging dulu; produksi hanya atas izin owner eksplisit.
-- Snapshot konsisten per DB; tidak ada tulis apa pun.
-- Ganti <schema>/<log> per billing: paylist_log (WG) /
-- qris_notif_log (v2). Ekspor id/dedupe_key/apply_note/payload_json
-- ke berkas restricted, lalu klasifikasikan marker_inventory.py
-- terhadap origin_hash journal. Jangan cetak payload ke log umum.
SET TRANSACTION READ ONLY;
START TRANSACTION WITH CONSISTENT SNAPSHOT;
SELECT id, dedupe_key, apply_note, payload_json
FROM `<schema>`.`<log>`
WHERE apply_note LIKE 'audit87 origin-pending:%'
   OR apply_note LIKE 'audit87 handoff-closed:%'
   OR apply_note LIKE 'audit86 handoff-closed:%'
   OR apply_note LIKE 'audit85 handoff-closed:%'
   OR payload_json LIKE '%audit87!_handoff%' ESCAPE '!'
   OR payload_json LIKE '%audit86!_handoff%' ESCAPE '!'
   OR payload_json LIKE '%audit85!_handoff%' ESCAPE '!'
   OR dedupe_key LIKE 'audit87-handoff:%'
   OR dedupe_key LIKE 'audit86-handoff:%'
   OR dedupe_key LIKE 'audit85-handoff:%'   -- celah scan audit91: wajib ikut
ORDER BY id ASC;
COMMIT;
