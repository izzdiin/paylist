# Audit38 — P0 D20 (audit ChatGPT PR #8 7646865593): staging saja

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT PR #8 `7646865593`
(PARTIAL/RELEASE HOLD), bukti sebelumnya `audit37.md`, `audit37-dev2.md`,
`audit37-wg.md`, `audit36-d20.md`. **Lingkup:** STAGING kedua billing saja —
deV2 (stbjkt, container `deV2` :4600, DB terisolasi) dan warganet staging
(laptopgrt2, container `warganet-staging` :3110). Tanpa produksi, merge,
pilot, capture, replay antrean lama. Log 918/919/920 tidak disentuh
(tetap `logged` 3/3 kedua billing, awal dan akhir). Status keseluruhan
tetap **PARTIAL / RELEASE HOLD**; re-audit independen diminta. D21 tidak
dikerjakan pada putaran ini (tugas P0 saja).

Bukti mentah: `a38/` (harness, runner, drive, log termasuk run gagal
`drive-dev2-run1.log` 50 PASS/1 FAIL harness dan `drive-wg-run1.log`
31 PASS/7 FAIL harness, log deploy, log inspeksi).

## Hasil akhir

| Drive final | PASS | FAIL | Log |
|---|---:|---:|---|
| deV2 P0 (inspeksi, rollback, transisi ref, ledger manual, lomba manual vs auto, cleanup) | **51** | 0 | `a38/drive-dev2.log` |
| Warganet P0 (inspeksi, rollback, transisi ref, riwayat >50 klaim, lomba manual-release vs auto, authz, cleanup) | **38** | 0 | `a38/drive-wg.log` |
| **Total** | **89** | **0** | |

Run gagal yang dipertahankan dan didiagnosis (harness, bukan produk):
deV2 run1 satu FAIL ekspektasi masa aktif lomba (pelanggan fixture sudah
+30 dari mode rollback; hasil lomba sendiri tepat satu settlement).
Warganet run1: ekspektasi pemilik konflik riwayat-51, dan skenario lomba
memakai pembayaran asli di dalam 72 jam (baris `spent`, jalurnya resolve,
bukan manual-release) — diperbaiki ke luar jendela seperti Audit37.
Satu iterasi berikutnya warganet gagal dua butir harness (baris kunci
nominal sisa run sebelumnya; nama `via` D20 vs A37) sebelum run final
38/0. Semua fixture run gagal dibersihkan.

## 1. Inspeksi mandiri claim helper / schema / backfill / otorisasi manual

### deV2

- **Schema** `qris_spent_claims`: PK `(account, claim_key)`, indeks
  `(account, amount)` dan `(log_id)`, tanpa FK ke log. Kolom: account,
  claim_key (SHA-256 `a37-amt\0{account}\0{amount}`), amount, log_id,
  proforma_id, fingerprint_hash, receipt_ref, claim_kind
  (`amount`/`operator-release`/`backfill`, kini +`manual-ledger`),
  evidence_key_hash, created_at. Tidak ada judul/teks mentah, nomor HP,
  atau payload (terverifikasi query kolom di harness).
- **Helper** `qris_claim_spent`: insert atomik di transaksi apply;
  duplikat 1062 → baca pemilik; milik log sama = idempoten, milik lain =
  tolak + karantina di apply. Pelepasan operator menanam klaim kedua
  terikat hash kunci bukti; apply memverifikasi ikatan bukti
  (`qris_evidence_bindings` log+proforma) sebelum melepas — parameter
  pemanggil saja tidak cukup. Namespace `qris-pool` (pool settlement,
  bukan provider). Konsekuensi yang disadari dan berbeda dari warganet:
  klaim deV2 murni nominal, jadi dua pembayaran ShopeePay bereferensi
  **berbeda** bernominal sama pun tertahan sampai operator melepas
  berbukti (teruji mode `ref`). Fail-closed, beban operator lebih besar.
- **Backfill** (migrasi Audit37, diverifikasi ulang live): 70 log
  ter-apply, 54 nominal berbeda, 54 klaim `backfill`, **uncovered = 0**
  (setiap nominal ter-apply punya klaim dasar). Tabrakan historis:
  14 nominal bertabrakan, 30 log di dalamnya (histogram: 40 nominal ×1
  log, 12×2, 2×3). Satu klaim per nominal, pemilik log ter-apply
  paling awal; pembayaran asli historis bernominal sama memang pernah
  terjadi dan kini tertahan klaim itu.
