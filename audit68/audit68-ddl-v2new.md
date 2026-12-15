# Audit68 B — DDL konsolidasi aditif v2New + rehearsal terisolasi MariaDB 10.5.28: PASS; produksi TIDAK dimutasi; dua blocker port dinyatakan (merchant mapping kosong, kesegaran deny 24 jam)

**Tanggal:** 15 Desember 2026, ±21:32–21:52 WIB. **Pekerja B (v2New saja).**
Acuan: `audit67-migrasi.md` §2–§4, `audit67.md`, review independen
7738279514, keputusan owner 7738333740 butir 1–3 dan 6. **Produksi
v2New tidak dimutasi**: akhir pekerjaan produksi tetap 41 tabel, 0
trigger, proforma PAID 262 / UNPAID 8, pemasukan 308, log
918/919/920 `logged`, `amount=NULL`, `applied_at=NULL`, smoke root
302 / notify GET 405, container `v2New` Up. Satu baris log `logged`
baru muncul selama pekerjaan (6.080 → 6.081) dari lalu lintas hidup,
bukan dari pekerjaan ini. Tanpa fixture/replay/kirim live/charge ke
produksi atau staging; deV2 hanya dibaca `SHOW CREATE`/metadata/
korpus pola. B14 dan CAPTURE_TO_ROOM_READY tetap false, Tripay
DEFERRED, D19 owner, containment B produksi tetap berlaku, checkout
Midtrans tetap OFF.

**Hasil ringkas:** satu berkas DDL konsolidasi
`audit68-work/audit68-ddl-v2new.sql` (53.063 byte, SHA256
`1569ab4c85b7e2335e8b8f1b266f864d5fd0217b01f796628bb2d39e7eecfe17`)
berisi persis 27 tabel kandidat, kolom/indeks §2.2, seed minimum
aman, dan 73 trigger dari `SHOW CREATE` deV2, dengan pemetaan
collation terbukti untuk alfabet kunci kontrak + targeted exact
`utf8mb4_bin` pada dua kolom identitas bebas. Rehearsal klon
tersanitasi dari dump produksi pada instance MariaDB **10.5.28
persis** terisolasi di stbjkt: restore drill PASS, DDL dijalankan
**dua kali** PASS (run1 ±8,9 dtk per seksi, run2 7,2 dtk), paritas
skema 30/30 tabel dan badan trigger 73/73, tulis legacy kode lama
PASS, harness kandidat 18 PASS / 0 FAIL termasuk ledger kosong
tidak me-retarget event lama, smoke kode lama PASS. **Ini bukan
izin eksekusi**: migrasi produksi v2New tetap sesudah Warganet
terverifikasi, jendela + backup/restore drill hari eksekusi, dan
dua blocker port di §6 diselesaikan/diterima tertulis.

Berkas kerja: `audit68-work/audit68-ddl-v2new.sql` (DDL),
`audit68-work/audit68-verify.sql` (verifikasi read-only),
`audit68-work/audit68-rollback-triggers-legacy.sql` (drop sempit 26
trigger legacy, hanya atas izin owner saat kejadian),
`audit68-work/build_ddl.py` (generator deterministik dari ekstrak
deV2), `audit68-work/parity_check.py`, log rehearsal
`audit68-work/rehearsal-*.log`, probe collation/korpus
`audit68-work/collation-*.txt`, `audit68-work/corpus*.txt`.

## 1) DDL persis rencana §2–§4

Sumber: `mariadb-dump --no-data` deV2 (11.4.14) untuk 27 tabel
kandidat + `proforma`/`qris_notif_log`/`pemasukan` + tabel legacy
ber-trigger, dan `information_schema.TRIGGERS` deV2 (73 trigger,
definer staging `dev2_stg@%`, sql_mode sama dengan produksi).
Diff kolom deV2 vs produksi diverifikasi ulang dan **persis**
audit67-migrasi §2.2, tanpa selisih lain:

