# Audit68 Pekerja A — DDL konsolidasi aditif Warganet + rehearsal terisolasi dua klon: PASS bersyarat, produksi TIDAK dimutasi, syarat eksekusi belum semua terpenuhi

**Tanggal:** 15 Desember 2026, ±21:32–22:05 WIB.
**Status: DDL + rehearsal PASS pada batas yang dinyatakan; eksekusi
migrasi DB produksi BELUM boleh jalan** sampai syarat sisa di §8
terpenuhi (review independen atas SQL persis ini, jendela
maintenance ditetapkan, backup produksi + restore drill hari-H,
snapshot awal + fence). Acuan: `audit67-migrasi.md` §1–§9,
`audit67.md`, review independen `review-7738279514.txt`, keputusan
owner `review-7738333740.txt` butir 1–2. Cakupan pekerja A hanya
Warganet. **Produksi tidak dimutasi**: akhir probe produksi tetap
39 tabel, 0 trigger, smoke root 302 / notify GET 405, log
918/919/920 `logged`, `amount=NULL`, `applied_at=NULL` di produksi
dan staging. Containment B produksi audit62 tidak disentuh.
Checkout Midtrans tetap OFF, B14/CAPTURE_TO_ROOM_READY tetap false,
Tripay DEFERRED, D19 owner. Tanpa replay live, kirim live, charge,
merge, pilot, capture.

Artefak: `audit68-work/audit68-ddl-warganet.sql` (satu berkas SQL),
`audit68-work/generate-ddl.py`, `audit68-work/staging-show-create-raw.sql`,
`audit68-work/rehearsal/` (setup, seed sintetis, paritas, legacy
writes, retarget), `audit68-work/logs/`. Tidak ada secret diterbitkan;
kredensial rehearsal hanya di `laptopgrt:~/audit68-rehearsal`
(700, berkas 600) dan tidak dicetak.

## 1) Berkas SQL konsolidasi persis rencana §2–§4

Sumber: `SHOW CREATE TABLE` staging `warganet_staging`
(laptopgrt2, MariaDB 11.8.9) untuk 31 tabel §3.1 + 3 tabel lama §2.1,
dan `information_schema.TRIGGERS` staging untuk 73 trigger §4.
Tidak ada tabel lain: `c2_rb_*`, `c2arch_*`, `paylist_a62_test_route`,
`member_otp_challenge`, tabel backup/tokenwa staging **tidak ikut**.
Definisi kolom/indeks ALTER disalin dari SHOW CREATE staging
`payment`/`paylist_log`/`pemasukan`. `AUTO_INCREMENT=<staging>`
dibuang (tabel lahir kosong). Collation disalin persis staging
(29 tabel `utf8mb4_uca1400_ai_ci`, 2 tabel `utf8mb4_general_ci`:
`paylist_evidence_bindings`, `paylist_receipt_claims`) karena target
MariaDB 10.11.14 mendukung uca1400; tidak ada pemetaan collation
untuk Warganet.

Isi berkas, urutan `audit67-migrasi.md` §5.2:

1. `CREATE TABLE IF NOT EXISTS` **31 tabel** (fence+config → inti
   settlement → callback → effect/alert/mikrotik →
   merchant/evidence/deny), kelas A/B persis §3.1. Semua tabel
   dirujuk kandidat/trigger menurut rencana; tidak ada tabel fitur
   tak terkait yang diimpor.
2. **5 ALTER** tabel lama: `payment` +9 kolom nullable snapshot/
   retention/`expired_at`/`code_retired_at` + `idx_a40_payment_idtrx`;
   `paylist_log` +5 kolom (`spent_of_log_id`, `rematch_count`
   NOT NULL DEFAULT 0, `last_rematch_at`, `rematched_by`,
   `receipt_ref`) + `idx_receipt_ref` +
   `idx_a37_amount_status_applied`; `pemasukan` +
   `idx_a40_ledger_manual` + `idx_a40_pemasukan_idtrx`.
   `ADD COLUMN/INDEX IF NOT EXISTS`, `ALGORITHM=INPLACE, LOCK=NONE`.
