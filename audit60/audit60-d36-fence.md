# Audit60 Pekerja B — KPI kohort eligible + D36 deadline/tenant + fence deferred + 158 klaim (staging saja)

Tanggal: 15 Desember 2026, ±08:37–08:50 WIB. **Status: PARTIAL /
RELEASE HOLD.** Acuan review `7719329178` dan keputusan owner
`7719960275` poin 4 (KPI), 5 (D36), 6 (fence deferred), 7 (158
klaim). Staging saja: warganet laptopgrt2 (`warganet-staging`
:3110) dan deV2 stbjkt (`deV2` :4600), SSH cloudflared kunci
`muse_bridge`, `UserKnownHostsFile` eksplisit, skrip sebagai
berkas, `.bak` di luar webroot `/root/backup-audit60-20261215/`
kedua host sebelum berkas staging diubah, mode berkas aplikasi
644. Tanpa produksi, merge, pilot, capture, replay, kirim live,
secret, atau publish/posting. Log 918/919/920 kedua billing
dilestarikan `logged`, amount NULL, `applied_at` NULL,
rematch_count 0 di awal dan akhir. Antrean akhir warganet
effect 0/alert 38, deV2 effect 0/alert 42 (tidak di-flush
pekerja ini). B14/CAPTURE tetap false.

**Hasil persis: KPI harness 10 PASS / 0 FAIL kedua billing
(kohort eligible 60/60 auto-settle kedua billing); D36 harness
36/0 kedua billing; fence fixture terisolasi 24/0 kedua
billing.** Run KPI deV2 pertama gagal fixture (tabrakan ID
pelanggan residue harness lain, FK pemasukan; log
`harness-kpi-dev2-run1-fail.log` disimpan, basis ID fixture
digeser per-RUN lalu 10/0). Aktivasi fence steady-state `min=2`
**NOT RUN** (tetap min=1, epoch warganet 3, deV2 2). Insiden
158 klaim **FAIL dipertahankan**, tanpa akses sumber apa pun
(§4, berhenti di rencana sesuai keputusan 7).

Alat (`audit60-b-work/`, SHA-256): `patch-a60.py` `7add1692…`,
`migrate-a60.php` `9b8d9631…`, `harness-a60-d36.php`
`7cbaacc7…`, `harness-a60-kpi.php` `b900fc83…`,
`fence-fixture-a60.sh` `17856944…`, `writers60.sh`
`33c0ccbe…`; log di `audit60-b-work/logs/`. Berkas aplikasi
akhir: warganet `payment/kode_unik_alloc.php` `de17092b…`
(sebelumnya `811b05be…` audit59), deV2 `bayarQR/qris_match.php`
`bc05b065…` (sebelumnya `79fcfe65…`), `php -l` bersih, smoke
root 302 + notify GET 405 kedua billing.

## 1. KPI staging kohort sintetis eligible + throughput manual (keputusan 4)

Definisi **eligible ditetapkan sebelum run** dan tertulis di
header harness: kandidat UNPAID berkode unik, generasi alokasi
lahir sebelum event, nominal persis expected dan unik
(prakondisi tanpa kandidat/klaim/hold lain; tabrakan nominal
pra-eligible digeser dan dihitung terpisah, hasil run ini 0),
`notif_time` tepercaya dan terbaru (event 5–50 menit lalu,
`received_at` sekarang). Null-rate historis staging (warganet
2995/3106, deV2 1628/1781 log tanpa `notif_time`) **tidak**
dipakai sebagai estimasi produksi; angka itu hanya dicatat
sebagai konteks beban karantina, bukan penyebut KPI.

| Billing | Eligible | Auto-settle | Karantina | Loss/wrong/unproven | Double (rematch ulang) |
|---|---|---|---|---|---|
| warganet | 60 | **60 (100,00%)** | 0 (0,00%) | 0/0/0 | 0 dari 60 |
| deV2 | 60 | **60 (100,00%)** | 0 (0,00%) | 0/0/0 | 0 dari 60 |

