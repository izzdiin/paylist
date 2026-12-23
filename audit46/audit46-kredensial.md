# Audit46 - P1 residual kredensial Fonnte (staging saja)

**Tanggal:** 13 Des 2026. **Sumber temuan:** audit ChatGPT PR #8
komentar 7665744082 butir 4. **Lingkup:** staging deV2 di stbjkt
dan salinan staging terotorisasi di workspace lokal
(`pl28d-work/`, `deV2-dev/`, `auditlog-dev2/`, `c2-impl/`).
Tanpa produksi, merge, pilot, capture, replay, kirim live, dan
tanpa posting GitHub. Status keseluruhan tetap
**PARTIAL / RELEASE HOLD**; berkas ini bukan GO.

Metode pindai: hanya nama berkas dan hitungan sebutan
(`fonnte`, `api.fonnte.com`, pola `token=<literal>`,
`Authorization` literal, assignment `$token` literal). Nilai
token tidak pernah dicetak, disalin, atau dicatat di bukti ini.
Log kerja: `audit46-kredensial-work/logs/` (scan1, scan2,
tokenwa2, verify-live, ui-sim).

## 1) Tinjauan salinan staging dan riwayat

### 1.1 Host staging deV2 (stbjkt) - bersih dari token

Pindai rekursif `/usr/local/app/deV2/` (html, semua direktori
backup staging audit29-audit45, `.env` dan `.env.bak-*`,
`logs/`, `quarantine/`, skrip test): **1 berkas** menyebut
fonnte, yaitu `compose.egress.yml` (1 sebutan
`api.fonnte.com`, 0 pola token). Itu extra_hosts pertahanan
audit45 yang mengarahkan nama lama ke sink, bukan kredensial.
`html/` deV2, `backup-audit45-20261213/`, dan
`backup-audit39-20261212/` terverifikasi ulang sesudah
pembersihan scratch run ini: **0 berkas** menyebut fonnte.

Pengecualian jujur: lima direktori di bawah deV2 yang namanya
menunjuk pekerjaan produksi (`backup-notif2-20261212`,
`backup-auditlog-20261213`, `backup-auditlog-fase2-20261213`,
`backup-guard-update-20261213`, `backup-guard3-20261213`)
**tidak dipindai**. Memindainya berisiko menjadi inventaris
produksi lewat jalan belakang; inventaris produksi tetap
**BLOCKED / NOT RUN**, bukan nol temuan. Keputusan owner
diperlukan bila kelima direktori itu dinyatakan salinan
staging murni dan boleh dipindai.

Riwayat shell dan log host (hitungan saja, isi baris tidak
dibaca ke bukti):

| Sumber | Sebutan fonnte | Pola token literal |
|---|---:|---:|
| `/root/.bash_history` (73.974 byte) | 0 | 0 |
| `/root/.mysql_history` | 0 | 0 |
| `/home/admin/.bash_history` | 0 | - |
| `docker logs deV2` | 0 | - |
| `docker logs staging-sink` | 3 | - |
| container deV2 `/var/log` + `/tmp` | 0 berkas | - |
| `deV2/logs/` | 0 berkas | - |

Tiga sebutan di log sink adalah nama DNS/SNI hasil probe
verifikasi audit45; sink hanya mencatat waktu, asal, port,
dan SNI/nama DNS, bukan payload atau token.

Berkas tersebar bernama staging di `/root`, `/tmp`,
`/usr/local/sbin`, `/etc/systemd/system`, `/etc/cron.d`
(pola nama dev2/staging/paylist/sink): yang menyebut fonnte
hanya `staging-sink/sink.py` (1, daftar nama sink),
`audit45-staging-incoming/host/sink.py` dan
`host/dev2-egress.compose.yml` (masing-masing 1, salinan
masuk audit45), `/tmp/deploy-wa-dev2.sh` (6) dan
`/tmp/harness-wa-dev2.php` (5, fixture uji deny-list WA),
`/tmp/a44-inspect-dev2.sh` (1), dan
`/tmp/dev2-inspect-a45.json` (1, extra_hosts). Semuanya
**0 pola token literal**. Cron staging
(`dev2-a34-watchdog`, `dev2-effect-worker`) dan unit
firewall: 0 sebutan.

Arsip terkompresi staging dipindai isinya sebagai stream
hitungan saja: `backup-traffic-logs/*.sql.gz`,
`/root/staging-pre-excl{2,3,4}-dev2.sql.gz`, dan delapan
`/tmp/a{39,40,42a,42b}-*dev2*.tgz` semuanya **0 sebutan
fonnte**. `backup-audit40-20261212/a40-backup-dev2.sql`
(SQL polos) juga 0.

