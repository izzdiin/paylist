# Audit70 — Guard `apply_note` PASS regresi warganet 639/0 freeze baru `40db6c8b…`, bootstrap deny+merchant warganet PASS mekanisme staging 62/0, SQL verifikasi+seed-gate v2New hash baru harness 64/0 tetapi trigger callback FAIL membekukan `authoritative_txn_id`, alert deV2 no-send efektif tetapi `enabled=1`+cron aktif, preflight checkpoint DB warganet tertulis; HOLD preflight, bukan RELEASE APPROVED

**Tanggal:** 16 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD preflight, bukan RELEASE APPROVED.** Audit70
menjalankan lima jalur sesudah review independen audit69
(`7747962626`) dan klarifikasi owner BANGKA (`7748104380`):
(1) guard `apply_note` warganet staging; (2) bootstrap deny +
merchant mapping warganet; (3) SQL verifikasi + seed-gate v2New,
mapping BANGKA, semantik kunci, dan uji trigger callback;
(4) verifikasi fence dispatch alert deV2 `enabled=1`;
(5) paket preflight tertulis checkpoint DB warganet.
**Produksi tidak dieksekusi / tidak dimutasi** kedua billing
(produksi hanya dibaca read-only pada jalur yang memerlukannya);
log **918/919/920 lestari**, **containment hardcode ON** tetap
(containment B produksi tetap berlaku), checkout Midtrans tetap
**OFF**, `min_writer_version=1` (min=1), B14 dan
CAPTURE_TO_ROOM_READY tetap **false**, Tripay tetap **DEFERRED**
di luar MVP, D19 owner, D35 tetap. Tanpa merge, pilot, capture,
replay live, kirim live, atau charge.

Berkas bundle: `audit70.md` (ini), `audit70-apply-note.md`
(jalur 1), `audit70-wg-deny-merchant.md` (jalur 2),
`audit70-v2new.md` (jalur 3), `audit70-alert-dev2.md` (jalur 4),
`audit70-preflight-wg.md` (jalur 5). Paket SQL jalur 3
diterbitkan terpisah di `audit70-sql/` (lihat §3). Artefak lokal
`audit70-*-work/` tidak diterbitkan; tidak ada secret/data
pelanggan diterbitkan.

## 1) Jalur 1 — Guard `apply_note`: PASS, regresi warganet 639/0, freeze baru `40db6c8b…`

Rincian `audit70-apply-note.md`.

- Perbaikan minimal satu berkas staging warganet
  `paylist/paylist_match.php`
  (`f3fad640…` → `fd15acc6…`): cabang containment B tidak lagi
  menimpa `apply_note` yang sudah ada. Catatan lama non-kosong
  dipertahankan dan alasan containment hanya di-append sekali
  (idempoten) pada event belum selesai yang eligible
  (`applied_at IS NULL`, bukan spent, status
  `logged`/`ambiguous`/`matched`); baris settled/spent/status
  lain tidak disentuh catatannya. Batas `varchar(255)` dihormati
  dengan awalan bukti pemenang dan suffix containment utuh.
  UPDATE diperketat dengan syarat eligible yang sama.
  Containment tetap hardcode ON; tidak ada perubahan gate,
  matcher, apply, notify, atau jalur uang.
- Assert terarah guard **16 PASS / 0 FAIL**: bukti pemenang D20
  utuh di awalan, rematch kedua tidak mengubah catatan,
  settled/spent utuh persis, catatan kosong menerima teks
  containment utuh, dan **tanpa kredit kedua**.
- Freeze warganet 25 berkas berubah hanya pada
  `paylist_match.php`: `8e9e0b7d…` →
  **`40db6c8b5c7cccaa10cb5111c71b2a16f9f1d0c9af7fb9d0ed3db47bcade0864`**.
  Freeze lama tidak lagi berlaku untuk warganet; port/review
  berikutnya wajib mengacu hash baru ini.