Target owner auto-settle ≥95% dan karantina ≤5% **terpenuhi
pada kohort sintetis eligible ini**, nol loss/double/wrong/
unproven-release (matched invoice selalu invoice yang
dimaksud, pemasukan tepat 1, masa tepat 30 sesudah rematch
ulang seluruh kohort). Latensi rematch: warganet p50 115,6 ms,
p95 435,3 ms, maks 756,5 ms (wall kohort 13,79 dtk); deV2 p50
275,0 ms, p95 543,6 ms, maks 2.885,9 ms (wall 31,90 dtk;
beban box staging saat run).

Kejujuran statistik: kohort ini bersih menurut konstruksi
(event tepercaya, nominal unik), jadi 100% **bukan** estimasi
produksi dan bukan izin pilot. Interval Wilson 95% untuk
60/60 adalah 93,98–100% per billing (gabungan 120/120:
96,90–100%; karantina 0/60 batas atas 6,02%), sehingga satu
billing saja belum membuktikan laju populasi ≥95%. Kohort
berikutnya yang lebih besar dan lebih beragam (event terlambat,
nominal berulang antar-kanal, kandidat EXPIRED dalam retensi)
perlu disepakati sebelum angka KPI dipakai untuk keputusan
pilot; keamanan tidak dilonggarkan untuk mengejar angka.

**Kohort tidak-eligible + throughput manual** (diukur terpisah,
bukan penyebut KPI): 20 event `notif_time` kosong per billing
seluruhnya masuk karantina terlihat durable (20/20, alasan
`notif_time kosong`), lalu manual release berbukti
(force-match) tepat sekali 20/20 kedua billing, pengulangan
tanpa kredit kedua. Waktu sistem manual release: warganet
total 1,93 dtk, p50 64,7 ms/item, maks 261,2 ms; deV2 total
5,24 dtk, p50 250,6 ms/item, maks 265,0 ms. Kapasitas sistem
turunan (±37.292 item/jam warganet, ±13.731 item/jam deV2)
**bukan** kapasitas operator: bottleneck review adalah waktu
manusia memeriksa bukti, yang **NOT RUN** di sini. Yang
terbukti hanya sisi sistem target review ≤24 jam (visibilitas
antrean durable + release sistem dalam hitungan detik);
pemenuhan SLA review manusia ≤24 jam belum terukur dan
membutuhkan pengukuran operator nyata pada antrean staging
dengan persetujuan owner. Fixture KPI bersih sesudah cleanup
(sisa 0 kedua billing).

## 2. D36 snapshot deadline + config efektif saat expiry + tenant (keputusan 5)

Terpasang kedua billing (migrasi `migrate-a60.php` idempoten;
tabel baru `paylist_retention_config_history` dan
`paylist_merchant_tenant`, riwayat di-seed hanya dari config
kini apa adanya — 2 baris per billing — tanpa mengarang
riwayat masa lalu; trigger fence untuk kedua tabel baru):

- **Riwayat config efektif append-only:** `set_retention`
  menulis baris riwayat (merchant, versi, days,
  `effective_from_utc`) dalam transaksi yang sama dengan
  perubahan config.
- **Deadline = `expired_at` UTC + days versi yang efektif
  PADA `expired_at`** (`*_d36_retention_config_at`:
  `effective_from_utc <= expired_at`, versi tertinggi),
  disnapshot immutable seperti audit59. `mark_expired` kini
  menerima `expired_at` eksplisit (transisi tertunda) dan
  `merchant_id` otoritatif by-ID; masa depan/invalid/merchant
  tak terdaftar ditolak. Tanpa bukti config yang menutupi
  `expired_at` (termasuk merchant yang config pertamanya baru
  efektif sesudah expiry — tidak jatuh ke default karangan):
  transisi ditolak fail-closed.
