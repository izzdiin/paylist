# Audit69 Pekerja B — Kompatibilitas live Warganet read-only + caller terisolasi: DDL kompatibel PASS, caller legacy/kandidat PASS, dua blocker port alokasi WG terbukti (deny-meta bootstrap + merchant registry)

**Tanggal:** 16 Desember 2026, ±02:26–02:37 WIB. **Status: PASS
bersyarat untuk checkpoint DB; port kode alokasi WG BELUM boleh
tanpa mekanisme deny + seed merchant (FAIL dinyatakan di §4).**
Acuan: keputusan owner `review-7747066385.txt` butir 1–2, review
independen `review-7747022662.txt`, laporan `audit68.md` +
`audit68-ddl-wg.md` (+ judul/matrik `audit68-ddl-v2new.md`,
`audit68-drift-fence.md`). **Produksi tidak dimutasi**: probe
produksi hanya SELECT agregat dalam sesi
`TRANSACTION READ ONLY` lewat container `warganet` yang berjalan
(image `sha256:4d1e3714…`), tanpa nilai pelanggan/secret di
keluaran; smoke akhir root 302 / notify GET 405, log
918/919/920 lestari. Uji caller di klon terisolasi baru
`laptopgrt:~/audit69-wg` (700, 29M) + DB `a69_wg` pada instance
rehearsal audit68 (MariaDB **10.11.14** persis, bind
127.0.0.1:13306, dimatikan lagi sesudah uji) dengan PHP
**7.4.33** image produksi persis. Checkout Midtrans OFF, tanpa
kirim WA live (sink 127.0.0.1:9 di salinan legacy, env gateway
kandidat kosong), tanpa MikroTik, tanpa charge, tanpa replay
antrean lama. Artefak lokal: `audit69-wg-work/` (probe, harness,
log); salinan html legacy/kandidat + DB klon tetap di laptopgrt
menunggu izin hapus per item owner, tidak dihapus sepihak.

## 1) Keadaan live produksi (read-only, 02:28 WIB)

Runtime persis target: PHP 7.4.33 (`Asia/Jakarta`), MariaDB
10.11.14, DB `warganet`, `log_bin=0`, sql_mode
`STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`,
charset server/connection `utf8mb4`, collation
`utf8mb4_general_ci`, zona DB `SYSTEM/WIB`, page 16K, row format
dynamic. Objek: **39 tabel, 0 view, 0 trigger, 0 routine,
0 event** — sama dengan probe audit68. Semua 39 tabel **InnoDB**
(total data+indeks ±4,88 MB, estimasi 10.840 baris); collation
tabel 37× `utf8mb4_general_ci` + 2× `utf8mb3_general_ci`
(`users`, `transaksi` — di luar cakupan DDL/trigger kandidat).
FK 5 (termasuk `pemasukan`/`proforma`/`instalasi` →
`pelanggan.id_pelanggan`), CHECK constraint 0. Grant user
aplikasi: `USAGE` + `ALL PRIVILEGES` (pada DB-nya; tanpa
PROCESS — `INNODB_TRX` ditolak 1227, jadi hitungan transaksi
terbuka tidak terbaca dari user ini; processlist hanya sesi
probe sendiri). Beban host load 1,6–3,1 selama probe; disk
bebas 396G (9% terpakai).

Hitungan hidup saat probe: `payment` 1.099 (PAID 963, UNPAID
96, PENDING 5, EXPIRED 35, status lain 0), `paylist_log` 3.942
(logged 3.908, matched 34, ambiguous 0), `pemasukan` 1.248,
`pelanggan` 62, `paylist_config` 1 baris, `midtrans` 1 baris.
918/919/920: `logged`, `amount=NULL`, `applied_at=NULL`.

## 2) Kompatibilitas DDL kandidat vs live — PASS

DDL yang dinilai persis berkas audit68
`audit68-ddl-warganet.sql`, SHA256
`dd3fa64d60f2fd170977be33ba4f438772a6b6e42795b668aea016312a99f8e0`
(57.289 byte, hash terverifikasi ulang lokal + di host klon):
31 tabel baru, 5 ALTER (9 kolom `payment` + 5 kolom
`paylist_log`, semua nullable/default; 5 indeks **non-unik**),
seed minimum fail-closed, 73 trigger.

