# Audit75 Worker D — Diff registrasi final tersanitasi + manifest freeze deV2 `57ee5f88…` terverifikasi tepat satu berkas, regresi terarah staging 71/0 segar, produksi read-only Promo 169000 + allowlist BANGKA belum terpasang; regresi kanonis 503 NOT RUN

**Tanggal:** 16 Desember 2026, ±14:08 WIB. **Worker D Audit75.**
Acuan: review independen Audit74 `7762238010` (publish diff
final tersanitasi + manifest penuh; regresi terarah diterima
bersyarat diff tepat satu berkas/manifest + uji caller
terdampak; kanonis 503 hanya lewat harness ter-review yang
tersedia aman, jangan bypass restriksi keamanan eksekusi,
jangan jadikan suite redundan blokir WG; diff persis tak
terverifikasi = gate kode v2New HOLD). **Tanpa mutasi
produksi**, tanpa pelanggan nyata/WA/charge/replay, tanpa
publish GitHub/merge/pilot/port/capture. Query produksi
read-only dalam transaksi READ ONLY diakhiri ROLLBACK.
Status tetap **HOLD preflight, bukan RELEASE APPROVED**;
laporan ini bukan izin port/merge/pilot.

Berkas siap publish yang disiapkan worker ini di
`~/workspace/pl28d-work/mvp-p1/`:

| Berkas | SHA256 |
|---|---|
| `audit75-registrasi-diff.md` | `4e71bb8be6fc29d4282e367acc5b23b4339b7c1d797c9eaf746d77d2a796cdbd` |
| `audit75-manifest-deV2.txt` (31 berkas, hash per berkas) | `57ee5f8898492b48aca3bda8f482e47d96968ca337a4d3369c8d1060bd8da35c` |
| `audit75-registrasi.md` (ini) | lihat laporan worker |

## 1) Diff persis satu berkas — PASS terverifikasi

- Berkas berubah tepat satu: `functions/router_scope.php`
  `4941e9aad8133a564e8c51993194f3e7e046b7de2f5b379d13f004db02336202`
  → `24e48d0e269ae3e328210da5d9c4af74966ed4ebb31be729bd3a8650753d5841`.
  Caller `regist/index.php` (`98b97d50…`) dan
  `regist/proses_registrasi.php` (`43fd9acc…`) tidak diubah.
- Diff tersanitasi digenerate ulang dari berkas basis + final
  Audit74 (header `a/functions/router_scope.php` →
  `b/functions/router_scope.php`, tanpa path lokal/host),
  ter-apply bersih `patch -p1` ke basis dan menghasilkan hash
  final persis di atas. Isi: helper bersama
  `rs_registrationCanonicalAmount()` pola full-string
  `/\A(0|[1-9][0-9]{0,7})\z/` menggantikan
  `/^(0|[1-9][0-9]*)$/` di comment katalog, POST
  tagihan/biaya, dan dropdown — menolak newline/CRLF akhir
  dan nominal >99.999.999 sebelum cast.
- Manifest freeze sebelumnya Audit73
  `b25183bf1d03df111f854f65d24c732961675816c257080a83a018bb6d64cc65`
  vs freeze baru `57ee5f88…`: sama-sama 31 berkas, diff
  manifest tepat **satu baris** (hash `router_scope.php`);
  30 hash lain identik.
- `sha256sum -c` manifest atas webroot staging deV2 live
  (stbjkt, container `deV2`): **31/31 OK**, rc=0.
- Scan secret diff tersanitasi + manifest: **0 kemunculan**
  pola password/secret/token/api-key/private-key/bearer,
  0 path lokal/host, tanpa data pelanggan.

Karena diff persis terverifikasi, syarat review untuk regresi
terarah terpenuhi; gate kode v2New tidak HOLD atas alasan
diff. Gerbang hari-H lain (allowlist produksi, smoke 169000,
jendela) tetap berlaku, §3.

## 2) Regresi terarah caller terdampak staging deV2 — PASS 71/0 segar

Harness registrasi yang ada (`harness-a74.php` Audit74)
dijalankan ulang segar di container deV2 16 Desember 2026
14:08 WIB: **71 PASS / 0 FAIL**, rc=0. Cakupan: unit kanonis
(terima `0`/`159000`/`99999999`; tolak newline/CRLF akhir,
spasi tepi, plus, nol depan, desimal, negatif, 9 digit,
PHP_INT_MAX, 20 digit, null/array/int), helper harga
(normal Promo staging 159000 ok; tolak newline/overflow/
tamper/unknown/Free publik/ISOLIR operator; operator Free
Rp0 ok), fixture katalog overflow dalam transaksi +
rollback bersih (overflow/huge ditolak helper dan tidak
ditawarkan dropdown publik/operator, batas 99999999
ditawarkan), allowlist publik tepat `BANGKA` (`zdin` dan
`__default__` ditolak), captcha/sesi, normalisasi telepon,
GET_LOCK serial antar-koneksi lalu lepas bersih.
Snapshot awal–akhir identik: pelanggan 80 / proforma 415 /
task 23 / katalog 12, 918/919/920 `logged`
`amount=NULL` `applied_at=NULL`, alert `enabled=0` antrean
42 digest `0ffc7e7e…`, checkout Midtrans OFF, `min=1`,
containment `qris_match.php` `decb05c4…`, hash
`router_scope.php` final. Render live `GET /regist/index.php`
200: tepat router `BANGKA` + 8 paket jual. Fence/intent
deploy absen. E2E POST Audit74 8/0 tidak diulang worker ini
(tidak membuat pelanggan fixture baru); bukti Audit74 tetap
acuan untuk jalur POST.

