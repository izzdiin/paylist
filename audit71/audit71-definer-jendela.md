# Audit71 item 5+6 — Persiapan akun migrasi/definer least-privilege, rehearsal binlog/definer, manifest integrasi final, dan usulan jendela maintenance (BELUM dieksekusi)

**Tanggal:** 16 Desember 2026 WIB. **Status: PERSIAPAN / HOLD.**
Acuan: review independen `review-7752367061.txt` dan keputusan owner
`review-7752473437.txt` butir 5 (akun migrasi/definer
least-privilege, rehearsal privilege + binlog/definer persis,
pembuatan/grant produksi hanya sesudah daftar privilege persis
direview + preflight PASS) dan butir 6 (satu jendela per billing:
checkpoint DB lalu port kode, Warganet 60 menit dulu dan
terverifikasi sebelum v2New 90 menit; tanggal/jam persis menunggu
konfirmasi owner).

**Batas pekerjaan ini, dinyatakan persis:** tidak ada eksekusi
produksi, tidak ada akun/grant produksi yang dibuat atau diubah,
tidak ada kredensial yang ditampilkan, tidak ada probe produksi
baru. Daftar privilege di §2 diturunkan dari isi berkas SQL yang
ada saat ini (Warganet `dd3fa64d…`, v2New seed-gate `21638ab3…`);
patch callback item 1 dan artefak item 2–4 akan mengubah hash,
sehingga daftar ini **wajib dikonfirmasi ulang terhadap SQL final**
di manifest §5 sebelum grant apa pun diajukan ke owner.
Rehearsal klon least-privilege/binlog **NOT RUN** di pekerjaan ini
(§4) — tidak ada MariaDB/Docker lokal di VM ini, dan host
rehearsal sebelumnya adalah host produksi, yang tidak disentuh
pekerjaan persiapan ini. Regresi kanonis juga **NOT RUN** di
pekerjaan ini (§6); angka lama disebut hanya dengan freeze-nya.
Containment B ON, checkout Midtrans OFF, `min_writer_version=1`,
B14/CAPTURE false, Tripay deferred, log 918/919/920 lestari —
tidak diubah pekerjaan ini. Bukan merge/pilot/release/capture.

## 1) Fakta penentu dari berkas SQL saat ini

| Hal | Warganet (DB `warganet`, MariaDB 10.11.14) | v2New (DB `v2`, MariaDB 10.5.28) |
|---|---|---|
| Berkas acuan | `audit69-sql/audit68-ddl-warganet.sql`, SHA256 `dd3fa64d60f2fd170977be33ba4f438772a6b6e42795b668aea016312a99f8e0`, 57.289 byte | `audit70-sql/audit70-ddl-v2new-seedgate.sql`, SHA256 `21638ab3f156c10f00d6e690cdcb846c5bb257029c0f96685a1105cde3f50b09`, 60.960 byte |
| Isi terhitung (statement, di luar komentar) | 31 `CREATE TABLE IF NOT EXISTS`, 5 `ALTER TABLE` (`payment`, `paylist_log`, `pemasukan`), 4 seed `INSERT IGNORE`, 1 tabel temporer assert + 4 `INSERT … SELECT` assert, 73 `DROP TRIGGER IF EXISTS` + 73 `CREATE TRIGGER` | 27 `CREATE TABLE IF NOT EXISTS`, 18 `ALTER TABLE` (`proforma`, `qris_notif_log`, `pemasukan`), 6 seed `INSERT IGNORE`, 1 tabel temporer assert + 9 `INSERT … SELECT` assert, 73 `DROP TRIGGER IF EXISTS` + 73 `CREATE TRIGGER` |
| Yang **tidak** ada | `DEFINER=` eksplisit, `UPDATE`/`DELETE` data, `DROP TABLE/COLUMN`, foreign key baru, routine/view/event, `GRANT` | sama (kata DEFINER hanya di komentar) |
| Badan trigger | Trigger fence hanya `SELECT min_writer_version FROM paylist_writer_fence WHERE id=1` + `SIGNAL`; trigger immutable/append-only hanya membandingkan `OLD`/`NEW` + `SIGNAL`. Tidak ada tulis ke tabel lain dari badan trigger | sama |
| Assert seed membaca | `paylist_writer_fence`, `paylist_alert_config`, `paylist_retention_config`, `paylist_retention_config_history` | 16 tabel: fence, `qris_alert_config`, retensi + history, deny meta/total/sync log, merchant registry/alias/tenant, callback/event/spent/receipt claims, evidence bindings/watch, allocation generations |
| `log_bin` produksi (catatan audit68/69, wajib diverifikasi ulang read-only hari-H) | `log_bin=0` | `log_bin=0` |

Konsekuensi yang mengunci desain §2:

1. Tanpa `DEFINER=` eksplisit, **user yang mengeksekusi SQL menjadi
   definer ke-73 trigger**. Menambah `DEFINER=<akun lain>` ke
   berkas mengubah hash dan, untuk menunjuk definer selain diri
   sendiri, menuntut privilege global tambahan (SUPER/SET USER) —
   **ditolak** sebagai desain: lebih besar privilege-nya, bukan
   lebih kecil.
2. Karena itu pemisahan "akun DDL vs identitas runtime" dicapai
   **secara temporal pada satu akun stabil**: akun migrasi khusus
   mengeksekusi DDL di dalam jendela dengan grant DDL sempit,
   lalu grant DDL itu **dicabut di akhir jendela yang sama** dan
   akun tertinggal hanya dengan hak runtime definer minimum (§2.3).
   Migrasi berikutnya = grant DDL yang sama diberikan lagi atas
   otorisasi baru, lalu dicabut lagi. Akunnya sendiri tidak pernah
   dihapus selama 73 trigger hidup.
3. Runtime definer yang benar-benar dibutuhkan badan trigger
   hanyalah membaca dua kolom fence. Semua hak lain adalah hak
   fase DDL, bukan hak runtime.

## 2) Daftar privilege persis yang diusulkan (untuk direview owner)

Nama akun usulan (persisten, akun layanan, bukan akun pribadi):
`paylist_migrator_wg` di instance Warganet dan
`paylist_migrator_v2` di instance v2New. Bagian host **bukan**
`%`: dikunci dari jalur koneksi eksekusi yang benar-benar dipakai
di jendela (socket/`localhost` bila eksekusi dari dalam
container/host DB, atau IP host aplikasi yang spesifik bila TCP),
dan rehearsal §4 wajib memakai pola host yang sama. Kata sandi
dibangkitkan dan disimpan di vault/berkas 600 di host, tidak
dicetak di bukti, tidak sama antar-billing, rotasi tidak menghapus
akun. Akun tidak dikunci (`ACCOUNT LOCK` tidak dipakai) sampai
rehearsal membuktikan trigger tetap jalan dengan definer terkunci;
batas koneksi sumber daya (mis. `MAX_USER_CONNECTIONS`) boleh
dipasang bila rehearsal membuktikan tidak mengganggu DDL.

### 2.1 Fase DDL (hanya di dalam jendela, dicabut sesudahnya)

Satu grant per billing, hanya pada satu database target, tanpa
hak global apa pun:

```sql
-- Warganet
GRANT SELECT, INSERT, CREATE, ALTER, INDEX, TRIGGER,
      CREATE TEMPORARY TABLES
  ON `warganet`.* TO 'paylist_migrator_wg'@'<host-eksekusi>';

-- v2New
GRANT SELECT, INSERT, CREATE, ALTER, INDEX, TRIGGER,
      CREATE TEMPORARY TABLES
  ON `v2`.* TO 'paylist_migrator_v2'@'<host-eksekusi>';
```

Penurunan per privilege dari isi berkas §1 (bukan paket `ALL`):

| Privilege | Dibutuhkan oleh | Catatan |
|---|---|---|
| `CREATE` | 31/27 `CREATE TABLE IF NOT EXISTS`; juga syarat `ALTER TABLE` | — |
| `ALTER` | 5/18 `ALTER TABLE … ADD COLUMN/INDEX IF NOT EXISTS` | — |
| `INDEX` | `ADD INDEX` pada tabel lama (dan indeks di dalam `CREATE TABLE` bila server menuntutnya — dibuktikan rehearsal, bukan diasumsikan) | — |
| `INSERT` | Seed `INSERT IGNORE`, `INSERT … SELECT` assert, dan syarat `ALTER TABLE` | Tidak ada `UPDATE`/`DELETE` data di berkas |
| `SELECT` | Assert seed membaca tabel §1; verifikasi pasca-DDL di sesi yang sama | DB-level karena assert v2New membaca 16 tabel; mempersempit per tabel mungkin, tetapi daftarnya berubah tiap revisi SQL — DB-level pada satu DB dinilai masih least-privilege untuk fase jendela saja, dan dicabut sesudahnya |
| `TRIGGER` | 73 `DROP TRIGGER IF EXISTS` + 73 `CREATE TRIGGER` | `DROP TRIGGER` memakai privilege `TRIGGER`, **bukan** `DROP` |
| `CREATE TEMPORARY TABLES` | Tabel temporer assert seed (`a68_seed_assert`/`a70_seed_assert`) | — |