Database staging deV2 (query hitungan lewat `db_config.php`
di container, tanpa mencetak kredensial): tabel `tokenwa`
ada dengan **0 baris**, tabel bernama fonnte 0, kolom bernama
fonnte 0. Nama kunci `.env` deV2 tidak memuat kunci fonnte.

### 1.2 Workspace lokal - satu salinan token ditemukan dan dihapus

Pindai `pl28d-work/` menemukan 65 berkas menyebut fonnte
(256 sebutan) sebelum pembersihan. Klasifikasi pola token
literal (`token=<literal>` di berkas yang menyebut fonnte)
hanya menunjuk **satu berkas**:

- `mvp-p1/audit45-work/inventory1.log` (14.291 byte, mode
  660, SHA256 `5fb606ee...ec34`): log grep inventaris awal
  audit45 yang memuat baris promo asli, termasuk
  `token=<literal>` sebanyak **2 kali** (token yang sama di
  dua berkas promo) beserta targetnya. Berkas ini tidak
  terpublikasi dan tidak terujuk manifest audit45; versi
  teredaksinya sudah ada sebagai `inventory2.log`.

**Tindakan: `inventory1.log` dihapus** pada run ini, sesuai
izin tugas untuk salinan token yang jelas. Pindai ulang
sesudah hapus: berkas berpola `token=<literal>` yang
menyebut fonnte di `pl28d-work/` = **0**. Nilai token tidak
dicatat sebelum atau sesudah penghapusan.

Sisa sebutan lokal bukan salinan token dan **tidak dihapus**;
dilaporkan untuk keputusan owner bila ingin dipangkas:

- Snapshot kode historis dengan panggilan `api.fonnte.com`
  dan token dibaca dari tabel `tokenwa` (0 literal token):
  `mvp-p1/a31email-in-live.php`,
  `mvp-p1/a39/live-dev2/cust_in.php`,
  `mvp-p1/a39/live-wg/cust_in.php`,
  `mvp-p1/a39/live-wg/finance_in.php` (masing-masing 1
  sebutan api). Ini bukti keadaan sebelum patch audit39-41,
  bukan kode live staging.
- Snapshot `effect_outbox.php` di berbagai direktori audit
  (1 sebutan per berkas): komentar yang menyebut jalur lama,
  tanpa api dan tanpa token.
- Dokumen dan log bukti audit42-audit45, fixture deny-list
  `audit42-b-work/harness-wa-dev2.php` dan
  `deploy-wa-dev2.sh`, compose/sink pertahanan, dan
  `audit45-work/inventory2.log` sampai `inventory5.log`
  (sudah teredaksi): sebutan nama saja, 0 token literal.
- `deV2-dev/` dan `auditlog-dev2/`: 0 berkas menyebut
  fonnte. `c2-impl/`: 9 berkas menyebut fonnte, 0 token
  literal.

Riwayat GitHub PR #8/#7 dan riwayat chat tidak ditinjau pada
run ini. Sumber publish audit45 yang terdaftar di
`audit45-staging/MANIFEST.tsv` bersih dari token, dan
`inventory1.log` yang terhapus tidak pernah masuk manifest
itu.

## 2) Perilaku UI dan service-change sesudah penghapusan

### 2.1 Simulasi browser fungsi tersentuh dan tetangga - PASS 24/0

Simulasi diperluas dari audit45 (`audit46-kredensial-work/
ui-sim.mjs`, render file:// Chromium lokal, harness DOM
minimal): untuk `member/index_promonotif.php` dan
`member/index_trafik.php` masing-masing 12 cek PASS, 0 FAIL:

