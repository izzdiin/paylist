# Audit58 Pekerja A — P0 temporal + callback (staging saja)

**Status: PARTIAL / RELEASE HOLD.** Tanpa produksi, tanpa replay, tanpa kirim
live, tanpa secret di bukti ini. Acuan auditor:
`~/workspace/pl28d-work/a07-merge/review-7716184073.txt` (dibaca aslinya).
Lingkungan: deV2 stbjkt container `deV2` :4600; warganet staging laptopgrt2
container `warganet-staging` :3110. Log 918/919/920 dilestarikan di kedua
billing (awal dan akhir: `logged`, `amount=NULL`, `applied_at=NULL`).

## 1. Temporal — fallback `received_at` dihapus

`received_at` tidak pernah lagi menjadi waktu event; hanya batas atas
kewarasan. Waktu event tepercaya hanya `notif_time` naif `Y-m-d H:i:s`
(Asia/Jakarta) atau ISO ber-offset eksplisit (`+07:00`, `+0700`, offset lain,
`Z`) yang dikonversi dari offsetnya sendiri. `notif_time` kosong (bentuk
absent nyata; kolom NOT NULL), invalid, masa depan terhadap `received_at`,
atau `received_at` invalid → karantina temporal, nol kredit otomatis, lepas
hanya force-match/manual-release berbukti operator.

Satu-satunya pengecualian: binding invoice provider immutable saat checkout
(`origin='checkout'`, `provider_ref = receipt_ref` log, target sama, nominal
persis `amount_expected`/`amount_paid`, `currency='IDR'`). Batas urutan
memakai `created_at` binding: lahir kandidat dan generasi alokasi wajib
sebelum binding dibuat. Tabel/kolom binding tidak tersedia = tidak ada
pengecualian (fail-closed). Klasifikasi audit57 dipertahankan: lahir/generasi
sesudah event = postdated; detik sama/date-only tanpa bukti generasi =
uncertain; generasi hilang/tidak cocok = uncertain; kandidat uncertain
nominal sama mengkarantina pencocokan; binding matched lama tidak di-rebind
otomatis.

Konsekuensi jujur: mayoritas log QRIS staging tidak punya `notif_time`
(deV2 1628/1781 kosong, warganet 2994/3105 kosong saat probe awal). Pembayaran
QRIS tanpa `notif_time` dan tanpa binding provider sekarang masuk karantina
operator. Ini fail-closed sesuai auditor, tetapi beban operator nyata dan
harus masuk keputusan sebelum port produksi.

## 2. Callback — binding checkout persis, 600 detik bukan bukti

Migrasi staging (idempoten, sebelum kode aktif): kolom `origin` dan
`merchant_account` pada `qris_callback_allocations` (deV2) dan
`paylist_callback_allocations` (warganet); keduanya 0 baris saat migrasi.

Binding dibuat saat checkout, bukan callback pertama:
`qris_cb_checkout_bind()` / `paylist_cb_checkout_bind()` menyimpan target,
pelanggan, dasar, nominal persis yang dilaporkan provider, IDR, dan akun
merchant. Duplikat persis idempoten; duplikat beda target/pelanggan/dasar/
nominal/mata uang/akun = conflict; baris lama origin bukan checkout tidak
dapat diangkat menjadi binding checkout. Karantina callback pertama tidak
mengangkat dirinya menjadi binding (expected karantina memakai dasar).

Exact-check settlement (`*_cb_exact_check()`): wajib binding checkout;
target sama; dasar sama dasar tagihan terkunci; mata uang binding IDR; akun
merchant terkonfigurasi non-kosong dan sama akun kunci signature; field
merchant callback bila dinyatakan wajib sama; Midtrans currency wajib
dinyatakan IDR; nominal bilangan bulat rupiah dan persis salah satu dari
`amount_expected` binding, aritmetika provider persis Tripay
(`amount_received = total_amount - total_fee`,
`total_amount - fee_customer = amount_expected`,
`amount_received <= amount_expected`), atau gross-up fee QRIS persis
`ceil(expected / 0.993)` hanya untuk qris/gopay/shopeepay. Rentang lebar
dasar..harapan+10.000 audit57 dihapus dari settlement. `paid_at` (Midtrans
`settlement_time`/`transaction_time` Asia/Jakarta; Tripay epoch) dalam
payload bersignature: masa depan atau sebelum binding checkout = karantina.
Tripay tanpa currency/merchant_code hanya diterima karena binding IDR +
signature HMAC akun terkonfigurasi; dinyatakan beda = karantina.

