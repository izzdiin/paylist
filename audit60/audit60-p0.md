# Audit60 Pekerja A — P0 Midtrans otoritatif + EXPIRED + containment B preflight (staging saja)

**Status: PARTIAL / RELEASE HOLD.** Tanpa produksi, tanpa merge,
tanpa pilot/capture/replay/live, Tripay deferred D30 (berkas Tripay
tidak diubah). Acuan: `review-7719329178.txt` (audit independen
audit59) dan `review-7719960275.txt` (keputusan owner: containment
B preflight disetujui, eksekusi produksi terpisah; Midtrans sandbox
+ otoritatif wajib + durable retry/fail-closed + egress terbatas;
EXPIRED dana terverifikasi + binding immutable + tepat sekali,
ambigu karantina; bukan izin port produksi). Lingkungan: deV2
stbjkt container `deV2` :4600; warganet staging laptopgrt2 container
`warganet-staging` :3110. Log 918/919/920 lestari di kedua billing
awal dan akhir (`logged`, `amount=NULL`, `applied_at=NULL`).

## 1. Midtrans otoritatif wajib semua transisi finansial

Keadaan audit59 yang ditutup: env UNSET masih mengizinkan
settlement bertumpu inti bertanda tangan. Sekarang, kedua billing:

1. **Wajib untuk semua transisi finansial** — settlement,
   capture (accept/challenge/deny), pending, expire, cancel, deny.
   Handler memverifikasi signature callback, kecocokan
   `status_code` bertanda tangan dengan kelas status, lalu fetch
   Status API terautentikasi **tanpa lock DB/transaksi terbuka**
   (terbukti harness K3: `SELECT ... FOR UPDATE NOWAIT` lolos saat
   fetch mock 3 detik berjalan). Refund/partial_refund/status tak
   dikenal: karantina manual durable, tanpa transisi (sebelumnya
   warganet bisa menulis status `Unknown`).
2. **Env UNSET/invalid tidak boleh settle/transisi.** Konfigurasi
   aman di env container di luar webroot (diisi owner, tidak lewat
   chat/log, secret tidak ditampilkan di bukti ini):
   - `PAYLIST_MIDTRANS_ENV=sandbox|production` wajib eksplisit.
   - `PAYLIST_MIDTRANS_SERVER_KEY` opsional; kosong = serverKey DB.
     Diisi dan beda dari serverKey callback/checkout = ditolak
     (merchant/environment tidak sama), kecuali mode uji mock.
   - `PAYLIST_MIDTRANS_STATUS_API_BASE` opsional; diisi wajib
     persis basis resmi environment itu.
   - Kelas kunci diperiksa terhadap environment (`SB-Mid-server-`
     sandbox, `Mid-server-` production); kunci production di env
     sandbox ditolak sebelum fetch.
   - `PAYLIST_MIDTRANS_TEST_MODE=1` + basis `http://127.0.0.1:port`
     adalah satu-satunya jalan mock loopback, hanya env sandbox.
     Loopback tanpa mode uji, mode uji di production, dan basis di
     luar allowlist semua ditolak (harness U1–U6 kedua billing).
3. **Egress allowlist host resmi persis**:
   `https://api.sandbox.midtrans.com` atau
   `https://api.midtrans.com` menurut environment. TLS peer +
   hostname verify eksplisit (`VERIFYPEER=true`, `VERIFYHOST=2`),
   tanpa redirect (`FOLLOWLOCATION=false`, `MAXREDIRS=0`),
   `CURLOPT_PROXY=''` (tidak ada proxy leak), protokol dibatasi
   https (http hanya mock mode uji), order_id `rawurlencode`
   (terbukti URI mock `/v2/A60%2FREF%201/status`), timeout
   connect 3 / total 8 detik.
