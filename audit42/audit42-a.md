# Audit42-A — Jawaban audit ChatGPT PR #8 7652400232 bagian A (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT PR #8
7652400232 (PARTIAL / RELEASE HOLD, head `0cbe5dc7`), bukti
sebelumnya `audit41.md`. **Lingkup bagian A:** P0 karantina
warganet per-event, P1 operation key (warganet + scope akun
deV2), P1 lock kode NULL lintas nominal. STAGING saja: warganet
laptopgrt2 container `warganet-staging` :3110, deV2 stbjkt
container `deV2` :4600. Tanpa produksi, merge, pilot, capture,
replay antrean lama, kirim WA/email live. Log 918/919/920 tetap
`logged` 3/3 di kedua billing (hash state
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
awal dan akhir). Klaim nonfixture tidak berubah (assert hash:
warganet spent 61 klaim crc `115932722886` + klaim lama
`paylist_legacy_ambiguity` 0 baris; deV2 klaim
`6794358ca64ac3547fa0aeeb7228587080e55046c8c008f0bd171885e5701dee:73`).
Status tetap **PARTIAL / RELEASE HOLD**; berkas ini bukan GO.
D17/response-loss Android NOT RUN, D19 owner-handled.

Bahan kerja + log mentah (termasuk run gagal):
`audit42-a-work/` (patch, harness, runner, drive, deploy,
migrasi, `logs/`).

## Hasil

| Drive | Hasil |
|---|---|
| Warganet terarah Audit42-A (setup/karantina/operation/lock-NULL/cleanup) | **43 PASS, 0 FAIL** (4+16+8+8+7) |
| deV2 terarah scope akun operation (setup/operation/cleanup) | **11 PASS, 0 FAIL** (1+6+4) |
| Migrasi warganet (tabel karantina + hash operasi) + rerun idempotent | OK 2x, skema terverifikasi |
| Regresi audit39-p0 warganet (deadlock/race) | **16 PASS, 0 FAIL** |

Run gagal dipertahankan: `logs/drive-wg-run1.log` (bug closure
harness Q2 + smoke 302), `logs/drive-wg-run2.log` (fresh-read
FOR UPDATE di REPEATABLE-READ melempar errno 1020 atas baris
manual yang baru commit — akar perbaikan READ COMMITTED di
bawah), drive deV2 pertama (harness mengasumsikan kolom `idtrx`
di `qris_spent_claims` deV2 yang tidak ada; diperbaiki, rerun
bersih di `logs/drive-dev2-final.log`).

## 1) P0 karantina warganet per-event+ledger

Semantik Audit41 yang ditolak auditor dicabut: klaim per baris
ledger yang sekali `released` tidak pernah menahan lagi, dan
release UPDATE menandai semua karantina pelanggan+dasar
released. Sekarang, selaras deV2 per-log:

- Klaim durable baru `paylist_legacy_quarantine_claims`, PK
  `(account, log_id, legacy_pemasukan_id)` — satu baris per
  event masuk (log) x baris ledger manual historis yang cocok,
  hash idtrx saja, status `quarantined`/`released`, kolom
  `payment_id` + `evidence_key_hash` saat dilepas. Tabel lama
  `paylist_legacy_ambiguity` tidak diubah/dihapus (klaim asli
  terjaga) tetapi tidak lagi dibaca untuk keputusan tahan/lepas;
  grep live: tidak ada `UPDATE paylist_legacy_ambiguity`.
- Keputusan tahan selalu diturunkan segar dari ledger manual
  (`paylist_manual_ledger_hold`), tidak pernah dari status
  klaim: klaim released log lain, atau log sama untuk invoice
  lain, tidak membersihkan ambiguitas event ini. Matcher
  kandidat tunggal dan ambigu >1 kandidat sama-sama menanam
  klaim per-log dan menahan sebelum settlement; pelepasan
  operator hanya melewati karantina bila terikat payment
  kandidat persis + nominal sama + belum terkonsumsi.
- Pelepasan hanya di transaksi settlement apply
  (`paylist_legacy_quarantine_release`): klaim log itu saja
  ditandai released terikat `payment_id` + hash bukti persis
  ikatan pelepasan yang dikonsumsi atomik klaim spent di
  transaksi yang sama; rollback settlement membatalkan
  pelepasan. `paylist_manual_release`/`resolve` tidak lagi
  meng-UPDATE karantina global.
