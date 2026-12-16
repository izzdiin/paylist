# Audit74 Worker C — Perbaikan registrasi: regex kanonis full-string + tolak overflow katalog/dropdown (staging deV2 saja)

**Tanggal:** 16 Desember 2026, ±10:41–10:44 WIB. **Worker C Audit74.**
Acuan: `audit74-registrasi-kohort.md` §5 FAIL 1–2. **Staging deV2
saja** (stbjkt, container `deV2` :4600, DB `deV2`): produksi
**tidak dimutasi dan tidak disentuh** worker ini, tanpa publish
GitHub, merge, pilot, rilis, capture, replay, kirim live, atau
charge. Log **918/919/920 lestari** `match_status=logged`,
`amount=NULL`, `applied_at=NULL` awal–akhir; **containment ON**
tidak diubah (`bayarQR/qris_match.php` hash tetap `decb05c4…`),
checkout Midtrans **OFF** (`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`
terverifikasi awal–akhir), `min_writer_version=1`, D35 utuh
(alert `enabled=0`, antrean historis 42 digest `0ffc7e7e…`
identik awal–akhir). Status tetap **HOLD preflight, bukan RELEASE
APPROVED**; laporan ini bukan izin port/merge/pilot.

**Hasil persis: harness terarah + regresi terdampak 71 PASS /
0 FAIL; E2E POST sesi operator + publik tanpa captcha terverifikasi
DB 8 PASS / 0 FAIL; freeze deV2 baru 31/31 OK.** Deploy 1 berkas
lewat wrapper resmi `paylist-staging-deploy.sh` generation
**13380**, DEPLOY-OK, fence bersih, backup `.bak` di luar webroot
`/usr/local/app/deV2/backup-audit74-20261216/` (dir mode 700,
`.bak` mode 600, hash backup = basis Audit73 persis).

| Berkas | SHA256 sebelum → sesudah |
|---|---|
| `functions/router_scope.php` | `4941e9aad8133a564e8c51993194f3e7e046b7de2f5b379d13f004db02336202` → `24e48d0e269ae3e328210da5d9c4af74966ed4ebb31be729bd3a8650753d5841` |

Mode/owner live 644 www-data:www-data, `php -l` bersih di
container (patch + harness + verify). Berkas caller
`regist/index.php` (`98b97d50…`) dan `regist/proses_registrasi.php`
(`43fd9acc…`) tidak diubah. **Freeze deV2 terdampak**: manifest
31 berkas Audit73 (`b25183bf…`) dengan tepat 1 hash di atas
diganti → freeze baru
**`57ee5f8898492b48aca3bda8f482e47d96968ca337a4d3369c8d1060bd8da35c`**,
`sha256sum -c` live 31/31 OK sesudah uji. Source final + diff
(`patch.diff` sha256 `9eab08b6…`) + alat uji di
`audit74-fix-work/`, log di `audit74-fix-work/logs/`
(`deploy.log`, `drive.log`, `freeze.log`), tidak diterbitkan.

## 1. Perbaikan

Satu helper kanonis bersama di `functions/router_scope.php`,
dipakai ketiga titik yang sebelumnya memakai pola lama
`/^(0|[1-9][0-9]*)$/` (comment katalog di
`rs_registrationPlanPrice()`, POST tagihan/biaya di helper yang
sama, dan `rs_registrationCatalogOptions()` untuk dropdown):

```php
function rs_registrationCanonicalAmount($v): bool
{
    return is_string($v) && preg_match('/\A(0|[1-9][0-9]{0,7})\z/', $v) === 1;
}
```

- `\A…\z` menuntut seluruh string: newline/CRLF akhir
  (`"159000\n"`, `"0\n"`) kini ditolak, menutup FAIL 1 (pola lama
  tanpa modifier `D` menerima newline final). POST tidak di-trim.