| Cek live | Hasil | Status |
|---|---|---|
| 31 tabel kandidat sudah ada? | 0 ada | **PASS** — tidak ada konflik nama/definisi parsial |
| Kolom kandidat di `payment`/`paylist_log` sudah ada? | 0 ada | **PASS** |
| Indeks kandidat (`idx_a40_*`, `idx_receipt_ref`, `idx_a37_*`) sudah ada? | 0 ada | **PASS** — tidak ada indeks senama beda definisi |
| Definisi kolom/indeks legacy vs pra-DDL audit68 | `payment` 12 kolom, `paylist_log` 15, `pemasukan` 10, persis probe audit68 (tipe/null/default/collation sama); indeks lama hanya PK + `idx_kode_unik`, `dedupe_key` unik, `id_pelanggan` | **PASS** |
| Trigger live di tabel target (payment/paylist_log/pemasukan/pelanggan/deposit/saldo_mitra/saldo_history/pemasukan_hotspot) | 0 trigger | **PASS** — 73 trigger kandidat tidak menimpa trigger lama |
| Engine tabel target trigger/ALTER | semua InnoDB `utf8mb4_general_ci` | **PASS** |
| Ukuran tabel target | payment data 147.456 + indeks 16.384; paylist_log 1.589.248 + 278.528; pemasukan 196.608 + 49.152 byte; avg row 138/412/161 | **PASS** — bangun 5 indeks non-unik kecil (input idtrx ±25–27 KB); durasi tetap tunduk metadata lock (audit68: ALTER menunggu transaksi terbuka) |
| Collation kandidat tersedia | `SHOW COLLATION utf8mb4_uca1400_ai_ci` = 1 baris; `ascii_bin`, `utf8mb4_general_ci`, `utf8mb4_bin` ada (catatan: `information_schema.COLLATIONS` menampilkan nama uca tanpa prefiks charset, filter nama penuh di probe pertama kosong — diverifikasi ulang, bukan ketiadaan) | **PASS** |
| Konflik seed | tabel seed belum ada, jadi assert seed tidak bisa konflik dengan nilai lama; seed lahir fence min=1, alert enabled=0 nomor kosong, retention `__default__` 30/v1 + 1 history | **PASS** |
| Duplikat kunci kandidat dari data lama | tabel kandidat lahir kosong; kolom baru NULL/default; indeks baru non-unik — tidak ada jalur gagal unik dari data lama | **PASS** |

Semantik collation terukur di klon 10.11.14: uca1400 dan
general_ci sama-sama case-insensitive + trailing-space-equal;
`ascii_bin` (snapshot merchant/retention, registry/alias/
tenant/tombstone) case-sensitive, trailing-space tetap equal
(PAD SPACE) — ID merchant hasil generate tidak ber-trailing
space, jadi tidak ada celah praktis. Di data live, distinct
case-insensitive = distinct binary untuk `payment.idtrx`
(1.075=1.075), `pemasukan.idtrx` (1.081=1.081) dan
`paylist_log.dedupe_key` (3.942=3.942): tidak ada varian
huruf besar/kecil atau spasi ekor yang akan berubah makna saat
kunci pindah collation; ketiganya ASCII bersih (non-ASCII 0,
spasi ekor 0, panjang maks 27/27/56).

## 3) Duplikat, NULL, tanggal live — PASS untuk DDL, residual caller dicatat

- **Kode unik aktif unik: PASS.** Duplikat `kode_unik` di
  UNPAID+PENDING = 0 grup. Tetapi hanya 4 dari 96 UNPAID
  berkode (101–105) dan 0 dari 5 PENDING berkode; 92 UNPAID
  tanpa kode adalah invoice legacy yang baru berkode saat
  checkout/alokasi — inilah jalur yang terblokir §4. PAID
  berkode 33 baris (rentang 1–849, 5 di luar kelas 59–199,
  historis), EXPIRED berkode 0.
