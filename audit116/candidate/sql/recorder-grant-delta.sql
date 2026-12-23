-- Audit115 leg B — delta grant recorder least-privilege v2 (grant sama v1 audit114).
-- Menjawab re-audit audit113 poin 2 (grant-gap recorder):
-- kandidat final principal-delta (sha256 b1ec4852…,
-- manifest kandidat 68f0ea0a… 28 entri) TIDAK memberi
-- grant catat_config/catat_uang ke paylist_notify_wg,
-- sehingga rute myBCA paylist/catat.php fail-closed 401
-- sesudah apply (audit113 C1); sukses C2 hanya grant test
-- sementara tabel-utuh (SELECT catat_config;
-- SELECT,INSERT,UPDATE catat_uang) yang BUKAN bagian
-- kandidat dan terlalu lebar.
--
-- Pengukuran iso audit114-B (MariaDB 11.8.9): catat.php
-- staging persis (531fedda…) memakai INSERT ... ON
-- DUPLICATE KEY UPDATE id=id. Cek privilege MariaDB
-- memaksa UPDATE 9 kolom (id + 8 kolom insert) +
-- SELECT(id) catat_uang untuk klausa itu; INSERT8+
-- UPDATE(id) saja = prepare_failed (1143 kolom device),
-- +UPDATE8 tanpa SELECT(id) = 1143 kolom id. Grant
-- minimal kode lama itu terbukti membuka blind
-- mass-UPDATE isi catatan (UPDATE catat_uang SET
-- amount=1 tanpa WHERE sukses) — bukan least-privilege.
-- Karena itu delta TERKOPEL patch kode
-- catat-strict-insert.patch audit115 (INSERT strict;
-- hanya 1062 uq_catat_dedupe idempoten, error lain
-- 500 — blanket INSERT IGNORE audit114 ditolak
-- re-audit 7977886126): principal recorder
-- menjadi append-only murni, hanya grant kolom yang
-- benar-benar dipakai query catat.php terpatch:
--   1. SELECT secret_hash FROM catat_config
--      ORDER BY id ASC LIMIT 1
--      -> SELECT (id, secret_hash) catat_config.
--      Tanpa updated_at/updated_by, tanpa tulis config:
--      tidak bisa membaca metadata rotasi, mengganti
--      secret, atau menambah baris config.
--   2. INSERT INTO catat_uang (device,
--      source_pkg, direction, amount, raw_title,
--      raw_text, notif_time, dedupe_key) VALUES (...)
--      -> INSERT 8 kolom itu saja. TANPA SELECT
--      catat_uang (tidak bisa membaca balik catatan,
--      termasuk id/dedupe_key/amount/raw_text), TANPA
--      UPDATE kolom apa pun, TANPA DELETE.
-- Total 10 grant kolom, nol grant tabel-utuh. Nol grant
-- settlement: delta tidak menyentuh payment/pelanggan/
-- pemasukan/paylist_log/ops/releases/bindings/claims/
-- outbox; recorder tetap tidak bisa melunasi, mengkredit
-- poin/masa, atau menulis ledger.
--
-- Kopling urutan WAJIB satu jendela: patch kode dulu,
-- baru delta grant ini. Delta tanpa kode = catat.php
-- lama prepare_failed 500 (fail-closed nol catatan/nol
-- settlement, terbukti iso S2b). Rollback: cabut grant
-- dulu (recorder-grant-rollback.sql, rute 401, baris
-- lama utuh), baru revert kode.
--
-- USULAN iso/staging saja; BELUM dijalankan staging live/
-- produksi. Apply nyata = GO owner terpisah + masuk
-- manifest kandidat (28 -> 29 entri) + re-pin
-- PIN_RENDERED_DELTA/fingerprint provision di bawah GO.
-- Ganti <schema_wg>/<host> saat provisi owner persis pola
-- principal-delta. Prasyarat state: principal
-- paylist_notify_wg sudah ada, tabel catat_* ada, state
-- grant recorder absent atau exact (recorder-state-
-- check.sql); parsial/drift (termasuk grant lebar sisa
-- test audit113) = BLOCK sebelum apply.
-- Idempoten: GRANT sama diulang = state exact sama.

GRANT SELECT (id, secret_hash)
  ON `<schema_wg>`.catat_config
  TO 'paylist_notify_wg'@'<host>';
GRANT INSERT (device, source_pkg, direction, amount,
              raw_title, raw_text, notif_time, dedupe_key)
  ON `<schema_wg>`.catat_uang
  TO 'paylist_notify_wg'@'<host>';