- Scope konservatif eksplisit, permanen tanpa jendela umur:
  `nominal-manual-persis`, `nominal-harapan-payment-manual`
  (ter-join berkode, harapan == nominal event),
  `pelanggan+dasar-kode-null` (ter-join kode NULL),
  `pelanggan+dasar-tanpa-join`. Cabang pelanggan+dasar kini
  dibatasi NULL/unjoined sesuai laporan audit41: baris ter-join
  berkode dengan nominal harapan berbeda tidak menahan.
  Pengukuran historis staging warganet (fixture dikecualikan):
  ledger manual 19 baris, semuanya >7 hari tanpa join;
  ter-join berkode 0 baris segala umur, ter-join kode-NULL 0 —
  paparan false hold baris berkode dikenal di staging ini
  **0 baris**; perilaku dibuktikan fixture (berkode harapan
  berbeda lunas tanpa klaim karantina; harapan sama persis
  karantina `nominal-harapan-payment-manual`).

Teruji (16/0): tiga event berurutan pelanggan+dasar sama,
nominal/log berbeda — lepas event pertama berbukti, event
kedua+ketiga tetap karantina tanpa bukti independen, lepas
kedua, ketiga tetap tertahan, bukti kedua dipakai ulang
ditolak, bukti baru ketiga lunas tepat sekali, klaim tiap log
released terikat invoice+hash bukti masing-masing. Tiga baris
ledger historis (tanpa-join + kode-NULL + tanpa-join) menanam
3 klaim per event; baris klaim lama `released` global untuk
salah satu ledger diabaikan dan tetap utuh tidak berubah;
event berikut menanam 3 klaim baru tertahan. Apply langsung
melewati matcher tertahan + klaim durable sesudah rollback,
lalu lepas berbukti lunas. Ambigu dua kandidat dikarantina
per-log nol settlement, force-match kandidat sah persis lunas
dan klaim released terikat invoice itu. Release konkuren vs
match baru: pertama lunas tepat sekali, event baru tetap
tertahan dengan klaim quarantined.

Harga fail-closed yang disadari tetap: pembayaran berulang sah
pelanggan+dasar sama sesudah riwayat manual kode-NULL/tanpa
join butuh bukti independen baru per pembayaran — itu tuntutan
audit, bukan dedupe permanen pelanggan+dasar.

## 2) P1 operation key: hash + binding immutable

Warganet `finance/manual_in.php`: kunci operasi disimpan
sebagai hash SHA-256 saja. Migrasi staging menambah
`operation_key_hash`, backfill `SHA2(operation_key,256)`, cek
duplikat hash lintas akun (0), PK menjadi `operation_key_hash`
saja, lalu DROP kolom `operation_key` mentah; rerun idempotent
terverifikasi (engine InnoDB, PK, kolom). Kunci mentah juga
tidak ditulis ke `result_json` (respons HTTP tetap memuatnya
untuk klien). Lookup hash saja (bukan account+hash) lalu
binding immutable `(account, aktor, payment, id_pelanggan
tersimpan)` ditegakkan di lookup awal, lookup terkunci dalam
transaksi, dan UPDATE hasil (`WHERE operation_key_hash=? AND
account=?`). Teruji (8/0): settle + replay sah; replay sesudah
invoice dialihkan ke pelanggan lain (reassignment) 409 bukan
hasil lama; bound reassignment sebelum settle 409 invoice dan
binding utuh, pelanggan asal kembali lalu settle invoice
terikat; bound akun lain 409 tanpa binding kedua; settled
akun lain replay 409 bukan sukses lama; kunci sama invoice
lain 409.

deV2 `finance/in.php`: scope akun ditegakkan di semua titik —
lookup awal, lookup double-submit konkuren, lookup terkunci
settlement, penolakan (`a41_manual_reject` verifikasi akun +
UPDATE `WHERE hash AND account`), dan UPDATE settled
(`WHERE hash AND account`). Teruji (6/0): settle+replay sah
akun `qris-pool`; bound akun lain 409; settled akun lain
replay 409 bukan sukses lama; rejected akun lain 409;
bound invoice reassignment 409; invoice target selalu utuh
pada penolakan.

## 3) P1 lock kode NULL lintas nominal berbeda

Masalahnya: manual kode NULL mengunci nominal dasar, auto
mengunci nominal harapan — kunci nominal tidak menyerikan
keduanya. Penyerinya kunci bersama pelanggan (lalu invoice),
urutan nominal → operasi/pelanggan → invoice di kedua jalur,
ditambah baca segar sesudah kunci pelanggan dipegang:

- Apply auto: sesudah kunci pelanggan+invoice,
  `paylist_legacy_fresh_hold` membaca ledger pelanggan+dasar
  dengan locking read dan mengklasifikasi NULL/unjoined.
  Transaksi apply (dan manual) berjalan READ COMMITTED
  ter-scope satu transaksi: run gagal membuktikan snapshot
  REPEATABLE-READ membuat fresh-read itu melempar errno 1020
  atas baris manual yang commit selagi apply menunggu kunci
  pelanggan (retry yang menyelamatkan, attempts=2); dengan
  READ COMMITTED baris itu terlihat langsung (attempts=1,
  catatan `baca segar sesudah kunci pelanggan`). Serialisasi
  tetap kunci nominal → pelanggan → invoice.
