# Audit72 worker B — Perbaikan kecil bootstrap deny/merchant: PASS staging klon 74 trigger (warganet PHP 7.4 54/0, v2New deV2 33/0), produksi tidak dieksekusi

**Tanggal:** 16 Desember 2026, ±07:37–07:54 WIB. **Status: PASS
mekanisme staging; bukan RELEASE APPROVED, bukan izin port.**
Acuan review Audit71 PR #8 `7754730891` bagian bootstrap.
**Produksi tidak dieksekusi/dimutasi**; tanpa merge/pilot/rilis/
capture/replay/kirim live/charge/WA activation, tanpa publish
GitHub. Uji tulis hanya klon terisolasi `a72b_wg_clone` +
`a72b_wg_clone2` (laptopgrt2, struktur+trigger dari
`warganet_staging`) dan `a72b_v2_clone` (stbjkt/deV2-db-iso,
struktur+trigger dari `deV2`), **semuanya dihapus** sesudah uji
beserta user RO uji, kunci HMAC uji, dan salinan config.
Staging asli hanya dibaca dan identik awal–akhir: warganet deny
gen26 epoch 1797366073 count1 fence=1 alert=0 trigger 74,
alokator `7516c010…`; deV2 deny gen37 epoch24 count4 fence=1
trigger 74, `qris_match.php` `e85f52b0…`; **918/919/920 lestari**
`logged`, `amount=NULL`, `applied_at=NULL` di kedua staging
awal–akhir dan di klon. Containment ON, checkout OFF, min=1,
B14/CAPTURE false, Tripay deferred, D19/D35 tidak disentuh.
Patch alokator **belum diterapkan** ke staging bersama/freeze;
hanya salinan klon (urutan pemasangan di §2 butir 2).

## 1) Berkas diubah/dibuat (`audit72-bootstrap/`, SHA-256)

Basis Audit71: `deny_bootstrap.php` `55590adb…`,
`deny_cli.php` `4c71c3cb…`, `deny-refresh.cron` `28c441d8…`.

| Berkas | Byte | SHA256 sesudah |
|---|---:|---|
| `deny_bootstrap.php` | 36.031 | `e82f72e1b033fb07ac08053574c1f31fc4369effdeff758980be306ecb304975` |
| `deny_cli.php` | 8.767 | `21dfecebb05b8e04880fa1b94fcb77ec0194556571572a38b3fad61fe359d3fd` |
| `deny-refresh.cron` | 2.679 | `a394e9fe6483873e0682e3575811a4df69e643fd8160e2130af121ec5bb31538` |
| `patch-alloc-warganet.diff` | 2.417 | `68fb9d4a9707024cfe8d1d94ebe955286432a031805914ac9e6d97bc5d64121f` |
| `patch-alloc-v2new.diff` | 2.180 | `d5e134bbd00615d37e47193368a59cd74e5c3905f70782c42761e3cacad4104a` |
| `harness-a72-warganet.php` | 21.632 | `9b2fbd1c431e9f17b194aa1a7f46aa0c8878601c522ec04b5ffa1fcb5f2ea3b6` |
| `harness-a72-v2new.php` | 11.915 | `a946ad54e6c3833f58b11f24d4d3fe5e4be765014062915b64c13ee657d2d355` |
| `harness-worker.php` | 1.815 | `d02b8741241593fee70c27cddd9bb042bb18b73cee90bb14b2c73805a33c559b` |
| `patched/kode_unik_alloc.php` | 81.667 | `298a2a60011ee36586e998cc32af58d62d79180fc246086fea0c1e2b00d35f63` (orig 81.205 `7516c010…`) |
| `patched/qris_match.php` | 224.161 | `decb05c4122ed9e0ffdb007b6a8851566d22b2f56f1c72ce667382329b2f0a55` (orig 223.910 `e85f52b0…`) |

Patch alokator (kedua billing, 3 perubahan): resolve label
kosong → `null` (bukan `__default__`); `merchant_key` tanpa
snapshot → `null`; reader deny TTL umur sumber
`UNIX_TIMESTAMP()-source_epoch`, tolak `<-300`/`>86400`.

## 2) Perbaikan per butir review

