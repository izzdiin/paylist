# Audit81 — Paket final port Warganet persis: helper audit80 satu rumah, guard direct-apply, harness staging 33/0

**Tanggal:** 17 Desember 2026, 19:45–19:52 WIB. **Status: PASS
paket final Warganet (staging), HOLD mutasi produksi — bukan
RELEASE APPROVED, bukan izin merge/pilot/capture/port.**
Menjawab review independen Audit76–80 `7806247001` butir 4
(blocker F0 paket final Audit80) untuk Warganet saja; paket
v2New bukan cakupan ronde ini. Produksi hanya dibaca hash-nya;
tidak ada mutasi aplikasi/DB produksi. Kejujuran probe: probe
hash pertama menaruh berkas skrip `/root/a81-run.sh` di
laptopgrt + stbjkt (di luar webroot, bukan berkas aplikasi);
probe sesudahnya lewat stdin tanpa berkas. Staging Warganet
(laptopgrt2, `warganet-staging` :3110, DB `warganet_staging`)
kini memuat paket final persis di bawah.

## Temuan yang ditutup

Overlay buta freeze staging ke produksi memang fatal: helper
`paylist_is_disbursement_notification` +
`paylist_log_is_disbursement` didefinisikan di
`paylist/paylist_match.php` staging (audit80) **dan** di
`paylist/containment_b.php` produksi pasca-hotfix 09:05.
Jalur nyata sesudah port: `containment_release.php` (produksi,
tidak ada di freeze, tersisa sesudah port) →
`containment_b.php` → `paylist_apply.php` freeze →
`paylist_match.php` = `Cannot redeclare`. Sebaliknya menimpa
`containment_b.php` dengan versi tanpa helper menghilangkan
guard pelepasan. Selain itu `paylist_apply_payment` freeze
**tidak** punya guard pencairan: baris pencairan yang sudah
matched-tetapi-belum-diterapkan (mis. matched sebelum hotfix)
bisa dikreditkan lewat direct apply.

Perbaikan paket final (delta terotorisasi ronde ini, semantik
audit80 dipertahankan persis):

1. **Satu rumah helper:** definisi kedua helper hanya di berkas
   baru `paylist/disburse_guard.php` (isi helper diekstrak
   verbatim dari `paylist_match.php` audit80 staging).
   `paylist_match.php`, `paylist_apply.php`, dan
   `containment_b.php` final menghapus definisi masing-masing
   dan `require_once disburse_guard.php`.
2. **Guard direct-apply:** `paylist_apply_payment_once`
   menolak baris pencairan belum-terapkan sebelum cek matched:
   ikatan matched dilepas, status `logged`, catatan
   `notifikasi pencairan dana (non-pembayaran) — direct apply
   ditolak (audit81)`, nol kredit.
3. `containment_release.php` produksi dipertahankan apa adanya
   di dalam manifest final (jalur pelepasan operator tetap
   hidup, guard pencairan di `containment_b.php` tetap ada).

## Hash baseline produksi pasca-09:05 (read-only, 19:46 + ulang 19:52 WIB)

Empat berkas hotfix audit80 cocok persis laporan audit80,
sebelum dan sesudah pekerjaan staging ini (4/4, tidak berubah):

| Berkas | SHA256 |
|---|---|
| Warganet `paylist/containment_b.php` | `b73d71ff2a91072a7fb3ab01de4a3a2d87675853d0200372f16c30eb0d714dc5` |
| Warganet `paylist/notify.php` | `6e4682a853098f232309e1759f2be409fbf2dd77e763d79bf9476fdfe2eacebf` |
| v2New `bayarQR/containment_b.php` | `c87912cbc2b246bf758ff6c2e24fb3a71a61edddf0dd4e83977942163869013e` |
| v2New `bayarQR/qris_match.php` | `e49690901a2c892e49d063fcc0ab35b7cc054624fe41013ad1d0e5f17a552a8e` |

Baseline produksi Warganet untuk seluruh 28 berkas paket
(hash saja, 19:47 WIB): 12 berkas ada dan akan ditimpa
(termasuk `notify.php` `6e4682a8…` dan `containment_b.php`
`b73d71ff…` pasca-hotfix), 16 berkas ABSENT (baru dari port,
termasuk `disburse_guard.php`). Rincian persis di
`audit81-work/rollback-manifest.txt`. Berkas produksi di luar
paket (`paylist/catat.php` `531fedda…`, `paylist/qris_helper.php`
`6e11cd24…`) tidak disentuh paket.

## Manifest final vs freeze + diff audit80, drift lain

Staging sebelum ronde ini vs freeze integrasi Audit72
(`c2db7bad991a000d1e7d0e482e48489f7b77d75a800fc43a5ef89242d93ba97f`,
25 berkas): **24/25 identik**, tepat 1 beda =
`paylist/paylist_match.php` `fd15acc6…` → audit80
`d58429d91f92fdac00b2e17469ed234a082e7a245b479ade7977e3f666852718`.
**Tidak ada drift lain** di dalam 25 berkas freeze.

