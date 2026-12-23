# Audit41 deV2 — karantina legacy, ikatan invoice manual, P1 (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT PR #8
`7650376007` + follow-up `7650906932` (PARTIAL / RELEASE HOLD,
head `8eb8496c`). **Lingkup:** STAGING deV2 saja (stbjkt, container
`deV2` :4600, DB terisolasi). Tanpa produksi, warganet, merge,
pilot, capture, replay antrean lama. Log 918/919/920 tidak disentuh
(hash state sama di semua tahap:
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`,
tetap `logged` 3/3). Klaim nonfixture utuh: hash+count
`6794358ca64ac3547fa0aeeb7228587080e55046c8c008f0bd171885e5701dee:73`
sebelum dan sesudah seluruh drive + regresi (assert hash baris
klaim nonfixture, bukan count saja; cleanup hanya kepemilikan
fixture eksplisit idtrx/dedupe/pelanggan/router/user/operation
proforma fixture, `log_id=0` tidak pernah dianggap fixture).
Status keseluruhan tetap **PARTIAL / RELEASE HOLD**; berkas ini
bagian deV2 untuk koordinator publish+posting, bukan GO.

Catatan basis: source live deV2 saat mulai sudah memuat pekerjaan
"notif 2 penerima" 12 Des 18:25 WIB (`functions/kontak.php`,
target outbox per penerima) yang berbeda dari snapshot audit40 di
`finance/in.php`, `bayarQR/qris_apply.php`, `bayarQR/effect_outbox.php`.
Patch Audit41 dibangun di atas basis live itu dan mempertahankannya
persis (diff terverifikasi sebelum patch; SHA basis di tabel bawah).

## Hasil ringkas

| Drive | Hasil |
|---|---|
| Audit41 terarah (setup/legacy/manual/P1/cleanup) | 70 PASS, 0 FAIL |
| Regresi D20 | 170 PASS, 0 FAIL |
| Regresi Audit35-cross x4c deV2 | 108 PASS, 0 FAIL |
| Regresi Audit34-MT | 100 PASS, 0 FAIL |
| Rerun audit39-p0 deV2 | 51 PASS, 0 FAIL (2 ekspektasi residual lama diperbarui, lihat bawah) |
| Rerun audit39-p1 stub D21 deV2 | 69 PASS, 0 FAIL |
| Rerun ringkas audit40 poin 1/2/4 deV2 | 18 PASS, 0 FAIL |
| Rerun ringkas audit40 poin 3/5 deV2 | setup 8, replay 13, cleanup 4, verify uncovered=0 |
| Simulasi UI history_proforma | render 5 PASS + Playwright klik 1 PASS, pageerror 0 |

Run gagal pertama dipertahankan di log kerja: drive pertama
`legacy` fatal `apply_note` terlalu panjang (note karantina
>255 char) dan mode `p1` salah alias SQL harness; keduanya
diperbaiki (note dipotong `mb_substr(...,0,255)`), redeploy
`qris_match.php` saja, rerun drive penuh 70/0. Rerun audit39-p0
pertama 49 PASS 2 FAIL: dua FAIL adalah ekspektasi lama
"residual >7 hari tidak menahan" yang kini memang harus
menahan; ekspektasi salinan regresi diperbarui eksplisit ke
perilaku Audit41 lalu rerun 51/0.

## 1) P0 legacy — karantina ambiguitas permanen

Cakupan per baris + kelas (ledger manual >7 hari, agregat tanpa
data pribadi; bukan `uncovered=0` saja):

| Kelas baris legacy | Baris | Penanganan settlement otomatis |
|---|---:|---|
| Ter-join berkode (`kode_unik` ada) | 3 | Nominal turunan (tagihan persis + nominal harapan) ter-backfill klaim; event nominal persis/harapan karantina permanen |
| Ter-join kode-NULL | 176 | Kelas `pelanggan+dasar-kode-null`: karantina permanen sebelum settlement |
| Tanpa join proforma | 103 | Kelas `pelanggan+dasar-tanpa-join`: karantina permanen sebelum settlement |
| **Total** | **282** | Residual kode-NULL/tanpa-join **279/282** kini ditolak settlement otomatis |

Implementasi (`bayarQR/qris_match.php`, `bayarQR/qris_apply.php`):

- `qris_manual_ledger_hold()` tidak lagi berjendela 7 hari.
  Pelanggan+dasar diperlakukan sebagai sinyal ambiguitas, bukan
  identitas unik: kecocokan pelanggan+dasar kandidat dengan baris
  ledger manual kode-NULL/tanpa join (berapa pun umurnya)
  mengkarantina event. Baris ter-join berkode dengan nominal
  harapan **berbeda** dari event tidak menahan (nominal lama
  diketahui berbeda, event bukan replay pembayaran itu; kode/fee
  berubah teruji lunas). Kelas lain: `nominal-manual-persis`,
  `nominal-harapan-proforma-manual`.
- Karantina di matcher (termasuk cabang >1 kandidat) dan penegak
  di apply sebelum settlement: baris log `logged` + suspected +
  catatan kelas/account, tanpa silent drop, tanpa `spent_of`.
- Bukti/klaim durable: tabel baru `qris_legacy_quarantine_claims`
  PK `(account, log_id, legacy_pemasukan_id)`, hash idtrx saja,
  status `quarantined`/`released`, hash kunci bukti + `released_at`.
  Scope merchant/akun = account pool settlement billing ini
  (`qris-pool`) di DB billing ini.
- Pelepasan atomik berbukti independen: force-match/resolve
  mengikat bukti unik (binding lama), apply memverifikasi ikatan
  log+proforma, menandai klaim karantina `released` terikat hash
  bukti **dalam transaksi settlement yang sama** (rollback
  membatalkan pelepasan), dan menanam klaim spent pelepasan.
  Bukti sama ditolak pakai ulang; replay sesudah pelepasan
  tertahan klaim spent nominal.
- Pembayaran berulang sah terjaga lewat pelepasan berbukti baru
  per pembayaran (teruji dasar sama bulan berikut lunas tepat
  sekali); tanpa bukti baru, recurring nominal/dasar sama tetap
  karantina — harga fail-closed yang disadari, bukan dedupe
  permanen pelanggan+dasar.

Uji legacy 23 PASS: kode-NULL joined -30 hari (matcher, rematch,
apply tanpa bukti, pelepasan, replay, bukti pakai ulang,
recurring bukti baru), tanpa-join -45 hari, kode berubah
(273→274 lunas; event nominal lama 273 karantina), dasar berubah
(lunas; dasar sama karantina), manual-first kode NULL lalu event
karantina, auto-first lalu manual kode NULL <10 menit 409 dan
sesudah 601 detik 200, konkuren dua log berbeda nominal sama +
legacy (keduanya karantina durable, satu pelepasan tepat satu
invoice, log lain tetap tertahan).

## 2) P0 retargeting manual finance/in.php

- Klien wajib `proforma_id` immutable eksplisit + `operation_key`
  (16–128 char). Form `finance/history_proforma.php` per baris
  UNPAID mengirim keduanya (operation_key acak 32 hex per render;
  double-submit form sama = kunci sama).
- Tabel baru `qris_manual_operations` PK hash operation_key:
  ikatan `(proforma_id, pelanggan, user, account)` di-commit
  **sebelum** settlement (fase A). Kunci sama ke invoice/
  pelanggan/user lain = 409 konflik, tidak pernah berpindah.
- Settlement (fase B) mengunci operation → proforma → klaim →
  pelanggan, memvalidasi target masih UNPAID + eligibel tanggal
  WIB + scope router; nominal/nama/layanan/tanggal turunan
  server dari baris terkunci. Target basi (sudah PAID jalur lain)
  ditolak 409 dan dicatat `rejected` berapa pun umur klaimnya,
  termasuk >601 detik; heuristik 600 detik tidak lagi bisa
  dipakai berpindah invoice. Invoice berikut yang masih UNPAID
  sesudah 601 detik tetap boleh dengan kunci baru (`exists-old`,
  pola audit40 dipertahankan).
- Replay kunci `settled` mengembalikan hasil sebelumnya persis
  (`replay=true`, idtrx sama) tanpa tulis uang/masa/poin baru —
  termasuk simulasi response loss klien staging (bukan Android).
  Replay `rejected` mengembalikan penolakan yang sama.
- Kode NULL: tidak ada klaim nominal harapan; manual memeriksa
  klaim jalur lain <600 detik atas pelanggan+dasar sama dalam
  rentang nominal harapan (409 dugaan ganda), dan event otomatis
  sesudah manual kode-NULL dikarantina lapis legacy permanen.
- POST-only 405, sesi 401, CSRF 403, izin finance eksplisit 403
  operator, scope router 404, field hack/override diabaikan —
  dipertahankan dari audit39/40 (grep: tidak ada pembacaan
  `override/force/force_manual/bypass_409` dari klien).

Uji manual 21 PASS: dua invoice UNPAID target kedua, replay
response-loss, retarget kunci sama 409, kunci baru target PAID
409 + replay penolakan, nominal/tanggal server, double-submit
konkuren kunci sama tepat satu settlement, retry sesudah commit
otomatis bersamaan 409 tanpa pindah, 601 detik target PAID tetap
409 dan invoice berikut 200, kode NULL + replay + retarget,
negatif 405/401/403/403/400/400.

Catatan perilaku: penolakan 409 <10 menit dicatat `rejected`
untuk kunci itu; operator memeriksa lalu memakai operation_key
baru (render ulang form) sesudah jendela/review. Operation yang
gagal transien (deadlock/lock-wait/1020 sesudah 3 retry) tetap
`bound` dan retry kunci sama melanjutkan target yang sama.

## 3) P1

- **Timezone:** `CURDATE()` di `finance/in.php` dihapus;
  eligibilitas `tanggal_terbit` dibandingkan dengan tanggal
  Asia/Jakarta eksplisit dari baris terkunci. Audit query
  eligibilitas jalur paylist: matcher jendela ledger sudah tanpa
  tanggal (permanen), apply tanggal ledger kini tanggal WIB dari
  `received_at` UTC (00:01 WIB tidak lagi tercatat hari UTC
  sebelumnya). Uji batas nyata: DB sesi UTC, instanta
  2026-12-12 17:01 UTC = 2026-12-13 00:01 WIB; query bound WIB
  memasukkan invoice terbit 2026-12-13, query tanggal UTC
  mengecualikan; invoice terbit besok WIB manual 404, terbit
  hari ini WIB 200. Grep: tidak ada `CURDATE()` eksekusi di
  `finance/in.php`/`qris_match.php`/`qris_apply.php` (hanya
  komentar).
- **Lock order + fix1020:** manual operation → proforma → klaim
  → pelanggan selaras apply log → proforma → klaim → pelanggan;
  tidak ada jalur mengunci pelanggan sebelum proforma/klaim.
  Manual retry transaksi utuh maks 3 untuk 1213/1205/1020 sesudah
  rollback eksplisit; ikatan operation sudah commit sehingga
  retry tidak retarget. Apply: baca pra-transaksi autocommit,
  di dalam transaksi kunci log `FOR UPDATE` dulu (current read),
  lalu proforma, klaim insert, pelanggan. Uji contention campuran
  manual vs auto invoice sama konkuren: tepat satu settlement,
  invoice berikut UNPAID, tanpa retarget.
- **Scope registry:** deV2 sudah ACL scoped per-pengguna
  (`users.router` daftar router/`All` eksplisit), bukan
  installation-wide. Uji dua router valid: finance router-A ke
  pelanggan router-B 404, finance router-B ke router-B 200,
  sebaliknya 404, super `All` eksplisit 200.
- **Migrasi outbox deV2: NOT APPLICABLE** dengan bukti: unique
  outbox deV2 sudah bentuk akhir
  `uq_effect_source_log_kind_target (source,log_id,kind,target)`,
  tidak ada swap unique yang tertunda. Migrasi Audit41 hanya dua
  tabel baru `CREATE TABLE IF NOT EXISTS` + verifikasi
  kolom/indeks sesudah tiap langkah, dijalankan dua kali
  idempoten di bawah singlewriter lock + intent (quiesce writer
  cron/deploy). Simulasi crash di tiap langkah DDL: **NOT RUN**
  (desain idempoten create-if-not-exists, aman diulang).
- **WA gateway fail-closed:** `effect_outbox.php` tidak lagi
  fallback ke gateway live bila env hilang; alert WA di
  `qris_match.php` tidak lagi hardcode gateway live. Keduanya
  wajib env stub terisolasi `PAYLIST_WA_STUB_URL` (atau
  `NOTIF2_WA_URL` lama) berhost loopback/RFC1918/sink internal
  (`kontak_wa_stub_endpoint()`); env hilang/invalid/host
  publik/gateway live = gagal tanpa curl, baris retry terbatas.
  Uji: hilang/invalid/live/publik ditolak, stub loopback valid,
  executor + alert tanpa env gagal fail-closed, executor ke stub
  HTTP loopback nyata sukses tercatat di stub. Tanpa kirim live.
  Residual: helper lama `kontak_wa_endpoint()` masih dipakai
  cron/cust di luar jalur paylist dengan fallback live; tidak
  diubah tahap ini agar tidak mematahkan pemanggil itu.

## Deploy + SHA

Deploy singlewriter staging (lock bersama + intent, backup `.bak`
di luar webroot `/usr/local/app/deV2/backup-audit41-20261212/`,
`php -l` www-data, smoke `bayar.php` 200, auth probe notify 401).
Migrasi tabel baru sebelum deploy kode, di bawah lock yang sama.

| Berkas | SHA basis live | SHA live Audit41 |
|---|---|---|
| `bayarQR/qris_match.php` | `8e432b36c2b5…` | `b8fb949383ee4cad57c4ed866c7f27d3507584f591e98654feb97c50c7d23ba5` |
| `bayarQR/qris_apply.php` | `a66290bb7147…` | `2786a2a9eb47130a74d5a717fd97e1171d653ad6df1507d89f0270a2fd7ec834` |
| `bayarQR/effect_outbox.php` | `64f5151d8a3f…` | `7df38d92af189658d1f6df5f5d2c20447f47e62876fe7a46f1afd8cd7178ffb6` |
| `finance/in.php` | `259e39a2841f…` | `6eda9d4ff6566578cad6c653e11c4b79cedb2ab809d395bf9a64c2fa552ef754` |
| `finance/history_proforma.php` | `2f4118688cda…` | `4c35ed937ce9629c92f29862904228cde5f6a5082a4300540dc751a4a7674b93` |
| `functions/kontak.php` | `28d2a5e81aea…` | `47c5104e67ede2f6e9da25084db4f96f7b72506ef35ea72f5531429dcbefd074` |

Perintah utama (host stbjkt, staging saja): upload tar ke
`/tmp/a41-deploy`, `bash deploy-dev2.sh` (lint + migrasi x2 +
singlewriter spec SHA), `bash drive-dev2.sh` (state/setup/legacy/
manual/p1/HTTP/grep/cleanup/state), regresi dari
`/tmp/a41-regress/regress/...` (D20 `drive-a36d20-dev2.sh test`,
x4c `drive-a35x4c-dev2.sh test`, A34-MT `drive-dev2.sh test`,
a39p0 `drive-dev2.sh`, a39p1 `drive-a39.sh deV2 ... dev2`,
a40p124 `drive-dev2.sh`, a40p35 `drive-ringkas.sh`), simulasi UI
render + `node --check` inline + Playwright file:// klik
dropdown/Edit (fungsi tetangga), pageerror 0. Source berubah
teredaksi + harness/migrasi/runner + salinan regresi di
`audit41-src/dev2/` untuk publish koordinator. Tanpa posting
GitHub/push dari tahap ini.

Keadaan akhir: fixture 0, outbox/prov 0, klaim total 73,
P998 PAID/330/10/2027-11-06 utuh, fence host/container absen,
intent absen.

## NOT RUN / residual jujur

- **Produksi, merge, pilot, capture, replay antrean lama: NOT
  RUN**, tidak diotorisasi. Paket produksi kelak wajib membawa
  migrasi dua tabel baru sebelum kode manual/karantina, dan
  keputusan owner atas karantina recurring (operator melepas
  berbukti per pembayaran) serta env stub WA (worker produksi
  butuh konfigurasi endpoint eksplisit bila kode fail-closed ini
  diporting; staging tidak boleh fallback live).
- **D17 response-loss Android pasca-commit: NOT RUN** (tetap
  BLOCKED; yang teruji simulasi klien staging). **D19 rotasi
  kredensial produksi: owner-handled**, tidak disentuh.
- Crash tiap langkah DDL migrasi tabel baru: **NOT RUN**
  (idempoten + rerun teruji). WA/email kirim live: **NOT RUN**
  (stub loopback saja; email tidak diubah tahap ini).
- Residual: recurring sah dasar/nominal sama tetap karantina
  sampai dilepas berbukti baru; helper WA lama cron/cust masih
  fallback live di luar jalur paylist; root host/container yang
  menulis langsung di luar entrypoint kanonis tidak bisa dicegah
  fence; legacy collision/cross-channel/evidence hold lain tetap
  terbuka sesuai audit.

Mohon re-audit independen atas bagian deV2 ini. Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan.
