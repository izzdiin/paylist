# Audit99 jalur A — Kompatibilitas topup existing Warganet vs kandidat fail-closed

Tanggal: 19 Des 2026, 11:47–11:57 WIB. Bahasa: Indonesia.
Status keseluruhan tetap **NO-GO / RELEASE HOLD, release OFF**.
Dokumen ini bukti uji staging/iso saja, bukan GO, bukan izin
merge/deploy/pilot/provisi/DDL/capture/replay/charge/kirim live.

Dasar: re-audit audit98 `review-7860974714.txt` (topup existing
direkomendasikan INCLUDE sebagai kompatibilitas, bukan fitur baru;
12 PAID berkode + 2 UNPAID kandidat = overlap nyata) dan keputusan
owner `review-7860995783.txt` D-A98-1 (APPROVED uji kompatibilitas
staging: topup vs tagihan termasuk nominal sama, eligibility
merchant/account, duplicate/ambiguous, hold/drain, tepat satu
settlement/credit+ledger/outbox **atau karantina aman**; checkout
legacy + Midtrans production dipertahankan; jangan filter/disable
topup produksi, jangan sentuh 2 kandidat outstanding).
Audit98 `d2.md` §4: eksklusi topup terbukti TIDAK ada di produksi
(checkout `?qris=1` tanpa cek layanan → matcher tanpa filter
layanan → cabang apply topup; 12 PAID berkode, 2 UNPAID berkode,
12 log matched).

## Kandidat dan metode

- Tree kandidat staging audit87 terintegrasi
  (`audit87-integrated-work/final`), hash terverifikasi di dalam
  container iso pada run final:
  - `paylist/paylist_match.php` sha256 `ab236d379f66fd5ca9258543ab1af40fde1ce93f6e2ab425dc7be865a5531915`
  - `paylist/paylist_apply.php` sha256 `fdf90c6a01e27e727c34c3d66a890a3aa33441c923ead30a8e9e87dfa53e98a4`
  - `paylist/notify.php` sha256 `bf686ae9f7e848c8960da95fa2bd7fe34d9791b237efc3f46fe5282af62504e1`
  - `payment/checkout.php` sha256 `93a2b5b1aec6199aef93dc019baf3892c2dd5a3ff7cbe6ec0c0c02663b8e074b`
- Iso di laptopgrt2 (staging): container MariaDB 10.11.14 sekali
  pakai `--network none`, container PHP `html-v2-php8` berbagi
  netns yang sama. Skema `warganet_staging` diimpor **tanpa data**
  (`mariadb-dump --no-data`, read-only, 79.977 byte) ke DB
  `a99_iso`; seed seluruhnya sintetis. Produksi tidak disentuh,
  staging hanya dibaca skemanya, nol charge/kirim live (outbox
  hanya dihitung barisnya). Cleanup terverifikasi:
  `container iso sisa=0`.
- Fungsi kandidat **asli** yang dieksekusi:
  `paylist_find_candidates`, `paylist_match_notification`,
  `paylist_duplicate_notification`, `paylist_apply_payment`,
  `paylist_manual_release`. Bukan reimplementasi.
- Seed cermin agregat audit98: 12 topup `TopUp-Saldo` PAID berkode
  unik, 2 topup UNPAID berkode kandidat (tagihan 50.000 kode 101 →
  nominal harapan 50.451; 75.000 kode 102 → 75.627), 1 topup UNPAID
  tanpa kode, 1 pelanggan pesaing nominal sama persis dengan topup
  kedua (75.000/102), 1 pelanggan tunggal (100.000/103 → 100.803),
  mitra sintetis saldo awal 7.000, ledger generasi alokasi
  (`paylist_allocation_generations`, kind `alloc`) sebelum waktu
  event untuk tiap kandidat — syarat eligibilitas temporal audit57.
  Target topup memakai `id_pelanggan` = no_hp mitra format
  Indonesia `089900000001` (sintetis), sesuai model data existing
  (audit98 §4 / cabang apply: id_pelanggan baris topup = no_hp).
- Harness: `audit99-harness.php` sha256
  `2c8140d671163e446833acca0adf17a3cabd5bf9686f19be153923ceba790aa5`;
  runner `audit99-run.sh` sha256
  `7c5fa3d6f278e409c889a27595824e0faa5bbc6aa14b8c9b42070f6483fe4f2f`;
  log run final `audit99-run7.log` sha256
  `e5978218c8c48d117ab86c67ba9a8f7074304fb04f43d9398bb633c72ae4faab`.
  Run 1–6 adalah kegagalan setup harness (user iso, kolom NOT NULL
  seed, placeholder, ledger generasi belum di-seed sehingga
  temporal-uncertain, DB iso lambat hidup) — log dipertahankan,
  bukan bukti kandidat. Run7 adalah bukti final.