- **Backfill** (`*_d36_backfill_deadline`) untuk baris EXPIRED
  lama tanpa deadline hanya memakai config efektif pada
  `expired_at` baris itu; config kini yang lebih panjang tidak
  memanjangkan (tanpa perpanjangan retroaktif), backfill kedua
  ditolak, dan tanpa riwayat yang menutupi baris **held tanpa
  deadline lestari**. Baris held existing tidak berubah:
  warganet 1, deV2 2 (EXPIRED berkode 5/6, berdeadline 4/4,
  awal dan akhir sama).
- **Caller by-ID konfigurasi billing terautentikasi + tenant:**
  `paylist_merchant_tenant` mengikat `merchant_id` ke
  `tenant_key` dari konfigurasi billing yang sudah
  diautentikasi pemanggil (sesi/router/mitra, bukan input
  pelanggan). `*_d36_merchant_id_from_billing_config` hanya
  mengembalikan ID bila tepat satu binding (tak terikat/ambigu
  fail-closed). `*_d36_propagate_invoice_merchant` adalah jalur
  pembuat invoice meneruskan ID otoritatif itu ke snapshot
  invoice; label invoice yang resolve ke merchant lain =
  tolak lintas-tenant, snapshot existing beda tenant tidak
  ditimpa. `*_d36_snapshot_merchant_by_id_tenant` mewajibkan
  binding tenant cocok dengan merchant yang diminta.

Teruji harness kedua billing (36/0; effective riwayat fixture
digeser ke masa lalu sesudah `set_retention` nyata untuk
mensimulasikan riwayat yang sudah berjalan — jalur baca,
transisi, dan backfill yang diuji nyata): boundary persis
deadline (deadline−1 eligible+held, tepat deadline tidak,
retire deadline−1 ditolak dan tepat deadline berhasil,
`expired_at` persis eligible dan −1 detik tidak); transisi
tertunda expired 10 hari lalu dengan config 7→90 menghasilkan
deadline expired+7 bukan +90; boundary effective persis
(config baru pada detik effective, config lama 1 detik
sebelumnya); backfill dari riwayat tanpa perpanjangan +
backfill kedua ditolak; tanpa riwayat menutupi backfill dan
mark_expired ditolak, held lestari; tenant sah propagasi
berhasil, lintas-tenant/by-ID tenant salah/label tenant
lain/snapshot existing beda/tenant ambigu/tak terikat semua
ditolak fail-closed. Registry/alias fixture tertinggal
append-only (registry warganet 36→42, deV2 23→29; alias
41→47, 25→31); config/riwayat/tenant fixture dibersihkan,
sisa config 2 baris per billing seperti awal.

Batasan jujur: fungsi propagasi + otorisasi tenant terbukti,
tetapi **berkas pembuat invoice nyata belum memanggilnya**
(inventaris §3: 18 berkas pembuat invoice warganet, 9 deV2,
semuanya masih label `nama_mitra`/`router`) dan tabel tenant
nyata masih kosong. Menghubungkan caller nyata sebelum binding
tenant di-seed dari konfigurasi billing terautentikasi akan
fail-closed dan memutus pembuatan invoice staging, jadi urutan
yang aman: owner menyetujui pemetaan tenant→merchant, seed
binding, lalu wiring caller per berkas dengan harness
checkout/cron. Itu pekerjaan lanjutan terpisah, bukan klaim
selesai di sini. Port produksi tetap otorisasi terpisah.

## 3. Fence deferred: inventaris writer, least privilege, kredensial lama (keputusan 6)

Inventaris entrypoint writer nyata pola eksplisit yang sama
dengan audit59 (INSERT/UPDATE/DELETE tabel moneter di webroot
staging; daftar penuh + sha256 12 + mtime + tabel per berkas di
`logs/writers-wg.log` dan `logs/writers-dev2.log`):

| Billing | Writer | Gen2 (`paylist_writer_version`) | Belum gen2 |
|---|---|---|---|
| warganet | 57 | 5 (`paylist/paylist_apply.php`, `paylist/paylist_match.php`, `payment/Tripay.php`, `payment/kode_unik_alloc.php`, `payment/status-handler.php`) | 52 |
| deV2 | 43 | 3 (`bayarQR/callback_alloc.php`, `bayarQR/qris_apply.php`, `bayarQR/qris_match.php`) | 40 |

