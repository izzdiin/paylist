# Audit41 warganet — rekomendasi audit ChatGPT PR #8 7650376007 + 7650906932 (staging saja)

**Tanggal:** 12 Des 2026. **Basis:** head `8eb8496c`, bukti
`audit40.md`, teks audit `review-7650376007.txt` +
`review-7650906932.txt`. **Lingkup:** STAGING warganet saja
(container `warganet-staging` laptopgrt2 :3110). Produksi, deV2,
merge, pilot, capture, replay antrean lama: **NOT RUN / tidak
disentuh**. Log 918/919/920 tetap `logged` 3/3 di semua tahap.
Klaim nonfixture tidak berubah (61 klaim, crc
`115932722886` sebelum dan sesudah drive terarah; cleanup fixture
kepemilikan eksplisit per idtrx/dedupe/operation_key A41 + assert
klaim nonfixture). Status keseluruhan tetap **PARTIAL / RELEASE
HOLD**; tanpa posting/push GitHub dari tugas ini.

Bahan kerja + log mentah (termasuk run gagal):
`audit41-wg-work/` (patch, harness, runner, drive, migrasi,
`logs/`). Source berubah teredaksi persis live:
`audit41-src/wg/` (finance/, paylist/, migrations/, harness/;
grep kredensial literal bersih). Deploy lewat jalur kanonis
singlewriter+fence+ack (generation 398, lalu 400 dan dua deploy
perbaikan kecil), backup `.bak` di luar webroot
`/usr/local/app/app-warganet-staging/backup-audit41-20261212/`,
`php -l` www-data bersih, smoke 200.

## Hasil

| Drive | Hasil |
|---|---|
| Terarah Audit41 (setup/legacy/manual/lockorder/topup/source/wa/cleanup) | **62 PASS, 0 FAIL** (2+14+21+3+3+6+6+7) |
| Migrasi outbox v2 tabel uji crash after-col/after-add/after-drop/none | **20 PASS, 0 FAIL** (4×5 migverify) + rerun konvergen/no-op |
| Migrasi tabel baru + outbox live verify-only | OK, antrean live 0 terjaga |
| Regresi D20 | **179 PASS, 0 FAIL** |
| Regresi cross (a35x) | **97 PASS, 0 FAIL** |
| Regresi x4c | **132 PASS, 0 FAIL** |
| Regresi Audit34-MT | **82 PASS, 0 FAIL** (catatan deny-list di bawah) |
| Regresi audit39 P0 | **16 PASS, 0 FAIL** |

Run gagal dipertahankan: `logs/drive-test-run1.log` (auto-first
ambigu dua kandidat, topup refcode, prov fallback),
`logs/drive-test.log` (topup nominal tabrakan klaim lama +
1020 mitra belum terklasifikasi retry + prov 1020),
`logs/drive-test2.log` (prov fallback 1020),
`logs/regress-a34mt.log` (deny-list basi + fence kotor),
`logs/migtest-run1.log` (harness migverify duplikat).

## 1) P0 legacy ambiguitas — karantina permanen pelanggan+dasar

`paylist_manual_ledger_hold` kini: kelas jendela 7 hari lama
(nominal persis / nominal harapan / pelanggan+dasar) **plus**
kelas `pelanggan+dasar-legacy-permanen` tanpa batas umur.
Pelanggan+dasar diperlakukan sinyal ambiguitas, bukan identitas
unik. Karantina sebelum settlement di matcher dan apply;
durable per baris ledger di tabel baru
`paylist_legacy_ambiguity` (PK `account+ledger_key`, account =
namespace merchant/akun `warganet`; state
quarantined/released, first/released log, evidence_key).
Pelepasan atomik: `paylist_manual_release` (dan resolve)
menandai ambiguity `released` dalam transaksi yang sama dengan
ikatan pelepasan berbukti; konsumsi ikatan + klaim spent +
pemasukan commit atomik di apply. Sesudah satu pelepasan atas
satu baris ledger, pembayaran berulang sah berikutnya
pelanggan+dasar sama lunas otomatis (bukan dedupe permanen).
Karantina yang terdeteksi di dalam transaksi apply dicatat
ulang durable sesudah rollback agar bukti tidak hilang.

Cakupan per kelas (staging nyata, tanpa data pribadi):
ledger manual >7 hari kode-NULL/tanpa join **19/19** kini
masuk kelas permanen (sebelumnya residual kasus E lunas);
ledger >7 hari turunan (joined berkode) **0** baris di
warganet. Teruji fixture: NULL joined, tanpa join, kode
berubah (111→253), fee berubah (nominal fee lama 1%),
manual-first, auto-first, dua log berbeda konkuren dasar sama
(keduanya karantina, nol settlement, satu klaim ambiguity),
lepas satu lalu pembayaran asli berbeda kedua lunas,
berulang sah sesudah lepas lunas otomatis. **14/0.**

