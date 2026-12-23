# Audit74 Worker B — Registrasi v2New (katalog produksi, allowlist BANGKA, biaya instalasi, batas kolom, regex/overflow) + kohort warganet (36 yatim, 2 nonpositif) + inventaris cron host bersama stbjkt

**Tanggal:** 16 Desember 2026, ±10:34–10:40 WIB. **Worker B Audit74.**
Acuan: review independen Audit73 `7758095338` butir registrasi +
kohort + cron host bersama. **Produksi read-only saja**: semua query
produksi `SELECT` dalam transaksi READ ONLY diakhiri `ROLLBACK`
(v2New di stbjkt, warganet di laptopgrt), tanpa mutasi/backfill/
settlement/alokasi produksi, tanpa publish GitHub, tanpa merge/
pilot/rilis/capture/replay/kirim/charge. Uji terarah hanya staging
deV2 (fixture katalog dalam transaksi, rollback bersih) dan staging
warganet laptopgrt2 (fixture payment/log dihapus, count kembali
persis awal). Log **918/919/920 lestari** `match_status=logged`,
`amount=NULL`, `applied_at=NULL` di deV2 **dan** v2New produksi;
**containment ON** (warganet produksi `PAYLIST_CONTAINMENT_B_ACTIVE`
hardcode `true`; v2New produksi cabang containment Audit62 utuh),
checkout Midtrans **OFF** (deV2 env `0`; kunci checkout tidak ada di
.env/container produksi v2New dan tidak diubah worker ini),
`min=1`, B14/CAPTURE tetap **false**, Tripay **deferred**, D19/D35
tidak disentuh. Status tetap **HOLD preflight, bukan RELEASE
APPROVED**; jendela owner Warganet 17 Des 02:00–03:00 WIB dan v2New
18 Des 02:00–03:30 WIB bersyarat tidak dibuka oleh laporan ini.

**Ringkasan hasil:** katalog + allowlist + biaya + kohort **PASS
dengan gerbang hari-H**; regex kanonis full-string dan penolakan
overflow katalog **FAIL terarah** (dua cacat kecil di helper
Audit73, dampak finansial saat ini nol karena katalog produksi
aktual bersih dan nilai tertulis adalah nilai server, tetapi wajib
diperbaiki + diuji ulang sebelum port v2New; bukan penghambat
jendela Warganet 17 Des karena registrasi adalah jalur v2New).

## 1) Katalog produksi v2New vs staging deV2 (read-only)

Tabel `pppoe` produksi (DB `v2`, MariaDB 10.5.28) dan staging
(DB `deV2`) sama-sama 12 baris, **tanpa nama ganda**:

| Paket | Produksi | Staging |
|---|---:|---:|
| Promo 50Mbps | **169000** | **159000** |
| 25Mbps | 159000 | 159000 |
| 15Mbps | 180000 | 180000 |
| Promo 75Mbps | 199000 | 199000 |
| Promo 125Mbps | 290000 | 290000 |
| 50Mbps | 199000 | 199000 |
| 100Mbps | 290000 | 290000 |
| Family 250 | 200000 | 200000 |
| ISOLIR / Free 50Mbps | 0 / 0 | 0 / 0 |
| default / default-encryption | kosong | kosong |

- Tepat **8 paket jual publik >Rp0** yang sama namanya di kedua
  lingkungan; helper Audit73 membaca katalog server-side sehingga
  port tidak mengasumsikan harga staging. **Smoke hari-H v2New
  wajib mengharapkan Promo 50Mbps = 169000** (bukan 159000 fixture
  staging); pelanggan produksi memang terbagi 14 baris @159000
  (harga lama) + 4 baris @169000.
- Paket Partner (10/25/50Mbps) ada di `pelanggan` produksi tetapi
  **tidak ada di katalog `pppoe`** kedua lingkungan: registrasi
  sesi operator atas Partner akan ditolak unknown oleh helper
  (jalur operator Partner tetap `cust/add_cust.php`, di luar kedua
  caller registrasi). Free 50Mbps Rp0 operator tetap sah.
- Router produksi tepat dua baris legacy **BANGKA id 1 dan 2**
  (tidak diubah); staging BANGKA + zdin.

## 2) Allowlist BANGKA publik

- Staging: `REGISTRASI_PUBLIK_ROUTER=BANGKA` terpasang di
  `/usr/local/app/deV2/.env` (mode 644 root — residual lama,
  di luar webroot; kunci lain tidak dibaca worker ini).