1. **Kohort historis dari provenance persisten, bukan flag
   caller.** `a71_resolve_label(..., $historicalCohort)` dihapus.
   Pengganti: langkah bootstrap operator
   `a72_cohort_snapshot_historical()` (CLI `cohort --ids=…
   --expect-count=49`) dengan enumerasi ID eksplisit hasil query
   terverifikasi owner; tiap baris diverifikasi dari provenance
   persistennya (label NULL/kosong, status UNPAID/PENDING/
   EXPIRED, snapshot belum ada) lalu `merchant_id_snapshot=
   __default__`, `merchant_snapshot_source='hist-cohort-a72'`
   ditulis sekali dalam satu transaksi GET_LOCK alokator —
   label historis tidak diubah (tanpa backfill), satu baris
   tidak cocok = semua rollback, idempoten untuk langkah sama.
   Sesudah itu `a72_resolve_invoice_merchant()` + alokator
   ter-patch membaca snapshot persisten; invoice baru mitra
   hilang tanpa snapshot = `null` fail-closed, alokasi `null`.
   Merchant bernama tetap alias persisten (warganet
   Ridwan/Ilham suherman/Izzudin; v2New BANGKA satu
   merchant/satu alias, router legacy 1+2 utuh).
2. **Reader TTL sesudah bootstrap segar + skema final 74
   trigger.** Gerbang `a72_reader_install_gate()`/CLI
   `reader-gate`: hanya PASS bila status FRESH dua kali baca
   konsisten generation+digest sama. Harness dua fase membuktikan
   urutan fisik: fase1 alokator orig → gate FAIL sebelum
   bootstrap → bootstrap → gate PASS → driver memasang alokator
   ter-patch → fase2 reader/alokasi jalan. Klon kedua billing
   **74 trigger** (bukan 73), 96 tabel warganet / 94 tabel v2New.
3. **mysqli PHP 7.4 fail-closed.** Semua query/prepare/bind/
   execute/get_result/begin/commit/`SET TRANSACTION READ ONLY`/
   ISOLATION LEVEL/GET_LOCK dicek `!== true`/`=== false` lewat
   helper `a72_*`; gagal = exception/rollback, hasil sync resmi
   divalidasi generation naik tepat 1. `a72_begin` menolak
   transaksi luar aktif (tidak meng-commit diam-diam).
4. **Ekspor RO khusus + identitas + matcher persis + transport
   terautentikasi + berkas atomik.** CLI `export` wajib
   `--ro-config` (tanpa fallback config utama) +
   `--expect-db/--expect-user` (+hostname/server_id opsional);
   `a72_verify_ro_identity` memeriksa DATABASE/CURRENT_USER/
   @@hostname/@@server_id persis dan grant tanpa tulis/DDL
   (koneksi utama bergrant tulis ditolak). Eligibilitas memakai
   fungsi matcher alokator sendiri (`*_d36_row_eligible` incl
   retensi EXPIRED, tombstone legacy + D36) dan aritmetika float
   persis matcher `ceil(base)+ceil(ceil(base)×0,007)+kode`;
   `kode_unik=0` tetap kandidat. Snapshot ditandatangani
   HMAC-SHA256 (kunci berkas mode 600, wajib di luar rehearsal),
   diverifikasi sebelum bootstrap/refresh; salin antar-host
   hanya scp SSH host-key ketat (cron). Berkas ditulis
   `umask(0077)` sebelum lahir + temp direktori sama + fsync +
   rename atomik, mode akhir 600 terverifikasi.
5. **CLI tidak web-accessible.** Penempatan wajib `/opt/paylist/`
   di luar webroot (cron/runbook) + guard SAPI 403 di
   `deny_cli.php` dan eksekusi langsung `deny_bootstrap.php`;
   terbukti built-in server docroot berisi berkas → HTTP 403
   badan kosong kedua billing.
6. **Status snapshot konsisten + isi log seed.** Status satu
   transaksi `READ ONLY` + `REPEATABLE READ` (meta+total+log+
   max-generation satu snapshot), retry maks 3 pada
   inkonsistensi sesaat sebelum INVALID. Bootstrap jalur seed
   memeriksa isi log persis satu baris seed DDL
   (generation/version/digest/count/epoch/source/note/synced_at
   = meta); log diubah = bootstrap ditolak tanpa tulis dan
   status `seed-log-tidak-persis`.

## 3) Perintah + hasil

Klon dibuat root staging dari struktur+trigger staging asli
(`mysqldump/mariadb-dump --no-data --triggers`, DEFINER dibuang)
+ seed minimum DDL (fence min=1, alert 0, retensi `__default__`,
registry hanya `__default__`; warganet deny meta kosong, v2New
meta+log seed persis, router fixture 1+2 BANGKA). User RO uji
`a72b_ro` SELECT saja pada klon; dihapus sesudah uji.

