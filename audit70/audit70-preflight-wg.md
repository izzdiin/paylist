# Audit70 Jalur 5 — Preflight tertulis checkpoint DB Warganet (PAKET EKSEKUSI, BELUM DIJALANKAN)

**Tanggal paket:** 16 Desember 2026.
**Status: PREFLIGHT TERTULIS / HOLD — checkpoint DB Warganet TIDAK
dieksekusi, produksi TIDAK dimutasi oleh jalur ini, jendela 60 menit
MENUNGGU konfirmasi jadwal persis owner.** Paket ini bukan izin
eksekusi, bukan merge/pilot/capture, dan bukan port kode.

Acuan: review independen `review-7747962626.txt` (Audit69 SQL source
review, PARTIAL/HOLD), `audit67-migrasi.md`, `audit69.md`. Review
memberi **conditional source acceptance untuk checkpoint DB aditif
saja, bukan port**: kolom nullable/default, indeks non-unik, empat
assert seed sebelum DROP+CREATE trigger dinilai positif, dengan
syarat persis di §2–§9 paket ini. Di luar checkpoint ini tetap
terbuka dan **tidak** ditutup paket ini: deny meta Warganet kosong
tidak bisa bootstrap (blocker port alokasi), merchant registry
kosong dengan 47 UNPAID bernama terblokir (blocker port), regresi
Warganet `d20-release` 638/1 (rekomendasi review: guard minimal
mempertahankan `apply_note` pemenang/settled, lalu refreeze +
rerun — keputusan owner), serta invarian port lain
(`authoritative_txn_id`, collation identitas). Log 918/919/920
lestari, containment B hardcode ON, checkout Midtrans OFF,
`min_writer_version=1`, B14 dan CAPTURE_TO_ROOM_READY false,
Tripay DEFERRED, D19 owner, D35 tetap.

Catatan urutan dari review: checkpoint DB boleh mendahului kode
hanya bila jendela dipilih owner, syarat review persis terpenuhi,
backup/restore hari-H, preflight live, dan kompatibilitas kode lama
terbukti (audit69 §2: kompatibilitas live PASS + caller klon PHP
7.4.33/MariaDB 10.11.14 PASS). Review juga menyarankan menghindari
downtime ekstra bila blocker port bisa ditutup segera — pilihan
checkpoint-dulu vs satu jendela dengan port adalah keputusan owner
sebelum jadwal dikonfirmasi, bukan asumsi paket ini.

## 1) Artefak persis yang akan dieksekusi (hash dikunci)

| Item | Nilai persis |
|---|---|
| Berkas SQL | `audit69-sql/audit68-ddl-warganet.sql` (head publish `88862f4a134425339e1be086cd30d0d272e72b23`) |
| SHA256 SQL | `dd3fa64d60f2fd170977be33ba4f438772a6b6e42795b668aea016312a99f8e0` |
| Manifest | `audit69-sql/manifest.md`, SHA256 `4edeeb83fddba7325c7e22779729f4eba2f548bda0418a8a0c2260703c156267` |
| Target | DB `warganet` produksi (laptopgrt), MariaDB 10.11.14 |
| Isi terhitung | 31 `CREATE TABLE IF NOT EXISTS`, ALTER `payment`/`paylist_log`/`pemasukan`, 4 seed `INSERT IGNORE` + 4 assert CHECK, 73 `DROP TRIGGER IF EXISTS` + 73 `CREATE TRIGGER` |
| `DEFINER=` eksplisit | **Tidak ada** — definer = user eksekusi (lihat §5, ini menentukan) |
| `USE` di berkas | Tidak ada — DB tujuan dipilih eksplisit operator |

Verifikasi lokal jalur ini (16 Des 2026, salinan publish di
workspace): `sha256sum` berkas SQL = `dd3fa64d…` persis dan
manifest = `4edeeb83…` persis; hitungan 31/73/73 di atas dari
berkas yang sama. Review mencatat hash terpublish masih klaim
sampai diverifikasi terhadap byte eksekusi — karena itu hari-H
wajib (§2 langkah 1): hash dihitung ulang **di host eksekusi atas
byte yang benar-benar akan dijalankan** sesudah transfer, dan
dicocokkan ke tabel ini sebelum fence naik. Selisih satu byte =
berhenti; berkas berubah = hash baru + review/rehearsal bagian
terdampak diulang. Dilarang mengedit SQL di jendela (termasuk
menambah `SET lock_wait_timeout` ke dalam berkas — itu mengubah
hash; timeout dipasang lewat sesi klien, §4).

