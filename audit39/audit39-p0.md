# Audit39 P0 - Penulis manual lama, otorisasi finance, dan deadlock warganet (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT `7648648274`
(tercatat di kepala `a39/patch-a39.py`). **Lingkup:** STAGING kedua
billing saja - deV2 (container `deV2` :4600) dan warganet staging
(laptopgrt2, container `warganet-staging` :3110). Tanpa produksi,
merge, pilot, capture, atau replay antrean lama. Log 918/919/920 tidak
disentuh: tetap `logged` 3/3 di kedua billing pada state awal dan akhir
drive. Status keseluruhan tetap **PARTIAL / RELEASE HOLD**; re-audit
independen diminta. Tanpa GO/merge/produksi/pilot/capture sampai owner
memutuskan.

Bahan mentah: direktori `a39/` (patch `patch-a39.py`, spec
`spec-dev2.txt`/`spec-wg.txt`, harness `harness-dev2.php`/
`harness-wg.php`, drive `drive-dev2.sh`/`drive-wg.sh`, log
`logs/deploy-dev2.log`, `logs/deploy-wg.log`, `logs/drive-dev2.log`,
`logs/drive-wg.log`, termasuk run gagal `logs/drive-dev2-run1.log` dan
`logs/drive-dev2-run2.log` yang dipertahankan apa adanya). Berkas ini
ditulis dari bahan lokal tersebut; SHA di bawah disalin dari spec dan
log deploy, hasil uji dari log drive final.

## Hasil ringkas

| Drive final | Hasil |
|---|---|
| deV2 (`logs/drive-dev2.log`) | **51 PASS, 0 FAIL** (setup 2, auth 27, window 15, explain 1, cleanup 6) |
| Warganet staging (`logs/drive-wg.log`) | **16 PASS, 0 FAIL** (setup 2, deadlock 8, race-check 2, cleanup 4) |
| Lomba klaim 8 proses warganet | 1 MENANG, 7 KALAH, 6 di antaranya deadlock 1213 nyata |
| Deploy deV2 / warganet | 6 berkas diubah, 0 sudah patch, smoke 200, auth probe notify 401 |

Kontrol state akhir utuh: deV2 P998 PAID/masa 330/poin 10/jatuhTempo
2027-11-06, warganet P997 ISOLIR/0/0, outbox 0, provisioning 0, fixture
A39 dibersihkan 0 (proforma/log/pemasukan/pelanggan/users deV2;
payment/log/pemasukan serta klaim/kunci race warganet).

## 1. deV2 - finance/in.php kanonis, penulis lama dinonaktifkan

### 1.1 finance/in.php `cb8c57e7` -> `6fd7f511`

SHA penuh: basis
`cb8c57e7272d33862038ca10501e1a49b2849823ade683daa83ba7a29fe68978`,
patch
`6fd7f511e10fc85c8a2ba353c77e6f214d8fd14d448a8de87fddbfad99b43dc7`
(spec `a39/spec-dev2.txt`, terverifikasi live di log deploy).

Mutasi uang manual kini berurutan fail-closed:

1. **POST saja.** Metode lain ditolak **405** (`Allow: POST`, pesan
   "Method not allowed: pembayaran manual hanya via POST.").
2. **Sesi wajib.** POST tanpa sesi ditolak **401** (`Unauthorized`).
3. **CSRF wajib** (`csrf.php`, `csrf_token_valid()`). Token hilang atau
   invalid ditolak **403** (`csrf_invalid`).
4. **Izin finance eksplisit dari DB**, bukan dari sesi: role pengguna
   dibaca ulang dari DB (`rs_getUser`) dan hanya
   `super administrator`, `administrator`, atau `finance` yang boleh
   (kosakata role yang sama dengan menu Finance). Role lain, termasuk
   operator, ditolak **403** (`forbidden_finance_role`). Sesi username
   dan cek akses pelanggan saja bukan izin finance.
5. **Scope router/tenant.** `rs_requireCustomerAccess` membatasi
   pelanggan pada router yang diizinkan bagi pengguna; lintas router
   dijawab **404** ("Pelanggan tidak ditemukan", tidak bisa dibedakan
   dari id tidak ada). Router baris proforma (bila terisi) juga wajib
   sama dengan router pelanggan yang lolos cek akses, jika tidak
   rollback + 404.

