# Audit 48 — Verifikasi dan Penghapusan Fonnte Produksi v2New

Tanggal: 13 Desember 2026, ±18:02–18:30 WIB. Keputusan owner 13 Des 18:01 WIB:
produksi sudah memakai wa.netter.my.id, Fonnte lama tidak digunakan.
Cakupan: produksi v2New saja (stbjkt, container `v2New` :4660,
`/usr/local/app/v2New/html`). warganet tidak disentuh. Tidak ada posting
GitHub dari pekerjaan ini. Nilai token tidak dicetak di laporan ini.

Catatan kejujuran proses: probe verifikasi pertama redaksinya kurang ketat
pada satu baris header Authorization berkas regist, sehingga satu nilai
token lama sempat tampil di keluaran tool internal agen. Nilai itu tidak
diulang di laporan/bukti mana pun dan berkasnya sudah dihapus; token yang
pernah terekspos (promo member + regist) tetap disarankan dicabut/dirotasi
di sisi Fonnte oleh owner.

## Bukti verifikasi (sebelum penghapusan)

- Log akses container `v2New` diparse 110.379 baris, rentang 24 Okt–13 Des
  2026 (timestamp log UTC): `cust/in.php` 0 hit, `task/servicechange.php`
  0 hit, `regist/grup.php`/`grup_list.php`/`send_grup.php` 0 hit,
  `wa/import_session.php` 0 hit, `member/index_promonotif.php` 3 hit
  (terakhir 19 Nov), `member/index_trafik.php` 5 hit (terakhir 19 Nov).
  Halaman member live `member/index.php` bersih dari Fonnte sejak awal;
  dua halaman promo itu yatim (tidak dirujuk berkas live mana pun).
- Pemanggil kode: `cust/in.php` tidak dirujuk pemanggil mana pun (hanya
  komentar di `functions/poin.php`/`member/poin.php`); jalur manual live
  adalah `finance/in.php` (17 hit, terakhir 12 Des) yang sudah memakai
  gateway internal (`kontak_wa_endpoint()` + `getWaHeaders()`).
  `task/servicechange.php` dirujuk tombol approve di `task/index.php`
  (3 hit, terakhir 24 Okt) — fitur hidup, notifikasi WA-nya yang mati.
  Tiga berkas `regist/grup*` skrip mandiri tanpa sesi, tanpa pemanggil,
  mtime 2024, token hardcoded.
- Tabel `tokenwa` di DB `v2`: ada, kolom `id`+`token`, **0 baris**.
  Artinya V1 tidak pernah mengirim (guard `num_rows > 0`) dan V2 mengirim
  dengan token kosong. Jalur Fonnte terbukti mati di runtime, bukan asumsi.
- Cron host terkait v2New: `cronetter.php` harian 00:01 (notifikasi
  UNPAID/ISOLIR/SUSPEND lewat gateway internal), `trafik.php` tiap 5 menit,
  `cleanup_traffic_logs.php` 03:15. Tidak ada cron Fonnte.
- OTP login aktif lewat gateway internal: `member/login.php` memanggil
  `member_send_otp_wa()` di `member/otp_auth.php` → `WA_BASE_URL/send/message`
  (wa.netter.my.id) dengan header dari `wa/wa_config.php`; halaman login
  78 hit, terakhir 13 Des.
- Notifikasi pembayaran aktif lewat gateway internal: `finance/in.php`
  (manual) dan `bayarQR/qris_apply.php` (QRIS) memakai pola
  `kontak_daftar_wa()` + endpoint internal + catat ke tabel `report`.
  Container `wa-netter` log 7 hari 27.364 baris dengan aktivitas kirim.
  Sebutan "fonnte" di log container v2New: 0.

## Tindakan per item

Backup di luar webroot: `/usr/local/app/v2New-backups/20261213-audit48-fonnte/`
(mode direktori 700, berkas 600) untuk berkas non-token (V1, V2, V8, V9).
Berkas bertoken (V3–V7) tidak dibackup utuh; hash SHA-256 sebelum perubahan
dicatat di `hashes-before.txt` pada direktori backup yang sama.

- **V1 `cust/in.php` — PASS (dialihkan).** Blok tokenwa/API Fonnte diganti
  kirim gateway internal pola `finance/in.php`: `kontak_daftar_wa()`
  (SELECT ditambah `no_hp2`, jadi 2 penerima sesuai keputusan 12 Des),
  `WA_BASE_URL/send/message`, header `getWaHeaders()`, hasil dicatat ke
  tabel `report` dengan prepared statement yang sama seperti finance.
- **V2 `task/servicechange.php` — PASS (dialihkan).** Sama seperti V1 untuk
  satu penerima `$no_hp`; kegagalan curl tetap melempar exception sehingga
  transaksi rollback seperti perilaku lama.