600 detik dihapus sebagai bukti uang berbeda: klaim spent nominal sama milik
target lain, berapa pun umurnya, mengkarantina kecuali `paid_at` provider
tepercaya terbukti sesudah klaim lama dibuat. Tanpa `paid_at`, atau
`paid_at` sebelum/sama klaim, dugaan uang sama tetap karantina walau klaim
berumur >600 detik. Klaim target sama tetap idempoten.

Checkout terwire binding: deV2 `bayar.php` dan `member/payment.php`
(Midtrans; POST divalidasi terhadap proforma server; binding sebelum Snap
token; gagal/konflik = HTTP 409 tanpa token) dan warganet
`payment/checkout.php` (Midtrans; binding sebelum Snap token; konflik =
checkout ditahan fail-closed).

**Belum terwire:** channel Tripay legacy (deV2: `payment/alfa.php`, `bca.php`,
`bni.php`, `bri.php`, `dana.php`, `indo.php`, `qris.php`,
`tripay_generate-3bank.php`, `tripay_generate-3bank-wa.php`; warganet:
`payment/alfa.php`, `bca.php`, `bni.php`, `bri.php`, `dana.php`, `indo.php`,
`qris.php`, `transaksi.php`, `transaksi_dana.php`). Banyak yang mengambil
amount/ref dari GET tanpa validasi server memadai. Callback Tripay dari jalur
itu sekarang karantina fail-closed, bukan settle diam-diam. Jangan klaim
semua checkout provider sudah terikat.

## 3. EXPIRED — kebijakan tetap pending owner

Tidak diputuskan di sini. Eligibility D36 audit57 dipertahankan apa adanya di
staging (UNPAID/PENDING eligible; EXPIRED hanya berkode, `expired_at` UTC
valid, belum retired, dalam retensi D36) dan diuji sebagai perilaku staging
saat ini dengan label eksplisit pending owner.

## 4. Review cakupan handler deV2 (eksplisit tertulis)

Berkas yang memuat `cb_settle`/`cb_checkout_bind` di container deV2:
`bayar.php`, `member/payment.php`, `payment/Tripay.php`,
`payment/status-handler.php`, `bayarQR/callback_alloc.php`.

- `payment/status-handler.php`: Midtrans JSON, signature sha512 eksplisit;
  hanya settlement/capture-accept yang settle; expire/cancel/deny hanya
  transisi non-PAID; pending/capture non-accept tidak kredit.
- `payment/Tripay.php` + entry `payment/callback.php`: HMAC SHA256
  `hash_equals`, event `payment_status`; PAID settle lewat jalur bersama;
  EXPIRED/FAILED transisi non-PAID; UNPAID tanpa kredit.
- Settlement bersama `bayarQR/callback_alloc.php`: binding checkout exact,
  klaim spent, eligibility state, retry deadlock, kredit
  proforma/pemasukan/masa/poin/outbox.
- Checkout pembuat binding: `bayar.php`, `member/payment.php` (Midtrans).
  Channel Tripay legacy belum terwire (lihat §2).
- Topup deV2: tidak ada writer topup saldo hidup (audit57); audit58 tidak
  mengarang jalur topup.
- Residual outbox callback deV2: source `manual`, payload
  `channel=callback-<provider>`, `log_id=proforma.id`; provenance belum
  source callback khusus.
- Handler baru audit57 tidak otomatis aman produksi: port tetap butuh
  otorisasi terpisah, migrasi, wiring checkout Tripay, keputusan EXPIRED,
  dan regresi penuh.

## 5. Berkas, hash, backup

Deploy dengan assert hash sebelum/sesudah, backup `.bak-audit58-20261215`
di luar webroot (`/usr/local/app/deV2/backup-audit58-20261215/`,
`/usr/local/app/app-warganet-staging/backup-audit58-20261215/`), `php -l`
container sebelum/sesudah, mode 644, smoke root 302 + notify GET 405.

deV2 (sebelum → sesudah deploy audit58):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| `bayar.php` | `6cb6484b…a0029c6` | `6beaff256a62cd90b21c5f330b625851370f1e3aa9211de45bde61426e3de121` |
| `member/payment.php` | `d483c9e6…a944f` | `1a682a9bcf294bf37d7ebcd30f36f720d66d5f278bf27edcc78a97cc86b4f053` |
| `bayarQR/qris_match.php` | `98efa5fb…b680` | `c02deb47f5c74d08908191b2faf90991024cb4f3c1bb9b67313220b7497f1a3a` |
| `bayarQR/callback_alloc.php` | `13f33418…2592` | `9e1233914b0dc24cfb7e91e4c81ff994c35f518ae779389b1c5d122ad0a3cbf0` |
| `payment/Tripay.php` | `dd6dae64…dbf21` | `2dd4b5f352f8d725d5cced870c4e6526b5aca8a903dc0b47cbf9900099273974` |
| `payment/status-handler.php` | `c0d7c5a1…e319` | `4590ed09ab43db355718f1169807dd5356f81edec7684c49fa54856e7cbf2c8a` |