Yang **sengaja tidak diberikan**, dengan alasan dari isi berkas:
`DROP` (tidak ada drop tabel/kolom; rehearsal wajib membuktikan
DDL lulus tanpanya dan `DROP TABLE` ditolak), `UPDATE`, `DELETE`
(tidak ada statement-nya), `REFERENCES` (tidak ada FK baru),
`CREATE ROUTINE`/`EXECUTE`/`CREATE VIEW`/`SHOW VIEW`/`EVENT`
(tidak ada objeknya), `LOCK TABLES` (tidak ada statement-nya;
backup memakai mekanisme/akun backup yang sudah ada, bukan akun
migrasi), `GRANT OPTION`, `CREATE USER`, `SUPER`, `RELOAD`,
`PROCESS`, `FILE`, dan hak ke database lain mana pun. Tanpa root,
tanpa `ALL PRIVILEGES`, tanpa grant global `*.*`.

Bila rehearsal §4 membuktikan satu privilege di atas kurang
(mis. server menuntut `DROP` untuk `DROP TRIGGER IF EXISTS` pada
versi persis itu), itu **temuan rehearsal yang dieskalasi ke
owner dengan bukti error-nya**, bukan alasan menambah grant diam-
diam di jendela.

### 2.2 Binlog dan `SUPER`

Kedua produksi tercatat `log_bin=0` (audit68/69), sehingga gerbang
binlog untuk `CREATE TRIGGER` saat ini tidak aktif. Yang dikunci:

- Preflight hari-H membaca `@@log_bin`,
  `@@log_bin_trust_function_creators`, `@@binlog_format` secara
  read-only dan mencatatnya. Nilai berbeda dari catatan =
  **STOP sebelum fence naik**, bukan lanjut dengan root.
- Rehearsal §4 menguji dua keadaan: `log_bin=0` (keadaan target
  tercatat) dan `log_bin=1` + `log_bin_trust_function_creators=0`
  (keadaan masa depan bila binlog dinyalakan). Harapan yang harus
  **dibuktikan**, bukan diasumsikan: `CREATE TRIGGER` tanpa
  `SUPER` lulus di kedua keadaan pada 10.11.14 dan 10.5.28
  (syarat `SUPER` binlog pada MariaDB melekat pada pembuatan
  function, bukan trigger — rehearsal yang memutuskan).
- Bila keadaan binlog aktif ternyata menuntut `SUPER`, pilihan
  hanya tiga dan semuanya keputusan tertulis owner terpisah:
  (a) tunda sampai binlog/trust diputuskan, (b) ubah
  `log_bin_trust_function_creators` (perubahan global, otorisasi
  tersendiri), atau (c) `SUPER` sementara untuk akun migrasi
  selama jendela dengan pencabutan + verifikasi `SHOW GRANTS`
  sesudahnya. Default paket ini: **tanpa SUPER**.
- Bila ada replica (preflight memeriksa; tidak tercatat ada),
  akun definer yang sama wajib ada di replica sebelum DDL,
  kalau tidak trigger hasil replikasi gagal jalan di sana.

### 2.3 Fase runtime definer (keadaan akhir sesudah jendela)

Sesudah verifikasi pasca-DDL PASS dan sebelum fence maintenance
dibuka, grant fase DDL dicabut dan diganti hak runtime minimum:

```sql
REVOKE SELECT, INSERT, CREATE, ALTER, INDEX, TRIGGER,
       CREATE TEMPORARY TABLES
  ON `warganet`.* FROM 'paylist_migrator_wg'@'<host-eksekusi>';
GRANT SELECT (id, min_writer_version)
  ON `warganet`.`paylist_writer_fence`
  TO 'paylist_migrator_wg'@'<host-eksekusi>';
-- pola yang sama untuk v2New: `v2`.`paylist_writer_fence`
```

Dasar: satu-satunya akses tabel dari badan ke-73 trigger adalah
`SELECT min_writer_version FROM paylist_writer_fence WHERE id=1`.
Trigger immutable/append-only tidak mengakses tabel apa pun.
`SHOW GRANTS` hasil akhir (tanpa kredensial) disimpan sebagai
bukti jendela: isinya harus persis `USAGE` + `SELECT` dua kolom
di atas.

Satu hal yang rehearsal §4 wajib buktikan sebelum desain ini
dinyatakan cukup: sesudah pencabutan, tulis legacy dan kandidat
oleh user aplikasi tetap jalan pada `min_writer_version=1`,
trigger fence tetap menolak writer lama pada
`min_writer_version=2` di klon, dan trigger immutable tetap
menolak dengan `SIGNAL`. Bila ternyata server menuntut definer
mempertahankan `TRIGGER` pada database agar trigger jalan,
fallback-nya dinyatakan sekarang agar tidak dikarang di jendela:
pertahankan `TRIGGER` pada DB target saja (tetap tanpa
`CREATE`/`ALTER`/`INDEX`/`INSERT`/`DROP`), atas persetujuan
owner berdasarkan bukti rehearsal itu.

