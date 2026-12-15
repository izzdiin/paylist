# Audit59 Pekerja A — P0 callback Midtrans otoritatif + temporal (staging saja)

**Status: PARTIAL / RELEASE HOLD.** Tanpa produksi, tanpa Tripay
(deferred per klarifikasi owner `review-7717963009.txt`; berkas
Tripay tidak diubah), tanpa replay, tanpa kirim live, tanpa
kredensial produksi, tanpa secret di bukti ini. Acuan auditor:
`~/workspace/pl28d-work/a07-merge/review-7717923114.txt` dan
`review-7717963009.txt` (dibaca aslinya). Kanal aktif hanya
Midtrans + QRIS. Lingkungan: deV2 stbjkt container `deV2` :4600;
warganet staging laptopgrt2 container `warganet-staging` :3110.
Log 918/919/920 dilestarikan di kedua billing (awal dan akhir:
`logged`, `amount=NULL`, `applied_at=NULL`). Containment B
**tidak dieksekusi**; dokumen rencana audit58 tetap menunggu
otorisasi owner terpisah.

## 1. Callback Midtrans — signature hanya tiga field

Signature Midtrans hanya mengautentikasi
`order_id + status_code + gross_amount` (SHA512 dengan server
key). Field `transaction_status`, `fraud_status`, `currency`,
`payment_type`, `merchant_id`, dan
`settlement_time`/`transaction_time` (`paid_at`) tidak bertanda
tangan. Audit58 keliru memperlakukan `paid_at` payload sebagai
"bukti provider tepercaya" untuk melewati klaim spent lintas
kanal dan menerima nominal gross-up menurut `payment_type`.
Audit59 menutupnya di kedua billing:

1. **Kelas status terikat `status_code` bertanda tangan.**
   settlement/capture-accept/challenge wajib `200`, pending
   `201`, expire/cancel/deny/capture-deny `202`. Klaim
   settlement dari payload pending yang field statusnya diubah
   ditolak (deV2 HTTP 403; warganet handler berhenti) walau
   signature atas tiga field tetap valid.
2. **`paid_at` payload diabaikan total untuk Midtrans.** Ia tidak
   lagi dibaca handler, tidak melewati klaim lintas kanal, dan
   tidak menjadi pemeriksaan exact-check. Bypass klaim spent
   nominal sama milik target lain hanya boleh memakai `paid_at`
   dari Status API otoritatif (poin 3) yang terbukti sesudah
   klaim lama dibuat; tanpa itu karantina berapa pun umur klaim.
3. **Verifikasi otoritatif Status API server terautentikasi**
   (`*_cb_midtrans_authoritative()` di `callback_alloc.php`
   kedua billing): `GET {basis}/v2/{order_id}/status`, Basic
   auth server key, timeout 3/8 detik, tanpa redirect. Basis
   dari env `PAYLIST_MIDTRANS_STATUS_API_BASE` (https, atau
   http loopback saja untuk mock staging; http non-loopback
   ditolak), kunci API opsional env
   `PAYLIST_MIDTRANS_STATUS_API_KEY` (sandbox; tanpa env ini
   dipakai server key konfigurasi merchant yang memverifikasi
   signature callback). Respons wajib: HTTP 200, `order_id`
   persis, `status_code` `200`, `gross_amount` persis callback,
   `currency` IDR, `merchant_id` bila dinyatakan sama akun
   binding, `transaction_status` settlement atau
   capture+fraud-accept, status/payment_type/merchant callback
   tidak beda dari otoritatif, dan `signature_key` respons
   valid terhadap kunci API. `paid_at` otoritatif diambil dari
   `settlement_time`/`transaction_time` respons itu
   (Asia/Jakarta).