**Klien hanya mengirim id pelanggan** (angka, > 0, selain itu 400).
Nama, layanan, nominal, dan tanggal pembayaran **diturunkan server**:
nama/layanan dari baris proforma terkunci, nominal ledger dari dasar
proforma (`qris_base_from_proforma_row`, bukan `tagihan` kiriman
klien), tanggal dari tanggal server (`date('Y-m-d')`). Nilai kiriman
klien, termasuk backdate, diabaikan, sehingga nominal ledger tidak
bisa dimanipulasi dan jendela ledger 7 hari tidak bisa dilewati dengan
tanggal mundur. Metode tercatat `Manual`, pengguna dari sesi.

### 1.2 Penulis manual lama dinonaktifkan 410 (MVP)

| Berkas | Basis | Patch | Perilaku |
|---|---|---|---|
| `cust/in.php` | `34d841c8` | `3908c265` | Stub 410, tanpa tulis apa pun |
| `finance/status.php` | `a9708031` | `70e4a2fd` | Stub 410, tanpa tulis apa pun |

Kedua stub menjawab **410** dengan pesan "Jalur pembayaran manual lama
dinonaktifkan untuk MVP (Audit39 P0)." Jalur lama menerima GET,
nominal dari klien, tanpa CSRF/izin finance/scope tenant, tanpa
transaksi ledger/klaim spent, dan mengirim efek luar langsung, yaitu
bypass settlement manual tanpa log. Jalur kanonis deV2 adalah
POST `/finance/in.php`; baris tertahan dilepas operator berbukti via
rematch.

### 1.3 Pemanggil UI diperbarui POST + CSRF

| Berkas | Basis | Patch | Perubahan |
|---|---|---|---|
| `index.php` | `09a3afce` | `82b3e3e7` | `csrf.php` dimuat; data AJAX ke `finance/in.php` kini menyertakan `csrf_token` |
| `ajax/index2.php` | `90736ec4` | `66c59608` | `../csrf.php` dimuat; data AJAX menyertakan `csrf_token` |
| `finance/history_proforma.php` | `70988b36` | `2f411868` | Tautan GET "Bayar" menjadi form POST + `csrf_field()`, hanya id pelanggan; password tidak lagi ada di URL |

Backup sebelum ubah, di luar webroot:
`/usr/local/app/deV2/backup-audit39-20261212/` (6 berkas `.bak`,
SHA cocok live sebelum rename atomik; nama `in.php.bak` kedua memakai
sufiks pid agar tidak menimpa backup pertama). Deploy di bawah flock
singlewriter, stage + `php -l` + cek baca sebagai www-data, rename
atomik mode 644 www-data:www-data, smoke `GET /bayar.php` 200, auth
probe `POST /bayarQR/notify.php` kosong 401 (`logs/deploy-dev2.log`).

## 2. Warganet staging - manual tunai nonaktif, deadlock tertangani

### 2.1 Penulis manual lama dinonaktifkan 410 (MVP)

| Berkas | Basis | Patch | Perilaku |
|---|---|---|---|
| `finance/in.php` | `f9bd0b90` | `28cee128` | Stub 410, tanpa tulis apa pun |
| `cust/in.php` | `a1f0dbd1` | `4f3a2d2a` | Stub 410, tanpa tulis apa pun |
| `finance/status.php` | tidak ada | - | **404** (terverifikasi HTTP di drive) |
| `finance/history_proforma.php` | `b8825208` | `b8737910` | Tombol/tautan Bayar diganti teks nonaktif "Bayar manual nonaktif" |

Di warganet belum ada jalur manual tunai transaksional + klaim, jadi
pencatatan manual tunai dinonaktifkan untuk MVP, bukan dibiarkan
longgar. Baris tertahan dilepas operator berbukti via
`paylist_rematch.php` (manual-release). Membangun jalur kanonis atau
tetap nonaktif adalah keputusan owner (butir 1 di bagian 5).

### 2.2 Deadlock klaim: retry terbatas + hold durable terlihat

| Berkas | Basis | Patch | Perubahan |
|---|---|---|---|
| `paylist/paylist_match.php` | `00bae631` | `0f08675f` | Deadlock 1213 / lock-wait 1205 pada klaim spent ditandai eksplisit `deadlock-1213`/`deadlock-1205`, dibedakan dari tabel klaim hilang |
| `paylist/paylist_apply.php` | `26a92826` | `a77e730c` | Wrapper retry: apply diulang sebagai transaksi utuh maks **3 percobaan**, jeda + jitter; sesudah 3 kali gagal baris ditahan durable |
| `payment/index.php` | `0e75fe99` | `fd86d3bf` | Label **TERTAHAN-DEADLOCK** di antrean Perlu Tindakan untuk baris hold |

