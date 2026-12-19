# Audit61 Pekerja B — Midtrans production read-only + checkout staging fail-closed

**Status: PARTIAL / RELEASE HOLD** (status proyek tidak berubah).
Acuan: directive owner PR#8 `7723750108` — Midtrans production
disetujui tanpa sandbox, transaksi finansial tak disengaja harus
dihindari. Tanpa mutasi produksi, tanpa checkout/token/transaksi
baru, tanpa kirim live, tanpa merge/pilot/capture. Secret tidak
ditampilkan/dicatat: kunci dibaca di host dari konfigurasi existing
(tabel `midtrans`), yang dilaporkan hanya kelas prefix, status
HTTP, skema field, dan kecocokan teredaksi sebagian.
Waktu kerja: 15 Des 2026 ±11:45–11:57 WIB.

## Ringkasan hasil

| Butir | Hasil |
|---|---|
| Status API Midtrans production, transaksi nyata warganet | **PASS** |
| Status API kandidat transaksi v2New | **FAIL / tidak ditemukan** (lihat §1.3) |
| Checkout staging UNSET membuat token Snap production (temuan audit60) | **DIPERBAIKI, PASS** kedua staging, termasuk berkas legacy |
| Unit gate checkout | **19 PASS / 0 FAIL** deV2, **19 PASS / 0 FAIL** warganet |
| HTTP checkout tertahan tanpa baris/binding baru | **PASS** kedua staging |
| Regresi harness audit60 (callback otoritatif) | deV2 **36/0**, warganet **34/0** |
| Pembuatan token Snap nyata (sandbox/production) | **NOT RUN** — disengaja, akan membuat transaksi |
| Simulasi browser penuh | **NOT RUN** — render HTTP + POST nyata saja |
| Env Status API di container staging | **NOT RUN / belum dikonfigurasi** — masih UNSET, fail-closed (lihat §4) |

## 1. Verifikasi Status API Midtrans production (read-only)

Metode: skrip di host produksi (`audit61-work/midtrans-status-readonly.php`)
memilih kandidat dari DB produksi, membaca server key dari tabel
`midtrans` existing di dalam container produksi, lalu hanya
`GET https://api.midtrans.com/v2/{order_id}/status` (Basic auth,
TLS peer+hostname verify, tanpa redirect, tanpa proxy, timeout
5/15 dtk). Total 11 GET read-only (warganet 3, v2New 8). Tidak ada
POST, tidak ada token, tidak ada tulisan DB produksi. Order
Sutarjo (payment 1284) tidak dipakai karena itu jalur QRIS, bukan
transaksi Midtrans.

Kelas kunci kedua produksi: server `Mid-server-*`, client
`Mid-client-*`, merchant terisi (teredaksi `G493***3005`, len 10,
sama di kedua billing).

### 1.1 Warganet produksi (laptopgrt, container `warganet`, DB `warganet`) — PASS

Kandidat: payment metode `bank_transfer`/`echannel` (payment_type
Midtrans yang ditulis handler); `bank_transfer` PAID n=203,
terakhir 2026-12-04. Transaksi terakhir itu (payment_id 1277,
order `INV-***2026` len 24, DB PAID, tagihan Rp100.000, waktu
2026-12-04) menjawab:

- HTTP **200**, `status_code=200`, `transaction_status=settlement`,
  `payment_type=bank_transfer`, `fraud_status=accept`,
  `currency=IDR`.
- Field hadir persis: `currency, expiry_time, fraud_status,
  gross_amount, merchant_id, metadata, order_id, payment_amounts,
  payment_type, settlement_time, signature_key, status_code,
  status_message, transaction_id, transaction_status,
  transaction_time, va_numbers`.
- `order_id` cocok persis DB: **YA**. `merchant_id` cocok DB: **YA**
  (teredaksi sama). `transaction_id` hadir teredaksi
  `ae56***38fa` (len 36). `signature_key` hadir (len 128) dan
  **valid** terhadap SHA512(order_id+status_code+gross_amount+
  serverKey) yang dihitung di host.