4. **Konsistensi merchant/environment checkout=callback=status.**
   `Config::$isProduction` dan URL snap.js di `bayar.php`,
   `member/payment.php` (deV2) dan `payment/checkout.php`
   (warganet) kini dari `PAYLIST_MIDTRANS_ENV` yang sama (unit
   terverifikasi: sandbox → `isProduction=false` +
   `app.sandbox.midtrans.com`, production/UNSET → production).
   Handler warganet tidak lagi memakai SDK `Notification` (yang
   memanggil `api.midtrans.com` sendiri dengan `isProduction`
   hardcode): payload mentah dibaca, signature diverifikasi
   eksplisit, satu-satunya egress adalah fetch otoritatif di atas.
   Residual jujur: env UNSET checkout masih membuat token
   production (perilaku lama dipertahankan agar staging tidak
   mati), tetapi settlement/transisinya fail-closed
   retry/karantina sampai owner mengonfigurasi environment.
5. **Validasi respons otoritatif** tanpa mengarang field wajib:
   wajib cocok persis `order_id`, `gross_amount` desimal persis
   (perbandingan sen integer, beda 0,01 = mismatch),
   `transaction_status` = klaim callback, `status_code` =
   status_code bertanda tangan callback, `fraud_status` persis
   bila salah satu pihak menyatakannya. `currency`, `merchant_id`,
   `payment_type`, `transaction_id`, `signature_key` tidak
   diwajibkan hadir (skema sandbox nyata belum terverifikasi),
   tetapi bila hadir wajib cocok/valid. `settlement_time` dan
   `transaction_time` dibedakan: bypass klaim spent lintas kanal
   hanya `settlement_time` otoritatif sesudah klaim dibuat;
   `transaction_time` lebih lambat saja bukan bukti uang berbeda
   (harness H11 karantina, H12 settle).
6. **Duplicate/changed reference.** `transaction_id` otoritatif
   terikat immutable ke alokasi checkout (kolom baru
   `authoritative_txn_id`, migrasi staging idempoten; callback
   tidak menciptakan binding). Referensi sama dengan
   transaction_id berubah = karantina; referensi berubah tanpa
   binding checkout = karantina; duplikat timestamp lebih lambat
   = tanpa kredit kedua. Race duplikat konkuren pada binding
   transaction_id membaca ulang sebelum menyatakan conflict.
7. **Durable retry + karantina.** Tabel baru
   `qris_callback_retry_queue` / `paylist_callback_retry_queue`
   (payload tanpa signature_key/secret; signature callback sudah
   diverifikasi sebelum enqueue; worker memverifikasi ulang
   otoritatif). API timeout/429/5xx/redirect/env UNSET =
   karantina terlihat + retry `pending` backoff eksponensial
   (basis `PAYLIST_CB_RETRY_BACKOFF_BASE_SEC`, default 60, maks
   3600), maks 12 percobaan lalu `quarantined`. Mismatch
   otoritatif = karantina manual tanpa retry otomatis. Worker CLI
   baru `bayarQR/cb_retry_worker.php` / `paylist/cb_retry_worker.php`
   (web = 403): attempts dinaikkan dan commit sebelum network
   call, jadi crash sesudah fetch sebelum commit dan crash
   sesudah commit settlement sebelum retry `done` sama-sama aman
   (harness H2/H3/H5 kedua billing: tepat satu kredit). Worker
   belum dijadwalkan cron — penjadwalan staging keputusan owner
   terpisah; tanpa worker, retry tetap durable terlihat dan
   provider redelivery juga memproses ulang.
8. **Pertahanan berlapis:** `qris_cb_settle` deV2 menolak
   settlement Midtrans tanpa `authoritative_verified` berapa pun
   bersihnya inti bertanda tangan. Jalur Tripay tidak diubah.

### Keadaan konfigurasi sandbox nyata: NOT RUN

Probe tanpa menampilkan secret: kedua staging
`PAYLIST_MIDTRANS_ENV` UNSET, basis/kunci status UNSET, tidak ada
env `PAYLIST_*MIDTRANS*` di container, baris `midtrans` DB ada
dengan merchant terisi dan serverKey/clientKey berkelas
**production-prefix**. Key sandbox owner **belum terkonfigurasi**,
jadi skema respons sandbox nyata (field signature/currency/
merchant/transaction_id) **NOT RUN** dan bukti mock loopback ini
bukan bukti API sandbox. Jalur konfigurasi untuk owner (staging):
set di env container di luar webroot
`PAYLIST_MIDTRANS_ENV=sandbox`, ganti baris `midtrans` staging ke
merchant sandbox yang sama (serverKey/clientKey/idMerchant
sandbox), egress container hanya ke `api.sandbox.midtrans.com`,
lalu uji satu transaksi sandbox end-to-end (checkout Snap
sandbox → callback → status) dan catat skema respons apa adanya
sebelum field apa pun dijadikan wajib. Sampai itu dilakukan,
staging saat ini fail-closed: callback Midtrans masuk
retry/karantina, nol settlement otomatis. Itu disengaja.

