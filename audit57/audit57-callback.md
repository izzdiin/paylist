# Audit57 Pekerja B — race callback lintas tagihan + kebijakan callback EXPIRED

Tanggal: 14 Desember 2026, sekitar 21.17–21.46 WIB.
Lingkup: **staging saja** — deV2 di stbjkt `:4600`, warganet di laptopgrt2 `:3110`.
Status: **PARTIAL / RELEASE HOLD**. Tidak ada merge, deploy produksi, pilot,
capture, replay, atau kirim live yang dilakukan/diotorisasi. Tanpa secret di
bukti ini. Tidak dipublish/diposting.

Acuan: audit PR #8 `7699301415`, bukti audit56 P0/P1.

## Hasil uji handler nyata

| Harness | Hasil persis |
|---|---|
| Warganet (Midtrans handler asli + stub SDK verifikasi signature; Tripay HTTP asli lokal container; QRIS matcher/apply asli) | **34 PASS, 0 FAIL** |
| deV2 (Tripay + Midtrans HTTP asli lokal container; QRIS matcher/apply asli) | **23 PASS, 0 FAIL** |
| deV2 injeksi lock-wait 1205 (sesi timeout 1 dtk, bukan global) | **1 PASS, 0 FAIL** |
| **Total** | **58 PASS, 0 FAIL** |

Log mentah tersimpan di
`~/workspace/pl28d-work/mvp-p1/audit57-callback-work/logs/`
(`harness-wg7.log`, `harness-dev2c.log`, `lockwait-dev2.log`, `final-wg.log`,
`final-dev2.log`). Harness: `a57-harness-wg.php`, `a57-harness-dev2.php`,
`a57-lockwait-dev2.php` di direktori kerja yang sama. Fixture prefix `A57`,
cleanup total; sisa fixture terverifikasi 0 di kedua billing. Antrean lama
tidak berubah (warganet effect 0→0, alert 38→38; deV2 effect 0→0, alert
0→0). Baris 918/919/920 di kedua billing tetap `logged`,
`applied_at=NULL`, `amount=NULL` sebelum dan sesudah.

Catatan kejujuran run: run awal harness sempat FAIL/fatal karena fixture
(kolom mitra kosong, bukti generasi temporal pekerja paralel belum
ditanam di fixture, nominal tabrakan fixture pekerja paralel, zona waktu
`notif_time` deV2). Itu diperbaiki di harness, bukan dengan melemahkan
assertion; hitungan di atas adalah run bersih terakhir per billing.

## Keadaan sebelum

- Warganet: callback Midtrans/Tripay mengunci payment → pelanggan/mitra
  (urutan terbalik dari QRIS apply/manual), tidak menanam klaim spent,
  tidak punya retry internal, dan klaim status memakai `status <> 'PAID'`
  luas — settlement atas EXPIRED/CANCEL/DENY/FAILED/REFUND diterima.
  Audit56 membuktikan callback EXPIRED kedua provider memberi kredit.
  Tripay topup tidak menulis `pemasukan_hotspot`; transisi EXPIRED Tripay
  tidak menulis `expired_at` UTC.
- deV2: tidak ada handler callback hidup. `payment/Tripay.php` warisan
  menulis tabel `trx` di database `bs` yang tidak ada, signature
  dibandingkan longgar, tanpa kredit dan tanpa klaim spent. Tidak ada
  status-handler Midtrans. QRIS apply belum punya retry transaksi utuh
  untuk deadlock. Tidak ada writer topup saldo hidup (mitra kosong,
  tidak ada `TopUp-Saldo`).

## Desain perbaikan

### Binding alokasi durable

Tabel baru per billing, dibuat migrasi idempoten sebelum kode aktif
(hasil awal `rows=0` di kedua staging):

- Warganet: `paylist_callback_allocations`
- deV2: `qris_callback_allocations`

PK `(account, provider, provider_ref_hash)`; menyimpan referensi provider,
target, pelanggan, dasar, nominal harapan, nominal terbayar, mata uang,
state `settled`/`quarantined`, alasan, timestamps. Referensi pertama
terikat immutable ke target/pelanggan/dasar/mata uang; referensi sama
menunjuk tagihan lain = konflik/karantina tanpa kredit; duplikat settled
persis = idempoten; karantina tanpa target boleh terikat kemudian saat
target terbukti; karantina → settled hanya lewat settlement terverifikasi;
tabel hilang = fail-closed.