- `proforma` +9 kolom (snapshot merchant/retention, `expired_at`,
  `code_retired_at`; `merchant_id_snapshot`/`merchant_snapshot_source`/
  `retention_snapshot_source` ascii_bin) + `idx_a40_proforma_idtrx`.
  Posisi kolom mengikuti urutan deV2 (`AFTER`).
- `qris_notif_log` +5 kolom (`spent_of_log_id` bigint **unsigned**,
  `rematch_count` NOT NULL DEFAULT 0, `last_rematch_at` **datetime**,
  `rematched_by`, `receipt_ref`) + `idx_receipt_ref`.
- `pemasukan` + `idx_a40_ledger_manual (metode, tanggal_pembayaran,
  id_pelanggan)` + `idx_a40_pemasukan_idtrx`.
- 27 tabel §3.2 persis daftarnya (11 `paylist_*` + 16 `qris_*`),
  termasuk CHECK `json_valid(payload)` di `qris_effect_outbox`
  (terbukti diterima 10.5.28), tanpa FK baru, tanpa tabel uji
  staging (`c2_*`, `tokenwa`, dsb. tidak ikut).
- 73 trigger persis nama/tabel/timing/event/badan deV2: 47 di tabel
  kandidat, 26 di tabel legacy (`deposit` 3, `payment` 3,
  `pelanggan` 2, `pemasukan` 3, `proforma` 6, `qris_notif_log` 3,
  `saldo_history` 3, `saldo_mitra` 3). Urutan di berkas: kandidat
  dulu, legacy terakhir; `DROP TRIGGER IF EXISTS` + `CREATE
  TRIGGER` di bawah fence jendela. Definer tidak ditulis eksplisit:
  definer = user eksekusi (rehearsal `root@localhost`); user
  eksekusi produksi wajib diputuskan sebelum jendela (§6) karena
  badan fence membaca `paylist_writer_fence` atas hak definer.
  `@@log_bin=0` di produksi dan rehearsal, jadi tidak ada syarat
  SUPER binlog untuk `CREATE TRIGGER`.

Transformasi satu-satunya dari `SHOW CREATE` deV2, semuanya
tercatat di kepala berkas SQL: `CREATE TABLE IF NOT EXISTS`, buang
`AUTO_INCREMENT=<n>` staging, pemetaan collation §2, targeted
exact §2. Idempoten: `ADD COLUMN/INDEX IF NOT EXISTS`, seed
`INSERT IGNORE`, trigger drop+create.

## 2) Collation: bukti kesetaraan kunci + targeted exact

Keadaan: 18/27 tabel kandidat deV2 ber-`utf8mb4_uca1400_ai_ci`;
produksi 10.5.28 punya **0** collation uca1400. DDL memetakan
`utf8mb4_uca1400_ai_ci` → `utf8mb4_general_ci` (collation produksi
sekarang). Sembilan tabel lain sudah `utf8mb4_general_ci` di deV2
dan tidak berubah; kolom `ascii_bin`/`utf8mb4_bin` yang sudah ada
(merchant_id, alias_hash, name_hash, tenant_key, nama merchant,
payload) disalin persis.

**Probe pasangan** di deV2 (kedua collation tersedia di 11.4),
hasil persis di `collation-probe-dev2.txt`:

