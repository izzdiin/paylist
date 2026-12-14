# Audit53 — D34: evidence hold Android (label + ekspor teredaksi, staging/build uji saja)

**Tanggal:** 14 Des 2026 ±07:06–07:21 WIB. **Keputusan:** owner D34 APPROVED
(`a07-merge/review-7683038963.txt`, merujuk audit independen
`a07-merge/review-7683017079.txt`): label yang membedakan evidence hold
permanen + ekspor bukti teredaksi hanya staging/build uji, invariant
immutable dipertahankan, tanpa unhold/hapus/rebind/replay. Status tetap
**PARTIAL / RELEASE HOLD**, B14/CAPTURE HOLD, D19 owner-handled. Tanpa
produksi, merge, pilot, capture, replay, kirim live. Item hold di
perangkat (ZTE) tidak disentuh; APK build uji tidak dipasang ke mana pun.
Sumber Android yang dikerjakan: `mvp-p1/app/` (bukan `pl28d-work/src/`,
yang tidak memuat `evidence_hold`). Backup sebelum edit:
`mvp-p1/audit53/backup-before/`.

## 1) Kebijakan immutable vs race overwrite snapshot basi — dibedakan

Kebijakan immutable D13 memang sudah ada dan tidak diubah: tidak ada
API/jalur unhold, `processItem` memeriksa `evidence_hold` paling awal,
karantina legacy dipromosikan fail-closed, karantina transien
(`quarantine_transient=true`) dicabut otomatis bila rute cocok lagi,
antrean hold-saja tidak eligible/reschedule.

Tetapi inspeksi `Sender.kt` + `Store.kt` menemukan race terpisah dari
kebijakan itu — **overwrite snapshot basi**:

- `flushSerial` membaca snapshot item, memprosesnya (jaringan tanpa
  kunci), lalu persist akhir menulis `q[idx] = item` (retry) atau
  `q.removeAt(idx)` (ACK matched) tanpa memeriksa apakah item
  otoritatif sudah ditandai hold selama flush berjalan.
- `persistItem` sama: `q[idx] = item` tanpa syarat.
- `Store.saveQueue` menulis daftar apa adanya; tidak ada conditional
  update atomik terhadap hold.

Akibatnya hold yang ditandai saat POST berjalan bisa hilang tertimpa
snapshot basi (retry) atau itemnya terhapus (ACK), lalu ter-replay pada
flush berikut — tanpa ada jalur unhold sama sekali. Ini cacat race,
bukan cacat kebijakan.

Perbaikan (tiga lapis, semuanya fail-closed):

1. `Store.queuePreservingEvidenceHold()` dipanggil di dalam
   `saveQueue`: setiap tulis antrean diperiksa terhadap antrean
   otoritatif; item yang sudah `evidence_hold` wajib ada di hasil tulis
   persis apa adanya — penulis basi yang menghilangkannya/mengubahnya
   dipulihkan verbatim dari otoritatif. Menandai hold baru tetap boleh.
   Pemanggil memegang `Sender.STORE_LOCK` untuk seluruh
   baca-ubah-tulis, jadi pemeriksaan + commit adalah satu langkah
   kondisional yang tidak bisa disela penulis antrean lain (semua
   penulis antrean ada di `Sender` di bawah kunci itu).
2. `Sender.persistItem` kondisional: bila versi otoritatif sudah hold,
   snapshot non-hold yang basi ditolak (`false`, pemanggil berhenti
   sebelum POST berikut); snapshot hold mengembalikan `true` dengan
   versi otoritatif dipertahankan.
3. Persist akhir `flushSerial` kondisional + cek ulang hold otoritatif
   (`isEvidenceHeldNow`) tepat sebelum setiap POST chain/single.
   Residual jujur: POST yang sudah terlanjur jalan saat hold ditandai
   tidak bisa ditarik; yang dicegah adalah penghapusan/penimpaan dan
   replay sesudahnya. Catatan terminal dari ACK race boleh koeksis
   dengan item hold; pemeriksaan hold paling awal mencegah penghapusan.

## 2) Label + ekspor bukti teredaksi

Berkas baru `EvidenceHold.kt` (logika murni, bisa diuji unit):

- Klasifikasi + label: `Evidence hold — tertahan permanen, rekonsiliasi
  manual`; karantina legacy `diperlakukan sebagai evidence hold
  permanen`; `Karantina transien — pulih otomatis bila rute cocok lagi`.
- Ekspor allowlist eksplisit (bukan salin-lalu-hapus): hanya `schema`,
  `exported_at_millis`, status hold + label, `kind`, nominal, paket
  sumber, `notif_time`, `attempts`, `next`, `route_count`, sidik
  SHA-256 `dedupe_key`/`qkey`, dan sidik integritas item/payload asli.
  Tidak ikut: secret/token/OTP, title/text notifikasi, device label,
  URL/nama rute, sidik secret rute, `last_error`, identitas mentah.
  Field masa depan yang tidak disebut allowlist tidak pernah ikut.
  Ekspor hanya untuk item evidence hold; item biasa/transien
  mengembalikan `null` (fail-closed, bukan ekspor antrean umum).