Semantiknya: deadlock 1213/lock-wait 1205 (terbukti Audit38 saat baris
kunci nominal pertama kali lahir bersamaan) tidak boleh menjadi
pembayaran hilang. Retry idempoten karena percobaan gagal rollback
penuh dan penjaga klaim spent/payment/`applied_at` yang sama menilai
ulang. Bila tetap gagal sesudah 3 percobaan: `match_status='logged'`
+ `apply_note` "tertahan deadlock: 3 percobaan apply gagal
(1213/1205), pembayaran TIDAK hilang - tekan Re-match untuk
memulihkan; ...", hasil `held=true`, tanpa settlement/outbox/klaim,
terlihat di antrean Perlu Tindakan berlabel TERTAHAN-DEADLOCK, dan
tombol Re-match memulihkan tepat sekali.

Backup sebelum ubah, di luar webroot:
`/usr/local/app/app-warganet-staging/backup-audit39-20261212/`
(6 berkas `.bak`, pola deploy sama: flock singlewriter, stage,
`php -l`, rename atomik 644, smoke `GET /` :3110 200, auth probe
`POST /paylist/notify.php` kosong 401; `logs/deploy-wg.log`).

## 3. Bukti uji deV2 (drive final 51/0)

Harness `a39/harness-dev2.php` + runner `a39/runner-dev2.php` (runner
sengaja mengirim field klien yang di-hack: nama/layanan palsu,
`tagihan=1`, `tanggal_pembayaran=2000-01-01`). Fixture pelanggan
999999870..859, dibersihkan di akhir.

**Auth + server-derived (27 PASS).** Tujuh jalur negatif masing-masing
terbukti tanpa perubahan ledger/outbox/masa aktif: GET 405, POST tanpa
sesi 401, CSRF hilang 403, CSRF invalid 403, operator (router `All`)
403 izin finance, finance router lain (cross-tenant) 404,
administrator router zdin (cross-router) 404. Jalur sah finance
POST + CSRF + role + scope 200, `manual_claim=planted`, pemasukan
nominal dasar 610000 (bukan 1), nama/layanan dari proforma, tanggal
hari ini (bukan backdate 2000), ledger metode Manual + pengguna
finance tercatat, proforma A PAID masa 30, klaim manual-ledger
tertanam. Event sesudah manual tertahan spent-claim (proforma B tetap
UNPAID), rematch otomatis tetap tertahan, bukti tertahan terjaga
(`logged`, raw utuh, `spent_of` NULL, catatan manual, `applied_at`
NULL), operator lepas berbukti melunasi B, ikatan bukti tercatat.

**Jendela 7 hari / 10 menit (15 PASS).**

- A manual-first melintasi 7 hari: klaim permanen tetap menahan
  notifikasi tertunda (klaim + ledger dituakan 8 hari, `notif_time`
  -8 hari) - tertahan spent-claim.
- B ledger legacy backdate > 7 hari tanpa klaim **tidak menahan**
  (batas heuristik): event cocok dan lunas. Ini residual yang dicatat
  apa adanya, bukan ditutup diam-diam.
- C notifikasi tertunda (`notif_time` -8 hari, tiba kini) dengan
  ledger legacy hari ini tertahan manual-ledger; catatan menyebut
  idtrx manual; lepas berbukti lunas + jejak
  `lepas-tahan-manual-ledger`.
- D kode unik NULL: manual 200 `kode-unik-null`, tanggal server
  (percobaan backdate tertutup); event berikutnya tertahan identitas
  ledger dalam jendela 7 hari.
- E kode unik NULL + ledger legacy > 7 hari **tidak menahan**
  (residual heuristik): event lunas.
- F auto-first: manual < 10 menit sesudah auto ditolak **409** tanpa
  ledger baru; sesudah umur klaim 601 detik manual boleh
  (`exists-old`, 200).
- G batas: umur klaim 590 detik masih 409; 601 detik 200.