## 2. Kebijakan EXPIRED staging

Settlement atas invoice EXPIRED diterima hanya bila semua ini
terbukti, selain itu karantina manual durable:

- dana terverifikasi provider lewat status otoritatif (§1);
- binding checkout immutable invoice/account/amount/currency
  persis (binding amount beda = karantina, harness E3);
- state eligible: UNPAID/PENDING, atau EXPIRED berkode dalam
  retensi D36 (snapshot merchant + deadline; EXPIRED tanpa
  snapshot/deadline = karantina, harness E2);
- tepat sekali: klaim atomik status + ledger + alokasi settled;
  duplikat tanpa kredit kedua (E1/E1b);
- ambigu (referensi menunjuk dua payment berbeda warganet, E4;
  binding provider/akun lain; transaction_id berubah) karantina,
  tidak menebak baris terbaru.

Transisi expire/cancel sendiri juga wajib otoritatif (§1). Di
deV2 transisi EXPIRED yang gagal karena snapshot/deadline D36
tidak terbukti kini menandai retry `quarantined` terlihat, bukan
`done` palsu.

## 3. Containment B — preflight kedua billing (produksi DILARANG)

Gate containment B **terpasang di staging, default OFF**
(`PAYLIST_CONTAINMENT_B=1` mengaktifkan). Titik gerbang tunggal di
`qris_rematch_log()` / `paylist_rematch_log()` — semua pemanggil
rematch staging terinventaris dan melewati titik ini:

| Jalur | deV2 | warganet | Perilaku gate ON |
|---|---|---|---|
| Duplikat notify | `notify.php` → `qris_duplicate_rematch()` → `qris_rematch_log()` | `notify.php` → `paylist_duplicate_notification()` → `paylist_rematch_log()` | karantina tercatat, nol kredit |
| Hook kode lahir | `qris_kode_birth_rematch()` → rematch_log | `paylist_kode_birth_rematch()` → rematch_log | karantina tercatat, nol kredit |
| Rematch operator | `qris_rematch.php` → rematch_log | `paylist_rematch.php` → rematch_log | karantina tercatat, nol kredit |
| Force-match berbukti | `qris_force_match()` | `paylist_force_match()` | tetap boleh, bukti independen + aktor (jalur pelepasan) |
| Notify event pertama | matcher `notify.php` | matcher `notify.php` | **tidak diubah** (residual di bawah) |
| Callback provider | status-handler §1 | status-handler §1 | tidak diubah B |
| Sweep/cron rematch | tidak ditemukan di staging terinventaris | tidak ditemukan | produksi wajib diverifikasi ulang saat eksekusi |

Perilaku gate ON terverifikasi harness C1/C1b/C2/C3 kedua billing:
log tetap `logged` belum diterapkan, `apply_note` mencatat
"containment B: rematch otomatis dikarantina (pemicu …)",
nol kredit; force-match berbukti settle tepat sekali; gate OFF
rematch normal settle.

**Residual first-delivery (wajib dinyatakan):** B tidak menutup
event yang pertama kali tiba sesudah tagihan B lahir (pengiriman
pertama tertunda/antrean offline lama). Event itu masuk jalur
notify pertama dan matcher memilih kandidat nominal unik saat
ini. Mitigasi interim perlu keputusan owner terpisah: daftar
periksa rekonsiliasi harian event matched yang waktu terimanya
jauh sesudah `notif_time`/lahir tagihan, jangan buat kode baru
bernominal sama dengan event `logged` lama yang belum diputuskan,
dan penutupan struktural hanya port P0 penuh (opsi C) sesudah uji
paritas. B adalah jembatan, bukan penyelesaian.

