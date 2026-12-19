# Audit72 worker A — Identity full-string ketat PASS klon exact-version + staging, DDL revisi WG `f3556454…` v2New `142007f6…` 74 trigger, verify 74 + hash persis PASS klon, definer least-privilege terbukti ablasi (fence-saja FAIL), rehearsal DDL utuh grant final 2x PASS kedua versi; HOLD tetap, produksi tidak dieksekusi

**Tanggal:** 16 Desember 2026, ±07:37–07:55 WIB. **Worker A saja**
(trigger/DDL/definer/verify/rehearsal). Acuan review independen
`7754730891` atas audit71 (PR #8 `7754730891`, head `f0251722`,
PARTIAL/HOLD). **Staging/klon saja**: klon terisolasi laptopgrt2
(tanpa port publik, tmpfs, dibersihkan), staging warganet
laptopgrt2 (`warganet_staging`, MariaDB 11.8.9) dan deV2 stbjkt
(DB `deV2`, MariaDB 11.4.14) dipatch trigger-nya. **Produksi tidak
dieksekusi/dimutasi** kedua billing; tanpa merge/pilot/rilis/
capture/replay/kirim live/charge, tanpa publish GitHub. Log
**918/919/920 lestari** `logged`, `amount=NULL`, `applied_at=NULL`
awal–akhir klon + kedua staging, fence `min_writer_version=1`
(min=1) terverifikasi awal–akhir staging/klon. Containment ON,
checkout OFF, B14/CAPTURE false, Tripay deferred, D19/D35 tidak
diubah pekerjaan ini (tidak diverifikasi ulang di luar fence/918
di atas).

**Hasil persis:** harness klon **105 PASS / 0 FAIL** MariaDB
**10.11.14** dan **105 PASS / 0 FAIL** MariaDB **10.5.28**
(termasuk DDL utuh 2x grant final, identity batas 39 cek/billing,
ablasi grant, DML runtime sesudah revoke, fence min=2 klon);
verify SQL kedua billing **PASS** klon exact-version (exit 0,
74 trigger, hash badan cocok); harness batas staging
**20 PASS / 0 FAIL** tiap staging (rollback penuh).

Paket SQL: `audit72-sql/` + `manifest.md` di sana. Artefak kerja
`audit72-work/` (harness/log; berkas pekerja lain di direktori
yang sama bukan bagian bukti ini).

## 1) Identity full-string ketat — bug trailing newline terbukti, diperbaiki

Probe regex klon kedua versi persis (`audit72-work/probe-regex.sh`,
log `logs/probe-regex.log` `47061ad6…`): pola lama
`^[A-Za-z0-9][A-Za-z0-9._:/-]*$` atas `'abc'+CHAR(10)` = **1
(lolos)** dan hash 64 hex + LF = **1 (lolos)** di 10.11.14 maupun
10.5.28 — `$` PCRE cocok sebelum newline akhir tunggal, persis
kekhawatiran review. Leading/mid LF dan trailing CR sudah ditolak
pola lama. Pola `\\A...\\z` menolak trailing/leading/mid LF,
trailing CR, dan hash+LF, menerima nilai sah, kedua versi.

Perbaikan DDL: 9 pola REGEXP identity (7 di
`trg_a71_cb_identity_ins`, 2 binding di `trg_a58_cb_upd`) anchor
`^...$` → `\\A...\\z`, kedua billing, generator
`audit72-work/build-ddl.py` memaksa hitungan penggantian persis
dan hash basis audit71 persis sebelum menulis. Alfabet identity
tidak berubah: account/merchant
`[A-Za-z0-9][A-Za-z0-9._:/@-]*`, provider
`[A-Za-z][A-Za-z0-9_-]*`, provider_ref/id_pelanggan/authoritative
`[A-Za-z0-9][A-Za-z0-9._:/-]*`, hash `[0-9a-f]{64}`, kini
full-string termasuk menolak whitespace/control/non-ASCII di
mana pun.