UI `HistoryActivity` (tab Riwayat/Karantina): badge `EVIDENCE HOLD`
ungu (beda dari karantina transien/antre merah lunak), label hold +
attempts pada kartu, filter Karantina mencakup status baru, dedupe
riwayat memperlakukan hold sebagai pending (catatan terminal tidak
menyembunyikan item hold), item hold tidak menawarkan tombol
retry/rematch, dan tombol `Salin ekspor bukti teredaksi` menyalin JSON
teredaksi ke clipboard. Tidak ada tombol unhold/hapus/rebind/replay,
tidak ada pengiriman ke mana pun dari jalur ekspor.

Seam tes di `Sender` (`beforePostForTests`, `postForTests`, default
`null`, produksi tidak berubah) membuat race hold vs retry/ACK
deterministik tanpa jaringan — pola yang sama dengan seam audit 08
(`storeFactory`, `autoFlush`).

## 3) Tes — hasil persis

Unit test laptopgrt2 sebagai user warganet, direktori terisolasi
`/home/warganet/paylist-a53-test` (skeleton dari `paylist-a29-test`,
berkas D34 dioverlay; hash di box sama persis dengan lokal sebelum
build; proses gradle lain dicek dulu: tidak ada). Log:
`mvp-p1/audit53/unit-test.log`, skrip `mvp-p1/audit53/run-d34-tests.sh`.

- Run 1 **BUILD FAILED** `compileDebugKotlin`: konstruktor publik
  mengekspos tipe internal `Outcome`. Diperbaiki; sekalian dedupe
  riwayat status hold + urutan KDoc `Store`.
- Run 2 `cleanTestDebugUnitTest testDebugUnitTest` **BUILD
  SUCCESSFUL**, XML hasil **tests=43 skipped=0 failures=0 errors=0**
  (38 tes lama + 5 tes baru D34):
  - `evidenceHoldLabelAndRedactedExportAllowlist` — label permanen vs
    transien beda; ekspor tidak memuat secret/token/OTP/nama
    pelanggan/device/URL/nama rute/sidik secret/`last_error`/identitas
    mentah; nominal/paket/attempts/sidik dedupe benar; sidik
    integritas berubah bila item diubah; ekspor `null` untuk
    transien/biasa.
  - `staleSnapshotWriteCannotOverwriteOrDeleteEvidenceHold` — tulis
    snapshot basi (attempts 99, flag dicabut) dan tulis penghapusan
    (ACK) sama-sama dipulihkan verbatim dari otoritatif.
  - `holdMarkedDuringRetryFlushSurvivesRestartWithoutReplay` — hold
    ditandai tepat sebelum POST, outcome retry: hold menang,
    attempts otoritatif tetap 0; restart + flush lagi tanpa replay.
  - `holdMarkedDuringAckFlushIsNotDeletedOrReplayed` — hold ditandai
    tepat sebelum POST, outcome matched: item tidak terhapus, flush
    berikut tanpa POST ulang (attempts tetap 0).
  - `nonHeldItemBehindHoldStillProgressesToDone` — item non-held di
    belakang hold tetap di-POST dan selesai; hanya hold yang tersisa
    utuh.
  - Tes lama yang relevan tetap hijau: hold tidak di-replay saat rute
    cocok/restart/terminal, promosi legacy, transien auto-cabut,
    kepala hold tidak memblokir, hold-saja tidak eligible, tulis
    hold/karantina gagal tercek.
- `assembleDebug` **BUILD SUCCESSFUL**; APK build uji 2.685.784 byte,
  SHA256 `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`,
  hanya di box, tidak dipasang.

Hash source yang diuji (SHA256, sama lokal dan box):
`EvidenceHold.kt 8650c7a8…`, `HistoryActivity.kt d7e14651…`,
`Sender.kt b70d61e2…`, `Store.kt 66e5c6e6…`,
`StoreSenderTest.kt 9ab20401…` (penuh di `audit53/source-sha256.txt`).

## 4) NOT RUN / residual

- **NOT RUN:** uji perangkat ZTE (label/ekspor di layar, clipboard),
  simulasi UI Android, instal APK, push/merge, re-audit. UI hanya
  terbukti compile (`assembleDebug`) + logika label/ekspor teruji unit.
- **NOT RUN:** race hold pada jalur single diuji hanya lewat cek ulang
  sebelum POST yang sama dengan chain; tes race deterministik memakai
  chain. Buffer pending tidak membawa evidence hold (hold hanya di
  antrean); drain buffer tidak bisa menimpa hold karena enqueue
  membaca antrean otoritatif di bawah kunci yang sama dan `saveQueue`
  menegakkan invariant — dinyatakan dari inspeksi + tes tulis basi,
  bukan tes drain khusus.
- Residual: POST in-flight saat hold ditandai tidak bisa ditarik
  (lihat §1); ekspor clipboard bergantung operator menempelkannya ke
  tempat aman — ekspor sudah minim data, tetapi nominal+paket+waktu
  tetap data transaksi.
- Tracker kanonis tidak diubah pekerja ini; penyelarasan D34–D35
  dengan tracker adalah pekerjaan koordinator (D35 di luar cakupan
  pekerja ini).

Status tetap **PARTIAL / RELEASE HOLD**. Tidak ada temuan dinyatakan
CLOSED; mohon re-audit terarah atas bukti D34 ini.
