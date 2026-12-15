# Audit68 — DDL konsolidasi + rehearsal kedua billing PASS pada batas jujur, containment hardcode ON, drift ter-merge, fence hijau, freeze final; eksekusi migrasi produksi TIDAK dijalankan malam ini karena syarat belum semua PASS; HOLD preflight eksekusi, bukan RELEASE APPROVED

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD preflight eksekusi migrasi/port, bukan RELEASE
APPROVED.** Audit68 menjalankan tiga pekerjaan sesudah audit67
(B4 PASS; rencana migrasi persis; port belum dieksekusi):
(A) **DDL konsolidasi aditif Warganet + rehearsal terisolasi**
MariaDB 10.11.14/PHP 7.4.33 persis; (B) **DDL konsolidasi
aditif v2New + rehearsal klon tersanitasi** MariaDB 10.5.28
persis, termasuk bukti collation; (C) **containment hardcode,
drift merge, fence, freeze final, fixture adapter, UI** di kedua
staging. **Eksekusi migrasi DB produksi dan port kode TIDAK
dijalankan malam ini** karena syarat belum semua PASS (§5):
review independen atas SQL final persis belum ada, jendela
maintenance belum terkonfirmasi, merchant mapping v2New + deny
sync belum ada, backup/restore produksi hari-H belum jalan.
**Produksi tidak dimutasi** kedua billing; log **918/919/920
lestari** (`logged`, `amount=NULL`, `applied_at=NULL`),
**containment B produksi audit62 tetap berlaku**, checkout
Midtrans tetap **OFF**, B14 dan CAPTURE_TO_ROOM_READY tetap
**false**, Tripay tetap **DEFERRED** di luar MVP, D19 owner.
Tanpa merge, pilot, capture, replay live, kirim live, charge.

Berkas bundle: `audit68.md` (ini), `audit68-ddl-wg.md` (pekerja
A), `audit68-ddl-v2new.md` (pekerja B), `audit68-drift-fence.md`
(pekerja C+final). Artefak lokal teredaksi `audit68-work/`,
`audit68-c-work/`, `audit68-final-work/` tidak diterbitkan;
tidak ada secret/data pelanggan diterbitkan, dump rehearsal
tidak keluar host masing-masing.

## 1) A — DDL Warganet: PASS bersyarat, klon tersanitasi NOT RUN dinyatakan

Rincian `audit68-ddl-wg.md`.

- Satu berkas SQL konsolidasi persis rencana audit67 §2–§4:
  **31 tabel** kandidat, **5 ALTER** tabel lama (kolom nullable/
  default + indeks non-unik, `ALGORITHM=INPLACE, LOCK=NONE`),
  seed minimum aman fail-closed (fence min=1, alert enabled=0
  nomor kosong, retention `__default__` 30 hari v1 + history;
  merchant/evidence/deny/klaim/generasi/outbox kosong, assert
  seed berbeda berhenti ERROR 4025), **73 trigger** badan persis
  staging. Collation disalin persis staging (target 10.11.14
  mendukung `utf8mb4_uca1400_ai_ci`, tanpa pemetaan).
  **SHA256 SQL:
  `dd3fa64d60f2fd170977be33ba4f438772a6b6e42795b668aea016312a99f8e0`**
  (1.104 baris, 57.289 byte).
- Rehearsal terisolasi di laptopgrt, instance MariaDB
  **10.11.14 persis** + PHP **7.4.33** image produksi persis:
  DDL dijalankan **dua kali di dua klon** PASS idempoten
  (30–110 dtk di host berbeban), backup/restore drill pra- dan
  pasca-DDL PASS, paritas deterministik staging vs hasil DDL
  **hash identik** (547 baris, 73 trigger), legacy writes kolom
  lama **24/0**, ledger kosong tidak me-retarget event lama
  **9/0**, kandidat targeted lint 21 + parser **60/0** + A61D
  **24/0** + A60 **34/0**, fence min=1 inert dan min=2 menolak
  legacy terbukti di klon.
- **Batas jujur: klon dari backup produksi tersanitasi NOT
  RUN** — sanitasi dump penuh 39 tabel tidak bisa dibuktikan
  aman dalam cakupan ini; dipakai klon skema produksi persis +
  data sintetis berskala produksi. Rehearsal ini tidak
  membuktikan konflik data produksi spesifik; mitigasi desain
  (tabel lahir kosong, kolom nullable/default, indeks non-unik,
  tanpa backfill) dan residualnya dinyatakan di laporan A §2.
  Regresi kanonis 639 di klon rehearsal juga **NOT RUN**.
  ALTER terbukti menunggu transaksi terbuka (metadata lock
  8,4 dtk) — jendela fence sepi tetap wajib.