warganet (sebelum → sesudah deploy audit58):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| `paylist/paylist_match.php` | `349ae421…e11c` | `4ed0e18e259b65d9997af49fc3b599bd9f32fa30ef4863f31c1acfe43581c828` |
| `paylist/paylist_apply.php` | `c9f6a3f9…1db7` | `ecd31564d8a80babdd2ede0b718141303f8232a7c8cca193b25822a10f6a913e` |
| `paylist/callback_alloc.php` | `259247c3…0aea0f` | `492aa2c32e573a2eb291c3dacc03c07031e63cdc25d25618b59ff048e7cf2619` |
| `payment/kode_unik_alloc.php` | `e8b81adb…913f` | `0d78ee16cafee43be328fb882ae79ff4478e7878d76042289f402a5e454daf60` |
| `payment/Tripay.php` | `51eaf797…ef01` | `6b26f5a571b483546b605bc4071a9c64dcbb16bf18e6f5269726aa309ae1c66b` |
| `payment/status-handler.php` | `6bc24cac…1038` | `59dd362b81621197ef9431c38360ff0d1441b8e877f88ecfd4b77f9c110c4e68` |
| `payment/checkout.php` | `6634c83b…ae43` | `f0551d651d776d74cd92ae85d7688c938f50dfc78bd7049f15c4057bafe62b5f` |

Catatan perubahan sesudah deploy: pekerja paralel D36 mengubah
`bayarQR/qris_match.php` deV2 (hash akhir `3bd122b4…508`) dan
`payment/kode_unik_alloc.php` warganet (hash akhir `d1af6a5f…816d2`)
di atas versi audit58; fungsi temporal audit58 terverifikasi tetap ada di
kedua versi akhir. Hash lain sama dengan tabel pada cek akhir.

