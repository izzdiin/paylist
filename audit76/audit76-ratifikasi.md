# Audit76 — Ratifikasi owner superset EXPIRED exporter legacy + klarifikasi Audit75 final

**Status: HOLD preflight, bukan RELEASE APPROVED.** Dokumen
ini hanya mencatat ratifikasi owner dan klarifikasi
checklist; bukan izin merge/pilot/rilis umum/capture/
replay antrean lama/kirim live/charge nyata, dan bukan
bukti eksekusi jendela. Publikasi dokumen ini urusan
koordinator; berkas ini disiapkan lokal saja.

## Sumber

- Review independen Audit75 final (readiness / conditional
  GO), berkas lokal
  `~/workspace/pl28d-work/a07-merge/review-7768993410.txt`
  (SHA256
  `5359ff0598641653bf61977b0a2428540a6a1a4289b973ff0f17502a21b84350`),
  yang menerima superset EXPIRED exporter legacy sebagai
  kebijakan keamanan sementara dan merekomendasikan
  ratifikasi eksplisit owner, tanpa mutasi EXPIRED.
- Keputusan owner 16 Desember 2026: ratifikasi di bawah
  disetujui. Persetujuan exporter RO di stbjkt selama
  jendela Warganet sudah tercatat sebelumnya (per review
  Audit75 final) dan tidak diminta ulang.

## Ratifikasi owner (16 Desember 2026)

Owner meratifikasi **superset EXPIRED pada exporter legacy
sebagai kebijakan keamanan sementara**, dengan batas:

- Superset bersifat konservatif: boleh **mengurangi
  ketersediaan** alokasi (klaim yang sebenarnya bebas bisa
  ikut tertahan deny), tetapi **tidak pernah melepas klaim
  yang belum pasti**.
- **Tanpa mutasi EXPIRED**: ratifikasi ini bukan izin
  mengubah status/baris EXPIRED apa pun, bukan backfill,
  dan bukan perubahan kebijakan EXPIRED produksi di luar
  exporter deny legacy ini.
- Berlaku sebagai kebijakan sementara untuk jendela
  berikut; transisi penuh sesudah DDL v2New diverifikasi
  ulang di jendela v2New (di bawah), bukan dianggap
  permanen diam-diam.

Kewajiban verifikasi exporter yang menyertai ratifikasi:

- [ ] Rumus legacy persis terverifikasi, termasuk rentang
  nilai **termasuk nol**.
- [ ] Identitas sumber persis dari state live hari-H;
  bukan staging, tanpa kunci/cron lintas lingkungan.
- [ ] Grant akun exporter/RO terbatas (least-privilege,
  scope host persis) — grant akun baru diverifikasi
  **di dalam jendela** sebelum akun dipakai.
- [ ] HMAC per arah terverifikasi; kunci staging tidak
  dipakai produksi.
- [ ] Dua generasi deny segar dalam jendela + tick
  terjadwal pertama pasca-jendela sebagai pending closure,
  sesuai checklist operatif.
- [ ] Sesudah DDL v2New: transisi exporter penuh
  diverifikasi ulang. Bila v2New berhenti di checkpoint
  DB, exporter penuh yang kompatibel harus tersedia, atau
  alokasi Warganet tetap **fail-closed** dan operator
  diperingatkan.

## Klarifikasi Audit75 final yang masuk checklist

Diterapkan ke checklist operatif `audit75-checklist.md`
dan dicatat sebagai addendum di `audit73-jadwal.md`;
bila ada tafsir lama yang bertentangan, klarifikasi ini
yang berlaku:

1. **70 tabel = hitungan harapan, bukan bukti paritas.**
   Sync pertama pasca-DDL Warganet diharapkan menunjukkan
   70 tabel (39 lama + 31 baru), tetapi penutupan juga
   menuntut verifikasi definisi tabel/kolom/indeks dan
   trigger aktual di standby terhadap sumber, serta
   kompatibilitas restore standby. Standby laptopgrt2
   **tidak ditetapkan failover** sebelum sync itu
   terverifikasi.
2. **DDL parsial bukan checkpoint kompatibel otomatis.**
   State DDL sebagian hanya boleh disebut checkpoint
   kompatibel sesudah verifikasi skema aktual **dan**
   smoke kode lama PASS; ingress hanya dibuka lagi
   sesudah kedua bukti itu. Selain itu ingress tetap
   ditahan, pause/manual, dan eskalasi owner/auditor —
   tanpa retry buta, tanpa restore/drop buta.
3. **ALTER tak terbatas tidak dimulai dekat hard stop.**
   Sebelum ALTER dimulai, anggaran durasi worst-case yang
   terukur ditambah waktu recovery yang disisihkan harus
   muat sebelum batas abort fase dan hard stop; tidak
   muat atau worst-case tidak terukur = ALTER tidak
   dimulai.
4. **Estimasi disk lengkap per filesystem aktual.**
   Rumus mencakup dump drill, klon, dump final, temp
   ALTER tabel terbesar, **indeks baru, temp, undo, dan
   binlog** selama jendela, berkas kode/config, dan
   margin bebas akhir ≥1 GiB — tiap komponen diukur pada
   path filesystem aktual tempat ia ditulis (datadir,
   tmpdir, lokasi undo/binlog, direktori backup).
   **Tanpa menghapus backup**/klon lama untuk memaksa
   rumus muat.
5. **Grant akun baru diverifikasi di dalam jendela.**
   Akun yang baru boleh dibuat di dalam jendela
   diverifikasi grant-nya di dalam jendela juga
   (`SHOW GRANTS`, scope host persis, bukan `@%`) sebelum
   dipakai; itu bukan syarat pra-jendela.

## Jadwal dan batas yang tidak berubah

- **Warganet: Kamis 17 Desember 2026, 02:00–03:00 WIB**;
  hard stop mutasi baru **02:55**.
- **v2New: Jumat 18 Desember 2026, 02:00–03:30 WIB**;
  hard stop mutasi baru **03:25**; hanya sesudah
  Warganet terverifikasi.
- Lestari di semua fase: log 918/919/920, containment B
  ON, checkout Midtrans OFF, `min_writer_version=1`,
  B14/CAPTURE false, Tripay deferred, D19 owner, D35
  alert disabled.
- First-delivery P0 produksi tetap terbuka sampai port
  ter-scope terverifikasi per billing. Satu FAIL
  preflight hari-H = jendela tidak dibuka / eksekusi
  berhenti di titik aman.

## Yang tidak dilakukan dokumen ini

Tidak ada mutasi produksi/staging, tidak ada pembuatan
akun/kunci, tidak ada perubahan EXPIRED, dan tidak ada
publikasi/posting dari pekerjaan ini. Verifikasi runtime
exporter, grant, dan sync standby tetap pekerjaan
hari-H di dalam jendela masing-masing.
