# Rencana staging tunggal audit108 — belum diotorisasi, bukan GO

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Menggantikan §0 basi staging-apply-plan audit107 (identitas deV2
kini terkonfirmasi, basis bukti audit108). Produksi/pilot/merge/
capture/replay/live charge/dispatch di luar rencana ini.

## Basis terpin
- Target aktual: deV2 = deV2-db-iso MariaDB 11.4.14 skema deV2
  94 tabel/74 trigger; WG laptopgrt2 MariaDB 11.8.9
  warganet_staging 96/74. Fingerprint kanonis audit108-B
  (non-trigger + trigger ternormalisasi; metode pin sama dua
  sisi, 2 body trigger jangan dibandingkan mentah dump/import).
- Bukti: config fail-closed kandidat 70/0 (php runtime NOT RUN),
  rehearsal versi/skema persis 50/0, wrapper 36/36, bukti scoped
  audit102–107 tetap berlaku tanpa rerun omnibus.
- Config saat ini vs kandidat dibedakan di a-config/: fallback
  produksi masih ada di config terpasang sampai cutover GO;
  kredensial staging WG compromised sampai rotasi GO.

## Tiga GO terpisah, urutan ini
1. **GO rotasi kredensial staging WG** (proposal a-config/):
   in-place, secret dibuat di box, auth baru + penolakan lama +
   74 trigger terverifikasi, tanpa produksi. Tidak menunggu MVP.
2. **GO cutover config deV2**: php -l + fungsi murni kandidat di
   container iso dulu; hold/drain worker+route terverifikasi;
   `.bak` luar webroot; pasang pasangan fail-closed + baris
   DB_TLS_MODE eksplisit + .env 640; smoke identitas/checkout OFF;
   rollback pasangan lama di bawah hold sama. TLS require-verify
   provisioning GO terpisah bila dipilih; plaintext-exception
   tercatat residual, bukan keadaan final.
3. **GO staging apply** hanya sesudah 1–2 + fakta owner
   #10–12/16 + hold/drain aktual terbukti (bukan assertion/flag):
   render+pin DDL/delta nilai staging persis (raw vs rendered),
   fingerprint before, snapshot rollback **data+config** sesudah
   hold/drain sebelum DDL (schema-only tidak memulihkan baris),
   DDL terbatas, provisi terkunci provision-a108.py
   (--gate-held + --external-hold-confirmed wajib), checker exact
   kedua target, aktivasi cutover, smoke fixture sintetis bounded
   (hold/duplikat/merchant park/release operator tepat sekali,
   nol dispatch, checkout OFF) tanpa mengaktifkan release nyata
   atau melepas hold eksternal, lalu restore disabled state.
   Kegagalan/unknown/interupsi: hold dipertahankan, recover-park
   semua principal terjangkau, partial dinyatakan eksplisit,
   rollback hanya tertulis terpin atau park menunggu owner.

Hard stop: pin/fingerprint drift, target ambigu/produksi,
hold/drain tak terbukti, checkout ON, attempts >0, kredit
ganda/hilang, P0 material. Apply lulus bukan GO produksi/pilot/
merge/capture/release. Bentuk GO sah: persetujuan eksplisit owner
per butir di atas dengan jendela owner; diam/fakta/implementasi
bukan GO.