- **Celah backfill yang ditemukan**: backfill hanya dari log ter-apply.
  Settlement manual tanpa log (282 baris pemasukan `Manual`; hanya
  179 ter-join ke proforma, hanya 3 yang proformanya masih berkode unik)
  tidak punya klaim — inilah bypass eksplisit Audit37, ditutup di §3.
  `tanggal_pembayaran` pemasukan hanya tanggal dan diisi operator
  (bisa backdate); tidak ada `created_at` di pemasukan.
- **Otorisasi manual release aktual**: endpoint `qris_rematch.php`
  POST saja, sesi + CSRF (`csrf.php`) + role DB
  `administrator`/`super administrator` (fail-closed 403; tanpa sesi
  teruji HTTP 401). Fungsi `qris_force_match`/`qris_resolve_spent`
  sendiri tidak memeriksa otorisasi — otorisasi hidup di endpoint;
  pemanggil CLI/harness melewatinya (dicatat apa adanya). Bukti wajib,
  provider wajib bila bukti memuat nomor panjang, bukti ambigu/
  terpencar ditolak, ikatan bukti unik permanen.
- **Otorisasi finance manual**: `finance/in.php` hanya sesi username +
  pembatasan router (`rs_requireCustomerAccess`); **tanpa CSRF, tanpa
  cek role, dan menerima GET**. Tanpa sesi teruji HTTP 401. Ini lebih
  lemah dari endpoint rematch dan dicatat sebagai residual (§5), bukan
  diubah di luar scope P0 ini selain penanaman klaim.
- **Temuan kecil lain**: PK `qris_receipt_claims` hanya `receipt_ref`
  (kolom `account` tidak masuk PK; nilai account bukti
  `netter-shopeepay` berbeda nama dari namespace spent `qris-pool`).
  Karantina apply (klaim spent/ledger manual) meng-commit catatan +
  klaim resi yang sudah tertanam untuk log itu sendiri — klaim resi
  tidak yatim (terikat log tertahan; operator melepas log yang sama),
  tetapi log tertahan yang ternyata bogus akan terus memegang ref itu.

### Warganet staging

- **Schema**: `paylist_spent_claims` PK `(account, amount, identity_key)`
  (`ref:<ref>` / `noref` / `manual:<evidence_key>`),
  `paylist_spent_amount_locks` PK `(account, amount)` (baris kunci
  `FOR UPDATE` menyerikan apply senominal), `paylist_manual_releases`
  unique `log_id` + unique `evidence_key`. Klaim menyimpan nominal,
  hash sidik, id log/payment, idtrx, receipt_ref; rilis manual menyimpan
  aktor, **evidence_key apa adanya (bukan hash)**, provider, nominal,
  consumed_at, idtrx ledger.
- **Helper** `paylist_claim_spent`: kunci nominal → cek konflik →
  konsumsi rilis manual atomik → insert klaim, semua di transaksi apply
  (termasuk cabang top-up). Aturan konflik: klaim `noref`/`manual`
  menahan apa pun berikutnya; dua ref provider berbeda boleh lunas;
  ref hilang sesudah klaim bereferensi tertahan.
- **Dua cacat ditemukan inspeksi dan diperbaiki putaran ini**:
  1. **LIMIT 50 pada cek konflik**: bentuk lama memindai 50 klaim
     pertama dan melewati ref berbeda. Sesudah >50 pembayaran
     bereferensi berbeda bernominal sama, klaim `noref`/`manual` di
     urutan ke-51+ tidak terlihat dan replay tanpa ref lolos. Query
     konflik kini terarah di SQL (predikat konflik, `LIMIT 1`), untuk
     klaim maupun log ter-apply lama. Teruji mode `history51`:
     51 klaim ref + 1 klaim noref terakhir; replay noref dan ref baru
     sama-sama tertahan.
  2. **Pelepasan manual longgar**: konflik lama melewati cek bila ada
     baris rilis apa pun untuk log itu (beda nominal/terkonsumsi pun
     lolos di matcher; apply memang menolak belakangan), dan
     `paylist_manual_release_row` menelan exception menjadi `null`
     (tabel rilis hilang = dianggap tidak ada rilis). Kini: rilis
     hanya melewati konflik bila nominal cocok dan belum terkonsumsi;
     tabel tidak terbaca = fail-closed `-1`.