| Pasangan | uca1400_ai_ci | general_ci | Sama? |
|---|---|---|---|
| case `AB`/`ab`, hex `a1b2c3`/`A1B2C3`, UUID case | 1 | 1 | ya |
| aksen `café`/`cafe`, `ü`/`u`, `ñ`/`n`, `ç`/`c`, latin-1 à–å/è–ë | 1 | 1 | ya |
| trailing space `abc `/`abc` | 1 | 1 | ya (PAD SPACE keduanya; `utf8mb4_bin` juga 1) |
| `ß`/`ss` | 1 | 0 | **tidak** |
| `ß`/`s`, `ı`/`i` | 0 | 1 | **tidak** |
| é terurai (e+U+0301)/é, `ﬀ`/`ff`, `œ`/`oe`, `æ`/`ae`, `ø`/`o`, `đ`/`d`, `ł`/`l`, fullwidth `Ａ`/`A`, `Å`/`Å`, `K`/`K`, NBSP/spasi, ZWSP | 1 | 0 | **tidak** |
| `İ`/`i`, `ς`/`σ`, `µ`/`μ` | 1 | 1 | ya |

**Matriks ASCII lengkap:** seluruh 9.025 pasangan karakter
printable ASCII (32–126) dibandingkan di kedua collation:
**0 mismatch**. Untuk alfabet ASCII, kedua collation hanya melipat
case A–Z dan selebihnya identitas.

**Korpus kunci aktual deV2** (pola saja, tanpa nilai dicetak):
`provider_ref_hash` 340/340 sha256 hex kecil 64; `event_key` 73/73
hex 64; `claim_key` 60/60 hex 64; `alias_hash`/`name_hash` hex 64
(sudah ascii_bin); `merchant_id` 49× `mid_<32hex>` + 1 sentinel;
`receipt_ref` 4/4 `shopee:<digit>`; `evidence_key` 6/6
`shopee:<digit>`/`[a-z0-9]+`; `digits` digit; account/provider/kind
konstanta kode huruf kecil (`qris-pool`, `midtrans`, `tripay`,
`netter-shopeepay`, `effect`); `authoritative_txn_id` 231 baris
ASCII `[A-Za-z0-9_-]+` panjang 15–27 dengan huruf besar;
`provider_ref` pola sama. Distinct korpus di bawah uca1400,
general_ci, dan bin identik (340/340/340, 231/231/231, 73/73/73).
Kode pembangkit menguatkan alfabetnya: semua `*_hash`/`event_key`/
`claim_key`/`operation_key_hash` = `hash('sha256', …)` hex kecil;
`receipt_ref` = `shopee:` + digit; `evidence_key` ternormalisasi
`[a-z0-9]+`; merchant_id `mid_` + hex / `__default__` dengan regex
ketat di kode.

**Kesimpulan + targeted exact:** untuk setiap kolom unik yang
alfabet kontraknya ASCII/hex/digit/konstanta, pemetaan ke
general_ci **terbukti setara** (matriks ASCII 0 mismatch + korpus).
Dua kolom unik beridentitas bebas yang bisa memuat non-ASCII dan
kontraknya persis — `qris_callback_allocations.authoritative_txn_id`
(kode membandingkan `!==` persis) dan `qris_effect_outbox.target`
(telepon/email persis, kunci dedupe kode memakai md5 persis) —
diubah targeted ke `utf8mb4_bin`. Ini lebih ketat dari staging
(varian case/aksen kini berbeda, bukan tertelan dedupe); residual
yang tetap: trailing space masih pad-equal di bin MariaDB.
Kolom hash/account/provider sengaja tetap general_ci seperti
staging (varian case tertahan fail-closed, bukan klaim kedua).
Mismatch eksotik di luar alfabet kontrak (ß, ligatur, fullwidth,
aksen terurai pada kolom non-unik seperti nama/router) diterima
sebagai perbedaan tampilan/perbandingan non-kunci; nama merchant
sendiri sudah `utf8mb4_bin` di staging dan tetap bin.

Uji temp table di rehearsal 10.5.28 menguatkan: general_ci
`café`=`cafe`, bin menyimpan 6/6 varian case/aksen/ß persis,
`ß`≠`ss` dan é terurai≠é di general_ci.

## 3) Seed minimum aman (tanpa fixture)

