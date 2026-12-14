# Audit58 Pekerja B — D36 merchant-key opaque + snapshot immutable, tabrakan fixture, 158 klaim terhapus, fence moneter luas (staging saja)

Tanggal: 15 Desember 2026, ±05:39–05:56 WIB. **Status: PARTIAL /
RELEASE HOLD.** Acuan audit ChatGPT PR #8 `7716184073`
(`a07-merge/review-7716184073.txt`), bukti `audit57-d36.md` +
`audit57-rollback.md`. Staging saja: warganet laptopgrt2
(`warganet-staging` :3110) dan deV2 stbjkt (`deV2` :4600), SSH
cloudflared kunci `muse_bridge`, `UserKnownHostsFile` eksplisit,
stdin `/dev/null`. Tanpa produksi, merge, pilot, capture, replay,
secret, atau kirim live; antrean tidak di-flush pekerja ini
(warganet effect bergerak 0→6 oleh pekerja paralel selama run,
alert 38→38; deV2 effect 0→0, alert 42→42). Log 918/919/920 kedua
billing dilestarikan `logged`, amount NULL, `applied_at` NULL,
rematch_count 0 di awal dan akhir setiap tahap.

**Hasil persis: harness warganet 44 PASS / 0 FAIL, harness deV2
44 PASS / 0 FAIL** (run pertama warganet 42/3 karena kolom wajib
pemasukan pada uji gen-2 dan antrean paralel; diperbaiki lalu
44/0, log keduanya disimpan). Sepuluh FAIL merchant-key audit57
(5 per billing) tertutup di staging oleh desain §1. Aktivasi
fence steady-state `min=2` **NOT RUN** (§4). Config-vs-allocate-
lahir **NOT RUN** kedua billing (deny-list basi, §1). Investigasi
backup 158 klaim **tidak terotorisasi, menunggu owner** (§3).

Alat (`audit58-b-work/`, SHA-256): `migrate-a58.php`
`493ae0c6…`, `patch-a58.py` `08fdadee…`, `harness-a58.php`
`65f21a6a…`, `cleanup-a58.php` `b725668d…`; log di
`audit58-b-work/logs/`. Berkas aplikasi akhir: warganet
`payment/kode_unik_alloc.php` `d1af6a5f…`, deV2
`bayarQR/qris_match.php` `3bd122b4…`, `php -l` bersih, smoke
root 302 + notify GET 405 kedua billing. Backup sebelum ubah di
luar webroot: `/root/backup-audit58-20261215/` di kedua host.

Kejadian jujur tabrakan pekerja paralel: berkas alokator warganet
berubah oleh pekerja temporal audit58 (`e8b81adb…`→`0d78ee16…`)
antara fetch dan deploy saya dan sempat tertimpa patch berbasis
versi lama; backup pra-deploy menyimpan versi paralel itu,
perubahannya di-rebase ke patch saya dan diverifikasi kedua
perubahan hadir (`paylist_a58_event_ts` + merchant identity)
sebelum lanjut. Deploy deV2 sesudah itu memakai abort-bila-hash-
bergeser. Tidak ada perubahan paralel yang hilang pada berkas
yang saya sentuh; hash akhir di atas adalah gabungannya.

## 1. Merchant-key: ID opaque stabil + snapshot immutable

Desain terpasang kedua billing (migrasi `migrate-a58.php`
idempoten):

- **Registry** `paylist_merchant_registry`: `merchant_id`
  `mid_<32 hex acak>` opaque, sekali dibuat tidak berubah
  (trigger menolak ubah `merchant_id`/`name_hash`/`is_default`;
  rename merchant hanya `display_name` lewat
  `*_d36_rename_merchant`). Kunci identitas `name_hash` =
  SHA-256 nama persis sesudah trim — case dipertahankan, panjang
  penuh di-hash (tanpa truncasi 191, tanpa kolasi
  case-insensitive; nama >512 char ditolak, tidak dipotong).
- **Sentinel default eksplisit** `__default__` untuk merchant
  kosong/null, terbedakan dari merchant yang benar-benar bernama
  `default` (ID opaque sendiri). `set_retention('')` ditolak;
  konfigurasi default hanya lewat `'__default__'`. Semantik lama
  `set_retention('default')` berubah sengaja: kini merchant
  literal bernama default.
- **Konfigurasi** `paylist_retention_config` berkunci primer
  `merchant_id` biner (`ascii_bin`); `merchant_key` tinggal kolom
  display legacy. Backfill: baris `default` lama → sentinel
  (30 hari), baris merchant fixture audit56 → ID opaque
  provenance `observed-migration-a58` (30 hari), kedua billing.