### Paket siap eksekusi produksi (menunggu otorisasi owner per billing)

Eksekusi produksi **tidak dilakukan dan tidak diotorisasi** oleh
dokumen ini. Paketnya, per billing berurutan satu selesai +
terverifikasi sebelum berikutnya:

1. Otorisasi owner eksplisit per billing menyebut opsi B +
   jendela eksekusi + SLA di bawah.
2. Preflight read-only produksi (termasuk dalam otorisasi):
   verifikasi berkas/fungsi rematch produksi sebenarnya (produksi
   berbeda dari staging), hash berkas, antrean `logged` awal,
   tidak ada run lain memakai berkas sama, inventaris sweep/cron.
3. Pasang gate yang sama persis di titik bersama rematch
   produksi; uji fixture staging patch yang sama hijau (harness
   C1–C3 di atas adalah buktinya untuk bentuk staging).
4. Backup `.bak` di luar webroot + catat hash sebelum/sesudah.
5. Aktifkan `PAYLIST_CONTAINMENT_B=1` di env container produksi
   dan **verifikasi `getenv` terbaca di SAPI web** (bukan hanya
   CLI) lewat fixture rematch terkendali sebelum menyatakan aktif;
   env yang tidak sampai ke web = gate tidak aktif, jangan klaim.
6. Deploy jam sepi: `php -l`, smoke root + notify + callback
   aman, pantau antrean karantina + alert 24 jam pertama.
7. Laporan per billing: hash, hitungan karantina awal, contoh
   catatan sebab tanpa data pelanggan, smoke persis.

**Rollback:** matikan env (`PAYLIST_CONTAINMENT_B` kosong) atau
kembalikan berkas `.bak` (hash diverifikasi); B tidak mengubah
skema. Rollback menghidupkan lagi risiko retarget R1/R2, jadi
hanya bila B terbukti memblokir pembayaran sah jalur utama
(notify pertama/callback), bukan hanya memperlambat rematch.
Event terkarantina selama B tidak hilang oleh rollback.

**SLA operator (usulan, perlu persetujuan owner):** antrean
karantina ditinjau minimal 1× per hari kerja; event sah dilepas
force-match berbukti independen (referensi provider/struk nominal
persis + waktu bayar masuk akal terhadap lahir tagihan +
identitas tagihan tujuan, dicatat sebelum settle) ≤ 1 hari kerja
sejak bukti lengkap; pelepasan per event, tidak massal, tepat
satu kredit. Komunikasi mitra/pelanggan: pelunasan yang semula
pulih lewat rematch bisa butuh konfirmasi manual selama
containment. Beban operator sebanding pembayaran yang semula
pulih lewat rematch; angka produksi tidak diklaim di sini.

## 4. Berkas, hash, backup, migrasi

Deploy assert hash sebelum, backup `.bak-audit60-20261215` di luar
webroot (`/usr/local/app/deV2/backup-audit60-20261215/`,
`/usr/local/app/app-warganet-staging/backup-audit60-20261215/`,
termasuk `.bak-audit60b/c` untuk perbaikan harness), `php -l`
container sebelum/sesudah, mode 644, smoke root 302 + notify GET
405 + callback kosong 400 + worker web 403 kedua staging.
Migrasi idempoten sebelum kode aktif: kolom
`authoritative_txn_id` + tabel retry queue kedua billing
(`migrate-a60.php`). Insiden paralel dicatat: pekerja B mengubah
`qris_match.php` deV2 (D36 audit60) di tengah pekerjaan; gate
containment di-rebase di atas versi B (`bc05b065…`) dan hash akhir
memuat keduanya. `kode_unik_alloc.php` warganet juga berubah oleh
pekerja B dan tidak disentuh pekerja A.

Hash akhir terverifikasi probe:

deV2: `bayarQR/callback_alloc.php` `79255f7d…`,
`payment/status-handler.php` `4ab13984…`,
`bayarQR/qris_match.php` `3ae764de…`, `bayar.php` `fc19163f…`,
`member/payment.php` `6575817d…`,
`bayarQR/cb_retry_worker.php` `745d5e43…`.