| Tabel | Seed | Alasan |
|---|---|---|
| `paylist_writer_fence` | id=1, `min_writer_version=1`, `fence_epoch=1` | fence inert; menaikkan ke 2 tetap keputusan terpisah deferred |
| `qris_alert_config` | id=1, `wa_number=''`, `enabled=0` | alert mati; nomor owner belum diberikan, jangan salin staging (`enabled=1` di deV2) |
| `paylist_retention_config` (+history) | hanya `__default__` 30 hari v1 | baris merchant fixture staging tidak disalin |
| `paylist_legacy_deny_meta` + `sync_log` | generasi 1, total 0, digest sha256(''), `source_epoch=1`, `synced_at=NOW()` | himpunan kosong terdefinisi; tanpa baris ini alokator/guard melempar fail-closed. Lihat blocker kesegaran §6 |
| 22 tabel kandidat lain | **kosong** | merchant/evidence/deny_total/tombstone_total/claims/generations/callback/effect/alert outbox/heartbeat/manual/mikrotik tanpa backfill, tanpa fixture |

Seed `INSERT IGNORE`: menjalankan ulang tidak menimpa baris yang
sudah ada; `audit68-verify.sql` wajib dijalankan sesudahnya untuk
assert nilai (seed lama bernilai beda = berhenti, bukan ditimpa).

## 4) Rehearsal terisolasi dua kali (MariaDB 10.5.28 persis)

Lokasi: stbjkt, direktori baru
`/usr/local/app/v2New-backups/audit68-20261215/` (700, berkas 600).
Instance `mariadbd` kedua dari biner host yang sama persis dengan
produksi (`10.5.28-MariaDB-0+deb11u1`), datadir/socket sendiri,
bind `127.0.0.1:3308`, buffer pool 64M, nice. Dump tidak keluar
host.

- **Disk:** bebas awal 3.203.219.456 byte (±3,0 GiB, 79%); sesudah
  dump+instance 3.058.028.544; sesudah restore 2.849.792.000;
  akhir 2.858.770.432 byte (2,7G, 82%). Direktori audit68 total
  340M (dump 15,7M + datadir klon). Cukup untuk dump + satu klon,
  tidak untuk klon berulang yang ditinggalkan.
- **Backup:** `mariadb-dump --single-transaction --routines
  --triggers --events` DB `v2`: 26 dtk, 15.703.819 byte gzip,
  SHA256 `b498d182e673ccf17a0e1e2c79b5d4a8e1d1cf3c04a85e10fc4c66c297361327`,
  `gzip -t` PASS. Snapshot awal: proforma PAID 262/UNPAID 8, log
  logged 6.080/matched 20, pemasukan 308, 918/919/920 lestari.
- **Restore drill:** restore ke instance terisolasi 296 dtk
  (SD lambat, load host sempat 7,1 — angka ini batas atas, bukan
  estimasi jendela), 41 tabel, 0 trigger, hitungan persis snapshot,
  918/919/920 persis. Lalu sanitasi identifier langsung di klon
  (nama/username/email/no_hp/password/alamat pelanggan, users,
  mitra, nama proforma/pemasukan; struktur finansial dipertahankan).
- **DDL run1 per seksi:** create 27 tabel 1.591 ms, ALTER 18
  pernyataan 5.018 ms, seed 72 ms, 73 trigger 2.262 ms; total
  ±8,9 dtk, 0 error. **Run2 berkas utuh:** 7.218 ms, 0 error,
  keadaan akhir identik (27 tabel, 73 trigger, 0 tabel uca1400,
  proforma 26 kolom, log 20 kolom, seed persis, 918/919/920
  lestari). Idempoten terbukti dua kali di versi persis.
- **Paritas deterministik:** dump skema rehearsal vs deV2
  ternormalisasi hanya pemetaan §2: **30/30 tabel PASS** (urutan
  kolom, definisi, indeks, engine/collation). Badan trigger:
  **73/73 PASS** (nama/tabel/timing/event/sql_mode/hash badan
  identik; beda hanya definer dan collation_connection
  uca1400→general_ci sesuai pemetaan).