- Manual kode NULL: sesudah kunci pelanggan+invoice, pindai
  klaim spent pelanggan+dasar dalam rentang nominal harapan
  <600 detik (nominal berapa pun) — ada = 409 durable pada
  operasi, tanpa override; replay mengembalikan penolakan.

Teruji (8/0): manual-first sekuensial event nominal berbeda
tertahan (matcher dan apply langsung); auto-first manual NULL
nominal berbeda 409 + replay tolak, satu ledger, masa +30
sekali; konkuren manual NULL vs apply auto nominal berbeda
tepat satu settlement, kalah tercatat durable (operasi
rejected / catatan log), satu pemasukan; holder manual commit
selagi apply menunggu kunci pelanggan (dt 1,58 dtk) lalu baca
segar menahan, klaim spent auto tidak tertanam; holder auto
commit selagi manual menunggu kunci pelanggan lalu cek segar
409; unit fresh-read (snapshot buta sebelum commit holder,
locking read sesudah kunci pelanggan melihat ledger baru);
nominal sama manual-first tetap tertahan.

Residual scope jujur: manual berkode nominal berbeda sesudah
auto tidak memakai cek pelanggan+dasar ini (kode dikenal,
klaim nominal yang berlaku); auto atas ledger berkode dikenal
berharapan berbeda lunas by design (bukan replay pembayaran
itu). Keduanya keputusan scope konservatif eksplisit di atas.

## Deploy + SHA

Deploy singlewriter+fence+ack kedua staging, backup `.bak` di
luar webroot (`/usr/local/app/app-warganet-staging/backup-audit42a-20261212/`,
`/usr/local/app/deV2/backup-audit42a-20261212/`), `php -l`
www-data bersih, smoke 200, auth probe notify 401. Migrasi
warganet jalan di bawah lock yang sama sebelum kode mendarat.

| Berkas | Basis live Audit41 | Live Audit42-A |
|---|---|---|
| WG `paylist/paylist_match.php` | `fc10cb1069ef…` | `716ff7172fb6a78c33f2cee3b949a9e4a7415f391b0ba3557c1c20385589d4de` |
| WG `paylist/paylist_apply.php` | `6930979be82e…` | `286b8d4a65b208850c54088d4e9924da86f2451527cbb8e7705b81d327ab5168` |
| WG `finance/manual_in.php` | `43102f7ee088…` | `0a9990b7fd945abde994c84fc37e3f55cfd4e25eec60e67de4a63c73cdac8b52` |
| deV2 `finance/in.php` | `6eda9d4ff656…` | `93e3966b1de4a5df377ab1463c315f44046d8f59fe5aa248b67116f86af75f2a` |

Keadaan akhir: fixture 0 kedua billing, outbox/prov 0,
918/919/920 logged, klaim nonfixture hash sama. Catatan cek
akhir: fence warganet aktif label `a38` milik pekerjaan lain
yang berjalan paralel (bagian B) — tidak disentuh/dibersihkan
dari tugas ini; fence deV2 absen.

Paket produksi kelak wajib: migrasi tabel karantina baru +
transformasi operation hash (backfill, cek duplikat, PK hash,
drop kolom mentah) sebelum kode, dalam quiesce yang sama;
kode lama tidak kompatibel sesudah kolom mentah di-drop
(rollback butuh restore DB/backup, bukan hanya `.bak` berkas);
tabel lama `paylist_legacy_ambiguity` dipertahankan.

## NOT RUN / residual jujur

- Regresi terkonsolidasi penuh (D20/cross/A34-MT/x4c kedua
  billing) **NOT RUN** di bagian A ini; yang jalan regresi
  audit39-p0 warganet 16/0. Deny-list/alokator, migrasi
  quiescence, egress WA, D21 adalah bagian B, tidak dikerjakan
  di sini.
- Render UI browser: **NOT RUN** (tidak ada perubahan UI di
  bagian A; endpoint teruji subprocess+HTTP smoke).
- Produksi/merge/pilot/capture/replay antrean lama, kirim
  WA/email live, D17 Android: **NOT RUN**, tidak diotorisasi.
  D19 owner-handled.
- Recurring sah tetap butuh bukti per pembayaran (di atas);
  ACL per-router warganet tetap belum ada (scope finance
  installation-wide eksplisit dari Audit41 tidak berubah).

Mohon re-audit independen atas bagian A ini. Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan.