4. **Capture wajib otoritatif** karena `fraud_status` tidak
   bertanda tangan: tanpa sumber otoritatif terkonfigurasi atau
   respons mismatch/tidak tersedia = karantina durable, nol
   kredit. Settlement dengan sumber otoritatif terkonfigurasi
   wajib cocok; mismatch/gagal ambil = karantina. Settlement
   **tanpa** sumber terkonfigurasi dan tanpa tabrakan klaim
   masih settle bertumpu inti bertanda tangan + binding checkout
   persis, dengan `paid_at` tidak dipakai — ini residual
   tercatat (§5), bukan bukti otoritatif. Di container staging
   saat ini env basis/kunci **belum terkonfigurasi**
   (`UNSET` pada probe awal dan akhir kedua billing), jadi
   capture dan bypass klaim lintas kanal saat ini fail-closed
   karantina di staging.
5. **Fee/kanal persis saat checkout, tanpa nominal alternatif
   luas.** Nominal Midtrans wajib persis `amount_expected`
   binding checkout (gross Snap = nominal binding; fee provider
   bukan tambahan nominal pelanggan). Alternatif gross-up
   `ceil(expected/0,993)` menurut `payment_type` tak bertanda
   tangan dihapus untuk Midtrans. Aritmetika/gross-up jalur
   non-Midtrans lama dipertahankan apa adanya karena Tripay
   deferred dan tidak disentuh. Kanal Snap tidak dibatasi
   `enabled_payments` (keputusan owner belum ada);
   `payment_type` hanya dicocokkan ke otoritatif bila sumber
   terkonfigurasi, tidak pernah membuka nominal alternatif.
6. **Namespace akun/referensi.** Binding berkunci
   (account, provider, hash referensi); binding provider lain
   atas referensi sama tidak mengotorisasi Midtrans, dan
   checkout-bind akun merchant beda atas referensi sama =
   conflict. Akun merchant binding wajib sama akun kunci
   signature; konfigurasi kosong = karantina (audit58
   dipertahankan).

## 2. Temporal — provenance `receipt_ref`, antrean karantina

Pengecualian audit58 (notif_time hilang tetapi `receipt_ref`
log sama dengan referensi binding checkout → settle) **dimatikan
fail-closed** di kedua billing
(`*_a58_provider_binding_ts()` kini selalu `null`):
`receipt_ref` lahir dari teks notifikasi perangkat yang tidak
tepercaya (judul/teks/paket diklaim pengirim notify), jadi
menyebut order_id binding yang benar di teks tidak membuktikan
uang provider itu yang bergerak. Tanpa verifikasi provider
otoritatif yang mengikat event QRIS ke invoice itu, notif_time
tak terbukti = karantina operator; lepas hanya
force-match/manual-release berbukti independen. Konsekuensi
jujur: beban operator naik — mayoritas log QRIS staging tidak
punya `notif_time` (deV2 1628/1781 kosong, warganet 2994/3105
kosong, sama awal dan akhir probe) dan kini tidak ada jalan
pintas binding teks.

Provenance timestamp yang dipertahankan audit58 dan diuji ulang:
`notif_time` naif `Y-m-d H:i:s` = Asia/Jakarta; ISO ber-offset
eksplisit/`Z` dikonversi dari offsetnya; ketiganya instant yang
sama pada uji unit. Kosong/invalid/masa depan terhadap
`received_at` = tak tepercaya; `received_at` tidak pernah
menjadi waktu event, hanya batas atas kewarasan. Format
timestamp perangkat bukan bukti autentisitas — ia hanya
mengurutkan kandidat lahir/generasi terhadap event, dan
ketidakpastian urutan tetap karantina.

**SLA antrean karantina sintetis** (12 log temporal karantina
per billing, diukur rematch → baris `logged` + alasan
`notif_time kosong` terlihat query antrean): deV2 p50 162,7 ms,
maks 659,2 ms, terlihat 12/12; warganet p50 48,5 ms, maks
72,4 ms, terlihat 12/12. Visibilitas durable dibuktikan dari
proses/koneksi baru (probe terpisah membaca 12/12 kedua
billing), bukan memori proses harness. Angka ini latensi
sintetis staging lokal, **bukan** SLA operator produksi dan
bukan laju produksi; SLA tinjauan operator (usulan audit58:
ditinjau ≥1×/hari kerja, lepas ≤1 hari kerja sejak bukti
lengkap) belum disetujui owner dan tidak diukur di sini.
Manual release exact-once teruji: force-match berbukti settle
tepat sekali, pengulangan bukti sama tanpa kredit kedua, kedua
billing.