Seed persis di berkas: `paylist_writer_fence` id=1
`min_writer_version=1` `fence_epoch=0`; `paylist_alert_config`
id=1 `enabled=0` `wa_number=''`; `paylist_retention_config`
`__default__` 30 hari `config_version=1` + 1 baris history v1.
Tabel kandidat lain lahir kosong, termasuk
`paylist_legacy_deny_meta` kosong — keadaan itu diterima untuk
checkpoint DB (audit69 §2) tetapi **memblokir bootstrap deny dan
port alokasi**; jangan mengarang data deny kosong segar untuk
membukanya (review: bootstrap terpisah dari sumber otoritatif
tervalidasi).

## 2) Urutan preflight hari-H (semua gerbang, bukan formalitas)

Urutan ini dijalankan persis; kegagalan satu gerbang = jendela
batal/pause, bukan dilompati.

1. **Konfirmasi owner persis** (§10) sudah diterima tertulis:
   tanggal, jam mulai–selesai (60 menit), checkpoint DB saja.
   Tanpa itu tidak ada langkah berikutnya di produksi.
2. **Hash byte eksekusi** di host tujuan = `dd3fa64d…` (§1),
   dicatat bersama ukuran berkas dan nama operator.
3. **Perbandingan definisi skema target vs DDL** (§3) read-only:
   PASS tanpa selisih.
4. **Definer stabil least-privilege** (§5) terverifikasi ada,
   haknya cukup dan tidak lebih, bukan root: PASS.
5. **Backup hari-H + restore drill** (§6): PASS hari itu juga,
   sebelum fence naik. Restore drill gagal/belum = jendela batal.
6. **Snapshot awal** di bawah fence sesudah quiescence (§7):
   hitungan `paylist_log` per status, matched-unapplied,
   ambiguous, antrean, 918/919/920 persis (`logged`,
   `amount=NULL`, `applied_at=NULL`), jumlah tabel (39 sebelum),
   trigger (0 sebelum), hash berkas kode legacy yang tidak boleh
   berubah di checkpoint ini, containment hardcode ON terbukti,
   checkout OFF terbukti.
7. **Eksekusi SQL** (§4) satu sesi, tanpa `--force`, timeout
   terbatas, output + exit code + durasi per fase dicatat.
8. **Verifikasi pasca-DDL** (§8): paritas skema, 73 trigger +
   definer, seed, 918/919/920, smoke legacy — semua di dalam
   fence, sebelum writer dibuka.
9. **Keputusan buka fence** hanya sesudah §8 PASS penuh; cron
   berikutnya diawasi, pemantauan error log dan antrean
   dinyatakan dalam laporan jendela.

## 3) Perbandingan definisi skema target vs DDL (mismatch `IF NOT EXISTS`)

Risiko yang ditutup gerbang ini (review): `CREATE TABLE IF NOT
EXISTS`, `ADD COLUMN IF NOT EXISTS`, dan `ADD INDEX IF NOT EXISTS`
**diam-diam melewati** objek yang sudah ada dengan definisi
berbeda. Eksekusi yang "sukses" karena itu bukan bukti skema
sesuai DDL. Perbandingan dilakukan **sebelum** eksekusi, read-only
(`information_schema`, sesi `TRANSACTION READ ONLY`), terhadap
definisi yang diharapkan dari SQL `dd3fa64d…` persis:

- **31 tabel kandidat**: diharapkan belum ada di produksi
  (audit67/audit69). Bila salah satu sudah ada (mis. sisa run
  parsial sebelumnya), definisinya dibandingkan penuh: kolom
  (nama, urutan, tipe, null, default, extra, charset/collation),
  indeks (nama, unik, urutan kolom), CHECK
  `json_valid(payload)` pada `paylist_effect_outbox`, engine
  InnoDB, collation tabel `utf8mb4_uca1400_ai_ci`. Beda apa pun =
  **STOP sebelum DDL**; jangan biarkan `IF NOT EXISTS` melewatinya
  dan jangan "memperbaiki" definisi ad hoc di jendela — itu SQL
  baru, hash baru, review baru.