## 2) B — DDL v2New: PASS klon tersanitasi, collation terbukti, dua blocker port

Rincian `audit68-ddl-v2new.md`.

- Satu berkas DDL persis rencana §2–§4: **27 tabel** kandidat,
  kolom/indeks §2.2 di `proforma`/`qris_notif_log`/`pemasukan`,
  seed minimum aman (fence min=1, alert enabled=0, retention
  `__default__` 30/v1, deny meta kosong terdefinisi, 22 tabel
  lain kosong), **73 trigger** persis deV2.
  **SHA256 SQL:
  `1569ab4c85b7e2335e8b8f1b266f864d5fd0217b01f796628bb2d39e7eecfe17`**
  (53.063 byte).
- **Collation:** produksi 10.5.28 tidak punya
  `utf8mb4_uca1400_ai_ci`; DDL memetakan ke
  `utf8mb4_general_ci`. Bukti: matriks ASCII lengkap 9.025
  pasangan **0 mismatch**, korpus kunci aktual deV2 distinct
  identik di kedua collation, dan targeted exact
  `utf8mb4_bin` pada dua kolom identitas bebas
  (`authoritative_txn_id`, `qris_effect_outbox.target`).
  Kesetaraan blanket non-ASCII eksotik (ß, ligatur, fullwidth,
  aksen terurai) **FAIL dan dimitigasi** — di luar alfabet
  kunci kontrak, dinyatakan apa adanya.
- Rehearsal klon **tersanitasi dari dump produksi** di stbjkt,
  instance MariaDB **10.5.28 persis**: backup 26 dtk + restore
  drill PASS hitungan persis, DDL **dua kali** PASS idempoten
  (±8,9 dtk + 7,2 dtk), paritas skema **30/30** + badan trigger
  **73/73**, tulis legacy + smoke kode lama PASS, kandidat di
  klon **18/0** termasuk ledger kosong tidak me-retarget event
  lama matched. Disk stbjkt bebas 3,20G → 2,86G byte; klon+dump
  340M tertinggal menunggu izin hapus per item owner.
- **Dua blocker port dinyatakan:** (1) merchant
  registry/alias kosong membuat alokasi kode invoice ber-router
  gagal fail-closed (pelanggan produksi 26/26 router terisi) —
  merchant mapping dari nama router produksi belum dibuat;
  (2) seed deny kosong hanya segar 24 jam, mekanisme sync deny
  produksi belum ada (deny-list DEFERRED). DDL saja boleh
  mendahului karena kode lama tidak membaca tabel ini; port
  kode tidak boleh mendahului keduanya tanpa penerimaan
  tertulis owner.

## 3) C — Containment hardcode, drift, fence, freeze, fixture, UI: PASS staging

Rincian `audit68-drift-fence.md`.

- **Containment:** env opsi A terbukti fail-open (env
  hilang/invalid = gate OFF di web+CLI klon container persis),
  lalu **hardcode ON** di matcher kedua staging
  (warganet `paylist_match.php` `f3fad640…`, deV2
  `qris_match.php` `60e246d2…`), harness containment
  **11 PASS / 0 FAIL kedua billing** untuk semua varian env,
  force-match settle sekali, first-delivery settle sekali.
- **Drift merge terpasang staging:** warganet stub 410 +
  `manual_in` kanonis (a41 **62/0**, a42 **43/0**); v2New
  7 berkas notif2 utuh (unit **21/0**, manual **70/0 + 11/0**);
  PHP 7.4.33 runtime berkas merge warganet PASS. Backup di luar
  webroot, smoke 302/405, checkout OFF.
- **Fence:** akar balapan klasifikasi rc124 deV2 dipatch di
  supervisor/run-lib host staging; rerun suite fence
  **deV2 44/0, warganet 44/0** termasuk nested deadline rc124.
  Regresi penuh 639/503 atas freeze final **NOT RUN** audit68 —
  angka audit67 tetap catatan suite penuh terakhir.
- **Freeze final terintegrasi staging live:** set inti
  warganet 21 berkas `405c802d…`, deV2 22 berkas `898dc864…`;
  set final inti+drift warganet **25 berkas**
  `8e9e0b7d28fb287466096ff59d6432a08958a5949d4b034695e36f4da281cba4`,
  deV2 **29 berkas**
  `991f732421cf9d22c5ec2e1edf2a7890db7549ef0e62f2e0895c9c9e47181268`.
- **Fixture adapter deV2** `finance/in.php` HTTP terautentikasi
  minimal **PASS** 405/401/403/400/404, hitungan
  pemasukan/proforma identik, 918/919/920 lestari, nol mutasi.
