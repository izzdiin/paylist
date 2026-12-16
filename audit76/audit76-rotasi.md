# Audit76 — Rotasi terbatas kredensial staging warganet Paylist

Tanggal: 16 Desember 2026, 18:32–18:34 WIB, host `laptopgrt2`.
Dasar: persetujuan owner 16 Des 2026; rekomendasi audit75
(`~/workspace/pl28d-work/a07-merge/review-7768993410.txt`): kredensial
staging warganet diperlakukan terekspos, rotasi terbatas + cabut nilai
lama, cek reuse read-only tanpa menampilkan secret, tanpa mengubah
kredensial produksi (D19 owner).

**Hasil akhir: PASS** (dengan satu transien smoke HTTP yang terjelaskan
dan pulih sendiri, §4). Nilai password lama dan baru tidak ditampilkan,
tidak dicatat, dan tidak pernah keluar dari host: password baru dibuat
acak di host (`secrets.token_urlsafe(32)`, 43 karakter), dipasang lewat
stdin ke MariaDB dan ke config, dan hanya hidup di memori proses skrip
rotasi selama berjalan.

## 1. Identifikasi dan preflight (read-only, sebelum mutasi)

- Container `warganet-staging` Up, port 3110, mount
  `/usr/local/app/app-warganet-staging/html` → `/var/www/html`.
  Empat container lama lain (pre-a47/predns/prerecreate/php7, semua
  Exited) mount tree yang sama, sehingga ikut memakai config baru bila
  dinyalakan; hanya satu yang berjalan.
- Config `/usr/local/app/app-warganet-staging/html/db_config.php`:
  `DB_HOST=172.21.0.1`, `DB_NAME=warganet_staging`,
  `DB_USERNAME=warganet_stg`, satu define `DB_PASSWORD` (panjang 43).
  191 berkas PHP tree staging merujuk `db_config`; satu-satunya berkas
  yang menyebut `warganet_stg` adalah `db_config.php` itu sendiri.
- User DB `warganet_stg@172.%` (MariaDB 11.8.9), plugin
  `mysql_native_password`. Grant tidak berubah oleh rotasi: akun yang
  sama memegang `warganet_staging` plus 13 DB klon/dryrun audit
  (a71wg_clone, a71wg_clone2, a72b_wg_clone2, dryrun_rb6w–rb15w);
  rotasi password akun ini berlaku untuk semuanya sekaligus.
- Cron host yang merujuk staging: 0. Koneksi aktif `warganet_stg`
  sebelum rotasi: 0.
- Baseline: koneksi config lama sebagai www-data di container PASS
  (`CONNECT_OK db=warganet_staging user=warganet_stg@172.%`),
  HTTP `/` 302 ke login, `/login.php` 200, checkout env
  `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`, `paymentGW` midtrans/tripay
  `noaktif/noaktif`, alert `enabled=0`, fence
  `1|1|3|2026-12-14 22:49:53|audit58-test-restore`, hash matcher
  `paylist/paylist_match.php` `fd15acc6…` (persis freeze audit73,
  containment hardcode ON tidak diubah).
- Log 918/919/920 di `paylist_log` staging: ketiganya `logged`,
  `amount` NULL, `applied_at` NULL — sama seperti catatan audit73.
  (Bukan PAID; keadaan aktual ini yang dilestarikan awal–akhir.)

## 2. Cek reuse (read-only, tanpa menampilkan secret)

- Perbandingan boolean di host (`hmac.compare_digest`, hanya hasil
  0/1 yang keluar) antara password lama staging dan password pada
  config standby/replika di host yang sama
  (`/usr/local/app/app-warganet/html/db_config.php`, DB `warganet`):
  **tidak sama** (`reuse_standby_sama=0`). **PASS.**
- Produksi `laptopgrt` tidak disentuh sama sekali (D19 owner);
  pengecekan langsung ke produksi: **NOT RUN**, sesuai batas tugas.

## 3. Eksekusi rotasi (18:33:38–18:33:40 WIB)

Skrip berkas `audit76-rotasi.py` (sha256
`c56ac84aa9d2cc15fc04a108c6826b0000e84efa01c9caa14b63e897bea5dab9`,
disalin ke `/root/audit76-rotasi.py` mode 700, dijalankan di host;
salinan lokal di `~/workspace/pl28d-work/mvp-p1/` bersama skrip
preflight/verify):

