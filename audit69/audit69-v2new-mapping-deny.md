# Audit69-C — Merchant/router mapping v2New + deny freshness: mekanisme PASS di staging deV2, aplikasi produksi BLOCKED pada gerbang eksekusi (belum dijalankan)

**Tanggal:** 16 Desember 2026, ±02:26–02:35 WIB. **Pekerja C.**
Acuan: review independen `7747022662`, keputusan owner `7747066385`
butir 2, `audit68.md` + `audit68-ddl-v2new.md` §6 (dua blocker
port), `audit59-d36-fence.md` (D36), `deny-sync.md` (semantik deny).
**Produksi tidak dimutasi** kedua billing: v2New (stbjkt, container
`v2New`, DB `v2`, MariaDB 10.5.28, 41 tabel, registry/alias/deny
belum ada) dan warganet (laptopgrt, DB `warganet`) hanya dibaca
`SELECT` dalam sesi `TRANSACTION READ ONLY`. Uji tulis hanya di
staging deV2 (DB `deV2`). Tanpa impor fixture staging ke produksi,
tanpa kirim live/charge/replay, checkout OFF, B14/CAPTURE false,
Tripay deferred, D35 tidak diaktifkan. Log **918/919/920 lestari**
`logged`, `amount=NULL`, `applied_at=NULL` di produksi kedua
billing dan deV2, awal dan akhir.

**Hasil persis: harness deV2 40 PASS / 0 FAIL** (cleanup harness
sempat fatal pada kolom `pelanggan.id` sesudah 40 PASS; fixture
dibersihkan skrip terpisah dan terverifikasi: proforma `A69-%` 0,
pelanggan fixture 0, registry/alias kembali 50/52). Baris
`qris_allocation_generations` fixture append-only tertinggal
(konvensi append-only, sama seperti fixture audit sebelumnya).
Percobaan backup dump pra-harness **gagal** (`mysqldump`/
`mariadb-dump` tidak ada di container deV2, berkas kosong di
`stbjkt:/root/backup-audit69-20261216/`) — tidak diklaim sebagai
backup; pemulihan set deny dibuktikan digest/count identik.

Alat (`audit69-c-work/`, SHA-256): `harness-a69.php`
`20a6de7f…`, `deny_status.php` `42048298…`,
`deny_import_validate.php` `69c1d2fe…`; log di
`audit69-c-work/logs/`. Kode deV2 yang diuji:
`bayarQR/qris_match.php` `60e246d2…` (freeze audit68, tidak diubah
pekerjaan ini).

## 1) Mapping merchant/router nyata v2New (produksi read-only)

Fakta produksi terverifikasi 16 Des ±02:27 WIB:

| Fakta | Nilai |
|---|---|
| Pelanggan | 26, **26/26 `router='BANGKA'`** (hex `42414E474B41`, tanpa spasi/case varian) |
| Tabel `router` | 2 baris, **keduanya bernama `BANGKA`** (id 1 dan 2; host/user/password tidak dibaca/dicatat) |
| Proforma | PAID 262, UNPAID 11; `router` NULL 270, `BANGKA` 3 (ketiganya PAID) |
| Registry/alias/deny produksi | belum ada (menunggu DDL audit68) |

Mapping yang disiapkan (dieksekusi hanya di jendela migrasi/port,
sesudah DDL + preflight PASS):

1. **Satu merchant** untuk label router nyata `BANGKA`, dibuat di
   produksi lewat jalur resmi `qris_d36_create_merchant($db,
   'BANGKA', 'owner-mapping-audit69')`. `merchant_id` opaque
   `mid_<32hex>` **dibangkitkan saat itu di produksi** — bukan
   disalin dari staging (staging `mid_6d150e02…` adalah fixture/
   observed deV2, dilarang diimpor), bukan dikarang di laporan ini.
2. Alias terbuka tepat satu: `BANGKA` kind `created` dari
   create_merchant. Tidak ada alias tambahan, tidak ada fallback
   lintas tenant: label tak dikenal → resolve `null` → alokasi
   fail-closed (terbukti §3).
3. Dua baris tabel `router` bernama sama tidak bisa dibedakan oleh
   `pelanggan.router`/`proforma.router` (label saja) — keduanya
   memetakan ke merchant yang sama. **Konfirmasi owner saat
   jendela:** bila dua baris itu dimaksudkan tenant berbeda,
   label harus dibedakan dulu sebelum port; mapping nama tidak
   bisa memisahkannya.
4. Caller pembuat invoice: `cron/cronetter.php` dan
   `cust/add_cust.php` mengisi `proforma.router` dari
   pelanggan/sesi (alokasi mensnapshot merchant BANGKA).
   `regist/index.php` + `regist/proses_registrasi.php` **tidak**
   mengisi `proforma.router` (NULL) → snapshot `__default__`
   (retensi default 30 hari, bukan merchant lain). Ini celah
   propagasi router jalur registrasi: terima tertulis sebagai
   `__default__`, atau perbaiki caller sebelum port. Bukan
   fallback ke BANGKA secara diam-diam — dan memang tidak boleh
   ditebak.