- **Kolom/indeks tabel lama yang akan di-ADD**: `payment` 9 kolom
  snapshot/retensi (`expired_at`, `code_retired_at`,
  `merchant_id_snapshot` ascii_bin, `merchant_snapshot_at_utc`,
  `merchant_snapshot_source` ascii_bin, `retention_days_snapshot`,
  `retention_config_version_snapshot`, `retention_deadline_utc`,
  `retention_snapshot_source` ascii_bin) + `idx_a40_payment_idtrx`;
  `paylist_log` 5 kolom (`spent_of_log_id`, `rematch_count`
  NOT NULL DEFAULT 0, `last_rematch_at` timestamp NULL,
  `rematched_by`, `receipt_ref`) + `idx_receipt_ref`,
  `idx_a37_amount_status_applied`; `pemasukan` +
  `idx_a40_ledger_manual (tipe_payment, tanggal_pembayaran,
  id_pelanggan)`, `idx_a40_pemasukan_idtrx`. Bila kolom/indeks
  bernama sama sudah ada, definisinya (tipe, collation, null,
  default; untuk indeks: kolom + urutan + unik/tidak) wajib sama
  persis dengan DDL, kalau tidak STOP seperti di atas. Semua
  indeks baru non-unik dan kolom nullable/default — tidak ada
  gerbang data duplikat/NULL yang menghalangi (audit69 §2), tetapi
  itu tidak menggantikan perbandingan definisi ini.
- **73 nama trigger**: diharapkan belum ada (0 trigger produksi).
  Nama yang sudah ada dibandingkan (tabel, timing, event, hash
  badan ternormalisasi, definer); beda = STOP. `DROP TRIGGER IF
  EXISTS` di berkas akan menimpa trigger asing bernama sama tanpa
  peringatan — gerbang ini yang mencegahnya.
- **Seed**: bila tabel seed sudah ada, baris id=1/`__default__`
  dibandingkan ke nilai §1; nilai berbeda akan menggagalkan
  assert CHECK di berkas — diketahui sebelum fence naik, bukan
  ditemukan di tengah jendela. Jangan menimpa seed berbeda.
- Normalisasi yang diizinkan hanya yang sudah direhearsal:
  lebar tampilan integer. Collation Warganet tidak dipetakan
  (10.11.14 mendukung `utf8mb4_uca1400_ai_ci`, disalin persis
  staging). Hasil perbandingan (daftar objek + PASS/FAIL per
  kelompok) disimpan sebagai bukti jendela; selisih yang
  "kelihatan sepele" tetap FAIL sampai dinilai tertulis di luar
  jendela.

Perbandingan yang sama diulang sesudah DDL (§8) sebagai bukti
paritas akhir, bukan hanya hitungan tabel/trigger.

## 4) Eksekusi: `lock_wait_timeout` terbatas, abort pada error, tanpa `--force`

- Satu sesi klien MariaDB, DB tujuan dipilih eksplisit
  (`warganet`), berkas byte persis §1. **Dilarang `--force`** dan
  dilarang menjalankan ulang potongan berkas secara selektif
  untuk "melanjutkan" tanpa diagnosis §8.
- Timeout kunci sesi terbatas dipasang di luar berkas (hash tidak
  berubah), mis. `--init-command` klien:
  `SET SESSION lock_wait_timeout = 10; SET SESSION innodb_lock_wait_timeout = 10;`
  lalu diverifikasi dalam sesi yang sama
  (`SELECT @@SESSION.lock_wait_timeout, @@SESSION.innodb_lock_wait_timeout, CURRENT_USER(), DATABASE(), @@version;`)
  dan dicatat. Nilai persis (10 detik usulan paket ini) dikunci
  sebelum jendela dari hasil rehearsal audit68; yang tidak boleh
  adalah default tak terbatas/terlalu panjang yang membuat ALTER
  mengantre di belakang transaksi lama sambil menahan writer
  lain. Timeout terlampaui = error = abort (§8), bukan naikkan
  timeout lalu coba lagi diam-diam di jendela yang sama.