- **idtrx ganda: DDL PASS, caller wajib sadar.** `payment.idtrx`
  7 grup duplikat/31 baris (maks 12), aktif 4 grup/20 baris,
  grup aktif berbeda tagihan 2; `pemasukan.idtrx` 13 grup/26
  baris (semua beda tanggal, pelanggan/tagihan sama);
  tumpang-tindih idtrx payment↔pemasukan 790 distinct.
  Indeks kandidat non-unik jadi tidak menghalangi DDL, dan
  kode kandidat memang menangani idtrx ganda eksplisit
  (checkout/callback mengambil baris terbaru + binding
  provider; komentar kode menyebut idtrx lama bisa ganda).
  `pemasukan.idtrx` NULL 9 + kosong 146, `tipe_payment` NULL
  561 — indeks ledger manual tetap terbangun, kunci ledger
  (tipe,tanggal,pelanggan) duplikat 0 grup.
- **dedupe/matched: PASS dengan residual orphan.**
  `dedupe_key` duplikat 0, kosong 0. Matched 34 semua
  `amount`+`applied_at`+`matched_id_payment` terisi;
  duplikat `matched_id_payment` 0; logged ber-`applied_at` 0;
  matched tanpa `applied_at` 0. Residual: 2 matched menunjuk
  `payment` yang sudah tidak ada (Nov 2026, applied terisi)
  dan 13 matched menunjuk pelanggan yang sudah tidak ada —
  tidak menghalangi DDL (tanpa FK kandidat), tetapi ledger
  klaim lahir kosong tidak boleh menganggap keduanya eligible;
  fixture retarget §5 membuktikan pola itu tertahan.
- **NULL bentuk lama:** `payment.id_pelanggan` kosong 3
  (UNPAID), non-numerik 3 (= kosong itu), leading-zero 3,
  orphan pelanggan 155 (historis); `pemasukan` orphan 3,
  `proforma` orphan 1. `tagihan<=0` 3 baris payment.
  `paylist_log.amount` NULL 3.873 dari 3.908 logged (35 logged
  ber-amount, Nov–Des 2026, semua belum applied — antrean
  first-delivery/rematch yang memang dikarantina containment
  B), `notif_time` kosong 3.876, non-kosong 66 semua format
  tanggal-teks (bukan epoch digit), panjang maks 24.
- **Tanggal: PASS.** Tidak ada tanggal nol/masa depan
  (>+1 hari) di `payment.waktu` (2024-01 s.d. 2026-12),
  `paylist_log.received_at` (2026-11 s.d. 2026-12, NULL 0),
  `pemasukan.tanggal_pembayaran` (2023-04 s.d. 2026-12);
  `applied_at < received_at` 0. EXPIRED 35 semua >30 hari
  (tanpa kode, jadi bukan kandidat matcher), UNPAID >30 hari
  95 dari 96. `pemasukan.tagihan` semua numerik positif.
  `pelanggan.id_pelanggan` maks 999.999.997, auto-increment
  999.999.998 — dekat batas int, keadaan lama di luar DDL ini.

## 4) Dependensi merchant/deny Warganet — FAIL port alokasi (blocker nyata, bukan DDL)

Review meminta cek apakah WG punya dependensi yang sama
dengan v2New. **Ya, dua-duanya, dengan bentuk WG sendiri:**

1. **Deny freshness + bootstrap: FAIL.** Alokator kandidat
   `warganet_alokasi_kode_unik` memanggil
   `warganet_legacy_deny_totals` yang menolak meta hilang,
   versi/generation/epoch <1, umur >24 jam, digest/count/log
   tidak cocok — fail-closed. Seed DDL WG membiarkan
   `paylist_legacy_deny_meta` **kosong (0 baris)**, dan fungsi
   sync `warganet_legacy_deny_sync` **tidak bisa bootstrap**:
   tanpa baris meta ia gagal `sync deny-list gagal` (meta
   hilang), dan epoch tersimpan <1 juga ditolak. Terbukti di
   klon (§5): alokasi sebelum meta ada = `null`, sync tanpa
   meta = gagal; sesudah inisialisasi meta sintetis manual
   (id=1, version 0, generation 0, source_epoch 1) sync gen1
   berhasil dan alokasi jalan; meta dibasikan 25 jam alokasi
   kembali `null`; resync segar alokasi jalan lagi. Artinya
   mekanisme deny produksi WG wajib menyediakan, sebelum port
   alokasi: inisialisasi baris meta awal yang terverifikasi +
   sumber otoritatif snapshot deny + sync atomik berkala
   <24 jam + fail-closed terlihat operator — persis kelas
   mekanisme yang disetujui owner untuk v2New, dan tidak boleh
   diisi fixture staging/refresh timestamp membabi buta.
   Sumber otoritatif deny WG belum ada di cakupan pekerja ini:
   **NOT RUN/BELUM**.
