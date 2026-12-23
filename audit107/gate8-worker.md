# Audit107-C — Gate #8 receipt claim + worker (dokumen, tanpa rerun)

Tanggal: 20 Des 2026. Status **NO-GO / RELEASE HOLD, release OFF,
checkout OFF**. Menjawab re-audit audit106 PR #8 `7877197216`
(head `0fc0e06e1dc824fd5a332716dbbfa63828fd6928`, diterima scoped
iso 109/0). Dokumen ini tidak menjalankan ulang omnibus, tidak
memutasi staging/produksi, tidak dispatch. Bukti yang dikutip:
paket audit106 (`composed.md`, `query-map.md`, `run3.log`
sha256 `ada9b868…`, `harness.php`) + residual a102/a105.

## 1. Koreksi residual query-map: B1–B3 kini teruji

Baris residual di `query-map.md` audit106 — "cabang matcher yang
tidak terlatih harness (spent/disbursement/legacy-pause/merchant
v2/rematch) bila membutuhkan grant di luar daftar akan park
fail-closed" — **basi untuk B1–B3**. Run3 audit106 menguji ketiganya
di jalur notify WG restricted (iso):

| Cabang | Bukti run3 | Hasil persis |
|---|---|---|
| B1/B1b pencairan/disbursement | `B1`, `B1b` | Tertahan, bukan settlement; nominal sama dengan topup lunas → nol kredit kedua, `applied_at` kosong, `apply_note` pencairan (audit80) |
| B2 spent, dedupe baru | `B2` | Hold/ambiguous, nol kredit kedua, `apply_note` repost terpakai — periksa manual |
| B3 legacy-pause | `B3` | Hold ambiguous tak terikat, nol kredit, `apply_note` route-hold + SLA review ≤24 jam, penanda dibersihkan |

Koreksi scope yang jujur:

- B1–B3 terbukti **WG iso saja**. Tidak ada padanan B1–B3 v2 di
  harness audit106; jangan baca sebagai bukti v2.
- Yang **tetap belum terlatih** dari daftar residual lama hanya
  **merchant v2 / rematch** (lihat §4). Residual query-map yang
  benar sekarang berbunyi: cabang merchant v2/rematch belum
  terlatih harness restricted; bila membutuhkan grant di luar
  daftar, perilakunya park fail-closed menurut desain, tetapi
  durabilitas + visibilitas jalur spesifik itu belum terbukti
  (§4, UNKNOWN).
- Koreksi ini tidak menaikkan gate mana pun; ia hanya menghapus
  klaim basi "belum teruji" untuk B1–B3.

## 2. Gate #8 — tiga hal yang wajib dibedakan

Gate #8 di matriks audit106 tertulis "PASS-iso WG / v2 restricted
lengkap iso". Frasa "v2 restricted lengkap" terlalu lebar dan
dikoreksi di sini menjadi tiga status terpisah:

### 2.1 WG receipt claim — PASS-iso (diterima scoped)

- S1: notify Shopee principal WG (pkg fixture sintetis
  `com.shopeepay.merchant-sintetis`, teks berisi digit transaksi
  sintetis) → karantina terikat candidates=1 + watch anchor
  `provider=auto` tertanam, nol kredit.
- S2/S3: duplikat sebelum release ambiguous lestari; release
  operator berbukti digit sama → PAID, ledger tepat 1, duplikat
  sesudahnya ACK 200 matched.
- S4: writer receipt claim tepat 1 baris, `log_id` milik log
  Shopee yang sah, `account=warganet` (klaim atomik writer).
- S5: notify INSERT watch langsung + INSERT receipt claim
  langsung ditolak efektif (R2).
- Batas: pkg dan digit **sintetis**. Ini membuktikan mekanisme
  klaim WG di iso, **bukan** custody aplikasi Shopee nyata di g57.

### 2.2 v2 economic settlement/ACK — PASS-iso (diterima scoped)

- V1/V2: notify v2 (pkg fixture `id.co.shopee.pay`, teks
  "diterima di Netter" tanpa digit transaksi) → karantina terikat
  proforma persis, nol kredit; duplikat ambiguous lestari.
- V4–V9: release CLI executor tree v2 writer restricted →
  proforma PAID, ledger tepat 1, poin 7→17, masa 5→35,
  `applied_at` terisi; duplikat ACK matched nol kredit kedua;
  retry tuple identik idempoten; UNKNOWN (`applied=null`) ekonomi
  tepat sekali + duplikat/retry nol efek kedua.
- Ini bukti **ekonomi + ACK v2**, bukan bukti receipt claim v2.
  Baris V4 sendiri menunjukkan `receipt_ref=null`.

### 2.3 v2 exact receipt claim — NOT RUN

