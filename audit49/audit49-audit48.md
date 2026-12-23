# Audit49 — sisa Audit48 staging (WG + deV2)

Tanggal: 13 Desember 2026, ±18:57–20:06 WIB. Cakupan: staging saja
(warganet-staging di laptopgrt2, deV2 di stbjkt) + pembacaan read-only
produksi untuk dependensi `tokenwa` v2New. Tanpa produksi baru, merge,
pilot, capture, replay, kirim live, dan tanpa posting GitHub.
Gateway WA pada semua fixture adalah stub loopback; tidak ada kirim ke
nomor pelanggan. Baris 918/919/920 terverifikasi utuh di kedua staging
(`logged`, `applied_at` NULL, 3/3) sebelum dan sesudah harness.

Catatan insiden proses: pada pekerjaan sebelumnya nilai token lama
sempat tampil di output tool internal. Nilai itu tidak dicatat di sini
dan tidak diulang; owner mengonfirmasi token provider lama sudah
dihapus/dicabut di sisi provider pada 13 Des 2026 18:48 WIB. Semua
pembacaan berkas lama pada pekerjaan ini diredaksi per baris penuh;
inventaris eksposur hanya memuat nama berkas dan hitungan.

## Ringkasan hitungan jujur

| Bagian | PASS | FAIL | NOT RUN |
|---|---:|---:|---:|
| Harness WG staging (servicechange, OTP, endpoint, Tripay) | 44 | 0 | 0 |
| Simulasi browser UI WG staging | 25 | 0 | 0 |
| Fixture deV2 | 19 | 0 | 0 (run antara 13/6, lihat bagian 3) |
| Eksposur backup/log + dependensi tokenwa + pemanggil endpoint | lihat rincian | 0 | scheduler MikroTik live WG (lihat NOT RUN) |

Run harness WG sebelumnya tercatat 22 PASS/20 FAIL; run antara sesudah
perbaikan pertama 25/19 lalu 38/6; run akhir 44/0
(`a49/wg-harness5.log`). Kegagalan antara tidak disembunyikan: akar
masalahnya di bawah.

## 1) Harness WG staging — 44 PASS / 0 FAIL

Perbaikan harness (assertion tidak dilemahkan; dua kasus ditambah):

- `ob_start()` di awal harness: `sessionCookie()` dipanggil sesudah
  `echo PASS`, sehingga `session_start()` gagal (headers sent) dan sesi
  admin tidak pernah tersimpan — semua kasus servicechange
  terautentikasi sebelumnya sebenarnya menguji jalur tanpa sesi.
- Berkas sesi fixture yang dibuat CLI sebagai root (mode 600) tidak
  terbaca Apache www-data; harness kini `chown www-data` + `chmod 666`
  khusus berkas sesi fixture acak itu, dan runner membersihkan
  `sess_a49*` sesudah run. Tanpa ini sesi admin dan sesi pending OTP
  hilang di sisi Apache.
- Endpoint terhapus di `/cron/*` menjawab **401**, bukan 404:
  `cron/.htaccess` menolak akses web ke direktori cron. Berkasnya
  sendiri terverifikasi tidak ada di webroot. Assertion dipertegas
  menjadi 401 fail-closed untuk `/cron/*` dan tetap 404 untuk endpoint
  terhapus lain.
- Kunci merchant Tripay dibaca dari tabel `tripay` (kolom
  `privateKey`), bukan `paymentGW` yang hanya berisi penanda metode.
  Nilai kunci tidak dicetak.
- Kasus ditambah: servicechange gateway sukses (commit + report
  `sent` + stub 1x) dan OTP gateway 500 (pesan gagal, kode tidak bocor
  di respons, stub 1x).

Perbaikan staging yang ditemukan harness:

- `.htaccess` webroot WG staging tertinggal mode 600 milik
  `warganet:www-data` sesudah run sebelumnya (runner memulihkan dari
  backup 600 dengan `cp -a`), sehingga Apache menjawab 403 untuk semua
  halaman. Diperbaiki ke mode 644 (backup `.bak` di luar webroot
  `backup-audit49-20261213/htaccess-600.bak`, mode 600) dan runner
  diperbaiki agar pemulihan `.htaccess` selalu berakhir mode 644.
  Sesudah perbaikan: `/` 302, `/member/login_otp.php` 200,
  `/cust/in.php` dan `/finance/in.php` 410, `/cron/wa_isolir.php` 401.