- Klien dijalankan mode batch yang berhenti pada error pertama
  (perilaku tanpa `--force`), dengan peringatan ditampilkan
  (`--show-warnings`) dan seluruh output disimpan ke berkas bukti
  di direktori backup jendela (§6), bukan hanya terminal.
  **Abort pada error apa pun**, dan pada warning yang menunjukkan
  mismatch definisi/data terpotong/seed berbeda. Note
  `IF NOT EXISTS` yang diharapkan (objek sudah ada dari run
  parsial yang terverifikasi §3/§8) harus sudah ada di daftar
  putih hasil rehearsal; warning/note di luar daftar itu =
  pause dan nilai sebelum lanjut, jangan diteruskan karena
  "exit code 0".
- Exit code, waktu mulai/selesai tiap fase (31 tabel, 5 ALTER,
  seed+assert, 73 trigger), dan user eksekusi dicatat. ALTER di
  berkas memakai `ALGORITHM=INPLACE, LOCK=NONE`; bila server
  menolak kombinasi itu untuk tabel mana pun, itu error abort —
  jangan ganti algoritma/lock di tempat.
- Tidak ada statement tambahan di sesi yang sama (tanpa backfill,
  tanpa seed merchant/deny, tanpa mengubah `min_writer_version`,
  tanpa menyalakan alert/checkout). Kebutuhan di luar berkas =
  pekerjaan terpisah berizin terpisah.

## 5) Definer trigger: stabil, least-privilege, bukan root

Berkas tidak memuat `DEFINER=` (scan audit69 + verifikasi jalur
ini), jadi **user yang mengeksekusi SQL menjadi definer ke-73
trigger**. Badan trigger fence membaca `paylist_writer_fence`;
trigger immutable/append-only menolak tulis dengan `SIGNAL`.
Konsekuensi yang dikunci preflight:

- Eksekusi **bukan sebagai root** dan bukan user aplikasi
  harian ber-`ALL PRIVILEGES` secara default (review: *prefer
  stable least-privilege definer, not root by default*). User
  migrasi khusus yang stabil (akun layanan persisten, bukan akun
  pribadi yang bisa dihapus/berganti) disiapkan dan disetujui
  owner sebelum hari-H; pembuatan/grant user itu sendiri adalah
  mutasi produksi berizin terpisah, **belum diverifikasi jalur
  ini** dan tidak boleh dikarang di jendela.
- Hak minimum yang dibuktikan di rehearsal klon 10.11.14 persis:
  pada DB `warganet` saja — `CREATE`, `ALTER`, `INDEX`,
  `TRIGGER`, `INSERT`, `SELECT` (assert + badan fence membaca
  `paylist_writer_fence` atas nama definer saat trigger jalan),
  dan `DROP` hanya sejauh dibutuhkan `DROP TRIGGER IF EXISTS`
  (dibuktikan, bukan diasumsikan). Tanpa `GRANT OPTION`, tanpa
  hak ke DB lain, tanpa `SUPER` kecuali gerbang berikutnya
  memaksa keputusan tertulis.
- Preflight mencatat `@@log_bin` dan
  `@@log_bin_trust_function_creators` (audit67: trust=0 di
  keempat lingkungan). Bila binlog aktif tanpa trust sehingga
  `CREATE TRIGGER` menuntut `SUPER`, **STOP**: jangan beralih ke
  root di jendela; owner memutuskan tertulis (user definer
  ber-`SUPER` terbatas waktu, perubahan trust, atau tunda).
- Definer harus tetap ada sesudah jendela: trigger yang
  definernya hilang/kehilangan hak bisa menggagalkan tulis
  legacy. Rotasi password user migrasi tidak menghapus akun;
  penghapusan akun definer dilarang selama 73 trigger hidup.
  Nama definer persis dicatat di bukti dan diverifikasi ulang
  §8 untuk ke-73 trigger (satu definer yang sama, bukan campuran
  sisa run parsial).

## 6) Backup/restore hari-H (gerbang sebelum fence naik)

Mengikuti pola audit62/audit67, direktori baru di luar webroot,
backup lama tidak ditimpa/dihapus:

- Lokasi usulan: `laptopgrt:/usr/local/app/app-warganet-backups/audit70-<YYYYMMDD>/`
  (direktori 700, berkas 600). Nama persis dikunci saat jadwal
  dikonfirmasi; retensi tertulis, dump memuat data pelanggan dan
  tidak keluar host.
