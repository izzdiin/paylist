# Audit114 leg A — reverse-order receipt shared/enabled iso + provenance gate

Tanggal: 23 Des 2026 WIB. Status keseluruhan tetap
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi/diprobe; staging live hanya
schema-only read-only (dump `--no-data` WG di laptopgrt2 +
deV2 di stbjkt `deV2-db-iso`, fingerprint kanonis deV2
`6fdd5beb…` 1174 baris, WG `8354a7cf…` 1172 baris, sama
audit110/111/113). Nol dispatch, nol capture/replay live,
tanpa publish/PR/merge/staging apply.

Menjawab re-audit audit113 `review-7974957038` poin 1:
bukti audit113 melepas billing tujuan benar DULU, lalu
billing salah ditolak cek lintas DB. Leg ini membalik
urutan per jalur shared/receipt-enabled: event salah rute
tiba dan release billing salah dicoba SEBELUM kredit
billing benar mana pun, dengan syarat bukti
merchant/account otoritatif independen sebelum release
dan provenance ambigu = held nol kredit.

## Defect terbukti (run1, kandidat audit106 apa adanya)

Runner composed adaptasi audit113 (skema aktual staging
schema-only 74 trigger tiap billing + DDL kandidat +
provision-a108 `399cb56c…` + manifest kandidat 28 entri
`68f0ea0a…` + authority restricted + CLI release uid1000),
fixture sintetis amount collision, harness 18 cek.

Run1 **PASS=57 FAIL=12 (runner 50/1 + harness 7/11)**:
kredit billing salah BENAR-BENAR terjadi tiga kali —

- **A2 Shopee receipt-enabled reverse**: event Shopee
  merchant Netter salah rute WG tiba dulu, release WG
  duluan `applied=true ALLOW_OPERATOR_SINGLE` (kredit WG,
  klaim receipt WG). Release benar v2 sesudahnya ditolak
  `BLOCK_OTHER_DB`. Cek lintas DB hanya menolak kredit
  kedua; yang pertama salah lolos.
- **B2 GoPay shared reverse**: event GoPay (paket+merchant
  Intermedia sama dua billing) tiba rute v2 dulu, release
  v2 duluan tanpa bukti merchant/account
  `applied=true`. Release benar WG sesudahnya ditolak
  `BLOCK_OTHER_DB`.
- **C2 mismatch provider**: release `provider=shopeepay`
  atas provenance paket GoPay `applied=true`.

Run0 macet sebelum harness (baris `sha256sum` tanpa argumen
warisan runner audit113 membaca stdin ssh; diperbaiki,
`run0-stuck.log` disimpan). Run2 harness 15/3: gerbang
provenance bekerja, tetapi release benar v2 gagal
`BLOCK_DISABLED` mode berkas overlay 0664 (diperbaiki
runner chmod 0644). Run3 harness 15/3: release benar v2
ditolak `BLOCK_OTHER_DB` — jangkar watch `auto` notify
salah rute WG meracuni receipt sebelum kredit mana pun.

## Perbaikan sempit (patch/, 6 berkas, diff terlampir)

1. **Provenance gate di `release_authority.php`** (kedua
   tree byte-identik `f1c557a5…`), berjalan sebelum
   reservasi origin sehingga percobaan salah tidak
   meracuni tuple dan retry terkoreksi tetap bisa:
   - provider bukti wajib persis provenance paket/receipt
     log (`shopeepay`/`gopaymerchant`), mismatch
     `BLOCK_PROVENANCE_MISMATCH` held nol kredit;
   - provider wajib termasuk daftar `providers` account
     tujuan di config otoritas (custody rute: WG
     `gopay+lainnya`, v2 `shopeepay+gopay+lainnya`), di
     luar daftar `BLOCK_PROVENANCE_ACCOUNT` walau operator
     mengklaim account tujuan;
   - provenance ambigu (shared app GoPay, paket tak
     dikenal, tanpa receipt kanonis) wajib atestasi
     `--merchant-account` eksplisit dari bukti
     merchant/account otoritatif independen operator,
     persis account pin tujuan; kosong
     `BLOCK_PROVENANCE_AMBIGUOUS`, mismatch
     `BLOCK_PROVENANCE_ACCOUNT`, selalu held nol kredit.
     Atestasi tercatat di journal decision/outcome
     (`merchant_account_attested`, `provenance_provider`,
     `destination_account`).
   - config tanpa `providers` per billing fail-closed
     (config lama wajib ditambah daftar ini sebelum GO).