Residual jujur: pembayaran QRIS sah pertama sesudah riwayat
manual pelanggan+dasar sama akan dikarantina sekali per baris
ledger manual dan butuh lepas berbukti operator — itu harga
fail-closed yang diminta audit, bukan dedupe permanen. Baris
ledger manual baru (settlement manual berikutnya) membuat
karantina baru untuk event berikutnya atas dasar sama.

## 2) P0 retargeting manual — invoice immutable + operation_key

`finance/manual_in.php` kini wajib `payment_id` +
`operation_key` (8–128 `[A-Za-z0-9._-]`); tanpa keduanya 400,
tidak ada lagi pemilihan UNPAID tertua. Operasi diikat sekali
ke invoice+aktor di tabel baru `paylist_manual_operations`
(PK `account+operation_key`) **sebelum** retry transaksi;
hasil settled/rejected dicatat durable dan replay
(double-submit, response-loss simulasi klien, retry sesudah
commit konkuren) mengembalikan hasil lama (`replay:true`),
tidak pernah invoice berikutnya. operation_key untuk
invoice/aktor lain 409. Target basi (sudah PAID jalur lain)
409 tercatat, invoice berikut utuh. Nominal/nama/layanan/
tanggal turunan server dari baris terkunci, tanggal
Asia/Jakarta eksplisit; POST/CSRF/izin finance/scope registry
dipertahankan (405/401/403/403/404 teruji), field
override/force tidak dibaca (grep bersih). UI
`history_proforma.php` menanam payment_id UNPAID tertua +
operation_key acak per render form. Teruji: dua UNPAID,
double submit konkuren tepat satu ledger+masa sekali,
response-loss, stale, auto-first <600 dtk 409, replay tolak
tetap 409 walau 601 dtk, operasi baru sesudah 601 dtk lunas
exists-old, kode NULL lunas+replay tanpa retarget. **21/0**
(termasuk scope poin 5).

Konsekuensi antarmuka: klien lama yang hanya mengirim `id`
ditolak 400 — pemanggil UI sudah diperbarui; pemanggil lain
harus mengirim payment_id+operation_key.

## 3) P1 urutan lock + topup + fix1020

Urutan seragam manual+auto: **nominal → operasi/pelanggan/
mitra → payment → mitra bonus**. Manual: kunci nominal
(pernyataan pertama transaksi) → operasi FOR UPDATE →
pelanggan FOR UPDATE → payment FOR UPDATE + revalidasi
dasar/kode/status (berubah = rebind nominal transaksi utuh
invoice sama, atau 409 basi). Auto reguler: klaim spent
(nominal) → ledger hold → pelanggan FOR UPDATE → payment
FOR UPDATE + revalidasi nominal harapan baris terkunci
(kode NULL/berubah = target basi ditolak) → bonus mitra
FOR UPDATE. Topup: nominal → mitra saldo FOR UPDATE →
payment FOR UPDATE; nominal/judul/teks dibaca pra-transaksi
(tidak ada plain SELECT snapshot basi sebelum kunci nominal
di cabang topup — sebelumnya ada). `paylist_amount_lock_acquire`
kanonis (INSERT IGNORE current-read + FOR UPDATE) dipakai
klaim spent + plant manual + manual_in. Rollback eksplisit
sebelum retry 1213/1205/1020 di apply (reguler+topup) dan
manual; errno 1020 dari MariaDB (`Record has changed...`)
kini terklasifikasi `deadlock-1020` di note apply agar retry
terbatas benar-benar jalan — terbukti topup konkuren
attempts=2 lunas. Verifikasi isolasi aktual MariaDB 11.8.9
REPEATABLE-READ: holder kunci nominal lahir bersamaan →
apply menunggu lalu lunas tanpa macet 1020; contention
campuran manual vs auto nominal sama → tepat satu settlement,
kalah tercatat durable (operasi rejected / apply_note),
tanpa retarget. Riwayat topup: sekuensial persis berantai
100000→151041→222082; dua kredit konkuren berbeda keduanya
masuk, saldo akhir dan rantai before/after persis. **3/0 +
3/0.**

## 4) P1 migrasi outbox crash-safe

Staging warganet **sudah termigrasi** di Audit40 (kolom
`source` + unique `(source,log_id,kind)`, antrean 0), jadi
DDL live tidak diulang: migrasi v2 di live berjalan
verify-only (skema/kolom/unique terverifikasi, antrean
terjaga). Prosedur aman dibuktikan pada tabel uji terisolasi
`a41_outbox_mig_test` (skema lama, antrean tak kosong 3
baris): validasi kolom, tambah kolom source, validasi
duplikat, **ADD unique baru + verifikasi information_schema
sebelum DROP unique lama**, verifikasi akhir +
count/sum_id/crc antrean sama persis. Crash terinjeksi
sesudah tiap langkah (after-col: unique lama utuh;
after-add: kedua unique hidup, tidak ada jendela tanpa
keunikan; after-drop: unique baru utuh) lalu rerun konvergen
+ rerun no-op (restart). Kompatibilitas rollback: INSERT
gaya lama tanpa source jalan (default qris), namespace
manual log_id sama hidup, duplikat namespace sama ditolak.
Skrip menolak DDL tabel live tanpa `A41_QUIESCE=1` (operator
membuktikan singlewriter lock+intent+fence+HTTP tertahan;
cron dilewati lock). Tanpa DDL produksi. **20/0.**

