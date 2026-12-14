# Audit56 P0 — Rematch retargeting: reproduksi + perbaikan staging kedua billing

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Staging saja: deV2 (stbjkt, container `deV2` :4600) dan warganet
staging (laptopgrt2, container `warganet-staging` :3110). Produksi
tidak di-patch, tidak di-replay, log nyata tidak di-replay, tanpa
kirim live, tanpa secret di bukti ini. Antrean 918/919/920 kedua
billing dilestarikan `logged`, `applied_at` NULL, amount NULL;
fixture pelanggan 999999998 (deV2) dan 999999997+999999998
(warganet) utuh. Acuan: audit ChatGPT PR #8 7691637714 — port
produksi v2New memilih kandidat nominal unik saat ini sebelum cek
pemenang historis, rematch logged/loser bisa retarget tagihan lebih
baru, tanpa durable spent claim di port itu; lock invoice di apply
tidak membuktikan keunikan level event lintas invoice.

Catatan koordinasi: selama pekerjaan ini pekerja paralel Audit56
D36 (retensi EXPIRED) men-deploy perubahan ke berkas matcher/apply
staging yang sama. Patch P0 di-rebase di atas berkas D36 aktual
(hash sebelum di tabel adalah hash D36 terdeploy, bukan audit55),
deploy memakai assert hash sebelum+sesudah dan abort saat hash
berubah di tengah jalan (terjadi dua kali, tidak ada penimpaan).
Backup `.bak` di luar webroot:
`stbjkt:/usr/local/app/deV2/backup-audit56-p0-20261214/bayarQR/` dan
`laptopgrt2:/usr/local/app/app-warganet-staging/backup-audit56-p0-20261214/paylist/`
(+ `rollback.sh` warganet).

## Reproduksi sebelum patch (fixture sintetis terisolasi, dibersihkan)

Pola sama persis di kedua billing (`repro-dev2.php` SHA256
`6e6b8fdc…`, `repro-wg.php` SHA256 `f5945582…`):

- **R1 event logged lama vs tagihan baru — RETARGET YA.** Event
  diterima 40 hari lalu, tanpa kandidat (`logged`); tagihan baru
  bernominal sama dibuat hari ini; rematch melunasi tagihan baru
  (PAID, pemasukan 1, masa +30; warganet poin +10).
- **R2 lintas kanal callback — RETARGET YA.** Tagihan A dilunasi
  callback (simulasi predikat klaim status-handler audit54/55;
  callback tidak menanam klaim spent — terverifikasi klaim null/0),
  event QRIS atas nominal itu tercatat `logged`, tagihan B baru
  bernominal sama dibuat, rematch melunasi B: pemasukan A=1 dan
  B=1 atas satu uang QRIS + satu callback.
- **R3 loser dengan pemenang historis QRIS — TIDAK retarget.**
  Pemenang settle menanam klaim spent nominal; rematch loser
  terhadap tagihan C baru tertahan klaim spent durable di kedua
  billing (C tetap UNPAID, pemasukan 0). Jadi cek pemenang
  historis sebelum kandidat di staging sudah bekerja untuk jalur
  QRIS/manual berklaim; celah yang terbukti adalah event tanpa
  pemenang berklaim (R1) dan pemenang callback tanpa klaim (R2),
  persis bentuk P0 port produksi yang bahkan tidak punya klaim itu.

## Perbaikan staging

Empat berkas diubah (mode 644, `php -l` bersih di container,
smoke root 302 + notify GET 405 kedua staging) + dua tabel baru.
Notify tidak diubah: duplikat dedupe audit55 tetap masuk rematch
yang sama dan kini ikut tertahan penjaga di bawah.

| Berkas | SHA256 sebelum (D36) | SHA256 sesudah (P0) |
|---|---|---|
| deV2 `bayarQR/qris_match.php` | `5460eab12324c55b5f779d6ba831a1679d9723f0c3d8e4f5f2d9e30298b3c1a6` | `e5594e98cd23e9992053e79558435f7198eefc1bd6b9f5b50c186207cccdde84` |
| deV2 `bayarQR/qris_apply.php` | `dcb65852943ff7c9ce8563f26db71cc966650cfcbbf0330a5dda1c47ad81d6fd` | `8c20e597d9e8e03af0e11528fec3ad12ddbce93910f1757dc41ec0597233951a` |
| warganet `paylist/paylist_match.php` | `68862373e7885c96ad7aa727732618a101bb6f156d46e427c2368a3db2deda25` | `e024592acf1ecb415c6c140930eaad5887f19d5a257a79beebab121604bf7568` |
| warganet `paylist/paylist_apply.php` | `32d1e7f0293a35ab752f0780c6a234f69895adb406dfe10627cfef990c000783` | `0952b67eaff1ff9bb2b2656a3d8636b15cca22d8302c86b5c7ec6522e322e272` |