warganet: `paylist/callback_alloc.php` `bf64ba97…`,
`payment/status-handler.php` `a13bb7cb…`,
`paylist/paylist_match.php` `cc9a85d3…`,
`payment/checkout.php` `9dc7d8ed…`,
`paylist/cb_retry_worker.php` `f639c081…`.

## 5. Harness nyata

Fixture sintetis sendiri (namespace per-run), mock Status API
loopback mode uji eksplisit kunci fixture, handler asli deV2
lewat HTTP `php -S` lokal, handler warganet lewat stdin CLI
(SDK Notification tidak dipakai lagi), WA stub mati, tanpa kirim
live, tanpa kredensial produksi.

- **deV2: 36 PASS / 0 FAIL** (`audit60-work/logs/harness-dev2.log`,
  run R3). Unit konfigurasi U1–U6; env UNSET karantina+retry lalu
  worker settle; crash sesudah commit; expire ditahan lalu
  transisi; 429/5xx/timeout 8,1 dtk/redirect; duplikat lambat;
  transaction_id berubah; referensi tanpa binding; gross beda
  0,01; klaim lintas kanal settlement vs transaction time;
  EXPIRED eligible/tanpa snapshot/binding beda; containment B
  ON/OFF + force-match; callback duplikat konkuren; callback vs
  QRIS force-match konkuren tepat satu kredit; tanpa lock lintas
  network; 918 awal/akhir.
- **warganet: 34 PASS / 0 FAIL** (`audit60-work/logs/harness-wg.log`,
  run R2). Skenario cermin + referensi ambigu dua payment.
- Run gagal awal dicatat jujur: deV2 run pertama 30/6 (bug
  backoff `'0'` falsy membuat retry tidak jatuh tempo; fixture
  EXPIRED tanpa snapshot merchant; race binding transaction_id;
  retry `done` palsu saat transisi expire gagal) — semua
  diperbaiki di kode, bukan assertion dilonggarkan. Warganet run
  pertama 17/17 karena `php://input` kosong di CLI; handler kini
  membaca STDIN saat CLI dan `php://input` di web.
- Fixture non-append-only bersih (sisa 0 kedua billing). Residue
  append-only binding/generasi fixture: deV2 `cb_alloc` 31→79,
  ledger generasi 569→623 selama seluruh run audit60 (termasuk
  run gagal); warganet `cb_alloc` 27→59, ledger 849→887. Baris
  fixture menunjuk target yang sudah dibersihkan; polusi antrean
  staging tercatat, bukan bukti produksi.
- Simulasi UI checkout: render HTTP `bayar.php` 200 (tanpa
  parameter), `member/payment.php` 302 login, `checkout.php`
  warganet 200, unit URL Snap/environment terverifikasi; simulasi
  browser penuh checkout dengan sesi + tagihan + token Snap
  **NOT RUN**.

## 6. Residual dan keputusan owner

1. **Sandbox nyata NOT RUN** (§1): key/merchant sandbox owner
   belum terkonfigurasi; staging fail-closed sampai owner
   mengonfigurasi env + merchant sandbox + egress terbatas.
   Konfigurasi production kelak terpisah dan tidak diotorisasi
   di sini.
2. **Containment B produksi belum dieksekusi**; gate staging
   default OFF. Paket §3 menunggu otorisasi owner per billing +
   SLA. First-delivery residual tetap terbuka di luar B.
3. Worker retry belum dijadwalkan cron staging/produksi;
   penjadwalan + alert antrean retry/karantina keputusan owner.
   Tanpa worker, settlement yang tertahan menunggu redelivery
   provider atau worker manual.
4. Env UNSET checkout masih token production (§1.4); menutupnya
   (checkout ditahan tanpa environment) mengubah perilaku staging
   dan perlu keputusan owner.
5. Residue binding/generasi append-only fixture staging (§5)
   menunggu kebijakan retensi/pembersihan owner.
6. Port produksi, merge, pilot, capture, replay, live send:
   tidak diotorisasi. Status tetap **PARTIAL / RELEASE HOLD**.

Artefak: `~/workspace/pl28d-work/mvp-p1/audit60-work/` (patch,
deploy, migrasi, mock, harness, log). Tidak dipublish/diposting.