- Maksimum 8 digit menolak nominal **>99.999.999** sebelum cast
  `(int)`, selaras batas `decimal(10,2)` proforma/payment
  (99.999.999,99): katalog `100000000` dan katalog 20 digit
  (sebelumnya jenuh ke `PHP_INT_MAX`) kini ditolak helper **dan**
  tidak ditawarkan dropdown publik maupun operator, menutup
  FAIL 2. Batas tepat `99999999` tetap diterima.
- Perilaku lama yang dipertahankan dan dicatat: comment katalog
  masih di-`trim` tepi sebelum pola `\A…\z` (spasi/newline tepi
  katalog diterima, seperti dicatat Audit74 §5); comment
  multi-baris internal ditolak (terbukti harness). Harga/biaya
  yang ditulis tetap nilai server; aturan biaya Family 3Mbps
  350000 / selain itu 0 tidak berubah.

## 2. Uji terarah ulang + regresi terdampak (71/0)

Harness segar `harness-a74.php` di container deV2, snapshot
awal–akhir identik (alert/918–920/counts pelanggan 80 /
proforma 415 / task 23 / katalog 12 / checkout/min/containment/
hash):

- **Unit kanonis:** terima `0`, `1`, `159000`, `350000`,
  `99999999`; tolak newline akhir tagihan dan biaya, CRLF,
  newline depan, spasi tepi, `+159000`, nol depan, desimal,
  negatif, kosong, `100000000`, `9223372036854775807`,
  `…808`, 20 digit, null, array, int bukan string.
- **Helper harga:** publik Promo 50Mbps `159000`/`0` normal ok;
  tolak tagihan/biaya newline akhir, CRLF, overflow 9 digit /
  PHP_INT_MAX / 20 digit untuk tagihan maupun biaya, tamper `1`,
  negatif, desimal, unknown, Free publik, ISOLIR operator,
  biaya tamper; operator Free Rp0 tetap ok.
- **Katalog overflow fixture dalam transaksi, rollback bersih:**
  fixture `A74-OVERFLOW=100000000` dan
  `A74-HUGE=99999999999999999999` ditolak helper walau POST sama
  persis, dan **tidak ditawarkan** dropdown publik maupun
  operator; fixture batas sah `A74-MAXOK=99999999` diterima
  helper dan ditawarkan; comment multi-baris ditolak. Sesudah
  rollback katalog kembali 12 baris, dropdown publik kembali
  tepat 8 paket jual (Promo 50Mbps, 25Mbps, 15Mbps, Promo
  75Mbps, Promo 125Mbps, 50Mbps, 100Mbps, Family 250), operator
  9 termasuk Free 50Mbps.
- **Regresi terdampak lain di berkas yang sama:** allowlist
  publik tepat `BANGKA`, publik BANGKA ok / `zdin` ditolak /
  `__default__` ditolak, publik tanpa captcha dan username sesi
  palsu ditolak, normalisasi telepon, GET_LOCK registrasi
  serial antar-koneksi lalu lepas bersih.

## 3. E2E POST (verify 8/0) + render live

Render live `GET /regist/index.php` 200: dropdown tepat router
`BANGKA` + 8 paket jual di atas. POST
`regist/proses_registrasi.php` sesi operator fixture
(router POST `zdin` diabaikan, terkunci sesi BANGKA):

| POST | Hasil |
|---|---|
| tamper `tagihan=1` | **422**, tanpa INSERT |
| `tagihan="159000\n"` | **422**, tanpa INSERT |
| `biaya_instalasi="0\n"` | **422**, tanpa INSERT |
| overflow `tagihan=100000000` | **422**, tanpa INSERT |
| **normal Promo 50Mbps staging `tagihan=159000`, biaya 0** | **200 Registrasi berhasil**, tepat 1 pelanggan + 1 proforma `layanan=Promo 50Mbps`, `tagihan=159000`, `biaya_instalasi=0`, router BANGKA |
| publik tanpa captcha, nominal normal | **422** captcha, tanpa INSERT |