- `gross_amount=104440.00`, yaitu tagihan DB Rp100.000 **+ 4.440**.
  Selisih ini konsisten biaya admin VA yang ditampilkan UI
  checkout warganet (+Rp4.440), tetapi kode checkout staging saat
  ini `admin_fee=0` dan binding `amount_expected=tagihan`.
  Implikasi: gross, binding, dan fee checkout wajib satu angka
  yang sama; bila fee 4.440 kelak diaktifkan di checkout tanpa
  mengubah binding, verifikasi otoritatif audit60 akan
  mengarantina karena gross beda persis. Keputusan fee bukan
  cakupan audit61, tidak diubah.
- `transaction_time`/`settlement_time`/`expiry_time` hadir
  (tanggal 2026-12-04; jam tidak dicatat).

Skema nyata ini mengonfirmasi asumsi audit60: field `currency`,
`merchant_id`, `transaction_id`, `signature_key`,
`settlement_time` memang hadir pada transaksi settlement
production dan kode otoritatif sudah mewajibkan kecocokannya bila
hadir. Bukti ini menggantikan status "skema sandbox nyata belum
terverifikasi" untuk jalur production; sandbox tidak lagi relevan
sesuai directive owner.

### 1.2 Respons transaksi tidak ditemukan — skema tercatat

Kandidat warganet PAID berikutnya (payment_id 1217, 2026-10-05)
menjawab HTTP **200** dengan `status_code=404` dan field hanya
`id, status_code, status_message` (tanpa order_id/gross/status).
Kode otoritatif audit60 memperlakukan ini sebagai mismatch
(order_id tidak cocok) → karantina manual non-retryable.
Fail-closed, aman, tetapi tidak membedakan "transaksi belum
terlihat sesaat" dari "tidak ada". Mengubahnya jadi retryable
adalah perubahan semantik settlement di luar perbaikan minimum
audit61; dicatat sebagai residual §5, tidak diubah.

### 1.3 v2New produksi (stbjkt, container `v2New`, DB `v2`) — FAIL/tidak ditemukan

DB v2: 371 payment bermidtransReff `-MidRef`, **semuanya UNPAID**
(terakhir 2026-11-22), tidak ada payment Midtrans PAID. Lima
kandidat terakhir (payment_id 372/371/369/368/367) semua menjawab
HTTP 200 `status_code=404` field `id,status_code,status_message`;
tiga kandidat tertua (Feb 2026) menjawab HTTP 400 body kosong.
Jadi tidak ada transaksi Midtrans v2New yang dapat diverifikasi
dari kandidat DB yang ada. Ini **bukan** bukti Status API rusak —
merchant dan kelas kunci sama dengan warganet yang PASS — dan
penyebabnya belum terbukti (kemungkinan token tidak pernah
berhasil dibuat sesudah insert payment, retensi Status API, atau
rotasi kunci/merchant lama; ketiganya hipotesis, bukan temuan).
Fakta yang berdiri: jalur Midtrans v2New produksi belum pernah
menghasilkan payment PAID di DB v2, dan baris insert-nya tidak
menunjuk transaksi yang dikenal Midtrans saat ini.

## 2. Perbaikan checkout staging fail-closed (temuan audit60)

Keadaan sebelum: `PAYLIST_MIDTRANS_ENV` UNSET di kedua staging,
baris `midtrans` staging berkelas production-prefix, dan
`is_production()` mengembalikan true untuk UNSET — checkout
staging membuat token Snap **production**. Selain tiga berkas
checkout utama audit60, inventaris `getSnapToken` menemukan tiga
berkas legacy yang juga membuat token saat render dengan
`isProduction=true` hardcode: deV2 `bayar_old.php`, deV2
`checkout.php`, warganet `bayar+midtrans.php`. Semuanya digerbang.

Perbaikan minimum (kedua staging, pola sama):

1. Helper baru `qris_/paylist_cb_midtrans_checkout_gate()` di
   `callback_alloc.php`. Token Snap hanya boleh dibuat bila
   **semua** terpenuhi:
   - `PAYLIST_MIDTRANS_ENV=sandbox|production` eksplisit;
   - opt-in terpisah `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=1`
     (default OFF; nilai selain persis `1` ditolak);
   - bukan mode uji mock (`PAYLIST_MIDTRANS_TEST_MODE=1` ditolak);
   - kelas server key **dan** client key cocok environment
     (sandbox `SB-Mid-*`, production `Mid-*` bukan `SB-`).