Aturan lestari sesudah jendela: akun definer tidak dihapus, tidak
diganti namanya, hak runtime-nya tidak dicabut selama 73 trigger
hidup — definer hilang/kehilangan hak bisa menggagalkan tulis
legacy. Rotasi kata sandi boleh; penghapusan akun dilarang.

### 2.4 Identitas runtime aplikasi (tidak diubah paket ini)

Sesuai keputusan owner butir 5: tidak ada perubahan kredensial
aplikasi yang ada, dan runtime aplikasi bukan root. Yang menjadi
gerbang preflight (read-only, tanpa menampilkan kredensial):
user aplikasi kedua billing terverifikasi bukan root, dan
grant-nya mencakup DML (`SELECT`/`INSERT`/`UPDATE`/`DELETE`) atas
tabel kandidat baru §1 — entah karena grant DB-level yang sudah
ada, entah perlu grant per tabel kandidat yang didaftar persis di
manifest §5 dan diajukan terpisah. Bila user aplikasi ternyata
memegang `ALL PRIVILEGES` pada DB-nya (keadaan lama), itu dicatat
sebagai residual yang diketahui dan **tidak** diubah di jendela
migrasi ini; penyempitan grant aplikasi adalah pekerjaan
hardening tersendiri sesudah MVP, bukan dicampur ke jendela.

## 3) Yang belum terverifikasi dari §2

1. Seluruh daftar §2 adalah **usulan untuk direview**, belum
   dibuktikan rehearsal least-privilege (§4 NOT RUN). Bukti
   audit68 tidak menggantikannya: rehearsal Warganet berjalan
   sebagai user aplikasi ber-`ALL` pada DB-nya dan rehearsal
   v2New sebagai `root@localhost`, keduanya `log_bin=0`.
2. Bagian host akun, keberadaan replica, nilai binlog hari ini,
   dan bentuk grant user aplikasi belum diverifikasi pekerjaan
   ini (tanpa probe produksi); semuanya gerbang preflight §7.
3. SQL final item 1–4 bisa menambah statement (mis. assert
   bootstrap WG, seed merchant/deny) yang mengubah kebutuhan
   privilege; §2 wajib diturunkan ulang dari SQL final di
   manifest sebelum diajukan sebagai daftar final ke owner.

## 4) Rehearsal binlog/definer di klon terisolasi — rencana persis, status NOT RUN

**Status: NOT RUN di pekerjaan ini.** Alasan persis: VM ini tidak
punya MariaDB/Docker lokal, dan satu-satunya host rehearsal
tercatat adalah host produksi (laptopgrt untuk 10.11.14, stbjkt
untuk 10.5.28) yang tidak disentuh pekerjaan persiapan tanpa
eksekusi produksi ini. Rencana berikut adalah spesifikasi yang
siap dijalankan pekerja rehearsal; hasilnya (log + hash) masuk
manifest §5. Klaim PASS tidak dibuat sebelum log itu ada.

Lingkungan per billing, meniru pola audit68 tetapi dengan akun
least-privilege §2:

- Instance MariaDB terpisah, binary versi persis target:
  Warganet **10.11.14-MariaDB-0ubuntu0.24.04.1**, v2New
  **10.5.28-MariaDB-0+deb11u1**; datadir/socket/port sendiri,
  bind `127.0.0.1`, charset/collation server dan `sql_mode` sama
  dengan produksi masing-masing.
- Skema klon: skema produksi persis + data sintetis/tersanitasi
  (pola audit68; dump produksi tidak keluar host, berkas 600 di
  luar webroot). Untuk v2New, klon tidak boleh berbagi DB dengan
  staging deV2/produksi (pengecualian D4 tidak berlaku untuk
  rehearsal).
- Akun migrasi klon dibuat persis §2.1 (nama, pola host, grant),
  user aplikasi klon terpisah ber-DML saja. Tidak ada root yang
  mengeksekusi DDL; root klon hanya untuk setup/teardown klon.

Matriks uji wajib, kedua billing, atas **SQL final manifest**
(bukan hash lama §1 bila sudah berubah):

1. **Positif fase DDL:** SQL final jalan utuh sebagai akun
   migrasi, tanpa `--force`, `lock_wait_timeout` sesi terbatas;
   exit 0, durasi per fase dicatat; 73 trigger terpasang dengan
   definer yang sama persis = akun migrasi
   (`information_schema.TRIGGERS`), paritas skema + seed PASS.
2. **Binlog:** matriks §2.2 dijalankan dua keadaan
   (`log_bin=0`; `log_bin=1` + trust=0, format binlog produksi
   bila kelak dinyalakan) — `CREATE TRIGGER` tanpa `SUPER`
   dibuktikan lulus atau error persisnya dicatat untuk keputusan
   owner. Tidak ada grant `SUPER` yang ditambahkan untuk membuat
   uji hijau.