Fixture dibersihkan (pelanggan/proforma/task/report/user);
counts kembali persis awal 80/415/23, katalog 12, audit_log
fixture append-only 1 hanya dihitung. Smoke akhir root 302 /
regist 200 / notify 405, intent deploy absen.

**Catatan smoke hari-H v2New (dari Audit74 §1, produksi tidak
dibaca ulang worker ini): harga katalog produksi Promo 50Mbps =
169000**, bukan 159000 fixture staging di atas. Smoke port
dalam jendela wajib mengharapkan 169000 dan memasang
`REGISTRASI_PUBLIK_ROUTER=BANGKA` produksi lebih dulu (gerbang
Audit74 §2, belum terpasang di produksi per Audit74).

## 4. Matriks PASS / FAIL / NOT RUN

| Butir | Status | Bukti |
|---|---|---|
| Pola kanonis `\A…\z` tagihan/biaya, tolak trailing newline | **PASS** staging | unit + helper + E2E POST newline tagihan/biaya 422 |
| Tolak nominal >8 digit / >99.999.999 di helper katalog | **PASS** | fixture katalog 100000000 + 20 digit ditolak walau POST sama; batas 99999999 diterima |
| Katalog overflow tidak ditawarkan dropdown | **PASS** | dropdown publik+operator tanpa overflow/huge; render live 8 paket |
| POST normal Promo staging 159000 sukses | **PASS** | E2E 200, 1 pelanggan + 1 proforma harga server, cleanup counts persis |
| Tamper ditolak | **PASS** | E2E tamper/overflow 422 tanpa INSERT; harness matriks tamper |
| Backup `.bak` luar webroot + deploy wrapper resmi | **PASS** | generation 13380 DEPLOY-OK, backup hash basis Audit73, dir 700/.bak 600 |
| Regresi terdampak + freeze baru manifest hash | **PASS** | harness 71/0, verify 8/0, freeze `57ee5f88…` 31/31 OK |
| Regresi kanonis deV2 503 suite lama | **NOT RUN** | artefak suite lama gagal pemeriksaan risiko eksekusi di sesi worker ini sehingga tidak diekstrak/dijalankan; diganti harness terdampak segar di atas. Rerun kanonis lewat jalur yang disetujui perlu diputuskan parent/owner bila disyaratkan sebelum port |
| 918/919/920 + containment ON + checkout OFF + min=1 + D35 | **PASS** lestari | snapshot identik awal–akhir, qris_match `decb05c4…`, checkout 0, min 1, alert enabled=0/42 digest `0ffc7e7e…` |
| Produksi tidak dimutasi | **PASS** | hanya staging deV2; harga produksi 169000 dicatat dari Audit74 untuk smoke hari-H |
| Port produksi | **BLOCKED** jendela/gerbang lain | allowlist produksi BANGKA + smoke 169000 + keputusan rerun kanonis; bukan RELEASE APPROVED |

Rollback bila diperlukan: di bawah flock+intent wrapper dan
fence absen, salin kembali
`/usr/local/app/deV2/backup-audit74-20261216/router_scope.php.bak-20261216-audit74`
(hash `4941e9aa…`) ke `functions/router_scope.php` mode 644
www-data:www-data, smoke regist 200 / notify 405, verifikasi
918/919/920 `logged`. Rollback mengembalikan kedua FAIL
Audit74 §5, jadi hanya untuk keadaan darurat staging.

Kesimpulan: kedua FAIL terarah Audit74 §5 tertutup di staging
deV2 dengan freeze baru `57ee5f88…`. Tersisa gerbang hari-H
v2New yang sudah tercatat (allowlist produksi BANGKA, smoke
Promo 50Mbps **169000**) dan keputusan rerun regresi kanonis
503; bukan pekerjaan staging tambahan untuk butir regex/
overflow ini, dan bukan izin merge/pilot/port.