Paket final = 28 berkas (`audit81-work/final-manifest.txt`):

- **23 berkas identik freeze** Audit72 (termasuk
  `paylist/notify.php` `5fa5302d…`).
- `paylist/paylist_match.php` final
  `f1ee5fc2fa949c83c4ac9c779459084f9ba384ccf0c07ba88693da7b685fa8ac`
  (audit80 `d58429d9…` minus definisi helper, plus
  `require_once disburse_guard.php`; guard matcher/operator
  audit80 utuh).
- `paylist/paylist_apply.php` final
  `6f820a7c218a88364b2c2dc0c6660459cbb191473118abfd4781f0fa36f37bad`
  (freeze `ecd31564…` plus require guard + guard direct-apply).
- `paylist/containment_b.php` final
  `e845221cfdf08d1ccbea17b83bb20e34ee1339421353bf67dff392deab05a514`
  (produksi pasca-hotfix `b73d71ff…` minus definisi helper,
  plus require guard; containment B + guard pelepasan utuh).
- `paylist/containment_release.php`
  `9ec43cdf707edff983cef3a7c1602ddb02af688b6450c9fb8062e2fa78237d9a`
  (produksi, tidak berubah).
- `paylist/disburse_guard.php` baru
  `d57da56755a498898745d36a700ad724b293261e885d42a38f48bd374d13bdd5`
  (satu-satunya definisi kedua helper).

**Artifact SHA:** manifest final SHA256
`39bee415a9c6265625ead7dd0c7c62edbf39b15ae912ce002b424d4799747697`
(28 baris `sha256  path` terurut); tarball
`audit81-work/audit81-final-wg.tar.gz` SHA256
`0a7d5c8810fa6d07bebfe3e3ffdc18261ecc5916d70eb5b81dad367a717d9eaa`
(manifest adalah acuan kanonis; tarball hanya kemasan).
**Rollback SHA pasca-hotfix:** `rollback-manifest.txt` SHA256
`23fcd9449798b41726fd747dc6f23924b8c3e13cbf7a31f19d704eb0a57150ba`
(12 hash baseline produksi + 16 ABSENT). Rollback port wajib
memulihkan `notify.php` `6e4682a8…` + `containment_b.php`
`b73d71ff…` pasca-09:05 dari `.bak` luar webroot yang diambil
saat port dan diverifikasi terhadap manifest rollback ini —
**tidak pernah** berkas pra-09:05 yang rentan; 16 berkas baru
dihapus saat rollback. Hash final memang tidak sama hash
hotfix minimal; kesetaraan semantik dibuktikan harness di
bawah atas paket persis.

## Include graph: helper tepat sekali, tidak redeclare/missing

Definisi di seluruh paket + staging terpasang: tepat **1
berkas, 2 fungsi** (`disburse_guard.php:23` dan `:29`); grep
staging `paylist/` sesudah pasang hanya menemukan dua baris
itu. Pemakai helper: `paylist_match.php` (guard matcher +
4 guard operator), `paylist_apply.php` (guard direct-apply),
`containment_b.php` (guard pelepasan) — ketiganya
`require_once disburse_guard.php` di kepala berkas.

Entrypoint yang mencapai helper (web/CLI/cron):

- Web: `paylist/notify.php` → match/apply;
  `paylist/paylist_rematch.php` → match;
  `finance/manual_in.php`, `payment/index.php` → match;
  `payment/checkout.php`, `payment/status-handler.php`,
  `bayar+midtrans.php`, `paylist/cb_release.php` →
  `callback_alloc.php` → match.
- CLI: `paylist/containment_release.php` → `containment_b.php`
  → guard, dan → `paylist_apply.php` → guard/match (jalur yang
  sebelumnya redeclare).
- Cron/worker: `paylist/alert_worker.php` → match;
  `paylist/cb_retry_worker.php` → callback_alloc → match;
  effect/mikrotik worker + supervisor tidak memakai helper
  dan tidak mendefinisikannya.

Boot runtime di container staging atas paket terpasang
(bukan `php -l` saja): `php -l` **28/28** bersih; boot urutan
containment→apply→match OK (helper pencairan=true); boot
urutan match→containment→apply OK (pembayaran=false); boot
library cron/CLI (c2_fence+paylist_fence+effect_outbox+
callback_alloc+kode_unik_alloc) OK; reflection kedua helper
menunjuk `disburse_guard.php`. Satu kegagalan boot3 percobaan
pertama adalah bug skrip probe (`require` bukan
`require_once` atas berkas yang sudah termuat transitif,
redeclare `paylist_a57_parse_ts`), bukan cacat paket; ulangan
`require_once` OK. Smoke web staging: root **302**, notify
GET **405**.