3. **Negatif privilege:** sebagai akun migrasi fase DDL, semua
   berikut harus **ditolak**: `DROP TABLE`, `CREATE TABLE` di DB
   lain, `UPDATE`/`DELETE` data, `GRANT`, `CREATE USER`,
   operasi `SUPER`, baca DB lain. Penolakan dicatat errno-nya.
4. **Idempotensi terbatas + pemulihan checkpoint:** run kedua
   berkas yang sama sebelum bootstrap/seed berubah lulus
   (pola audit68); sesudah seed deny/merchant terisi, gerbang
   assert menolak rerun utuh secara fail-closed — dibuktikan dan
   didokumentasikan sebagai perilaku yang diharapkan, beserta
   prosedur pemulihan checkpoint **tanpa** mereset seed
   (review: gerbang migrasi awal memang tidak rerunnable sesudah
   bootstrap sah).
5. **Pencabutan + runtime definer:** jalankan revoke §2.3, lalu
   sebagai user aplikasi klon: tulis legacy + kandidat lulus pada
   `min=1`; naikkan fence klon ke `min=2`, writer tanpa
   `@paylist_writer_version` ditolak `FENCED-ROLLBACK`, writer
   berversi lulus; update immutable callback (termasuk patch
   item 1: rebind/clear/case/spasi akhir) ditolak `SIGNAL`,
   ikat awal sah lulus. `SHOW GRANTS` akhir = §2.3 persis.
6. **Kegagalan parsial:** satu run disabotase di tengah (mis.
   seed menyimpang) membuktikan klien berhenti sebelum
   `DROP TRIGGER`, inventaris keadaan parsial terbaca dari
   perbandingan definisi, dan rerun berkas hash sama sesudah
   sebab diperbaiki menutup keadaan itu di dalam fence yang sama.
7. **Durasi:** waktu DDL + verifikasi terukur di klon menjadi
   angka resmi untuk susunan menit jendela §7; estimasi lama
   (Warganet DDL 30–110 detik berbeban, v2New ±9 detik) tidak
   dipakai sebagai janji.

## 5) Artefak integrasi final — manifest yang wajib lengkap sebelum jendela

Jendela tidak dibuka atas artefak yang tersebar. Satu manifest
integrasi final (berkas tunggal, hash-nya sendiri dilaporkan di
luar berkas) mengunci, per billing: nama berkas, byte, SHA256,
target versi persis, dan status review/rehearsal tiap artefak.
Isi wajibnya:

| Kelompok | Artefak | Keadaan saat dokumen ini ditulis |
|---|---|---|
| SQL DDL final | DDL Warganet + DDL v2New sesudah patch callback item 1 (dan seed-gate WG bila item 2 menambahkannya) | Hash lama §1 saja; hash final **belum ada** — menunggu item 1/2 |
| SQL verifikasi | Verifikasi read-only kedua billing (paritas definisi penuh + hash badan trigger + definer, tanpa menampilkan `wa_number`; wrapper berhenti pada mismatch) | v2New `e0190a89…` ada tetapi mendahului patch item 1 dan catatan review soal umur seed −300 detik vs ≥0; Warganet belum terpublish setara |
| Kode port | Freeze kode kedua billing sesudah item 2 (bootstrap/refresh/status + mapping), item 3 (registrasi v2New), drift merge; hash per berkas + hash manifest freeze | Freeze lama: WG `40db6c8b…` (audit70), deV2 freeze audit69; freeze final **belum ada** |
| D35 | Bukti alert deV2 `enabled=0` + cron alert terparkir + guard flush (item 4) | Belum; keadaan audit70 `enabled=1` |
| Privilege | Skrip grant fase DDL + revoke fase runtime §2 (hash), nama akun + pola host persis, `SHOW GRANTS` harapan | Usulan §2 dokumen ini; skrip final menunggu SQL final + rehearsal §4 |
| Rollback darurat | Skrip drop sempit trigger fence legacy saja (atas izin owner saat kejadian; trigger immutable/append-only tetap hidup) | Pola audit68 ada; hash final mengikuti nama trigger SQL final |
| Rehearsal | Log rehearsal §4 kedua billing atas hash final + durasi resmi | **NOT RUN** (§4) |
| Regresi | Log regresi kanonis terdampak §6 atas freeze final | **NOT RUN** atas freeze final (§6) |
| Review | Review independen atas hash final SQL + manifest ini | Belum; review audit70 atas hash lama tidak menutup hash baru |

Aturan manifest: satu byte berubah pada artefak mana pun sesudah
manifest dikunci = hash baru, review bagian terdampak diulang,
rehearsal/regresi terdampak diulang. Hash dihitung ulang di host
eksekusi atas byte yang benar-benar akan dijalankan, sebelum
fence naik; selisih = berhenti. Tidak ada edit artefak di dalam
jendela.