- **Backfill** diverifikasi ulang live: 56 log ter-apply (semua
  `matched`), 42 nominal berbeda, 42 klaim (semua `noref`),
  **uncovered per identitas = 0**. Tabrakan historis: 10 nominal,
  24 log (32×1, 8×2, 1×3, 1×5). Backfill warganet hanya mengambil log
  `matched` + ter-apply; saat inspeksi tidak ada log ter-apply
  berstatus lain, jadi tidak ada yang terlewat hari ini — tetapi
  log ter-apply yang statusnya kelak berubah tidak akan ter-backfill
  ulang; klaim durable yang sudah tertanam yang melindunginya.
- **Otorisasi manual release aktual**: endpoint `paylist_rematch.php`
  POST, sesi + CSRF `hash_equals` + role DB
  `administrator`/`super administrator`; tanpa sesi teruji HTTP 401
  pada drive ini; login admin + CSRF + tombol UI teruji Audit37.
  Fungsi `paylist_manual_release` sendiri tanpa cek otorisasi (sama
  seperti deV2, otorisasi di endpoint). Bukti unik wajib, payment
  tujuan UNPAID berkode unik nominal persis, aktor/bukti/provider
  tercatat, bukti pakai-ulang ditolak, rematch sesudah lunas tercegah.

## 2. Verifikasi harness nyata

### Rollback transaksi apply (kedua billing, 6+6 PASS)

Pemasukan idtrx duplikat ditanam; apply gagal **sesudah** klaim resi +
klaim spent tertanam di transaksi. Hasil kedua billing: klaim spent
ikut rollback (0 baris), klaim resi ikut rollback (0), proforma/payment
tetap UNPAID, pelanggan utuh, outbox 0, log belum applied; warganet
baris kunci nominal yang baru lahir ikut rollback (0). Retry sesudah
penghalang dihapus: lunas, klaim tepat 1. Tidak ada klaim yatim.

### Manual release vs auto release konkuren (tepat satu settlement)

- **deV2** — lomba barrier epoch: finance manual nyata
  (`finance/in.php`, sesi `system`) melunasi proforma A vs apply
  otomatis melunasi proforma B bernominal sama, bersamaan. Hasil run
  final: apply menang (B PAID), finance menerima **409** "baru saja
  dilunasi jalur lain (klaim amount, umur 0 dtk)" dan rollback penuh
  (A tetap UNPAID). Tepat satu proforma PAID, pemasukan tepat 1, klaim
  nominal tepat 1, masa aktif bertambah tepat sekali. Arah sebaliknya
  (manual menang lebih dulu) teruji sekuensial di mode manual-check:
  event berikutnya tertahan klaim manual-ledger. Serialisasinya insert
  klaim yang sama; yang kalah tidak pernah melunasi kedua kalinya.
- **Warganet** — lomba barrier: `paylist_manual_release` berbukti vs
  rematch otomatis atas log tertahan yang sama (pembayaran asli kedua
  di luar 72 jam). Hasil: manual menang, auto tertahan/tidak
  melunasi; payment PAID tepat sekali, pemasukan tepat 1, klaim
  `manual:` tepat 1, rilis terkonsumsi tepat 1, masa aktif tepat 30.

### Transisi referensi (9 + 8 PASS)

Kedua billing: ref muncul sesudah klaim noref → tertahan, dilepas
dengan bukti ref itu sendiri → lunas + klaim pelepasan; ref hilang
sesudah settle bereferensi → tertahan; ref sama nominal beda →
tertahan dedupe eksak. Perbedaan disadari: ref **berbeda** nominal
sama di warganet matched + lunas (terbukti pembayaran berbeda), di
deV2 tertahan klaim nominal lalu dilepas berbukti.

### Cakupan tabrakan historis

Angka §1: deV2 70 log/54 nominal/14 nominal bertabrakan/30 log,
uncovered 0; warganet 56/42/10/24, uncovered per identitas 0.
Ditambah uji sintetis riwayat >50 klaim warganet (mode `history51`,
4 PASS) yang membuktikan cakupan tidak berhenti di 50 baris pertama.