- **Kunci ALTER:** di tabel salinan klon, `ADD COLUMN … LOCK=NONE`
  68 ms dan `ADD INDEX … LOCK=NONE` 81 ms tanpa penahan; tetapi
  ALTER di bawah transaksi terbuka yang membaca tabel tetap
  menunggu metadata lock (timeout 2 dtk terbukti, error 1205).
  Artinya fase DB tetap butuh jendela fence sepi, bukan nol kunci.
  Berkas DDL sengaja tanpa klausa `ALGORITHM/LOCK` agar tidak
  gagal di tabel yang menolaknya; durasi ALTER terukur di atas.
- **Kode lama di atas skema+trigger baru:** tulis legacy sebagai
  user app klon dalam transaksi rollback — insert pemasukan,
  deposit, saldo_history, saldo_mitra, payment, log `logged`,
  update pelanggan/proforma, delete deposit — semua PASS, rollback
  bersih. Smoke kode lama v2New asli (html read-only, env menunjuk
  klon, PHP 8.4.27 container): `/` 302, `/bayarQR/notify.php` GET
  405, `/login.php` 200. Trigger append-only aktif: UPDATE/DELETE
  `qris_allocation_generations` ditolak (rc=1 keduanya).
- **Kandidat di klon** (html deV2 read-only, `PAYLIST_CONTAINMENT_B=1`,
  Midtrans production + checkout OFF): harness 18 PASS / 0 FAIL
  pada run kedua (run pertama 16/2 karena dua asersi harness saya
  salah — kode unik sah 150 dengan mod nominal 200, dan rematch
  log spent ditolak jalur spent sebelum containment; keduanya
  diperbaiki dan dicatat, bukan disembunyikan). Terbukti: deny
  kosong sah, retention default 30/v1, resolve merchant tak dikenal
  null (registry kosong), alert mati, fence min=1, ledger klaim
  kosong, alokasi kode router-kosong lahir (kode 151, nominal mod
  201) + generasi tercatat, **event lama matched (log 5918) yang
  di-repost dengan sidik/notif_time persis ke proforma baru
  nominal sama TIDAK retarget** (proforma tetap UNPAID, log
  ditahan spent, pemasukan/effect/alert tidak bertambah),
  `duplicate_rematch` dedupe lama tanpa kredit kedua, containment
  B mengarantina rematch log segar, 918/919/920 lestari di klon.
  Baris sintetis audit68 tertinggal hanya di klon (pelanggan/
  proforma/log/generasi append-only), pemasukan klon tetap 308,
  effect/alert outbox klon tetap 0 — tidak ada kirim live.
- Instance rehearsal **dihentikan** sesudah uji (proses hilang
  terverifikasi). Klon + dump **tidak dihapus**: penghapusan hanya
  atas izin per item owner (§6).

## 5) Matriks PASS / FAIL / NOT RUN