## Hasil: PASS=17 FAIL=4 (satu akar masalah)

### PASS (17)

- **Eksklusi tidak ada, terkonfirmasi runtime kandidat** (A1–A5):
  nominal topup UNPAID berkode = tepat 1 kandidat (baris topup itu
  sendiri); query kandidat tidak memilih kolom `layanan` (matcher
  buta layanan); nominal sama topup vs pelanggan = 2 kandidat
  bersaing; 12 topup PAID berkode = 0 kandidat (tidak kredit
  ulang); topup UNPAID tanpa kode bukan kandidat. Statik:
  `payment/checkout.php` blok QRIS berkomentar "hanya tagihan
  pelanggan, bukan top-up saldo" tetapi gerbangnya hanya
  `isset($_GET['qris'])`, tanpa cek layanan — komentar bukan bukti
  eksklusi, sama seperti produksi audit98.
- **Keamanan uang fail-closed** (B3, C1–C2, D1–D2, E1–E2, F1, G1,
  H1): tabrakan nominal topup/pelanggan = `ambiguous`
  candidates=2 tak terikat durable, keduanya tetap UNPAID;
  nominal topup PAID lama dan nominal sebelum kandidat lahir =
  route-hold `ambiguous` candidates=0 durable; direct apply tanpa
  `operatorOverride` ditolak karantina; apply override tanpa tuple
  ditolak; pelepasan manual tanpa config otoritas release =
  `ok=false applied=false`, `authority_decision=BLOCK_DISABLED`,
  hold lestari; pkg asing nominal pelanggan tetap karantina
  terikat candidates=1 durable nol kredit. Invarian akhir:
  `applied=0`, saldo mitra tetap 7.000, `saldo_history`/
  `pemasukan_hotspot`/`pemasukan`/`paylist_effect_outbox` =
  0/0/0/0, 2 UNPAID kandidat awal tetap UNPAID, antrean operator
  5 baris ambiguous dari 5 log. **Tepat nol kredit di semua jalur
  otomatis/duplikat/apply langsung — tidak ada kredit ganda, tidak
  ada kredit salah sasaran.**
- **Duplikat payload beda** (B5): `durable=false` (notify 500 park
  rute sama), nol kredit.

### FAIL (4) — blocker kompatibilitas topup: karantina terikat topup tidak pernah durable

B1, B2, B4, D3 gagal dengan akar yang sama, terdiagnosis B2b:

- Event topup tunggal menghasilkan `ambiguous` candidates=1
  terikat payment topup yang benar, **tetapi `durable=false`**.
  Baris DB memang berubah `ambiguous` terikat payment, namun
  `matched_id_pelanggan` tersimpan `89900000001` — **nol depan
  no_hp mitra hilang** karena kolom skema staging
  `paylist_log.matched_id_pelanggan` bertipe `bigint(20)`,
  sedangkan `payment.id_pelanggan` `varchar(20)` dan
  `mitra.no_hp` `varchar(15)`.
- `paylist_fd_quarantine()` (first_delivery_guard) membaca ulang
  dan membandingkan persis `(string)matched_id_pelanggan !== $mid`
  (`'89900000001' !== '089900000001'`) → mengembalikan false →
  matcher `durable=false` → notify menjawab 500 park rute sama.
  Pengirim akan retry event yang sama; duplikat persis juga
  `durable=false` (B4), drain sesudah kandidat topup lahir juga
  `durable=false` walau ikatan payment terbentuk (D3). Ack bersih
  tidak pernah tercapai untuk topup ber-no_hp `08…`.
- Kontras pelanggan: target numerik tanpa nol depan (G1) karantina
  terikat `durable=true`. Jadi ini cacat khusus jalur topup
  (target = no_hp), bukan cacat karantina umum.
- Akibat lanjutan: apply atas ikatan itu ditolak pasangan ikatan
  tidak persis (E2: `klaim spent: pasangan ikatan log tidak persis
  target payment`), sehingga jalur kredit topup kandidat —
  termasuk pelepasan manual berbukti — tidak dapat mencapai
  cabang `paylist_apply_topup()` selama identitas target
  terpotong bigint. Uang aman (nol kredit), tetapi **settlement
  topup lewat kandidat mustahil dan antrean pengirim macet di
  retry 500** untuk format no_hp `08…`.

