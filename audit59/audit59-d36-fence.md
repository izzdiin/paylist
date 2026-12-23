# Audit59 Pekerja B — P1 D36 ID merchant otoritatif + fence peran DB (staging saja)

Tanggal: 15 Desember 2026, ±07:00–07:10 WIB. **Status: PARTIAL /
RELEASE HOLD.** Acuan review `7717923114` (P1 D36 + P1 fence) dan
klarifikasi owner `7717963009` (Tripay deferred, tidak disentuh).
Staging saja: warganet laptopgrt2 (`warganet-staging` :3110) dan
deV2 stbjkt (`deV2` :4600), SSH cloudflared kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit, stdin `/dev/null`, skrip sebagai
berkas, backup di luar webroot `/root/backup-audit59-20261215/`
kedua host, mode berkas aplikasi 644. Tanpa produksi, Tripay,
merge, pilot, capture, replay, secret, publish/posting, atau kirim
live. Log 918/919/920 kedua billing dilestarikan `logged`,
amount NULL, `applied_at` NULL, rematch_count 0 di awal dan akhir
setiap tahap. Antrean tidak di-flush pekerja ini (effect warganet
bergerak oleh pekerja paralel 6→14→17→0 selama run; deV2 0→0,
alert warganet 38→38, deV2 42→42).

**Hasil persis: harness D36 warganet 39 PASS / 0 FAIL, deV2
39 PASS / 0 FAIL; fence fixture terisolasi warganet 18/0, deV2
18/0.** Run pertama harness warganet 38/1 (ekspektasi harness
salah pada snapshot by-id tak terdaftar; kode benar menolak,
harness diperbaiki lalu 39/0, kedua log disimpan). Run fence
pertama gagal setup (trigger semicolon di `mariadb -e`, 9/9) dan
run deV2 pertama 10/8 (`MYSQL_PWD` diabaikan klien MariaDB
container deV2); keduanya diperbaiki dan diulang 18/0, log
kegagalan disimpan. Aktivasi fence steady-state `min=2`
**NOT RUN** (tetap min=1, epoch warganet 3, deV2 2). Insiden
158 klaim **FAIL dipertahankan**, tanpa akses backup (§4).

Alat (`audit59-b-work/`, SHA-256): `patch-a59.py` `9eb6cdb5…`,
`migrate-a59.php` `a2837d71…`, `harness-a59.php` `af6ed102…`,
`fence-fixture.sh` `0d4aced1…`; log di `audit59-b-work/logs/`.
Berkas aplikasi akhir: warganet `payment/kode_unik_alloc.php`
`811b05be…`, deV2 `bayarQR/qris_match.php` `79fcfe65…`, `php -l`
bersih, smoke root 302 + notify GET 405 kedua billing.

Tabrakan pekerja paralel (jujur): berkas deV2 sempat tertimpa
perubahan P0 paralel (receipt_ref fail-closed, `933fa0fb…`)
sesudah deploy saya; patch audit59 di-rebase di atasnya dan
hasil akhir gabungan terverifikasi kedua perubahan hadir
(`d36_create_merchant` + komentar receipt_ref audit59), hash
`79fcfe65…`. Berkas warganet kemudian juga digabung pekerja
paralel dengan perubahan receipt_ref yang sama di atas patch
audit59 (`4526e8b0…` → `811b05be…`, diff hanya blok receipt_ref).
Tidak ada perubahan paralel yang hilang pada berkas yang saya
sentuh; versi paralel deV2 disimpan di backup host
`qris_match.php.parallel-933fa0fb`.

## 1. D36: ID merchant otoritatif, label bukan identitas

Desain terpasang kedua billing (migrasi `migrate-a59.php`
idempoten; alias backfill warganet 21, deV2 15 dari display
registry; deadline backfill 4+4):

