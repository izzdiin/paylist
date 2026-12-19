# Audit56 — P0 rematch retargeting + D36 retensi EXPIRED 30 hari + P1 callback EXPIRED/deadlock + regresi kanonis hijau (staging saja)

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Staging saja: deV2 (stbjkt, container `deV2` :4600) dan warganet
staging (laptopgrt2, container `warganet-staging` :3110). Produksi
tidak disentuh oleh pekerjaan audit56: tidak di-patch, tidak
di-replay, tanpa kirim live, tanpa settle manual. Persetujuan
pekerjaan staging ini **bukan** izin merge, pilot, capture, atau
deploy produksi; tidak ada temuan dinyatakan CLOSED. Log
918/919/920 kedua billing dilestarikan `logged`, `applied_at` NULL,
amount NULL, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
awal–akhir; antrean lama tidak di-flush (warganet effect 0, alert
38; deV2 outbox+alert 42); fixture sintetis bersih 0 sisa. Tanpa
secret di bundle ini. Rincian: `audit56-p0.md`, `audit56-d36.md`,
`audit56-p1.md`, `audit56-regresi.md`; berkas final di `files/`
(sumber staging kedua billing, harness P0/D36/P1, migrasi, patch
regresi). Acuan: audit ChatGPT PR #8 `7691637714` (P0/P1) dan
keputusan owner relay PR #8 `7694695881` (D36).

## 1) P0 rematch retargeting — reproduksi YA, perbaikan staging

Reproduksi fixture sintetis sebelum patch, pola sama di kedua
billing: **R1** event `logged` 40 hari tanpa kandidat, tagihan baru
bernominal sama dibuat hari ini, rematch melunasi tagihan baru
(retarget YA); **R2** tagihan A dilunasi callback (callback tidak
menanam klaim spent), event QRIS tercatat `logged`, tagihan B baru
bernominal sama, rematch melunasi B — pemasukan A=1 dan B=1 atas
satu uang QRIS + satu callback (retarget YA); **R3** loser dengan
pemenang historis QRIS berklaim spent tidak retarget (cek pemenang
historis jalur berklaim sudah bekerja). Celah terbukti adalah event
tanpa pemenang berklaim dan pemenang callback tanpa klaim.

Perbaikan staging kedua billing (matcher+apply, notify tidak
diubah; hash di `audit56-p0.md`): (1) **klaim per-event durable**
tabel baru `qris_event_claims`/`paylist_event_claims` PK
`(account, event_key)`, identitas event = referensi provider atau
sidik ternormalisasi + `notif_time`, ditanam atomik di transaksi
settlement, diperiksa matcher sebelum kandidat saat ini, tabel
tidak tersedia = karantina fail-closed, pelepasan operator berbukti
terikat identitas event + hash bukti; migrasi + backfill sebelum
kode aktif (deV2 70/70, warganet 52/56, 4 identitas duplikat
dilewati). (2) **Binding event-ke-tagihan immutable**: ikatan
`matched` lama tidak di-rebind otomatis, ikatan lama tidak eligible
+ kandidat lain = karantina `binding-immutable`. (3) **Kandidat
lahir sesudah event** (`received_at` + 60 detik; deV2 fallback
`tanggal_terbit` + tenggang 1 hari) = karantina
`candidate-postdates-event`. (4) **Pemenang historis lintas kanal**:
pemindaian ledger diperluas ke semua pemasukan non-QRIS
(callback/manual/legacy NULL). Semua karantina berbentuk `logged`
+ `apply_note` menyebut sebab dan jalan lepasnya.

Harness fixture: **deV2 27 PASS / 0 FAIL, warganet 27 PASS / 0
FAIL** (S1–S9: postdates, callback lintas kanal, binding
immutable, changed dedupe key tertahan `via=event-claim`, recurring
sah karantina lalu lepas berbukti tepat sekali, konkuren rematch
nol kredit, konkuren apply tepat satu pemasukan + satu klaim,
konkuren callback-simulasi vs apply tepat satu, manual lintas
kanal). Handler callback asli tidak dijalankan di harness P0 —
dinyatakan apa adanya (diuji terpisah di P1 di bawah).

**Port produksi audit55 belum aman** terhadap P0 ini dan belum
diubah: v2New produksi memilih kandidat unik sebelum cek pemenang
historis, tanpa klaim spent/per-event, skema log produksi tanpa
kolom spent/rematch staging; warganet produksi matcher inline di
`notify.php` tanpa klaim spent/per-event. Bentuk retarget R1/R2
berlaku di produksi. Port membutuhkan migrasi tabel klaim +
backfill (migrasi sebelum kode), cek pemenang historis sebelum
kandidat, binding immutable, eligibilitas waktu-lahir, klaim
atomik apply, jalur pelepasan berbukti — **menunggu otorisasi
owner terpisah**, bukan salin berkas staging. Mitigasi operasional
sementara tanpa kode: jangan rematch massal log lama; periksa
manual event `logged` yang nominalnya cocok tagihan lebih baru
sebelum rematch/force.