**EXPLAIN ledger (1 PASS, residual performa).** Indeks `pemasukan`
hanya `PRIMARY(id_pembayaran)` dan `id_pelanggan(id_pelanggan)`.
Query ledger manual 7 hari (total pemasukan 371, manual 7 hari 5):
tabel `m` `type=ALL` rows 371 `Using where` (possible_keys
`id_pelanggan`, key NULL), join proforma `p` `type=ALL` rows 381
`Using where; Using join buffer (flat, BNL join)`. Artinya pindai
ledger **belum terindeks** (tanpa indeks metode/tanggal/idtrx);
kecil di staging, tumbuh sebanding ledger. Dicatat residual performa,
bukan diklaim terindeks. Rencana indeks di bagian 4.

**HTTP stub/405/401.** `GET /finance/in.php` 405,
`GET /cust/in.php` 410, `GET /finance/status.php` 410,
`POST /finance/in.php` tanpa sesi 401.

**Run gagal dipertahankan.** `logs/drive-dev2-run1.log`: auth 19/8,
window 9/6 - kegagalan harness, bukan endpoint: notice
`session_start()` ganda dari runner membuat header terkirim lebih
dulu sehingga kode HTTP tidak terbaca, padahal badan JSON-nya benar
(405/401/403/404/200/409 sesuai harapan). `logs/drive-dev2-run2.log`:
auth 27/0, window 13/2 - dua FAIL batas window G pada umur klaim 599
detik (409 terbaca gagal karena waktu tempuh melewati batas 600 detik,
lalu percobaan 601 detik berikutnya tidak menemukan proforma UNPAID
lagi). Drive final memakai batas 590 detik dan lulus 51/0. Kedua log
gagal tidak dihapus dan tidak ditimpa.

## 4. Bukti uji warganet staging (drive final 16/0)

Harness `a39/harness-wg.php`, runner `a39/runner-wg.php`, holder
`a39/holder-wg.php` (memegang kunci nominal untuk memaksa
lock-wait/deadlock nyata).

**Deadlock (8 PASS).** DL1: apply bertabrakan kunci holder, retry
terbatas lunas pada `attempts=3` (elapsed 2,53 detik), tepat satu
settlement, apply ulang idempoten tanpa settlement kedua. DL2: kunci
ditahan lebih lama, sesudah 3 percobaan hasil `held=true`, belum
applied; hold durable (`logged` + catatan tertahan + belum applied),
tanpa settlement/outbox/klaim, terlihat di antrean Perlu Tindakan;
sesudah holder lepas, Re-match melunasi tepat sekali
(`before=logged`, `after=matched`, `rematch_count=1`).

**Lomba apply ref berbeda, nominal sama (2 PASS).** Dua apply
bersamaan (payment 2651/2652 pada fixture race, nominal sama 735353) keduanya
PAID (retry deadlock bila ada), pemasukan tepat 2, klaim tepat 2.

**Lomba klaim 8 proses, kelahiran kunci pertama.** 1 MENANG, 7 KALAH,
6 di antaranya `KALAH 1213 Deadlock found when trying to get lock`
nyata, 1 konflik terlihat. Tepat satu pemenang, tanpa settlement
ganda; yang kalah kini punya jalur retry/hold di apply (bagian 2.2),
bukan pembayaran hilang.

**HTTP stub.** `GET /finance/in.php` 410, `GET /cust/in.php` 410,
`GET /finance/status.php` 404 (berkas memang tidak ada di warganet).

## 5. Rencana indeks + keputusan owner yang diminta

Rumusan persis kelima butir ini tidak ada di bahan `a39/`; butir di
bawah dirumuskan dari patch, harness, dan log di atas, dan **belum
diputuskan owner**. Tidak ada indeks yang dibuat pada tahap ini.

**Rencana indeks (usulan, belum diterapkan).** Sesudah EXPLAIN bagian
3, kandidat indeks untuk pindai ledger manual 7 hari deV2, diuji dulu
di staging dengan EXPLAIN sebelum/sesudah dan di bawah flock
singlewriter, tanpa mengubah semantik query:

1. `pemasukan(metode, tanggal_pembayaran, id_pelanggan)` untuk saring
   ledger manual dalam jendela 7 hari.
2. Indeks join idtrx pada sisi yang belum terindeks
   (`pemasukan(idtrx)` dan/atau `proforma(idtrx)`), sesudah memeriksa
   indeks yang sudah ada di kedua tabel agar tidak dobel.
