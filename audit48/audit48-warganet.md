# Audit 48 — Verifikasi dan Penghapusan Fonnte Produksi Warganet

Tanggal: 13 Desember 2026, ±18:02–18:15 WIB. Keputusan owner 13 Des 18:01 WIB:
produksi sudah memakai gateway internal `wa.netter.my.id`/`wawarga`, Fonnte
lama tidak digunakan. Cakupan: produksi warganet saja (laptopgrt, container
`warganet` :3100, mount `/usr/local/app/app-warganet/html` → `/var/www/html`).
v2New tidak disentuh. Tidak ada posting GitHub. Nilai token tidak dicetak di
mana pun dalam pekerjaan ini.

Hasil akhir: **rujukan `fonnte`/`tokenwa` di seluruh webroot warganet = 0**
(`grep -R -I -i -E "fonnte|tokenwa"` sesudah tindakan: tidak ada berkas cocok).

## Bukti verifikasi sebelum tindakan

- **Cron terjadwal host** (crontab user `warganet`): hanya
  `0 10 * * * php .../html/status.php`, `5 10 * * * php .../html/proforma.php`,
  dan pull-memory Hermes. Tidak ada jadwal `wa_isolir`/`wa-paid`/`wa-unpaid`/
  `status-fonnte`. `/etc/cron.d` dan systemd timer: tidak ada entri warganet.
  `status.php` yang terjadwal adalah versi gateway internal
  (`https://wawarga.netter.my.id/send/message`, JSON `phone`/`message`) dan
  sudah mencakup notifikasi UNPAID + ISOLIR serta transisi SUSPEND/MikroTik,
  jadi `cron/status-fonnte.php` dan `cron/wa_*.php` adalah pendahulu yang
  tergantikan.
- **Scheduler MikroTik** (dari ekspor `hotspot-review.rsc`, mtime 19 Sep 2026):
  entri `cron_wa isolir`, `cron_wa unpaid`, dan varian "2"-nya semua
  `disabled=yes`; 4 netwatch Fonnte juga `disabled=yes`.
- **Log akses container** (25 Nov–13 Des 2026, 5.766 baris akses): 0 hit untuk
  `wa_isolir`, `wa-paid`, `wa-unpaid`, `status-fonnte`, `login_otp`,
  `cust/in.php`, `cust/save`, `bill_wa`, `bill_addproforma`, `servicechange`,
  `hotspot-review`. Sebaliknya `finance/in.php` **hidup**: 5 hit, terakhir
  12 Des 2026 11:03 WIB dari `finance/history_proforma.php` (pembayaran manual,
  `pemasukan` tipe `manual` terakhir 12 Des 2026). `member/login.php` hidup
  (POST terakhir 7 Des, login cukup nomor HP terdaftar, tanpa OTP);
  `member/login_otp.php` tidak dirujuk berkas mana pun. `task/servicechange.php`
  dirujuk tombol approve di `task/index.php` (hidup sebagai fungsi, 0 hit pada
  jendela log).
- **Log kiriman WA** (tabel `report`, 1.612 baris): Desember 2026 = 20 baris,
  semuanya pola gateway internal (`Message sent to …@s.whatsapp.net`),
  terakhir **13 Des 2026 10:00:03** (cron `status.php` hari ini) dan
  12 Des 18:07. Baris non-gateway terakhir 26 Nov 2026 adalah kegagalan
  gateway internal (`FAILED: no LID found …`), bukan Fonnte; pola respons
  Fonnte tidak tercatat lagi sejak baris `unknown` Agu–Sep 2025. Artinya
  notifikasi pembayaran/notif terjadwal yang benar-benar terkirim sudah lewat
  gateway internal; jalur Fonnte di `finance/in.php` yang masih terpanggil
  tidak menghasilkan baris `report` (kirim gagal diam-diam), sehingga
  dialihkan, bukan sekadar dihapus.
