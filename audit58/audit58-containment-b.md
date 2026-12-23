# Audit58 — Containment B rematch produksi, kedua billing (MENUNGGU otorisasi owner)

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Dokumen rencana eksekusi saja. **Tidak ada akses, inspeksi, atau
ubahan produksi** dalam pekerjaan ini (D30 tetap berlaku: inspeksi
produksi ditolak). Acuan: audit independen `review-7716184073.txt`
(rekomendasi B kedua billing sebagai interim, otorisasi owner
terpisah wajib, first delivery tetap rentan, containment terpisah
untuk first delivery tak pasti, semua entrypoint, bukti manual,
SLA), `audit57-containment.md` opsi A/B/C, bukti staging
`audit56-p0.md`. Eksekusi apa pun menunggu **otorisasi owner
eksplisit per billing** yang menyebut opsi B + jendela eksekusi.

## 1. Risiko yang di-contain

Berdasarkan audit55/56 (bukan inspeksi baru): produksi kedua billing
belum punya klaim per-event durable, binding event-ke-tagihan
immutable, dan eligibilitas waktu-lahir kandidat seperti staging
audit56/57. Bentuk retarget terbukti di staging sebelum patch:
**R1** event `logged` lama + tagihan baru bernominal sama →
rematch melunasi tagihan baru; **R2** pemenang callback tanpa klaim
spent + event QRIS `logged` + tagihan B baru bernominal sama →
rematch melunasi B (dua pemasukan atas satu uang). Selama rematch
otomatis berjalan di produksi, satu event lama bisa melunasi
tagihan yang bukan tujuannya tanpa deteksi otomatis.

## 2. Isi containment B (kedua billing, definisi persis)

Semua jalur **rematch** berhenti melunasi otomatis. Setiap hasil
rematch yang semula akan settle dikarantina: baris log tetap
`logged` (tidak dihapus, tidak diubah statusnya menjadi matched),
dicatat sebab karantina + waktu + pemicu, dan terlihat di antrean
Perlu Tindakan operator. Pelepasan hanya manual per event dengan
bukti independen (lihat §5). Yang **tidak** diubah B:

- Notify **event pertama** yang cocok langsung ke kandidat yang
  sudah ada: tetap otomatis (residual §3).
- Callback provider (Midtrans/Tripay) jalur utama: tetap otomatis,
  kebijakan EXPIRED tetap menunggu keputusan owner terpisah.
- Bayar manual tunai operator: tetap jalur kanonis yang berlaku.
- Tidak ada penghapusan log/klaim/tombstone/bukti apa pun; tidak
  ada perubahan skema pada B (gerbang di kode saja, agar rollback
  berkas aman).

## 3. Residual yang B TIDAK menutup (wajib dinyatakan ke owner)

**First delivery tertunda tetap rentan.** Event yang pertama kali
tiba sesudah tagihan B lahir (pengiriman pertama tertunda dari
perangkat, antrean offline lama yang baru terkirim) masuk lewat
jalur notify pertama, bukan rematch, dan matcher produksi memilih
kandidat nominal unik saat ini. B tidak mengubah itu. Mitigasi
interim untuk first delivery tak pasti (perlu keputusan owner
terpisah, bukan bagian otomatis B):

1. Operator memeriksa harian event matched yang waktu terimanya
   jauh sesudah `notif_time` event atau sesudah tagihan lahir
   (daftar periksa rekonsiliasi harian pilot), dan menahan
   pelepasan layanan manual bila urutannya tak masuk akal sampai
   bukti independen cocok.
2. Jangan membuat tagihan/kode baru bernominal sama dengan event
   `logged` lama yang belum diputuskan, sebelum event lama itu
   diputuskan operator (mengurangi permukaan retarget R1/R2).
3. Penutupan strukturalnya hanya port P0 penuh (opsi C audit57)
   sesudah uji paritas; B adalah jembatan, bukan penyelesaian.

## 4. Inventaris entrypoint yang wajib digerbangi B

Nama fungsi staging di bawah adalah peta jalur; nama/berkas
produksi diverifikasi read-only saat eksekusi dirancang, sesudah
otorisasi (produksi kedua billing berbeda dari staging: v2New
matcher produksi dan warganet produksi matcher inline di
`notify.php` menurut audit57-containment). Gerbang B dipasang di
**titik bersama** fungsi rematch, bukan per pemanggil, supaya
pemanggil baru tidak lolos:

| Jalur | deV2/v2New (staging: `bayarQR/`) | warganet (staging: `paylist/`) | Perilaku B |
|---|---|---|---|
| Duplikat notify memicu rematch | `qris_duplicate_rematch()` dipanggil `notify.php` | padanan duplikat di `notify.php`/`paylist_match.php` | karantina, nol kredit, respons duplikat tetap status tersimpan |
| Hook kode lahir | `qris_kode_birth_rematch()` | `paylist_kode_birth_rematch()` | karantina semua event yang akan settle |
| Rematch operator per log | `qris_rematch_log()` via `qris_rematch.php` | `paylist_rematch_log()` via `paylist_rematch.php` | hanya pelepasan berbukti §5 yang boleh settle; rematch tanpa bukti = karantina |
| Force match operator | `qris_force_match()` | `paylist_force_match()` | tetap boleh hanya dengan bukti independen + aktor tercatat (ini jalur pelepasan §5) |
| Sweep/cron rematch bila ada | cron worker/watchdog staging tidak rematch; produksi diverifikasi saat desain | sama | dimatikan/digerbangi total bila ditemukan |
| Notify event pertama | `notify.php` matcher | `notify.php` matcher | tidak diubah B (residual §3) |
| Callback provider | `payment/callback.php`, `status-handler.php` | sama | tidak diubah B |