Sebaran belum-gen2 per area — warganet: cust 8, member 7,
cron 6, finance 6, mitra 5, task 4, payment 3, root 3, regist
2, wa 2, addons/topup/voucher masing-masing 1, paylist 3;
deV2: cust 7, finance 7, bayarQR 4, cron 4, functions 4,
member 4, task 4, root 2, regist 2, addons/payment
masing-masing 1. Pembuat invoice (INSERT payment/proforma):
warganet 18 berkas (`bayar+midtrans.php`, `cron/proforma.php`,
`cust/add_cust.php`, `cust/change_package.php`,
`finance/bill_addproforma.php`, `member/index1.php`,
`member/index_old.php`, `member/payment.php`,
`member/payment_midtrans.php`, `member/payment_tripay.php`,
`mitra/bayar_tagihan.php`, `mitra/index.php`,
`mitra/insert.php`, `proforma.php`, `regist/index.php`,
`regist/proses_registrasi.php`, `topup/insert.php`,
`voucher/voucher_user.php`); deV2 9 berkas (`bayar.php`,
`bayar_old.php`, `cron/cronetter.php`, `cust/add_cust.php`,
`member/index1.php`, `member/payment.php`,
`member/payment_tripay.php`, `regist/index.php`,
`regist/proses_registrasi.php`). Versi file tiap writer
tercatat hash+mtime di log inventaris, jadi perubahan sesudah
inventaris ini terdeteksi sebagai hash beda.

Kredensial runtime nyata staging masih **`ALL PRIVILEGES`**:
deV2 `dev2_stg@%` ALL pada DB `deV2`; warganet
`warganet_stg@172.%` ALL pada `warganet_staging` **dan**
sepuluh DB `dryrun_rb*` (temuan least-privilege tambahan:
runtime staging tidak membutuhkan ALL di DB dryrun). Pemisahan
peran steady-state belum terpasang; aktivasi `min=2` **NOT
RUN** dan tidak dilakukan (keputusan 6 DEFERRED).

Uji peran di **fixture terisolasi** `a60_fence_fixture` (DB,
role, user khusus dibuat lalu dibuang; password acak hanya di
env proses; fence fixture min=2, steady-state tidak disentuh),
**24/0 kedua billing**: peran lama SELECT-saja ditolak
privilege INSERT pemasukan/UPDATE PAID/INSERT riwayat config
**termasuk sesudah menyetel `@paylist_writer_version=2`**;
runtime tanpa writer version ditolak `FENCED-ROLLBACK`,
dengan versi 2 jalur terotorisasi jalan (INSERT pemasukan,
UPDATE invoice PAID, INSERT alias, INSERT riwayat config);
runtime SELECT tenant binding jalan tetapi INSERT tenant
ditolak (operator/migrasi saja), runtime tidak bisa menurunkan
fence, DDL CREATE/DROP, DROP TRIGGER, atau GRANT; peran
migrasi DDL + kelola fence + INSERT tenant jalan; fixture
DB/user/role terverifikasi dibuang.

Rencana least-privilege steady-state (belum dieksekusi,
menunggu owner): (1) peran runtime baru per billing dengan DML
hanya tabel yang benar-benar ditulis entrypoint gen2 + SELECT
fence/tenant, tanpa DDL/GRANT dan tanpa akses DB dryrun;
(2) peran migrasi terpisah dipakai hanya jendela migrasi,
kredensialnya tidak ada di konfigurasi aplikasi; (3)
kredensial lama dipisahkan: sesudah runtime baru terbukti,
kredensial lama diturunkan SELECT-saja lalu dicabut, bukan
dipakai bersama; (4) tutup inventaris 52/40 writer belum-gen2
(gen2 atau pengecualian tertulis per berkas, termasuk berkas
lama/duplikat seperti `*_old.php` yang mungkin mati — status
hidup/matinya perlu bukti akses, bukan asumsi); (5) uji
manual/checkout/cron terautentikasi pada min=2 di staging;
(6) keputusan aktivasi min=2 per billing. Batasan: kode lama
diuji pada predikat SQL + privilege perannya di fixture, bukan
menjalankan berkas apply lama utuh.

