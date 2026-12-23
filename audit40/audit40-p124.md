# Audit40 poin 1, 2, 4 — Manual tunai kanonis warganet, tanggal WIB eksplisit, 409 tanpa override (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** keputusan owner 12 Des 2026
17:12 WIB poin 1, 2, 4 (dari lima keputusan audit39); audit39 selesai
(head `2f7eb6e7`, bundle PR #8 `7649675514`). **Lingkup:** STAGING
kedua billing saja — deV2 (stbjkt, container `deV2` :4600) dan
warganet staging (laptopgrt2, container `warganet-staging` :3110).
Tanpa produksi, merge, pilot, capture, replay antrean lama. Log
918/919/920 tidak disentuh (tetap `logged` 3/3 kedua billing di
semua tahap). Status keseluruhan tetap **PARTIAL / RELEASE HOLD**;
re-audit independen diminta. Tanpa posting GitHub/publish branch —
koordinator yang menggabungkan.

Bahan: `audit40-harness-p124/` (patch `patch-a40.py`, salinan live
basis `live-wg/`+`live-dev2/`, hasil patch `patched-wg/`+
`patched-dev2/`, harness/runner/drive kedua billing, spec deploy,
migrasi outbox, runbook, log mentah di `logs/` termasuk run gagal).

## Hasil

| Drive | Hasil |
|---|---|
| Warganet setup+auth+window+tanggal+cleanup | **49 PASS, 0 FAIL** (2+29+7+4+7) |
| deV2 setup+tanggal+window+cleanup | **18 PASS, 0 FAIL** (2+7+4+5) |
| HTTP stub/rute | warganet 410/410/405/401, deV2 410/410/405/401 sesuai harap |
| Grep override | tidak ada pembacaan field override/force dari klien di kedua billing |
| php -l www-data | bersih semua berkas berubah + harness/runner |
| Deploy | singlewriter+fence+ack, smoke 200, auth probe notify 401, kedua billing |

Run gagal dipertahankan: `logs/drive-wg-run1.log` (fixture users
kurang kolom `saldo` NOT NULL — kegagalan harness, bukan endpoint;
auth negatif yang tidak butuh user fixture tetap lulus, sisanya
403 karena user tidak ada). Fixture diperbaiki, run final bersih.
Fixture dibersihkan 0 kedua billing; keadaan akhir outbox/prov 0,
kontrol P997 ISOLIR/0/0 dan P998 PAID/330/10/2027-11-06 utuh,
fence host/container absen (terverifikasi sesudah tick cron alami
warganet pasca-deploy).

## Poin 1 — Jalur kanonis manual tunai warganet

Rute baru yang jelas: **`finance/manual_in.php`**. Jalur lama tak
aman `finance/in.php` + `cust/in.php` **tetap stub 410** tanpa tulis
apa pun (terverifikasi HTTP). Porting pola deV2 `finance/in.php`:

1. **POST saja** — metode lain 405 (`Allow: POST`).
2. **Sesi wajib** — tanpa sesi 401.
3. **CSRF wajib** — token hilang/invalid 403 (`hash_equals` atas
   `$_SESSION['csrf_token']`, pola `paylist_rematch.php` warganet).
4. **Izin finance eksplisit dari DB** — role dibaca ulang dari tabel
   `users`; hanya `super administrator`/`administrator`/`finance`,
   operator ditolak 403 `forbidden_finance_role`.
5. **Scope tenant/router** — router pelanggan wajib terdaftar di
   tabel `router` instalasi; di luar registry dijawab 404 (tidak
   bisa dibedakan dari id tidak ada). Catatan jujur: tabel `users`
   warganet tidak punya penugasan router per pengguna (beda dari
   deV2), jadi scope-nya registry router instalasi, bukan per-user.
6. **Klien hanya mengirim id pelanggan** (+ `csrf_token`). Nama,
   layanan, nominal (dasar payment), tanggal diturunkan server dari
   baris payment/pelanggan terkunci `FOR UPDATE`; field hack
   nama/layanan/`tagihan=1`/backdate diabaikan teruji.
7. **Klaim spent manual-ledger atomik di transaksi yang sama**
   (`paylist_manual_claim_plant` di `paylist_match.php`): baris
   kunci nominal `FOR UPDATE` (kunci yang sama dengan
   `paylist_claim_spent` di apply, menyerikan lomba manual vs
   otomatis), klaim `identity_key='manual-ledger:<payment_id>'`,
   `log_id=0` atas nominal harapan (dasar + fee 0,7% + kode unik).
   Kode unik NULL: `kode-unik-null` tanpa klaim; lapis ledger
   manual 7 hari (`paylist_manual_ledger_hold`, port deV2 Audit38:
   nominal persis / nominal harapan / identitas pelanggan+dasar)
   menahan event-nya di matcher dan apply. Pelepasan manual
   berbukti yang belum terkonsumsi melewati penjaga ledger.
8. Settlement satu transaksi: klaim payment UNPAID→PAID
   (`metode='manual'`, penjaga affected-rows), ledger `pemasukan`
   `tipe_payment='manual'`, masa aktif dari `pppoe` (default 30),
   poin dari `poin_status` status lama terkunci, bonus mitra pola
   apply, efek luar diantrikan outbox. Retry transaksi utuh maks 3
   percobaan untuk deadlock 1213/lock-wait 1205 (pola Audit39).
9. **Outbox `source`**: `paylist_effect_outbox` warganet belum
   punya kolom `source` (deV2 sudah), sehingga `log_id` manual
   (= `payment.id`) bisa tabrakan kunci unik dengan baris log QRIS.
   Migrasi staging di bawah flock singlewriter + intent (outbox 0
   baris): tambah `source ENUM('qris','manual') DEFAULT 'qris'`,
   kunci unik `(source, log_id, kind)` menggantikan
   `(log_id, kind)` — persis pola deV2. `paylist_effect_enqueue`
   dan `paylist_mikrotik_prov_create` menerima `source` (bawaan
   `qris`, pemanggil lama tidak berubah); dedupe WA manual
   `wg:effect-manual-<payment_id>-wa` dan cek terkirim serta
   requeue MikroTik kini sadar-source. Log migrasi:
   `logs/migrate-wg.log` + salinan di backup dir host.
10. **Pemanggil UI diperbarui**: `finance/history_proforma.php`
    teks "Bayar manual nonaktif" diganti form POST ke
    `manual_in.php` + `csrf_token` sesi, hanya id pelanggan, tampil
    untuk role finance (super administrator/administrator/finance).

Teruji warganet (drive final): negatif GET 405 / tanpa sesi 401 /
CSRF hilang 403 / CSRF invalid 403 / operator 403 / cross-tenant
404 — masing-masing **tanpa perubahan ledger/outbox/klaim/masa**;
positif finance sah 200 `planted`, ledger dasar 810000 nama/layanan
dari payment tanggal WIB, payment PAID metode manual masa 30 poin
10, klaim manual-ledger tercatat, outbox+provisioning
`source='manual'` terantri; replay manual <10 menit 409; event
Paylist sesudah manual tertahan (`a37-spent-claim`, payment berikut
UNPAID, rematch tetap tertahan, bukti terjaga), lepas berbukti
melunasi tepat sekali + ikatan bukti tercatat; kode unik NULL
manual 200 lalu event tertahan `manual-ledger` identitas, lepas
berbukti lunas.

## Poin 2 — Tanggal manual = tanggal server Asia/Jakarta eksplisit

- Helper baru kedua billing: `paylist_tanggal_wib()` (warganet,
  `paylist_match.php`) dan `qris_tanggal_wib()` (deV2,
  `qris_match.php`) —
  `(new DateTimeImmutable('@'.ts))->setTimezone(new DateTimeZone('Asia/Jakarta'))`.
  Endpoint manual kedua billing memakai helper ini; deV2 tidak lagi
  bergantung `date_default_timezone_set` untuk tanggal ledger
  (jatuh tempo juga eksplisit `DateTimeZone('Asia/Jakarta')`).
  Jendela ledger manual 7 hari kedua billing kini dihitung dari
  tanggal WIB eksplisit, bukan `CURDATE()` zona DB. Konteks nyata:
  kedua container berzona UTC, DB deV2 UTC, DB warganet WIB —
  tanggal ledger tidak lagi bergantung salah satunya.
- Teruji kedua billing: batas tengah malam WIB 23:59 →
  `2026-12-12`, 00:01 → `2026-12-13`; hasil sama walau default TZ
  proses `America/New_York` maupun `UTC`; settlement manual sah
  dijalankan sebagai subprocess `TZ=America/New_York` dan ledger
  bertanggal WIB hari itu (bukan backdate kiriman klien).
- Runbook rekonsiliasi ditulis:
  `audit40-harness-p124/runbook-rekonsiliasi-manual.md` — **catat
  terlambat tercatat tanggal pencatatan**, bukan tanggal terima;
  selisih dijelaskan dari bukti terima, tanggal ledger tidak
  diubah. (Tidak ditemukan berkas runbook rekonsiliasi khusus yang
  sudah ada di workspace; berkas ini untuk digabungkan koordinator
  ke runbook resmi.)

## Poin 4 — Manual sesudah auto <10 menit 409 tanpa override

Keputusan tertulis (juga di runbook di atas): pencatatan manual
dalam 600 detik sesudah klaim jalur lain atas nominal sama ditolak
**409 tanpa jalur override** — tidak ada field, parameter, tombol,
atau peran yang melewatinya. Pembayaran sah kedua dipulihkan lewat
**rekonsiliasi manual berbukti** (lepas manual berbukti atas baris
tertahan, bukti terikat atomik dan tidak bisa dipakai ulang) atau
pencatatan ulang sesudah lewat 10 menit sesudah memeriksa
ledger/log.

Verifikasi kedua billing:

- **Grep**: tidak ada pembacaan `$_POST/$_GET/$_REQUEST`
  `override`/`force`/`force_manual`/`bypass_409` di
  `finance/manual_in.php` + `paylist_match.php` +
  `paylist_apply.php` (warganet) dan `finance/in.php` +
  `qris_match.php` (deV2). Field itu tidak dibaca sama sekali.
- **Tes**: runner sengaja mengirim `override=1&force=1&
  force_manual=1&bypass_409=1` pada semua panggilan. Auto-first
  lalu manual: **409** kedua billing tanpa ledger baru; umur klaim
  590 detik masih 409; 601 detik 200 `exists-old`. Replay manual
  sesudah manual warganet juga 409 walau override dikirim. POST
  HTTP tanpa sesi + override tetap 401.
- **Jalan lepas yang sah teruji**: event tertahan sesudah manual
  dilepas operator berbukti (`paylist_manual_release`) melunasi
  payment berikut tepat sekali, ikatan bukti terkonsumsi tercatat.

## SHA berkas berubah (basis audit39 → live Audit40)

Warganet staging (backup `.bak` di luar webroot
`/usr/local/app/app-warganet-staging/backup-audit40-20261212/`):

| Berkas | Basis | Live |
|---|---|---|
| `finance/manual_in.php` | baru | `089208682be8df6fefc2dc308f36f195f7181d6dccdeb16538be440a1cf835fc` |
| `finance/history_proforma.php` | `b8737910…` | `893504c05fd35e759ade11535ccc59babee9d61c691b096f02c323a4fcfdde37` |
| `paylist/paylist_match.php` | `0f08675f…` | `94c261fbfe0a91e1c3f4eb2a0e27436a360654b8ddf7d2a6137adbab60474929` |
| `paylist/paylist_apply.php` | `a77e730c…` | `2ddeb8c1074bc6af1ac5002e5b2b4b8663fa192d526e4200fe44870c3e475f19` |
| `paylist/effect_outbox.php` | `061ad979…` | `685f1400d52f07a6c0176e6c5a41406720daa5b9fe7d08abe7d21d504d80aa9e` |
| `finance/in.php` (410, tak berubah) | `28cee128…` | sama |
| `cust/in.php` (410, tak berubah) | `4f3a2d2a…` | sama |

deV2 staging (backup `.bak` di luar webroot
`/usr/local/app/deV2/backup-audit40-20261212/`):

| Berkas | Basis | Live |
|---|---|---|
| `finance/in.php` | `6fd7f511…` | `33e1ffb05f2600bee593c0a1c044f86e213159adc15ffa190d6b2d928cac6480` |
| `bayarQR/qris_match.php` | `2aa1d802…` | `8e432b36c2b56293fc08212b7ff69555839d35fe476aef6e8983b29c23d27248` |

Skema: `paylist_effect_outbox` warganet + kolom `source` + kunci
unik `(source, log_id, kind)` (migrasi idempotent
`migrate-outbox-source.php`; paket produksi nanti wajib membawa
migrasi yang sama sebelum kode baru). Deploy lewat
`paylist-staging-deploy.sh` (intent+flock+fence+ack, generation
warganet 168/169, deV2 172), SHA live terverifikasi ulang sesudah
drive.

## NOT RUN / residual jujur

- **Render UI browser `history_proforma.php`: NOT RUN.** Form POST
  + CSRF terverifikasi dari patch/spec/deploy/grep live dan
  `php -l`, bukan render halaman di browser. Simulasi browser UI
  tetap wajib sebelum klaim UI selesai.
- **Regresi konsolidasi (D20/cross/MT): NOT RUN** pada tugas ini.
  Perubahan menyentuh matcher/apply/outbox warganet; regresi
  konsolidasi berikutnya wajib jalan sebelum GO. Drive terarah
  poin 1/2/4 hijau kedua billing.
- **Produksi, merge, pilot, capture, replay antrean lama,
  posting GitHub: NOT RUN**, tidak diotorisasi.
- Residual: scope tenant warganet = registry router instalasi
  (users tanpa penugasan router per pengguna — penugasan per-user
  butuh perubahan skema/keputusan terpisah); heuristik ledger
  legacy backdate >7 hari tanpa klaim tetap tidak menahan (sama
  seperti deV2, keputusan 3 di luar tugas ini); indeks ledger
  (keputusan 5) tidak disentuh; WA manual tidak teruji kirim
  (fixture tanpa nomor HP, hanya antrean MikroTik terverifikasi —
  jalur enqueue WA sama, worker tidak dijalankan atas fixture);
  D17 response-loss Android NOT RUN, D19 owner-handled.

Mohon re-audit independen atas poin 1/2/4 di atas. Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan.