- Rerun terdampak d20 **179/0** (sebelumnya 178/1) dan regresi
  kanonis final warganet **639 PASS / 0 FAIL** atas freeze
  `40db6c8b…` (d20 179, cross 97, x4c 132, mt 82, manual-a41 62,
  manual-a42 43, containment 44). FAIL deterministik 638/1
  audit69 **tertutup di staging**; state awal–akhir identik,
  918/919/920 lestari, checkout tetap OFF. Dicatat apa adanya:
  uptime container staging teramati reset di tengah jendela run
  (bukan dari pekerjaan ini); hash freeze awal–akhir tetap sama.

## 2) Jalur 2 — Bootstrap deny + merchant warganet: mekanisme PASS staging 62/0, aplikasi produksi BLOCKED

Rincian `audit70-wg-deny-merchant.md`.

- Sumber otoritatif deny warganet = eligible kelas lawan
  v2New produksi (mod 059–199): snapshot hari ini **count=1,
  mod=100**, digest `ad5736686512…`. Label merchant produksi
  terverifikasi byte-exact terhadap tabel konfigurasi mitra:
  tepat **3 label bernama** (`Ridwan`, `Ilham suherman`,
  `Izzudin`), **47 UNPAID bernama**; NULL 35 + kosong 14 =
  **49 UNPAID tanpa label**. Registry/deny produksi belum ada
  (menunggu DDL).
- Rancangan bootstrap deny dari meta kosong tanpa fabrikasi:
  ekspor snapshot otoritatif read-only → validasi penuh
  (sumber persis, epoch segar ≤24 jam dan tidak masa depan,
  total unik mod 059–199, count+digest kanonik cocok) →
  bootstrap satu transaksi di bawah GET_LOCK alokator yang sama
  (meta gen1 + total + log lahir bersama; tidak ada jendela
  meta-segar-kosong). Snapshot kosong hanya sah bila ekspor
  otoritatif membuktikan eligible nol — hari ini sumber tidak
  kosong, jalur kosong tidak dipakai untuk keadaan nyata.
  Refresh berkala memakai sync CAS yang sudah ada (usulan cron
  tiap 6 jam); sumber tidak tersedia = menua → fail-closed,
  dilarang bump `synced_at` tanpa set tervalidasi segar.
  Status operator CLI FRESH/WARN/STALE/INVALID dengan exit code
  terbukti sebagai prototipe, **belum terpasang** host/cron/web.
- **Harness klon terisolasi 62 PASS / 0 FAIL**: alokasi sebelum
  bootstrap fail-closed, blocker audit69 tereproduksi, 7
  validasi negatif ditolak tanpa tulis, bootstrap gen1 persis
  snapshot, alokator melewati total deny nyata, refresh CAS
  gen1→2, stale >24 jam fail-closed, rollover >24 jam pulih,
  bootstrap kosong tervalidasi sintetis di klon kedua.
  Refresh staging asli: deny WARN gen25 → snapshot otoritatif →
  sync CAS **gen25→26 FRESH**, digest/count tidak berubah.
- Merchant: create per label di klon PASS (satu alias terbuka
  per label, `merchant_id` opaque dibangkitkan di tempat,
  duplikat/alias ke merchant lain ditolak, label tak dikenal
  fail-closed tanpa fallback). Rencana jendela produksi: satu
  merchant per label nyata lewat jalur resmi sesudah DDL,
  `merchant_id` dibangkitkan saat itu di produksi.
- **Kebijakan NULL/default menunggu konfirmasi owner:** perilaku
  kode memetakan NULL/kosong/spasi-saja ke `__default__`
  (terbukti harness), tetapi itu hanya sah bila owner
  mengonfirmasi 49 UNPAID NULL/kosong memang tenant default
  warganet yang terotorisasi, bukan data mitra yang labelnya
  hilang. Tanpa konfirmasi itu, alternatifnya memblokir alokasi
  NULL/kosong sebelum port.
- **Aplikasi produksi BLOCKED gerbang DDL/jendela**: bootstrap
  deny gen1, create 3 merchant, cron 6 jam, dan status operator
  terpasang belum dieksekusi di produksi. Prototipe bootstrap
  juga **belum** bagian freeze kandidat — port ke kode aplikasi
  butuh review terpisah. Produksi tidak dimutasi.

## 3) Jalur 3 — v2New SQL verifikasi+seed-gate hash baru, BANGKA satu identitas PASS rencana+staging, trigger callback FAIL