5. Proforma UNPAID lama (11, router NULL, 8 berkode): alokasi
   ulang/regenerasi akan mensnapshot `__default__`; kode tersimpan
   yang tidak duplikat tidak dialokasi ulang. Tidak ada backfill
   snapshot massal dalam rencana ini.

## 2) Deny freshness/sync minimum — desain

Semantik deny (dari `deny-sync.md` + kode): deny-list v2New =
**total eligible kelas lawan dari billing seberang** (warganet
produksi, mod ≥200) yang tidak boleh lahir baru di v2New; deny
warganet = total eligible v2New mod 059–199. Eligible = kandidat
matcher berkode (`UNPAID/PENDING/EXPIRED` terpegang), total =
`ceil(base)+ceil(ceil(base)×0,007)+kode_unik`.

**Sumber otoritatif terverifikasi hari ini (read-only, kedua
produksi):** warganet eligible 4, semuanya kelas lawan mod
218/428/628/909 — **persis set deny deV2 saat ini** (count 4,
digest `3f386787…`); v2New eligible 8 (6 mod ≥200, 1 mod 100,
1 mod 9) — set deny warganet staging (1 baris mod 100) juga masih
persis. Snapshot manual 10 Des masih akurat isinya; yang basi
adalah *kesegarannya* (umur ±69,9 ribu detik saat probe, WARN).

Mekanisme minimum (tanpa tabel/kode aplikasi baru; memakai
`qris_legacy_deny_sync` + meta/log yang sudah teruji):

1. **Ekspor sumber** (tiap billing otoritatif atas set-nya sendiri):
   query read-only eligible kelas lawan dalam satu snapshot
   transaksi, hasil `{source_billing, epoch, count, digest,
   totals[]}`; `epoch` = unix timestamp snapshot sumber
   (monotonik; seed DDL epoch=1 selalu kalah). Berkas mode 600,
   tidak diterbitkan (total eksak tidak masuk laporan).
2. **Validasi impor** sebelum sync (prototipe
   `deny_import_validate.php`, teruji §3): total int >0, unik, mod
   dalam kelas tujuan (v2New ≥200; warganet 059–199), count dan
   digest kanonik cocok, epoch ≥1. Gagal validasi = tidak sync.
3. **Refresh atomik**: `qris_legacy_deny_sync(db, totals, source,
   note, expectedGeneration, sourceEpoch)` — GET_LOCK alokator +
   satu transaksi (deny+meta+log), CAS generation, epoch lama
   ditolak. **Dilarang bump `synced_at` tanpa set tervalidasi
   segar dari sumber**; sumber tidak tersedia = tidak sync =
   menua → fail-closed.
4. **Snapshot awal produksi**: seed DDL kosong (gen 1, epoch 1)
   **bukan** snapshot otoritatif. Gerbang port: sebelum kode
   kandidat mengalokasi di produksi, jalankan ekspor resiprokal
   kedua produksi + validasi + sync awal (gen 2) di dalam jendela,
   verifikasi digest/count dua kali baca. Mengalokasi di jendela
   24 jam seed kosong tanpa sync awal = dilarang.
5. **Jadwal**: cron tiap 6 jam (jauh di dalam TTL 24 jam) di host
   tujuan menarik/menerima snapshot seberang lewat jalur SSH
   operator yang ada; kegagalan cron tidak menimpa set lama.
6. **Visibilitas operator**: prototipe CLI read-only
   `deny_status.php` (teruji §3): satu baris
   `DENY state=FRESH|WARN|STALE age_s=… generation=… count=…
   source=… digest=…`, exit 0/1/2 (WARN >12 jam). Cron mencatat
   baris + exit code; **tidak** mengaktifkan alert WA (D35 tetap
   mati) dan tidak mengubah freeze — pemasangan ke host/cron
   adalah langkah jendela port. `alert_status.php` saat ini tidak
   memuat deny (celah visibilitas web, dicatat apa adanya).
7. **Stale fail-closed** sudah di kode pembaca
   (`qris_legacy_deny_totals`: umur >86400/negatif, digest/count/
   generation/epoch tidak cocok → exception → alokasi null) dan
   guard reaktivasi; teruji §3 termasuk rollover >24 jam.

## 3) Bukti uji staging deV2 (40 PASS / 0 FAIL)

Mapping: resolve `BANGKA` → merchant terdaftar, alias terbuka
tepat 1; router tak dikenal resolve `null` tanpa membuat merchant;
create merchant fixture opaque + resolve sama; create nama aktif
duplikat ditolak; alias `BANGKA` ke merchant lain ditolak dan
resolve tetap merchant asal; alokasi proforma `router='BANGKA'`
lahir kode 150 mod 200, snapshot = merchant BANGKA, total tidak
di deny-list; alokasi router tak dikenal kode `null` + snapshot
`null` (fail-closed, tanpa fallback); router kosong snapshot
`__default__` kode 151 (perilaku lama, §1 butir 4).