## 6) Regresi kanonis terdampak — yang wajib jalan, yang tidak diklaim

**Status pekerjaan ini: NOT RUN.** Angka yang ada hanya atas
freeze lama dan tidak boleh dinyatakan sebagai bukti artefak
final: Warganet **639/0** atas freeze `40db6c8b…` (audit70,
suite d20 179 + cross 97 + x4c 132 + mt 82 + manual-a41 62 +
manual-a42 43 + containment 44) dan deV2 **503/0** atas freeze
audit69 (d20 170 + x4c 108 + mt 100 + manual-a41 70 +
manual-a42 11 + containment 44).

Karena item 1–3 menyentuh matcher/callback/bootstrap/registrasi,
regresi terdampak yang wajib jalan atas freeze final sebelum
jendela adalah **suite kanonis penuh kedua billing** (639
Warganet, 503 deV2, assertion tidak diubah, pin hash matcher
diperbarui ke freeze final), ditambah harness terarah item 1
(negatif/positif immutable callback di versi MariaDB persis),
item 2 (bootstrap/refresh/status + konkurensi alokator), item 3
(registrasi + alokasi invoice), dan item 4 (alert mati jalur
langsung + terjadwal). Suite di luar daftar kanonis
(`wg-ddl-migv3`, purge-orphan) tetap NOT RUN seperti audit62/67
dan dinyatakan begitu. Bila hanya sebagian yang jalan, laporan
menyebut persis suite mana dan tidak mengklaim suite penuh.

## 7) Usulan jendela maintenance untuk konfirmasi owner

Keputusan owner butir 6 sudah mengunci bentuknya: satu jendela
per billing, checkpoint DB lalu port kode di jendela yang sama,
Warganet 60 menit dulu dan terverifikasi sebelum v2New 90 menit,
tanggal/jam persis dikonfirmasi owner. Usulan berikut **bukan**
jadwal yang sudah disetujui dan tidak membuka jendela apa pun;
jendela hanya sah sesudah owner mengonfirmasi tertulis tanggal +
jam mulai–selesai dan seluruh gerbang §5–§6 PASS. Bila gerbang
belum PASS pada hari yang dipilih, jendela geser — bukan gerbang
yang dilompati.

### 7.1 Pilihan waktu (off-peak, menghindari cron)

- **Warganet 60 menit: usulan 02:00–03:00 WIB.** Jauh dari cron
  Warganet 10:00–10:05, di luar jam sibuk pelanggan, dan cron
  berikutnya sesudah jendela bisa diawasi sebelum jam kerja.
  Persiapan sebelum menit 0 (backup/restore drill +
  perbandingan skema, §7.2) mulai ±00:30 WIB; itu waktu operator,
  bukan downtime pelanggan, karena fence belum naik.
- **v2New 90 menit: usulan 01:30–03:00 WIB pada malam berbeda,
  sesudah Warganet terverifikasi.** Mulai 01:30 memberi jarak
  dari `cronetter` 00:01; preflight wajib membuktikan cronetter
  malam itu sudah selesai dan tidak ada sisa prosesnya sebelum
  fence naik — bila belum selesai, mulai digeser, bukan
  cronetter ditabrak. **Cronetter penuh tidak dijalankan siang
  hari** untuk "menguji" hasil port (DB bersama production,
  pengecualian D4): uji cron di klon, dan cronetter terjadwal
  00:01 berikutnya diawasi sebagai bukti runtime pertama.
- Tanggal: dua malam berurutan sesudah gerbang §5–§6 PASS dan
  owner mengonfirmasi, mis. pola *malam pertama Warganet, malam
  kedua v2New* — tanggal kalender persis dipilih owner saat
  konfirmasi, dokumen ini tidak mengarangnya. Memberi jeda satu
  hari kerja di antara keduanya juga sah bila owner memilih
  mengamati Warganet lebih lama; yang tidak boleh adalah v2New
  mendahului verifikasi Warganet.

### 7.2 Preflight sebelum menit 0 (gagal satu = jendela batal)

Selesai dan PASS **sebelum** fence naik; belum PASS 15 menit
sebelum jam mulai = jendela batal, bukan digeser diam-diam:

1. **Konfirmasi owner tertulis:** tanggal, jam mulai–selesai,
   checkpoint DB + port dalam satu jendela, nama akun definer
   §2, daftar privilege final §2 atas SQL final.
2. **Manifest §5 lengkap:** hash byte eksekusi di host tujuan =
   manifest, review independen hash final ada, rehearsal §4 +
   regresi §6 PASS atas hash/freeze final.