## 4. 158 klaim — rencana investigasi read-only, FAIL dipertahankan (keputusan 7)

Sesuai keputusan 7, sumber dan jendela harus disepakati
**dahulu** sebelum akses apa pun. Pekerja ini **tidak mengakses
sumber apa pun** (backup tidak dibuka/dicari/diterima/
dipulihkan, tanpa restore/delete) dan berhenti di rencana
berikut untuk disepakati owner:

- **Fakta yang dipertahankan:** purge orphan audit56 menghapus
  109 klaim event warganet + 49 deV2 = 158 klaim tanpa digest
  per baris/namespace/daftar amount-log_id sebelum
  penghapusan; provenance per baris bahwa ke-158 klaim itu
  fixture **FAIL dan tidak terpulihkan dari bukti yang
  tersisa**. Hasil investigasi apa pun tidak mengubah catatan
  FAIL ini; paling jauh menambah bukti terpisah.
- **Sumber yang diusulkan untuk disepakati (pilih salah satu
  atau sebutkan lain):** (a) snapshot/backup DB staging
  warganet + deV2 dari sebelum purge audit56, (b) salinan
  tabel klaim pada DB dryrun/rehearsal yang owner tunjuk,
  (c) log harness audit56 yang tersimpan di workspace bila
  owner menganggapnya sumber sah. Tanpa penunjukan eksplisit,
  tidak ada sumber yang dianggap terotorisasi.
- **Jendela yang diusulkan:** hanya baris klaim dengan
  `created_at`/timestamp dalam rentang run audit56 yang owner
  sebutkan tanggal-jamnya (WIB), dibaca read-only, tanpa
  menulis ke DB staging/produksi, tanpa restore.
- **Keluaran yang disepakati:** hitungan baris per billing,
  digest SHA-256 per baris atas kolom identitas (bukan isi
  sensitif), pencocokan namespace fixture, dan kesimpulan
  provenance per kelompok — dilaporkan apa adanya termasuk
  bila tidak cocok.
- **Penghentian:** bila sumber/jendela tidak jelas atau akses
  membutuhkan kredensial di luar yang owner sediakan, berhenti
  dan laporkan; tidak mencari sumber alternatif sendiri.

Menunggu owner: setujui sumber + jendela di atas (atau terima
FAIL provenance tertulis sebagai residual permanen).

## Residual / keputusan owner

1. KPI: kohort eligible sintetis 60/60 kedua billing memenuhi
   target pada kohort itu; bukan estimasi produksi/pilot.
   Kohort lebih besar/beragam + pengukuran review manusia
   ≤24 jam menunggu persetujuan owner.
2. D36: seed binding tenant→merchant dari konfigurasi billing
   terautentikasi + wiring 18/9 berkas pembuat invoice +
   port produksi adalah otorisasi terpisah. Held tanpa
   deadline warganet 1, deV2 2 lestari sampai ada riwayat
   config yang menutupi expiry-nya atau keputusan operator.
3. Fence: aktivasi min=2 + peran least-privilege pada
   kredensial nyata + pencabutan ALL runtime (termasuk DB
   dryrun warganet) sesudah inventaris 52/40 ditutup; NOT RUN.
4. 158 klaim: FAIL dipertahankan; investigasi hanya sesudah
   owner menyepakati sumber + jendela §4.
5. Merge/pilot/capture/deploy produksi/replay/kirim live:
   tidak diotorisasi, tidak dilakukan. **PARTIAL / RELEASE
   HOLD**; B14/CAPTURE tetap false. Tidak ada publish/post
   GitHub.