| Berkas | Sebelum (audit71) | Sesudah (audit72) |
|---|---|---|
| DDL WG | 61.828 B `7b87781dd166bc431a4494e79869a4f33f3398435992063c101ab10ce43f8476` | 62.713 B `f35564549b3f99f9688baef6a1edcf9d4f641a7ef525b6fd8445c222d0767743` |
| DDL v2New | 65.710 B `b2eae0dfd3e1c73deb15a57bcc98a8628fd1a8310c84bd6af772217f4532cc88` | 66.589 B `142007f60dd5ab9380cef6e4c3a2a3f376586f9026b667a52f38945ab075dd0c` |

Hash badan trigger versi target (SHA2 `ACTION_STATEMENT` klon,
identik kedua billing): `trg_a58_cb_upd`
`8438b0733f026e7707e5bbf6414461e76e7de6124a527a3b1e4f1e00031352ee`
(sebelum staging audit71 `16e4f75a…`),
`trg_a71_cb_identity_ins`
`35aee8b6588a5384f8f45efa89a2e9202e153db5317c404bc4a7c21586c1f236`
(sebelum `7474770d…`). Catatan normalisasi: staging MariaDB
11.8.9/11.4.14 menyimpan literal `\A` (satu backslash) di
`ACTION_STATEMENT` sedangkan 10.11.14 menyimpan `\\A`, sehingga
hash badan staging `100a7aaf…`/`c7b76b00…` beda dari klon target
walau semantik sama (harness staging menolak LF, §5). Verify SQL
memakai hash versi target.

### Kontrak ID provider aktual + binding awal sah

Dari kode kandidat terbaca (`callback_alloc.php` +
`payment/status-handler.php`/`checkout.php` freeze audit68):
provider literal `midtrans` (scope MVP Midtrans+QRIS; Tripay
deferred), `account` konstanta instalasi (`paylist_evidence_account()`),
`provider_ref` = `order_id` lokal (= `idtrx`, dibuat server,
dipotong 191), `merchant_account` = merchant id terkonfigurasi
(bentuk `G…`), `id_pelanggan` numerik string,
`authoritative_txn_id` = `transaction_id` Midtrans dari callback
yang signature-nya terverifikasi + Status API otoritatif, di-`trim`
aplikasi lalu dibandingkan persis (`!==`) tanpa normalisasi case.
Bentuk aktual transaction_id Midtrans UUID; alfabet DB sengaja
sedikit lebih lebar dari UUID (`. _ : / -` sesudah alfanumerik
awal) agar binding sah tidak ditolak bila format provider
berkembang, sambil tetap menolak whitespace/control/non-ASCII.
**DB tidak mengautentikasi provider**: trigger hanya menegakkan
bentuk + immutability; autentikasi tetap signature + Status API
di aplikasi sebelum binding. Binding awal sah yang teruji: INSERT
auth NULL/`''` legacy, UPDATE NULL→UUID, `''`→UUID, retry nilai
sama persis, isi `id_pelanggan` NULL→valid; yang ditolak: binding
ke `''`, ke nilai+LF, rebind/clear/case-beda (audit71 + §2).

## 2) Uji batas identity terdampak — klon exact-version

Harness `audit72-work/harness-a72.py` (`4ba9183f…`) di dalam
rehearsal §4, 39 cek identity/billing, kedua versi semua PASS:
insert sah 7 (midtrans+merchant `G…`, auth UUID, auth 1 char,
auth 191 char batas kolom, ref alfabet `. _ : / -`, account
`@ . _ : / -`, auth `''` legacy); insert tolak 19 (trailing LF
ketujuh field identity termasuk hash 63hex+LF, auth
leading/mid LF, CRLF, CR, tab, VT, FF, spasi, non-ASCII, 192 char
lewat kolom errno 1406, account mid LF, ref leading LF) errno
1644 kecuali batas kolom; binding 13 (NULL→UUID sah, retry sama
sah, rebind+LF tolak, `''`→UUID sah, NULL→UUID+LF tolak,
NULL→`''` tolak, NULL→UUID sah sesudah tolak, id_pelanggan
NULL→nilai+LF tolak, NULL→valid sah, + baris fixture). Uji hanya
batas identity terdampak sesuai review; suite identity audit71
82/0 + regresi mt tidak diulang worker A (**NOT RUN** di sini,
bukan klaim PASS).