2. Mengaktifkan `PAYLIST_MIDTRANS_ENV=production` untuk Status API
   read-only **tidak** menghidupkan checkout. Flag checkout tidak
   menggerbang jalur Status API otoritatif.
3. `is_production()` kini hanya true untuk environment production
   eksplisit (UNSET bukan production); URL snap.js production
   hanya untuk environment production eksplisit, selain itu
   sandbox.
4. Titik gerbang per berkas:
   - deV2 `bayar.php`, `member/payment.php`, `bayar_old.php`:
     gerbang di awal handler `insert_payment`, **sebelum** insert
     payment/binding/token; tertahan = HTTP 503 JSON
     "Checkout Midtrans ditahan: … Gunakan QRIS."
   - deV2 `checkout.php` legacy: gerbang di paling atas sebelum
     DB/API disentuh; tertahan = HTTP 503. Kelas kunci dicek lagi
     sebelum token.
   - warganet `payment/checkout.php`: binding dan token hanya
     bila gerbang lolos; halaman tetap jalan untuk QRIS dan UI
     menampilkan "Midtrans sedang tidak tersedia. Silakan gunakan
     QRIS." (teks existing).
   - warganet `bayar+midtrans.php` legacy dan deV2 `bayar_old.php`:
     token render hanya bila gerbang lolos; `isProduction` dan
     snap.js dari environment, bukan hardcode production.

Catatan jujur: dengan baris `midtrans` staging yang masih
production-prefix, kombinasi `ENV=sandbox` + opt-in akan ditolak
gerbang (kelas kunci beda) — itu disengaja. Kombinasi
`ENV=production` + opt-in di staging **akan** membuat transaksi
production nyata; opt-in hanya untuk jendela uji yang disengaja
owner, lalu dimatikan lagi.

## 3. Bukti uji

Unit gate (`audit61-work/harness-unit.php`, kunci fixture, tanpa
network): **19 PASS / 0 FAIL kedua billing**. Mencakup UNSET
ditolak + bukan production + snap.js sandbox; env production saja
checkout tetap OFF; production+opt-in+kunci production diizinkan;
kunci beda kelas (server/client) ditolak dua arah; sandbox+opt-in
diizinkan; `enabled=0`/`true` ditolak; mode uji mock ditolak; env
invalid ditolak; kunci kosong ditolak; authoritative UNSET
unconfigured; checkout OFF tetapi jalur Status API tetap
dievaluasi (basis di luar allowlist ditolak sebelum network).

HTTP nyata staging (env container UNSET, keadaan live saat ini):

- deV2 `GET bayar.php?id_pelanggan=<staging>` 200, snap.js
  sandbox, modal QRIS tampil; `POST insert_payment` dengan CSRF
  sah → **503** "Checkout Midtrans ditahan: PAYLIST_MIDTRANS_ENV
  belum terkonfigurasi eksplisit…"; hitungan payment 415→415 dan
  binding Midtrans 77→77 (nol baris/binding baru).
- deV2 `GET checkout.php` legacy → **503** pesan yang sama.
- deV2 `POST bayar_old.php` tanpa CSRF → 403 (gerbang CSRF
  existing tetap di depan).
- warganet `GET payment/checkout.php?idtrx=<UNPAID staging>` 200,
  "Midtrans sedang tidak tersedia" tampil 1×, snap.js sandbox,
  `snap.pay("")`, opsi QRIS tetap ada; binding ref itu 0→0 dan
  total binding Midtrans 57→57.
- Smoke root 302 kedua staging; notify GET 405 kedua staging.

Regresi harness audit60 penuh (fixture sintetis, mock loopback,
run A61R1): deV2 **36 PASS / 0 FAIL**, warganet **34 PASS / 0
FAIL**; 918/919/920 utuh awal/akhir; fixture non-append-only
bersih; residue append-only binding/generasi bertambah seperti
run audit60 sebelumnya (deV2 cb_alloc 79→95, ledger 719→737;
warganet cb_alloc 59→76, ledger 1025→1044) — polusi antrean
staging tercatat, bukan bukti produksi.