2. **Merchant registry: FAIL untuk invoice bernama mitra.**
   WG tidak memetakan router→merchant; snapshot merchant
   diambil dari `payment.nama_mitra`. Registry/alias seed
   kosong, resolusi nama non-kosong tanpa alias = `null`, dan
   alokator berhenti `null` (terbukti klon). Live:
   `nama_mitra` distinct 4 nama; UNPAID 96 = NULL 35 + kosong
   14 + **bernama 47 baris** yang alokasinya terblokir sampai
   4 nama itu terdaftar terverifikasi di registry/alias
   (nilai nama tidak dicetak di laporan ini; operator
   memegangnya dari data produksi). Invoice `nama_mitra`
   NULL/kosong memakai `__default__` dan terbukti jalan.
   `pelanggan.router` terisi 62/62 dengan 2 nilai distinct —
   relevan untuk scope manual/provisioning, bukan kunci
   merchant WG.
3. Dampak urutan: checkpoint **DB saja** (DDL + kode legacy
   tetap) tidak terblokir dua hal ini — caller legacy di atas
   skema baru PASS §5. **Port kode kandidat** yang mengaktifkan
   alokasi checkout terblokir sampai deny terinisialisasi+segar
   dan merchant bernama terdaftar, atau owner menerima tertulis
   alokasi fail-closed untuk invoice bernama/selama deny belum
   segar. Ini bukan izin mutasi produksi baru.

## 5) Caller terisolasi runtime target — PASS

Klon segar: skema produksi audit68 (SHA
`e82dc1c3…`, 39 tabel) + seed sintetis berskala produksi
(payment 1.103, log 3.925, 918ok=3) + DDL persis **dua kali**
rc=0 stderr kosong (30 + 35 dtk di host berbeban), hasil
**70 tabel, 73 trigger**, fence 1/0, alert enabled=0 wa_len=0,
retention `__default__`/30/v1 + history 1, deny/merchant/
evidence/claims 0, 918ok=3. Paritas deterministik klon vs
staging: **547 baris, 73 trigger, hash
`18b56fceac04fefe054dcb03821e07a8bb1c9ac6997956e0720ebfdef77dbdca`
identik** dengan audit68. Html kandidat = core 21 rehearsal +
overlay drift merged-wg; hash set final 25 berkas terhitung
ulang **`8e9e0b7d28fb287466096ff59d6432a08958a5949d4b034695e36f4da281cba4`
persis freeze audit68**. Html legacy = salinan utuh produksi
(755 berkas PHP; log/upload dikecualikan), `db_config` diganti
klon, URL gateway WA di salinan diganti sink mati.