Rincian `audit70-v2new.md`; artefak di `audit70-sql/`.

- SQL verifikasi read-only publish-able
  `audit70-sql/audit70-verify-v2new.sql`, SHA256
  `e0190a89a81e7026d38d04798e097d0e84945009cabafe4299f01037505f8857`
  (`e0190a89…`): murni `SELECT`/`SET NAMES`, fase A sesudah DDL
  sebelum aktivasi dan fase B sesudah create merchant BANGKA;
  dijalankan read-only di deV2 30 result set errno 0 (nilai
  staging, bukan nilai harapan produksi).
- DDL revisi seed-gate
  `audit70-sql/audit70-ddl-v2new-seedgate.sql`, SHA256
  `21638ab3f156c10f00d6e690cdcb846c5bb257029c0f96685a1105cde3f50b09`
  (`21638ab3…`), menggantikan untuk review DDL v2New audit68
  `1569ab4c…`. Diff minimum terverifikasi: kepala berkas, seed
  satu tangkapan timestamp, dan blok `A70-SEED-GATE` 9 assert
  fail-fast sesudah seed **sebelum** seksi trigger; seksi CREATE
  27 tabel, ALTER, dan 73 trigger byte-identik audit68.
  `audit70-sql/manifest.md` SHA256 `b346d518…`.
- Bukti bayangan staging: seed segar PASS 9/9, 13 varian
  menyimpang ditolak di gerbang yang benar (errno 4025), seed
  pra-ada menyimpang tidak ditimpa dan ditolak. **Harness deV2
  64 PASS / 0 FAIL** dengan 7 temuan negatif trigger di bawah.
  Batas jujur: gerbang adalah checkpoint awal (rerun sesudah
  deny tersinkron/merchant terdaftar/fence naik berhenti,
  fail-closed disengaja) dan seed kosong bukan bukti sumber
  otoritatif kosong. **Rehearsal DDL utuh revisi pada klon
  MariaDB 10.5.28 NOT RUN** — hash baru wajib review independen
  + rehearsal seed/assert pada klon 10.5.28 persis sebelum
  eksekusi.
- **Mapping BANGKA satu identitas PASS rencana+staging:**
  produksi read-only terverifikasi ulang router id 1 dan 2
  keduanya `BANGKA` (duplikat data sesuai klarifikasi owner,
  bukan tenant terpisah), 26/26 pelanggan `router='BANGKA'`.
  Rencana jendela: sesudah DDL + verifikasi fase A PASS, buat
  **satu** merchant lewat jalur resmi (`merchant_id`
  dibangkitkan saat itu di produksi), tepat satu alias terbuka
  `BANGKA`, lalu verifikasi fase B; dua baris router legacy
  tidak dihapus/diubah dan perilaku seleksi router tidak
  diubah. Bukti staging: dua label legacy resolve merchant yang
  sama, alias terbuka tepat 1, create duplikat dan alias ke
  merchant lain ditolak. Eksekusi produksi **BLOCKED** jendela;
  jalur registrasi router NULL/`__default__` tidak diputuskan
  di sini.
- Semantik kunci terbukti di tabel temporer: alias merchant
  ter-trim dan peka case (varian case/non-ASCII fail-closed);
  `authoritative_txn_id` v2New `utf8mb4_bin` tidak byte-exact
  untuk spasi akhir (PAD SPACE) dan kontrak identitas antar-
  billing (WG ai_ci vs v2New bin) belum sama. Keputusan
  kanonikalisasi/penolakan ID ambigu di ingestion yang sama
  kedua billing masih dibutuhkan sebelum klaim byte-exact;
  paket ini tidak mengarang alfabet provider.
- **Trigger callback FAIL membekukan `authoritative_txn_id`:**
  badan `trg_a58_cb_upd` tidak menyebut kolom itu; uji negatif
  dalam transaksi rollback membuktikan **7 update lolos di
  level DB** (rebind settled/pending, ke NULL, spasi akhir,
  case beda, serta account/provider_ref case beda). Guard
  aplikasi terbaca PASS (hanya mengikat NULL/kosong, lama
  berbeda = conflict karantina tanpa retarget), tetapi klaim
  immutable linkage di level DB **belum terbukti** dan tidak
  dinyatakan PASS. **Usulan patch trigger** (klausa `BINARY`
  pada `trg_a58_cb_upd` kedua billing, rincian laporan §5)
  **belum diterapkan** — mengubah seksi trigger kedua billing
  sehingga butuh review + rehearsal sendiri, atau penerimaan
  tertulis residualnya.