- **UI payment/index** render terautentikasi **200 kedua
  billing** + simulasi browser Chromium lokal: warganet
  **6 PASS / 2 FAIL**, deV2 **7 PASS / 1 FAIL** — FAIL adalah
  pageerror lama `showTab is not defined` (panggilan inline
  sebelum definisi, tab tetap jalan via `window.onload`) dan
  `toggleNightMode` warganet (`systemInfoTable` absen).
  Residual UI lama dicatat jujur, bukan regresi drift;
  perbaikannya mengubah freeze sehingga menunggu keputusan.

## 4) Matriks preflight eksekusi

| Syarat | Warganet | v2New |
|---|---|---|
| DDL satu berkas persis + hash | **PASS** `dd3fa64d…` | **PASS** `1569ab4c…` |
| Rehearsal dua kali versi persis + kode lama/kandidat | **PASS** batas sintetis; klon tersanitasi **NOT RUN** | **PASS** klon tersanitasi |
| Collation | **PASS** tanpa pemetaan | **PASS** alfabet kunci + targeted bin; blanket eksotik **FAIL** dimitigasi |
| Seed minimum aman fail-closed | **PASS** | **PASS** |
| Containment tidak bisa hilang diam-diam | **PASS** staging hardcode; produksi masih bentuk audit62 | **PASS** staging hardcode; produksi masih bentuk audit62 |
| Drift merge + freeze final | **PASS** staging | **PASS** staging |
| Fence hijau | **PASS** 44/0 | **PASS** 44/0 |
| Fixture adapter / UI payment | UI **PASS** residual lama | fixture **PASS**, UI **PASS** residual lama |
| Regresi penuh atas freeze final | **NOT RUN** | **NOT RUN** |
| Review independen SQL final persis | **BELUM** | **BELUM** |
| Jendela maintenance terkonfirmasi | **BELUM** (usulan 60 mnt) | **BELUM** (usulan 90 mnt, sesudah Warganet) |
| Backup/restore produksi hari-H | **BELUM** | **BELUM** |
| Merchant mapping + deny sync | tidak berlaku fase DB ini | **BELUM — blocker port** |
| Izin eksekusi migrasi/port per billing | **BELUM** | **BELUM** |

## 5) Kesimpulan dan jendela yang dibutuhkan

**Eksekusi migrasi produksi TIDAK dijalankan malam ini karena
syarat belum semua PASS.** Yang sudah tertutup: DDL persis +
rehearsal kedua billing, containment hardcode staging, drift
merge, fence hijau, freeze final, fixture adapter, UI render.
Yang menahan: (1) review independen atas SQL final persis
(hash §1/§2 — perubahan apa pun sesudah review = hash baru +
rehearsal ulang bagian terdampak); (2) jendela maintenance
belum terkonfirmasi owner; (3) merchant mapping v2New + deny
sync belum ada; (4) backup produksi + restore drill hari-H,
snapshot awal, dan fence jendela belum jalan; (5) regresi
penuh atas freeze final dan keputusan residual UI lama belum
diambil.

Jendela yang dibutuhkan sesudah syarat tertutup, urutan
**Warganet dulu, v2New sesudah terverifikasi**: **60 menit
Warganet / 90 menit v2New**, off-peak, hindari cron
(termasuk cron 10:00–10:05 warganet), cek load/IO host sebelum
jendela dibuka (host terukur jenuh malam ini), di dalam fence
tanpa transaksi terbuka, checkout Midtrans tetap OFF,
containment tetap aktif, `min_writer_version=1`, tanpa restore
membabi buta/drop tabel baru bila berhenti di tengah
(forward-fix idempoten yang sama), titik pisah DB-vs-kode
dinyatakan sebelum jendela DB dibuka.

Produksi tidak dimutasi, 918/919/920 lestari, containment B
tetap, checkout OFF, B14/CAPTURE false, Tripay deferred, D19
owner. **HOLD preflight eksekusi — bukan RELEASE APPROVED.**
Mohon **re-audit independen** atas SQL hash Warganet
`dd3fa64d60f2fd170977be33ba4f438772a6b6e42795b668aea016312a99f8e0`
dan v2New
`1569ab4c85b7e2335e8b8f1b266f864d5fd0217b01f796628bb2d39e7eecfe17`,
bukti rehearsal/collation/seed, containment hardcode, drift,
fence, freeze, fixture/UI, dan matriks preflight §4 — termasuk
menilai batas klon sintetis Warganet, dua blocker port v2New,
dan residual UI lama, tanpa menghidupkan backlog pasca-MVP
sebagai prasyarat.