- Guard callback ganda Tripay (`payment/Tripay.php` baris 97) memakai
  `SELECT id FROM pemasukan`, padahal PK tabel itu `id_pembayaran`;
  di PHP 8.4 query itu melempar `mysqli_sql_exception` sehingga
  callback PAID bertanda tangan sah gagal sebelum settlement.
  Diperbaiki menjadi `SELECT id_pembayaran FROM pemasukan` (1
  kemunculan, backup luar webroot
  `payment__Tripay.php.pre-pk-fix.bak` mode 600, `php -l` bersih,
  mode berkas hasil 644, SHA-256 hasil
  `11613445ba17738fd3777654e0b29a4eb7cf7db1d9a703affb989e40590dd8bf`).

Hasil per kelompok (fixture sintetis, stub loopback 18098):

- servicechange: tanpa sesi redirect login + state utuh; gateway 500,
  respons malformed, dan timeout (durasi terbatas ±10 detik) semuanya
  tetap commit layanan+tagihan, task `Approved`, redirect sukses,
  report `FAILED` tercatat, stub kena tepat 1x; retry task yang sudah
  `Approved` tidak mengubah state dan tidak mengirim ulang; gateway
  sukses tercatat `sent`; layanan tidak ada tidak mengubah state dan
  tidak mengirim.
- OTP `member/login_otp.php`: minta OTP membuat baris, kode tidak ada
  di respons maupun tabel `report`; 5x salah membatalkan OTP; kode
  nomor lain ditolak (binding penerima); kedaluwarsa >300 detik
  ditolak dan baris dihapus; kode benar redirect index dan sekali
  pakai; pakai ulang ditolak; gateway 500 memberi pesan gagal tanpa
  membocorkan kode; jeda kirim 60 detik menolak kirim kedua tanpa hit
  stub.
- Endpoint terhapus fail-closed: `cust/save.php`, `finance/bill_wa.php`,
  `finance/bill_addproforma+wa.php`, `hotspot-review.rsc` = 404;
  `cron/wa_isolir.php`, `cron/wa-paid.php`, `cron/wa-unpaid.php`,
  `cron/status-fonnte.php` = 401. `cust/in.php` dan `finance/in.php`
  staging tetap 410 (Audit39).
- Cleanup fixture bersih; stub dimatikan dan koneksi sesudahnya
  ditolak; `.htaccess` pulih mode 644 tanpa `SetEnv` stub.

Catatan lama yang terlihat di respons callback: warning konstanta DB
terdefinisi ganda (`db_config.php` dimuat dua kali oleh
`payment/callback.php` + konstruktor Tripay) sudah ada sebelum
pekerjaan ini dan tidak diubah di sini; settlement tetap `success`.

## 2) Tripay callback fixture sintetis — termasuk dalam 44/0 di atas

Callback bertanda tangan HMAC sah (kunci dibaca dari DB staging, nilai
tidak dicetak) dengan gateway stub mode malformed: settlement tetap
tercommit, `masa_aktif` +30, poin +10, `pemasukan` tepat 1, struk ke
stub tepat 1x. Signature salah ditolak dan status utuh. Callback PAID
ganda menjawab `duplicate`, tidak menggandakan masa/poin/pemasukan,
dan tidak mengirim ulang. Callback EXPIRED sesudah PAID tidak
menurunkan status. Router fixture `A49-NONE` tidak ada di tabel
router, jadi tidak ada koneksi MikroTik nyata.

## 3) Fixture deV2 — 19 PASS / 0 FAIL (dijalankan 13 Des ±20:02–20:05 WIB)

