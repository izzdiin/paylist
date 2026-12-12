# Audit40 — Lima keputusan owner 12 Des 17:12 WIB + regresi konsolidasi (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** lima keputusan owner 12 Des
2026 17:12 WIB atas audit39 (head publish audit39
`2f7eb6e705412a08bfd897d4a7d790932dab2360`, bundle PR #8
`7649675514`): (1) manual kanonis warganet, (2) tanggal
Asia/Jakarta, (3) backfill klaim legacy, (4) 409 tanpa override,
(5) indeks ledger staging saja. **Lingkup:** STAGING kedua billing
saja — deV2 (stbjkt, container `deV2` :4600) dan warganet staging
(laptopgrt2, container `warganet-staging` :3110). Tanpa produksi,
merge, pilot, capture, replay antrean lama. Log 918/919/920 tidak
disentuh (tetap `logged` 3/3 kedua billing di semua tahap,
termasuk sesudah regresi dan rerun final). Status keseluruhan
tetap **PARTIAL / RELEASE HOLD**; re-audit independen diminta di
badan bundle ini. Tanpa GO/merge/produksi/pilot/capture sampai
owner memutuskan, termasuk keputusan residual di bawah.

Bukti rinci: `audit40-p124.md` (poin 1/2/4) dan `audit40-p35.md`
(poin 3/5). Source persis live, harness/drive, dan log mentah
termasuk run gagal diterbitkan di branch `fix/mvp-p1-legacy`
direktori `audit40/` (bukan main); manifest SHA di
`audit40/MANIFEST.tsv`.

## ⚠ RESIDUAL UTAMA — keputusan owner dibutuhkan, BELUM tertutup

Backfill poin 3 membuat `uncovered=0` **hanya untuk nominal yang
dapat diturunkan** dari baris ledger legacy (tagihan persis +
nominal harapan bila kode unik masih ada). Bentuk ledger
**dasar-saja berkode-NULL/tanpa join** — deV2 **279 dari 282**
baris ledger manual >7 hari, warganet **19 dari 19** baris —
nominal harapannya (dasar + fee + kode) tidak dapat diturunkan
karena kode sudah lepas/tidak ter-join. Harness kasus E
**membuktikan event nominal-harapan atas bentuk itu tetap lunas
sesudah backfill di kedua billing** (rerun ringkas konsolidasi
mengulang bukti yang sama). Jadi residual heuristik >7 hari
**belum tertutup penuh** oleh backfill klaim nominal; jangan
membaca `uncovered=0` sebagai penutupnya.

Penutup yang dibutuhkan adalah **lapis identitas permanen
pelanggan+dasar di matcher/apply** (perubahan kode di luar scope
poin 3) **atau keputusan owner menerima residual ini** apa
adanya untuk MVP. Keputusan itu diminta eksplisit di bagian
"Keputusan owner yang dibutuhkan" di bawah.

## Hasil

| Drive | deV2 | warganet |
|---|---|---|
| Audit40 poin 1/2/4 (drive terarah) | 18 PASS, 0 FAIL | 49 PASS, 0 FAIL |
| Audit40 poin 3/5 setup/replay/cleanup | 8/13/4, 0 FAIL | 5/8/4, 0 FAIL |
| Backfill klaim legacy | 54 → 73, uncovered turunan 19 → 0 | 42 → 61, uncovered turunan 19 → 0 |
| EXPLAIN ledger sesudah indeks | range+ref terindeks, tanpa join buffer | range+ref terindeks (query analog) |
| Regresi D20 | 170/0 | 179/0 |
| Regresi Audit35-cross (x4c deV2; a35x warganet) | 108/0 | 97/0 |
| Regresi x4c warganet | — | 132/0 |
| Regresi Audit34-MT | 100/0 | 82/0 |
| Rerun drive audit39-p0 | 51/0 | 16/0 |
| Rerun drive audit39-p1 stub | 69/0 | 69/0 |
| Rerun ringkas drive audit40 poin 1/2/4 | 18/0 | 49/0 |
| Rerun ringkas drive audit40 poin 3/5 | 8/13/4, verify uncovered=0 | 5/8/4, verify uncovered=0 |