NOT RUN jujur: pembuatan token Snap nyata dengan opt-in
(sandbox maupun production) tidak dijalankan karena akan membuat
transaksi; gerbang "diizinkan" hanya terbukti unit. Simulasi
browser penuh tidak dijalankan (perubahan UI hanya pesan error /
teks tidak-tersedia existing; render HTTP + POST nyata di atas
adalah buktinya). `member/payment.php` tidak diuji HTTP
terautentikasi; gerbangnya pola identik `bayar.php` dan terbukti
lint + unit helper yang sama. Render legacy `bayar_old.php` /
`bayar+midtrans.php` dengan data pelanggan tidak dijalankan;
token render-nya digerbang helper yang sama dan `checkout.php`
legacy terbukti 503 HTTP.

## 4. Keadaan konfigurasi staging sesudah audit61

Env container kedua staging tetap `PAYLIST_MIDTRANS_ENV=UNSET`,
`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=UNSET`,
`PAYLIST_MIDTRANS_TEST_MODE=UNSET` (probe akhir). Artinya checkout
staging sekarang fail-closed dan callback Midtrans staging tetap
fail-closed retry/karantina seperti audit60. Audit61 **tidak**
mengubah env container/restart: itu langkah konfigurasi owner
terpisah. Jalur yang kini aman untuk owner, di env container di
luar webroot (bukan chat/log):

1. `PAYLIST_MIDTRANS_ENV=production` → Status API otoritatif
   production jalan memakai kunci DB existing; checkout **tetap
   OFF** selama flag checkout tidak diisi.
2. Hanya untuk jendela uji checkout yang disengaja:
   `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=1`, sadar transaksi yang
   dibuat adalah production nyata, lalu kosongkan lagi sesudahnya
   dan verifikasi `getenv` terbaca di SAPI web.

## 5. Berkas, hash, backup, residual

Deploy staging saja, assert hash basis sebelum, backup `.bak`
di luar webroot, `php -l` container sebelum/sesudah, mode 644:

- deV2 backup `/usr/local/app/deV2/backup-audit61-20261215/`
  (5 berkas `.bak-audit61-20261215`, hash = basis audit60).
  Hash akhir: `bayar.php` `36d8493b…`, `member/payment.php`
  `3d8c3ca8…`, `bayar_old.php` `f753d6fd…`, `checkout.php`
  `2c22131a…`, `bayarQR/callback_alloc.php` `33abe039…`.
- warganet backup
  `/usr/local/app/app-warganet-staging/backup-audit61-20261215/`
  (3 berkas). Hash akhir: `payment/checkout.php` `14b5f044…`,
  `bayar+midtrans.php` `ba850ad0…`, `paylist/callback_alloc.php`
  `80073d5e…`.
- Rollback: kembalikan berkas `.bak` di atas (hash terverifikasi
  di log deploy); tidak ada perubahan skema/env. Rollback
  menghidupkan lagi token production saat UNSET — hanya bila
  gerbang terbukti memblokir jalur sah yang memang diotorisasi.

Residual / keputusan owner:

1. Env Status API staging belum dikonfigurasi (§4); sampai owner
   mengisinya, settlement Midtrans staging tetap tertahan
   fail-closed. Ini disengaja, bukan kegagalan audit61.
2. v2New produksi: 371 payment Midtrans UNPAID tanpa transaksi
   yang dikenal Midtrans (§1.3) — perlu keputusan owner apakah
   jalur Midtrans v2New memang pernah hidup; jangan klaim
   terverifikasi.
3. Fee VA 4.440 vs binding tagihan (§1.1): samakan gross/binding/
   fee sebelum checkout production diaktifkan di mana pun.
4. Respons 404-dalam-200 diperlakukan mismatch karantina manual
   (§1.2); retryable-transient perlu keputusan semantik terpisah.
5. Port produksi gerbang checkout, merge, pilot, capture, replay,
   live send: tidak diotorisasi di sini. Produksi tidak diubah
   sama sekali oleh audit61.

Artefak: `~/workspace/pl28d-work/mvp-p1/audit61-work/` (patch,
deploy, harness, skrip read-only, log). Tidak dipublish/diposting.