Pemasangan staging: 5 berkas beda dipasang atomik
(disburse_guard, containment_b, containment_release,
paylist_match, paylist_apply), backup `.bak` di luar webroot
`/root/paylist-audit81-backup-20261217-194902/` (2 berkas lama
+ catatan 3 ABSENT), mode/owner dipertahankan untuk berkas
lama, 644 untuk berkas baru, `php -l` sebelum/sesudah pasang.
23 berkas lain sudah identik di staging. Verifikasi akhir:
`sha256sum -c` manifest final di staging **28/28 OK** sebelum
dan sesudah harness.

## Uji terarah staging atas paket persis — 33 PASS / 0 FAIL

Harness `audit81-work/audit81-harness.php` (fixture unik
AUDIT81 nominal Rp125.646, cron staging ditahan intent,
cleanup akhir, tanpa flush/kirim live; log harness3):

- Boot/helper: rumah helper + containment B aktif + klasifikasi
  pencairan/pembayaran/terbelah **6/6**.
- **A first-delivery pencairan** nominal persis tagihan UNPAID
  berkode: matcher `logged`+`disbursement=true`, matched/applied
  NULL, **nol kredit**. **A2 duplikat** pencairan lewat
  `paylist_duplicate_notification`: tetap `logged`, nol kredit.
- **B operator** atas baris pencairan ditolak semua:
  rematch, force-match, resolve, manual-release,
  containment_b_release — **5/5 ditolak**, nol kredit.
- **B2 direct apply matched-unapplied payout** (baris pencairan
  dipaksa `matched` ke tagihan, lalu `paylist_apply_payment`
  langsung): ditolak `disbursement=true`, ikatan dilepas ke
  `logged`, **nol kredit**.
- **D unknown** (nominal tanpa kandidat): `logged`, nol kredit.
- **C pembayaran sah** nominal sama: matched + apply **tepat
  sekali** (pemasukan +1, PAID, masa 30); apply kedua dan
  duplikat sah idempoten nol kredit kedua.
- **E ambiguous** (2 kandidat UNPAID nominal Rp132.696):
  `ambiguous` 2 kandidat, karantina, nol kredit, kedua
  kandidat tetap UNPAID.
- **F containment ON:** rematch log ambigu →
  `containment_b=true`, dikarantina, nol kredit.
- Lestari: 918/919/920 = 3 awal+akhir, pemasukan dan total log
  kembali baseline, fixture bersih. **Total 33 PASS / 0 FAIL**
  (rc=0). Kejujuran run: run pertama 31/2 dan kedua 32/1
  karena desain fixture E (teks/nominal sama dengan pembayaran
  C yang sudah applied sehingga kena guard repost/spent-claim —
  perilaku benar, bukan ambiguous); fixture E diganti nominal
  baru lalu 33/0. Residu staging sama pola audit80: baris
  ledger generasi alokasi fixture append-only mungkin tertinggal
  (hanya staging, tidak dihapus, tidak dipindah produksi).

## Residual / NOT RUN (jujur)

- POST HTTP notify first-delivery/duplikat lewat router SAPI
  nyata **NOT RUN** ronde ini (matcher + duplicate handler
  diuji langsung; smoke web hanya root 302 / notify GET 405).
- Kegagalan DB tidak bisa mengkredit (DB failure injection)
  **NOT RUN**; forwarding lintas-billing **NOT RUN**.
- Regresi kanonis penuh 639 atas paket final 28 berkas **NOT
  RUN** ronde ini; 639/0 lama adalah atas freeze pra-audit80.
  Delta final terhadap freeze+audit80 terbatas 3 berkas +
  1 berkas baru di atas dan tertutup harness terarah 33/0,
  tetapi suite penuh atas manifest `39bee415…` tetap
  dianjurkan sebelum port bila waktu jendela mengizinkan.
- Paket final v2New (helper `qris_*` di `qris_match.php`
  staging vs `containment_b.php` produksi) **belum** dikerjakan
  ronde ini — pola risiko yang sama, perlu paket persis
  tersendiri sebelum port v2New.
- Frasa saringan tetap hanya "pencairan dana"; pelunasan manual
  tidak menutup payment UNPAID berkode dan notif hilang di
  listener tetap residual audit80. Containment B tetap ON,
  checkout OFF tidak diubah ronde ini.

**Verdict: PASS paket final port Warganet persis**
(manifest `39bee415…`, harness 33/0, boot 28/28, helper tepat
sekali) sebagai bukti F0 butir 4 review `7806247001` untuk
Warganet. Port produksi tetap hanya di dalam jendela
terotorisasi sesudah gerbang Fase 0/1 lain PASS; rollback
wajib ke baseline pasca-hotfix `23fcd944…`. Tanpa
merge/pilot/capture/replay/kirim live/charge. **HOLD mutasi.**