## 3. deV2 manual settlement tanpa log — rekonsiliasi ledger manual

Diimplementasikan di staging deV2, dua lapis, sebelum settlement
otomatis, tanpa silent drop:

1. **Prospektif (klaim manual-ledger)**: `finance/in.php` kini menanam
   klaim dasar yang sama di dalam transaksi manual
   (`claim_kind='manual-ledger'`, `log_id=0`, `proforma_id` manual)
   atas nominal harapan QRIS proforma manual (dasar + fee 0,7% +
   kode_unik, dibaca dari baris proforma terkunci). Event Paylist
   berikutnya bernominal itu tertahan penjaga klaim spent permanen
   dengan catatan menyebut settlement manual + proforma. Klaim
   pemenang yang baru lahir <10 menit (lomba manual vs otomatis /
   pencatatan ganda) → finance rollback + **409**, tepat satu
   settlement. Klaim lama (pembayaran bulan sebelumnya) tidak
   memblokir manual berikutnya (`exists-old`); respons finance kini
   memuat `manual_claim: planted|exists-old|kode-unik-null`.
   Kegagalan menanam klaim = rollback + 500 fail-closed.
2. **Retrospektif (pindai ledger 7 hari)**: matcher (sebelum kandidat
   dan pada identitas kandidat) + apply (penegak lomba, sesudah klaim
   resi, sebelum klaim spent) memindai pemasukan `metode='Manual'`
   dengan `tanggal_pembayaran` dalam 7 hari terakhir s.d. besok,
   query terarah (tagihan persis nominal/dasar, pelanggan kandidat,
   atau proforma manual berkode — bukan pindai N baris terbaru).
   Cocok bila: (a) tagihan manual == nominal event persis, (b)
   proforma manual ter-join (INV→PRO) masih berkode dan nominal
   harapannya == nominal event, atau (c) identitas kandidat:
   pelanggan sama + tagihan manual == dasar kandidat. Event cocok
   dikarantina `logged` + suspected + catatan menyebut idtrx manual,
   tanggal, dan jenis cocok; `spent_of_log_id` tidak ditulis.
   Rematch otomatis tetap tertahan. Satu-satunya lepas: force-match/
   resolve operator berbukti independen unik; apply memverifikasi
   ikatan bukti log+proforma sebelum melewati tahan ledger, dan
   jejak `lepas-tahan-manual-ledger` tertulis di catatan akhir.

Teruji nyata (mode manual-check 8, manual-ledger 8, kodenull 3,
race 4 PASS):

- Finance manual nyata proforma A (`manual_claim: planted`) → event
  nominal sama tertahan, proforma B UNPAID, catatan menyebut
  settlement manual → operator lepas berbukti → B PAID, jejak
  lepas-tahan-manual-ledger, pemasukan tepat 2.
- Ledger retrospektif tanpa klaim (tagihan manual = nominal persis):
  matcher tertahan `via=manual-ledger`, apply paksa matched
  dikarantina tanpa settlement, operator lepas berbukti lunas.
- Identitas pelanggan+dasar: tertahan, rematch tetap tertahan,
  lepas berbukti lunas.
- Manual berkode unik NULL: finance `manual_claim: kode-unik-null`
  (tidak ada klaim yang bisa ditanam), event tertahan lapis identitas.
- Manual 8 hari lalu: tidak menahan; event matched + lunas (batas
  jendela bekerja dua arah).

Batas jujur: manual lama yang di-backdate >7 hari, manual berkode
NULL yang event-nya tiba >7 hari kemudian, dan manual lewat penulis
lama lain (`cust/in.php`, `finance/status.php` — tidak menanam klaim;
hanya tertangkap pindai bila masuk pemasukan `Manual` dalam jendela)
tetap residual. Klaim manual-ledger permanen hanya lahir dari
`finance/in.php` berkode unik.

## 4. Privasi/retensi klaim permanen + beban operator

### Apa yang disimpan, berapa lama

- **deV2 klaim**: hash kunci nominal, nominal, id log/proforma, hash
  sidik ternormalisasi, receipt_ref provider, hash kunci bukti,
  waktu. Tanpa nama, HP, judul/teks mentah, payload. **Warganet
  klaim**: nominal, identity_key (memuat receipt_ref atau evidence_key
  apa adanya untuk klaim manual), hash sidik judul+teks, id
  log/payment, idtrx. **Rilis/ikatan bukti kedua billing** menyimpan
  evidence_key apa adanya + aktor operator + provider — ini referensi
  transaksi yang dimasukkan operator, bukan isi notifikasi pelanggan,
  tetapi tetap data keuangan yang harus diperlakukan sensitif.
