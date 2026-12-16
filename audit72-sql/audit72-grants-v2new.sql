-- Audit72 grant migrator/definer least-privilege v2 (MariaDB 10.5.28)
-- DDL acuan: audit72-sql/audit72-ddl-v2new.sql SHA256 142007f60dd5ab9380cef6e4c3a2a3f376586f9026b667a52f38945ab075dd0c
-- Template jendela, BUKAN izin eksekusi. Ganti <host-eksekusi>
-- dengan host persis jalur koneksi eksekusi (bukan '%') dan
-- <kata-sandi-vault> dari vault/berkas 600 host; jangan cetak.
-- Bukti: rehearsal klon exact-version audit72 (DDL utuh 2x,
-- ablasi grant, DML runtime sesudah revoke). Tanpa ALL/SUPER/
-- root default/GRANT OPTION. Binlog: produksi tercatat
-- log_bin=0; bila preflight menemukan log_bin=1 + trust=0,
-- CREATE TRIGGER menuntut SUPER (errno 1419 terbukti klon)
-- = STOP, keputusan owner terpisah, jangan tambah SUPER diam-diam.

-- ===== Fase 0: akun (sekali, di dalam jendela sesudah preflight) =====
CREATE USER IF NOT EXISTS 'paylist_migrator_v2'@'<host-eksekusi>'
  IDENTIFIED BY '<kata-sandi-vault>';

-- ===== Fase DDL: hanya di dalam jendela, dicabut sesudah verifikasi =====
-- SELECT/INSERT: seed + assert INSERT..SELECT; CREATE: 31/27 tabel
-- kandidat; ALTER: kolom/indeks legacy; TRIGGER: 74 DROP+CREATE
-- trigger; CREATE TEMPORARY TABLES: tabel assert seed.
-- INDEX sengaja TIDAK diberikan: DDL lulus tanpanya di klon
-- kedua versi (CREATE/ALTER mencakup indeksnya). DROP/UPDATE/
-- DELETE/REFERENCES/routine/view/event/LOCK TABLES tidak ada
-- statement-nya di DDL dan tidak diberikan.
GRANT SELECT, INSERT, CREATE, ALTER, TRIGGER, CREATE TEMPORARY TABLES
  ON `v2`.* TO 'paylist_migrator_v2'@'<host-eksekusi>';
SHOW GRANTS FOR 'paylist_migrator_v2'@'<host-eksekusi>';

-- ===== Fase runtime definer: sesudah DDL+verifikasi PASS, sebelum fence dibuka =====
-- Aktivasi trigger menuntut definer: TRIGGER pada tabel subject
-- + SELECT kolom OLD/NEW yang dirujuk badan trigger + SELECT
-- fence (id,min_writer_version). Terbukti ablasi klon: tanpa
-- salah satu kelas, DML aplikasi ditolak 1142/1143.
REVOKE SELECT, INSERT, CREATE, ALTER, TRIGGER, CREATE TEMPORARY TABLES
  ON `v2`.* FROM 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT SELECT (id, min_writer_version) ON `v2`.`paylist_writer_fence`
  TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`deposit` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`paylist_code_tombstone` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`paylist_legacy_tombstone_total` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`paylist_merchant_alias` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`paylist_merchant_registry` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`paylist_merchant_tenant` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`paylist_retention_config` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`paylist_retention_config_history` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`paylist_writer_fence` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`payment` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`pelanggan` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`pemasukan` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`proforma` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`qris_allocation_generations` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`qris_callback_allocations` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`qris_event_claims` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`qris_notif_log` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`qris_receipt_claims` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`qris_spent_claims` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`saldo_history` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT TRIGGER ON `v2`.`saldo_mitra` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT SELECT (is_default, merchant_id, name_hash)
  ON `v2`.`paylist_merchant_registry` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT SELECT (status, tagihan)
  ON `v2`.`payment` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT SELECT (masa_aktif, poin, status_pembayaran, tagihan)
  ON `v2`.`pelanggan` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT SELECT (code_retired_at, expired_at, kode_unik, merchant_id_snapshot, retention_config_version_snapshot, retention_days_snapshot, retention_deadline_utc, router, status, tagihan, total_tagihan)
  ON `v2`.`proforma` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT SELECT (account, amount_base, amount_expected, amount_paid, authoritative_txn_id, created_at, currency, id_pelanggan, merchant_account, origin, provider, provider_ref, provider_ref_hash, state, target_id)
  ON `v2`.`qris_callback_allocations` TO 'paylist_migrator_v2'@'<host-eksekusi>';
GRANT SELECT (amount, applied_at, match_status, matched_id_proforma)
  ON `v2`.`qris_notif_log` TO 'paylist_migrator_v2'@'<host-eksekusi>';
SHOW GRANTS FOR 'paylist_migrator_v2'@'<host-eksekusi>';
-- Akun definer tidak dihapus/diganti nama selama 74 trigger hidup.
-- Migrasi berikutnya: grant fase DDL lagi atas otorisasi baru,
-- lalu cabut lagi ke keadaan runtime persis di atas.
