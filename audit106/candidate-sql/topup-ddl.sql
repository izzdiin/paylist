-- Audit100-A topup: target STRING persis (WG saja, iso staging;
-- produksi = keputusan owner terpisah, BELUM dijalankan).
-- matched_id_pelanggan bigint(20) membuang nol depan no_hp
-- mitra (0899... -> 899...) dan mengolapskan 08... vs 8...
-- yang numerik sama. Samakan persis payment.id_pelanggan:
-- varchar(20) NULL utf8mb4_general_ci. Tanpa backfill tebakan
-- nol depan: nilai lama yang sudah terpotong tetap apa adanya
-- (ambigu, karantina/rekonsiliasi eksplisit).
ALTER TABLE paylist_log
  MODIFY matched_id_pelanggan VARCHAR(20) NULL
  COLLATE utf8mb4_general_ci;