Deny: set awal count 4 valid; validasi snapshot sah lolos, digest
salah/mod kelas lawan 100/count salah ditolak; **stale fixture**
`synced_at` dimundurkan 90.000 detik (simulasi waktu lewat):
pembaca menolak `deny-list snapshot basi`, alokasi BANGKA
fail-closed kode `null`; sync epoch lama, expected-generation
salah (CAS), dan total invalid semuanya ditolak **tanpa menulis**
(generation tetap); **rollover >24 jam**: refresh atomik set
tervalidasi yang sama lewat jalur resmi → generation 34→35,
epoch 21→22, umur 0, digest/count tidak berubah, baris log cocok
meta, alokasi lahir lagi kode 143 snapshot BANGKA; sync tambah
total fixture sintetis (mod 321) count 5 terbaca, lalu sync
pulihkan set asli — akhir generation 37, epoch 24, digest/count
persis awal, `deny_status` FRESH exit 0 (sebelum harness: WARN
age_s=69919 exit 1 — visibilitas bekerja pada keadaan nyata).

Catatan jujur: harness memajukan generation/epoch deny deV2
(34→37, 21→24) dan menyegarkan `synced_at` staging lewat sync
resmi set yang sama — keadaan staging berubah monotonik sesuai
desain, isi set tidak berubah. Warganet staging tidak disentuh.

## 4) Warganet: dependensi yang sama — YA

- Deny: warganet staging meta generation 25, epoch 1797084753,
  count 1 (mod 100), umur 69.820 detik saat probe (WARN, basi
  ±11:04 WIB 16 Des bila tidak disegarkan); fungsi
  `warganet_legacy_deny_sync/totals` + TTL 86400 yang sama di
  `payment/kode_unik_alloc.php`. Sumber otoritatifnya = eligible
  v2New mod 059–199 (hari ini tepat 1, mod 100). Mekanisme §2
  berlaku resiprokal; tanpa cron sync, alokasi warganet ikut
  fail-closed >24 jam sesudah port.
- Merchant: label warganet adalah `payment.nama_mitra` produksi:
  `Ridwan` (UNPAID 40), `Ilham suherman` (UNPAID 1), `Izzudin`
  (UNPAID 6), NULL/kosong (UNPAID 49 → `__default__`). Registry
  produksi belum ada; seed DDL kosong membuat alokasi invoice
  berlabel mitra fail-closed sama seperti v2New. **Warganet
  tidak bebas dari blocker mapping/deny** — keputusan owner
  "warganet dulu independen dari blocker v2New" tetap bisa jalan
  untuk fase DB, tetapi port kode warganet butuh seed merchant
  mitra (create eksplisit per label nyata di atas, ID dibangkitkan
  di produksi) + sync deny awal yang sama sebelum alokasi.

## 5) Matriks PASS / FAIL / BLOCKED

| Butir | Status | Bukti |
|---|---|---|
| Mapping BANGKA dari konfigurasi produksi nyata, tanpa ID fabrikasi/fallback lintas tenant | **PASS** (rencana + staging) | §1, harness mapping |
| Alokasi invoice router-bound benar (snapshot merchant BANGKA) | **PASS** staging | kode 150 mod 200, snapshot cocok |
| Router tak dikenal fail-closed | **PASS** staging | kode/snapshot null |
| Sumber deny otoritatif + snapshot awal tervalidasi | **PASS** desain + verifikasi set hari ini; eksekusi produksi **BLOCKED** gerbang jendela | §2, set resiprokal persis |
| Refresh atomik (CAS generation + epoch + log) | **PASS** staging | rollover gen 34→35, penolakan tanpa tulis |
| Stale >24 jam fail-closed + rollover | **PASS** staging fixture | basi 90.000 dtk ditolak, refresh lahir lagi |
| Sumber tidak tersedia/basi tidak menulis | **PASS** staging | epoch lama/CAS/invalid ditolak |
| Visibilitas operator | **PASS** prototipe CLI; **FAIL** belum terpasang di host/cron/web | WARN→FRESH exit 1→0; `alert_status.php` tanpa deny |
| Jalur registrasi router NULL → `__default__` | **FAIL** propagasi (diketahui, bukan fallback tenant) | §1 butir 4, keputusan owner |
| Dua baris router `BANGKA` = satu merchant label | **BLOCKED** konfirmasi owner saat jendela | §1 butir 3 |
| Aplikasi produksi (create merchant, sync awal, cron 6 jam, status terpasang) | **BLOCKED** — belum dijalankan, menunggu DDL/port/jendela + preflight | produksi tidak dimutasi |
| Warganet dependensi sama | **PASS** terverifikasi (deny + merchant mitra) | §4 |

**Kesimpulan:** blocker audit68 §6 kini punya mekanisme minimum
yang teruji di staging dan mapping nyata tanpa fabrikasi; yang
tersisa adalah eksekusi di jendela (create merchant BANGKA +
seed mitra warganet, sync deny awal resiprokal tervalidasi, cron
6 jam + status operator terpasang) dan dua keputusan kecil owner
(dua baris BANGKA satu tenant?; jalur registrasi `__default__`
diterima atau diperbaiki). Sampai itu jalan, port kode kedua
billing tetap **BLOCKED** pada gerbang ini — bukan RELEASE
APPROVED. Mohon re-audit independen atas mapping §1, desain §2,
dan bukti harness §3.
