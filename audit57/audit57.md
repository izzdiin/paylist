# Audit57 — P0 temporal generasi alokasi + race callback lintas tagihan/EXPIRED + D36 exhaustion/merchant-key FAIL + fenced rollback/start_by + regresi kanonis hijau (staging saja)

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Staging saja: deV2 (stbjkt, container `deV2` :4600) dan warganet
staging (laptopgrt2, container `warganet-staging` :3110).
Produksi tidak disentuh oleh pekerjaan audit57: tidak diakses,
tidak di-patch, tidak di-replay, tanpa kirim live, tanpa settle
manual, kunci Tripay tidak dirotasi. Persetujuan pekerjaan
staging ini **bukan** izin merge, pilot, capture, atau deploy
produksi; tidak ada temuan dinyatakan CLOSED. Log 918/919/920
kedua billing dilestarikan `logged`, `applied_at` NULL, amount
NULL, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
awal–akhir; antrean lama tidak di-flush (warganet effect 0,
alert 38; deV2 effect 0, alert 42); fixture sintetis bersih.
Tanpa secret di bundle ini. Rincian: `audit57-p0-temporal.md`,
`audit57-callback.md`, `audit57-d36.md`, `audit57-rollback.md`,
`audit57-containment.md`, `audit57-regresi.md`; berkas final di
`files/` (sumber staging kedua billing + harness/migrasi).
Acuan: audit ChatGPT PR #8 `7699301415`.

## 1) P0 temporal — toleransi 60 detik + date+1 hari dihapus, generasi alokasi immutable

Reproduksi sebelum patch, pola sama kedua billing: **R60**
kandidat lahir 30 detik sesudah event tetap `matched` lewat
toleransi 60 detik; **RDATE** deV2 date-only `tanggal_terbit`
hari ini vs event kemarin `matched` lewat tenggang tanggal+1
hari; **RDELAY** `notif_time` 1 hari lalu, `received_at`
sekarang, kandidat lahir 1 jam lalu `matched` karena eligibility
hanya memakai `received_at`. Retarget terbukti di tiga bentuk.

Perbaikan staging (matcher+apply kedua billing, alokator
warganet; hash final di `audit57-regresi.md` freeze): (1)
**toleransi dihapus** — kandidat lahir sesudah event, 1 detik
pun, tidak eligible otomatis; grep toleransi lama 0 di berkas
terdeploy. (2) **Ledger generasi alokasi append-only**
`qris_allocation_generations`/`paylist_allocation_generations`
(target, kode, nominal harapan, kind `alloc`/`observed`/
`release`, `allocated_at` basis jam DB billing), ditulis
alokator dalam transaksi alokasi yang sama; kode aplikasi hanya
INSERT. (3) **Backfill jujur** `backfill-observed` dengan
`allocated_at` saat migrasi (deV2 53/53, warganet 43/43
kandidat berkode), bukan waktu lahir lampau karangan — event
sebelum migrasi atas kandidat lama dikarantina, event sesudah
migrasi eligible. (4) **Klasifikasi temporal**: waktu event =
`min(received_at, notif_time Asia/Jakarta bila terparse)`;
lahir/generasi sesudah event = `candidate-postdates-event`;
lahir detik sama, date-only same-day tanpa bukti generasi,
generasi hilang/tidak cocok, waktu event tak terbukti =
`temporal-uncertain`; eligible hanya bila lahir **dan** generasi
kode+nominal sama terbukti sebelum event; kandidat tak pasti di
nominal sama mengkarantina seluruh pencocokan; binding
`matched` postdated warisan toleransi lama ditolak apply menjadi
`logged` + catatan, binding dipertahankan. Semua karantina
terlihat + jalan lepas berbukti, tidak ada pembayaran hilang
diam-diam.

Harness: **deV2 34 PASS / 0 FAIL, warganet 34 PASS / 0 FAIL**
(T1/T59/T60 lahir 1/59/60 detik sesudah event karantina, T60
force berbukti tepat sekali; same-day/detik-sama tanpa generasi
karantina, dengan generasi sebelum event settle; delayed first
delivery karantina; event 40 hari vs tagihan baru karantina;
recurring sah karantina klaim spent lalu lepas berbukti masa
60; generasi sesudah event/hilang karantina; binding postdated
ditolak; pencatatan generasi observed; kandidat eligible +
tak pasti nominal sama karantina). Diulang atas kandidat final
pekerja E: tetap 34/0 kedua billing. Run pertama 29/4 dan 31/2
(bug timezone harness, ekspektasi note, tabrakan nominal
fixture, deny-list basi) dicatat di bukti P0, bukan ditutupi.