- **V3 `regist/grup.php` — PASS (dihapus).** Skrip uji mandiri bertoken
  hardcoded, 0 hit, tanpa pemanggil. Smoke sesudah: 404.
- **V4 `regist/grup_list.php` — PASS (dihapus).** Sama seperti V3.
- **V5 `regist/send_grup.php` — PASS (dihapus).** Sama seperti V3.
- **V6 `member/index_promonotif.php` — PASS.** Entri promo bertautan
  `api.fonnte.com/send?...token=...` dicabut dari array `promos`; entri
  promo lain tetap.
- **V7 `member/index_trafik.php` — PASS.** Sama seperti V6.
- **V8 `member/login.php` — PASS.** Komentar "(GOWA, bukan Fonnte)" menjadi
  "(GOWA)".
- **V9 `wa/import_session.php` — PASS.** Komentar format sesi Fonnte
  diganti netral; logika tidak berubah.
- **D1 tabel `tokenwa` — PASS (di-drop).** Sesudah rujukan kode nol
  (grep live di bawah) dan isi terverifikasi 0 baris, `DROP TABLE tokenwa`
  dijalankan; verifikasi ulang: tabel tidak ada. Tidak ada nilai token
  yang hilang karena tabel kosong.

## Verifikasi sesudah

- `grep -R -I -i -E "fonnte|tokenwa"` pada seluruh html live v2New:
  **nol kecocokan**.
- `php -l` bersih untuk 6 berkas yang diubah; mode 644, terbaca www-data
  (pemilik www-data; dua berkas promo diselaraskan kepemilikannya).
- Smoke HTTP lokal :4660: `GET /` 302 ke login, `GET /member/login.php`
  200 (penanda OTP ada, tanpa fonnte), `GET /member/index_promonotif.php`
  dan `index_trafik.php` 302 ke login member, `GET /wa/import_session.php`
  200, `GET /bayar.php` 200, `GET /regist/grup.php` 404,
  `POST /bayarQR/notify.php` JSON `{}` tanpa secret **401**.
- Simulasi browser UI tersentuh (`~/workspace/tmp-mobile-check/a48-ui-sim.mjs`,
  Chromium file://): **13 PASS / 0 FAIL** — node --check semua blok script
  inline kedua halaman promo, promoText terisi tanpa tautan Fonnte,
  `closePromoBanner` (fungsi tetangga satu blok) jalan, render
  import_session, pageerror nol di semua halaman.

## NOT RUN / di luar cakupan

- Render terautentikasi halaman promo member: NOT RUN (tidak ada sesi
  member uji; halaman yatim dan 302 ke login terverifikasi).
- Kirim WA nyata lewat jalur alihan V1/V2: NOT RUN (memicu pembayaran/
  approve sungguhan di produksi tidak diizinkan; pola kirimnya persis pola
  finance/OTP yang terbukti aktif).
- Kirim OTP nyata: NOT RUN (mengirim WA sungguhan ke pelanggan).
- C1/C2 audit47 (salinan cutover + dump di
  `/usr/local/app/v2New/backup-cutover-20261024/`): tidak disentuh, di luar
  cakupan perintah ini; masih memuat rujukan Fonnte lama di luar webroot.
- Rotasi/pencabutan token Fonnte yang pernah terekspos (V3–V7): tindakan
  owner di sisi Fonnte, disarankan karena token pernah tampil di halaman
  member dan skrip regist tanpa guard.

## Hash SHA-256 sebelum perubahan (V1–V9)

- cust/in.php `34d841c86fcec8cd06e2cd0f75962b4fadaddfd4346825d24d782e5011b8bd09`
- task/servicechange.php `ce0e50a48e49df8762262062e588f783706f2ff76a5cd79de578b28059f74de4`
- regist/grup.php `185aa89730ac7d1a556c2f5b93510fd2aa038c1e7bcff140f1c8f352cddf3ffa`
- regist/grup_list.php `351a195bec416ed7c6dd11833070964d2f7b50d78fc174cc2c385380b1b52bdc`
- regist/send_grup.php `0ed8d194a96b9c5b255f01a7eb52f278aa43b56d0148b6127dde7d25d6f5e070`
- member/index_promonotif.php `2231f11cb0a20ddb16a51581e35aa5de6ac532cf9e95257f445109eba6e6c9e5`
- member/index_trafik.php `9ab1a20b14c10133164d6cfba8073b3c85cbefe0ab692ea7dba72ddf97677bb7`
- member/login.php `17c33397ca14b5460c58306d5b377853a1535572bf3342807c550dce4d442c9d`
- wa/import_session.php `dceca22b39e2dfd129a03607d33cb047d5efe6d828676cb25877232767ff8d9e`