## 4) Jalur 4 — Alert deV2 `enabled=1`: no-send efektif di staging, konfigurasi bertentangan D35

Rincian `audit70-alert-dev2.md`. Tanpa toggle konfigurasi,
tanpa kirim live, tanpa mutasi produksi.

- Konfigurasi efektif deV2: `qris_alert_config.enabled=1` dan
  worker alert **tetap terjadwal dan berjalan tiap 5 menit**
  (crontab root stbjkt `*/5 … paylist-dev2-cron.sh alert`;
  koreksi catatan lama yang hanya memeriksa `cron.d`). Gate
  `enabled` hanya di worker dan saat ini **membuka** gate;
  flush sendiri tidak memeriksa `enabled`.
- **No-send efektif** ditopang lapisan lain, bukan flag:
  enqueue NO-OP terbukti runtime (hook kosong, panggilan
  sintetis tidak mengubah apa pun), antrean lama 42 baris
  **pending 0 / sending 0** dengan digest utuh awal–akhir,
  flush langsung di luar job container ditolak fence, dan jalur
  kirim fail-closed karena endpoint gateway WA di job container
  **null** + identitas stub tidak terbukti + pin egress ke sink.
  Nol dispatch keluar terbukti (seluruh riwayat log worker
  `sent:0`; `max(sent_at)` jauh sebelum posture saat ini).
- Nilai terhadap D35: enqueue NO-OP PASS, antrean lestari PASS,
  fence berlapis PASS di staging, tetapi **konfigurasi disabled
  FAIL/bertentangan** bunyi KEEP DISABLED — keselamatan staging
  bergantung pada keadaan (enqueue tetap NO-OP, env gateway
  tetap kosong), bukan keputusan yang terkunci di konfigurasi
  alert itu sendiri. Bila kombinasi `enabled=1` + cron alert +
  gateway live terport ke produksi, worker akan mencoba kirim
  dalam ≤5 menit tanpa keputusan aktivasi owner.
- **Rekomendasi butuh otorisasi owner** (tidak dilakukan di
  sini): set `enabled=0` di deV2 + cabut/parkir entri alert
  crontab root (pola D35 warganet), atau catat tertulis
  pengecualian; tambah guard `enabled` di awal
  `qris_alert_flush()` (freeze baru + harness negatif + regresi
  terarah); produksi jangan pasang cron alert dan jangan seed
  `enabled=1` sebelum keputusan aktivasi terpisah, diverifikasi
  di preflight port termasuk crontab root.

## 5) Jalur 5 — Preflight checkpoint DB warganet tertulis, jendela menunggu konfirmasi owner

Rincian `audit70-preflight-wg.md` (paket eksekusi, **belum
dijalankan**).

- **Checkpoint DB warganet tertulis** atas artefak persis SQL
  Warganet audit69-sql `dd3fa64d…` (31 tabel, ALTER, 4 seed +
  4 assert, 73 trigger, tanpa `DEFINER=` eksplisit dan tanpa
  `USE`): urutan preflight hari-H sembilan gerbang, perbandingan
  definisi skema target vs DDL sebelum eksekusi (mismatch
  `IF NOT EXISTS` = STOP), eksekusi satu sesi tanpa `--force`
  dengan `lock_wait_timeout` terbatas di luar berkas dan abort
  pada error, backup hari-H + restore drill sebelum fence naik,
  quiescence operasional (`min=1` bukan quiescence), verifikasi
  pasca-DDL termasuk 73 trigger + definer dan kegagalan parsial,
  smoke legacy di dalam fence, dan rollback = pause/manual
  (bukan restore, bukan drop).