Aturan gerbang: fail-closed. Bila sebab/aktor/bukti tidak lengkap,
hasilnya karantina, bukan settle. Setiap karantina menulis catatan
sebab yang bisa dibaca operator (pemicu, log id, nominal, kandidat
yang akan dilunasi, waktu), tanpa data pelanggan berlebih di log.

## 5. Pelepasan manual berbukti + SLA operator

Pelepasan per event, tidak massal, oleh operator bernama, dengan
**bukti independen** yang dicatat sebelum settle:

1. Referensi provider/struk pembayaran yang cocok nominal persis
   (bukan hanya nominal sama), dan
2. Waktu pembayaran yang masuk akal terhadap lahirnya tagihan
   tujuan (tagihan lahir sebelum uang masuk, atau penjelasan
   tertulis bila tidak), dan
3. Identitas pelanggan/tagihan tujuan yang dinyatakan operator.

Sesudah pelepasan: tepat satu kredit, tercatat aktor + bukti +
waktu; event yang sama tidak bisa dilepas dua kali (cek status
tersimpan sebelum settle). SLA usulan untuk disetujui owner:
antrean karantina ditinjau minimal **1× per hari kerja**, event
karantina yang sah dilepas **≤ 1 hari kerja** sejak bukti lengkap;
komunikasi ke mitra/pelanggan: pelunasan yang semula pulih lewat
rematch bisa butuh konfirmasi manual selama containment. Beban
operator naik sebanding jumlah pembayaran yang semula pulih lewat
rematch (tagihan dibuat sesudah uang masuk, duplikat sesudah
gangguan); angka pastinya hanya bisa diukur dari antrean produksi
sesudah B jalan, tidak diklaim di sini.

## 6. Langkah eksekusi per billing (sesudah otorisasi owner)

Urutan sama kedua billing, dikerjakan berurutan, satu billing
selesai + terverifikasi sebelum billing berikutnya:

1. **Preflight read-only** (perlu termasuk dalam otorisasi):
   verifikasi berkas/fungsi rematch produksi yang sebenarnya,
   hash berkas, antrean `logged` awal, tidak ada run lain yang
   memakai berkas yang sama.
2. **Uji staging dulu** dengan patch gerbang yang sama persis:
   fixture duplikat/loser/kode-lahir semua karantina nol kredit;
   pelepasan berbukti tepat sekali; notify pertama + callback
   fixture tetap settle; 918/919/920 lestari.
3. **Backup `.bak` di luar webroot** berkas yang diubah + catat
   hash sebelum/sesudah (aturan .bak user).
4. **Deploy jam sepi**, satu billing: `php -l`, smoke root +
   notify `POST {}` tanpa secret (401) + callback smoke yang aman,
   pantau antrean karantina + alert 24 jam pertama.
5. **Laporan per billing**: hash, hitungan karantina awal,
   contoh catatan sebab (tanpa data pelanggan), smoke persis.

## 7. Rollback

Kembalikan berkas `.bak` (hash diverifikasi); B tidak mengubah
skema, jadi rollback berkas aman secara teknis, tetapi rollback
menghidupkan lagi risiko retarget R1/R2. Rollback hanya bila B
terbukti memblokir pembayaran sah jalur utama (notify pertama/
callback), bukan hanya memperlambat jalur rematch. Event yang
terkarantina selama B tidak hilang oleh rollback; tetap diputuskan
manual berbukti.

## 8. Verifikasi sesudah deploy (semua wajib)

- Fixture staging patch yang sama: §6 langkah 2 hijau.
- Produksi: tidak ada settle dari pemicu rematch sesudah jam
  deploy (cek catatan sebab karantina + `rematched_by`/aktor),
  notify pertama dan callback tetap settle normal pada sampel
  rekonsiliasi harian, antrean karantina terpantau dan tidak ada
  yang hilang diam-diam, tidak ada pemasukan ganda pada sampel.
- Bila verifikasi gagal: status dinyatakan apa adanya per item,
  eskalasi ke owner, rollback hanya menurut §7.

## 9. Yang diminta dari owner

1. Setujui/tolak **B untuk v2New** dan **B untuk warganet**
   (boleh beda keputusan per billing), termasuk jendela eksekusi.
2. Setujui SLA §5 dan komunikasi mitra, atau ubah angkanya.
3. Putuskan mitigasi first delivery §3 (daftar periksa harian)
   dan jadwal port P0 penuh (opsi C) sesudah containment.
4. Atau nyatakan risiko diterima tanpa containment, tertulis.

Tanpa keputusan itu dokumen ini tidak mengeksekusi apa pun.
Status tetap **PARTIAL / RELEASE HOLD**; merge/pilot/capture/
deploy produksi tidak diotorisasi oleh dokumen ini.