## 3) Verify SQL 74 trigger + hash persis

`audit72-sql/audit72-verify-v2new.sql` (`39a8f325…`, pengganti
`audit70-verify-v2new.sql` yang masih 73 trigger/badan lama) dan
`audit72-sql/audit72-verify-warganet.sql` (`002ed6d0…`, baru,
cermin struktur). Isi: target + `log_bin`/trust terbaca, tabel
kandidat 27/31, kolom ALTER + indeks aditif, 7 kolom identity
`utf8mb4_bin` (`identity_bin_count=7`), `uq_auth_txn`, **74
trigger** + definer tunggal + daftar hash badan + hash persis
`trg_a58_cb_upd`/`trg_a71_cb_identity_ins` §1, seed fence
min=1/alert `enabled=0` (nilai `wa_number` tidak ditampilkan,
hanya `wa_kosong`), retensi, deny seed-gate + fase B BANGKA
(v2New), kandidat lahir kosong, 918/919/920. Read-only, tanpa
`USE`. Bukti: dijalankan sesudah DDL di klon segar kedua versi
(`run-verify-clones.sh`, log `logs/verify-clones.log`
`9133a628…`): DDL exit 0, verify exit 0, `triggers_total=74`,
definer `paylist_migrator_wg@localhost`/`paylist_migrator_v2@localhost`
74, kedua `hash_match=1`, `identity_bin_count=7`, kandidat
31/27. Di klon basis legacy v2 ditambah tabel `router` BANGKA
1+2 khusus uji verify (`legacy-v2-verify-extra.sql`).

## 4) Definer least-privilege + rehearsal DDL utuh grant final

### Penurunan grant dari SQL final 74 trigger

Inventaris statement DDL final kedua billing: 31/27 `CREATE TABLE
IF NOT EXISTS`, 5/18 `ALTER TABLE` legacy, 4/6 seed `INSERT
IGNORE`, 1 tabel temporer assert + `INSERT..SELECT` assert,
74 `DROP TRIGGER IF EXISTS` + 74 `CREATE TRIGGER`, tanpa
`DEFINER=` eksplisit (pengeksekusi = definer), tanpa
UPDATE/DELETE data, DROP TABLE/COLUMN, FK baru, routine/view/
event, GRANT. Badan trigger: 66 trigger fence membaca
`paylist_writer_fence`, 8 immutable/append-only/identity
membandingkan OLD/NEW; tidak ada tulis tabel lain dari badan
trigger.

Grant final (`audit72-sql/audit72-grants-warganet.sql`
`55798a2d…`, `audit72-grants-v2new.sql` `ae86032a…`, template
jendela host/kata sandi diganti saat eksekusi, generator
`build-grants.py` menurunkan daftar subject/kolom dari DDL):

- **Fase DDL** (hanya jendela, satu DB target):
  `GRANT SELECT, INSERT, CREATE, ALTER, TRIGGER,
  CREATE TEMPORARY TABLES ON <db>.*` ke
  `paylist_migrator_wg`/`paylist_migrator_v2`@`<host-eksekusi>`
  (bukan `%`, bukan root). Tanpa `ALL`/`SUPER`/`GRANT OPTION`/
  `DROP`/`UPDATE`/`DELETE`/`INDEX`/hak DB lain.
- **Runtime definer** (sesudah revoke fase DDL):
  `SELECT (id, min_writer_version)` pada `paylist_writer_fence`
  + `TRIGGER` pada 21 tabel subject per billing + `SELECT` hanya
  kolom OLD/NEW yang dirujuk badan trigger per tabel (WG 5 tabel
  kolom di luar fence, v2New 6; daftar persis di berkas grants).