Residual: alokator jalur alloc-lahir **NOT RUN** kedua billing
(deny-list snapshot basi: deV2 282364 detik, warganet 173818
detik, batas 86400 — alokator gagal fail-closed sebelum
alokasi; retained-kode/observed teruji). `notif_time`
kosong/invalid bertumpu `received_at` saja; `notif_time`
perangkat salah ke masa lalu mengkarantina pembayaran sah
(fail-closed). Kandidat insert langsung berkode tanpa generasi
dikarantina sampai alokator mengamati sebelum event atau
operator melepas berbukti — beban operator disengaja. Ledger
append-only menurut kode aplikasi, belum pemisahan
privilege/trigger immutable. Port produksi butuh otorisasi
terpisah (migrasi ledger + backfill observed + alokator
mencatat generasi + gerbang temporal, bukan salin berkas).

## 2) Race callback lintas tagihan + kebijakan EXPIRED — handler nyata 58/0

Keadaan sebelum: warganet callback urutan kunci terbalik dari
QRIS apply, tanpa klaim spent, tanpa retry, klaim status
`status<>'PAID'` luas (audit56: EXPIRED kedua provider kredit);
deV2 tidak ada handler callback hidup (Tripay warisan menulis
DB `bs` yang tidak ada, signature longgar, tanpa kredit).

Perbaikan staging: (1) **Binding alokasi durable**
`paylist_callback_allocations`/`qris_callback_allocations` PK
`(account,provider,provider_ref_hash)`, referensi pertama
immutable ke target/pelanggan/dasar/mata uang, referensi sama
tagihan lain = karantina tanpa kredit, duplikat settled
idempoten, tabel hilang fail-closed, resolusi tidak menebak
baris terbaru (ambigu = karantina). (2) **Serialisasi nominal
bersama**: callback mengunci/mengklaim dasar + nominal harapan
`dasar+ceil(0,7%)+kode` + nominal terbayar dalam urutan kunci
yang sama dengan QRIS apply/manual, menanam klaim spent
`callback-ledger` per nominal di transaksi settlement; klaim
jalur lain <600 detik milik target lain = karantina dugaan uang
sama, klaim lama tidak menahan pembayaran sah berbeda. (3)
**Kebijakan EXPIRED**: settlement hanya bila signature valid
(HMAC `hash_equals`/sha512 eksplisit), dana provider
terkonfirmasi, target immutable terbukti, nominal tidak kurang
dari dasar dan tidak lebih dari harapan/dasar+10.000, mata uang
IDR dan merchant cocok bila dinyatakan, state
`UNPAID`/`PENDING` atau `EXPIRED` eligible retensi D36
(berkode, `expired_at` UTC valid, belum retired, dalam
retensi). Selain itu karantina durable beralasan tanpa flip
status/kredit; signature salah 403 tanpa alokasi. (4) **Retry
transaksi utuh** maks 3x errno 1213/1205/1020 di callback kedua
billing + `qris_apply_payment` deV2.

Harness handler nyata: **warganet 34/0, deV2 23/0, lock-wait
1205 deV2 1/0 → total 58 PASS / 0 FAIL** (EXPIRED eligible
settle tepat sekali + duplikat idempoten + klaim spent;
EXPIRED `expired_at` hilang/retired/CANCEL karantina; signature
salah 403; nominal kurang/lebih jauh, currency/merchant salah
karantina lalu callback benar settle sekali; referensi sama
tagihan beda ditolak; ambigu karantina; callback commit sebelum
cek QRIS dan sesudah log matched B sama-sama tepat satu kredit
A; lomba konkuren callback A vs QRIS B 12 putaran warganet /
8 deV2 tepat satu; topup konkuren tepat satu, dua topup sah
berbeda keduanya kredit; manual-claim vs callback karantina;
injeksi deadlock 6 putaran per billing pesaing rollback 1213,
callback tepat satu; lock-wait 1205 mentah teramati dan
settlement deV2 retry settle tepat sekali 2304 ms; callback
sah berbeda sesudah klaim >600 detik settle). Diulang pekerja
E atas kandidat final: warganet 34/0, deV2 23/0. NOT RUN:
1205 handler HTTP warganet, topup deV2 (tidak ada writer
hidup), manual handler HTTP session/CSRF (writer klaim manual
nyata yang diuji). Residual provenance: outbox deV2 callback
source `manual` + payload `channel=callback-<provider>`.

