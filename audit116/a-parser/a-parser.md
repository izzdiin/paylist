# Audit116 leg A — parser exact package (paylist_match/qris_match)

Tanggal: 23 Des 2026 WIB. Status keseluruhan tetap
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi/diprobe; tanpa
merge/pilot/capture/replay/dispatch/staging apply/publish.
Menjawab re-audit audit115 `review-7979350700` poin 3
bagian parser substring.

## Desain sempit (2 berkas, 1 baris logika per berkas)

Basis: kandidat terpin `b-composed/base/candidate/final`
(`paylist_match.php` `b98c2064…`, `qris_match.php`
`52c85b43…`, manifest kandidat 28 entri `68f0ea0a…`).
Satu-satunya situs substring di kedua tree kandidat:
`paylist_receipt_ref()` dan `qris_receipt_ref()` memakai
`stripos($pkg,'shopeepay')`. Diganti exact:

```php
if (trim((string)$pkg) === 'com.shopeepay.merchant.id') {
```

- Exact, case-sensitive, hanya package merchant
  disetujui `com.shopeepay.merchant.id` (selaras
  `provider_packages` v2 audit115
  `shopeepay=[com.shopeepay.merchant.id]`).
- `trim` hanya whitespace tepi (didokumentasikan di
  komentar kode); whitespace internal, consumer
  `com.shopeepay.id`, spoof substring
  (`evil.shopeepay.merchant.id`,
  `com.shopeepay.merchant.id.evil`), unknown, dan
  uppercase tidak melahirkan `shopee:<digit>`.
- Logika sesudahnya tidak berubah: tepat satu deretan
  digit unik ≥12 sesudah kata `transaksi`; ambigu =
  null. Parser lain tidak direfaktor.
- Konsekuensi: receipt kanonis tidak lagi lahir dari
  package tak terdaftar di hulu, melengkapi gate
  provenance audit115 yang sebelumnya hanya menahan
  release manual atas receipt spoof/konsumen. Event
  non-exact tetap tercatat log tanpa receipt_ref
  (jalur sidik/karantina existing), bukan dibuang.

## Berkas final + hash SHA-256

- `final/paylist/paylist_match.php`
  `61e93009eaaf6f3803c987437e0646bf364f0d2e236e30c1871501737a2d83d4`
- `final/bayarQR/qris_match.php`
  `f3a5239d91c420a92815b0de0bf6c81f7a36720daecab94036216db79880fd58`
- `patch-paylist_match.diff`, `patch-qris_match.diff`
  (diff vs basis kandidat, masing-masing 1 hunk).
- `php -l`: tidak ada php lokal VM; lint kedua berkas
  di dalam tree composed iso laptopgrt2 pada leg C
  (lihat `../c-smoke/c-smoke.md`, cek lint tree).

## Verifikasi runtime

Diuji end-to-end via notify HTTP kedua tree pada
bounded combined smoke leg C (satu build composed):
exact merchant lahir `shopee:<digit>` di WG+v2;
consumer/spoof-prefix/spoof-suffix/unknown/uppercase
nol receipt_ref di WG+v2. Angka aktual di c-smoke.md.

## Residual / NOT RUN jujur

- Masuk manifest composed audit116 leg B
  (71 berkas), belum apply staging/produksi; config
  `provider_packages` staging/produksi tetap urusan
  GO terpisah, fail-closed sampai diprovisi.
- Package merchant masa depan yang sah harus ditambah
  eksplisit di kode+config bersamaan; tidak ada
  allowlist dinamis parser (sengaja, sempit).
- Device g57 aktual/rute live tidak diuji.