### Bukti ablasi — desain audit71 fence-saja terbukti kurang

Run antara yang **FAIL** dan menjadi dasar revisi (log
`logs/rehearsal-fence.log`, `logs/rehearsal-fence-trigger.log`,
hash kata sandi klon diredaksi):

1. Runtime fence-saja (`SELECT` fence): DML aplikasi sesudah
   revoke ditolak **errno 1142 TRIGGER command denied** untuk
   definer — aktivasi trigger menuntut definer memegang
   `TRIGGER` pada tabel subject.
2. Runtime fence+`TRIGGER` subject: DML yang menyentuh trigger
   OLD/NEW ditolak **errno 1143 SELECT command denied** kolom
   pertama yang dirujuk (mis. `account` callback, `merchant_id`
   registry, `status` payment) — definer juga menuntut `SELECT`
   kolom OLD/NEW dirujuk, persis peringatan review.
3. Runtime final fence+`TRIGGER`+`SELECT` kolom OLD/NEW: semua
   DML runtime PASS (§4 rehearsal), dan ablasi runtime akhir
   membuktikan tiap kelas perlu: cabut `SELECT` fence → INSERT
   deposit ditolak; cabut `TRIGGER` deposit → ditolak; cabut
   `SELECT (account)` callback → INSERT callback ditolak;
   pulihkan → sah lagi.
4. Ablasi fase DDL (DB segar per privilege, kedua versi): tanpa
   `SELECT` gagal assert seed, tanpa `INSERT` gagal seed, tanpa
   `CREATE` gagal tabel pertama, tanpa `ALTER` gagal ALTER
   legacy, tanpa `TRIGGER` gagal CREATE TRIGGER, tanpa
   `CREATE TEMPORARY TABLES` gagal tabel assert — keenamnya
   terbukti perlu. **`INDEX` terbukti tidak perlu**: DDL utuh
   lulus tanpanya kedua versi (indeks di dalam CREATE/ALTER
   tercakup), jadi `INDEX` dikeluarkan dari grant audit71.
   Negatif fase DDL PASS: migrator `DROP TABLE`/`UPDATE`/
   `DELETE`/CREATE DB lain/`GRANT`/`CREATE USER`/baca
   `mysql.user` semua ditolak (1142/1044/1227). Runtime migrator
   tidak bisa CREATE/baca kolom non-grant; baca kolom OLD/NEW
   ter-grant terbatas memang bisa (inheren desain definer,
   dicatat apa adanya).
5. Binlog: klon `log_bin=ON`, `log_bin_trust_function_creators=OFF`,
   format ROW, kedua versi — `CREATE TRIGGER` migrator tanpa
   SUPER ditolak **errno 1419**; root membuat trigger
   `DEFINER=migrator` lalu DML runtime grant final PASS. Produksi
   tercatat `log_bin=0` (audit68/69) sehingga default tanpa
   SUPER berlaku; preflight hari-H wajib membaca
   `@@log_bin`/trust/format (verify SQL menampilkannya) dan nilai
   binlog aktif+trust OFF = **STOP** keputusan owner terpisah
   (trust global / SUPER sementara / tunda), bukan tambah SUPER
   diam-diam.

### Rehearsal DDL utuh