- Isi wajib: (1) dump DB konsisten hari-H
  `mariadb-dump --single-transaction --routines --triggers --events`
  atas DB `warganet` (kredensial dari konfigurasi host, tidak
  dicetak), SHA256 + ukuran dicatat; (2) salinan SQL eksekusi
  byte persis + hash §1; (3) snapshot awal §2 butir 6 dan hasil
  perbandingan §3; (4) hash berkas kode legacy sebelum/sesudah
  (checkpoint ini tidak mengubah kode — hash berubah = scope
  bocor, STOP); (5) README jendela/rollback dan output eksekusi
  §4.
- **Restore drill hari-H sebelum fence naik**: dump hari-H
  direstore ke klon terisolasi MariaDB 10.11.14 persis, lalu
  diverifikasi: 39 tabel, 0 trigger, hitungan log per status dan
  918/919/920 sama dengan snapshot, smoke baca legacy di klon.
  Drill memakai dump hari-H itu sendiri, bukan dump lama.
  Gagal/belum selesai pada batas waktu §10 = jendela batal,
  bukan "backup ada jadi lanjut".
- Backup adalah jaring pengaman, **bukan rencana rollback**:
  restore menimpa produksi dilarang sebagai rollback (§9).

## 7) Fence quiescence: `min=1` BUKAN quiescence

Dua hal berbeda yang tidak boleh dicampur:

- `paylist_writer_fence.min_writer_version=1` (seed berkas ini)
  membuat trigger fence **inert**: writer lama yang tidak
  menyetel `@paylist_writer_version` tetap lolos. Itu keadaan
  akhir yang diinginkan sesudah checkpoint (min=2 tetap deferred
  keputusan owner), tetapi selama eksekusi ia **tidak menghentikan
  siapa pun**.
- Quiescence jendela adalah fence maintenance operasional di
  luar DB: **tidak ada writer dan tidak ada trafik in-flight**
  selama DDL (review persis). Yang ditahan/dihentikan sebelum
  SQL jalan: notify/callback/checkout/rematch, cron billing
  (hindari cron Warganet 10:00–10:05; cron berikutnya tidak
  boleh jalan di tengah jendela), worker/outbox, jalur manual
  finance, dan tulis legacy ke tabel ber-trigger
  (`pelanggan`, `deposit`, `saldo_mitra`, `saldo_history`,
  `pemasukan`, `pemasukan_hotspot`, `payment`, `paylist_log`).
  Halaman baca pelanggan hanya boleh hidup bila terbukti tidak
  menulis (termasuk sesi/log); ragu = ikut ditahan.
- Bukti quiescence sebelum statement pertama, dicatat:
  `SHOW PROCESSLIST` tanpa sesi aplikasi menulis, tidak ada
  transaksi InnoDB lama/terbuka dari aplikasi
  (`information_schema.INNODB_TRX`), dua snapshot hitungan log/
  antrean berselang yang tidak berubah, dan daftar proses/cron
  yang ditahan beserta cara membukanya kembali. Satu writer
  yang tidak bisa ditahan = jendela batal, bukan DDL jalan
  bersamaan.
- Alasan kerasnya: `DROP TRIGGER IF EXISTS` + `CREATE TRIGGER`
  membuka celah tanpa trigger per trigger, dan ALTER mengambil
  kunci metadata; writer yang lolos di celah itu menulis tanpa
  invarian immutable/fence dan bisa membuat `lock_wait_timeout`
  §4 meledak berantai. Fence maintenance baru dibuka sesudah
  §8 PASS penuh, bertahap (baca → cron diawasi → writer), bukan
  serentak.

## 8) Verifikasi pasca-DDL dan sesudah kegagalan parsial (73 trigger)

DDL MariaDB tidak transaksional: kegagalan di tengah meninggalkan
sebagian objek terpasang. Aturan yang sama berlaku untuk sukses
penuh maupun parsial — **fence maintenance tetap tertutup sampai
verifikasi ini PASS**; jangan membuka writer untuk "mencoba".

Verifikasi (read-only, di dalam fence):

1. **Paritas skema** §3 diulang terhadap keadaan akhir: 31 tabel
   definisi persis, kolom/indeks tabel lama persis, seed persis
   (fence min=1 epoch=0, alert enabled=0, retensi default 30/v1
   + history), tabel kandidat lain kosong, 918/919/920 tidak
   berubah, hitungan log/antrean sama dengan snapshot awal
   (tidak ada writer yang lolos).