3. Verifikasi ulang: EXPLAIN tidak lagi `type=ALL` + join buffer pada
   query ledger, drive deV2 tetap hijau, dan tidak ada regresi tulis
   ledger. Penerapan ke produksi tetap butuh persetujuan terpisah.

**Lima keputusan owner:**

1. **Manual tunai warganet nonaktif.** `finance/in.php` dan
   `cust/in.php` warganet dinonaktifkan 410 untuk MVP karena belum ada
   jalur manual tunai transaksional + klaim. Owner memutuskan: bangun
   jalur kanonis setara deV2 (POST + CSRF + izin finance + scope +
   klaim manual-ledger), atau tetap nonaktif dan pencatatan manual
   tunai warganet hanya lewat lepas-berbukti operator.
2. **Tanggal pembayaran = tanggal server.** `finance/in.php` deV2
   mengabaikan `tanggal_pembayaran` kiriman klien, termasuk backdate,
   agar jendela ledger 7 hari tidak bisa dilewati. Konsekuensi:
   pembayaran tunai yang baru dicatat beberapa hari kemudian tercatat
   pada tanggal pencatatan, bukan tanggal terima. Owner mengesahkan
   perilaku ini atau meminta jalur koreksi tanggal yang teraudit.
3. **Residual heuristik > 7 hari diterima apa adanya.** Ledger legacy
   backdate > 7 hari tanpa klaim (termasuk kode unik NULL) tidak
   menahan event yang cocok; event lunas (window B dan E). Ini batas
   heuristik pindai 7 hari, bukan bukti tidak ada pembayaran ganda.
   Owner menerima residual ini untuk MVP, atau meminta jendela lebih
   panjang / backfill klaim ledger lama.
4. **Manual sesudah auto < 10 menit ditolak 409.** Pencatatan manual
   dalam 10 menit sesudah klaim jalur lain atas nominal yang sama
   ditolak 409 sebagai dugaan pencatatan ganda pembayaran yang sama;
   sesudah 601 detik boleh (`exists-old`). Operator yang memang
   mencatat pembayaran berbeda harus menunggu lewat 10 menit atau
   memeriksa ledger/log lebih dulu. Owner mengesahkan ambang dan
   perilaku ini.
5. **Indeks ledger.** Owner menyetujui rencana indeks di atas untuk
   diuji dan diterapkan di staging, dan memutuskan apakah indeks yang
   sama ikut paket produksi nanti atau ditunda sampai volume ledger
   membenarkannya.

## 6. NOT RUN / residual jujur

- **Regresi konsolidasi audit38 sesudah patch Audit39: NOT RUN.**
  Drive Audit39 terarah hijau di kedua billing, tetapi regresi
  konsolidasi (D20, Audit35-cross, Audit34-MT, D21) belum dijalankan
  ulang sesudah patch ini. Jangan dibaca sebagai regresi hijau.
- **Render UI warganet: NOT RUN** (terblokir kebijakan pada tahap
  ini). Perubahan `history_proforma.php` (teks Bayar manual nonaktif)
  dan label TERTAHAN-DEADLOCK di `payment/index.php` terverifikasi
  dari patch/spec/deploy dan query antrean harness, bukan dari render
  halaman di browser. Simulasi browser UI tetap wajib sebelum klaim
  UI selesai.
- **Produksi, merge, pilot, capture, replay antrean lama: NOT RUN**,
  tidak diotorisasi. Semua perubahan staging saja; status tetap
  PARTIAL / RELEASE HOLD.
- **D17 / response-loss Android pasca-commit: NOT RUN** (tetap
  BLOCKED seperti tahap sebelumnya, tidak dipaksakan).
- **D19 rotasi kredensial produksi: owner-handled**, tidak disentuh
  tahap ini.
- Residual yang tetap terbuka dari tahap sebelumnya tidak ditutup
  tahap ini, antara lain: pindai ledger manual belum terindeks
  (bagian 3 dan 5), residual heuristik > 7 hari (keputusan 3),
  manual tunai warganet nonaktif (keputusan 1), dan temuan lama lain
  yang belum diputuskan owner.

Mohon re-audit independen atas P0 Audit39 di atas (penulis manual lama
410 kedua billing, otorisasi finance deV2, server-derived
nominal/nama/layanan/tanggal, retry + hold deadlock warganet, jendela
7 hari/10 menit beserta residualnya). Tanpa GO/merge/produksi/pilot/
capture sampai owner memutuskan, termasuk lima keputusan di bagian 5.