Perintah: `bash /root/a72/run-rehearsal.sh fence+trigger+selectoldnew`
di laptopgrt2 (berkas disalin ke `/root/a72/`, hash dicek di log).
Klon sekuensial `mariadb:10.11.14` (digest image
`sha256:bc52d247…`) untuk WG dan `mariadb:10.5.28`
(`sha256:3fbc716e…`) untuk v2New, `--skip-networking`, tmpfs
datadir 256M, memori 512m, buffer pool 64M, dibersihkan sesudah.
Nomor versi persis target; suffix build distro image resmi beda
dari produksi (`ubu2204`/`ubu2004` vs `0ubuntu0.24.04.1`/
`0+deb11u1`) dinyatakan apa adanya. Basis klon: skema legacy
**sintetis minimal** (`legacy-wg.sql` `a3c866b8…`,
`legacy-v2.sql` `98dede7d…`) berisi hanya tabel/kolom legacy yang
disentuh DDL (ALTER + target trigger + kolom OLD/NEW/index +
918/919/920 sintetis) — **bukan dump/paritas skema produksi**;
rehearsal ini membuktikan berkas DDL utuh + grant + trigger +
runtime pada versi persis, bukan konflik data/skema produksi
spesifik (paritas produksi tetap gerbang preflight/backup-restore
drill jendela).

Hasil final (log `logs/rehearsal-final.log` `4f3c32a8…` sesudah
redaksi hash kata sandi klon): **WG 105 PASS / 0 FAIL, v2New
105 PASS / 0 FAIL**. Termasuk: DDL utuh **run1 + run2 idempoten**
sebagai migrator grant final (rc=0, ±0,4 dtk di klon sintetis
kecil — bukan estimasi durasi jendela), 74 trigger definer
migrator semua, tabel 39/35 (legacy sintetis + kandidat 31/27),
seed fence min=1 + alert enabled=0, 918/919/920 lestari, negatif
privilege, identity §2, ablasi §4, revoke runtime + `SHOW GRANTS`
tanpa ALL/SUPER/CREATE/ALTER/INSERT, DML runtime aplikasi
sesudah revoke (callback insert/bind/rebind-tolak/delete-tolak,
registry insert/update/immutable-tolak, generations
insert/update-tolak/delete-tolak, tombstone insert,
payment/proforma insert/PAID/snapshot immutable, log
logged→matched, pemasukan insert/update/delete, pelanggan,
deposit, saldo_history), fence klon min=2 (writer lama ditolak
payment/proforma/callback/log matched, writer berversi sah, log
logged sah, turun fence tanpa versi ditolak, pulih min=1
berversi), ablasi runtime, 918/919/920 + fence min=1 akhir.
Idempotensi terbatas pada keadaan checkpoint awal: rerun sesudah
bootstrap/seed deny berubah tetap berhenti di assert fail-closed
sesuai desain DDL, tidak dilonggarkan.

## 5) Staging — trigger diperbarui, harness batas PASS

Apply mekanis dari blok trigger DDL final
(`gen-apply-staging.py` → `apply-a72-wg.php` `3cf3a2b4…`,
`apply-a72-dev2.php` `903a52e0…`): cek baris lama melanggar
validasi ketat = **0** kedua staging sebelum mutasi, backup
definisi lama (SHOW CREATE + semua trigger tabel callback) di
luar webroot mode 600 sebelum DROP/CREATE 2 trigger, tanpa
mengubah berkas aplikasi staging apa pun.

- WG laptopgrt2 container `warganet-staging`, DB
  `warganet_staging` 11.8.9, 2026-12-16 07:51:58 WIB: rows
  205→205, 918/919/920=3 awal–akhir, fence min=1, hash badan
  sebelum `7474770d…`/`16e4f75a…`, sesudah staging
  `c7b76b00…`/`100a7aaf…` (§1 normalisasi), backup
  `/root/a72/a72-backup-wg-20261216-075158.sql` 6.656 B
  SHA256 `b307aba83698a28130f4b225dcf04f4b452fecedc5310fa23c6548f10a0d79ef`
  mode 600. Log `logs/staging-wg.log` `16dccb84…` (percobaan
  pertama ke container salah `paylist-staging` gagal fatal
  sebelum mutasi apa pun, dicatat di riwayat kerja; apply sah
  hanya di `warganet-staging`).
- deV2 stbjkt container `deV2`, DB `deV2` 11.4.14,
  2026-12-16 07:53:24 WIB: rows 340→340, 918/919/920=3,
  fence min=1, hash sebelum/sesudah sama pola WG, backup
  `/root/a72/a72-backup-dev2-20261216-075324.sql` 6.653 B
  SHA256 `cc091ca7e20c3092010359e6782f0001d908e6f0412557f75bc40a033012ff3f`
  mode 600. Log `logs/staging-dev2.log` `5a53412b…`.