## 3) D36 exhaustion / merchant-key / backfill / cleanup — FAIL jujur merchant-key

**Exhaustion**: tombstone permanen tanpa TTL; kapasitas per
base warganet 140–141 nominal (modulo 059–199), deV2 799–800
(≥200). Base populer warganet habis sesudah ±141 pensiun
EXPIRED seumur hidup sistem. Model + ambang alert usulan
(INFO ≥50%/≤180 hari, WARN ≥70%/≤90, HIGH ≥85%/≤30, CRITICAL
≥95%/≤7/sisa ≤max(5,5%)) selftest **14/0**; keadaan staging
akhir base teratas 100000 terblokir warganet 16,31%, deV2
5,13%, alert OK. Relief sah hanya base/fee baru, pelebaran
modulo disjoint, atau pelepasan berbukti identitas lebih kuat
— keputusan owner; aktivasi pengiriman alert juga owner.

**Merchant-key: harness 20 PASS / 5 FAIL per billing, sepuluh
FAIL gap yang sama.** `merchant_key=trim(nama_mitra/router)`
dipotong 191, kosong→`default`, dibaca dari baris invoice saat
ini: FAIL truncasi (dua merchant beda sesudah char 191 kunci
sama), FAIL case (kolasi case-insensitive berbagi konfigurasi),
FAIL `default` literal tak terbedakan dari kosong, FAIL rename
menghidupkan (EXPIRED 10 hari retensi 7 tidak eligible, rename
ke kosong/default 30 eligible lagi; jalur UPDATE `nama_mitra`
nyata ada), FAIL rename memensiunkan prematur (retensi 90→7).
Perbaikan belum dikerjakan: snapshot `merchant_key` immutable
pada alokasi/transisi EXPIRED + tolak >191/`default` + kanonik
case + eligibilitas membaca snapshot. Interim: jangan aktifkan
retensi per merchant yang bisa di-rename, pakai `default` saja.

Config-vs-apply+sweep konkuren 4/4 PASS per billing (retire
menang, nol kredit ganda, nol PAID+tombstone); config-vs-
allocate **NOT RUN** (sweep global alokator akan me-retire
baris nonfixture pekerja paralel); tombstone atomik sebelum
reuse PASS; timestamp hilang fail-closed PASS. Penulis EXPIRED
terdaftar grep webroot: penulis hidup kini menulis
`expired_at` UTC kedua billing; residual penulis mati
`tripay/lib`+`example`, `dQuery()` tanpa pemanggil, insert
topup/mitra status dari POST tanpa allowlist — wajib
dihapus/divalidasi sebelum port.

**Backfill**: `expired_at` lama yang sah dibackfill = 0 kedua
billing (tidak ada bukti transisi otoritatif; `updated_at`
bukan bukti). Klasifikasi klaim per-event audit56: deV2
70/70 bersih; warganet 4 tabrakan identitas tak terbedakan
dengan kredit ganda tercatat (fixture `999999005`, log
2946→2947, 2948→2949, 3049→3050, 3052→3053, dua target PAID +
dua ledger, klaim hanya pemenang pertama) — jangan backfill
klaim kedua, jangan hapus ledger diam-diam, rekonsiliasi
operator berbukti independen; port produksi wajib preflight
klasifikasi ini dan berhenti pada tabrakan, tanpa INSERT
IGNORE.

**Cleanup/provenance**: alat manifest digest namespace
teruji (purge hanya entri manifest berdigest cocok, satu
transaksi; klaim durable selamat sesudah sumber fixture
di-purge dan event sama tetap karantina; tamper/backfill/log
918 REFUSED). **Provenance purge orphan 109/49 audit56: FAIL,
tidak terpulihkan** — hanya baris log hitungan + skrip
berpredikat log+target hilang yang tersisa, tidak terbukti per
baris ke-158 klaim itu fixture. Regresi audit57 tidak
menjalankan purge itu lagi.