2. **73 trigger persis**: jumlah 73, daftar nama = daftar di SQL
   `dd3fa64d…` (bukan hanya jumlah), per trigger tabel/timing/
   event benar, hash badan ternormalisasi sama dengan definisi
   DDL, dan **definer ke-73 sama** dengan user stabil §5.
   Kelompok immutable/append-only disebut eksplisit dalam bukti:
   `trg_a58_gen_upd/del` (generasi append-only),
   `trg_a58_cb_upd/del` (binding callback immutable),
   `trg_a58_registry_immutable`, snapshot/deadline immutable di
   `payment`, di samping trigger fence inert min=1.
3. **Smoke legacy pasca-DDL** (§8.1) PASS, containment hardcode
   ON dan checkout OFF tidak berubah, hash kode legacy sama
   dengan sebelum.

Sesudah **kegagalan parsial** (error/warning abort §4, timeout,
assert seed gagal, koneksi putus):

- Berhenti, fence tetap tertutup, catat statement terakhir yang
  terbukti sukses dari output klien + inventaris keadaan nyata
  (tabel/kolom/indeks/seed/trigger yang sudah terpasang) lewat
  perbandingan §3 — jangan menebak dari nomor baris saja.
- **Jangan pernah membuka kembali writer dengan trigger
  immutable/append-only yang hilang** (review persis), dan jangan
  melanjutkan dengan `--force` atau potongan SQL suntingan.
  Jalan lanjut yang sah hanya: sebab kegagalan ditemukan dan
  diperbaiki di luar berkas (mis. writer lolos ditahan, definer
  dibetulkan atas izin), perbandingan §3 atas keadaan parsial
  PASS (objek terpasang definisinya persis, sisanya belum ada),
  lalu **berkas yang sama hash `dd3fa64d…` dijalankan ulang
  utuh** di dalam fence yang sama (idempoten: `IF NOT EXISTS` +
  assert seed + DROP/CREATE trigger) dan §8 diulang dari awal.
- Bila sebabnya mismatch definisi, seed berbeda, atau definer
  salah: tidak ada rerun di jendela itu. Keadaan parsial
  dibekukan di bawah fence/pause §9 dan dieskalasi owner dengan
  inventaris persis; SQL perbaikan = hash baru + review.
- Bila jendela 60 menit habis sebelum §8 PASS: fence **tidak**
  dibuka karena waktu; perpanjangan adalah keputusan owner saat
  itu juga, dicatat. Membuka writer setengah terverifikasi
  dilarang.

### 8.1 Smoke legacy pasca-DDL (di dalam fence, tanpa mutasi uang)

Kode lama di atas skema baru, sesuai bukti klon audit69 §2 yang
diulang seperlunya di produksi tanpa transaksi sah baru:

- Render root + halaman login (HTTP 200, tanpa error PHP di log);
  notify GET ditolak 405 dan POST tanpa secret ditolak 401
  (tanpa kirim live, tanpa charge, tanpa fixture di produksi).
- Jalur baca operator (daftar tagihan/pembayaran) tampil; tidak
  ada perubahan UI di checkpoint ini, jadi tidak ada verifikasi
  browser perubahan UI — hash berkas sama membuktikannya.
- Tidak membuat pembayaran/manual/fixture uji di produksi untuk
  smoke; tulis legacy pertama sesudah fence dibuka adalah cron/
  trafik sah berikutnya yang diawasi, dengan error log dan
  hitungan log dipantau dan dicatat.
- `paylist_alert_config.enabled=0`, containment ON, checkout
  OFF, `min_writer_version=1` dibaca ulang dari DB/konfigurasi
  sebagai bagian smoke, bukan diasumsikan dari seed.

## 9) Rollback = pause/manual (bukan restore, bukan drop)

- Skema checkpoint aditif dan inert bagi kode lama (terbukti
  klon audit69): rollback fase DB adalah **berhenti/pause di
  titik itu**, fence maintenance dipertahankan selama penilaian,
  containment B tetap ON, eskalasi owner, forward-fix hanya
  dengan berkas hash sama (§8) atau SQL baru terreview.
