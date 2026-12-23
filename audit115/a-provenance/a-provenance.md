# Audit115 leg A — provenance evidence-reference + exact package classification

Tanggal: 23 Des 2026 WIB. Status keseluruhan tetap
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi/diprobe; staging live hanya
schema-only read-only (WG dump `--no-data` di laptopgrt2,
deV2 `deV2-db-iso` di stbjkt, fingerprint kanonis WG
`8354a7cf…` 1172 baris, deV2 `6fdd5beb…` 1174 baris, sama
audit114). Iso disposable laptopgrt2 saja; nol dispatch,
nol capture/replay live, tanpa publish/PR/merge/staging
apply. Menjawab re-audit audit114 `review-7977886126`
poin provenance saja.

## Desain sempit (patch/, 6 berkas, diff vs audit114)

Verifikasi otoritatif eksternal (API merchant) tidak
tersedia di kandidat/iso, jadi patch ini **tidak mengklaim
otoritatif**. `--merchant-account` tetap atestasi operator
saja dan tidak pernah cukup (string tujuan cocok bukan
bukti):

1. **Evidence reference wajib tiap release manual**
   (containment, destination-direct, handoff; CLI
   `--merchant-evidence-ref`), format nonsecret
   `v1:<source>:<provider>:<account>:<amount>:<order>:<txn>`,
   source `merchant-app|merchant-dashboard` (provider
   `lainnya` boleh `bank-statement`). Gate di
   `release_authority.php` sebelum reservasi origin
   memverifikasi format/sumber dan mencocokkan persis:
   provider hasil klasifikasi exact, account pin tujuan,
   nominal log, `idtrx` invoice tujuan, dan txn = evidence
   key kanonis (Shopee: digit `receipt_ref` kanonis
   `shopee:<digit>` persis bila ada). Hilang/malformed/
   field mismatch = `BLOCK_PROVENANCE_EVIDENCE` held nol
   kredit. Reference sah + source/txn/package/receipt
   kanonis tercatat di journal existing (meta reservasi,
   decision, outcome). Retry tuple pra-ada wajib reference
   persis yang tercatat di reservasi; berbeda =
   `BLOCK_PROVENANCE_EVIDENCE_CONFLICT` nol kredit baru.
   Jalur web/manual tanpa reference kini held fail-closed
   (model MVP CLI-only, konsekuensi eksplisit).
2. **Klasifikasi exact, bukan substring**: config otoritas
   wajib `provider_packages` per billing (peta provider →
   daftar package id persis; iso WG
   `gopay=[com.gojek.gopaymerchant], lainnya=[]`, v2
   `shopeepay=[com.shopeepay.merchant.id]` + gopay sama +
   `lainnya=[]`). Hilang/invalid/non-exact/overlap antar
   provider atau antar billing, provider terdaftar tanpa
   package, atau `providers` hilang = config
   `BLOCK_DISABLED` fail-closed. Package tak dikenal =
   `BLOCK_PROVENANCE_UNKNOWN` held (termasuk `lainnya`
   selama daftarnya kosong eksplisit = jalur nonaktif
   sampai package disetujui owner di config).
   `receipt_ref` non-kanonis atau kanonis Shopee atas
   package bukan merchant exact (konsumen/spoof substring)
   = `BLOCK_PROVENANCE_CONFLICT` held. Provider/package
   exact bukan milik account tujuan =
   `BLOCK_PROVENANCE_ACCOUNT`; mismatch provider =
   `BLOCK_PROVENANCE_MISMATCH`. Semua held nol kredit dan
   tidak meracuni tuple (retry terkoreksi tetap bisa).
3. **Foreign-watch dipersempit**: pengecualian hanya watch
   `auto` target 0 atas log pemilik yang terbukti
   unbound+unapplied — klasifikasi exact provider asing
   bagi account pemilik, belum applied, nol entri
   cross-check lain atas log sama, dan nol baris
   evidence-binding/manual-release/receipt-claim atas log
   itu (gagal baca = `BLOCK_UNVERIFIABLE`). Watch
   manual/settled, provider sah account itu, binding,
   manual release, dan receipt claim tetap memblokir
   persis seperti sebelumnya; klaim settled/manual tidak
   dilemahkan.

## Hasil run (aktual, gagal tercatat)

Basis composed audit114 (skema aktual staging schema-only
74 trigger tiap billing + DDL kandidat + provision-a108 +
manifest kandidat + authority restricted + CLI uid1000),
fixture sintetis, harness 35 cek.

- Run1 **PASS=80 FAIL=12** (runner 51/6 + harness 29/6):
  kesalahan harness/runner leg ini, bukan kredit salah
  oleh gate — evidence-ref B2b/B6 tertukar saat adaptasi
  (B2b ter-apply v2, B6 ditolak evidence), closure H4
  dijalankan dari tree paylist sehingga validator dialek
  qris tidak tersedia, dan varian config tidak teraplikasi
  (python3 tidak ada di container php iso). Diperbaiki
  harness/runner saja, patch tidak berubah karena run1.