## 4) Fenced rollback + start_by + Tripay staging

**Fenced rollback**: tabel singleton `paylist_writer_fence` +
trigger BEFORE UPDATE invoice (transisi `→PAID`, ubah
`kode_unik`) dan BEFORE DELETE klaim per-event/tombstone/
legacy. Fence dinaikkan `min_writer_version>=2` sebelum berkas
lama dipasang; writer lama (tidak pernah menyetel
`@paylist_writer_version`, grep `.bak` audit56 0) ditolak DB
`SIGNAL 45000 FENCED-ROLLBACK` walau berkasnya terpasang;
pemulihan tulisan hanya forward fix generasi ≥ fence;
menurunkan fence keputusan operator tercatat; rollback DB
menghapus klaim/tombstone dilarang. Uji fixture: **warganet
13/0, deV2 13/0** (writer lama ditolak PAID/kode/DELETE
klaim/DELETE tombstone, state utuh; writer generasi 2 lolos).
Sesudah uji fence dikembalikan `min=1, epoch=1`, trigger tetap
terpasang tidak aktif. Batasan jujur: writer lama diuji pada
predikat SQL persisnya, bukan berkas apply lama utuh; trigger
tidak menjaga setiap INSERT pemasukan/manual. **Aktivasi
steady-state min=2 NOT RUN** — menunggu inventaris writer
lengkap (manual finance, checkout lain, cron) agar writer sah
belum generasi 2 tidak tertolak mendadak.

**start_by**: default 20 detik diukur tanpa override harness
di laptopgrt2: idle 2/2 anak mulai 3 detik, beban bebas 2/2
3–4 detik, beban terisolasi terkontaminasi pekerja bersamaan
2/2 5–6 detik — lolos 6/6 beban sintetis ini, tetapi audit56
membuktikan 39 detik saat build webapp Hermes (RSS ±1,1 GB,
load 8,14), jadi default **belum terbukti cukup** untuk beban
terburuk nyata. Rancangan belum diterapkan: isolasi beban
systemd menyisakan ≥1 CPU, deadline dari latensi antrean
terukur dibatasi atas (usulan cap 45 detik) dicatat per
generation, tanpa overlap, auto clear-verify hanya bila ack
absen + job exited + anak-tidak-dimulai terbukti selain itu
operator + alert wajib. Penerapan mengubah run-lib/cron
bersama: keputusan owner/auditor.

**Tripay staging**: tidak dirotasi, produksi tidak diinspeksi,
nilai kunci tidak dicatat. Diterapkan staging: `callback.php`
warganet tidak lagi meneruskan kunci sebagai argumen
konstruktor, galat teredaksi, `display_errors=0 log_errors=1`
kedua staging terverifikasi web. Rencana rotasi tertulis
menunggu otorisasi owner (nilai lama dianggap terekspos ke
output alat audit54; kesamaan kunci staging/produksi dinilai
owner dari sisi provider).

**Containment produksi** (`audit57-containment.md`, rencana
saja, nol akses produksi): opsi **A** matikan rematch otomatis
event `logged`/loser lama di luar jendela segar owner (usulan
≤72 jam) + kandidat lahir sebelum event; opsi **B** karantina
semua rematch, pelepasan manual berbukti per event; opsi **C**
port P0 penuh (penyelesaian, bukan containment). Rekomendasi
urutan: B bila beban operator sanggup, A bila tidak dengan
residual jendela segar diterima tertulis; C sesudah
containment; sampai ter-deploy jangan rematch massal log lama,
periksa manual event `logged` cocok tagihan lebih baru.

## 5) Regresi kanonis + freeze segar

Run antara jujur: warganet run-1 mt 31/52, a41 42/20, a42
30/13 + 3 suite abort pin SHA lama — akar terbukti fixture
lama berkode langsung kena karantina temporal (lahir NOW()
detik sama/sesudah `notif_time` fixture, tanpa generasi).
Fixture diperbaiki sah (lahir + generasi `alloc`
2026-11-01 sebelum event fixture, cleanup generasi fixture,
pin SHA kandidat audit57), matcher/assertion tidak
dilonggarkan/diubah. deV2 run penuh pertama mt 95/5
(requeue/backoff fake-MT, penyebab belum tuntas) + a42 fatal
bug patch harness pekerja E; rerun bersih dua suite itu
100/0 + 11/0, dinyatakan terbuka. Purge orphan audit56 tidak
dijalankan lagi (provenance).