3. **Seed minimum aman, tanpa fixture staging**: 
   `paylist_writer_fence` id=1 `min_writer_version=1`
   `fence_epoch=0`; `paylist_alert_config` id=1 `enabled=0`
   `wa_number=''` (nomor owner diisi sebelum `enabled=1`, jangan
   salin nomor staging); `paylist_retention_config`
   `__default__` 30 hari `config_version=1` + tepat 1 baris
   `paylist_retention_config_history` v1/30 hari, stempel
   `UTC_TIMESTAMP()` yang sama. Tabel lain kosong: merchant
   registry/alias/tenant, evidence, legacy deny meta/sync/total,
   tombstone, klaim, generasi, outbox — semua 0 baris (fail-closed,
   dibuktikan §5). Seed memakai `INSERT IGNORE` lalu **assert**
   tabel temporer ber-CHECK: nilai seed lama yang berbeda membuat
   klien berhenti dengan ERROR 4025 sebelum trigger dibuat
   (dibuktikan §4), tidak ditimpa diam-diam. Konsekuensi jujur:
   berkas ini untuk migrasi awal; menjalankan ulang sesudah owner
   mengisi nomor alert/mengaktifkan alert/menaikkan fence akan
   berhenti di assert dan butuh penyesuaian terreview, bukan
   `--force`.
4. **73 trigger**, badan disalin persis staging, tabel kandidat
   dulu dan tabel legacy terakhir, `DROP TRIGGER IF EXISTS` +
   `CREATE TRIGGER` (jendela tanpa trigger hanya di dalam fence
   maintenance, sesuai opsi pertama §5.2 langkah 6). Sesi diset
   `sql_mode` produksi/staging dan
   `collation_connection=utf8mb4_uca1400_ai_ci` agar metadata
   trigger sama dengan staging. Tanpa `DEFINER` eksplisit: definer
   = user eksekusi; rehearsal membuktikan user aplikasi (ALL pada
   DB-nya, `log_bin=0`) bisa membuat semua trigger, jadi eksekusi
   disarankan sebagai user aplikasi produksi agar definer tetap
   user aplikasi, bukan root.

Tinjauan berkas: 31 `CREATE TABLE IF NOT EXISTS`, 73
`CREATE TRIGGER`, 73 `DROP TRIGGER IF EXISTS`, 5 `ALTER TABLE`,
4 `INSERT IGNORE` seed + 4 assert; tidak ada `DROP TABLE/COLUMN`,
`TRUNCATE`, `DELETE`, `UPDATE` data, backfill, atau secret.
**SHA256 berkas SQL:
`dd3fa64d60f2fd170977be33ba4f438772a6b6e42795b668aea016312a99f8e0`**
(1.104 baris, 57.289 byte). Hash yang sama terverifikasi di host
rehearsal sebelum dijalankan.

## 2) Rehearsal terisolasi: klon skema produksi + data sintetis (batas jujur)

**Klon dari backup produksi tersanitasi: NOT RUN.** Alasan:
sanitasi dump penuh 39 tabel (kredensial PPPoE, nomor WA, token,
`raw_text`/`payload_json`, data mitra/pelanggan tersebar) tidak
bisa dibuktikan aman dalam cakupan ini; satu kolom sensitif yang
terlewat berarti salinan data pelanggan/secret kedua di host
produksi. Sesuai izin tugas, dipakai **klon skema produksi persis
+ data sintetis berskala produksi**, dan batasnya dinyatakan:
rehearsal ini tidak membuktikan konflik data produksi spesifik.
Mitigasi yang melekat pada desain DDL: tabel baru lahir kosong,
kolom baru nullable/default, indeks baru non-unik, tanpa backfill
— tidak ada jalur konflik unik dari data lama; risiko data-spesifik
yang tersisa adalah durasi bangun indeks pada nilai nyata dan
perilaku kandidat atas baris lama NULL, yang kedua dibuktikan
fixture §5–§6.

