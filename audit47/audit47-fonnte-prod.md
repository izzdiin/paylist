# Audit 47 — Inventaris Referensi Fonnte Produksi (READ-ONLY)

Tanggal: 13 Desember 2026, ±12:44–12:52 WIB. Keputusan owner 13 Des 12:44 WIB.
Sifat: inventaris saja. Tidak ada berkas produksi diubah, tidak ada restart,
tidak ada posting GitHub. Nilai token/rahasia tidak dicetak di laporan ini.

## Metode dan batasan

- SSH read-only via cloudflared + kunci `~/.ssh/muse_bridge`,
  `-o UserKnownHostsFile=$HOME/.ssh/known_hosts`, stdin `/dev/null`.
  SSH ke kedua box **berhasil** (bukan BLOCKED): stbjkt (hostname `warganet`,
  container `v2New` :4660) dan laptopgrt (hostname `warganet-AOHAPPY`,
  container `warganet` :3100).
- Mount terverifikasi via `docker inspect`:
  - v2New: `/usr/local/app/v2New/html` → `/var/www/html` (live);
    `/usr/local/app/v2New/.env` → `/var/www/.env` (**tidak dibaca**).
  - warganet: `/usr/local/app/app-warganet/html` → `/var/www/html` (live);
    `/usr/local/app/app-warganet-backups` → `/var/backups-warganet`.
- Pencarian: `grep -R -I -i -E "fonnte|tokenwa"` pada pohon produksi di atas.
  Baris konteks disaring redaksi lokal sebelum tampil: semua string terkuotasi
  dan token panjang diganti penanda panjang, jadi nilai token tidak pernah
  tercetak. Klasifikasi "token hardcoded" didasarkan pada struktur kode
  (header literal vs variabel dari DB), bukan pada nilainya.
- Database produksi **tidak di-query** (butuh kredensial; di luar cakupan
  inventaris berkas). Keberadaan/isi tabel `tokenwa` live belum diverifikasi
  langsung; yang tercatat adalah rujukan kodenya dan struktur tabel di dump
  backup (lihat bagian C).
- "Live" = di dalam `html/` yang ter-mount ke container. Berkas backup di
  luar `html/` didaftar terpisah di bagian C.

## Ringkasan

| Produksi | Berkas live cocok | Helper curl API Fonnte | Token hardcoded | Tautan promo bertoken | Komentar saja | Rujukan tabel `tokenwa` |
|---|---|---|---|---|---|---|
| v2New (stbjkt :4660) | 9 | 5 | 5 berkas | 2 | 2 | 2 berkas |
| warganet (laptopgrt :3100) | 16 | 11 | 8 berkas | 3 | 0 | 8 berkas |

Temuan paling mendesak untuk keputusan owner (bukan tindakan di inventaris ini):

1. **Token Fonnte hardcoded di tautan promo halaman member** (v2New 2 berkas,
   warganet 3 berkas): URL `api.fonnte.com/send?target=…&token=…&redirect=…`
   tertanam di JavaScript halaman member, jadi token terekspos ke siapa pun
   yang membuka halaman itu. Nomor target juga hardcoded (tidak dicetak di sini).
2. **`hotspot-review.rsc` warganet di webroot** memuat 4 entri netwatch
   MikroTik `disabled=yes` dengan URL API Fonnte bertoken hardcoded di query.
   Berkas ekspor konfigurasi ini berada di `html/` live.
3. **Header `Authorization:` literal** (token hardcoded di kode, bukan dari DB)
   di 3 berkas `regist/` v2New dan 4 berkas warganet
   (`cust/save.php`, `finance/bill_wa.php`, `finance/bill_addproforma+wa.php`,
   `member/login_otp.php`).
4. Sisanya mengambil token dari tabel DB `tokenwa` (`SELECT token FROM tokenwa`)
   lalu curl ke API Fonnte — penghapusannya berarti mengganti jalur kirim WA
   di titik-titik itu, bukan sekadar menghapus teks.

## A. Produksi v2New — stbjkt, `/usr/local/app/v2New/html` (live)

Siap persetujuan penghapusan per item (centang = setuju ditindaklanjuti):