- **Snapshot immutable** `merchant_id_snapshot` (+ waktu +
  sumber) pada `payment`/`proforma`, ditulis pertama-menang saat
  alokasi (termasuk jalur kode tersimpan deV2), saat transisi
  EXPIRED kanonis `*_d36_mark_expired`, atau snapshot operator
  `*_d36_snapshot_merchant`. Trigger
  `trg_a58_snapshot_immutable` menolak perubahan snapshot
  terisi di DB. Eligibilitas/held/retire membaca snapshot saja
  (bila pemanggil tidak men-select kolomnya, dibaca dari DB per
  id) — rename `nama_mitra`/`router` sesudah snapshot tidak
  berpengaruh. Tombstone D36 kini mencatat `merchant_id` opaque
  (backfill warganet 3, deV2 2).
- **Backfill snapshot** baris berkode UNPAID/PENDING/EXPIRED:
  warganet 41, deV2 80, sumber `observed-migration-a58`
  (teramati saat migrasi, bukan klaim merchant historis).
  Keadaan akhir: seluruh EXPIRED berkode dan UNPAID berkode
  kedua billing bersnapshot; PAID historis tanpa snapshot
  (retensi tidak relevan). Baris berkode baru yang masuk
  melewati alokator/transisi (insert langsung) **fail-closed**:
  EXPIRED tidak eligible, kode held, tidak di-retire, sampai
  snapshot operator — konsekuensi disengaja, fixture regresi
  yang meng-insert EXPIRED langsung wajib memanggil snapshot
  helper.

Teruji harness kedua billing (bagian dari 44/0): sentinel vs
literal `default` (config literal 9 hari tidak mengubah sentinel
30); kosong/>512 ditolak; case-variant ID berbeda dan konfigurasi
tidak berbagi (7 vs default); nama 210+ char berbeda di ekor ID
berbeda; resolve nama sama stabil; rename invoice ret7→kosong/
ret90 tetap tidak eligible dan ret90→ret7 tetap eligible + tidak
di-retire; ubah snapshot ditolak DB
`MERCHANT-SNAPSHOT-IMMUTABLE`; rename registry mempertahankan
ID+retensi; tanpa snapshot fail-closed lalu eligible sesudah
snapshot operator; `mark_expired` mensnapshot
(`expired-transition`) dan rename sesudahnya tidak menghidupkan.

Concurrency: resolve nama sama ×4 konkuren → satu ID, satu baris
registry, kedua billing. Config-vs-retire konkuren (ret90→7
melawan retire umur 10 hari) → keadaan koheren tepat satu
(kedua run: retire kalah, tombstone 0, config akhir 7; tidak ada
PAID+tombstone/kredit ganda). Config-vs-allocate: deV2 jalur
kode tersimpan konkuren dengan ubah config → kode sama, snapshot
merchant terpasang, config terpasang. **Allocate-lahir NOT RUN
kedua billing**: deny-list basi (umur snapshot warganet 203.426
detik, deV2 311.999 detik, batas 86.400) — percobaan alokasi
warganet konkuren dengan config gagal fail-closed tanpa kode/
snapshot parsial dan config tetap terpasang, tetapi itu bukan
bukti lomba alokasi lahir; perlu sinkronisasi deny-list
terotorisasi owner lebih dulu. Interim audit57 (default saja)
tidak lagi wajib untuk merchant yang alokasi/transisinya lewat
jalur kanonis; retensi per merchant di luar staging tetap
menunggu port + keputusan owner.

Sisa fixture registry: identitas append-only, baris fixture
harness tertinggal (registry akhir warganet 22, deV2 16,
termasuk sentinel; konfigurasi fixture dibersihkan, sisa config
2 baris per billing seperti awal). Registry tidak masuk
allowlist cleanup (§3).

## 2. Empat tabrakan fixture historis — rekonsiliasi individual

Classifier read-only audit57 dijalankan ulang 15 Des:
warganet applied 69, grup identitas 65, **tabrakan tepat 4 yang
sama** (applied naik dari 59 audit57 oleh fixture pekerja
paralel, tabrakan tidak bertambah); deV2 applied 73, grup 73,
tabrakan 0; exit warganet 2 (berhenti untuk operator), deV2 0.
Ledger dilestarikan apa adanya — tidak ada baris dihapus,
di-backfill klaim kedua, atau diubah pekerja ini. Keempatnya
kelas sama: fingerprint+notif_time identik, tanpa receipt_ref,
dua target PAID berbeda, dua baris ledger pemasukan, klaim
event-backfill + spent hanya milik pemenang pertama, pelanggan
namespace fixture `999999005`. **Tidak dinyatakan duplikat
nyata**: tanpa bukti independen (referensi provider/struk asal)
kredit kedua bisa saja pembayaran sah kedua yang identitasnya
tak terbedakan dari duplikat event; namespace fixture menaikkan
dugaan fixture tetapi bukan bukti per baris.