Lingkungan rehearsal di laptopgrt (host produksi, terisolasi):

- Instance MariaDB terpisah dari binary produksi persis
  **10.11.14-MariaDB-0ubuntu0.24.04.1**, datadir sendiri
  `~/audit68-rehearsal/data`, bind `127.0.0.1:13306`, socket
  sendiri, `log_bin=0`, charset/collation server dan `sql_mode`
  sama dengan produksi, buffer pool 64M. Produksi hanya dibaca:
  `SHOW CREATE` 39 tabel lewat container produksi, dump skema
  (tanpa data, tanpa INSERT, SHA256
  `e82dc1c3fc7c149b3d7785470a770a2ede5e5d619c03a0889a7c8b433aa4a680`,
  17.087 byte, 600) **tidak keluar host laptopgrt**.
- PHP **7.4.33** dari image produksi persis
  `sha256:4d1e3714dc376c5f8dab3c48c34c622f8720338448f4b614ab13e33dd96a75f3`
  (image container `warganet` yang sama), container sekali pakai
  `--network host`, mount html kandidat rehearsal + `db_config`
  rehearsal (kredensial acak berkas 600, `date_default_timezone_set('Asia/Jakarta')`
  sama seperti `db_config` produksi/staging — tanpa baris ini
  harness callback gagal karantina selisih 7 jam, lihat §6).
- Kode kandidat: 21 berkas manifest freeze audit67 dari staging,
  hash inti terproduksi persis
  `fdbb22c6f11e8a082770259f4d933b3961761ad8556caff8da4eae9aa8237679`,
  plus dependensi kode (Midtrans SDK, phpqrcode, routeros,
  qris_helper). `wa/wa_config.php` **tidak disalin**; gateway WA
  diarahkan ke `127.0.0.1:9` mati dan alert `enabled=0`, jadi
  tidak ada kirim live yang mungkin dari rehearsal.
- Data sintetis berskala produksi saat probe: pelanggan 62+4
  fixture, payment 1.099+4 (PAID 964, UNPAID 99, PENDING 5,
  EXPIRED 35 termasuk fixture), `paylist_log` 3.922+3 (logged
  3.890, matched 35, 918/919/920 logged NULL), pemasukan 1.248+1,
  proforma 662, saldo_history 1.342, deposit/saldo_mitra/
  pemasukan_hotspot/mitra sesuai hitungan produksi, config
  Midtrans/notify sintetis. Fixture retarget pra-migrasi §5
  ditanam sebelum DDL.
- Sesudah selesai instance rehearsal dihentikan, port 13306
  tertutup, tidak ada container a68 tersisa, smoke produksi
  302/405. Direktori rehearsal 227 MB tetap di laptopgrt
  (700) sebagai bukti; penghapusannya menunggu izin owner per
  item, tidak dihapus sepihak.

Beban host selama rehearsal tinggi (load 3–7, puncak 12,8;
IO HDD), jadi durasi di bawah adalah batas pesimistis, bukan
janji jendela.

## 3) Backup/restore drill + DDL dua kali di dua klon

| Langkah | Hasil | Durasi terukur |
|---|---|---|
| Dump klon pra-DDL `mariadb-dump --single-transaction --routines --triggers --events` | PASS, 1.202.915 byte, SHA256 `02736f45…e3fe`, 600 | 0,913 dtk |
| Restore ke klon kedua `a68_restore` | PASS, 39 tabel, payment 1.103, log 3.925, pemasukan 1.249, 918ok=3 | 17,593 dtk |
| DDL klon utama run 1 (user aplikasi rehearsal, TCP) | PASS rc=0, stderr kosong | 29,967 dtk (load 5,26) |
| DDL klon utama run 2 (idempoten) | PASS rc=0, stderr kosong | 32,147 dtk |
| DDL klon restore run 1 | PASS rc=0 | 109,590 dtk (load 6,11) |
| DDL klon restore run 2 (idempoten) | PASS rc=0 | 32,144 dtk |
| Dump pasca-DDL klon restore | PASS, 1.465.260 byte, SHA256 `62bd94fa…5839`, 73 trigger di dump | 1,811 dtk |
| Restore pasca-DDL ke `a68_restore2` | PASS, 70 tabel, 73 trigger, 918ok=3, fence=1, alert enabled=0 | 227,701 dtk (IO host jenuh) |

