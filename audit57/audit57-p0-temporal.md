# Audit57 P0 — Retarget temporal: toleransi 60 detik + date+1 hari dihapus, generasi alokasi immutable

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Staging saja: deV2 (stbjkt, container `deV2` :4600) dan warganet
staging (laptopgrt2, container `warganet-staging` :3110). Produksi
tidak diakses/diubah, tidak ada replay log nyata, tidak ada kirim
live, tidak ada secret di bukti ini. Antrean 918/919/920 kedua
billing dilestarikan `logged`, `applied_at` NULL, amount NULL;
fixture pelanggan 999999998 (deV2) dan 999999997+999999998
(warganet) utuh. Acuan: audit ChatGPT PR #8 7699301415 — toleransi
postdates 60 detik dan fallback deV2 date+1 hari memungkinkan
retarget tanpa klaim historis; dituntut generasi alokasi
immutable/bukti saat event, karantina bila urutan temporal tak
pasti, uji 1/59/60 detik, same-day date-only, delayed first
delivery.

Catatan koordinasi: pekerja paralel Audit57 (fenced rollback
`@paylist_writer_version = 2`, lalu retry deadlock apply deV2)
mengubah berkas yang sama selama pekerjaan ini. Deploy pertama
abort pada assert hash (tidak ada penimpaan), patch di-rebase di
atas versi fence, dan perubahan retry sesudah deploy saya
terverifikasi mempertahankan cek temporal (grep `karantina
temporal` = 3 di `qris_apply.php` terdeploy hash
`115790f9…`). Backup `.bak` di luar webroot:
`stbjkt:/usr/local/app/deV2/backup-audit57-p0-20261214/bayarQR/`
dan `laptopgrt2:/usr/local/app/app-warganet-staging/backup-audit57-p0-20261214/{paylist,payment}/`
(+ `rollback.sh` warganet; rollback kode saja, ledger generasi
tidak dihapus).

## Reproduksi sebelum patch (fixture sintetis terisolasi, dibersihkan)

- **R60 kedua billing — RETARGET YA.** Event diterima 120 detik
  lalu, kandidat lahir 30 detik sesudah event: matcher `matched`
  (deV2 proforma fixture, warganet payment fixture).
- **RDATE deV2 — RETARGET YA.** Tanpa baris payment (date-only),
  `tanggal_terbit` hari ini, event kemarin: `matched` lewat
  tenggang tanggal+1 hari.
- **RDELAY kedua billing — RETARGET YA.** `notif_time` 1 hari
  lalu, `received_at` sekarang, kandidat lahir 1 jam lalu:
  `matched` karena eligibility hanya memakai `received_at`.

## Perbaikan staging

Lima berkas diubah (mode 644, `php -l` bersih di container,
smoke root 302 + notify GET 405 kedua staging; smoke root
warganet sempat 000 pada percobaan pertama lalu 302 pada
verifikasi ulang) + dua tabel ledger baru. Migrasi + backfill
dijalankan sebelum kode baru aktif.

| Berkas | SHA256 sebelum (fence paralel) | SHA256 sesudah (temporal) |
|---|---|---|
| deV2 `bayarQR/qris_match.php` | `fcff5311bd5ec933f5f5e2d64a28061ac162e91b763194336af5cb42010e8535` | `98efa5fb9b0e112392cd6d73464aa0ba9f3ce1c9bb81eef3e71c53883771b680` |
| deV2 `bayarQR/qris_apply.php` | `bb42edb6590c1159b4b857f108aab920d5d83326acce51187375cdd6d25fa0dc` | `85335184c2a8ff26d3fbcba7a64162615767c87fb5bdddf14872928bfa33a062` (lalu pekerja paralel retry deadlock → `115790f9…`, cek temporal utuh) |
| warganet `paylist/paylist_match.php` | `9dbe90cd0240eaeb4676d143b6a841522daf291f59e9bd3d20aa4da4d181db62` | `349ae421a062c9165540ed7c9f29d18aad5ca6050027b60d8c8bfa62bc85e11c` |
| warganet `paylist/paylist_apply.php` | `b5b5fc0f264ad10156b645c0f5f1e7ed4bd776d6dad8c42b206308e36ba2a522` | `c9f6a3f9e94571240348b5e01b0bd509d79cad6b868e915b747e05e701dc1db7` |
| warganet `payment/kode_unik_alloc.php` | `a03322c30f00ee0539c7800fc660f96f84c431ff669dc1b0602b714f309d36f6` | `e8b81adb483bf2b07774083159abb42a96c965245e97c1a17ae8645db701913f` |