Final: **warganet 639 PASS / 0 FAIL** (179+97+132+82+62+43+44),
**deV2 503 PASS / 0 FAIL** (170+108+100+70+11+44), per-row
nonfixture identik, smoke root 302/notify GET 405/fence web
403, flush langsung `FENCE-REFUSED`, harness ulang P0 34/0×2 +
callback 34/0+23/0. Freeze segar 22:18 WIB: manifest hash
berkas kandidat kedua billing + skema/indeks baru (generasi
alokasi, callback allocations, writer fence min=1 epoch=1,
klaim per-event, tombstone, retention config, 4 trigger fence
per billing) + 918/919/920 identik — rincian persis di
`audit57-regresi.md`.

## NOT RUN / residual

- Alokator alloc-lahir + config-vs-allocate (deny-list basi),
  1205 HTTP warganet, topup deV2, manual HTTP session/CSRF,
  aktivasi fence min=2, apply lama utuh sebagai writer,
  isolasi/deadline/auto-recovery run-lib, rotasi Tripay,
  E2E terautentikasi, HTTP notify ber-secret, D17
  response-loss: **NOT RUN**. Penyebab mt deV2 run-1 belum
  tuntas. D19 owner. B14/CAPTURE tetap false.
- Merchant-key FAIL 5/5 per billing, exhaustion base populer,
  4 tabrakan backfill warganet, provenance 109/49 FAIL,
  penulis EXPIRED residual, `notif_time` kosong/salah,
  beban operator karantina temporal/callback: residual di §1–4.
- Merge/pilot/capture/deploy produksi/replay/kirim live:
  tidak diotorisasi, tidak dilakukan.

## Residual keputusan owner (diminta)

1. **Containment produksi opsi A/B/C**: pilih A atau B per
   billing (jendela segar A) + otorisasi eksekusi per billing,
   jadwalkan C port P0 penuh sesudahnya, atau nyatakan risiko
   retarget diterima tertulis tanpa containment.
2. **Merchant-key immutable**: snapshot + kanonikalisasi
   sebelum retensi per merchant diaktifkan di mana pun;
   interim `default` saja.
3. **Aktivasi fence min=2**: inventaris writer lengkap dulu,
   lalu keputusan aktivasi steady-state per billing.
4. **Rotasi kunci Tripay staging**: otorisasi rotasi + nilai
   lama dianggap terekspos; kesamaan dengan produksi dinilai
   owner dari provider, rotasi produksi jendela terpisah.
5. **Cap `start_by`**: isolasi beban + deadline terukur cap
   usulan 45 detik + auto-recovery terbatas, atau terima
   default 20 detik dengan risiko late-start beban terburuk.
6. **Provenance 109/49**: terima FAIL tidak terpulihkan;
   cleanup berikutnya wajib manifest digest; sisa fixture
   audit56 dibersihkan koordinator lewat manifest bila mau.
7. Exhaustion: aktivasi alert ambang + kebijakan relief
   jangka panjang (modulo/identitas); 4 tabrakan backfill:
   rekonsiliasi operator; sinkronisasi deny-list agar
   alokator/config-vs-allocate bisa diuji; penulis EXPIRED
   residual dihapus/divalidasi sebelum port.

## Permintaan re-audit

Mohon **re-audit independen terarah** atas bundle ini: P0
temporal + generasi alokasi (termasuk alloc-lahir NOT RUN dan
kesiapan port/containment A/B/C); race callback lintas
tagihan + kebijakan EXPIRED 58/0 (termasuk 1205 warganet NOT
RUN); D36 exhaustion + merchant-key 20/5 per billing +
backfill tabrakan + provenance 109/49 FAIL; fenced rollback
13/0×2 + aktivasi min=2 + start_by terukur; regresi 639/0 +
503/0 dan klasifikasi run antara pekerja E. Status tetap
**PARTIAL / RELEASE HOLD** sampai re-audit dan keputusan owner
di atas; bundle ini **bukan** izin merge, pilot, capture, atau
deploy produksi.