Sesudah DDL kedua klon: **70 tabel** (39 lama + 31 baru),
**73 trigger**, payment 21 kolom, `paylist_log` 20 kolom, hitungan
baris lama tidak berubah, 918/919/920 lestari, seed persis
(fence 1/1/0, alert enabled=0 wa_len=0, retention `__default__`
30/v1, history 1 baris), tabel merchant/deny/evidence/klaim/
generasi/outbox 0 baris.

Kunci terukur: `ALTER ... ADD INDEX ... ALGORITHM=INPLACE,
LOCK=NONE` pada `payment` klon restore **menunggu 8,411 dtk**
selama transaksi legacy lain terbuka (metadata lock), lalu
selesai rc=0 sesudah transaksi itu rollback. Artinya LOCK=NONE
tidak menghapus kebutuhan fence: transaksi terbuka apa pun pada
tabel yang di-ALTER menahan DDL, dan tulis baru bisa antre di
belakang permintaan metadata lock. Eksekusi wajib di dalam
jendela fence tanpa transaksi terbuka, persis rencana §5.2/§9.
Durasi DDL total terburuk terukur 109,6 dtk di host berbeban;
jendela 60 menit rencana §9 tetap proporsional, dengan cek
load/IO sebelum jendela dibuka dan hindari cron 10:00–10:05.

## 4) Assert seed + fence

- Assert negatif PASS: sesudah `paylist_alert_config.enabled`
  diubah jadi 1 di klon restore, menjalankan ulang berkas SQL
  berhenti rc=1 di assert (ERROR 4025, baris 554) sebelum
  trigger dibuat ulang; nilai yang berbeda tidak ditimpa
  (enabled tetap 1 sampai dipulihkan manual di klon).
- Fence PASS: `min_writer_version` tetap 1 sesudah migrasi dan
  tulis legacy lolos (§5). Di klon restore, menaikkan fence ke 2
  membuat insert legacy `deposit` ditolak `FENCED-ROLLBACK`
  (rc=1), insert dengan `@paylist_writer_version=2` lolos, lalu
  fence dipulihkan ke 1. Menaikkan fence di produksi tetap
  keputusan terpisah yang ditunda owner, tidak ikut migrasi ini.

## 5) Ledger kosong tidak retarget event lama + legacy writes

Fixture terisolasi pra-migrasi, ledger klaim/generasi lahir
kosong sesudah DDL, harness `retarget.php` PHP 7.4.33:
**9 PASS / 0 FAIL**.

- Event lama matched/applied (payment PAID, pemasukan tepat 1,
  nominal Rp151.150) + invoice baru UNPAID nominal sama lahir
  sebelum event tanpa generasi: rematch containment ON dan OFF
  sama-sama menolak (`sudah diterapkan`), invoice baru tetap
  UNPAID, pemasukan fixture tetap tepat 1. Ledger kosong tidak
  menghidupkan kembali event yang sudah diterapkan.
- Event lama `logged` Rp152.150, invoice nominal sama lahir
  **sesudah** event: matcher `candidate-postdates-event`,
  apply tidak kredit, invoice tetap UNPAID.
- Event lama `logged` Rp153.158, invoice lahir sebelum event
  tetapi **tanpa baris generasi** (ledger kosong):
  `temporal-uncertain`, karantina, nol kredit. Inilah invarian
  kunci seed kosong: ketiadaan klaim/generasi tidak dianggap
  bukti eligible.
- Fresh eligible (generasi tercatat sebelum event): matched +
  applied, PAID tepat sekali, pemasukan tepat 1; duplikat teks/
  waktu sama ditahan spent, nol kredit kedua.