Resolusi referensi tidak menebak baris terbaru: warganet `idtrx` ganda
dengan ikatan berbeda tanpa alokasi = karantina ambigu, dengan alokasi
durable = target immutable itu; deV2 referensi ambigu/tidak ditemukan =
karantina.

### Serialisasi nominal bersama

Nominal yang dikunci/diklaim untuk setiap callback: dasar tagihan,
nominal harapan `dasar + ceil(0,7% dasar) + kode_unik` bila berkode, dan
nominal terbayar provider — karena notifikasi QRIS atas uang yang sama
dapat muncul sebesar salah satu nominal tersebut.

- Warganet: callback mengunci `paylist_spent_amount_locks` menaik untuk
  semua nominal, lalu pelanggan/mitra, lalu payment — urutan sama dengan
  QRIS apply/manual. Menanam klaim spent
  `callback-ledger:<provider>:<paymentId>` per nominal dalam transaksi
  settlement. Klaim jalur lain berumur <600 detik milik payment lain =
  karantina dugaan uang sama; klaim lama tidak menahan pembayaran
  berulang sah. QRIS berikutnya tertahan klaim spent callback.
- deV2: urutan proforma → klaim spent → pelanggan, sama dengan QRIS
  apply/manual. Menanam klaim `qris_spent_claims` kind `callback-ledger`
  untuk dasar/harapan/terbayar; insert PK yang sama menyerikan lomba
  dengan QRIS/manual. Klaim jalur lain <600 detik milik proforma lain =
  karantina; klaim lama tidak menahan callback sah berbeda.

Pembayaran sah berbeda tidak dicampur dengan satu event: identitas
alokasi per provider+referensi, dan callback sah berbeda sesudah klaim
lama (>600 detik) terbukti settle di kedua billing (S13 warganet, S12
deV2). Dua topup sah berbeda konkuren warganet keduanya kredit (S10b).

### Kebijakan EXPIRED dan validasi callback

Settlement diterima hanya bila semua terpenuhi:

- signature valid (Tripay HMAC `hash_equals`; Midtrans sha512 eksplisit);
- dana provider terkonfirmasi: Midtrans `settlement` atau `capture` +
  `fraud_status=accept`; Tripay `PAID`;
- target immutable terbukti lewat resolusi + binding alokasi;
- nominal terbayar ada, tidak kurang dari dasar, tidak lebih dari nominal
  harapan/dasar + 10.000;
- mata uang IDR bila dinyatakan; merchant ID/code cocok bila dinyatakan;
- state eligible: `UNPAID`/`PENDING`, atau `EXPIRED` eligible retensi
  D36 (berkode, `expired_at` UTC valid, belum retired, dalam retensi).

Selain itu: karantina manual durable dengan alasan, tanpa flip status,
tanpa kredit — bukan lagi `status <> 'PAID'` luas (grep akhir: predicate
itu hanya tersisa di komentar penjelasan). Signature salah ditolak 403
tanpa alokasi, karena pengirim tidak terautentikasi. Tagihan sudah
PAID/ledger sudah ada = tanpa kredit kedua. Callback benar sesudah
karantina nominal/merchant/currency dapat settle tepat sekali.

### Retry deadlock / lock-wait

Callback warganet Midtrans/Tripay, settlement callback deV2 bersama, dan
`qris_apply_payment` deV2 (wrapper baru, fungsi lama menjadi
`qris_apply_payment_once`) retry transaksi utuh maks 3x untuk errno
1213/1205/1020. QRIS apply/manual warganet dan manual deV2 sudah punya
retry sebelumnya.

Bukti runtime: injeksi pesaing urutan kunci terbalik 6 putaran per
billing — pesaing rollback errno 1213, callback tepat satu kredit
(S12 warganet, S11 deV2). Lock-wait 1205 teramati mentah
(`errno_mentah=1205`) dan settlement deV2 dengan timeout sesi 1 dtk +
pesaing memegang kunci proforma 2,5 dtk settle tepat sekali sesudah
retry (elapsed 2304 ms). 1205 pada handler HTTP warganet **NOT RUN**
(timeout sesi tidak dapat diset dari luar handler; jalur retry errno yang
sama dengan deV2).