| Butir | Status | Bukti |
|---|---|---|
| DDL satu berkas persis §2–§4 (27 tabel, kolom/indeks, 73 trigger) | **PASS** | §1, hash berkas, paritas 30/30 + trigger 73/73 |
| Pemetaan collation untuk alfabet kunci kontrak + korpus aktual | **PASS** | matriks ASCII 9.025 pasangan 0 mismatch, korpus distinct identik |
| Kesetaraan collation blanket untuk non-ASCII eksotik | **FAIL** (dimitigasi) | ß/ligatur/fullwidth/aksen terurai beda; targeted bin pada 2 kolom identitas bebas, sisanya di luar alfabet kunci |
| Seed minimum aman kosong/fail-closed, alert mati, min=1, tanpa fixture | **PASS** | §3, verify dua kali |
| Rehearsal dua kali MariaDB 10.5.28 persis, idempoten | **PASS** | run1 ±8,9 dtk, run2 7,2 dtk, 0 error |
| Backup + restore drill, dump tidak keluar host | **PASS** | dump 26 dtk/15,7M hash tercatat, restore 296 dtk hitungan persis |
| Kode lama di skema baru (tulis legacy + smoke) | **PASS** | rollback writes PASS, smoke 302/405/200 |
| Kandidat di klon + ledger kosong tidak retarget event lama | **PASS** | harness 18/0, repost log 5918 ditahan spent tanpa kredit |
| Durasi/kunci terukur | **PASS** | ALTER section 5,0 dtk di klon SD; metadata lock di bawah transaksi terbuka terbukti menunggu |
| Disk stbjkt | **PASS dengan catatan** | bebas 3,20G → 2,86G byte; klon+dump 340M tertinggal menunggu izin hapus |
| 918/919/920 lestari produksi + klon | **PASS** | awal/akhir identik |
| Alokasi invoice router-bernama dengan registry kosong | **FAIL — blocker port** | resolve null → alokasi gagal fail-closed; pelanggan produksi 26/26 router terisi (1 nama router) |
| Deny kosong sesudah 24 jam tanpa sync produksi | **FAIL — blocker port** | `age_s>86400` ditolak alokator/guard; mekanisme sync produksi belum ada (deny-list DEFERRED) |
| Eksekusi migrasi produksi v2New | **NOT RUN** | menunggu Warganet terverifikasi + jendela + izin eksekusi |
| Port kode kandidat, fixture APK→deV2, regresi penuh di klon, cronetter penuh, UI browser | **NOT RUN** | di luar tugas B; regresi deV2 502/1 pekerja lain |
| Penghapusan klon/dump rehearsal | **NOT RUN** | menunggu izin hapus per item owner |

## 6) Keputusan/syarat sebelum eksekusi v2New

1. **Merchant mapping:** registry/alias kosong membuat alokasi
   kode invoice ber-router gagal fail-closed (semua pelanggan
   produksi punya router). Sebelum port kode, owner membuat
   merchant dari nama router produksi lewat jalur
   `qris_d36_create_merchant` (atau daftar owner), atau menerima
   tertulis alokasi mati. Seed DDL sengaja tidak mengarang
   merchant_id.
2. **Deny sync:** seed deny kosong hanya segar 24 jam. Mekanisme
   sync deny produksi (atau keputusan tertulis menerima alokasi
   fail-closed sesudah 24 jam) wajib ada sebelum port; DDL saja
   boleh mendahului karena kode lama tidak membaca tabel ini.
3. **User eksekusi/definer trigger** diputuskan sebelum jendela
   (root socket vs user app `v2`); rehearsal membuktikan
   root@localhost bekerja, termasuk tulis app di bawah trigger
   ber-definer root.
4. **Klon/dump rehearsal** di
   `stbjkt:/usr/local/app/v2New-backups/audit68-20261215/` (340M,
   instance mati): minta izin hapus per item sesudah review, atau
   retensi tertulis. Disk bebas kini 2,86G byte (82%).
5. Urutan tetap **Warganet dulu, v2New sesudah terverifikasi**;
   jendela v2New memakai backup + restore drill hari itu juga,
   verifikasi `audit68-verify.sql` + paritas sesudah DDL, titik
   pisah DB/kode sesuai audit67-migrasi §5.2 butir 8. Estimasi
   fase DB dari rehearsal: DDL ±9 dtk di klon SD yang sedang
   terbebani; jendela tetap mengikuti rencana (90 menit) untuk
   snapshot/backup/verifikasi/keputusan, bukan karena DDL-nya.

Mohon **re-audit independen** atas berkas SQL persis (hash di
atas), pemetaan/targeted collation §2, seed §3, bukti rehearsal
§4, dan dua blocker §6 — tanpa menghidupkan backlog pasca-MVP
sebagai prasyarat.