Fixture ini semula BLOCKED/NOT RUN pada jendela ±19:04–20:01 WIB:
container deV2 dipakai pekerja paralel (restart 19:01 WIB, sempat
**paused** 19:04 WIB saat probe egress, lalu drive rollback/fence
berkelanjutan `paylist_fence.php` acquire/clear-host, generasi
3663 naik ke 3762 sampai 20:00 WIB, berkas uji `bayarQR/a49rb/`).
Percobaan run pertama 19:04 WIB gagal di `docker exec` karena
container paused, sebelum harness menyentuh DB apa pun.

Sesudah drive paralel dinyatakan selesai, pra-run diperiksa ulang
(20:02, 20:03, dan 20:04 WIB): deV2 `state=running paused=false`,
proses di container hanya `apache2`, tidak ada berkas webroot yang
berubah dalam 3 menit terakhir, dan `bayarQR/a49rb/` sudah tidak
ada. Baru sesudah itu harness dijalankan dari
`~/workspace/pl28d-work/mvp-p1` dengan
`python3 a49/scripts/dev2-run.py` (staging deV2 saja, gateway WA
stub loopback 18098 saja, tanpa kirim live/produksi).

Hasil run akhir (`a49/dev2-harness.log`): **19 PASS / 0 FAIL**,
harness rc=0, stub kena tepat 3x (tiga kasus OTP; servicechange
dan finance/in nol hit langsung), stub dimatikan sesudahnya dan
koneksi ke 18098 ditolak.

- Setup: nominal fixture belum terklaim; fixture sintetis dibuat
  (pelanggan/proforma/task/router/user finance khusus fixture).
- `cust/in.php`: GET 410 dan POST 410 fail-closed, tanpa pemasukan
  fixture tertulis.
- `task/servicechange.php`: tanpa sesi redirect ke login dan state
  utuh; terautentikasi layanan+tagihan tercommit, task `Approved`,
  redirect sukses, **tanpa WA** (stub 0 hit, baris `report` tidak
  bertambah), dan tercatat di `audit_log`.
- OTP `member_send_otp_wa` ke stub: gateway 500 gagal dengan error
  `http 500` tanpa kode OTP di pesan error (stub 1x); respons
  malformed gagal tanpa kode di error (stub 1x); gateway sukses
  stub tercatat terkirim (stub 1x). Warning non-fatal
  `Constant WA_BASE_URL already defined` muncul karena harness
  mendefinisikan `WA_BASE_URL` ke stub sebelum `wa_config.php`
  dimuat; hit stub membuktikan jalur stub yang dipakai, bukan
  gateway live.
- `finance/in.php`: settle 200, proforma `PAID`, pemasukan tepat
  1, pelanggan `PAID` dengan `masa_aktif` +30, efek WA+MikroTik
  diantrikan di outbox (bukan kirim langsung, stub tidak bertambah);
  retry `operation_key` yang sama menjawab sukses replay tanpa
  menggandakan pemasukan/masa/poin/outbox; `operation_key` baru
  pada proforma yang sudah `PAID` ditolak 409 tanpa ganda.
- Baris 918/919/920 di `qris_notif_log` deV2 tetap `logged` +
  `applied_at` NULL 3/3 di dalam harness dan pada verifikasi
  independen sesudah run (20:05 WIB).
- Cleanup terverifikasi independen sesudah run: sisa fixture 0
  pada pelanggan, proforma, pemasukan, users, router, task,
  report, otp, audit_log fixture, `qris_manual_operations`,
  `qris_mikrotik_provisioning`, outbox manual fixture, dan klaim
  spent nominal fixture; berkas `/tmp/a49-*` dan sesi fixture di
  container bersih, stub 18098 mati.

Run antara tidak disembunyikan: run pertama sesudah drive selesai
13 PASS / 6 FAIL (`a49/dev2-harness-run1.log`), keenam FAIL di
kelompok finance/in karena harness memakai `operation_key`
9 karakter padahal endpoint mensyaratkan pola 16–128 karakter,
sehingga settle/retry/op-baru semuanya ditolak 400
`Data tidak lengkap`. Itu cacat harness, bukan endpoint; kunci
fixture diperpanjang menjadi 16 karakter
(`a49d-op-00000001`/`a49d-op-00000002`, assertion tidak
dilemahkan) lalu run ulang 19/0 di atas. Fixture run antara juga
tercleanup bersih (cek cleanup PASS dan 918/919/920 utuh).

