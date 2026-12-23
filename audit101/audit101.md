# Audit101 — Principal notify ACK idempoten + grant sempit + kandidat final (iso)

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status **NO-GO / RELEASE HOLD, release OFF**. Produksi tidak
dimutasi, tidak di-query. Tanpa merge/deploy/pilot/provisi
nyata/DDL produksi/capture/replay/charge/kirim live.
Bukti staging/iso laptopgrt2 saja.

Dasar re-audit audit100 PR #8 7862364095 / PR #7 7862367294,
head audit100 `13eea391854573bdcdc2a50354bcb444de04c1aa`.

## Satu kandidat final beku

`candidate/` (21 berkas, `hashes-final.txt`): A95 authority
959f4705… kedua tree identik, trigger marker 43565a1b…,
principal audit94 d03def75…, sink e27e9963…, patch topup
A100 (apply d0580544…, DDL varchar WG iso saja 56eb32a6…),
patch principal A101-A match 854e9937… (`principal.patch`
7fd39386…), delta principal `principal-delta.sql` 6322cb9c…
(grant kolom matcher + view proyeksi hash + INSERT watch
sempit + REVOKE releases WG; v2 revoke ditahan), usulan asal
B `grant-delta.sql` 885c2416… (dikoreksi principal-delta).
Tanpa SELECT result_json/evidence_key/digits/receipt_ref
mentah, tanpa grant lebar baru. Kandidat principal run3
identik berkas-per-berkas dengan kandidat final kecuali
`grant-delta.sql` tambahan.

## Angka

- A principal HTTP aktual: **63/0** (run3 13:54 WIB;
  karantina terikat topup+pelanggan, release tepat sekali,
  R8 duplikat sesudah settlement ACK 200 idempoten durabel
  topup+pelanggan biasa, nol kredit kedua). Detail
  `principal.md`.
- B grant SELECT sempit iso MariaDB 10.11.14+10.5.28:
  **87/0**. Detail `grant.md`.
- C gabungan pra-delta: 97/1, satu-satunya FAIL R8.
  Detail `gabungan.md`.
- Rerun kandidat final beku (delta principal terpasang):
  - gabungan **57/0** (`final-gabungan-run.log`, selesai
    14:00:01 WIB; runner 21/0 harness 36/0, invarian
    918/919/920 lestari, cleanup sisa 0);
  - topup **45/0** (`final-topup-run.log`, 14:34:43 WIB;
    runner 21/0 harness 24/0 — R8 kini PASS di kandidat
    final, cleanup sisa 0).
  Rerun sempat tertunda tunnel laptopgrt2 putus 530;
  gabungan terbukti selesai dari log host, topup dijalankan
  ulang sesudah tunnel pulih atas perintah owner.

## Residual jujur

1. Paritas v2 duplicate-ACK NOT RUN: notify v2 duplikat
   applied hanya dari applied_at tanpa validasi tuple;
   kode v2 belum membaca view, REVOKE bindings/releases v2
   ditahan, release+duplikat sesudah settlement v2 belum
   diuji; MariaDB 10.5 jalur penuh v2 NOT RUN (bukti view
   sintetik 10.5 di B bukan bukti composed).
2. Pkg Shopee aktual g57 UNKNOWN (receipt hanya bila pkg
   mengandung shopeepay; fixture sintetis).
3. Grant lebar pra-ada audit94 tetap residual.
4. Custody g57/merchant/account/provider, Midtrans,
   tunnel/NAT, provisi aktual principal/marker/sink,
   backup standby, migrasi WG produksi (9 ikatan mismatch
   staging, tanpa backfill tebakan), operator/SLA, GO owner.
5. Delta+patch+DDL hanya iso; provisi nyata keputusan
   owner + gerbang terpisah terkopling deploy kode view.
   Sebelum itu lingkungan nyata tetap fail-closed.

Minta re-audit. NO-GO/HOLD tidak berubah.