- **Identitas = `merchant_id` opaque yang dibuat eksplisit**
  (`*_d36_create_merchant`) dan dibawa invoice lewat
  `*_d36_snapshot_merchant_by_id` (ID tak terdaftar ditolak
  fail-closed; snapshot pertama-menang immutable seperti
  audit58). Nama/display/alias hanya label di tabel baru
  `paylist_merchant_alias` (merchant_id, alias_name/hash, kind,
  valid_from/valid_to UTC, provenance; tidak unik per nama).
  `name_hash` registry dilepas UNIQUE-nya — bukan lagi kunci
  identitas; merchant baru memakai hash dari ID-nya sendiri.
- **Resolve nama tidak lagi membuat ID** (auto-create audit58
  dihapus): `*_d36_resolve_merchant_id` hanya mengembalikan ID
  bila nama adalah alias terbuka milik tepat satu merchant dan
  tidak pernah dipakai merchant lain. Nama tak dikenal, alias
  tertutup (sudah di-rename pergi), dan nama ambigu historis
  (reuse) semuanya `null` fail-closed. `set_retention` per nama
  memakai resolve yang sama; jalur utama per `merchant_id`.
- **Rename** (`*_d36_rename_merchant`, satu transaksi, kunci
  baris registry): menutup alias nama lama, membuka alias nama
  baru untuk `merchant_id` yang sama, menolak nama yang pernah
  dipakai merchant lain. **Alias** eksplisit
  (`*_d36_add_alias`) menolak alias milik merchant lain.
  **Reuse nama lama** hanya lewat create eksplisit (ID baru
  berbeda) + snapshot by-id; resolve nama reuse tetap
  fail-closed ambigu, jadi invoice berlabel lama tanpa by-id
  tidak bisa salah masuk ke merchant lama maupun baru.

Teruji harness kedua billing (bagian dari 39/0): create eksplisit
opaque; create nama aktif duplikat ditolak; resolve tak dikenal
fail-closed tanpa auto-create (registry tidak bertambah);
set_retention nama tak dikenal ditolak; snapshot by-id
otoritatif + ID tak terdaftar ditolak; rename → resolve nama
baru ID sama, nama lama tertutup, snapshot invoice lama tetap;
**tagihan baru sesudah rename** (nama baru) snapshot ke ID sama;
**reuse nama lama** → ID berbeda, resolve ambigu fail-closed,
invoice reuse by-id ke merchant baru, invoice nama ambigu tanpa
by-id fail-closed, invoice merchant lama by-id sesudah reuse
tetap ID lama; **alias** resolve ke ID sama, alias merchant
lain ditolak, rename ke alias merchant lain ditolak;
**konkuren rename/resolve** (1 rename + 3 resolve nama lama):
hasil tiap resolve ID sama atau null fail-closed, tidak ada ID
baru (warganet null/ID/null, deV2 ID/ID/ID), sesudahnya nama
baru ID sama dan nama lama tertutup. Nama invoice existing yang
resolve: warganet 2/2, deV2 4/5 (1 nama fixture/paralel tidak
resolve, fail-closed sesuai desain).

Batasan jujur: sistem sumber belum membawa `merchant_id`
otoritatif pada pembuatan invoice (warganet `nama_mitra`, deV2
`router` masih label); alokator mensnapshot lewat resolve alias
terpenjaga di atas, dan caller yang tahu merchant wajib memakai
snapshot by-id sebelum alokasi. Port produksi + perubahan caller
pembuat invoice adalah keputusan owner terpisah. Registry/alias
fixture harness tertinggal append-only (registry akhir warganet
36, deV2 23; alias 41/25, terbuka 37/23; konfigurasi fixture
dibersihkan, sisa config 2 baris per billing seperti awal).

## 2. Versi konfigurasi, deadline efektif, config-vs-alloc

Semantik yang ditetapkan dan terpasang:

- `paylist_retention_config` menambah `config_version` (monoton
  naik per merchant tiap `set_retention`) dan
  `effective_from_utc` (waktu commit UTC perubahan itu).