| # | Log menang → kalah | Nominal | Target PAID (base+kode) | Ledger pemasukan | Rekonsiliasi tertulis |
|---|---|---|---|---|---|
| 1 | 2946 → 2947 | 705501 | 1340, 1341 (700000+601) | 1611, 1612 qris 2026-12-03 | Klaim hanya 2946/1340. Kredit 1341/1612 tanpa klaim: tahan sebagai temuan operator; jangan backfill klaim 2947, jangan hapus 1612. Tutup hanya bila bukti independen menunjukkan dua pembayaran atau duplikat. |
| 2 | 2948 → 2949 | 715572 | 1342, 1343 (710000+602) | 1613, 1614 qris 2026-12-03 | Klaim hanya 2948/1342. Kredit 1343/1614 tanpa klaim: perlakuan sama, keputusan per baris ini, bukan borongan dengan #1. |
| 3 | 3049 → 3050 | 513971 | 1414, 1415 (510000+401) | 1656, 1657 qris 2026-12-05 | Klaim hanya 3049/1414. Kredit 1415/1657 tanpa klaim: perlakuan sama; applied detik sama tidak membuktikan duplikat. |
| 4 | 3052 → 3053 | 534113 | 1418, 1419 (530000+403) | 1658, 1659 qris 2026-12-05 | Klaim hanya 3052/1418. Kredit 1419/1659 tanpa klaim: perlakuan sama. |

Port produksi wajib menjalankan classifier ini sebagai preflight
dan berhenti pada tabrakan (tanpa INSERT IGNORE). Inkonstistensi
fingerprint warganet mentah vs deV2 ternormalisasi dari audit57
tetap tercatat untuk disamakan saat port.

## 3. 158 klaim terhapus — catatan insiden dilestarikan, menunggu owner

Catatan insiden (dilestarikan, tidak diterima diam-diam):
purge orphan audit56 menghapus 109 klaim event warganet + 49
deV2 = 158 klaim berpredikat log+target hilang, tanpa digest per
baris/namespace/daftar amount-log_id yang disimpan sebelum
penghapusan. Provenance per baris bahwa ke-158 klaim itu fixture
**FAIL dan tidak terpulihkan dari bukti yang tersisa** (hanya
baris log hitungan + skrip purge). Akibat yang tidak dapat
disingkirkan: bila sebagian klaim itu bukan fixture, event yang
sama dapat settle lagi atas target baru; mitigasi berjalan
adalah klaim durable baru + karantina spent, bukan pemulihan
klaim lama. Keadaan kini: klaim event warganet 3 +
event-backfill 52, deV2 event 3 + event-backfill 70 (sisa
fixture audit56 rerun, tidak di-purge pekerja ini).

**Investigasi backup TIDAK terotorisasi pada pekerjaan ini dan
tidak dilakukan** — tidak ada backup dibuka, dicari, diterima,
atau dipulihkan diam-diam. Menunggu keputusan owner eksplisit:
(a) otorisasi investigasi backup read-only (sumber + jendela
waktu disebut owner), (b) terima FAIL provenance tertulis
sebagai residual, atau (c) rekonstruksi klaim dari bukti
independen lain yang owner tunjuk. Sampai keputusan itu, status
temuan ini terbuka.

Cleanup ke depan **manifest saja**: alat `cleanup-a58.php`
(adaptasi audit57; retention berkunci `merchant_id`, registry
identitas sengaja tidak allowlist) — purge hanya entri manifest
namespace harness berprovenance `harness-manifest:<ns>`, tabel
allowlist, digest per baris cocok persis, satu transaksi;
log 918/919/920 dan klaim `event-backfill` tidak pernah
di-purge; log+target hilang saja bukan provenance. Teruji mode
verify (tanpa purge): manifest berisi log 918, registry, dan
digest tamper atas payment 1340 → 3 REFUSED, exit 2. Cleanup
fixture harness pekerja ini memakai namespace RUN sendiri;
tidak ada purge orphan dijalankan ulang.

## 4. Fence: guard moneter luas, session version bukan boundary, min=2 NOT RUN