## 3. Berkas, hash, backup, insiden merge paralel

Deploy assert hash sebelum/sesudah, backup `.bak-audit59-20261215`
di luar webroot (`/usr/local/app/deV2/backup-audit59-20261215/`,
`/usr/local/app/app-warganet-staging/backup-audit59-20261215/`),
`php -l` container sebelum/sesudah, mode 644, smoke root 302 +
notify GET 405 kedua staging, callback kosong deV2 400.

deV2 (sebelum → sesudah):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| `bayarQR/callback_alloc.php` | `9e123391…a3cbf0` | `50e3b0d6e6844b0b999149a1f052d027cf3bf1ffb1bc70493df08378c45cd00e` |
| `payment/status-handler.php` | `4590ed09…bf2c8a` | `48abad3d580513d0b490d421d7727d068d03815d6e18f0864d3d94d7bdc99b05` |
| `bayarQR/qris_match.php` | `3bd122b4…d2508` | `79fcfe65415a58ca71e32850861a5c0be736c1a8ad3aee51dd4e026c77d40ab9` |

warganet (sebelum → sesudah):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| `paylist/callback_alloc.php` | `492aa2c3…2619` | `ae4f247345eba997caddaee1d4fd65ea34593838130a6bd7f024584299754ec3` |
| `payment/status-handler.php` | `59dd362b…c4e68` | `79c765348c26a6946e6593faf54aaa448c651fa751d9fee412262bc45ad6bf7d` |
| `payment/kode_unik_alloc.php` | `4526e8b0…db8a` | `811b05bec794e0b725bee8e1693599ff07ad241555fca6623644c9cea2b8086d` |

**Insiden merge paralel dicatat jujur:** pekerja B (D36)
men-deploy `qris_match.php` deV2 versi `bb376fe8…` di tengah
deploy pekerja A; assert awal lolos, tetapi backup yang
terambil sudah versi B dan instalasi A menimpanya. Terdeteksi
dari hash backup yang beda assert, lalu versi B dipulihkan
sebagai basis dan perubahan temporal A diterapkan di atasnya
(hasil `79fcfe65…`, memuat `qris_d36_create_merchant` B dan
perubahan receipt_ref A; backup kedua versi tersimpan).
Untuk warganet, `kode_unik_alloc.php` versi B `4526e8b0…`
terdeteksi pada re-probe sebelum deploy dan perubahan A
diterapkan di atas versi itu, tanpa menimpa. Hash akhir probe
sama tabel di atas.

## 4. Harness

Fixture sintetis sendiri (namespace per-run), mock Status API
loopback di dalam container dengan kunci sandbox fixture
(mock menolak Basic auth salah; harness membuktikan
`AUTH-OK`), handler asli deV2 lewat HTTP `php -S` lokal,
handler warganet lewat subprocess dengan stub SDK Notification
(SDK asli memanggil api.midtrans.com; signature tetap
diverifikasi handler terhadap server key DB staging, secret
tidak dicetak), WA diarahkan stub mati, tidak ada kirim live.