- [ ] **V1. `cust/in.php`** (baris 69, 79) — helper curl ke API Fonnte untuk
  notifikasi pembayaran berhasil; token dari tabel `tokenwa`
  (`$token = $rowToken['token']`, header `"Authorization: " . $token`).
  Token hardcoded: **tidak**.
- [ ] **V2. `task/servicechange.php`** (baris 72–82) — komentar "Ambil token
  dari tabel tokenwa" + "Mengirim pesan menggunakan API Fonnte", query
  `SELECT token FROM tokenwa`, helper curl API Fonnte.
  Token hardcoded: **tidak**.
- [ ] **V3. `regist/grup.php`** (baris 6, 15) — helper curl API Fonnte;
  header Authorization literal. Token hardcoded: **ya**.
- [ ] **V4. `regist/grup_list.php`** (baris 6, 15) — sama seperti V3.
  Token hardcoded: **ya**.
- [ ] **V5. `regist/send_grup.php`** (baris 6, 16) — sama seperti V3.
  Token hardcoded: **ya**.
- [ ] **V6. `member/index_promonotif.php`** (baris 243) — tautan promo di
  array `promos` JavaScript: `api.fonnte.com/send?target=…&token=…&redirect=…`.
  Token hardcoded: **ya, terekspos di halaman member**.
- [ ] **V7. `member/index_trafik.php`** (baris 343) — tautan promo yang sama
  seperti V6. Token hardcoded: **ya, terekspos di halaman member**.
- [ ] **V8. `member/login.php`** (baris 142) — komentar saja:
  "Kirim OTP via gateway WA internal (GOWA, bukan Fonnte)".
  Bukan jalur Fonnte; penghapusan hanya kosmetik. Token hardcoded: tidak.
- [ ] **V9. `wa/import_session.php`** (baris 22) — komentar saja soal format
  ID sesi Fonnte. Token hardcoded: tidak.

## B. Produksi warganet — laptopgrt, `/usr/local/app/app-warganet/html` (live)

- [ ] **W1. `cron/status-fonnte.php`** (baris 35, 43; nama berkas sendiri
  mengandung "fonnte") — query `SELECT token FROM tokenwa` + helper curl
  API Fonnte. Token hardcoded: **tidak**.
- [ ] **W2. `cron/wa_isolir.php`** (baris 4, 12) — token dari tabel `tokenwa`
  + helper curl API Fonnte. Token hardcoded: **tidak**.
- [ ] **W3. `cron/wa-paid.php`** (baris 4, 12) — sama seperti W2.
  Token hardcoded: **tidak**.
- [ ] **W4. `cron/wa-unpaid.php`** (baris 5, 14) — sama seperti W2.
  Token hardcoded: **tidak**.
- [ ] **W5. `cust/in.php`** (baris 59, 69) — notifikasi pembayaran berhasil,
  token dari tabel `tokenwa`, helper curl API Fonnte.
  Token hardcoded: **tidak**.
- [ ] **W6. `cust/save.php`** (baris 16–17, 37) — komentar "Fonnte API
  endpoint", `$apiEndpoint` API Fonnte, header Authorization literal
  (komentar kode: "Replace with your actual token").
  Token hardcoded: **ya**.
- [ ] **W7. `finance/in.php`** (baris 60, 70) — token dari tabel `tokenwa`,
  helper curl API Fonnte. Token hardcoded: **tidak**.
- [ ] **W8. `finance/bill_wa.php`** (baris 49, 63) — helper curl API Fonnte,
  header Authorization literal. Token hardcoded: **ya**.
- [ ] **W9. `finance/bill_addproforma+wa.php`** (baris 81, 95) — sama
  seperti W8. Token hardcoded: **ya**.
- [ ] **W10. `member/index.php`** (baris 244) — tautan promo bertoken
  `api.fonnte.com/send?target=…&token=…&redirect=…` di JavaScript member.
  Token hardcoded: **ya, terekspos di halaman member**.
- [ ] **W11. `member/index_promonotif.php`** (baris 244) — sama seperti W10.
  Token hardcoded: **ya, terekspos di halaman member**.
- [ ] **W12. `member/index_trafik.php`** (baris 344) — sama seperti W10.
  Token hardcoded: **ya, terekspos di halaman member**.
- [ ] **W13. `member/login_otp.php`** (baris 61, 66) — helper curl API Fonnte
  untuk OTP, header Authorization literal. Token hardcoded: **ya**.