## 2) D36 retensi EXPIRED berkode unik — 30 hari UTC

Keputusan owner dijalankan di staging kedua billing: **retensi
default 30 hari sejak `expired_at`, configurable per merchant**
(tabel `paylist_retention_config`, fallback `default`, fallback
akhir 30; nilai sah 1..3650; konfigurasi invalid = fail-closed).
`expired_at`/`code_retired_at` disimpan UTC, perbandingan epoch
detik, eligible hanya bila `now_utc < expired_at + retensi×86400`;
`updated_at` tidak dipakai. `expired_at` hilang/invalid/masa depan
= fail-closed (tidak eligible, kode tetap held, tidak di-retire).
Pensiun bukan hapus: sweep menulis tombstone alokasi append-only
`paylist_code_tombstone` + tombstone total legacy + `code_retired_at`,
`kode_unik` tetap di baris, spent claim/bukti tidak dihapus, sweep
idempoten. Reuse kode retired hanya untuk nominal lain; nominal
pensiun persis tidak diterbitkan ulang dan tidak auto-match
(karantina operator berbukti). Perubahan konfigurasi tidak
menghidupkan retired. Penulis `expired_at`: helper kanonis
`mark_expired` + callback warganet `status-handler.php` staging.

Harness: **total 106 PASS / 0 FAIL** kedua billing (main 49+49,
lomba retire-vs-settle 4+4 tepat satu hasil tiap putaran), restart
proses membaca keadaan retired utuh, rollback rehearsal hash cocok,
smoke root 302 / notify GET 405 / POST tanpa secret 401.

## 3) P1 callback handler nyata — EXPIRED tidak ditolak (keputusan owner)

Handler staging asli diuji (Midtrans `status-handler.php` utuh,
stub hanya kelas Notification/Config dengan verifikasi signature;
Tripay HTTP asli ke `callback.php` signature HMAC): **8 PASS / 2
FAIL jujur**. FAIL T1/T2: **callback EXPIRED tidak ditolak
fail-closed** — settlement Midtrans dan PAID Tripay atas payment
EXPIRED berkode sama-sama menghasilkan PAID, pemasukan 1, masa 30,
poin 10, tepat satu kredit (ulangan idempoten). Penyebab klaim
`UPDATE ... WHERE status<>'PAID'` tanpa penolakan EXPIRED. Apakah
settlement callback atas EXPIRED dikehendaki (uang VA benar-benar
masuk) atau harus ditolak adalah **keputusan owner yang belum
ada**; tidak ada patch dibuat untuk ini. PASS: callback non-lunas
terlambat tidak menurunkan status final; lomba callback vs QRIS
apply 20/20 + 6/6 + 10/10 tepat satu kredit; sapuan jeda 36/36
tepat satu kredit dengan deadlock 1213 alami pada 3 putaran,
semuanya pulih sendiri; injeksi pesaing 6/6 deadlock nyata, sisi
nyata settle tepat sekali. **Handler callback sebagai korban
deadlock 1213 NOT RUN** (tidak teramati; jalur kode = rollback +
500/`success:false`, pemulihan retry provider teruji idempoten,
settlement sesudah callback benar-benar jadi korban belum terbukti
runtime). Lock-wait 1205 tidak teramati.

**Kunci Tripay staging tidak dirotasi** (tanpa otorisasi owner
eksplisit), produksi tidak diinspeksi, nilai kunci tidak dicatat.
Penilaian reuse teredaksi: kunci dibaca dari tabel DB `tripay`
staging, bukan hardcode; vektor bocor masih ada —
`payment/callback.php` meneruskan kedua kunci sebagai argumen
konstruktor `new Tripay($privatekey, $apikey)` (muncul di stack
trace fatal) dan `display_errors=1`, `log_errors=0` di container
staging. Apakah kunci staging sama dengan produksi tidak dapat
dinilai tanpa membuka produksi. Rekomendasi menunggu owner:
otorisasi rotasi kunci Tripay staging (dan produksi bila ternyata
sama, dinilai owner dari sisi provider), hapus argumen kunci dari
konstruktor, `display_errors=0` staging, nilai lama dianggap
terekspos ke output alat audit54.

## 4) Regresi kanonis — hijau penuh sesudah rekonsiliasi