- **Retensi: permanen selama pool nominal aktif, tanpa TTL.** Itulah
  gunanya klaim durable: menghapus klaim membuka replay nominal itu,
  dan retensi/purge log tidak boleh menghapus klaim. Purge klaim hanya
  aman bila pool/akun ditutup permanen dan tidak ada lagi event yang
  bisa tiba untuk nominal itu; keputusan purge adalah keputusan owner
  tertulis, bukan cron. Tinjau bersamaan dengan retensi data keuangan
  (pemasukan/proforma), karena klaim tanpa ledger pasangannya tidak
  bisa diaudit. Ukuran: satu baris kecil per nominal (deV2) atau per
  nominal+identitas (warganet); pertumbuhan sebanding jumlah nominal
  unik yang pernah lunas, bukan jumlah event.
- **Akses**: klaim/rilis hanya dibaca jalur matcher/apply/operator;
  tidak diekspos ke pelanggan. Bukti operator jangan memuat data
  pribadi pelanggan (nama/HP) — cukup referensi transaksi merchant/
  bank. Log aplikasi tidak mencetak evidence_key utuh di luar
  apply_note baris terkait (apply_note memang memuat bukti + aktor
  untuk audit operator).

### Beban operator yang disadari

Fail-closed berarti pembayaran asli bernominal sama berikutnya
**selalu** butuh keputusan operator, kecuali warganet dua ref provider
berbeda. Di deV2 itu termasuk ref berbeda dan pembayaran sesudah
settlement manual; di kedua billing termasuk pembayaran bulanan
bernominal sama dengan sidik identik. Tambahan Audit38: event yang
cocok ledger manual 7 hari (termasuk pelanggan yang membayar manual
lalu QRIS sah untuk tagihan berikutnya dalam seminggu) tertahan;
finance manual yang menabrak klaim berumur <10 menit menerima 409
dan harus diulang sesudah review/jendela. Beban ini harga mencegah
satu pembayaran melunasi dua tagihan; mitigasinya antrean tertahan
yang terlihat (filter belum cocok, catatan menyebut pemilik klaim/
idtrx manual) dan jalan lepas satu langkah berbukti. Volume tahan
perlu dipantau owner sebelum pilot: bila mayoritas tahan adalah
pembayaran sah bulanan, kebijakan nominal deV2 (vs identitas ref
warganet) layak ditinjau ulang sebagai keputusan owner, bukan
dilonggarkan diam-diam.

### Membedakan pembayaran asli bernominal sama dari replay

Nominal + sidik generik **tidak pernah** cukup. Prosedur operator:

1. Baca catatan tahan: pemilik klaim (log/proforma manual/idtrx
   manual) dan waktu settlement pertama.
2. Minta bukti independen pembayaran kedua: referensi transaksi
   merchant/bank yang **berbeda** dari pembayaran pertama (nomor
   transaksi ShopeePay/GoPay, referensi bank), waktu transaksi, dan
   konfirmasi pembayar. Screenshot nominal saja bukan bukti.
3. Cocokkan bukti ke sumber tepercaya (aplikasi merchant/bank),
   bukan hanya ke teks notifikasi yang tertahan itu sendiri.
4. Lepas lewat force-match (deV2) / manual-release (warganet) /
   resolve (baris spent <72 jam) dengan bukti itu + provider yang
   benar. Sistem mengikat bukti secara unik permanen: bukti yang
   sama tidak bisa melepas log ketiga (teruji Audit37; pola sama
   dipakai pelepasan Audit38).
5. Bila bukti sama dengan pembayaran pertama atau tidak ada bukti
   independen: jangan lepas; baris tetap tertahan terlihat, bukan
   dihapus. Replay tanpa bukti baru tetap tertahan klaim dasar.

Teruji putaran ini: pembayaran asli kedua tertahan lalu lunas
berbukti di kedua billing (ref muncul, ref berbeda deV2, ledger
manual), dan replay/ref sama tetap tertahan.

## 5. Berkas berubah + SHA + backup