- [ ] **W14. `payment/Tripay.php`** (baris 248) — hanya rujukan tabel:
  `SELECT token FROM tokenwa`, `$token = $rowToken['token']`. Curl sesudahnya
  (baris 258) menuju gateway internal `wa.netter.my.id`, bukan API Fonnte,
  dan variabel `$token` tidak terlihat dipakai pada header/POSTFIELDS blok itu.
  Token hardcoded (Fonnte): **tidak**; query `tokenwa` tampak sisa tak terpakai
  — verifikasi ulang sebelum dihapus.
- [ ] **W15. `task/servicechange.php`** (baris 68–78) — komentar + query
  `SELECT token FROM tokenwa` + helper curl ke `warga.fonnte.com/send`.
  Token hardcoded: **tidak**.
- [ ] **W16. `hotspot-review.rsc`** (baris 1742, 1745, 1748, 1751) — ekspor
  konfigurasi MikroTik di webroot: 4 entri netwatch `disabled=yes`
  (down/up ISP1 dan ISP2) dengan URL API Fonnte dan token hardcoded di query
  `token=…`, target grup WA hardcoded (tidak dicetak di sini).
  Token hardcoded: **ya, di berkas webroot**.

## C. Di luar webroot live (backup/karantina) — bukan jalur aktif

v2New, `/usr/local/app/v2New/backup-cutover-20261024/` (22 berkas + 1 dump):

- [ ] **C1.** `v2-html/` dan `v2New-html/` masing-masing 11 berkas pola sama:
  `cust/in.php`, `cust/save.php`, `member/index.php`,
  `member/index_promonotif.php`, `member/index_trafik.php`,
  `member/login_otp.php`, `regist/grup_list.php`, `regist/grup.php`,
  `regist/send_grup.php`, `task/servicechange.php`, `wa/import_session.php`.
  Ini salinan cutover 24 Okt 2026, tidak ter-mount ke container.
- [ ] **C2.** `v2-dump-20261024.sql` — memuat struktur tabel `tokenwa`
  (`CREATE TABLE tokenwa`, `LOCK TABLES tokenwa`); tidak ditemukan
  `INSERT INTO tokenwa` pada dump ini (0 baris cocok), jadi dump tidak
  terdeteksi menyimpan nilai token. Isi kolom tidak diperiksa lebih jauh.

warganet, `/usr/local/app/app-warganet-backups/` (ter-mount sebagai
`/var/backups-warganet`, bukan webroot):

- [ ] **C3.** `20261125-bak-webroot/payment/Tripay.php.bak-tipepayment-20261022`,
  `20261125-bak-webroot/finance/in.php.bak-tipepayment-20261022`,
  `20261125-bak-webroot/cust/in.php.bak-tipepayment-20261022` — salinan .bak
  lama pola tokenwa/API Fonnte yang sama seperti versi live-nya.
- Karantina `/usr/local/app/app-warganet/quarantine-20261022`: tidak ada
  kecocokan fonnte/tokenwa.

## D. Tabel database

- [ ] **D1. Tabel `tokenwa`** dirujuk kode live kedua produksi
  (`SELECT token FROM tokenwa`): v2New 2 berkas (V1–V2), warganet 8 berkas
  (W1–W5, W7, W14, W15). Struktur tabel terkonfirmasi dari dump backup C2.
  Isi/jumlah baris tabel live **tidak diperiksa** dalam inventaris ini
  (membutuhkan kredensial DB); nilai token tidak dicetak di mana pun.
  Penghapusan tabel hanya aman sesudah semua rujukan kode di atas dicabut.

## Catatan penutup

- Tidak ada perubahan produksi, restart, atau posting GitHub dalam pekerjaan ini.
- Item V8–V9 hanya komentar; item lain adalah jalur kirim WA aktif atau token
  terekspos, sehingga penghapusan per item perlu pengganti jalur kirim
  (gateway internal) dan, untuk token yang pernah terekspos (V3–V7, W6,
  W8–W13, W16), pertimbangan rotasi token oleh owner.
- Menunggu persetujuan owner per item (V1–V9, W1–W16, C1–C3, D1) sebelum
  tindakan apa pun.