- **deV2: 26 PASS / 0 FAIL** (`audit59-work/logs/harness-dev2.log`,
  run R3). Temporal: receipt_ref teks = order binding tetap
  karantina; force-match tepat sekali + ulang tanpa kredit
  kedua; antrean sintetis 12/12 + probe proses baru; parser
  provenance. Callback langsung: gross-up qris karantina lalu
  persis settle; duplikat timestamp lebih lambat tanpa kredit
  kedua; namespace provider/akun; `paid_at` payload sesudah
  klaim tidak bypass; `paid_at` otoritatif sesudah klaim lama
  settle; sebelum klaim karantina. Handler+mock: tamper status
  201 ditolak 403; currency otoritatif USD karantina; status
  otoritatif pending karantina; `paid_at` callback diubah lebih
  lambat tetapi otoritatif sebelum klaim karantina; otoritatif
  sesudah klaim settle + duplikat lambat tanpa kredit kedua;
  fraud accept diklaim vs otoritatif challenge karantina;
  capture tanpa sumber otoritatif karantina; settlement tanpa
  sumber otoritatif tanpa tabrakan settle inti bertanda tangan
  (residual); payment_type beda otoritatif karantina.
- **warganet: 25 PASS / 0 FAIL** (`audit59-work/logs/harness-wg.log`,
  run R2). Skenario cermin deV2 lewat handler asli; callback
  langsung diganti jalur handler untuk gross-up/namespace/
  `paid_at` payload.
- Run gagal awal dicatat jujur: deV2 run pertama fatal fixture
  (`fingerprint_hash` kepanjangan), rerun 23 PASS/3 FAIL karena
  binding append-only run pertama atas referensi sama menunjuk
  target lama yang sudah dibersihkan (kontaminasi namespace
  fixture, bukan assertion dilonggarkan — fixture diberi
  namespace per-run lalu 26/0); warganet run pertama 24/1
  karena assertion string `http=403` tidak tercetak worker
  (perilaku handler benar: log penolakan + nol kredit),
  assertion diperbaiki ke bukti log itu lalu 25/0.
- Fixture non-append-only bersih (sisa 0 kedua billing);
  antrean akhir sama awal (deV2 effect 0 alert 42; warganet
  effect 0 alert 38). Residue append-only trigger audit58:
  binding fixture tidak dapat dihapus — `callback_allocations`
  deV2 1→31 dan warganet 1→27 selama seluruh run harness
  audit59 (termasuk run gagal), ledger generasi deV2 221→289,
  warganet 583→631. Baris binding fixture menunjuk target
  fixture yang sudah dibersihkan; ini polusi antrean staging
  yang tercatat, bukan bukti produksi.

## 5. Residual dan keputusan owner

1. **Sumber otoritatif belum terkonfigurasi di staging**
   (env basis/kunci `UNSET`). Sampai owner mengonfigurasi basis
   Status API sandbox/produksi + kunci yang cocok akun merchant
   + egress ke Midtrans, capture dan bypass klaim lintas kanal
   karantina, dan settlement tanpa tabrakan hanya bertumpu inti
   bertanda tangan + binding persis — currency/status di luar
   inti itu belum terverifikasi otoritatif pada jalur tersebut.
   Konfigurasi itu keputusan owner terpisah; bukti mock
   loopback ini bukan bukti API sandbox/produksi Midtrans.
2. Beban operator karantina QRIS tanpa `notif_time` (mayoritas
   log staging) naik karena pengecualian receipt_ref teks
   dimatikan; SLA operator belum disetujui/diukur produksi.
3. Kanal Snap belum dibatasi `enabled_payments`; fee persis
   ditegakkan lewat nominal binding, bukan jadwal fee per kanal.
4. Containment B produksi tidak dieksekusi, first-delivery
   tertunda tetap residual di luar B; port produksi belum aman
   dan butuh otorisasi terpisah, termasuk konfigurasi Status
   API dan regresi kanonis penuh (tidak dijalankan pekerja ini).
5. Residue binding/generasi fixture append-only di staging
   (§4) menunggu kebijakan retensi/pembersihan owner; trigger
   immutability menolak penghapusan biasa.

Artefak: `~/workspace/pl28d-work/mvp-p1/audit59-work/` (patch,
deploy, mock, harness, log). Status tetap
**PARTIAL / RELEASE HOLD**. Tidak dipublish/diposting.
