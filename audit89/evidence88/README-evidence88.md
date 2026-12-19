# Audit89 bagian D — publish evidence Audit88 (siap koordinator, belum dipublish)

Tanggal: 18 Des 2026. Sumber: `audit88-work/` (top-level).
Tujuan: `audit89-work/evidence88/`. Produksi tidak disentuh;
tidak ada publish/post dari bagian ini.

## Isi (35 berkas salinan verbatim + README + manifest)

- Log mentah (21): `audit88-harness-final.log`,
  `audit88-harness-run1..5.log`, `parity-run1..12.log`,
  `drill-20261218-090618.log`, `drill-20261218-090833.log`,
  `drill-restore.log`. Run gagal dipertahankan apa adanya.
  Final: provisi `AUDIT88 PASS=49 FAIL=0`, paritas
  `AUDIT88-PARITY PASS=27 FAIL=0` (`parity-run12.log`),
  drill `HASIL_DRILL_MEKANIK=PASS` (`drill-restore.log`).
- Harness/runner/generator (8): `audit88-harness.php`,
  `audit88-run.sh`, `audit88-gen-config.py`,
  `parity-harness.php`, `parity-run.sh`, `build-parity.py`,
  `drill-restore.sh`, `parity-manifest-final.txt`.
- Patch (1): `parity.patch`.
- Invarian/diff drill (5): `invariants-*.txt` (3, identik),
  `diff-source-*.txt` (2, kosong = persis).
- Berkas yang sudah ada di `audit88-publish/audit88/`
  (audit88.md, provisi/paritas/rute/drill .md, DDL, config
  contoh) tidak diduplikasi di sini, kecuali
  `parity-manifest-final.txt` untuk verifikasi tree final.
- Tree `final/` tidak disalin; isinya terwakili
  `parity.patch` + `parity-manifest-final.txt`.

Semua salinan verbatim: sha256 tujuan = sha256 sumber
(terverifikasi per berkas saat penyalinan). Hash yang sudah
dikutip dokumen Audit88 tetap cocok, antara lain
`audit88-harness-final.log` `b46515eb…`,
`parity-run12.log` `53451d96…`, `drill-restore.log`
`61a9eefc…`, `parity.patch` `60dce278…`,
`parity-manifest-final.txt` `2d15b306…`,
`parity-harness.php` `bd5b650a…`, `parity-run.sh`
`1aa16923…`, `build-parity.py` `ecbc827c…`.
Manifest lengkap: `evidence88-manifest-sha256.txt`
(`sha256sum -c` dari direktori ini; manifest tidak
mencantumkan dirinya sendiri).

## Sanitasi secret/customer — hasil scan 35 berkas

Tidak ada redaksi baru yang diperlukan; salinan verbatim
karena sanitasi sudah ada di sumber dan redaksi tambahan
akan memutus rantai hash yang dikutip Audit88.

- `REDACTED` sudah terpasang di sumber: 21 kemunculan di log
  (password hash `IDENTIFIED BY PASSWORD 'REDACTED'` di
  log provisi final/run1/run3/run4/run5 + `parity-run4.log`)
  + 2 di `audit88-run.sh` (sed penyaring `SHOW GRANTS`).
  `IDENTIFIED BY` non-REDACTED di semua log: **0**.
- Pola secret lain: **0** untuk private key, AWS key,
  GitHub token, Bearer, basic-auth URL, JWT, URL apa pun,
  WA JID, payload QRIS, NMID. Assignment password/secret/
  token literal yang ditemukan hanya: password fixture
  acak dari `openssl rand` (`pw()` di runner, drill),
  secret dari `getenv()` (parity-harness, gen-config),
  password salah sengaja fixture di `audit88-harness.php`,
  dan `csrf_token` fixture sesi di `parity-harness.php`.
  Tidak ada secret asli/produksi.
- Customer: tidak ada nama/telepon/email/alamat pelanggan
  asli. Telepon+email di `parity-harness.php` adalah
  fixture sintetis (domain `example.invalid`, nomor
  6280… fixture). Satu-satunya label pelanggan adalah
  invarian drill `dudin89049_*` (status/masa/poin + hitungan
  baris 0) — persis yang sudah tercantum di
  `drill-restore.md` terpublish Audit88, jadi bukan
  pengungkapan baru. Username sesi fixture operator di
  parity-harness adalah nama operator sendiri.
- IP: hanya loopback + privat container iso
  (172.21/172.22.*). Host `laptopgrt2` dan path
  `/root/audit88-drill/` sudah tercantum di dokumen
  terpublish Audit88. Long-hex yang ada adalah sha256/
  fingerprint TLS CA fixture iso, bukan kredensial.

## parity.patch — apply check PASS (basis rekonstruksi lokal)

Basis direkonstruksi di `/tmp/audit89-parity-applycheck`
(tidak menyentuh produksi/deV2 live), hash basis
terverifikasi sebelum apply:

- `bayarQR/notify.php` `447d681a…`, `qris_match.php`
  `7f907890…`, `qris_rematch.php` `140aca7c…`,
  `qris_apply.php` `115790f9…` (basis deV2 audit80/57
  sesuai `build-parity.py`).
- `paylist/release_authority.php` `e56021b5…`,
  `paylist/cross_receipt_guard.php` `321f0a4e…`
  (final audit87, cocok manifest audit87).

Hasil: `git apply --check -v parity.patch` rc=0,
`patch -p1 --dry-run` rc=0, lalu `git apply` rc=0 di tree
tmp. **14/14 berkas tersentuh** hasil apply cocok persis
sha256 `parity-manifest-final.txt` dan tree
`audit88-work/final/` (4 ubah bayarQR + 8 berkas baru
bayarQR + 2 ubah paylist).

Catatan untuk koordinator: `parity.patch` mengandung
**2 byte NUL** pada 2 baris terhapus `qris_match.php`
(string sentinel merchant basis deV2 memang mengandung
NUL literal; tree final sudah tanpa NUL). Patch tetap
apply bersih dengan git maupun GNU patch, tetapi
GitHub mungkin merendernya sebagai binary. Jangan
mengubah byte itu tanpa regenerasi patch + hash baru,
karena baris terhapus harus cocok persis dengan basis.

## alert_status — dependensi tree final: tidak ada

- `grep -rn alert_status` pada `audit88-work/final/`
  (25 berkas PHP), `parity.patch`, `parity-harness.php`,
  `build-parity.py`: **0 referensi**. Tidak ada
  require/include ke `alert_status.php`; daftar
  require/include tree final hanya menunjuk berkas di
  dalam tree + `../db_config.php`, `../csrf.php`,
  `../functions/{kontak,poin}.php`.
- `route_inventory.php` final juga tidak menyebut
  alert_status. Yang ada hanya `alert_worker.php`
  (hadir di tree) + tabel `qris_alert_config/outbox`.
- Kesimpulan: `alert_status.php` absent adalah residual
  kelengkapan terhadap manifest deV2 audit75
  (`bayarQR/alert_status.php` `b0cad04b…` di manifest itu,
  salinan lokal cocok-hash tidak ditemukan saat Audit88),
  **bukan** dependensi kode tree kandidat. Tidak diklaim
  lengkap untuk berkas itu; status NO-GO/HOLD Audit88
  tidak berubah oleh temuan ini.