3. **Beban host:** load rata-rata 5 menit di bawah ±70% jumlah
   core dan tidak ada lonjakan IO wait berkepanjangan (ambang
   persis dikunci dari angka rehearsal; rehearsal audit68
   Warganet berjalan pada load 3–7 dan DDL tetap 30–110 detik,
   tetapi jendela tidak dibuka di host yang sedang jenuh).
   Container DB/aplikasi sehat, tidak ada restart tertunda.
4. **Disk:** ruang bebas terukur hari itu cukup untuk dump
   hari-H + satu klon restore drill + log jendela, dengan sisa
   aman sesudahnya. Acuan lama audit67: dump Warganet ±5 MiB di
   disk bebas ±396 GB (longgar); dump v2New ±103 MiB di sisa
   disk stbjkt ±3,0 GB (sempit — ukur ulang; bila sisa sesudah
   dump+klon di bawah ±1,5 GB, klon drill dipindah ke host lain
   atau jendela ditunda; tidak ada penghapusan apa pun tanpa izin
   spesifik per item).
5. **Backup hari-H + restore drill:** dump konsisten hari itu
   (`mariadb-dump --single-transaction --routines --triggers
   --events`, kredensial dari konfigurasi host, tidak dicetak)
   ke direktori baru di luar webroot (700/600, backup lama tidak
   ditimpa), SHA256 + ukuran dicatat; dump yang sama direstore
   ke klon terisolasi versi persis dan diverifikasi (jumlah
   tabel/trigger awal, hitungan log per status, 918/919/920,
   smoke baca legacy). Drill gagal/belum selesai = batal.
   Backup adalah jaring pengaman, bukan rencana rollback
   (rollback = pause/manual, §7.4).
6. **Perbandingan definisi skema target vs DDL final**
   (read-only): objek yang sudah ada definisinya sama persis
   atau belum ada; beda apa pun = STOP sebelum DDL, jangan
   biarkan `IF NOT EXISTS` melewatinya.
7. **Akun definer:** dibuat/diberi grant fase DDL §2.1 hanya
   sesudah butir 1–2 di atas (pembuatan akun adalah mutasi
   produksi berizin butir 5 owner, bukan langkah diam-diam),
   `SHOW GRANTS` = §2.1 persis, binlog/trust/replica §2.2
   tercatat sesuai harapan, user aplikasi bukan root (§2.4).
8. **Inventaris cron + writer:** daftar persis cron kedua
   billing (termasuk cron Warganet 10:00 dan cronetter 00:01)
   dan semua writer (notify/callback/checkout/rematch, worker/
   outbox, jalur manual finance, staging deV2 yang berbagi DB
   v2New) beserta cara menahan dan membukanya kembali. Writer
   yang tidak bisa ditahan = jendela batal.

### 7.3 Susunan menit di dalam jendela

Warganet 60 menit (checkpoint DB lalu port; durasi resmi dari
rehearsal §4 menggantikan estimasi):

| Menit | Langkah |
|---|---|
| 0–10 | Naikkan fence maintenance, buktikan quiescence (§7.4), snapshot awal (hitungan log per status, antrean, 918/919/920, tabel/trigger awal, hash kode legacy, containment ON + checkout OFF terbukti) |
| 10–25 | Eksekusi SQL final satu sesi sebagai akun migrasi, tanpa `--force`, timeout kunci terbatas, output + exit code + durasi per fase dicatat; verifikasi paritas + 73 trigger/definer + seed |
| 25–45 | Port kode freeze final (backup `.bak` di luar webroot sebelum mengubah berkas server), smoke legacy + kandidat di dalam fence, bootstrap/mapping sesuai item 2 bila termasuk jendela ini |
| 45–55 | Cabut grant DDL → runtime definer §2.3, `SHOW GRANTS` akhir dicatat; keputusan buka fence bertahap (baca → cron diawasi → writer) atau pause §7.5 |
| 55–60 | Buffer; pemantauan error log/antrean, laporan jendela dimulai |

v2New 90 menit: pola sama dengan alokasi lebih longgar —
0–15 fence/quiescence (termasuk writer staging deV2) + snapshot,
15–40 SQL + verifikasi fase A, 40–70 port kode + mapping BANGKA
satu merchant/satu alias + verifikasi fase B + smoke, 70–85
cabut grant DDL + keputusan buka fence bertahap, 85–90 buffer.
Cronetter tidak dijalankan manual di jendela ini; cronetter
00:01 berikutnya diawasi.

Batas keras kedua jendela: verifikasi belum PASS pada batas
keputusan (menit 45 Warganet / 70 v2New) = fence **tidak** dibuka
demi mengejar jadwal; perpanjangan/pause diputuskan owner saat
itu juga dan dicatat.

### 7.4 Quiescence (fence maintenance ≠ `min_writer_version`)