- 918/919/920 lestari awal–akhir.

Legacy writes bentuk kolom lama di atas skema+trigger baru,
harness `legacy-writes.php` PHP 7.4.33: **24 PASS / 0 FAIL** —
insert/update/delete pelanggan, payment, pemasukan, proforma,
deposit, saldo_mitra, saldo_history, pemasukan_hotspot,
`paylist_log` tanpa kolom baru; kolom baru lahir NULL/default 0;
snapshot merchant isi-pertama lolos dan ubah berikutnya ditolak
`MERCHANT-SNAPSHOT-IMMUTABLE`; generasi alokasi update/delete
ditolak append-only; 918/919/920 lestari. Batas jujur: ini
bukti jalur tulis tabel legacy persis kolom lama, **bukan**
menjalankan UI legacy penuh (login/manual/cron produksi) —
smoke UI legacy sesudah migrasi tetap bagian checklist jendela
§5.2 langkah 7 rencana.

## 6) Tes kandidat di atas skema baru, PHP 7.4.33

| Tes | Hasil |
|---|---|
| `php -l` 21 berkas manifest kandidat di image PHP 7.4.33 produksi | PASS, 0 gagal |
| Harness parser audit67 (fraksi detik, boundary, karantina) | **60 PASS / 0 FAIL** |
| Harness A61D temporal B2 + callback B3 (mock loopback) | **24 PASS / 0 FAIL** (rerun sesudah perbaikan zona waktu di bawah) |
| Harness A60 env/EXPIRED/containment B/konkuren | **34 PASS / 0 FAIL** (rerun yang sama) |
| Harness retarget ledger kosong §5 | **9 PASS / 0 FAIL** |
| Regresi kanonis penuh 639 di klon rehearsal | **NOT RUN** — suite terikat fence/cron/container staging; bukti kandidat di sini adalah harness targeted di atas + regresi staging audit67 639/0 yang tidak diulang |

Kegagalan pertama A61D 11/13 dan A60 23/11 **bukan** defect DDL:
`db_config` rehearsal awal tidak menyetel zona waktu, PHP berjalan
UTC sedangkan DB WIB, sehingga `settlement_time` provider tampak
7 jam sebelum binding dan dikarantina fail-closed
(`quarantined_oldest_age_sec=-25200`). `db_config` produksi dan
staging sama-sama menyetel `Asia/Jakarta` di baris 2; sesudah
rehearsal disamakan, A61D 24/0 dan A60 34/0. Pelajaran untuk
port: zona waktu `db_config` adalah dependensi kandidat yang
wajib dipertahankan persis, dicatat di sini agar tidak hilang
saat landing. Containment B di A60 terbukti: rematch karantina
nol kredit saat ON, force-match berbukti settle sekali,
rematch normal settle saat OFF (di klon saja).

## 7) Paritas deterministik

Skrip paritas kanonis (tabel, kolom nama/tipe ternormalisasi
lebar int/null/default/extra/charset/collation, indeks, CHECK
`json_valid(payload)`, trigger nama/tabel/timing/event/sql_mode/
charset/collation + SHA256 badan ternormalisasi; 31 tabel baru +
3 tabel lama penuh) dijalankan di staging dan klon rehearsal
sesudah DDL dan sesudah semua tes kandidat:

- Staging: `parity_lines=547 triggers=73`
  `parity_sha256=18b56fceac04fefe054dcb03821e07a8bb1c9ac6997956e0720ebfdef77dbdca`
- Klon rehearsal MariaDB 10.11.14: **hash identik persis**,
  547 baris, 73 trigger, dua kali (sesudah DDL dan di akhir).

Tidak ada selisih skema §2–§4 antara staging dan hasil DDL di
versi produksi. Seed tidak dibandingkan ke staging (memang
sengaja berbeda: kosong/fail-closed), melainkan di-assert ke
nilai §1.