1. Backup config sebelum mutasi, di luar webroot:
   `/root/backup-audit76/db_config.php.bak-20261216-183339`,
   mode 600, direktori mode 700, isi identik dengan config awal
   (terverifikasi byte-per-byte di host). **PASS.**
2. Password baru acak dibuat di host, terbukti berbeda dari lama.
3. `ALTER USER 'warganet_stg'@'172.%' IDENTIFIED BY …` (SQL lewat
   stdin, bukan argv). **PASS.**
4. Config dipasang password baru secara atomik (berkas sementara
   mode 600 lalu `os.replace`); isi config selain nilai
   `DB_PASSWORD` terbukti identik dengan sebelum. `php -l` bersih.
   Sekalian mode config diketatkan dari 775 (world-readable) menjadi
   640 `warganet:www-data` — owner dan Apache container tetap bisa
   membaca, terbukti pada verifikasi §4. **PASS.**
5. Koneksi config baru sebagai www-data: `CONNECT_OK
   db=warganet_staging user=warganet_stg@172.%
   log918_logged_null=3`. **PASS** (rollback tidak diperlukan).
6. Password lama dicoba ulang dari container (lewat stdin pipe,
   tidak lewat argv/disk): ditolak, `Access denied for user
   'warganet_stg'@'172.21.0.2'`. **PASS — nilai lama tercabut.**

## 4. Smoke HTTP dan transien OPcache

Snapshot HTTP sesaat sesudah rotasi (18:33:40 WIB) menunjukkan
`/` dan `/login.php` 500. Log Apache container membuktikan sebabnya:
web SAPI masih memakai config lama dari OPcache
(`opcache.revalidate_freq=2`), sehingga koneksi ditolak sesaat.
Tanpa intervensi apa pun, mulai 18:33:57 WIB smoke kembali persis
baseline dan stabil pada pengulangan berikutnya (18:34:02, 18:34:07,
dan tiga kali lagi pada verifikasi akhir 18:34:33): `/` **302**,
`/login.php` **200**. **PASS** (transien ±17 detik di staging,
checkout OFF, tanpa koneksi aktif saat rotasi).

## 5. Keadaan lestari awal–akhir

Sama persis sebelum dan sesudah (snapshot skrip rotasi +
verifikasi akhir read-only 18:34:33 WIB):

| Butir | Hasil |
|---|---|
| Log 918/919/920 `logged`/NULL/NULL | **PASS lestari** |
| Containment ON (hash matcher `fd15acc6…` tidak berubah) | **PASS lestari** |
| Checkout OFF (env 0; paymentGW `noaktif/noaktif`) | **PASS lestari** |
| Alert `enabled=0`, fence tidak berubah | **PASS lestari** |
| Grant DB akun staging (14 DB) tidak berubah | **PASS lestari** |
| HTTP staging 302/200 | **PASS** (transien §4) |
| Koneksi DB config baru (harness koneksi read-only www-data) | **PASS** |
| Password lama ditolak | **PASS** |
| Reuse vs config standby/replika host sama | **PASS tidak sama** |
| Reuse langsung ke produksi laptopgrt | **NOT RUN** (D19, tidak disentuh) |
| Suite kanonis penuh (fixture mutasi) | **NOT RUN** — di luar scope rotasi; harness terkait yang dijalankan adalah koneksi config + query 918/919/920 read-only, awal dan akhir |
| Produksi dimutasi | **Tidak** — hanya staging laptopgrt2 |

## 6. Residual dan keputusan owner

- Backup `.bak` mode 600 di `/root/backup-audit76/` memuat config
  dengan password lama yang kini sudah tercabut. Berkas itu tidak
  dihapus (aturan: penghapusan perlu izin per item); owner dapat
  memutuskan retensi/penghapusannya.
- Mode config staging kini 640 `warganet:www-data` (sebelumnya 775).
  Bila ada harness host berjalan sebagai user selain root/warganet
  yang membaca config ini, ia akan ditolak — tidak ditemukan pada
  preflight (cron host 0, user interaktif hanya warganet), tetapi
  dicatat agar kegagalan baca di kemudian hari mudah dilacak.
- Rotasi ini tidak mengubah status HOLD/jendela migrasi; containment
  ON, checkout OFF, min=1, B14/CAPTURE false, Tripay deferred, dan
  D19/D35 tetap seperti semula.