1. **Klaim per-event durable (ledger baru).** Tabel
   `qris_event_claims` / `paylist_event_claims`, PK
   `(account, event_key)`, berisi amount, log_id, target_id,
   receipt_ref, hash sidik, claim_kind, hash kunci bukti — tanpa
   judul/teks mentah. Identitas event = referensi provider bila
   ada, selain itu sidik ternormalisasi + `notif_time`; dedupe_key
   yang berubah tidak melahirkan event baru. Apply menanam klaim
   atomik di transaksi settlement yang sama (sesudah klaim spent
   nominal, sebelum klaim invoice; cabang top-up warganet ikut);
   konflik milik log/target lain = tolak tanpa efek + karantina
   terlihat. Matcher memeriksa klaim per-event **sebelum** kandidat
   saat ini; tabel tidak tersedia = karantina fail-closed.
   Pelepasan operator berbukti menanam klaim pelepasan terikat
   identitas event + hash bukti (bukti sama tidak bisa dipakai
   ulang untuk event lain). Migrasi + backfill log ter-apply
   sebelum kode aktif: deV2 70/70 ter-backfill; warganet 52 dari
   56 (4 identitas duplikat dilewati INSERT IGNORE, pemenang
   pertama yang memegang klaim).
2. **Binding event-ke-tagihan immutable.** Ikatan `matched` lama
   tidak pernah di-rebind otomatis: ikatan lama yang masih
   eligible adalah satu-satunya kandidat; ikatan lama tidak
   eligible tetapi kandidat lain ada = karantina
   `binding-immutable`, ikatan lama dipertahankan di baris log
   sebagai bukti (rematch tidak lagi melepasnya), lepas hanya
   force-match berbukti independen.
3. **Kandidat lahir sesudah event tidak eligible otomatis.**
   Waktu lahir kandidat (`payment.waktu`; deV2 fallback
   `tanggal_terbit` bergranularitas tanggal + tenggang 1 hari)
   sesudah `received_at` event + 60 detik = karantina
   `candidate-postdates-event`. Uang yang tiba sebelum tagihan
   ada tidak membuktikan tagihan itu tujuannya; operator melepas
   dengan bukti. Tagihan yang sudah ada sebelum event (termasuk
   insiden EXPIRED audit55 dan kode-birth atas proforma lama)
   tidak terpengaruh.
4. **Pemenang historis lintas kanal.** Pemindaian ledger yang ada
   diperluas dari manual saja ke semua pemasukan non-QRIS
   (callback/manual/legacy NULL) untuk kecocokan nominal
   persis/nominal harapan persis; kelas ambigu pelanggan+dasar
   tetap khusus manual. Berlaku di matcher dan penegak apply,
   jadi event atas tagihan yang sudah dilunasi callback/manual
   dikarantina sebelum kandidat B dipertimbangkan, dan pelepasan
   berbukti yang sama berlaku.

Semua karantina berbentuk `logged` + `apply_note` menyebut sebab
dan jalan lepasnya — tidak ada pembayaran hilang diam-diam.

## Harness fixture sintetis (persis)

`a56-harness-dev2.php` SHA256 `93b5769d…` dan `a56-harness-wg.php`
SHA256 `308c5a15…` di `audit56-p0-work/` (patch
`patch-a56.py` `9b2841fc…`, migrasi `migrate-dev2.php`
`29b13f52…`, `migrate-wg.php` `674036a6…`). Hasil final:
**deV2 27 PASS / 0 FAIL, warganet 27 PASS / 0 FAIL.** Antrean lama
tidak berubah (deV2 outbox+alert 42→42; warganet effect 0→0,
alert 38→38), fixture bersih 0 sisa, 918/919/920 utuh.

- S1 event logged 40 hari vs tagihan baru: karantina
  `candidate-postdates-event`, nol kredit; force-match berbukti
  settle tepat sekali; duplikat matched-applied idempoten.
- S2 callback A lunas + event logged + B baru: karantina ledger
  lintas kanal, B UNPAID, pemasukan hanya A; pelepasan operator
  berbukti settle B tepat sekali.
- S3 binding immutable: log matched A, A CANCEL, kandidat B
  predating event: rebind ditolak, binding A dipertahankan,
  B UNPAID nol kredit.
- S4 changed dedupe key: pemenang bereferensi settle + klaim
  per-event tertanam; sesudah klaim spent/receipt/watch fixture
  dihapus dan baris log pemenang dimutasi (receipt_ref NULL,
  warganet juga status/applied dibalik), event sama dedupe baru
  tetap tertahan `via=event-claim`, tagihan B UNPAID.
- S5 recurring sah nominal sama: event kedua karantina klaim
  spent (bukan kredit ganda, bukan hilang); deV2 force-match /
  warganet lepas-manual berbukti settle tepat sekali (masa total
  60), duplikat berikutnya idempoten.