- tanpa sebutan fonnte dan tanpa `token=`;
- `node --check` semua blok script inline (2 blok
  promonotif, 3 blok trafik; blok chart ApexCharts trafik
  hanya dicek sintaks karena render-nya butuh CDN, render
  chart **NOT RUN** di file://);
- promo render teks potongan 50%, href `#`, klik promo
  tidak keluar halaman;
- fungsi tetangga satu blok `closePromoBanner` jalan;
  fungsi tetangga blok lain `openModal`, `closeModal`, dan
  toggle FAQ jalan;
- 0 request eksternal, 0 pageerror.

### 2.2 Verifikasi live staging tanpa sesi - PASS

HTTP ke staging deV2 `:4600` dari host stbjkt:

| Jalur | Hasil |
|---|---|
| `/` | 302 ke `login.php` |
| `/login.php`, `/member/login.php` | 200 |
| `/member/index_promonotif.php` | 302 ke member login |
| `/member/index_trafik.php` | 302 ke member login |
| `/task/servicechange.php` | 302 ke login admin |
| `/regist/send_grup.php`, `grup_list.php`, `grup.php` | 410 JSON fail-closed |

SHA256 delapan berkas tersentuh audit45 di live staging
persis manifest dan catatan audit45: tiga stub regist
`c21a62b9...`, `task/servicechange.php` `aa37c2da...`,
`index_promonotif.php` `e23de592...`, `index_trafik.php`
`1f5bf204...`, `member/login.php` `9c56c079...`,
`wa/import_session.php` `f160e45e...`. `php -l` bersih untuk
servicechange, stub, dan kedua berkas promo. Hitungan di
`servicechange.php`: fonnte 0, tokenwa 0, `curl_` 0,
`audit_event` 2, `begin_transaction` 1, `commit` 3,
`rollback` 2 (inspeksi kode, bukan bukti runtime).

### 2.3 Terautentikasi - NOT RUN jujur

Render terautentikasi member/admin dan transaksi
service-change terautentikasi **NOT RUN**. Login uji deV2
yang sah tidak tersedia atau terdokumentasi, dan run ini
tidak memalsukan sesi admin/member dan tidak membuat user
fixture. Transaksi service-change juga memutasi data
staging, sehingga tidak dijalankan tanpa sesi uji resmi.
Yang terbukti adalah guard unauth, stub 410, sintaks, hash,
dan simulasi DOM di atas; perilaku sesudah login belum
terbukti runtime.

## 3) Fungsi legacy yang dihapus dan batas rollback

Penghapusan audit45 di staging deV2, ditegaskan ulang di
sini sebagai perubahan perilaku yang disengaja:

- `regist/send_grup.php`, `regist/grup_list.php`,
  `regist/grup.php`: helper kirim WA grup, daftar grup, dan
  fetch grup lewat API eksternal lama **dihapus**; URL lama
  kini stub fail-closed HTTP 410 JSON. Tidak ada pemanggil
  internal yang ditemukan saat inventaris audit45.
- `task/servicechange.php`: notifikasi WA eksternal sesudah
  persetujuan perubahan layanan **dihapus**, termasuk query
  token dari `tokenwa`, panggilan curl, dan insert ke tabel
  `report`. Transaksi perubahan layanan, commit, rollback
  saat pelanggan tidak ditemukan, `audit_event`, dan
  redirect sukses tetap ada di kode. Akibat perilaku:
  persetujuan perubahan layanan di staging tidak lagi
  mengirim WA dan tidak lagi menulis baris `report` dari
  jalur ini.
- `member/index_promonotif.php` dan
  `member/index_trafik.php`: tautan promo eksternal
  bertoken diganti href `#`; teks promo tetap tampil, klik
  promo tidak melakukan apa pun.
- Komentar lama di `member/login.php` dan
  `wa/import_session.php` dibersihkan; tanpa perubahan
  perilaku.
- Tabel `tokenwa` masih ada di DB staging dengan 0 baris.
  Menghapus tabel adalah perubahan skema terpisah dan
  **tidak dikerjakan**; menunggu keputusan owner.

**Batas rollback:** rollback kode Fonnte **tidak lagi
mungkin** dari salinan staging. Sembilan backup bertoken
dihapus pada audit45 dan satu log bertoken lokal
(`inventory1.log`) dihapus pada run ini; tidak ada salinan
token yang dipertahankan untuk rollback. Menghidupkan lagi
fungsi lama berarti menulis ulang integrasi dan memakai
token baru dari provider atas keputusan owner baru; token
lama wajib dianggap berpotensi terekspos dan tidak boleh
dipakai lagi. Rollback egress audit45 (compose, sink,
firewall) masih mungkin mengikuti `audit45-dev2.md` bagian
5 butir 2-4, tetapi butir 1 (salin kembali `.bak` kode)
sudah tidak berlaku.

## Residual dan keputusan owner

1. **Pencabutan token di provider Fonnte: owner, NOT RUN di
   sini.** Penghapusan salinan bukan pencabutan. Konfirmasi
   yang dicatat cukup teredaksi (tanggal dan status), tanpa
   nilai token.
2. **Inventaris dan penghapusan produksi: BLOCKED / NOT
   RUN**, termasuk lima direktori backup bernama pekerjaan
   produksi di bawah deV2 yang sengaja tidak dipindai.
   Jumlah temuan produksi tidak diketahui, bukan nol. Tanpa
   workaround akses produksi.
3. Render dan transaksi terautentikasi deV2: **NOT RUN**
   sampai login uji resmi tersedia.
4. Snapshot historis lokal yang masih menyebut
   `api.fonnte.com` (empat berkas di 1.2) dan tabel
   `tokenwa` kosong: dipertahankan; penghapusan menunggu
   keputusan owner karena menyangkut bukti audit dan skema.
5. Riwayat GitHub dan chat: tidak ditinjau run ini.

Tanpa produksi, merge, pilot, capture, replay, atau kirim
live. Status tetap **PARTIAL / RELEASE HOLD**.