1. **Toleransi dihapus.** Tidak ada lagi `birth > received_at +
   60` maupun `tanggal_terbit > received_at + 86400` di berkas
   terdeploy (grep 0). Kandidat lahir sesudah event — 1 detik
   pun — tidak eligible otomatis.
2. **Ledger generasi alokasi append-only.**
   `qris_allocation_generations` / `paylist_allocation_generations`
   (target, kode_unik, expected_nominal, kind, allocated_at
   `NOW()` basis jam DB billing: deV2 UTC, warganet WIB — sama
   dengan `received_at`/waktu lahir kandidat). Alokator menulis
   baris dalam transaksi alokasi yang sama: `alloc` saat kode
   lahir, `observed` saat kode tersimpan pertama teramati
   alokator (tanpa mengulang baris yang sudah membuktikan
   kode+nominal sama), `release` saat kode dilepas
   (regenerasi deV2, guard reaktivasi warganet). Kode aplikasi
   hanya INSERT ke ledger ini; tidak ada UPDATE/DELETE.
3. **Backfill jujur, bukan fabrikasi.** Migrasi mencatat
   kandidat berkode yang ada sebagai `backfill-observed` dengan
   `allocated_at` = saat migrasi (deV2 53/53 kandidat berkode,
   warganet 43/43), bukan mengarang waktu lahir lampau.
   Konsekuensinya disengaja: event sebelum migrasi atas kandidat
   lama dikarantina (generasi teramati sesudah event); event
   sesudah migrasi atas kandidat yang sama eligible.
4. **Klasifikasi temporal per kandidat** (matcher + revalidasi
   apply di bawah kunci baris, termasuk cabang top-up warganet;
   jalur operator berbukti = klaim historis yang melewati
   gerbang ini):
   - waktu event = `min(received_at, notif_time Asia/Jakarta
     bila terparse)` — delayed first delivery tidak menggeser
     event ke sesudah kandidat lahir;
   - lahir presisi sesudah event, atau generasi terakhir
     sesudah event = `candidate-postdates-event`;
   - lahir detik sama, date-only same-day (deV2), generasi
     hilang/tidak cocok kode-nominal, waktu event tak terbukti
     = `temporal-uncertain`;
   - eligible hanya bila lahir terbukti sebelum event **dan**
     generasi alokasi kode+nominal yang sama terbukti sebelum
     event. Date-only same-day menjadi eligible hanya bila
     generasi sebelum event membuktikannya;
   - kandidat tak pasti di nominal yang sama mengkarantina
     seluruh pencocokan (tidak auto-match kandidat eligible
     lain yang bisa jadi bukan tujuan sebenarnya);
   - binding `matched` lama tetap immutable (audit56) dan
     apply menolak binding postdated warisan toleransi lama
     menjadi `logged` + catatan, binding dipertahankan.
   Semua karantina berbentuk `logged` + `apply_note` menyebut
   sebab dan jalan lepasnya — tidak ada pembayaran hilang
   diam-diam; lepas hanya force-match/manual-release berbukti
   independen.

## Harness fixture sintetis (persis)

`a57-harness-dev2.php` SHA256 `0941cdf2…` dan
`a57-harness-wg.php` SHA256 `996b4814…` di `audit57-p0-work/`
(patch `patch-a57.py` `09510f47…`, migrasi `migrate-dev2.php`
`29b5b8c4…`, `migrate-wg.php` `f924f620…`, repro
`repro-dev2.php` `7a8cf8d0…`, `repro-wg.php` `62d59cb6…`).
Hasil final: **deV2 34 PASS / 0 FAIL, warganet 34 PASS / 0
FAIL.** Antrean lama tidak berubah (deV2 outbox+alert 42→42;
warganet effect 0→0, alert 38→38), fixture bersih 0 sisa,
918/919/920 + fixture pelanggan utuh, ledger akhir 53 (deV2) /
43 (warganet) — baris generasi fixture harness ikut dibersihkan.

Skenario yang sama di kedua billing (T = event; warganet tidak
punya kolom date-only, padanan same-day = lahir detik sama):

- T1/T59/T60 kandidat+generasi lahir 1/59/60 detik sesudah
  event: karantina `lahir sesudah event`, nol kredit; T60
  force-match berbukti settle tepat sekali.
- T4 same-day date-only (deV2) / detik-sama (warganet) tanpa
  bukti generasi: karantina `temporal-uncertain`; T4b dengan
  generasi sebelum event: settle sah.