2. **Saringan jangkar watch asing di cross-check**:
   watch `provider=auto`, `target_id=0`, log pemilik belum
   applied, dan provider receipt asing bagi account
   billing pemilik watch (mis. Shopee di WG) bukan ikatan
   kredit dan diabaikan tercatat
   (`ignored_foreign_watch` di journal). Watch
   manual/settled, watch provider sah account itu,
   binding, manual release, receipt claim tetap
   memblokir persis seperti sebelumnya. Gagal baca =
   `BLOCK_UNVERIFIABLE` fail-closed.
3. Threading `--merchant-account` CLI
   `containment_release.php` kedua tree →
   `containment_b.php`, `destination-direct`, dan
   handoff (provenance handoff dibaca dari log origin RO
   terpin). Jalur web resolve/force/manual tanpa atestasi:
   provenance ambigu kini held fail-closed sampai UI
   menyertakan atestasi (model release MVP CLI-only;
   dicatat sebagai konsekuensi, bukan diam-diam).

Kode tidak mengklaim verifikasi API provider: atestasi
operator terstruktur + provenance log + pin config adalah
diskriminatornya. Atestasi bohong sengaja atas account
yang sebenarnya salah tetap residual operator (sama
seperti pilihan provider audit84).

## Hasil run4 (patch terpasang)

**PASS=69 FAIL=0 (runner 51/0 + harness 18/0)**,
23 Des 09:18:06 WIB, cleanup container/network/berkas
sisa 0, direktori kerja laptopgrt2 dihapus, container
staging tetap Up, tmp stbjkt bersih.

- **A Shopee reverse**: salah rute WG held; release WG
  duluan ditolak dua-duanya (atestasi Netter mismatch
  tujuan; klaim warganet atas provenance Shopee di luar
  providers WG), nol kredit/klaim; event v2 held; release
  benar v2 atestasi `netter-shopeepay` applied tepat1
  PAID poin7→17 masa5→35 klaim tepat1 account
  `netter-shopeepay`; retry WG ditolak, total tepat1 v2.
- **B GoPay shared reverse**: rute v2 tiba dulu held;
  release v2 tanpa atestasi ditolak ambigu, atestasi
  `warganet` ditolak mismatch, nol kredit; rute WG held;
  release WG atestasi `warganet` applied tepat1; retry v2
  bukti sama klaim account v2 ditolak `BLOCK_OTHER_DB`,
  total tepat1 WG.
- **C mismatch**: provider shopeepay atas paket GoPay
  ditolak; release GoPay benar sesudahnya applied tepat1
  (held tidak teracuni percobaan salah).
- **D total**: kredit fixture tepat3 (Shopee v2 1 +
  GoPay WG 2), nol kredit billing salah, klaim receipt
  v2 tepat1 WG nol, outbox attempts kedua billing 0.

## Residual / NOT RUN jujur

- Patch belum masuk manifest kandidat/publish dan belum
  diaudit independen; config otoritas staging/produksi
  belum punya `providers` (fail-closed sampai ditambah
  saat provisi, keputusan GO terpisah). Grant-gap
  recorder audit113 tetap blocking GO3, tidak disentuh.
- Atestasi merchant-account adalah atestasi operator
  terstruktur, bukan verifikasi API merchant; operator
  yang sengaja mengatestasi account salah untuk event
  shared GoPay masih bisa mengkredit billing salah
  (tercatat journal). Provenance Shopee/provider
  mismatch tidak bisa dilewati atestasi.
- Handoff provenance gate terpasang tetapi skenario
  handoff reverse tidak diuji runtime leg ini (NOT RUN);
  jalur web atestasi NOT RUN.
- Valid-connect PHP persis deV2 8.4.27 arm64 NOT RUN
  (iso 8.4.28 x86_64, sama audit113). Device g57 aktual,
  freshness antrean, rute live tidak diuji.
- GO1/GO2/GO3 belum diotorisasi; tidak ada staging
  apply, cutover, merge, pilot, mutasi produksi.

Artefak: `a-reverse.md`, `run0-stuck.log`, `run1.log`
(defect), `run2.log`, `run3.log`, `run4.log` (PASS),
`run-a114a.sh` (`5b17baf6…`), `harness-a114a.php`
(`87635c55…`), `gen-config-a114.py`, `fetch-dev2-a114.sh`,
`provision-a108.py`, `canonical-fp.sql`,
`normalize-triggers.py`, `proxy.py`,
`candidate/{env_loader,db_config}.php`, `patch/final/**`
(6 berkas) + `patch-*.diff` (6 diff). Semua sanitized:
tanpa secret/data pelanggan/schema raw.