Ini temuan material baru dari uji kompatibilitas: jalur bersama
existing (legacy auto-apply) tidak peka pemotongan ini karena
apply membaca baris payment; ketepatan persis (exactness)
fail-closed kandidat justru mematahkannya. Cutover yang
memasukkan topup apa adanya akan menahan topup in-flight tanpa
ack dan tanpa jalan kredit — persis risiko yang diperingatkan
re-audit audit98.

## UNKNOWN / NOT RUN

- **Kredit topup tepat sekali (saldo+ledger+outbox): NOT RUN.**
  Alternatif owner "atau karantina aman" terpenuhi untuk keamanan
  uang, tetapi karantina topup sendiri tidak durable (FAIL di
  atas) dan pelepasan manual disabled tanpa otoritas terprovisi
  (F1). Bukti kredit tepat sekali cabang topup kandidat belum
  ada; tidak diklaim.
- **Eligibility merchant/account: UNKNOWN.** Matcher tidak
  memfilter merchant/account/pkg (G1 pkg asing tetap masuk
  karantina terikat); fail-closed menahan kredit, tetapi
  kebenaran merchant/account event tidak terbukti dari matcher.
  Custody sender g57 dan rute per-device tetap gerbang audit98.
- **Format no_hp mitra aktual: UNKNOWN** (tidak membaca data
  pelanggan/mitra produksi). Bila seluruh no_hp tersimpan format
  `62…` tanpa nol depan, pemotongan bigint tidak menggigit;
  format `08…` adalah format lazim dan yang diasumsikan cabang
  login mitra checkout. Verifikasi agregat format (hitung pola
  awalan saja, tanpa nomor) adalah langkah read-only berikutnya
  yang aman — belum dijalankan di jalur ini.
- **Tipe kolom produksi** `paylist_log.matched_id_pelanggan`:
  UNKNOWN dari jalur ini (produksi tidak di-query). Kandidat
  mensyaratkan bentuk skema staging (audit98 §3: kolom log
  produksi belum lengkap), jadi perbaikan harus masuk paket DDL
  staging-form itu, bukan diasumsikan sudah benar di produksi.
- Callback Midtrans topup existing (status-handler) tidak diuji
  di jalur ini; checkout legacy tidak diubah/dimatikan.

## Residual dan langkah berikut (tanpa patch di jalur ini)

1. **Blocker**: perbaiki identitas target topup sebelum cutover
   mencakup topup. Opsi minimum untuk keputusan owner/auditor:
   (a) ubah `matched_id_pelanggan` menjadi `varchar` pada DDL
   bentuk-staging + migrasi nilai existing, atau (b) normalisasi
   identitas target kanonis (mis. simpan no_hp persis di kolom
   string terpisah) — jangan melonggarkan perbandingan persis
   karantina/apply, karena exactness itu kontrol audit82–84.
   Patch hanya di branch/staging + regression test harness ini
   (B1/B2/B4/D3 harus hijau, G1/C1 tetap hijau) + composed test
   kredit topup tepat sekali lewat pelepasan manual berbukti di
   iso berotoritas. Produksi memerlukan keputusan terpisah.
2. Verifikasi agregat format no_hp mitra (pola awalan saja) untuk
   mengukur paparan aktual 2 kandidat UNPAID berkode — read-only,
   tanpa menyentuh barisnya, tanpa replay/rebind.
3. Gerbang audit98 lain tidak berubah: custody g57/rute, dashboard
   Midtrans, direct-origin/NAT, provisi principal/marker/sink,
   backup standby D1, operator/SLA manual review, GO owner.
   Checklist gate 15 diperbarui: eksklusi terbukti absen +
   kompatibilitas topup **FAIL/BLOCKED** oleh cacat identitas
   target di atas, bukan lagi sekadar UNKNOWN.

Kesimpulan: **FAIL** untuk kompatibilitas topup kandidat
(PASS=17 FAIL=4); keamanan uang fail-closed lulus (tepat nol
kredit, tanpa kredit ganda/salah sasaran), tetapi ack karantina
dan jalan kredit topup ber-no_hp `08…` patah oleh pemotongan
bigint. NO-GO / RELEASE HOLD tidak berubah.