Yang sebelumnya hanya terverifikasi read-only di deV2 (webroot grep
pola lama 0 berkas, `GET /cust/in.php` 410,
`GET /task/servicechange.php` tanpa sesi 302 ke login,
`GET /member/login.php` 200, `GET /finance/in.php` 405,
`task/servicechange.php` tanpa panggilan keluar) kini dilengkapi
bukti fixture runtime di atas.

## 4) Eksposur: backup/log, pemulihan, dependensi tokenwa, pemanggil

### WG staging (laptopgrt2)

- Grep pola lama di webroot staging: **0 berkas**. Di luar webroot
  (direktori backup staging) ditemukan **20 berkas** cocok pola
  (nama+hitungan saja; sebagian besar `effect_outbox.php.bak` lama,
  backup endpoint cron terhapus, dan satu dump skema). Semuanya kini
  mode **600**, dan 8 direktori induknya mode **700** root. Sebelumnya
  sebagian 644/775 di direktori 755.
- Log container WG staging: 7 baris cocok pola (nama endpoint pada log
  akses harness); berkas log Docker di host mode 640 root:root, sudah
  terbatas. Log tidak dipotong/dihapus. Sisa berkas kerja `/tmp/a49-*`
  di container WG staging (10 berkas pekerja sebelumnya) dibatasi ke
  mode 600; tidak dihapus.
- Pemulihan backup audit49 diverifikasi tanpa membuka isi ke output:
  manifest SHA-256 cocok 7 berkas `.bak`, 0 tidak cocok, 8 entri
  hash-saja tanpa `.bak` (berkas bertoken yang memang tidak dibackup
  utuh). Salinan pemulihan tiap `.bak` PHP di `/tmp` container lulus
  `php -l` (10 berkas termasuk backup pra-perbaikan Tripay) lalu
  dihapus. Pemulihan `.htaccess` terbukti runtime (mode 644, halaman
  kembali 200/302/401/410 sesuai jalur).
- Pemanggil endpoint terhapus: 0 berkas webroot staging merujuk
  `wa_isolir`, `wa-paid`, `wa-unpaid`, `status-fonnte`, `cust/save`,
  `bill_wa`, `bill_addproforma`, atau `hotspot-review`. Cron host
  laptopgrt2 (`/etc/crontab`, `/etc/cron.d`, spool crontab, crontab
  root) 0 baris cocok; unit systemd 0 berkas cocok.

### stbjkt (deV2 staging + baca read-only v2New)

- Grep pola lama: webroot v2New **0 berkas**, webroot deV2 **0 berkas**.
- Backup audit48 v2New di luar webroot: direktori mode 700, 4 berkas
  cocok pola semuanya mode 600. Backup cutover lama
  (`backup-cutover-20261024`, C1/C2) tidak disentuh; mode direktori
  755 tercatat apa adanya untuk keputusan owner terpisah.
- Backup deV2 di luar webroot: 7 berkas cocok pola; 6 sudah 600/700,
  satu `compose.egress.yml` mode 640 (pola berupa nama host pada daftar
  tolak egress, pekerjaan pekerja lain yang sedang berjalan; tidak
  diubah di tengah pekerjaan itu).
- Log container v2New: 0 baris cocok pola. Hit endpoint grup lama pada
  log akses: 1x `GET /regist/grup.php` 404 pada 13 Des 18:06 WIB
  (probe verifikasi), tidak ada pemanggil eksternal lain yang terlihat.
- Cron host stbjkt: 0 baris menyebut `tokenwa`.

### Dependensi drop `tokenwa` v2New (read-only, tanpa mutasi)

- Skema produksi v2New (`v2`) **tidak punya tabel `tokenwa`** sama
  sekali; tidak ada yang perlu di-drop di sana. View, routine,
  trigger, event, dan foreign key yang menyebut/merujuk `tokenwa` di
  skema `v2`: semuanya 0. Kode webroot v2New dan cron host: 0 rujukan.