- Run2 **PASS=87 FAIL=5** (runner 52/5 + harness 35/0):
  harness penuh lulus; 5 varian config masih gagal sebab
  yang sama (python3 absen). Mutasi config diganti PHP
  di container iso.
- Run3 **PASS=92 FAIL=0** (runner 57/0 + harness 35/0),
  23 Des 10:56:40 WIB, cleanup container/network/berkas
  schema-secret-tls sisa 0, direktori kerja laptopgrt2
  dihapus, container staging tetap Up, tmp stbjkt bersih.
  - A Shopee reverse + B GoPay shared reverse + C
    mismatch provider: regresi audit114 lulus; B2b hanya
    `--merchant-account` cocok tanpa evidence-ref ditolak
    `BLOCK_PROVENANCE_EVIDENCE` nol kredit.
  - E spoof substring `com.evil.shopeepay.merchant.id`
    ditolak conflict, package unknown `lainnya` ditolak
    unknown, nol kredit/klaim.
  - F evidence-ref amount/order/txn/source/account salah
    masing-masing ditolak evidence nol kredit; reference
    persis applied tepat 1.
  - G retry tuple pra-ada: reference persis idempoten
    ledger tetap 1; reference berbeda ditolak conflict;
    tanpa reference ditolak evidence.
  - H handoff **enabled dan teruji runtime**: route-hold
    Shopee WG unbound/unapplied, handoff tanpa
    evidence-ref ditolak, evidence-ref persis applied v2
    tepat 1 + klaim receipt tepat 1, closure origin
    (tree bayarQR) ok nol kredit baru.
  - Config: tanpa `provider_packages`, package
    non-exact, overlap antar provider, tanpa `providers`,
    dan `provider_packages.gopay` kosong masing-masing
    `BLOCK_DISABLED`; config asli dipulihkan byte-identik,
    journal identity ok. Mutasi config hanya di container
    iso disposable; tanpa grant sementara di luar iso.
  - D total kredit fixture tepat 5 (Shopee v2 1 + handoff
    v2 1 + GoPay WG 3), nol kredit billing salah/unknown,
    outbox attempts kedua billing 0.

## Residual / NOT RUN jujur

- **Residual human-review butuh penerimaan eksplisit
  owner** bila MVP manual dipertahankan: evidence
  reference adalah atestasi terstruktur operator dari
  pemeriksaan merchant-app/dashboard, bukan verifikasi
  API merchant otoritatif. Operator yang mengarang
  reference yang cocok persis field-nya masih bisa
  mengkredit billing salah pada event shared; yang
  berubah: atestasi wajib spesifik
  transaksi/akun/nominal/order, tercatat di journal, dan
  ketidakcocokan apa pun held. Jangan klaim otoritatif.
- Integrasi koordinator: patch belum masuk manifest
  kandidat; config otoritas staging/produksi belum punya
  `providers` + `provider_packages` (fail-closed sampai
  diprovisi saat GO terpisah, termasuk keputusan package
  exact `lainnya` bila jalur itu mau dihidupkan).
  Operator wajib memakai `--merchant-evidence-ref` baru;
  invoice `idtrx` kosong atau mengandung `:` akan held
  sampai order reference bisa dinyatakan persis.
- Parser `receipt_ref` hulu (paylist_match/qris_match,
  di luar 6 berkas leg ini) masih substring `shopeepay`;
  release manual atas package spoof/konsumen kini held
  conflict, tetapi pengetatan parser exact disarankan
  koordinator saat integrasi agar receipt kanonis tidak
  lahir dari package tak terdaftar.
- Valid-connect PHP persis deV2 8.4.27 arm64 NOT RUN
  (iso 8.4.28 x86_64, sama audit114). Device g57 aktual,
  freshness antrean, rute live tidak diuji. GO1/GO2/GO3,
  mapping callback #11, hold/drain aktual tetap di luar
  leg ini dan belum diotorisasi.

Artefak: `a-provenance.md`, `run1.log`/`run2.log`
(gagal, tercatat), `run3.log` (PASS), `run-a115a.sh`
(`78da9bc8…`), `harness-a115a.php` (`d85247d9…`),
`gen-config-a115.py` (`563385af…`), `fetch-dev2-a115.sh`,
`provision-a108.py`, `canonical-fp.sql`,
`normalize-triggers.py`, `proxy.py`,
`candidate/{env_loader,db_config}.php`, `patch/final/**`
(6 berkas; release_authority kedua tree byte-identik
`f29b8bf3…`) + `patch-*.diff` (6 diff vs audit114).
Semua sanitized: tanpa secret/data pelanggan/schema raw.