Bug harness yang ditemukan dan diperbaiki di kode: `bind_param` checkout-bind
11 tipe untuk 10 variabel → `'ssssisiiss'` kedua billing (redeploy assert
hash + backup bindfix); namespace `Midtrans` handler warganet memakai
`DateTimeImmutable` tanpa `\` → diperbaiki (hash status-handler di atas
adalah hasil perbaikan itu).

## 6. Harness

Fixture sintetis sendiri, dibersihkan; WA diarahkan stub mati, tidak ada
kirim live; signature dihitung dari konfigurasi DB staging di dalam harness,
secret tidak dicetak.

- **deV2: 34 PASS / 0 FAIL** (`audit58-work/logs/harness-dev2.log`).
  Temporal: A1 kosong karantina + force-match berbukti settle tepat sekali;
  A2 invalid karantina; A3 masa depan karantina; A4 offset `+07:00`
  postdated karantina; A4b `Z` settle sah; A5 kosong + binding checkout
  persis settle; A6 binding target lain tidak menyelamatkan (alasan log
  sebenarnya repost `receipt_ref` terpakai A5, dicatat jujur); R1 alloc-lahir
  nyata alokator (kode 23, baris generasi `alloc` nominal persis, event
  sesudah alloc settle tepat sekali); R2 release/reissue nominal sama:
  event sebelum B lahir karantina nol kredit, R2b delayed tanpa `notif_time`
  karantina. Callback lewat `qris_cb_settle()` langsung: C1 tanpa binding
  karantina; C2 +10.000 karantina, persis settle, duplikat tanpa kredit
  kedua; C3 +1/USD/currency hilang/merchant beda/akun terkonfigurasi
  kosong/akun binding beda semua karantina lalu callback benar settle; C4
  referensi berubah karantina; C5 klaim lama 7200 detik: `paid_at` sebelum
  klaim karantina, sesudah klaim settle tepat sekali; C6 gross-up +1
  karantina, persis settle; C7 EXPIRED eligible D36 settle (perilaku staging,
  kebijakan pending owner).
- **warganet: 35 PASS / 0 FAIL** (`audit58-work/logs/harness-wg.log`).
  Skenario cermin deV2; callback Midtrans lewat handler asli subprocess
  dengan stub SDK Notification (SDK asli memanggil api.midtrans.com, DNS
  container mati; signature tetap diverifikasi handler terhadap server key
  DB), Tripay lewat HTTP asli `php -S` lokal. R1 alloc-lahir nyata via
  `warganet_alokasi_kode_unik()`; R2 release nyata via
  `warganet_guard_reaktivasi()`, tombstone guard menutup nominal reissue
  (kandidat 0) sehingga delayed tanpa `notif_time` tidak settle.
- Alloc-lahir: deny-list meta disegarkan sesaat hanya untuk harness lalu
  `synced_at` dipulihkan persis (deV2 `2026-12-11 08:04:01` → sama). Bukan
  sinkronisasi deny-list produksi; snapshot tidak menjadi segar secara sah.
- Run gagal awal dicatat jujur: deV2 fatal `notif_time` NULL (kolom NOT
  NULL), fatal bind_param, 3 FAIL `paid_at` harness sebelum binding; warganet
  run awal 27 PASS dengan FAIL guard deny basi, DNS Midtrans, EXPIRED tanpa
  snapshot merchant, dan fatal cleanup pelanggan; run berikutnya 28/7
  (namespace handler, tombstone R2b, snapshot C7) lalu 34/1, final bersih
  35/0 sesudah perbaikan penyebab sebenarnya, tanpa melemahkan assertion
  keamanan.

## 7. Immutability DB

Trigger terpasang kedua billing sesudah harness fungsional bersih:
`trg_a58_gen_upd`/`trg_a58_gen_del` (ledger generasi append-only),
`trg_a58_cb_del` (binding tidak dapat dihapus), `trg_a58_cb_upd` (settled
tidak berubah state/amount_paid; account/provider/ref/hash/origin/currency/
merchant_account/created_at immutable; target/pelanggan/base/expected hanya
diisi dari NULL). Harness immutability: **11 PASS / 0 FAIL kedua billing**
(UPDATE/DELETE generasi ditolak SQLSTATE 45000 dan baris utuh; retarget/
nominal/akun binding ditolak; DELETE binding ditolak; transisi sah
checkout→quarantined tetap boleh). Residue: 1 baris binding fixture
`A58-IMMUT-*` per billing tertinggal append-only karena DELETE ditolak;
keadaan akhir callback allocations = 1 baris `quarantined` per billing.

**Residual privilege jujur:** user aplikasi staging (`dev2_stg@%`,
`warganet_stg@172.%`) memegang ALL PRIVILEGES termasuk DROP TRIGGER/ALTER/
DROP. Trigger adalah penghalang jalur aplikasi/kode, bukan batas privilege
sejati terhadap user DB itu sendiri. Pemisahan privilege sejati memerlukan
restrukturisasi grant atau user/DB ledger terpisah dan keputusan owner;
grant tidak diubah di sini karena risiko mengganggu pekerja paralel/migrasi.
Jangan klaim immutability privilege DB tertutup.

## 8. Keadaan akhir dan residual

- Smoke akhir: root 302 dan notify GET 405 kedua staging; callback deV2
  payload kosong 400.
- 918/919/920 utuh awal/akhir kedua billing. Antrean akhir sama probe awal:
  deV2 effect 0 alert 42; warganet effect 0 alert 38. Fixture harness bersih
  (sisa 0); ledger generasi berubah oleh aktivitas pekerja paralel di antara
  probe dan cek akhir, bukan diklaim tetap.
- Residual: (1) QRIS tanpa `notif_time`/binding → karantina operator
  (mayoritas log staging); (2) checkout Tripay legacy belum terwire,
  callbacknya karantina; (3) jendela 600 detik manual claim
  (`qris_manual_claim_plant`/`paylist_manual_claim_plant`) masih ada,
  keputusan owner lama di luar scope callback; (4) fee kanal selain gross-up
  QRIS/aritmetika Tripay dapat karantina sampai jadwal fee exact
  dikonfigurasi; (5) `paid_at` hilang + klaim lama = karantina; (6)
  privilege DB belum terpisah; (7) regresi kanonis penuh dan HTTP notify
  terautentikasi E2E tidak dijalankan pekerja ini; (8) kebijakan EXPIRED
  pending owner; (9) port produksi belum aman dan butuh otorisasi terpisah.

Artefak: `~/workspace/pl28d-work/mvp-p1/audit58-work/` (harness, patch,
migrasi, trigger, log). Status tetap **PARTIAL / RELEASE HOLD**.