`min_writer_version=1` membuat trigger fence inert bagi writer
lama; itu keadaan akhir yang diinginkan, bukan penghenti trafik.
Selama DDL + port berlaku fence maintenance operasional: tidak
ada writer dan tidak ada trafik in-flight — notify/callback/
checkout/rematch ditahan, cron billing tidak jalan di tengah
jendela, worker/outbox ditahan, jalur manual finance ditahan,
dan untuk v2New writer staging deV2 yang berbagi DB ikut
ditahan. Halaman baca pelanggan hanya hidup bila terbukti tidak
menulis (termasuk sesi/log); ragu = ikut ditahan. Bukti sebelum
statement pertama: `SHOW PROCESSLIST` tanpa sesi aplikasi
menulis, tidak ada transaksi InnoDB lama dari aplikasi, dua
snapshot hitungan log/antrean berselang tidak berubah, daftar
proses/cron yang ditahan + cara membukanya tercatat. Event
first-delivery yang tertahan selama fence tidak hilang dan tidak
dilepas massal; sesudah fence dibuka mereka masuk matcher
containment yang berlaku, karantina ditinjau manual ≤24 jam.

### 7.5 Kegagalan di tengah jendela

Mengikuti keputusan owner butir 6: checkpoint DB sukses tetapi
gerbang kode gagal = **berhenti di skema kompatibel** dengan
containment ON dan kode legacy, tanpa restore/drop membabi buta.
Kegagalan parsial DDL: fence tetap tertutup, inventaris keadaan
nyata dari perbandingan definisi, jangan buka writer dengan
trigger immutable/append-only yang hilang, lanjut hanya dengan
berkas hash sama sesudah sebab diperbaiki di luar berkas, atau
bekukan + eskalasi owner. Dilarang sebagai rollback: drop tabel/
kolom baru, restore dump menimpa transaksi sah, menaikkan
`min_writer_version` ke 2, menyalakan alert/checkout, membuka
rematch rentan. Satu-satunya penurunan darurat: drop kelompok
trigger fence legacy saja dengan skrip manifest §5, atas izin
owner saat kejadian.

## 8) Matriks status item 5+6 dan yang diminta dari owner

| Butir | Status | Bukti / sisa |
|---|---|---|
| Daftar privilege persis DDL vs runtime, tanpa root/`ALL` global | **Siap direview** (§2), belum final | Diturunkan dari SQL `dd3fa64d…`/`21638ab3…`; wajib diturunkan ulang dari SQL final item 1–2 + dibuktikan rehearsal |
| Rehearsal binlog/definer klon 10.11.14 + 10.5.28 persis | **NOT RUN**, rencana persis siap (§4) | Audit68 bukan buktinya (root/`ALL`, `log_bin=0`); log rehearsal masuk manifest |
| Manifest integrasi final | **Kerangka + gerbang siap** (§5), isi final belum lengkap | Menunggu artefak item 1–4, rehearsal, regresi, review hash final |
| Regresi kanonis terdampak | **NOT RUN** atas freeze final (§6) | 639/0 + 503/0 hanya atas freeze lama; suite penuh kedua billing wajib atas freeze final |
| Usulan jendela WG 60m / v2New 90m off-peak hindari cron | **Siap dikonfirmasi owner** (§7.1) | WG 02:00–03:00, v2New 01:30–03:00 malam berbeda sesudah WG terverifikasi; tanggal persis pilihan owner |
| Preflight beban/disk/backup-restore/quiescence | **Tertulis** (§7.2–7.4), belum dijalankan | Gerbang hari-H; gagal satu = batal |
| Eksekusi produksi / akun / grant | **Tidak dilakukan** | Hanya sesudah daftar privilege final direview + preflight PASS + konfirmasi jendela owner |

Yang diminta dari owner pada tahap ini, persis tiga hal:
(1) setujui/ubah desain akun §2 (satu akun stabil per billing,
grant DDL sempit dicabut menjadi `SELECT` dua kolom fence,
tanpa `SUPER` default, fallback `TRIGGER` hanya bila rehearsal
membuktikan perlu); (2) konfirmasi pola jendela §7.1 dan tanggal
persisnya bila gerbang §5–§6 sudah PASS — atau nyatakan tanggal
dipilih sesudah gerbang PASS; (3) otorisasi menjalankan rehearsal
klon §4 di host rehearsal terisolasi (bukan produksi) atas SQL
final begitu item 1–2 selesai. Pembuatan akun/grant produksi
tetap menunggu daftar privilege final ter-review dan preflight
hari-H PASS, sesuai butir 5 keputusan owner.

Mohon re-audit independen atas §2 (penurunan privilege per
statement), §4 (matriks rehearsal), §5–§6 (gerbang manifest +
regresi), dan §7 (jendela + preflight) — tanpa menghidupkan
backlog pasca-MVP sebagai prasyarat.