- **Gateway internal sehat**: `https://wawarga.netter.my.id/` membalas 200 dari
  host; container `wa-warganet` Up 5 hari; OTP mitra (`mitra/tarik_saldo.php`)
  sudah memakai pola yang sama ke `wawarga` dan dijadikan acuan konversi
  `login_otp.php`. Tabel `otp` dipakai bersama jalur mitra itu (baris terakhir
  21 Okt 2026), jadi bukan bukti `login_otp.php` dipakai.
- **Tabel `tokenwa`**: ada, 1 baris, panjang token 20 (nilai tidak dibaca).

## Tindakan per item

Backup di luar webroot: `/usr/local/app/app-warganet-backups/audit48-20261213/`
(direktori 700, berkas 600) berisi salinan utuh berkas **tanpa token literal**
(W1–W5, W7, W14, W15; tokennya dulu dari DB) + `MANIFEST-sha256.txt` berisi
SHA-256 penuh ke-16 berkas sebelum tindakan. Berkas bertoken literal
(W6, W8–W13, W16) **tidak** dibackup utuh, hanya hash di manifest.
Berkas hasil edit bermode 644.

| Item | Berkas | Tindakan | Alasan/bukti |
|---|---|---|---|
| W1 | `cron/status-fonnte.php` | **Dihapus** (backup utuh) | Tidak terjadwal, 0 hit, tergantikan `status.php` gateway internal |
| W2 | `cron/wa_isolir.php` | **Dihapus** (backup utuh) | Scheduler MikroTik `disabled=yes`, 0 hit, notif ISOLIR dicakup `status.php` |
| W3 | `cron/wa-paid.php` | **Dihapus** (backup utuh) | Tanpa pemanggil/jadwal, 0 hit |
| W4 | `cron/wa-unpaid.php` | **Dihapus** (backup utuh) | Sama seperti W2 |
| W5 | `cust/in.php` | **Dialihkan** ke `wawarga` (JSON `phone`/`message` + insert `report` pola `payment/status-handler.php`, prepared statement) | Fungsi pembayaran manual dipertahankan; pola pengganti jelas |
| W6 | `cust/save.php` | **Dihapus** (hash saja, sha256 `8814dca346e8ea7b…`) | Yatim sejak 2024, tanpa pemanggil, 0 hit, token hardcoded |
| W7 | `finance/in.php` | **Dialihkan** ke `wawarga` (pola sama W5) | **Terbukti hidup** 12 Des 2026; notifikasi pembayaran manual kini lewat gateway internal |
| W8 | `finance/bill_wa.php` | **Dihapus** (hash saja, `a495ed719c036b7c…`) | Yatim 2023, tanpa pemanggil, 0 hit, token hardcoded |
| W9 | `finance/bill_addproforma+wa.php` | **Dihapus** (hash saja, `a9855551c4cb0179…`) | Yatim 2023; proforma kini `proforma.php` cron + `finance/proforma.php` |
| W10 | `member/index.php` | Tautan promo bertoken → `href='#'` (teks promo tetap) | Token tidak lagi terekspos di halaman member |
| W11 | `member/index_promonotif.php` | Sama seperti W10 | Sama |
| W12 | `member/index_trafik.php` | Sama seperti W10 | Sama |
| W13 | `member/login_otp.php` | **Dialihkan** ke `wawarga` pola OTP mitra `tarik_saldo.php`; header Authorization literal hilang | Fungsi OTP dipertahankan tanpa token hardcoded; login member aktif tetap `login.php` |
| W14 | `payment/Tripay.php` | Query `tokenwa` + gerbang `num_rows` dibuang; host kirim `wa.netter.my.id` → **`wawarga.netter.my.id`**; guard `isset($res['code'])` ditambah | `$token` memang tak terpakai; host disamakan dengan jalur warganet lain (`status-handler`, `paylist_apply`) agar struk terkirim dari nomor warganet — **keputusan ini perlu diketahui owner** |
| W15 | `task/servicechange.php` | **Dialihkan** ke `wawarga` (pola sama W5); tidak lagi throw saat gateway gagal | Dirujuk `task/index.php`; approve perubahan layanan tidak boleh gagal hanya karena WA |
| W16 | `hotspot-review.rsc` | **Dihapus dari webroot** (hash saja, `d13bed0a4b2eb739…`, tanpa backup utuh) | Ekspor konfigurasi MikroTik bertoken di webroot, 0 hit, semua entri terkait `disabled=yes` |