- **Produksi: kunci belum terpasang** (tidak ada di
  `/usr/local/app/v2New/.env` mode 600 maupun env container).
  Konsekuensi port apa adanya = registrasi publik **fail-closed
  untuk semua router** (aman, tetapi signup publik mati). Gerbang
  hari-H v2New: pasang `REGISTRASI_PUBLIK_ROUTER=BANGKA` eksplisit
  sebelum port, verifikasi render publik tepat router BANGKA +
  8 paket jual dan POST publik router lain/`__default__` ditolak,
  tanpa mengubah dua baris router legacy. Ini gerbang yang sudah
  tercatat di checklist Audit73, kini terkonfirmasi belum terpasang
  di produksi — bukan temuan baru yang membuka arsitektur baru.
- Hash registrasi produksi masih kode lama (`regist/index.php`
  `57a2ccee…`, `proses_registrasi.php` `55464b41…`,
  `router_scope.php` `98f35245…`); staging persis freeze Audit73
  (`98b97d50…` / `43fd9acc…` / `4941e9aa…`). Port **BLOCKED
  jendela**.

## 3) Aturan biaya instalasi vs kebijakan aktual

- Kebijakan publik aktual produksi adalah JS `regist/index.php`
  baris 592–606: `Family 3Mbps` → 350000, selain itu 0; input
  readonly. Helper Audit73 menegakkan aturan persis sama
  server-side kedua caller. **Cocok.**
- `Family 3Mbps` **tidak ada di katalog** produksi maupun staging,
  sehingga biaya efektif semua paket jual aktual = **Rp0** dan
  POST biaya bukan-nol ditolak. Bila owner kelak menambah paket
  itu ke katalog, aturan 350000 langsung berlaku tanpa perubahan
  kode — keputusan katalog, bukan kode.
- Riwayat `proforma.biaya_instalasi` produksi: 255×Rp0, 12×150000,
  4×100000, 1×300000, 1×250000. Nilai bukan-nol itu berasal dari
  jalur operator `cust/add_cust.php` (input manual, default 0),
  bukan registrasi publik; helper tidak mengubah jalur operator
  tersebut. Tidak ada bukti kebijakan publik lain (mis. biaya
  per paket jual aktual) di kode produksi.

## 4) Nominal dalam batas kolom DB

| Kolom | Tipe | Batas |
|---|---|---:|
| `pelanggan.tagihan` | `decimal(10,0)` | 9.999.999.999 |
| `proforma.tagihan` / `proforma.biaya_instalasi` | `decimal(10,2)` | 99.999.999,99 |
| `payment.tagihan` (v2New + warganet) | `decimal(10,2)` | 99.999.999,99 |
| `qris_notif_log.amount` | `bigint unsigned` | — |

Katalog produksi maksimum 290000 dan biaya maksimum aturan 350000
jauh di dalam batas; `pelanggan` tidak punya kolom
`biaya_instalasi` (hanya proforma). SQL_MODE kedua DB
`STRICT_TRANS_TABLES`, sehingga overflow decimal saat INSERT
adalah error + rollback caller, bukan pemotongan diam-diam.
**Namun helper sendiri tidak punya guard batas** — lihat §5.

## 5) Regex kanonis full-string + overflow: FAIL terarah staging

Uji terarah deV2 atas `rs_registrationPlanPrice()` freeze Audit73
(katalog nyata Promo 50Mbps 159000; fixture katalog dalam
transaksi lalu rollback, count bersih):

- **PASS ditolak:** spasi depan/belakang, `+159000`, nol depan,
  `159000.00`, negatif, CRLF akhir, array, int bukan string, dan
  POST overflow (`9223372036854775807`, `…808`, 20 digit) untuk
  tagihan maupun biaya — cast `(int)` jenuh tidak sama harga
  katalog normal sehingga ditolak.
- **FAIL 1 — newline akhir lolos:** POST `tagihan="159000\n"` dan
  `biaya_instalasi="0\n"` **diterima**. Sebab: pola
  `/^(0|[1-9][0-9]*)$/` tanpa modifier `D` — `$` PHP cocok sebelum
  newline final. Dampak finansial nol (nilai tertulis int server
  yang sama), tetapi bukan full-string kanonis seperti diminta
  review.
- **FAIL 2 — overflow katalog diterima:** fixture katalog
  `100000000` (> batas `decimal(10,2)`) diterima helper; fixture
  `99999999999999999999` diterima dengan harga jenuh
  `PHP_INT_MAX=9223372036854775807`, dan
  `rs_registrationCatalogOptions()` ikut **menawarkan** paket
  overflow itu di dropdown publik. POST string raksasa yang sama
  ikut jenuh ke nilai yang sama sehingga lolos perbandingan.
  INSERT sesudahnya akan error STRICT + rollback (tanpa kredit/
  akun setengah), jadi ini cacat ketersediaan/integritas katalog,
  bukan pelunasan salah — tetapi penolakan overflow yang diminta
  review belum terbukti untuk sisi katalog.