Keadaan akhir produksi (probe read-only 22:04 WIB): MariaDB
10.11.14, PHP 7.4.33, 39 tabel, 0 trigger, payment 1.099,
`paylist_log` 3.924 (naik 2 dari probe awal karena lalu lintas
hidup, bukan rehearsal), pemasukan 1.248, 918/919/920 lestari,
smoke 302/405. Staging akhir: 96 tabel, 73 trigger, 918/919/920
lestari.

## 8) Matriks PASS/FAIL/NOT RUN + syarat eksekusi

| Butir | Status |
|---|---|
| DDL satu berkas persis §2–§4 (31 tabel, kolom/indeks, 73 trigger, seed minimum) + hash | **PASS** |
| Rehearsal dua klon, DDL dua kali tiap klon, MariaDB 10.11.14 + PHP 7.4.33 persis | **PASS** |
| Idempoten + assert seed berbeda berhenti | **PASS** |
| Legacy writes kolom lama + trigger inert/immutable/append-only | **PASS** (UI legacy penuh NOT RUN) |
| Kandidat targeted di skema baru (lint 21, parser 60/0, A61D 24/0, A60 34/0, retarget 9/0) | **PASS** |
| Regresi kanonis 639 di klon rehearsal | **NOT RUN** |
| Backup/restore drill klon pra- dan pasca-DDL | **PASS** |
| Ledger kosong tidak retarget event lama paid/logged | **PASS** fixture terisolasi |
| Durasi/kunci terukur | **PASS** (DDL 30–110 dtk berbeban; ALTER menunggu transaksi terbuka) |
| Paritas deterministik staging vs hasil DDL | **PASS** hash identik |
| Klon backup produksi tersanitasi | **NOT RUN** — diganti klon skema + sintetis, alasan §2 |
| Mutasi produksi | **TIDAK DILAKUKAN** |

Syarat eksekusi migrasi DB produksi menurut keputusan owner
butir 1, keadaan sesudah audit68 ini:

1. SQL final persis direview independen — **belum**; berkas dan
   hash §1 adalah bahan review itu. Perubahan apa pun sesudah
   review = hash baru + rehearsal ulang bagian terdampak.
2. Cakupan dependensi terjustifikasi — **terpenuhi** (§1, kelas
   A/B rencana, tanpa tabel uji).
3. Rehearsal dua kali versi persis + kompatibilitas kode lama
   dan kandidat — **terpenuhi pada batas §2/§5/§6** (sintetis,
   targeted; bukan data produksi tersanitasi, bukan regresi 639
   di klon).
4. Backup/restore drill terverifikasi — **terpenuhi untuk klon**;
   backup produksi sendiri + restore drill hari-H di direktori
   backup luar webroot (rencana §6) **belum**, wajib sebelum
   jendela dibuka.
5. Preflight PASS + jendela maintenance ditetapkan dari hasil
   rehearsal dan kondisi produksi — **belum**: jendela belum
   ditetapkan (usulan tetap 60 menit di luar cron 10:00–10:05,
   cek load/IO host yang terukur jenuh malam ini), snapshot
   awal, fence, dan keputusan titik pisah DB-vs-kode dalam satu
   jendela belum dijalankan. Containment env-vs-hardcode dan
   drift berkas adalah syarat fase kode, bukan fase DB ini,
   tetapi keputusan titik pisahnya harus dinyatakan sebelum
   jendela DB dibuka.

**Kesimpulan: syarat eksekusi BELUM semua terpenuhi.** Yang
sudah tertutup adalah DDL persis + rehearsal; yang menahan
adalah review independen atas hash
`dd3fa64d…f8e0`, penetapan jendela, dan backup/restore produksi
hari-H. Sesudah ketiganya, urutan tetap Warganet dulu, checkout
Midtrans OFF, containment tetap aktif, `min_writer_version=1`,
tanpa restore membabi buta/drop tabel baru bila berhenti di
tengah (forward-fix idempoten yang sama). Mohon re-audit
independen atas berkas SQL persis dan bukti rehearsal ini,
termasuk menilai apakah batas sintetis §2 diterima atau klon
tersanitasi tetap dituntut sebelum eksekusi.