| Uji caller | Hasil | Status |
|---|---|---|
| Lint PHP 7.4.33 kandidat final 25 | 25/25 | **PASS** |
| Lint PHP 7.4.33 legacy caller (notify/apply/catat/containment/qris/checkout/alloc/status-handler/index/finance-in/cust-in/bayar) | 13/13 | **PASS** |
| Legacy writes kolom lama di skema+trigger baru (harness audit68) | **24 PASS / 0 FAIL** (termasuk snapshot immutable + generasi append-only ditolak trigger, 918 lestari) | **PASS** |
| Retarget ledger kosong (harness audit68) | **9 PASS / 0 FAIL** | **PASS** |
| Alokasi/deny/merchant (harness baru audit69) | **13 PASS / 0 FAIL** — termasuk dua FAIL-port yang dibuktikan sebagai perilaku fail-closed §4 | **PASS** (perilaku); kesiapan port **FAIL** §4 |
| HTTP kandidat: notify GET, finance/in, cust/in, manual_in GET, payment/index tanpa sesi, checkout tanpa idtrx | 405, 410, 410, 405, 302, 200 pesan tidak ditemukan | **PASS** |
| HTTP legacy di skema baru: notify GET, payment/index tanpa sesi | 405, 302 | **PASS** |
| Legacy notify first-delivery (fixture sintetis, secret sintetis seed) | matched+apply ok, PAID, pemasukan tepat 1; duplikat tanpa kredit kedua | **PASS** |
| Kandidat notify first-delivery (alokasi dulu → generasi tercatat → notify waktu segar) | matched+apply ok, PAID, pemasukan tepat 1; duplikat tanpa kredit kedua | **PASS** (percobaan pertama FAIL karena `notif_time` fixture mendahului generasi alokasi 8 dtk sehingga matcher menahan temporal — fixture diperbaiki, bukan kode; dicatat apa adanya) |
| Kandidat rematch event logged lama | tetap UNPAID, pemasukan 0, `apply_note` containment B karantina tercatat (respons `rematch:true` tetapi nol kredit) | **PASS** |
| Kandidat manual_in HTTP terautentikasi sintetis (sesi+CSRF+role+router registry sintetis) | 200, PAID, pemasukan tepat 1, outbox manual/mikrotik pending 1; replay operation_key sama tanpa kredit kedua | **PASS** |
| Kandidat payment/index terautentikasi | 200, 75.871 byte, judul `Payment \| MMS` | **PASS** render (simulasi browser klik audit68 6/2, residual showTab/toggleNightMode diterima owner — tidak diulang) |
| Kandidat checkout GET invoice UNPAID, checkout OFF | 200, 3.336 byte, tanpa charge | **PASS** terbatas (jalur charge Midtrans NOT RUN, memang OFF) |
| Effect outbox kandidat notify | tidak ada baris baru (no_hp + router fixture kosong); outbox akhir hanya manual/mikrotik pending 1, alert outbox 0, fence tetap 1 | **PASS** sesuai fixture; kirim WA/MikroTik live **NOT RUN** |

Total harness caller terstruktur 20 PASS / 2 FAIL pada run
pertama (dua FAIL = notify kandidat fixture-waktu di atas),
run perbaikan kandidat notify **PASS**; tidak ada fatal/parse
error di log container klon. Regresi kanonis penuh 639 atas
freeze final **NOT RUN** di pekerja ini (pekerja regresi
terpisah); cron legacy penuh, status API/charge Midtrans, dan
backup/restore produksi hari-H juga **NOT RUN** di sini.

## 6) Kesimpulan per gerbang

- **Kompatibilitas live untuk DDL Warganet: PASS.** Tidak ada
  konflik tabel/kolom/indeks/trigger/seed/collation/engine;
  duplikat dan NULL/tanggal live tidak menghalangi DDL
  aditif non-unik ini. Batas rehearsal sintetis yang diterima
  owner tertutup sebagian oleh cek live read-only ini; sisa
  risiko data-spesifik adalah durasi/metadata lock saat
  jendela dan perilaku atas baris orphan/idtrx ganda yang
  sudah dinyatakan.
- **Caller legacy di skema baru: PASS** (checkpoint DB lalu
  kode legacy tetap aman pada bukti ini). **Caller kandidat
  final 25 di runtime target: PASS** untuk notify/manual/
  rematch/checkout-GET/index, dengan dependensi nyata
  (db_config zona Asia/Jakarta, SDK/QR/routeros di salinan,
  outbox antre tanpa kirim).
- **Port alokasi WG: FAIL/BELUM** sampai (a) deny-meta
  terinisialisasi terverifikasi + mekanisme sync segar <24 jam
  dari sumber otoritatif, dan (b) 4 nama mitra live terdaftar
  di merchant registry/alias terverifikasi (47 UNPAID aktif
  bernama terdampak). Keduanya disiapkan+dibuktikan di
  staging/klon dulu sesuai keputusan owner; aplikasi produksi
  hanya dalam cakupan migrasi/port bersyarat yang sudah ada.
- Produksi tidak dimutasi, 918/919/920 lestari, containment B
  produksi tetap, checkout OFF, fence min=1, B14/CAPTURE
  false, Tripay deferred, D19 owner. Review SQL persis,
  regresi final, jendela 60 menit terkonfirmasi, dan
  backup/restore hari-H tetap gerbang terpisah di luar pekerja
  ini.