Run pekerja C di tengah perubahan bersamaan: warganet 515/161,
deV2 466/37 — dinyatakan apa adanya di `audit56-p1.md`, bukan
angka final. Rekonsiliasi pekerja D (run bersih berurutan,
kandidat persis P0+D36): **warganet 639 PASS / 0 FAIL, deV2 503
PASS / 0 FAIL**; uji ulang harness terkait: **P0 27/0 + D36 main
49/0 di kedua billing**. Klasifikasi: (a) assertion/fixture usang
karena perilaku sengaja berubah — klaim per-event yatim fixture
(warganet 109, deV2 49, log+target sudah hilang) dibersihkan pola
klaim spent yang ada, waktu lahir fixture d20-conc-B dimundurkan
agar maksud ambiguous teruji, fixture topup dibuat realistis
berkode; assertion tepat-satu-kredit/karantina/idempotensi tidak
diubah. (b) **Satu cacat nyata deV2 diperbaiki**: penolakan klaim
per-event di apply mengesahkan (`commit`) klaim spent yang baru
ditanam untuk log yang ditolak; diperbaiki `rollback()` dulu lalu
catatan karantina di transaksi baru (`qris_apply.php` deV2
`8c20e597…` → `e5d49a39…`, backup `.bak` di luar webroot).
(c) Gangguan fence/lingkungan: job container laptopgrt2 mulai 39
detik saat box terbebani (build webapp Hermes, load 8,14) melewati
jendela `start_by` default 20 detik → `LATE-START-REFUSED`, fence
kotor memblokir tick berikutnya; rerun bersih memakai override
resmi 120 detik + clear-verify operator tercatat. **Residual:
jendela `start_by` 20 detik tidak cukup di laptopgrt2 saat
terbebani** — cron nyata ikut late-start dan meninggalkan fence
kotor; menaikkan default atau mengurangi beban box adalah
keputusan owner/auditor, tidak diubah di pekerjaan ini.

## NOT RUN / residual

- Alokator deny-list basi end-to-end: **NOT RUN/BLOCKED** (warganet
  synced 2026-12-12, deV2 2026-12-11, TTL 24 jam; alokasi nyata
  teruji di TEMPORARY TABLE terisolasi). E2E terautentikasi, HTTP
  notify ber-secret, D17 response-loss: **NOT RUN**. Handler
  callback korban 1213: NOT RUN (di atas). Cabang top-up warganet
  klaim per-event terpasang, tidak diuji fixture P0. Restart
  container D36 tidak dilakukan (keadaan di DB).
- Tenggang waktu-lahir 60 detik + fallback tanggal deV2: retarget
  dalam jendela itu masih mungkin secara teori. Identitas event
  tanpa referensi/notif_time bertumpu sidik generik (fail-closed
  karantina). Lomba callback-commit vs apply invoice berbeda:
  jendela sempit tetap ada sampai handler callback menanam klaim
  yang sama.
- Baris EXPIRED lama tanpa `expired_at`: fail-closed, kode held
  selamanya sampai operator mengisi stempel terbukti; backfill dari
  `updated_at` sengaja tidak dilakukan. Nominal pensiun terblokir
  permanen untuk auto-match/alokasi; pool nominal menyusut.
  Penulis EXPIRED deV2 selain helper belum ada yang hidup.
- D19 owner. B14/CAPTURE tetap false. Merge/pilot/capture/deploy
  produksi/replay tidak diotorisasi, tidak dilakukan.

## Residual keputusan owner (diminta)

1. **Port P0+D36 ke produksi**: otorisasi terpisah per billing
   (migrasi klaim per-event + retensi/tombstone sebelum kode,
   backfill log ter-apply, verifikasi skema produksi read-only
   saat port dirancang). Sampai ter-deploy, risiko retarget
   produksi R1/R2 berjalan; mitigasi manual di §1.
2. **Callback EXPIRED diterima atau ditolak**: diterima (perilaku
   staging kini, tepat satu kredit) atau ditolak fail-closed
   (patch + uji ulang kedua handler + port produksi terpisah).
3. **Rotasi kunci Tripay staging**: otorisasi rotasi + hapus
   argumen kunci konstruktor `callback.php` + `display_errors=0`
   staging; nilai lama dianggap terekspos.
4. **Backfill `expired_at` lama**: keputusan backfill baris EXPIRED
   lama tanpa stempel (staging 35 baris tanpa kode; produksi
   warganet 1284 EXPIRED berkode dari audit55 tidak disentuh)
   sebelum D36 diaktifkan di produksi; tanpa keputusan, kode held
   fail-closed.
5. **`start_by` 20 detik laptopgrt2**: naikkan default run-lib
   atau kurangi beban box; containment jendela default di bawah
   beban penuh belum terbukti hijau.
6. Kebijakan pelepasan tombstone nominal pensiun (pool menyusut)
   dan sinkronisasi deny-list legacy: keputusan terpisah.

## Permintaan re-audit

Mohon **re-audit independen terarah** atas bundle ini: reproduksi
dan perbaikan P0 (klaim per-event, binding immutable, postdates,
lintas kanal) termasuk kesiapan port produksi; D36 retensi/tombstone/
reuse; P1 callback EXPIRED 8/2 dan deadlock (termasuk handler
korban 1213 NOT RUN); regresi 639/0 + 503/0 dan klasifikasi
pekerja C vs D; penilaian kunci Tripay staging. Status tetap
**PARTIAL / RELEASE HOLD** sampai re-audit dan keputusan owner di
atas; bundle ini **bukan** izin merge, pilot, capture, atau deploy
produksi.