- Tabel `tokenwa` masih ada di skema lain pada MariaDB yang sama:
  `deV2` (0 baris), `demo2` (0), `hfnet` (0), `warganet` (1 baris),
  `warganet2` (1 baris); kolom `id:int`, `token:varchar(255)` (nilai
  tidak dibaca). Kode deV2/WG staging dan cron kedua host staging: 0
  rujukan, jadi drop di staging tidak punya pemanggil kode/cron yang
  terlihat. Tabel di skema warganet **tidak disentuh** sesuai batasan
  tugas; keputusan drop-nya milik owner.
- Rollback skema bila owner memutuskan drop: definisi tabel sederhana
  (`id`, `token`) dapat dibuat ulang dari dump skema yang sudah
  dibatasi mode 600 di backup WG staging; baris data (skema warganet)
  hanya bisa pulih bila dump baris dibuat sebelum drop — belum dibuat
  karena tidak ada drop pada pekerjaan ini. Pemanggil eksternal di
  luar kode/cron/log tidak dapat dibuktikan negatif; buktinya 0
  rujukan + 0 hit log pola + endpoint lama 404/401 fail-closed.

## 5) Simulasi browser UI WG staging — 25 PASS / 0 FAIL

Chromium lokal (Playwright, render `file://`; CDN distub lewat route,
artefak jaringan sandbox) atas berkas staging hasil ambil
`member/login_otp.php`, `member/index.php`,
`member/index_promonotif.php`, `member/index_trafik.php`:
`node --check` bersih semua blok script inline (2+2+2+3 blok), promo
di 3 halaman member terisi teks netral dengan tautan `#`,
`closePromoBanner` (fungsi tetangga satu blok) jalan, pageerror nol.
Render utuh `login_otp.php` hasil HTTP staging: judul dan form
nomor/OTP/2 tombol ada, `validatePhoneNumber` menolak awalan `0`
(Swal tampil, isian dikosongkan) dan menerima awalan `62`, pageerror
nol. Skrip: `~/workspace/tmp-mobile-check/a49-wg-ui-sim.mjs`, log
`a49/wg-ui-sim.log`.

## Diff teredaksi (staging saja)

- WG `payment/Tripay.php`: `SELECT id FROM pemasukan` menjadi
  `SELECT id_pembayaran FROM pemasukan` pada guard duplikat (1 baris).
- WG `.htaccess`: mode 600 menjadi 644 (isi tidak berubah; `SetEnv`
  stub harness hanya selama run dan sudah dipulihkan).
- Mode berkas/direktori backup WG staging di luar webroot: 20 berkas
  menjadi 600, 8 direktori menjadi 700 (isi tidak berubah).
- Harness/runner lokal `a49/scripts/wg-harness.php`, `wg-run.py`,
  `dev2-harness.php`, `dev2-run.py` diperbaiki/ditambah seperti di
  atas; tidak ada berkas webroot lain yang diubah pada sisa pekerjaan
  ini. Berkas hasil edit bermode 644 dan lulus `php -l`.

## NOT RUN / batasan jujur

- Scheduler MikroTik live untuk endpoint cron WG terhapus: NOT RUN
  dari staging (router fixture tidak nyata; bukti yang ada: berkas
  tidak ada, HTTP 401 fail-closed, 0 rujukan kode/cron host staging,
  dan bukti Audit48 produksi scheduler `disabled=yes` + 0 hit log).
- Kirim WA nyata, OTP nyata ke pelanggan, pembayaran nyata: NOT RUN
  (dilarang tugas ini; semua gateway stub loopback).
- Drop tabel `tokenwa` skema mana pun: NOT RUN (analisis dependensi
  saja; v2New tidak punya tabelnya, skema warganet tidak disentuh).
- Render terautentikasi halaman promo member WG: NOT RUN sebagai sesi
  member nyata; blok promo dirender di DOM minimal + `node --check`,
  sama seperti pola Audit48.
- Fixture runtime deV2 semula BLOCKED pekerja paralel, kemudian
  dijalankan sesudah drive selesai: 19 PASS / 0 FAIL seperti
  bagian 3 (run antara 13/6 karena `operation_key` harness terlalu
  pendek, diperbaiki lalu run ulang).