**Regresi kanonis deV2 503: NOT RUN.** Runner lama di host
gagal pemeriksaan risiko eksekusi pada sesi ini, sehingga
tidak diekstrak/dijalankan dan restriksi tidak dibypass,
persis instruksi review. Sesuai review, suite redundan ini
bukan blokir WG dan regresi terarah di atas diterima untuk
perubahan regex sempit ini bersyarat diff satu berkas yang
sudah terverifikasi §1. Regresi 503/0 sebelumnya atas freeze
lama `b25183bf…` tidak diklaim berlaku atas freeze baru.

## 3) Produksi read-only: Promo 169000 PASS, allowlist BANGKA belum terpasang

Container produksi `v2New` stbjkt, transaksi READ ONLY +
ROLLBACK, tanpa mutasi/pelanggan/WA/charge:

- Katalog `pppoe`: `Promo 50Mbps` comment **`169000`** tepat
  satu baris — smoke hari-H v2New wajib mengharapkan 169000,
  bukan 159000 staging. **PASS**.
- Tabel router produksi: tepat dua baris legacy BANGKA
  id 1 dan 2, tidak diubah. **PASS** keadaan.
- Allowlist: env container `REGISTRASI_PUBLIK_ROUTER`
  **ABSEN** dan kunci itu tidak ada di
  `/usr/local/app/v2New/.env` (grep nama kunci = 0, mode 600).
  Port apa adanya = registrasi publik fail-closed semua
  router. Gerbang hari-H tetap: pasang
  `REGISTRASI_PUBLIK_ROUTER=BANGKA` eksplisit sebelum port,
  verifikasi render publik tepat BANGKA + 8 paket dan POST
  router lain/`__default__` ditolak tanpa pelanggan nyata.
  Worker ini tidak memasangnya (mutasi produksi di luar
  jendela). **Gerbang hari-H, bukan PASS terpasang.**
- Hash registrasi produksi masih kode lama
  (`router_scope.php` `98f35245…`, `regist/index.php`
  `57a2ccee…`, `proses_registrasi.php` `55464b41…`) — port
  BLOCKED jendela. 918/919/920 produksi lestari `logged`,
  `amount=NULL`, `applied_at=NULL`.

## 4) Matriks PASS / FAIL / NOT RUN

| Butir | Status | Bukti |
|---|---|---|
| Diff final tersanitasi siap publish | **PASS** | `audit75-registrasi-diff.md` `4e71bb8b…`, header a/b tanpa path lokal |
| Manifest penuh freeze deV2 baru | **PASS** | `audit75-manifest-deV2.txt` `57ee5f88…`, 31 berkas hash per berkas, live 31/31 OK |
| Diff persis satu berkas vs freeze sebelumnya | **PASS** | diff manifest 1 baris `router_scope.php` `4941e9aa…`→`24e48d0e…`; patch apply = hash final persis |
| Scan secret diff + manifest | **PASS** | 0 kemunculan pola secret, 0 path lokal/host |
| Regresi terarah caller terdampak deV2 | **PASS segar** | harness registrasi 71/0, snapshot identik, render BANGKA+8 paket |
| Regresi kanonis deV2 503 freeze baru | **NOT RUN** | runner lama gagal cek risiko eksekusi; tidak dibypass; bukan blokir WG per review |
| E2E POST registrasi | **NOT RUN ulang** | bukti Audit74 8/0 tetap acuan; worker ini tanpa pelanggan fixture baru |
| Promo 50Mbps produksi 169000 | **PASS read-only** | katalog produksi tepat `169000` |
| Router BANGKA produksi id 1+2 | **PASS read-only** | dua baris legacy utuh |
| Allowlist BANGKA produksi terpasang | **FAIL/belum — gerbang hari-H** | env + .env absen = fail-closed; wajib pasang sebelum port di jendela |
| 918/919/920 + containment + checkout OFF + min=1 + D35 | **PASS lestari** | staging snapshot + produksi read-only |
| Mutasi produksi / pelanggan nyata / WA / charge / replay | **PASS tidak dilakukan** | READ ONLY + ROLLBACK; staging fixture transaksi rollback |

Kesimpulan: syarat publish diff/manifest dan regresi terarah
review `7762238010` untuk perubahan regex kanonis terpenuhi
dengan bukti segar; gate kode v2New tidak HOLD atas alasan
diff. Tersisa gerbang hari-H yang sudah tercatat (allowlist
produksi BANGKA + smoke 169000 dalam jendela v2New sesudah
Warganet terverifikasi) dan regresi kanonis 503 NOT RUN yang
menurut review bukan blokir WG. Bukan RELEASE APPROVED,
bukan izin merge/pilot/port/capture.