- **Jendela 60 menit menunggu konfirmasi owner persis:**
  alokasi 60 menit Warganet sudah ada (90 menit v2New terpisah),
  Warganet dulu, off-peak, menghindari cron 10:00–10:05, tetapi
  tanggal + jam mulai–selesai **belum dikonfirmasi owner** dan
  paket ini tidak mengarangnya. Pilihan checkpoint-dulu vs satu
  jendela dengan port juga keputusan owner sebelum jadwal
  dikonfirmasi.
- **Definer least-privilege belum terverifikasi:** berkas tanpa
  `DEFINER=` berarti user eksekusi menjadi definer ke-73
  trigger; user migrasi khusus yang stabil (bukan root, bukan
  user aplikasi harian ber-`ALL PRIVILEGES`) beserta hak persis
  dan gerbang binlog/trust wajib dibuktikan sebelum hari-H.
  Pembuatan/grant user itu sendiri mutasi produksi berizin
  terpisah dan tidak boleh dikarang di jendela.
- Paket ini tidak menjalankan probe, DDL, atau mutasi produksi
  apa pun. Catatan urutan: teks paket jalur 5 masih menyebut
  blocker port audit69 sebagai terbuka pada lingkupnya;
  keadaan sesudah jalur 1–3 audit70 adalah guard `apply_note`
  tertutup di staging (§1), mekanisme bootstrap deny+merchant
  warganet teruji (§2), dan BANGKA satu identitas terverifikasi
  rencana+staging (§3) — tetapi aplikasi produksi ketiganya
  tetap BLOCKED gerbang DDL/jendela, sehingga checkpoint DB
  tetap tidak mengizinkan port/alokasi.

## 6) Matriks status dan kesimpulan

| Butir | Status |
|---|---|
| Guard `apply_note` + regresi warganet freeze `40db6c8b…` | **PASS** staging 639/0 |
| Bootstrap deny + merchant warganet (mekanisme) | **PASS** staging harness 62/0; aplikasi produksi **BLOCKED** DDL/jendela |
| Kebijakan NULL → `__default__` warganet | perilaku **PASS**; **BLOCKED** konfirmasi owner |
| SQL verifikasi + seed-gate v2New hash `21638ab3…`/`e0190a89…` | **PASS** bayangan staging harness 64/0; rehearsal klon 10.5.28 **NOT RUN** |
| Mapping BANGKA satu merchant/satu alias | **PASS** rencana+staging; eksekusi produksi **BLOCKED** jendela |
| Trigger callback membekukan `authoritative_txn_id` | **FAIL** level DB; guard aplikasi PASS terbaca; patch **belum diterapkan** |
| Alert deV2 no-send | **PASS hasil** staging; konfigurasi `enabled=1`+cron **FAIL** terhadap D35 |
| Preflight checkpoint DB warganet | **tertulis**; jendela 60 menit + definer least-privilege **BELUM** terkonfirmasi/terverifikasi |
| Eksekusi produksi (DDL/bootstrap/create/sync/port) | **BLOCKED** — bukan RELEASE APPROVED |

Produksi tidak dieksekusi, 918/919/920 lestari, containment ON,
checkout OFF, min=1, B14/CAPTURE false, Tripay deferred,
D19/D35 tetap. **HOLD preflight — bukan RELEASE APPROVED.**

Mohon **re-audit independen** atas bundle ini beserta
`audit70-sql/` (hash `21638ab3…` dan `e0190a89…`, manifest
`b346d518…`), dan **keputusan owner** atas:

1. **Jadwal jendela** persis (60 menit Warganet; 90 menit v2New
   terpisah) termasuk pilihan checkpoint-dulu vs satu jendela
   dengan port, dan user definer least-privilege;
2. **Kebijakan NULL default** warganet: NULL/kosong =
   `__default__` terotorisasi, atau blokir alokasi NULL/kosong
   sebelum port;
3. **Patch trigger callback** `authoritative_txn_id` kedua
   billing (review+rehearsal sendiri) atau terima tertulis
   residual immutable level DB, termasuk keputusan kontrak
   kanonik ID antar-billing;
4. **Alert deV2**: otorisasi `enabled=0` + parkir cron alert
   (dan guard flush), atau pengecualian tertulis
   `enabled=1`+cron aktif selama enqueue NO-OP.

— tanpa menghidupkan backlog pasca-MVP sebagai prasyarat.