- **Dilarang**: drop 31 tabel baru (bisa berisi klaim/karantina
  sah begitu writer dibuka), drop kolom/indeks baru ad hoc,
  restore dump menimpa transaksi sah sesudah jendela, restore
  .bak lama, membuka rematch rentan, menaikkan
  `min_writer_version` ke 2 sebagai "rollback", menyalakan
  alert/checkout.
- Satu-satunya penurunan darurat yang disiapkan: bila trigger
  fence di tabel legacy terbukti mengganggu alur produksi
  sesudah fence dibuka, kelompok trigger fence legacy saja boleh
  diturunkan dengan skrip drop yang disiapkan sebelum jendela,
  **atas izin owner saat kejadian**, dicatat nama triggernya.
  Trigger append-only/immutable tabel kandidat tetap hidup.
- Event first-delivery yang tertahan selama fence tidak hilang
  dan tidak dilepas massal; sesudah fence dibuka mereka masuk
  matcher containment yang berlaku. Karantina ditinjau/dilepas
  manual berbukti ≤24 jam sesuai SLA containment yang berlaku.
- Keputusan membuka kembali, memperpanjang fence, atau
  membatalkan checkpoint adalah keputusan owner berdasarkan
  bukti §8, bukan keputusan operator di jendela.

## 10) Jendela 60 menit — menunggu konfirmasi owner persis

Alokasi owner yang sudah ada: **60 menit Warganet** (90 menit
v2New terpisah, di luar paket ini), Warganet dulu, off-peak,
menghindari cron 10:00–10:05. **Jadwal persis (tanggal + jam)
BELUM dikonfirmasi owner** (audit69 §5) dan paket ini tidak
mengarangnya. Eksekusi hanya sesudah owner mengonfirmasi
tertulis, sekurang-kurangnya: tanggal dan jam mulai–selesai
60 menit, checkpoint DB saja (tanpa port), user definer §5,
dan pilihan checkpoint-dulu vs menunggu blocker port (§1).

Usulan susunan di dalam 60 menit (backup/restore drill §6 dan
perbandingan §3 selesai **sebelum** menit 0; bila belum PASS
15 menit sebelum mulai, jendela batal, bukan digeser diam-diam):

| Menit | Langkah |
|---|---|
| 0–10 | Naikkan fence maintenance, buktikan quiescence §7, snapshot awal |
| 10–25 | Eksekusi SQL §4 (estimasi audit67 fase DB <15 menit; angka resmi dari rehearsal) |
| 25–45 | Verifikasi §8 + smoke legacy §8.1 |
| 45–55 | Keputusan buka fence bertahap / pause §9, catat bukti |
| 55–60 | Buffer; cron berikutnya diawasi, laporan jendela dimulai |

Batas keras: verifikasi belum PASS pada menit 45 = tidak ada
pembukaan fence demi mengejar jadwal; perpanjangan/pause
diputuskan owner (§8–§9).

## 11) Yang masih BLOCKED / belum terverifikasi paket ini

1. **Jadwal persis 60 menit** — menunggu konfirmasi owner (§10).
2. **User definer least-privilege stabil** — keberadaan, hak
   persis, dan gerbang binlog/trust di produksi belum
   diverifikasi jalur ini (tanpa probe produksi); wajib
   dibuktikan sebelum hari-H, bukan di jendela (§5).
3. **Backup/restore hari-H, perbandingan skema live, quiescence**
   — gerbang hari-H (§2–§7), belum dijalankan.
4. **Blocker port (bukan checkpoint) tetap terbuka**: deny meta
   kosong tak bisa bootstrap, merchant registry kosong/47 UNPAID
   bernama, regresi `d20-release` 638/1. Checkpoint DB tidak
   menutupnya dan tidak mengizinkan port/alokasi.
5. Paket ini tidak menjalankan probe, DDL, atau mutasi produksi
   apa pun; bukti lokalnya hanya hash/hitungan berkas §1 dan
   pembacaan tiga acuan di kepala dokumen.

Mohon **re-audit independen** atas paket preflight Audit70 ini:
hash persis §1, perbandingan definisi §3, timeout/abort §4,
definer §5, backup/restore §6, quiescence §7, verifikasi 73
trigger + kegagalan parsial §8, smoke legacy §8.1, rollback
pause/manual §9, dan susunan jendela §10 — tanpa menghidupkan
backlog pasca-MVP sebagai prasyarat checkpoint.