- S6 konkuren rematch event lama x2 (dua proses, barrier sama):
  nol kredit, karantina terlihat, rematch_count tercatat.
- S7 konkuren apply matched x2: tepat satu pemasukan, masa +30
  sekali, tepat satu klaim per-event.
- S8 konkuren callback (simulasi predikat) vs apply QRIS atas
  tagihan sama: tepat satu pemasukan/masa; yang kalah terlihat
  operator. Handler callback asli tidak dijalankan — dinyatakan
  apa adanya.
- S9 manual lintas kanal: A dicatat manual, event nominal sama,
  B baru: karantina, B UNPAID, pemasukan hanya A.

Catatan kejujuran run: beberapa percobaan harness warganet di
tengah jalan gagal karena tunnel putus dan fixture run yang mati
bertumbukan dengan run berikutnya/pekerja paralel (nominal sama);
angka final di atas dari run bersih sesudah basis fixture diganti
unik. Kegagalan itu kontaminasi harness, bukan kredit ganda:
tidak ada skenario yang menunjukkan pemasukan ganda.

## Kesiapan port produksi + risiko produksi apa adanya

Port produksi audit55 **belum aman** terhadap P0 ini dan belum
diubah oleh pekerjaan ini:

- v2New produksi (`prod-v2new/bayarQR/qris_match.php` 632 baris,
  `qris_apply.php` 410 baris pada salinan audit55): matcher
  memilih kandidat unik sebelum cek pemenang historis, tidak ada
  klaim spent nominal maupun per-event, skema log produksi tidak
  punya kolom spent/rematch staging. Event logged/loser lama
  dapat retarget tagihan baru bernominal sama; lock invoice di
  apply hanya menyerikan tagihan yang sama, bukan event yang sama
  lintas invoice.
- Warganet produksi bahkan tanpa `paylist_match.php`: matcher
  inline di `notify.php` + `paylist_apply.php`, tanpa klaim
  spent/per-event. Bentuk retarget R1/R2 berlaku sama.
- Port yang dibutuhkan (keputusan + otorisasi deploy terpisah,
  bukan salin berkas staging): migrasi tabel klaim per-event
  (+ backfill log ter-apply, urutan migrasi sebelum kode),
  identitas event yang sama, cek pemenang historis (klaim
  per-event + ledger non-QRIS) sebelum kandidat, binding
  immutable, eligibilitas waktu-lahir kandidat, klaim atomik di
  transaksi apply, dan jalur pelepasan operator berbukti yang
  setara. Skema produksi (kolom `received_at`/`waktu`/
  `tanggal_terbit`/`receipt_ref`, nilai metode pemasukan) wajib
  diverifikasi read-only saat port dirancang; pekerjaan ini tidak
  mengakses produksi.
- Risiko berjalan sampai port ter-deploy: rematch/duplikat atas
  event logged lama dan event atas tagihan callback/manual-lunas
  di produksi dapat melunasi tagihan baru bernominal sama.
  Mitigasi operasional sementara (tanpa kode): jangan rematch
  massal log lama; periksa manual event logged yang nominalnya
  cocok tagihan lebih baru sebelum rematch/force.

## Residual / NOT RUN

- Regresi kanonis penuh (deV2 503 / warganet 639 audit54-55):
  **NOT RUN** oleh pekerja ini — fixture EXPIRED audit55 tidak
  lagi eligible di bawah retensi D36 pekerja paralel, jadi suite
  lama tidak bisa dijalankan apa adanya; harness P0 di atas +
  smoke adalah bukti run ini. Koordinator perlu menjadwalkan
  regresi gabungan sesudah D36+P0 menyatu.
- HTTP notify terautentikasi end-to-end, handler callback
  Midtrans/Tripay asli, cabang top-up warganet (kode klaim
  per-event terpasang, tidak diuji fixture): **NOT RUN**.
- Tenggang waktu-lahir 60 detik + fallback tanggal deV2:
  retarget dalam jendela itu / hari yang sama tanpa payment row
  masih mungkin secara teori; tertahan lapis lain hanya bila ada
  pemenang berklaim/ledger. Identitas event tanpa referensi dan
  tanpa notif_time bertumpu sidik generik: pembayaran sah kedua
  bersidik identik ikut karantina sampai operator melepas
  (fail-closed, sama seperti kebijakan klaim nominal yang ada).
- Lomba callback-commit vs apply atas invoice berbeda: ledger
  lintas kanal menutup bentuk sekuensial; callback handler tidak
  menanam klaim (di luar cakupan pekerja ini, wilayah callback
  pekerja paralel), jadi jendela lomba sempit tetap ada sampai
  handler menanam klaim yang sama.
- Merge/pilot/capture/deploy produksi/replay: tidak diotorisasi,
  tidak dilakukan. Status tetap **PARTIAL / RELEASE HOLD**.