- **Deadline baris = `expired_at` + retention_days versi yang
  efektif saat transisi EXPIRED kanonis** (`*_d36_mark_expired`
  mensnapshot `retention_days_snapshot`,
  `retention_config_version_snapshot`, `retention_deadline_utc`,
  sumber, dalam UPDATE yang sama; trigger
  `trg_a59_deadline_immutable` menolak perubahan sesudahnya).
- Perubahan konfigurasi sesudah expiry **tidak** memendekkan
  atau memanjangkan deadline baris itu dan tidak menghidupkan
  retired; ia berlaku untuk baris yang expire sesudah
  `effective_from_utc`. Ini menggantikan semantik audit58 yang
  membaca config terkini saat eligibilitas.
- Eligible/held/retire membaca deadline snapshot; EXPIRED
  berkode tanpa deadline snapshot fail-closed (tidak eligible,
  kode held, tidak di-retire). Keadaan akhir: EXPIRED berkode
  warganet 5 (4 berdeadline), deV2 6 (4 berdeadline); sisanya
  held sampai snapshot operator. Tombstone retire mencatat
  retention_days snapshot.

Teruji kedua billing: config version naik tepat +1 dengan
effective terisi; mark_expired mensnapshot days+versi+deadline
persis `expired+7`; config 7→90 sesudah expiry tidak
memanjangkan (eligible +10 hari false, held false, eligible
+3 hari true, retire +10 hari berhasil dengan tombstone days
7); config 90→7 sesudah expiry tidak memendekkan (eligible
+10 hari true); ubah deadline ditolak DB
`RETENTION-DEADLINE-IMMUTABLE`; EXPIRED insert langsung tanpa
snapshot/deadline fail-closed held.

**Deny-list segar nyata + config-vs-allocate-lahir:** deny-list
disegarkan lewat jalur sync resmi `*_legacy_deny_sync` dengan
isi himpunan yang sama persis (digest tidak berubah), generation
yang diharapkan dari meta saat itu, dan source_epoch+1 — bukan
bump `synced_at` manual. Warganet generation 24→25, epoch
1797084752→1797084753, umur 28→0 detik pada run penentu (run
pertama 23→24 dari umur 208.250 detik); deV2 generation 33→34,
epoch 20→21, umur 316.855→0 detik. Sesudahnya alokasi lahir
konkuren dengan `set_retention` merchant yang sama: kode lahir
(warganet 144, deV2 23), snapshot merchant utuh, config naik
tepat satu versi (30→45 hari, v1→v2) kedua billing. Catatan:
sync isi-sama tetap memajukan generation/epoch meta staging
secara monoton; himpunan deny tidak berubah.

## 3. Fence: peran DB terpisah di fixture, inventaris penulis

Inventaris penulis moneter pola eksplisit audit59 (grep
INSERT/UPDATE/DELETE tabel `pemasukan*`, `saldo_mitra`,
`deposit`, `saldo_history`, `payment`, `proforma`, `pelanggan`,
`paylist_*`, `qris_*` di webroot staging): **warganet 57 berkas,
hanya 5 menyetel writer version** (paylist_match, paylist_apply,
Tripay, kode_unik_alloc, status-handler); **deV2 43 berkas,
hanya 3** (callback_alloc, qris_apply, qris_match). Pola ini
lebih luas dari hitungan audit58 (48/37); daftar penuh di
`logs/writers-wg.log` dan `logs/writers-dev2.log`. Sisanya
manual finance, checkout, cron, cust/task, mitra/topup, dsb.
belum generasi 2, jadi **aktivasi steady-state min=2 tetap
NOT RUN** dan tidak dilakukan tanpa persetujuan owner; fence
staging tetap min=1. Kredensial runtime staging saat ini masih
`ALL PRIVILEGES` pada DB staging-nya (terverifikasi SHOW
GRANTS, nilai tidak dicatat) — pemisahan peran steady-state
belum terpasang.

Uji peran di **fixture terisolasi** `a59_fence_fixture` (DB,
role, dan user khusus dibuat lalu dibuang sesudah uji; password
acak hanya di env proses, tidak dicetak; fence fixture min=2,
steady-state tidak disentuh), 18/0 kedua billing:

- **Peran migrasi/admin** (`a59_migration_role`, ALL pada
  fixture): DDL CREATE/ALTER/DROP jalan, mengelola fence.
- **Peran runtime** (`a59_runtime_role`, DML hanya
  pemasukan/invoice/alias, SELECT fence): tanpa
  `@paylist_writer_version` INSERT pemasukan dan UPDATE invoice
  PAID ditolak `FENCED-ROLLBACK` pada min=2 (perilaku kode
  lama); dengan versi 2 tiga jalur terotorisasi jalan
  (INSERT pemasukan, UPDATE invoice PAID, INSERT alias —
  melebihi syarat min=2 jalur). Runtime tidak bisa menurunkan
  fence, CREATE/DROP tabel, atau DROP TRIGGER fence (ditolak
  privilege).
- **Peran lama** (`a59_old_role`, SELECT saja — kredensial lama
  sesudah pencabutan DML): INSERT pemasukan dan UPDATE PAID
  ditolak privilege, **termasuk sesudah menyetel
  `@paylist_writer_version=2`** — session version bukan lagi
  satu-satunya penjaga; batasnya privilege DB. Baca saja jalan
  dan state utuh.
- Fixture DB + user/role terverifikasi dibuang sesudah uji
  kedua billing.

Batasan jujur: kode lama diuji pada predikat SQL + privilege
perannya di fixture, bukan menjalankan berkas apply lama utuh;
trigger fence fixture adalah salinan pola fence audit58/59
untuk tiga tabel, bukan seluruh 55+ trigger steady-state.
Syarat aktivasi tetap: inventaris penulis ditutup (tiap penulis
sah generasi 2 atau dikecualikan tertulis), peran
migrasi/runtime/lama dipasang pada kredensial staging
steady-state, uji manual/checkout/cron terautentikasi pada
min=2, lalu keputusan owner per billing.

## 4. 158 klaim — FAIL dipertahankan, tanpa akses backup

Catatan insiden audit58 dilestarikan apa adanya: purge orphan
audit56 menghapus 109 klaim event warganet + 49 deV2 = 158
klaim tanpa digest per baris/namespace/daftar amount-log_id
sebelum penghapusan; provenance per baris bahwa ke-158 klaim
itu fixture **FAIL dan tidak terpulihkan dari bukti yang
tersisa**. Pekerja ini **tidak mengakses backup apa pun**
(tidak dibuka, dicari, diterima, atau dipulihkan). Menunggu
keputusan owner: (a) otorisasi investigasi backup read-only
dengan sumber+jendela yang disebut owner, (b) terima FAIL
provenance tertulis sebagai residual, atau (c) rekonstruksi
dari bukti independen yang owner tunjuk. Empat tabrakan fixture
historis audit58 §2 juga tidak diubah pekerja ini.

## Residual / keputusan owner

1. Port D36 audit59 ke produksi (alias, create/snapshot by-id,
   config version/deadline snapshot, trigger) + caller pembuat
   invoice membawa `merchant_id` otorititatif: otorisasi
   terpisah. Semantik deadline berubah dari audit58 (config
   sesudah expiry tidak lagi menggeser deadline) — perlu
   persetujuan owner eksplisit sebelum port.
2. Fence: aktivasi min=2 steady-state + pemisahan peran DB pada
   kredensial nyata sesudah inventaris 57/43 penulis ditutup
   dan uji manual/checkout/cron; NOT RUN, menunggu owner.
3. 158 klaim: FAIL dipertahankan, investigasi backup hanya
   bila owner mengotorisasi sumber/jendelanya.
4. EXPIRED berkode tanpa deadline snapshot (warganet 1, deV2 2)
   held fail-closed sampai snapshot operator.
5. Merge/pilot/capture/deploy produksi/replay/kirim live:
   tidak diotorisasi, tidak dilakukan. **PARTIAL / RELEASE
   HOLD**; B14/CAPTURE tetap false. Tidak ada publish/post
   GitHub.