```text
# warganet PHP 7.4.33 image html-v2, jaringan staging-net
docker run --rm --network staging-net -v /tmp/a72b-wg:/a72 html-v2 php -l /a72/deny_bootstrap.php  # ok
docker run --rm --network staging-net -v /tmp/a72b-wg:/a72 html-v2 php /a72/harness-a72-warganet.php 1
#   HASIL fase1 PASS=17 FAIL=0 (alloc orig, gate FAIL->bootstrap gen1->gate PASS)
cp alloc-patched.php alloc.php   # reader TTL dipasang SESUDAH gate PASS
docker run --rm --network staging-net -v /tmp/a72b-wg:/a72 html-v2 php /a72/harness-a72-warganet.php 2
#   HASIL fase2 PASS=37 FAIL=0
# v2New PHP 8.4.27 container deV2
docker exec deV2 php /tmp/a72b/harness-a72-v2new.php 1   # PASS=9 FAIL=0
cp alloc-v2-patched.php alloc.php
docker exec deV2 php /tmp/a72b/harness-a72-v2new.php 2   # PASS=24 FAIL=0
```

Cakupan warganet 54/0: kohort (bernama/PAID/jumlah salah
rollback utuh, historis NULL+kosong snapshot persisten label
lestari, idempoten, baru kosong null + alokasi null), merchant
3 label, gate sebelum/sesudah, alokasi historis/bernama/tak
dikenal, false-check query/prepare/begin/READ ONLY, identitas
RO (benar/salah database/grant tulis/user RO tidak bisa
menulis), ekspor persis matcher (kode0+PENDING+EXPIRED-eligible+
desimal masuk; retired/lewat deadline/tanpa snapshot/PAID/
kode NULL/tombstone keluar; got=exp `151252,151306,151358,
151459`), HMAC valid/tamper, berkas atomik 600 walau umask 022
+ target lama 644, CLI status/gate/export, web 403×2, status
30/30 FRESH saat refresh loop konkuren 8× (generation 1→9),
TTL STALE walau `synced_at` segar + gate/reader menolak +
rollover, clone2 seed-log diubah ditolak + HMAC salah CLI exit2
tanpa tulis + HMAC benar bootstrap gen2, 918/919/920 lestari.
Run fase2 pertama 36/1: assert harness salah memakai
`@@transaction_read_only` (var sesi, tidak mencerminkan
karakteristik transaksi berikutnya; tulis terbukti `false`);
assert diperbaiki ke bukti tulis-ditolak, klon dibuat ulang
bersih, run final 37/0.

Cakupan v2New 33/0: seed meta+log persis, gate seed FAIL,
alokasi pra-bootstrap null, seed-log diubah bootstrap ditolak,
bootstrap gen2, gate PASS, resolve kosong null, BANGKA satu
merchant/alias idempoten, router legacy utuh awal–akhir,
alokasi BANGKA/kosong/asing, false-check + READ ONLY (PHP 8.4
mysqli melempar, ditangkap), ekspor RO identitas
`a72b_ro@%` valid + kode0 masuk/EXPIRED retired keluar,
ekspor koneksi utama ditolak, CLI status FRESH, web 403,
status konkuren 30/30 + generation +8, TTL STALE + rollover,
918/919/920 lestari. Dua run awal gagal dicatat: `mysqldump`
tidak ada di container DB (diganti `mariadb-dump`) dan fixture
ekspor kode0 mod50 di luar kelas deny (diperbaiki mod151);
klon dibuat ulang bersih sebelum run final.

## 4) Matriks

| Butir | Status |
|---|---|
| 1 Kohort provenance persisten + mitra hilang baru fail-closed | **PASS** klon kedua billing |
| 2 Reader TTL sesudah bootstrap segar terverifikasi, skema 74 trigger | **PASS** klon; pemasangan staging bersama/produksi **NOT RUN** |
| 3 mysqli PHP 7.4 cek eksplisit fail-closed | **PASS** PHP 7.4.33 + 8.4.27 |
| 4 Ekspor RO identitas terverifikasi, matcher persis incl kode0, HMAC+scp, umask077 atomik 600 | **PASS** klon; user RO/HMAC produksi **NOT RUN** (dibuat di jendela) |
| 5 CLI tidak web-accessible | **PASS** 403 terbukti + penempatan /opt |
| 6 Status snapshot konsisten/retry + isi log seed sebelum bootstrap | **PASS** konkuren 30/30 kedua billing |
| Bootstrap/merchant/kohort/cron produksi | **BLOCKED** jendela — tidak dieksekusi |
| Regresi kanonis penuh 639/503 sesudah patch alokator | **NOT RUN** worker ini (harness terarah saja) |

**Kesimpulan:** enam perbaikan kecil bootstrap review Audit71
selesai dan teruji di klon skema integrasi final 74 trigger
kedua billing pada runtime target, staging asli tidak berubah,
918/919/920 lestari. Urutan jendela: DDL 74 trigger → ekspor RO
resiprokal + HMAC/scp → bootstrap → merchant → kohort historis
enumerasi terverifikasi → reader-gate PASS → patch alokator →
cron. Bukan RELEASE APPROVED.