Regresi konsolidasi final dijalankan sesudah kelima poin,
kedua billing. Migrasi harness lama (salinan di
`audit40/regress-*/`, `audit40/a39p0/`, `audit40/a39p1/`,
pembangun `audit40/patch-regress.py`): gerbang SHA diarahkan ke
SHA live audit40/fix1020; `cd` drive diarahkan ke direktori
salinan; stub p1 diambil dari salinan lokal. Ekspektasi harness
tidak diubah, kecuali satu perbaikan cleanup x4c deV2 di bawah.
Drive ringkas poin 3/5 sengaja tanpa langkah backup/indeks
drive penuh (backup pra-ubah tidak ditimpa, indeks sudah
terpasang): state+map+verify+EXPLAIN sesudah, lalu fixture
setup → backfill fixture → replay → cleanup → verify → state.

### Dua temuan regresi konsolidasi (diperbaiki staging, run gagal dipertahankan)

1. **Errno 1020 mematahkan retry deadlock warganet (regresi
   poin 1).** Rerun audit39-p0 warganet pertama gagal 11 PASS,
   5 FAIL (deadlock retry 3 + race 2), deterministik pada rerun
   kedua. Akar masalah terbukti probe minimal: penjaga ledger
   manual baru di `paylist_apply.php` menjalankan SELECT polos
   di dalam transaksi sebelum klaim spent; snapshot baca itu
   membuat `INSERT IGNORE` baris kunci nominal yang lahir
   bersamaan berakhir errno **1020** (`ER_CHECKREAD`, "Record
   has changed since last read; try restarting transaction")
   sesudah pemegang kunci commit, bukan 1205. Klasifikasi lama
   hanya 1213/1205, jadi retry transaksi utuh tidak jalan dan
   pembayaran kalah lomba gagal generik ("tabel klaim tidak
   tersedia"). Perbaikan dua tahap, keduanya terdeploy staging
   lewat jalur kanonis (singlewriter+fence+ack, `.bak` di luar
   webroot, smoke 200, auth probe notify 401):
   tahap 1 mengklasifikasikan 1020 sebagai retryable di
   `paylist_claim_spent`, loop retry apply, dan retry
   `finance/manual_in.php` (race sembuh, retry deadlock masih
   held karena percobaan terakhir tetap berakhir 1020 dan
   jatah 3 percobaan habis — log tahap 1 dipertahankan);
   tahap 2 memindahkan penjaga ledger manual **sesudah** klaim
   spent memegang baris kunci nominal `FOR UPDATE` (kunci yang
   sama menyerikan lomba manual vs otomatis; pindai ledger
   membuka snapshot sesudah kunci dipegang; bila penjaga
   menahan, throw → rollback membatalkan klaim + konsumsi
   pelepasan dalam transaksi yang sama). Sesudah tahap 2 rerun
   audit39-p0 warganet **16/0** dan seluruh regresi warganet
   diulang pasca-fix (D20 179/0, a35x 97/0, x4c 132/0,
   Audit34-MT 82/0, drive audit40 poin 1/2/4 49/0). SHA live
   hasil fix: `paylist_match.php 8464f33c…`,
   `paylist_apply.php 50670caa…`, `finance/manual_in.php
   badc6376…` (patch reproduksibel `audit40/fix1020/`). Satu
   deploy tahap 2 pertama ditolak `LOCK-BUSY` bersih tanpa
   tulisan (tick cron), log dipertahankan; deploy pertama
   tahap 1 gagal jalur spec sebelum menulis berkas apa pun,
   fence kotor dibersihkan lewat clear-verify
   isolasi+rekonsiliasi terverifikasi, log dipertahankan.
2. **Cleanup harness x4c deV2 menghapus klaim backfill.**
   Drive ringkas poin 3/5 deV2 pertama menemukan klaim total
   **54** dan `VERIFY uncovered=19 FAIL` — 19 klaim backfill
   poin 3 hilang. Penyebab: cleanup harness x4c deV2 memakai
   sentinel `$idList='0'` bila fixture log sudah bersih, lalu
   `DELETE FROM qris_spent_claims WHERE log_id IN (0)`
   menghapus **semua** klaim `log_id=0` (manual-ledger +
   backfill). Drive ringkas yang sama menanam ulang backfill
   (klaim kembali 73, uncovered turunan 0, replay 13/0
   termasuk residual E terbukti lagi). Harness diperbaiki
   sentinel `'-1'` (`log_id=0` bukan fixture), rerun x4c deV2
   108/0, dan drive ringkas poin 3/5 deV2 diulang bersih:
   klaim 73 sebelum dan sesudah, verify uncovered=0 PASS,
   setup/replay/cleanup 8/13/4. Log run pertama dipertahankan.
   Pelajaran: harness regresi lama tidak boleh menghapus
   berdasarkan `log_id=0`; klaim manual/backfill memang
   ber-`log_id=0` by design.

Keadaan akhir: fixture bersih 0 kedua billing, outbox/prov 0,
kontrol P998 PAID/330/10/2027-11-06 dan P997 ISOLIR/0/0 utuh,
klaim deV2 73 dan warganet 61 (termasuk backfill), indeks
audit40 terpasang staging, fence host/container absen kedua
billing (terverifikasi sesudah tick cron alami).

## Poin 1 — Jalur kanonis manual tunai warganet

Rute baru yang jelas: **`finance/manual_in.php`**; jalur lama
tak aman `finance/in.php` + `cust/in.php` tetap stub 410 tanpa
tulis apa pun (terverifikasi HTTP). Porting pola deV2: POST saja
(405), sesi wajib (401), CSRF wajib (403, `hash_equals`), izin
finance eksplisit dibaca ulang dari DB (hanya
`super administrator`/`administrator`/`finance`, operator 403),
scope tenant/router registry instalasi (di luar registry 404;
catatan jujur: `users` warganet tidak punya penugasan router
per pengguna, jadi scope-nya registry instalasi, bukan
per-user). Klien hanya mengirim id pelanggan (+ `csrf_token`);
nama/layanan/nominal/tanggal diturunkan server dari baris
terkunci `FOR UPDATE`, field hack diabaikan teruji. Klaim spent
manual-ledger atomik di transaksi yang sama
(`identity_key='manual-ledger:<payment_id>'`, `log_id=0`, atas
nominal harapan dasar+fee+kode; kode unik NULL tanpa klaim,
lapis ledger manual 7 hari menahan event-nya di matcher dan
apply; lepas berbukti yang belum terkonsumsi melewati
penjaga). Settlement satu transaksi (klaim UNPAID→PAID metode
manual, ledger `tipe_payment='manual'`, masa aktif, poin dari
status lama terkunci, bonus mitra, efek luar outbox), retry
transaksi utuh maks 3 untuk deadlock/lock-wait/1020.
`paylist_effect_outbox` warganet dimigrasi staging di bawah
flock+intent (outbox 0 baris): kolom `source
ENUM('qris','manual') DEFAULT 'qris'`, kunci unik `(source,
log_id, kind)` menggantikan `(log_id, kind)` — persis pola
deV2; enqueue/provisioning/dedupe/requeue sadar-source.
Pemanggil UI `finance/history_proforma.php` diganti form POST
ke `manual_in.php` + CSRF, hanya id pelanggan, tampil untuk
role finance. Teruji drive 49/0: negatif 405/401/403/403/403/
404 masing-masing tanpa perubahan ledger/outbox/klaim/masa;
positif finance sah 200 `planted` ledger dasar dari payment
tanggal WIB, klaim tercatat, outbox+provisioning
`source='manual'`; replay manual <10 menit 409; event Paylist
sesudah manual tertahan dan lepas berbukti melunasi tepat
sekali; kode unik NULL manual 200 lalu event tertahan
`manual-ledger` identitas, lepas berbukti lunas. Rincian di
`audit40-p124.md`.

## Poin 2 — Tanggal manual = tanggal server Asia/Jakarta eksplisit

Helper baru kedua billing: `paylist_tanggal_wib()` (warganet)
dan `qris_tanggal_wib()` (deV2) —
`DateTimeImmutable` zona `Asia/Jakarta` eksplisit. Endpoint
manual kedua billing memakai helper ini; deV2 tidak lagi
bergantung `date_default_timezone_set` untuk tanggal ledger
(jatuh tempo juga eksplisit `Asia/Jakarta`); jendela ledger
manual 7 hari kedua billing dihitung dari tanggal WIB
eksplisit, bukan `CURDATE()` zona DB. Konteks nyata: kedua
container berzona UTC, DB deV2 UTC, DB warganet WIB — tanggal
ledger tidak lagi bergantung salah satunya. Teruji kedua
billing: batas tengah malam WIB 23:59 → `2026-12-12`, 00:01 →
`2026-12-13`; hasil sama walau default TZ proses
`America/New_York` maupun `UTC`; settlement manual sah sebagai
subprocess `TZ=America/New_York` berledger tanggal WIB hari
itu (bukan backdate kiriman klien). Runbook rekonsiliasi
ditulis (`audit40/p124/runbook-rekonsiliasi-manual.md`):
**catat terlambat tercatat tanggal pencatatan**, bukan tanggal
terima; selisih dijelaskan dari bukti terima, tanggal ledger
tidak diubah.

## Poin 3 — Backfill klaim ledger legacy >7 hari

Definisi ledger legacy: deV2 `pemasukan.metode='Manual'`,
warganet `pemasukan.tipe_payment='manual'`,
`tanggal_pembayaran < CURDATE()-7`. Nominal turunan per baris:
tagihan persis, plus deV2 nominal harapan proforma ter-join
bila `kode_unik` masih ada (3 baris). Hash saja tanpa data
pribadi mentah, `log_id=0`, `created_at/claimed_at` = tanggal
ledger (aturan manual <10 menit tidak terpicu backfill),
atomik satu transaksi, `INSERT IGNORE`: jalan dua kali tidak
menggandakan. Jumlah persis: deV2 klaim 54 → **73** (baru 19,
uncovered nominal turunan 19 → 0); warganet klaim 42 → **61**
(baru 19, kunci nominal baru 4, baris uncovered 19 → 0).
Backup skema+data tabel terkait sebelum ubah DB di luar
webroot kedua billing (isi tidak disalin ke workspace, memuat
data pelanggan staging). Uji replay fixture: B
tagihan=nominal event −8 hari tertahan klaim, rematch tetap
tertahan, lepas berbukti melunasi pembayaran asli berbeda,
replay kedua tetap tertahan (tidak lunas ganda); K kode-ada
nominal-harapan tertahan; W ledger hari ini tertahan jendela 7
hari deV2; L nominal sah berbeda lunas normal warganet; dan
**E kode-NULL dasar-saja −8 hari: event nominal-harapan tetap
lunas kedua billing — residual terbukti**, lihat bagian
residual utama di atas. Efek samping dicatat: klaim atas
nominal dasar dapat mengarantina event sah bernominal sama;
jalan lepasnya lepas-berbukti operator. Rincian di
`audit40-p35.md`.

## Poin 4 — Manual sesudah auto <10 menit 409 tanpa override

Keputusan tertulis (juga di runbook): pencatatan manual dalam
600 detik sesudah klaim jalur lain atas nominal sama ditolak
**409 tanpa jalur override** — tidak ada field, parameter,
tombol, atau peran yang melewatinya. Pembayaran sah kedua
dipulihkan lewat **rekonsiliasi manual berbukti** (lepas
manual berbukti atas baris tertahan, bukti terikat atomik dan
tidak bisa dipakai ulang) atau pencatatan ulang sesudah lewat
10 menit sesudah memeriksa ledger/log. Verifikasi kedua
billing: grep tidak menemukan pembacaan field
`override`/`force`/`force_manual`/`bypass_409` dari klien di
jalur manual/matcher/apply; runner sengaja mengirim keempat
field itu pada semua panggilan — auto-first lalu manual tetap
**409** kedua billing tanpa ledger baru, umur klaim 590 detik
masih 409, 601 detik 200 `exists-old`, replay manual sesudah
manual warganet 409, POST HTTP tanpa sesi + override tetap
401; jalan lepas yang sah teruji melunasi tepat sekali dengan
ikatan bukti terkonsumsi tercatat.

## Poin 5 — Indeks ledger 7 hari (staging saja)

Bertahap dengan EXPLAIN tiap langkah, idempoten (cek
`information_schema` dulu, tidak dobel): deV2
`pemasukan(metode, tanggal_pembayaran, id_pelanggan)` +
`proforma(idtrx)` + `pemasukan(idtrx)`; warganet
`pemasukan(tipe_payment, tanggal_pembayaran, id_pelanggan)` +
`payment(idtrx)` + `pemasukan(idtrx)` (nama `idx_a40_*`).
EXPLAIN query ledger manual 7 hari: sebelum `type=ALL` +
join buffer kedua billing; sesudah `m type=range
key=idx_a40_ledger_manual rows=1`, join `type=ref` indeks
idtrx rows=1, tanpa join buffer/temporary; cek idtrx apply
ALL → ref `Using index`. Timing 200 iterasi membaik searah
(deV2 3,681 → 2,569 ms/query; warganet analog 1,916 → 0,892
ms/query) — bukti arah saja, bukti utamanya perubahan plan.
**Pengajuan produksi terpisah ditulis di `audit40-p35.md`,
TIDAK dijalankan**: DDL persis per billing, prasyarat cek
indeks setara/backup/verifikasi target/jendela maintenance/
EXPLAIN+smoke, risiko lock/IO/ruang disk/plan berubah,
rollback `DROP INDEX` per indeks. Backfill klaim produksi
pengajuan terpisah lagi (dry-run peta dulu; residual
dasar-saja kode-NULL tidak tertutup backfill).

## Manifest SHA live

Source persis diambil dari live staging kedua billing sesudah
regresi + rerun final (16 berkas deV2, 15 berkas warganet
termasuk `finance/manual_in.php` baru, wrapper host kedua
host) dan diverifikasi terhadap SHA audit40/fix1020 untuk
berkas berubah dan manifest audit39 untuk berkas tidak
berubah: **41 cek, drift 0**
(`audit40/logs/final-manifest-verify.log`, pemeriksa
`audit40/verify-live.py`). SHA kunci: deV2
`finance/in.php 33e1ffb0…`, `qris_match.php 8e432b36…`,
`qris_apply.php b086decf…` (tidak berubah audit40);
warganet `finance/manual_in.php badc6376…`,
`finance/history_proforma.php 893504c0…`,
`paylist_match.php 8464f33c…`, `paylist_apply.php
50670caa…`, `effect_outbox.php 685f1400…`,
`finance/in.php 28cee128…` + `cust/in.php 4f3a2d2a…` (stub
410 tidak berubah). Wrapper host bersama identik persis di
kedua host dan sama dengan audit39. Backup `.bak` di luar
webroot kedua billing (rincian di bukti poin 1/2/4, 3/5, dan
log deploy fix1020). Publish ke branch `fix/mvp-p1-legacy`
direktori `audit40/`; head sebelum publish
`2f7eb6e705412a08bfd897d4a7d790932dab2360`, head sesudah
publish diverifikasi dari remote dan dilaporkan terpisah
(berkas ini diterbitkan bersama source/bukti, jadi head final
tidak bisa ditulis di dalam berkas ini sendiri tanpa drift).

## Keputusan owner yang dibutuhkan

1. **Residual ledger dasar-saja kode-NULL/tanpa join >7 hari
   (utama).** deV2 279/282 baris, warganet 19/19 baris;
   event nominal-harapannya terbukti tetap lunas sesudah
   backfill (kasus E kedua billing). Owner memutuskan: bangun
   **lapis identitas permanen pelanggan+dasar di
   matcher/apply** (perubahan kode + harness + regresi
   tersendiri), atau **menerima residual ini** apa adanya
   untuk MVP dengan kesadaran `uncovered=0` hanya nominal
   turunan. Tanpa keputusan ini residual tidak diklaim
   tertutup.
2. **Indeks ledger produksi — pengajuan terpisah.** Indeks
   `idx_a40_*` baru terpasang staging. Owner menyetujui atau
   menunda DDL produksi per billing sesuai pengajuan tertulis
   di `audit40-p35.md` (cek indeks setara, backup di luar
   webroot, verifikasi host/DB/target, jendela
   maintenance/flock, EXPLAIN sebelum/sesudah + smoke,
   rollback `DROP INDEX`). Backfill klaim produksi juga
   pengajuan terpisah dengan dry-run peta lebih dulu.
3. **Migrasi outbox warganet wajib di paket produksi.**
   Kolom `source` + kunci unik `(source, log_id, kind)` pada
   `paylist_effect_outbox` warganet (migrasi idempotent
   `audit40/p124/migrate-outbox-source.php`) **wajib** ikut
   paket produksi **sebelum** kode manual kanonis warganet,
   kalau tidak `log_id` manual (= `payment.id`) bisa tabrakan
   kunci unik dengan baris log QRIS. Owner mengesahkan urutan
   migrasi-then-kode ini sebagai bagian paket produksi nanti;
   tidak ada produksi yang dijalankan pada tahap ini.

## NOT RUN / residual jujur

- **Render UI browser `history_proforma.php` warganet: NOT
  RUN.** Form POST + CSRF terverifikasi dari patch/spec/
  deploy/grep live dan `php -l`, bukan render halaman di
  browser. Simulasi browser UI tetap wajib sebelum klaim UI
  selesai.
- **Produksi (indeks, backfill, migrasi outbox, kode),
  merge, pilot, capture, replay antrean lama: NOT RUN**,
  tidak diotorisasi. Semua perubahan staging saja.
- **D17 / response-loss Android pasca-commit: NOT RUN**
  (tetap BLOCKED seperti tahap sebelumnya, tidak
  dipaksakan). **D19 rotasi kredensial produksi:
  owner-handled**, tidak disentuh.
- Residual lain yang tetap terbuka: scope tenant warganet =
  registry router instalasi (penugasan router per-user butuh
  perubahan skema/keputusan terpisah); WA manual tidak
  teruji kirim (fixture tanpa nomor HP, hanya antrean
  MikroTik terverifikasi — jalur enqueue WA sama, worker
  tidak dijalankan atas fixture); root host/container yang
  menulis langsung di luar entrypoint kanonis tidak bisa
  dicegah fence; legacy collision/cross-channel/evidence
  hold tetap terbuka; heuristik ledger legacy selain residual
  utama di atas tetap batas pindai 7 hari untuk baris tanpa
  klaim turunan.

Mohon **re-audit independen** atas kelima poin + regresi
konsolidasi + dua temuan regresi (fix1020, cleanup x4c) di
atas, termasuk keputusan atas residual dasar-saja kode-NULL.
Tanpa GO/merge/produksi/pilot/capture sampai owner
memutuskan.