Trigger fence audit58: **55 trigger `trg_a58%` per billing**
(termasuk snapshot/registry immutable), di atas 4 trigger
audit57. Bila `min_writer_version>=2` dan sesi tidak menyetel
`@paylist_writer_version` ≥ min, DB menolak `FENCED-ROLLBACK`
untuk: INSERT/UPDATE/DELETE `pemasukan` (+`pemasukan_hotspot`
warganet), `saldo_mitra`, `deposit`, `saldo_history`, klaim
event/spent/receipt, generasi alokasi (INSERT/UPDATE/DELETE —
append-only terfence), callback allocations, tombstone D36 +
legacy, retention config, merchant registry; INSERT/DELETE
invoice (`payment`/`proforma`, termasuk `payment` deV2) dan
UPDATE kolom moneter invoice (status, kode_unik, tagihan/
total_tagihan, nama_mitra/router, expired_at, code_retired_at,
snapshot); log notifikasi INSERT matched/applied, UPDATE
match_status/applied_at/amount/matched target, DELETE;
`pelanggan` UPDATE masa_aktif/poin/status_pembayaran/tagihan
dan DELETE; INSERT/DELETE baris fence dan menurunkan
`min_writer_version` tanpa sesi ≥ min lama. Writer lama tidak
pernah menyetel variabel sesi itu, jadi rollback berkas lama
ditolak DB pada jalur-jalur di atas, bukan hanya transisi PAID/
kode/hapus klaim seperti audit57.

Teruji harness kedua billing: fence dinaikkan min=2 sesaat,
22 bentuk tulisan writer lama (daftar di log harness: pemasukan,
PAID, kode, tagihan, rename merchant, hapus invoice, klaim
event/spent, callback allocation, generasi alokasi I/U/D,
tombstone, log matched U/D/I, config I/U, registry, pelanggan
U/D, menurunkan fence) semuanya ditolak `FENCED-ROLLBACK`,
state invoice utuh; writer generasi 2 lolos; fence dipulihkan
min=1 (epoch warganet 3 sesudah dua run, deV2 2). Batasan jujur:
writer lama diuji pada predikat SQL persisnya, bukan menjalankan
berkas apply lama utuh; pada min=1 trigger fence tidak aktif
(generasi alokasi/registry tidak immutable terhadap penulis DB
langsung di luar snapshot/identitas).

**Session version bukan security boundary — terbukti**: sesi
tanpa variabel ditolak, sesi yang sama menyetel
`@paylist_writer_version=2` lalu INSERT pemasukan lolos.
Fence adalah guard rollback writer lama yang jujur, bukan
otorisasi; siapa pun yang memegang kredensial DB aplikasi bisa
menyetelnya. Batas nyata butuh pemisahan privilege DB (user
writer khusus, cabut DML langsung dari user aplikasi lama) —
**NOT RUN**, keputusan + jendela owner.

**Aktivasi steady-state min=2 NOT RUN, dinyatakan jujur.**
Inventaris penulis moneter grep webroot 15 Des: warganet 48
berkas menulis tabel moneter, hanya 5 menyetel writer version
(match, apply, Tripay, alloc, status-handler); deV2 37 berkas,
hanya 3 (qris_apply, callback_alloc, qris_match). Sisanya
manual finance, checkout, cron, cust/task, mitra/topup, dsb.
Mengaktifkan min=2 sekarang akan menolak penulis sah yang belum
generasi 2. Syarat aktivasi: inventaris per berkas ditutup
(setiap penulis sah menyetel versi atau dikecualikan tertulis),
uji jalur manual/checkout/cron terautentikasi pada min=2 di
staging, lalu keputusan owner per billing. Prosedur rollback
terfence audit57 tetap berlaku (naikkan fence sebelum berkas
lama dipasang; pemulihan hanya forward fix ≥ fence; menurunkan
fence keputusan operator tercatat; rollback DB menghapus
klaim/tombstone dilarang).

## Residual / keputusan owner

1. Port merchant identity + snapshot ke produksi: migrasi
   registry/sentinel/PK config/snapshot/trigger + backfill
   observed, semantik `default` literal berubah — otorisasi
   terpisah; fixture regresi insert-EXPIRED-langsung wajib
   snapshot helper.
2. Empat tabrakan §2: rekonsiliasi operator per baris berbukti
   independen; ledger dilestarikan sampai keputusan.
3. 158 klaim §3: investigasi backup read-only hanya bila
   owner mengotorisasi sumber/jendelanya, atau terima FAIL
   tertulis; tidak ada pemulihan diam-diam.
4. Fence: aktivasi min=2 sesudah inventaris penulis gen-2
   ditutup + uji manual/checkout/cron; pemisahan privilege DB
   sebagai boundary nyata. Keduanya NOT RUN.
5. Allocate-lahir + config-vs-allocate-lahir: sinkronisasi
   deny-list terotorisasi lebih dulu (basi 203.426/311.999 dtk).
6. Merge/pilot/capture/deploy produksi/replay/kirim live:
   tidak diotorisasi, tidak dilakukan. **PARTIAL / RELEASE
   HOLD**; B14/CAPTURE tetap false. Tidak ada publish/post
   GitHub.
