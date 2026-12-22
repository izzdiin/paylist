# Audit113 leg A — exact receipt-claim Shopee iso + discriminator rute + recorder-only

Tanggal: 22–23 Des 2026 WIB. Status keseluruhan tetap
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi/diprobe; staging live hanya
schema-only read-only (dump `--no-data` WG di laptopgrt2 +
deV2 di stbjkt `deV2-db-iso`, fingerprint kanonis deV2
`6fdd5beb…` 1174 baris sama audit110/111, WG `8354a7cf…`
1172 baris) + salinan read-only `catat.php` staging WG
(sha256 `531fedda…`). Nol dispatch, nol capture/replay
live, tanpa publish/PR.

Menjawab re-audit `7955780911` poin 2 (gate #8/#10):
rute receipt Shopee ke v2New enabled menurut custody g57
owner, sehingga exact receipt-claim regression wajib.

## Rute owner g57 (fakta owner 22 Des)

1. Netter shopeepay `com.shopeepay.merchant.id`,
   `com.shopeepay.id` → v2New `bayarQR/notify.php`
   (receipt Shopee enabled).
2. warganet `com.gojek.gopaymerchant` → WG
   `paylist/notify.php`.
3. v2New (Netter) `com.gojek.gopaymerchant` → v2New
   `bayarQR/notify.php` — paket SAMA dengan rute 2.
4. mybca `com.bca.mybca.omni.android` → WG
   `paylist/catat.php` recorder-only.

## Discriminator efektif (bukan package)

- Package hanya membuka ekstraksi `receipt_ref`:
  `qris_receipt_ref`/`paylist_receipt_ref` lahir hanya
  bila pkg mengandung `shopeepay` DAN tepat satu deretan
  ≥12 digit sesudah kata `transaksi` →
  `shopee:<digit>`. GoPay/myBCA tidak melahirkan ref.
- Discriminator account/merchant efektif = gabungan:
  target rute (URL billing + secret per rute, X3/C4
  secret salah 401), containment hold (notify tidak
  pernah kredit langsung; semua event sah berakhir
  ambiguous/held), account pin per billing di config
  otoritas release (WG `warganet`, v2
  `netter-shopeepay`) + pin schema/server_id/hostname,
  dan cek lintas DB authority saat CLI release
  (`BLOCK_CURRENT_DB`/`BLOCK_OTHER_DB`). Package match
  saja terbukti tidak cukup dan tidak dipakai sebagai
  discriminator (G1/G2 paket identik dua rute).

## Metode

Runner composed adaptasi audit110 (`run-a113a.sh`):
skema aktual staging schema-only 74 trigger tiap billing
+ DDL kandidat + marker (96 tabel/76 trigger tiap
billing akhir), provision-a108 wrapper final
`399cb56c…`, manifest kandidat 28 entri
`68f0ea0a…`, kandidat config audit109-A byte-identik
notify deV2 phase2-final require-verify pin proxy
(delta attempt harness 6), authority restricted
executor WG + CLI release aktual uid1000, non-executor
tanpa config otoritas/tree paylist. Probe
config/privilege/merchant/txn-failure audit110/111
tidak diulang. Fixture sintetis, amount collision
sengaja untuk cross-billing/shared-app, receipt
sintetis `shopee:2026122200011301`.

Riwayat run jujur: run1 PASS=69 FAIL=3 (harness 18/2,
recorder 401 grant-gap), run2 PASS=70 FAIL=3 (harness
19/2, recorder `prepare_failed` — INSERT
`ON DUPLICATE KEY UPDATE` butuh UPDATE), run3
**PASS=73 FAIL=0 (runner 52/0 + harness 21/0)**,
23 Des 00:10:35 WIB, cleanup container/network/berkas
sisa 0, direktori kerja laptopgrt2 dihapus, container
staging tetap Up.

## Hasil harness run3 (21/0)

- **S1–S3 receipt sah**: notify v2 pkg
  `com.shopeepay.merchant.id` 200 ambiguous terikat
  persis, `receipt_ref` eksak, applied kosong, ledger0;
  CLI release bukti digit transaksi provider shopeepay
  → PAID ledger tepat1 poin7→17 masa5→35,
  `qris_receipt_claims` tepat1 account
  `netter-shopeepay`; duplikat dedupe ACK 200 matched
  tepat1 baris ledger tetap1.
- **S4–S5 duplikat receipt**: dedupe/nominal baru, pkg
  kedua `com.shopeepay.id`, receipt sama → logged
  `spent_of_log_id` pemenang, tidak applied; CLI
  release ditolak `BLOCK_CURRENT_DB`, kredit v2 tetap
  tepat1, klaim receipt tetap1.
- **X1–X3 cross-billing**: event Shopee sama salah
  rute ke WG dengan amount collision → ambiguous held
  terikat WG, receipt_ref eksak, nol kredit/klaim WG;
  CLI release WG bukti sama ditolak `BLOCK_OTHER_DB`,
  WG UNPAID ledger0, kredit dimaksud v2 tepat1.
  Secret rute salah 401 nol baris/kredit.
- **G1–G5 shared source app**: event GoPay sama
  (paket identik, nominal collision) ke dua rute →
  keduanya ambiguous held, `receipt_ref` null, nol
  kredit; CLI release WG dimaksud tepat1 kredit;
  CLI release v2 bukti sama ditolak `BLOCK_OTHER_DB`;
  duplikat kedua rute nol efek kedua.
- **C0–C4 recorder-only**: tabel `catat_config`+
  `catat_uang` ada di skema WG aktual. C1 apa adanya
  di bawah principal notify restricted kandidat:
  **fail-closed 401** — principal-delta tidak memberi
  grant recorder, nol catatan/nol settlement (temuan
  grant-gap). C2 sesudah grant minimal iso eksplisit
  (SELECT `catat_config`; SELECT,INSERT,UPDATE
  `catat_uang` ke `paylist_notify_wg`): 200
  `match=logged`, `catat_uang` tepat1, `paylist_log`
  nol, payment UNPAID ledger0 poin/masa utuh — nol
  efek settlement walau nominal collision invoice WG.
  C3 duplikat `recorded=false` tetap tepat1. C4
  secret salah 401.
- **F1 total**: kredit fixture tepat2 (Shopee v2 1 +
  GoPay WG 1), klaim receipt v2 tepat1/WG nol, outbox
  attempts effect+alert kedua billing 0 (nol dispatch/
  efek eksternal).

## Residual / NOT RUN jujur

- **Grant-gap recorder (temuan baru, blocking GO3)**:
  principal-delta kandidat belum mencakup grant
  recorder minimal di atas; tanpa delta itu rute myBCA
  fail-closed 401 sesudah apply (aman, nol settlement,
  tetapi pencatatan mati). Delta grant recorder wajib
  ditambah + diaudit sebelum GO3 apply; grant iso di
  C2 bukan bagian kandidat.
- Event salah rute dengan amount collision tetap
  terikat held di billing salah (X1/G2) — nol kredit
  otomatis, tetapi beban operator: penolakan kredit
  kedua bergantung cek lintas DB authority saat CLI
  release + bukti operator yang sama. Bukti berbeda
  yang dikarang operator tidak diuji; registry receipt
  lintas DB tetap ditunda sesuai keputusan owner.
- Account pin v2 `netter-shopeepay` dipakai juga
  untuk bukti GoPay v2 (namespace account per
  instalasi, bukan per provider) — terbukti tidak
  melahirkan kredit kedua pada uji ini, dicatat apa
  adanya.
- Valid-connect PHP persis deV2 8.4.27 arm64 NOT RUN
  di leg ini (iso 8.4.28 x86_64; preflight exact-runtime
  audit112 terpisah). Perilaku device g57 aktual,
  freshness antrean, dan rute live tidak diuji
  (custody owner; nol capture/replay).
- GO1/GO2/GO3 belum diotorisasi; tidak ada staging
  apply, cutover, merge, pilot, atau mutasi produksi.

Artefak: `a-receipt.md`, `run1.log`, `run2.log`,
`run3.log`, `run-a113a.sh`, `harness-a113a.php`
(`458c8069…`), `fetch-dev2-a113.sh`,
`gen-config-a113.py`, `provision-a108.py`,
`canonical-fp.sql`, `normalize-triggers.py`,
`proxy.py`, `candidate/{env_loader,db_config}.php`.
Semua sanitized: tanpa secret/data pelanggan/schema raw.