- Tidak ada cek di run3 yang membuktikan: watch anchor v2 dari
  digit receipt, klaim receipt v2 tepat 1 terikat log/account
  yang sah, klaim kedua atas receipt yang sama ditolak, atau
  notify v2 INSERT watch/receipt claim langsung ditolak khusus
  receipt (V3 menolak ops/releases/DELETE; X-v2 menolak fabrikasi
  applied/ikatan — keduanya bukan uji receipt claim v2).
- Fixture V1 memakai pkg `id.co.shopee.pay` yang tidak mengandung
  `shopeepay`; residual a102 mencatat pkg itu tidak melahirkan
  receipt/watch. Jadi jalur receipt v2 bahkan tidak terpicu di
  harness — konsisten dengan NOT RUN, bukan kegagalan produk.
- **Custody pkg Shopee aktual = UNKNOWN.** Package persis yang
  terpasang di g57, provider/account/merchant tujuannya, dan rute
  mana yang menerimanya (WG, v2, keduanya, atau tidak ada) adalah
  fakta owner (`owner-facts.md` #10). Tanpa fakta itu tidak ada
  klaim custody yang boleh dibuat, dan tidak ada uji v2 receipt
  yang boleh dirancang seolah rutenya hidup.

### 2.4 Rencana uji bersyarat — HANYA bila receipt route v2 enabled

Uji ini **rencana**, bukan eksekusi, dan hanya sah dijalankan bila
owner mengonfirmasi sekaligus: (a) pkg Shopee aktual di g57
persisnya apa, (b) notifikasi receipt-bearing dari pkg itu
benar-benar dirutekan ke v2, dan (c) rute itu termasuk scope MVP
(enabled), bukan dikecualikan. Bila salah satu tidak terkonfirmasi,
uji tidak dijalankan dan gate #8 ditutup scoped sebagai: WG claim
PASS-iso + v2 economic PASS-iso + rute receipt v2 **dikecualikan
eksplisit** dengan park durabel-terlihat (§4) — bukan diam-diam
dianggap lulus.

Bila syarat terpenuhi, satu uji sempit di iso disposable pada
versi engine staging v2 yang terkonfirmasi (bukan live, bukan
dispatch, fixture sintetis meniru format pkg/digit aktual yang
dikonfirmasi owner, tanpa payload/secret nyata):

1. Notify v2 receipt-bearing → karantina terikat proforma persis,
   watch anchor tertanam terikat log itu, nol kredit.
2. Release operator CLI berbukti digit persis → settlement tepat
   sekali **dan** receipt claim tepat 1 baris terikat
   `log_id`+account yang sah; duplikat sesudah release ACK matched
   nol kredit/klaim kedua.
3. Log kedua (dedupe baru) membawa receipt yang sama → park/
   karantina terlihat operator, nol kredit kedua, klaim tetap 1.
4. Notify v2 INSERT watch langsung dan INSERT receipt claim
   langsung → ditolak privilege (errno 1142/1143, bukan error
   lain yang menyamar sebagai penolakan).
5. Digit termutasi (satu digit beda) → tidak mengklaim receipt
   sah, park fail-closed, nol kredit.
6. Kontrol negatif: harness yang sama pada keadaan pra-fix/
   grant dilonggarkan harus gagal, agar PASS bukan vakum; catat
   jumlah cek dieksekusi + versi engine + hash harness.

Hasil uji ini, apa pun hasilnya, tidak membuka GO; ia hanya
menutup atau memblokir sub-item gate #8 v2.

## 3. Worker no-send — NOT RUN; rekomendasi: hold OFF untuk MVP

Fakta bukti:

- X6/X7 membuktikan **claim SQL** principal worker WG+v2:
  claim effect+alert sintetis tepat 1+1, tulis settlement/ledger/
  saldo/enqueue/log/payload ditolak privilege.
- Kode worker aktual (`effect_worker.php`/`alert_worker.php`
  basis audit89) **tidak dijalankan E2E**; composed audit106
  menyebut ia butuh fence supervisor + adapter kirim
  WA/email/MikroTik. Finalisasi nyata (status akhir, attempts,
  retry/backoff, crash di tengah claim, outcome kirim UNKNOWN)
  **NOT RUN**. Dispatch selama ini nol (attempts kandidat 0).

**Rekomendasi eksplisit: untuk MVP, worker/dispatch di-hold OFF
dan resolusi dilakukan operator.** Alasan:

1. Settlement MVP adalah containment + release operator CLI;
   kebenaran uang tidak bergantung pada dispatch effect/alert.
   Menyalakan worker menambah permukaan kirim live (WA/email/
   MikroTik) yang belum teruji E2E, tanpa kebutuhan finansial.
2. Uji no-send yang jujur bukan cek kecil: ia menuntut fence
   supervisor, adapter yang terbukti tidak menyentuh jaringan,
   dan semantik crash/UNKNOWN finalisasi. Membangunnya sekarang
   memperluas scope di luar penutupan staging-readiness audit107.
3. Effect/alert yang ter-enqueue tetap durabel sebagai baris
   pending; operator membaca antrean itu sebagai bagian resolusi
   `manual_review` (SLA ≤24 jam, gate #16) dan menindaklanjuti
   manual. Yang hilang hanya pengiriman otomatis, bukan catatan.
   Konsekuensi yang harus diterima sadar: alert tidak terkirim
   WA/email selama hold; visibilitas = antrean operator, bukan
   notifikasi. Bila owner menilai notifikasi otomatis wajib untuk
   penerimaan MVP, rekomendasi ini gugur dan alternatif di bawah
   yang berlaku — keputusan itu diminta sekali di
   `owner-facts.md` (#16), bukan diasumsikan.

Syarat hold OFF yang harus terverifikasi pada staging apply
(`staging-apply-plan.md`): tidak ada proses/cron worker kandidat
berjalan, attempts baris effect/alert kandidat tetap 0 selama
smoke, dan tidak ada jalur enqueue→kirim yang hidup diam-diam
lewat pool legacy untuk baris kandidat. Hold OFF adalah keadaan
yang diverifikasi, bukan sekadar niat.

Alternatif minimal **hanya bila** owner mewajibkan worker untuk
MVP: satu cek claim/finalisasi nyata no-send di iso — worker
aktual dijalankan dengan adapter kirim diganti stub di batas
adapter yang terbukti nol jaringan (bukan flag yang dipercaya
begitu saja), fence supervisor aktif, membuktikan claim tepat
satu pemilik, finalisasi status/attempts, dan crash sesudah claim
tidak menghasilkan kirim ganda maupun baris hilang. Tanpa cek itu,
worker tidak boleh dinyalakan; dengan cek itu pun dispatch live
tetap butuh GO terpisah.

## 4. Jalur merchant/rematch yang dikecualikan — durabel+terlihat: UNKNOWN

Klaim yang ada di dokumen: composed audit106 menulis merchant
v2/rematch "tidak diaktifkan MVP … event tak terikat park durabel
+ resolusi operator, bukan 500 diklaim lulus". Penelusuran bukti
a102–a106:

- a102: residual mencatat log sisipan principal tertahan terlihat
  operator (konteks poisoning), dan pkg Shopee UNKNOWN; tidak ada
  uji merchant/rematch spesifik.
- a105: residual eksplisit — cabang merchant v2/rematch termasuk
  yang **belum dibuktikan hijau restricted**.
- a106: B1–B3 menutup spent/disbursement/legacy-pause (WG);
  tidak ada cek harness merchant/rematch. Pernyataan "park
  durabel" di composed adalah pernyataan desain/prosa, bukan cek
  yang dieksekusi.
- Yang memang terbukti durabel+terlihat adalah jalur hold lain:
  karantina terikat first-delivery, tabrakan kandidat (K2),
  legacy-pause (B3, `apply_note` + SLA), spent/disbursement
  (B1/B2, `apply_note`). Itu tidak membuktikan jalur merchant/
  rematch spesifik berperilaku sama; menggeneralisasikannya
  adalah fabrikasi bukti.

**Label: UNKNOWN.** Sebelum staging apply dinyatakan siap, satu
cek sempit wajib membuktikan jalur yang dikecualikan ini (di iso
atau sebagai smoke fixture sintetis pada staging apply, sesuai
rencana): event merchant/rematch yang dikecualikan → baris log
durabel dengan status + `apply_note` alasan yang terbaca operator
di antrean `manual_review`, duplikat idempoten satu baris, nol
kredit, nol 500 yang menghilangkan event, dan resolusi operator
CLI tetap bisa menindaklanjutinya. Bila cek itu gagal atau tidak
dijalankan, jalur ini adalah silent-loss yang belum tertutup dan
memblokir klaim siap-apply — bukan residual yang boleh lewat
diam-diam.

## Ringkasan status bagian C

- Query-map B1–B3: teruji WG iso, koreksi tercatat di atas.
- Gate #8: WG receipt claim PASS-iso; v2 economic PASS-iso;
  v2 exact receipt claim NOT RUN; custody pkg Shopee UNKNOWN.
- Worker E2E no-send NOT RUN → rekomendasi hold worker/dispatch
  OFF + resolusi operator untuk MVP, menunggu konfirmasi owner.
- Merchant/rematch dikecualikan: durabel+terlihat UNKNOWN, cek
  sempit wajib sebelum siap-apply.
- Keseluruhan tetap **NO-GO / RELEASE HOLD**.