- Katalog comment ber-spasi/newline tepi diterima sesudah `trim`
  (perilaku lama, dicatat); nol depan katalog ditolak.

**Perbaikan kecil wajib sebelum port v2New** (bukan siklus
pengembangan baru): pola `\A(0|[1-9][0-9]*)\z` untuk POST dan
comment katalog, tolak panjang digit > 8 / nilai > 99.999.999
(batas `decimal(10,2)` proforma) di helper **dan** dropdown,
lalu uji ulang terarah kasus di atas + regresi deV2 atas freeze
baru. Selama katalog produksi aktual bersih (§1) tidak ada
eksploitasi dari POST saja; gerbang ini menutup katalog rusak/
salah isi operator di masa depan.

## 6) Kohort warganet: 36 yatim + 2 nonpositif, guard alokasi/settle

Baca ulang produksi warganet (laptopgrt, DB `warganet`, READ ONLY):
49 ID eksplisit Audit73 utuh **35 NULL + 14 kosong, semua UNPAID,
delta 0**, label kosong UNPAID sekarang tetap tepat 49 (tidak ada
label hilang baru). Agregat: **36/49 referensi pelanggan yatim**,
**2/49 tagihan Rp0** (ID 531, 1050; keduanya yatim, tanpa kode,
`id_pelanggan`/`layanan` kosong), hanya 2/49 berkode (ID 1247
tagihan 3500 kode 103; ID 1248 tagihan 43500 kode 104 — **keduanya
juga yatim**), 47/49 tanpa kode. Tanpa mutasi/backfill; snapshot
kohort produksi tetap **BLOCKED jendela**.

Guard terverifikasi (kode kandidat staging warganet laptopgrt2,
hash `paylist_match.php` `fd15acc6…`, `paylist_apply.php`
`ecd31564…`, `kode_unik_alloc.php` `298a2a60…`) + uji fixture
staging **9 PASS / 0 FAIL** (count payment/log/pemasukan
1159/3110/1273 kembali persis sesudah fixture dihapus):

1. **Tidak ada alokasi otomatis.** Satu-satunya pemanggil
   `warganet_alokasi_kode_unik()` adalah `payment/checkout.php`
   dengan gerbang status tepat `UNPAID` dan `amount <= 0` ditolak
   sebelum alokasi. Dua baris Rp0 karena itu tidak bisa mendapat
   kode lewat jalur sah mana pun; 47 baris tanpa kode tidak
   dialokasikan oleh sweep/cron/matcher. Residual jujur: fungsi
   alokator inner sendiri tidak memeriksa amount/status/pelanggan
   (bergantung pemanggil), dan baris yatim positif yang tautan
   checkout-nya dibuka manual bisa mendapat kode — itu tindakan
   manual per tautan, bukan otomatis, dan settle-nya tetap
   terblokir butir 3. Guard amount/status di dalam alokator
   disarankan sebagai pertahanan berlapis bila berkas itu disentuh
   lagi, bukan syarat jendela.
2. **Tanpa kode = bukan kandidat settle.** Matcher hanya mengambil
   `status IN (UNPAID,PENDING,EXPIRED) AND kode_unik IS NOT NULL`;
   fixture nol yatim dan positif yatim tanpa kode terbukti bukan
   kandidat. Event amount ≤0 juga ditolak matcher (`tanpa
   nominal`).
3. **Berkode yatim tidak auto-settle.** Fixture yatim berkode
   memang menjadi kandidat nominal matcher, tetapi eligibilitas
   temporal tanpa ledger generasi alokasi = `temporal-uncertain`
   (karantina operator, eligible kosong); dan apply yang dipaksa
   `matched` gagal `pelanggan tidak ditemukan` dengan rollback —
   payment tetap UNPAID, pemasukan 0. Jadi ID 1247/1248, bahkan
   bila generasi teramati ditanam saat bootstrap, tidak bisa
   mengkredit siapa pun secara otomatis; pelepasan hanya manual
   berbukti operator. Identitas kohort (`__default__`) adalah
   pemetaan merchant saja, **bukan kelayakan pembayaran**, persis
   batas review.
4. Rekonsiliasi hari-H tetap: verifikasi 49 ID persis, delta per
   ID ke owner/auditor, invoice label kosong baru tidak masuk
   kohort, tanpa mengganti ID.

## 7) Inventaris dampak cron host bersama stbjkt

Host stbjkt menjalankan produksi v2New (:4660) berdampingan deV2
staging (:4600), wa-netter, shnetNew, rt12, iqra, portainer.
Perubahan cron Audit73 adalah perubahan **host bersama**, bukan
mutasi DB/container/berkas produksi v2New:

| Item | Jadwal / isi | Dampak / catatan |
|---|---|---|
| `/etc/cron.d/paylist-deny-refresh` (644 root) | refresh `37 */6`, status `47 * * * *`, root, log `/var/log/paylist-deny.log` | Profil `v2new` saat ini menarik dari **laptopgrt2 (warganet staging)** dan mengimpor ke deV2 gen41 FRESH (log 09:47 WIB) — orkestrasi staging di host produksi. Di jendela: ganti profile/config menjadi produksi atau jeda/cabut cron staging, jangan dua orkestrasi berebut generation |
| `/opt/paylist/` (700 root) | script 700, env/kunci 600 root | Kepemilikan + mode benar; secret tidak dibaca/ditulis laporan ini |
| `/etc/tmpfiles.d/paylist-deny.conf` | `d /run/paylist-deny 0700 root` | Runtime lahir ulang pasca-reboot; snapshot 600 |
| Log deny | 2,4 KB, mode 600, **tanpa logrotate** | Tumbuh ±28 baris/hari; pasang rotasi sebelum port agar tidak menumpuk di disk bersama |
| Cron staging lain | `dev2-effect-worker` + `dev2-a34-watchdog` tiap menit, `dev2-cb-retry-worker` tiap menit (sleep 20/30) | Beban menit-an bersama produksi; quiescence jendela wajib menjeda/menghitung worker ini |
| `disk-guard` jam-an, `wa-jfif-cleanup` 03:30 | — | 03:30 di luar jendela 02:00–03:30 v2New tetapi berbatasan; disk `/` 81% terpakai, sisa 2,7 GB — ruang dump+klon restore drill adalah gerbang nyata |
| Alert cron | baris alert di crontab root terparkir komentar `AUDIT71-D35-PARKED` | D35 utuh, tidak ada cron alert produksi aktif |

Tembakan terjadwal deny berikutnya 12:37 WIB hari ini adalah
bukti worker A; laporan ini tidak mengklaimnya.

## 8) Matriks closure butir review 7758095338 (Worker B)

| Butir | Status | Bukti |
|---|---|---|
| Katalog produksi + allowlist BANGKA publik | **PASS verifikasi; gerbang hari-H** | §1–2: 8 paket jual, Promo produksi 169000; allowlist staging BANGKA, produksi belum terpasang = fail-closed, wajib pasang sebelum port |
| Biaya instalasi cocok kebijakan aktual | **PASS** | §3: JS produksi Family 3Mbps 350000/selain itu 0 = helper; paket itu absen katalog, efektif Rp0; riwayat bukan-nol dari add_cust operator |
| Nominal dalam batas kolom DB | **PASS aktual; guard helper FAIL** | §4–5: katalog maks 290000 ≪ decimal(10,2); helper menerima katalog >batas/overflow |
| Regex kanonis full-string + tolak overflow | **FAIL terarah** | §5: POST overflow ditolak, tetapi newline akhir lolos dan overflow katalog diterima + ditawarkan dropdown; perbaikan `\A…\z` + batas digit sebelum port v2New |
| Kohort 36 yatim + 2 nonpositif tidak auto-allocate/settle | **PASS** | §6: produksi delta 0; checkout satu-satunya alokator + amount>0; tanpa kode bukan kandidat; berkode yatim karantina temporal + apply rollback; fixture staging 9/0 |
| Tanpa mutasi produksi/backfill | **PASS** | READ ONLY + ROLLBACK; fixture staging rollback/dihapus count persis |
| Inventaris cron host bersama stbjkt | **PASS** | §7, termasuk profil staging di host produksi + disk 81% + tanpa logrotate |
| Lestarikan 918/919/920, containment ON, checkout OFF, min=1, B14/CAPTURE false, Tripay deferred, D19/D35 | **PASS lestari** | Kepala laporan; min/B14/CAPTURE/Tripay/D19/D35 tidak diubah worker ini, verifikasi ulang hari-H |

Kesimpulan: tidak ada penghambat baru untuk persiapan jendela
Warganet dari butir Worker B. Untuk v2New, dua gerbang kecil
wajib sebelum port: (1) pasang allowlist produksi BANGKA +
smoke harga katalog produksi 169000, (2) perbaiki regex
full-string + batas overflow katalog di helper/dropdown dan uji
ulang terarah. Kohort 49 tetap identitas pemetaan saja; 36 yatim
dan 2 baris Rp0 tidak dialokasikan/dilunasi otomatis oleh guard
yang ada. Bukan RELEASE APPROVED, bukan izin merge/pilot/port.