Deploy via singlewriter lock bersama `--wait 120` + intent deploy
(deV2), backup `.bak` di luar webroot, `php -l` bersih semua, smoke
bayar 200 / notify 401 (deV2), root 302 / notify 401 (warganet).

| Host | Berkas | SHA sebelum | SHA sesudah (live) |
|---|---|---|---|
| deV2 | `bayarQR/qris_match.php` | `9bb82b38aed3fee2c7cf1fb5789ad0375ed6a3e57d7313eedb54a5cc81b17b7a` | `2aa1d8028c3dab6515d4fc134b93d344fac5f6911c79194c83825e9a0daa7e6d` |
| deV2 | `bayarQR/qris_apply.php` | `97c3a764792d6e277c1a985e59da1d43b3d0af2f9fc4eb590a3ce5c9dd1fe105` | `b086decf3ee782cd33345a83e72978293cdc96e5190397e55782ea025fbead68` |
| deV2 | `finance/in.php` | `0c0aa2e4537275a86d0217e65e8f363a6edf58c529eab0cf614e55c179c9e46c` | `cb8c57e7272d33862038ca10501e1a49b2849823ade683daa83ba7a29fe68978` |
| warganet | `paylist/paylist_match.php` | `433fd38b616926a029097c3c1e440ce7a6bc2f75f3de5b4bf09acfde2471b783` | `00bae6315b779a365121a3c01b6a25ff4f6e86bbf74fa8aad3baf9a695ebaac2` |

Backup: deV2 `/usr/local/app/deV2/backup-audit38-20261212/`
(3 `.bak-20261211-audit38` + 1 `.bak-20261211-audit38v2` untuk iterasi
query terarah ledger; nama tanggal 20261211 berasal dari skrip
singlewriter lama), warganet
`/usr/local/app/app-warganet-staging/backup-audit38-20261212/`
(1 `.bak`). Iterasi v2 deV2 hanya mempersempit query pindai ledger
dari LIMIT 200 menjadi query terarah; drive final 51/0 dijalankan
pada SHA v2.

Keadaan akhir terverifikasi kedua billing: fixture A38 bersih 0
(proforma/payment, log, pemasukan, pelanggan, klaim manual-ledger),
outbox 0, provisioning 0, log 918/919/920 `logged` 3/3, kontrol
deV2 P998 PAID/330/10/2027-11-06 utuh, warganet P997 ISOLIR/0/0 utuh,
klaim kembali 54 backfill (deV2) / 42 (warganet), rilis manual 0.
Berkas harness di `/tmp` container dihapus. Tidak ada kiriman
WA/email sungguhan (kontak fixture kosong; outbox hanya pending di
bawah flock drive lalu dibersihkan).

## 6. NOT RUN / residual

- Produksi, merge, pilot, capture, push/posting PR: **NOT RUN**.
  D21: tidak dikerjakan putaran ini. Response-loss Android:
  BLOCKED/NOT RUN. D17 NOT RUN, D19 owner-handled, legacy
  collision/cross-channel/evidence hold tetap terbuka.
- Regresi penuh D20/x4c/Audit34/Audit35 **NOT RUN** putaran ini;
  yang dijalankan drive P0 terarah 89 PASS di atas SHA final.
  Perubahan matcher deV2 (kandidat kini memuat idtrx; penjaga ledger
  manual) dan konflik warganet dapat memengaruhi ekspektasi regresi
  lama (mis. nominal fixture yang cocok ledger manual fixture lain);
  re-run konsolidasi diminta auditor sebelum GO.
- Residual manual: backdate >7 hari, kode-unik NULL + event >7 hari,
  penulis manual lama lain, `finance/in.php` tanpa CSRF/role dan
  menerima GET, fungsi release tanpa otorisasi internal (endpoint
  yang menjaga), evidence_key tersimpan apa adanya, PK klaim resi
  deV2 tanpa account, klaim nominal deV2 menahan ref berbeda.
- Lomba deV2 yang teramati dimenangkan apply (manual 409); arah
  manual-menang teruji sekuensial, bukan sebagai pemenang lomba
  barrier. Klaim serialisasi bertumpu insert klaim yang sama.

Mohon re-audit independen atas P0 di atas. Tanpa GO/merge/produksi/
pilot/capture sampai owner memutuskan.