- T5 delayed first delivery (`notif_time` T, `received_at`
  T+7200, kandidat T+3600): karantina.
- T6 event lama 40 hari vs tagihan baru nominal sama:
  karantina; force berbukti settle tepat sekali.
- T7 recurring sah nominal sama: pertama settle, kedua
  karantina klaim spent (bukan kredit ganda, bukan hilang),
  force/manual-release berbukti settle, masa total 60.
- T8 lahir sebelum event tetapi generasi alokasi sesudah
  event: karantina. T9 generasi tidak terbukti (ledger
  kosong): karantina `temporal-uncertain`.
- T10 apply langsung atas binding `matched` postdated:
  ditolak, `logged`, binding dipertahankan, nol kredit.
- T11 pencatatan generasi: deV2 alokator jalur retained-kode
  menulis `observed` lalu event sesudahnya settle; warganet
  helper `paylist_a57_observe_generation` menulis `observed`
  lalu settle (alokator warganet sendiri NOT RUN, lihat
  residual deny-list).
- T12 kandidat eligible + kandidat tak pasti nominal sama:
  karantina temporal, tidak ada yang auto-match.

Catatan kejujuran run: run pertama deV2 29 PASS / 4 FAIL dan
warganet 31 PASS / 2 FAIL — penyebabnya bug timezone harness
deV2 (`tsDb` ikut Asia/Jakarta dari apply), ekspektasi teks
note T8, tabrakan nominal fixture T11/T12, dan alokator yang
gagal fail-closed karena deny-list snapshot basi. Angka final
di atas dari run bersih sesudah harness diperbaiki; tidak ada
skenario yang menunjukkan kredit ganda atau retarget lolos.

## Residual / NOT RUN

- **Alokator jalur alloc-lahir NOT RUN kedua billing:**
  deny-list snapshot staging basi (umur terukur deV2 282364
  detik, warganet 173818 detik, batas 86400) membuat alokator
  gagal fail-closed `deny-list snapshot basi` sebelum alokasi.
  Itu keadaan staging pra-ada di wilayah pekerja deny-list,
  bukan akibat patch ini; jalur retained-kode/observed deV2
  teruji (T11), helper observe warganet teruji, kode
  pencatatan `alloc`/`release` terpasang di transaksi alokator
  tetapi belum terbukti runtime sampai snapshot deny-list
  segar. Selama snapshot basi, penerbitan kode baru di staging
  memang tertahan — koordinator perlu menjadwalkan sinkronisasi
  deny-list sebelum regresi gabungan.
- `notif_time` kosong/invalid (mayoritas baris log staging):
  waktu event bertumpu `received_at` saja; delayed first
  delivery tanpa `notif_time` tidak dapat dibedakan dari
  pembayaran baru — residual dinyatakan, bukan diklaim tertutup.
  `notif_time` perangkat yang salah ke masa lalu mengkarantina
  pembayaran sah sampai operator melepas (fail-closed).
- Kandidat yang dibuat di luar alokator (insert langsung
  berkode) tanpa baris generasi dikarantina sampai alokator
  mengamatinya sebelum event atau operator melepas berbukti;
  ini beban operator yang disengaja demi bukti generasi, dan
  suite regresi lama yang menanam fixture berkode langsung
  akan melihat karantina temporal — koordinator perlu
  menyesuaikan fixture regresi gabungan (tanam generasi atau
  lewat alokator), bukan melonggarkan gerbang.
- Ledger generasi append-only menurut kode aplikasi; user DB
  aplikasi yang sama secara teknis bisa mengubahnya — belum
  ada pemisahan privilege/trigger immutable (wilayah fenced
  rollback pekerja paralel).
- Rollback ke kode audit56 menghidupkan kembali toleransi
  60 detik/date+1 dan mengabaikan ledger generasi: rollback
  hanya aman lewat mekanisme fence pekerja paralel, bukan
  salin `.bak` biasa.
- Regresi kanonis penuh, HTTP notify terautentikasi
  end-to-end, handler callback asli: **NOT RUN** oleh pekerja
  ini. Port produksi belum aman/butuh otorisasi terpisah
  (migrasi ledger + backfill observed + alokator mencatat
  generasi + gerbang temporal matcher/apply, tanpa menyalin
  berkas staging apa adanya).
- Merge/pilot/capture/deploy produksi/replay/kirim live:
  tidak diotorisasi, tidak dilakukan. Status tetap **PARTIAL /
  RELEASE HOLD**.