## 5) P1 scope registry + namespace source + gateway WA

Scope: peran finance **installation-wide eksplisit**
(super administrator/administrator/finance dari DB; users
tidak punya penugasan router per pengguna) untuk pelanggan
router mana pun di registry instalasi; teruji dua router
valid (A41-R1/A41-R2) lunas, router di luar registry 404,
operator 403. ACL per-router tetap butuh skema/keputusan
terpisah (residual).
Namespace source kanonis semua jalur: enqueue menolak payload
source tak cocok dan mencap source kanonis; provisioning
menolak source tak dikenal (tanpa fallback qris), fallback
duplikat wajib cocok source+log_id (balapan generasi 1020 =
konflik retryable berkode 1020, baris namespace lain tidak
pernah dikembalikan); requeue hanya mereset baris
source+log_id cocok dan menolak mismatch; worker SELECT
menyertakan `source`, payload mismatch dibatalkan terminal,
WA dedupe memakai source kolom kanonis (payload tidak
dipercaya, tanpa source kanonis ditolak terminal). Teruji
manual vs QRIS ID numerik sama (enqueue, provisioning
conflict, requeue, WA stub). Gateway WA: URL wajib eksplisit
`PAYLIST_WA_GATEWAY_URL`; env hilang/invalid **fail-closed**
(requeue backoff, nol kirim; URL gateway live tidak ada lagi
di kode — grep bersih). Stub lokal terisolasi membuktikan
kirim+dedupe per namespace. **6/0 + 6/0.**

Konsekuensi rilis: worker produksi nanti **wajib** memasang
`PAYLIST_WA_GATEWAY_URL` eksplisit di environment, kalau
tidak WA struk requeue fail-closed (disengaja).

## SHA live (basis audit40/fix1020 → live Audit41)

| Berkas | Basis | Live |
|---|---|---|
| `finance/manual_in.php` | `badc6376…` | `43102f7ee088b846ab10ca5fb094cabb7d1d7c7c90dcae0f28bf2937dc3b94b4` |
| `finance/history_proforma.php` | `893504c0…` | `c7881ba1da5cd9f811b7720b15dd4368f1e5c2ea4bd9f23902800eaf6545f2bc` |
| `paylist/paylist_match.php` | `8464f33c…` | `fc10cb1069ef86a8e1777cb005493fd54b796bb3ec8b69276135122fd2e537c8` |
| `paylist/paylist_apply.php` | `50670caa…` | `6930979be82ecbd10b319410f8676ec4c8718a92b5174c09476b76fa2b2e4f02` |
| `paylist/effect_outbox.php` | `685f1400…` | `2699a7ea5b673a2bd712cf62dc23865bbbddf8e4ed5587f9e8684e28d41ab8bd` |

Skema baru staging: `paylist_legacy_ambiguity`,
`paylist_manual_operations` (migrasi idempotent
`migrations/migrate-audit41.php`). Keadaan akhir: fixture 0,
outbox/prov 0, klaim 61, 918/919/920 logged, fence
host+container absen, intent absen.

## NOT RUN / residual jujur

- **Render UI browser `history_proforma.php`: NOT RUN**
  (subagent tanpa browser; form terverifikasi patch/php -l/
  grep + endpoint teruji subprocess+HTTP). Simulasi browser
  tetap wajib sebelum klaim UI selesai.
- **Deny-list kode unik kedaluwarsa:** snapshot
  `paylist_legacy_deny_meta` synced 11 Des 14:56, umur >24
  jam saat regresi A34-MT pertama → alokator menolak
  (`deny-list snapshot basi`), fixture kode kosong, job
  requeue gagal argumen dan fence kotor generation 409.
  Fence dibersihkan clear-verify isolasi+rekonsiliasi
  tertulis (`logs/fence-clear.log`). A34-MT diulang dengan
  kode fixture dipasang langsung (alokator dilewati khusus
  fixture) → 82/0; jalur alokator sendiri **NOT RUN** pada
  regresi ini dan butuh sinkronisasi deny-list staging
  (di luar scope tugas; deV2 tidak disentuh). Ini bukan
  regresi kode Audit41.
- **Produksi/merge/pilot/capture/replay: NOT RUN**, tidak
  diotorisasi. Paket produksi nanti wajib: migrasi tabel
  baru + migrasi outbox v2 (quiesce) sebelum kode, env
  gateway WA eksplisit, klien manual payment_id+operation_key.
- D17 response-loss Android pasca-commit tetap NOT RUN
  (simulasi response-loss klien manual di sini berbeda).
  D19 owner-handled. Legacy collision/cross-channel/evidence
  hold lain tetap terbuka. Scope per-router ACL belum ada.

Mohon re-audit independen atas kelima poin warganet ini.
Tanpa GO/merge/produksi/pilot/capture sampai owner memutuskan.