Catatan di luar item: `cron/wa-paid-js.php` dan `cron/wa-unpaid-js.php` tidak
memuat Fonnte/tokenwa (XHR ke `warga.netter.my.id`), tidak disentuh.

## Tabel tokenwa

Sesudah tindakan rujukan kode ke `tokenwa` = 0. Tabelnya (1 baris) **sengaja
ditinggalkan**: menghapusnya menghancurkan satu-satunya salinan token tanpa
backup (backup utuh bertoken memang dihindari), jadi ini keputusan owner —
`DROP TABLE tokenwa` aman dari sisi kode kapan pun owner memutuskan. Token
yang pernah terekspos (promo member W10–W12, W6, W8, W9, W13, W16) sebaiknya
dianggap bocor dan dirotasi/dicabut di sisi Fonnte oleh owner, terlepas dari
penghapusan ini.

## Verifikasi sesudah tindakan

- `grep -R -I -i -E "fonnte|tokenwa"` pada seluruh
  `/usr/local/app/app-warganet/html`: **0 berkas cocok**.
- `php -l` (PHP 7.4 container) bersih untuk 8 berkas hasil edit:
  `finance/in.php`, `cust/in.php`, `task/servicechange.php`,
  `member/login_otp.php`, `payment/Tripay.php`, `member/index.php`,
  `member/index_promonotif.php`, `member/index_trafik.php`. Mode 644.
- Smoke dari host ke `127.0.0.1:3100`: `GET /` **302** → `/login.php`;
  `GET /member/login.php` **200**; `GET /member/login_otp.php` **200** dan
  isinya 0 kata fonnte; `GET /member/index.php` 302 → login member (tanpa
  sesi, sesuai perilaku lama); `GET /payment/checkout.php` **200**;
  `GET /bayar.php` 200; `POST /paylist/notify.php` tanpa secret **401**
  `{"ok":false,"error":"unauthorized"}`.
- Simulasi UI promo member (berkas hasil edit diambil, blok `<script>`
  diekstrak): `node --check` bersih semua blok di 3 berkas; logika promo
  dijalankan dengan stub DOM — 2 promo, semua `href='#'`, rotasi teks jalan,
  `closePromoBanner` jalan, nav footer utuh. **21 PASS / 0 FAIL.**
- Container `warganet` dan `wa-warganet` tetap Up; tidak ada restart.

## NOT RUN / batasan

- Kirim WA nyata lewat jalur hasil konversi (W5, W7, W13, W15) **tidak**
  diuji ke nomor pelanggan mana pun; buktinya pola kode yang sama persis
  dengan jalur gateway yang terbukti terkirim hari ini + `php -l` + smoke.
  Uji nyata pertama akan terlihat pada pembayaran manual berikutnya di tabel
  `report`.
- Login OTP end-to-end dan pembayaran manual end-to-end tidak dijalankan
  (menghindari mutasi data produksi di luar cakupan Fonnte).
- Keadaan scheduler MikroTik live tidak diverifikasi langsung ke router;
  buktinya ekspor 19 Sep 2026 (`disabled=yes`) + 0 hit log akses sejak
  25 Nov 2026. Bila scheduler live ternyata diaktifkan lagi sesudah ekspor
  itu, fetch-nya kini akan menerima 404 untuk `wa_isolir`/`wa-unpaid` —
  tidak ada efek samping ke pelanggan.
- Salinan lama di luar webroot (audit47 bagian C, mis.
  `app-warganet-backups/20261125-bak-webroot/…`) tidak disentuh; di luar
  cakupan perintah ini.