## Skenario teruji per billing

Warganet 34 PASS mencakup: EXPIRED eligible Midtrans settle tepat sekali
+ duplikat idempoten + klaim spent dasar/harapan tertanam; EXPIRED
`expired_at` hilang Tripay karantina + ulangan nol kredit; EXPIRED
retired dan CANCEL karantina; signature salah Midtrans/Tripay tanpa
kredit/alokasi; nominal kurang, nominal lebih jauh, mata uang USD,
merchant salah karantina lalu callback benar settle sekali; referensi
sama tagihan beda ditolak (B nol kredit); `idtrx` ganda ambigu karantina
nol kredit keduanya; callback commit sebelum cek QRIS (B karantina nol
kredit, via klaim spent); callback commit sesudah log matched B (apply B
tertahan klaim spent, tepat satu kredit A); lomba konkuren callback A vs
QRIS apply B 12 putaran tepat satu kredit; topup konkuren callback vs
QRIS tepat satu kredit saldo; dua topup sah berbeda konkuren keduanya
kredit; manual-claim writer memegang kunci nominal (callback menunggu
±1,2 dtk lalu karantina klaim baru); injeksi deadlock 6 putaran; callback
sah berbeda sesudah klaim dibackdate 601 detik settle; antrean/918-920
utuh; fixture bersih.

deV2 23 PASS mencakup: EXPIRED eligible Tripay dan Midtrans masing-masing
settle tepat sekali + duplikat; EXPIRED `expired_at` hilang, retired,
CANCEL karantina; signature salah kedua provider 403 tanpa
kredit/alokasi; nominal kurang/lebih jauh, currency salah, merchant
salah karantina lalu callback benar settle sekali; referensi tidak
ditemukan dan ambigu karantina nol kredit; callback commit sebelum cek
QRIS (B nol kredit); callback sesudah log matched B (apply B tertahan
klaim spent, tepat satu kredit A); lomba konkuren callback A vs QRIS
apply B 8 putaran tepat satu kredit; manual-claim writer vs callback
karantina; injeksi deadlock 6 putaran; callback sah berbeda sesudah klaim
lama settle; antrean/918-920 utuh; fixture bersih.

Inventaris writer akhir: QRIS notify/matcher/apply, callback
Midtrans/Tripay, manual, dan topup warganet semuanya berada di bawah
serialisasi nominal/binding yang sama. Topup deV2: tidak ada writer
hidup — **NOT RUN / tidak ada jalur**, tidak dikarang.

## Berkas berubah, backup, hash

Semua berkas ter-deploy mode 644, `php -l` bersih di container. Patch
di-rebase di atas perubahan pekerja paralel audit57 (fenced-rollback,
temporal); deploy memakai assert hash sebelum/sesudah agar tidak
menimpa pekerjaan lain. Satu deploy deV2 sempat abort karena hash
berubah oleh pekerja temporal — tidak ada penimpaan.

### Warganet (laptopgrt2, container `warganet-staging`)

Backup luar webroot:
`/usr/local/app/app-warganet-staging/backup-audit57-callback-20261214/payment/`
(`Tripay.php.bak`, `status-handler.php.bak`).

| Berkas | SHA-256 sebelum | SHA-256 sesudah |
|---|---|---|
| `paylist/callback_alloc.php` (baru) | — | `259247c3a10ad81eba85e7546ea2f3cee8867a209de581c0071cb1f7700aea0f` |
| `payment/Tripay.php` | `b17c6e3e5c93298c6f10a1c50e48d9fd0e87f1ef2534f401694a808127319289` | `51eaf7970de95882c7dd792be92ca574f40c23735cab010eea6946155876ef01` |
| `payment/status-handler.php` | `6fe6fcbaddba3eb9602671a2e66f923ce20bb65cca17b116eeff73113703e860` | `6bc24cac64182de6cbdf199e6d561940c7f3bf2ad4d5013c85d961c7328a1038` |
| `payment/callback.php` (pekerja paralel, dipertahankan) | `5e872589e248771f451179d8be93ea5f1417d968d758d5e946742bf98b2465d4` | sama |