- Harness batas staging `harness-a72-staging.php` (`fb5f4adf…`,
  transaksi rollback penuh): **20 PASS / 0 FAIL** tiap staging
  (918 awal/akhir, fence min=1, pola anchor, insert sah
  NULL/UUID, tolak trailing LF 7 field + leading/mid LF auth,
  bind LF tolak, bind UUID sah, rebind LF tolak, rollback baris
  utuh). Log WG `logs/staging-wg-harness.log` `5e149781…`,
  deV2 di `logs/staging-dev2.log`.

File staging yang diubah: hanya definisi 2 trigger DB staging
(`trg_a71_cb_identity_ins`, `trg_a58_cb_upd`) kedua billing.
Tidak ada berkas aplikasi, config, cron, atau data staging yang
diubah; fixture harness rollback penuh.

## 6) Matriks status worker A

| Butir review 7754730891 | Status | Bukti / sisa |
|---|---|---|
| ASCII full-string ketat termasuk trailing newline | **PASS** klon + staging | probe bug lama lolos LF kedua versi; `\\A..\\z` tolak LF/CR/tab/VT/FF/non-ASCII, 39 cek/billing klon, 20/0 staging |
| Kontrak ID provider aktual + binding awal sah, tanpa klaim DB autentikasi provider | **PASS** dinyatakan | midtrans/order_id/merchant G/UUID; DB bentuk+immutable saja, autentikasi signature+Status API aplikasi |
| Uji batas identity terdampak saja MariaDB persis kedua billing | **PASS** | 10.11.14 + 10.5.28, suffix distro beda dinyatakan |
| Perbaiki trigger/DDL + hash revisi | **PASS** berkas + staging | WG `f3556454…`, v2New `142007f6…`, 74 trigger; review independen hash baru **BELUM** |
| Verify SQL 74 trigger + hash persis | **PASS** klon | verify WG `002ed6d0…`, v2New `39a8f325…`, exit 0 kedua klon, hash badan cocok |
| Definer grant diturunkan SQL final, minimum terbukti, tanpa ALL/SUPER/root | **PASS** klon | fase DDL 6 privilege ablasi perlu, INDEX tidak perlu; runtime fence+TRIGGER subject+SELECT OLD/NEW, fence-saja FAIL terbukti |
| Rehearsal DML runtime sesudah revoke | **PASS** klon | DML representatif semua kelas trigger + fence min=2 + ablasi runtime, 105/0 tiap billing |
| Rehearsal DDL utuh grant final klon exact-version 2x/idempoten | **PASS** batas dinyatakan | run1+run2 rc=0 kedua versi; basis legacy sintetis, bukan paritas/dump produksi |
| Binlog definer | **PASS** temuan | log_bin=0 default tanpa SUPER; binlog ON trust OFF = 1419 STOP keputusan owner |
| Regresi kanonis 639/503, suite mt, bootstrap/registrasi/D35 | **NOT RUN** worker A | di luar scope worker ini; tidak diklaim |
| Eksekusi produksi/merge/pilot/capture/rilis | **Tidak dilakukan / BLOCKED** | HOLD preflight, bukan RELEASE APPROVED |

Residual gerbang sebelum jendela (worker A): review independen
hash DDL/verify/grants audit72; preflight hari-H termasuk
paritas skema produksi vs DDL, backup+restore drill, `log_bin`
persis, host eksekusi akun migrator persis, user aplikasi bukan
root; jadwal jendela konfirmasi owner. Produksi tidak
dieksekusi, 918/919/920 lestari, min=1, containment/checkout/
B14/CAPTURE/Tripay/D19/D35 tidak diubah pekerjaan ini.
**HOLD tetap — bukan RELEASE APPROVED.**