Perubahan: helper `paylist/callback_alloc.php` (nominal, eligibility,
kunci nominal, tanam klaim, binding alokasi, karantina, resolusi
`idtrx` ganda); kedua handler memverifikasi signature/merchant/currency/
nominal, urutan kunci nominal → pelanggan/mitra → payment, binding +
klaim spent, eligibility D36, klaim status
`IN ('UNPAID','PENDING','EXPIRED')`, retry 1213/1205/1020. Tripay:
`merchantCode` dibaca DB, transisi EXPIRED menulis
`expired_at=UTC_TIMESTAMP()`, topup menulis `pemasukan_hotspot`,
signature salah HTTP 403.

### deV2 (stbjkt, container `deV2`)

Backup luar webroot:
`/usr/local/app/deV2/backup-audit57-callback-20261214/`
(`payment/Tripay.php.bak`, `payment/callback.php.bak`,
`bayarQR/qris_apply.php.bak`).

| Berkas | SHA-256 sebelum | SHA-256 sesudah |
|---|---|---|
| `bayarQR/callback_alloc.php` (baru) | — | `13f3341844a8079b763f0a95e94d3ae4673b7b7deecd15fa0bcf272b77fe2592` |
| `payment/Tripay.php` | `2a828acb68a43a715f8477603b28a950f836fa5a66cf9c122927cd1a86b12317` | `dd6dae6463d542afcf1da6865832a4443ec7cd4835de0243e24eabe7b08dbf21` |
| `payment/callback.php` | `26e369214d2ded27d1f1b4c256cc1a7ac98bc8dd4aa21937fccd21bac2311332` | `7a5b2dfb983e6af2dab5625434a765971471323a2c3308c30d48f0e0c083ce50` |
| `payment/status-handler.php` (baru) | — | `c0d7c5a1c934efd50c47ef7cd2f4fcb7a04e40fba630b7262b74a992011fe319` |
| `bayarQR/qris_apply.php` | `85335184c2a8ff26d3fbcba7a64162615767c87fb5bdddf14872928bfa33a062` | `115790f95e6512ca2ccde4f609f98276969b7575b03568a52766a23ec73809a2` |

Perubahan: `bayarQR/callback_alloc.php` settlement bersama
Tripay/Midtrans (resolusi tepat satu proforma, binding, klaim spent,
eligibility D36, kredit PAID + pemasukan `INV-...` + masa/jatuhTempo +
poin, transisi non-PAID hanya UNPAID/PENDING → EXPIRED/CANCEL);
`payment/Tripay.php` ditulis ulang (HMAC `hash_equals`, kunci dari DB);
`payment/callback.php` tidak meneruskan kunci sebagai argumen;
`payment/status-handler.php` baru (JSON Midtrans, signature sha512
eksplisit); `bayarQR/qris_apply.php` wrapper retry deadlock.

Smoke akhir kedua staging: root `302`, notify GET `405`, signature salah
callback `403`.

## Residual / NOT RUN

- Status tetap **PARTIAL / RELEASE HOLD**; produksi tidak disentuh.
  Handler Midtrans deV2 adalah writer staging baru; port produksi tetap
  butuh otorisasi terpisah.
- Lock-wait 1205 handler HTTP warganet NOT RUN (terbukti di settlement
  deV2 + errno mentah; jalur retry sama).
- Topup deV2 tidak ada writer hidup: NOT RUN.
- Manual handler HTTP dengan session/CSRF tidak dijalankan; yang diuji
  manual-claim writer nyata memegang klaim/kunci nominal melawan
  callback di kedua billing.
- Regresi kanonis penuh tidak dijalankan oleh Pekerja B.
- Klaim spent callback atas dasar/gross dapat membuat QRIS sah berikutnya
  bernominal sama masuk karantina operator — fail-closed yang disadari,
  sejalan kebijakan klaim nominal existing.
- Nominal terbayar di atas harapan+10.000 dikarantina; biaya kanal
  sangat besar perlu tinjauan operator. EXPIRED tanpa kode dikarantina
  walau provider-confirmed, mengikuti eligibility D36.
- Outbox deV2 callback memakai source `manual` (source `callback` belum
  diizinkan worker) dengan payload `channel=callback-<provider>` dan
  `log_id=proforma.id` — residual provenance.
